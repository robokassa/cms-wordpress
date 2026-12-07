<?php

namespace Robokassa\Payment;

class CurrencyCatalog {

	const OPTION = 'robokassa_currency_catalog';
	const LEGACY_IMPORTED_OPTION = 'robokassa_currency_catalog_legacy_imported';

	private $settings;
	private $legacyPath;

	public function __construct( ?Settings $settings = null, $legacyPath = null ) {
		$this->settings   = $settings ?: new Settings();
		$this->legacyPath = $legacyPath === null ? dirname( __DIR__, 3 ) . '/data/currencies.json' : $legacyPath;
	}

	public function read() {
		$cached = get_option( self::OPTION, null );
		if ( is_array( $cached ) ) {
			return ( $cached['version'] ?? null ) === 1 && ( $cached['context'] ?? '' ) === $this->context() && is_array( $cached['aliases'] ?? null )
				? $cached['aliases'] : array();
		}
		if ( get_option( self::LEGACY_IMPORTED_OPTION, false ) || $this->settings->credentials( false )['login'] === '' ) {
			return array();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- однократно импортируем локальный файл старого кеша, сетевого запроса здесь нет
		$contents = is_readable( $this->legacyPath ) ? file_get_contents( $this->legacyPath ) : false;
		$data     = is_string( $contents ) ? json_decode( $contents, true ) : null;
		$aliases  = is_array( $data ) ? self::normalizeAliases( $data ) : array();
		if ( $aliases ) {
			if ( ! $this->store( $aliases, 0 ) ) {
				return $aliases;
			}
		}
		update_option( self::LEGACY_IMPORTED_OPTION, true, false );
		return $aliases;
	}

	public function refresh( $displayErrors = false ) {
		$credentials = $this->settings->credentials( false );
		if ( $credentials['login'] === '' ) {
			return $this->fail( $displayErrors );
		}
		$context  = $this->context();
		$url      = add_query_arg(
			array(
				'MerchantLogin' => $credentials['login'],
				'Language'      => 'ru',
			),
			'https://auth.robokassa.ru/Merchant/WebService/Service.asmx/GetCurrencies'
		);
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return $this->fail( $displayErrors );
		}
		$aliases = $this->parse( wp_remote_retrieve_body( $response ) );
		if ( $aliases === null || $context !== $this->context() ) {
			return $this->fail( $displayErrors );
		}
		if ( ! $this->store( $aliases, time() ) ) {
			return $this->fail( $displayErrors );
		}
		update_option( self::LEGACY_IMPORTED_OPTION, true, false );
		update_option( 'robokassa_currency_labels_updated_at', time(), false );
		delete_option( 'robokassa_currency_labels_last_error' );
		return true;
	}

	public function parse( $body ) {
		if ( ! is_string( $body ) || trim( $body ) === '' || ! function_exists( 'simplexml_load_string' ) || stripos( $body, '<!DOCTYPE' ) !== false ) {
			return null;
		}
		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( $xml === false ) {
			return null;
		}
		$codes  = $xml->xpath( '//*[local-name()="Result"]/*[local-name()="Code"]' );
		$groups = $xml->xpath( '//*[local-name()="Groups"]' );
		if ( count( $codes ) !== 1 || trim( (string) $codes[0] ) !== '0' || count( $groups ) !== 1 ) {
			return null;
		}
		$data = array();
		foreach ( $groups[0]->xpath( './/*[local-name()="Currency"]' ) as $currency ) {
			$attributes = array();
			foreach ( $currency->attributes() as $name => $value ) {
				$attributes[ $name ] = (string) $value;
			}
			if ( empty( $attributes['Alias'] ) ) {
				return null;
			}
			foreach ( array( 'MinValue', 'MaxValue' ) as $field ) {
				if ( ! isset( $attributes[ $field ] ) || $attributes[ $field ] === '' ) {
					continue;
				}
				$value = str_replace( ',', '.', $attributes[ $field ] );
				if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || (float) $value < 0 ) {
					return null;
				}
			}
			if ( isset( $attributes['MinValue'], $attributes['MaxValue'] ) && $attributes['MinValue'] !== '' && $attributes['MaxValue'] !== '' && (float) str_replace( ',', '.', $attributes['MaxValue'] ) > 0
				&& (float) str_replace( ',', '.', $attributes['MinValue'] ) > (float) str_replace( ',', '.', $attributes['MaxValue'] ) ) {
				return null;
			}
			$data[] = $attributes;
		}
		return self::normalizeAliases( $data );
	}

	public static function normalizeAliases( array $data ) {
		$aliases = array();
		foreach ( $data as $key => $details ) {
			if ( ! is_array( $details ) ) {
				continue;
			}
			$rawAlias = $details['Alias'] ?? $key;
			if ( ! is_string( $rawAlias ) ) {
				continue;
			}
			$alias = strtoupper( trim( $rawAlias ) );
			if ( $alias === '' ) {
				continue;
			}
			$entry = array( 'Alias' => $alias );
			foreach ( array( 'MinValue', 'MaxValue' ) as $field ) {
				if ( isset( $details[ $field ] ) && is_scalar( $details[ $field ] ) && (string) $details[ $field ] !== '' ) {
					$value = str_replace( ',', '.', (string) $details[ $field ] );
					if ( is_numeric( $value ) && is_finite( (float) $value ) && (float) $value >= 0 ) {
						$entry[ $field ] = (string) $details[ $field ];
					}
				}
			}
			$aliases[ $alias ] = isset( $aliases[ $alias ] ) ? array_merge( $aliases[ $alias ], $entry ) : $entry;
		}
		ksort( $aliases );
		return $aliases;
	}

	private function context() {
		return hash( 'sha256', $this->settings->credentials( false )['login'] . '|' . $this->settings->get( 'robokassa_country_code', 'RU' ) );
	}

	private function store( array $aliases, $updatedAt ) {
		$record = array(
			'version'    => 1,
			'context'    => $this->context(),
			'aliases'    => $aliases,
			'updated_at' => $updatedAt,
		);
		update_option( self::OPTION, $record, false );
		return get_option( self::OPTION, null ) === $record;
	}

	private function fail( $displayErrors ) {
		update_option( 'robokassa_currency_labels_last_error', time(), false );
		if ( $displayErrors ) {
			echo esc_html( 'Robokassa: не удалось обновить способы оплаты. Используются последние корректные данные этого магазина.' );
		}
		return false;
	}
}
