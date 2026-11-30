<?php
/**
 * Uninstall handler.
 *
 * License, activation, renewal and audit data are business records and are
 * deliberately kept when the plugin is deleted. Removed are scheduled work and
 * the plugin's working state (cursors, heartbeats, gap flags).
 *
 * What stays after "Delete" in the plugin list, on every site of a network:
 * - the {prefix}wplc_* tables,
 * - the options wplc_schema_version, wplc_reminder_log_version, wplc_settings,
 *   wplc_site_fingerprint, wplc_rewrite_version, wplc_release_product_slugs,
 *   wplc_sites_endpoint_rules, wplc_entitlement_catalog, wplc_bundled_catalogs (which
 *   shipped catalog files were read), wplc_response_signing_key,
 *   wplc_response_signing_key_id and wplc_response_signing_key_next (the
 *   signing key the delivered add-ons verify responses with and a prepared
 *   successor),
 * - uploaded packages in wp-content/uploads/wplc-packages/ (or the directory
 *   set with the wplc_package_storage_dir filter),
 * - order and order item meta (_wplc_*) and the refund markers.
 *
 * To remove the tables and options as well, either choose "Delete tables and
 * options" under License settings → Operations → "When the plugin is deleted"
 * (per site, with a confirmation; default: keep), or define this in
 * wp-config.php before deleting the plugin:
 *
 *     define( 'WPLC_REMOVE_ALL_DATA', true );
 *
 * Package files and order meta are never removed automatically.
 *
 * @package WPLC
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'wplc_uninstall_site' ) ) {
	/**
	 * Clean up the current site.
	 *
	 * @param bool $remove_data Whether tables and all options are removed as well.
	 * @return void
	 */
	function wplc_uninstall_site( $remove_data = false ) {
		global $wpdb;

		// Every WP-Cron event of the plugin, also single events with arguments (renewal, grace end,
		// Stripe event, plan upgrade): wp_clear_scheduled_hook() only removes events with equal arguments.
		$hooks = array( 'wplc_daily_lifecycle', 'wplc_cleanup_security_rows', 'wplc_send_reminders' );
		$cron  = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		foreach ( is_array( $cron ) ? $cron : array() as $events ) {
			foreach ( array_keys( is_array( $events ) ? $events : array() ) as $hook ) {
				$hook = (string) $hook;
				if ( 0 === strpos( $hook, 'wplc_' ) || 0 === strpos( $hook, 'wplc/' ) ) {
					$hooks[] = $hook;
				}
			}
		}
		foreach ( array_unique( $hooks ) as $hook ) {
			wp_unschedule_hook( $hook );
		}

		// Action Scheduler refuses to work before its data store is initialized (it is on a normal uninstall request).
		// On a network, sites without WooCommerce have no Action Scheduler tables (T-61).
		$actions_table = isset( $wpdb->actionscheduler_actions ) ? (string) $wpdb->actionscheduler_actions : '';
		$has_actions   = '' === $actions_table || $actions_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $actions_table ) ) );
		if ( $has_actions && function_exists( 'as_unschedule_all_actions' ) && ( ! is_callable( array( 'ActionScheduler', 'is_initialized' ) ) || ActionScheduler::is_initialized() ) ) {
			as_unschedule_all_actions( '', array(), 'wplc' );
		}

		$working_state = array(
			'wplc_reminder_cursor',
			// E8b: the plugin's own license (client library, prefix wplc_vendor).
			'wplc_vendor_license',
			'wplc_vendor_license_state',
			'wplc_vendor_license_route',
			'wplc_vendor_update_meta',
			'wplc_deactivated_at',
			// Former heartbeat options, folded into wplc_last_run by schema step 19.
			'wplc_last_daily_run',
			'wplc_job_heartbeats',
			'wplc_job_failures',
			// Cached list of the license products; rebuilt from the catalog.
			'wplc_license_product_ids',
			'wplc_gap_window',
			'wplc_health_alert_mail_date',
			'wplc_gap_reconciled_orders',
			'wplc_gap_reconcile_cursor',
			'wplc_billing_paused_since',
			'wplc_site_guard_keep_paused',
			'wplc_schema_last_error',
			'wplc_schema_error',
			'wplc_last_run',
			'wplc_webhook_rejected',
			'wplc_schema_verified',
		);
		foreach ( $working_state as $option ) {
			delete_option( $option );
		}
		// The plugin's transients (key sample, lock counters, cached catalog and package checks) through the
		// transient API, so a persistent object cache forgets them too: first the fixed names (with an object
		// cache they are not in the options table), then every one found in the table.
		$transients = array( 'wplc_key_sample', 'wplc_key_note_synced', 'wplc_review_menu_count', 'wplc_package_storage_probe', 'wplc_package_dir_exposure', 'wplc_license_product_ids' );
		$stored     = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_wplc_' ) . '%' ) );
		foreach ( is_array( $stored ) ? $stored : array() as $option_name ) {
			$transients[] = substr( (string) $option_name, strlen( '_transient_' ) );
		}
		foreach ( array_unique( $transients ) as $transient ) {
			delete_transient( $transient );
		}
		// Leftovers the API did not reach, and the cursors of the former privacy eraser (one option per user).
		foreach ( array( 'wplc_privacy_eraser_cursor_', '_transient_wplc_', '_transient_timeout_wplc_' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		}
		wp_cache_delete( 'alloptions', 'options' );

		if ( ! $remove_data ) {
			return;
		}

		$tables = array( 'products', 'plans', 'licenses', 'activations', 'entitlements', 'renewals', 'download_tokens', 'event_inbox', 'request_nonces', 'request_limits', 'audit_log', 'releases', 'package_streams', 'consents', 'reminder_log', 'license_members', 'webhook_endpoints', 'webhook_deliveries' );
		foreach ( $tables as $table ) {
			$name = $wpdb->prefix . 'wplc_' . $table;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed table names, explicit opt-in.
			$wpdb->query( "DROP TABLE IF EXISTS `{$name}`" );
		}
		// Also the version options: a later reinstall must create the tables again.
		foreach ( array( 'wplc_schema_version', 'wplc_reminder_log_version', 'wplc_settings', 'wplc_site_fingerprint', 'wplc_rewrite_version', 'wplc_response_signing_key', 'wplc_response_signing_key_id', 'wplc_response_signing_key_next', 'wplc_release_product_slugs', 'wplc_sites_endpoint_rules', 'wplc_entitlement_catalog', 'wplc_bundled_catalogs', 'wplc_bundled_catalogs_claim', 'wplc_key_first_seen', 'wplc_setup_rules_decided', 'wplc_webhook_events', 'wplc_webhook_auto_disabled', 'wplc_secret_format_migration' ) as $option ) {
			delete_option( $option );
		}
	}
}

if ( ! function_exists( 'wplc_uninstall_remove_data' ) ) {
	/**
	 * Whether the data of the current site is removed: the constant, or the setting
	 * "When the plugin is deleted" = "Delete tables and options" of this site. Default: keep.
	 *
	 * @return bool
	 */
	function wplc_uninstall_remove_data(): bool {
		if ( defined( 'WPLC_REMOVE_ALL_DATA' ) && true === WPLC_REMOVE_ALL_DATA ) {
			return true;
		}
		// The plugin's classes are not loaded during uninstall: read the option itself.
		$settings = get_option( 'wplc_settings', array() );

		return is_array( $settings ) && isset( $settings['uninstall_data'] ) && 'delete' === $settings['uninstall_data'];
	}
}

if ( is_multisite() && function_exists( 'get_sites' ) ) {
	// Scheduled events and options are per site; without the loop the sub-sites keep theirs.
	$wplc_site_ids = get_sites(
		array(
			'fields'     => 'ids',
			'number'     => 0,
			'network_id' => get_current_network_id(),
		)
	);
	foreach ( (array) $wplc_site_ids as $wplc_site_id ) {
		switch_to_blog( (int) $wplc_site_id );
		wplc_uninstall_site( wplc_uninstall_remove_data() );
		restore_current_blog();
	}
	// Network-wide transients (the release check `wplc_self_update`, A-42; and leftovers of other versions).
	global $wpdb;
	$wplc_site_transients = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_site_transient_wplc_' ) . '%' ) );
	foreach ( is_array( $wplc_site_transients ) ? $wplc_site_transients : array() as $wplc_site_transient ) {
		delete_site_transient( substr( (string) $wplc_site_transient, strlen( '_site_transient_' ) ) );
	}
} else {
	wplc_uninstall_site( wplc_uninstall_remove_data() );
	// Cached answer of the release check (A-42); stored as a site option on a single site.
	delete_site_transient( 'wplc_self_update' );
}
