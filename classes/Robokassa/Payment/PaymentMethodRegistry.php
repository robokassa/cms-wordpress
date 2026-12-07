<?php

namespace Robokassa\Payment;

class PaymentMethodRegistry {

	private $settings;
	private $catalog;

	public function __construct( ?Settings $settings = null, ?CurrencyCatalog $catalog = null ) {
		$this->settings = $settings ?: new Settings();
		$this->catalog  = $catalog ?: new CurrencyCatalog( $this->settings );
	}

	public function all() {
		return array(
			array(
				'class'      => 'payment_robokassa_pay_method_request_main',
				'gateway_id' => 'robokassa',
				'title'      => 'Robokassa',
			),
			array(
				'class'      => 'payment_robokassa_pay_method_request_credit',
				'gateway_id' => 'robokassa_credit',
				'option'     => 'robokassa_payment_method_credit_enabled',
				'alias'      => 'OTP',
				'title'      => 'Рассрочка или кредит',
			),
			array(
				'class'      => 'payment_robokassa_pay_method_request_podeli',
				'gateway_id' => 'robokassa_podeli',
				'option'     => 'robokassa_payment_method_podeli_enabled',
				'alias'      => 'Podeli',
				'title'      => 'Robokassa Х Подели',
			),
			array(
				'class'      => 'payment_robokassa_pay_method_request_mokka',
				'gateway_id' => 'robokassa_mokka',
				'option'     => 'robokassa_payment_method_mokka_enabled',
				'alias'      => 'Mokka',
				'title'      => 'Robokassa X Mokka',
			),
			array(
				'class'      => 'payment_robokassa_pay_method_request_split',
				'gateway_id' => 'robokassa_split',
				'option'     => 'robokassa_payment_method_split_enabled',
				'alias'      => 'YandexPaySplit',
				'title'      => 'Robokassa X Яндекс Сплит',
			),
			array(
				'class'      => 'payment_robokassa_pay_method_request_sbp',
				'gateway_id' => 'robokassa_sbp',
				'option'     => 'robokassa_payment_method_sbp_enabled',
				'alias'      => 'SBP',
				'title'      => 'Оплата через QR-код СБП',
			),
		);
	}

	public function ids() {
		return array_column( $this->all(), 'gateway_id' );
	}

	public function activeIds() {
		$ids = array();
		foreach ( $this->all() as $config ) {
			if ( $this->isActive( $config ) ) {
				$ids[] = $config['gateway_id'];
			}
		}
		return $ids;
	}

	public function config( $gatewayId ) {
		foreach ( $this->all() as $config ) {
			if ( $config['gateway_id'] === $gatewayId ) {
				return $config;
			}
		}
		return array();
	}

	public function isKnown( $gatewayId ) {
		return in_array( $gatewayId, $this->ids(), true );
	}

	public function isEnabled( array $config ) {
		return empty( $config['option'] ) || $this->settings->get( $config['option'], 'yes' ) !== 'no';
	}

	public function isAvailable( array $config ) {
		if ( empty( $config['alias'] ) ) {
			return ! empty( $config['gateway_id'] ) && empty( $config['option'] );
		}
		$aliases = $this->catalog->read();
		return isset( $aliases[ strtoupper( $config['alias'] ) ] );
	}

	public function isActive( array $config ) {
		if ( empty( $config['gateway_id'] ) ) {
			return false;
		}
		if ( empty( $config['option'] ) ) {
			return true;
		}
		return $this->settings->get( 'robokassa_country_code', 'RU' ) !== 'KZ'
			&& $this->isEnabled( $config ) && $this->isAvailable( $config );
	}
}
