<?php
/**
 * Transport client against a fake license server that signs like the real one.
 *
 * Every test names the task it belongs to (docs/TODO.md).
 *
 * @package WPLC
 */

use PHPUnit\Framework\TestCase;
use WPLC\Client\LicenseClient;
use WPLC\Client\Messages;

require_once __DIR__ . '/client-test-kit.php';

final class LicenseClientTest extends TestCase {

	private const KEY = 'WPLC-AAAA-BBBB-CCCC-DDDD';

	/** @var WPLC_Client_Test_Kit */
	private $kit;

	protected function setUp(): void {
		$this->kit = new WPLC_Client_Test_Kit();
	}

	/** @return array<int,string> */
	private function routes(): array {
		return array_map(
			static function ( array $request ): string {
				return $request['method'] . ' ' . $request['route'];
			},
			$this->kit->server->requests
		);
	}

	private function activated(): LicenseClient {
		$client = $this->kit->client();
		$this->assertIsArray( $client->activate( self::KEY ) );
		$this->kit->server->requests = array();

		return $client;
	}

	// ------------------------------------------------------------------
	// T-134, A-30, A-31, B-158, B-159: signature verification.
	// ------------------------------------------------------------------

	public function test_t134_documented_test_vector_of_the_server_signature_verifies(): void {
		// docs/API-V1.md, "Test vectors".
		$payload  = '{"data":{"license_status":"active"},"nonce":"0123456789abcdef"}';
		$envelope = array(
			'payload'                   => $payload,
			'payload_signature'         => hash_hmac( 'sha256', $payload, 'secret' ),
			'payload_signature_ed25519' => '7JE5lIc5ZSbbYP1HFGvM1+wM5pnjhI/yZTaZUlmhgd+JcmXTzNi8hWvj7wTqDEjBfaDYlMyON3tB4A1ey3reBg==',
		);
		$keys     = array( 'iojj3XQJ8ZX9UtstPLpdcspnCb8dlBIb83SIAbQPb1w=' );

		$this->assertSame(
			array( 'license_status' => 'active' ),
			LicenseClient::verified_data( $envelope, 'secret', '0123456789abcdef', $keys, 'A1B2C3D4-0000-4000-8000-000000000001' )
		);
		$this->assertSame( 'wplc_server_signature_invalid', LicenseClient::verified_data( $envelope, 'secret', '0123456789abcdef', $keys, 'a1b2c3d4-0000-4000-8000-000000000002' ), 'The signature is bound to the installation.' );
	}

	public function test_t134_good_tampered_wrong_key_and_missing_signature(): void {
		$server  = $this->kit->server;
		$request = array(
			'headers' => array(
				'x-wplc-installation-id' => 'a1b2c3d4-0000-4000-8000-000000000001',
				'x-wplc-nonce'           => 'nonce-0001',
			),
			'body'    => array(),
		);
		$server->secrets['a1b2c3d4-0000-4000-8000-000000000001'] = 'installation-secret';
		$data     = $server->entitlement();
		$envelope = $server->envelope( $request, $data );
		$verify   = static function ( array $envelope, array $keys ) {
			return LicenseClient::verified_data( $envelope, 'installation-secret', 'nonce-0001', $keys, 'a1b2c3d4-0000-4000-8000-000000000001' );
		};
		$pinned   = array( $server->public_key );
		$other    = new WPLC_Test_Server( str_repeat( "\x09", 32 ) );

		// Good.
		$this->assertSame( 'active', $verify( $envelope, $pinned )['license_status'] );

		// Tampered payload: the HMAC can be recomputed by anyone who knows the installation secret, the server signature cannot.
		$tampered                      = $envelope;
		$tampered['payload']           = str_replace( '"site_limit":1', '"site_limit":99', $envelope['payload'] );
		$tampered['payload_signature'] = hash_hmac( 'sha256', $tampered['payload'], 'installation-secret' );
		$this->assertSame( 'wplc_server_signature_invalid', $verify( $tampered, $pinned ) );
		$tampered['payload_signature'] = $envelope['payload_signature'];
		$this->assertSame( 'wplc_signature_invalid', $verify( $tampered, $pinned ) );

		// Wrong key: signed by another server.
		$this->assertSame( 'wplc_server_signature_invalid', $verify( $envelope, array( $other->public_key ) ) );
		$this->assertSame( 'wplc_server_signature_invalid', $verify( $server->envelope( $request, $data, array( 'secret_key' => $other->secret_key ) ), $pinned ) );

		// Missing: stripping the server signature, or the whole payload, is a downgrade (B-158).
		$this->assertSame( 'wplc_server_signature_invalid', $verify( $server->envelope( $request, $data, array( 'strip' => array( 'payload_signature_ed25519' ) ) ), $pinned ) );
		$this->assertSame( 'wplc_signature_invalid', $verify( $server->envelope( $request, $data, array( 'strip' => array( 'payload', 'payload_signature', 'payload_signature_ed25519' ) ) ), $pinned ), 'The legacy members data + signature are never accepted.' );
		$this->assertSame( 'wplc_signature_invalid', $verify( $server->envelope( $request, $data, array( 'strip' => array( 'payload_signature' ) ) ), $pinned ) );

		// B-159: only the payload counts; a changed top-level `data` changes nothing.
		$changed                       = $envelope;
		$changed['data']['site_limit'] = 99;
		$this->assertSame( 1, $verify( $changed, $pinned )['site_limit'] );

		// A-30: an answer recorded for another request is refused.
		$this->assertSame( 'wplc_nonce_mismatch', LicenseClient::verified_data( $envelope, 'installation-secret', 'nonce-0002', $pinned, 'a1b2c3d4-0000-4000-8000-000000000001' ) );

		// A-31: several pinned keys allow a rotation; a malformed pinned key never switches the check off.
		$this->assertSame( 'active', $verify( $envelope, array( $other->public_key, $server->public_key ) )['license_status'] );
		$this->assertSame( 'wplc_server_signature_invalid', $verify( $envelope, array( 'not-a-key' ) ) );
	}

	public function test_t134_client_rejects_an_unsigned_or_foreign_answer_and_stores_nothing(): void {
		$other  = new WPLC_Test_Server( str_repeat( "\x09", 32 ) );
		$server = $this->kit->server;

		$server->queue[] = $server->signed( $server->entitlement(), array( 'secret_key' => $other->secret_key ) );
		$result          = $this->kit->client()->activate( self::KEY );
		$this->assertSame( 'wplc_server_signature_invalid', $result->get_error_code() );
		$this->assertFalse( $this->kit->client()->is_activated() );

		$server->queue[] = $server->signed( $server->entitlement(), array( 'strip' => array( 'payload_signature_ed25519' ) ) );
		$this->assertSame( 'wplc_server_signature_invalid', $this->kit->client()->activate( self::KEY )->get_error_code() );

		// A client whose pinned key list is unusable is not configured; it does not fall back to "no check".
		$broken = $this->kit->client( array( 'public_keys' => array( 'AAAA' ) ) );
		$this->assertFalse( $broken->is_configured() );
		$this->assertSame( 'wplc_configuration_invalid', $broken->activate( self::KEY )->get_error_code() );
	}

	public function test_b15_server_address_must_be_https_without_credentials(): void {
		foreach ( array( 'http://license.example', 'https://user:pw@license.example', 'https://license.example/?x=1', 'ftp://license.example', '' ) as $url ) {
			$this->assertFalse( $this->kit->client( array(), $url )->is_configured(), $url );
		}
		$this->assertTrue( $this->kit->client( array(), 'https://license.example/' )->is_configured() );
		$this->assertTrue( $this->kit->client( array( 'allow_insecure' => true ), 'http://localhost:8080' )->is_configured() );
		$this->assertSame( 'license.example', $this->kit->client()->server_host() );
	}

	// ------------------------------------------------------------------
	// Activation: B-71, B-72, B-73, B-163, B-170.
	// ------------------------------------------------------------------

	public function test_b73_activation_stores_site_and_environment_and_exposes_the_state(): void {
		$client = $this->kit->client();
		$this->assertFalse( $client->is_activated() );
		$this->assertSame( '', $client->installation_id() );

		$data = $client->activate( ' wplc-aaaa-bbbb-cccc-dddd ' );

		$this->assertIsArray( $data );
		$this->assertSame( array( 'POST /wplc/v1/activations' ), $this->routes() );
		$body = $this->kit->server->requests[0]['body'];
		$this->assertSame( self::KEY, $body['license_key'] );
		$this->assertSame( 'test-addon', $body['product_key'] );
		$this->assertSame( 'https://shop.example', $body['site_url'] );
		$this->assertSame( 'production', $body['environment'] );
		$this->assertSame( '1.0.0', $body['product_version'] );
		$this->assertSame( PHP_VERSION, $body['php_version'] );
		$this->assertArrayNotHasKey( 'staging_parent_installation_id', $body );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $body['installation_id'] );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9._~+\/=-]{32,128}$/', $body['installation_secret'] );

		$stored = $this->kit->credentials();
		$this->assertSame( $body['installation_id'], $stored['installation_id'] );
		$this->assertSame( 'https://shop.example', $stored['site_url'] );
		$this->assertSame( 'production', $stored['environment'] );
		$this->assertSame( hash( 'sha256', self::KEY ), $stored['license_key_hash'] );
		$this->assertArrayNotHasKey( 'signed_payload', $stored, 'B-158: the downgrade flag is gone.' );
		$this->assertStringNotContainsString( self::KEY, (string) json_encode( $this->kit->store->data ), 'The license key is not stored.' );

		$this->assertTrue( $client->is_activated() );
		$this->assertSame( $body['installation_id'], $client->installation_id() );
		$this->assertSame( 'production', $client->environment() );
		$this->assertArrayHasKey( 'payload_signature_ed25519', $client->last_envelope() );
		$this->assertArrayNotHasKey( 'test_addon_license_pending', $this->kit->store->data );
	}

	public function test_working_credentials_are_reused_instead_of_a_second_activation(): void {
		$client = $this->activated();

		$this->assertIsArray( $client->activate( self::KEY ) );

		$this->assertSame( array( 'POST /wplc/v1/entitlements/check' ), $this->routes() );
	}

	public function test_b71_a_failed_precheck_never_creates_a_new_installation(): void {
		$client = $this->activated();
		$before = $this->kit->credentials();
		$server = $this->kit->server;

		foreach ( array( new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ), WPLC_Test_Server::error( 500, 'activation_failed' ), WPLC_Test_Server::error( 429, 'rate_limited' ), WPLC_Test_Server::json( 503, '<html>Checking your browser</html>', array( 'content-type' => 'text/html' ) ) ) as $answer ) {
			$server->requests = array();
			$server->queue    = array( $answer );
			$result           = $client->activate( self::KEY );
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( array( 'POST /wplc/v1/entitlements/check' ), $this->routes(), $result->get_error_code() );
			$this->assertSame( $before, $this->kit->credentials() );
		}
	}

	/**
	 * @dataProvider data_unknown_installation
	 *
	 * @param string $code Error code of the pre-check.
	 */
	public function test_b71_only_an_unknown_installation_is_activated_again( string $code ): void {
		$client = $this->activated();
		$before = $this->kit->credentials();

		$this->kit->server->queue[] = WPLC_Test_Server::error( 401, $code );
		$data                       = $client->activate( self::KEY );

		$this->assertIsArray( $data );
		$this->assertSame( array( 'POST /wplc/v1/entitlements/check', 'POST /wplc/v1/activations' ), $this->routes() );
		$this->assertNotSame( $before['installation_id'], $this->kit->credentials()['installation_id'] );
	}

	/** @return array<string,array{0:string}> */
	public function data_unknown_installation(): array {
		return array(
			'activation_not_found'        => array( 'activation_not_found' ),
			'installation_secret_invalid' => array( 'installation_secret_invalid' ),
		);
	}

	public function test_b71_pending_installation_is_stored_before_the_request_and_reused_after_a_lost_answer(): void {
		$client = $this->kit->client();
		$server = $this->kit->server;
		$store  = $this->kit->store;

		// The answer of the first attempt is lost: the server may have created the activation.
		$server->queue[] = static function () use ( $store ) {
			PHPUnit\Framework\Assert::assertArrayHasKey( 'test_addon_license_pending', $store->data, 'Stored before the request is sent.' );
			return new WP_Error( 'http_request_failed', 'Connection reset' );
		};
		$first           = $client->activate( self::KEY );
		$this->assertSame( 'wplc_connection_failed', $first->get_error_code() );
		$this->assertFalse( $client->is_activated() );
		$pending = $store->data['test_addon_license_pending'];

		// A corrupt answer keeps the pending installation as well.
		$server->queue[] = WPLC_Test_Server::json( 200, '{"oops":true}' );
		$this->assertSame( 'wplc_signature_invalid', $client->activate( self::KEY )->get_error_code() );

		$this->assertIsArray( $client->activate( self::KEY ) );
		$bodies = array_column( $server->requests, 'body' );
		$this->assertCount( 3, $bodies );
		$this->assertSame( array( $pending['installation_id'] ), array_values( array_unique( array_column( $bodies, 'installation_id' ) ) ), 'Every attempt repeats the same installation ID.' );
		$this->assertSame( array( $pending['installation_secret'] ), array_values( array_unique( array_column( $bodies, 'installation_secret' ) ) ) );
		$this->assertSame( $pending['installation_id'], $client->installation_id() );
		$this->assertArrayNotHasKey( 'test_addon_license_pending', $store->data );
	}

	public function test_b71_pending_installation_is_not_reused_for_another_key_and_not_sent_when_it_cannot_be_stored(): void {
		$client                     = $this->kit->client();
		$this->kit->server->queue[] = new WP_Error( 'http_request_failed', 'timeout' );
		$client->activate( self::KEY );
		$this->kit->server->queue[] = new WP_Error( 'http_request_failed', 'timeout' );
		$client->activate( 'WPLC-OTHER-KEY' );
		$ids = array_column( array_column( $this->kit->server->requests, 'body' ), 'installation_id' );
		$this->assertNotSame( $ids[0], $ids[1] );

		$fresh              = new WPLC_Client_Test_Kit();
		$fresh->store->fail = true;
		$this->assertSame( 'wplc_credentials_not_saved', $fresh->client()->activate( self::KEY )->get_error_code() );
		$this->assertSame( array(), $fresh->server->requests, 'No activation is requested when its credentials could not be kept.' );
	}

	public function test_b72_refusals_keep_their_code_and_data_and_show_the_clients_own_text(): void {
		$client = $this->kit->client();
		$cases  = array(
			array( 409, 'site_limit', array( 'site_limit' => 1, 'site_count' => 1 ) ),
			array( 409, 'development_limit', array( 'development_limit' => 5, 'development_count' => 5 ) ),
			array( 409, 'staging_site_invalid', array() ),
			array( 403, 'license_expired', array( 'license_status' => 'expired' ) ),
			array( 403, 'license_suspended', array( 'license_status' => 'suspended' ) ),
			array( 403, 'license_revoked', array( 'license_status' => 'revoked' ) ),
			array( 403, 'license_inactive', array( 'license_status' => 'pending' ) ),
			array( 400, 'invalid_activation', array( 'fields' => array( 'environment' ) ) ),
			array( 401, 'invalid_key', array() ),
		);
		foreach ( $cases as $case ) {
			$this->kit->server->queue = array( WPLC_Test_Server::error( $case[0], $case[1], $case[2] ) );
			$result                   = $client->activate( self::KEY );
			$this->assertSame( $case[1], $result->get_error_code() );
			$data = $result->get_error_data();
			$this->assertSame( $case[0], $data['status'] );
			foreach ( $case[2] as $key => $value ) {
				$this->assertSame( $value, $data[ $key ], $case[1] . '.' . $key );
			}
			// B-23: the English log text of the server is not what the customer reads.
			$this->assertSame( 'Server text for ' . $case[1] . '.', $data['server_message'] );
			$this->assertStringNotContainsString( 'Server text', $result->get_error_message() );
			$this->assertNotSame( '', $result->get_error_message() );
			$this->assertArrayNotHasKey( 'test_addon_license_pending', $this->kit->store->data, 'A definite refusal ends the pending installation.' );
			$this->assertFalse( $client->is_activated() );
		}
	}

	public function test_a_used_up_installation_id_is_replaced_once(): void {
		$client                     = $this->kit->client();
		$this->kit->server->queue[] = WPLC_Test_Server::error( 409, 'activation_deactivated' );

		$this->assertIsArray( $client->activate( self::KEY ) );

		$ids = array_column( array_column( $this->kit->server->requests, 'body' ), 'installation_id' );
		$this->assertCount( 2, $ids );
		$this->assertNotSame( $ids[0], $ids[1] );
		$this->assertSame( $ids[1], $client->installation_id() );
	}

	public function test_b163_another_key_releases_the_old_activation_first(): void {
		$client = $this->activated();
		$old    = $this->kit->credentials();

		$this->assertIsArray( $client->activate( 'WPLC-NEW-KEY' ) );

		$this->assertSame( array( 'DELETE /wplc/v1/activations/41', 'POST /wplc/v1/activations' ), $this->routes() );
		$this->assertSame( $old['installation_id'], $this->kit->server->requests[0]['headers']['x-wplc-installation-id'] );
		$this->assertSame( hash( 'sha256', 'WPLC-NEW-KEY' ), $this->kit->credentials()['license_key_hash'] );
	}

	/** Security audit of 14 Nov 2026 (SA-13), library 2.3.0: stored credentials without a key hash match no key. */
	public function test_credentials_without_a_key_hash_do_not_count_as_this_key(): void {
		$client      = $this->activated();
		$stored      = $this->kit->store->data['test_addon_license'];
		$credentials = is_array( $stored ) ? $stored : array();
		$this->assertNotSame( '', (string) ( $credentials['license_key_hash'] ?? '' ) );
		unset( $credentials['license_key_hash'] );
		$this->kit->store->data['test_addon_license'] = $credentials;

		$this->assertIsArray( $this->kit->client()->activate( 'WPLC-ANOTHER-KEY' ) );

		$this->assertContains( 'POST /wplc/v1/activations', $this->routes(), 'The entered key is activated instead of answering "already active".' );
		$this->assertSame( hash( 'sha256', 'WPLC-ANOTHER-KEY' ), $this->kit->credentials()['license_key_hash'] );
	}

	/**
	 * Own texts of a product, as a static method.
	 *
	 * @return array<string,string>
	 */
	public static function texts_from_a_method(): array {
		return array( 'ui.title' => 'From a method' );
	}

	/** Library 2.3.0: a product replaces texts of the library with its own, as an array or through a callable. */
	public function test_own_texts_of_the_product_replace_texts_of_the_library(): void {
		$plain = new Messages( 'test-addon' );
		$own   = new Messages( 'test-addon', array( 'ui.access_until' => 'Updates until', 'notice.expired' => '' ) );
		$this->assertSame( 'Updates until', $own->get( 'ui.access_until' ) );
		$this->assertSame( $plain->get( 'notice.expired' ), $own->get( 'notice.expired' ), 'An empty text does not replace anything.' );
		$this->assertSame( $plain->get( 'ui.title' ), $own->get( 'ui.title' ) );
		$this->assertSame( '', $own->get( 'no.such.code' ) );

		$calls  = 0;
		$lazy   = new Messages(
			'test-addon',
			static function () use ( &$calls ): array {
				++$calls;
				return array( 'error.wplc_connection_failed' => 'The plugin keeps working.' );
			}
		);
		$this->assertSame( 0, $calls, 'Nothing is built before a text is needed.' );
		$this->assertSame( 'The plugin keeps working.', $lazy->error( 'wplc_connection_failed' ) );

		$this->assertSame( 'From a method', ( new Messages( 'test-addon', array( self::class, 'texts_from_a_method' ) ) )->get( 'ui.title' ), 'A callable given as class and method.' );

		$client = $this->kit->client( array( 'texts' => array( 'ui.title' => 'Update license' ) ) );
		$this->assertSame( 'Update license', $client->messages()->get( 'ui.title' ) );
		$manager = $this->kit->manager( array( 'texts' => array( 'ui.title' => 'Update license' ) ) );
		$this->assertSame( 'Update license', $manager->client()->messages()->get( 'ui.title' ) );
	}

	public function test_a102_data_of_another_product_is_rejected(): void {
		$server          = $this->kit->server;
		$server->queue[] = $server->signed( $server->entitlement( array( 'product_key' => 'other-addon' ) ) );
		$this->assertSame( 'wplc_product_mismatch', $this->kit->client()->activate( self::KEY )->get_error_code() );
		$this->assertFalse( $this->kit->client()->is_activated() );

		$client          = $this->activated();
		$server->queue[] = $server->signed( $server->entitlement( array( 'product_key' => 'other-addon' ) ) );
		$this->assertSame( 'wplc_product_mismatch', $client->check_entitlements()->get_error_code() );
		$this->assertTrue( $client->is_activated() );
	}

	/**
	 * Add-on audit 16 Nov 2026, item 7 (captain-pro docs/AUDIT-LIZENZ-PRS.md): a signed answer without
	 * `product_key` is refused; only the signed "deactivated" answer, which grants nothing, may omit it.
	 */
	public function test_audit16_signed_answers_without_product_key_are_refused(): void {
		$server  = $this->kit->server;
		$without = static function ( array $data ): array {
			unset( $data['product_key'] );
			return $data;
		};

		$server->queue[] = $server->signed( $without( $server->entitlement() ) );
		$this->assertSame( 'wplc_response_invalid', $this->kit->client()->activate( self::KEY )->get_error_code() );
		$this->assertFalse( $this->kit->client()->is_activated(), 'Nothing is stored for an activation answer without product key.' );
		$server->queue[] = $server->signed( $server->entitlement( array( 'product_key' => '' ) ) );
		$this->assertSame( 'wplc_response_invalid', $this->kit->client()->activate( self::KEY )->get_error_code() );
		$this->assertFalse( $this->kit->client()->is_activated() );

		$client          = $this->activated();
		$server->queue[] = $server->signed( $without( $server->entitlement() ) );
		$this->assertSame( 'wplc_response_invalid', $client->check_entitlements()->get_error_code() );
		$this->assertTrue( $client->is_activated(), 'An unusable answer takes nothing away.' );

		$server->queue[] = static function ( array $request ) use ( $server ) {
			return WPLC_Test_Server::json( 200, $server->envelope( $request, array( 'update_available' => true, 'version' => '9.0.0', 'license_active' => true ) ) );
		};
		$this->assertSame( 'wplc_response_invalid', $client->check_update()->get_error_code() );
		$server->queue[] = static function ( array $request ) use ( $server ) {
			return WPLC_Test_Server::json( 200, $server->envelope( $request, array( 'update_available' => false, 'product_key' => 'other-addon', 'license_active' => true ) ) );
		};
		$this->assertSame( 'wplc_product_mismatch', $client->check_update()->get_error_code() );
		$this->assertIsArray( $client->check_update(), 'The answer of the server names the product.' );

		// The signed "deactivated" of a released installation (Authenticator::deactivated_data()) names no product.
		$server->queue[] = $server->signed( $without( $server->entitlement( array( 'activation_status' => 'deactivated', 'license_status' => 'deactivated', 'access' => false, 'entitlements' => array() ) ) ) );
		$data            = $client->check_entitlements();
		$this->assertIsArray( $data );
		$this->assertSame( 'deactivated', $data['activation_status'] );
		$this->assertFalse( $client->is_activated() );

		// A stored snapshot without product key grants nothing either.
		$client  = $this->activated();
		$request = array( 'headers' => array( 'x-wplc-installation-id' => $client->installation_id() ), 'body' => array() );
		$this->assertIsArray( $client->verified_snapshot_data( $server->envelope( $request, $server->entitlement() ) ) );
		$this->assertSame( 'wplc_response_invalid', $client->verified_snapshot_data( $server->envelope( $request, $without( $server->entitlement() ) ) ) );
		$this->assertSame( 'wplc_product_mismatch', $client->verified_snapshot_data( $server->envelope( $request, $server->entitlement( array( 'product_key' => 'other-addon' ) ) ) ) );
	}

	/**
	 * Add-on audit 16 Nov 2026, item 8: the activation ID must be a positive integer before anything is stored.
	 *
	 * @dataProvider data_activation_ids
	 *
	 * @param mixed $id       Activation ID of the signed answer.
	 * @param int   $expected Stored ID; 0 when the answer is refused.
	 */
	public function test_audit16_the_activation_id_must_be_a_positive_integer( $id, int $expected ): void {
		$server          = $this->kit->server;
		$server->queue[] = $server->signed( $server->entitlement( array( 'activation_id' => $id ) ) );
		$client          = $this->kit->client();

		$result = $client->activate( self::KEY );

		if ( 0 === $expected ) {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'wplc_response_invalid', $result->get_error_code() );
			$this->assertFalse( $client->is_activated() );
			$this->assertArrayNotHasKey( 'test_addon_license', $this->kit->store->data, 'No credentials are stored.' );
			$this->assertArrayHasKey( 'test_addon_license_pending', $this->kit->store->data, 'The pending installation stays for the next attempt.' );
		} else {
			$this->assertIsArray( $result );
			$this->assertSame( $expected, $this->kit->credentials()['activation_id'] );
		}
	}

	/** @return array<string,array{0:mixed,1:int}> */
	public function data_activation_ids(): array {
		return array(
			'negative'        => array( -5, 0 ),
			'zero'            => array( 0, 0 ),
			'text'            => array( 'abc', 0 ),
			'leading zero'    => array( '07', 0 ),
			'number and text' => array( '12abc', 0 ),
			'float'           => array( 1.5, 0 ),
			'boolean'         => array( true, 0 ),
			'missing'         => array( null, 0 ),
			'integer'         => array( 42, 42 ),
			'decimal string'  => array( '43', 43 ),
		);
	}

	/**
	 * Add-on audit 16 Nov 2026, item 10: forget() and deactivate() report credentials that could not be removed.
	 */
	public function test_audit16_credentials_that_cannot_be_removed_are_reported(): void {
		$client                       = $this->activated();
		$this->kit->store->fail_delete = true;

		$this->assertFalse( $client->forget() );
		$result = $client->deactivate();

		$this->assertInstanceOf( WP_Error::class, $result, 'No success while the credentials are still stored.' );
		$this->assertSame( 'wplc_credentials_not_removed', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['released'], 'The server released the activation.' );
		$this->assertNotSame( '', $result->get_error_message() );
		$this->assertSame( array( 'DELETE /wplc/v1/activations/41' ), $this->routes() );
		$this->assertTrue( $client->is_activated() );

		// A copy of the site: nothing is sent, and nothing was released.
		$this->kit->store->site = 'https://copy.example';
		$copy                   = $client->deactivate();
		$this->assertSame( 'wplc_credentials_not_removed', $copy->get_error_code() );
		$this->assertFalse( $copy->get_error_data()['released'] );

		$this->kit->store->fail_delete = false;
		$this->assertTrue( $client->forget() );
		$this->assertFalse( $client->is_activated() );
		$this->assertTrue( $client->forget(), 'Nothing stored is also "removed".' );
	}

	// ------------------------------------------------------------------
	// Signed requests: A-34, A-108, A-109, B-18, B-52, B-70.
	// ------------------------------------------------------------------

	public function test_a34_check_and_delete_send_the_site_address_and_are_signed(): void {
		$client = $this->activated();
		$stored = $this->kit->credentials();

		$this->assertIsArray( $client->check_entitlements() );
		$check = $this->kit->server->requests[0];
		$this->assertSame( 'https://shop.example', $check['body']['site_url'] );
		$this->assertSame( PHP_VERSION, $check['body']['php_version'] );
		$this->assertSame( '1.0.0', $check['body']['product_version'] );
		$canonical = implode( "\n", array( 'POST', '/wplc/v1/entitlements/check', $check['headers']['x-wplc-timestamp'], $check['headers']['x-wplc-nonce'], hash( 'sha256', $check['raw'] ) ) );
		$this->assertSame( hash_hmac( 'sha256', $canonical, $stored['installation_secret'] ), $check['headers']['x-wplc-signature'] );
		$this->assertSame( (string) $this->kit->now, $check['headers']['x-wplc-timestamp'] );

		$result = $client->deactivate();
		$this->assertSame( 'deactivated', $result['status'] );
		$delete = $this->kit->server->requests[1];
		$this->assertSame( 'DELETE', $delete['method'] );
		$this->assertSame( array( 'site_url' => 'https://shop.example' ), $delete['body'] );
		$this->assertFalse( $client->is_activated() );
	}

	public function test_b52_periodic_update_check_asks_for_no_download(): void {
		$client = $this->activated();

		$client->check_update();
		$client->check_update( true, array( 'channel' => 'beta', 'core_version' => '2.1.0', 'ignored' => 'x' ) );

		$periodic = $this->kit->server->requests[0];
		$download = $this->kit->server->requests[1];
		$this->assertFalse( $periodic['body']['download'] );
		$this->assertSame( 'test-addon', $periodic['body']['product_key'] );
		$this->assertSame( '1.0.0', $periodic['body']['current_version'] );
		$this->assertSame( PHP_VERSION, $periodic['body']['php_version'] );
		$this->assertArrayNotHasKey( 'channel', $periodic['body'] );
		$this->assertTrue( $download['body']['download'] );
		$this->assertSame( 'beta', $download['body']['channel'] );
		$this->assertSame( '2.1.0', $download['body']['core_version'] );
		$this->assertArrayNotHasKey( 'ignored', $download['body'] );
		$this->assertSame( 15, $download['timeout'], 'More patience when a package is about to be downloaded.' );
		$this->assertSame( 5, $periodic['timeout'], 'A5/A-108: short timeout outside cron.' );
	}

	public function test_a108_timeout_is_configurable(): void {
		$client = $this->kit->client( array( 'timeout' => 2 ) );
		$client->activate( self::KEY );
		$this->assertSame( 2, $this->kit->server->requests[0]['timeout'] );
	}

	public function test_b18_html_of_a_firewall_has_its_own_error_code(): void {
		$client = $this->activated();
		$cases  = array(
			array( 403, '<!DOCTYPE html><html><title>Attention Required! | Cloudflare</title>', 'text/html; charset=UTF-8', 'wplc_blocked_by_firewall' ),
			array( 200, '<html><body>Please enable JavaScript</body></html>', 'text/html', 'wplc_blocked_by_firewall' ),
			array( 503, "\n <html>maintenance</html>", 'text/plain', 'wplc_blocked_by_firewall' ),
			array( 502, '', 'text/plain', 'wplc_http_error' ),
			array( 200, 'OK', 'text/plain', 'wplc_response_invalid' ),
		);
		foreach ( $cases as $case ) {
			$this->kit->server->queue = array( WPLC_Test_Server::json( $case[0], $case[1], array( 'content-type' => $case[2] ) ) );
			$result                   = $client->check_entitlements();
			$this->assertSame( $case[3], $result->get_error_code(), $case[1] );
			$this->assertSame( $case[0], $result->get_error_data()['status'] );
			$this->assertTrue( $client->is_activated() );
		}
	}

	public function test_b70_signed_refusal_is_verified_and_only_then_ends_the_activation(): void {
		$server = $this->kit->server;
		$signed = static function ( array $options = array() ) use ( $server ) {
			return static function ( array $request ) use ( $server, $options ) {
				$data = array(
					'activation_id'     => 41,
					'installation_id'   => '',
					'activation_status' => 'deactivated',
					'license_status'    => 'deactivated',
					'access'            => false,
					'entitlements'      => array(),
					'server_time'       => gmdate( 'Y-m-d H:i:s', $server->now ),
				);
				return WPLC_Test_Server::error( 403, 'activation_deactivated', array( 'signed' => $server->envelope( $request, $data, $options ) ) );
			};
		};
		$other  = new WPLC_Test_Server( str_repeat( "\x09", 32 ) );

		// Unsigned, signed by someone else, or recorded for another request: nothing is dropped.
		$client = $this->activated();
		foreach ( array( WPLC_Test_Server::error( 403, 'activation_deactivated' ), $signed( array( 'secret_key' => $other->secret_key ) ), $signed( array( 'nonce' => 'recorded-earlier' ) ), WPLC_Test_Server::error( 403, 'activation_deactivated', array( 'wplc_signed' => true, 'verified' => array( 'activation_status' => 'deactivated' ) ) ) ) as $answer ) {
			$server->queue = array( $answer );
			$result        = $client->check_update();
			$this->assertSame( 'activation_deactivated', $result->get_error_code() );
			$this->assertFalse( LicenseClient::is_signed_refusal( $result ) );
			$this->assertFalse( LicenseClient::needs_new_activation( $result ) );
			$this->assertTrue( $client->is_activated() );
		}

		$server->queue = array( $signed() );
		$result        = $client->check_update();
		$this->assertTrue( LicenseClient::is_signed_refusal( $result ) );
		$this->assertSame( 'deactivated', $result->get_error_data()['verified']['activation_status'] );
		$this->assertArrayNotHasKey( 'signed', $result->get_error_data() );
		$this->assertFalse( $client->is_activated(), 'The verified refusal removes the credentials.' );
	}

	public function test_b70_signed_deactivated_status_of_the_entitlement_check_removes_the_credentials(): void {
		$client                     = $this->activated();
		$server                     = $this->kit->server;
		$server->queue[]            = $server->signed( $server->entitlement( array( 'activation_status' => 'deactivated', 'license_status' => 'deactivated', 'access' => false, 'entitlements' => array() ) ) );

		$data = $client->check_entitlements();

		$this->assertSame( 'deactivated', $data['activation_status'] );
		$this->assertFalse( $client->is_activated() );
	}

	public function test_a109_wrong_local_clock_is_corrected_from_the_servers_answer(): void {
		$client          = $this->activated();
		$server          = $this->kit->server;
		$server->now     = $this->kit->now + 7200; // The customer server is two hours behind.
		$server->queue[] = WPLC_Test_Server::error( 401, 'request_expired', array( 'server_time' => $server->now ) );

		$this->assertIsArray( $client->check_entitlements() );

		$this->assertCount( 2, $server->requests );
		$this->assertSame( (string) $this->kit->now, $server->requests[0]['headers']['x-wplc-timestamp'] );
		$this->assertSame( (string) $server->now, $server->requests[1]['headers']['x-wplc-timestamp'] );
		$this->assertNotSame( $server->requests[0]['headers']['x-wplc-nonce'], $server->requests[1]['headers']['x-wplc-nonce'] );

		// The offset is remembered: the next request is right at once.
		$server->requests = array();
		$client->check_entitlements();
		$this->assertSame( (string) $server->now, $server->requests[0]['headers']['x-wplc-timestamp'] );

		// Still refused: reported as it is, no endless loop, no lost credentials.
		$server->requests = array();
		$server->queue    = array( WPLC_Test_Server::error( 401, 'request_expired', array( 'server_time' => $server->now ) ), WPLC_Test_Server::error( 401, 'request_expired', array( 'server_time' => $server->now ) ) );
		$this->assertSame( 'request_expired', $client->check_entitlements()->get_error_code() );
		$this->assertCount( 2, $server->requests );
		$this->assertTrue( $client->is_activated() );
	}

	public function test_a_replayed_nonce_is_retried_once_and_retry_after_is_passed_on(): void {
		$client                     = $this->activated();
		$this->kit->server->queue[] = WPLC_Test_Server::error( 409, 'request_replayed' );
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertCount( 2, $this->kit->server->requests );

		$this->kit->server->queue[] = WPLC_Test_Server::json( 429, array( 'code' => 'rate_limited', 'message' => 'x', 'data' => array( 'status' => 429 ) ), array( 'Retry-After' => '120' ) );
		$result                     = $client->check_entitlements();
		$this->assertSame( 'rate_limited', $result->get_error_code() );
		$this->assertSame( 120, $result->get_error_data()['retry_after'] );
	}

	public function test_b15_fallback_address_is_used_when_the_first_cannot_be_reached(): void {
		$client          = $this->kit->client( array( 'fallback_urls' => array( 'https://license-2.example', 'http://insecure.example' ) ) );
		$server          = $this->kit->server;
		$server->queue[] = new WP_Error( 'http_request_failed', 'Could not resolve host' );

		$this->assertIsArray( $client->activate( self::KEY ) );

		$this->assertSame( array( 'https://license.example/wp-json/wplc/v1/activations', 'https://license-2.example/wp-json/wplc/v1/activations' ), array_column( $server->requests, 'url' ) );

		// An HTTP answer, also an error, is an answer: no second address is asked.
		$server->requests = array();
		$server->queue    = array( WPLC_Test_Server::error( 500, 'activation_failed' ) );
		$client->check_entitlements();
		$this->assertCount( 1, $server->requests );

		// All addresses down.
		$server->requests = array();
		$server->queue    = array( new WP_Error( 'http_request_failed', 'down' ), new WP_Error( 'http_request_failed', 'down too' ) );
		$result           = $client->check_entitlements();
		$this->assertSame( 'wplc_connection_failed', $result->get_error_code() );
		$this->assertSame( 'down too', $result->get_error_data()['transport_message'] );
		$this->assertCount( 2, $server->requests, 'The insecure fallback is ignored.' );
	}

	/**
	 * B-15 (2.4.3): an address that answers, but not as the license API, hands over to the next one.
	 *
	 * @dataProvider provider_answers_of_something_else
	 * @param array<string,mixed> $foreign  Answer of the first address.
	 * @param string              $expected Error code when no address serves the API.
	 */
	public function test_b15_fallback_address_is_used_when_the_first_does_not_answer_as_the_api( array $foreign, string $expected ): void {
		$client          = $this->kit->client( array( 'fallback_urls' => array( 'https://license-2.example' ) ) );
		$server          = $this->kit->server;
		$server->queue[] = $foreign;

		$this->assertIsArray( $client->activate( self::KEY ) );
		$this->assertSame( array( 'https://license.example/wp-json/wplc/v1/activations', 'https://license-2.example/wp-json/wplc/v1/activations' ), array_column( $server->requests, 'url' ) );

		// Since 2.5.0 the address that answered is asked first: the first address is not asked again.
		$server->requests = array();
		$server->hosts    = array( 'license.example' => $foreign );
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'https://license-2.example/wp-json/wplc/v1/entitlements/check' ), array_column( $server->requests, 'url' ) );

		// Signed requests take the same way as the activation when nothing is remembered.
		unset( $this->kit->store->data['test_addon_license_route'] );
		$server->requests = array();
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'https://license.example/wp-json/wplc/v1/entitlements/check', 'https://license-2.example/wp-json/wplc/v1/entitlements/check' ), array_column( $server->requests, 'url' ) );

		// No address serves the API: the answer of the first configured one is reported, as without a fallback.
		$server->requests = array();
		$server->hosts    = array(
			'license.example'   => $foreign,
			'license-2.example' => WPLC_Test_Server::json( 502, '<html><body>Bad gateway</body></html>', array( 'content-type' => 'text/html' ) ),
		);
		$result           = $client->check_entitlements();
		$this->assertSame( $expected, $result->get_error_code() );
		$this->assertSame( $foreign['response']['code'], $result->get_error_data()['status'] );
		$this->assertCount( 2, $server->requests );

		// The first address is down and the second answers as something else: that answer is reported.
		$server->requests = array();
		$server->hosts    = array(
			'license.example'   => new WP_Error( 'http_request_failed', 'down' ),
			'license-2.example' => $foreign,
		);
		$this->assertSame( $expected, $client->check_entitlements()->get_error_code() );
		$this->assertCount( 2, $server->requests );

		// Without a further address nothing changes.
		$single                    = new WPLC_Client_Test_Kit();
		$only                      = $single->client();
		$single->server->queue[]   = $foreign;
		$this->assertSame( $expected, $only->activate( self::KEY )->get_error_code() );
		$this->assertCount( 1, $single->server->requests );
		$this->assertArrayNotHasKey( 'test_addon_license_route', $single->store->data );
	}

	/**
	 * Answers of a web server that is not the license API.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string}>
	 */
	public static function provider_answers_of_something_else(): array {
		return array(
			'redirect after a domain move'      => array( WPLC_Test_Server::json( 301, '', array( 'Location' => 'https://new-shop.example/wp-json/wplc/v1/activations' ) ), 'wplc_server_redirects' ),
			'page of another web server'        => array( WPLC_Test_Server::json( 404, '<!DOCTYPE html><html><body>Not found</body></html>', array( 'content-type' => 'text/html' ) ), 'wplc_blocked_by_firewall' ),
			'WordPress without the server'      => array( WPLC_Test_Server::error( 404, 'rest_no_route' ), 'rest_no_route' ),
			'success page that is not the API'  => array( WPLC_Test_Server::json( 200, '<html><body>Parked domain</body></html>', array( 'content-type' => 'text/html' ) ), 'wplc_blocked_by_firewall' ),
			'JSON that is not a signed envelope' => array( WPLC_Test_Server::json( 200, array( 'hello' => 'world' ) ), 'wplc_signature_invalid' ),
		);
	}

	public function test_b15_an_answer_of_the_api_is_final_also_when_it_is_an_error(): void {
		$client = $this->kit->client( array( 'fallback_urls' => array( 'https://license-2.example' ) ) );
		$server = $this->kit->server;
		$this->assertIsArray( $client->activate( self::KEY ) );

		foreach ( array( WPLC_Test_Server::error( 403, 'license_suspended' ), WPLC_Test_Server::error( 429, 'rate_limited' ), WPLC_Test_Server::error( 500, 'activation_failed' ) ) as $answer ) {
			$server->requests = array();
			$server->queue    = array( $answer );
			$this->assertTrue( is_wp_error( $client->check_entitlements() ) );
			$this->assertCount( 1, $server->requests, 'A refusal of the license server is not asked again somewhere else.' );
		}
	}

	// ------------------------------------------------------------------
	// 2.5.0: the address that answered last is asked first.
	// ------------------------------------------------------------------

	/**
	 * Hosts of the requests the test server received, in order.
	 *
	 * @return string[]
	 */
	private function asked(): array {
		$hosts = array();
		foreach ( $this->kit->server->requests as $request ) {
			$hosts[] = (string) parse_url( $request['url'], PHP_URL_HOST );
		}
		$this->kit->server->requests = array();

		return $hosts;
	}

	public function test_route_the_address_that_answered_last_is_asked_first(): void {
		$client = $this->kit->client( array( 'fallback_urls' => array( 'https://license-2.example', 'https://license-3.example' ) ) );
		$server = $this->kit->server;
		$store  = $this->kit->store;
		$down   = new WP_Error( 'http_request_failed', 'Connection timed out' );

		// The first address is dead: the activation pays for it once.
		$server->hosts = array( 'license.example' => $down );
		$this->assertIsArray( $client->activate( self::KEY ) );
		$this->assertSame( array( 'license.example', 'license-2.example' ), $this->asked() );
		$route = $store->data['test_addon_license_route'];
		$this->assertSame( array( 'list', 'use', 'primary_at', 'redirect' ), array_keys( $route ) );
		$this->assertSame( 1, $route['use'] );
		$this->assertSame( $this->kit->now, $route['primary_at'] );
		$this->assertSame( -1, $route['redirect'] );
		$this->assertStringNotContainsString( 'license', (string) json_encode( $route ), 'Positions in the configured list, never an address.' );
		$this->assertSame( 'license-2.example', $client->server_host_in_use() );
		$this->assertSame( 'license.example', $client->server_host() );

		// Every later request, also from a new instance (the next page view or cron run): the dead address is not asked.
		$store->writes = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->kit->advance( 3600 );
			$fresh = $this->kit->client( array( 'fallback_urls' => array( 'https://license-2.example', 'https://license-3.example' ) ) );
			$this->assertIsArray( $fresh->check_entitlements() );
			$this->assertIsArray( $fresh->check_update() );
			$this->assertSame( array( 'license-2.example', 'license-2.example' ), $this->asked() );
		}
		$this->assertNotContains( 'test_addon_license_route', $store->writes, 'Nothing changed, nothing is written.' );
	}

	public function test_route_the_first_address_is_tried_again_once_a_day(): void {
		$args   = array( 'fallback_urls' => array( 'https://license-2.example' ) );
		$client = $this->kit->client( $args );
		$server = $this->kit->server;
		$store  = $this->kit->store;

		$server->hosts = array( 'license.example' => new WP_Error( 'http_request_failed', 'down' ) );
		$this->assertIsArray( $client->activate( self::KEY ) );
		$this->asked();
		$since = $this->kit->now;

		// One second before the day is over: still only the address that answers.
		$this->kit->advance( LicenseClient::PRIMARY_RETRY_AFTER - 1 );
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'license-2.example' ), $this->asked() );
		$this->assertSame( $since, $store->data['test_addon_license_route']['primary_at'] );

		// The day is over and the first address is still dead: asked once, then again not for a day.
		$this->kit->advance( 1 );
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'license.example', 'license-2.example' ), $this->asked() );
		$this->assertSame( $this->kit->now, $store->data['test_addon_license_route']['primary_at'] );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->kit->advance( 7 * 3600 );
			$this->assertIsArray( $client->check_entitlements() );
			$this->assertSame( array( 'license-2.example' ), $this->asked() );
		}

		// The first address has recovered: the next daily try finds it, and it is the only one asked from then on.
		$server->hosts = array();
		$this->kit->advance( 3 * 3600 );
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'license.example' ), $this->asked() );
		$this->assertArrayNotHasKey( 'test_addon_license_route', $store->data, 'Nothing to remember while the configured first address answers.' );
		$this->assertSame( 'license.example', $client->server_host_in_use() );
		$this->kit->advance( 3600 );
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'license.example' ), $this->asked() );

		// A clock that was set back does not keep the first address away for longer than a day.
		$server->hosts = array( 'license.example' => new WP_Error( 'http_request_failed', 'down' ) );
		$this->assertIsArray( $client->check_entitlements() );
		$this->asked();
		$this->kit->advance( -30 * 86400 );
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'license.example', 'license-2.example' ), $this->asked() );
	}

	public function test_route_when_the_remembered_address_fails_the_configured_order_follows(): void {
		$args   = array( 'fallback_urls' => array( 'https://license-2.example', 'https://license-3.example' ) );
		$client = $this->kit->client( $args );
		$server = $this->kit->server;
		$store  = $this->kit->store;
		$down   = new WP_Error( 'http_request_failed', 'down' );
		$page   = WPLC_Test_Server::json( 200, '<html><body>Parked domain</body></html>', array( 'content-type' => 'text/html' ) );

		$server->hosts = array( 'license.example' => $down, 'license-2.example' => $page );
		$this->assertIsArray( $client->activate( self::KEY ) );
		$this->assertSame( array( 'license.example', 'license-2.example', 'license-3.example' ), $this->asked() );
		$this->assertSame( 2, $store->data['test_addon_license_route']['use'] );

		// The remembered third address goes down, the first is back: configured order after it.
		$this->kit->advance( 3600 );
		$server->hosts = array( 'license-3.example' => $down );
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'license-3.example', 'license.example' ), $this->asked() );
		$this->assertArrayNotHasKey( 'test_addon_license_route', $store->data );

		// The remembered address fails and so does the first: the second takes over and is remembered.
		$server->hosts = array( 'license.example' => $down, 'license-2.example' => $page );
		$this->assertIsArray( $client->check_entitlements() );
		$this->asked();
		$this->kit->advance( 3600 );
		$server->hosts = array( 'license.example' => $down, 'license-3.example' => $page );
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'license-3.example', 'license.example', 'license-2.example' ), $this->asked() );
		$this->assertSame( 1, $store->data['test_addon_license_route']['use'] );
		$this->assertSame( $this->kit->now, $store->data['test_addon_license_route']['primary_at'] );

		// Nothing answers: the error of a connection failure as before, and the remembered address stays.
		$this->kit->advance( 3600 );
		$server->hosts = array( 'license.example' => $down, 'license-2.example' => $down, 'license-3.example' => $down );
		$this->assertSame( 'wplc_connection_failed', $client->check_entitlements()->get_error_code() );
		$this->assertSame( array( 'license-2.example', 'license.example', 'license-3.example' ), $this->asked() );
		$this->assertSame( 1, $store->data['test_addon_license_route']['use'] );
	}

	public function test_route_only_positions_of_the_configured_list_are_used(): void {
		$args   = array( 'fallback_urls' => array( 'https://license-2.example' ) );
		$client = $this->kit->client( $args );
		$server = $this->kit->server;
		$store  = $this->kit->store;

		$server->hosts = array( 'license.example' => new WP_Error( 'http_request_failed', 'down' ) );
		$this->assertIsArray( $client->activate( self::KEY ) );
		$this->asked();
		$valid = $store->data['test_addon_license_route'];

		// A record that was changed in the database cannot send a request anywhere else.
		foreach ( array( array( 'use' => 7 ), array( 'use' => -1 ), array( 'use' => '1' ), array( 'use' => 'https://evil.example' ), array( 'list' => 'x' ), array( 'primary_at' => 'never' ) ) as $change ) {
			$store->data['test_addon_license_route'] = array_merge( $valid, $change );
			$this->assertIsArray( $client->check_entitlements() );
			foreach ( $this->asked() as $host ) {
				$this->assertContains( $host, array( 'license.example', 'license-2.example' ) );
			}
		}
		$store->data['test_addon_license_route'] = 'https://evil.example';
		$this->assertIsArray( $client->check_entitlements() );
		$this->assertSame( array( 'license.example', 'license-2.example' ), $this->asked() );

		// Another list of addresses (an update of the add-on with a new address): the record of the old list is ignored.
		$store->data['test_addon_license_route'] = $valid;
		$moved = $this->kit->client( array( 'fallback_urls' => array( 'https://license-9.example', 'https://license-2.example' ) ) );
		$server->hosts = array();
		$this->assertIsArray( $moved->check_entitlements() );
		$this->assertSame( array( 'license.example' ), $this->asked() );
		$this->assertSame( 'license.example', $moved->server_host_in_use() );
		// When the first address of the new list fails, the record of the new list replaces the old one.
		$server->hosts = array( 'license.example' => new WP_Error( 'http_request_failed', 'down' ), 'license-9.example' => new WP_Error( 'http_request_failed', 'down' ) );
		$this->assertIsArray( $moved->check_entitlements() );
		$this->assertSame( array( 'license.example', 'license-9.example', 'license-2.example' ), $this->asked() );
		$this->assertSame( 2, $store->data['test_addon_license_route']['use'] );
		$this->assertNotSame( $valid['list'], $store->data['test_addon_license_route']['list'] );
	}

	public function test_route_with_one_address_nothing_is_read_or_stored(): void {
		$client = $this->kit->client();
		$store  = $this->kit->store;
		$this->assertIsArray( $client->activate( self::KEY ) );
		$this->assertIsArray( $client->check_entitlements() );
		$this->kit->server->queue[] = new WP_Error( 'http_request_failed', 'down' );
		$this->assertTrue( is_wp_error( $client->check_entitlements() ) );
		$this->assertSame( 'license.example', $client->server_host_in_use() );

		$this->assertNotContains( 'test_addon_license_route', $store->reads );
		$this->assertNotContains( 'test_addon_license_route', $store->writes );
		$this->assertTrue( $client->forget_route() );
	}

	public function test_route_the_signature_decides_also_at_the_remembered_address(): void {
		$args   = array( 'fallback_urls' => array( 'https://license-2.example' ) );
		$client = $this->kit->client( $args );
		$server = $this->kit->server;

		$server->hosts = array( 'license.example' => new WP_Error( 'http_request_failed', 'down' ) );
		$this->assertIsArray( $client->activate( self::KEY ) );
		$this->asked();

		// Whoever answers at the remembered address without the key of the license server is not believed.
		$forger                             = new WPLC_Test_Server( str_repeat( "\x09", 32 ) );
		$forger->secrets                    = $server->secrets;
		$server->hosts['license-2.example'] = static function ( array $request ) use ( $forger ) {
			return WPLC_Test_Server::json( 200, $forger->envelope( $request, $forger->entitlement( array( 'license_status' => 'active', 'entitlements' => array( 'everything' => true ) ) ) ) );
		};
		$result = $client->check_entitlements();
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'wplc_server_signature_invalid', $result->get_error_code() );
		$this->assertSame( array( 'license-2.example' ), $this->asked(), 'An answer in the form of the API is final, as before.' );
	}

	// ------------------------------------------------------------------
	// 2.5.0: a server address that redirects has a text of its own.
	// ------------------------------------------------------------------

	/**
	 * Redirect answers of an old address.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function provider_redirects(): array {
		$html = '<html><head><title>301 Moved Permanently</title></head><body>Moved</body></html>';

		return array(
			'301 with an HTML body' => array( WPLC_Test_Server::json( 301, $html, array( 'content-type' => 'text/html', 'Location' => 'https://new-shop.example/wp-json/wplc/v1/activations' ) ) ),
			'302 without a body'    => array( WPLC_Test_Server::json( 302, '', array( 'Location' => 'https://new-shop.example/' ) ) ),
			'307'                   => array( WPLC_Test_Server::json( 307, '', array( 'Location' => 'https://www.license.example/wp-json/wplc/v1/activations' ) ) ),
			'308 with JSON'         => array( WPLC_Test_Server::json( 308, array( 'code' => 'moved', 'message' => 'x' ), array( 'Location' => 'https://new-shop.example/' ) ) ),
		);
	}

	/**
	 * @dataProvider provider_redirects
	 * @param array<string,mixed> $redirect Answer of the configured address.
	 */
	public function test_redirect_of_the_server_address_has_its_own_text_and_is_not_followed( array $redirect ): void {
		$client          = $this->kit->client();
		$server          = $this->kit->server;
		$server->queue[] = $redirect;

		$result = $client->activate( self::KEY );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'wplc_server_redirects', $result->get_error_code() );
		$this->assertSame( $redirect['response']['code'], $result->get_error_data()['status'] );
		$this->assertSame( 'https://license.example', $result->get_error_data()['server_address'] );
		$message = $result->get_error_message();
		$this->assertSame( 'The address of the license server (https://license.example) answers with a redirect to another address. This plugin does not follow redirects, so the license could not be checked. If the license server has moved, the new address has to be entered in this plugin: install the current version of the plugin or contact its vendor.', $message );
		$this->assertStringNotContainsString( 'firewall', $message );
		$this->assertStringNotContainsString( 'new-shop.example', $message . json_encode( $result->get_error_data() ), 'The target is chosen by whoever answers and is not named.' );

		$this->assertCount( 1, $server->requests, 'The redirect is not followed and nothing is repeated.' );
		$this->assertSame( 'license.example', parse_url( $server->requests[0]['url'], PHP_URL_HOST ) );
		$this->assertFalse( $client->is_activated() );

		// The same text when it is looked up later by its code (license screen, Site Health).
		$this->assertSame( $message, $this->kit->client()->messages()->error( 'wplc_server_redirects' ) );
	}

	public function test_redirect_an_activated_site_keeps_its_license_and_releasing_asks_once(): void {
		$client = $this->kit->client();
		$server = $this->kit->server;
		$this->assertIsArray( $client->activate( self::KEY ) );
		$server->requests = array();

		$server->hosts = array( 'license.example' => WPLC_Test_Server::json( 301, '<html>Moved</html>', array( 'content-type' => 'text/html', 'Location' => 'https://new-shop.example/' ) ) );
		$this->assertSame( 'wplc_server_redirects', $client->check_entitlements()->get_error_code() );
		$this->assertTrue( $client->is_activated(), 'A redirect never ends an activation.' );
		$this->assertSame( 'wplc_server_redirects', $client->check_update()->get_error_code() );
		$server->requests = array();
		$this->assertSame( 'wplc_server_redirects', $client->deactivate()->get_error_code() );
		$this->assertCount( 1, $server->requests, 'Not asked a second time with another method, as after the page of a firewall.' );
		$this->assertTrue( $client->is_activated() );
	}

	public function test_redirect_text_names_the_address_that_redirected_and_can_be_replaced(): void {
		// Two addresses: the first is dead, the second redirects. The text names the second.
		$args          = array( 'fallback_urls' => array( 'https://license-2.example/shop' ) );
		$client        = $this->kit->client( $args );
		$server        = $this->kit->server;
		$server->hosts = array(
			'license.example'   => new WP_Error( 'http_request_failed', 'down' ),
			'license-2.example' => WPLC_Test_Server::json( 302, '', array( 'Location' => 'https://elsewhere.example/' ) ),
		);
		$result        = $client->activate( self::KEY );
		$this->assertSame( 'wplc_server_redirects', $result->get_error_code() );
		$this->assertStringContainsString( '(https://license-2.example/shop)', $result->get_error_message() );
		$this->assertSame( 1, $this->kit->store->data['test_addon_license_route']['redirect'] );
		// A later page view shows the stored code: a new instance names the same address.
		$this->assertStringContainsString( '(https://license-2.example/shop)', $this->kit->client( $args )->messages()->error( 'wplc_server_redirects' ) );
		// Both redirect: the first configured address is named, as without a fallback.
		$server->hosts['license.example'] = WPLC_Test_Server::json( 301, '', array( 'Location' => 'https://elsewhere.example/' ) );
		$this->assertStringContainsString( '(https://license.example)', $client->activate( self::KEY )->get_error_message() );
		// The next good answer clears what was remembered about the redirect.
		$server->hosts = array();
		$this->assertIsArray( $client->activate( self::KEY ) );
		$this->assertArrayNotHasKey( 'test_addon_license_route', $this->kit->store->data );

		// The setting `texts` replaces the text like every other one, with or without the address.
		$kit                    = new WPLC_Client_Test_Kit();
		$own                    = $kit->client( array( 'texts' => array( 'error.wplc_server_redirects' => 'Our license server moved away from %s. 100% no reason to worry: update the add-on.' ) ) );
		$kit->server->queue[]   = WPLC_Test_Server::json( 301, '', array( 'Location' => 'https://elsewhere.example/' ) );
		$this->assertSame( 'Our license server moved away from https://license.example. 100% no reason to worry: update the add-on.', $own->activate( self::KEY )->get_error_message() );
		$plain                  = $kit->client(
			array(
				'texts' => static function () {
					return array( 'error.wplc_server_redirects' => 'The license server has moved. Please update the add-on.' );
				},
			)
		);
		$kit->server->queue[]   = WPLC_Test_Server::json( 301, '', array( 'Location' => 'https://elsewhere.example/' ) );
		$this->assertSame( 'The license server has moved. Please update the add-on.', $plain->activate( self::KEY )->get_error_message() );

		// Without a known address the brackets go, not the sentence.
		$messages = new \WPLC\Client\Messages();
		$this->assertStringStartsWith( 'The address of the license server answers with a redirect', $messages->error( 'wplc_server_redirects' ) );
		$messages->set_server_address( 'https://shop.example' );
		$this->assertStringStartsWith( 'The address of the license server (https://shop.example) answers', $messages->error( 'wplc_server_redirects' ) );
	}

	public function test_a108_rest_base_can_be_replaced(): void {
		$client = $this->kit->client( array( 'rest_base' => 'https://license.example/index.php?rest_route=' ) );
		$client->activate( self::KEY );
		$this->assertSame( 'https://license.example/index.php?rest_route=/wplc/v1/activations', $this->kit->server->requests[0]['url'] );
	}

	// ------------------------------------------------------------------
	// Deactivation: A-108, A-110, B-69.
	// ------------------------------------------------------------------

	public function test_a110_deactivation_outcomes(): void {
		$refusal = static function ( WPLC_Test_Server $server, array $options = array() ): Closure {
			return static function ( array $request ) use ( $server, $options ) {
				$data = array( 'activation_id' => 41, 'installation_id' => '', 'activation_status' => 'deactivated', 'server_time' => gmdate( 'Y-m-d H:i:s', $server->now ) );
				return WPLC_Test_Server::error( 403, 'activation_deactivated', array( 'signed' => $server->envelope( $request, $data, $options ) ) );
			};
		};
		$cases = array(
			// Audit finding 4: unsigned refusals keep the credentials; anyone on the path could send them.
			'site_mismatch'          => array( WPLC_Test_Server::error( 409, 'site_mismatch' ), 'site_mismatch' ),
			'activation_not_found'   => array( WPLC_Test_Server::error( 401, 'activation_not_found' ), 'activation_not_found' ),
			'activation_deactivated' => array( 'signed', 'removed_locally' ),
			'forged refusal'         => array( 'forged', 'activation_deactivated' ),
			'retry_later'            => array( WPLC_Test_Server::error( 503, 'retry_later' ), 'retry_later' ),
			'activation_mismatch'  => array( WPLC_Test_Server::error( 403, 'activation_mismatch' ), 'activation_mismatch' ),
			'timeout'              => array( new WP_Error( 'http_request_failed', 'timeout' ), 'wplc_connection_failed' ),
		);
		foreach ( $cases as $name => $case ) {
			$this->kit                  = new WPLC_Client_Test_Kit();
			$client = $this->activated();
			if ( 'signed' === $case[0] ) {
				$case[0] = $refusal( $this->kit->server );
			} elseif ( 'forged' === $case[0] ) {
				// Signed with a key the add-on did not pin.
				$case[0] = $refusal( $this->kit->server, array( 'secret_key' => ( new WPLC_Test_Server( str_repeat( "\x09", 32 ) ) )->secret_key ) );
			}
			$this->kit->server->queue[] = $case[0];
			$result                     = $client->deactivate();
			if ( 'removed_locally' === $case[1] ) {
				$this->assertSame( 'removed_locally', $result['status'], $name );
				$this->assertSame( $name, $result['reason'] );
				$this->assertFalse( $client->is_activated(), $name );
			} else {
				$this->assertSame( $case[1], $result->get_error_code(), $name );
				$this->assertTrue( $client->is_activated(), 'Kept so that the release can be repeated: ' . $name );
			}
		}

		$this->assertSame( 'wplc_not_activated', $this->kit->client( array( 'store' => new WPLC_Test_Store() ) )->deactivate()->get_error_code() );
	}

	public function test_a108_delete_falls_back_to_a_method_override_when_delete_is_blocked(): void {
		foreach ( array( WPLC_Test_Server::json( 405, '<html>Method Not Allowed</html>', array( 'content-type' => 'text/html' ) ), WPLC_Test_Server::json( 501, '' ) ) as $blocked ) {
			$this->kit                  = new WPLC_Client_Test_Kit();
			$client                     = $this->activated();
			$stored                     = $this->kit->credentials();
			$this->kit->server->queue[] = $blocked;

			$result = $client->deactivate();

			$this->assertSame( 'deactivated', $result['status'] );
			$second = $this->kit->server->requests[1];
			$this->assertSame( 'POST', $second['method'] );
			$this->assertSame( 'DELETE', $second['headers']['x-http-method-override'] );
			$canonical = implode( "\n", array( 'DELETE', '/wplc/v1/activations/41', $second['headers']['x-wplc-timestamp'], $second['headers']['x-wplc-nonce'], hash( 'sha256', $second['raw'] ) ) );
			$this->assertSame( hash_hmac( 'sha256', $canonical, $stored['installation_secret'] ), $second['headers']['x-wplc-signature'], 'Signed as the DELETE the server executes.' );
			$this->assertFalse( $client->is_activated() );
		}
	}

	// ------------------------------------------------------------------
	// Copies of a site: A-34, B-69, B-164.
	// ------------------------------------------------------------------

	public function test_b69_a_copy_of_the_site_never_uses_the_copied_credentials(): void {
		$client = $this->activated();
		$live   = $this->kit->credentials();

		// The database was copied to a staging host.
		$this->kit->store->site = 'https://staging.shop.example';

		$this->assertTrue( $client->is_activated(), 'Credentials are present.' );
		$this->assertFalse( $client->site_matches() );
		foreach ( array( $client->check_entitlements(), $client->check_update(), $client->check_update( true ) ) as $result ) {
			$this->assertSame( 'wplc_site_changed', $result->get_error_code() );
			$this->assertSame( 'https://shop.example', $result->get_error_data()['activated_site_url'] );
		}

		$result = $client->deactivate();
		$this->assertSame( array( 'status' => 'removed_locally', 'reason' => 'wplc_site_changed' ), $result );
		$this->assertSame( array(), $this->kit->server->requests, 'B-69: the live activation is never touched from the copy.' );
		$this->assertFalse( $client->is_activated() );

		// Back on the live site nothing happened to its own credentials (they were only removed in the copy).
		$this->assertNotSame( '', $live['installation_id'] );
	}

	public function test_same_site_under_https_www_or_another_case_is_not_a_copy(): void {
		$client = $this->activated();
		foreach ( array( 'http://shop.example', 'https://www.shop.example/', 'https://SHOP.example', 'https://shop.example:443' ) as $same ) {
			$this->kit->store->site = $same;
			$this->assertTrue( $client->site_matches(), $same );
		}
		foreach ( array( 'https://shop.example/blog', 'https://staging.shop.example', 'https://shop.example:8443', 'https://shop.example.evil.test' ) as $other ) {
			$this->kit->store->site = $other;
			$this->assertFalse( $client->site_matches(), $other );
		}
		$this->assertSame( 'shop.example/sub/dir', LicenseClient::site_key( 'HTTPS://WWW.Shop.Example//Sub/Dir/' ) );
	}

	public function test_staging_copy_activates_with_the_live_installation_as_parent(): void {
		$client = $this->activated();
		$live   = $this->kit->credentials();

		$this->kit->store->site = 'https://staging.shop.example';
		$data                   = $client->activate( self::KEY, 'staging' );

		$this->assertIsArray( $data );
		$this->assertSame( array( 'POST /wplc/v1/activations' ), $this->routes(), 'No pre-check and no release with the copied credentials.' );
		$body = $this->kit->server->requests[0]['body'];
		$this->assertSame( 'staging', $body['environment'] );
		$this->assertSame( $live['installation_id'], $body['staging_parent_installation_id'] );
		$this->assertSame( 'https://staging.shop.example', $body['site_url'] );
		$this->assertNotSame( $live['installation_id'], $body['installation_id'] );

		$stored = $this->kit->credentials();
		$this->assertSame( 'staging', $stored['environment'] );
		$this->assertSame( 'https://staging.shop.example', $stored['site_url'] );
		$this->assertTrue( $client->site_matches() );
	}

	public function test_a_copy_activated_as_live_site_gets_its_own_installation(): void {
		$client = $this->activated();
		$live   = $this->kit->credentials();

		$this->kit->store->site = 'https://other-shop.example';
		$this->assertIsArray( $client->activate( self::KEY, 'production' ) );

		$body = $this->kit->server->requests[0]['body'];
		$this->assertSame( array( 'POST /wplc/v1/activations' ), $this->routes() );
		$this->assertArrayNotHasKey( 'staging_parent_installation_id', $body );
		$this->assertNotSame( $live['installation_id'], $body['installation_id'] );
	}

	public function test_b164_a_moved_site_repeats_the_activation_with_its_installation(): void {
		$client = $this->activated();
		$live   = $this->kit->credentials();

		$this->kit->store->site = 'https://new-domain.example';
		$data                   = $client->move( self::KEY );

		$this->assertIsArray( $data );
		$body = $this->kit->server->requests[0]['body'];
		$this->assertSame( $live['installation_id'], $body['installation_id'] );
		$this->assertSame( $live['installation_secret'], $body['installation_secret'] );
		$this->assertSame( 'https://new-domain.example', $body['site_url'] );
		$this->assertSame( 'https://new-domain.example', $this->kit->credentials()['site_url'] );
		$this->assertTrue( $client->site_matches() );

		// The server refuses (a staging site cannot move to an unrelated host): the credentials stay as they were.
		$this->kit->store->site     = 'https://third.example';
		$this->kit->server->queue[] = WPLC_Test_Server::error( 409, 'staging_site_invalid' );
		$this->assertSame( 'staging_site_invalid', $client->move( self::KEY )->get_error_code() );
		$this->assertSame( 'https://new-domain.example', $this->kit->credentials()['site_url'] );
	}

	// ------------------------------------------------------------------
	// Audit 2026-11 (client 2.0.1): Ed25519 availability, cheap state checks, memoized texts.
	// ------------------------------------------------------------------

	public function test_audit2_without_any_ed25519_implementation_nothing_is_accepted_on_the_hmac_alone(): void {
		$client = $this->activated();
		$client->check_entitlements();
		$envelope = $client->last_envelope();
		$this->assertIsArray( $client->verify_snapshot( $envelope ) );
		$this->assertTrue( $client->can_verify_server_signature() );

		// The same site on a PHP without ext-sodium and without sodium_compat.
		$bare = $this->kit->client( array( 'signature_verifier' => false ) );
		$this->assertFalse( $bare->can_verify_server_signature() );
		$this->assertSame( 'wplc_ed25519_unavailable', $bare->verify_snapshot( $envelope )->get_error_code(), 'A stored snapshot is not taken as verified.' );
		$this->assertSame( 'wplc_ed25519_unavailable', $bare->check_entitlements()->get_error_code(), 'A live answer neither.' );
		$this->assertTrue( $bare->is_activated(), 'Nothing is dropped because of it.' );
		$this->assertStringContainsString( 'sodium', $bare->messages()->error( 'wplc_ed25519_unavailable' ) );

		// A replacement verifier is used for every check (the default is sodium_crypto_sign_verify_detached / sodium_compat).
		$calls   = 0;
		$counted = $this->kit->client(
			array(
				'signature_verifier' => static function ( string $signature, string $message, string $key ) use ( &$calls ): bool {
					++$calls;
					return sodium_crypto_sign_verify_detached( $signature, $message, $key );
				},
			)
		);
		$this->assertIsArray( $counted->verify_snapshot( $envelope ) );
		$this->assertSame( 1, $calls );
	}

	public function test_audit5_state_checks_do_not_build_error_objects(): void {
		$client     = $this->activated();
		$unlicensed = $this->kit->client( array( 'store' => new WPLC_Test_Store() ) );
		foreach ( array( $client, $unlicensed ) as $subject ) {
			// Without its Messages instance, building a WP_Error would fail: the cheap checks must not need one.
			$property = new ReflectionProperty( LicenseClient::class, 'messages' );
			$property->setValue( $subject, null );
			$subject->is_activated();
			$subject->installation_id();
			$subject->environment();
			$subject->activated_site_url();
			$subject->site_matches();
		}
		$this->assertTrue( $client->is_activated() );
		$this->assertFalse( $unlicensed->is_activated() );
		$this->assertSame( '', $unlicensed->installation_id() );
		$this->assertTrue( $unlicensed->site_matches() );
	}

	public function test_audit5_the_text_table_is_built_once(): void {
		$messages = new Messages( 'test-addon' );
		$this->assertSame( 'License', $messages->get( 'ui.title' ) );

		$property = new ReflectionProperty( Messages::class, 'texts' );
		$texts = $property->getValue( $messages );
		$this->assertIsArray( $texts );
		$texts['ui.title'] = 'memoized';
		$property->setValue( $messages, $texts );

		$this->assertSame( 'memoized', $messages->get( 'ui.title' ), 'The second lookup reads the memoized table.' );
		$this->assertSame( '', $messages->get( 'no.such.code' ) );
		$this->assertStringContainsString( 'unknown_code', $messages->error( 'unknown_code' ) );
		$this->assertSame( 'License', ( new Messages() )->get( 'ui.title' ), 'Per instance.' );
	}
}
