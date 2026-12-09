<?php
/**
 * Contract 1.1.0: the site activations of a license for a support plugin in the shop
 * (`LicenseReader::activations()`) and releasing them without the admin screen
 * (`wplc_release_activations_v1()`), against a real database.
 *
 * The release runs the code of the bulk action "Release all site activations", so the audit
 * entries and the action `wplc/activation_removed` are the same. The reader runs SELECT queries
 * only and never returns a site address, installation ID, key, IP address or email address.
 *
 * @package WPLC
 */

use WPLC\Admin\LicenseBulkActions;
use WPLC\Events\AfterCommit;
use WPLC\Events\LicenseReader;
use WPLC\License\ActivationManager;
use WPLC\License\LicenseKey;

final class SupportApiIntegrationTest extends WPLC_Integration_TestCase {

	/** @var int Shop manager (holds wplc_manage_licenses by default). */
	private $manager = 0;

	/** @var int Customer owning the licenses. */
	private $customer = 0;

	/** @var string */
	private $customer_email = '';

	/**
	 * Calls of `wplc/activation_removed`: arguments and whether the activation lock was held.
	 *
	 * @var array<int,array{0:array<int,mixed>,1:bool}>
	 */
	private $removed = array();

	public function set_up(): void {
		parent::set_up();
		AfterCommit::reset();
		$this->manager        = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$this->customer_email = 'support-api-' . wp_generate_password( 6, false ) . '@example.test';
		$this->customer       = self::factory()->user->create( array( 'user_email' => $this->customer_email ) );
		$this->removed        = array();
		wp_set_current_user( $this->manager );
		add_action(
			'wplc/activation_removed',
			function ( ...$args ) {
				global $wpdb;
				$held            = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) IS NOT NULL', ActivationManager::lock_name( (int) $args[0] ) ) );
				$this->removed[] = array( $args, '1' === $held );
			},
			10,
			4
		);
	}

	public function tear_down(): void {
		AfterCommit::reset();
		parent::tear_down();
	}

	/**
	 * A license with two live sites (one with a staging copy) and one development site.
	 *
	 * @return array{license:array{id:int,key:string,uuid:string},live:array{id:int,uuid:string,secret:string},staging:array{id:int,uuid:string,secret:string},second:array{id:int,uuid:string,secret:string},dev:array{id:int,uuid:string,secret:string}}
	 */
	private function license_with_sites(): array {
		$license = $this->seed_license( array( 'customer_id' => $this->customer ), array( 'sites.live_limit' => 3 ) );
		$live    = $this->seed_activation( $license['id'], array( 'activated_at' => '2026-11-01 08:00:00', 'last_seen_at' => '2026-12-01 09:30:00' ) );
		$staging = $this->seed_activation(
			$license['id'],
			array(
				'environment'       => 'staging',
				'staging_parent_id' => $live['id'],
				'activated_at'      => '2026-11-02 08:00:00',
				'last_seen_at'      => null,
			)
		);
		$second  = $this->seed_activation( $license['id'], array( 'activated_at' => '2026-11-03 08:00:00' ) );
		$dev     = $this->seed_activation(
			$license['id'],
			array(
				'environment' => 'development',
				'site_url'    => 'http://localhost:8888',
			)
		);

		return compact( 'license', 'live', 'staging', 'second', 'dev' );
	}

	/**
	 * Audit entries of one object, oldest first.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function audit( string $type, int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT action, actor_user_id, reason, before_json, after_json FROM %i WHERE object_type = %s AND object_id = %d ORDER BY id', $this->tables()['audit_log'], $type, $id ), ARRAY_A );
	}

	private function audit_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->tables()['audit_log'] ) );
	}

	// ------------------------------------------------------------------
	// LicenseReader::activations()
	// ------------------------------------------------------------------

	public function test_activations_reports_limit_use_per_environment_and_the_active_sites(): void {
		$sites = $this->license_with_sites();
		$ended = $this->seed_activation( $sites['license']['id'], array( 'status' => 'deactivated' ) );

		$result = LicenseReader::activations( $sites['license']['id'] );

		$this->assertSame( array( 'license_id', 'limit', 'used', 'by_environment', 'activations' ), array_keys( $result ) );
		$this->assertSame( $sites['license']['id'], $result['license_id'] );
		$this->assertSame( 3, $result['limit'] );
		$this->assertSame( 2, $result['used'], 'Only the active live sites count against the limit.' );
		$this->assertSame( array( 'live' => 2, 'staging' => 1, 'development' => 1 ), $result['by_environment'] );
		$this->assertSame( array( $sites['dev']['id'], $sites['second']['id'], $sites['staging']['id'], $sites['live']['id'] ), array_column( $result['activations'], 'activation_id' ), 'Active activations, newest first.' );
		$this->assertNotContains( $ended['id'], array_column( $result['activations'], 'activation_id' ) );
		$this->assertSame(
			array(
				'activation_id' => $sites['live']['id'],
				'environment'   => 'live',
				'activated_at'  => '2026-11-01 08:00:00',
				'last_seen_at'  => '2026-12-01 09:30:00',
			),
			$result['activations'][3]
		);
		$this->assertSame( 'staging', $result['activations'][2]['environment'] );
		$this->assertNull( $result['activations'][2]['last_seen_at'] );
		$this->assertSame( 'development', $result['activations'][0]['environment'] );
	}

	public function test_activations_is_null_for_an_unknown_or_pending_license_and_empty_without_sites(): void {
		$pending = $this->seed_license( array( 'status' => 'pending' ) );
		$empty   = $this->seed_license( array(), array( 'sites.live_limit' => 2 ) );

		$this->assertNull( LicenseReader::activations( 999999999 ) );
		$this->assertNull( LicenseReader::activations( 0 ) );
		$this->assertNull( LicenseReader::activations( $pending['id'] ) );
		$this->assertSame(
			array(
				'license_id'     => $empty['id'],
				'limit'          => 2,
				'used'           => 0,
				'by_environment' => array( 'live' => 0, 'staging' => 0, 'development' => 0 ),
				'activations'    => array(),
			),
			LicenseReader::activations( $empty['id'] )
		);
	}

	public function test_activations_caps_the_list_but_not_the_counts(): void {
		$license = $this->seed_license( array(), array( 'sites.live_limit' => 100 ) );
		for ( $i = 0; $i < LicenseReader::ACTIVATION_LIMIT + 2; $i++ ) {
			$this->seed_activation( $license['id'] );
		}

		$result = LicenseReader::activations( $license['id'] );

		$this->assertCount( 50, $result['activations'] );
		$this->assertSame( 52, $result['used'] );
		$this->assertSame( 52, $result['by_environment']['live'] );
	}

	public function test_activations_issues_only_select_queries_and_discloses_no_site_key_ip_or_email(): void {
		$sites    = $this->license_with_sites();
		$queries  = array();
		$recorder = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		$before   = $this->audit_count();

		add_filter( 'query', $recorder );
		$result = LicenseReader::activations( $sites['license']['id'] );
		remove_filter( 'query', $recorder );

		$this->assertNotEmpty( $queries );
		foreach ( $queries as $query ) {
			$this->assertMatchesRegularExpression( '/^\s*SELECT\s/i', $query, 'Only reading queries: ' . $query );
			$this->assertDoesNotMatchRegularExpression( '/\b(INSERT|UPDATE|DELETE|REPLACE|GET_LOCK)\b/i', $query );
			foreach ( array( 'key_prefix', 'license_key', 'site_url', 'installation_' ) as $column ) {
				$this->assertStringNotContainsString( $column, $query );
			}
		}
		$this->assertSame( $before, $this->audit_count() );

		$json = (string) wp_json_encode( $result );
		foreach ( array( $sites['license']['key'], $sites['license']['uuid'], LicenseKey::hash( $sites['license']['key'] ), LicenseKey::prefix( $sites['license']['uuid'] ), 'WPLC-', $this->customer_email, '@', 'example.test', 'localhost', 'http', $sites['live']['uuid'], $sites['live']['secret'] ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
	}

	// ------------------------------------------------------------------
	// wplc_release_activations_v1()
	// ------------------------------------------------------------------

	public function test_release_all_matches_the_bulk_action_entry_for_entry(): void {
		$via_api  = $this->license_with_sites();
		$via_bulk = $this->license_with_sites();

		$result = wplc_release_activations_v1( $via_api['license']['id'], array( 'reason' => 'Customer moved hosts' ) );
		$this->run_admin_post(
			LicenseBulkActions::ACTION,
			array(
				'bulk_action' => 'release_sites',
				'bulk_reason' => 'Customer moved hosts',
				'bulk_token'  => LicenseBulkActions::new_token(),
				'license_ids' => array( (string) $via_bulk['license']['id'] ),
				'_wpnonce'    => wp_create_nonce( LicenseBulkActions::ACTION ),
			)
		);

		$this->assertSame( array( 'released' => 4, 'remaining' => 0 ), $result );
		$this->assertSame( array( 'live' => 0, 'staging' => 0, 'development' => 0 ), LicenseReader::activations( $via_api['license']['id'] )['by_environment'] );
		$this->assertSame( $this->audit( 'license', $via_bulk['license']['id'] ), $this->audit( 'license', $via_api['license']['id'] ), 'Same summary entry on the license.' );
		$summary = $this->audit( 'license', $via_api['license']['id'] );
		$this->assertSame( array( ActivationManager::AUDIT_SITES_RELEASED ), array_column( $summary, 'action' ) );
		$this->assertSame( (string) $this->manager, (string) $summary[0]['actor_user_id'] );
		$this->assertSame( 'Customer moved hosts', $summary[0]['reason'] );
		foreach ( array( 'live', 'staging', 'second', 'dev' ) as $site ) {
			$api  = $this->audit( 'activation', $via_api[ $site ]['id'] );
			$bulk = $this->audit( 'activation', $via_bulk[ $site ]['id'] );
			$this->assertSame( array_column( $bulk, 'action' ), array_column( $api, 'action' ), $site );
			$this->assertSame( array_column( $bulk, 'reason' ), array_column( $api, 'reason' ), $site );
			$this->assertSame( array_column( $bulk, 'actor_user_id' ), array_column( $api, 'actor_user_id' ), $site );
			$this->assertSame( 'deactivated', $this->activation( $via_api[ $site ]['id'] )['status'] );
		}
		$this->assertSame( array( 'admin_site_released' ), array_column( $this->audit( 'activation', $via_api['live']['id'] ), 'action' ) );
		$this->assertSame( array( 'site_deactivated' ), array_column( $this->audit( 'activation', $via_api['staging']['id'] ), 'action' ), 'The staging copy ends with its live site, as in the bulk action.' );

		$api_calls = array_values(
			array_filter(
				$this->removed,
				static function ( $call ) use ( $via_api ) {
					return $via_api['license']['id'] === $call[0][0];
				}
			)
		);
		$this->assertCount( 4, $api_calls, 'One wplc/activation_removed per ended activation.' );
		foreach ( $api_calls as $call ) {
			$this->assertSame( 'support', $call[0][3] );
			$this->assertFalse( $call[1], 'Fires after the activation lock is released.' );
		}
	}

	public function test_release_selected_activations_and_repeat_without_audit_noise(): void {
		$sites = $this->license_with_sites();

		$this->assertSame(
			array( 'released' => 2, 'remaining' => 2 ),
			wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'Old shop', 'activation_ids' => array( $sites['live']['id'] ) ) ),
			'The staging copy ends with its live site.'
		);
		$this->assertSame( 'active', $this->activation( $sites['second']['id'] )['status'] );
		$this->assertSame( 'active', $this->activation( $sites['dev']['id'] )['status'] );
		$summary = $this->audit( 'license', $sites['license']['id'] );
		$this->assertSame( array( 'active_sites' => 4 ), json_decode( (string) $summary[0]['before_json'], true ) );
		$this->assertSame( array( 'active_sites' => 2 ), json_decode( (string) $summary[0]['after_json'], true ) );

		$before  = $this->audit_count();
		$removed = count( $this->removed );
		$this->assertSame( array( 'released' => 0, 'remaining' => 2 ), wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'Again', 'activation_ids' => array( (string) $sites['live']['id'], $sites['staging']['id'] ) ) ) );
		$this->assertSame( array( 'released' => 2, 'remaining' => 0 ), wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'Rest' ) ) );
		$after = $this->audit_count();
		$this->assertSame( array( 'released' => 0, 'remaining' => 0 ), wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'Nothing left' ) ) );
		$this->assertSame( $after, $this->audit_count(), 'Nothing active: no audit entry.' );
		$this->assertSame( $before + 3, $after, 'Only the second real release wrote entries (two sites, one summary).' );
		$this->assertCount( $removed + 2, $this->removed );
	}

	public function test_reason_is_required_sanitized_and_cut_to_255_characters(): void {
		$sites = $this->license_with_sites();

		foreach ( array( array(), array( 'reason' => '' ), array( 'reason' => "  \n " ), array( 'reason' => '<b></b>' ), array( 'reason' => array( 'x' ) ) ) as $args ) {
			$error = wplc_release_activations_v1( $sites['license']['id'], $args );
			$this->assertWPError( $error );
			$this->assertSame( 'wplc_reason_required', $error->get_error_code() );
		}
		$this->assertSame( 'active', $this->activation( $sites['live']['id'] )['status'] );

		wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => str_repeat( 'a', 300 ), 'activation_ids' => array( $sites['second']['id'] ) ) );
		$this->assertSame( str_repeat( 'a', 255 ), $this->audit( 'license', $sites['license']['id'] )[0]['reason'] );
	}

	public function test_unknown_license_and_foreign_or_invalid_activation_ids_are_refused_without_changes(): void {
		$sites = $this->license_with_sites();
		$other = $this->seed_license();
		$alien = $this->seed_activation( $other['id'] );
		$count = $this->audit_count();

		$error = wplc_release_activations_v1( 999999999, array( 'reason' => 'x' ) );
		$this->assertSame( 'wplc_license_not_found', $error->get_error_code() );
		$this->assertSame( 'wplc_license_not_found', wplc_release_activations_v1( 0, array( 'reason' => 'x' ) )->get_error_code() );

		$error = wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'x', 'activation_ids' => array( $sites['live']['id'], $alien['id'], 999999999 ) ) );
		$this->assertSame( 'wplc_activation_not_found', $error->get_error_code() );
		$this->assertSame( array( $alien['id'], 999999999 ), $error->get_error_data()['activation_ids'] );
		foreach ( array( array( 0 ), array( -3 ), array( 'abc' ), array( 1.5 ) ) as $ids ) {
			$this->assertSame( 'wplc_activation_not_found', wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'x', 'activation_ids' => $ids ) )->get_error_code() );
		}

		$this->assertSame( 'active', $this->activation( $sites['live']['id'] )['status'] );
		$this->assertSame( 'active', $this->activation( $alien['id'] )['status'] );
		$this->assertSame( $count, $this->audit_count() );
		$this->assertSame( array(), $this->removed );
	}

	public function test_the_actor_needs_the_manage_licenses_capability_of_the_plugin(): void {
		$sites      = $this->license_with_sites();
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( 'wplc_forbidden', wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'x', 'actor_id' => $subscriber ) )->get_error_code() );
		$this->assertSame( 'wplc_forbidden', wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'x', 'actor_id' => 0 ) )->get_error_code() );
		$this->assertSame( 'wplc_forbidden', wplc_release_activations_v1( 999999999, array( 'reason' => 'x', 'actor_id' => $subscriber ) )->get_error_code(), 'Checked before the license is looked up.' );
		wp_set_current_user( 0 );
		$this->assertSame( 'wplc_forbidden', wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'x' ) )->get_error_code(), 'Default actor: the current user.' );

		// A support role without shop access that holds the plugin capability may release.
		$support = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $support )->add_cap( 'wplc_manage_licenses' );
		$this->assertSame( array( 'released' => 1, 'remaining' => 3 ), wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'Support role', 'actor_id' => $support, 'activation_ids' => array( $sites['dev']['id'] ) ) ) );
		$this->assertSame( (string) $support, (string) $this->audit( 'license', $sites['license']['id'] )[0]['actor_user_id'] );

		// The capability can be changed with the filter `wplc_capability`.
		$raise = static function ( $cap, $slug ) {
			return 'manage_licenses' === $slug ? 'manage_options' : $cap;
		};
		add_filter( 'wplc_capability', $raise, 10, 2 );
		$this->assertSame( 'wplc_forbidden', wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'x', 'actor_id' => $this->manager ) )->get_error_code() );
		remove_filter( 'wplc_capability', $raise, 10 );

		$this->assertSame( array( 'released' => 1, 'remaining' => 2 ), wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'Manager', 'actor_id' => $this->manager, 'activation_ids' => array( $sites['second']['id'] ) ) ) );
	}

	public function test_a_busy_license_is_reported_and_left_unchanged(): void {
		$sites = $this->license_with_sites();
		$other = mysqli_init();
		$this->assertTrue( $other->real_connect( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ), 'A second database connection is needed.' );
		$name = ActivationManager::lock_name( $sites['license']['id'] );
		$this->assertSame( '1', (string) $other->query( "SELECT GET_LOCK('" . $other->real_escape_string( $name ) . "', 0)" )->fetch_row()[0] );

		$error = wplc_release_activations_v1( $sites['license']['id'], array( 'reason' => 'Busy' ) );

		$other->query( "SELECT RELEASE_LOCK('" . $other->real_escape_string( $name ) . "')" );
		$other->close();
		$this->assertSame( 'wplc_license_busy', $error->get_error_code() );
		$this->assertSame( 'active', $this->activation( $sites['live']['id'] )['status'] );
		$this->assertSame( array(), $this->audit( 'license', $sites['license']['id'] ) );
	}
}
