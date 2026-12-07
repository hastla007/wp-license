<?php
/**
 * The catalog as data (T-150): migration from the former hard-coded lists, import in the admin and on the command line, audit.
 *
 * @package WPLC
 */

use WPLC\Admin\CatalogFileAdmin;
use WPLC\Admin\Diagnostics;
use WPLC\Catalog\BundledCatalogs;
use WPLC\Catalog\CatalogFile;
use WPLC\Catalog\CatalogStore;
use WPLC\Catalog\EntitlementCatalog;
use WPLC\Catalog\PlanKeyCheck;
use WPLC\Catalog\ProductEditor;
use WPLC\CLI\CatalogCommand;
use WPLC\Infrastructure\Database\Schema;

require_once dirname( __DIR__ ) . '/Catalog/LegacyCatalogFingerprint.php';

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
		$this->assertCount( 30, array_merge( ...array_values( EntitlementCatalog::planned() ) ) ); // Affiliate 6, Course 2, Pass 7, Voucher 6, Workflow 9 (captain-pro 08e1c7c).
		$this->assertSame( array( 'course.membership', 'course.commerce' ), array_column( EntitlementCatalog::planned()['course'], 'key' ), 'Course Captain Pro is held back as a whole: both keys reserved, none offered.' );
		$this->assertSame( array( 'planned', array( 'planned', 'planned' ) ), array( $products['course-captain-pro']['status'], array_column( $products['course-captain-pro']['entitlements'], 'status' ) ) );
		$this->assertArrayNotHasKey( 'held', $products['course-captain-pro'], 'The note of the build why the add-on is held back is not stored.' );

		// An installation on schema 23: no catalog yet. The step fills it and can run again.
		delete_option( CatalogStore::OPTION );
		CatalogStore::reset_cache();
		$this->assertSame( array(), EntitlementCatalog::known_keys() );
		$this->assertTrue( Schema::run_registered_step( '24' ) );
		$this->assertCount( 21, EntitlementCatalog::known_keys() );
		$before = get_option( CatalogStore::OPTION );
		$this->assertTrue( Schema::run_registered_step( '24' ), 'Step 24 is repeatable.' );
		$this->assertSame( $before, get_option( CatalogStore::OPTION ), 'A second run changes nothing, not even the import time.' );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s', Schema::table_names()['audit_log'], 'catalog' ) ), 'The upgrade step writes no audit entries; imports by people and later updates of the plugin do.' );
		// PROD-14: the step records what it read, so the request after the installation has nothing to import.
		$state = BundledCatalogs::state();
		$this->assertSame( array( WPLC_VERSION, BundledCatalogs::hash() ), array( $state['version'], $state['hash'] ) );
		$this->assertCount( 7, $state['products'] );
		$autoload = (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", BundledCatalogs::OPTION ) );
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto', 'auto-on' ), 'The record is read on every request and is autoloaded.' );
		BundledCatalogs::maybe_sync();
		$this->assertSame( $before, get_option( CatalogStore::OPTION ) );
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
		// AUD-17: counts with a singular and a plural form, and with localized digits.
		$this->assertSame( 'Product acme-x was added to the catalog with 1 entitlement.', CatalogFileAdmin::result_message( array( 'result' => CatalogStore::RESULT_CREATED, 'product_key' => 'acme-x', 'added' => array( 'acme.a' ) ) ) );
		$this->assertSame( 'Product acme-x was added to the catalog with 2 entitlements.', CatalogFileAdmin::result_message( array( 'result' => CatalogStore::RESULT_CREATED, 'product_key' => 'acme-x', 'added' => array( 'acme.a', 'acme.b' ) ) ) );
		$this->assertSame( 'Product acme-x was updated. Entitlements added: 1, removed: 0, changed: 2.', CatalogFileAdmin::result_message( array( 'result' => CatalogStore::RESULT_UPDATED, 'product_key' => 'acme-x', 'added' => array( 'acme.a' ), 'changed' => array( 'acme.b', 'acme.c' ) ) ) );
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
		// A file that is not there: said as that (a real WP-CLI session of 30 Nov 2026 read "could not be uploaded").
		$missing = CatalogCommand::run_import( '/nonexistent/wplc-catalog.json', false );
		$this->assertFalse( $missing['ok'] );
		$this->assertSame( 'file_not_found', $missing['errors'][0]['code'] );
		$this->assertSame( 'The file does not exist or cannot be read.', CatalogFileAdmin::error_message( $missing['errors'][0]['code'] ) );
		$this->assertSame( 'file_not_found', CatalogCommand::run_import( sys_get_temp_dir(), true )['errors'][0]['code'], 'A folder is not a file.' );
		$this->assertSame( 'The file could not be uploaded.', CatalogFileAdmin::error_message( 'upload_failed' ), 'The upload in the admin keeps its sentence.' );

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
	 * The record of an installation whose shipped files were read by an earlier plugin version.
	 *
	 * @param array<string,string> $products Product key => fingerprint read then.
	 */
	private function shipped_files_read_by_an_earlier_version( array $products = array() ): void {
		update_option(
			BundledCatalogs::OPTION,
			array(
				'version'    => '0.1.0',
				'hash'       => str_repeat( 'a', 64 ),
				'checked_at' => time(),
				'products'   => $products,
				'last'       => array(),
			)
		);
	}

	/**
	 * @return array<int,array<string,mixed>> Audit rows of an action about a product, oldest first.
	 */
	private function audit_of( string $action, string $product_key ): array {
		global $wpdb;
		$tables = Schema::table_names();

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE action = %s AND after_json LIKE %s ORDER BY id ASC', $tables['audit_log'], $action, '%' . $wpdb->esc_like( '"' . $product_key . '"' ) . '%' ), ARRAY_A );
	}

	/**
	 * PROD-14, owner decisions K1 to K3 of 30 Nov 2026. A plugin update ships catalog files in which an
	 * offered key became `planned` (decisions F1 and F4: `pass.e_invoicing` and `affiliate.automated_payouts`,
	 * offered until captain-pro 0eeaf23, held back since 94a0cd0) and three planned keys became available:
	 *
	 * 1. The update imports the shipped files again (K1), once, and records it in the audit log.
	 * 2. The import warns that an active plan grants a key that is held back now, naming plan and key (K2).
	 * 3. Plans and licenses are never changed. The plan keeps selling the held key (K3); the product
	 *    editor, the catalog screen and the diagnostics page say so.
	 */
	public function test_an_update_of_the_plugin_imports_the_shipped_files_again_and_warns_about_held_keys(): void {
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
		$this->shipped_files_read_by_an_earlier_version();
		$this->assertSame( CatalogStore::SOURCE_BUNDLED, CatalogStore::get( 'pass-captain-pro' )['source'] );
		$this->assertContains( 'pass.e_invoicing', EntitlementCatalog::known_keys() );
		$this->assertSame( 0, Diagnostics::metrics()['plans_with_held_back_entitlements'] );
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

		// 1. The plugin files are replaced. No schema step is pending; the first admin, cron or command-line request reads the folder.
		$this->assertSame( Schema::VERSION, (string) get_option( Schema::VERSION_OPTION ) );
		$this->assertSame( array(), Schema::pending_step_versions( '24', Schema::VERSION, array( '24' ) ), 'Step 24 runs once per installation.' );
		BundledCatalogs::maybe_sync();
		CatalogStore::reset_cache();
		$known = EntitlementCatalog::known_keys();
		$this->assertSame( array(), array_intersect( array( 'pass.e_invoicing', 'affiliate.automated_payouts' ), $known ), 'The held keys are no longer offered.' );
		$this->assertCount( 3, array_intersect( array( 'affiliate.leaderboard', 'affiliate.multi_tier', 'affiliate.multiple_programs' ), $known ), 'The released keys are offered.' );
		$this->assertCount( 21, $known );
		$this->assertSame( CatalogStore::SOURCE_BUNDLED, CatalogStore::get( 'pass-captain-pro' )['source'] );
		$state = BundledCatalogs::state();
		$this->assertSame( array( WPLC_VERSION, BundledCatalogs::hash() ), array( $state['version'], $state['hash'] ) );
		$this->assertSame( array( 'affiliate-captain-pro', 'pass-captain-pro' ), $state['last']['imported'] );
		$this->assertCount( 7, $state['products'] );

		$imported = $this->audit_of( 'catalog_file_imported', 'pass-captain-pro' );
		$this->assertCount( 1, $imported, 'The update records what it changed.' );
		$after = json_decode( (string) $imported[0]['after_json'], true );
		$this->assertSame( array( 'bundled', array( 'pass.e_invoicing' ) ), array( $after['source'], $after['changed'] ) );
		$after = json_decode( (string) $this->audit_of( 'catalog_file_imported', 'affiliate-captain-pro' )[0]['after_json'], true );
		$this->assertSame( array( 'affiliate.automated_payouts', 'affiliate.leaderboard', 'affiliate.multi_tier', 'affiliate.multiple_programs' ), $after['changed'] );
		$this->assertCount( 0, $this->audit_of( 'catalog_file_imported', 'form-captain-pro' ), 'An unchanged product writes nothing.' );

		// 2. The warning: plan and key, in the audit log with its own action.
		$warned = $this->audit_of( 'catalog_keys_planned_in_use', 'pass-captain-pro' );
		$this->assertCount( 1, $warned );
		$after = json_decode( (string) $warned[0]['after_json'], true );
		$this->assertSame( array( 'pass.e_invoicing' ), $after['keys'] );
		$this->assertSame( array( 'single', $product->get_id(), array( 'pass.e_invoicing' ) ), array( $after['plans'][0]['plan_key'], $after['plans'][0]['product_id'], $after['plans'][0]['keys'] ) );
		$this->assertSame( 'bundled', $after['source'] );
		$this->assertCount( 0, $this->audit_of( 'catalog_keys_planned_in_use', 'affiliate-captain-pro' ), 'No plan grants the held Affiliate key.' );
		$this->assertCount( 0, $this->audit_of( 'catalog_keys_removed_in_use', 'pass-captain-pro' ) );

		// Once: the next requests read one option and no file; a day later the folder is compared and nothing is imported.
		$audit_rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tables['audit_log'] ) );
		$catalog    = get_option( CatalogStore::OPTION );
		BundledCatalogs::maybe_sync();
		$this->assertSame( $state, BundledCatalogs::state() );
		update_option( BundledCatalogs::OPTION, array( 'checked_at' => time() - 2 * DAY_IN_SECONDS ) + $state );
		BundledCatalogs::maybe_sync();
		$this->assertGreaterThan( time() - 60, BundledCatalogs::state()['checked_at'] );
		$this->assertSame( BundledCatalogs::STATUS_SYNCED, BundledCatalogs::sync( null, array(), 0, true )['status'], 'Reading by hand.' );
		$this->assertSame( $catalog, get_option( CatalogStore::OPTION ) );
		$this->assertSame( $audit_rows, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tables['audit_log'] ) ), 'Idempotent: no second import, no second audit entry.' );

		// 3. Nothing that was sold changes, and the plan keeps selling the held key.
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
		$again = $this->create_paid_order( array( array( wc_get_product( $product->get_id() ), 1 ) ), self::factory()->user->create() );
		$new   = $this->licenses_for_order( $again->get_id() );
		$this->assertCount( 1, $new, 'No hard block: the plan still sells.' );
		$this->assertContains( 'pass.e_invoicing', array_column( $granted( (int) $new[0]['id'] ), 'entitlement_key' ) );

		// The warning stays visible while the plan grants the key: product editor, catalog screen, diagnostics, health alert.
		$held = PlanKeyCheck::plans_with_held_back_keys();
		$this->assertCount( 1, $held );
		$this->assertSame( array( 'single', 'pass-captain-pro', array( 'pass.e_invoicing' ) ), array( $held[0]['plan_key'], $held[0]['product_key'], $held[0]['keys'] ) );
		$this->assertSame( 1, Diagnostics::metrics()['plans_with_held_back_entitlements'] );
		$alerts = array();
		$listen = static function ( $metric, $value, $threshold, $url ) use ( &$alerts ): void {
			$alerts[ $metric ] = array( $value, $url );
		};
		add_action( 'wplc/health_alert', $listen, 10, 4 );
		Diagnostics::emit_alerts();
		remove_action( 'wplc/health_alert', $listen, 10 );
		$this->assertSame( 1, $alerts['plans_with_held_back_entitlements'][0] ?? null );
		$this->assertStringContainsString( 'page=' . CatalogFileAdmin::PAGE, $alerts['plans_with_held_back_entitlements'][1] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		CatalogFileAdmin::render();
		$screen = (string) ob_get_clean();
		$this->assertStringContainsString( 'wplc-held-back-plans', $screen );
		$this->assertStringContainsString( 'single (pass-captain-pro, #' . $product->get_id() . ')', $screen );
		$this->assertStringContainsString( '<code>pass.e_invoicing</code>', $screen );
		$this->assertStringContainsString( 'Read the shipped catalog files now', $screen );

		require_once WC()->plugin_path() . '/includes/admin/wc-meta-box-functions.php';
		$GLOBALS['post'] = get_post( $product->get_id() );
		ob_start();
		ProductEditor::render_product_fields();
		$editor = (string) ob_get_clean();
		$this->assertStringContainsString( 'wplc-held-back-entitlements', $editor );
		$this->assertMatchesRegularExpression( '/Held back, not available yet:.*<code>pass\.e_invoicing<\/code>/s', $editor );
		$this->assertStringNotContainsString( 'value="pass.e_invoicing"', $editor, 'Not a tick box: a new plan cannot tick it.' );

		// The shop owner takes the key off the plan: the warnings end.
		$wpdb->update( $tables['plans'], array( 'entitlements_json' => '{"pass.waiting_room":true}' ), array( 'woocommerce_product_id' => $product->get_id() ) );
		$this->assertSame( array(), PlanKeyCheck::plans_with_held_back_keys() );
		$this->assertSame( 0, Diagnostics::metrics()['plans_with_held_back_entitlements'] );
		$this->assertSame( $granted_before, $granted( (int) $license['id'] ), 'Licenses already issued keep the key.' );
	}

	/**
	 * K1, precedence: a shipped file never replaces what a release package, an upload or the command line
	 * imported, a removed product stays removed, an older plugin version does not turn the catalog back,
	 * and a package without the folder (PROD-13) changes nothing.
	 */
	/**
	 * K1 on an existing installation, with the catalog file of Course Captain Pro from the captain-pro
	 * build 08e1c7c (30 Nov 2026): the product was shipped as an empty planned entry before, and
	 * installations older than that have no such product at all.
	 */
	public function test_an_update_brings_the_course_catalog_to_an_existing_installation_once(): void {
		global $wpdb;
		$audit_rows = static function () use ( $wpdb ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE action = %s AND after_json LIKE %s', Schema::table_names()['audit_log'], 'catalog_file_imported', '%"course-captain-pro"%' ) );
		};
		$shipped    = CatalogFile::parse( (string) file_get_contents( dirname( __DIR__, 2 ) . '/catalogs/course-captain-pro.json' ) )['catalog'];
		$this->assertSame( array( 'course.membership', 'course.commerce' ), array_column( $shipped['entitlements'], 'key' ) );

		// 1. The installation has the earlier shipped file: the product without any key (rule 2: it follows the shipped file).
		$earlier                 = $shipped;
		$earlier['entitlements'] = array();
		$this->assertSame( CatalogStore::RESULT_UPDATED, CatalogStore::import( $earlier, CatalogStore::SOURCE_BUNDLED )['result'] );
		$this->shipped_files_read_by_an_earlier_version( array( 'course-captain-pro' => CatalogFile::fingerprint( $earlier ) ) );
		BundledCatalogs::maybe_sync();
		CatalogStore::reset_cache();
		$this->assertSame( array( 'course-captain-pro' ), BundledCatalogs::state()['last']['imported'] );
		$this->assertCount( 2, CatalogStore::get( 'course-captain-pro' )['entitlements'] );
		$this->assertSame( 1, $audit_rows() );
		$after = json_decode( (string) $this->audit_of( 'catalog_file_imported', 'course-captain-pro' )[0]['after_json'], true );
		$this->assertSame( array( 'bundled', array( 'course.membership', 'course.commerce' ), array() ), array( $after['source'], $after['added'], $after['removed'] ) );
		$this->assertSame( array(), BundledCatalogs::notice(), 'No plan grants a course key: no notice.' );
		$this->assertNotContains( 'course.membership', EntitlementCatalog::known_keys(), 'Reserved, not offered.' );
		$this->assertArrayNotHasKey( 'course-captain-pro', EntitlementCatalog::known_product_keys() );

		// 2. The installation never had the product (it is missing in the catalog and no shipped file of it was read): imported once (rule 3).
		$this->assertTrue( CatalogStore::remove( 'course-captain-pro', 1 ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE action IN ( %s, %s )', Schema::table_names()['audit_log'], 'catalog_file_imported', 'catalog_product_removed' ) );
		$this->shipped_files_read_by_an_earlier_version( array_diff_key( BundledCatalogs::state()['products'], array( 'course-captain-pro' => true ) ) );
		CatalogStore::reset_cache();
		$this->assertNull( CatalogStore::get( 'course-captain-pro' ) );
		BundledCatalogs::maybe_sync();
		CatalogStore::reset_cache();
		$stored = CatalogStore::get( 'course-captain-pro' );
		$this->assertSame( array( CatalogStore::SOURCE_BUNDLED, 'planned', 2 ), array( $stored['source'], $stored['status'], count( $stored['entitlements'] ) ) );
		$this->assertSame( array( 'course-captain-pro' ), BundledCatalogs::state()['last']['imported'] );
		$this->assertSame( 1, $audit_rows() );
		$this->assertSame( CatalogFile::fingerprint( $shipped ), BundledCatalogs::state()['products']['course-captain-pro'] );

		// Once: the next requests, the next day and the next version import nothing more.
		$catalog = get_option( CatalogStore::OPTION );
		BundledCatalogs::maybe_sync();
		update_option( BundledCatalogs::OPTION, array( 'checked_at' => time() - 2 * DAY_IN_SECONDS ) + BundledCatalogs::state() );
		BundledCatalogs::maybe_sync();
		update_option( BundledCatalogs::OPTION, array( 'version' => '0.1.9', 'checked_at' => time() - 2 * DAY_IN_SECONDS ) + BundledCatalogs::state() );
		BundledCatalogs::maybe_sync();
		$this->assertSame( $catalog, get_option( CatalogStore::OPTION ) );
		$this->assertSame( 1, $audit_rows() );

		// 3. Removed by the shop owner after it was read: it stays removed with the next update.
		$this->assertTrue( CatalogStore::remove( 'course-captain-pro', 1 ) );
		update_option( BundledCatalogs::OPTION, array( 'version' => '0.1.0', 'hash' => str_repeat( 'a', 64 ) ) + BundledCatalogs::state() );
		CatalogStore::reset_cache();
		BundledCatalogs::maybe_sync();
		CatalogStore::reset_cache();
		$this->assertNull( CatalogStore::get( 'course-captain-pro' ) );
		$this->assertSame( 1, $audit_rows() );
	}

	/**
	 * The notice as the current user sees it on a screen.
	 *
	 * @param string $screen Screen ID.
	 * @return string
	 */
	private function held_notice_on( string $screen ): string {
		set_current_screen( $screen );
		ob_start();
		\WPLC\Admin\BundledCatalogNotice::render();

		return (string) ob_get_clean();
	}

	/**
	 * An installation of the previous version with one plan that grants `pass.e_invoicing`, then the update.
	 *
	 * @return WC_Product The shop product of the plan.
	 */
	private function update_that_holds_back_what_a_plan_grants(): WC_Product {
		$this->import_older_shipped_file( 'pass-captain-pro', array( 'pass.e_invoicing' => 'available' ) );
		$this->shipped_files_read_by_an_earlier_version();
		$product = $this->create_license_product(
			array(
				'product_key'  => 'pass-captain-pro',
				'plan_key'     => 'single',
				'entitlements' => array( 'pass.e_invoicing' => true, 'pass.waiting_room' => true ),
			)
		);
		$this->assertSame( array(), BundledCatalogs::notice() );
		BundledCatalogs::maybe_sync();
		CatalogStore::reset_cache();

		return $product;
	}

	/**
	 * Proposal 5 of the check of 30 Nov 2026: after an update imported the shipped files and holds back
	 * what an active plan grants, the users who manage the catalog are told once.
	 */
	public function test_an_automatic_import_that_holds_back_what_a_plan_grants_leaves_a_one_time_notice(): void {
		global $wpdb;

		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$second  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$product = $this->update_that_holds_back_what_a_plan_grants();

		$notice = BundledCatalogs::notice();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $notice['id'] );
		$this->assertSame( WPLC_VERSION, $notice['version'] );
		$this->assertSame( array(), $notice['dismissed'] );
		$this->assertCount( 1, $notice['plans'] );
		$this->assertSame( array( 'pass-captain-pro', 'single', $product->get_id(), array( 'pass.e_invoicing' ) ), array( $notice['plans'][0]['product_key'], $notice['plans'][0]['plan_key'], $notice['plans'][0]['product_id'], $notice['plans'][0]['keys'] ) );
		$this->assertSame( 'yes', $wpdb->get_var( $wpdb->prepare( "SELECT IF( autoload IN ( 'yes', 'on', 'auto', 'auto-on' ), 'yes', autoload ) FROM {$wpdb->options} WHERE option_name = %s", BundledCatalogs::OPTION ) ), 'Part of the record every request loads anyway.' );

		// Who sees it, and where.
		wp_set_current_user( $admin );
		$html = $this->held_notice_on( 'dashboard' );
		$this->assertStringContainsString( 'class="notice notice-warning wplc-held-notice"', $html );
		$this->assertStringContainsString( 'an update holds back entitlements that your plans sell', $html );
		$this->assertStringContainsString( 'were imported automatically on ', $html );
		$this->assertStringContainsString( '(plugin version ' . WPLC_VERSION . ')', $html );
		$this->assertStringContainsString( esc_html( PlanKeyCheck::plan_label( $notice['plans'][0] ) ), $html, 'The plan by name.' );
		$this->assertStringContainsString( 'post=' . $product->get_id(), $html, 'With a link to its product.' );
		$this->assertStringContainsString( '<code>pass.e_invoicing</code>', $html, 'The key.' );
		$this->assertStringNotContainsString( 'pass.waiting_room', $html, 'Not the keys that are available.' );
		$this->assertStringContainsString( 'admin.php?page=' . CatalogFileAdmin::PAGE . '"', $html, 'The link to the catalog files.' );
		$this->assertStringContainsString( 'name="action" value="wplc_dismiss_held_notice"', $html );
		$this->assertStringContainsString( 'name="notice" value="' . $notice['id'] . '"', $html );
		$this->assertStringContainsString( 'Dismiss this notice', $html );
		foreach ( array( 'plugins', 'update-core', 'edit-product', 'product', 'woocommerce_page_' . CatalogFileAdmin::PAGE ) as $screen ) {
			$this->assertNotSame( '', $this->held_notice_on( $screen ), $screen );
		}
		$this->assertSame( '', $this->held_notice_on( 'edit-post' ), 'Not on screens that have nothing to do with it.' );
		wp_set_current_user( $editor );
		$this->assertSame( '', $this->held_notice_on( 'dashboard' ), 'Only for users who can manage the catalog.' );
		wp_set_current_user( 0 );
		$this->assertSame( '', $this->held_notice_on( 'dashboard' ) );

		// Dismissed per user, with the form of the notice.
		wp_set_current_user( $editor );
		$this->assertSame( 'die', $this->run_admin_post( 'wplc_dismiss_held_notice', array( 'notice' => $notice['id'], '_wpnonce' => wp_create_nonce( 'wplc_dismiss_held_notice' ) ) )['outcome'] );
		wp_set_current_user( $admin );
		$this->assertSame( 'die', $this->run_admin_post( 'wplc_dismiss_held_notice', array( 'notice' => $notice['id'], '_wpnonce' => 'wrong' ) )['outcome'] );
		$this->assertSame( 'redirect', $this->run_admin_post( 'wplc_dismiss_held_notice', array( 'notice' => 'someotherimport00', '_wpnonce' => wp_create_nonce( 'wplc_dismiss_held_notice' ) ) )['outcome'] );
		$this->assertSame( array(), BundledCatalogs::notice()['dismissed'], 'Only the notice the user saw can be dismissed.' );
		$this->assertNotSame( '', $this->held_notice_on( 'dashboard' ) );
		$this->assertSame( 'redirect', $this->run_admin_post( 'wplc_dismiss_held_notice', array( 'notice' => $notice['id'], '_wpnonce' => wp_create_nonce( 'wplc_dismiss_held_notice' ) ) )['outcome'] );
		$this->assertSame( array( $admin ), BundledCatalogs::notice()['dismissed'] );
		$this->assertSame( '', $this->held_notice_on( 'dashboard' ) );
		wp_set_current_user( $second );
		$this->assertNotSame( '', $this->held_notice_on( 'dashboard' ), 'Another user has not read it yet.' );

		// Not repeated for the same import: later comparisons, a day later, the button and the command line keep the notice and the dismissal.
		$state               = BundledCatalogs::state();
		$state['checked_at'] = time() - 2 * DAY_IN_SECONDS;
		update_option( BundledCatalogs::OPTION, $state );
		BundledCatalogs::maybe_sync();
		BundledCatalogs::sync( null, array(), $admin, true );
		BundledCatalogs::sync( null, array( 'pass-captain-pro' ), $admin, true );
		$this->assertSame( array( $notice['id'], array( $admin ) ), array( BundledCatalogs::notice()['id'], BundledCatalogs::notice()['dismissed'] ) );
		wp_set_current_user( $admin );
		$this->assertSame( '', $this->held_notice_on( 'dashboard' ) );

		// The plan stops selling the key: nothing is held in use any more, so nobody is told.
		$wpdb->update( Schema::table_names()['plans'], array( 'entitlements_json' => (string) wp_json_encode( array( 'pass.waiting_room' => true ) ) ), array( 'woocommerce_product_id' => $product->get_id() ) );
		wp_set_current_user( $second );
		$this->assertSame( '', $this->held_notice_on( 'dashboard' ) );
	}

	public function test_no_notice_when_nothing_is_held_in_use_or_when_somebody_started_the_import(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		// The update holds a key back, but no plan grants it.
		$this->import_older_shipped_file( 'pass-captain-pro', array( 'pass.e_invoicing' => 'available' ) );
		$this->shipped_files_read_by_an_earlier_version();
		BundledCatalogs::maybe_sync();
		CatalogStore::reset_cache();
		$this->assertSame( array( 'pass-captain-pro' ), BundledCatalogs::state()['last']['imported'] );
		$this->assertSame( array(), BundledCatalogs::notice() );
		$this->assertSame( '', $this->held_notice_on( 'dashboard' ) );

		// A plan grants it, and the import is started with the button or on the command line: the result is shown there.
		$this->create_license_product(
			array(
				'product_key'  => 'pass-captain-pro',
				'plan_key'     => 'single',
				'entitlements' => array( 'pass.e_invoicing' => true ),
			)
		);
		$this->import_older_shipped_file( 'pass-captain-pro', array( 'pass.e_invoicing' => 'available' ) );
		$sync = BundledCatalogs::sync( null, array(), $admin, true );
		$this->assertSame( array( 'pass.e_invoicing' ), $sync['reports']['pass-captain-pro']['planned_in_use'] );
		$this->assertSame( array(), BundledCatalogs::notice() );
		$this->assertSame( '', $this->held_notice_on( 'dashboard' ) );

		// A later automatic import with such a plan is a new notice, also for a user who dismissed an earlier one.
		$this->import_older_shipped_file( 'pass-captain-pro', array( 'pass.e_invoicing' => 'available' ) );
		$this->shipped_files_read_by_an_earlier_version();
		BundledCatalogs::maybe_sync();
		$first = BundledCatalogs::notice();
		$this->assertNotSame( array(), $first );
		$this->assertTrue( BundledCatalogs::dismiss_notice( $admin, $first['id'] ) );
		$this->assertSame( '', $this->held_notice_on( 'dashboard' ) );
		$this->import_older_shipped_file( 'pass-captain-pro', array( 'pass.e_invoicing' => 'available' ) );
		$state = array( 'version' => '0.1.0', 'hash' => str_repeat( 'b', 64 ) ) + BundledCatalogs::state();
		update_option( BundledCatalogs::OPTION, $state );
		BundledCatalogs::maybe_sync();
		CatalogStore::reset_cache();
		$second = BundledCatalogs::notice();
		$this->assertNotSame( $first['id'], $second['id'] );
		$this->assertSame( array(), $second['dismissed'] );
		$this->assertStringContainsString( '<code>pass.e_invoicing</code>', $this->held_notice_on( 'dashboard' ) );
	}

	public function test_shipped_files_never_replace_another_source_and_respect_a_removal(): void {
		$file = static function ( string $product_key ): string {
			return (string) file_get_contents( dirname( __DIR__, 2 ) . '/catalogs/' . $product_key . '.json' );
		};
		// Pass: imported by hand, with fewer keys than the shipped file. Form: from a release package, same content as shipped.
		$own                 = CatalogFile::parse( $file( 'pass-captain-pro' ) )['catalog'];
		$own['entitlements'] = array_slice( $own['entitlements'], 0, 2 );
		CatalogStore::import( $own, CatalogStore::SOURCE_CLI, 1 );
		CatalogStore::import_json( $file( 'form-captain-pro' ), CatalogStore::SOURCE_RELEASE );
		// Review: removed by the shop owner after the shipped file was read. Voucher: an older shipped copy.
		$this->assertTrue( CatalogStore::remove( 'review-captain-pro', 1 ) );
		$this->import_older_shipped_file( 'voucher-captain-pro', array( 'voucher.white_label' => 'available' ) );
		$this->shipped_files_read_by_an_earlier_version( array( 'review-captain-pro' => 'read-before' ) );

		$sync = BundledCatalogs::sync();
		$this->assertSame( BundledCatalogs::STATUS_SYNCED, $sync['status'] );
		$this->assertSame( array( 'voucher-captain-pro' ), $sync['imported'], 'Only the product that follows the shipped files.' );
		$this->assertSame(
			array(
				'form-captain-pro'   => 'release',
				'pass-captain-pro'   => 'cli',
				'review-captain-pro' => 'removed',
			),
			$sync['kept']
		);
		$this->assertCount( 2, CatalogStore::get( 'pass-captain-pro' )['entitlements'] );
		$this->assertSame( CatalogStore::SOURCE_RELEASE, CatalogStore::get( 'form-captain-pro' )['source'] );
		$this->assertNull( CatalogStore::get( 'review-captain-pro' ) );
		$lines = implode( "\n", CatalogFileAdmin::bundled_lines( $sync ) );
		$this->assertSame( array( 'pass-captain-pro' ), $sync['differs'] );
		$this->assertStringContainsString( 'Product pass-captain-pro was kept as it is although its shipped file differs: its catalog came from another source (command line), and a shipped file never replaces such a product. To follow the shipped file again: wp wplc catalog sync --adopt=pass-captain-pro', $lines );
		$this->assertStringContainsString( 'Product form-captain-pro was not touched: its catalog came from another source (release package).', $lines, 'The same content as the shipped file: as before.' );
		$this->assertStringContainsString( 'Product review-captain-pro was not imported: it was removed from the catalog on this site.', $lines );
		$this->assertStringContainsString( 'Product voucher-captain-pro was updated', $lines );

		// The command line hands two products back to the shipped files.
		$sync = BundledCatalogs::sync( null, array( 'pass-captain-pro', 'review-captain-pro' ), 1 );
		$this->assertSame( array( 'pass-captain-pro', 'review-captain-pro' ), $sync['imported'] );
		$this->assertSame( CatalogStore::SOURCE_BUNDLED, CatalogStore::get( 'pass-captain-pro' )['source'] );
		$this->assertGreaterThan( 2, count( CatalogStore::get( 'pass-captain-pro' )['entitlements'] ) );
		$this->assertNotNull( CatalogStore::get( 'review-captain-pro' ) );
		$this->assertSame( array( 'form-captain-pro' => 'release' ), $sync['kept'] );

		// A rollback to an older plugin version: the folder of the older version is not imported.
		$this->import_older_shipped_file( 'voucher-captain-pro', array( 'voucher.white_label' => 'available' ) );
		$before = get_option( CatalogStore::OPTION );
		update_option( BundledCatalogs::OPTION, array( 'version' => '99.0.0', 'hash' => 'other' ) + BundledCatalogs::state() );
		$this->assertSame( BundledCatalogs::STATUS_DOWNGRADED, BundledCatalogs::sync()['status'] );
		BundledCatalogs::maybe_sync();
		$this->assertSame( $before, get_option( CatalogStore::OPTION ) );
		$this->assertSame( '99.0.0', BundledCatalogs::state()['version'] );

		// The package for buyers of the server has no folder: nothing is imported, and the record says so.
		$this->shipped_files_read_by_an_earlier_version();
		$missing = sys_get_temp_dir() . '/wplc-no-catalogs-' . bin2hex( random_bytes( 4 ) );
		$sync    = BundledCatalogs::sync( $missing );
		$this->assertSame( array( BundledCatalogs::STATUS_NO_FILES, array(), array() ), array( $sync['status'], $sync['imported'], $sync['failed'] ) );
		$this->assertSame( $before, get_option( CatalogStore::OPTION ) );
		$this->assertSame( array( WPLC_VERSION, BundledCatalogs::NO_FILES ), array( BundledCatalogs::state()['version'], BundledCatalogs::state()['hash'] ) );
		$this->assertSame( array( 'This package ships no catalog files. Nothing was imported.' ), CatalogFileAdmin::bundled_lines( $sync ) );
	}

	/**
	 * Everything `wp wplc catalog sync` could change, as one value.
	 *
	 * @return array<string,mixed>
	 */
	private function sync_fingerprint(): array {
		global $wpdb;
		$tables = Schema::table_names();
		$raw    = static function ( string $option ) use ( $wpdb ) {
			return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
		};

		return array(
			'catalog' => $raw( CatalogStore::OPTION ),
			'record'  => $raw( BundledCatalogs::OPTION ),
			'audit'   => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tables['audit_log'] ) ),
			'plans'   => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $tables['plans'] ), ARRAY_A ),
		);
	}

	/**
	 * Proposal 1 of the check of 30 Nov 2026: `wp wplc catalog sync --dry-run` says per product what
	 * would happen and changes nothing, also with `--adopt`.
	 */
	public function test_the_dry_run_of_sync_says_per_product_what_would_happen_and_changes_nothing(): void {
		$file = static function ( string $product_key ): string {
			return (string) file_get_contents( dirname( __DIR__, 2 ) . '/catalogs/' . $product_key . '.json' );
		};
		// Pass: imported by hand with fewer keys. Form: from a release package, same content. Review: removed.
		// Voucher: an older shipped copy. Affiliate: an older shipped copy, and a plan grants a key the new file holds back.
		$own                 = CatalogFile::parse( $file( 'pass-captain-pro' ) )['catalog'];
		$own['entitlements'] = array_slice( $own['entitlements'], 0, 2 );
		CatalogStore::import( $own, CatalogStore::SOURCE_CLI, 1 );
		CatalogStore::import_json( $file( 'form-captain-pro' ), CatalogStore::SOURCE_RELEASE );
		$this->assertTrue( CatalogStore::remove( 'review-captain-pro', 1 ) );
		$this->import_older_shipped_file( 'voucher-captain-pro', array( 'voucher.white_label' => 'available' ) );
		$this->import_older_shipped_file( 'affiliate-captain-pro', array( 'affiliate.automated_payouts' => 'available' ) );
		$product = $this->create_license_product(
			array(
				'product_key'  => 'affiliate-captain-pro',
				'plan_key'     => 'business',
				'entitlements' => array( 'affiliate.automated_payouts' => true ),
			)
		);
		$this->shipped_files_read_by_an_earlier_version( array( 'review-captain-pro' => 'read-before' ) );
		CatalogStore::reset_cache();
		$before = $this->sync_fingerprint();

		$report = CatalogCommand::sync_report( array(), true, 1 );
		$this->assertSame( $before, $this->sync_fingerprint(), 'Nothing is written: not the catalog, not the record, not the audit log, no plan.' );
		$this->assertSame( array( 'success', 'Dry run: nothing was changed.' ), array( $report['ending'], $report['message'] ) );
		$lines = $report['lines'];
		$this->assertCount( 7, $lines, 'One line per shipped product.' );
		$text = implode( "\n", $lines );
		$this->assertStringContainsString( 'Product voucher-captain-pro: would be imported (entitlements added: 0, removed: 0, changed: 1).', $text );
		$this->assertStringContainsString( 'Product affiliate-captain-pro: would be imported (entitlements added: 0, removed: 0, changed: 1). Warning: active plans grant entitlements that are held back (planned, not available yet): affiliate.automated_payouts.', $text );
		$this->assertStringContainsString( 'Plans: business (affiliate-captain-pro, #' . $product->get_id() . ').', $text, 'The held key in use, with its plan.' );
		$this->assertStringContainsString( 'Product workflow-captain-pro: unchanged. The catalog already has the content of the shipped file.', $text );
		$this->assertStringContainsString( 'Product pass-captain-pro: would be skipped because of its origin (command line), although the shipped file differs from it.', $text );
		$this->assertStringContainsString( 'Product form-captain-pro: would be skipped because of its origin (release package). The shipped file has the same content.', $text );
		$this->assertStringContainsString( 'Product review-captain-pro: would be skipped. It was removed from the catalog on this site.', $text );

		// The preview says what the real run then does.
		$preview = BundledCatalogs::preview();
		$this->assertSame( BundledCatalogs::STATUS_PREVIEW, $preview['status'] );
		$this->assertSame( array( 'affiliate-captain-pro', 'voucher-captain-pro' ), $preview['imported'] );
		$this->assertSame( array( 'form-captain-pro' => 'release', 'pass-captain-pro' => 'cli', 'review-captain-pro' => 'removed' ), $preview['kept'] );
		$this->assertSame( array( 'pass-captain-pro' ), $preview['differs'] );

		// With --adopt: the named products would be handed back; still nothing is written.
		$report = CatalogCommand::sync_report( array( 'pass-captain-pro', 'review-captain-pro' ), true, 1 );
		$this->assertSame( $before, $this->sync_fingerprint() );
		$text = implode( "\n", $report['lines'] );
		$this->assertMatchesRegularExpression( '/Product pass-captain-pro: would be imported \(entitlements added: \d+, removed: 0, changed: \d+\)\./', $text );
		$this->assertMatchesRegularExpression( '/Product review-captain-pro: would be imported \(new in the catalog, \d+ entitlements\)\./', $text );
		$this->assertStringContainsString( 'Product form-captain-pro: would be skipped because of its origin (release package).', $text );
		$this->assertSame( 'success', $report['ending'] );

		// A key of --adopt that no shipped file defines is an error in a dry run, too.
		$report = CatalogCommand::sync_report( array( 'pass-captian-pro' ), true, 1 );
		$this->assertSame( array( 'error', 'No shipped catalog file defines: pass-captian-pro. Nothing was changed.' ), array( $report['ending'], $report['message'] ) );
		$this->assertSame( $before, $this->sync_fingerprint() );

		// Then the real run does exactly that.
		$real = CatalogCommand::sync_report( array(), false, 1 );
		$this->assertSame( array( 'success', 'The catalog files shipped with the plugin were read.' ), array( $real['ending'], $real['message'] ) );
		$this->assertNotSame( $before['catalog'], $this->sync_fingerprint()['catalog'] );
		$this->assertStringContainsString( 'Product voucher-captain-pro was updated', implode( "\n", $real['lines'] ) );
		$this->assertSame( array(), BundledCatalogs::notice(), 'The command line shows its result itself: no notice in the admin.' );

		// A second look: nothing left to import, but the catalog does not match the files, and the message says so.
		$again = CatalogCommand::sync_report( array(), false, 1 );
		$text  = implode( "\n", $again['lines'] );
		$this->assertStringNotContainsString( 'already matches', $text );
		$this->assertStringContainsString( 'No shipped file was imported. Nothing was changed.', $text );
		$this->assertStringContainsString( 'Product pass-captain-pro was kept as it is although its shipped file differs', $text );
		$dry = CatalogCommand::sync_report( array(), true, 1 );
		$this->assertStringContainsString( 'Product affiliate-captain-pro: unchanged. The catalog already has the content of the shipped file. Warning: active plans grant entitlements that are held back', implode( "\n", $dry['lines'] ), 'Held keys in use are named for an unchanged product, too.' );

		// Everything handed back: now it matches, and only then the message says so.
		CatalogCommand::sync_report( array( 'pass-captain-pro', 'review-captain-pro', 'form-captain-pro' ), false, 1 );
		$this->assertSame( array( 'The catalog already matches the shipped files. Nothing was changed.' ), CatalogCommand::sync_report( array(), false, 1 )['lines'] );
	}

	/**
	 * After a rollback (the folder was last read by a newer version) `wp wplc catalog sync` ended with
	 * "Success: The catalog files shipped with the plugin were read." although nothing was read.
	 */
	public function test_sync_after_a_rollback_ends_with_a_warning_that_names_the_reason(): void {
		update_option( BundledCatalogs::OPTION, array( 'version' => '99.0.0', 'hash' => 'other' ) + BundledCatalogs::state() );
		$before = $this->sync_fingerprint();
		$reason = 'The shipped catalog files were last read by a newer version of the plugin. Nothing was imported.';

		$dry = CatalogCommand::sync_report( array(), true, 1 );
		$this->assertSame( array( array(), 'warning', $reason ), array( $dry['lines'], $dry['ending'], $dry['message'] ) );
		$this->assertSame( $before, $this->sync_fingerprint() );
		$dry = CatalogCommand::sync_report( array( 'pass-captain-pro' ), true, 1 );
		$this->assertSame( array( 'warning', $reason ), array( $dry['ending'], $dry['message'] ), 'Not with --adopt either.' );

		$real = CatalogCommand::sync_report( array( 'pass-captain-pro' ), false, 1 );
		$this->assertSame( array( array(), 'warning', $reason ), array( $real['lines'], $real['ending'], $real['message'] ) );
		$this->assertSame( $before['catalog'], $this->sync_fingerprint()['catalog'] );
		$this->assertSame( '99.0.0', BundledCatalogs::state()['version'] );

		// A package without the folder: nothing was read either, and the preview writes no record.
		$this->shipped_files_read_by_an_earlier_version();
		$record  = get_option( BundledCatalogs::OPTION );
		$preview = BundledCatalogs::preview( sys_get_temp_dir() . '/wplc-no-catalogs-' . bin2hex( random_bytes( 4 ) ) );
		$this->assertSame( BundledCatalogs::STATUS_NO_FILES, $preview['status'] );
		$this->assertSame( array( 'This package ships no catalog files. Nothing was imported.' ), CatalogFileAdmin::preview_lines( $preview ) );
		$this->assertSame( $record, get_option( BundledCatalogs::OPTION ) );
	}

	/**
	 * Several first requests after an update (found in a parallel run on a real site, 30 Nov 2026):
	 * one request imports, and a request that arrives while it works does nothing. The lock is a named
	 * lock of the database server; the row written with add_option() before was not exclusive.
	 */
	public function test_a_request_leaves_the_shipped_files_to_the_request_that_holds_the_lock(): void {
		global $wpdb;
		$this->import_older_shipped_file( 'voucher-captain-pro', array( 'voucher.white_label' => 'available' ) );
		$this->shipped_files_read_by_an_earlier_version();
		$record  = get_option( BundledCatalogs::OPTION );
		$catalog = get_option( CatalogStore::OPTION );
		$audit   = count( $this->audit_of( 'catalog_file_imported', 'voucher-captain-pro' ) );

		// A second connection is the other request, in the middle of its import.
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', BundledCatalogs::lock_name() ) ) );
		try {
			$sync = BundledCatalogs::sync();
			$this->assertSame( BundledCatalogs::STATUS_BUSY, $sync['status'] );
			$this->assertSame( array(), $sync['imported'] );
			BundledCatalogs::maybe_sync();
			$this->assertSame( BundledCatalogs::STATUS_BUSY, BundledCatalogs::sync( null, array( 'voucher-captain-pro' ), 1, true )['status'], 'Also the command line and the button wait their turn.' );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', BundledCatalogs::lock_name() ) );
			$other->close();
		}
		$this->assertSame( $catalog, get_option( CatalogStore::OPTION ), 'Nothing is imported next to the request that holds the lock.' );
		$this->assertSame( $record, get_option( BundledCatalogs::OPTION ), 'The record is not touched either.' );
		$this->assertCount( $audit, $this->audit_of( 'catalog_file_imported', 'voucher-captain-pro' ) );

		// The lock is free again: the import runs, and gives the lock back.
		$sync = BundledCatalogs::sync();
		$this->assertSame( array( BundledCatalogs::STATUS_SYNCED, array( 'voucher-captain-pro' ) ), array( $sync['status'], $sync['imported'] ) );
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', BundledCatalogs::lock_name() ) ) );
		$this->assertFalse( get_option( BundledCatalogs::OPTION . '_claim' ), 'No claim row is written any more.' );
	}

	/**
	 * The record is an autoloaded option: a request holds the copy it loaded when it began. A request
	 * that reaches the import after another one finished it must not import again and must not write
	 * its old copy over what the other request recorded (the screen then named the wrong "last change").
	 */
	public function test_a_request_with_an_old_copy_of_the_record_keeps_what_another_request_recorded(): void {
		global $wpdb;
		$this->import_older_shipped_file( 'voucher-captain-pro', array( 'voucher.white_label' => 'available' ) );
		$this->shipped_files_read_by_an_earlier_version();
		$this->assertSame( '0.1.0', BundledCatalogs::state()['version'] );

		// Another request imports the files now: its writes reach the database, not the copies of this request.
		$voucher                 = CatalogFile::parse( (string) file_get_contents( dirname( __DIR__, 2 ) . '/catalogs/voucher-captain-pro.json' ) )['catalog'];
		$voucher['source']       = CatalogStore::SOURCE_BUNDLED;
		$voucher['imported_at']  = gmdate( 'Y-m-d H:i:s' );
		$voucher['fingerprint']  = CatalogFile::fingerprint( $voucher );
		$stored                  = get_option( CatalogStore::OPTION );
		$stored['products']['voucher-captain-pro'] = $voucher;
		$theirs = array(
			'version'    => WPLC_VERSION,
			'hash'       => BundledCatalogs::hash(),
			'checked_at' => time(),
			'products'   => array( 'voucher-captain-pro' => $voucher['fingerprint'] ),
			'last'       => array(
				'time'     => time(),
				'version'  => WPLC_VERSION,
				'imported' => array( 'voucher-captain-pro' ),
				'failed'   => array(),
			),
		);
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $stored ) ), array( 'option_name' => CatalogStore::OPTION ) );
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $theirs ) ), array( 'option_name' => BundledCatalogs::OPTION ) );
		$this->assertSame( '0.1.0', BundledCatalogs::state()['version'], 'This request still holds its old copy.' );
		$audit = count( $this->audit_of( 'catalog_file_imported', 'voucher-captain-pro' ) );

		BundledCatalogs::maybe_sync();

		$this->assertCount( $audit, $this->audit_of( 'catalog_file_imported', 'voucher-captain-pro' ), 'Nothing is imported a second time.' );
		$this->assertSame( $theirs, maybe_unserialize( $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, BundledCatalogs::OPTION ) ) ), 'The record of the other request stays as it is.' );
		$this->assertSame( array( 'voucher-captain-pro' ), BundledCatalogs::state()['last']['imported'] );

		// The daily comparison of a request with an old copy changes two fields and keeps the rest.
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( array( 'checked_at' => time() - 2 * DAY_IN_SECONDS ) + $theirs ) ), array( 'option_name' => BundledCatalogs::OPTION ) );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertSame( array( 'voucher-captain-pro' ), BundledCatalogs::state()['last']['imported'] );
		$newer = array( 'last' => array( 'time' => time(), 'version' => WPLC_VERSION, 'imported' => array( 'pass-captain-pro' ), 'failed' => array() ) ) + $theirs;
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( array( 'checked_at' => time() - 2 * DAY_IN_SECONDS ) + $newer ) ), array( 'option_name' => BundledCatalogs::OPTION ) );
		BundledCatalogs::maybe_sync();
		$this->assertSame( array( 'pass-captain-pro' ), BundledCatalogs::state( true )['last']['imported'] );
		$this->assertGreaterThan( time() - 60, BundledCatalogs::state( true )['checked_at'] );
	}

	/**
	 * An import replaces one product in the option that holds the whole catalog. It starts from the
	 * catalog in the database, not from the copy the request read before: otherwise it takes out what
	 * another request imported in between.
	 */
	public function test_an_import_keeps_what_another_request_imported_since_this_one_read_the_catalog(): void {
		global $wpdb;
		$this->assertNull( CatalogStore::get( 'acme-forms-pro' ) );
		$before = get_option( CatalogStore::OPTION );

		// Another request imports the product "other-pro".
		$other                = CatalogFile::parse( (string) wp_json_encode( array( 'product_key' => 'other-pro', 'prefix' => 'other', 'name' => 'Other Pro' ) + $this->acme( array() ) ) )['catalog'];
		$other['source']      = CatalogStore::SOURCE_ADMIN;
		$other['imported_at'] = gmdate( 'Y-m-d H:i:s' );
		$other['fingerprint'] = CatalogFile::fingerprint( $other );
		$theirs               = $before;
		$theirs['products']['other-pro'] = $other;
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $theirs ) ), array( 'option_name' => CatalogStore::OPTION ) );

		$this->assertTrue( CatalogStore::import_json( (string) wp_json_encode( $this->acme( array() ) ), CatalogStore::SOURCE_CLI, 1 )['ok'] );
		$in_database = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, CatalogStore::OPTION ) ) );
		$this->assertArrayHasKey( 'acme-forms-pro', $in_database['products'] );
		$this->assertArrayHasKey( 'other-pro', $in_database['products'], 'The product of the other request is still there.' );

		// Removing a product starts from the database as well.
		unset( $theirs['products']['other-pro'] );
		$theirs['products']['third-pro'] = array( 'product_key' => 'third-pro', 'prefix' => 'third' ) + $other;
		$theirs['products']['acme-forms-pro'] = $in_database['products']['acme-forms-pro'];
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $theirs ) ), array( 'option_name' => CatalogStore::OPTION ) );
		$this->assertTrue( CatalogStore::remove( 'acme-forms-pro', 1 ) );
		$in_database = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, CatalogStore::OPTION ) ) );
		$this->assertArrayHasKey( 'third-pro', $in_database['products'] );
		$this->assertArrayNotHasKey( 'other-pro', $in_database['products'] );
		$this->assertArrayNotHasKey( 'acme-forms-pro', $in_database['products'] );
	}

	/**
	 * K2 for an import by hand: the admin screen and the command line name plans and keys for keys that
	 * left the catalog and for keys that are held back, also in a dry run, and write the audit entries.
	 */
	public function test_an_import_by_hand_warns_about_removed_and_held_keys_that_plans_grant(): void {
		$entitlement = static function ( string $key, string $status = 'available' ): array {
			return array( 'key' => 'acme.' . $key, 'label' => ucfirst( $key ), 'status' => $status );
		};
		CatalogStore::import_json( (string) wp_json_encode( $this->acme( array( $entitlement( 'pdf_export' ), $entitlement( 'webhooks' ), $entitlement( 'crm' ) ) ) ), CatalogStore::SOURCE_ADMIN, 1 );
		$product  = $this->create_license_product( array( 'product_key' => 'acme-forms-pro', 'plan_key' => 'single', 'entitlements' => array( 'acme.pdf_export' => true, 'acme.webhooks' => true, 'acme.crm' => true ) ) );
		$second = $this->create_license_product( array( 'product_key' => 'acme-forms-pro', 'plan_key' => 'agency', 'entitlements' => array( 'acme.webhooks' => false, 'acme.pdf_export' => true ) ) );
		$label    = 'single (acme-forms-pro, #' . $product->get_id() . ')';
		// Version 2 holds "webhooks" back and drops "crm".
		$path = $this->file( $this->acme( array( $entitlement( 'pdf_export' ), $entitlement( 'webhooks', 'planned' ) ) ) );

		$dry = CatalogCommand::run_import( $path, true );
		$this->assertSame( array( array( 'acme.crm' ), array( 'acme.webhooks' ) ), array( $dry['removed_in_use'], $dry['planned_in_use'] ) );
		$this->assertCount( 1, $dry['plans_in_use'], 'A plan that sets the key to false does not grant it.' );
		$this->assertNotSame( $second->get_id(), $dry['plans_in_use'][0]['product_id'] );
		$this->assertCount( 0, $this->audit( 'catalog_keys_planned_in_use' ), 'A dry run writes nothing.' );

		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$report = CatalogFileAdmin::import_path( $path, $admin );
		$this->assertSame( CatalogStore::RESULT_UPDATED, $report['result'] );
		$message = CatalogFileAdmin::in_use_message( $report );
		$this->assertStringContainsString( 'Active plans still grant entitlements that left the catalog: acme.crm.', $message );
		$this->assertStringContainsString( 'active plans grant entitlements that are held back (planned, not available yet): acme.webhooks.', $message );
		$this->assertSame( 2, substr_count( $message, 'Plans: ' . $label . '.' ) );
		foreach ( array( 'catalog_keys_removed_in_use' => 'acme.crm', 'catalog_keys_planned_in_use' => 'acme.webhooks' ) as $action => $key ) {
			$rows = $this->audit( $action );
			$this->assertCount( 1, $rows, $action );
			$after = json_decode( (string) $rows[0]['after_json'], true );
			$this->assertSame( array( array( $key ), 'admin', 'single' ), array( $after['keys'], $after['source'], $after['plans'][0]['plan_key'] ) );
			$this->assertSame( (string) $admin, (string) $rows[0]['actor_user_id'] );
		}

		// The same file again: unchanged, the reminder about the held key stays in the result, nothing new in the audit log.
		$again = CatalogCommand::run_import( $path, false );
		$this->assertSame( array( CatalogStore::RESULT_UNCHANGED, array(), array( 'acme.webhooks' ) ), array( $again['result'], $again['removed_in_use'], $again['planned_in_use'] ) );
		$this->assertCount( 1, $this->audit( 'catalog_keys_planned_in_use' ) );
		$dry = CatalogStore::import_json( (string) wp_json_encode( $this->acme( array( $entitlement( 'pdf_export' ) ) ) ), CatalogStore::SOURCE_CLI, 0, true );
		$this->assertSame( array( array( 'acme.webhooks' ), array() ), array( $dry['removed_in_use'], $dry['planned_in_use'] ), 'A held key that leaves the catalog is named as removed.' );

		// A planned product holds every key back.
		$planned           = $this->acme( array( $entitlement( 'pdf_export' ), $entitlement( 'webhooks' ) ) );
		$planned['status'] = 'planned';
		$report            = CatalogStore::import_json( (string) wp_json_encode( $planned ), CatalogStore::SOURCE_CLI, 1 );
		$this->assertSame( array( 'acme.pdf_export', 'acme.webhooks' ), $report['planned_in_use'] );
		$this->assertCount( 2, $report['plans_in_use'], 'Both plans grant acme.pdf_export.' );
	}

	/**
	 * AUD-06 on an existing installation. Until 7 Dec 2026 a product was stored with its texts in the
	 * order of its file and a fingerprint over that order; the shipped files list `de_CH` last, so the
	 * fingerprint of every one of them is another one now. The update must not report the seven
	 * products as changed: no import, no audit entry, no notice, the catalog option untouched.
	 */
	public function test_aud06_an_update_does_not_report_the_products_of_an_earlier_version_as_changed(): void {
		global $wpdb;
		$files    = (array) glob( dirname( __DIR__, 2 ) . '/catalogs/*.json' );
		$products = array();
		$read     = array();
		foreach ( $files as $path ) {
			$json   = (string) file_get_contents( $path );
			$stored = WPLC_Legacy_Catalog_Fingerprint::stored( $json, CatalogStore::SOURCE_BUNDLED );
			$this->assertNotSame( $stored['fingerprint'], CatalogFile::fingerprint( CatalogFile::parse( $json )['catalog'] ), basename( $path ) . ': the fingerprint differs from the one the earlier version stored.' );
			$products[ $stored['product_key'] ] = $stored;
			$read[ $stored['product_key'] ]     = $stored['fingerprint'];
		}
		$this->assertCount( 7, $products );
		// Form came from a release package of the vendor (rule 1), with the content of the shipped file.
		$products['form-captain-pro']['source'] = CatalogStore::SOURCE_RELEASE;
		update_option( CatalogStore::OPTION, array( 'format' => 1, 'products' => $products ), false );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE action LIKE %s', Schema::table_names()['audit_log'], 'catalog_%' ) );
		CatalogStore::reset_cache();
		$this->shipped_files_read_by_an_earlier_version( $read );
		$catalog = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, CatalogStore::OPTION ) );
		$audit   = static function () use ( $wpdb ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE action LIKE %s', Schema::table_names()['audit_log'], 'catalog_%' ) );
		};

		// What `wp wplc catalog sync --dry-run` says before the update runs.
		$preview = BundledCatalogs::preview();
		$this->assertSame( array( array(), array(), array() ), array( $preview['imported'], $preview['failed'], $preview['differs'] ), 'Nothing to import, and the vendor copy of Form matches the shipped file.' );
		foreach ( $preview['reports'] as $product_key => $report ) {
			$this->assertSame( array( CatalogStore::RESULT_UNCHANGED, array(), array(), array() ), array( $report['result'], $report['added'], $report['removed'], $report['changed'] ), $product_key );
		}

		// The first request after the update (other plugin version, other folder hash in the record).
		BundledCatalogs::maybe_sync();
		CatalogStore::reset_cache();
		$state = BundledCatalogs::state( true );
		$this->assertSame( array( WPLC_VERSION, BundledCatalogs::hash() ), array( $state['version'], $state['hash'] ), 'The folder was read.' );
		$this->assertSame( array(), $state['last'], 'No import is recorded.' );
		$this->assertSame( array(), BundledCatalogs::notice() );
		$this->assertSame( 0, $audit() );
		$this->assertSame( $catalog, $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, CatalogStore::OPTION ) ), 'The catalog option is byte for byte what the earlier version stored.' );
		$this->assertSame( CatalogStore::SOURCE_RELEASE, CatalogStore::get( 'form-captain-pro' )['source'] );
		// What the product editor offers is unchanged.
		$this->assertContains( 'voucher.white_label', array_merge( EntitlementCatalog::known_keys(), array_column( CatalogStore::get( 'voucher-captain-pro' )['entitlements'], 'key' ) ) );

		// The release package of the vendor with the same file: unchanged as well (no take-over of the six others either).
		$this->assertSame( CatalogStore::RESULT_UNCHANGED, CatalogStore::import_json( (string) file_get_contents( dirname( __DIR__, 2 ) . '/catalogs/form-captain-pro.json' ), CatalogStore::SOURCE_RELEASE )['result'] );
		$this->assertSame( 0, $audit() );

		// A shipped file that really differs from the stored product is still imported, and only that one.
		$older = $products;
		$older['course-captain-pro']['entitlements'] = array();
		$older['course-captain-pro']['fingerprint']  = WPLC_Legacy_Catalog_Fingerprint::fingerprint( $older['course-captain-pro'] );
		update_option( CatalogStore::OPTION, array( 'format' => 1, 'products' => $older ), false );
		CatalogStore::reset_cache();
		$this->shipped_files_read_by_an_earlier_version( $read );
		BundledCatalogs::maybe_sync();
		CatalogStore::reset_cache();
		$this->assertSame( array( 'course-captain-pro' ), BundledCatalogs::state( true )['last']['imported'] );
		$this->assertSame( 1, $audit() );
		$this->assertSame( CatalogFile::fingerprint( CatalogStore::get( 'course-captain-pro' ) ), CatalogStore::get( 'course-captain-pro' )['fingerprint'], 'What is written now carries the new fingerprint.' );
		$this->assertSame( $products['pass-captain-pro'], CatalogStore::get( 'pass-captain-pro' ), 'The other products keep the stored form of the earlier version.' );
	}
}
