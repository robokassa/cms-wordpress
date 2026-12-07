<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true || !defined('WP_CLI')) {
	throw new RuntimeException('проверки checkout разрешены только в изолированном wp-env');
}

class Robokassa_Checkout_Request_Contract {
	private $assertions = 0;
	private $orders = array();
	private $options = array();
	private $gatewayStates = array();
	private $product;

	public function run() {
		$changes = array(
			'robokassa_country_code' => 'RU',
			'robokassa_payment_MerchantLogin' => 'checkout-fixture-merchant',
			'robokassa_payment_testshoppass1' => 'checkout-password-one',
			'robokassa_payment_testshoppass2' => 'checkout-password-two',
			'robokassa_payment_test_onoff' => 'true',
			'robokassa_payment_wc_robokassa_enabled' => 'yes',
			'robokassa_patyment_markup' => '10',
			'robokassa_payment_paymentMethod' => 'full_payment',
			'robokassa_payment_sms1_enabled' => '',
			'robokassa_payment_sms2_enabled' => '',
			'woocommerce_robokassa_settings' => array('enabled' => 'yes'),
			'woocommerce_cod_settings' => array('enabled' => 'yes', 'enable_for_virtual' => 'yes'),
			'woocommerce_currency' => 'RUB',
			'woocommerce_calc_taxes' => 'no',
			'woocommerce_enable_guest_checkout' => 'yes',
			'woocommerce_enable_signup_and_login_from_checkout' => 'no',
		);
		foreach ($changes as $key => $value) {
			$missing = new stdClass();
			$previous = get_option($key, $missing);
			$this->options[$key] = array($previous !== $missing, $previous);
			update_option($key, $value);
		}
		add_action('woocommerce_new_order', array($this, 'rememberOrder'));
		$mode = get_option('woocommerce_custom_orders_table_enabled') === 'yes' ? 'HPOS' : 'CPT';
		try {
			wc_load_cart();
			foreach (WC()->payment_gateways()->payment_gateways() as $id => $gateway) {
				if (in_array($id, array('robokassa', 'cod'), true)) {
					$this->gatewayStates[$id] = array($gateway, $gateway->enabled);
					$gateway->enabled = 'yes';
				}
			}
			$this->product = new WC_Product_Simple();
			$this->product->set_name('checkout request contract fixture');
			$this->product->set_regular_price('100');
			$this->product->set_virtual(true);
			$this->product->save();
			$GLOBALS['robokassa_wc_http_requests'] = array();
			$this->testMissingExtensionUpdateRequiresConfirmationBeforeCreatingAnOrder();
			echo 'PASS [' . $mode . '] testMissingExtensionUpdateRequiresConfirmationBeforeCreatingAnOrder' . "\n";
			$this->testSwitchToAnotherGatewayRemovesMarkupAndReturnsUpdatedCart();
			echo 'PASS [' . $mode . '] testSwitchToAnotherGatewayRemovesMarkupAndReturnsUpdatedCart' . "\n";
			$this->check($GLOBALS['robokassa_wc_http_requests'] === array(), 'checkout не должен выполнять внешнюю финансовую операцию');
			echo 'OK checkout request [' . $mode . '] assertions=' . $this->assertions . "\n";
		} finally {
			remove_action('woocommerce_new_order', array($this, 'rememberOrder'));
			if (WC()->cart) {
				WC()->cart->empty_cart();
			}
			if (WC()->session) {
				WC()->session->set('store_api_draft_order', 0);
				WC()->session->set('chosen_payment_method', '');
			}
			foreach (array_unique($this->orders) as $id) {
				$order = wc_get_order($id);
				if ($order) {
					$order->delete(true);
				}
			}
			if ($this->product && $this->product->get_id()) {
				$this->product->delete(true);
			}
			foreach ($this->gatewayStates as $previous) {
				$previous[0]->enabled = $previous[1];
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

	public function rememberOrder($id) {
		$this->orders[] = $id;
	}

	private function testMissingExtensionUpdateRequiresConfirmationBeforeCreatingAnOrder() {
		$this->freshCart('cod');
		$this->check(abs((float)WC()->cart->get_total('edit') - 100) < 0.001, 'исходная корзина должна стоить 100 без наценки');
		$response = $this->checkout('robokassa');
		$data = json_decode(wp_json_encode($response->get_data()), true);
		$this->check($response->get_status() === 409, 'первый POST должен вернуть 409: ' . wp_json_encode($data));
		$this->check(($data['code'] ?? '') === 'robokassa_cart_updated', 'ожидался конфликт суммы, а не другая ошибка checkout');
		$this->check(($data['data']['cart']['totals']['total_price'] ?? '') === '11000', 'ответ конфликта должен вернуть обновлённую корзину 110');
		$this->check(WC()->session->get('chosen_payment_method') === 'robokassa', 'метод не синхронизирован с POST');
		$this->check((int)WC()->session->get('store_api_draft_order', 0) === 0, 'устаревшая корзина не должна превратиться в draft до повторного подтверждения');
		$response = $this->checkout('robokassa');
		$data = json_decode(wp_json_encode($response->get_data()), true);
		$this->check($response->get_status() === 200, 'повторный POST должен создать заказ: ' . wp_json_encode($data));
		$this->check(($data['payment_result']['payment_status'] ?? '') === 'success', 'не получен штатный redirect для неоплаченного заказа');
		$order = wc_get_order($data['order_id'] ?? 0);
		$this->check($order instanceof WC_Order, 'не создан настоящий заказ WooCommerce');
		$this->check(abs((float)$order->get_total() - 110) < 0.001, 'создан заказ с неверной суммой');
		$this->check(abs(array_sum(array_map(static function ($fee) { return (float)$fee->get_total(); }, $order->get_fees())) - 10) < 0.001, 'заказ должен содержать наценку ровно 10');
		$this->check($order->get_payment_method() === 'robokassa', 'заказ создан с другим способом оплаты');
		$this->check($order->get_date_paid() === null && !$order->is_paid(), 'проверка не должна оплачивать заказ');
	}

	private function testSwitchToAnotherGatewayRemovesMarkupAndReturnsUpdatedCart() {
		$this->freshCart('robokassa');
		$this->check(abs((float)WC()->cart->get_total('edit') - 110) < 0.001, 'исходная корзина Robokassa должна содержать наценку');
		$response = $this->checkout('cod');
		$data = json_decode(wp_json_encode($response->get_data()), true);
		$this->check($response->get_status() === 409, 'смена на COD должна потребовать подтверждения новой суммы: ' . wp_json_encode($data));
		$this->check(($data['code'] ?? '') === 'robokassa_cart_updated', 'ожидался конфликт цены после удаления наценки');
		$this->check(($data['data']['cart']['totals']['total_price'] ?? '') === '10000', 'ответ должен вернуть корзину без наценки, сумма 100');
		$this->check(WC()->session->get('chosen_payment_method') === 'cod', 'новый способ оплаты не сохранён');
		$this->check((new Robokassa\Payment\Checkout())->cartData()['markup_applied'] === '0.00', 'наценка осталась после выбора COD');
		$this->check((int)WC()->session->get('store_api_draft_order', 0) === 0, 'конфликтный POST не должен создавать заказ');
	}

	private function freshCart($method) {
		WC()->cart->empty_cart();
		WC()->session->set('store_api_draft_order', 0);
		WC()->session->set('chosen_payment_method', $method);
		WC()->cart->add_to_cart($this->product->get_id(), 1);
		WC()->cart->calculate_totals();
	}

	private function checkout($method) {
		$address = array('first_name' => 'Fixture', 'last_name' => 'Buyer', 'company' => '', 'address_1' => 'Test address 1', 'address_2' => '', 'city' => 'Moscow', 'state' => 'Moscow', 'postcode' => '101000', 'country' => 'RU', 'email' => 'checkout-fixture@example.invalid', 'phone' => '79001234567');
		$request = new WP_REST_Request('POST', '/wc/store/v1/checkout');
		$request->set_header('Nonce', wp_create_nonce('wc_store_api'));
		$request->set_header('Content-Type', 'application/json');
		$request->set_body(wp_json_encode(array('billing_address' => $address, 'shipping_address' => $address, 'payment_method' => $method, 'payment_data' => array(), 'customer_note' => '', 'create_account' => false)));
		return rest_do_request($request);
	}

	private function check($condition, $message) {
		$this->assertions++;
		if (!$condition) {
			throw new RuntimeException($message);
		}
	}
}

(new Robokassa_Checkout_Request_Contract())->run();
