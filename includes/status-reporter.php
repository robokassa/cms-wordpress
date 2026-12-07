<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Robokassa\Payment\Util;

/**
 * Возвращает текущую версию плагина Robokassa.
 *
 * @return string
 */
function robokassa_get_plugin_version() {
	if ( defined( 'ROBOKASSA_PAYMENT_VERSION' ) ) {
		return ROBOKASSA_PAYMENT_VERSION;
	}

	$pluginFile = ROBOKASSA_PLUGIN_FILE;

	if ( ! file_exists( $pluginFile ) ) {
		return 'unknown';
	}

	if ( ! function_exists( 'get_file_data' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$pluginData = get_file_data( $pluginFile, array( 'Version' => 'Version' ) );

	if ( empty( $pluginData['Version'] ) ) {
		return 'unknown';
	}

	return $pluginData['Version'];
}

register_activation_hook( ROBOKASSA_PLUGIN_FILE, 'robokassa_plugin_activated' );
register_deactivation_hook( ROBOKASSA_PLUGIN_FILE, 'robokassa_plugin_deactivated' );

function robokassa_plugin_activated() {
	robokassa_notify_status_change( 'enabled' );
}

function robokassa_plugin_deactivated() {
	robokassa_notify_status_change( 'disabled' );
}

function robokassa_notify_status_change( $status ) {
	if ( ! in_array( $status, array( 'enabled', 'disabled' ), true ) ) {
		return false;
	}
	$apiUrl = 'https://pulse.robokassa.com/api/module-status';
	$apiKey = 'robokassa-plugin-stat-key-3953';

	$site_url   = Util::siteUrl();
	$merchantId = get_option( 'robokassa_payment_MerchantLogin' );

	$payload = array(
		'cms'         => 'wordpress',
		'merchant_id' => $merchantId ?: 'unknown',
		'site_id'     => $site_url,
		'status'      => $status,
		'reported_at' => current_time( 'Y-m-d H:i:s' ),
		'version'     => robokassa_get_plugin_version(),
	);

	$response = wp_remote_post(
		$apiUrl,
		array(
			'headers'     => array(
				'Content-Type' => 'application/json',
				'X-API-KEY'    => $apiKey,
			),
			'body'        => wp_json_encode( $payload ),
			'timeout'     => 5,
			'redirection' => 0,
		)
	);

	if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) < 200 || (int) wp_remote_retrieve_response_code( $response ) >= 300 ) {
		return false;
	}
	robokassa_payment_DEBUG( 'module_status_reported' );
	return true;
}
