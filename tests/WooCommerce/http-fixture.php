<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true) {
	return;
}

add_filter('action_scheduler_allow_async_request_runner', static function () { return false; });

add_filter('woocommerce_prevent_automatic_wizard_redirect', '__return_true');

add_filter('pre_wp_mail', static function () { return true; });

add_filter('pre_http_request', static function ($response, $args, $url) {
	$host = (string)wp_parse_url($url, PHP_URL_HOST);
	if (!preg_match('/(?:^|\.)(?:robokassa\.(?:ru|kz|com)|roboxchange\.com)$/i', $host)) {
		return $response;
	}
	$GLOBALS['robokassa_wc_http_requests'][] = array('url' => $url, 'args' => $args);
	$fixture = $GLOBALS['robokassa_wc_http_response'] ?? null;
	if (is_callable($fixture)) {
		return $fixture($args, $url);
	}
	if ($fixture !== null) {
		return $fixture;
	}
	return new WP_Error('robokassa_test_network_blocked', 'внешние платёжные запросы отключены на тестовом стенде');
}, PHP_INT_MAX, 3);
