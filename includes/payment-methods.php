<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/gateways/class-payment-robokassa-pay-method-request-main.php';
require_once __DIR__ . '/gateways/class-payment-robokassa-pay-method-request-podeli.php';
require_once __DIR__ . '/gateways/class-payment-robokassa-pay-method-request-credit.php';
require_once __DIR__ . '/gateways/class-payment-robokassa-pay-method-request-mokka.php';
require_once __DIR__ . '/gateways/class-payment-robokassa-pay-method-request-split.php';
require_once __DIR__ . '/gateways/class-payment-robokassa-pay-method-request-sbp.php';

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
