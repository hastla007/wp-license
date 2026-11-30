<?php
/**
 * The catalog as data (T-150): migration from the former hard-coded lists, import in the admin and on the command line, audit.
 *
 * @package WPLC
 */

use WPLC\Admin\CatalogFileAdmin;
use WPLC\Catalog\CatalogFile;
use WPLC\Catalog\CatalogStore;
use WPLC\Catalog\EntitlementCatalog;
use WPLC\CLI\CatalogCommand;
use WPLC\Infrastructure\Database\Schema;

final class CatalogFileIntegrationTest extends WPLC_Integration_TestCase {

	/**
	 * Temporary files of the test.
	 *
	 * @var string[]
	 */
	private $files = array();

	public function set_up(): void {
		parent::set_up();
		CatalogStore::reset_cache();
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		remove_all_filters( 'determine_locale' );
		wp_set_current_user( 0 );
		parent::tear_down();
		// The test transaction is rolled back; forget what this request read.
		CatalogStore::reset_cache();
	}

	private function file( array $data ): string {
		$path = tempnam( sys_get_temp_dir(), 'wplc-catalog-' );
		file_put_contents( $path, wp_json_encode( $data ) );
		$this->files[] = $path;

		return $path;
	}

	private function acme( array $entitlements ): array {
		return array(
			'format'       => 1,
			'product_key'  => 'acme-forms-pro',
			'prefix'       => 'acme',
			'name'         => 'Acme Forms Pro',
			'entitlements' => $entitlements,
		);
	}

	private function audit( string $action ): array {
		global $wpdb;
		$tables = Schema::table_names();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$tables['audit_log']} WHERE object_type = %s AND action = %s AND CONCAT(COALESCE(before_json, ''), COALESCE(after_json, '')) LIKE %s ORDER BY id ASC", 'catalog', $action, '%acme-forms-pro%' ), ARRAY_A );
	}

	/**
	 * An installation that used the hard-coded lists (schema 23 and older) offers the same after the upgrade.
	 */
	public function test_the_migration_imports_the_shipped_catalog_files(): void {
		global $wpdb;

		$products = CatalogStore::all();
		$this->assertSame(
			array( 'affiliate-captain-pro', 'course-captain-pro', 'form-captain-pro', 'pass-captain-pro', 'review-captain-pro', 'voucher-captain-pro', 'workflow-captain-pro' ),
			array_keys( $products ),
			'Installing the plugin ran schema step 24.'
		);
		$autoload = (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", CatalogStore::OPTION ) );
		$this->assertContains( $autoload, array( 'no', 'off', 'auto-off' ), 'The catalog is read on few screens and is not autoloaded.' );

		// The keys of the former lists (after R-24) plus Form and Review, in the order of the captain-pro build (R-31, FR-LIC-02).
		$this->assertSame(
			array( 'affiliate.webhooks', 'affiliate.white_label_portal', 'affiliate.extended_api', 'affiliate.leaderboard', 'affiliate.multi_tier', 'affiliate.multiple_programs', 'form.webhooks', 'form.advanced_logic', 'form.pdf', 'form.uploads', 'form.multi_step', 'form.woocommerce_questionnaires', 'pass.white_label', 'pass.waiting_room', 'pass.write_api', 'review.platform_sync', 'review.review_requests', 'review.advanced_widgets', 'review.analytics', 'review.suite_integrations', 'review.custom_connectors' ),
			EntitlementCatalog::known_keys()
		);
		$this->assertSame( array( 'affiliate-captain-pro', 'form-captain-pro', 'pass-captain-pro', 'review-captain-pro' ), array_keys( EntitlementCatalog::known_product_keys() ) );
		$this->assertSame( array( 'course-captain-pro', 'voucher-captain-pro', 'workflow-captain-pro' ), array_keys( EntitlementCatalog::planned_product_keys() ), 'Voucher Captain Pro is held back in its build.' );
		$this->assertCount( 28, array_merge( ...array_values( EntitlementCatalog::planned() ) ) ); // Affiliate 6, Pass 7, Voucher 6, Workflow 9 (captain-pro 94a0cd0).

		// An installation on schema 23: no catalog yet. The step fills it and can run again.
		delete_option( CatalogStore::OPTION );
		CatalogStore::reset_cache();
		$this->assertSame( array(), EntitlementCatalog::known_keys() );
		$this->assertTrue( Schema::run_registered_step( '24' ) );
		$this->assertCount( 21, EntitlementCatalog::known_keys() );
		$before = get_option( CatalogStore::OPTION );
		$this->assertTrue( Schema::run_registered_step( '24' ), 'Step 24 is repeatable.' );
		$this->assertSame( $before, get_option( CatalogStore::OPTION ), 'A second run changes nothing, not even the import time.' );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s', Schema::table_names()['audit_log'], 'catalog' ) ), 'The upgrade step writes no audit entries; imports by people do.' );
	}

	public function test_labels_come_from_the_file_in_the_language_of_the_request(): void {
		$label = static function (): string {
			foreach ( EntitlementCatalog::all()['pass'] as $entitlement ) {
				if ( 'pass.waiting_room' === $entitlement['key'] ) {
					return $entitlement['label'];
				}
			}
			return '';
		};
		$this->assertSame( 'Virtual waiting room for sales starts', $label() );
		add_filter(
			'determine_locale',
			static function () {
				return 'de_DE';
			}
		);
		$this->assertSame( 'Virtueller Warteraum für Verkaufsstarts', $label() );
		$this->assertSame( 'Pass Captain Pro', EntitlementCatalog::group_label( 'pass' ) );

		// The texts are not in the text domain of the server any more.
		$pot = (string) file_get_contents( dirname( __DIR__, 2 ) . '/languages/wp-license.pot' );
		foreach ( array( 'Virtual waiting room', 'Automated payouts', 'Suite integrations', 'Pass Captain', 'Affiliate Captain' ) as $text ) {
			$this->assertStringNotContainsString( 'msgid "' . $text . '"', $pot, $text );
		}
	}

	public function test_an_administrator_imports_exports_and_removes_a_product_with_audit(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$path = $this->file(
			$this->acme(
				array(
					array( 'key' => 'acme.pdf_export', 'label' => array( 'en' => 'PDF export', 'de_DE' => 'PDF-Export' ) ),
					array( 'key' => 'acme.signatures', 'label' => 'Signatures', 'status' => 'planned' ),
				)
			)
		);

		$result = CatalogFileAdmin::import_path( $path, $admin );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( CatalogStore::RESULT_CREATED, $result['result'] );
		$this->assertStringContainsString( 'acme-forms-pro', CatalogFileAdmin::result_message( $result ) );
		$this->assertContains( 'acme.pdf_export', EntitlementCatalog::known_keys() );
		$this->assertNotContains( 'acme.signatures', EntitlementCatalog::known_keys(), 'Planned keys are not offered.' );
		$this->assertArrayHasKey( 'acme-forms-pro', EntitlementCatalog::known_product_keys() );

		$rows = $this->audit( 'catalog_file_imported' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $admin, (string) $rows[0]['actor_user_id'] );
		$after = json_decode( (string) $rows[0]['after_json'], true );
		$this->assertSame( 'acme-forms-pro', $after['product_key'] );
		$this->assertSame( array( 'acme.pdf_export', 'acme.signatures' ), $after['added'] );
		$this->assertSame( CatalogStore::SOURCE_ADMIN, $after['source'] );

		// The same file again: nothing changes, nothing is logged.
		$again = CatalogFileAdmin::import_path( $path, $admin );
		$this->assertSame( CatalogStore::RESULT_UNCHANGED, $again['result'] );
		$this->assertCount( 1, $this->audit( 'catalog_file_imported' ) );

		// The screen lists the product; the export is a file that imports to the same product.
		ob_start();
		CatalogFileAdmin::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<code>acme-forms-pro</code>', $html );
		$this->assertStringContainsString( '<code>acme.signatures</code>', $html );
		$this->assertStringContainsString( 'wplc_import_catalog_file', $html );
		$exported = CatalogFile::parse( CatalogFile::encode( CatalogStore::get( 'acme-forms-pro' ) ) );
		$this->assertTrue( $exported['ok'] );
		$this->assertSame( CatalogStore::get( 'acme-forms-pro' )['fingerprint'], CatalogFile::fingerprint( $exported['catalog'] ) );

		// An invalid file changes nothing and names the field.
		$bad = CatalogFileAdmin::import_path( $this->file( $this->acme( array( array( 'key' => 'other.key', 'label' => 'x' ) ) ) ), $admin );
		$this->assertFalse( $bad['ok'] );
		$this->assertSame( array( array( 'code' => 'key_without_prefix', 'path' => 'entitlements[0].key' ) ), $bad['errors'] );
		$this->assertNotSame( 'key_without_prefix', CatalogFileAdmin::error_message( 'key_without_prefix' ) );
		$this->assertCount( 2, CatalogStore::get( 'acme-forms-pro' )['entitlements'] );

		$this->assertTrue( CatalogStore::remove( 'acme-forms-pro', $admin ) );
		$this->assertCount( 1, $this->audit( 'catalog_product_removed' ) );
		$this->assertNotContains( 'acme.pdf_export', EntitlementCatalog::known_keys() );
	}

	public function test_the_screen_needs_the_catalog_capability(): void {
		$customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $customer );
		$this->assertFalse( current_user_can( \WPLC\Admin\Capabilities::cap( 'manage_catalog' ) ) );
		try {
			CatalogFileAdmin::render();
			$this->fail( 'A user without the capability must not see the screen.' );
		} catch ( WPDieException $exception ) {
			$this->assertStringContainsString( 'permission', $exception->getMessage() );
		}
	}

	public function test_the_command_line_validates_and_imports(): void {
		$path = $this->file( $this->acme( array( array( 'key' => 'acme.pdf_export', 'label' => 'PDF export' ) ) ) );

		$dry = CatalogCommand::run_import( $path, true );
		$this->assertTrue( $dry['ok'] );
		$this->assertSame( CatalogStore::RESULT_CREATED, $dry['result'] );
		$this->assertNull( CatalogStore::get( 'acme-forms-pro' ), 'A dry run writes nothing.' );

		$result = CatalogCommand::run_import( $path, false );
		$this->assertSame( CatalogStore::RESULT_CREATED, $result['result'] );
		$this->assertSame( CatalogStore::SOURCE_CLI, CatalogStore::get( 'acme-forms-pro' )['source'] );
		$this->assertFalse( CatalogCommand::run_import( '/nonexistent/wplc-catalog.json', false )['ok'] );

		// A shipped file never replaces what the vendor imported.
		$own                 = CatalogStore::get( 'pass-captain-pro' );
		$own['entitlements'] = array_slice( $own['entitlements'], 0, 1 );
		CatalogStore::import( $own, CatalogStore::SOURCE_CLI );
		$this->assertTrue( Schema::run_registered_step( '24' ) );
		$this->assertCount( 1, CatalogStore::get( 'pass-captain-pro' )['entitlements'] );
	}

	/**
	 * The handler behind "Remove": capability, nonce and a confirmation that needs no script.
	 */
	public function test_removing_a_product_needs_capability_nonce_and_confirmation(): void {
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		CatalogStore::import_json( (string) wp_json_encode( $this->acme( array( array( 'key' => 'acme.pdf_export', 'label' => 'PDF export' ) ) ) ), CatalogStore::SOURCE_CLI );
		$post = static function ( array $overrides = array() ): array {
			return array_merge(
				array(
					'product_key'    => 'acme-forms-pro',
					'confirm_remove' => '1',
					'_wpnonce'       => wp_create_nonce( CatalogFileAdmin::NONCE_ACTION ),
				),
				$overrides
			);
		};

		// Without the capability, also with a valid nonce of that user.
		wp_set_current_user( $customer );
		$this->assertSame( 'die', $this->run_admin_post( 'wplc_remove_catalog_product', $post() )['outcome'] );
		$this->assertNotNull( CatalogStore::get( 'acme-forms-pro' ) );

		wp_set_current_user( $admin );
		// Without a nonce and with a wrong one.
		$this->assertSame( 'die', $this->run_admin_post( 'wplc_remove_catalog_product', $post( array( '_wpnonce' => '' ) ) )['outcome'] );
		$this->assertSame( 'die', $this->run_admin_post( 'wplc_remove_catalog_product', $post( array( '_wpnonce' => 'wrong' ) ) )['outcome'] );
		$this->assertNotNull( CatalogStore::get( 'acme-forms-pro' ) );

		// Without the ticked confirmation: back to the screen, nothing removed, nothing logged.
		$unconfirmed = $post();
		unset( $unconfirmed['confirm_remove'] );
		$result = $this->run_admin_post( 'wplc_remove_catalog_product', $unconfirmed );
		$this->assertSame( 'redirect', $result['outcome'] );
		$this->assertStringContainsString( 'page=' . CatalogFileAdmin::PAGE, $result['location'] );
		$this->assertNotNull( CatalogStore::get( 'acme-forms-pro' ) );
		$this->assertCount( 0, $this->audit( 'catalog_product_removed' ) );
		ob_start();
		CatalogFileAdmin::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'tick the box', $html, 'The screen says why nothing happened.' );
		$this->assertStringContainsString( 'name="confirm_remove" value="1" required', $html, 'The confirmation is a required field of the form, not a script.' );
		$this->assertStringNotContainsString( 'data-wplc-confirm', $html );

		// Confirmed: removed and audited with the acting user.
		$result = $this->run_admin_post( 'wplc_remove_catalog_product', $post() );
		$this->assertSame( 'redirect', $result['outcome'] );
		$this->assertNull( CatalogStore::get( 'acme-forms-pro' ) );
		$rows = $this->audit( 'catalog_product_removed' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $admin, (string) $rows[0]['actor_user_id'] );
		$this->assertSame( 'acme-forms-pro', json_decode( (string) $rows[0]['before_json'], true )['product_key'] );
	}

	/**
	 * Removing a product from the catalog takes nothing away from what was sold.
	 */
	public function test_removing_a_product_leaves_plans_and_licenses_untouched(): void {
		global $wpdb;
		$tables  = Schema::table_names();
		$product = $this->create_license_product(
			array(
				'product_key'  => 'pass-captain-pro',
				'plan_key'     => 'single',
				'entitlements' => array( 'pass.waiting_room' => true, 'pass.write_api' => true ),
			)
		);
		$order   = $this->create_paid_order( array( array( $product, 1 ) ), self::factory()->user->create() );
		$license = $this->licenses_for_order( $order->get_id() )[0];
		$plan    = static function () use ( $wpdb, $tables, $product ): string {
			return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT entitlements_json FROM %i WHERE woocommerce_product_id = %d', $tables['plans'], $product->get_id() ) );
		};
		$granted = static function () use ( $wpdb, $tables, $license ): array {
			return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT entitlement_key, value_json, status FROM %i WHERE license_id = %d ORDER BY entitlement_key', $tables['entitlements'], (int) $license['id'] ), ARRAY_A );
		};
		$plan_before    = $plan();
		$granted_before = $granted();
		$this->assertStringContainsString( 'pass.waiting_room', $plan_before );
		$this->assertContains( 'pass.waiting_room', array_column( $granted_before, 'entitlement_key' ) );

		$this->assertTrue( CatalogStore::remove( 'pass-captain-pro', 1 ) );

		$this->assertSame( $plan_before, $plan(), 'The plan keeps its entitlements.' );
		$this->assertSame( $granted_before, $granted(), 'The license keeps its entitlements.' );
		$this->assertSame( 'active', $this->license( (int) $license['id'] )['status'] );
		// The product editor no longer offers the keys as tick boxes; it shows them in the JSON field, and saving keeps them.
		$stored = (array) json_decode( $plan_before, true );
		$split  = EntitlementCatalog::split( $stored );
		$this->assertNotContains( 'pass.waiting_room', $split['checked'] );
		$this->assertTrue( $split['advanced']['pass.waiting_room'] );
		$merged = EntitlementCatalog::merge( $split['checked'], $split['advanced'] );
		ksort( $stored );
		ksort( $merged );
		$this->assertSame( $stored, $merged );
		// The product key itself is no longer suggested, but the plan still sells.
		$this->assertArrayNotHasKey( 'pass-captain-pro', EntitlementCatalog::known_product_keys() );
		$again = $this->create_paid_order( array( array( wc_get_product( $product->get_id() ), 1 ) ), self::factory()->user->create() );
		$this->assertCount( 1, $this->licenses_for_order( $again->get_id() ), 'A plan of a removed catalog product still issues licenses.' );
	}

	/**
	 * A shipped catalog file as an older plugin version shipped it.
	 *
	 * @param string               $product_key Product key.
	 * @param array<string,string> $statuses    Entitlement key => status in the older file.
	 */
	private function import_older_shipped_file( string $product_key, array $statuses ): void {
		$data = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/catalogs/' . $product_key . '.json' ), true );
		foreach ( $data['entitlements'] as $index => $entitlement ) {
			if ( isset( $statuses[ $entitlement['key'] ] ) ) {
				$data['entitlements'][ $index ]['status'] = $statuses[ $entitlement['key'] ];
			}
		}
		$report = CatalogStore::import_json( (string) wp_json_encode( $data ), CatalogStore::SOURCE_BUNDLED );
		$this->assertSame( CatalogStore::RESULT_UPDATED, $report['result'] );
	}

	/**
	 * Pins what happens on an existing installation when a plugin update ships a catalog file in which
	 * an offered key became `planned` (owner decisions F1 and F4 of 30 Nov 2026: `pass.e_invoicing` and
	 * `affiliate.automated_payouts`, offered until captain-pro 0eeaf23, held back since 94a0cd0):
	 *
	 * 1. The update alone changes nothing. Schema step 24 ran once; no later step reads `catalogs/`.
	 *    The product editor keeps offering the held key and does not offer the released ones.
	 * 2. The catalog follows when the file is imported (admin screen, WP-CLI, release package).
	 * 3. Plans and licenses are never changed. A plan that stores the held key keeps selling it;
	 *    the product editor shows it in the JSON field instead of as a tick box.
	 */
	public function test_an_existing_installation_keeps_its_catalog_when_an_update_holds_a_key_back(): void {
		global $wpdb;
		$tables = Schema::table_names();

		// The installation as the previous plugin version left it.
		$this->import_older_shipped_file( 'pass-captain-pro', array( 'pass.e_invoicing' => 'available' ) );
		$this->import_older_shipped_file(
			'affiliate-captain-pro',
			array(
				'affiliate.automated_payouts' => 'available',
				'affiliate.leaderboard'       => 'planned',
				'affiliate.multi_tier'        => 'planned',
				'affiliate.multiple_programs' => 'planned',
			)
		);
		$this->assertSame( CatalogStore::SOURCE_BUNDLED, CatalogStore::get( 'pass-captain-pro' )['source'] );
		$product = $this->create_license_product(
			array(
				'product_key'  => 'pass-captain-pro',
				'plan_key'     => 'single',
				'entitlements' => array( 'pass.e_invoicing' => true, 'pass.waiting_room' => true ),
			)
		);
		$order   = $this->create_paid_order( array( array( $product, 1 ) ), self::factory()->user->create() );
		$license = $this->licenses_for_order( $order->get_id() )[0];
		$plan    = static function () use ( $wpdb, $tables, $product ): string {
			return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT entitlements_json FROM %i WHERE woocommerce_product_id = %d', $tables['plans'], $product->get_id() ) );
		};
		$granted = static function ( int $license_id ) use ( $wpdb, $tables ): array {
			return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT entitlement_key, value_json, status FROM %i WHERE license_id = %d ORDER BY entitlement_key', $tables['entitlements'], $license_id ), ARRAY_A );
		};
		$plan_before    = $plan();
		$granted_before = $granted( (int) $license['id'] );
		$this->assertContains( 'pass.e_invoicing', array_column( $granted_before, 'entitlement_key' ) );

		// 1. The plugin files are replaced. The schema is current, so no step runs, and step 24 is not among the pending ones.
		$catalog_before = get_option( CatalogStore::OPTION );
		$this->assertSame( Schema::VERSION, (string) get_option( Schema::VERSION_OPTION ) );
		$this->assertSame( array(), Schema::pending_step_versions( '24', Schema::VERSION, array( '24' ) ), 'Step 24 runs once per installation.' );
		$this->assertTrue( Schema::maybe_upgrade() );
		CatalogStore::reset_cache();
		$this->assertSame( $catalog_before, get_option( CatalogStore::OPTION ), 'The update does not read catalogs/ again.' );
		$this->assertContains( 'pass.e_invoicing', EntitlementCatalog::known_keys(), 'Still offered: the installation has the catalog of the earlier version.' );
		$this->assertContains( 'affiliate.automated_payouts', EntitlementCatalog::known_keys() );
		$this->assertNotContains( 'affiliate.leaderboard', EntitlementCatalog::known_keys(), 'Not offered yet although the shipped file releases it.' );

		// 2. The shipped files are imported by hand (what `wp wplc catalog import catalogs/<product-key>.json` does).
		$report = CatalogStore::import_json( (string) file_get_contents( dirname( __DIR__, 2 ) . '/catalogs/pass-captain-pro.json' ), CatalogStore::SOURCE_CLI, 1 );
		$this->assertSame( array( CatalogStore::RESULT_UPDATED, array(), array(), array( 'pass.e_invoicing' ) ), array( $report['result'], $report['added'], $report['removed'], $report['changed'] ) );
		$report = CatalogStore::import_json( (string) file_get_contents( dirname( __DIR__, 2 ) . '/catalogs/affiliate-captain-pro.json' ), CatalogStore::SOURCE_CLI, 1 );
		$this->assertSame( array( 'affiliate.automated_payouts', 'affiliate.leaderboard', 'affiliate.multi_tier', 'affiliate.multiple_programs' ), $report['changed'] );
		$known = EntitlementCatalog::known_keys();
		$this->assertSame( array(), array_intersect( array( 'pass.e_invoicing', 'affiliate.automated_payouts' ), $known ), 'The held keys are no longer offered.' );
		$this->assertCount( 3, array_intersect( array( 'affiliate.leaderboard', 'affiliate.multi_tier', 'affiliate.multiple_programs' ), $known ), 'The released keys are offered.' );
		$this->assertCount( 21, $known );

		// 3. Nothing that was sold changes.
		$this->assertSame( $plan_before, $plan(), 'The plan keeps the held key.' );
		$this->assertSame( $granted_before, $granted( (int) $license['id'] ), 'The license keeps the held key.' );
		$this->assertSame( 'active', $this->license( (int) $license['id'] )['status'] );
		$stored = (array) json_decode( $plan_before, true );
		$split  = EntitlementCatalog::split( $stored );
		$this->assertSame( array( 'pass.waiting_room' ), $split['checked'] );
		$this->assertTrue( $split['advanced']['pass.e_invoicing'], 'The product editor shows the held key in the JSON field.' );
		$merged = EntitlementCatalog::merge( $split['checked'], $split['advanced'] );
		ksort( $stored );
		ksort( $merged );
		$this->assertSame( $stored, $merged, 'Saving the product keeps the held key.' );
		// The plan keeps selling the held key until the shop owner takes it out of the JSON field.
		$again = $this->create_paid_order( array( array( wc_get_product( $product->get_id() ), 1 ) ), self::factory()->user->create() );
		$new   = $this->licenses_for_order( $again->get_id() );
		$this->assertCount( 1, $new );
		$this->assertContains( 'pass.e_invoicing', array_column( $granted( (int) $new[0]['id'] ), 'entitlement_key' ) );
	}
}
