<?php
/**
 * Shared deactivation of product installations.
 *
 * @package WPLC
 */

namespace WPLC\License;

use WPLC\Events\AfterCommit;
use WPLC\Events\LicenseEvents;
use WPLC\Infrastructure\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single code path for deactivating an activation from the REST API, the
 * customer portal, and the admin screens.
 */
final class ActivationManager {

	/** Audit action of one site activation released by support. */
	public const AUDIT_SITE_RELEASED = 'admin_site_released';

	/** Audit action of the summary entry on the license after support released several sites. */
	public const AUDIT_SITES_RELEASED = 'admin_sites_released';

	/**
	 * Release active site activations of one license on behalf of support.
	 *
	 * The shared path of the bulk action "Release all site activations" and of
	 * wplc_release_activations_v1(): takes the activation lock of the license,
	 * releases live sites first (a live site takes its staging sites with it),
	 * writes `admin_site_released` per activation and, when anything was to be
	 * released, one `admin_sites_released` entry on the license (active sites
	 * before and after). `wplc/activation_removed` fires per activation after
	 * the lock is released. Nothing is written when no selected activation is
	 * active.
	 *
	 * @param int        $license_id     License ID.
	 * @param int[]|null $activation_ids Activations to release; null for every active one of the license.
	 *                                   IDs of other licenses and inactive activations are skipped.
	 * @param string     $reason         Reason (already sanitized and cut to the stored length).
	 * @param int        $actor_user_id  Acting user.
	 * @return array{released:int,remaining:int}|null Ended activations (staging sites that ended with
	 *                                                 their live site included) and active ones left;
	 *                                                 null when the license is busy (lock not granted).
	 */
	public static function release_for_license( int $license_id, ?array $activation_ids, string $reason, int $actor_user_id ): ?array {
		global $wpdb;

		$tables = Schema::table_names();
		$lock   = self::lock_name( $license_id );
		self::use_primary_database();
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 5 ) );
		if ( '1' !== (string) $locked ) {
			return null;
		}

		// Site events raised under the activation lock fire after it is released.
		AfterCommit::hold();
		try {
			$before = self::active_count( $license_id );
			$ids    = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT id FROM {$tables['activations']} WHERE license_id = %d AND status = %s ORDER BY staging_parent_id IS NOT NULL, id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema::table_names(), values prepared.
						$license_id,
						'active'
					)
				)
			);
			if ( null !== $activation_ids ) {
				$ids = array_values( array_intersect( $ids, array_map( 'intval', $activation_ids ) ) );
			}
			if ( ! $ids ) {
				return array(
					'released'  => 0,
					'remaining' => $before,
				);
			}
			foreach ( $ids as $activation_id ) {
				self::deactivate_while_locked( $activation_id, $reason, $actor_user_id, self::AUDIT_SITE_RELEASED );
			}
			$left = self::active_count( $license_id );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			AfterCommit::release();
		}

		AuditLog::record(
			self::AUDIT_SITES_RELEASED,
			'license',
			$license_id,
			$reason,
			array( 'active_sites' => $before ),
			array( 'active_sites' => $left ),
			$actor_user_id
		);

		return array(
			'released'  => max( 0, $before - $left ),
			'remaining' => $left,
		);
	}

	/**
	 * Number of active activations of a license (every environment).
	 *
	 * @param int $license_id License ID.
	 * @return int
	 */
	private static function active_count( int $license_id ): int {
		global $wpdb;

		$tables = Schema::table_names();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tables['activations']} WHERE license_id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema::table_names(), values prepared.
				$license_id,
				'active'
			)
		);
	}

	/**
	 * Deactivate an active activation and its active staging children.
	 *
	 * Takes the per-license advisory lock so a staging activation cannot be
	 * created for a parent that is being deactivated at the same moment.
	 *
	 * @param int    $activation_id Activation ID.
	 * @param string $reason Human-readable reason (redacted by the audit log).
	 * @param int    $actor_user_id Acting user, or zero for system/API events.
	 * @param string $audit_action Audit action of the requested activation.
	 * @return bool False when the activation is not active, the license is busy, or the database failed.
	 */
	public static function deactivate( int $activation_id, string $reason, int $actor_user_id = 0, string $audit_action = 'site_deactivated' ): bool {
		global $wpdb;

		if ( $activation_id < 1 ) {
			return false;
		}

		$tables = Schema::table_names();
		$license_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT license_id FROM {$tables['activations']} WHERE id = %d AND status = %s LIMIT 1",
				$activation_id,
				'active'
			)
		);
		if ( null === $license_id ) {
			return false;
		}

		$lock_name = self::lock_name( (int) $license_id );
		self::use_primary_database();
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $locked ) {
			return false;
		}

		// Site events raised under the activation lock fire after it is released.
		AfterCommit::hold();
		try {
			return self::deactivate_while_locked( $activation_id, $reason, $actor_user_id, $audit_action );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			AfterCommit::release();
		}
	}

	/**
	 * Deactivate without acquiring the per-license lock.
	 *
	 * Only for callers that already hold the lock returned by lock_name() for
	 * the activation's license (the REST activation and deactivation handlers).
	 * Such a caller wraps its lock in AfterCommit::hold() and ::release(), so
	 * `wplc/activation_removed` fires after the lock is released.
	 *
	 * @param int    $activation_id Activation ID.
	 * @param string $reason Human-readable reason.
	 * @param int    $actor_user_id Acting user, or zero.
	 * @param string $audit_action Audit action of the requested activation.
	 * @param int    $reparent_to Activation that takes over the active staging children (B-167); zero deactivates them.
	 * @return bool
	 */
	public static function deactivate_while_locked( int $activation_id, string $reason, int $actor_user_id = 0, string $audit_action = 'site_deactivated', int $reparent_to = 0 ): bool {
		global $wpdb;

		$tables = Schema::table_names();
		$activation = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id,license_id,site_url,environment FROM {$tables['activations']} WHERE id = %d AND status = %s LIMIT 1",
				$activation_id,
				'active'
			),
			ARRAY_A
		);
		if ( ! is_array( $activation ) ) {
			return false;
		}

		if ( ! self::compare_and_set( $activation_id ) ) {
			return false;
		}
		AuditLog::record(
			'' === sanitize_key( $audit_action ) ? 'site_deactivated' : $audit_action,
			'activation',
			$activation_id,
			$reason,
			array(
				'status' => 'active',
				'license_id' => (int) $activation['license_id'],
				'environment' => (string) $activation['environment'],
				'site_url' => (string) $activation['site_url'],
			),
			array( 'status' => 'deactivated' ),
			$actor_user_id
		);
		LicenseEvents::activation_removed( (int) $activation['license_id'], $activation_id, (string) $activation['environment'], (string) $audit_action, $reason, $actor_user_id );

		// A staging site is only licensed through its live parent.
		$children = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,site_url FROM {$tables['activations']} WHERE staging_parent_id = %d AND license_id = %d AND status = %s",
				$activation_id,
				(int) $activation['license_id'],
				'active'
			),
			ARRAY_A
		);
		foreach ( is_array( $children ) ? $children : array() as $child ) {
			if ( $reparent_to > 0 ) {
				// The live site activated again with a new installation ID: its
				// staging copy stays licensed through the new activation.
				$moved = $wpdb->update(
					$tables['activations'],
					array( 'staging_parent_id' => $reparent_to ),
					array( 'id' => (int) $child['id'], 'status' => 'active', 'staging_parent_id' => $activation_id ),
					array( '%d' ),
					array( '%d', '%s', '%d' )
				);
				if ( 1 === $moved ) {
					AuditLog::record(
						'staging_reparented',
						'activation',
						(int) $child['id'],
						'Staging site linked to the new activation of its live site',
						array( 'parent_activation_id' => $activation_id, 'license_id' => (int) $activation['license_id'] ),
						array( 'parent_activation_id' => $reparent_to ),
						$actor_user_id
					);
				}
				continue;
			}
			if ( ! self::compare_and_set( (int) $child['id'] ) ) {
				continue;
			}
			AuditLog::record(
				'site_deactivated',
				'activation',
				(int) $child['id'],
				AuditReason::STAGING_DEACTIVATED_WITH_LIVE,
				array(
					'status' => 'active',
					'license_id' => (int) $activation['license_id'],
					'environment' => 'staging',
					'site_url' => (string) $child['site_url'],
				),
				array( 'status' => 'deactivated', 'parent_activation_id' => $activation_id ),
				$actor_user_id
			);
			// The staging copy ends with its live site, on behalf of the same initiator.
			LicenseEvents::activation_removed( (int) $activation['license_id'], (int) $child['id'], 'staging', (string) $audit_action, $reason, $actor_user_id );
		}

		return true;
	}

	/**
	 * Name of the MySQL advisory lock that serializes activation changes of one license.
	 *
	 * @param int $license_id License ID.
	 * @return string
	 */
	public static function lock_name( int $license_id ): string {
		return 'wplc_' . substr( hash( 'sha256', \WPLC\Infrastructure\Database\Schema::lock_scope() . '|license:' . $license_id ), 0, 48 );
	}

	/**
	 * Send the following queries of this request to the primary database (B-24).
	 *
	 * With read/write splitting (HyperDB, LudicrousDB) GET_LOCK() and the
	 * counting SELECTs could otherwise run on different servers, which makes
	 * the site limit bypassable. A no-op for the stock wpdb.
	 *
	 * @return void
	 */
	public static function use_primary_database(): void {
		global $wpdb;

		if ( is_object( $wpdb ) && method_exists( $wpdb, 'send_reads_to_master' ) ) {
			$wpdb->send_reads_to_master();
		}
	}

	/**
	 * Check that the database server grants named locks (B-165).
	 *
	 * Activation, deactivation and renewals depend on GET_LOCK(). When the
	 * server refuses it (proxy in transaction mode, missing privilege), every
	 * activation answers 503 `retry_later`. The diagnostics page and the
	 * activation routine can call this and warn.
	 *
	 * @return bool True when a lock could be taken and released.
	 */
	public static function lock_self_test(): bool {
		global $wpdb;

		self::use_primary_database();
		$lock_name = 'wplc_' . substr( hash( 'sha256', Schema::lock_scope() . '|self-test:' . wp_generate_uuid4() ), 0, 48 );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
		if ( '1' !== (string) $locked ) {
			return false;
		}
		$released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );

		return '1' === (string) $released;
	}

	/**
	 * Flip one activation from active to deactivated.
	 *
	 * @param int $activation_id Activation ID.
	 * @return bool True only when this call changed the row.
	 */
	private static function compare_and_set( int $activation_id ): bool {
		global $wpdb;

		$tables = Schema::table_names();
		$now = gmdate( 'Y-m-d H:i:s' );
		$updated = $wpdb->update(
			$tables['activations'],
			array( 'status' => 'deactivated', 'deactivated_at' => $now ),
			array( 'id' => $activation_id, 'status' => 'active' ),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);

		return 1 === $updated;
	}
}
