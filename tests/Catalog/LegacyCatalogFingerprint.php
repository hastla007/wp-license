<?php
/**
 * AUD-06: the normalized product and its fingerprint as the versions before 7 Dec 2026 stored them.
 *
 * Those versions kept the texts of a file in the order of the file and hashed them in that order.
 * The tests use this copy of the old rules to build the stored catalog of an existing installation.
 *
 * @package WPLC
 */

final class WPLC_Legacy_Catalog_Fingerprint {

	/**
	 * The fingerprint the old rules gave the document of self::sample(), computed with the code of
	 * main `c384c5eb` (before the change). It pins this copy to the real old behavior.
	 */
	public const SAMPLE_FINGERPRINT = '6f6a9bb64f2e1e1eb9e233c16fcec0e62f2dcf9bfba124c058b13ff5b06afc1f';

	/**
	 * A valid catalog file whose locales are not in alphabetical order.
	 *
	 * @return string JSON.
	 */
	public static function sample(): string {
		return '{"format":1,"product_key":"legacy-pro","prefix":"legacy","name":{"en":"Legacy Pro","de_DE":"Legacy Pro (du)","de_DE_formal":"Legacy Pro (Sie)","de_CH":"Legacy Pro (CH)"},'
			. '"entitlements":[{"key":"legacy.export","label":{"en":"Export","de_DE":"Export (du)","de_DE_formal":"Export (Sie)","de_CH":"Export (CH)"},"description":{"en":"Exports data.","de_DE":"Exportiert Daten."},"status":"available"},'
			. '{"key":"legacy.sync","label":"Sync","status":"planned"}],'
			. '"docs_url":{"en":"https://example.org/docs","de_DE":"https://example.org/de/docs"},'
			. '"install_steps":[{"en":"Install the ZIP.","de_DE":"Installiere das ZIP.","de_CH":"Installiere das ZIP (CH)."}],'
			. '"plans":{"single":{"name":{"en":"Single","de_DE":"Einzel"}},"agency":{"name":"Agency"}}}';
	}

	/**
	 * The normalized product of a valid file, with every text in the order of the file.
	 *
	 * @param string $json Valid catalog file.
	 * @return array<string,mixed>
	 */
	public static function normalize( string $json ): array {
		$data  = json_decode( $json, true );
		$texts = static function ( $value ): array {
			$out = array();
			foreach ( is_string( $value ) ? array( 'en' => $value ) : (array) $value as $locale => $text ) {
				$out[ $locale ] = trim( (string) $text );
			}
			return $out;
		};
		$entitlements = array();
		foreach ( $data['entitlements'] as $entry ) {
			$entitlements[] = array(
				'key'         => $entry['key'],
				'label'       => $texts( $entry['label'] ),
				'description' => array_key_exists( 'description', $entry ) ? $texts( $entry['description'] ) : array(),
				'status'      => $entry['status'] ?? 'available',
			);
		}
		$prefix  = $data['prefix'] ?? (string) strstr( (string) ( $data['entitlements'][0]['key'] ?? '' ), '.', true );
		$catalog = array(
			'format'       => 1,
			'product_key'  => $data['product_key'],
			'prefix'       => $prefix,
			'name'         => $texts( $data['name'] ),
			'status'       => $data['status'] ?? 'available',
			'entitlements' => $entitlements,
		);
		if ( array_key_exists( 'docs_url', $data ) ) {
			$catalog['docs_url'] = $texts( $data['docs_url'] );
		}
		if ( array_key_exists( 'install_steps', $data ) ) {
			$catalog['install_steps'] = array_map( $texts, $data['install_steps'] );
		}
		if ( ! empty( $data['plans'] ) ) {
			$plans = array();
			foreach ( $data['plans'] as $plan_key => $plan ) {
				$plans[ $plan_key ] = array( 'name' => $texts( $plan['name'] ) );
			}
			ksort( $plans );
			$catalog['plans'] = $plans;
		}

		return $catalog;
	}

	/**
	 * The fingerprint the old rules gave a normalized product: SHA-256 of the encoded file, texts in stored order.
	 *
	 * @param array<string,mixed> $catalog Product from self::normalize().
	 * @return string
	 */
	public static function fingerprint( array $catalog ): string {
		$entitlements = array();
		foreach ( $catalog['entitlements'] as $entitlement ) {
			$entry = array(
				'key'   => (string) $entitlement['key'],
				'label' => (array) $entitlement['label'],
			);
			if ( ! empty( $entitlement['description'] ) ) {
				$entry['description'] = (array) $entitlement['description'];
			}
			$entry['status'] = (string) $entitlement['status'];
			$entitlements[]  = $entry;
		}
		$name = (array) $catalog['name'];
		$file = array(
			'format'       => 1,
			'product_key'  => (string) $catalog['product_key'],
			'prefix'       => (string) $catalog['prefix'],
			'name'         => array( 'en' ) === array_keys( $name ) ? (string) $name['en'] : $name,
			'status'       => (string) $catalog['status'],
			'entitlements' => $entitlements,
		);
		foreach ( array( 'docs_url', 'install_steps', 'plans' ) as $field ) {
			if ( ! empty( $catalog[ $field ] ) && is_array( $catalog[ $field ] ) ) {
				$file[ $field ] = $catalog[ $field ];
			}
		}

		return hash( 'sha256', (string) json_encode( $file, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
	}

	/**
	 * A product as an installation of an earlier version holds it in its catalog option.
	 *
	 * @param string $json   Valid catalog file.
	 * @param string $source Source of the import.
	 * @return array<string,mixed>
	 */
	public static function stored( string $json, string $source ): array {
		$catalog                = self::normalize( $json );
		$catalog['source']      = $source;
		$catalog['imported_at'] = '2026-11-30 12:00:00';
		$catalog['fingerprint'] = self::fingerprint( $catalog );

		return $catalog;
	}
}
