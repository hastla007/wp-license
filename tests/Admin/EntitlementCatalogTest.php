<?php
/**
 * Entitlement catalog and the product editor's merge/split of checklist and JSON.
 *
 * @package WPLC
 */

use PHPUnit\Framework\TestCase;
use WPLC\Catalog\CatalogStore;
use WPLC\Catalog\EntitlementCatalog;
use WPLC\Catalog\PlanKeyCheck;

require_once __DIR__ . '/wp-function-stubs.php';

final class EntitlementCatalogTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		// The catalog is data: the files under catalogs/ are what schema step 24 imports.
		$report = CatalogStore::import_bundled();
		$this->assertSame( array(), $report['failed'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wplc_test_filters']['wplc_offer_planned_entitlements'], $GLOBALS['wplc_test_filters']['wplc_known_product_keys'] );
		parent::tearDown();
	}

	/**
	 * Keys named in one section of docs/ENTITLEMENTS.md.
	 *
	 * @param string $from Heading the section starts with.
	 * @param string $to   Heading of the next section.
	 * @return string[]
	 */
	private function documented_keys( string $from, string $to ): array {
		$markdown = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/ENTITLEMENTS.md' );
		$start    = strpos( $markdown, $from );
		$end      = strpos( $markdown, $to );
		$this->assertNotFalse( $start, $from );
		$this->assertNotFalse( $end, $to );
		preg_match_all( '/`((?:affiliate|voucher|pass|workflow|form|review|course)\.[a-z_]+)`/', substr( $markdown, (int) $start, (int) $end - (int) $start ), $matches );
		$documented = array_values( array_unique( $matches[1] ) );
		sort( $documented );

		return $documented;
	}

	public function test_catalog_matches_the_documented_keys(): void {
		$catalog = EntitlementCatalog::all();
		$this->assertSame( array( 'affiliate', 'course', 'form', 'pass', 'review', 'voucher', 'workflow' ), array_keys( $catalog ) );

		$known = EntitlementCatalog::known_keys();
		sort( $known );

		$this->assertSame( $this->documented_keys( '## Plans and entitlements', '## Planned, not deliverable yet' ), $known );
	}

	public function test_planned_keys_are_documented_and_not_offered_by_default(): void {
		$planned = array();
		foreach ( EntitlementCatalog::planned() as $group => $entitlements ) {
			foreach ( $entitlements as $entitlement ) {
				$this->assertStringStartsWith( $group . '.', $entitlement['key'] );
				$planned[] = $entitlement['key'];
			}
		}
		sort( $planned );
		$this->assertSame(
			array( 'affiliate.accounting_export', 'affiliate.automated_payouts', 'affiliate.automation', 'affiliate.fraud_rules', 'affiliate.store_credit', 'affiliate.stripe_connect', 'course.commerce', 'course.membership', 'pass.accounting_exports', 'pass.cancellation_rules', 'pass.card_terminal', 'pass.e_invoice_network', 'pass.e_invoicing', 'pass.settings_sync', 'pass.template_designer', 'voucher.accounting_exports', 'voucher.bulk_orders', 'voucher.network_settings', 'voucher.sms_delivery', 'voucher.wallet_passes', 'voucher.white_label', 'workflow.advanced_logic', 'workflow.branding', 'workflow.custom_connectors', 'workflow.event_correlation', 'workflow.extended_logs', 'workflow.multisite_network', 'workflow.recipe_templates', 'workflow.suite_integrations', 'workflow.webhooks' ),
			$planned
		);
		$this->assertSame( $this->documented_keys( '## Planned, not deliverable yet', '## Contract examples' ), $planned );

		// Not offered as tick boxes: a ticked planned key is ignored, a stored one stays in the JSON field.
		$this->assertSame( array(), array_intersect( $planned, EntitlementCatalog::known_keys() ) );
		$this->assertSame( array(), EntitlementCatalog::merge( $planned, array() ) );
		$split = EntitlementCatalog::split( array( 'affiliate.store_credit' => true ) );
		$this->assertSame( array(), $split['checked'] );
		$this->assertSame( array( 'affiliate.store_credit' => true ), $split['advanced'] );

		// A shop that sells a planned function early opts in with the filter.
		$GLOBALS['wplc_test_filters']['wplc_offer_planned_entitlements'][] = static function () {
			return true;
		};
		$this->assertSame( $planned, array_values( array_intersect( $planned, EntitlementCatalog::known_keys() ) ) );
		$this->assertSame( array( 'voucher.white_label' => true ), EntitlementCatalog::merge( array( 'voucher.white_label' ), array() ) );
	}

	/**
	 * F-01 (suite specification): the runtime for custom connectors and network-wide workflows are
	 * reserved like the other six Workflow keys; `workflow.delays` is not an entitlement.
	 */
	public function test_f01_workflow_keys_are_reserved_as_planned(): void {
		$product = CatalogStore::get( 'workflow-captain-pro' );
		$this->assertIsArray( $product );
		$this->assertSame( 'planned', $product['status'] );

		$entitlements = array();
		foreach ( (array) $product['entitlements'] as $entitlement ) {
			$entitlements[ (string) $entitlement['key'] ] = $entitlement;
		}
		$this->assertCount( 9, $entitlements ); // Since captain-pro 0eeaf23 also workflow.branding.
		foreach ( array( 'workflow.custom_connectors', 'workflow.multisite_network' ) as $key ) {
			$this->assertArrayHasKey( $key, $entitlements );
			$this->assertSame( 'planned', $entitlements[ $key ]['status'] );
			$this->assertSame( array(), array_diff( array( 'en', 'de_DE', 'de_DE_formal' ), array_keys( (array) $entitlements[ $key ]['label'] ) ) );
			$this->assertNotContains( $key, EntitlementCatalog::known_keys(), 'A planned key is not offered.' );
		}
		$this->assertSame( 'Laufzeit für eigene Connectoren', CatalogStore::text( $entitlements['workflow.custom_connectors']['label'], 'de_DE' ) );
		$this->assertSame( 'Netzwerkweite Workflows in einem Multisite-Netzwerk', CatalogStore::text( $entitlements['workflow.multisite_network']['label'], 'de_DE_formal' ) );
		$this->assertArrayNotHasKey( 'workflow.delays', $entitlements );

		$planned = array_column( EntitlementCatalog::planned()['workflow'], 'key' );
		$this->assertContains( 'workflow.custom_connectors', $planned );
		$this->assertContains( 'workflow.multisite_network', $planned );
	}

	/**
	 * R-28: an entitlement key named as an example in the client library exists in the catalog.
	 */
	public function test_r28_examples_in_the_client_library_name_catalogued_keys(): void {
		$known = EntitlementCatalog::known_keys();
		$found = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/src/Client/*.php' ) as $file ) {
			preg_match_all( '/`((?:affiliate|voucher|pass|workflow|form|review)\.[a-z0-9_]+)`/', (string) file_get_contents( $file ), $matches );
			foreach ( $matches[1] as $key ) {
				$found[] = $key;
				$this->assertContains( $key, $known, basename( $file ) . ' names ' . $key );
			}
		}
		$this->assertContains( 'pass.waiting_room', $found, 'The scan finds the examples.' );
		$this->assertNotContains( 'voucher.qr_redemption', $found );
	}

	/**
	 * R-07, R-08, R-24: keys that named functions of the free core plugins, and the three support keys, are gone from the catalog.
	 *
	 * @return string[]
	 */
	private function removed_core_keys(): array {
		return array(
			'affiliate.partner_portal',
			'affiliate.coupon_attribution',
			'affiliate.order_refund_handling',
			'affiliate.basic_commissions',
			'affiliate.manual_payout_csv',
			'affiliate.partner_groups',
			'affiliate.product_category_rates',
			'affiliate.recurring_commissions',
			'voucher.custom_branding',
			'voucher.pdf_templates',
			'voucher.automatic_delivery',
			'voucher.qr_redemption',
			'voucher.partial_balance',
			'voucher.staff_roles',
			'voucher.scheduled_delivery',
			'voucher.bulk_import_export',
			'voucher.reports',
			// R-24 (owner decision G1): support is the plan attribute support.level only.
			'affiliate.priority_support',
			'voucher.priority_support',
			'pass.priority_support',
		);
	}

	public function test_core_functions_are_not_offered_as_entitlements(): void {
		$this->assertSame( array(), array_values( array_intersect( $this->removed_core_keys(), EntitlementCatalog::known_keys() ) ) );
		// Ticking one of them (a stale form, a forged request) grants nothing.
		$this->assertSame( array(), EntitlementCatalog::merge( $this->removed_core_keys(), array() ) );
	}

	public function test_a_stored_plan_with_removed_keys_keeps_them_through_load_and_save(): void {
		$stored = array_fill_keys( $this->removed_core_keys(), true ) + array(
			'affiliate.webhooks' => true,
			'sites.live_limit'   => 5,
		);

		$split = EntitlementCatalog::split( $stored );
		$this->assertSame( array( 'affiliate.webhooks' ), $split['checked'] );
		foreach ( $this->removed_core_keys() as $key ) {
			$this->assertTrue( $split['advanced'][ $key ], $key . ' stays in the advanced JSON field' );
		}

		// Saving the product editor again without touching anything stores the same map.
		$merged = EntitlementCatalog::merge( $split['checked'], $split['advanced'] );
		ksort( $stored );
		ksort( $merged );
		$this->assertSame( $stored, $merged );
	}

	public function test_every_entry_is_prefixed_by_its_group_and_labelled(): void {
		foreach ( EntitlementCatalog::all() as $group => $entitlements ) {
			if ( isset( array_flip( EntitlementCatalog::planned_product_keys() )[ $group ] ) ) {
				$this->assertSame( array(), $entitlements, 'No entitlement is offered for a planned product.' );
				continue;
			}
			if ( 'voucher' === $group ) {
				$this->assertSame( array(), $entitlements, 'Voucher Captain Pro has no built premium function; the support key is gone (R-24).' );
				continue;
			}
			$this->assertNotEmpty( $entitlements );
			foreach ( $entitlements as $entitlement ) {
				$this->assertStringStartsWith( $group . '.', $entitlement['key'] );
				$this->assertMatchesRegularExpression( EntitlementCatalog::KEY_PATTERN, $entitlement['key'] );
				$this->assertNotSame( '', $entitlement['label'] );
				$this->assertNotSame( $entitlement['key'], $entitlement['label'] );
			}
		}
	}

	public function test_planned_product_keys_resolve_to_their_group_without_being_suggested_or_sold(): void {
		// FR-LIC-06: Course Captain is a planned product. Voucher Captain Pro is planned since its catalog
		// comes from the captain-pro build (held back by the owner, PROD-02); Form and Review are available (FR-LIC-02).
		$this->assertSame(
			array( 'course-captain-pro' => 'course', 'voucher-captain-pro' => 'voucher', 'workflow-captain-pro' => 'workflow' ),
			EntitlementCatalog::planned_product_keys()
		);
		foreach ( EntitlementCatalog::planned_product_keys() as $product_key => $group ) {
			$this->assertTrue( \WPLC\Catalog\Catalog::is_valid_product_key( $product_key ), $product_key );
			$this->assertSame( array( $group ), EntitlementCatalog::groups_for_product_key( $product_key ) );
			$this->assertSame( array(), EntitlementCatalog::all()[ $group ] );
			$this->assertArrayNotHasKey( $product_key, EntitlementCatalog::known_product_keys(), 'Not suggested in the product editor.' );
			$this->assertNotSame( ucfirst( $group ), EntitlementCatalog::group_label( $group ) );
			$this->assertStringNotContainsString( 'WP ', EntitlementCatalog::group_label( $group ) );
		}
		$this->assertSame( 'Pass Captain Pro', EntitlementCatalog::group_label( 'pass' ) );
		$this->assertSame( 'Unknown', EntitlementCatalog::group_label( 'unknown' ), 'A group without a product in the catalog shows its prefix.' );
		// No group matches by substring (PK-01): "platform" contains "form", "preview" contains "review".
		$this->assertSame( array(), EntitlementCatalog::groups_for_product_key( 'my-platform' ) );
		$this->assertSame( array(), EntitlementCatalog::groups_for_product_key( 'preview-tool' ) );
		$this->assertSame( array(), EntitlementCatalog::groups_for_product_key( 'pass-platform' ) );
	}

	public function test_groups_are_found_from_the_license_product_key(): void {
		// Only the catalog resolves a product key (PK-01): a key that merely contains a prefix gets no group.
		$this->assertSame( array(), EntitlementCatalog::groups_for_product_key( 'voucher-captain' ) );
		$this->assertSame( array(), EntitlementCatalog::groups_for_product_key( 'Affiliate-Captain' ) );
		$this->assertSame( array(), EntitlementCatalog::groups_for_product_key( 'wp-pass-captain' ) );
		$this->assertSame( array(), EntitlementCatalog::groups_for_product_key( 'something-else' ) );
		$this->assertSame( array( 'pass' ), EntitlementCatalog::groups_for_product_key( 'Pass-Captain-Pro' ), 'Case does not matter.' );
		// A shop maps a legacy key in code with the filter of the suggested keys.
		$GLOBALS['wplc_test_filters']['wplc_known_product_keys'][] = static function ( array $keys ): array {
			return $keys + array( 'wp-pass-captain' => 'pass' );
		};
		$this->assertSame( array( 'pass' ), EntitlementCatalog::groups_for_product_key( 'wp-pass-captain' ) );
		unset( $GLOBALS['wplc_test_filters']['wplc_known_product_keys'] );
		// The three add-on product keys (decision of 14 Nov 2026) each select exactly their feature group.
		$this->assertSame( array( 'voucher' ), EntitlementCatalog::groups_for_product_key( 'voucher-captain-pro' ) );
		$this->assertSame( array( 'pass' ), EntitlementCatalog::groups_for_product_key( 'pass-captain-pro' ) );
		$this->assertSame( array( 'affiliate' ), EntitlementCatalog::groups_for_product_key( 'affiliate-captain-pro' ) );
		foreach ( array( 'voucher-captain-pro', 'pass-captain-pro', 'affiliate-captain-pro' ) as $addon_key ) {
			$this->assertTrue( \WPLC\Catalog\Catalog::is_valid_product_key( $addon_key ), $addon_key );
		}
		$this->assertSame( array(), EntitlementCatalog::groups_for_product_key( '' ) );
	}

	public function test_the_decided_product_keys_map_to_their_entitlement_prefix(): void {
		$this->assertSame(
			array( 'affiliate-captain-pro' => 'affiliate', 'form-captain-pro' => 'form', 'pass-captain-pro' => 'pass', 'review-captain-pro' => 'review' ),
			EntitlementCatalog::known_product_keys()
		);
		foreach ( EntitlementCatalog::known_product_keys() as $product_key => $group ) {
			$this->assertSame( array( $group ), EntitlementCatalog::groups_for_product_key( $product_key ) );
			$this->assertArrayHasKey( $group, EntitlementCatalog::all() );
		}
	}

	public function test_split_ticks_known_true_keys_and_keeps_the_rest_as_json(): void {
		$split = EntitlementCatalog::split(
			array(
				'affiliate.webhooks'      => true,
				'pass.write_api'          => false,
				'pass.waiting_room'       => 1,
				'voucher.location_limit'  => 3,
				'voucher.multi_location'  => true,
				'affiliate.program_limit' => 3,
				'pass.white_label'        => true,
			)
		);

		$this->assertSame( array( 'affiliate.webhooks', 'pass.white_label' ), $split['checked'] );
		$this->assertSame(
			array(
				'pass.write_api'          => false,
				'pass.waiting_room'       => 1,
				'voucher.location_limit'  => 3,
				'voucher.multi_location'  => true,
				'affiliate.program_limit' => 3,
			),
			$split['advanced']
		);
	}

	public function test_merge_combines_checklist_and_advanced_json(): void {
		$merged = EntitlementCatalog::merge(
			array( 'pass.white_label', 'pass.write_api' ),
			array(
				'voucher.location_limit' => 3,
				'pass.write_api'         => false,
			)
		);

		$this->assertSame(
			array(
				'voucher.location_limit' => 3,
				'pass.write_api'         => true,
				'pass.white_label'       => true,
			),
			$merged
		);
	}

	public function test_merge_ignores_unknown_ticked_keys_and_invalid_json_keys(): void {
		$merged = EntitlementCatalog::merge(
			array( 'voucher.not_in_catalog', 'sites.live_limit', array( 'nested' ), 7 ),
			array(
				'bad key!'      => true,
				'custom.flag'   => true,
				0               => 'list entry',
			)
		);

		$this->assertSame( array( 'custom.flag' => true ), $merged );
		$this->assertSame( array(), EntitlementCatalog::merge( 'not-an-array', array() ) );
	}

	public function test_saved_mapping_survives_a_load_and_save_round_trip(): void {
		$saved = array(
			'affiliate.extended_api'       => true,
			'affiliate.white_label_portal' => true,
			'affiliate.program_limit'      => 3,
			'affiliate.webhooks'           => false,
			'legacy.custom'                => 'gold',
		);

		$split  = EntitlementCatalog::split( $saved );
		$merged = EntitlementCatalog::merge( $split['checked'], $split['advanced'] );

		ksort( $saved );
		ksort( $merged );
		$this->assertSame( $saved, $merged );
	}

	/**
	 * Owner decisions F1 and F4 of 30 Nov 2026: `pass.e_invoicing` and `affiliate.automated_payouts` were
	 * offered until the build of captain-pro 0eeaf23 and are held back since 94a0cd0. Owner decision K3
	 * (PROD-14): a plan that stores one of them keeps it through load and save and may keep selling it;
	 * it is no longer a tick box, and the product editor names it as held back with its label.
	 */
	public function test_a_key_held_back_after_it_was_offered_stays_on_a_stored_plan_and_is_named_as_held_back(): void {
		$stored = array(
			'pass.e_invoicing'            => true,
			'pass.waiting_room'           => true,
			'affiliate.automated_payouts' => true,
			'affiliate.webhooks'          => true,
		);
		$this->assertSame( array(), array_intersect( array( 'pass.e_invoicing', 'affiliate.automated_payouts' ), EntitlementCatalog::known_keys() ) );

		$split = EntitlementCatalog::split( $stored );
		$this->assertSame( array( 'pass.waiting_room', 'affiliate.webhooks' ), $split['checked'] );
		$this->assertSame(
			array(
				'pass.e_invoicing'            => true,
				'affiliate.automated_payouts' => true,
			),
			$split['advanced'],
			'The held keys are shown in the advanced JSON field.'
		);
		$merged = EntitlementCatalog::merge( $split['checked'], $split['advanced'] );
		ksort( $stored );
		ksort( $merged );
		$this->assertSame( $stored, $merged, 'Saving the product keeps what the plan grants: no hard block.' );

		// The warning of the product editor: exactly the granted keys that the catalog holds back, with their labels.
		$labels = PlanKeyCheck::held_back_labels();
		// In the order of the plan's own map (sorted by key above).
		$this->assertSame( array( 'affiliate.automated_payouts', 'pass.e_invoicing' ), PlanKeyCheck::granted( $stored, array_keys( $labels ) ) );
		$this->assertSame( array( 'affiliate.automated_payouts', 'pass.e_invoicing' ), PlanKeyCheck::granted( $stored ) );
		$this->assertNotSame( 'pass.e_invoicing', $labels['pass.e_invoicing'], 'The label comes from the catalog file.' );
		$this->assertArrayNotHasKey( 'pass.waiting_room', $labels );
		// A key the plan stores as false or null is not granted; a limit (number) is.
		$this->assertSame( array(), PlanKeyCheck::granted( array( 'pass.e_invoicing' => false, 'affiliate.automated_payouts' => null ) ) );
		$this->assertSame( array( 'pass.e_invoicing' ), PlanKeyCheck::granted( array( 'pass.e_invoicing' => 3 ) ) );
		$this->assertSame( array(), PlanKeyCheck::granted( array( 'pass.waiting_room' => true, 'unknown.key' => true ) ) );
		// A planned product holds every key back.
		$this->assertSame(
			array( 'x.a', 'x.b' ),
			PlanKeyCheck::held_back_keys_of(
				array(
					'status'       => 'planned',
					'entitlements' => array(
						array( 'key' => 'x.a', 'status' => 'available' ),
						array( 'key' => 'x.b', 'status' => 'planned' ),
					),
				)
			)
		);

		// A new plan cannot tick them, and deleting the entry from the JSON field takes the key off the plan.
		$this->assertSame( array(), EntitlementCatalog::merge( array( 'pass.e_invoicing', 'affiliate.automated_payouts' ), array() ) );
		$this->assertSame( array( 'pass.waiting_room' => true ), EntitlementCatalog::merge( array( 'pass.waiting_room' ), array() ) );

		// The three Affiliate functions released with 94a0cd0 are tick boxes now.
		$released = array( 'affiliate.leaderboard', 'affiliate.multi_tier', 'affiliate.multiple_programs' );
		$this->assertSame( $released, array_values( array_intersect( EntitlementCatalog::known_keys(), $released ) ) );
	}

	public function test_unticking_a_box_removes_the_entitlement(): void {
		$split   = EntitlementCatalog::split( array( 'pass.white_label' => true, 'pass.seating' => true ) );
		$this->assertSame( array( 'pass.white_label' ), $split['checked'] );
		$checked = array_values( array_diff( $split['checked'], array( 'pass.white_label' ) ) );

		$this->assertSame( array( 'pass.seating' => true ), EntitlementCatalog::merge( $checked, $split['advanced'] ) );
	}
}
