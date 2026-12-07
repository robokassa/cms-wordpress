<?php

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- файл сохраняет прежние классы шлюзов и глобальные обёртки для совместимости загрузки

class payment_robokassa_pay_method_request_main extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa';
		$this->method_title = 'Robokassa - Основная оплата';
		$this->long_name    = 'Оплата на платёжной странице Robokassa';
		$this->description  = get_option( 'RobokassaOrderPageDescription', 'Оплатить через Robokassa' );

		parent::__construct();
	}
}

class payment_robokassa_pay_method_request_podeli extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_podeli';
		$this->method_title = 'Robokassa - Подели';
		$this->long_name    = 'Оплата частями через Robokassa и сервис «Подели»';
		$this->title        = 'Robokassa Х Подели';

		parent::__construct();
	}
}

class payment_robokassa_pay_method_request_credit extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_credit';
		$this->method_title = 'Robokassa - Рассрочка или кредит';
		$this->long_name    = 'Рассрочка или кредит через Robokassa';
		$this->title        = 'Рассрочка или кредит';

		parent::__construct();
	}
}

class payment_robokassa_pay_method_request_mokka extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_mokka';
		$this->method_title = 'Robokassa - Mokka';
		$this->long_name    = 'Оплата через Robokassa и сервис Mokka';
		$this->title        = 'Robokassa X Mokka';

		parent::__construct();
	}
}

class payment_robokassa_pay_method_request_split extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_split';
		$this->method_title = 'Robokassa - Яндекс Сплит';
		$this->long_name    = 'Оплата частями через Robokassa и Яндекс Сплит';
		$this->title        = 'Robokassa X Яндекс Сплит';

		parent::__construct();
	}
}

class payment_robokassa_pay_method_request_sbp extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_sbp';
		$this->method_title = 'Robokassa - СБП';
		$this->long_name    = 'Оплата через Robokassa по Системе быстрых платежей (СБП)';
		$this->title        = 'Оплата через QR-код СБП';

		parent::__construct();
	}
}

/**
 * Возвращает конфигурацию всех способов оплаты Robokassa.
 *
 * @return array
 */
function robokassa_get_payment_methods_config() {
	return ( new \Robokassa\Payment\PaymentMethodRegistry() )->all();
}

/**
 * Возвращает описание дополнительных способов оплаты Robokassa.
 *
 * @return array
 */
function robokassa_get_optional_payment_methods_config() {
	return array_values(
		array_filter(
			robokassa_get_payment_methods_config(),
			function ( array $config ) {
				return ! empty( $config['option'] );
			}
		)
	);
}

/**
 * Возвращает конфигурацию дополнительного метода по идентификатору шлюза.
 *
 * @param string $gateway_id
 *
 * @return array
 */
function robokassa_get_optional_method_config_by_gateway( $gateway_id ) {
	return ( new \Robokassa\Payment\PaymentMethodRegistry() )->config( $gateway_id );
}

/**
 * Проверяет, включён ли дополнительный способ оплаты в настройках.
 *
 * @param array $config
 *
 * @return bool
 */
function robokassa_is_optional_method_enabled( array $config ) {
	return ! empty( $config['option'] ) && ( new \Robokassa\Payment\PaymentMethodRegistry() )->isEnabled( $config );
}

/**
 * Проверяет, доступен ли дополнительный способ оплаты для магазина.
 *
 * @param array $config
 *
 * @return bool
 */
function robokassa_is_optional_method_available( array $config ) {
	return ! empty( $config['alias'] ) && ( new \Robokassa\Payment\PaymentMethodRegistry() )->isAvailable( $config );
}

/**
 * Определяет, следует ли регистрировать дополнительный способ оплаты.
 *
 * @param array $config
 *
 * @return bool
 */
function robokassa_is_optional_method_active( array $config ) {
	return ( new \Robokassa\Payment\PaymentMethodRegistry() )->isActive( $config );
}

/**
 * Возвращает список gateway id без создания экземпляров классов.
 *
 * @return array
 */
function robokassa_get_gateway_ids() {
	return ( new \Robokassa\Payment\PaymentMethodRegistry() )->activeIds();
}

function robokassa_payment_add_WC_WP_robokassa_class( $methods = null ) {
	$methods = is_array( $methods ) ? $methods : array();
	foreach ( ( new \Robokassa\Payment\PaymentMethodRegistry() )->all() as $config ) {
		if ( ! in_array( $config['class'], $methods, true ) ) {
			$methods[] = $config['class'];
		}
	}
	return $methods;
}
