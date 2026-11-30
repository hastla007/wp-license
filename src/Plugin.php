<?php
/**
 * Main plugin loader.
 *
 * @package WPLC
 */

namespace WPLC;

use WPLC\CLI\RotateInstallationSecretsCommand;
use WPLC\CLI\SigningKeyCommand;
use WPLC\CLI\RecoverLicenseKeyIdsCommand;
use WPLC\Catalog\ProductEditor;
use WPLC\Infrastructure\Database\Schema;
use WPLC\License\LicenseIssuer;
use WPLC\License\LicenseLifecycle;
use WPLC\Api\V1\Routes;
use WPLC\Account\CustomerPortal;
use WPLC\Account\SiteOverview;
use WPLC\Admin\LicenseAdmin;
use WPLC\Admin\Diagnostics;
use WPLC\Admin\CatalogCsv;
use WPLC\Admin\CatalogFileAdmin;
use WPLC\Admin\KeyConfigurationNotice;
use WPLC\Admin\ReleaseAdmin;
use WPLC\Update\ReleaseRegistry;
use WPLC\Update\PackageStream;
use WPLC\Update\CustomerDownload;
use WPLC\Billing\RecurringConsent;
use WPLC\Billing\BlockCheckoutConsent;
use WPLC\Billing\WithdrawalConsent;
use WPLC\Compatibility\Requirements;
use WPLC\Billing\ManualRenewal;
use WPLC\Billing\PlanUpgrade;
use WPLC\Billing\RenewalProcessor;
use WPLC\Gateway\StripeRecurringAdapter;
use WPLC\Privacy\PersonalData;
use WPLC\Notifications\Notifications;
use WPLC\Maintenance\Retention;
use WPLC\Maintenance\SiteGuard;
use WPLC\Maintenance\GapGuard;
use WPLC\Maintenance\GapReconciler;
use WPLC\Maintenance\DailyRunner;
use WPLC\Maintenance\Orphans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots the plugin after WordPress has loaded its active plugins.
 */
final class Plugin {

	/**
	 * Option with the unix time of the last deactivation (start of a processing gap).
	 */
	public const DEACTIVATED_OPTION = 'wplc_deactivated_at';

	/**
	 * Cron hooks of the plugin.
	 *
	 * @var string[]
	 */
	private const CRON_HOOKS = array( 'wplc_daily_lifecycle', 'wplc_cleanup_security_rows', 'wplc_send_reminders' );

	/**
	 * Action Scheduler hooks that are withdrawn on deactivation: continuation runs and mail
	 * retries. They would be used up without effect while the plugin is off, and a mail must
	 * not be sent late after reactivation. Renewal, grace-end and Stripe jobs stay queued;
	 * what is used up meanwhile is queued again by the daily run and the gap reconciliation.
	 *
	 * @var string[]
	 */
	private const QUEUED_HOOKS = array(
		'wplc_send_reminders',
		'wplc_retry_license_email',
		'wplc_expire_due_licenses',
		// One action per job of a split daily run; the next daily run queues them again.
		'wplc_daily_job',
	);

	/**
	 * True while for_each_site() visits the other sites of a network activation.
	 *
	 * @var bool
	 */
	private static $visiting_other_site = false;

	/**
	 * Whether this plugin is still active according to the database, bypassing the object cache.
	 *
	 * Recurring events are (re)scheduled on every request. A request that loaded the plugin while it was
	 * active can reach that point after the plugin was deactivated or uninstalled in another request
	 * (Action Scheduler loopback, WP-Cron spawn); it must not bring the events back. Only called when an
	 * event is missing, so the direct query is rare.
	 *
	 * @return bool
	 */
	public static function is_active_in_database(): bool {
		global $wpdb;
		if ( ! defined( 'WPLC_FILE' ) || ! function_exists( 'plugin_basename' ) ) {
			return true;
		}
		$basename = plugin_basename( WPLC_FILE );
		$active   = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'active_plugins' ) ) );
		if ( is_array( $active ) && in_array( $basename, $active, true ) ) {
			return true;
		}
		if ( is_multisite() ) {
			$network = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d", 'active_sitewide_plugins', get_current_network_id() ) ) );
			return is_array( $network ) && isset( $network[ $basename ] );
		}

		return false;
	}

	/**
	 * Validate activation requirements before enabling the plugin.
	 *
	 * @param bool $network_wide Whether the plugin is activated for the whole network.
	 * @return void
	 */
	public static function activate( $network_wide = false ): void {
		// Activation runs after plugins_loaded, so on_plugins_loaded() has not loaded
		// the translations yet; the messages below must not appear in English.
		self::load_textdomain();
		// WordPress itself refuses the activation below `Requires PHP`; this is the second line of defence.
		if ( ! Requirements::php_is_supported() ) {
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: minimum PHP version. */
						__( 'WP License Captain requires PHP %s or later.', 'wp-license' ),
						Requirements::MIN_PHP
					)
				)
			);
		}

		if ( ! class_exists( '\\WooCommerce' ) ) {
			wp_die( esc_html__( 'Please activate WooCommerce before activating WP License Captain.', 'wp-license' ) );
		}

		if ( ! Requirements::woocommerce_is_supported() ) {
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: minimum WooCommerce version. */
						__( 'WP License Captain requires WooCommerce %s or later.', 'wp-license' ),
						Requirements::MIN_WC
					)
				)
			);
		}

		self::for_each_site( (bool) $network_wide, array( self::class, 'activate_site' ) );
		CustomerPortal::register_endpoint();
		SiteOverview::register_endpoint();
		flush_rewrite_rules();
	}

	/**
	 * Load the plugin translations.
	 *
	 * Safe to call more than once: WordPress keeps the loaded domain.
	 *
	 * @return void
	 */
	public static function load_textdomain(): void {
		if ( is_textdomain_loaded( 'wp-license' ) ) {
			return;
		}
		load_plugin_textdomain(
			'wp-license',
			false,
			dirname( plugin_basename( WPLC_FILE ) ) . '/languages'
		);
		if ( ! is_textdomain_loaded( 'wp-license' ) ) { // @phpstan-ignore booleanNot.alwaysTrue (the stub assumes a loaded domain; it is not loaded without a file for the locale)
			// B-120: Austrian and Swiss German fall back to the German translation.
			$fallback = self::fallback_locale( function_exists( 'determine_locale' ) ? determine_locale() : get_locale() );
			if ( '' !== $fallback ) {
				load_textdomain( 'wp-license', WPLC_PATH . 'languages/wp-license-' . $fallback . '.mo', $fallback );
			}
		}
	}

	/**
	 * Reload the translations after switch_to_locale(), e.g. for an email in the buyer's language (B-120).
	 *
	 * @return void
	 */
	public static function reload_textdomain(): void {
		unload_textdomain( 'wp-license' );
		self::load_textdomain();
	}

	/**
	 * Shipped locale used for a locale without its own translation file (B-120).
	 *
	 * Pure. German variants without a file use `de_DE_formal`, informal ones
	 * `de_DE`. Swiss German then shows "ß" where Swiss spelling has "ss".
	 *
	 * @param string $locale WordPress locale, e.g. `de_AT`.
	 * @return string Locale of a shipped file, or an empty string.
	 */
	public static function fallback_locale( string $locale ): string {
		$fallback = '';
		if ( 1 === preg_match( '/^de_(AT|CH|LU|LI|BE)(_formal|_informal)?$/', $locale, $match ) ) {
			$fallback = '_informal' === ( $match[2] ?? '' ) ? 'de_DE' : 'de_DE_formal';
		}
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the shipped translation used for a locale without its own file (B-120).
			 *
			 * @param string $fallback Locale of a file in languages/, or empty for none.
			 * @param string $locale   Requested locale.
			 */
			$fallback = (string) apply_filters( 'wplc_translation_fallback_locale', $fallback, $locale );
		}

		return 1 === preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z]+)?$/', $fallback ) ? $fallback : '';
	}

	/**
	 * Per-site activation: schema, schedule, gap detection.
	 *
	 * @return void
	 */
	public static function activate_site(): void {
		if ( self::$visiting_other_site && false === get_option( 'wplc_schema_version', false ) ) {
			// Network activation: another site that never used the plugin gets its tables on first use.
			return;
		}
		Schema::migrate();
		LicenseLifecycle::schedule_daily_event( true );
		SiteGuard::remember();

		// Orders paid and refunds made while the plugin was off are caught up; renewals that
		// became due in that time must not expire before they were attempted.
		$now            = time();
		$deactivated_at = (int) get_option( self::DEACTIVATED_OPTION, 0 );
		$last_daily_run = DailyRunner::last_run();
		if ( $deactivated_at > 0 ) {
			GapGuard::record( $deactivated_at, $now, 'deactivation' );
			delete_option( self::DEACTIVATED_OPTION );
		} elseif ( $last_daily_run > 0 && $now - $last_daily_run >= DailyRunner::MISSED_RUN_SECONDS ) {
			GapGuard::record( $last_daily_run, $now, 'daily_run_missed' );
		}
		GapReconciler::schedule();
	}

	/**
	 * Deactivation clears scheduled work but preserves license and order data.
	 *
	 * A network deactivation clears the events of every site of the network, not
	 * only of the site the request runs on (cron events are stored per site).
	 *
	 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ): void {
		self::for_each_site( (bool) $network_wide, array( self::class, 'deactivate_site' ) );
	}

	/**
	 * Per-site deactivation.
	 *
	 * @return void
	 */
	public static function deactivate_site(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			// Every event of the hook, whatever its arguments (wp_clear_scheduled_hook() only matches equal ones).
			wp_unschedule_hook( $hook );
		}
		// A cursor left behind by an unfinished reminder run would skip licenses after reactivation.
		delete_option( 'wplc_reminder_cursor' );
		if ( function_exists( 'as_unschedule_all_actions' ) && \ActionScheduler::is_initialized() && self::site_has_action_tables() ) {
			foreach ( self::QUEUED_HOOKS as $hook ) {
				as_unschedule_all_actions( $hook, array(), 'wplc' );
				as_unschedule_all_actions( $hook );
			}
		}
		if ( false === get_option( 'wplc_schema_version', false ) ) {
			return;
		}
		update_option( self::DEACTIVATED_OPTION, time(), false );
	}

	/**
	 * Whether the current site has the Action Scheduler tables.
	 *
	 * On a network, sites without WooCommerce have none (T-61); querying them
	 * would only log database errors.
	 *
	 * @return bool
	 */
	private static function site_has_action_tables(): bool {
		global $wpdb;

		$table = isset( $wpdb->actionscheduler_actions ) ? (string) $wpdb->actionscheduler_actions : '';
		if ( '' === $table || ! is_multisite() ) {
			return true;
		}

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Run a callback for this site, or for every site of the network.
	 *
	 * @param bool     $network_wide Whether to loop over the network.
	 * @param callable $callback     Callback without arguments.
	 * @return void
	 */
	private static function for_each_site( bool $network_wide, callable $callback ): void {
		if ( ! $network_wide || ! is_multisite() || ! function_exists( 'get_sites' ) ) {
			call_user_func( $callback );
			return;
		}

		// Every site of the network (T-61): cron events and options are stored per site.
		$current = get_current_blog_id();
		foreach ( self::network_site_ids() as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::$visiting_other_site = (int) $site_id !== $current;
			try {
				call_user_func( $callback );
			} finally {
				self::$visiting_other_site = false;
				restore_current_blog();
			}
		}
	}

	/**
	 * IDs of all sites of the current network.
	 *
	 * @return int[]
	 */
	public static function network_site_ids(): array {
		$ids = get_sites(
			array(
				'fields'     => 'ids',
				'number'     => 0,
				'network_id' => get_current_network_id(),
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Boot the plugin once per request.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'plugins_loaded', array( self::class, 'on_plugins_loaded' ), 20 );
	}

	/**
	 * Initialize only when WooCommerce is available.
	 *
	 * @return void
	 */
	public static function on_plugins_loaded(): void {
		self::load_textdomain();
		add_action( 'change_locale', array( self::class, 'reload_textdomain' ) );

		// Also without WooCommerce: on a network the site that deletes another site
		// (usually the main site) may not run WooCommerce, but the deleted site's
		// wplc_* tables must still be dropped with it.
		Schema::register_hooks();
		\WPLC\License\AuditLog::register_hooks();
		// A-42: release notification for the plugin itself (no automatic install).
		\WPLC\Infrastructure\SelfUpdateCheck::register_hooks();
		// E8b: own updates from the vendor's license server; off unless configured.
		\WPLC\Infrastructure\SelfLicense::register_hooks();
		// MINVER-1: PHP and database server against the minimums (warning only for the database).
		Requirements::register_site_health();

		if ( ! class_exists( '\\WooCommerce' ) ) {
			add_action( 'admin_notices', array( self::class, 'render_woocommerce_notice' ) );
			return;
		}

		RotateInstallationSecretsCommand::register();
		RecoverLicenseKeyIdsCommand::register();
		SigningKeyCommand::register();
		\WPLC\CLI\ReleaseCommand::register();
		\WPLC\CLI\Commands::register();
		Schema::maybe_upgrade();
		// PROD-14: an update of the plugin imports the shipped catalog files again (one autoloaded option per request).
		\WPLC\Catalog\BundledCatalogs::maybe_sync();
		ReleaseRegistry::register_hooks();
		PackageStream::register_hooks();
		\WPLC\Update\S3Storage::register_hooks();
		CustomerDownload::register_hooks();
		ReleaseAdmin::register_hooks();
		ProductEditor::register_hooks();
		\WPLC\Catalog\TermDisplay::register_hooks();
		\WPLC\Catalog\QuantityLimit::register_hooks();
		LicenseIssuer::register_hooks();
		LicenseLifecycle::register_hooks();
		\WPLC\Events\AfterCommit::register_hooks();
		\WPLC\License\LicenseMembers::register_hooks();
		Routes::register_hooks();
		CustomerPortal::register_hooks();
		SiteOverview::register_hooks();
		LicenseAdmin::register_hooks();
		CatalogCsv::register_hooks();
		CatalogFileAdmin::register_hooks();
		\WPLC\Admin\BundledCatalogNotice::register_hooks();
		\WPLC\Admin\PriceChangeAdmin::register_hooks();
		Diagnostics::register_hooks();
		KeyConfigurationNotice::register_hooks();
		\WPLC\Security\KeyAge::register_hooks();
		Requirements::register_hooks();
		RecurringConsent::register_hooks();
		BlockCheckoutConsent::register_hooks();
		WithdrawalConsent::register_hooks();
		RenewalProcessor::register_hooks();
		ManualRenewal::register_hooks();
		\WPLC\Billing\PriceChange::register_hooks();
		\WPLC\Billing\RenewInsteadNotice::register_hooks();
		PlanUpgrade::register_hooks();
		StripeRecurringAdapter::register_hooks();
		PersonalData::register_hooks();
		Notifications::register_hooks();
		Retention::register_hooks();
		// SET-LIC-46: outgoing webhooks (listeners of the contract actions, queue, admin screen).
		\WPLC\Webhooks\Dispatcher::register_hooks();
		\WPLC\Webhooks\Admin::register_hooks();
		Orphans::register_hooks();
		SiteGuard::register_hooks();
		GapReconciler::register_hooks();
		// Last: wraps the job callbacks registered above (isolation, pause gate, heartbeat).
		DailyRunner::register_hooks();
		SiteGuard::remember();
		// A-133: each queued action gets its own correlation ID in the log, even when one runner request handles several.
		add_action( 'action_scheduler_before_execute', array( self::class, 'begin_log_correlation' ), 0, 0 );

		/**
		 * Fires after WP License Captain has confirmed its WooCommerce dependency.
		 *
		 * @since 0.1.0
		 */
		do_action( 'wplc/loaded' );
	}

	/**
	 * Start a new log correlation ID for the next queued action (A-133).
	 *
	 * @return void
	 */
	public static function begin_log_correlation(): void {
		\WPLC\Infrastructure\Log::begin();
	}

	/**
	 * Explain the missing dependency to administrators.
	 *
	 * @return void
	 */
	public static function render_woocommerce_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo esc_html__(
			'WP License Captain requires WooCommerce to be installed and active.',
			'wp-license'
		);
		echo '</p></div>';
	}
}
