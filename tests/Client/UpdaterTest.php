<?php
/**
 * Package download of the client's Updater: HTTPS on every hop, size limit, checksum.
 *
 * @package WPLC
 */

use PHPUnit\Framework\TestCase;
use WPLC\Client\LicenseManager;
use WPLC\Client\Updater;

require_once __DIR__ . '/client-test-kit.php';

final class UpdaterTest extends TestCase {

	private const KEY = 'WPLC-AAAA-BBBB-CCCC-DDDD';

	private const ZIP = "PK\x03\x04 test package of version 1.1.0";

	/** @var WPLC_Client_Test_Kit */
	private $kit;

	/** @var LicenseManager */
	private $manager;

	/** @var string[] Files returned by the updater, removed after each test. */
	private $files = array();

	/** @var string Main file of the add-on on disk, when a test needs one. */
	private $plugin_file = '';

	protected function setUp(): void {
		$this->kit     = new WPLC_Client_Test_Kit();
		$this->manager = $this->kit->manager( array( 'update_uri' => 'https://license.example/test-addon' ) );
		$this->manager->activate( self::KEY );
	}

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				unlink( $file );
			}
		}
		if ( '' !== $this->plugin_file ) {
			if ( is_file( $this->plugin_file ) ) {
				unlink( $this->plugin_file );
			}
			rmdir( dirname( $this->plugin_file ) );
			rmdir( dirname( $this->plugin_file, 2 ) );
			$this->plugin_file = '';
		}
		unset( $GLOBALS['wplc_test_filters'] );
	}

	/** Script the signed answer of `POST /updates/check` with a package URL. */
	private function offer( string $url, string $sha256 = '' ): void {
		$this->kit->server->queue[] = $this->kit->server->signed(
			array(
				'update_available' => true,
				'version'          => '1.1.0',
				'product_key'      => 'test-addon',
				'license_active'   => true,
				'package'          => $url,
				'sha256'           => '' === $sha256 ? hash( 'sha256', self::ZIP ) : $sha256,
			)
		);
	}

	/** Write the main file of the add-on with the given `Version` header (the real file is read by the updater). */
	private function write_addon( string $version ): void {
		if ( '' === $this->plugin_file ) {
			$dir = sys_get_temp_dir() . '/wplc-updater-test-' . bin2hex( random_bytes( 6 ) ) . '/test-addon';
			mkdir( $dir, 0777, true );
			$this->plugin_file = $dir . '/test-addon.php';
		}
		file_put_contents( $this->plugin_file, "<?php\n/**\n * Plugin Name: Test Add-on\n * Version: {$version}\n * Update URI: https://license.example/test-addon\n */\n" );
	}

	/** An activated add-on (running as 1.0.0) whose main file with the given version is on disk. */
	private function addon_on_disk( string $version ): LicenseManager {
		$this->write_addon( $version );
		$this->manager = $this->kit->manager( array( 'update_uri' => 'https://license.example/test-addon', 'plugin_file' => $this->plugin_file ) );

		return $this->manager;
	}

	/**
	 * What WordPress hands to `upgrader_process_complete`: an upgrader with its last result and the last result of its skin.
	 *
	 * @param mixed $result      WP_Upgrader::$result (array after a success, else what it was before).
	 * @param mixed $skin_result WP_Upgrader_Skin::$result (array, WP_Error, or false when never set).
	 */
	private function upgrader( $result, $skin_result ): object {
		return (object) array(
			'result' => $result,
			'skin'   => (object) array( 'result' => $skin_result ),
		);
	}

	/** @return mixed */
	private function download() {
		$updater = $this->manager->updater();
		$result  = $updater->filter_pre_download( false, $updater->placeholder() );
		if ( is_string( $result ) ) {
			$this->files[] = $result;
		}

		return $result;
	}

	public function test_audit3_a_verified_https_package_is_downloaded(): void {
		$this->offer( 'https://license.example/wplc/v1/packages/one-time' );
		$this->kit->server->redirect( 'https://license.example/wplc/v1/packages/one-time', 'https://storage.example/pkg.zip?sig=abc' );
		$this->kit->server->file( 'https://storage.example/pkg.zip?sig=abc', self::ZIP, array( 'content-length' => (string) strlen( self::ZIP ) ) );

		$file = $this->download();

		$this->assertIsString( $file );
		$this->assertSame( self::ZIP, file_get_contents( $file ) );
		$this->assertSame( array( 'https://license.example/wplc/v1/packages/one-time', 'https://storage.example/pkg.zip?sig=abc' ), $this->kit->server->downloads );
	}

	public function test_audit3_plain_http_is_refused_before_and_after_a_redirect(): void {
		$this->offer( 'http://storage.example/pkg.zip' );
		$this->kit->server->file( 'http://storage.example/pkg.zip', self::ZIP );
		$this->assertSame( 'wplc_update_insecure', $this->download()->get_error_code() );
		$this->assertSame( array(), $this->kit->server->downloads, 'Not a single byte over plain HTTP.' );

		$this->offer( 'https://license.example/one-time' );
		$this->kit->server->redirect( 'https://license.example/one-time', 'http://storage.example/pkg.zip' );
		$this->assertSame( 'wplc_update_insecure', $this->download()->get_error_code() );
		$this->assertSame( array( 'https://license.example/one-time' ), $this->kit->server->downloads );
	}

	public function test_audit3_the_size_is_capped_and_filterable(): void {
		$this->assertSame( 104857600, $this->manager->updater()->max_package_bytes(), 'Default 100 MB.' );
		$GLOBALS['wplc_test_filters']['test_addon_license_max_package_bytes'][] = static function () {
			return 10;
		};
		$this->assertSame( 10, $this->manager->updater()->max_package_bytes() );

		// Larger than the limit (WordPress cuts the stream at limit + 1 byte; the fake writes it all).
		$this->offer( 'https://storage.example/big.zip' );
		$this->kit->server->file( 'https://storage.example/big.zip', self::ZIP );
		$before = glob( sys_get_temp_dir() . '/wplc*' );
		$error  = $this->download();
		$this->assertSame( 'wplc_update_too_large', $error->get_error_code() );
		$this->assertStringContainsString( 'larger than', $error->get_error_message() );
		$this->assertSame( $before, glob( sys_get_temp_dir() . '/wplc*' ), 'The partial file is deleted.' );

		// A Content-Length above the limit is refused as well.
		$GLOBALS['wplc_test_filters']['test_addon_license_max_package_bytes'] = array(
			static function () {
				return 1000;
			},
		);
		$this->offer( 'https://storage.example/claims-big.zip' );
		$this->kit->server->file( 'https://storage.example/claims-big.zip', self::ZIP, array( 'content-length' => '5000' ) );
		$this->assertSame( 'wplc_update_too_large', $this->download()->get_error_code() );
	}

	public function test_audit3_redirect_loops_and_checksum_mismatches_end_in_an_error(): void {
		$this->offer( 'https://a.example/loop' );
		$this->kit->server->redirect( 'https://a.example/loop', 'https://a.example/loop' );
		$this->assertSame( 'wplc_update_failed', $this->download()->get_error_code() );
		$this->assertCount( Updater::MAX_REDIRECTS + 1, $this->kit->server->downloads );

		$this->offer( 'https://storage.example/pkg.zip', str_repeat( 'a', 64 ) );
		$this->kit->server->file( 'https://storage.example/pkg.zip', self::ZIP );
		$this->assertSame( 'wplc_update_checksum', $this->download()->get_error_code() );
	}

	public function test_p21_per_site_activations_on_a_network_use_one_source_for_updates(): void {
		$GLOBALS['wplc_test_sites'] = array( 1, 2, 3, 4, 5 );
		$store                      = new WPLC_Test_Blog_Store();
		$network                    = function () use ( $store ): LicenseManager {
			return $this->kit->manager( array( 'update_uri' => 'https://license.example/test-addon', 'store' => $store ) );
		};
		$offer = function (): void {
			$this->kit->server->queue[] = $this->kit->server->signed( array( 'update_available' => true, 'version' => '1.1.0', 'product_key' => 'test-addon', 'license_active' => true ) );
		};
		$asked_by = function (): string {
			$last = end( $this->kit->server->requests );
			return (string) $last['headers']['x-wplc-installation-id'];
		};

		// The add-on is licensed on site 5 only; the main site (1) is not activated.
		switch_to_blog( 5 );
		$this->assertInstanceOf( \WPLC\Client\LicenseStatus::class, $network()->activate( self::KEY ) );
		$site5 = $network()->client()->installation_id();
		restore_current_blog();
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertFalse( $network()->client()->is_activated() );

		// Network admin (main site): the update is found with the credentials of site 5 and cached for the network.
		$offer();
		$this->assertSame( '1.1.0', $network()->updater()->metadata()['version'] ?? null );
		$this->assertSame( $site5, $asked_by() );
		$this->assertSame( 5, $network()->updater()->source_site() );
		$this->assertArrayHasKey( 'test_addon_update_meta', $GLOBALS['wplc_test_site_options'] );

		// The cron of any other site sees the same answer (no flip-flop, no extra request).
		$requests = count( $this->kit->server->requests );
		foreach ( array( 2, 5, 3 ) as $site ) {
			switch_to_blog( $site );
			$this->assertSame( '1.1.0', $network()->updater()->metadata()['version'] ?? null, 'site ' . $site );
			restore_current_blog();
		}
		$this->assertCount( $requests, $this->kit->server->requests );

		// The download from the network admin uses site 5 as well.
		$this->kit->server->queue[] = $this->kit->server->signed( array( 'update_available' => true, 'version' => '1.1.0', 'product_key' => 'test-addon', 'license_active' => true, 'package' => 'https://storage.example/p.zip', 'sha256' => hash( 'sha256', self::ZIP ) ) );
		$this->kit->server->file( 'https://storage.example/p.zip', self::ZIP );
		$updater       = $network()->updater();
		$file          = $updater->filter_pre_download( false, $updater->placeholder() );
		$this->files[] = $file;
		$this->assertIsString( $file );
		$this->assertSame( $site5, $asked_by() );
		$this->assertSame( 1, get_current_blog_id(), 'The site is switched back.' );

		// Once the main site is activated it is the source: stable, whatever site checks.
		$this->assertInstanceOf( \WPLC\Client\LicenseStatus::class, $network()->activate( self::KEY ) );
		$main = $network()->client()->installation_id();
		$this->assertArrayNotHasKey( 'test_addon_update_meta', $GLOBALS['wplc_test_site_options'], 'The activation flushed the network cache.' );
		switch_to_blog( 3 );
		$offer();
		$this->assertSame( '1.1.0', $network()->updater()->metadata()['version'] ?? null );
		restore_current_blog();
		$this->assertSame( $main, $asked_by() );

		// No site activated: no request at all, the answer "not activated" is cached for the network.
		$GLOBALS['wplc_test_sites'] = array( 2, 3 );
		$GLOBALS['wplc_test_main_site'] = 2;
		$network()->updater()->flush();
		$requests = count( $this->kit->server->requests );
		$this->assertSame( array( 'error' => 'wplc_not_activated' ), $network()->updater()->metadata() );
		$this->assertCount( $requests, $this->kit->server->requests );
		$this->assertSame( 'wplc_not_activated', $network()->updater()->filter_pre_download( false, $updater->placeholder() )->get_error_data() );
		unset( $GLOBALS['wplc_test_sites'], $GLOBALS['wplc_test_main_site'], $GLOBALS['wplc_test_site_options'], $GLOBALS['wplc_test_blog'], $GLOBALS['wplc_test_blog_stack'] );
	}

	public function test_p48_the_cache_is_flushed_only_after_an_update_of_this_add_on(): void {
		$updater = $this->addon_on_disk( '1.0.0' )->updater();
		$this->kit->store->data['test_addon_update_meta'] = array( 'data' => array(), 'expires' => 1, 'version' => '1.0.0' );
		$basename = $updater->basename();
		$this->assertSame( 'test-addon/test-addon.php', $basename );
		// The new version is on disk, whatever was updated.
		$this->write_addon( '1.1.0' );

		$updater->after_upgrade( null, array( 'type' => 'theme', 'themes' => array( 'x' ) ) );
		$updater->after_upgrade( null, array( 'type' => 'plugin', 'plugins' => array( 'other/other.php' ) ) );
		$updater->after_upgrade( null, array( 'type' => 'translation' ) );
		$this->assertArrayHasKey( 'test_addon_update_meta', $this->kit->store->data );

		$updater->after_upgrade( null, array( 'type' => 'plugin', 'plugins' => array( 'other/other.php', $basename ) ) );
		$this->assertArrayNotHasKey( 'test_addon_update_meta', $this->kit->store->data );
	}

	/**
	 * Client 2.5.1: WordPress fires `upgrader_process_complete` after a failed update too. The last valid
	 * offer must survive it, because it is what metadata() shows while the license server cannot be reached.
	 */
	public function test_c251_a_failed_update_keeps_the_offer_also_while_the_server_is_down(): void {
		$manager  = $this->addon_on_disk( '1.0.0' );
		$updater  = $manager->updater();
		$server   = $this->kit->server;
		$basename = $updater->basename();
		$server->queue[] = static function ( array $request ) use ( $server ) {
			return WPLC_Test_Server::json( 200, $server->envelope( $request, array( 'update_available' => true, 'version' => '1.1.0', 'current_version' => '1.0.0', 'product_key' => 'test-addon', 'license_active' => true ) ) );
		};
		$this->assertSame( '1.1.0', $updater->metadata( true )['version'] );
		$entry = $this->kit->store->data['test_addon_update_meta'];

		// "Update now" in the plugin list is a bulk run of one plugin; the download failed, nothing was installed.
		// WordPress fires the action all the same, and the upgrader holds no result for the plugin.
		$updater->after_upgrade( $this->upgrader( array(), false ), array( 'action' => 'update', 'type' => 'plugin', 'bulk' => true, 'plugins' => array( $basename ) ) );
		$this->assertSame( $entry, $this->kit->store->data['test_addon_update_meta'] ?? null, 'Bulk run, failed download.' );

		// Bulk run of several plugins: the upgrader holds the success of the plugin handled last, not ours.
		$success = array( 'destination_name' => 'other' );
		$updater->after_upgrade( $this->upgrader( $success, $success ), array( 'action' => 'update', 'type' => 'plugin', 'bulk' => true, 'plugins' => array( $basename, 'other/other.php' ) ) );
		$this->assertSame( $entry, $this->kit->store->data['test_addon_update_meta'] ?? null, 'Bulk run, the success belongs to another plugin.' );

		// Without an upgrader (a caller of the action that passes none).
		$updater->after_upgrade( null, array( 'type' => 'plugin', 'plugin' => $basename ) );
		$this->assertSame( $entry, $this->kit->store->data['test_addon_update_meta'] ?? null, 'No upgrader.' );

		// Two hours later somebody clicks "Check again" and the shop does not answer: the update is still offered.
		$this->kit->advance( 2 * HOUR_IN_SECONDS );
		$server->queue[] = new WP_Error( 'http_request_failed', 'down' );
		$meta            = $updater->metadata( true );
		$this->assertSame( '1.1.0', $meta['version'] ?? null );
		$this->assertSame( 'wplc_connection_failed', $meta['last_error'] ?? null );
		$this->assertTrue( $meta['update_available'] ?? null );
		$this->assertTrue( $meta['license_active'] ?? null );
	}

	/** Client 2.5.1: an error the upgrader reports for this add-on keeps the cache, whatever is on disk at that moment. */
	public function test_c251_an_error_of_the_upgrader_for_this_add_on_keeps_the_cache(): void {
		$updater  = $this->addon_on_disk( '1.0.0' )->updater();
		$basename = $updater->basename();
		$entry    = array( 'data' => array( 'version' => '1.1.0' ), 'expires' => 1, 'version' => '1.0.0' );
		$this->kit->store->data['test_addon_update_meta'] = $entry;
		$error = new WP_Error( 'copy_failed', 'Could not copy file.' );
		// Half copied: the main file is the new one already; WordPress restores the previous version on shutdown.
		$this->write_addon( '1.1.0' );

		// Single update (also the automatic update in the background): the skin holds the error.
		$updater->after_upgrade( $this->upgrader( array(), $error ), array( 'type' => 'plugin', 'action' => 'update', 'plugin' => $basename ) );
		$this->assertSame( $entry, $this->kit->store->data['test_addon_update_meta'] ?? null, 'Error in the skin.' );
		// The filter `upgrader_post_install` refused: the upgrader itself holds the error.
		$updater->after_upgrade( $this->upgrader( $error, false ), array( 'type' => 'plugin', 'action' => 'update', 'plugin' => $basename ) );
		$this->assertSame( $entry, $this->kit->store->data['test_addon_update_meta'] ?? null, 'Error in the upgrader.' );
		// Bulk run with this add-on handled last.
		$updater->after_upgrade( $this->upgrader( array(), $error ), array( 'type' => 'plugin', 'bulk' => true, 'plugins' => array( 'other/other.php', $basename ) ) );
		$this->assertSame( $entry, $this->kit->store->data['test_addon_update_meta'] ?? null, 'Bulk run, handled last.' );

		// The file is gone (removed, copy failed): the version cannot be read, the cache stays.
		unlink( $this->plugin_file );
		$updater->after_upgrade( $this->upgrader( array(), false ), array( 'type' => 'plugin', 'bulk' => true, 'plugins' => array( $basename ) ) );
		$this->assertSame( $entry, $this->kit->store->data['test_addon_update_meta'] ?? null, 'Plugin file missing.' );

		// Bulk run in which another plugin was handled last: its error says nothing about this add-on, the disk decides.
		$this->write_addon( '1.1.0' );
		$updater->after_upgrade( $this->upgrader( array(), $error ), array( 'type' => 'plugin', 'bulk' => true, 'plugins' => array( $basename, 'other/other.php' ) ) );
		$this->assertArrayNotHasKey( 'test_addon_update_meta', $this->kit->store->data, 'The error of another plugin does not keep the cache of an updated add-on.' );
	}

	/**
	 * Client 2.5.1: after a successful update the cache is dropped as before, on every way WordPress updates a plugin.
	 *
	 * @dataProvider successful_updates
	 */
	public function test_c251_a_successful_update_drops_the_cache( array $hook_extra, bool $with_upgrader ): void {
		$updater = $this->addon_on_disk( '1.0.0' )->updater();
		$this->kit->store->data['test_addon_update_meta'] = array( 'data' => array( 'version' => '1.1.0' ), 'expires' => 1, 'version' => '1.0.0' );
		$this->write_addon( '1.1.0' );
		$success = array( 'destination_name' => 'test-addon' );

		$updater->after_upgrade( $with_upgrader ? $this->upgrader( $success, $success ) : null, $hook_extra );

		$this->assertArrayNotHasKey( 'test_addon_update_meta', $this->kit->store->data );
	}

	/** @return array<string,array{0:array<string,mixed>,1:bool}> */
	public static function successful_updates(): array {
		$plugin = 'test-addon/test-addon.php';

		return array(
			'single update'              => array( array( 'type' => 'plugin', 'action' => 'update', 'plugin' => $plugin ), true ),
			'bulk run of one plugin'     => array( array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => array( $plugin ) ), true ),
			'bulk run, handled first'    => array( array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => array( $plugin, 'other/other.php' ) ), true ),
			'bulk run, handled last'     => array( array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => array( 'other/other.php', $plugin ) ), true ),
			'action without an upgrader' => array( array( 'type' => 'plugin', 'plugins' => array( $plugin ) ), false ),
		);
	}

	/**
	 * Add-on audit 16 Nov 2026, item 2 (P11, captain-pro docs/AUDIT-LIZENZ-PRS.md): a failed check no longer
	 * replaces the last valid offer; it is kept until its own expiry and the error is remembered next to it.
	 */
	public function test_audit16_a_failed_check_keeps_the_last_offer_until_it_expires(): void {
		$updater         = $this->manager->updater();
		$server          = $this->kit->server;
		$server->queue[] = static function ( array $request ) use ( $server ) {
			return WPLC_Test_Server::json( 200, $server->envelope( $request, array( 'update_available' => true, 'version' => '1.1.0', 'current_version' => '1.0.0', 'product_key' => 'test-addon', 'license_active' => true, 'package_url' => '', 'package' => '' ) ) );
		};
		$this->assertSame( '1.1.0', $updater->metadata( true )['version'] );

		// WordPress checks again two hours later (cron or "Check again"); the server cannot be reached.
		$this->kit->advance( 2 * HOUR_IN_SECONDS );
		$server->queue[] = new WP_Error( 'http_request_failed', 'down' );
		$meta            = $updater->metadata( true );
		$this->assertArrayNotHasKey( 'error', $meta, 'The offer is still there.' );
		$this->assertSame( '1.1.0', $meta['version'] );
		$this->assertTrue( $meta['update_available'] );
		$this->assertSame( 'wplc_connection_failed', $meta['last_error'] );
		$this->assertArrayNotHasKey( 'package_url', $meta, 'Never a link in the cache.' );

		// The failure is cached for an hour only, then the check is repeated.
		$requests = count( $server->requests );
		$this->kit->advance( 30 * MINUTE_IN_SECONDS );
		$this->assertSame( '1.1.0', $updater->metadata()['version'] );
		$this->assertCount( $requests, $server->requests );
		$this->kit->advance( 31 * MINUTE_IN_SECONDS );
		$server->queue[] = WPLC_Test_Server::error( 503, 'retry_later' );
		$this->assertSame( 'retry_later', $updater->metadata()['last_error'] );
		$this->assertCount( $requests + 1, $server->requests );

		// Twelve hours after the successful check the offer has expired: the error replaces it.
		$this->kit->advance( 9 * HOUR_IN_SECONDS );
		$server->queue[] = new WP_Error( 'http_request_failed', 'down' );
		$this->assertSame( array( 'error' => 'wplc_connection_failed' ), $updater->metadata() );

		// A signed refusal ends the activation: no offer is kept.
		$server->queue[] = static function ( array $request ) use ( $server ) {
			return WPLC_Test_Server::json( 200, $server->envelope( $request, array( 'update_available' => true, 'version' => '1.2.0', 'current_version' => '1.0.0', 'product_key' => 'test-addon', 'license_active' => true ) ) );
		};
		$this->assertSame( '1.2.0', $updater->metadata( true )['version'] );
		$server->queue[] = static function ( array $request ) use ( $server ) {
			$data = array( 'activation_id' => 41, 'installation_id' => '', 'activation_status' => 'deactivated', 'server_time' => gmdate( 'Y-m-d H:i:s', $server->now ) );
			return WPLC_Test_Server::error( 403, 'activation_deactivated', array( 'signed' => $server->envelope( $request, $data ) ) );
		};
		$this->assertSame( array( 'error' => 'activation_deactivated' ), $updater->metadata( true ) );
	}

	public function test_audit3_allowed_package_addresses(): void {
		foreach ( array( 'https://storage.example/pkg.zip', 'HTTPS://Storage.example/x', 'http://localhost/pkg.zip', 'http://127.0.0.1:8080/pkg.zip', 'http://[::1]/pkg.zip', 'http://addon.localhost/pkg.zip' ) as $url ) {
			$this->assertTrue( Updater::is_allowed_package_url( $url ), $url );
		}
		foreach ( array( 'http://storage.example/pkg.zip', 'ftp://storage.example/pkg.zip', 'https://user:pass@storage.example/pkg.zip', '//storage.example/pkg.zip', 'file:///etc/passwd', '' ) as $url ) {
			$this->assertFalse( Updater::is_allowed_package_url( $url ), $url );
		}
	}

	public function test_p48_update_uri_reads_the_plugin_file_at_most_once_per_request(): void {
		$GLOBALS['wplc_test_file_reads']   = 0;
		$GLOBALS['wplc_test_file_headers'] = array( 'Update URI' => 'https://license.example/test-addon' );
		try {
			// Configured: no file access at all.
			$configured = $this->kit->manager( array( 'update_uri' => 'https://license.example/test-addon', 'plugin_file' => '/plugins/test-addon/test-addon.php' ) );
			$this->assertSame( 'license.example', $configured->updater()->update_host() );
			$configured->updater()->placeholder();
			$this->assertSame( 0, $GLOBALS['wplc_test_file_reads'] );

			// Not configured: the header is read once and then kept in memory.
			$updater = $this->kit->manager( array( 'plugin_file' => '/plugins/test-addon/test-addon.php' ) )->updater();
			$this->assertSame( 'https://license.example/test-addon', $updater->update_uri() );
			$this->assertSame( 'license.example', $updater->update_host() );
			$updater->placeholder();
			$this->assertSame( 1, $GLOBALS['wplc_test_file_reads'] );
		} finally {
			unset( $GLOBALS['wplc_test_file_reads'], $GLOBALS['wplc_test_file_headers'] );
		}
	}
}
