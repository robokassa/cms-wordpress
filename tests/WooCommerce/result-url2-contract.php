<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true || !defined('WP_CLI')) {
	throw new RuntimeException('проверки ResultUrl2 разрешены только в изолированном wp-env');
}

class Robokassa_Result_Url2_Contract {
	private $assertions = 0;
	private $orders = array();
	private $products = array();
	private $options = array();
	private $privateKey;
	private $publicKey;

	public function run() {
		$changes = array(
			'robokassa_country_code' => 'RU',
			'robokassa_payment_MerchantLogin' => 'result2-fixture-merchant',
			'robokassa_payment_shoppass1' => 'result2-password-one',
			'robokassa_payment_shoppass2' => 'result2-password-two',
			'robokassa_payment_testshoppass1' => 'result2-test-one',
			'robokassa_payment_testshoppass2' => 'result2-test-two',
			'robokassa_payment_test_onoff' => 'false',
			'robokassa_payment_hold_onoff' => '1',
			'robokassa_payment_paymentMethod' => 'full_payment',
			'robokassa_payment_sms1_enabled' => '',
			'robokassa_payment_sms2_enabled' => '',
			'woocommerce_calc_taxes' => 'no',
		);
		foreach ($changes as $key => $value) {
			$missing = new stdClass();
			$previous = get_option($key, $missing);
			$this->options[$key] = array($previous !== $missing, $previous);
			update_option($key, $value);
		}
		$this->privateKey = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
		$details = openssl_pkey_get_details($this->privateKey);
		$this->publicKey = $details['key'];
		$mode = get_option('woocommerce_custom_orders_table_enabled') === 'yes' ? 'HPOS' : 'CPT';
		try {
			foreach (get_class_methods($this) as $method) {
				if (strpos($method, 'test') !== 0) {
					continue;
				}
				$GLOBALS['robokassa_wc_http_requests'] = array();
				$this->$method();
				$this->check($GLOBALS['robokassa_wc_http_requests'] === array(), 'обработка подписанного ResultUrl2 не должна вызывать внешнюю финансовую операцию');
				echo 'PASS [' . $mode . '] ' . $method . "\n";
			}
			echo 'OK ResultUrl2 [' . $mode . '] assertions=' . $this->assertions . "\n";
		} finally {
			foreach ($this->orders as $id) {
				wp_clear_scheduled_hook('robokassa_cancel_payment_event', array($id));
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
			foreach ($this->options as $key => $previous) {
				if ($previous[0]) {
					update_option($key, $previous[1]);
				} else {
					delete_option($key);
				}
			}
		}
	}

	public function testHoldReplayKeepsDeadlineAndReducesStockOnlyOnce() {
		list($order, $product) = $this->order();
		$this->check(is_array((new Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa')), 'не сохранён исходный контекст');
		$handler = $this->handler();
		$jws = $this->notification($order->get_id(), 'HOLD');
		$this->check($handler->process($jws) === 'OK' . $order->get_id(), 'подписанный HOLD не принят');
		$first = wc_get_order($order->get_id())->get_meta('_robokassa_hold_expires_at', true);
		$this->check($handler->process($jws) === 'OK' . $order->get_id(), 'повтор HOLD не принят');
		$fresh = wc_get_order($order->get_id());
		$this->check($fresh->get_status() === 'on-hold', 'HOLD должен оставить заказ в ожидании подтверждения');
		$this->check($fresh->get_date_paid() === null, 'HOLD не должен присваивать дату оплаты');
		$this->check($first > time() && $first === $fresh->get_meta('_robokassa_hold_expires_at', true), 'повтор HOLD изменил срок резерва');
		$this->check(wp_next_scheduled('robokassa_cancel_payment_event', array($order->get_id())) === (int)$first, 'не сохранено расписание отмены холда');
		$this->check(wc_get_product($product->get_id())->get_stock_quantity() === 9, 'повтор HOLD повторно уменьшил остаток');
	}

	public function testResult2AndClassicConfirmationPreserveOperationAndCompletePaymentOnce() {
		global $wpdb;
		list($order, $product) = $this->order();
		$this->check(is_array((new Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa')), 'не сохранён исходный контекст');
		$this->check($this->handler()->process($this->notification($order->get_id(), 'OK')) === 'OK' . $order->get_id(), 'подписанный OK не принят');
		$fresh = wc_get_order($order->get_id());
		$this->check($fresh->get_date_paid() === null && $fresh->get_status() === 'pending', 'ResultUrl2 должен дождаться подтверждения суммы через Classic ResultURL');
		$this->check(wc_get_product($product->get_id())->get_stock_quantity() === 10, 'ResultUrl2 OK преждевременно изменил остаток');
		$operation = 'operation-' . $order->get_id();
		$this->check($fresh->get_transaction_id() === $operation, 'не сохранён transaction ID подписанной операции');
		$request = array('OutSum' => '100.00', 'InvId' => (string)$order->get_id());
		$request['SignatureValue'] = robokassa_payment_build_callback_signature($request, 'result2-password-two');
		$classic = new Robokassa\Payment\ClassicResultNotification($wpdb);
		$this->check($classic->process($request, 'wc-processing') === 'OK' . $order->get_id(), 'Classic ResultURL не завершил оплату');
		$this->check($classic->process($request, 'wc-processing') === 'OK' . $order->get_id(), 'повтор Classic ResultURL не принят');
		$fresh = wc_get_order($order->get_id());
		$this->check($fresh->get_date_paid() !== null && $fresh->is_paid(), 'не сохранён итог оплаты');
		$this->check($fresh->get_transaction_id() === $operation, 'Classic ResultURL переписал transaction ID');
		$this->check(wc_get_product($product->get_id())->get_stock_quantity() === 9, 'уведомления должны уменьшить остаток ровно один раз');
	}

	public function testReorderedStatesAndDifferentOperationDoNotReplaceAcceptedOk() {
		list($order) = $this->order();
		$handler = $this->handler();
		$now = time();
		$this->check($handler->process($this->notification($order->get_id(), 'OK', $now)) === 'OK' . $order->get_id(), 'OK не принят');
		foreach (array($now - 10, $now + 10) as $timestamp) {
			$this->check($handler->process($this->notification($order->get_id(), 'HOLD', $timestamp)) === 'OK' . $order->get_id(), 'устаревший HOLD должен быть безопасно подтверждён');
			$fresh = wc_get_order($order->get_id());
			$this->check($fresh->get_meta('_robokassa_result2_state', true) === 'OK', 'HOLD перезаписал финальный OK');
			$this->check(wp_next_scheduled('robokassa_cancel_payment_event', array($order->get_id())) === false, 'устаревший HOLD запланировал отмену');
		}
		$result = $handler->process($this->notification($order->get_id(), 'OK', $now + 20, 'different-operation'));
		$this->check(is_wp_error($result) && $result->get_error_code() === 'robokassa_result2_operation_changed', 'другая операция не должна перезаписывать исходную');
		$this->check(wc_get_order($order->get_id())->get_meta('_robokassa_operation_key', true) === 'operation-' . $order->get_id(), 'operation key изменился');
	}

	public function testTamperedSignatureAndAnotherGatewayKeepOrderAndStockUntouched() {
		list($order, $product) = $this->order();
		$jws = $this->notification($order->get_id(), 'OK');
		$segments = explode('.', $jws);
		$segments[2] = $this->base64Url(str_repeat('x', 256));
		$result = $this->handler()->process(implode('.', $segments));
		$this->check(is_wp_error($result) && $result->get_error_code() === 'robokassa_result2_bad_signature', 'поддельная подпись принята');
		$this->check(wc_get_order($order->get_id())->get_meta('_robokassa_operation_key', true) === '', 'поддельная подпись изменила metadata');
		$this->check(wc_get_product($product->get_id())->get_stock_quantity() === 10, 'поддельная подпись изменила остаток');
		$order->set_payment_method('cod');
		$order->save();
		$result = $this->handler()->process($jws);
		$this->check(is_wp_error($result) && $result->get_error_code() === 'robokassa_result2_wrong_gateway', 'подписанное уведомление затронуло чужой шлюз');
		$this->check(wc_get_order($order->get_id())->get_date_paid() === null, 'отклонённое уведомление присвоило дату оплаты');
	}

	public function testLiveNotificationCannotBeAppliedToSavedTestContext() {
		list($order) = $this->order();
		update_option('robokassa_payment_test_onoff', 'true');
		$this->check(is_array((new Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa')), 'не сохранён тестовый контекст');
		update_option('robokassa_payment_test_onoff', 'false');
		$result = $this->handler()->process($this->notification($order->get_id(), 'OK'));
		$this->check(is_wp_error($result) && $result->get_error_code() === 'robokassa_result2_wrong_context', 'боевое уведомление применено к тестовому контексту');
		$this->check(wc_get_order($order->get_id())->get_meta('_robokassa_operation_key', true) === '', 'отклонённое уведомление изменило operation key');
	}

	private function order() {
		$product = new WC_Product_Simple();
		$product->set_name('ResultUrl2 contract fixture');
		$product->set_regular_price('100');
		$product->set_manage_stock(true);
		$product->set_stock_quantity(10);
		$this->products[] = $product->save();
		$order = wc_create_order();
		$order->set_payment_method('robokassa');
		$order->set_currency('RUB');
		$order->set_billing_email('result2-fixture@example.invalid');
		$order->add_product($product, 1);
		$order->calculate_totals();
		$order->save();
		$this->orders[] = $order->get_id();
		return array($order, $product);
	}

	private function handler() {
		return new Robokassa\Payment\ResultUrl2Handler(new Robokassa\Payment\ResultUrl2Notification('result2-fixture-merchant', $this->publicKey));
	}

	private function notification($orderId, $state, $timestamp = null, $operation = null) {
		$header = $this->base64Url(wp_json_encode(array('typ' => 'JWT', 'alg' => 'RS256')));
		$payload = $this->base64Url(wp_json_encode(array(
			'header' => array('type' => 'PaymentStateNotification', 'version' => '1.0.0', 'timestamp' => (string)($timestamp ?? time())),
			'data' => array('shop' => 'result2-fixture-merchant', 'opKey' => $operation ?? 'operation-' . $orderId, 'invId' => (string)$orderId, 'state' => $state, 'paymentMethod' => 'BankCard', 'incSum' => '100.00'),
		)));
		openssl_sign($header . '.' . $payload, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);
		return $header . '.' . $payload . '.' . $this->base64Url($signature);
	}

	private function base64Url($value) {
		return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
	}

	private function check($condition, $message) {
		$this->assertions++;
		if (!$condition) {
			throw new RuntimeException($message);
		}
	}
}

(new Robokassa_Result_Url2_Contract())->run();
