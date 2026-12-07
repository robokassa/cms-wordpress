<?php

namespace Robokassa\Payment;

class Signature {

	public static function customParameters( $merchant, $invoice, $resultUrl ) {
		return array(
			'shp_label'       => 'official_wordpress',
			'Shp_merchant_id' => (string) $merchant,
			'Shp_order_id'    => (string) $invoice,
			'Shp_result_url'  => (string) $resultUrl,
		);
	}

	public static function pairs( array $parameters, $caseSensitive = false ) {
		$pairs = array();
		foreach ( $parameters as $key => $value ) {
			if ( stripos( $key, 'shp_' ) === 0 && is_scalar( $value ) ) {
				$pairs[] = $key . '=' . $value;
			}
		}
		sort( $pairs, $caseSensitive ? SORT_STRING : SORT_STRING | SORT_FLAG_CASE );
		return $pairs;
	}

	public static function paymentString( $merchant, $amount, $invoice, $password, $receipt, $hold, $resultUrl ) {
		$parts = array( $merchant, (string) $amount, (string) $invoice );
		if ( $receipt !== null && $receipt !== '' ) {
			$parts[] = $receipt;
		}
		if ( $hold ) {
			$parts[] = 'true';
		}
		if ( $resultUrl !== null && $resultUrl !== '' ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- прежнее кодирование resulturl входит в подписываемые байты классической формы
			$parts[] = urlencode( $resultUrl );
		}
		$parts[] = $password;
		return implode( ':', array_merge( $parts, self::pairs( self::customParameters( $merchant, $invoice, $resultUrl ) ) ) );
	}

	public static function callback( $amount, $invoice, $password, array $parameters, $caseSensitive = false ) {
		return strtoupper( md5( implode( ':', array_merge( array( (string) $amount, (string) $invoice, $password ), self::pairs( $parameters, $caseSensitive ) ) ) ) );
	}
}
