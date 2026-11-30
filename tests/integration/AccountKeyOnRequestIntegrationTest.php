<?php
/**
 * Customer account: the setting "Show the license key only on request" (UEB-12, part 4).
 *
 * @package WPLC
 */

use WPLC\Account\CustomerPortal;
use WPLC\Admin\Settings;

require_once __DIR__ . '/helpers/PortalTestCase.php';

final class AccountKeyOnRequestIntegrationTest extends WPLC_Portal_TestCase {

	/**
	 * Customer.
	 *
	 * @var int
	 */
	private $customer;

	public function set_up(): void {
		parent::set_up();
		$this->customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->forget_requests();
	}

	public function tear_down(): void {
		$this->forget_requests();
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * A request ends, and with it what the customer asked for.
	 *
	 * @return void
	 */
	private function forget_requests(): void {
		$revealed = new ReflectionProperty( CustomerPortal::class, 'revealed' );
		$revealed->setAccessible( true );
		$revealed->setValue( null, array() );
		$retry = new ReflectionProperty( CustomerPortal::class, 'reveal_retry_after' );
		$retry->setAccessible( true );
		$retry->setValue( null, 0 );
		remove_action( 'template_redirect', array( CustomerPortal::class, 'send_reveal_limited_headers' ), 0 );
	}

	/**
	 * Press "Show license key" of one license as the given user, like a browser does.
	 *
	 * @param int                 $user_id User.
	 * @param array<string,mixed> $license Seeded license.
	 * @return string The page that answers.
	 */
	private function press( int $user_id, array $license ): string {
		$this->forget_requests();
		wp_set_current_user( $user_id );
		$result = $this->front_post(
			array(
				'wplc_portal' => '1',
				'action'      => 'wplc_show_key',
				'license_id'  => $license['id'],
				'_wpnonce'    => wp_create_nonce( 'wplc_show_key_' . $license['id'] ),
			)
		);
		$this->assertSame( 'returned', $result['outcome'] );

		return $this->render_portal( $user_id );
	}

	/**
	 * Audit rows of one license, oldest first.
	 *
	 * @param int $license_id License ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function audit_rows( int $license_id ): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE object_type = %s AND object_id = %d ORDER BY id ASC', $this->tables()['audit_log'], 'license', $license_id ), ARRAY_A );
	}

	/**
	 * Share a license with a co-user.
	 *
	 * @param array<string,mixed> $license Seeded license.
	 * @param int                 $member  User ID.
	 * @return void
	 */
	private function share( array $license, int $member ): void {
		global $wpdb;

		$wpdb->insert(
			$this->tables()['license_members'],
			array(
				'license_id' => (int) $license['id'],
				'kind'       => 'member',
				'user_id'    => $member,
				'email'      => get_userdata( $member )->user_email,
				'status'     => 'active',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->assertSame( '', (string) $wpdb->last_error );
	}

	public function test_by_default_the_page_shows_the_key_as_before(): void {
		$license = $this->seed_license( array( 'customer_id' => $this->customer ) );

		$this->assertFalse( CustomerPortal::key_on_request() );
		$html = $this->render_portal( $this->customer );
		$this->assertStringContainsString( 'value="' . $license['key'] . '"', $html );
		$this->assertStringNotContainsString( 'wplc_show_key', $html );
	}

	public function test_with_the_setting_the_key_is_sent_only_for_the_license_the_customer_asked_for(): void {
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1 ) );
		$first  = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$second = $this->seed_license( array( 'customer_id' => $this->customer ) );

		$html = $this->render_portal( $this->customer );
		$this->assertStringNotContainsString( $first['key'], $html );
		$this->assertStringNotContainsString( $second['key'], $html );
		$this->assertStringContainsString( 'Hidden. Press the button to show it.', $html );
		$this->assertStringNotContainsString( 'Currently unavailable', $html );
		$this->assertSame( 2, substr_count( $html, 'value="wplc_show_key"' ) );

		// The form of the first license, posted like a browser does: no redirect, the page itself answers.
		$form = $this->find_form( $html, array( 'value="wplc_show_key"', 'name="license_id" value="' . $first['id'] . '"' ) );
		$this->assertNotSame( '', $form );
		$this->assertStringContainsString( 'Show license key', $form );
		$result = $this->front_post( $this->form_fields( $form ) );
		$this->assertSame( 'returned', $result['outcome'] );

		$html = $this->render_portal( $this->customer );
		$this->assertStringContainsString( 'value="' . $first['key'] . '"', $html );
		$this->assertStringContainsString( 'data-wplc-copy="wplc-key-' . $first['id'] . '"', $html, 'The shown key has its copy button.' );
		$this->assertStringNotContainsString( $second['key'], $html, 'Only the license that was asked for.' );
		$this->assertSame( 1, substr_count( $html, 'value="wplc_show_key"' ) );

		// The next request starts hidden again.
		$this->forget_requests();
		$this->assertStringNotContainsString( $first['key'], $this->render_portal( $this->customer ) );
	}

	public function test_a_key_is_not_handed_out_without_a_valid_form_token_or_for_a_license_of_someone_else(): void {
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1 ) );
		$license  = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$stranger = self::factory()->user->create( array( 'role' => 'customer' ) );
		$fields   = array(
			'wplc_portal' => '1',
			'action'      => 'wplc_show_key',
			'license_id'  => $license['id'],
		);

		// Wrong token.
		wp_set_current_user( $this->customer );
		$result = $this->front_post( array_merge( $fields, array( '_wpnonce' => 'nope' ) ) );
		$this->assertRedirectWithNotice( 'session_expired', $result );
		$this->assertStringNotContainsString( $license['key'], $this->render_portal( $this->customer ) );

		// Another customer with a token of their own for this license ID.
		wp_set_current_user( $stranger );
		$result = $this->front_post( array_merge( $fields, array( '_wpnonce' => wp_create_nonce( 'wplc_show_key_' . $license['id'] ) ) ) );
		$this->assertRedirectWithNotice( 'license_not_found', $result );
		$this->assertStringNotContainsString( $license['key'], $this->render_portal( $stranger ) );
		$this->assertStringNotContainsString( $license['key'], $this->render_portal( $this->customer ) );

		// Signed out.
		wp_set_current_user( 0 );
		$result = $this->front_post( array_merge( $fields, array( '_wpnonce' => 'x' ) ) );
		$this->assertRedirectWithNotice( 'login_required', $result );
	}

	public function test_a_co_user_may_ask_for_the_key_of_a_shared_license(): void {
		global $wpdb;

		update_option( Settings::OPTION, array( 'account_key_on_request' => 1 ) );
		$license = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$member  = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->assertFalse( CustomerPortal::reveal_key( (int) $license['id'] ), 'Nobody is signed in.' );
		wp_set_current_user( $member );
		$this->assertFalse( CustomerPortal::reveal_key( (int) $license['id'] ) );

		$wpdb->insert(
			$this->tables()['license_members'],
			array(
				'license_id' => (int) $license['id'],
				'kind'       => 'member',
				'user_id'    => $member,
				'email'      => get_userdata( $member )->user_email,
				'status'     => 'active',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->assertSame( '', (string) $wpdb->last_error );

		$html = $this->render_portal( $member );
		$this->assertStringNotContainsString( $license['key'], $html );
		$form = $this->find_form( $html, array( 'value="wplc_show_key"' ) );
		$this->assertNotSame( '', $form );
		$this->assertSame( 'returned', $this->front_post( $this->form_fields( $form ) )['outcome'] );
		$this->assertStringContainsString( 'value="' . $license['key'] . '"', $this->render_portal( $member ) );
	}

	public function test_the_form_posts_to_the_page_the_license_is_listed_on(): void {
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1, 'account_licenses_per_page' => 1 ) );
		$older = $this->seed_license( array( 'customer_id' => $this->customer, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		$this->seed_license( array( 'customer_id' => $this->customer ) );

		wp_set_current_user( $this->customer );
		ob_start();
		CustomerPortal::render( '2' );
		$html = (string) ob_get_clean();

		$form = $this->find_form( $html, array( 'value="wplc_show_key"' ) );
		$this->assertStringContainsString( 'name="license_id" value="' . $older['id'] . '"', $form );
		$this->assertStringContainsString( 'action="' . esc_url( CustomerPortal::account_url( 2 ) ) . '"', $form, 'The answer is page 2 itself.' );

		// Other forms of the page keep their target.
		$this->assertSame( CustomerPortal::account_url(), CustomerPortal::form_url() );
	}

	public function test_a_shown_key_is_written_to_the_audit_log_without_the_key(): void {
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1 ) );
		$license = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$before  = time();

		$this->assertStringContainsString( 'value="' . $license['key'] . '"', $this->press( $this->customer, $license ) );

		$rows = $this->audit_rows( (int) $license['id'] );
		$rows = array_values( array_filter( $rows, static function ( $row ) { return CustomerPortal::AUDIT_KEY_SHOWN === $row['action']; } ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->customer, (int) $rows[0]['actor_user_id'], 'Who.' );
		$this->assertSame( (int) $license['id'], (int) $rows[0]['object_id'], 'Which license.' );
		$this->assertGreaterThanOrEqual( $before - 1, strtotime( $rows[0]['created_at'] . ' UTC' ), 'When.' );
		$this->assertSame( array( 'role' => 'owner' ), json_decode( (string) $rows[0]['after_json'], true ) );
		$stored = implode( '|', array_map( 'strval', $rows[0] ) );
		$this->assertStringNotContainsString( $license['key'], $stored, 'Never the key.' );
		$this->assertStringNotContainsString( str_replace( '-', '', $license['key'] ), $stored );
		foreach ( array_slice( explode( '-', $license['key'] ), 1 ) as $group ) {
			$this->assertStringNotContainsString( $group, $stored, 'No part of the key either.' );
		}
		$this->assertSame( 'License key shown in the customer account', \WPLC\Admin\Format::audit_action_label( CustomerPortal::AUDIT_KEY_SHOWN ) );

		// A request that is refused before the key (token of someone else's license) records nothing.
		$stranger = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $stranger );
		$this->front_post( array( 'wplc_portal' => '1', 'action' => 'wplc_show_key', 'license_id' => $license['id'], '_wpnonce' => wp_create_nonce( 'wplc_show_key_' . $license['id'] ) ) );
		$this->assertCount( 1, array_filter( $this->audit_rows( (int) $license['id'] ), static function ( $row ) { return 0 === strpos( $row['action'], 'license_key_show' ); } ) );
	}

	public function test_without_the_setting_nothing_is_recorded_or_counted(): void {
		global $wpdb;

		update_option( Settings::OPTION, array( 'account_key_reveals_per_hour' => 1 ) );
		$license = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$limits  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->tables()['request_limits'] ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$html = $this->press( $this->customer, $license );
			$this->assertStringContainsString( 'value="' . $license['key'] . '"', $html );
			$this->assertFalse( CustomerPortal::reveal_limited() );
		}
		$this->assertSame( array(), array_filter( $this->audit_actions( 'license', (int) $license['id'] ), static function ( $action ) { return 0 === strpos( $action, 'license_key_show' ); } ) );
		$this->assertSame( $limits, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->tables()['request_limits'] ) ) );
	}

	public function test_over_the_hourly_limit_the_page_answers_with_a_message_instead_of_the_key(): void {
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1, 'account_key_reveals_per_hour' => 2 ) );
		$first  = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$second = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$this->assertSame( 2, CustomerPortal::key_reveals_per_hour() );

		$this->assertStringContainsString( $first['key'], $this->press( $this->customer, $first ) );
		$this->assertStringContainsString( $second['key'], $this->press( $this->customer, $second ) );
		$this->assertFalse( CustomerPortal::reveal_limited() );
		$this->assertFalse( has_action( 'template_redirect', array( CustomerPortal::class, 'send_reveal_limited_headers' ) ) );

		// The third request of the hour, for any license of the account.
		$html = $this->press( $this->customer, $first );
		$this->assertTrue( CustomerPortal::reveal_limited() );
		$this->assertStringNotContainsString( $first['key'], $html );
		$this->assertStringNotContainsString( $second['key'], $html );
		$this->assertStringContainsString( 'The license key was not shown: this account has asked for license keys too often within one hour.', $html );
		$this->assertMatchesRegularExpression( '/Please try again in about \d+ minutes?\./', $html );
		$this->assertSame( 2, substr_count( $html, 'value="wplc_show_key"' ), 'Both buttons stay.' );
		$this->assertSame( 0, has_action( 'template_redirect', array( CustomerPortal::class, 'send_reveal_limited_headers' ) ), 'The page of this request is sent with HTTP 429.' );

		// A fourth and a fifth: still refused; the log names the limit once per hour, a key never.
		$this->assertStringNotContainsString( $second['key'], $this->press( $this->customer, $second ) );
		$this->assertStringNotContainsString( $first['key'], $this->press( $this->customer, $first ) );
		$actions = array_merge( $this->audit_actions( 'license', (int) $first['id'] ), $this->audit_actions( 'license', (int) $second['id'] ) );
		$this->assertSame( 2, count( array_keys( $actions, CustomerPortal::AUDIT_KEY_SHOWN, true ) ) );
		$this->assertSame( 1, count( array_keys( $actions, CustomerPortal::AUDIT_KEY_LIMITED, true ) ) );

		// A plain page view afterwards carries neither the message nor the status.
		$this->forget_requests();
		$this->assertStringNotContainsString( 'was not shown', $this->render_portal( $this->customer ) );
	}

	public function test_a_co_user_is_counted_on_their_own_account(): void {
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1, 'account_key_reveals_per_hour' => 1 ) );
		$license = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$member  = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->share( $license, $member );

		$this->assertStringContainsString( $license['key'], $this->press( $this->customer, $license ) );
		$this->assertStringNotContainsString( $license['key'], $this->press( $this->customer, $license ), 'The owner used the one key of this hour.' );

		$this->assertStringContainsString( $license['key'], $this->press( $member, $license ), 'The co-user has a counter of their own.' );
		$this->assertStringNotContainsString( $license['key'], $this->press( $member, $license ) );

		$shown = array_values( array_filter( $this->audit_rows( (int) $license['id'] ), static function ( $row ) { return CustomerPortal::AUDIT_KEY_SHOWN === $row['action']; } ) );
		$this->assertSame( array( $this->customer, $member ), array_map( 'intval', array_column( $shown, 'actor_user_id' ) ) );
		$this->assertSame( array( 'role' => 'co-user' ), json_decode( (string) $shown[1]['after_json'], true ) );
	}

	public function test_the_limit_has_a_generous_default_can_be_switched_off_and_a_filter_wins(): void {
		$this->assertSame( CustomerPortal::DEFAULT_KEY_REVEALS_PER_HOUR, \WPLC\Settings\Registry::defaults()['account_key_reveals_per_hour'] );
		$this->assertSame( 30, CustomerPortal::key_reveals_per_hour() );
		$this->assertSame( 'wplc_account_key_reveals_per_hour', \WPLC\Settings\Registry::definition( 'account_key_reveals_per_hour' )['filter'] );
		$this->assertSame( 'out_of_range', \WPLC\Settings\Registry::validate( 'account_key_reveals_per_hour', '1001' )['code'] );
		$this->assertSame( 0, \WPLC\Settings\Registry::validate( 'account_key_reveals_per_hour', '0' )['value'] );

		// 0 = no limit: nothing is counted, every key is still recorded.
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1, 'account_key_reveals_per_hour' => 0 ) );
		\WPLC\Settings\Registry::reset_cache();
		$license = $this->seed_license( array( 'customer_id' => $this->customer ) );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertStringContainsString( $license['key'], $this->press( $this->customer, $license ) );
		}
		$this->assertSame( 4, count( array_keys( $this->audit_actions( 'license', (int) $license['id'] ), CustomerPortal::AUDIT_KEY_SHOWN, true ) ) );

		// The filter wins over the setting and gets the account.
		$seen   = array();
		$filter = static function ( $limit, $user_id ) use ( &$seen ) {
			$seen[] = array( $limit, $user_id );
			return 1;
		};
		add_filter( 'wplc_account_key_reveals_per_hour', $filter, 10, 2 );
		try {
			$other = self::factory()->user->create( array( 'role' => 'customer' ) );
			$mine  = $this->seed_license( array( 'customer_id' => $other ) );
			$this->assertStringContainsString( $mine['key'], $this->press( $other, $mine ) );
			$this->assertStringNotContainsString( $mine['key'], $this->press( $other, $mine ) );
			$this->assertSame( array( 0, $other ), $seen[0] );
		} finally {
			remove_filter( 'wplc_account_key_reveals_per_hour', $filter, 10 );
		}
	}

	public function test_the_new_audit_entries_follow_the_export_and_erasure_rules_of_the_audit_log(): void {
		global $wpdb;

		update_option( Settings::OPTION, array( 'account_key_on_request' => 1 ) );
		$license = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$member  = self::factory()->user->create( array( 'role' => 'customer', 'user_email' => 'co-user-keys@example.test' ) );
		$this->share( $license, $member );
		$this->press( $member, $license );
		$entry = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE action = %s AND actor_user_id = %d', $this->tables()['audit_log'], CustomerPortal::AUDIT_KEY_SHOWN, $member ) );
		$this->assertGreaterThan( 0, $entry );

		// Export of the co-user (they triggered it) and of the owner (it is about their license).
		$exported = static function ( string $email ) use ( $license ): string {
			$out = '';
			for ( $page = 1; $page <= 20; $page++ ) {
				$result = \WPLC\Privacy\PersonalData::export_personal_data( $email, $page );
				$out   .= (string) wp_json_encode( $result['data'] );
				if ( ! empty( $result['done'] ) ) {
					break;
				}
			}
			\PHPUnit\Framework\Assert::assertStringNotContainsString( $license['key'], $out );

			return $out;
		};
		$this->assertStringContainsString( CustomerPortal::AUDIT_KEY_SHOWN, $exported( 'co-user-keys@example.test' ) );
		$this->assertStringContainsString( CustomerPortal::AUDIT_KEY_SHOWN, $exported( get_userdata( $this->customer )->user_email ) );

		// Erasure of the co-user: the entry stays, the person is removed from it.
		for ( $page = 1; $page <= 20; $page++ ) {
			if ( ! empty( \WPLC\Privacy\PersonalData::erase_personal_data( 'co-user-keys@example.test', $page )['done'] ) ) {
				break;
			}
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->tables()['audit_log'], $entry ), ARRAY_A );
		$this->assertIsArray( $row );
		$this->assertSame( 0, (int) $row['actor_user_id'] );
		$this->assertStringNotContainsString( 'co-user-keys@example.test', implode( '|', array_map( 'strval', $row ) ) );
	}
}
