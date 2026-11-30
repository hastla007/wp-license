<?php
/**
 * Customer account: the setting "Show the license key only on request" (UEB-12, part 4).
 *
 * @package WPLC
 */

use WPLC\Account\CustomerPortal;
use WPLC\Admin\Settings;

require_once __DIR__ . '/helpers/PortalTestCase.php';

final class AccountKeyOnRequestIntegrationTest extends WPLC_Portal_TestCase {

	/**
	 * Customer.
	 *
	 * @var int
	 */
	private $customer;

	public function set_up(): void {
		parent::set_up();
		$this->customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->forget_requests();
	}

	public function tear_down(): void {
		$this->forget_requests();
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * A request ends, and with it what the customer asked for.
	 *
	 * @return void
	 */
	private function forget_requests(): void {
		$revealed = new ReflectionProperty( CustomerPortal::class, 'revealed' );
		$revealed->setAccessible( true );
		$revealed->setValue( null, array() );
	}

	public function test_by_default_the_page_shows_the_key_as_before(): void {
		$license = $this->seed_license( array( 'customer_id' => $this->customer ) );

		$this->assertFalse( CustomerPortal::key_on_request() );
		$html = $this->render_portal( $this->customer );
		$this->assertStringContainsString( 'value="' . $license['key'] . '"', $html );
		$this->assertStringNotContainsString( 'wplc_show_key', $html );
	}

	public function test_with_the_setting_the_key_is_sent_only_for_the_license_the_customer_asked_for(): void {
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1 ) );
		$first  = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$second = $this->seed_license( array( 'customer_id' => $this->customer ) );

		$html = $this->render_portal( $this->customer );
		$this->assertStringNotContainsString( $first['key'], $html );
		$this->assertStringNotContainsString( $second['key'], $html );
		$this->assertStringContainsString( 'Hidden. Press the button to show it.', $html );
		$this->assertStringNotContainsString( 'Currently unavailable', $html );
		$this->assertSame( 2, substr_count( $html, 'value="wplc_show_key"' ) );

		// The form of the first license, posted like a browser does: no redirect, the page itself answers.
		$form = $this->find_form( $html, array( 'value="wplc_show_key"', 'name="license_id" value="' . $first['id'] . '"' ) );
		$this->assertNotSame( '', $form );
		$this->assertStringContainsString( 'Show license key', $form );
		$result = $this->front_post( $this->form_fields( $form ) );
		$this->assertSame( 'returned', $result['outcome'] );

		$html = $this->render_portal( $this->customer );
		$this->assertStringContainsString( 'value="' . $first['key'] . '"', $html );
		$this->assertStringContainsString( 'data-wplc-copy="wplc-key-' . $first['id'] . '"', $html, 'The shown key has its copy button.' );
		$this->assertStringNotContainsString( $second['key'], $html, 'Only the license that was asked for.' );
		$this->assertSame( 1, substr_count( $html, 'value="wplc_show_key"' ) );

		// The next request starts hidden again.
		$this->forget_requests();
		$this->assertStringNotContainsString( $first['key'], $this->render_portal( $this->customer ) );
	}

	public function test_a_key_is_not_handed_out_without_a_valid_form_token_or_for_a_license_of_someone_else(): void {
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1 ) );
		$license  = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$stranger = self::factory()->user->create( array( 'role' => 'customer' ) );
		$fields   = array(
			'wplc_portal' => '1',
			'action'      => 'wplc_show_key',
			'license_id'  => $license['id'],
		);

		// Wrong token.
		wp_set_current_user( $this->customer );
		$result = $this->front_post( array_merge( $fields, array( '_wpnonce' => 'nope' ) ) );
		$this->assertRedirectWithNotice( 'session_expired', $result );
		$this->assertStringNotContainsString( $license['key'], $this->render_portal( $this->customer ) );

		// Another customer with a token of their own for this license ID.
		wp_set_current_user( $stranger );
		$result = $this->front_post( array_merge( $fields, array( '_wpnonce' => wp_create_nonce( 'wplc_show_key_' . $license['id'] ) ) ) );
		$this->assertRedirectWithNotice( 'license_not_found', $result );
		$this->assertStringNotContainsString( $license['key'], $this->render_portal( $stranger ) );
		$this->assertStringNotContainsString( $license['key'], $this->render_portal( $this->customer ) );

		// Signed out.
		wp_set_current_user( 0 );
		$result = $this->front_post( array_merge( $fields, array( '_wpnonce' => 'x' ) ) );
		$this->assertRedirectWithNotice( 'login_required', $result );
	}

	public function test_a_co_user_may_ask_for_the_key_of_a_shared_license(): void {
		global $wpdb;

		update_option( Settings::OPTION, array( 'account_key_on_request' => 1 ) );
		$license = $this->seed_license( array( 'customer_id' => $this->customer ) );
		$member  = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->assertFalse( CustomerPortal::reveal_key( (int) $license['id'] ), 'Nobody is signed in.' );
		wp_set_current_user( $member );
		$this->assertFalse( CustomerPortal::reveal_key( (int) $license['id'] ) );

		$wpdb->insert(
			$this->tables()['license_members'],
			array(
				'license_id' => (int) $license['id'],
				'kind'       => 'member',
				'user_id'    => $member,
				'email'      => get_userdata( $member )->user_email,
				'status'     => 'active',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->assertSame( '', (string) $wpdb->last_error );

		$html = $this->render_portal( $member );
		$this->assertStringNotContainsString( $license['key'], $html );
		$form = $this->find_form( $html, array( 'value="wplc_show_key"' ) );
		$this->assertNotSame( '', $form );
		$this->assertSame( 'returned', $this->front_post( $this->form_fields( $form ) )['outcome'] );
		$this->assertStringContainsString( 'value="' . $license['key'] . '"', $this->render_portal( $member ) );
	}

	public function test_the_form_posts_to_the_page_the_license_is_listed_on(): void {
		update_option( Settings::OPTION, array( 'account_key_on_request' => 1, 'account_licenses_per_page' => 1 ) );
		$older = $this->seed_license( array( 'customer_id' => $this->customer, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		$this->seed_license( array( 'customer_id' => $this->customer ) );

		wp_set_current_user( $this->customer );
		ob_start();
		CustomerPortal::render( '2' );
		$html = (string) ob_get_clean();

		$form = $this->find_form( $html, array( 'value="wplc_show_key"' ) );
		$this->assertStringContainsString( 'name="license_id" value="' . $older['id'] . '"', $form );
		$this->assertStringContainsString( 'action="' . esc_url( CustomerPortal::account_url( 2 ) ) . '"', $form, 'The answer is page 2 itself.' );

		// Other forms of the page keep their target.
		$this->assertSame( CustomerPortal::account_url(), CustomerPortal::form_url() );
	}
}
