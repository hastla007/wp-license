<?php
/**
 * Releasing site activations for other plugins in the shop (wplc_release_activations_v1()).
 *
 * @package WPLC
 */

namespace WPLC\Events;

use WPLC\Admin\Capabilities;
use WPLC\Admin\SupportActions;
use WPLC\Infrastructure\Database\Schema;
use WPLC\License\ActivationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The implementation behind the global function wplc_release_activations_v1()
 * (contract 1.1.0, docs/EXTENSION-POINTS.md).
 *
 * A support plugin in the same WordPress (for example a helpdesk sidebar)
 * releases site activations of a license without the admin screen and without
 * touching the plugin's tables. It runs the same code as the bulk action
 * "Release all site activations" (ActivationManager::release_for_license()), so
 * the audit entries (`admin_site_released` per activation, `admin_sites_released`
 * on the license, with actor and reason) and the action `wplc/activation_removed`
 * (initiator `support`) are the same. The actor needs the capability of the
 * action slug `manage_licenses` (`wplc_manage_licenses`, filter `wplc_capability`).
 *
 * Error messages are developer-facing English like the error messages of the
 * license API; the consumer maps the codes to its own texts.
 */
final class ActivationRelease {

	/**
	 * Release site activations of a license.
	 *
	 * @param int                 $license_id License ID.
	 * @param array<string,mixed> $args       `reason` (required, non-empty; sanitized and cut to 255
	 *                                        characters), `activation_ids` (int[]; empty or missing for
	 *                                        every active activation of the license), `actor_id`
	 *                                        (default: the current user).
	 * @return array{released:int,remaining:int}|\WP_Error
	 */
	public static function release( int $license_id, array $args = array() ) {
		$actor_id = array_key_exists( 'actor_id', $args ) && is_numeric( $args['actor_id'] ) ? (int) $args['actor_id'] : get_current_user_id();
		if ( $actor_id < 1 || ! user_can( $actor_id, Capabilities::cap( 'manage_licenses' ) ) ) {
			return new \WP_Error( 'wplc_forbidden', 'The acting user may not release site activations.', array( 'status' => 403 ) );
		}

		$reason = isset( $args['reason'] ) && is_scalar( $args['reason'] ) ? SupportActions::limit_reason( sanitize_text_field( (string) $args['reason'] ) ) : '';
		if ( '' === $reason ) {
			return new \WP_Error( 'wplc_reason_required', 'A reason is required to release site activations.', array( 'status' => 400 ) );
		}

		if ( ! self::license_exists( $license_id ) ) {
			return new \WP_Error( 'wplc_license_not_found', 'The license was not found.', array( 'status' => 404 ) );
		}

		$requested = self::requested_ids( $args['activation_ids'] ?? array() );
		if ( null === $requested ) {
			return new \WP_Error( 'wplc_activation_not_found', 'The activation IDs must be positive integers.', array( 'status' => 404 ) );
		}
		if ( array() !== $requested ) {
			$missing = array_values( array_diff( $requested, self::ids_of_license( $license_id, $requested ) ) );
			if ( array() !== $missing ) {
				return new \WP_Error(
					'wplc_activation_not_found',
					'At least one activation does not belong to this license.',
					array(
						'status'         => 404,
						'activation_ids' => $missing,
					)
				);
			}
		}

		$result = ActivationManager::release_for_license( $license_id, array() === $requested ? null : $requested, $reason, $actor_id );
		if ( null === $result ) {
			return new \WP_Error( 'wplc_license_busy', 'The license is being processed right now. Retry shortly.', array( 'status' => 503 ) );
		}

		return $result;
	}

	/**
	 * Requested activation IDs, unique; null when one is not a positive integer.
	 *
	 * @param mixed $value `activation_ids` argument.
	 * @return int[]|null
	 */
	private static function requested_ids( $value ): ?array {
		if ( null === $value || '' === $value ) {
			return array();
		}
		$ids = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $id ) {
			if ( is_int( $id ) ? $id < 1 : ! ( is_string( $id ) && ctype_digit( $id ) && (int) $id > 0 ) ) {
				return null;
			}
			$ids[ (int) $id ] = true;
		}

		return array_keys( $ids );
	}

	/**
	 * Whether a license with this ID exists (any status).
	 *
	 * @param int $license_id License ID.
	 * @return bool
	 */
	private static function license_exists( int $license_id ): bool {
		global $wpdb;

		if ( $license_id < 1 ) {
			return false;
		}
		$tables = Schema::table_names();

		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d LIMIT 1', $tables['licenses'], $license_id ) );
	}

	/**
	 * Which of the given activation IDs belong to the license (any status).
	 *
	 * @param int   $license_id License ID.
	 * @param int[] $ids        Activation IDs.
	 * @return int[]
	 */
	private static function ids_of_license( int $license_id, array $ids ): array {
		global $wpdb;

		$tables       = Schema::table_names();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d per ID, passed as one array.
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE license_id = %d AND id IN ({$placeholders})", array_merge( array( $tables['activations'], $license_id ), $ids ) ) );

		return array_map( 'intval', is_array( $found ) ? $found : array() );
	}
}
