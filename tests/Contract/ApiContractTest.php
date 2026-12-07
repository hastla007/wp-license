<?php
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, $options = 0, $depth = 512 ) {
		return json_encode( $value, $options, $depth );
	}
}

final class ApiContractTest extends TestCase {
	/** The published API contract must remain valid JSON and declare every public v1 route. */
	public function test_openapi_contract_declares_all_v1_routes_and_methods(): void {
		$path = dirname( __DIR__, 2 ) . '/docs/openapi-v1.json';
		$json = file_get_contents( $path );

		$this->assertIsString( $json );
		$contract = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( '3.0.3', $contract['openapi'] );
		$this->assertSame( '1.0.0', $contract['info']['version'] );
		$this->assertSame(
			array(
				'/activations' => array( 'post' ),
				'/activations/{activation_id}' => array( 'delete' ),
				'/entitlements/check' => array( 'post' ),
				'/updates/check' => array( 'post' ),
				'/updates/download/{token}' => array( 'get' ),
				'/webhooks/stripe' => array( 'post' ),
				'/packages/{token}' => array( 'get' ),
			),
			array_map( 'array_keys', $contract['paths'] )
		);
	}

	public function test_contract_defines_signed_envelopes_and_activation_requirements(): void {
		$contract = json_decode(
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/openapi-v1.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);

		$envelope = $contract['components']['schemas']['SignedEnvelope'];
		// data/signature are the original v1 fields and must stay for bundled older clients.
		$this->assertSame( array( 'data', 'signature', 'payload', 'payload_signature' ), $envelope['required'] );
		$this->assertSame( 'object', $envelope['properties']['data']['type'] );
		$this->assertSame( 'string', $envelope['properties']['payload']['type'] );
		$this->assertSame( '^[a-f0-9]{64}$', $envelope['properties']['signature']['pattern'] );
		$this->assertSame( '^[a-f0-9]{64}$', $envelope['properties']['payload_signature']['pattern'] );
		$this->assertSame(
			array( 'license_key', 'product_key', 'installation_id', 'installation_secret', 'site_url' ),
			$contract['components']['schemas']['ActivationRequest']['required']
		);
		$this->assertSame(
			// The Ed25519 fields are optional: they need a signing key and an installation.
			array_values( array_diff( array_keys( $envelope['properties'] ), array( 'signature_ed25519', 'payload_signature_ed25519', 'key_id' ) ) ),
			array_keys( \WPLC\Api\V1\Response::envelope( array( 'status' => 'ok' ), 'contract-test-secret', 'contract-test-nonce' ) ),
			'The server envelope and the published schema must list the same fields.'
		);
		$this->assertArrayHasKey( 'InstallationHmac', $contract['components']['securitySchemes'] );
		$this->assertArrayHasKey( 'StripeSignature', $contract['components']['securitySchemes'] );
	}

	/** SET-LIC-20: update_channels is a new optional field; v1 stays compatible for older clients. */
	public function test_update_channels_is_an_optional_field_of_the_entitlement_data(): void {
		$contract = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/openapi-v1.json' ), true, 512, JSON_THROW_ON_ERROR );
		$data     = $contract['components']['schemas']['EntitlementData'];

		$this->assertSame( array( 'activation_id', 'installation_id', 'activation_status', 'license_status', 'access', 'entitlements', 'server_time', 'cache_expires_at' ), $data['required'], 'No new required field.' );
		$this->assertSame( 'array', $data['properties']['update_channels']['type'] );
		$this->assertSame( array( 'stable', 'beta' ), $data['properties']['update_channels']['items']['enum'] );
		$this->assertNotContains( 'channel', $contract['components']['schemas']['UpdateCheckRequest']['required'] );
		$this->assertArrayHasKey( 'channel', $contract['components']['schemas']['UpdateCheckData']['properties'] );
	}

	/** AUD-04: the update contract is the one docs/UPDATES.md describes and src/Api/V1/UpdateService.php answers (B-140, B-144, A-40). */
	public function test_update_check_contract_follows_the_update_service(): void {
		$root     = dirname( __DIR__, 2 );
		$contract = json_decode( (string) file_get_contents( $root . '/docs/openapi-v1.json' ), true, 512, JSON_THROW_ON_ERROR );
		$request  = $contract['components']['schemas']['UpdateCheckRequest'];
		$data     = $contract['components']['schemas']['UpdateCheckData'];
		$source   = (string) file_get_contents( $root . '/src/Api/V1/UpdateService.php' );

		// Request: every optional field the service reads from the signed body.
		$this->assertSame( array( 'product_key', 'current_version' ), $request['required'] );
		$this->assertSame( 1, preg_match_all( "/(?:text_param|signed_param)\\( \\\$request, '([a-z_]+)'/", $source, $read ) > 0 ? 1 : 0 );
		$read = array_values( array_unique( $read[1] ) );
		sort( $read );
		$declared = array_keys( $request['properties'] );
		sort( $declared );
		$this->assertSame( $read, $declared, 'UpdateCheckRequest must declare exactly the fields the update check reads.' );
		$this->assertSame( 'boolean', $request['properties']['download']['type'] );
		foreach ( array( 'target_version', 'wp_version', 'php_version', 'core_version' ) as $field ) {
			$this->assertSame( 'string', $request['properties'][ $field ]['type'], $field );
		}

		// Answer: the fields that are always present, and every reason the service can give.
		$this->assertSame( array( 'update_available', 'current_version', 'product_key', 'channel', 'license_active' ), $data['required'] );
		$this->assertSame( 'boolean', $data['properties']['license_active']['type'] );
		$reasons = array( 'up_to_date', 'package_unavailable', 'incompatible' );
		foreach ( array( 'expired', 'suspended', 'revoked', 'pending', 'deactivated' ) as $status ) {
			$reasons[] = \WPLC\Api\V1\UpdateService::inactive_reason( array( 'status' => $status ) );
		}
		$this->assertSame( array_values( array_unique( $reasons ) ), $data['properties']['reason']['enum'] );
		$this->assertSame( 1, preg_match_all( "/\\\$payload\\['reason'\\] = [^;]*'([a-z_]+)'\\s*:\\s*'([a-z_]+)'/", $source, $literal ) > 0 ? 1 : 0 );
		foreach ( array_merge( $literal[1], $literal[2] ) as $reason ) {
			$this->assertContains( $reason, $data['properties']['reason']['enum'], 'Reason literal of the service.' );
		}
		foreach ( array( 'blocked', 'target_version', 'package', 'package_url', 'new_version', 'name', 'slug', 'plugin', 'homepage', 'last_updated', 'requires', 'tested', 'requires_core', 'changelog', 'sections', 'icons', 'sha256', 'download_expires_at' ) as $field ) {
			$this->assertArrayHasKey( $field, $data['properties'], 'UpdateCheckData.' . $field );
		}
		$this->assertSame( array( 'version', 'unmet', 'requires_php', 'requires_wp', 'requires_core' ), array_keys( $data['properties']['blocked']['properties'] ) );
		// package_url is an empty string without a grant, so it cannot be declared as a URI only.
		$this->assertArrayNotHasKey( 'format', $data['properties']['package_url'] );

		// 403 license_inactive of the update check means "another product" only; a license without access gets a signed 200.
		$description = $contract['paths']['/updates/check']['post']['description'];
		$this->assertStringNotContainsString( 'license_inactive (no access', $description );
		$this->assertStringContainsString( 'license_active false', $description );

		$markdown = (string) file_get_contents( $root . '/docs/API-V1.md' );
		$section  = substr( $markdown, (int) strpos( $markdown, '## Update check and download' ), (int) strpos( $markdown, '## Error codes' ) - (int) strpos( $markdown, '## Update check and download' ) );
		foreach ( array_merge( array( '`license_active`', '`download`', '`target_version`', '`wp_version`', '`php_version`', '`core_version`', '`blocked`', '`package`', 'UPDATES.md' ), $data['properties']['reason']['enum'] ) as $needle ) {
			$this->assertStringContainsString( $needle, $section, 'docs/API-V1.md, update check: ' . $needle );
		}
		$this->assertStringNotContainsString( 'the license grants no access or belongs to another product', $markdown );
		$this->assertStringNotContainsString( 'Updates: no access, or another product', $markdown );
	}

	/**
	 * Responses each operation can return according to src/Api/V1 (T-145).
	 *
	 * Signed routes share Authenticator::authenticate(): 401 (headers, timestamp,
	 * installation, signature), 409 request_replayed, 429 rate_limited and 503
	 * replay_store_unavailable / rate_limit_store_unavailable.
	 */
	public function test_contract_declares_every_status_the_routes_return(): void {
		$contract = json_decode(
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/openapi-v1.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);

		$expected = array(
			// 400 invalid input, 401 invalid_key, 403 product_mismatch/expired, 409 conflicts and site_limit,
			// 429 rate_limited, 500 activation_failed/server_configuration, 503 retry_later and limiter store.
			'post /activations' => array( 200, 400, 401, 403, 409, 429, 500, 503 ),
			// 400 invalid site_url, 403 activation_mismatch, 409 also deactivation_failed/site_mismatch, 503 also retry_later (license lock).
			'delete /activations/{activation_id}' => array( 200, 400, 401, 403, 409, 429, 503 ),
			// 400 invalid input (strict request validation), 404 license_not_found.
			'post /entitlements/check' => array( 200, 400, 401, 404, 409, 429, 503 ),
			// 400 missing product_key/current_version, 403 license_inactive, 503 also package configuration/grant.
			'post /updates/check' => array( 200, 400, 401, 403, 409, 429, 503 ),
			'post /webhooks/stripe' => array( 200, 400, 409, 500, 503 ),
		);

		foreach ( $expected as $operation => $statuses ) {
			list( $method, $path ) = explode( ' ', $operation, 2 );
			$declared = array_map( 'intval', array_keys( $contract['paths'][ $path ][ $method ]['responses'] ) );
			$this->assertSame( $statuses, $declared, $operation );
		}
	}

	/** B-72: the published error codes are exactly the codes the server knows, each with one status. */
	public function test_contract_lists_the_error_codes_and_status_values_of_the_server(): void {
		$contract = json_decode(
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/openapi-v1.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$schemas  = $contract['components']['schemas'];

		$this->assertSame( array_keys( \WPLC\Api\V1\ApiLog::CODES ), $schemas['ErrorCode']['enum'] );
		$this->assertSame( array( 'active', 'past_due', 'expired', 'suspended', 'revoked', 'pending', 'deactivated' ), $schemas['LicenseStatus']['enum'] );
		$this->assertSame( array( 'active', 'deactivated' ), $schemas['ActivationStatus']['enum'] );
		$this->assertSame( \WPLC\Api\V1\ActivationService::ENVIRONMENTS, $schemas['Environment']['enum'] );
		// B-75: the secret pattern of the contract is the one the server validates with.
		$this->assertSame(
			'/' . str_replace( '/', '\\/', $schemas['ActivationRequest']['properties']['installation_secret']['pattern'] ) . '/',
			\WPLC\Api\V1\ActivationService::SECRET_PATTERN
		);

		// The Markdown reference documents every code.
		$markdown = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/API-V1.md' );
		foreach ( \WPLC\Api\V1\ApiLog::CODES as $code => $status ) {
			$this->assertMatchesRegularExpression( '/\| `' . preg_quote( $code, '/' ) . '` \| ' . $status . ' \|/', $markdown, 'docs/API-V1.md must list ' . $code . ' with status ' . $status );
		}
	}

	/** T-145: every signed route declares the answers shared by all authenticated requests. */
	public function test_signed_routes_declare_replay_rate_limit_and_unavailable_responses(): void {
		$contract = json_decode(
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/openapi-v1.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		foreach ( array( array( '/activations/{activation_id}', 'delete' ), array( '/entitlements/check', 'post' ), array( '/updates/check', 'post' ) ) as $operation ) {
			$responses = $contract['paths'][ $operation[0] ][ $operation[1] ]['responses'];
			foreach ( array( '401', '409', '429', '503' ) as $status ) {
				$this->assertSame( '#/components/responses/ApiError', $responses[ $status ]['$ref'] ?? '', $operation[0] . ' must declare ' . $status );
			}
		}
	}

	/**
	 * A JSON parser keeps the last of two equal keys silently, so a duplicate hides one description.
	 * The file is pretty-printed: keys of one object share their indentation.
	 */
	public function test_the_openapi_file_has_no_duplicate_keys(): void {
		$lines      = (array) file( dirname( __DIR__, 2 ) . '/docs/openapi-v1.json', FILE_IGNORE_NEW_LINES );
		$seen       = array();
		$duplicates = array();
		$keys       = 0;
		foreach ( $lines as $number => $line ) {
			$indent = strlen( $line ) - strlen( ltrim( $line, ' ' ) );
			foreach ( array_keys( $seen ) as $depth ) {
				if ( $depth > $indent ) {
					unset( $seen[ $depth ] );
				}
			}
			if ( 1 === preg_match( '/^ *"((?:[^"\\\\]|\\\\.)*)":/', $line, $match ) ) {
				++$keys;
				if ( isset( $seen[ $indent ][ $match[1] ] ) ) {
					$duplicates[] = $match[1] . ' (line ' . ( $number + 1 ) . ', first in line ' . $seen[ $indent ][ $match[1] ] . ')';
				}
				$seen[ $indent ][ $match[1] ] = $number + 1;
			}
		}
		$this->assertGreaterThan( 500, $keys, 'The file is expected to be pretty-printed, one key per line.' );
		$this->assertSame( array(), $duplicates );
	}
}
