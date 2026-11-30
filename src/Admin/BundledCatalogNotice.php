<?php
/**
 * One-time admin notice after an update imported the shipped catalog files and holds back what plans grant.
 *
 * @package WPLC
 */

namespace WPLC\Admin;

use WPLC\Catalog\BundledCatalogs;
use WPLC\Catalog\PlanKeyCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Proposal 5 of the check of 30 Nov 2026 (PROD-14).
 *
 * An update of the plugin imports the shipped catalog files by itself. When such a file holds back
 * an entitlement that an active plan grants, the operator so far learned it from the diagnostics
 * page, the catalog screen, the product editor and the daily mail. This notice says it once, where
 * the operator is after an update:
 *
 * - only after an automatic import (not after the button or `wp wplc catalog sync`, whose result
 *   is shown at once), and only when that import found plans that grant a held-back key;
 * - only to users who may manage the catalog, on the dashboard, the plugin and update screens,
 *   the screens of this plugin and the product screens;
 * - until the user dismisses it: the dismissal is stored with the notice of that import, so the
 *   same import is never shown to that user again, and a later import with such plans is;
 * - not when none of the named plans grants a held-back key any more;
 * - per site: the record and the dismissals are options of the site.
 */
final class BundledCatalogNotice {

	/**
	 * Form action of the dismissal.
	 */
	public const ACTION = 'wplc_dismiss_held_notice';

	/**
	 * Register the notice and its dismissal.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'dismiss' ) );
	}

	/**
	 * Whether the current screen shows the notice.
	 *
	 * @return bool
	 */
	private static function on_a_screen_for_it(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = is_object( $screen ) ? (string) $screen->id : '';

		return false !== strpos( $id, 'wplc' ) || in_array( $id, array( 'dashboard', 'plugins', 'update-core', 'product', 'edit-product' ), true );
	}

	/**
	 * The plans of the stored notice that still grant a held-back key, with the keys they still grant.
	 *
	 * @param array<string,mixed> $notice BundledCatalogs::notice().
	 * @return array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,keys:string[]}>
	 */
	public static function plans_still_held( array $notice ): array {
		$now = array();
		foreach ( PlanKeyCheck::plans_with_held_back_keys() as $plan ) {
			$now[ $plan['plan_id'] ] = $plan;
		}
		$plans = array();
		foreach ( (array) ( $notice['plans'] ?? array() ) as $plan ) {
			$current = $now[ (int) $plan['plan_id'] ] ?? null;
			$keys    = null === $current ? array() : array_values( array_intersect( (array) $plan['keys'], $current['keys'] ) );
			if ( $keys ) {
				$plans[] = array( 'keys' => $keys ) + $current;
			}
		}

		return $plans;
	}

	/**
	 * Render the notice.
	 *
	 * @return void
	 */
	public static function render(): void {
		// The record is an autoloaded option: without a notice this costs nothing.
		$notice = BundledCatalogs::notice();
		if ( ! $notice || ! Capabilities::can( 'manage_catalog' ) || in_array( get_current_user_id(), $notice['dismissed'], true ) || ! self::on_a_screen_for_it() ) {
			return;
		}
		$plans = self::plans_still_held( $notice );
		if ( ! $plans ) {
			return;
		}
		echo self::html( $notice, $plans ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
	}

	/**
	 * The notice as HTML.
	 *
	 * @param array<string,mixed>            $notice BundledCatalogs::notice().
	 * @param array<int,array<string,mixed>> $plans  plans_still_held().
	 * @return string
	 */
	public static function html( array $notice, array $plans ): string {
		$html  = '<div class="notice notice-warning wplc-held-notice"><p><strong>' . esc_html__( 'WP License Captain: an update holds back entitlements that your plans sell', 'wp-license' ) . '</strong></p><p>';
		$html .= esc_html(
			sprintf(
				/* translators: 1: date and time, 2: plugin version. */
				__( 'The catalog files shipped with the plugin were imported automatically on %1$s (plugin version %2$s). They mark entitlements as held back (planned, not available yet) that these active plans grant:', 'wp-license' ),
				Format::date( gmdate( 'Y-m-d H:i:s', (int) $notice['time'] ), true ),
				(string) $notice['version']
			)
		);
		$html .= '</p><ul class="ul-disc">';
		foreach ( $plans as $plan ) {
			$label = PlanKeyCheck::plan_label( $plan );
			$url   = (int) $plan['product_id'] > 0 ? get_edit_post_link( (int) $plan['product_id'], 'raw' ) : '';
			$html .= '<li>' . ( $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label ) ) . ': ';
			foreach ( array_values( (array) $plan['keys'] ) as $index => $key ) {
				$html .= ( $index ? ', ' : '' ) . '<code>' . esc_html( (string) $key ) . '</code>';
			}
			$html .= '</li>';
		}
		$html .= '</ul><p>' . esc_html__( 'Nothing is blocked: the plans keep selling these entitlements and licenses that were issued keep them, but the add-on does not deliver the function yet.', 'wp-license' );
		$html .= ' <a href="' . esc_url( admin_url( 'admin.php?page=' . CatalogFileAdmin::PAGE ) ) . '">' . esc_html__( 'License catalog files: what was imported and what you can do', 'wp-license' ) . '</a></p>';
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="notice" value="' . esc_attr( (string) $notice['id'] ) . '">';
		$html .= wp_nonce_field( self::ACTION, '_wpnonce', true, false );
		$html .= '<p><button type="submit" class="button button-secondary">' . esc_html__( 'Dismiss this notice', 'wp-license' ) . '</button></p></form></div>';

		return $html;
	}

	/**
	 * Store the dismissal of the current user and return to the screen the notice was on.
	 *
	 * @return void
	 */
	public static function dismiss(): void {
		if ( ! Capabilities::can( 'manage_catalog' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage license mappings.', 'wp-license' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$id = isset( $_POST['notice'] ) ? sanitize_key( wp_unslash( $_POST['notice'] ) ) : '';
		BundledCatalogs::dismiss_notice( get_current_user_id(), $id );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}
}
