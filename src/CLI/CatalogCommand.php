<?php
/**
 * Catalog files from the command line.
 *
 * @package WPLC
 */

namespace WPLC\CLI;

use WPLC\Admin\CatalogFileAdmin;
use WPLC\Catalog\BundledCatalogs;
use WPLC\Catalog\CatalogFile;
use WPLC\Catalog\CatalogStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `wp wplc catalog`: import, check, list, export and remove the catalog files (`wplc-catalog.json`)
 * of the license products, and read the files shipped with the plugin again (docs/manual/03-catalog-files.md).
 */
final class CatalogCommand {

	/**
	 * Import one or more catalog files.
	 *
	 * Each file describes one license product. The import replaces the whole definition of that
	 * product; importing an unchanged file changes nothing. Plans and licenses are not touched.
	 *
	 * ## OPTIONS
	 *
	 * <file>...
	 * : Path of a catalog file (wplc-catalog.json).
	 *
	 * [--dry-run]
	 * : Validate the files and show what would change, without writing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wplc catalog import my-plugin-pro/wplc-catalog.json
	 *     wp wplc catalog import build/*.json --dry-run
	 *
	 * @param array<int,string>   $args       File paths.
	 * @param array<string,mixed> $assoc_args Options.
	 * @return void
	 */
	public function import( array $args, array $assoc_args ): void {
		$dry_run = ! empty( $assoc_args['dry-run'] );
		$failed  = 0;
		foreach ( $args as $path ) {
			$result = self::run_import( (string) $path, $dry_run );
			if ( ! $result['ok'] ) {
				++$failed;
				foreach ( $result['errors'] as $error ) {
					\WP_CLI::warning( $path . ': ' . ( '' !== $error['path'] ? $error['path'] . ': ' : '' ) . CatalogFileAdmin::error_message( $error['code'] ) );
				}
				continue;
			}
			\WP_CLI::log( $path . ': ' . ( $dry_run ? self::dry_run_message( $result ) : CatalogFileAdmin::result_message( $result ) ) );
			// PROD-14: plans that still grant removed or held-back keys are named, also in a dry run.
			$warning = CatalogFileAdmin::in_use_message( $result );
			if ( '' !== $warning ) {
				\WP_CLI::warning( $path . ': ' . $warning );
			}
		}
		if ( $failed ) {
			\WP_CLI::error( __( 'At least one catalog file was not imported.', 'wp-license' ) );
		}
		\WP_CLI::success( $dry_run ? __( 'Every file is valid. Nothing was written.', 'wp-license' ) : __( 'Catalog files imported.', 'wp-license' ) );
	}

	/**
	 * Read the catalog files shipped with the plugin again (folder catalogs/).
	 *
	 * An update of the plugin does this by itself. A shipped file replaces a product only when the
	 * catalog of that product came from a shipped file; products from a release package, an upload
	 * or the command line are not touched, and a removed product stays removed. Plans and licenses
	 * are not touched.
	 *
	 * ## OPTIONS
	 *
	 * [--adopt=<product-keys>]
	 * : Comma-separated product keys to hand back to the shipped files, whatever their source is and also when they were removed.
	 *
	 * [--dry-run]
	 * : Show per product what would happen (import, unchanged, skipped because of its origin, held-back keys that plans grant) and change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wplc catalog sync
	 *     wp wplc catalog sync --dry-run
	 *     wp wplc catalog sync --adopt=my-plugin-pro
	 *     wp wplc catalog sync --adopt=my-plugin-pro --dry-run
	 *
	 * @param array<int,string>   $args       Unused.
	 * @param array<string,mixed> $assoc_args Options.
	 * @return void
	 */
	public function sync( array $args, array $assoc_args ): void {
		$adopt  = array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['adopt'] ?? '' ) ) ) ) );
		$report = self::sync_report( $adopt, ! empty( $assoc_args['dry-run'] ), (int) get_current_user_id() );
		foreach ( $report['lines'] as $line ) {
			\WP_CLI::log( $line );
		}
		if ( 'error' === $report['ending'] ) {
			\WP_CLI::error( $report['message'] );
		}
		if ( 'warning' === $report['ending'] ) {
			// Nothing was read or imported: not a success message. The exit code stays 0, nothing went wrong.
			\WP_CLI::warning( $report['message'] );
			return;
		}
		\WP_CLI::success( $report['message'] );
	}

	/**
	 * What `wp wplc catalog sync` prints and how it ends (also used by tests).
	 *
	 * @param string[] $adopt   Product keys of `--adopt`.
	 * @param bool     $dry_run `--dry-run`: compare only, nothing is written.
	 * @param int      $actor   Acting user.
	 * @return array{lines:string[],ending:string,message:string} `ending`: `success`, `warning` (exit code 0) or `error` (exit code 1).
	 */
	public static function sync_report( array $adopt, bool $dry_run, int $actor = 0 ): array {
		// A key that no shipped file defines would be ignored without a word: stop before anything is read.
		$unknown = BundledCatalogs::NO_FILES === BundledCatalogs::hash() ? array() : BundledCatalogs::without_shipped_file( $adopt );
		if ( $unknown ) {
			return array(
				'lines'   => array(),
				'ending'  => 'error',
				/* translators: %s: comma-separated product keys. */
				'message' => sprintf( __( 'No shipped catalog file defines: %s. Nothing was changed.', 'wp-license' ), implode( ', ', $unknown ) ),
			);
		}
		$sync  = $dry_run ? BundledCatalogs::preview( null, $adopt ) : BundledCatalogs::sync( null, $adopt, $actor, true );
		$lines = $dry_run ? CatalogFileAdmin::preview_lines( $sync ) : CatalogFileAdmin::bundled_lines( $sync );
		if ( in_array( $sync['status'], array( BundledCatalogs::STATUS_BUSY, BundledCatalogs::STATUS_DOWNGRADED, BundledCatalogs::STATUS_NO_FILES ), true ) ) {
			// Nothing was read: another request imports right now, the folder was last read by a newer
			// version of the plugin (a rollback), or this package ships no files. The reason is the message.
			return array(
				'lines'   => array(),
				'ending'  => 'warning',
				'message' => implode( ' ', $lines ),
			);
		}
		if ( $dry_run ) {
			return array(
				'lines'   => $lines,
				'ending'  => 'success',
				'message' => __( 'Dry run: nothing was changed.', 'wp-license' ),
			);
		}
		if ( $sync['failed'] ) {
			return array(
				'lines'   => $lines,
				'ending'  => 'error',
				'message' => __( 'At least one catalog file was not imported.', 'wp-license' ),
			);
		}

		return array(
			'lines'   => $lines,
			'ending'  => 'success',
			'message' => CatalogFileAdmin::result_message( array( 'result' => 'bundled_synced' ) ),
		);
	}

	/**
	 * Check catalog files without importing them.
	 *
	 * ## OPTIONS
	 *
	 * <file>...
	 * : Path of a catalog file.
	 *
	 * @param array<int,string> $args File paths.
	 * @return void
	 */
	public function validate( array $args ): void {
		$this->import( $args, array( 'dry-run' => true ) );
	}

	/**
	 * List the products of the catalog.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json or csv. Default: table.
	 *
	 * @subcommand list
	 * @param array<int,string>   $args       Unused.
	 * @param array<string,mixed> $assoc_args Options.
	 * @return void
	 */
	public function list_( array $args, array $assoc_args ): void {
		$rows = array();
		foreach ( CatalogStore::all() as $product_key => $product ) {
			$planned = 0;
			foreach ( (array) $product['entitlements'] as $entitlement ) {
				if ( CatalogFile::STATUS_PLANNED === (string) $entitlement['status'] ) {
					++$planned;
				}
			}
			$rows[] = array(
				'product_key'  => (string) $product_key,
				'prefix'       => (string) $product['prefix'],
				'status'       => (string) $product['status'],
				'entitlements' => count( (array) $product['entitlements'] ),
				'planned'      => $planned,
				'source'       => (string) ( $product['source'] ?? '' ),
				'imported_at'  => (string) ( $product['imported_at'] ?? '' ),
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'product_key', 'prefix', 'status', 'entitlements', 'planned', 'source', 'imported_at' ) );
	}

	/**
	 * Print the catalog file of one product.
	 *
	 * ## OPTIONS
	 *
	 * <product-key>
	 * : Product key.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wplc catalog export my-plugin-pro > wplc-catalog.json
	 *
	 * @param array<int,string> $args Product key.
	 * @return void
	 */
	public function export( array $args ): void {
		$product = CatalogStore::get( (string) ( $args[0] ?? '' ) );
		if ( ! $product ) {
			\WP_CLI::error( CatalogFileAdmin::error_message( 'not_in_catalog' ) );
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON for a file, not HTML.
		echo CatalogFile::encode( $product );
	}

	/**
	 * Remove a product from the catalog. Plans and licenses keep their entitlements.
	 *
	 * ## OPTIONS
	 *
	 * <product-key>
	 * : Product key.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array<int,string>   $args       Product key.
	 * @param array<string,mixed> $assoc_args Options.
	 * @return void
	 */
	public function remove( array $args, array $assoc_args ): void {
		$product_key = (string) ( $args[0] ?? '' );
		if ( ! CatalogStore::get( $product_key ) ) {
			\WP_CLI::error( CatalogFileAdmin::error_message( 'not_in_catalog' ) );
		}
		/* translators: %s: product key. */
		\WP_CLI::confirm( sprintf( __( 'Remove product %s from the catalog?', 'wp-license' ), $product_key ), $assoc_args );
		CatalogStore::remove( $product_key, (int) get_current_user_id(), CatalogStore::SOURCE_CLI );
		\WP_CLI::success( CatalogFileAdmin::result_message( array( 'result' => 'removed', 'product_key' => $product_key ) ) );
	}

	/**
	 * Import or check one file (also used by tests).
	 *
	 * @param string $path    File path.
	 * @param bool   $dry_run Validate and compare only.
	 * @return array{ok:bool,errors:array<int,array{code:string,path:string}>,result:string,product_key:string,added:string[],removed:string[],changed:string[],removed_in_use:string[],planned_in_use:string[],plans_in_use:array<int,array<string,mixed>>}
	 */
	public static function run_import( string $path, bool $dry_run ): array {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return array(
				'ok'          => false,
				'errors'      => array(
					array(
						// Not "could not be uploaded": nothing is uploaded on the command line.
						'code' => 'file_not_found',
						'path' => '',
					),
				),
				'result'      => '',
				'product_key' => '',
				'added'       => array(),
				'removed'     => array(),
				'changed'     => array(),
				'removed_in_use' => array(),
				'planned_in_use' => array(),
				'plans_in_use'   => array(),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file named on the command line.
		return CatalogStore::import_json( (string) file_get_contents( $path ), CatalogStore::SOURCE_CLI, function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0, $dry_run );
	}

	/**
	 * @param array<string,mixed> $result Result of a dry run.
	 * @return string
	 */
	private static function dry_run_message( array $result ): string {
		return sprintf(
			/* translators: 1: product key, 2: result (created, updated, unchanged), 3: number of added keys, 4: number of removed keys, 5: number of changed keys. */
			__( 'valid; product %1$s would be %2$s (%3$d added, %4$d removed, %5$d changed).', 'wp-license' ),
			(string) $result['product_key'],
			(string) $result['result'],
			count( (array) $result['added'] ),
			count( (array) $result['removed'] ),
			count( (array) $result['changed'] )
		);
	}
}
