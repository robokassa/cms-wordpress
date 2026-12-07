<?php
/**
 * Plugin Name: Robokassa WooCommerce
 * Description: Данный плагин добавляет на Ваш сайт метод оплаты Робокасса для WooCommerce
 * Plugin URI: https://robokassa.com/
 * Author: Robokassa
 * Author URI: https://robokassa.com
 * Version: 2.0.0
 * Requires at least: 5.7
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC tested up to: 10.8.0
 * Text Domain: robokassa
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ROBOKASSA_PLUGIN_FILE', __FILE__ );
define( 'ROBOKASSA_PLUGIN_DIR', __DIR__ );
define( 'ROBOKASSA_VERSION', '2.0.0' );
define( 'ROBOKASSA_PAYMENT_CURRENCY_LABELS_CRON_HOOK', 'robokassa_refresh_currency_labels_daily' );
if ( ! defined( 'ROBOKASSA_PAYMENT_DEBUG_STATUS' ) ) {
	define( 'ROBOKASSA_PAYMENT_DEBUG_STATUS', false );
}

spl_autoload_register(
	function ( $className ) {
		if ( strpos( $className, 'Robokassa\\Payment\\' ) !== 0 ) {
			return;
		}
		$file = ROBOKASSA_PLUGIN_DIR . '/classes/' . str_replace( '\\', '/', $className ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

\Robokassa\Payment\Plugin::boot();
