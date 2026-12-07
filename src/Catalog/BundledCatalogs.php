<?php
/**
 * Keeps the catalog in step with the catalog files shipped with this plugin (folder `catalogs/`).
 *
 * @package WPLC
 */

namespace WPLC\Catalog;

use WPLC\Infrastructure\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owner decision K1 of 30 Nov 2026 (PROD-14): an update of the server imports the shipped catalog
 * files again, as long as the folder exists.
 *
 * Which file wins (the format has no version or date that orders two files of one product, and the
 * shipped copies carry no release number, so the origin of the stored product decides):
 *
 * 1. A product whose stored definition came from a release package, an upload in the admin or the
 *    command line belongs to that source. A shipped file never replaces it, whatever it contains.
 * 2. A product whose stored definition came from a shipped file follows the shipped file.
 * 3. A product that is not in the catalog is imported, unless a shipped file of that product was
 *    read before on this site: then somebody removed it, and it stays removed.
 * 4. An older server never turns the catalog back: when the folder was last read by a higher
 *    plugin version (a rollback), nothing is imported.
 * 5. Plans and licenses are never changed.
 *
 * When it runs: the folder is compared with what was read last (a SHA-256 over file names and
 * contents) when the plugin version differs from the one that read it, and otherwise once a day;
 * only in admin, cron and command-line requests. A request with the same version inside that day
 * reads one autoloaded option and no file. A package without the folder (the package for buyers of
 * the server, PROD-13) records "no folder" and imports nothing. Every site of a network has its
 * own catalog and its own record.
 *
 * Several first requests after an update: one request per site imports at a time (a named database
 * lock, claim()). A request that gets the lock reads the record again from the database, because
 * its own copy was loaded with the autoloaded options when the request began and another request
 * may have finished the import since; what that request recorded is kept, never written over.
 */
final class BundledCatalogs {

	/**
	 * Autoloaded option: what was read last (`version`, `hash`, `checked_at`), the fingerprint of
	 * the file last read per product (`products`), the last run that changed something (`last`) and
	 * what the last automatic import held back although active plans grant it (`notice`, see notice()).
	 */
	public const OPTION = 'wplc_bundled_catalogs';

	/**
	 * Seconds between two comparisons of the folder while the plugin version stays the same.
	 */
	private const CHECK_INTERVAL = 86400;

	/**
	 * Hash recorded when the package has no catalog folder or no file in it.
	 */
	public const NO_FILES = 'none';

	/**
	 * Why sync() imported nothing.
	 */
	public const STATUS_SYNCED     = 'synced';
	public const STATUS_UNCHANGED  = 'unchanged';
	public const STATUS_NO_FILES   = 'no_files';
	public const STATUS_DOWNGRADED = 'older_version';
	public const STATUS_BUSY       = 'busy';
	public const STATUS_FAILED     = 'failed';
	public const STATUS_PREVIEW    = 'preview';

	/**
	 * The folder of the shipped files.
	 *
	 * @return string
	 */
	public static function directory(): string {
		return dirname( __DIR__, 2 ) . '/catalogs';
	}

	/**
	 * Called on every request after the schema check. Costs one autoloaded option unless the
	 * plugin version changed or a day has passed.
	 *
	 * @return void
	 */
	public static function maybe_sync(): void {
		$state   = self::state();
		$version = self::plugin_version();
		$recent  = time() - $state['checked_at'] < self::CHECK_INTERVAL && $state['checked_at'] <= time();
		// The same version, or a rollback (the folder was read by a newer version): at most one look per day.
		if ( $recent && ( $state['version'] === $version || ( '' !== $state['version'] && version_compare( $state['version'], $version, '>' ) ) ) ) {
			return;
		}
		// Like a schema migration: never in a front-end, REST or AJAX request (filter `wplc_schema_can_migrate`).
		if ( ! Schema::can_migrate_in_this_request() ) {
			return;
		}
		// The catalog option and the audit log need the current schema; a pending or failed migration comes first.
		if ( Schema::is_downgraded() || version_compare( (string) get_option( Schema::VERSION_OPTION, '0' ), Schema::VERSION, '<' ) ) {
			return;
		}
		try {
			$result = self::sync();
			if ( $result['failed'] ) {
				// Shown under "failed jobs" on the diagnostics page; the file is read again at the next comparison.
				\WPLC\Maintenance\DailyRunner::record_failure( 'bundled_catalogs_sync', new \RuntimeException( 'Shipped catalog files that are not valid and were not imported: ' . implode( ', ', $result['failed'] ) ) );
			}
		} catch ( \Throwable $error ) {
			// A catalog that cannot be refreshed must not take the admin down; the next day tries again.
			self::remember( array( 'checked_at' => time() ) + self::state( true ) );
			\WPLC\Maintenance\DailyRunner::record_failure( 'bundled_catalogs_sync', $error );
		}
	}

	/**
	 * Compare the folder with what was read last and import what changed.
	 *
	 * @param string|null $directory Folder; default: `catalogs/` of this plugin.
	 * @param string[]    $adopt     Product keys that are handed back to the shipped files, whatever their
	 *                               stored source is and also when they were removed (command line only).
	 * @param int         $actor     Acting user, 0 for the update itself.
	 * @param bool        $force     Read the files although the folder did not change (command line, admin button).
	 * @return array{status:string,hash:string,imported:string[],skipped:string[],failed:string[],kept:array<string,string>,differs:string[],reports:array<string,array<string,mixed>>}
	 *         `kept`: product key => why its shipped file was not imported (`release`, `admin`, `cli`, `removed`).
	 *         `differs`: the kept products of another source whose shipped file has another content.
	 */
	public static function sync( ?string $directory = null, array $adopt = array(), int $actor = 0, bool $force = false ): array {
		$state   = self::state();
		$version = self::plugin_version();
		$hash    = self::hash( $directory );
		$result  = array(
			'status'   => self::STATUS_UNCHANGED,
			'hash'     => $hash,
			'imported' => array(),
			'skipped'  => array(),
			'failed'   => array(),
			'kept'     => array(),
			'differs'  => array(),
			'reports'  => array(),
		);
		// Rule 4: the folder was last read by a newer server.
		if ( '' !== $state['version'] && version_compare( $state['version'], $version, '>' ) ) {
			$result['status'] = self::STATUS_DOWNGRADED;
			self::remember( array( 'checked_at' => time() ) + self::state( true ) );
			return $result;
		}
		if ( self::NO_FILES === $hash ) {
			$result['status'] = self::STATUS_NO_FILES;
			self::remember(
				array(
					'version'    => $version,
					'hash'       => $hash,
					'checked_at' => time(),
				) + self::state( true )
			);
			return $result;
		}
		if ( $hash === $state['hash'] && ! $force && ! $adopt ) {
			// Only the two fields change; what another request recorded meanwhile is kept.
			self::remember(
				array(
					'version'    => $version,
					'checked_at' => time(),
				) + self::state( true )
			);
			return $result;
		}
		// Two requests after an update: the second one leaves the work to the first.
		if ( ! self::claim() ) {
			$result['status'] = self::STATUS_BUSY;
			return $result;
		}
		try {
			// The record of this request was loaded with the autoloaded options when the request began.
			// Another request may have imported the files since: read what the database holds now.
			$state = self::state( true );
			if ( '' !== $state['version'] && version_compare( $state['version'], $version, '>' ) ) {
				$result['status'] = self::STATUS_DOWNGRADED;
				return $result;
			}
			if ( $hash === $state['hash'] && ! $force && ! $adopt ) {
				// The other request did the work; its record (`last`, the fingerprints) stays as it is.
				if ( $state['version'] !== $version ) {
					self::remember(
						array(
							'version'    => $version,
							'checked_at' => time(),
						) + $state
					);
				}
				return $result;
			}
			// The catalog as well: not the copy this request may have read earlier.
			CatalogStore::forget_stored();
			$import = self::import_files( $directory, $state['products'], $adopt, $actor, true );
			$result = array(
				'status'   => $import['failed'] ? self::STATUS_FAILED : self::STATUS_SYNCED,
				'hash'     => $hash,
				'imported' => $import['imported'],
				'skipped'  => $import['skipped'],
				'failed'   => $import['failed'],
				'kept'     => $import['kept'],
				'differs'  => $import['differs'],
				'reports'  => $import['reports'],
			);

			$new = array(
				'version'    => $version,
				// A file that failed is read again at the next comparison.
				'hash'       => $import['failed'] ? $state['hash'] : $hash,
				'checked_at' => time(),
				'products'   => $import['fingerprints'] + $state['products'],
				'last'       => $state['last'],
				'notice'     => $state['notice'],
			);
			// An import nobody asked for (an update, not the button or the command line): what it held back
			// although active plans grant it is kept for a one-time notice in the admin (see notice()).
			$held = 0 === $actor && ! $force && ! $adopt ? self::held_in_use( $import['reports'] ) : array();
			if ( $held ) {
				$new['notice'] = array(
					// One ID per import: a later import is a new notice, also for a user who dismissed this one.
					'id'        => bin2hex( random_bytes( 8 ) ),
					'time'      => time(),
					'version'   => $version,
					'plans'     => $held,
					'dismissed' => array(),
				);
			}
			if ( $import['imported'] || $import['failed'] ) {
				$new['last'] = array(
					'time'     => time(),
					'version'  => $version,
					'imported' => $import['imported'],
					'failed'   => $import['failed'],
				);
			}
			self::remember( $new );
		} finally {
			self::release();
		}

		return $result;
	}

	/**
	 * What sync() would do with the folder now, without writing anything: not the catalog, not the
	 * record, not the audit log (`wp wplc catalog sync --dry-run`). Takes no lock, because nothing is
	 * written; another request may import meanwhile, and the next look says so.
	 *
	 * @param string|null $directory Folder; default: `catalogs/` of this plugin.
	 * @param string[]    $adopt     Product keys that would be handed back to the shipped files.
	 * @return array{status:string,hash:string,imported:string[],skipped:string[],failed:string[],kept:array<string,string>,differs:string[],reports:array<string,array<string,mixed>>}
	 *         As sync(), with the status STATUS_PREVIEW when the files were compared. `imported`: the products that
	 *         would be created or updated; `reports` has one entry per product that would be imported or is
	 *         unchanged, with the keys active plans grant although the file holds them back.
	 */
	public static function preview( ?string $directory = null, array $adopt = array() ): array {
		$state  = self::state( true );
		$hash   = self::hash( $directory );
		$result = array(
			'status'   => self::STATUS_PREVIEW,
			'hash'     => $hash,
			'imported' => array(),
			'skipped'  => array(),
			'failed'   => array(),
			'kept'     => array(),
			'differs'  => array(),
			'reports'  => array(),
		);
		if ( '' !== $state['version'] && version_compare( $state['version'], self::plugin_version(), '>' ) ) {
			$result['status'] = self::STATUS_DOWNGRADED;
			return $result;
		}
		if ( self::NO_FILES === $hash ) {
			$result['status'] = self::STATUS_NO_FILES;
			return $result;
		}
		CatalogStore::forget_stored();
		$import = self::import_files( $directory, $state['products'], $adopt, 0, false, true );
		foreach ( array( 'imported', 'skipped', 'failed', 'kept', 'differs', 'reports' ) as $field ) {
			$result[ $field ] = $import[ $field ];
		}

		return $result;
	}

	/**
	 * Import the files of a folder by the rules of this class. Does not look at or write the record;
	 * schema step 24 and sync() call it.
	 *
	 * @param string|null          $directory Folder; default: `catalogs/` of this plugin.
	 * @param array<string,string> $seen      Product key => fingerprint of the shipped file read before (rule 3).
	 * @param string[]             $adopt     Product keys handed back to the shipped files.
	 * @param int                  $actor     Acting user.
	 * @param bool                 $audit     Record each changed product in the audit log (not for the first import of an installation).
	 * @param bool                 $dry_run   Compare only: nothing is written, and `reports` has the unchanged products, too.
	 * @return array{imported:string[],skipped:string[],failed:string[],kept:array<string,string>,differs:string[],reports:array<string,array<string,mixed>>,fingerprints:array<string,string>}
	 */
	public static function import_files( ?string $directory = null, array $seen = array(), array $adopt = array(), int $actor = 0, bool $audit = false, bool $dry_run = false ): array {
		$report = array(
			'imported'     => array(),
			'skipped'      => array(),
			'failed'       => array(),
			'kept'         => array(),
			'differs'      => array(),
			'reports'      => array(),
			'fingerprints' => array(),
		);
		foreach ( self::files( $directory ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file shipped with the plugin.
			$parsed = CatalogFile::parse( (string) file_get_contents( $file ) );
			if ( ! $parsed['ok'] || ! is_array( $parsed['catalog'] ) ) {
				$report['failed'][] = basename( $file );
				continue;
			}
			$product_key = (string) $parsed['catalog']['product_key'];
			$existing    = CatalogStore::get( $product_key );
			$adopted     = in_array( $product_key, $adopt, true );
			$report['fingerprints'][ $product_key ] = CatalogFile::fingerprint( $parsed['catalog'] );
			if ( $existing && CatalogStore::SOURCE_BUNDLED !== (string) ( $existing['source'] ?? '' ) && ! $adopted ) {
				// Rule 1.
				$report['skipped'][]            = $product_key;
				$report['kept'][ $product_key ] = (string) ( $existing['source'] ?? '' );
				// AUD-06: by content; the stored `fingerprint` of an earlier version was hashed in the order of the file.
				if ( CatalogFile::fingerprint( $existing ) !== $report['fingerprints'][ $product_key ] ) {
					// Said in the result: "the catalog matches the shipped files" would be wrong for this product.
					$report['differs'][] = $product_key;
				}
				continue;
			}
			if ( ! $existing && isset( $seen[ $product_key ] ) && ! $adopted ) {
				// Rule 3.
				$report['skipped'][]            = $product_key;
				$report['kept'][ $product_key ] = 'removed';
				continue;
			}
			// Handing a product back is a change of its source even when the content is the same.
			$result = CatalogStore::import(
				$parsed['catalog'],
				CatalogStore::SOURCE_BUNDLED,
				$actor,
				$dry_run,
				array(
					'audit_bundled' => $audit,
					'take_over'     => $adopted,
				)
			);
			if ( ! $result['ok'] ) {
				$report['failed'][] = basename( $file );
				unset( $report['fingerprints'][ $product_key ] );
			} elseif ( CatalogStore::RESULT_UNCHANGED === $result['result'] ) {
				$report['skipped'][] = $result['product_key'];
				if ( $dry_run ) {
					$report['reports'][ $product_key ] = $result;
				}
			} else {
				$report['imported'][]              = $result['product_key'];
				$report['reports'][ $product_key ] = $result;
			}
		}

		return $report;
	}

	/**
	 * The product keys among the given ones that no shipped file defines. `--adopt` with such a key
	 * (a typing mistake, or a product this package does not ship) would otherwise do nothing and say
	 * nothing.
	 *
	 * @param string[]    $product_keys Product keys.
	 * @param string|null $directory    Folder; default: `catalogs/` of this plugin.
	 * @return string[]
	 */
	public static function without_shipped_file( array $product_keys, ?string $directory = null ): array {
		$shipped = array();
		foreach ( self::files( $directory ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file shipped with the plugin.
			$parsed = CatalogFile::parse( (string) file_get_contents( $file ) );
			if ( $parsed['ok'] && is_array( $parsed['catalog'] ) ) {
				$shipped[ (string) $parsed['catalog']['product_key'] ] = true;
			}
		}
		$missing = array();
		foreach ( $product_keys as $product_key ) {
			if ( ! isset( $shipped[ (string) $product_key ] ) ) {
				$missing[] = (string) $product_key;
			}
		}

		return array_values( array_unique( $missing ) );
	}

	/**
	 * SHA-256 over the names and contents of the shipped files.
	 *
	 * @param string|null $directory Folder; default: `catalogs/` of this plugin.
	 * @return string NO_FILES when there is no folder or no file.
	 */
	public static function hash( ?string $directory = null ): string {
		$files = self::files( $directory );
		if ( ! $files ) {
			return self::NO_FILES;
		}
		$context = hash_init( 'sha256' );
		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file shipped with the plugin.
			$content = (string) file_get_contents( $file );
			hash_update( $context, basename( $file ) . "\0" . strlen( $content ) . "\0" . $content );
		}

		return hash_final( $context );
	}

	/**
	 * What was read last.
	 *
	 * @param bool $fresh Read the record from the database, not from the options this request loaded
	 *                    when it began (another request may have written it since).
	 * @return array{version:string,hash:string,checked_at:int,products:array<string,string>,last:array<string,mixed>,notice:array<string,mixed>}
	 */
	public static function state( bool $fresh = false ): array {
		$stored = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		if ( $fresh && function_exists( 'get_option' ) && self::has_database() ) {
			global $wpdb;

			$raw   = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::OPTION ) );
			$in_db = is_string( $raw ) ? maybe_unserialize( $raw ) : array();
			if ( $in_db !== $stored ) {
				// The copy of this request is out of date. Drop it, or update_option() would compare the
				// next write with it and could leave a changed row alone.
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( self::OPTION, 'options' );
				$stored = $in_db;
			}
		}
		$stored   = is_array( $stored ) ? $stored : array();
		$products = array();
		foreach ( isset( $stored['products'] ) && is_array( $stored['products'] ) ? $stored['products'] : array() as $product_key => $fingerprint ) {
			if ( is_string( $product_key ) && is_string( $fingerprint ) ) {
				$products[ $product_key ] = $fingerprint;
			}
		}

		return array(
			'version'    => isset( $stored['version'] ) && is_string( $stored['version'] ) ? $stored['version'] : '',
			'hash'       => isset( $stored['hash'] ) && is_string( $stored['hash'] ) ? $stored['hash'] : '',
			'checked_at' => isset( $stored['checked_at'] ) ? (int) $stored['checked_at'] : 0,
			'products'   => $products,
			'last'       => isset( $stored['last'] ) && is_array( $stored['last'] ) ? $stored['last'] : array(),
			'notice'     => self::clean_notice( $stored['notice'] ?? null ),
		);
	}

	/**
	 * The plans of an import report that grant keys the file holds back.
	 *
	 * @param array<string,array<string,mixed>> $reports Product key => report of CatalogStore::import().
	 * @return array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,keys:string[]}>
	 */
	private static function held_in_use( array $reports ): array {
		$plans = array();
		foreach ( $reports as $report ) {
			foreach ( (array) ( $report['plans_in_use'] ?? array() ) as $plan ) {
				if ( is_array( $plan ) && ! empty( $plan['planned'] ) ) {
					$plans[] = array(
						'plan_id'      => (int) ( $plan['plan_id'] ?? 0 ),
						'product_key'  => (string) ( $plan['product_key'] ?? '' ),
						'plan_key'     => (string) ( $plan['plan_key'] ?? '' ),
						'product_id'   => (int) ( $plan['product_id'] ?? 0 ),
						'variation_id' => (int) ( $plan['variation_id'] ?? 0 ),
						'keys'         => array_values( array_map( 'strval', (array) $plan['planned'] ) ),
					);
				}
			}
		}

		return $plans;
	}

	/**
	 * A stored notice in its fixed shape; an empty array for none.
	 *
	 * @param mixed $stored Value of `notice` in the record.
	 * @return array{}|array{id:string,time:int,version:string,plans:array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,keys:string[]}>,dismissed:int[]}
	 */
	private static function clean_notice( $stored ): array {
		if ( ! is_array( $stored ) || ! isset( $stored['id'], $stored['plans'] ) || ! is_string( $stored['id'] ) || '' === $stored['id'] || ! is_array( $stored['plans'] ) ) {
			return array();
		}
		$plans = array();
		foreach ( $stored['plans'] as $plan ) {
			if ( is_array( $plan ) && ! empty( $plan['keys'] ) && is_array( $plan['keys'] ) ) {
				$plans[] = array(
					'plan_id'      => (int) ( $plan['plan_id'] ?? 0 ),
					'product_key'  => (string) ( $plan['product_key'] ?? '' ),
					'plan_key'     => (string) ( $plan['plan_key'] ?? '' ),
					'product_id'   => (int) ( $plan['product_id'] ?? 0 ),
					'variation_id' => (int) ( $plan['variation_id'] ?? 0 ),
					'keys'         => array_values( array_map( 'strval', $plan['keys'] ) ),
				);
			}
		}
		if ( ! $plans ) {
			return array();
		}

		return array(
			'id'        => $stored['id'],
			'time'      => (int) ( $stored['time'] ?? 0 ),
			'version'   => (string) ( $stored['version'] ?? '' ),
			'plans'     => $plans,
			'dismissed' => array_values( array_unique( array_map( 'intval', isset( $stored['dismissed'] ) && is_array( $stored['dismissed'] ) ? $stored['dismissed'] : array() ) ) ),
		);
	}

	/**
	 * What the last automatic import of the shipped files held back although active plans grant it
	 * (proposal 5 of the check of 30 Nov 2026), for the one-time notice of Admin\BundledCatalogNotice.
	 *
	 * Part of the autoloaded record, so asking costs no query. Per site, like the record. An import
	 * by the button or the command line never writes it: whoever started that import reads its result.
	 *
	 * @return array{}|array{id:string,time:int,version:string,plans:array<int,array{plan_id:int,product_key:string,plan_key:string,product_id:int,variation_id:int,keys:string[]}>,dismissed:int[]}
	 */
	public static function notice(): array {
		return self::state()['notice'];
	}

	/**
	 * Remember that a user has read the notice of one import. Another import has another ID.
	 *
	 * @param int    $user_id User.
	 * @param string $id      ID of the notice the user saw.
	 * @return bool Whether that notice is the stored one.
	 */
	public static function dismiss_notice( int $user_id, string $id ): bool {
		$state = self::state( true );
		if ( $user_id <= 0 || ! $state['notice'] || $state['notice']['id'] !== $id ) {
			return false;
		}
		if ( ! in_array( $user_id, $state['notice']['dismissed'], true ) ) {
			// The newest 200 are enough: a notice is for the few users who manage the catalog.
			$state['notice']['dismissed'] = array_slice( array_merge( $state['notice']['dismissed'], array( $user_id ) ), -200 );
			self::remember( $state );
		}

		return true;
	}

	/**
	 * Record the first import of an installation (schema step 24), so that the next request has nothing to do.
	 *
	 * @param array<string,string> $fingerprints Product key => fingerprint of the file read.
	 * @param bool                 $complete     Whether every file was imported or skipped by a rule.
	 * @return void
	 */
	public static function mark_read( array $fingerprints, bool $complete ): void {
		$state = self::state();
		self::remember(
			array(
				'version'    => self::plugin_version(),
				'hash'       => $complete ? self::hash() : $state['hash'],
				'checked_at' => time(),
				'products'   => $fingerprints + $state['products'],
				'last'       => $state['last'],
				'notice'     => $state['notice'],
			)
		);
	}

	/**
	 * @param string|null $directory Folder; default: `catalogs/` of this plugin.
	 * @return string[] Sorted paths of the `*.json` files.
	 */
	private static function files( ?string $directory ): array {
		$directory = null === $directory ? self::directory() : $directory;
		if ( ! is_dir( $directory ) ) {
			return array();
		}
		$files = glob( rtrim( $directory, '/' ) . '/*.json' );
		$files = is_array( $files ) ? $files : array();
		sort( $files );

		return $files;
	}

	/**
	 * @param array<string,mixed> $state Record.
	 * @return void
	 */
	private static function remember( array $state ): void {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $state, true );
		}
	}

	/**
	 * @return string
	 */
	private static function plugin_version(): string {
		return defined( 'WPLC_VERSION' ) ? (string) WPLC_VERSION : '0';
	}

	/**
	 * One request per site imports at a time: a named lock of the database server, asked without
	 * waiting. The database gives it to exactly one connection and takes it back when that
	 * connection ends, so a request that died cannot block the import.
	 *
	 * (Until 30 Nov 2026 this was a row written with add_option(). That is not exclusive:
	 * WordPress writes it with INSERT ... ON DUPLICATE KEY UPDATE, so a second request that had
	 * looked for the row before the first one wrote it got "added" as well.)
	 *
	 * @return bool
	 */
	private static function claim(): bool {
		if ( ! function_exists( 'get_option' ) || ! self::has_database() ) {
			return true;
		}
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
	}

	/**
	 * @return void
	 */
	private static function release(): void {
		if ( ! function_exists( 'get_option' ) || ! self::has_database() ) {
			return;
		}
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
	}

	/**
	 * Name of the lock: locks are global to the database server, so the name carries the site.
	 *
	 * @return string
	 */
	public static function lock_name(): string {
		return 'wplc_' . substr( hash( 'sha256', Schema::lock_scope() . '|bundled-catalogs' ), 0, 48 );
	}

	/**
	 * Unit tests and command line tools run without a database.
	 *
	 * @return bool
	 */
	private static function has_database(): bool {
		return isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && method_exists( $GLOBALS['wpdb'], 'prepare' ) && method_exists( $GLOBALS['wpdb'], 'get_var' ) && isset( $GLOBALS['wpdb']->options );
	}
}
