<?php
/**
 * A-134: every action and filter of the plugin (src/ and templates/) is listed in docs/EXTENSION-POINTS.md.
 *
 * @package WPLC
 */

use PHPUnit\Framework\TestCase;

final class ExtensionPointsDocTest extends TestCase {

	public function test_every_hook_in_src_and_templates_is_documented(): void {
		$root   = dirname( __DIR__, 2 );
		$output = array();
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/bin/list-hooks.php' ) . ' --names', $output, $code );
		$this->assertSame( 0, $code );
		$this->assertGreaterThan( 50, count( $output ), 'The hook list looks incomplete.' );

		$doc     = (string) file_get_contents( $root . '/docs/EXTENSION-POINTS.md' );
		$missing = array();
		foreach ( array_filter( $output ) as $hook ) {
			if ( false === strpos( $doc, '| `' . $hook . '` |' ) ) {
				$missing[] = $hook;
			}
		}

		$this->assertSame( array(), $missing, 'Run php bin/list-hooks.php and add these hooks to docs/EXTENSION-POINTS.md.' );
	}

	/** P6-I2: the list reads whole files (hook name on the line after the call) and the templates too. */
	public function test_the_hook_list_finds_multi_line_calls_and_template_actions(): void {
		$root   = dirname( __DIR__, 2 );
		$output = array();
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/bin/list-hooks.php' ) . ' --names', $output, $code );
		$this->assertSame( 0, $code );
		foreach ( array( 'wplc/activation_site_mismatch', 'wplc_renewal_order_copied_meta_keys', 'wplc_renewal_unavailable_customer_hint', 'wplc_before_account_license', 'wplc_account_license_renewal', 'wplc_account_license_actions', 'wplc_account_license_sharing', 'wplc_after_account_license', 'wplc_before_account_licenses', 'wplc_after_account_licenses', 'wplc_daily_lifecycle' ) as $hook ) {
			$this->assertContains( $hook, $output, $hook );
		}
		$table = array();
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/bin/list-hooks.php' ), $table );
		$this->assertContains( '| `wplc_after_account_licenses` | `templates/myaccount/wplc-licenses.php` | Fires after the license list in the customer account. |', $table );
	}

	public function test_the_doc_names_no_hook_that_does_not_exist(): void {
		$root   = dirname( __DIR__, 2 );
		$output = array();
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/bin/list-hooks.php' ) . ' --names', $output, $code );
		preg_match_all( '/^\| `([^`]+)` \|/m', (string) file_get_contents( $root . '/docs/EXTENSION-POINTS.md' ), $matches );

		$this->assertSame( array(), array_values( array_diff( $matches[1], $output ) ) );
	}

	/** AUD-12: the column "Where" names the file the generated list names (the documented call, where there are several). */
	public function test_the_where_column_names_the_file_of_the_generated_list(): void {
		$root  = dirname( __DIR__, 2 );
		$table = array();
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/bin/list-hooks.php' ), $table, $code );
		$this->assertSame( 0, $code );
		$generated = array();
		foreach ( $table as $row ) {
			if ( preg_match( '/^\| `([^`]+)` \| `([^`]+)` \|/', $row, $match ) ) {
				$generated[ $match[1] ] = $match[2];
			}
		}
		$this->assertGreaterThan( 50, count( $generated ) );
		preg_match_all( '/^\| `([^`]+)` \| `([^`]+)` \|/m', (string) file_get_contents( $root . '/docs/EXTENSION-POINTS.md' ), $matches, PREG_SET_ORDER );
		$wrong = array();
		foreach ( $matches as $match ) {
			if ( isset( $generated[ $match[1] ] ) && $generated[ $match[1] ] !== $match[2] ) {
				$wrong[ $match[1] ] = $match[2] . ' (code: ' . $generated[ $match[1] ] . ')';
			}
		}
		$this->assertSame( array(), $wrong );
		$this->assertSame( 'src/License/LicenseLifecycle.php', $generated['wplc/cancellation_scheduled'] );
		$this->assertSame( 'src/Admin/Diagnostics.php', $generated['wplc/health_alert'] );
	}

	/** R-3.4 / R-3.9 of the suite spec: every action names the version since which it exists and whether it fires after the commit. */
	public function test_every_action_has_a_since_version_and_an_after_commit_entry(): void {
		$doc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/EXTENSION-POINTS.md' );
		$this->assertSame( 1, preg_match( '/## Actions\n\n\| Hook \| Where \| Since \| After commit \| Summary \|\n\| --- [^\n]*\n((?:\|[^\n]*\n)+)/', $doc, $table ) );
		$rows = array();
		foreach ( explode( "\n", trim( $table[1] ) ) as $row ) {
			$this->assertSame( 1, preg_match( '/^\| `([^`]+)` \| `[^`]+` \| (\d+\.\d+\.\d+) \| (yes|–) \| /u', $row, $match ), 'Row without since/after-commit: ' . $row );
			$rows[ $match[1] ] = $match[3];
		}
		$this->assertGreaterThan( 40, count( $rows ) );
		foreach ( array( 'wplc/license_issued_followup', 'wplc/license_status_changed', 'wplc/license_plan_changed', 'wplc/activation_created', 'wplc/activation_removed', 'wplc/site_limit_reached', 'wplc/release_published', 'wplc/release_withdrawn' ) as $action ) {
			$this->assertSame( 'yes', $rows[ $action ] ?? null, $action . ' is promised after commit.' );
		}
	}
}
