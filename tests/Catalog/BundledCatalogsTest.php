<?php
/**
 * Which shipped catalog file is imported, and which is not (PROD-14, owner decision K1 of 30 Nov 2026).
 *
 * @package WPLC
 */

use PHPUnit\Framework\TestCase;
use WPLC\Catalog\BundledCatalogs;
use WPLC\Catalog\CatalogFile;
use WPLC\Catalog\CatalogStore;

require_once dirname( __DIR__ ) . '/Admin/wp-function-stubs.php';

final class BundledCatalogsTest extends TestCase {

	/**
	 * Folder with the shipped files of an invented vendor.
	 *
	 * @var string
	 */
	private $directory = '';

	protected function setUp(): void {
		parent::setUp();
		foreach ( array_keys( CatalogStore::all() ) as $product_key ) {
			CatalogStore::remove( (string) $product_key );
		}
		$this->directory = sys_get_temp_dir() . '/wplc-shipped-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->directory );
	}

	protected function tearDown(): void {
		foreach ( array_keys( CatalogStore::all() ) as $product_key ) {
			CatalogStore::remove( (string) $product_key );
		}
		foreach ( (array) glob( $this->directory . '/*' ) as $file ) {
			unlink( (string) $file );
		}
		rmdir( $this->directory );
		parent::tearDown();
	}

	/**
	 * @param array<string,string> $keys Key suffix => status.
	 */
	private function ship( string $product_key, string $prefix, array $keys ): string {
		$entitlements = array();
		foreach ( $keys as $suffix => $status ) {
			$entitlements[] = array(
				'key'    => $prefix . '.' . $suffix,
				'label'  => ucfirst( (string) $suffix ),
				'status' => $status,
			);
		}
		$json = (string) json_encode(
			array(
				'format'       => 1,
				'product_key'  => $product_key,
				'prefix'       => $prefix,
				'name'         => ucfirst( $prefix ),
				'entitlements' => $entitlements,
			)
		);
		file_put_contents( $this->directory . '/' . $product_key . '.json', $json );

		return $json;
	}

	public function test_a_shipped_file_follows_its_own_earlier_copy_and_nothing_else(): void {
		$this->ship( 'acme-pro', 'acme', array( 'pdf' => 'available', 'crm' => 'available' ) );
		$this->ship( 'bolt-pro', 'bolt', array( 'sync' => 'available' ) );
		$vendor = $this->ship( 'core-pro', 'core', array( 'api' => 'available' ) );

		$first = BundledCatalogs::import_files( $this->directory );
		$this->assertSame( array( 'acme-pro', 'bolt-pro', 'core-pro' ), $first['imported'] );
		$this->assertSame( array( 'acme-pro', 'bolt-pro', 'core-pro' ), array_keys( $first['fingerprints'] ) );
		$this->assertSame( CatalogFile::fingerprint( CatalogFile::parse( $vendor )['catalog'] ), $first['fingerprints']['core-pro'] );

		// The next version of the server holds one key back, a release package took core-pro over, bolt-pro was removed.
		$this->ship( 'acme-pro', 'acme', array( 'pdf' => 'available', 'crm' => 'planned' ) );
		CatalogStore::import_json( $vendor, CatalogStore::SOURCE_RELEASE );
		$this->ship( 'core-pro', 'core', array( 'api' => 'available', 'extra' => 'available' ) );
		CatalogStore::remove( 'bolt-pro' );

		$second = BundledCatalogs::import_files( $this->directory, $first['fingerprints'] );
		$this->assertSame( array( 'acme-pro' ), $second['imported'] );
		$this->assertSame( array( 'acme.crm' ), $second['reports']['acme-pro']['changed'] );
		$this->assertSame(
			array(
				'bolt-pro' => 'removed',
				'core-pro' => 'release',
			),
			$second['kept']
		);
		$this->assertNull( CatalogStore::get( 'bolt-pro' ), 'A removed product stays removed.' );
		$this->assertCount( 1, CatalogStore::get( 'core-pro' )['entitlements'], 'The file of the release package wins over the shipped one.' );
		$this->assertSame( CatalogStore::SOURCE_RELEASE, CatalogStore::get( 'core-pro' )['source'] );

		// Without a record (an installation updated from a version before the record existed) a missing product is imported.
		$this->assertSame( array( 'bolt-pro' ), BundledCatalogs::import_files( $this->directory )['imported'] );

		// Again: nothing to do.
		$third = BundledCatalogs::import_files( $this->directory, $second['fingerprints'] );
		$this->assertSame( array( array(), array() ), array( $third['imported'], $third['failed'] ) );
		$this->assertSame( array( 'acme-pro', 'bolt-pro', 'core-pro' ), $third['skipped'] );

		// Handing a product back to the shipped files is explicit.
		$adopted = BundledCatalogs::import_files( $this->directory, $second['fingerprints'], array( 'core-pro' ) );
		$this->assertSame( array( 'core-pro' ), $adopted['imported'] );
		$this->assertSame( CatalogStore::SOURCE_BUNDLED, CatalogStore::get( 'core-pro' )['source'] );
		$this->assertCount( 2, CatalogStore::get( 'core-pro' )['entitlements'] );
	}

	public function test_handing_back_a_product_with_the_same_content_changes_its_source(): void {
		$json = $this->ship( 'acme-pro', 'acme', array( 'pdf' => 'available' ) );
		CatalogStore::import_json( $json, CatalogStore::SOURCE_CLI );

		$this->assertSame( array( 'acme-pro' => 'cli' ), BundledCatalogs::import_files( $this->directory )['kept'] );
		$this->assertSame( array( 'acme-pro' ), BundledCatalogs::import_files( $this->directory, array(), array( 'acme-pro' ) )['imported'] );
		$this->assertSame( CatalogStore::SOURCE_BUNDLED, CatalogStore::get( 'acme-pro' )['source'] );
		$this->assertSame( CatalogStore::RESULT_UNCHANGED, CatalogStore::import_json( $json, CatalogStore::SOURCE_BUNDLED )['result'] );
	}

	/**
	 * `wp wplc catalog sync --adopt=<keys>`: a key that no shipped file defines (a typing mistake) was
	 * ignored without a word and the command said "Success" (found in a real WP-CLI session, 30 Nov 2026).
	 */
	public function test_product_keys_without_a_shipped_file_are_named(): void {
		$this->ship( 'acme-pro', 'acme', array( 'pdf' => 'available' ) );
		$this->ship( 'bolt-pro', 'bolt', array( 'sync' => 'available' ) );
		file_put_contents( $this->directory . '/broken.json', '{"format":1,' );

		$this->assertSame( array(), BundledCatalogs::without_shipped_file( array( 'acme-pro', 'bolt-pro' ), $this->directory ) );
		$this->assertSame( array( 'acme-pr', 'broken' ), BundledCatalogs::without_shipped_file( array( 'acme-pr', 'bolt-pro', 'broken', 'acme-pr' ), $this->directory ) );
		$this->assertSame( array(), BundledCatalogs::without_shipped_file( array(), $this->directory ) );
		$this->assertSame( array( 'acme-pro' ), BundledCatalogs::without_shipped_file( array( 'acme-pro' ), $this->directory . '/missing' ) );
	}

	public function test_the_hash_follows_names_and_contents_and_an_invalid_file_is_reported(): void {
		$this->assertSame( BundledCatalogs::NO_FILES, BundledCatalogs::hash( $this->directory ), 'An empty folder.' );
		$this->assertSame( BundledCatalogs::NO_FILES, BundledCatalogs::hash( $this->directory . '/missing' ), 'No folder: the package for buyers of the server.' );

		$this->ship( 'acme-pro', 'acme', array( 'pdf' => 'available' ) );
		$one = BundledCatalogs::hash( $this->directory );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $one );
		$this->assertSame( $one, BundledCatalogs::hash( $this->directory ) );
		$this->ship( 'acme-pro', 'acme', array( 'pdf' => 'planned' ) );
		$two = BundledCatalogs::hash( $this->directory );
		$this->assertNotSame( $one, $two );
		rename( $this->directory . '/acme-pro.json', $this->directory . '/other.json' );
		$this->assertNotSame( $two, BundledCatalogs::hash( $this->directory ) );

		file_put_contents( $this->directory . '/broken.json', '{"format":1' );
		$report = BundledCatalogs::import_files( $this->directory );
		$this->assertSame( array( 'broken.json' ), $report['failed'] );
		$this->assertSame( array( 'acme-pro' ), $report['imported'] );
		$this->assertArrayNotHasKey( 'broken', $report['fingerprints'] );
	}

	public function test_the_shipped_files_of_this_package_have_a_hash_and_the_folder_is_the_one_the_build_packs(): void {
		$this->assertSame( dirname( __DIR__, 2 ) . '/catalogs', BundledCatalogs::directory() );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', BundledCatalogs::hash() );
	}
}
