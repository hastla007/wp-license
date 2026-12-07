<?php
/**
 * Customer notification wiring.
 *
 * @package WPLC
 */

namespace WPLC\Notifications;

use WPLC\Maintenance\SiteGuard;
use WPLC\Compatibility\Requirements;
use WPLC\Infrastructure\Database\Schema;
use WPLC\License\LicenseKey;
use WPLC\License\LicenseLifecycle;
use WPLC\License\LicenseStateMachine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the license emails with WooCommerce and decides when they are sent.
 *
 * Every send is best-effort: a failing mailer, template or database must never
 * break checkout, a renewal or the daily cron run.
 */
final class Notifications {

	/**
	 * WooCommerce email registry keys mapped to the short class names in Emails/.
	 *
	 * @var array<string,string>
	 */
	/**
	 * ID of the email "Upcoming automatic renewal" (RenewalNoticeEmail), which names its settings option.
	 */
	public const RENEWAL_NOTICE_EMAIL_ID = 'wplc_renewal_notice';

	private const EMAILS = array(
		'issued' => 'LicenseIssuedEmail',
		'expiry_reminder' => 'ExpiryReminderEmail',
		'renewal_notice' => 'RenewalNoticeEmail',
		'payment_failed' => 'PaymentFailedEmail',
		'payment_method_missing' => 'PaymentMethodMissingEmail',
		'expired' => 'LicenseExpiredEmail',
		'renewed' => 'LicenseRenewedEmail',
		'cancelled' => 'CancellationConfirmedEmail',
		'suspended' => 'LicenseSuspendedEmail',
		'revoked' => 'LicenseRevokedEmail',
		'price_change' => 'RenewalPriceChangeEmail',
		'price_change_withdrawn' => 'RenewalPriceChangeWithdrawnEmail',
		// Co-users and transfers by the customer (B-139).
		'member_invitation' => 'MemberInvitationEmail',
		'transfer_offer' => 'TransferOfferEmail',
		'transferred' => 'LicenseTransferredEmail',
	);

	/**
	 * Delays in seconds before a refused event email is tried again.
	 *
	 * @var int[]
	 */
	private const RETRY_DELAYS = array( 900, 7200, 43200 );

	/**
	 * Action Scheduler hook that retries a refused event email.
	 */
	public const RETRY_HOOK = 'wplc_retry_license_email';

	/**
	 * Licenses read per query by the reminder job.
	 */
	private const BATCH_SIZE = 200;

	/**
	 * Upper bound of batches per reminder run.
	 */
	private const MAX_BATCHES = 5;

	/**
	 * Seconds after which a reminder run stops and continues later.
	 */
	private const TIME_BUDGET = 20;

	/**
	 * Option holding the position a continued reminder run resumes after:
	 * array( 'day' => UTC date of the run, 'id' => last handled license ID ).
	 */
	private const CURSOR_OPTION = 'wplc_reminder_cursor';

	/**
	 * Single-event hook that continues an unfinished reminder run.
	 */
	public const CONTINUE_HOOK = 'wplc_send_reminders';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_filter( 'woocommerce_email_classes', array( self::class, 'register_emails' ) );
		add_filter( 'woocommerce_template_directory', array( self::class, 'template_directory' ), 10, 2 );
		add_action( 'wplc/license_issued', array( self::class, 'on_license_issued' ), 20, 3 );
		add_action( 'wplc/license_status_changed', array( self::class, 'on_status_changed' ), 20, 4 );
		add_action( 'wplc_daily_lifecycle', array( self::class, 'send_due_reminders' ), 20 );
		add_action( self::CONTINUE_HOOK, array( self::class, 'send_due_reminders' ) );
		add_action( 'wplc/cancellation_scheduled', array( self::class, 'on_cancellation_scheduled' ), 20, 2 );
		// B-192: the saved card is gone; no other card is charged, the customer is asked to act.
		add_action( 'wplc/renewal_payment_method_missing', array( self::class, 'on_payment_method_missing' ), 20, 4 );
		// B-41: no automatic charge without the logged advance notice.
		add_filter( 'wplc_renewal_charge_allowed', array( self::class, 'charge_allowed' ), 10, 3 );
		add_action( self::RETRY_HOOK, array( self::class, 'retry_email' ), 10, 5 );
		// Fired by the admin package; these always go out, whatever was sent before.
		add_action( 'wplc/license_key_reissued', array( self::class, 'on_key_resend' ), 20, 3 );
		add_action( 'wplc/license_key_resend_requested', array( self::class, 'on_key_resend' ), 20, 3 );
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'render_order_renewal_terms' ), 20, 3 );
		add_filter( 'woocommerce_prepare_email_for_preview', array( self::class, 'prepare_preview' ) );
		// P2-I2: the advance notice is switched off, so no automatic charge can happen.
		add_action( 'admin_notices', array( self::class, 'render_renewal_notice_warning' ) );
		PurchaseLocale::register_hooks();
	}

	/**
	 * Licenses whose automatic charge is blocked because the email "Upcoming automatic renewal" is switched off (P2-I2).
	 *
	 * The advance notice is a precondition of every automatic charge (B-41) and is not sent
	 * behind the shop's back. While the email is off, every license with automatic renewal
	 * runs into its grace period and expires instead of being charged.
	 *
	 * @return int Number of licenses in force with automatic renewal; 0 while the email is on
	 *             or the mailer is not available.
	 */
	public static function licenses_blocked_by_disabled_renewal_notice(): int {
		global $wpdb;

		// AUD-19: this runs for the admin notice on every screen of the plugin and the shop. The
		// usual case, the email is on, is answered from its settings without loading the mailer.
		if ( self::renewal_notice_enabled_in_settings() ) {
			return 0;
		}
		$email = self::email( 'renewal_notice' );
		if ( null === $email || $email->is_enabled() ) {
			return 0;
		}
		$tables = Schema::table_names();

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE renewal_enabled = 1 AND cancel_at_period_end = 0 AND status IN (%s,%s)', $tables['licenses'], 'active', 'past_due' ) );
	}

	/**
	 * Whether the stored settings alone say that the email "Upcoming automatic renewal" is on (AUD-19).
	 *
	 * Reads what WC_Email reads (option `woocommerce_<id>_settings`, field `enabled`, default yes)
	 * without loading the WooCommerce mailer and its email classes. False means "ask the email
	 * object": the email is switched off there, or a filter on `woocommerce_email_enabled_<id>`
	 * may decide otherwise.
	 *
	 * @return bool
	 */
	public static function renewal_notice_enabled_in_settings(): bool {
		if ( has_filter( 'woocommerce_email_enabled_' . self::RENEWAL_NOTICE_EMAIL_ID ) ) {
			return false;
		}
		$settings = get_option( 'woocommerce_' . self::RENEWAL_NOTICE_EMAIL_ID . '_settings', null );

		return ! is_array( $settings ) || ! isset( $settings['enabled'] ) || 'yes' === $settings['enabled'];
	}

	/**
	 * Admin notice for license managers while the advance notice is off and licenses renew automatically (P2-I2).
	 *
	 * @return void
	 */
	public static function render_renewal_notice_warning(): void {
		if ( ! \WPLC\Admin\Capabilities::can( 'manage_licenses' ) || ! \WPLC\Admin\Diagnostics::is_plugin_or_shop_screen() ) {
			return;
		}
		$count = self::licenses_blocked_by_disabled_renewal_notice();
		if ( $count < 1 ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'WP License Captain: automatic renewals are not charged.', 'wp-license' ) . '</strong> ';
		echo esc_html( self::renewal_notice_warning_text( $count ) );
		echo ' <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=' . strtolower( self::registry_key( 'renewal_notice' ) ) ) ) . '">' . esc_html__( 'Open the email settings', 'wp-license' ) . '</a></p></div>';
	}

	/**
	 * Explanation of the blocked automatic renewals, shared by the admin notice and the diagnostics page.
	 *
	 * @param int $count Licenses with automatic renewal.
	 * @return string
	 */
	public static function renewal_notice_warning_text( int $count ): string {
		return sprintf(
			/* translators: %d: number of licenses with automatic renewal. */
			_n(
				'The email "Upcoming automatic renewal" is switched off under WooCommerce → Settings → Emails. An automatic charge needs this advance notice, so %d license with automatic renewal will not be charged and will expire at the end of its grace period. Switch the email on again.',
				'The email "Upcoming automatic renewal" is switched off under WooCommerce → Settings → Emails. An automatic charge needs this advance notice, so %d licenses with automatic renewal will not be charged and will expire at the end of their grace period. Switch the email on again.',
				$count,
				'wp-license'
			),
			$count
		);
	}

	/**
	 * Registry key used in WooCommerce for one of our emails.
	 *
	 * @param string $email_key Short email key.
	 * @return string
	 */
	public static function registry_key( string $email_key ): string {
		return 'WPLC_Email_' . ucwords( $email_key, '_' );
	}

	/**
	 * Add the license emails to WooCommerce → Settings → Emails.
	 *
	 * The classes extend WC_Email and are therefore only loaded here, after
	 * WooCommerce has loaded its mailer.
	 *
	 * @param mixed $emails Registered email objects.
	 * @return mixed
	 */
	public static function register_emails( $emails ) {
		if ( ! is_array( $emails ) || ! class_exists( '\\WC_Email' ) ) {
			return $emails;
		}

		foreach ( self::EMAILS as $email_key => $class_name ) {
			try {
				$class = __NAMESPACE__ . '\\Emails\\' . $class_name;
				if ( class_exists( $class ) ) {
					$emails[ self::registry_key( $email_key ) ] = new $class();
				}
			} catch ( \Throwable $error ) {
				self::log( 'error', 'Could not register license email "' . $email_key . '": ' . $error->getMessage() );
			}
		}

		return $emails;
	}

	/**
	 * Let themes override the templates in wp-license/emails/ instead of woocommerce/emails/.
	 *
	 * @param mixed $directory Theme directory name.
	 * @param mixed $template  Template path relative to the template base.
	 * @return mixed
	 */
	public static function template_directory( $directory, $template = '' ) {
		if ( is_string( $template ) && preg_match( '#^emails/(plain/)?wplc-#', $template ) ) {
			return 'wp-license';
		}
		return $directory;
	}

	/**
	 * Send the "license issued" email.
	 *
	 * @param mixed $license_id License ID.
	 * @param mixed $key        Plaintext license key (never logged).
	 * @param mixed $order_id   Source order ID.
	 * @return void
	 */
	public static function on_license_issued( $license_id = 0, $key = '', $order_id = 0 ): void {
		try {
			$license = self::get_license( (int) $license_id );
			if ( ! $license ) {
				return;
			}
			// Keyed by the start of the license: it never changes, while paid_until moves with every
			// renewal and term change and would let the first email go out a second time.
			$period = ! empty( $license['starts_at'] ) ? (string) $license['starts_at'] : (string) $license['paid_until'];
			self::send_once(
				'issued',
				'issued',
				$license,
				$period,
				array(
					'license_key' => is_string( $key ) ? $key : '',
					'order_id' => (int) $order_id,
				)
			);
		} catch ( \Throwable $error ) {
			self::log( 'error', 'License issued email failed: ' . $error->getMessage(), (int) $license_id );
		}
	}

	/**
	 * Send the license email again: after a key was re-issued, or when support
	 * asks for it. Not bound to the send-once marker of the first email.
	 *
	 * @param mixed $license_id License ID.
	 * @param mixed $key        Plaintext license key (never logged or stored).
	 * @param mixed $actor      Acting user; unused.
	 * @return void
	 */
	public static function on_key_resend( $license_id = 0, $key = '', $actor = 0 ): void {
		unset( $actor );
		try {
			$license = self::get_license( (int) $license_id );
			if ( ! $license || empty( $license['customer_id'] ) ) {
				return;
			}
			$context = array(
				'license_key' => is_string( $key ) ? $key : '',
				'order_id' => (int) ( $license['source_order_id'] ?? 0 ),
			);
			if ( ! self::deliver( 'issued', $license, $context ) ) {
				self::schedule_retry( 'issued', (int) $license['id'], '', array(), 0 );
			}
		} catch ( \Throwable $error ) {
			self::log( 'error', 'License key email failed: ' . $error->getMessage(), (int) $license_id );
		}
	}

	/**
	 * Send the email that belongs to a status transition or renewal.
	 *
	 * @param mixed $license_id License ID.
	 * @param mixed $old_status Previous status.
	 * @param mixed $new_status New status.
	 * @param mixed $action     Lifecycle action.
	 * @return void
	 */
	public static function on_status_changed( $license_id = 0, $old_status = '', $new_status = '', $action = '' ): void {
		try {
			$email_key = self::email_for_transition( (string) $old_status, (string) $new_status, (string) $action );
			if ( '' === $email_key ) {
				return;
			}
			$license = self::get_license( (int) $license_id );
			if ( ! $license ) {
				return;
			}
			$context = array();
			if ( in_array( $email_key, array( 'renewed', 'payment_failed' ), true ) ) {
				$combined = self::combined_renewal_licenses( $license, $email_key );
				if ( false === $combined ) {
					// B-191: another license of the same combined payment sends the one email.
					return;
				}
				if ( '' !== $combined ) {
					$context['other_licenses'] = $combined;
				}
			}
			$period = ! empty( $license['paid_until'] ) ? (string) $license['paid_until'] : (string) $license['starts_at'];
			self::send_once( $email_key, self::marker( $email_key ), $license, $period, $context );
		} catch ( \Throwable $error ) {
			self::log( 'error', 'License status email failed: ' . $error->getMessage(), (int) $license_id );
		}
	}

	/**
	 * B-191: one "renewed" or "payment failed" email for a combined renewal payment.
	 *
	 * Every license of a combined order changes its status on its own. The
	 * email is sent once, with the booking of the last license of the order,
	 * and names the other licenses the payment concerned.
	 *
	 * @param array<string,mixed> $license License row.
	 * @param string              $email_key `renewed` or `payment_failed`.
	 * @return string|false Empty string: no combined payment (normal email). False: not the last license, no email.
	 *                      Otherwise the other licenses, readable.
	 */
	private static function combined_renewal_licenses( array $license, string $email_key ) {
		global $wpdb;

		$tables   = Schema::table_names();
		$order_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT renewal_order_id FROM {$tables['renewals']} WHERE license_id = %d AND renewal_order_id > 0 ORDER BY updated_at DESC, id DESC LIMIT 1", (int) $license['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema::table_names(), values prepared.
		$order    = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! \WPLC\Billing\RenewalOrder::is_combined( $order ) ) {
			return '';
		}
		$links = \WPLC\Billing\RenewalOrder::links( $order );
		if ( ! in_array( (int) $license['id'], $links, true ) ) {
			return '';
		}
		$outcome = 'renewed' === $email_key ? array( 'paid' ) : array( 'failed', 'manual_action_required' );
		$others  = array();
		foreach ( $links as $renewal_id => $license_id ) {
			$status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$tables['renewals']} WHERE id = %d", (int) $renewal_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema::table_names(), values prepared.
			if ( in_array( $status, array( 'scheduled', 'processing', \WPLC\Billing\RenewalProcessor::STATUS_RECONCILING ), true ) ) {
				return false;
			}
			if ( (int) $license_id === (int) $license['id'] || ! in_array( $status, $outcome, true ) ) {
				continue;
			}
			$other = self::get_license( (int) $license_id );
			if ( $other ) {
				$others[] = sprintf( '%s (%s)', self::product_name( (string) $other['product_key'] ), (string) $other['key_prefix'] );
			}
		}

		return implode( ', ', $others );
	}

	/**
	 * Map a lifecycle event to an email key.
	 *
	 * @param string $old_status Previous status.
	 * @param string $new_status New status.
	 * @param string $action     Lifecycle action.
	 * @return string Email key or an empty string when no email is sent.
	 */
	public static function email_for_transition( string $old_status, string $new_status, string $action ): string {
		if ( 'renewal_succeeded' === $action ) {
			return 'active' === $new_status ? 'renewed' : '';
		}
		if ( 'past_due' === $new_status && 'past_due' !== $old_status ) {
			return 'payment_failed';
		}
		if ( 'expired' === $new_status && 'expired' !== $old_status ) {
			return 'expired';
		}
		if ( in_array( $new_status, array( 'suspended', 'revoked' ), true ) && $new_status !== $old_status ) {
			return $new_status;
		}
		return '';
	}

	/**
	 * Marker under which an event email is recorded in the reminder log.
	 *
	 * A license can be suspended, reactivated and suspended again within one
	 * paid period, so these two markers carry the day: one email per day.
	 *
	 * @param string $email_key Short email key.
	 * @return string
	 */
	private static function marker( string $email_key ): string {
		return in_array( $email_key, array( 'suspended', 'revoked' ), true ) ? $email_key . '_' . gmdate( 'Ymd' ) : $email_key;
	}

	/**
	 * Confirm a cancellation of the automatic renewal by email (text form).
	 *
	 * Fired by the customer account and the public cancellation page through
	 * `do_action( 'wplc/cancellation_scheduled', $license_id, $cancelled_at )`.
	 * Sent at most once per license and request.
	 *
	 * @param mixed $license_id   License ID.
	 * @param mixed $cancelled_at Unix timestamp at which the cancellation was received; now when empty.
	 * @return void
	 */
	public static function on_cancellation_scheduled( $license_id = 0, $cancelled_at = 0 ): void {
		static $confirmed = array();

		try {
			$license_id = (int) $license_id;
			$license    = self::get_license( $license_id );
			if ( ! $license || empty( $license['cancel_at_period_end'] ) || isset( $confirmed[ $license_id ] ) ) {
				return;
			}
			$confirmed[ $license_id ] = true;
			$context                  = array( 'cancelled_at' => (int) $cancelled_at > 0 ? (int) $cancelled_at : time() );
			if ( ! self::deliver( 'cancelled', $license, $context ) ) {
				self::schedule_retry( 'cancelled', $license_id, '', $context, 0 );
			}
		} catch ( \Throwable $error ) {
			self::log( 'error', 'Cancellation confirmation email failed: ' . $error->getMessage(), (int) $license_id );
		}
	}

	/**
	 * Whether the advance notice of the upcoming automatic charge was sent
	 * (accepted by the mailer) for the current period of a license.
	 *
	 * For the renewal processor, which may refuse to charge without it.
	 *
	 * @param array<string,mixed> $license License row.
	 * @return bool
	 */
	public static function renewal_notice_sent( array $license ): bool {
		if ( empty( $license['id'] ) || empty( $license['paid_until'] ) ) {
			return false;
		}
		return ReminderLog::was_sent( (int) $license['id'], ReminderSchedule::TYPE_RENEWAL_NOTICE, (string) $license['paid_until'] );
	}

	/**
	 * INH-05: tell the customer about an announced renewal price, once per announcement.
	 *
	 * The reminder log makes it once: its period is the time of the announcement. The entry only
	 * becomes "sent" when the mailer accepted the message; a refused one is released and the daily
	 * job of PriceChange tries again. The caller records the time of the notice on the license.
	 *
	 * @param array<string,mixed> $license License row with the announcement.
	 * @param array<string,mixed> $pending Result of PriceChange::pending().
	 * @return bool True when the mailer accepted the message in this call.
	 */
	public static function send_price_change_notice( array $license, array $pending ): bool {
		try {
			return self::send_once( 'price_change', \WPLC\Billing\PriceChange::REMINDER_TYPE, $license, (string) $pending['announced_at'], array( 'price_change' => $pending ), true );
		} catch ( \Throwable $error ) {
			self::log( 'error', 'Price change notice failed: ' . $error->getMessage(), (int) ( $license['id'] ?? 0 ) );
			return false;
		}
	}

	/**
	 * INH-05: tell the customer that an announced renewal price was withdrawn.
	 *
	 * @param array<string,mixed> $license License row (the announcement is already removed).
	 * @param array<string,mixed> $pending The withdrawn announcement.
	 * @return bool
	 */
	public static function send_price_change_withdrawn( array $license, array $pending ): bool {
		try {
			$context = array(
				'price_change'           => $pending,
				'price_change_withdrawn' => true,
			);
			$sent    = self::deliver( 'price_change_withdrawn', $license, $context );
			if ( ! $sent ) {
				self::schedule_retry( 'price_change_withdrawn', (int) $license['id'], '', $context, 0 );
			}
			return $sent;
		} catch ( \Throwable $error ) {
			self::log( 'error', 'Price change withdrawal email failed: ' . $error->getMessage(), (int) ( $license['id'] ?? 0 ) );
			return false;
		}
	}

	/**
	 * B-139: send a co-user or transfer email to an explicit address.
	 *
	 * Not retried: an invitation the mailer refused can be sent again by the owner
	 * (withdraw and invite again). The failure is logged.
	 *
	 * @param string              $email_key member_invitation, transfer_offer or transferred.
	 * @param array<string,mixed> $license   License row.
	 * @param array<string,mixed> $context   `recipient` plus accept_url, expires_at, inviter, role, other_party.
	 * @return bool True when the mailer accepted the message (or the email is switched off).
	 */
	public static function send_sharing_email( string $email_key, array $license, array $context ): bool {
		if ( ! in_array( $email_key, array( 'member_invitation', 'transfer_offer', 'transferred' ), true ) ) {
			return false;
		}
		try {
			return self::deliver( $email_key, $license, $context );
		} catch ( \Throwable $error ) {
			self::log( 'error', 'The "' . $email_key . '" email failed: ' . $error->getMessage(), (int) ( $license['id'] ?? 0 ) );
			return false;
		}
	}

	/**
	 * B-192: the card saved for the automatic renewal no longer exists.
	 *
	 * Sent once per license period, on the first attempt that finds the card
	 * missing ($first). Decision of the owner: no other card of the customer is
	 * ever charged instead; the customer adds a card or renews manually.
	 *
	 * @param mixed $license_id  License ID.
	 * @param mixed $renewal_id  Renewal ID (unused).
	 * @param mixed $customer_id Customer ID (unused; the license row is read again).
	 * @param mixed $first       Whether this is the first report for the renewal.
	 * @return void
	 */
	public static function on_payment_method_missing( $license_id = 0, $renewal_id = 0, $customer_id = 0, $first = false ): void {
		unset( $renewal_id, $customer_id );
		if ( ! $first ) {
			return;
		}
		try {
			$license = self::get_license( (int) $license_id );
			if ( ! $license || empty( $license['customer_id'] ) || empty( $license['paid_until'] ) || SiteGuard::billing_paused() ) {
				return;
			}
			self::send_once( 'payment_method_missing', 'payment_method_missing', $license, (string) $license['paid_until'], array() );
		} catch ( \Throwable $error ) {
			self::log( 'error', 'Payment method missing email failed: ' . $error->getMessage(), (int) $license_id );
		}
	}

	/**
	 * B-41: an automatic renewal is only charged after its advance notice was
	 * accepted by the mailer for the period that ends now.
	 *
	 * Hooked to `wplc_renewal_charge_allowed`. Without the logged notice (email
	 * switched off, mailer refused it, plugin was inactive at the time) the
	 * charge is postponed: the renewal processor records `renewal_blocked` with
	 * this code, fires `wplc/renewal_blocked` and tries again later. The missing
	 * notice is sent now, so the next attempt can go through; a charge therefore
	 * never happens in the same run as its announcement.
	 *
	 * @param mixed $allowed Decision so far.
	 * @param mixed $renewal Renewal row.
	 * @param mixed $license License row.
	 * @return mixed True, or a WP_Error with the code `renewal_notice_not_sent`.
	 */
	public static function charge_allowed( $allowed, $renewal = array(), $license = array() ) {
		if ( true !== $allowed || ! is_array( $license ) || empty( $license['id'] ) ) {
			return $allowed;
		}
		/**
		 * Filter whether an automatic charge needs the logged advance notice.
		 *
		 * Return false only when your customers are told about the charge in another
		 * documented way (for example business customers with a contract).
		 *
		 * @param bool                $required Default true.
		 * @param array<string,mixed> $license  License row.
		 * @param mixed               $renewal  Renewal row.
		 */
		if ( ! apply_filters( 'wplc_renewal_requires_advance_notice', true, $license, $renewal ) ) {
			return $allowed;
		}
		if ( self::renewal_notice_sent( $license ) ) {
			return $allowed;
		}

		try {
			if ( ! SiteGuard::billing_paused() && ! empty( $license['paid_until'] ) && ReminderSchedule::renews_automatically( $license ) ) {
				self::send_once(
					'renewal_notice',
					ReminderSchedule::TYPE_RENEWAL_NOTICE,
					$license,
					(string) $license['paid_until'],
					array(
						'days_left' => 0,
						'due_at'    => time() + 6 * HOUR_IN_SECONDS,
					),
					true
				);
			}
		} catch ( \Throwable $error ) {
			self::log( 'error', 'Late renewal notice failed: ' . $error->getMessage(), (int) $license['id'] );
		}

		return new \WP_Error( 'renewal_notice_not_sent', 'The advance notice of this automatic charge has not been sent.' );
	}

	/**
	 * Expiry lead days: defaults, then the settings option, then the filter.
	 *
	 * @return int[]
	 */
	public static function lead_days(): array {
		$days       = ReminderSchedule::DEFAULT_LEAD_DAYS;
		$configured = \WPLC\Settings\Registry::stored()['reminder_days'] ?? null;
		if ( is_array( $configured ) || ( is_scalar( $configured ) && '' !== trim( (string) $configured ) ) ) {
			// "0" (or only invalid numbers) disables expiry reminders.
			$days = ReminderSchedule::parse_lead_days( is_array( $configured ) ? $configured : (string) $configured );
		}

		/**
		 * Filter the days before paid_until on which expiry reminders are sent.
		 *
		 * @param int[] $days Lead days. An empty array disables expiry reminders.
		 */
		return ReminderSchedule::parse_lead_days( apply_filters( 'wplc_reminder_lead_days', $days ) );
	}

	/**
	 * Days before an automatic charge at which the customer is told about it.
	 *
	 * @return int
	 */
	public static function notice_days(): int {
		$days    = ReminderSchedule::DEFAULT_NOTICE_DAYS;
		$setting = \WPLC\Settings\Registry::stored()['renewal_notice_days'] ?? null;
		if ( is_numeric( $setting ) && (int) $setting >= 1 ) {
			$days = (int) $setting;
		}

		/**
		 * Filter the lead time of the automatic renewal notice. Zero disables the
		 * notice; automatic charges are then postponed unless the filter
		 * `wplc_renewal_requires_advance_notice` returns false (B-41).
		 *
		 * @param int $days Lead days (setting "Renewal notice lead days", default 7).
		 */
		return max( 0, min( 365, (int) apply_filters( 'wplc_renewal_notice_lead_days', $days ) ) );
	}

	/**
	 * Daily job: send expiry reminders and renewal notices that are due.
	 *
	 * @return void
	 */
	public static function send_due_reminders(): void {
		try {
			self::run_reminders();
		} catch ( \Throwable $error ) {
			self::log( 'error', 'Reminder run failed: ' . $error->getMessage() );
		}
	}

	/**
	 * Select due licenses in bounded batches and send each reminder once.
	 *
	 * @return void
	 */
	private static function run_reminders(): void {
		global $wpdb;

		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		if ( SiteGuard::billing_paused() ) {
			// B-01: a staging copy or restored database must not write to customers.
			return;
		}
		$lead_days   = self::lead_days();
		$notice_days = self::notice_days();
		$window      = ReminderSchedule::max_window_days( $lead_days, $notice_days );
		if ( $window < 1 ) {
			return;
		}
		if ( ! ReminderLog::is_available() ) {
			self::log( 'error', 'Reminder log table is not available; no reminders were sent.' );
			return;
		}

		$tables   = Schema::table_names();
		$now      = time();
		$today    = gmdate( 'Y-m-d', $now );
		$cursor   = self::read_cursor( get_option( self::CURSOR_OPTION, 0 ), $today );
		$timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$finished = false;
		$over     = false;

		for ( $batch = 0; $batch < self::MAX_BATCHES && ! $over; ++$batch ) {
			// Two extra days: lead days are counted in site-timezone calendar days.
			$licenses = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$tables['licenses']} WHERE status = %s AND customer_id > 0 AND paid_until IS NOT NULL AND paid_until > %s AND paid_until <= %s AND id > %d ORDER BY id ASC LIMIT %d",
					'active',
					gmdate( 'Y-m-d H:i:s', $now ),
					gmdate( 'Y-m-d H:i:s', $now + ( $window + 2 ) * 86400 ),
					$cursor,
					self::BATCH_SIZE
				),
				ARRAY_A
			);
			if ( ! is_array( $licenses ) || ! $licenses ) {
				$finished = true;
				break;
			}

			foreach ( $licenses as $license ) {
				// Checked before every email: one slow mail server must not take the cron run down.
				if ( self::budget_used( $now, time() ) ) {
					$over = true;
					break;
				}
				$cursor = (int) $license['id'];
				$due    = ReminderSchedule::due_reminder( $license, $now, $lead_days, $notice_days, $timezone );
				if ( null === $due ) {
					continue;
				}
				try {
					self::send_once(
						(string) $due['type'],
						(string) $due['marker'],
						$license,
						(string) $due['period_end'],
						array(
							'days_left' => (int) $due['days_left'],
							'due_at' => (int) $due['due_at'],
						),
						true
					);
				} catch ( \Throwable $error ) {
					self::log( 'error', 'Reminder email failed: ' . $error->getMessage(), $cursor );
				}
			}

			if ( ! $over && count( $licenses ) < self::BATCH_SIZE ) {
				$finished = true;
				break;
			}
		}

		if ( $finished ) {
			delete_option( self::CURSOR_OPTION );
			return;
		}

		update_option(
			self::CURSOR_OPTION,
			array(
				'day' => $today,
				'id' => $cursor,
			),
			false
		);
		if ( 0 === Requirements::schedule_single_action( time() + 5 * 60, self::CONTINUE_HOOK ) && ! function_exists( 'as_schedule_single_action' ) && ! wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			// Without Action Scheduler (never the case with WooCommerce active) WP-Cron continues the run.
			wp_schedule_single_event( time() + 5 * 60, self::CONTINUE_HOOK );
		}
	}

	/**
	 * License ID a continued run resumes after.
	 *
	 * A cursor of an earlier day is discarded: it belongs to a run that never
	 * finished, and resuming after it would skip the licenses before it today.
	 *
	 * @param mixed  $stored Stored option value.
	 * @param string $today  UTC date of the current run, 'Y-m-d'.
	 * @return int Zero to start from the beginning.
	 */
	public static function read_cursor( $stored, string $today ): int {
		if ( ! is_array( $stored ) || ! isset( $stored['day'], $stored['id'] ) || (string) $stored['day'] !== $today ) {
			return 0;
		}
		return max( 0, (int) $stored['id'] );
	}

	/**
	 * Whether a reminder run has used up its time budget.
	 *
	 * @param int $started Unix timestamp at which the run started.
	 * @param int $now     Current Unix timestamp.
	 * @return bool
	 */
	public static function budget_used( int $started, int $now ): bool {
		/**
		 * Filter the seconds a reminder run may take before it continues in a later run.
		 *
		 * @param int $seconds Time budget.
		 */
		$budget = (int) apply_filters( 'wplc_reminder_time_budget', self::TIME_BUDGET );

		return $now - $started >= max( 1, $budget );
	}

	/**
	 * Claim a notification and send it when this call won the claim.
	 *
	 * The claim only becomes a permanent "sent" entry after the mailer accepted
	 * the message. A refused message releases the claim: reminders are picked up
	 * by the next daily run, event emails are retried by a scheduled action.
	 *
	 * @param string              $email_key  Short email key.
	 * @param string              $marker     Marker stored in the reminder log.
	 * @param array<string,mixed> $license    License row.
	 * @param string              $period_end Period the notification belongs to (UTC datetime).
	 * @param array<string,mixed> $context    Extra data for the email.
	 * @param bool                $strict     True: never send when the claim cannot be stored (reminders).
	 * @param int                 $attempt    Number of retries already made for an event email.
	 * @return bool True when the email was handed to the mailer.
	 */
	private static function send_once( string $email_key, string $marker, array $license, string $period_end, array $context, bool $strict = false, int $attempt = 0 ): bool {
		$license_id = (int) ( $license['id'] ?? 0 );
		if ( $license_id <= 0 || empty( $license['customer_id'] ) ) {
			return false;
		}

		$email = self::email( $email_key );
		if ( null === $email ) {
			return false;
		}
		if ( ! $email->is_enabled() ) {
			self::log( 'info', 'The "' . $marker . '" email is switched off under WooCommerce > Settings > Emails; nothing was sent.', $license_id );
			return false;
		}

		$claim = ReminderLog::claim( $license_id, $marker, $period_end );
		if ( ReminderLog::DUPLICATE === $claim ) {
			return false;
		}
		if ( ReminderLog::FAILED === $claim ) {
			if ( $strict ) {
				self::log( 'warning', 'Could not record the "' . $marker . '" reminder; it was not sent.', $license_id );
				return false;
			}
			// Event emails are sent anyway: a rare duplicate is better than silence about a failed payment.
			self::log( 'warning', 'Could not record the "' . $marker . '" notification; sending without duplicate protection.', $license_id );
		}

		$sent = false;
		try {
			$sent = (bool) $email->trigger( $license, $context );
		} catch ( \Throwable $error ) {
			self::log( 'error', 'The "' . $marker . '" email could not be built: ' . $error->getMessage(), $license_id );
		}

		if ( ReminderLog::CLAIMED === $claim ) {
			// Only an accepted message counts as sent; a refused one is tried again.
			if ( $sent ) {
				ReminderLog::confirm( $license_id, $marker, $period_end );
			} else {
				ReminderLog::release( $license_id, $marker, $period_end );
			}
		}
		if ( ! $sent ) {
			self::log( 'warning', 'The "' . $marker . '" email was not accepted by the mailer.', $license_id );
			if ( ! $strict ) {
				self::schedule_retry( $email_key, $license_id, $period_end, $context, $attempt );
			}
		}
		return $sent;
	}

	/**
	 * Send an email without duplicate protection.
	 *
	 * @param string              $email_key Short email key.
	 * @param array<string,mixed> $license   License row.
	 * @param array<string,mixed> $context   Extra data for the email.
	 * @return bool True when the email was handed to the mailer, or is switched off.
	 */
	private static function deliver( string $email_key, array $license, array $context ): bool {
		$license_id = (int) ( $license['id'] ?? 0 );
		$email      = self::email( $email_key );
		if ( null === $email || $license_id <= 0 ) {
			return true;
		}
		if ( ! $email->is_enabled() ) {
			self::log( 'info', 'The "' . $email_key . '" email is switched off under WooCommerce > Settings > Emails; nothing was sent.', $license_id );
			return true;
		}

		$sent = false;
		try {
			$sent = (bool) $email->trigger( $license, $context );
		} catch ( \Throwable $error ) {
			self::log( 'error', 'The "' . $email_key . '" email could not be built: ' . $error->getMessage(), $license_id );
		}
		if ( ! $sent ) {
			self::log( 'warning', 'The "' . $email_key . '" email was not accepted by the mailer.', $license_id );
		}
		return $sent;
	}

	/**
	 * Queue another attempt for an event email the mailer refused.
	 *
	 * The plaintext license key is never stored with the action; the retry
	 * derives it again.
	 *
	 * @param string              $email_key  Short email key.
	 * @param int                 $license_id License ID.
	 * @param string              $period_end Period of the notification, empty for emails without duplicate protection.
	 * @param array<string,mixed> $context    Extra data for the email.
	 * @param int                 $attempt    Retries already made.
	 * @return void
	 */
	private static function schedule_retry( string $email_key, int $license_id, string $period_end, array $context, int $attempt ): void {
		if ( ! isset( self::RETRY_DELAYS[ $attempt ] ) ) {
			self::log( 'error', 'The "' . $email_key . '" email was refused ' . ( $attempt + 1 ) . ' times and is given up.', $license_id );
			return;
		}
		$safe = array();
		foreach ( $context as $name => $value ) {
			if ( 'license_key' !== $name && ( is_int( $value ) || is_bool( $value ) ) ) {
				$safe[ (string) $name ] = (int) $value;
			}
		}
		Requirements::schedule_single_action(
			time() + self::RETRY_DELAYS[ $attempt ],
			self::RETRY_HOOK,
			array( $email_key, $license_id, $period_end, $attempt + 1, $safe )
		);
	}

	/**
	 * Scheduled action: try an event email again.
	 *
	 * Nothing is sent when the license has moved on and the email no longer applies.
	 *
	 * @param mixed $email_key  Short email key.
	 * @param mixed $license_id License ID.
	 * @param mixed $period_end Period of the notification, empty for emails without duplicate protection.
	 * @param mixed $attempt    Number of this retry, starting at 1.
	 * @param mixed $context    Extra data for the email.
	 * @return void
	 */
	public static function retry_email( $email_key = '', $license_id = 0, $period_end = '', $attempt = 1, $context = array() ): void {
		try {
			$email_key = (string) $email_key;
			$attempt   = max( 1, (int) $attempt );
			$context   = is_array( $context ) ? $context : array();
			$license   = self::get_license( (int) $license_id );
			if ( ! $license || ! isset( self::EMAILS[ $email_key ] ) || ! self::still_applies( $email_key, $license, (string) $period_end ) ) {
				return;
			}

			if ( 'issued' === $email_key ) {
				$key_id                 = (string) ( $license['license_key_secret_id'] ?? 'legacy' );
				$context['license_key'] = LicenseKey::verified_for_license( (string) $license['license_uuid'], $key_id, (string) $license['license_key_hash'] );
				$context['order_id']    = (int) ( $license['source_order_id'] ?? 0 );
			}

			// Without a period the email has no send-once marker (cancellation confirmation, key resend).
			if ( '' === (string) $period_end ) {
				if ( ! self::deliver( $email_key, $license, $context ) ) {
					self::schedule_retry( $email_key, (int) $license['id'], '', $context, $attempt );
				}
				return;
			}
			self::send_once( $email_key, self::marker( $email_key ), $license, (string) $period_end, $context, false, $attempt );
		} catch ( \Throwable $error ) {
			self::log( 'error', 'Retry of a license email failed: ' . $error->getMessage(), (int) $license_id );
		}
	}

	/**
	 * Whether a delayed event email still describes the license.
	 *
	 * @param string              $email_key  Short email key.
	 * @param array<string,mixed> $license    Current license row.
	 * @param string              $period_end Period the email was first triggered for.
	 * @return bool
	 */
	public static function still_applies( string $email_key, array $license, string $period_end ): bool {
		$status = (string) ( $license['status'] ?? '' );
		switch ( $email_key ) {
			case 'issued':
				return in_array( $status, array( 'active', 'past_due' ), true );
			case 'payment_failed':
				return 'past_due' === $status;
			case 'payment_method_missing':
				// Still unpaid for the period, still renewing automatically and still without a usable card on file.
				return in_array( $status, array( 'active', 'past_due' ), true ) && ! empty( $license['renewal_enabled'] ) && (string) ( $license['paid_until'] ?? '' ) === $period_end;
			case 'expired':
			case 'suspended':
			case 'revoked':
				return $email_key === $status;
			case 'renewed':
				return 'active' === $status && (string) ( $license['paid_until'] ?? '' ) === $period_end;
			case 'cancelled':
				return ! empty( $license['cancel_at_period_end'] ) && in_array( $status, array( 'active', 'past_due' ), true );
			case 'price_change_withdrawn':
				// Still withdrawn: a new announcement would send its own notice.
				return empty( $license['price_change_amount_minor'] ) && in_array( $status, array( 'active', 'past_due' ), true );
		}
		return false;
	}

	/**
	 * The license emails by short key with their title, for the test send (SET-LIC-43).
	 *
	 * @return array<string,string> Email key => title in WooCommerce → Settings → Emails.
	 */
	public static function email_titles(): array {
		$titles = array();
		foreach ( array_keys( self::EMAILS ) as $email_key ) {
			$email = self::email( $email_key );
			if ( null !== $email ) {
				$titles[ $email_key ] = (string) $email->get_title();
			}
		}

		return $titles;
	}

	/**
	 * Send one license email with sample data to an address in a language (SET-LIC-43).
	 *
	 * @param string $email_key Short email key (see email_titles()).
	 * @param string $address   Recipient.
	 * @param string $locale    WordPress locale, '' for the language of the site.
	 * @return string `sent`, `unknown_email`, `invalid_address` or `failed`.
	 */
	public static function send_test_email( string $email_key, string $address, string $locale = '' ): string {
		$email = self::email( $email_key );
		if ( null === $email ) {
			return 'unknown_email';
		}
		if ( ! is_email( $address ) ) {
			return 'invalid_address';
		}
		try {
			return $email->send_test( $address, $locale ) ? 'sent' : 'failed';
		} catch ( \Throwable $error ) {
			self::log( 'warning', 'Could not send the test email "' . $email_key . '": ' . $error->getMessage() );

			return 'failed';
		}
	}

	/**
	 * Fetch one of our email objects from the WooCommerce mailer.
	 *
	 * @param string $email_key Short email key.
	 * @return Emails\LicenseEmail|null
	 */
	private static function email( string $email_key ) {
		if ( ! isset( self::EMAILS[ $email_key ] ) || ! function_exists( 'WC' ) ) {
			return null;
		}
		$mailer = WC()->mailer();
		$emails = is_object( $mailer ) ? $mailer->get_emails() : array();
		$email  = is_array( $emails ) && isset( $emails[ self::registry_key( $email_key ) ] ) ? $emails[ self::registry_key( $email_key ) ] : null;

		return $email instanceof Emails\LicenseEmail ? $email : null;
	}

	/**
	 * Name of the plan: the name in the catalog file of the product (SET-LIC-24), else the bought
	 * product or variation; never the internal plan key.
	 *
	 * Empty when it adds nothing to the product name, so the email leaves the row out.
	 *
	 * @param array<string,mixed> $license      License row.
	 * @param string              $product_name Display name of the catalog product.
	 * @return string
	 */
	public static function plan_label( array $license, string $product_name ): string {
		// SET-LIC-24: the plan name of the catalog file, in the language of the customer, comes first.
		$catalog = \WPLC\Catalog\CatalogStore::plan_name( (string) ( $license['product_key'] ?? '' ), (string) ( $license['plan_key'] ?? '' ) );
		if ( '' !== $catalog ) {
			return trim( $catalog ) === trim( $product_name ) ? '' : $catalog;
		}
		$product_id = (int) ( $license['renewal_product_id'] ?? 0 );
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return '';
		}
		$name = trim( wp_strip_all_tags( (string) $product->get_name() ) );
		return $name === trim( $product_name ) ? '' : $name;
	}

	/**
	 * Build the display values shared by the templates and placeholders.
	 *
	 * Must be called after the customer's locale was switched in, because it
	 * formats dates and amounts.
	 *
	 * @param array<string,mixed> $license License row.
	 * @param array<string,mixed> $context Extra data from the trigger.
	 * @return array<string,string>
	 */
	public static function view( array $license, array $context = array() ): array {
		$paid_until = empty( $license['paid_until'] ) ? false : strtotime( (string) $license['paid_until'] . ' UTC' );
		$due_at     = isset( $context['due_at'] ) ? (int) $context['due_at'] : 0;
		if ( $due_at <= 0 ) {
			$due_at = RenewalTerms::charge_timestamp( $license );
		}

		// The customer is charged the amount including tax, so that is the amount the emails name.
		$gross = RenewalTerms::gross( $license );

		$account_url = function_exists( 'wc_get_account_endpoint_url' )
			? (string) wc_get_account_endpoint_url( 'wplc-licenses' )
			: (string) home_url( '/' );

		$product_name = self::product_name( (string) ( $license['product_key'] ?? '' ) );

		// "Renew now" exists in the account from this moment on; earlier emails must not promise it.
		$renew_from = false === $paid_until ? 0 : (int) $paid_until - LicenseStateMachine::renewal_days_before() * 86400;

		return array(
			'product' => $product_name,
			'plan' => self::plan_label( $license, $product_name ),
			'key_prefix' => (string) ( $license['key_prefix'] ?? '' ),
			'valid_until' => false === $paid_until ? __( 'No expiry', 'wp-license' ) : self::format_date( (int) $paid_until ),
			'days_left' => isset( $context['days_left'] ) ? (string) max( 0, (int) $context['days_left'] ) : '',
			'amount' => RenewalTerms::amount_text( $gross ),
			'amount_html' => RenewalTerms::price_html( $gross ),
			'amount_includes_tax' => ! empty( $gross['includes_tax'] ) ? '1' : '',
			'currency' => (string) $gross['currency'],
			'interval' => RenewalTerms::interval_label( (string) ( $license['billing_interval'] ?? 'year' ) ),
			'charge_date' => $due_at > 0 ? self::format_date( $due_at ) : '',
			'grace_until' => false === $paid_until ? '' : self::format_date( LicenseLifecycle::grace_end( $license ) ), // P2-I3: as the access check.
			'account_url' => $account_url,
			'pay_url' => self::pay_url( $license ),
			'can_renew_now' => $renew_from > 0 && time() >= $renew_from ? '1' : '',
			// PK-05: a product that is not for sale (project product) gets no "Renew now" in the reminder.
			'sold_in_shop' => self::sold_in_shop( $license ) ? '1' : '',
			'renew_from' => $renew_from > 0 ? self::format_date( $renew_from ) : '',
			'cancelled_at' => ! empty( $context['cancelled_at'] ) ? self::format_date( (int) $context['cancelled_at'], true ) : '',
			'status' => (string) ( $license['status'] ?? '' ),
			'support_email' => self::support_email(),
			// B-191: the other licenses a combined renewal payment concerned.
			'other_licenses' => isset( $context['other_licenses'] ) ? (string) $context['other_licenses'] : '',
		) + self::price_change_view( $license, $context );
	}

	/**
	 * Display values of an announced renewal price (INH-05); empty strings without one.
	 *
	 * @param array<string,mixed> $license License row.
	 * @param array<string,mixed> $context Trigger context; `price_change` holds PriceChange::pending().
	 * @return array<string,string>
	 */
	private static function price_change_view( array $license, array $context ): array {
		$view    = array(
			'old_amount'           => '',
			'new_amount'           => '',
			'new_amount_from'      => '',
			'renews_automatically' => ReminderSchedule::renews_automatically( $license ) ? '1' : '',
		);
		$pending = isset( $context['price_change'] ) && is_array( $context['price_change'] ) ? $context['price_change'] : null;
		if ( null === $pending || empty( $pending['amount_minor'] ) ) {
			return $view;
		}
		$plain = $license;
		unset( $plain['price_change_amount_minor'], $plain['price_change_effective_at'] );
		$new                         = $plain;
		$new['renewal_amount_minor'] = (int) $pending['amount_minor'];
		// The notice goes out now: the amount applies from the announced date, at the earliest one notice period from today.
		$from = empty( $context['price_change_withdrawn'] ) && empty( $pending['notified_at'] )
			? max( (int) $pending['effective_at'], time() + (int) $pending['notice_days'] * 86400 )
			: max( (int) $pending['effective_at'], (int) ( $pending['applies_at'] ?? 0 ) );

		$view['old_amount']      = RenewalTerms::amount_text( RenewalTerms::gross( $plain ) );
		$view['new_amount']      = RenewalTerms::amount_text( RenewalTerms::gross( $new ) );
		$view['new_amount_from'] = self::format_date( $from );

		return $view;
	}

	/**
	 * Sample values for the email preview of WooCommerce.
	 *
	 * @param string $status License status the sample describes.
	 * @return array<string,string>
	 */
	public static function sample_view( string $status = 'active' ): array {
		$now   = time();
		$price = function_exists( 'wc_price' ) ? (string) wc_price( 49 ) : '49.00';

		return array(
			'product' => __( 'Sample product', 'wp-license' ),
			'plan' => __( 'Sample plan', 'wp-license' ),
			'key_prefix' => \WPLC\License\LicenseKey::key_prefix() . '-1A2B3C4D',
			'valid_until' => self::format_date( $now + 30 * 86400 ),
			'days_left' => '7',
			'amount' => Placeholders::plain( $price ),
			'amount_html' => $price,
			'amount_includes_tax' => '',
			'currency' => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			'interval' => RenewalTerms::interval_label( 'year' ),
			'charge_date' => self::format_date( $now + 30 * 86400 ),
			'grace_until' => self::format_date( $now + ( 30 + LicenseLifecycle::grace_days() ) * 86400 ),
			'account_url' => function_exists( 'wc_get_account_endpoint_url' ) ? (string) wc_get_account_endpoint_url( 'wplc-licenses' ) : (string) home_url( '/' ),
			'pay_url' => '',
			'can_renew_now' => '1',
			'sold_in_shop' => '1',
			'renew_from' => self::format_date( $now ),
			'cancelled_at' => self::format_date( $now, true ),
			'status' => $status,
			'support_email' => self::support_email(),
			'old_amount' => Placeholders::plain( $price ),
			'new_amount' => Placeholders::plain( function_exists( 'wc_price' ) ? (string) wc_price( 59 ) : '59.00' ),
			'new_amount_from' => self::format_date( $now + 90 * 86400 ),
			'renews_automatically' => '1',
		);
	}

	/**
	 * Fill a license email with sample data for the WooCommerce email preview.
	 *
	 * @param mixed $email Email object prepared by WooCommerce.
	 * @return mixed
	 */
	public static function prepare_preview( $email ) {
		try {
			if ( $email instanceof Emails\LicenseEmail ) {
				$email->set_preview_data();
			}
		} catch ( \Throwable $error ) {
			self::log( 'warning', 'Could not prepare the email preview: ' . $error->getMessage() );
		}
		return $email;
	}

	/**
	 * Print the terms of the automatic renewal below the order table of the
	 * customer's order emails.
	 *
	 * @param mixed $order         Order.
	 * @param mixed $sent_to_admin Whether the email goes to the admin.
	 * @param mixed $plain_text    Whether the email is plain text.
	 * @return void
	 */
	public static function render_order_renewal_terms( $order, $sent_to_admin = false, $plain_text = false ): void {
		try {
			if ( $sent_to_admin || ! $order instanceof \WC_Order || ! function_exists( 'wc_get_template' ) ) {
				return;
			}
			$license_ids = LicenseLifecycle::license_ids_for_order( (int) $order->get_id() );
			$printed     = false;
			foreach ( $license_ids as $license_id ) {
				$license = self::get_license( (int) $license_id );
				$rows    = $license && in_array( (string) $license['status'], array( 'active', 'past_due' ), true ) ? RenewalTerms::rows( $license ) : array();
				if ( ! $rows ) {
					continue;
				}
				$printed = true;
				wc_get_template(
					( $plain_text ? 'emails/plain/' : 'emails/' ) . 'wplc-renewal-terms.php',
					array(
						'product' => self::product_name( (string) $license['product_key'] ),
						'key_prefix' => (string) $license['key_prefix'],
						'renewal_terms' => $rows,
						'cancel_text' => RenewalTerms::cancel_text(),
					),
					'wp-license/',
					WPLC_PATH . 'templates/'
				);
			}
			if ( ! $printed && ! $license_ids && $order->get_meta( '_wplc_recurring_consent_at', true ) && ! $order->get_meta( '_wplc_renewal_for_license', true ) ) {
				// The license is created with the payment; its email lists date, amount and interval.
				$text = __( 'You chose automatic renewal for your license. The email with your license lists the renewal date, the amount including tax and the interval.', 'wp-license' ) . ' ' . RenewalTerms::cancel_text();
				echo $plain_text ? "\n" . esc_html( $text ) . "\n" : '<p>' . esc_html( $text ) . '</p>';
			}
		} catch ( \Throwable $error ) {
			self::log( 'warning', 'Could not print the renewal terms in an order email: ' . $error->getMessage() );
		}
	}

	/**
	 * Three steps from the purchase to the working add-on.
	 *
	 * @param array<string,mixed> $license License row, for the filter.
	 * @return string[]
	 */
	public static function install_steps( array $license = array() ): array {
		// SET-LIC-24: the steps of the product's catalog file in the language of the customer, else the built-in ones.
		$steps = '' !== (string) ( $license['product_key'] ?? '' ) ? \WPLC\Catalog\CatalogStore::install_steps( (string) $license['product_key'] ) : array();
		if ( ! $steps ) {
			$steps = array(
				__( 'Download the plugin ZIP file in your account under "Licenses".', 'wp-license' ),
				__( 'In the WordPress dashboard of your site, go to Plugins > Add New > Upload Plugin, choose the ZIP file, then install and activate it.', 'wp-license' ),
				__( 'Open the license settings of the plugin, enter your license key and activate the license for the site.', 'wp-license' ),
			);
		}

		/**
		 * Filter the installation steps shown in the account and in the license email.
		 *
		 * @param string[]            $steps   Plain-text steps: those of the catalog file of the product in the
		 *                                     language of the customer (field install_steps), else the built-in ones.
		 * @param array<string,mixed> $license License row, may be empty.
		 */
		$filtered = array();
		foreach ( (array) apply_filters( 'wplc_install_steps', $steps, $license ) as $step ) {
			if ( is_scalar( $step ) && '' !== (string) $step ) {
				$filtered[] = (string) $step;
			}
		}

		return $filtered;
	}

	/**
	 * Documentation link of a product, when the shop provides one.
	 *
	 * @param string $product_key Product key.
	 * @return string URL or an empty string.
	 */
	public static function docs_url( string $product_key ): string {
		/**
		 * Filter the documentation URL shown with the installation steps.
		 *
		 * @param string $url         URL: the field docs_url of the catalog file of the product in the language
		 *                            of the customer (SET-LIC-24), empty for none.
		 * @param string $product_key Product key.
		 */
		$url = (string) apply_filters( 'wplc_product_docs_url', '' !== $product_key ? \WPLC\Catalog\CatalogStore::docs_url( $product_key ) : '', $product_key );

		return esc_url_raw( $url );
	}

	/**
	 * Customer-facing name of a plan, for screens that always show a plan.
	 *
	 * The plan name of the catalog file or the bought product or variation (see plan_label());
	 * otherwise the internal key is made readable ("single-site" becomes "Single Site"). Can be filtered.
	 *
	 * @param string              $plan_key Plan key.
	 * @param array<string,mixed> $license  License row.
	 * @return string
	 */
	public static function plan_display_name( string $plan_key, array $license = array() ): string {
		$label = self::plan_label( $license, '' );
		if ( '' === $label ) {
			$label = ucwords( trim( (string) preg_replace( '/[-_.]+/', ' ', $plan_key ) ) );
		}

		/**
		 * Filter the plan name shown to customers.
		 *
		 * @param string              $label    Readable plan name.
		 * @param string              $plan_key Internal plan key.
		 * @param array<string,mixed> $license  License row.
		 */
		$filtered = (string) apply_filters( 'wplc_plan_label', $label, $plan_key, $license );

		return '' !== $filtered ? $filtered : $label;
	}

	/**
	 * Address customers can reply to: the setting "Support email address", else the
	 * sender address of the shop emails, else the address of the administrator (SET-LIC-23).
	 *
	 * @return string
	 */
	public static function support_email(): string {
		$address = \WPLC\Settings\Registry::string( 'support_email' );
		if ( ! is_email( $address ) ) {
			$address = (string) get_option( 'woocommerce_email_from_address', '' );
		}
		if ( ! is_email( $address ) ) {
			$address = (string) get_option( 'admin_email', '' );
		}

		/**
		 * Filter the support contact named in license emails. Wins over the setting.
		 *
		 * @param string $address Email address: the setting "Support email address", else the shop sender, else the administrator.
		 */
		$filtered = (string) apply_filters( 'wplc_support_email', $address );

		return is_email( $filtered ) ? $filtered : '';
	}

	/**
	 * Address of the support page of the shop: the setting "Support page", or '' (SET-LIC-23).
	 *
	 * @return string An http(s) URL or ''.
	 */
	public static function support_url(): string {
		/**
		 * Filter the address of the support page that the customer account and the cancellation page link to. Wins over the setting.
		 *
		 * @since 0.2.0
		 *
		 * @param string $url The setting "Support page"; empty = no link.
		 */
		$url = (string) apply_filters( 'wplc_support_url', \WPLC\Settings\Registry::string( 'support_url' ) );

		return 1 === preg_match( '#^https?://[^\s<>"\']+$#i', $url ) ? $url : '';
	}

	/**
	 * Pay link of an open renewal order of a past-due license, or an empty string.
	 *
	 * Mirrors the lookup in the customer portal, but accepts every gateway.
	 *
	 * @param array<string,mixed> $license License row.
	 * @return string
	 */
	private static function pay_url( array $license ): string {
		global $wpdb;

		if ( 'past_due' !== (string) ( $license['status'] ?? '' ) || ! function_exists( 'wc_get_order' ) ) {
			return '';
		}

		$tables   = Schema::table_names();
		$order_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT renewal_order_id FROM {$tables['renewals']} WHERE license_id = %d AND status IN (%s,%s) AND renewal_order_id IS NOT NULL ORDER BY created_at DESC, id DESC LIMIT 1",
				(int) $license['id'],
				'failed',
				'manual_action_required'
			)
		);
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if (
			! $order instanceof \WC_Order
			|| (int) $order->get_customer_id() !== (int) $license['customer_id']
			|| ! $order->needs_payment()
			// B-191: a declined combined order is closed; each license is paid on its own.
			|| \WPLC\Billing\RenewalOrder::is_combined( $order )
		) {
			return '';
		}

		return (string) $order->get_checkout_payment_url();
	}

	/**
	 * Whether the product of a license can be bought in the shop (PK-05).
	 *
	 * False only when the product the license was bought or issued as is known
	 * and is not for sale (private, draft, password protected or not
	 * purchasable), e.g. a project product licensed by hand. A license whose
	 * product cannot be found keeps the normal wording.
	 *
	 * @param array<string,mixed> $license License row.
	 * @return bool
	 */
	public static function sold_in_shop( array $license ): bool {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return true;
		}
		$product = \WPLC\Billing\RenewalOrder::purchased_product( $license );

		return ! $product || \WPLC\Catalog\Catalog::is_for_sale( $product );
	}

	/**
	 * Display name of a licensed product.
	 *
	 * @param string $product_key Product key.
	 * @return string
	 */
	public static function product_name( string $product_key ): string {
		global $wpdb;

		if ( '' === $product_key ) {
			return '';
		}
		$tables = Schema::table_names();
		$name   = $wpdb->get_var(
			$wpdb->prepare( "SELECT display_name FROM {$tables['products']} WHERE product_key = %s LIMIT 1", $product_key )
		);

		return is_string( $name ) && '' !== trim( $name ) ? $name : $product_key;
	}

	/**
	 * Format a timestamp in the site's date format and timezone.
	 *
	 * @param int  $timestamp Unix timestamp.
	 * @param bool $with_time Whether to append the time and the timezone.
	 * @return string
	 */
	public static function format_date( int $timestamp, bool $with_time = false ): string {
		$format = (string) get_option( 'date_format', 'Y-m-d' );
		$format = '' === $format ? 'Y-m-d' : $format;
		if ( $with_time ) {
			$time    = (string) get_option( 'time_format', 'H:i' );
			$format .= ' ' . ( '' === $time ? 'H:i' : $time ) . ' (T)';
		}
		$date = function_exists( 'wp_date' ) ? wp_date( $format, $timestamp ) : false;
		if ( is_string( $date ) && '' !== $date ) {
			return $date;
		}

		return $with_time ? gmdate( 'Y-m-d H:i', $timestamp ) . ' (UTC)' : gmdate( 'Y-m-d', $timestamp );
	}

	/**
	 * Fetch one license row.
	 *
	 * @param int $license_id License ID.
	 * @return array<string,mixed>|null
	 */
	public static function get_license( int $license_id ): ?array {
		global $wpdb;

		if ( $license_id <= 0 ) {
			return null;
		}
		$tables = Schema::table_names();
		$row    = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$tables['licenses']} WHERE id = %d LIMIT 1", $license_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Write to the WooCommerce log. Messages must not contain keys or secrets.
	 *
	 * @param string $level      Log level.
	 * @param string $message    Message.
	 * @param int    $license_id Related license ID, if any.
	 * @return void
	 */
	public static function log( string $level, string $message, int $license_id = 0 ): void {
		// Log::write() masks addresses: mailer errors can quote the recipient.
		\WPLC\Infrastructure\Log::write( $level, $message, $license_id > 0 ? array( 'license_id' => $license_id ) : array() );
	}
}
