<?php
/**
 * PROD-07 / INH-10: the catalog file of the server itself, for the shop that sells it
 * (packaging/server-product/license-captain-server.json). It is valid, uses the product key the
 * server's own update path defaults to (INH-07), names the three plans and grants no entitlement,
 * because the license of the server gates updates and support only, never a function (PROD-06).
 * It lies outside catalogs/, so schema step 24 never imports it into a buyer's installation; that
 * the sold ZIP does not carry it is checked in ReleasePackageTest.
 *
 * @package WPLC
 */

use PHPUnit\Framework\TestCase;
use WPLC\Catalog\CatalogFile;
use WPLC\Catalog\CatalogStore;
use WPLC\Infrastructure\SelfLicense;

require_once dirname( __DIR__ ) . '/Admin/wp-function-stubs.php';

final class ServerProductCatalogTest extends TestCase {

	private const FILE = '/packaging/server-product/license-captain-server.json';

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	protected function tearDown(): void {
		foreach ( array_keys( CatalogStore::all() ) as $product_key ) {
			CatalogStore::remove( (string) $product_key );
		}
		parent::tearDown();
	}

	public function test_the_server_product_file_is_a_valid_catalog_file(): void {
		$raw    = (string) file_get_contents( self::root() . self::FILE );
		$result = CatalogFile::parse( $raw );
		$this->assertTrue( $result['ok'], (string) json_encode( $result['errors'] ) );
		$catalog = $result['catalog'];

		$this->assertSame( SelfLicense::DEFAULT_PRODUCT_KEY, $catalog['product_key'], 'The key the sold server asks its vendor for updates with.' );
		$this->assertSame( basename( self::FILE, '.json' ), $catalog['product_key'], 'The file is named after its product key.' );
		$this->assertSame( array( 'en' => SelfLicense::NAME ), $catalog['name'] );
		$this->assertSame( CatalogFile::STATUS_AVAILABLE, $catalog['status'] );
		$this->assertSame( array(), $catalog['entitlements'], 'The license of the server switches no function on or off.' );
		$this->assertSame( 'license_captain', $catalog['prefix'] );

		// The three plans of the decision of 25 Nov 2026: 1, 5 and 25 live shops (docs/ENTITLEMENTS.md).
		$data = json_decode( $raw, true );
		$this->assertSame( array( 'single', 'business', 'agency' ), array_keys( $data['plans'] ) );
		foreach ( array( 'single' => '1 shop', 'business' => '5 shops', 'agency' => '25 shops' ) as $plan => $sites ) {
			$this->assertStringContainsString( $sites, $data['plans'][ $plan ]['name']['en'], $plan );
			foreach ( array( 'de_DE', 'de_DE_formal' ) as $locale ) {
				$this->assertArrayHasKey( $locale, $data['plans'][ $plan ]['name'], $plan . ' ' . $locale );
			}
		}
		// Prices are not part of a catalog file (docs/ENTITLEMENTS.md holds them).
		$this->assertStringNotContainsString( '€', $raw );
		$this->assertSame( 0, preg_match( '/"(price|amount|currency)"/i', $raw ) );
	}

	public function test_the_file_is_not_shipped_to_buyers_and_imports_by_hand(): void {
		$this->assertFileDoesNotExist( self::root() . '/catalogs/license-captain-server.json', 'Schema step 24 imports catalogs/ into every installation.' );
		foreach ( (array) glob( self::root() . '/catalogs/*.json' ) as $file ) {
			$this->assertStringNotContainsString( SelfLicense::DEFAULT_PRODUCT_KEY, (string) file_get_contents( $file ), basename( $file ) );
		}

		// The import of the shipped files leaves the server product out ...
		$this->assertSame( array(), CatalogStore::import_bundled()['failed'] );
		$this->assertNull( CatalogStore::get( SelfLicense::DEFAULT_PRODUCT_KEY ) );
		// ... and the owner's shop imports the file by hand (wp wplc catalog import).
		$report = CatalogStore::import_json( (string) file_get_contents( self::root() . self::FILE ), CatalogStore::SOURCE_CLI );
		$this->assertSame( CatalogStore::RESULT_CREATED, $report['result'] );
		$this->assertSame( CatalogStore::SOURCE_CLI, CatalogStore::get( SelfLicense::DEFAULT_PRODUCT_KEY )['source'] );
	}
}
