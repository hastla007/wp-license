<?php
/**
 * Review of 1 Dec 2026 (AUD-11, AUD-13, AUD-18): statements of the documents and a rule of the
 * source code that no other test reads.
 *
 * @package WPLC
 */

use PHPUnit\Framework\TestCase;

final class ReviewFindingsSourceTest extends TestCase {

	private static function read( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
	}

	/** AUD-11: the renewal documents name the two settings, not only their filters. */
	public function test_AUD11_renewal_documents_name_the_settings_for_grace_and_retries(): void {
		$texts = self::read( 'src/Settings/Texts.php' );
		foreach ( array( 'Grace period after the paid period', 'Retry days of a failed charge' ) as $label ) {
			$this->assertStringContainsString( "__( '" . $label . "', 'wp-license' )", $texts, 'The label of the setting.' );
			foreach ( array( 'docs/RENEWALS.md', 'docs/manual/08-renewals-and-stripe.md', 'docs/manual/13-settings.md' ) as $file ) {
				$this->assertStringContainsString( $label, self::read( $file ), $file );
			}
		}
		$this->assertStringContainsString( '13-settings.md', self::read( 'docs/manual/08-renewals-and-stripe.md' ) );
		$this->assertMatchesRegularExpression( '/empty (list|field) means no retry/', self::read( 'docs/RENEWALS.md' ) );
		$this->assertMatchesRegularExpression( '/empty (list|field) means no retry/', self::read( 'docs/manual/08-renewals-and-stripe.md' ) );
	}

	/** AUD-13: the sentence on Voucher Captain Pro counts the keys of its catalog file. */
	public function test_AUD13_entitlements_document_counts_the_voucher_keys_of_the_catalog_file(): void {
		$catalog = json_decode( self::read( 'catalogs/voucher-captain-pro.json' ), true );
		$this->assertIsArray( $catalog );
		$count = count( $catalog['entitlements'] );
		$words = array( 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight' );
		$this->assertArrayHasKey( $count, $words, 'Extend the list of number words.' );
		$this->assertSame( 1, preg_match( '/^\| Voucher Captain Pro \(`voucher-captain-pro`\) \|[^\n]*$/m', self::read( 'docs/ENTITLEMENTS.md' ), $row ) );
		$this->assertStringContainsString( 'all ' . $words[ $count ] . ' keys of the catalog file `planned`', $row[0] );
		$this->assertStringNotContainsString( 'the four keys', $row[0] );
	}

	/** AUD-18 (B-124): no script or stylesheet is loaded with the bare plugin version. */
	public function test_AUD18_no_asset_is_enqueued_with_the_bare_plugin_version(): void {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$path = str_replace( '\\', '/', (string) $file );
			// The client library is shipped by add-ons and has no assets of the server.
			if ( '.php' !== substr( $path, -4 ) || false !== strpos( $path, '/src/Client/' ) ) {
				continue;
			}
			foreach ( (array) file( $path ) as $number => $line ) {
				if ( 1 === preg_match( '/wp_(enqueue|register)_(script|style)\(.*\bWPLC_VERSION\b/', $line ) ) {
					$found[] = substr( $path, strlen( $root ) + 1 ) . ':' . ( $number + 1 );
				}
			}
		}
		$this->assertSame( array(), $found, 'Use CustomerPortal::asset_version(), which adds the change time of the file.' );
		$this->assertGreaterThan( 5, substr_count( self::read( 'src/Admin/RenewalReviewAdmin.php' ) . self::read( 'src/Billing/RecurringConsent.php' ) . self::read( 'src/Admin/AuditLogAdmin.php' ) . self::read( 'src/Admin/Diagnostics.php' ) . self::read( 'src/Account/CustomerPortal.php' ), 'asset_version(' ) );
	}
}
