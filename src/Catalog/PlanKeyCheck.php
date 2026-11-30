<?php
/**
 * Which active plans grant entitlement keys the catalog holds back or no longer lists (PROD-14).
 *
 * @package WPLC
 */

namespace WPLC\Catalog;

use WPLC\Infrastructure\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owner decisions K2 and K3 of 30 Nov 2026: a plan may keep selling a key that its catalog file
 * holds back (`planned`); nothing is blocked and nothing that was sold is changed. The shop owner
 * is told: by the catalog import, on the catalog screen, in the product editor and on the
 * diagnostics page. This class answers the one question behind all of them. It only reads.
 *
 * A plan "grants" a key when the entitlement map of the plan holds it with a value other than
 * `false` or `null` (`true`, a number, a text).
 */
final class PlanKeyCheck {

	/**
	 * Plans read per question; a shop has a handful of plans per product.
	 */
	private const LIMIT = 500;

	/**
	 * Keys of a product that are held back: every key with the status `planned`, and every key of
	 * a product that is `planned` itself.
	 *
	 * @param array<string,mixed> $product Stored or normalized product (CatalogFile::validate()).
	 * @return string[]
	 */
	public static function held_back_keys_of( array $product ): array {
		$product_planned = CatalogFile::STATUS_AVAILABLE !== (string) ( $product['status'] ?? CatalogFile::STATUS_AVAILABLE );
		$keys            = array();
		foreach ( (array) ( $product['entitlements'] ?? array() ) as $entitlement ) {
			if ( ! is_array( $entitlement ) || ! isset( $entitlement['key'] ) ) {
				continue;
			}
			if ( $product_planned || CatalogFile::STATUS_AVAILABLE !== (string) ( $entitlement['status'] ?? CatalogFile::STATUS_AVAILABLE ) ) {
				$keys[] = (string) $entitlement['key'];
			}
		}

		return $keys;
	}

	/**
	 * Every held-back key of the catalog with its label in the current language.
	 *
	 * @return array<string,string> Key => label.
	 */
	public static function held_back_labels(): array {
		$labels = array();
		foreach ( EntitlementCatalog::planned() as $entitlements ) {
			foreach ( $entitlements as $entitlement ) {
				$labels[ $entitlement['key'] ] = $entitlement['label'];
			}
		}

		return $labels;
	}

	/**
	 * The keys of an entitlement map that are granted and held back by the catalog.
	 *
	 * @param array<int|string,mixed> $entitlements Entitlement map of a plan (key => value).
	 * @param string[]|null           $held         Held-back keys; default: those of the whole catalog.
	 * @return string[]
	 */
	public static function granted( array $entitlements, ?array $held = null ): array {
		$held    = array_flip( null === $held ? array_keys( self::held_back_labels() ) : $held );
		$granted = array();
		foreach ( $entitlements as $key => $value ) {
			if ( is_string( $key ) && isset( $held[ $key ] ) && false !== $value && null !== $value ) {
				$granted[] = $key;
			}
		}

		return $granted;
	}

	/**
	 * Active plans of a product that grant at least one of the given keys.
	 *
	 * @param string   $product_key License product key.
	 * @param string[] $keys        Entitlement keys.
	 * @return array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,keys:string[]}>
	 */
	public static function plans_granting( string $product_key, array $keys ): array {
		if ( ! $keys || ! self::has_database() ) {
			return array();
		}
		global $wpdb;

		$tables = Schema::table_names();
		$rows   = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, product_key, plan_key, woocommerce_product_id, woocommerce_variation_id, entitlements_json FROM %i WHERE product_key = %s AND active = 1 ORDER BY id ASC LIMIT %d', $tables['plans'], $product_key, self::LIMIT ),
			ARRAY_A
		);

		return self::matching( is_array( $rows ) ? $rows : array(), array( $product_key => $keys ) );
	}

	/**
	 * Active plans that grant a key their catalog product holds back.
	 *
	 * @param string|null $product_key One product, or null for every product of the catalog.
	 * @return array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,keys:string[]}>
	 */
	public static function plans_with_held_back_keys( ?string $product_key = null ): array {
		$held = array();
		foreach ( CatalogStore::all() as $key => $product ) {
			if ( null !== $product_key && $key !== $product_key ) {
				continue;
			}
			$keys = self::held_back_keys_of( $product );
			if ( $keys ) {
				$held[ (string) $key ] = $keys;
			}
		}
		if ( ! $held || ! self::has_database() ) {
			return array();
		}
		global $wpdb;

		$tables       = Schema::table_names();
		$placeholders = implode( ',', array_fill( 0, count( $held ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s per product key.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, product_key, plan_key, woocommerce_product_id, woocommerce_variation_id, entitlements_json FROM %i WHERE active = 1 AND product_key IN ({$placeholders}) ORDER BY id ASC LIMIT %d",
				array_merge( array( $tables['plans'] ), array_keys( $held ), array( self::LIMIT ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		return self::matching( is_array( $rows ) ? $rows : array(), $held );
	}

	/**
	 * Name of a plan for a message: plan key, product key and the shop product it belongs to.
	 *
	 * @param array<string,mixed> $plan Entry of plans_granting() or plans_with_held_back_keys().
	 * @return string
	 */
	public static function plan_label( array $plan ): string {
		$shop_id = (int) ( $plan['variation_id'] ?? 0 ) > 0 ? (int) $plan['variation_id'] : (int) ( $plan['product_id'] ?? 0 );

		return (string) ( $plan['plan_key'] ?? '' ) . ' (' . (string) ( $plan['product_key'] ?? '' ) . ', #' . $shop_id . ')';
	}

	/**
	 * @param array<int,mixed>       $rows Plan rows.
	 * @param array<string,string[]> $keys Product key => keys to look for.
	 * @return array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,keys:string[]}>
	 */
	private static function matching( array $rows, array $keys ): array {
		$plans = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$product_key  = (string) ( $row['product_key'] ?? '' );
			$entitlements = json_decode( (string) ( $row['entitlements_json'] ?? '' ), true );
			$granted      = self::granted( is_array( $entitlements ) ? $entitlements : array(), $keys[ $product_key ] ?? array() );
			if ( $granted ) {
				$plans[] = array(
					'plan_id'      => (int) ( $row['id'] ?? 0 ),
					'product_key'  => $product_key,
					'plan_key'     => (string) ( $row['plan_key'] ?? '' ),
					'product_id'   => (int) ( $row['woocommerce_product_id'] ?? 0 ),
					'variation_id' => (int) ( $row['woocommerce_variation_id'] ?? 0 ),
					'keys'         => $granted,
				);
			}
		}

		return $plans;
	}

	/**
	 * Unit tests and command line tools run without a database.
	 *
	 * @return bool
	 */
	private static function has_database(): bool {
		return isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && method_exists( $GLOBALS['wpdb'], 'prepare' ) && method_exists( $GLOBALS['wpdb'], 'get_results' );
	}
}
