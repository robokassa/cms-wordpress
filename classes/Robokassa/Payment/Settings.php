<?php

namespace Robokassa\Payment;

class Settings {

	const MAIN_GROUP   = 'robokassa_main';
	const SMS_GROUP    = 'robokassa_sms';
	const WIDGET_GROUP = 'robokassa_widgets';

	private $definitions;

	public function get( $key, $default = null ) {
		$schema = $this->schema();
		if ( $default === null && isset( $schema[ $key ] ) ) {
			$default = $schema[ $key ]['default'];
		}
		return get_option( $key, $default );
	}

	public function flag( $key, $default = false ) {
		$value = $this->get( $key, $default );
		return in_array( $value, array( true, 1, '1', 'yes', 'true', 'on' ), true );
	}

	public function isTest() {
		return $this->flag( 'robokassa_payment_test_onoff' );
	}

	public function credentials( $mode = null ) {
		$isTest = $mode === null ? $this->isTest() : in_array( $mode, array( true, 1, '1', 'true', 'test' ), true );
		$prefix = $isTest ? 'robokassa_payment_testshoppass' : 'robokassa_payment_shoppass';
		return array(
			'login' => $this->stringOption( 'robokassa_payment_MerchantLogin' ),
			'pass1' => $this->stringOption( $prefix . '1' ),
			'pass2' => $this->stringOption( $prefix . '2' ),
			'pass3' => $isTest ? '' : $this->stringOption( 'robokassa_payment_shoppass3' ),
		);
	}

	private function stringOption( $key ) {
		$value = $this->get( $key, '' );
		return is_scalar( $value ) ? (string) $value : '';
	}

	public function register() {
		foreach ( $this->schema() as $key => $definition ) {
			register_setting(
				$definition['group'],
				$key,
				array(
					'type'              => 'string',
					'show_in_rest'      => false,
					'sanitize_callback' => function ( $value ) use ( $key ) {
						return $this->sanitize( $key, $value );
					},
				)
			);
		}
	}

	public function sanitize( $key, $value ) {
		$schema = $this->schema();
		if ( ! isset( $schema[ $key ] ) ) {
			return get_option( $key );
		}
		$definition = $schema[ $key ];
		$previous   = $this->get( $key );
		if ( $value === null ) {
			return $previous;
		}
		if ( ! is_scalar( $value ) ) {
			return $this->reject( $key, $previous );
		}
		$value = (string) $value;
		switch ( $definition['type'] ) {
			case 'choice':
				return in_array( $value, $definition['choices'], true ) ? $value : $this->reject( $key, $previous );
			case 'secret':
				return strpos( $value, "\0" ) === false ? $value : $this->reject( $key, $previous );
			case 'amount':
				$value = str_replace( ',', '.', trim( $value ) );
				return is_numeric( $value ) && is_finite( (float) $value ) && (float) $value >= 0
					? $value : $this->reject( $key, $previous );
			case 'url':
				$url = esc_url_raw( $value, array( 'http', 'https' ) );
				return $value === '' || $url !== '' ? $url : $this->reject( $key, $previous );
			case 'destination':
				if ( in_array( $value, array( 'wc_success', 'wc_checkout', 'wc_payment' ), true ) || ctype_digit( $value ) ) {
					return $value;
				}
				return $this->reject( $key, $previous );
			case 'status':
				$statuses = function_exists( 'wc_get_order_statuses' ) ? array_keys( wc_get_order_statuses() ) : array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed' );
				return in_array( $value, $statuses, true ) ? $value : $this->reject( $key, $previous );
			case 'html':
				return wp_kses_post( $value );
			case 'agreement':
				$format = str_replace( array( '%%', '%s' ), '', $value );
				if ( strpos( $format, '%' ) !== false || substr_count( $value, '%s' ) > 2 ) {
					return $this->reject( $key, $previous );
				}
				return wp_kses(
					$value,
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
			case 'radius':
				return $value === '' || preg_match( '/^(?:0|\d+(?:\.\d+)?(?:px|em|rem|%))$/D', $value )
					? $value : $this->reject( $key, $previous );
			case 'multiline':
				return sanitize_textarea_field( $value );
			default:
				return sanitize_text_field( $value );
		}
	}

	private function reject( $key, $previous ) {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'robokassa', $key, 'Robokassa: некорректное значение настройки. Предыдущее значение сохранено.', 'error' );
		}
		return $previous;
	}

	public function schema() {
		if ( $this->definitions !== null ) {
			return $this->definitions;
		}
		$schema    = array();
		$add       = function ( $key, $group, $type, $default, array $choices = array() ) use ( &$schema ) {
			$schema[ $key ] = array(
				'group'   => $group,
				'type'    => $type,
				'default' => $default,
				'choices' => $choices,
			);
		};
		$main      = self::MAIN_GROUP;
		$yesNo     = array( 'yes', 'no' );
		$trueFalse = array( 'true', 'false' );
		$add( 'robokassa_payment_wc_robokassa_enabled', $main, 'choice', 'no', $yesNo );
		$add( 'robokassa_payment_MerchantLogin', $main, 'text', '' );
		foreach ( array( 'shoppass1', 'shoppass2', 'shoppass3', 'testshoppass1', 'testshoppass2' ) as $suffix ) {
			$add( 'robokassa_payment_' . $suffix, $main, 'secret', '' );
		}
		$add( 'robokassa_payment_test_onoff', $main, 'choice', 'false', $trueFalse );
		$add( 'robokassa_country_code', $main, 'choice', 'RU', array( 'RU', 'KZ' ) );
		$add( 'robokassa_payment_sno', $main, 'choice', 'fckoff', array( 'fckoff', 'osn', 'usn_income', 'usn_income_outcome', 'envd', 'esn', 'patent' ) );
		$taxes = array_unique( array_merge( array_keys( ( new TaxManager() )->getTaxLabels( 'RU' ) ), array_keys( ( new TaxManager() )->getTaxLabels( 'KZ' ) ), array( 'vat118' ) ) );
		$add( 'robokassa_payment_tax', $main, 'choice', 'none', array_values( $taxes ) );
		foreach ( array( 'tax_source', 'payment_object_source' ) as $suffix ) {
			$add( 'robokassa_payment_' . $suffix, $main, 'choice', 'global', array( 'global', 'product' ) );
		}
		foreach ( array( 'agent_fields_enabled', 'marking_enabled' ) as $suffix ) {
			$add( 'robokassa_payment_' . $suffix, $main, 'choice', 'no', $yesNo );
		}
		foreach ( ( new PaymentMethodRegistry() )->all() as $method ) {
			if ( isset( $method['option'] ) ) {
				$add( $method['option'], $main, 'choice', 'yes', $yesNo );
			}
			$add( 'RobokassaOrderPageTitle_' . $method['gateway_id'], $main, 'text', '' );
			$add( 'RobokassaOrderPageDescription_' . $method['gateway_id'], $main, 'html', '' );
		}
		$add( 'robokassa_payment_paymentMethod', $main, 'choice', '', array_merge( array( '' ), array_keys( Helper::$paymentMethods ) ) );
		foreach ( array( 'paymentObject', 'second_check_paymentObject', 'paymentObject_shipping' ) as $suffix ) {
			$add( 'robokassa_payment_' . $suffix, $main, 'choice', '', array_merge( array( '' ), array_keys( Helper::$paymentObjects ) ) );
		}
		$add( 'robokassa_payment_paymentObject_fee', $main, 'choice', 'service', array_keys( Helper::$paymentObjects ) );
		$add( 'robokassa_patyment_markup', $main, 'amount', '0' );
		$add( 'robokassa_culture', $main, 'choice', '', array( '', 'ru', 'en' ) );
		foreach ( array( 'robokassa_iframe', 'robokassa_payment_hold_onoff' ) as $key ) {
			$add( $key, $main, 'choice', '0', array( '0', '1' ) );
		}
		$add( 'robokassa_payment_SuccessURL', $main, 'destination', 'wc_success' );
		$add( 'robokassa_payment_FailURL', $main, 'destination', 'wc_checkout' );
		$add( 'robokassa_payment_order_status_after_payment', $main, 'status', 'wc-processing' );
		$add( 'robokassa_payment_order_status_for_second_check', $main, 'status', 'wc-completed' );
		$add( 'robokassa_agreement_text', $main, 'agreement', '' );
		foreach ( array( 'robokassa_agreement_pd_link', 'robokassa_agreement_oferta_link' ) as $key ) {
			$add( $key, $main, 'url', '' );
		}
		foreach ( array( 'translit', '1_enabled', '2_enabled' ) as $suffix ) {
			$key = $suffix === 'translit' ? 'robokassa_payment_sms_translit' : 'robokassa_payment_sms' . $suffix;
			$add( $key, self::SMS_GROUP, 'choice', '', array( '', 'on' ) );
		}
		foreach ( array( 1, 2 ) as $type ) {
			$add( 'robokassa_payment_sms' . $type . '_text', self::SMS_GROUP, 'multiline', '' );
		}
		foreach ( array(
			'enabled'         => 'false',
			'show_logo'       => 'true',
			'has_second_line' => 'false',
		) as $suffix => $default ) {
			$add( 'robokassa_widget_' . $suffix, self::WIDGET_GROUP, 'choice', $default, $trueFalse );
		}
		foreach ( array(
			'robokassa_catalog_badge_enabled' => 'false',
			'robokassa_graph_enabled'         => 'true',
		) as $key => $default ) {
			$add( $key, self::WIDGET_GROUP, 'choice', $default, $trueFalse );
		}
		foreach ( array(
			'component'            => array( 'widget', 'badge' ),
			'theme'                => array( 'light', 'dark' ),
			'size'                 => array( 'm', 's' ),
			'type'                 => array( '', 'bnpl', 'credit' ),
			'description_position' => array( 'left', 'right' ),
			'color_scheme'         => array( '', 'primary', 'secondary', 'accent' ),
		) as $suffix => $choices ) {
			$add( 'robokassa_widget_' . $suffix, self::WIDGET_GROUP, 'choice', $choices[0], $choices );
		}
		$add( 'robokassa_widget_border_radius', self::WIDGET_GROUP, 'radius', '' );
		$add( 'robokassa_catalog_badge_size', self::WIDGET_GROUP, 'choice', 'xs', array( 'xs', 's' ) );
		$add( 'robokassa_catalog_badge_theme', self::WIDGET_GROUP, 'choice', 'light', array( 'light', 'dark' ) );
		$this->definitions = $schema;
		return $schema;
	}
}
