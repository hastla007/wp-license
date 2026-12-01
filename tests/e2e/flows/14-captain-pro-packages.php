<?php
/**
 * Flow 14: the real add-on packages of captain-pro (Form, Review and Workflow Captain Pro) against the real server.
 *
 * FR-LIC-05 and WFC-LIC-06. Needs the built ZIPs: set WPLC_E2E_CAPTAIN_PRO_DIST to the dist/ folder of a
 * captain-pro build (`php build/build.php`). Without it the flow is skipped, so CI of this repository does not
 * depend on another repository (like ReleaseCatalogIntegrationTest::test_the_real_captain_pro_packages_bring_their_catalog).
 *
 * Per add-on: the unchanged ZIP is installed with the WordPress installer and published as a release (its
 * wplc-catalog.json is imported), plans are bought (Form and Review: `single`; Workflow: `single`, `business`,
 * `agency` with 1/5/25 sites), the add-on's own LicenseManager activates the live site, further installations
 * (the add-on's own LicenseClient) fill the site limit, a staging site of the live site does not count, an
 * entitlement added to the plan reaches the site through the sync, the signed cache survives an outage and is
 * rejected after the offline window, an update package (the same ZIP with the next version) is offered and
 * installed by the WordPress upgrader, a refunded license loses its rights. For Workflow Captain Pro purchase,
 * refund, site limit, staging, entitlement change and expiry run for each of the three plans; offline cache, update,
 * key rotation and deactivation are behaviour of the add-on's client and run once per add-on.
 * Then the response signing key is rotated (the add-ons pin the current and the prepared key) and every add-on
 * deactivates its site and is deleted (its uninstall.php runs); at the end every Workflow license expires.
 *
 * Not covered here, because the free core plugins (Form Captain, Review Captain, Workflow Captain) are separate
 * repositories: the premium features themselves. Without its core an add-on keeps every feature off
 * (`addon()->is_entitled()` is false) while its license works; WordPress refuses to activate it (Requires Plugins).
 * The add-ons require PHP 8.5: on an older development PHP (test-only, said in the output) the installer sees the
 * running PHP in the "Requires PHP" header of the extracted copy (the ZIP stays unchanged), the flow loads Workflow
 * Captain Pro's kernel and licensing without its platform gate and publishes the releases with the running PHP as
 * minimum, so that the server offers the update to this PHP.
 *
 * @package WPLC
 */

require getenv( 'WPLC_E2E_DIR' ) . '/lib.php';

$dist = rtrim( (string) getenv( 'WPLC_E2E_CAPTAIN_PRO_DIST' ), '/' );
if ( '' === $dist || ! is_dir( $dist ) ) {
	e2e_note( 'SKIP: set WPLC_E2E_CAPTAIN_PRO_DIST to the dist/ folder of a captain-pro build to run the real add-on packages.' );
	return;
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

use WPLC\Catalog\Catalog;
use WPLC\Catalog\CatalogFile;
use WPLC\Catalog\CatalogStore;
use WPLC\Catalog\ReleaseCatalog;
use WPLC\License\EntitlementSync;
use WPLC\Security\ResponseSigner;
use WPLC\Update\ReleaseRegistry;

global $wpdb;
$t           = e2e_tables();
$server      = 'https://shop.test';
$admin_id    = (int) e2e_get( 'admin_id' );
$running_php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
$tmp_root    = get_temp_dir() . 'wplc-e2e-cp-' . getmypid();
wp_mkdir_p( $tmp_root );
$error_of = static function ( $result ) {
	return is_wp_error( $result ) ? $result->get_error_code() . ': ' . $result->get_error_message() : wp_json_encode( $result );
};
$rrmdir   = static function ( string $dir ) use ( &$rrmdir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( (array) scandir( $dir ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$path = $dir . '/' . $entry;
		is_dir( $path ) && ! is_link( $path ) ? $rrmdir( $path ) : unlink( $path );
	}
	rmdir( $dir );
};

/*
 * TEST-ONLY on a development PHP below the add-ons' minimum (8.5): the WordPress installer and upgrader refuse a
 * package whose "Requires PHP" is higher than the running PHP (Plugin_Upgrader::check_package, priority 10). Just
 * before that check the header of the extracted copy is lowered to the running PHP; the ZIP itself stays unchanged.
 */
$lowered_php = array();
add_filter(
	'upgrader_source_selection',
	static function ( $source ) use ( &$lowered_php, $running_php ) {
		if ( is_wp_error( $source ) || ! is_string( $source ) ) {
			return $source;
		}
		foreach ( (array) glob( trailingslashit( $source ) . '*.php' ) as $file ) {
			$original = (string) file_get_contents( $file );
			$code     = (string) preg_replace_callback(
				'/^( \* Requires PHP:[ \t]+)(\d+\.\d+)[ \t]*$/m',
				static function ( $m ) use ( $running_php ) {
					return version_compare( PHP_VERSION, $m[2], '<' ) ? $m[1] . $running_php : $m[0];
				},
				$original,
				1
			);
			if ( $code !== $original ) {
				file_put_contents( $file, $code );
				$lowered_php[] = basename( $file );
			}
		}
		return $source;
	},
	9
);
// After an upgrade WordPress pings WordPress.org, which the e2e site blocks; those warnings are not ours.
remove_action( 'upgrader_process_complete', 'wp_version_check' );
remove_action( 'upgrader_process_complete', 'wp_update_plugins' );
remove_action( 'upgrader_process_complete', 'wp_update_themes' );
wp_set_current_user( $admin_id );

/*
 * Plans. Prices: Form Captain Pro 59 EUR (single, confirmed 16 Nov 2026), Workflow Captain Pro 129/229/399 EUR
 * (confirmed 23 Nov 2026), net. Review Captain Pro has no confirmed price: 49.00 is a test value.
 * `hold_back` is the entitlement that the plan lacks at first and gains later (entitlement change).
 */
$addons = array(
	'form-captain-pro'     => array(
		'ns' => 'FormCaptainPro',
		'const' => 'FORM_CAPTAIN_PRO',
		'prefix' => 'form.',
		'status' => 'available',
		'plans' => array( 'single' => array( 1, '59.00' ) ),
		'hold_back' => 'form.woocommerce_questionnaires',
	),
	'review-captain-pro'   => array(
		'ns' => 'ReviewCaptainPro',
		'const' => 'REVIEW_CAPTAIN_PRO',
		'prefix' => 'review.',
		'status' => 'available',
		'plans' => array( 'single' => array( 1, '49.00' ) ),
		'hold_back' => 'review.custom_connectors',
	),
	'workflow-captain-pro' => array(
		'ns' => 'WorkflowCaptainPro',
		'const' => 'WORKFLOW_CAPTAIN_PRO',
		'prefix' => 'workflow.',
		'status' => 'planned',
		'plans' => array(
			'single' => array( 1, '129.00' ),
			'business' => array( 5, '229.00' ),
			'agency' => array( 25, '399.00' ),
		),
		'hold_back' => 'workflow.branding',
	),
);

// --- Key rotation, part 1: prepare the next response signing key; the add-ons pin both (docs/SECURITY-OPERATIONS.md). ---
$old_public  = ResponseSigner::public_key();
$next_secret = ResponseSigner::prepare_next();
$next_public = null === $next_secret ? '' : ResponseSigner::public_key_of( $next_secret );
e2e_ok( '' !== $old_public && '' !== $next_public && $old_public !== $next_public, 'the server has a current and a prepared next Ed25519 key for the add-ons to pin' );

$customer_id = e2e_customer( 'cpro' );
$repack      = static function ( string $source, string $target, string $slug, string $const, string $from, string $to ): bool {
	$in  = new ZipArchive();
	$out = new ZipArchive();
	if ( true !== $in->open( $source ) || true !== $out->open( $target, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		return false;
	}
	for ( $i = 0; $i < $in->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$name    = (string) $in->getNameIndex( $i );
		$content = (string) $in->getFromIndex( $i );
		if ( $slug . '/' . $slug . '.php' === $name ) {
			$content = (string) preg_replace( '/^( \* Version:\s+)' . preg_quote( $from, '/' ) . '$/m', '${1}' . $to, $content );
		} elseif ( $slug . '/config.php' === $name ) {
			$content = str_replace( "'" . $const . "_VERSION', '" . $from . "'", "'" . $const . "_VERSION', '" . $to . "'", $content );
		} elseif ( $slug . '/readme.txt' === $name ) {
			$content = str_replace( 'Stable tag: ' . $from, 'Stable tag: ' . $to, $content );
		}
		'/' === substr( $name, -1 ) ? $out->addEmptyDir( rtrim( $name, '/' ) ) : $out->addFromString( $name, $content );
	}
	$in->close();
	return $out->close();
};
$release_of = static function ( string $slug, string $version, string $zip, string $notes ) use ( $wpdb, $t, $admin_id, $running_php, $tmp_root ) {
	$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['releases']} WHERE product_key = %s AND version = %s", $slug, $version ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( is_array( $existing ) ) {
		return (int) $existing['id']; // Re-run with WPLC_E2E_KEEP_DB=1: releases are immutable.
	}
	// The storage takes the file over: give it a copy, the build folder stays untouched.
	$copy = $tmp_root . '/release-' . $slug . '-' . $version . '.zip';
	copy( $zip, $copy );
	$input = array(
		'product_key' => $slug,
		'version' => $version,
		'release_notes' => $notes,
	);
	if ( version_compare( PHP_VERSION, '8.5', '<' ) ) {
		$input['requires_php'] = $running_php; // TEST-ONLY on a development PHP (the header says 8.5).
	}
	$id = ReleaseRegistry::create_with_package( $input, $copy, $admin_id );
	if ( is_int( $id ) ) {
		$published = ReleaseRegistry::publish( $id, $admin_id, 'e2e: real captain-pro package' );
		if ( is_wp_error( $published ) ) {
			return $published;
		}
	}
	return $id;
};

$state = array();
foreach ( $addons as $slug => $addon_spec ) {
	$ns       = $addon_spec['ns'];
	$const    = $addon_spec['const'];
	$basename = $slug . '/' . $slug . '.php';
	$dir      = WP_PLUGIN_DIR . '/' . $slug;
	$option   = str_replace( '-', '_', $slug );

	$zips = (array) glob( $dist . '/' . $slug . '-*.zip' );
	if ( ! e2e_ok( 1 === count( $zips ) && 1 === preg_match( '/-(\d+\.\d+\.\d+)\.zip$/', (string) $zips[0], $match ), $slug . ': exactly one built package in the dist folder', $zips ) ) {
		continue;
	}
	$zip     = (string) $zips[0];
	$version = $match[1];
	$sha_file = $zip . '.sha256';
	e2e_ok( is_file( $sha_file ) && hash_file( 'sha256', $zip ) === strtok( (string) file_get_contents( $sha_file ), ' ' ), $slug . ' ' . $version . ': the ZIP matches the SHA-256 the build printed' );

	$zip_reader = new ZipArchive();
	$zip_header = true === $zip_reader->open( $zip ) ? (string) $zip_reader->getFromName( $slug . '/' . $slug . '.php' ) : '';
	$zip_reader->close();
	$requires_php = 1 === preg_match( '/^ \* Requires PHP:\s+(\S+)/m', $zip_header, $php_match ) ? $php_match[1] : '0';

	// --- Clean state, then install the unchanged ZIP with the WordPress installer. ---
	$rrmdir( $dir );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $option . '_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	wp_cache_flush();
	$skin      = new Automatic_Upgrader_Skin();
	$installed = ( new Plugin_Upgrader( $skin ) )->install( $zip );
	wp_clean_plugins_cache();
	$header = is_file( $dir . '/' . $slug . '.php' ) ? get_plugin_data( $dir . '/' . $slug . '.php', false, false ) : array();
	e2e_ok( true === $installed && $version === ( $header['Version'] ?? '' ) && $slug === ( $header['TextDomain'] ?? '' ) && is_file( $dir . '/' . CatalogFile::FILE_NAME ) && is_file( $dir . '/lib/licensing/LicenseManager.php' ), $slug . ': the WordPress installer installs the ZIP (folder = text domain = product key, catalog file and license library inside)', array( $error_of( $installed ), $skin->get_upgrade_messages() ) );
	// WordPress reads the "Requires Plugins" headers once per request; let it read them again for this new plugin.
	foreach ( array(
		'initialized' => false,
		'plugins' => null,
	) as $property => $fresh ) {
		$dependencies_read = new ReflectionProperty( 'WP_Plugin_Dependencies', $property );
		$dependencies_read->setAccessible( true );
		$dependencies_read->setValue( null, $fresh );
	}
	// Server address and pinned keys as wp-config constants, before any file of the add-on is loaded.
	defined( $const . '_LICENSE_SERVER' ) || define( $const . '_LICENSE_SERVER', $server );
	defined( $const . '_LICENSE_PUBLIC_KEYS' ) || define( $const . '_LICENSE_PUBLIC_KEYS', $old_public . ',' . $next_public );
	$activation_try = activate_plugin( $basename );
	e2e_ok( is_wp_error( $activation_try ), $slug . ': WordPress refuses to activate it here (needs its free core plugin, Requires Plugins)', $error_of( $activation_try ) );
	e2e_note( $slug . ' activation refused with: ' . $error_of( $activation_try ) );

	// --- Load the add-on as WordPress would. ---
	$main  = (string) file_get_contents( $dir . '/' . $slug . '.php' );
	if ( version_compare( PHP_VERSION, $requires_php, '<' ) ) {
		e2e_note( $slug . ': PHP ' . PHP_VERSION . ' is below its minimum ' . $requires_php . '; the installer saw "Requires PHP: ' . $running_php . '" in the extracted copy (test-only)' );
	}
	$gated = false !== strpos( $main, 'Requirements::unmet' ) && version_compare( PHP_VERSION, $requires_php, '<' );
	if ( $gated ) {
		// TEST-ONLY: the main file refuses PHP below 8.5; load kernel and licensing as the main file does after its gate.
		e2e_note( $slug . ': kernel and licensing are loaded without the platform gate of its main file (test-only)' );
		require_once $dir . '/lib/licensing/load.php';
		require_once $dir . '/lib/kernel/load.php';
		$addon_class = $ns . '\\Kernel\\Addon';
		$addon_class::autoload( $ns, $dir . '/src' );
		$addon = new $addon_class( require $dir . '/config.php' );
		$addon->register();
	} else {
		require_once $dir . '/' . $slug . '.php';
		$addon = call_user_func( $ns . '\\addon' );
	}
	$addon->boot(); // plugins_loaded has already run in this process.
	$manager = $addon->license();
	$config  = require $dir . '/config.php';
	e2e_eq( array( 'unlicensed', false, false ), array( $manager->status()->state, $addon->requirement()->is_met(), $manager->is_entitled( $addon_spec['prefix'] . 'anything' ) ), $slug . ': configured, not licensed, its core plugin missing, nothing granted' );

	// --- Release of the package: its catalog file is imported. ---
	$catalog = CatalogFile::parse( (string) file_get_contents( $dir . '/' . CatalogFile::FILE_NAME ) );
	$keys    = $catalog['ok'] ? array_column( $catalog['catalog']['entitlements'], 'key' ) : array();
	$full    = array_fill_keys( $keys, true );
	$reduced = $full;
	unset( $reduced[ $addon_spec['hold_back'] ] );
	$plan_ids = array();
	foreach ( $addon_spec['plans'] as $plan_key => $plan ) {
		$product = new WC_Product_Simple();
		$product->set_name( $header['Name'] . ' ' . ucfirst( $plan_key ) );
		$product->set_status( 'publish' );
		$product->set_regular_price( $plan[1] );
		$product->set_virtual( true );
		$product->update_meta_data( '_wplc_is_license_product', 'yes' );
		$product->save();
		$saved = Catalog::save_mapping(
			$product->get_id(),
			0,
			array(
				'product_key' => $slug,
				'plan_key' => $plan_key,
				'billing_interval' => 'year',
				'live_site_limit' => $plan[0],
				'support_level' => 'agency' === $plan_key ? 'priority' : 'standard',
				'entitlements' => $reduced,
			)
		);
		e2e_ok( $saved, $slug . ': plan ' . $plan_key . ' (' . $plan[0] . ' live site' . ( 1 === $plan[0] ? '' : 's' ) . ', ' . $plan[1] . ' EUR net) saved', Catalog::last_error() );
		$plan_ids[ $plan_key ] = (int) $product->get_id();
	}
	$release_id = $release_of( $slug, $version, $zip, 'First release of the real package' );
	$imported   = CatalogStore::get( $slug );
	e2e_ok( is_int( $release_id ) && is_array( $imported ) && CatalogStore::SOURCE_RELEASE === $imported['source'] && $addon_spec['status'] === $imported['status'] && count( $keys ) === count( (array) $imported['entitlements'] ), $slug . ' ' . $version . ': published; the catalog of the package is in use (source release, product ' . $addon_spec['status'] . ', ' . count( $keys ) . ' keys)', array( $error_of( $release_id ), ReleaseCatalog::last_result(), $imported['source'] ?? null ) );

	// --- Purchase: one license per plan. ---
	$licenses = array();
	foreach ( $plan_ids as $plan_key => $product_id ) {
		$cp_order  = e2e_create_order( $customer_id, array( $product_id => 1 ) );
		$issued = e2e_order_licenses( (int) $cp_order->get_id() );
		e2e_ok( 1 === count( $issued ) && $slug === $issued[0]['product_key'] && $plan_key === $issued[0]['plan_key'], $slug . ': the paid order for plan ' . $plan_key . ' issues one license', $issued );
		$licenses[ $plan_key ] = $issued[0] ?? null;
	}
	if ( in_array( null, $licenses, true ) ) {
		continue;
	}

	// --- Activation of the live site through the add-on's own LicenseManager. ---
	$first_plan = (string) array_key_first( $licenses );
	$license    = $licenses[ $first_plan ];
	$live       = 'https://' . $slug . '-live.example';
	e2e_as_site( $live );
	$activated_live = $manager->activate( e2e_key( $license ), 'production' );
	e2e_ok( ! is_wp_error( $activated_live ) && 'active' === $activated_live->state && 1 === $activated_live->site_limit, $slug . ': the add-on activates the live site (state active, site limit 1)', is_wp_error( $activated_live ) ? $error_of( $activated_live ) : $activated_live );
	$granted = true;
	foreach ( array_keys( $reduced ) as $key ) {
		$granted = $granted && $manager->is_entitled( $key );
	}
	e2e_ok( $granted && ! $manager->is_entitled( $addon_spec['hold_back'] ) && ! $manager->is_entitled( 'pass.white_label' ), $slug . ': the signed rights are the plan\'s ' . count( $reduced ) . ' keys; the held-back key and a key of another product are off' );
	e2e_eq( false, $addon->is_entitled( (string) array_key_first( $reduced ) ), $slug . ': the features stay off without the core plugin, although the license grants them' );
	$installation = $manager->status()->installation_id;
	$row          = e2e_rows( 'activations', "installation_uuid = '" . esc_sql( $installation ) . "'" );
	e2e_ok( 1 === count( $row ) && 'active' === $row[0]['status'] && 'production' === $row[0]['environment'] && (int) $license['id'] === (int) $row[0]['license_id'], $slug . ': the server has one active production activation of this installation', $row );

	// --- Site limit per plan, with installations of the add-on's own client. ---
	$client_class = $ns . '\\Licensing\\LicenseClient';
	$new_client   = static function ( string $name, array $keys_pinned = array() ) use ( $client_class, $server, $slug, $version, $old_public, $next_public ) {
		delete_option( $name );
		return new $client_class(
			$server,
			$slug,
			$version,
			$name,
			array(
				'public_keys' => $keys_pinned ? $keys_pinned : array( $old_public, $next_public ),
				'allow_local_server' => true,
			)
		);
	};
	$others = array();
	foreach ( $licenses as $plan_key => $plan_license ) {
		$limit = (int) $addon_spec['plans'][ $plan_key ][0];
		$start = $plan_key === $first_plan ? 2 : 1;
		$ok    = true;
		for ( $n = $start; $n <= $limit; $n++ ) {
			e2e_as_site( 'https://' . $slug . '-' . $plan_key . '-' . $n . '.example' );
			$client = $new_client( 'wplc_e2e_cp_' . $option . '_' . $plan_key . '_' . $n );
			$result = $client->activate( e2e_key( $plan_license ), 'production' );
			$ok     = $ok && is_array( $result );
			if ( 1 === $n ) {
				$others[ $plan_key ] = $client;
			}
		}
		e2e_as_site( 'https://' . $slug . '-' . $plan_key . '-over.example' );
		$over   = $new_client( 'wplc_e2e_cp_' . $option . '_' . $plan_key . '_over' )->activate( e2e_key( $plan_license ), 'production' );
		$active = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['activations']} WHERE license_id = %d AND status = 'active' AND environment = 'production'", (int) $plan_license['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		e2e_ok( $ok && $limit === $active && is_wp_error( $over ) && 'site_limit' === $over->get_error_code(), $slug . ' ' . $plan_key . ': ' . $limit . ' live site' . ( 1 === $limit ? '' : 's' ) . ' activate, the next one is refused (site_limit)', array( $ok, $active, $error_of( $over ) ) );
	}

	// --- Staging copy of the live site: allowed next to the full plan, does not use a live slot. ---
	e2e_as_site( 'https://staging.' . $slug . '-live.example' );
	$staging = $new_client( 'wplc_e2e_cp_' . $option . '_staging' );
	$result  = $staging->activate( e2e_key( $license ), 'staging', $installation );
	e2e_ok( is_array( $result ) && 'staging' === ( $result['environment'] ?? '' ) && true === ( $result['access'] ?? null ), $slug . ': a staging site of the live site activates although the live sites are used up', $error_of( $result ) );
	$second = $new_client( 'wplc_e2e_cp_' . $option . '_staging2' );
	e2e_as_site( 'https://staging2.' . $slug . '-live.example' );
	$refused = $second->activate( e2e_key( $license ), 'staging', $installation );
	e2e_ok( is_wp_error( $refused ) && 'staging_limit' === $refused->get_error_code(), $slug . ': a second staging site of the same live site is refused (one per live site)', $error_of( $refused ) );
	foreach ( $others as $plan_key => $plan_client ) {
		e2e_as_site( 'https://staging.' . $slug . '-' . $plan_key . '-1.example' );
		$plan_staging = $new_client( 'wplc_e2e_cp_' . $option . '_' . $plan_key . '_staging' )->activate( e2e_key( $licenses[ $plan_key ] ), 'staging', $plan_client->installation_id() );
		e2e_ok( is_array( $plan_staging ) && 'staging' === ( $plan_staging['environment'] ?? '' ) && true === ( $plan_staging['access'] ?? null ), $slug . ' ' . $plan_key . ': a staging site of a live site activates although all ' . $addon_spec['plans'][ $plan_key ][0] . ' live sites are used', $error_of( $plan_staging ) );
	}
	e2e_as_site( $live );
	$refreshed = $manager->refresh();
	e2e_ok( ! is_wp_error( $refreshed ) && 1 === $refreshed->site_count && 1 === $refreshed->site_limit, $slug . ': the live site still counts 1 of 1 live sites', is_wp_error( $refreshed ) ? $error_of( $refreshed ) : array( $refreshed->site_count, $refreshed->site_limit ) );

	// --- Entitlement change: the plan gains the held-back key; the sync gives it to the license. ---
	foreach ( $plan_ids as $plan_key => $product_id ) {
		Catalog::save_mapping(
			$product_id,
			0,
			array(
				'product_key' => $slug,
				'plan_key' => $plan_key,
				'billing_interval' => 'year',
				'live_site_limit' => $addon_spec['plans'][ $plan_key ][0],
				'support_level' => 'agency' === $plan_key ? 'priority' : 'standard',
				'entitlements' => $full,
			)
		);
	}
	$synced = EntitlementSync::sync( (int) $license['id'], true, false, $admin_id );
	$after  = $manager->refresh();
	e2e_ok( EntitlementSync::RESULT_SYNCED === ( $synced['result'] ?? '' ) && ! is_wp_error( $after ) && $manager->is_entitled( $addon_spec['hold_back'] ), $slug . ': after the plan gained ' . $addon_spec['hold_back'] . ' and the sync, the next check of the add-on grants it', array( $synced['result'] ?? null, is_wp_error( $after ) ? $error_of( $after ) : $after->entitlements ) );
	foreach ( $others as $plan_key => $plan_client ) {
		$plan_synced = EntitlementSync::sync( (int) $licenses[ $plan_key ]['id'], true, false, $admin_id );
		e2e_as_site( 'https://' . $slug . '-' . $plan_key . '-1.example' );
		$plan_check = $plan_client->check_entitlements();
		e2e_ok( EntitlementSync::RESULT_SYNCED === ( $plan_synced['result'] ?? '' ) && is_array( $plan_check ) && true === ( $plan_check['entitlements'][ $addon_spec['hold_back'] ] ?? null ), $slug . ' ' . $plan_key . ': the ' . $plan_key . ' license gets ' . $addon_spec['hold_back'] . ' too; its site sees it on the next check', array( $plan_synced['result'] ?? null, is_array( $plan_check ) ? $plan_check['entitlements'] ?? null : $error_of( $plan_check ) ) );
	}
	e2e_as_site( $live );

	// --- Offline cache: an outage keeps the signed rights, the end of the offline window drops them. ---
	$license_config = $addon::license_config( $config, $addon->requirement() );
	$manager_class  = get_class( $manager );
	$outage         = new $manager_class( array_merge( $license_config, array( 'server_url' => 'https://outage.invalid' ) ) );
	$failed         = $outage->refresh();
	e2e_ok( is_wp_error( $failed ) && 'active' === $outage->status()->state && $outage->is_entitled( $addon_spec['hold_back'] ), $slug . ': server unreachable: the check fails, the cached signed rights stay', $error_of( $failed ) );
	$later = new $manager_class(
		array_merge(
			$license_config,
			array(
				'clock' => static function () {
					return time() + 16 * DAY_IN_SECONDS;
				},
			)
		)
	);
	e2e_eq( array( 'stale', false ), array( $later->status()->state, $later->is_entitled( $addon_spec['hold_back'] ) ), $slug . ': the same cache 16 days later is stale and grants nothing [time simulated]' );

	// --- Update: the same package with the next version, offered and installed by the WordPress upgrader. ---
	$next_version = preg_replace_callback(
		'/(\d+)$/',
		static function ( $m ) {
			return (string) ( (int) $m[1] + 1 );
		},
		$version
	);
	$next_zip     = $tmp_root . '/' . $slug . '-' . $next_version . '.zip';
	e2e_ok( $repack( $zip, $next_zip, $slug, $const, $version, $next_version ), $slug . ': update package ' . $next_version . ' made from the built ZIP (version header, version constant, stable tag)' );
	$update_id = $release_of( $slug, $next_version, $next_zip, 'Update of the real package' );
	e2e_ok( is_int( $update_id ) && 'published' === ( ReleaseRegistry::get( (int) $update_id )['status'] ?? '' ), $slug . ' ' . $next_version . ': published', $error_of( $update_id ) );
	$updater = $manager->updater();
	$updater->flush();
	$offer = $updater->filter_update( false, get_plugin_data( $dir . '/' . $slug . '.php', false, false ), $basename );
	e2e_ok( is_array( $offer ) && $next_version === $offer['version'] && $updater->placeholder() === $offer['package'], $slug . ': the add-on\'s updater offers ' . $next_version . ' with its placeholder package (update_plugins_{host})', $offer );
	set_site_transient(
		'update_plugins',
		(object) array(
			'last_checked' => time(),
			'checked' => array( $basename => $version ),
			'response' => is_array( $offer ) ? array( $basename => (object) $offer ) : array(),
			'translations' => array(),
		)
	);
	$skin     = new Automatic_Upgrader_Skin();
	$upgraded = ( new Plugin_Upgrader( $skin ) )->upgrade( $basename );
	wp_clean_plugins_cache();
	$header = get_plugin_data( $dir . '/' . $slug . '.php', false, false );
	e2e_ok( true === $upgraded && $next_version === $header['Version'] && false !== strpos( (string) file_get_contents( $dir . '/config.php' ), "'" . $const . "_VERSION', '" . $next_version . "'" ), $slug . ': the upgrader downloads the package through the add-on (signed SHA-256 checked) and installs ' . $next_version, array( $error_of( $upgraded ), $skin->get_upgrade_messages() ) );

	// --- Refund: per plan a second license, activated, then refunded in full. ---
	foreach ( $plan_ids as $plan_key => $product_id ) {
		$cp_order    = e2e_create_order( $customer_id, array( $product_id => 1 ) );
		$refunded = e2e_order_licenses( (int) $cp_order->get_id() )[0] ?? array();
		e2e_as_site( 'https://' . $slug . '-' . $plan_key . '-refund.example' );
		$refund_client = $new_client( 'wplc_e2e_cp_' . $option . '_' . $plan_key . '_refund' );
		$activated     = $refund_client->activate( e2e_key( $refunded ), 'production' );
		$refund        = wc_create_refund(
			array(
				'order_id' => $cp_order->get_id(),
				'amount' => $cp_order->get_total(),
				'reason' => 'e2e refund',
				'line_items' => array(
					(int) current( $cp_order->get_items() )->get_id() => array(
						'qty' => 1,
						'refund_total' => $cp_order->get_total(),
					),
				),
			)
		);
		$check         = $refund_client->check_entitlements();
		e2e_ok( is_array( $activated ) && ! is_wp_error( $refund ) && 'revoked' === e2e_license( (int) $refunded['id'] )['status'] && ( is_wp_error( $check ) || ( false === ( $check['access'] ?? null ) && empty( $check['entitlements'] ) ) ), $slug . ' ' . $plan_key . ': a refunded license is revoked and its site gets no rights any more', array( $error_of( $activated ), is_wp_error( $refund ) ? $refund->get_error_message() : 'refund ok', is_array( $check ) ? array( $check['license_status'] ?? null, $check['access'] ?? null ) : $error_of( $check ) ) );
	}

	$state[ $slug ] = array(
		'new_client' => $new_client,
		'manager' => $manager,
		'live' => $live,
		'installation' => $installation,
		'licenses' => $licenses,
		'others' => $others,
		'client_class' => $client_class,
		'version' => $version,
		'basename' => $basename,
		'dir' => $dir,
		'hold_back' => $addon_spec['hold_back'],
	);
}
e2e_as_site( '' );

// --- Key rotation, part 2: switch to the prepared key; add-ons pinning both keep working. ---
$before_id = ResponseSigner::status()['key_id'] ?? '';
$rotated   = ResponseSigner::rotate();
ResponseSigner::reset();
e2e_ok( null !== $rotated && ResponseSigner::public_key() === $next_public, 'the response signing key is rotated to the prepared key', array( $before_id, ResponseSigner::status() ) );
foreach ( $state as $slug => $info ) {
	e2e_as_site( $info['live'] );
	$checked = $info['manager']->refresh();
	e2e_ok( ! is_wp_error( $checked ) && 'active' === $checked->state && $info['manager']->is_entitled( $info['hold_back'] ), $slug . ': after the rotation the add-on (pinning both keys) verifies the new signature', is_wp_error( $checked ) ? $error_of( $checked ) : $checked->state );
	// The same installation (its stored credentials), read by a build that pins only the old key.
	$old_only = new $info['client_class'](
		$server,
		$slug,
		$info['version'],
		str_replace( '-', '_', $slug ) . '_license',
		array(
			'public_keys' => array( $old_public ),
			'allow_local_server' => true,
		)
	);
	$e_old    = $old_only->check_entitlements();
	e2e_ok( is_wp_error( $e_old ) && false !== strpos( $e_old->get_error_code(), 'signature' ), $slug . ': a build pinning only the old key rejects the server', $error_of( $e_old ) );
}

// --- Deactivation and deletion: the site slot is freed, the add-on's data is gone. ---
// WordPress defines WP_UNINSTALL_PLUGIN once per request; the second and third deletion in this one process print a
// warning about the constant (WordPress core, not ours), and the add-ons' uninstall.php still runs.
foreach ( $state as $slug => $info ) {
	e2e_as_site( $info['live'] );
	$result = $info['manager']->deactivate();
	$row    = e2e_rows( 'activations', "installation_uuid = '" . esc_sql( $info['installation'] ) . "'" );
	e2e_ok( ! is_wp_error( $result ) && 1 === count( $row ) && 'active' !== $row[0]['status'] && in_array( $info['manager']->status()->state, array( 'unlicensed', 'deactivated' ), true ), $slug . ': the add-on deactivates its site; the server frees the slot', array( $error_of( $result ), $row[0]['status'] ?? null ) );
	e2e_as_site( '' );
	$deleted = delete_plugins( array( $info['basename'] ) );
	wp_cache_flush();
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( str_replace( '-', '_', $slug ) . '_license' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	e2e_ok( true === $deleted && ! is_dir( $info['dir'] ) && 0 === $left, $slug . ': deleting the add-on runs its uninstall.php; no license option is left', array( $error_of( $deleted ), $left ) );
	e2e_eq( 'active', (string) e2e_license( (int) array_values( $info['licenses'] )[0]['id'] )['status'], $slug . ': the license itself stays active' );
}
// --- Expiry (WFC-LIC-06): every Workflow Captain Pro plan ends; its sites lose the rights and the updates. ---
if ( isset( $state['workflow-captain-pro'] ) ) {
	$wf = $state['workflow-captain-pro'];
	foreach ( $wf['licenses'] as $plan_key => $plan_license ) {
		$site = 'https://workflow-captain-pro-' . $plan_key . '-1.example';
		e2e_as_site( $site );
		$client = $wf['others'][ $plan_key ] ?? null;
		if ( null === $client ) {
			// The single plan's only live site was deactivated above: a new site takes the freed slot.
			$site = 'https://workflow-captain-pro-' . $plan_key . '-expiry.example';
			e2e_as_site( $site );
			$client = ( $wf['new_client'] )( 'wplc_e2e_cp_workflow_captain_pro_' . $plan_key . '_expiry' );
			$client->activate( e2e_key( $plan_license ), 'production' );
		}
		$before = $client->check_entitlements();
		e2e_move_paid_until( (int) $plan_license['id'], gmdate( 'Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS ) );
		do_action( 'wplc_daily_lifecycle' );
		$check  = $client->check_entitlements();
		$update = $client->check_update();
		e2e_ok( is_array( $before ) && true === ( $before['access'] ?? null ) && 'expired' === e2e_license( (int) $plan_license['id'] )['status'] && is_array( $check ) && 'expired' === ( $check['license_status'] ?? '' ) && empty( $check['entitlements'] ), 'workflow-captain-pro ' . $plan_key . ': [time simulated: ended 5 days ago] the daily job expires the license; its site gets no rights', is_array( $check ) ? $check : $error_of( $check ) );
		e2e_ok( is_array( $update ) && false === ( $update['license_active'] ?? null ) && '' === (string) ( $update['package_url'] ?? '' ), 'workflow-captain-pro ' . $plan_key . ': the expired license gets no update package', is_array( $update ) ? $update : $error_of( $update ) );
	}
	e2e_as_site( '' );
}
$rrmdir( $tmp_root );
