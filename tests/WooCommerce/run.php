<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true || !defined('WP_CLI')) {
	throw new RuntimeException('интеграционные тесты разрешены только в изолированном wp-env');
}

require __DIR__ . '/seed.php';
define('ROBOKASSA_WC_TEST_FILTER', $args[0] ?? '');

class Robokassa_WooCommerce_Integration
{
	private $assertions = 0;
	private $orders = array();
	private $products = array();

	private function check($condition, $message)
	{
		$this->assertions++;
		if (!$condition) {
			throw new RuntimeException($message);
		}
	}

	private function order($gateway = 'robokassa', $quantity = 1)
	{
		$product = new WC_Product_Simple();
		$product->set_name('integration product');
		$product->set_regular_price('100');
		$product->set_manage_stock(true);
		$product->set_stock_quantity(10);
		$product->save();
		$this->products[] = $product->get_id();
		$order = wc_create_order();
		$order->set_payment_method($gateway);
		$order->set_currency('RUB');
		$order->set_billing_email('fixture@example.test');
		$order->set_billing_phone('79001234567');
		$order->add_product($product, $quantity);
		$order->calculate_totals();
		$order->save();
		$this->orders[] = $order->get_id();
		return array($order, $product);
	}

	public function run()
	{
		global $wpdb;
		$mode = get_option('woocommerce_custom_orders_table_enabled') === 'yes' ? 'HPOS' : 'CPT';
		try {
			foreach (get_class_methods($this) as $method) {
				if (strpos($method, 'test') !== 0 || (ROBOKASSA_WC_TEST_FILTER !== '' && $method !== ROBOKASSA_WC_TEST_FILTER)) {
					continue;
				}
				$GLOBALS['robokassa_wc_http_requests'] = array();
				unset($GLOBALS['robokassa_wc_http_response']);
				$this->$method();
				echo 'PASS [' . $mode . '] ' . $method . "\n";
			}
			echo 'OK [' . $mode . '] assertions=' . $this->assertions . "\n";
		} finally {
			foreach ($this->orders as $id) {
				$order = wc_get_order($id);
				if ($order) {
					$order->delete(true);
				}
			}
			foreach ($this->products as $id) {
				$product = wc_get_product($id);
				if ($product) {
					$product->delete(true);
				}
			}
		}
	}

	public function testRealStorageAndGatewayRegistration()
	{
		foreach (array('activate' => array('robokassa_plugin_activated', 'robokassa_payment_wp_robokassa_activate'), 'deactivate' => array('robokassa_plugin_deactivated', 'robokassa_payment_wp_robokassa_deactivate')) as $action => $callbacks) {
			foreach ($callbacks as $callback) {
				$this->check(has_action($action . '_' . plugin_basename(ROBOKASSA_PLUGIN_FILE), $callback) !== false, 'не зарегистрирован обработчик ' . $callback . ' для основного файла плагина');
			}
		}
		$features = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_features_for_plugin(plugin_basename(ROBOKASSA_PLUGIN_FILE));
		foreach (array('custom_order_tables', 'cart_checkout_blocks') as $feature) {
			$this->check(in_array($feature, $features['compatible'], true), 'WooCommerce не распознаёт совместимость плагина с ' . $feature);
		}
		list($order) = $this->order();
		$store = $order->get_data_store()->get_current_class_name();
		$expectedHpos = get_option('woocommerce_custom_orders_table_enabled') === 'yes';
		$this->check((strpos($store, 'OrdersTable') !== false) === $expectedHpos, 'используется неожиданный datastore: ' . $store);
		$this->check(get_option('woocommerce_custom_orders_table_data_sync_enabled') === 'no', 'HPOS sync должен быть выключен');
		$gateways = WC()->payment_gateways()->payment_gateways();
		foreach (array('robokassa', 'robokassa_sbp', 'robokassa_credit', 'robokassa_podeli', 'robokassa_mokka', 'robokassa_split') as $id) {
			$this->check(isset($gateways[$id]), 'не зарегистрирован gateway ' . $id);
		}
	}

	public function testReceiptIncludesEachFeeOnceAndKeepsTotal()
	{
		list($order) = $this->order();
		$fee = new WC_Order_Item_Fee();
		$fee->set_name('fixture fee');
		$fee->set_amount(10);
		$fee->set_total(10);
		$order->add_item($fee);
		$order->calculate_totals();
		$order->save();
		$receipt = createRobokassaReceipt($order->get_id());
		$this->check(count($receipt['items']) === 2, 'сбор должен быть передан ровно один раз');
		$this->check(abs(array_sum(array_column($receipt['items'], 'sum')) - 110) < 0.001, 'сумма чека не совпадает с заказом');
	}

	public function testDeletedProductUsesSavedOrderItem()
	{
		list($order, $product) = $this->order();
		$product->delete(true);
		$receipt = createRobokassaReceipt($order->get_id());
		$this->check($receipt['items'][0]['name'] === 'integration product', 'чек должен использовать сохранённое название позиции');
	}

	public function testTaxedLinesFeesAndShippingKeepExactReceiptTotal()
	{
		update_option('woocommerce_calc_taxes', 'yes');
		try {
		list($order) = $this->order();
		$item = current($order->get_items());
		$item->set_taxes(array('total' => array(1 => '20'), 'subtotal' => array(1 => '20')));
		$item->save();
		$fee = new WC_Order_Item_Fee();
		$fee->set_name('taxable fee');
		$fee->set_total(10);
		$fee->set_taxes(array('total' => array(1 => '2')));
		$order->add_item($fee);
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title('taxable shipping');
		$shipping->set_total(5);
		$shipping->set_taxes(array('total' => array(1 => '1')));
		$order->add_item($shipping);
		$order->update_taxes();
		$order->calculate_totals(false);
		$order->save();
		$this->check((float)$order->get_total() === 138.0, 'тестовый заказ должен содержать все налоги WooCommerce');
		$builder = new Robokassa\Payment\ReceiptBuilder();
		$receipt = $builder->build($order);
		$this->check(array_column($receipt['items'], 'sum') === array('120.00', '12.00', '6.00'), 'чек потерял или перераспределил налог позиции');
		$context = (new Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa', $receipt);
		$this->check(is_array($context), 'правильный налогооблагаемый заказ отклонён при подготовке оплаты');
		$this->check(array_sum(array_column($builder->buildCapture($order)['items'], 'sum')) === 138.0, 'чек capture потерял налог');
		$this->check(array_sum(array_column($builder->buildSecond($order, new Robokassa\Payment\MarkingManager()), 'sum')) === 138.0, 'второй чек потерял налог');
		} finally {
			update_option('woocommerce_calc_taxes', 'no');
		}
	}

	public function testSubscriptionReceiptKeepsSavedFiscalAttributesPerItem()
	{
		list($order, $product) = $this->order();
		$first = current($order->get_items());
		$first->update_meta_data(Robokassa\Payment\OrderItemSnapshot::META_KEY, array('version' => 1, 'tax' => 'vat10', 'payment_object' => 'service', 'agent' => array(), 'marking_required' => false));
		$first->save();
		$second = new WC_Order_Item_Product();
		$second->set_product($product);
		$second->set_quantity(1);
		$second->set_subtotal(100);
		$second->set_total(100);
		$second->add_meta_data(Robokassa\Payment\OrderItemSnapshot::META_KEY, array('version' => 1, 'tax' => 'vat20', 'payment_object' => 'job', 'agent' => array(), 'marking_required' => false));
		$order->add_item($second);
		$order->calculate_totals();
		$order->save();
		$receipt = (new Robokassa\Payment\ReceiptBuilder())->buildSubscription($order);
		$this->check(array_column($receipt['items'], 'tax') === array('vat10', 'vat20'), 'повторный чек подменил сохранённые ставки НДС глобальной настройкой');
		$this->check(array_column($receipt['items'], 'payment_object') === array('service', 'job'), 'повторный чек подменил предметы расчёта');
		$this->check(array_sum(array_map(static function ($item) { return $item['cost'] * $item['quantity']; }, $receipt['items'])) === 200.0, 'формат cost повторного чека изменил сумму');
	}

	public function testSignedCallbackCannotPayAnotherGatewayOrder()
	{
		global $wpdb;
		list($order, $product) = $this->order('cod');
		$request = array('InvId' => (string)$order->get_id(), 'OutSum' => '100.00');
		$request['SignatureValue'] = robokassa_payment_build_callback_signature($request, 'fixture-password-two');
		$result = (new Robokassa\Payment\ClassicResultNotification($wpdb))->process($request, 'wc-processing');
		$this->check(is_wp_error($result), 'подписанный callback не должен оплачивать заказ другого шлюза');
		$this->check(wc_get_order($order->get_id())->get_date_paid() === null, 'чужой заказ получил дату оплаты');
		$this->check(wc_get_product($product->get_id())->get_stock_quantity() === 10, 'callback чужого шлюза изменил остаток');
	}

	public function testCallbackCompletesPaymentAndReducesStockOnce()
	{
		global $wpdb;
		list($order, $product) = $this->order();
		$request = array('OutSum' => '100.00', 'InvId' => (string)$order->get_id());
		$request['SignatureValue'] = robokassa_payment_build_callback_signature($request, 'fixture-password-two');
		$handler = new Robokassa\Payment\ClassicResultNotification($wpdb);
		$first = $handler->process($request, 'wc-processing');
		$this->check($first === 'OK' . $order->get_id(), 'первое уведомление не принято: ' . (is_wp_error($first) ? $first->get_error_message() : (string)$first));
		$this->check($handler->process($request, 'wc-processing') === $first, 'повторное уведомление не принято');
		$fresh = wc_get_order($order->get_id());
		$this->check($fresh->get_date_paid() !== null, 'дата оплаты не сохранена');
		$this->check($fresh->get_meta('_robokassa_result_processed', true) === 'yes', 'маркер завершения не сохранён');
		$this->check(wc_get_product($product->get_id())->get_stock_quantity() === 9, 'остаток должен уменьшиться ровно один раз');
	}

	public function testInvalidCallbackDoesNotChangeOrder()
	{
		global $wpdb;
		list($order, $product) = $this->order();
		$result = (new Robokassa\Payment\ClassicResultNotification($wpdb))->process(array('InvId' => (string)$order->get_id(), 'OutSum' => '100', 'SignatureValue' => str_repeat('0', 32)), 'wc-processing');
		$this->check(is_wp_error($result), 'неверная подпись должна отклоняться');
		$this->check(!wc_get_order($order->get_id())->is_paid(), 'неверная подпись не должна оплачивать заказ');
		$this->check(wc_get_product($product->get_id())->get_stock_quantity() === 10, 'остаток изменён неверным callback');
	}

	public function testContextMismatchNotesAreSpecificAndIdempotent()
	{
		global $wpdb;
		foreach (array('notification_amount', 'order_amount', 'composition', 'currency', 'legacy') as $case) {
			list($order, $product) = $this->order();
			$contexts = new Robokassa\Payment\PaymentContext();
			$saved = $case === 'legacy' ? null : $contexts->prepare($order, 'robokassa');
			$this->check($case === 'legacy' || is_array($saved), 'не сохранён исходный платёж');
			if ($case === 'order_amount') {
				$order->set_total(110);
			} elseif ($case === 'composition') {
				$item = current($order->get_items());
				$item->set_name('changed composition');
				$item->save();
			} elseif ($case === 'currency') {
				$order->set_currency('KZT');
			}
			$order->save();
			$before = wc_get_order_notes(array('order_id' => $order->get_id(), 'limit' => -1));
			$request = array('OutSum' => in_array($case, array('notification_amount', 'legacy'), true) ? '90.00' : '100.00', 'InvId' => (string)$order->get_id(), 'SignatureValue' => 'invalid');
			$handler = new Robokassa\Payment\ClassicResultNotification($wpdb);
			$this->check(is_wp_error($handler->process($request, 'wc-processing')), 'уведомление без подписи принято');
			$this->check(count(wc_get_order_notes(array('order_id' => $order->get_id(), 'limit' => -1))) === count($before), 'неверная подпись добавила заметку');
			for ($attempt = 0; $attempt < 3; $attempt++) {
				$request['SignatureValue'] = robokassa_payment_build_callback_signature($request, 'fixture-password-two');
				$result = $handler->process($request, 'wc-processing');
				$this->check(is_wp_error($result) && $result->get_error_code() === 'robokassa_result_context_mismatch' && $result->get_error_data() === 409, 'расхождение контекста должно отклоняться при каждой попытке');
			}
			$notes = wc_get_order_notes(array('order_id' => $order->get_id(), 'limit' => -1));
			$this->check(count($notes) === count($before) + 1, 'повтор уведомления продублировал диагностическую заметку');
			$note = current($notes);
			$reason = array('notification_amount' => 'Сумма из уведомления отличается', 'order_amount' => 'Текущая сумма заказа отличается', 'composition' => 'Состав заказа изменён', 'currency' => 'Валюта заказа изменена', 'legacy' => 'снимок исходного платежа отсутствует');
			$this->check(strpos($note->content, $reason[$case]) !== false, 'в заметке нет конкретной причины ' . $case);
			$this->check(strpos($note->content, 'Сохранённая сумма платежа: ' . ($case === 'legacy' ? 'не сохранена' : '100.00 RUB')) !== false, 'в заметке неверная сохранённая сумма');
			$this->check(strpos($note->content, 'Сумма из уведомления: ' . $request['OutSum'] . ' RUB') !== false, 'в заметке неверная сумма уведомления');
			$this->check(strpos($note->content, 'Текущая сумма заказа: ' . ($case === 'order_amount' ? '110.00' : '100.00') . ' ' . ($case === 'currency' ? 'KZT' : 'RUB')) !== false, 'в заметке неверная текущая сумма');
			$fresh = wc_get_order($order->get_id());
			$this->check($fresh->get_status() === 'pending' && $fresh->get_date_paid() === null, 'расхождение контекста отметило заказ оплаченным');
			$this->check($fresh->get_meta('_robokassa_result_processed', true) === '' && $fresh->get_meta('_robokassa_result_progress', true) === '', 'отклонённое уведомление сохранило прогресс оплаты');
			$this->check($contexts->get($fresh) === $saved, 'отклонённое уведомление перезаписало исходный снимок платежа');
			$this->check(wc_get_product($product->get_id())->get_stock_quantity() === 10, 'отклонённое уведомление уменьшило остатки');
		}
		$this->check(count($GLOBALS['robokassa_wc_http_requests']) === 0, 'диагностика уведомлений не должна обращаться к провайдеру');
	}

	public function testOtherGatewayDoesNotTriggerHoldRequests()
	{
		list($order) = $this->order('cod');
		$order->update_status('on-hold');
		update_option('robokassa_payment_hold_onoff', '1');
		$order->update_status('processing');
		$order->update_status('on-hold');
		$order->update_status('cancelled');
		$this->check(count($GLOBALS['robokassa_wc_http_requests']) === 0, 'хуки холда затронули чужой gateway');
		update_option('robokassa_payment_hold_onoff', '0');
	}

	public function testExpiredHoldDoesNotSendCancelTwice()
	{
		list($order) = $this->order();
		update_option('robokassa_payment_test_onoff', 'false');
		$order->update_status('on-hold');
		$order->update_meta_data('_robokassa_result2_state', 'HOLD');
		$order->update_meta_data('_robokassa_operation_key', 'fixture-operation');
		$order->save();
		$GLOBALS['robokassa_wc_http_response'] = array('headers' => array(), 'response' => array('code' => 200), 'body' => wp_json_encode('success: true'), 'cookies' => array(), 'filename' => null);
		robokassa_hold_cancel_after5($order->get_id());
		robokassa_hold_cancel_after5($order->get_id());
		$requests = array_filter($GLOBALS['robokassa_wc_http_requests'], static function ($request) { return strpos($request['url'], '/Payment/Cancel') !== false; });
		$this->check(count($requests) === 1, 'холд должен иметь только одну попытку Cancel');
		update_option('robokassa_payment_test_onoff', 'true');
	}


	public function testResultUrl2AcceptsHistoricalDisabledGatewayAndRejectsRegression()
	{
		list($order) = $this->order('robokassa_sbp');
		update_option('robokassa_payment_method_sbp_enabled', 'no');
		update_option('robokassa_payment_test_onoff', 'false');
		$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
		$public = openssl_pkey_get_details($key)['key'];
		$encode = static function ($value) { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); };
		$sign = static function ($state, $timestamp) use ($order, $key, $encode) {
			$header = $encode(wp_json_encode(array('alg' => 'RS256', 'typ' => 'JWT')));
			$payload = $encode(wp_json_encode(array('header' => array('type' => 'PaymentStateNotification', 'timestamp' => (string)$timestamp), 'data' => array('shop' => 'fixture-merchant', 'invId' => (string)$order->get_id(), 'opKey' => 'fixture-operation', 'state' => $state))));
			openssl_sign($header . '.' . $payload, $signature, $key, OPENSSL_ALGO_SHA256);
			return $header . '.' . $payload . '.' . $encode($signature);
		};
		$handler = new Robokassa\Payment\ResultUrl2Handler(new Robokassa\Payment\ResultUrl2Notification('fixture-merchant', $public));
		$timestamp = time();
		$hold = $sign('HOLD', $timestamp);
		$this->check($handler->process($hold) === 'OK' . $order->get_id(), 'HOLD старого выключенного gateway не принят');
		$this->check($handler->process($hold) === 'OK' . $order->get_id(), 'дубликат HOLD не принят');
		$this->check((bool)wp_next_scheduled('robokassa_cancel_payment_event', array($order->get_id())), 'таймер холда не запланирован');
		$this->check($handler->process($sign('OK', $timestamp + 1)) === 'OK' . $order->get_id(), 'новое состояние OK не принято');
		$this->check($handler->process($hold) === 'OK' . $order->get_id(), 'старое уведомление должно подтверждаться без регрессии');
		$this->check(wc_get_order($order->get_id())->get_meta('_robokassa_result2_state', true) === 'OK', 'старый HOLD откатил новое состояние');
		wp_clear_scheduled_hook('robokassa_cancel_payment_event', array($order->get_id()));
		update_option('robokassa_payment_test_onoff', 'true');
	}

	public function testHoldTimeoutPreservesOrderAndDoesNotRepeatRequest()
	{
		list($order) = $this->order();
		update_option('robokassa_payment_test_onoff', 'false');
		$order->update_status('on-hold');
		$order->update_meta_data('_robokassa_result2_state', 'HOLD');
		$order->update_meta_data('_robokassa_operation_key', 'fixture-operation');
		$order->save();
		$GLOBALS['robokassa_wc_http_response'] = new WP_Error('http_request_failed', 'fixture timeout');
		robokassa_hold_cancel_after5($order->get_id());
		robokassa_hold_cancel_after5($order->get_id());
		$this->check(wc_get_order($order->get_id())->get_status() === 'on-hold', 'неизвестный ответ отмены не должен отменять локальный заказ');
		$this->check(count($GLOBALS['robokassa_wc_http_requests']) === 1, 'неизвестный результат отмены отправлен повторно');
		update_option('robokassa_payment_test_onoff', 'true');
	}


	public function testManualCaptureWaitsForTrustedPaymentBeforeCompletingWooCommerce()
	{
		global $wpdb;
		update_option('robokassa_payment_test_onoff', 'false');
		update_option('robokassa_payment_hold_onoff', '1');
		update_option('robokassa_payment_paymentMethod', 'prepayment');
		update_option('robokassa_payment_order_status_for_second_check', 'wc-processing');
		list($order) = $this->order();
		$order->update_meta_data('_robokassa_result2_state', 'HOLD');
		$order->update_meta_data('_robokassa_operation_key', 'fixture-operation');
		$order->save();
		$order->update_status('on-hold');
		$context = (new Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa', createRobokassaReceipt($order->get_id()));
		$this->check(!is_wp_error($context), 'контекст холда не подготовлен');
		$completeCalls = 0;
		$transitionCalls = 0;
		$transition = static function ($orderId) use ($order, &$transitionCalls) {
			if ((int)$orderId === $order->get_id()) {
				$transitionCalls++;
			}
		};
		$capture = static function ($orderId) use ($order, &$completeCalls) {
			if ((int)$orderId === $order->get_id()) {
				$completeCalls++;
			}
		};
		add_action('woocommerce_payment_complete', $capture);
		add_action('woocommerce_order_status_changed', $transition, 999);
		$GLOBALS['robokassa_wc_http_response'] = static function ($args, $url) {
			$body = strpos($url, '/RoboFiscal/Receipt/Attach') !== false ? '{"ResultCode":0}' : wp_json_encode('success: true');
			return array('headers' => array(), 'response' => array('code' => 200), 'body' => $body, 'cookies' => array(), 'filename' => null);
		};
		try {
			$order->update_status('processing');
			$fresh = wc_get_order($order->get_id());
			$this->check($fresh->get_status() === 'on-hold', 'accepted Confirm не должен подтверждать оплату WooCommerce');
			$this->check($fresh->get_date_paid('edit') === null, 'автоматическая date_paid не должна остаться после запроса capture');
			$this->check($completeCalls === 0, 'payment_complete вызван до подтверждения провайдера');
			$this->check($transitionCalls === 1, 'восстановление on-hold повторно запустило сторонние status_changed hooks');
			$fiscal = array_filter($GLOBALS['robokassa_wc_http_requests'], static function ($request) { return strpos($request['url'], '/RoboFiscal/Receipt/Attach') !== false; });
			$this->check(count($fiscal) === 0, 'второй чек отправлен до фактического capture');
			$request = array('OutSum' => '100.00', 'InvId' => (string)$order->get_id());
			$request['SignatureValue'] = robokassa_payment_build_callback_signature($request, 'fixture-password-two');
			$handler = new Robokassa\Payment\ClassicResultNotification($wpdb);
			$this->check($handler->process($request, 'wc-processing') === 'OK' . $order->get_id(), 'trusted Result не завершил capture');
			$this->check($handler->process($request, 'wc-processing') === 'OK' . $order->get_id(), 'дубликат trusted Result не принят');
			$fresh = wc_get_order($order->get_id());
			$this->check($fresh->get_status() === 'processing' && $fresh->get_date_paid('edit') !== null, 'WooCommerce не завершил подтверждённый capture');
			$this->check($completeCalls === 1, 'payment_complete должен выполниться ровно один раз');
			$confirm = array_filter($GLOBALS['robokassa_wc_http_requests'], static function ($request) { return strpos($request['url'], '/Payment/Confirm') !== false; });
			$fiscal = array_filter($GLOBALS['robokassa_wc_http_requests'], static function ($request) { return strpos($request['url'], '/RoboFiscal/Receipt/Attach') !== false; });
			$this->check(count($confirm) === 1, 'trusted Result повторно отправил Confirm');
			$this->check(count($fiscal) === 1, 'второй чек должен отправиться ровно один раз после capture');
		} finally {
			remove_action('woocommerce_payment_complete', $capture);
			remove_action('woocommerce_order_status_changed', $transition, 999);
			update_option('robokassa_payment_test_onoff', 'true');
			update_option('robokassa_payment_hold_onoff', '0');
			update_option('robokassa_payment_paymentMethod', 'full_payment');
			update_option('robokassa_payment_order_status_for_second_check', 'wc-completed');
		}
	}

	public function testActionSchedulerPendingJobsSurviveDeactivation()
	{
		$this->check(did_action('action_scheduler_init') > 0, 'Action Scheduler не инициализирован');
		list($order) = $this->order();
		$hook = 'robokassa_refund_check_event';
		$args = array($order->get_id(), 'fixture-refund-request');
		$group = 'robokassa-integration';
		$id = as_schedule_single_action(time() + HOUR_IN_SECONDS, $hook, $args, $group, true);
		$this->check($id > 0, 'тестовая фоновая задача не создана');
		$jobs = new Robokassa\Payment\BackgroundJobs();
		try {
			$jobs->deactivate();
			$this->check(as_next_scheduled_action($hook, $args, $group) === false, 'задача продолжает выполняться после деактивации');
			$suspended = get_option(Robokassa\Payment\BackgroundJobs::SUSPENDED_OPTION, array());
			$matching = array_filter($suspended, static function ($job) use ($hook, $args) { return $job['hook'] === $hook && $job['args'] === $args; });
			$this->check(count($matching) === 1, 'отложенное намерение потеряно или продублировано');
			$jobs->restorePending();
			$jobs->restorePending();
			$pending = as_get_scheduled_actions(array('hook' => $hook, 'args' => $args, 'group' => $group, 'status' => 'pending', 'per_page' => -1), 'ids');
			$this->check(count($pending) === 1, 'восстановление должно создать ровно одну задачу');
			$remaining = array_filter(get_option(Robokassa\Payment\BackgroundJobs::SUSPENDED_OPTION, array()), static function ($job) use ($hook, $args) { return $job['hook'] === $hook && $job['args'] === $args; });
			$this->check(count($remaining) === 0, 'успешно восстановленное намерение не очищено');
		} finally {
			as_unschedule_all_actions($hook, $args, $group);
		}
	}


	public function testRealWooCommerceRefundObjectsTrackPartialAndFullCompletion()
	{
		list($order) = $this->order('robokassa', 2);
		update_option('robokassa_payment_test_onoff', 'false');
		$order->update_meta_data('_robokassa_operation_key', 'fixture-refund-operation');
		$order->save();
		$order->update_status('processing');
		$itemId = key($order->get_items());
		$requests = 0;
		$payloads = array();
		$GLOBALS['robokassa_wc_http_response'] = static function ($args, $url) use (&$requests, &$payloads) {
			if (strpos($url, '/Refund/Create') !== false) {
				$token = json_decode($args['body'], true);
				$segments = explode('.', $token);
				$payloads[] = json_decode(base64_decode(strtr($segments[1], '-_', '+/')), true);
				$requests++;
				$body = wp_json_encode(array('success' => true, 'requestId' => 'fixture-refund-' . $requests));
			} else {
				parse_str((string)wp_parse_url($url, PHP_URL_QUERY), $query);
				$body = wp_json_encode(array('label' => 'finished', 'requestId' => $query['id'] ?? '', 'amount' => 100));
			}
			return array('headers' => array(), 'response' => array('code' => 200), 'body' => $body, 'cookies' => array(), 'filename' => null);
		};
		try {
			$partial = wc_create_refund(array('order_id' => $order->get_id(), 'amount' => 100, 'reason' => 'fixture partial', 'line_items' => array($itemId => array('qty' => 1, 'refund_total' => 100)), 'refund_payment' => true, 'restock_items' => false));
			$this->check($partial instanceof WC_Order_Refund, 'WooCommerce не создал частичный возврат: ' . (is_wp_error($partial) ? $partial->get_error_message() : ''));
			$partial->read_meta_data(true);
			$this->check($partial->get_meta('_robokassa_refund_request_id', true) === 'fixture-refund-1', 'заявка не связана с настоящим WC_Order_Refund');
			robokassa_payment_check_refund_status($order->get_id(), 'fixture-refund-1');
			$this->check(wc_get_order($order->get_id())->get_status() === 'processing', 'частичный возврат не должен полностью возвращать заказ');
			$full = wc_create_refund(array('order_id' => $order->get_id(), 'amount' => 100, 'reason' => 'fixture remainder', 'line_items' => array($itemId => array('qty' => 1, 'refund_total' => 100)), 'refund_payment' => true, 'restock_items' => false));
			$this->check($full instanceof WC_Order_Refund, 'WooCommerce не создал возврат остатка');
			$this->check(count($payloads) === 2 && isset($payloads[0]['RefundSum'], $payloads[1]['RefundSum']) && (float)$payloads[0]['RefundSum'] === 100.0 && (float)$payloads[1]['RefundSum'] === 100.0, 'частичный возврат и возврат остатка должны передавать точные суммы в JWT');
			$this->check(wc_get_order($order->get_id())->get_status() !== 'refunded', 'полный заказ изменён до finished от провайдера');
			$gateway = WC()->payment_gateways()->payment_gateways()['robokassa'];
			$this->check($gateway->process_refund($order->get_id(), 100, 'fixture remainder') === true && $requests === 2, 'повторный refund отправил деньги повторно');
			robokassa_payment_check_refund_status($order->get_id(), 'fixture-refund-2');
			$this->check(wc_get_order($order->get_id())->get_status() === 'refunded', 'подтверждённый полный возврат не завершил заказ: ' . wp_json_encode(array('status' => wc_get_order($order->get_id())->get_status(), 'refunded' => wc_get_order($order->get_id())->get_total_refunded(), 'requests' => wc_get_order($order->get_id())->get_meta('_robokassa_refund_requests', true))));
		} finally {
			update_option('robokassa_payment_test_onoff', 'true');
		}
	}

	public function testPendingPartialRefundsAndManualRefundsWaitForProviderCompletion()
	{
		update_option('robokassa_payment_test_onoff', 'false');
		try {
			foreach (array(true, false) as $manualFirst) {
				list($order) = $this->order();
				$order->update_meta_data('_robokassa_operation_key', 'fixture-refund-boundary');
				$order->save();
				$order->update_status('processing');
				$sent = array();
				$prefix = 'boundary-' . $order->get_id() . '-';
				$GLOBALS['robokassa_wc_http_response'] = static function ($args, $url) use (&$sent, $prefix) {
					if (strpos($url, '/Refund/Create') !== false) {
						$token = json_decode($args['body'], true);
						$segments = explode('.', $token);
						$payload = json_decode(base64_decode(strtr($segments[1], '-_', '+/')), true);
						$id = $prefix . (count($sent) + 1);
						$sent[$id] = $payload;
						$body = array('success' => true, 'requestId' => $id);
					} else {
						parse_str((string)wp_parse_url($url, PHP_URL_QUERY), $query);
						$id = $query['id'];
						$body = array('label' => 'finished', 'requestId' => $id, 'amount' => $sent[$id]['RefundSum']);
					}
					return array('headers' => array(), 'response' => array('code' => 200), 'body' => wp_json_encode($body), 'cookies' => array(), 'filename' => null);
				};
				$first = wc_create_refund(array('order_id' => $order->get_id(), 'amount' => 40, 'reason' => 'first boundary refund', 'refund_payment' => !$manualFirst));
				$this->check($first instanceof WC_Order_Refund, 'первый возврат не создан');
				$last = wc_create_refund(array('order_id' => $order->get_id(), 'amount' => 60, 'reason' => 'last boundary refund', 'refund_payment' => true));
				$this->check($last instanceof WC_Order_Refund, 'последний возврат не создан');
				$this->check(wc_get_order($order->get_id())->get_status() === 'processing', 'локальный полный возврат завершил заказ до ответа провайдера');
				$payloads = array_values($sent);
				$this->check((float)$payloads[count($payloads) - 1]['RefundSum'] === 60.0, 'ручной или незавершённый возврат ошибочно уменьшил сумму у провайдера');
				$ids = array_keys($sent);
				robokassa_payment_check_refund_status($order->get_id(), $ids[count($ids) - 1]);
				if (!$manualFirst) {
					$this->check(wc_get_order($order->get_id())->get_status() === 'processing', 'заказ завершён, пока другая заявка ещё обрабатывается');
					robokassa_payment_check_refund_status($order->get_id(), $ids[0]);
				}
				$this->check(wc_get_order($order->get_id())->get_status() === 'refunded', 'подтверждённые возвраты не завершили локально полностью возвращённый заказ');
				foreach ($ids as $id) {
					wp_clear_scheduled_hook('robokassa_refund_check_event', array($order->get_id(), $id));
					if (function_exists('as_unschedule_all_actions')) {
						as_unschedule_all_actions('robokassa_refund_check_event', array($order->get_id(), $id), 'robokassa');
					}
				}
			}
		} finally {
			update_option('robokassa_payment_test_onoff', 'true');
		}
	}

	public function testRecreatedCheckoutItemsKeepPaymentContextCompatible()
	{
		global $wpdb;
		foreach (array(false, true) as $legacy) {
			foreach (array(false, true) as $changed) {
				list($order, $product) = $this->order('robokassa', 3);
				$shipping = new WC_Order_Item_Shipping();
				$shipping->set_method_title('СДЭК: Пункт выдачи');
				$shipping->set_total(0);
				$order->add_item($shipping);
				$order->calculate_totals();
				$order->save();
				$service = new Robokassa\Payment\PaymentContext();
				$receipt = createRobokassaReceipt($order);
				$context = $service->prepare($order, 'robokassa', $receipt);
				$this->check(is_array($context), 'не сохранён исходный контекст оплаты');
				if ($legacy) {
					unset($context['content_fingerprint']);
					$order->update_meta_data(Robokassa\Payment\PaymentContext::META_KEY, $context);
					$order->save_meta_data();
				}
				$oldIds = array_keys($order->get_items(array('line_item', 'shipping')));
				$order->remove_order_items();
				$order->add_product($product, 3);
				$shipping = new WC_Order_Item_Shipping();
				$shipping->set_method_title('СДЭК: Пункт выдачи');
				$shipping->set_total(0);
				$order->add_item($shipping);
				$order->calculate_totals();
				$order->save();
				if ($changed) {
					$item = current($order->get_items());
					$item->set_name('другой товар');
					$item->save();
				}
				$order = new WC_Order($order->get_id());
				$this->check($oldIds !== array_keys($order->get_items(array('line_item', 'shipping'))), 'тест не пересоздал строки в БД');
				$this->check($service->matchesAmount($order, '300.000000') === !$changed, 'ошибка проверки состава после пересоздания строк');
				$request = array('InvId' => (string)$order->get_id(), 'OutSum' => '300.000000');
				$request['SignatureValue'] = robokassa_payment_build_callback_signature($request, robokassa_payment_get_callback_password(2));
				$handler = new Robokassa\Payment\ClassicResultNotification($wpdb);
				$result = $handler->process($request, 'wc-processing');
				if ($changed) {
					$this->check(is_wp_error($result) && $result->get_error_code() === 'robokassa_result_context_mismatch', 'изменённый товар ошибочно оплачен');
					$this->check(!(new WC_Order($order->get_id()))->get_date_paid(), 'отклонённому платежу установлена дата оплаты');
				} else {
					$this->check($result === 'OK' . $order->get_id(), 'не принят платёж после пересоздания неизменного состава');
					$this->check($handler->process($request, 'wc-processing') === $result, 'повторный ResultURL не идемпотентен');
					$this->check($service->get(new WC_Order($order->get_id())) === $context, 'исходный контекст оплаты перезаписан');
					$this->check(wc_get_product($product->get_id())->get_stock_quantity() === 7, 'остатки списаны неверно или повторно');
				}
			}
		}
	}

	public function testSettingsSanitizeThroughWordPress()
	{
		if (!class_exists('Robokassa\Payment\Settings')) {
			throw new RuntimeException('Settings API компонент ещё не подключён');
		}
		$settings = new Robokassa\Payment\Settings();
		$settings->register();
		update_option('robokassa_country_code', 'RU');
		update_option('robokassa_country_code', array('invalid'));
		$this->check(get_option('robokassa_country_code') === 'RU', 'некорректная настройка не должна перезаписывать предыдущее значение');
		update_option('robokassa_payment_shoppass1', 'fixture<secret>');
		$this->check(get_option('robokassa_payment_shoppass1') === 'fixture<secret>', 'секрет не должен изменяться текстовым sanitizer');
		update_option('robokassa_payment_shoppass1', 'fixture-password-one');
	}
}

(new Robokassa_WooCommerce_Integration())->run();
