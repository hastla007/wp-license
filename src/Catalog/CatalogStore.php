<?php
/**
 * Stores the imported catalog files: license products and their entitlement definitions.
 *
 * @package WPLC
 */

namespace WPLC\Catalog;

use WPLC\License\AuditLog;
use WPLC\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The catalog as data (T-150, owner decisions G2 and E8 of 16 Nov 2026).
 *
 * Storage: one option that is not autoloaded. A catalog is small (a handful of products with a
 * few dozen keys each, a few kilobytes), it is always read as a whole (product editor, pricing
 * table, this screen), an import replaces one product at once, and nothing joins against it:
 * plans and licenses store entitlement keys as JSON, not references. Tables would add schema
 * steps, uninstall and multisite handling without a query that needs them.
 */
final class CatalogStore {

	/**
	 * Option with all imported products (not autoloaded).
	 */
	public const OPTION = 'wplc_entitlement_catalog';

	/**
	 * Where an import came from.
	 */
	public const SOURCE_BUNDLED = 'bundled';
	public const SOURCE_ADMIN   = 'admin';
	public const SOURCE_CLI     = 'cli';
	public const SOURCE_RELEASE = 'release';

	/**
	 * Results of import().
	 */
	public const RESULT_CREATED   = 'created';
	public const RESULT_UPDATED   = 'updated';
	public const RESULT_UNCHANGED = 'unchanged';

	/**
	 * Products read in this request.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	private static $cache = null;

	/**
	 * The site the cache was read on: on a network every site has its own catalog.
	 *
	 * @var int
	 */
	private static $cache_site = 0;

	/**
	 * The store when there is no WordPress to keep it (unit tests, command line tools).
	 *
	 * @var array<string,mixed>
	 */
	private static $memory = array();

	/**
	 * Every imported product, in the order of import.
	 *
	 * @return array<string,array<string,mixed>> Product key => normalized product (see CatalogFile::validate())
	 *         with `source`, `imported_at` (UTC) and `fingerprint`.
	 */
	public static function all(): array {
		$site = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( null !== self::$cache && self::$cache_site === $site ) {
			return self::$cache;
		}
		self::$cache_site = $site;
		$stored   = function_exists( 'update_option' ) && function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : self::$memory;
		$products = array();
		foreach ( is_array( $stored ) && isset( $stored['products'] ) && is_array( $stored['products'] ) ? $stored['products'] : array() as $product_key => $product ) {
			if ( is_string( $product_key ) && is_array( $product ) && isset( $product['prefix'], $product['entitlements'] ) && is_array( $product['entitlements'] ) ) {
				$products[ $product_key ] = $product;
			}
		}
		self::$cache = $products;

		return $products;
	}

	/**
	 * One product.
	 *
	 * @param string $product_key Product key.
	 * @return array<string,mixed>|null
	 */
	public static function get( string $product_key ): ?array {
		$all = self::all();

		return $all[ $product_key ] ?? null;
	}

	/**
	 * Forget what this request read (tests, and after another process wrote).
	 *
	 * @return void
	 */
	public static function reset_cache(): void {
		self::$cache = null;
	}

	/**
	 * Forget the stored catalog as this request read it, also the copy WordPress keeps of the option,
	 * so that the next read asks the database. An import replaces one product in the whole catalog:
	 * started from an old copy, it would take out what another request imported since.
	 *
	 * @return void
	 */
	public static function forget_stored(): void {
		self::$cache = null;
		if ( ! function_exists( 'wp_cache_delete' ) || ! function_exists( 'wp_cache_get' ) ) {
			return;
		}
		wp_cache_delete( self::OPTION, 'options' );
		// "This option does not exist" is remembered as well.
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ self::OPTION ] ) ) {
			unset( $notoptions[ self::OPTION ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}

	/**
	 * Import the content of a catalog file.
	 *
	 * Importing replaces the whole definition of that product: a key that is no longer in the
	 * file leaves the catalog. Plans and licenses that store such a key keep it (the product
	 * editor shows it in the advanced JSON field). Importing the same file again changes nothing.
	 *
	 * @param string $json          File content.
	 * @param string $source        One of the SOURCE_* constants.
	 * @param int    $actor_user_id Acting user, 0 for none.
	 * @param bool   $dry_run       Validate and compare only.
	 * @param array{object_type?:string,object_id?:int,audit_bundled?:bool,take_over?:bool} $context See import().
	 * @return array{ok:bool,errors:array<int,array{code:string,path:string}>,result:string,product_key:string,added:string[],removed:string[],changed:string[],removed_in_use:string[],planned_in_use:string[],plans_in_use:array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,removed:string[],planned:string[]}>}
	 */
	public static function import_json( string $json, string $source, int $actor_user_id = 0, bool $dry_run = false, array $context = array() ): array {
		$parsed = CatalogFile::parse( $json );
		if ( ! $parsed['ok'] || ! is_array( $parsed['catalog'] ) ) {
			return array(
				'ok'             => false,
				'errors'         => $parsed['errors'],
				'result'         => '',
				'product_key'    => '',
				'added'          => array(),
				'removed'        => array(),
				'changed'        => array(),
				'removed_in_use' => array(),
				'planned_in_use' => array(),
				'plans_in_use'   => array(),
			);
		}

		return self::import( $parsed['catalog'], $source, $actor_user_id, $dry_run, $context );
	}

	/**
	 * Store a validated product.
	 *
	 * Plans and licenses are never changed. The report names what active plans of the product
	 * still grant although the catalog no longer offers it (PROD-14, owner decision K2 of
	 * 30 Nov 2026):
	 * - `removed_in_use`: keys this import takes out of the catalog,
	 * - `planned_in_use`: keys the file holds back (`planned`, or every key of a planned product),
	 *   whether this import or an earlier one held them back,
	 * - `plans_in_use`: the plans, each with its keys of both kinds.
	 * An import that writes also records them in the audit log (`catalog_keys_removed_in_use`,
	 * `catalog_keys_planned_in_use`); a dry run and an unchanged file only report.
	 *
	 * @param array<string,mixed> $catalog       Normalized product from CatalogFile.
	 * @param string              $source        One of the SOURCE_* constants.
	 * @param int                 $actor_user_id Acting user, 0 for none.
	 * @param bool                $dry_run       Compare only.
	 * @param array{object_type?:string,object_id?:int,audit_bundled?:bool,take_over?:bool} $context `object_type` and `object_id`: the object the
	 *                                           two warnings are recorded for in the audit log (default: the catalog; a release
	 *                                           package passes its release). `audit_bundled`: record an import of a shipped file
	 *                                           (the first import by the migration is not recorded). `take_over`: a change of the
	 *                                           source alone counts as an update.
	 * @return array{ok:bool,errors:array<int,array{code:string,path:string}>,result:string,product_key:string,added:string[],removed:string[],changed:string[],removed_in_use:string[],planned_in_use:string[],plans_in_use:array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,removed:string[],planned:string[]}>}
	 */
	public static function import( array $catalog, string $source, int $actor_user_id = 0, bool $dry_run = false, array $context = array() ): array {
		// From the database, not from what this request read before: see forget_stored().
		self::forget_stored();
		$products    = self::all();
		$product_key = (string) $catalog['product_key'];
		$fingerprint = CatalogFile::fingerprint( $catalog );
		$existing    = $products[ $product_key ] ?? null;
		$report      = array(
			'ok'             => true,
			'errors'         => array(),
			'result'         => self::RESULT_CREATED,
			'product_key'    => $product_key,
			'added'          => array(),
			'removed'        => array(),
			'changed'        => array(),
			'removed_in_use' => array(),
			'planned_in_use' => array(),
			'plans_in_use'   => array(),
		);
		$record_all  = ! empty( $context['audit_bundled'] );

		// One prefix belongs to one product: two products sharing a prefix could redefine each other's keys.
		foreach ( $products as $other_key => $other ) {
			if ( $other_key !== $product_key && (string) $other['prefix'] === (string) $catalog['prefix'] ) {
				$report['ok']     = false;
				$report['result'] = '';
				$report['errors'] = array(
					array(
						'code' => 'prefix_in_use',
						'path' => 'prefix',
					),
				);
				return $report;
			}
		}

		// AUD-06: both sides in the normal form. A product stored by an earlier version has its texts in the
		// order of its file; that order alone is no change.
		$catalog  = CatalogFile::canonical( $catalog );
		$existing = $existing ? CatalogFile::canonical( $existing ) : null;
		$new      = self::by_key( (array) $catalog['entitlements'] );
		$old      = $existing ? self::by_key( (array) $existing['entitlements'] ) : array();
		$report['added']   = array_values( array_diff( array_keys( $new ), array_keys( $old ) ) );
		$report['removed'] = array_values( array_diff( array_keys( $old ), array_keys( $new ) ) );
		foreach ( $new as $key => $entitlement ) {
			if ( isset( $old[ $key ] ) && $old[ $key ] !== $entitlement ) {
				$report['changed'][] = $key;
			}
		}
		if ( $existing ) {
			// A vendor's file takes a product over from the shipped copy even when the content is the same
			// (the shipped copies are byte-for-byte copies of the add-on build, PROD-02): from then on
			// import_bundled() leaves the product alone.
			// `take_over`: the command line hands a product back to the shipped files (BundledCatalogs).
			$takes_over       = ( self::SOURCE_BUNDLED === (string) ( $existing['source'] ?? '' ) && self::SOURCE_BUNDLED !== $source )
				|| ( ! empty( $context['take_over'] ) && (string) ( $existing['source'] ?? '' ) !== $source );
			// AUD-06: the fingerprint of the stored content, not the stored `fingerprint`: earlier versions
			// hashed the texts in the order of the file, and an update must not report every product as changed.
			$report['result'] = CatalogFile::fingerprint( $existing ) === $fingerprint && ! $takes_over ? self::RESULT_UNCHANGED : self::RESULT_UPDATED;
		}
		$report = self::with_plans_in_use( $report, $catalog );
		if ( $dry_run || self::RESULT_UNCHANGED === $report['result'] ) {
			return $report;
		}

		$catalog['source']        = $source;
		$catalog['imported_at']   = gmdate( 'Y-m-d H:i:s' );
		$catalog['fingerprint']   = $fingerprint;
		$products[ $product_key ] = $catalog;
		self::write( $products );

		self::audit(
			'catalog_file_imported',
			$source,
			$existing ? self::summary( $existing ) : null,
			self::summary( $catalog ) + array(
				'added'   => $report['added'],
				'removed' => $report['removed'],
				'changed' => $report['changed'],
			),
			$actor_user_id,
			$record_all
		);
		// The two warnings are acts of the catalog change, whoever caused it: they are recorded for the shipped files, too.
		foreach ( array( 'removed' => 'catalog_keys_removed_in_use', 'planned' => 'catalog_keys_planned_in_use' ) as $kind => $action ) {
			if ( ! $report[ $kind . '_in_use' ] || ! self::can_audit() ) {
				continue;
			}
			$plans = array();
			foreach ( $report['plans_in_use'] as $plan ) {
				if ( $plan[ $kind ] ) {
					$plans[] = array(
						'plan_id'      => $plan['plan_id'],
						'plan_key'     => $plan['plan_key'],
						'product_id'   => $plan['product_id'],
						'variation_id' => $plan['variation_id'],
						'keys'         => $plan[ $kind ],
					);
				}
			}
			AuditLog::record(
				$action,
				(string) ( $context['object_type'] ?? 'catalog' ),
				(int) ( $context['object_id'] ?? 0 ),
				'',
				null,
				array(
					'product_key' => $product_key,
					'keys'        => $report[ $kind . '_in_use' ],
					'plans'       => $plans,
					'source'      => $source,
				),
				$actor_user_id
			);
		}

		return $report;
	}

	/**
	 * Add to an import report what active plans of the product grant although the catalog does not offer it.
	 *
	 * @param array<string,mixed> $report  Report with `product_key` and `removed`.
	 * @param array<string,mixed> $catalog The product as the file defines it.
	 * @return array{ok:bool,errors:array<int,array{code:string,path:string}>,result:string,product_key:string,added:string[],removed:string[],changed:string[],removed_in_use:string[],planned_in_use:string[],plans_in_use:array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,removed:string[],planned:string[]}>}
	 */
	private static function with_plans_in_use( array $report, array $catalog ): array {
		$product_key = (string) $report['product_key'];
		$kinds       = array(
			'removed' => (array) $report['removed'],
			'planned' => PlanKeyCheck::held_back_keys_of( $catalog ),
		);
		$plans       = array();
		foreach ( $kinds as $kind => $keys ) {
			$used = array();
			foreach ( PlanKeyCheck::plans_granting( $product_key, $keys ) as $plan ) {
				$id = $plan['plan_id'];
				if ( ! isset( $plans[ $id ] ) ) {
					$plans[ $id ] = array(
						'plan_id'      => $plan['plan_id'],
						'product_key'  => $plan['product_key'],
						'plan_key'     => $plan['plan_key'],
						'product_id'   => $plan['product_id'],
						'variation_id' => $plan['variation_id'],
						'removed'      => array(),
						'planned'      => array(),
					);
				}
				$plans[ $id ][ $kind ] = $plan['keys'];
				$used                 += array_flip( $plan['keys'] );
			}
			// In the order of the file (or of the former catalog), as the other lists of the report.
			$report[ $kind . '_in_use' ] = array_values( array_intersect( $keys, array_keys( $used ) ) );
		}
		$report['plans_in_use'] = array_values( $plans );

		return $report;
	}

	/**
	 * Remove a product from the catalog. Plans and licenses are not touched.
	 *
	 * @param string $product_key   Product key.
	 * @param int    $actor_user_id Acting user.
	 * @param string $source        One of the SOURCE_* constants.
	 * @return bool False when the product is not in the catalog.
	 */
	public static function remove( string $product_key, int $actor_user_id = 0, string $source = self::SOURCE_ADMIN ): bool {
		self::forget_stored();
		$products = self::all();
		if ( ! isset( $products[ $product_key ] ) ) {
			return false;
		}
		$removed = $products[ $product_key ];
		unset( $products[ $product_key ] );
		self::write( $products );
		self::audit( 'catalog_product_removed', $source, self::summary( $removed ), null, $actor_user_id );

		return true;
	}

	/**
	 * Import the catalog files shipped with this plugin (folder `catalogs/`).
	 *
	 * A product that a release package, an administrator or the command line imported is never
	 * replaced: the vendor's own file wins over the shipped one. Idempotent. The rules, and what an
	 * update of the server does with the folder, are in BundledCatalogs.
	 *
	 * @param string|null $directory Folder with `*.json` files; default: `catalogs/` of this plugin.
	 * @return array{imported:string[],skipped:string[],failed:string[]} Product keys or file names.
	 */
	public static function import_bundled( ?string $directory = null ): array {
		$report = BundledCatalogs::import_files( $directory );

		return array(
			'imported' => $report['imported'],
			'skipped'  => $report['skipped'],
			'failed'   => $report['failed'],
		);
	}

	/**
	 * The text of a name, label or description in a locale.
	 *
	 * Order: the locale itself, the shipped fallback of that locale (`de_AT` reads `de_DE_formal`,
	 * see Plugin::fallback_locale()), English.
	 *
	 * @param mixed       $texts  Locale => text.
	 * @param string|null $locale WordPress locale; default: the locale of the current request, or the
	 *                            locale an email switched to (switch_to_locale()).
	 * @return string Empty when there is no text.
	 */
	public static function text( $texts, ?string $locale = null ): string {
		if ( ! is_array( $texts ) ) {
			return is_string( $texts ) ? $texts : '';
		}
		if ( null === $locale ) {
			if ( function_exists( 'is_locale_switched' ) && is_locale_switched() ) {
				$locale = (string) get_locale();
			} else {
				$locale = function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US';
			}
		}
		$candidates = array( $locale );
		$fallback   = Plugin::fallback_locale( $locale );
		if ( '' !== $fallback ) {
			$candidates[] = $fallback;
		}
		$candidates[] = 'en';
		foreach ( $candidates as $candidate ) {
			if ( isset( $texts[ $candidate ] ) && is_string( $texts[ $candidate ] ) && '' !== $texts[ $candidate ] ) {
				return $texts[ $candidate ];
			}
		}

		return '';
	}

	/**
	 * Documentation address of a product from its catalog file, in a locale (SET-LIC-24).
	 *
	 * @param string      $product_key Product key.
	 * @param string|null $locale      WordPress locale; default: see text().
	 * @return string '' when the file has none.
	 */
	public static function docs_url( string $product_key, ?string $locale = null ): string {
		$product = self::get( $product_key );

		return null === $product ? '' : self::text( $product['docs_url'] ?? array(), $locale );
	}

	/**
	 * Installation steps of a product from its catalog file, in a locale (SET-LIC-24).
	 *
	 * @param string      $product_key Product key.
	 * @param string|null $locale      WordPress locale; default: see text().
	 * @return string[] Empty when the file has none.
	 */
	public static function install_steps( string $product_key, ?string $locale = null ): array {
		$product = self::get( $product_key );
		$steps   = array();
		foreach ( null === $product || ! is_array( $product['install_steps'] ?? null ) ? array() : $product['install_steps'] as $texts ) {
			$text = self::text( $texts, $locale );
			if ( '' !== $text ) {
				$steps[] = $text;
			}
		}

		return $steps;
	}

	/**
	 * Name of a plan from the catalog file of its product, in a locale (SET-LIC-24).
	 *
	 * @param string      $product_key Product key.
	 * @param string      $plan_key    Plan key.
	 * @param string|null $locale      WordPress locale; default: see text().
	 * @return string '' when the file names no such plan.
	 */
	public static function plan_name( string $product_key, string $plan_key, ?string $locale = null ): string {
		$product = self::get( $product_key );
		$plans   = null === $product || ! is_array( $product['plans'] ?? null ) ? array() : $product['plans'];

		return isset( $plans[ $plan_key ]['name'] ) ? self::text( $plans[ $plan_key ]['name'], $locale ) : '';
	}

	/**
	 * @param array<int|string,mixed> $entitlements List of entitlements as stored (the option content is not trusted).
	 * @return array<string,array<string,mixed>> Key => entitlement.
	 */
	private static function by_key( array $entitlements ): array {
		$map = array();
		foreach ( $entitlements as $entitlement ) {
			if ( is_array( $entitlement ) && isset( $entitlement['key'] ) ) {
				$map[ (string) $entitlement['key'] ] = $entitlement;
			}
		}

		return $map;
	}

	/**
	 * Short description of a product for the audit log.
	 *
	 * @param array<string,mixed> $product Product.
	 * @return array<string,mixed>
	 */
	private static function summary( array $product ): array {
		$planned = 0;
		foreach ( (array) $product['entitlements'] as $entitlement ) {
			if ( CatalogFile::STATUS_PLANNED === ( $entitlement['status'] ?? '' ) ) {
				++$planned;
			}
		}

		return array(
			'product_key'  => (string) $product['product_key'],
			'prefix'       => (string) $product['prefix'],
			'status'       => (string) $product['status'],
			'entitlements' => count( (array) $product['entitlements'] ),
			'planned'      => $planned,
			'fingerprint'  => (string) ( $product['fingerprint'] ?? '' ),
		);
	}

	/**
	 * @param array<string,array<string,mixed>> $products Products.
	 * @return void
	 */
	private static function write( array $products ): void {
		$value = array(
			'format'   => CatalogFile::FORMAT,
			'products' => $products,
		);
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $value, false );
		} else {
			self::$memory = $value;
		}
		self::$cache      = $products;
		self::$cache_site = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	}

	/**
	 * @param string                   $action        Audit action.
	 * @param string                   $source        Source of the change.
	 * @param array<string,mixed>|null $before        State before.
	 * @param array<string,mixed>|null $after         State after.
	 * @param int                      $actor_user_id Acting user.
	 * @param bool                     $bundled_too   Record a change by a shipped file as well.
	 * @return void
	 */
	private static function audit( string $action, string $source, ?array $before, ?array $after, int $actor_user_id, bool $bundled_too = false ): void {
		// The first import of the files shipped with the plugin is part of the installation, not an act
		// of a person: schema step 24 runs it on every installation. A later update of the server that
		// replaces a product with a changed shipped file is recorded (BundledCatalogs, PROD-14).
		if ( self::SOURCE_BUNDLED === $source && ! $bundled_too ) {
			return;
		}
		if ( ! self::can_audit() ) {
			return;
		}
		AuditLog::record( $action, 'catalog', 0, '', $before, ( null === $after ? array() : $after ) + array( 'source' => $source ), $actor_user_id );
	}

	/**
	 * Unit tests and very early calls have no database.
	 *
	 * @return bool
	 */
	private static function can_audit(): bool {
		return isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && function_exists( 'sanitize_key' );
	}
}
