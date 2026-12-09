<?php
/**
 * Read-only view of licenses for other plugins in the shop.
 *
 * @package WPLC
 */

namespace WPLC\Events;

use WPLC\Api\V1\ActivationService;
use WPLC\Api\V1\EntitlementService;
use WPLC\Infrastructure\Database\Schema;
use WPLC\License\LicenseLifecycle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only facade: status, plan, entitlements and expiry of a license by its
 * record ID (`license_id`, the subject of the license actions), the licenses
 * of a user and the site activations of a license (since contract 1.1.0).
 *
 * Every method runs SELECT queries only and returns public fields only: never
 * a license key, any part of it (key prefix), its hash, an email address, a
 * site address or other identifier of an activated site (installation ID),
 * an IP address, payment data or an installation secret. Changing a license
 * stays with the plugin's own screens and APIs (capabilities `wplc_*`,
 * nonces); this class offers no way to do it. Part of the hook contract
 * (docs/LICENSE-EVENTS.md).
 */
final class LicenseReader {

	/** Columns read from the licenses table (no key, key prefix or key hash). */
	private const COLUMNS = 'id, customer_id, product_key, plan_key, status, paid_until, renewal_enabled, cancel_at_period_end';

	/** Most licenses for_user() returns. */
	private const USER_LIMIT = 200;

	/** Columns activations() reads to resolve the live-site limit (no key, key prefix or key hash). */
	private const LIMIT_COLUMNS = 'id, product_key, plan_key, status, billing_interval, source_order_id, source_order_item_id';

	/** Most activations activations() lists. */
	public const ACTIVATION_LIMIT = 50;

	/**
	 * Public summary of one license.
	 *
	 * @param int $license_id       License ID from a license action.
	 * @param int $customer_user_id Optional owner to narrow the lookup; zero for any.
	 * @return array{license_id:int,product_key:string,plan_key:string,status:string,access:bool,expires_at:?string,access_until:?string,customer_user_id:int}|null
	 */
	public static function get( int $license_id, int $customer_user_id = 0 ): ?array {
		$row = self::row( $license_id, $customer_user_id );

		return null === $row ? null : self::summary( $row );
	}

	/**
	 * Stored status of a license (active, past_due, suspended, expired, revoked).
	 *
	 * @param int $license_id       License ID.
	 * @param int $customer_user_id Optional owner; zero for any.
	 * @return string|null Null for an unknown license.
	 */
	public static function status( int $license_id, int $customer_user_id = 0 ): ?string {
		$license = self::get( $license_id, $customer_user_id );

		return null === $license ? null : $license['status'];
	}

	/**
	 * Product and plan of a license.
	 *
	 * @param int $license_id       License ID.
	 * @param int $customer_user_id Optional owner; zero for any.
	 * @return array{product_key:string,plan_key:string}|null
	 */
	public static function plan( int $license_id, int $customer_user_id = 0 ): ?array {
		$license = self::get( $license_id, $customer_user_id );

		return null === $license ? null : array(
			'product_key' => $license['product_key'],
			'plan_key' => $license['plan_key'],
		);
	}

	/**
	 * End of the paid period in UTC (ISO 8601), null for none or an unknown license.
	 *
	 * @param int $license_id       License ID.
	 * @param int $customer_user_id Optional owner; zero for any.
	 * @return string|null
	 */
	public static function expires_at( int $license_id, int $customer_user_id = 0 ): ?string {
		$license = self::get( $license_id, $customer_user_id );

		return null === $license ? null : $license['expires_at'];
	}

	/**
	 * Entitlements the license grants now (key => value), as the license API reports them.
	 *
	 * Empty when the license grants no access (ended, suspended, revoked) or is unknown.
	 *
	 * @param int $license_id       License ID.
	 * @param int $customer_user_id Optional owner; zero for any.
	 * @return array<string,mixed>
	 */
	public static function entitlements( int $license_id, int $customer_user_id = 0 ): array {
		global $wpdb;

		$row = self::row( $license_id, $customer_user_id );
		if ( null === $row ) {
			return array();
		}
		$now = time();
		if ( ! LicenseLifecycle::has_access( $row, $now ) ) {
			return array();
		}
		$tables = Schema::table_names();
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT entitlement_key, value_json FROM %i WHERE license_id = %d AND status = %s AND (ends_at IS NULL OR ends_at > %s) ORDER BY entitlement_key',
				$tables['entitlements'],
				(int) $row['id'],
				'active',
				LicenseLifecycle::entitlement_cutoff( $row, $now )
			),
			ARRAY_A
		);
		$entitlements = array();
		foreach ( is_array( $rows ) ? $rows : array() as $entitlement ) {
			$value = json_decode( (string) $entitlement['value_json'], true );
			if ( null !== $value || 'null' === trim( (string) $entitlement['value_json'] ) ) {
				$entitlements[ (string) $entitlement['entitlement_key'] ] = $value;
			}
		}

		return $entitlements;
	}

	/**
	 * Whether the license grants a boolean entitlement now.
	 *
	 * @param int    $license_id       License ID.
	 * @param string $entitlement_key  Entitlement key, e.g. `acme_reports.pdf_export`.
	 * @param int    $customer_user_id Optional owner; zero for any.
	 * @return bool
	 */
	public static function is_entitled( int $license_id, string $entitlement_key, int $customer_user_id = 0 ): bool {
		$entitlements = self::entitlements( $license_id, $customer_user_id );

		return isset( $entitlements[ $entitlement_key ] ) && true === $entitlements[ $entitlement_key ];
	}

	/**
	 * Licenses owned by a WordPress user, newest first (at most 200).
	 *
	 * @param int    $user_id     WordPress user ID.
	 * @param string $product_key Optional product key to filter by.
	 * @return array<int,array{license_id:int,product_key:string,plan_key:string,status:string,access:bool,expires_at:?string,access_until:?string,customer_user_id:int}>
	 */
	public static function for_user( int $user_id, string $product_key = '' ): array {
		global $wpdb;

		if ( $user_id < 1 ) {
			return array();
		}
		$tables = Schema::table_names();
		$rows   = '' === $product_key
			? $wpdb->get_results(
				$wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE customer_id = %d AND status <> %s ORDER BY id DESC LIMIT %d', $tables['licenses'], $user_id, 'pending', self::USER_LIMIT ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- COLUMNS is a constant.
				ARRAY_A
			)
			: $wpdb->get_results(
				$wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE customer_id = %d AND product_key = %s AND status <> %s ORDER BY id DESC LIMIT %d', $tables['licenses'], $user_id, $product_key, 'pending', self::USER_LIMIT ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- COLUMNS is a constant.
				ARRAY_A
			);

		return array_map( array( self::class, 'summary' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Site activations of a license: limit, use per environment and the active activations.
	 *
	 * `limit` is the live-site limit the activation API enforces (at least 1; null is reserved
	 * for "unlimited", which the plugin does not offer today). `used` counts the active live
	 * sites, the ones that count against `limit`; staging and development sites have limits of
	 * their own and are counted in `by_environment` only. `activations` lists the active
	 * activations, newest first, at most ACTIVATION_LIMIT (50); the counts cover all of them.
	 * Environments carry the public names of the hook contract (`live`, `staging`,
	 * `development`, as in `wplc/activation_created`). Times are UTC, `Y-m-d H:i:s`.
	 *
	 * Never a site address, installation ID, key, key hash, IP address or email address.
	 *
	 * @since 0.2.0 (contract 1.1.0)
	 *
	 * @param int $license_id License ID.
	 * @return array{license_id:int,limit:?int,used:int,by_environment:array{live:int,staging:int,development:int},activations:array<int,array{activation_id:int,environment:string,activated_at:string,last_seen_at:?string}>}|null
	 *         Null for an unknown (or still pending) license.
	 */
	public static function activations( int $license_id ): ?array {
		global $wpdb;

		if ( $license_id < 1 ) {
			return null;
		}
		$tables  = Schema::table_names();
		$license = $wpdb->get_row(
			$wpdb->prepare( 'SELECT ' . self::LIMIT_COLUMNS . ' FROM %i WHERE id = %d AND status <> %s LIMIT 1', $tables['licenses'], $license_id, 'pending' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- LIMIT_COLUMNS is a constant.
			ARRAY_A
		);
		if ( ! is_array( $license ) ) {
			return null;
		}

		$by_environment = array(
			'live'        => 0,
			'staging'     => 0,
			'development' => 0,
		);
		$counts         = $wpdb->get_results(
			$wpdb->prepare( 'SELECT environment, COUNT(*) AS sites FROM %i WHERE license_id = %d AND status = %s GROUP BY environment', $tables['activations'], $license_id, 'active' ),
			ARRAY_A
		);
		foreach ( is_array( $counts ) ? $counts : array() as $count ) {
			$by_environment[ LicenseEvents::environment( (string) $count['environment'] ) ] += (int) $count['sites'];
		}

		$rows        = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, environment, activated_at, last_seen_at FROM %i WHERE license_id = %d AND status = %s ORDER BY id DESC LIMIT %d', $tables['activations'], $license_id, 'active', self::ACTIVATION_LIMIT ),
			ARRAY_A
		);
		$activations = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$last_seen     = $row['last_seen_at'] ?? null;
			$activations[] = array(
				'activation_id' => (int) $row['id'],
				'environment'   => LicenseEvents::environment( (string) $row['environment'] ),
				'activated_at'  => (string) $row['activated_at'],
				'last_seen_at'  => is_string( $last_seen ) && '' !== $last_seen ? $last_seen : null,
			);
		}

		return array(
			'license_id'     => (int) $license['id'],
			'limit'          => ActivationService::site_limit( (int) $license['id'], $license ),
			'used'           => $by_environment['live'],
			'by_environment' => $by_environment,
			'activations'    => $activations,
		);
	}

	/**
	 * Find the license row.
	 *
	 * @param int $license_id       License ID.
	 * @param int $customer_user_id Optional owner; zero for any.
	 * @return array<string,mixed>|null
	 */
	private static function row( int $license_id, int $customer_user_id ): ?array {
		global $wpdb;

		if ( $license_id < 1 ) {
			return null;
		}
		$tables = Schema::table_names();
		$row    = $customer_user_id > 0
			? $wpdb->get_row(
				$wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE id = %d AND customer_id = %d AND status <> %s LIMIT 1', $tables['licenses'], $license_id, $customer_user_id, 'pending' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- COLUMNS is a constant.
				ARRAY_A
			)
			: $wpdb->get_row(
				$wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE id = %d AND status <> %s LIMIT 1', $tables['licenses'], $license_id, 'pending' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- COLUMNS is a constant.
				ARRAY_A
			);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Public fields of a license row.
	 *
	 * @param array<string,mixed> $row License row.
	 * @return array{license_id:int,product_key:string,plan_key:string,status:string,access:bool,expires_at:?string,access_until:?string,customer_user_id:int}
	 */
	private static function summary( array $row ): array {
		$access = EntitlementService::access_fields( $row );

		return array(
			'license_id' => (int) $row['id'],
			'product_key' => (string) $row['product_key'],
			'plan_key' => (string) $row['plan_key'],
			'status' => (string) $row['status'],
			'access' => (bool) $access['access'],
			'expires_at' => self::iso( $row['paid_until'] ?? null ),
			'access_until' => self::iso( $access['access_until'] ),
			'customer_user_id' => (int) $row['customer_id'],
		);
	}

	/**
	 * 'Y-m-d H:i:s' (UTC) to ISO 8601.
	 *
	 * @param mixed $value Stored datetime.
	 * @return string|null
	 */
	private static function iso( $value ): ?string {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}
		$time = strtotime( $value . ' UTC' );

		return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}
}
