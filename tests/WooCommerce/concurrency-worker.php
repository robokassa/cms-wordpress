<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || !defined('WP_CLI')) {
	throw new RuntimeException('конкурентность проверяется только на локальном стенде');
}
$fixture = get_option('robokassa_concurrency_fixture');
$mismatch = ($fixture['mode'] ?? 'paid') === 'mismatch';
if ($mismatch) {
	add_filter('woocommerce_new_order_note_data', static function ($data, $args) use ($fixture) {
		if ((int)$args['order_id'] === (int)$fixture['order_id']) {
			usleep(1500000);
		}
		return $data;
	}, 10, 2);
}
add_filter('woocommerce_payment_complete_order_status', static function ($status, $orderId) use ($fixture) {
	if ((int)$orderId === (int)$fixture['order_id']) {
		usleep(1500000);
	}
	return $status;
}, 10, 2);
$request = array('OutSum' => $mismatch ? '90.00' : '100.00', 'InvId' => (string)$fixture['order_id']);
$request['SignatureValue'] = robokassa_payment_build_callback_signature($request, 'fixture-password-two');
$result = (new Robokassa\Payment\ClassicResultNotification($GLOBALS['wpdb']))->process($request, 'wc-processing');
if (is_wp_error($result)) {
	if ($mismatch && $result->get_error_code() === 'robokassa_result_context_mismatch' && $result->get_error_data() === 409) {
		echo 'CONCURRENCY_RESULT=' . $result->get_error_code() . "\n";
		return;
	}
	throw new RuntimeException($result->get_error_message());
}
echo 'CONCURRENCY_RESULT=' . $result . "\n";
