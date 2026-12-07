<?php
/**
 * Admin screen for the catalog files (`wplc-catalog.json`) of the license products.
 *
 * @package WPLC
 */

namespace WPLC\Admin;

use WPLC\Catalog\BundledCatalogs;
use WPLC\Catalog\CatalogFile;
use WPLC\Catalog\CatalogStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the imported products with their entitlements, imports a catalog file, exports and
 * removes a product (T-150). Needs the capability for the license catalog.
 */
final class CatalogFileAdmin {
	const NONCE_ACTION = 'wplc_catalog_file';
	const PAGE         = 'wplc-catalog-files';

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ), 15 );
		add_action( 'admin_post_wplc_import_catalog_file', array( self::class, 'import' ) );
		add_action( 'admin_post_wplc_export_catalog_file', array( self::class, 'export' ) );
		add_action( 'admin_post_wplc_remove_catalog_product', array( self::class, 'remove' ) );
		add_action( 'admin_post_wplc_sync_bundled_catalogs', array( self::class, 'sync_bundled' ) );
	}

	/**
	 * @return string
	 */
	private static function capability(): string {
		return Capabilities::cap( 'manage_catalog' );
	}

	/**
	 * Add the screen below the license menu.
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		add_submenu_page(
			Capabilities::menu_parent(),
			__( 'License catalog files', 'wp-license' ),
			__( 'License catalog files', 'wp-license' ),
			self::capability(),
			self::PAGE,
			array( self::class, 'render' )
		);
		LicenseAdmin::connect_page( self::PAGE, __( 'License catalog files', 'wp-license' ) );
	}

	/**
	 * Render the list of products and the import form.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to manage license mappings.', 'wp-license' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap wplc-catalog-files"><h1>' . esc_html__( 'License catalog files', 'wp-license' ) . '</h1>';
		self::render_result();
		echo '<p>' . esc_html__( 'A catalog file (wplc-catalog.json) describes one license product: its product key, the prefix of its entitlement keys, and every entitlement with its labels. The add-on of the product ships the file. The product editor offers the entitlements listed here as tick boxes; planned products and planned entitlements are not offered.', 'wp-license' ) . '</p>';

		self::render_held_back_plans();

		$products = CatalogStore::all();
		if ( ! $products ) {
			echo '<p><strong>' . esc_html__( 'No catalog file has been imported yet. The product editor offers no entitlements until one is imported; entitlements can still be entered as JSON.', 'wp-license' ) . '</strong></p>';
		} else {
			echo '<table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'Product key', 'wp-license' ), __( 'Name', 'wp-license' ), __( 'Prefix', 'wp-license' ), __( 'Status', 'wp-license' ), __( 'Entitlements', 'wp-license' ), __( 'Imported', 'wp-license' ), __( 'Actions', 'wp-license' ) ) as $heading ) {
				echo '<th scope="col">' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $products as $product_key => $product ) {
				self::render_row( (string) $product_key, $product );
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Import a catalog file', 'wp-license' ) . '</h2>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wplc_import_catalog_file">';
		self::nonce_field();
		echo '<p><label for="wplc-catalog-file">' . esc_html__( 'Catalog file (JSON)', 'wp-license' ) . '</label><br>';
		echo '<input type="file" id="wplc-catalog-file" name="catalog_file" accept=".json,application/json" required aria-describedby="wplc-catalog-file-help"></p>';
		echo '<p><button class="button button-primary" type="submit">' . esc_html__( 'Import catalog file', 'wp-license' ) . '</button></p></form>';
		echo '<p id="wplc-catalog-file-help">' . esc_html__( 'The import replaces the whole definition of the product named in the file. An entitlement that is no longer in the file leaves the list; plans and licenses that store it keep it. Importing the same file again changes nothing. Every import is recorded in the audit log.', 'wp-license' ) . '</p>';
		self::render_bundled();
		echo '</div>';
	}

	/**
	 * Warning that stays as long as an active plan grants an entitlement its catalog file holds back
	 * (PROD-14, owner decision K3 of 30 Nov 2026: allowed, but said clearly).
	 *
	 * @return void
	 */
	private static function render_held_back_plans(): void {
		$plans = \WPLC\Catalog\PlanKeyCheck::plans_with_held_back_keys();
		if ( ! $plans ) {
			return;
		}
		echo '<div class="notice notice-warning inline wplc-held-back-plans"><p><strong>' . esc_html__( 'Plans that sell entitlements which are held back', 'wp-license' ) . '</strong></p>';
		echo '<p>' . esc_html__( 'These active plans grant entitlements that their catalog file marks as planned: the add-on does not deliver the function yet. Nothing is blocked: the plans keep selling these entitlements and licenses that were issued keep them. To stop selling one, open the product and delete the key from the field "Advanced: additional entitlements (JSON)".', 'wp-license' ) . '</p><ul class="ul-disc">';
		foreach ( $plans as $plan ) {
			$label = \WPLC\Catalog\PlanKeyCheck::plan_label( $plan );
			$url   = $plan['product_id'] > 0 ? get_edit_post_link( $plan['product_id'], 'raw' ) : '';
			echo '<li>' . ( $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label ) ) . ': ';
			foreach ( $plan['keys'] as $index => $key ) {
				echo ( $index ? ', ' : '' ) . '<code>' . esc_html( $key ) . '</code>';
			}
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * The catalog files shipped with the plugin: what an update does with them, when they were read
	 * last, and a button to read them now (the same as `wp wplc catalog sync`). Not shown when the
	 * package has no such files.
	 *
	 * @return void
	 */
	private static function render_bundled(): void {
		if ( BundledCatalogs::NO_FILES === BundledCatalogs::hash() ) {
			return;
		}
		$state = BundledCatalogs::state();
		echo '<h2>' . esc_html__( 'Catalog files shipped with the plugin', 'wp-license' ) . '</h2>';
		echo '<p>' . esc_html__( 'This package ships catalog files. An update of the plugin imports them again for every product marked "shipped with the plugin" in the list above. A product whose catalog came from a release package, an upload or the command line is never replaced by a shipped file, and a product that was removed here stays removed. Plans and licenses are never changed.', 'wp-license' ) . '</p>';
		if ( $state['checked_at'] > 0 ) {
			/* translators: 1: date and time, 2: plugin version. */
			echo '<p>' . esc_html( sprintf( __( 'Last compared: %1$s (plugin version %2$s).', 'wp-license' ), Format::date( gmdate( 'Y-m-d H:i:s', $state['checked_at'] ), true ), $state['version'] ) );
			if ( ! empty( $state['last']['time'] ) && ! empty( $state['last']['imported'] ) && is_array( $state['last']['imported'] ) ) {
				/* translators: 1: date and time, 2: comma-separated product keys. */
				echo ' ' . esc_html( sprintf( __( 'Last change: %1$s, products: %2$s.', 'wp-license' ), Format::date( gmdate( 'Y-m-d H:i:s', (int) $state['last']['time'] ), true ), implode( ', ', array_map( 'strval', $state['last']['imported'] ) ) ) );
			}
			echo '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wplc_sync_bundled_catalogs">';
		self::nonce_field();
		echo '<p><button class="button button-secondary" type="submit">' . esc_html__( 'Read the shipped catalog files now', 'wp-license' ) . '</button></p></form>';
	}

	/**
	 * Lines that say what reading the shipped catalog files did (admin and command line).
	 *
	 * @param array<string,mixed> $sync Result of BundledCatalogs::sync().
	 * @return string[]
	 */
	public static function bundled_lines( array $sync ): array {
		$lines = array();
		switch ( (string) ( $sync['status'] ?? '' ) ) {
			case BundledCatalogs::STATUS_NO_FILES:
				return array( __( 'This package ships no catalog files. Nothing was imported.', 'wp-license' ) );
			case BundledCatalogs::STATUS_DOWNGRADED:
				return array( __( 'The shipped catalog files were last read by a newer version of the plugin. Nothing was imported.', 'wp-license' ) );
			case BundledCatalogs::STATUS_BUSY:
				return array( __( 'Another request is importing the shipped catalog files right now. Nothing was imported.', 'wp-license' ) );
		}
		foreach ( (array) ( $sync['reports'] ?? array() ) as $report ) {
			if ( is_array( $report ) ) {
				$warning = self::in_use_message( $report );
				$lines[] = self::result_message( $report ) . ( '' !== $warning ? ' ' . $warning : '' );
			}
		}
		$sources = self::source_names();
		foreach ( (array) ( $sync['kept'] ?? array() ) as $product_key => $reason ) {
			if ( 'removed' === $reason ) {
				/* translators: %s: product key. */
				$lines[] = sprintf( __( 'Product %s was not imported: it was removed from the catalog on this site.', 'wp-license' ), (string) $product_key );
			} elseif ( in_array( (string) $product_key, (array) ( $sync['differs'] ?? array() ), true ) ) {
				/* translators: 1: product key, 2: where the catalog of the product came from, for example "release package". */
				$lines[] = sprintf( __( 'Product %1$s was kept as it is although its shipped file differs: its catalog came from another source (%2$s), and a shipped file never replaces such a product. To follow the shipped file again: wp wplc catalog sync --adopt=%1$s', 'wp-license' ), (string) $product_key, $sources[ (string) $reason ] ?? (string) $reason );
			} else {
				/* translators: 1: product key, 2: where the catalog of the product came from, for example "release package". */
				$lines[] = sprintf( __( 'Product %1$s was not touched: its catalog came from another source (%2$s).', 'wp-license' ), (string) $product_key, $sources[ (string) $reason ] ?? (string) $reason );
			}
		}
		foreach ( (array) ( $sync['failed'] ?? array() ) as $file ) {
			/* translators: %s: file name. */
			$lines[] = sprintf( __( 'The shipped file %s is not a valid catalog file and was not imported.', 'wp-license' ), (string) $file );
		}
		if ( empty( $sync['reports'] ) && empty( $sync['failed'] ) ) {
			// "Matches" only when it does: a product kept for its source with another content, or a removed one, does not.
			$lines[] = empty( $sync['differs'] ) && ! in_array( 'removed', (array) ( $sync['kept'] ?? array() ), true )
				? __( 'The catalog already matches the shipped files. Nothing was changed.', 'wp-license' )
				: __( 'No shipped file was imported. Nothing was changed.', 'wp-license' );
		}

		return $lines;
	}

	/**
	 * Lines that say what reading the shipped catalog files would do, one per product (`wp wplc catalog sync --dry-run`).
	 *
	 * @param array<string,mixed> $preview Result of BundledCatalogs::preview().
	 * @return string[]
	 */
	public static function preview_lines( array $preview ): array {
		if ( BundledCatalogs::STATUS_PREVIEW !== (string) ( $preview['status'] ?? '' ) ) {
			// No folder, or the folder was last read by a newer version: the same sentence as for the real run.
			return self::bundled_lines( $preview );
		}
		$lines   = array();
		$sources = self::source_names();
		$kept    = (array) ( $preview['kept'] ?? array() );
		foreach ( (array) ( $preview['reports'] ?? array() ) as $product_key => $report ) {
			if ( ! is_array( $report ) ) {
				continue;
			}
			if ( CatalogStore::RESULT_UNCHANGED === (string) $report['result'] ) {
				/* translators: %s: product key. */
				$line = sprintf( __( 'Product %s: unchanged. The catalog already has the content of the shipped file.', 'wp-license' ), (string) $product_key );
			} elseif ( CatalogStore::RESULT_CREATED === (string) $report['result'] ) {
				$count = count( (array) $report['added'] );
				/* translators: 1: product key, 2: number of entitlements. */
				$line = sprintf( _n( 'Product %1$s: would be imported (new in the catalog, %2$s entitlement).', 'Product %1$s: would be imported (new in the catalog, %2$s entitlements).', $count, 'wp-license' ), (string) $product_key, number_format_i18n( $count ) );
			} else {
				// The numbers stand behind their labels, so the sentence needs no plural form (AUD-17).
				/* translators: 1: product key, 2: number of added entitlements, 3: number of removed entitlements, 4: number of changed entitlements. */
				$line = sprintf( __( 'Product %1$s: would be imported (entitlements added: %2$s, removed: %3$s, changed: %4$s).', 'wp-license' ), (string) $product_key, number_format_i18n( count( (array) $report['added'] ) ), number_format_i18n( count( (array) $report['removed'] ) ), number_format_i18n( count( (array) $report['changed'] ) ) );
			}
			$warning = self::in_use_message( $report );
			$lines[] = $line . ( '' !== $warning ? ' ' . $warning : '' );
		}
		foreach ( $kept as $product_key => $reason ) {
			if ( 'removed' === $reason ) {
				/* translators: %s: product key. */
				$lines[] = sprintf( __( 'Product %s: would be skipped. It was removed from the catalog on this site.', 'wp-license' ), (string) $product_key );
				continue;
			}
			$differs = in_array( (string) $product_key, (array) ( $preview['differs'] ?? array() ), true );
			$lines[] = sprintf(
				$differs
					/* translators: 1: product key, 2: where the catalog of the product came from, for example "release package". */
					? __( 'Product %1$s: would be skipped because of its origin (%2$s), although the shipped file differs from it.', 'wp-license' )
					/* translators: 1: product key, 2: where the catalog of the product came from, for example "release package". */
					: __( 'Product %1$s: would be skipped because of its origin (%2$s). The shipped file has the same content.', 'wp-license' ),
				(string) $product_key,
				$sources[ (string) $reason ] ?? (string) $reason
			);
		}
		foreach ( (array) ( $preview['failed'] ?? array() ) as $file ) {
			/* translators: %s: file name. */
			$lines[] = sprintf( __( 'The shipped file %s is not a valid catalog file and would not be imported.', 'wp-license' ), (string) $file );
		}

		return $lines;
	}

	/**
	 * Names of the sources of a catalog product.
	 *
	 * @return array<string,string>
	 */
	private static function source_names(): array {
		return array(
			CatalogStore::SOURCE_BUNDLED => __( 'shipped with the plugin', 'wp-license' ),
			CatalogStore::SOURCE_ADMIN   => __( 'uploaded', 'wp-license' ),
			CatalogStore::SOURCE_CLI     => __( 'command line', 'wp-license' ),
			CatalogStore::SOURCE_RELEASE => __( 'release package', 'wp-license' ),
		);
	}

	/**
	 * Read the shipped catalog files now (button on the screen).
	 *
	 * @return void
	 */
	public static function sync_bundled(): void {
		self::authorize();
		$sync = BundledCatalogs::sync( null, array(), (int) get_current_user_id(), true );
		self::finish(
			array(
				'ok'     => true,
				'errors' => array(),
				'result' => 'bundled_synced',
				'lines'  => self::bundled_lines( $sync ),
			)
		);
	}

	/**
	 * One product of the list.
	 *
	 * @param string              $product_key Product key.
	 * @param array<string,mixed> $product     Stored product.
	 * @return void
	 */
	private static function render_row( string $product_key, array $product ): void {
		$statuses = array(
			CatalogFile::STATUS_AVAILABLE => __( 'Available', 'wp-license' ),
			CatalogFile::STATUS_PLANNED   => __( 'Planned', 'wp-license' ),
		);
		$sources  = self::source_names();
		$status   = (string) $product['status'];
		$source   = (string) ( $product['source'] ?? '' );

		echo '<tr><td><code>' . esc_html( $product_key ) . '</code></td>';
		echo '<td>' . esc_html( CatalogStore::text( $product['name'] ?? array() ) ) . '</td>';
		echo '<td><code>' . esc_html( (string) $product['prefix'] ) . '.</code></td>';
		echo '<td>' . esc_html( $statuses[ $status ] ?? $status ) . '</td><td>';
		$entitlements = (array) $product['entitlements'];
		if ( ! $entitlements ) {
			echo '—';
		} else {
			echo '<ul style="margin:0">';
			foreach ( $entitlements as $entitlement ) {
				$planned = CatalogFile::STATUS_PLANNED === (string) $entitlement['status'] || CatalogFile::STATUS_PLANNED === $status;
				echo '<li>' . esc_html( CatalogStore::text( $entitlement['label'] ?? array() ) ) . ' <code>' . esc_html( (string) $entitlement['key'] ) . '</code>';
				if ( $planned ) {
					echo ' <em>(' . esc_html__( 'planned, not offered', 'wp-license' ) . ')</em>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}
		echo '</td><td>' . esc_html( Format::date( (string) ( $product['imported_at'] ?? '' ), true ) );
		echo '<br>' . esc_html( $sources[ $source ] ?? $source ) . '</td><td>';

		echo '<form method="post" class="wplc-inline-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wplc_export_catalog_file">';
		echo '<input type="hidden" name="product_key" value="' . esc_attr( $product_key ) . '">';
		self::nonce_field();
		echo '<button class="button button-secondary" type="submit">' . esc_html__( 'Export', 'wp-license' ) . '</button></form> ';

		// The confirmation is part of the form and checked by the server: this screen loads no script,
		// and removing must not depend on one.
		$confirm_id = 'wplc-catalog-remove-' . $product_key;
		echo '<form method="post" class="wplc-inline-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wplc_remove_catalog_product">';
		echo '<input type="hidden" name="product_key" value="' . esc_attr( $product_key ) . '">';
		self::nonce_field();
		echo '<label for="' . esc_attr( $confirm_id ) . '"><input type="checkbox" id="' . esc_attr( $confirm_id ) . '" name="confirm_remove" value="1" required> ';
		echo esc_html__( 'Remove from the catalog (plans and licenses keep their entitlements)', 'wp-license' ) . '</label> ';
		echo '<button class="button button-link-delete" type="submit">' . esc_html__( 'Remove', 'wp-license' ) . '</button></form>';
		echo '</td></tr>';
	}

	/**
	 * Print the stored result of the last action of this user, once.
	 *
	 * @return void
	 */
	private static function render_result(): void {
		$key    = self::result_key();
		$result = get_transient( $key );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_transient( $key );

		$errors  = isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : array();
		$warning = $errors ? '' : self::in_use_message( $result );
		echo '<div class="notice ' . ( $errors ? 'notice-error' : ( '' !== $warning ? 'notice-warning' : 'notice-success' ) ) . '"><p>' . esc_html( self::result_message( $result ) ) . '</p>';
		if ( '' !== $warning ) {
			echo '<p><strong>' . esc_html( $warning ) . '</strong></p>';
		}
		foreach ( isset( $result['lines'] ) && is_array( $result['lines'] ) ? $result['lines'] : array() as $line ) {
			echo '<p>' . esc_html( (string) $line ) . '</p>';
		}
		if ( $errors ) {
			echo '<ul class="ul-disc">';
			foreach ( array_slice( $errors, 0, 50 ) as $error ) {
				$path = (string) ( $error['path'] ?? '' );
				echo '<li>' . ( '' !== $path ? '<code>' . esc_html( $path ) . '</code> ' : '' ) . esc_html( self::error_message( (string) ( $error['code'] ?? '' ) ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Sentence for the result of an action.
	 *
	 * @param array<string,mixed> $result Stored result.
	 * @return string
	 */
	public static function result_message( array $result ): string {
		$product_key = (string) ( $result['product_key'] ?? '' );
		switch ( (string) ( $result['result'] ?? '' ) ) {
			case CatalogStore::RESULT_CREATED:
				$count = count( (array) ( $result['added'] ?? array() ) );
				/* translators: 1: product key, 2: number of entitlements. */
				return sprintf( _n( 'Product %1$s was added to the catalog with %2$s entitlement.', 'Product %1$s was added to the catalog with %2$s entitlements.', $count, 'wp-license' ), $product_key, number_format_i18n( $count ) );
			case CatalogStore::RESULT_UPDATED:
				/* translators: 1: product key, 2: number of added entitlements, 3: number of removed entitlements, 4: number of changed entitlements. */
				return sprintf( __( 'Product %1$s was updated. Entitlements added: %2$s, removed: %3$s, changed: %4$s.', 'wp-license' ), $product_key, number_format_i18n( count( (array) ( $result['added'] ?? array() ) ) ), number_format_i18n( count( (array) ( $result['removed'] ?? array() ) ) ), number_format_i18n( count( (array) ( $result['changed'] ?? array() ) ) ) );
			case CatalogStore::RESULT_UNCHANGED:
				/* translators: %s: product key. */
				return sprintf( __( 'Product %s is already in the catalog exactly as in this file. Nothing was changed.', 'wp-license' ), $product_key );
			case 'removed':
				/* translators: %s: product key. */
				return sprintf( __( 'Product %s was removed from the catalog.', 'wp-license' ), $product_key );
			case 'bundled_synced':
				return __( 'The catalog files shipped with the plugin were read.', 'wp-license' );
		}

		return empty( $result['errors'] ) || 'confirmation_missing' !== (string) ( $result['errors'][0]['code'] ?? '' ) ? __( 'The catalog file was not imported.', 'wp-license' ) : __( 'The catalog was not changed.', 'wp-license' );
	}

	/**
	 * Warning about entitlements that active plans grant although the catalog no longer offers them
	 * (PROD-14, owner decisions K2 and K3 of 30 Nov 2026): keys the import removed, and keys the
	 * file holds back. The same sentence in the admin, on the command line and next to a new release.
	 *
	 * @param array<string,mixed> $result Report of CatalogStore::import() or result of ReleaseCatalog.
	 * @return string Empty when there is nothing to warn about.
	 */
	public static function in_use_message( array $result ): string {
		$parts = array();
		$names = static function ( string $kind ) use ( $result ): string {
			$plans = array();
			foreach ( (array) ( $result['plans_in_use'] ?? array() ) as $plan ) {
				if ( is_array( $plan ) && ! empty( $plan[ $kind ] ) ) {
					$plans[] = \WPLC\Catalog\PlanKeyCheck::plan_label( $plan );
				}
			}

			return implode( ', ', $plans );
		};
		if ( ! empty( $result['removed_in_use'] ) ) {
			/* translators: %s: comma-separated entitlement keys. */
			$parts[] = sprintf( __( 'Active plans still grant entitlements that left the catalog: %s. Plans and licenses keep them; the product editor shows them in the JSON field.', 'wp-license' ), implode( ', ', (array) $result['removed_in_use'] ) );
			if ( '' !== $names( 'removed' ) ) {
				/* translators: %s: comma-separated plans, each as "plan key (product key, #ID of the shop product)". */
				$parts[] = sprintf( __( 'Plans: %s.', 'wp-license' ), $names( 'removed' ) );
			}
		}
		if ( ! empty( $result['planned_in_use'] ) ) {
			/* translators: %s: comma-separated entitlement keys. */
			$parts[] = sprintf( __( 'Warning: active plans grant entitlements that are held back (planned, not available yet): %s. The plans keep selling them and licenses keep them, but the add-on does not deliver the function yet. To stop selling one, delete it from the JSON field of the plan in the product editor.', 'wp-license' ), implode( ', ', (array) $result['planned_in_use'] ) );
			if ( '' !== $names( 'planned' ) ) {
				/* translators: %s: comma-separated plans, each as "plan key (product key, #ID of the shop product)". */
				$parts[] = sprintf( __( 'Plans: %s.', 'wp-license' ), $names( 'planned' ) );
			}
		}

		return implode( ' ', $parts );
	}

	/**
	 * Translated message of a validation error.
	 *
	 * @param string $code Error code of CatalogFile or CatalogStore.
	 * @return string
	 */
	public static function error_message( string $code ): string {
		$messages = array(
			'upload_failed'             => __( 'The file could not be uploaded.', 'wp-license' ),
			'file_not_found'            => __( 'The file does not exist or cannot be read.', 'wp-license' ),
			'file_too_large'            => __( 'The file is larger than 256 KB.', 'wp-license' ),
			'not_a_json_object'         => __( 'The file is not a JSON object.', 'wp-license' ),
			'format_missing'            => __( 'The field "format" is missing or not a whole number.', 'wp-license' ),
			'format_unsupported'        => __( 'This version reads catalog files of format 1 only.', 'wp-license' ),
			'product_key_invalid'       => __( 'The product key must consist of lowercase letters, digits and hyphens (2 to 100 characters).', 'wp-license' ),
			'prefix_missing'            => __( 'The field "prefix" is required when the file lists no entitlement.', 'wp-license' ),
			'prefix_invalid'            => __( 'The prefix must start with a lowercase letter and contain lowercase letters, digits, hyphens or underscores only.', 'wp-license' ),
			'prefix_in_use'             => __( 'Another product in the catalog already uses this prefix.', 'wp-license' ),
			'status_invalid'            => __( 'The status must be "available" or "planned".', 'wp-license' ),
			'entitlements_missing'      => __( 'The field "entitlements" must be a list (it may be empty).', 'wp-license' ),
			'too_many_entitlements'     => __( 'The file lists more than 500 entitlements.', 'wp-license' ),
			'entitlement_not_an_object' => __( 'An entitlement must be an object.', 'wp-license' ),
			'key_invalid'               => __( 'The entitlement key is missing or contains characters other than letters, digits, dots, hyphens and underscores.', 'wp-license' ),
			'key_without_prefix'        => __( 'The entitlement key does not start with the prefix of the product and a dot.', 'wp-license' ),
			'key_duplicate'             => __( 'The entitlement key is listed twice.', 'wp-license' ),
			'text_missing'              => __( 'A name or label needs at least the English text ("en").', 'wp-license' ),
			'text_invalid'              => __( 'A text is empty, not a string, or contains markup or control characters.', 'wp-license' ),
			'text_too_long'             => __( 'A text is too long (name and label: 190 characters, description: 1000).', 'wp-license' ),
			'locale_invalid'            => __( 'A locale must be "en" or a WordPress locale such as "de_DE" or "de_DE_formal".', 'wp-license' ),
			'not_in_catalog'            => __( 'This product is not in the catalog.', 'wp-license' ),
			'confirmation_missing'      => __( 'Nothing was removed: tick the box next to "Remove" to confirm.', 'wp-license' ),
		);

		return $messages[ $code ] ?? $code;
	}

	/**
	 * Handle the upload.
	 *
	 * @return void
	 */
	public static function import(): void {
		self::authorize();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- nonce verified in authorize(); only the temporary path is used, after is_uploaded_file().
		$file = isset( $_FILES['catalog_file'] ) && is_array( $_FILES['catalog_file'] ) ? $_FILES['catalog_file'] : null;
		if ( ! $file || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::finish( self::failure( 'upload_failed' ) );
		}

		self::finish( self::import_path( (string) $file['tmp_name'], (int) get_current_user_id() ) );
	}

	/**
	 * Import a catalog file from disk on behalf of an administrator.
	 *
	 * @param string $path          Readable file.
	 * @param int    $actor_user_id Acting user.
	 * @return array<string,mixed> Result of CatalogStore::import_json().
	 */
	public static function import_path( string $path, int $actor_user_id ): array {
		if ( ! is_readable( $path ) ) {
			return self::failure( 'upload_failed' );
		}
		if ( (int) filesize( $path ) > CatalogFile::MAX_BYTES ) {
			return self::failure( 'file_too_large' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temporary file of the upload.
		return CatalogStore::import_json( (string) file_get_contents( $path ), CatalogStore::SOURCE_ADMIN, $actor_user_id );
	}

	/**
	 * Download the catalog file of one product.
	 *
	 * @return void
	 */
	public static function export(): void {
		self::authorize();
		$product = CatalogStore::get( self::posted_product_key() );
		if ( ! $product ) {
			self::finish( self::failure( 'not_in_catalog' ) );
			return;
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . CatalogFile::FILE_NAME );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download, not HTML.
		echo CatalogFile::encode( $product );
		exit;
	}

	/**
	 * Remove one product from the catalog.
	 *
	 * @return void
	 */
	public static function remove(): void {
		self::authorize();
		$product_key = self::posted_product_key();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in authorize().
		if ( ! isset( $_POST['confirm_remove'] ) || '1' !== sanitize_text_field( wp_unslash( (string) $_POST['confirm_remove'] ) ) ) {
			self::finish( self::failure( 'confirmation_missing' ) );
		}
		if ( ! CatalogStore::remove( $product_key, (int) get_current_user_id(), CatalogStore::SOURCE_ADMIN ) ) {
			self::finish( self::failure( 'not_in_catalog' ) );
		}
		self::finish(
			array(
				'ok'          => true,
				'errors'      => array(),
				'result'      => 'removed',
				'product_key' => $product_key,
			)
		);
	}

	/**
	 * @return string Product key from the request, or an empty string.
	 */
	private static function posted_product_key(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in authorize().
		$value = isset( $_POST['product_key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['product_key'] ) ) : '';

		return 1 === preg_match( CatalogFile::PRODUCT_KEY_PATTERN, $value ) ? $value : '';
	}

	/**
	 * @param string $code Error code.
	 * @return array<string,mixed>
	 */
	private static function failure( string $code ): array {
		return array(
			'ok'          => false,
			'errors'      => array(
				array(
					'code' => $code,
					'path' => '',
				),
			),
			'result'      => '',
			'product_key' => '',
		);
	}

	/**
	 * Nonce field shared by the forms of this screen.
	 *
	 * @return void
	 */
	private static function nonce_field(): void {
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_ACTION ) ) . '">';
	}

	/**
	 * Check capability and nonce.
	 *
	 * @return void
	 */
	private static function authorize(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to manage license mappings.', 'wp-license' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION );
	}

	/**
	 * Transient that carries the result of the current user to the next page view.
	 *
	 * @return string
	 */
	private static function result_key(): string {
		return 'wplc_catalog_file_result_' . (int) get_current_user_id();
	}

	/**
	 * Store the result and return to the screen.
	 *
	 * @param array<string,mixed> $result Result.
	 * @return void
	 */
	private static function finish( array $result ): void {
		set_transient( self::result_key(), $result, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
