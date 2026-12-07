<?php
/**
 * Shared presentation helpers for the admin screens and the customer account.
 *
 * @package WPLC
 */

namespace WPLC\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Translated status labels and site-timezone date handling.
 */
final class Format {

	/**
	 * Translated labels for license statuses.
	 *
	 * @return array<string,string>
	 */
	public static function license_status_labels(): array {
		return array(
			'pending'   => __( 'Pending', 'wp-license' ),
			'active'    => __( 'Active', 'wp-license' ),
			'past_due'  => __( 'Payment overdue', 'wp-license' ),
			'suspended' => __( 'Suspended', 'wp-license' ),
			'revoked'   => __( 'Revoked', 'wp-license' ),
			'expired'   => __( 'Expired', 'wp-license' ),
		);
	}

	/**
	 * Translated label for one license status.
	 *
	 * @param string $status Stored status.
	 * @return string
	 */
	public static function license_status_label( string $status ): string {
		return self::label_from( self::license_status_labels(), $status );
	}

	/**
	 * Translated labels for site activation statuses.
	 *
	 * @return array<string,string>
	 */
	public static function activation_status_labels(): array {
		return array(
			'active'      => __( 'Active', 'wp-license' ),
			'deactivated' => __( 'Deactivated', 'wp-license' ),
		);
	}

	/**
	 * Translated label for one activation status.
	 *
	 * @param string $status Stored status.
	 * @return string
	 */
	public static function activation_status_label( string $status ): string {
		return self::label_from( self::activation_status_labels(), $status );
	}

	/**
	 * Translated labels for renewal statuses.
	 *
	 * @return array<string,string>
	 */
	public static function renewal_status_labels(): array {
		return array(
			'scheduled'              => __( 'Scheduled', 'wp-license' ),
			'processing'             => __( 'Processing', 'wp-license' ),
			'paid'                   => __( 'Paid', 'wp-license' ),
			'succeeded'              => __( 'Paid', 'wp-license' ),
			'failed'                 => __( 'Failed', 'wp-license' ),
			'manual_action_required' => __( 'Customer action required', 'wp-license' ),
			'reconciling'            => __( 'Checking payment result', 'wp-license' ),
			'review_required'        => __( 'Review required', 'wp-license' ),
			'closed'                 => __( 'Review closed without booking', 'wp-license' ),
			'payment_review'         => __( 'Payment result unclear – check manually', 'wp-license' ),
			'cancelled'              => __( 'Cancelled', 'wp-license' ),
			'manual'                 => __( 'Awaiting customer payment', 'wp-license' ),
			'refunded'               => __( 'Refunded', 'wp-license' ),
			'expired'                => __( 'Expired', 'wp-license' ),
		);
	}

	/**
	 * Translated label for one renewal status.
	 *
	 * @param string $status Stored status.
	 * @return string
	 */
	public static function renewal_status_label( string $status ): string {
		return self::label_from( self::renewal_status_labels(), $status );
	}

	/**
	 * Translated labels for activation environments.
	 *
	 * @return array<string,string>
	 */
	public static function environment_labels(): array {
		return array(
			'production'  => __( 'Live', 'wp-license' ),
			'staging'     => __( 'Staging', 'wp-license' ),
			'development' => __( 'Development', 'wp-license' ),
		);
	}

	/**
	 * Translated label for one activation environment.
	 *
	 * @param string $environment Stored environment.
	 * @return string
	 */
	public static function environment_label( string $environment ): string {
		return self::label_from( self::environment_labels(), $environment );
	}

	/**
	 * Renewal mode of a license: auto, manual or cancelling.
	 *
	 * @param array<string,mixed> $license License row.
	 * @return string One of auto, manual, cancelling.
	 */
	public static function renewal_mode( array $license ): string {
		if ( ! empty( $license['cancel_at_period_end'] ) ) {
			return 'cancelling';
		}
		return ! empty( $license['renewal_enabled'] ) ? 'auto' : 'manual';
	}

	/**
	 * Translated label for the renewal mode of a license.
	 *
	 * @param array<string,mixed> $license License row.
	 * @return string
	 */
	public static function renewal_mode_label( array $license ): string {
		$labels = array(
			'auto'       => __( 'Automatic', 'wp-license' ),
			'manual'     => __( 'Manual', 'wp-license' ),
			'cancelling' => __( 'Cancels at period end', 'wp-license' ),
		);
		return $labels[ self::renewal_mode( $license ) ];
	}

	/**
	 * Format a stored UTC datetime in the site timezone.
	 *
	 * @param mixed  $utc_datetime 'Y-m-d H:i:s' in UTC, or empty.
	 * @param bool   $with_time    Whether to append the time.
	 * @param string $empty        Text for a missing date.
	 * @return string
	 */
	public static function date( $utc_datetime, bool $with_time = false, string $empty = '—' ): string {
		$timestamp = self::utc_timestamp( $utc_datetime );
		if ( null === $timestamp ) {
			return $empty;
		}

		$format = (string) get_option( 'date_format', 'Y-m-d' );
		if ( $with_time ) {
			$format .= ' ' . (string) get_option( 'time_format', 'H:i' );
		}
		$formatted = wp_date( $format, $timestamp );

		return is_string( $formatted ) ? $formatted : $empty;
	}

	/**
	 * Parse a stored UTC datetime.
	 *
	 * @param mixed $utc_datetime 'Y-m-d H:i:s' in UTC.
	 * @return int|null Unix timestamp, or null for empty/invalid input.
	 */
	public static function utc_timestamp( $utc_datetime ): ?int {
		if ( ! is_string( $utc_datetime ) || '' === $utc_datetime || 0 === strpos( $utc_datetime, '0000-00-00' ) ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc_datetime, new \DateTimeZone( 'UTC' ) );
		if ( ! $date instanceof \DateTimeImmutable || $date->format( 'Y-m-d H:i:s' ) !== $utc_datetime ) {
			return null;
		}
		return $date->getTimestamp();
	}

	/**
	 * Convert a calendar date entered in the site timezone to the UTC end of that day.
	 *
	 * @param string        $date     Date as 'Y-m-d' (HTML date input).
	 * @param \DateTimeZone $timezone Site timezone.
	 * @return string 'Y-m-d H:i:s' in UTC, or an empty string for an invalid date.
	 */
	public static function local_date_to_utc_end_of_day( string $date, \DateTimeZone $timezone ): string {
		$date = trim( $date );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return '';
		}
		$local = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone );
		if ( ! $local instanceof \DateTimeImmutable || $local->format( 'Y-m-d' ) !== $date ) {
			return '';
		}

		return $local
			->setTime( 23, 59, 59 )
			->setTimezone( new \DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Convert a local calendar date to the UTC start of that day (00:00:00 local).
	 *
	 * @param string        $date     'Y-m-d' in the site timezone.
	 * @param \DateTimeZone $timezone Site timezone.
	 * @return string 'Y-m-d H:i:s' UTC, or '' for an invalid date.
	 */
	public static function local_date_to_utc_start_of_day( string $date, \DateTimeZone $timezone ): string {
		$date = trim( $date );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return '';
		}
		$local = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone );
		if ( ! $local instanceof \DateTimeImmutable || $local->format( 'Y-m-d' ) !== $date ) {
			return '';
		}

		return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Calendar date in the site timezone for a stored UTC datetime (for date inputs).
	 *
	 * @param mixed         $utc_datetime 'Y-m-d H:i:s' in UTC.
	 * @param \DateTimeZone $timezone     Site timezone.
	 * @return string 'Y-m-d' or an empty string.
	 */
	public static function utc_to_local_date( $utc_datetime, \DateTimeZone $timezone ): string {
		$timestamp = self::utc_timestamp( $utc_datetime );
		if ( null === $timestamp ) {
			return '';
		}
		$date = new \DateTimeImmutable( '@' . $timestamp );
		return $date->setTimezone( $timezone )->format( 'Y-m-d' );
	}

	/**
	 * Readable names of the audit actions support meets most often (A-122).
	 *
	 * Other actions are made readable from their code; the code itself stays
	 * visible next to the label for searching and filtering.
	 *
	 * @return array<string,string>
	 */
	public static function audit_action_labels(): array {
		$labels = array(
			'license_issued'                  => __( 'License issued', 'wp-license' ),
			'license_issued_manually'         => __( 'License added manually', 'wp-license' ),
			'admin_status_change'             => __( 'Status changed by support', 'wp-license' ),
			'admin_extend'                    => __( 'Term changed by support', 'wp-license' ),
			'admin_restore'                   => __( 'License restored', 'wp-license' ),
			'admin_site_released'             => __( 'Site released by support', 'wp-license' ),
			'admin_sites_released'            => __( 'All sites released by support', 'wp-license' ),
			'admin_bulk_action'               => __( 'Bulk action', 'wp-license' ),
			'admin_issue_for_order'           => __( 'Missing licenses issued for an order', 'wp-license' ),
			'admin_plan_change'               => __( 'Plan changed by support', 'wp-license' ),
			'admin_renewal_amount_changed'    => __( 'Renewal amount changed by support', 'wp-license' ),
			'renewal_price_change_announced'  => __( 'New renewal price announced', 'wp-license' ),
			'renewal_price_change_notified'   => __( 'Customer notified of the new renewal price', 'wp-license' ),
			'renewal_price_change_applied'    => __( 'New renewal price took effect', 'wp-license' ),
			'renewal_price_change_withdrawn'  => __( 'Announced renewal price withdrawn', 'wp-license' ),
			'renewal_price_change_dropped'    => __( 'Announced renewal price dropped (plan changed)', 'wp-license' ),
			'renewal_price_change_not_applied' => __( 'Announced renewal price not applied (no notice sent)', 'wp-license' ),
			'catalog_file_imported'           => __( 'Catalog file imported', 'wp-license' ),
			'catalog_release_import_refused'  => __( 'Catalog file of a release package not imported', 'wp-license' ),
			'catalog_keys_removed_in_use'     => __( 'Catalog import removed entitlements that plans still grant', 'wp-license' ),
			'catalog_keys_planned_in_use'     => __( 'Catalog import holds back entitlements that plans still grant', 'wp-license' ),
			'catalog_product_removed'         => __( 'Product removed from the catalog', 'wp-license' ),
			'plan_change_scheduled'           => __( 'Plan change scheduled', 'wp-license' ),
			'plan_change_cancelled'           => __( 'Plan change withdrawn', 'wp-license' ),
			'license_key_reissued'            => __( 'New key issued', 'wp-license' ),
			'license_key_shown'               => __( 'License key shown in the customer account', 'wp-license' ),
			'license_key_show_limited'        => __( 'Hourly limit of shown license keys reached', 'wp-license' ),
			'license_invitation_limited'      => __( 'Hourly limit of invitations and transfer offers reached', 'wp-license' ),
			'license_key_resend_requested'    => __( 'Key email sent again', 'wp-license' ),
			'license_owner_changed'           => __( 'Owner changed', 'wp-license' ),
			'cancellation_scheduled'          => __( 'Cancelled for the end of the term', 'wp-license' ),
			'cancellation_withdrawn'          => __( 'Cancellation withdrawn', 'wp-license' ),
			'renewal_enabled'                 => __( 'Automatic renewal switched on', 'wp-license' ),
			'renewal_disabled'                => __( 'Automatic renewal switched off', 'wp-license' ),
			'renewal_succeeded'               => __( 'Renewal paid', 'wp-license' ),
			'renewal_failed'                  => __( 'Renewal payment failed', 'wp-license' ),
			'renewal_review_required'         => __( 'Renewal needs review', 'wp-license' ),
			'renewal_review_booked'           => __( 'Reviewed renewal booked', 'wp-license' ),
			'renewal_review_closed'           => __( 'Renewal review closed', 'wp-license' ),
			'renewal_refunded'                => __( 'Renewal refunded', 'wp-license' ),
			'renewal_cancelled'               => __( 'Renewal cancelled', 'wp-license' ),
			'manual_renewal_started'          => __( 'Manual renewal started', 'wp-license' ),
			'manual_renewal_paid'             => __( 'Manual renewal paid', 'wp-license' ),
			'site_activated'                  => __( 'Site activated', 'wp-license' ),
			'site_deactivated'                => __( 'Site deactivated', 'wp-license' ),
			'site_url_changed'                => __( 'Site address changed', 'wp-license' ),
			'site_transferred'                => __( 'Site moved to another license', 'wp-license' ),
			'site_transferred_out'            => __( 'Site moved to another license', 'wp-license' ),
			'site_transferred_in'             => __( 'Site taken over from another license', 'wp-license' ),
			'chargeback_received'             => __( 'Chargeback received', 'wp-license' ),
			'partial_refund_review'           => __( 'Partial refund: please review', 'wp-license' ),
			'payment_method_changed'          => __( 'Payment method changed', 'wp-license' ),
			'package_downloaded'              => __( 'Package downloaded', 'wp-license' ),
			'settings_updated'                => __( 'Settings changed', 'wp-license' ),
			'licenses_exported'               => __( 'Licenses exported', 'wp-license' ),
			'audit_log_exported'              => __( 'Audit log exported', 'wp-license' ),
			'license_erased'                  => __( 'Personal data erased', 'wp-license' ),
			'license_anonymized'              => __( 'License anonymized', 'wp-license' ),
		);

		/**
		 * Filters the readable names of audit actions on the admin screens.
		 *
		 * @param array<string,string> $labels Action code => label.
		 */
		$filtered = (array) apply_filters( 'wplc_audit_action_labels', $labels );

		return $filtered ? $filtered : $labels;
	}

	/**
	 * Readable name of an audit action.
	 *
	 * @param string $action Stored action code.
	 * @return string
	 */
	public static function audit_action_label( string $action ): string {
		return self::label_from( self::audit_action_labels(), $action );
	}

	/**
	 * Escaped table cell of an audit action: readable name, code below it.
	 *
	 * @param string $action Stored action code.
	 * @return string HTML.
	 */
	public static function audit_action_html( string $action ): string {
		return esc_html( self::audit_action_label( $action ) ) . '<br><code>' . esc_html( $action ) . '</code>';
	}

	/**
	 * Heading of a date column whose values are shown in the site timezone (A-122).
	 *
	 * @return string
	 */
	public static function date_heading(): string {
		/* translators: %s: site timezone, for example Europe/Berlin or +02:00. */
		return sprintf( __( 'Date (%s)', 'wp-license' ), wp_timezone_string() );
	}

	/**
	 * Look up a label; unknown values are made readable instead of shown raw.
	 *
	 * @param array<string,string> $labels Label map.
	 * @param string               $value  Stored value.
	 * @return string
	 */
	private static function label_from( array $labels, string $value ): string {
		if ( isset( $labels[ $value ] ) ) {
			return $labels[ $value ];
		}
		return '' === $value ? '—' : ucfirst( str_replace( '_', ' ', $value ) );
	}
}
