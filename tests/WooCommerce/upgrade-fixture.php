<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true || !defined('WP_CLI')) {
	throw new RuntimeException('обновление проверяется только на локальном тестовом стенде');
}
$header = get_file_data(WP_PLUGIN_DIR . '/robokassa-release/wp_robokassa.php', array('version' => 'Version'));
if (!in_array($header['version'], array('1.9.1', '1.9.2'), true) || class_exists('Robokassa\\Payment\\PaymentContext', false)) {
	throw new RuntimeException('исходные данные должны создаваться настоящим плагином 1.9.1 или 1.9.2');
}
delete_option('robokassa_data_version');
delete_option('robokassa_suspended_jobs');
$GLOBALS['robokassa_wc_http_requests'] = array();
$settings = array(
	'robokassa_payment_MerchantLogin' => 'upgrade-fixture-merchant',
	'robokassa_payment_shoppass1' => ' upgrade-fixture-secret-one +&" ',
	'robokassa_payment_shoppass2' => ' upgrade-fixture-secret-two +&" ',
	'robokassa_payment_shoppass3' => 'upgrade-fixture-secret-three',
	'robokassa_payment_testshoppass1' => 'upgrade-fixture-test-one',
	'robokassa_payment_testshoppass2' => 'upgrade-fixture-test-two',
	'robokassa_country_code' => 'RU',
	'robokassa_payment_test_onoff' => 'false',
	'robokassa_payment_hold_onoff' => '0',
	'robokassa_payment_wc_robokassa_enabled' => 'yes',
	'robokassa_payment_paymentMethod' => 'full_payment',
	'robokassa_payment_tax_source' => 'product',
	'robokassa_payment_tax' => 'vat118',
	'robokassa_payment_marking_enabled' => 'yes',
	'robokassa_payment_sms1_enabled' => '',
	'robokassa_payment_sms2_enabled' => '',
	'robokassa_payment_sms1_text' => 'Исторический шаблон + & <заказ>',
	'robokassa_payment_sms2_text' => 'Историческое уведомление о выполнении',
	'robokassa_payment_sms_translit' => 'on',
	'RobokassaOrderPageTitle_robokassa_sbp' => 'Историческое название СБП',
	'robokassa_agreement_text' => 'Исторический текст согласия %s %s',
	'woocommerce_calc_taxes' => 'no',
);
foreach ($settings as $key => $value) {
	update_option($key, $value);
}
$catalog = array('version' => 1, 'context' => hash('sha256', 'upgrade-fixture-merchant|RU'), 'aliases' => array('UPGRADE' => array('Alias' => 'UPGRADE', 'MinValue' => '12.50')), 'updated_at' => 123);
update_option('robokassa_currency_catalog', $catalog, false);
file_put_contents(WP_PLUGIN_DIR . '/robokassa-release/data/currencies.json', wp_json_encode(array('LEGACY-FILE-ONLY' => array('Alias' => 'LEGACY-FILE-ONLY'))));

function robokassa_upgrade_fixture_order($name, $gateway, $quantity, $stock) {
	$product = new WC_Product_Simple();
	$product->set_name('upgrade 1.9.2 ' . $name);
	$product->set_regular_price('100');
	$product->set_manage_stock(true);
	$product->set_stock_quantity($stock);
	$product->update_meta_data('_robokassa_tax_rate', 'vat118');
	$product->update_meta_data('_robokassa_marking_required', 'yes');
	$product->save();
	$order = wc_create_order();
	$order->set_payment_method($gateway);
	$order->set_currency('RUB');
	$order->set_billing_email('upgrade-fixture@example.invalid');
	$order->set_billing_phone('79001234567');
	$itemId = $order->add_product($product, $quantity);
	$item = $order->get_item($itemId);
	$marking = new Robokassa\Payment\MarkingManager();
	$marking->snapshotOrderItem($item, '', array('data' => $product));
	$codes = array();
	for ($i = 1; $i <= $quantity; $i++) {
		$codes[] = base64_encode('010460123456789021' . $name . $i . chr(29) . '91legacy+&');
	}
	$item->update_meta_data('_robokassa_marking_codes', $marking->decodeCodes($codes));
	$item->save();
	$order->calculate_totals();
	$order->update_meta_data('_upgrade_merchant_data', array('zero' => '000.00', 'flags' => array(false, 0, '0'), 'text' => 'старые данные + &'));
	$order->save();
	$order->add_order_note('Историческая заметка плагина 1.9.2: ' . $name);
	return array($order, $product);
}

function robokassa_upgrade_fixture_callback(WC_Order $order, $amount = null) {
	$request = array('OutSum' => $amount ?? wc_format_decimal($order->get_total(), 2), 'InvId' => (string)$order->get_id());
	$request['SignatureValue'] = robokassa_payment_build_callback_signature($request, get_option('robokassa_payment_shoppass2'));
	return http_build_query($request);
}

function robokassa_upgrade_fixture_snapshot(WC_Abstract_Order $order) {
	$fields = array();
	foreach (array('get_type', 'get_payment_method', 'get_status', 'get_currency', 'get_total', 'get_transaction_id', 'get_parent_id', 'get_customer_id', 'get_amount', 'get_reason', 'get_refunded_by') as $method) {
		if (method_exists($order, $method)) {
			$fields[$method] = $order->$method();
		}
	}
	if ($order instanceof WC_Order && method_exists($order, 'get_total_refunded')) {
		$fields['get_total_refunded'] = $order->get_total_refunded();
	}
	$meta = array_map(static function ($value) { return $value->get_data(); }, $order->get_meta_data());
	usort($meta, static function ($left, $right) { return $left['id'] <=> $right['id']; });
	$items = array();
	foreach ($order->get_items(array('line_item', 'fee', 'shipping')) as $id => $item) {
		$data = $item->get_data();
		$data['meta_data'] = array_map(static function ($value) { return $value->get_data(); }, $item->get_meta_data());
		$items[$id] = $data;
	}
	$notes = array_map(static function ($note) {
		return array('id' => $note->id, 'content' => $note->content, 'created' => $note->date_created->getTimestamp(), 'meta' => get_comment_meta($note->id));
	}, wc_get_order_notes(array('order_id' => $order->get_id(), 'limit' => 1000, 'orderby' => 'comment_ID', 'order' => 'ASC')));
	$snapshot = array('fields' => $fields, 'meta' => $meta, 'items' => $items, 'notes' => $notes, 'stock_reduced' => $order->get_meta('_order_stock_reduced', true), 'store' => $order->get_data_store()->get_current_class_name());
	if ($order instanceof WC_Order && method_exists($order, 'get_date_paid')) {
		$snapshot['paid_at'] = $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : null;
	}
	return $snapshot;
}

list($paid, $paidProduct) = robokassa_upgrade_fixture_order('paid', 'robokassa_sbp', 1, 10);
list($pending, $pendingProduct) = robokassa_upgrade_fixture_order('pending', 'robokassa', 2, 20);
list($other, $otherProduct) = robokassa_upgrade_fixture_order('other', 'cod', 1, 30);
list($hold, $holdProduct) = robokassa_upgrade_fixture_order('hold', 'robokassa', 1, 40);
$pendingProduct->update_meta_data('_robokassa_tax_rate', 'vat7');
$pendingProduct->delete_meta_data('_robokassa_marking_required');
$pendingProduct->save();
$callbacks = array('paid' => robokassa_upgrade_fixture_callback($paid), 'pending' => robokassa_upgrade_fixture_callback($pending), 'other' => robokassa_upgrade_fixture_callback($other), 'wrong_amount' => robokassa_upgrade_fixture_callback($pending, '200.01'));
parse_str($callbacks['paid'], $paidRequest);
$result = (new Robokassa\Payment\ClassicResultNotification($GLOBALS['wpdb']))->process($paidRequest, 'wc-processing');
if ($result !== 'OK' . $paid->get_id() || !wc_get_order($paid->get_id())->get_date_paid() || wc_get_product($paidProduct->get_id())->get_stock_quantity() !== 9) {
	throw new RuntimeException('исходный обработчик 1.9.2 не создал настоящий оплаченный заказ');
}
$paid = wc_get_order($paid->get_id());
$paid->update_meta_data('_robokassa_operation_key', 'upgrade-existing-operation');
$paid->update_meta_data('_robokassa_second_receipt_sent', 'yes');
$paid->update_meta_data('_robokassa_second_receipt_operation_id', 123456789);
$paid->save();
$smsApi = new class('fixture', 'one', 'two') extends Robokassa\Payment\RobokassaPayAPI {
	public function sendSms($phone, $message) { return true; }
};
foreach (array(1, 2) as $type) {
	$sms = new Robokassa\Payment\RobokassaSms(new Robokassa\Payment\RoboDataBase($GLOBALS['wpdb']), $smsApi, '79001234567', 'historical fixture', false, $paid->get_id(), $type);
	if ($sms->send() !== true) {
		throw new RuntimeException('исходный SMS-компонент не сохранил исторический маркер');
	}
}
$refund = wc_create_refund(array('order_id' => $paid->get_id(), 'amount' => '25', 'reason' => 'upgrade legacy fixture', 'refund_payment' => false, 'restock_items' => false));
if (is_wp_error($refund)) {
	throw new RuntimeException('не создан локальный исторический возврат WooCommerce');
}
$gateway = new class() extends Robokassa\Payment\WC_WP_robokassa {
	public function __construct() { $this->id = 'robokassa_sbp'; }
	protected function getRefundApi() {
		return new class('fixture', 'two', 'three') extends Robokassa\Payment\RefundApi {
			public function create($operationKey, $amount = null, array $invoiceItems = array()) {
				return array('success' => true, 'requestId' => 'c4e9f9c6-584e-45a5-9e3c-766e38fdc276');
			}
		};
	}
};
if ($gateway->process_refund($paid->get_id(), 25, 'upgrade legacy fixture') !== true) {
	throw new RuntimeException('исходный шлюз не сохранил историю локального возврата');
}
$refundArgs = array($paid->get_id(), 'c4e9f9c6-584e-45a5-9e3c-766e38fdc276');
if (function_exists('as_unschedule_all_actions')) {
	as_unschedule_all_actions('robokassa_refund_check_event', $refundArgs, 'robokassa');
} else {
	wp_clear_scheduled_hook('robokassa_refund_check_event', $refundArgs);
}
$refundSchedule = robokassa_schedule_refund_status_check($paid->get_id(), $refundArgs[1], 6 * HOUR_IN_SECONDS);
$scheduled = array('hook' => 'robokassa_refund_check_event', 'args' => $refundArgs, 'group' => 'robokassa', 'engine' => function_exists('as_schedule_single_action') ? 'action_scheduler' : 'wp_cron');
if ($scheduled['engine'] === 'action_scheduler') {
	$action = ActionScheduler::store()->fetch_action($refundSchedule);
	$scheduled['at'] = $action->get_schedule()->get_date()->getTimestamp();
} else {
	$scheduled['at'] = wp_next_scheduled($scheduled['hook'], $refundArgs);
}
$hold->update_meta_data('_robokassa_operation_key', 'upgrade-hold-operation');
$hold->update_meta_data('_robokassa_result2_state', 'HOLD');
$hold->update_meta_data('_robokassa_result2_timestamp', time() - 60);
$hold->set_transaction_id('upgrade-hold-operation');
$hold->update_status('on-hold');
$holdAt = time() + 5 * DAY_IN_SECONDS;
wp_schedule_single_event($holdAt, 'robokassa_cancel_payment_event', array($hold->get_id()));
$unrelatedAt = time() + 7 * HOUR_IN_SECONDS;
wp_schedule_single_event($unrelatedAt, 'other_upgrade_fixture_event', array($paid->get_id()));
$fixture = array('old_version' => $header['version'], 'settings' => $settings, 'callbacks' => $callbacks, 'orders' => array(), 'products' => array(), 'jobs' => array($scheduled, array('hook' => 'robokassa_cancel_payment_event', 'args' => array($hold->get_id()), 'engine' => 'wp_cron', 'at' => $holdAt), array('hook' => 'other_upgrade_fixture_event', 'args' => array($paid->get_id()), 'engine' => 'wp_cron', 'at' => $unrelatedAt)));
foreach (array('paid' => $paid, 'pending' => $pending, 'other' => $other, 'hold' => $hold, 'refund' => $refund) as $name => $order) {
	$order = wc_get_order($order->get_id());
	$fixture['orders'][$name] = array('id' => $order->get_id(), 'snapshot' => robokassa_upgrade_fixture_snapshot($order));
}
foreach (array('paid' => $paidProduct, 'pending' => $pendingProduct, 'other' => $otherProduct, 'hold' => $holdProduct) as $name => $product) {
	$product = wc_get_product($product->get_id());
	$fixture['products'][$name] = array('id' => $product->get_id(), 'stock' => $product->get_stock_quantity(), 'tax' => $product->get_meta('_robokassa_tax_rate', true), 'marking' => $product->get_meta('_robokassa_marking_required', true));
}
if ($GLOBALS['robokassa_wc_http_requests'] !== array()) {
	throw new RuntimeException('подготовка обновления не должна выполнять HTTP-запросы');
}
update_option('robokassa_upgrade_fixture_v1', $fixture, false);
echo 'upgrade ' . $header['version'] . ' fixture saved: historical paid/pending/other/hold/refund, raw callbacks, SMS, marking, legacy tax and pending jobs' . "\n";
