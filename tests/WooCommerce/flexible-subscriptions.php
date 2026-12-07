<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true || !defined('WP_CLI')) {
	throw new RuntimeException('тесты подписок разрешены только в изолированном wp-env');
}

use Robokassa\Payment\ClassicResultNotification;
use Robokassa\Payment\MarkingManager;
use Robokassa\Payment\OrderItemSnapshot;
use Robokassa\Payment\SubscriptionPaymentService;
use WPDesk\FlexibleSubscriptions\Product\SimpleSubscriptionProduct;
use WPDesk\FlexibleSubscriptions\Product\SubscriptionProductVariation;
use WPDesk\FlexibleSubscriptions\Product\VariableSubscriptionProduct;
use WPDesk\FlexibleSubscriptions\Subscription\SubscriptionFinder;

$scenario = $args[0] ?? 'lifecycle';
$orders = array();
$products = array();
$assertions = 0;
$savedOptions = array();
$check = static function ($condition, $message) use (&$assertions) {
	$assertions++;
	if (!$condition) {
		throw new RuntimeException($message);
	}
};
$trackOrder = static function ($id) use (&$orders) { $orders[] = $id; };
add_action('woocommerce_new_order', $trackOrder);
add_action('fsub/subscription/new', static function ($subscription) use (&$orders) { $orders[] = $subscription->get_id(); });

try {
	$check(class_exists(SimpleSubscriptionProduct::class), 'Flexible Subscriptions не загружен');
	foreach (array(
		'robokassa_country_code' => 'RU',
		'robokassa_payment_wc_robokassa_enabled' => 'yes',
		'robokassa_payment_MerchantLogin' => 'fixture-merchant',
		'robokassa_payment_test_onoff' => 'false',
		'robokassa_payment_shoppass1' => 'fixture-password-one',
		'robokassa_payment_shoppass2' => 'fixture-password-two',
		'robokassa_payment_sno' => 'osn',
		'robokassa_payment_tax' => 'none',
		'robokassa_payment_tax_source' => 'global',
		'robokassa_payment_paymentMethod' => 'full_payment',
		'robokassa_payment_paymentObject' => 'commodity',
		'robokassa_payment_hold_onoff' => '0',
		'robokassa_payment_sms1_enabled' => '',
		'robokassa_payment_sms2_enabled' => '',
		'robokassa_patyment_markup' => '0',
		'woocommerce_currency' => 'RUB',
		'woocommerce_calc_taxes' => 'no',
		'woocommerce_robokassa_settings' => array('enabled' => 'yes'),
	) as $key => $value) {
		$savedOptions[$key] = get_option($key, null);
		update_option($key, $value);
	}
	wp_set_current_user(1);
	wc_load_cart();
	WC()->cart->empty_cart();
	WC()->session->set('chosen_payment_method', 'robokassa');
	$product = new SimpleSubscriptionProduct();
	if ($scenario === 'variable') {
		$parentProduct = new VariableSubscriptionProduct();
		$parentProduct->set_name('Robokassa variable subscription fixture');
		$parentProduct->set_status('publish');
		$products[] = $parentProduct->save();
		$product = new SubscriptionProductVariation();
		$product->set_parent_id($parentProduct->get_id());
	}
	$product->set_name('Robokassa subscription fixture');
	$product->set_status('publish');
	$product->set_regular_price('100');
	$product->set_virtual(true);
	$product->update_meta_data('_fsb_subscription_interval', '1');
	$product->update_meta_data('_fsb_subscription_period', 'M');
	$products[] = $product->save();
	$check((bool) ($scenario === 'variable'
		? WC()->cart->add_to_cart($product->get_parent_id(), 1, $product->get_id())
		: WC()->cart->add_to_cart($product->get_id())), 'подписка не добавлена в корзину');
	WC()->cart->calculate_totals();
	$gateways = WC()->payment_gateways()->payment_gateways();
	$gateway = $gateways['robokassa'];
	$check($gateway->is_available(), 'основной шлюз недоступен для подписки');
	if ($scenario === 'hooks') {
		$check(has_action('woocommerce_scheduled_subscription_payment_robokassa') !== false, 'обработчик автосписания не зарегистрирован');
		$method = new ReflectionMethod($gateway, 'is_subscription_context');
		$method->setAccessible(true);
		$check($method->invoke($gateway), 'корзина Flexible не распознана как подписка');
	} else {
		$orderId = WC()->checkout()->create_order(array(
			'billing_first_name' => 'Fixture', 'billing_last_name' => 'Buyer',
			'billing_email' => 'fixture@example.test', 'billing_country' => 'RU',
			'payment_method' => 'robokassa',
		));
		$check(!is_wp_error($orderId), 'заказ не создан');
		$order = wc_get_order($orderId);
		do_action('woocommerce_checkout_order_processed', $orderId, array(), $order);
		$subscriptions = (new SubscriptionFinder())->find_all_by_order($order);
		$check(count($subscriptions) === 1, 'должна создаться одна подписка');
		$subscription = reset($subscriptions);
		$orders[] = $subscription->get_id();
		$check(!$subscription->is_manual(), 'подписка ошибочно создана с ручным продлением');
		ob_start();
		processRobokassaPayment($orderId, 'robokassa');
		$form = ob_get_clean();
		$check(strpos($form, 'name="recurring" value="true"') !== false, 'первый платёж не помечен рекуррентным');
		$notify = static function ($paymentOrder) use ($check) {
			global $wpdb;
			$request = array('OutSum' => wc_format_decimal($paymentOrder->get_total(), 2), 'InvId' => (string) $paymentOrder->get_id());
			$request['SignatureValue'] = robokassa_payment_build_callback_signature($request, 'fixture-password-two');
			$result = (new ClassicResultNotification($wpdb))->process($request, 'wc-processing');
			$check($result === 'OK' . $paymentOrder->get_id(), 'ResultURL не обработан: ' . (is_wp_error($result) ? $result->get_error_code() : $result));
		};
		$notify($order);
		$subscription = (new SubscriptionFinder())->find($subscription->get_id());
		$check($subscription->is_active(), 'подписка не активирована после первого платежа');
		$check(as_has_scheduled_action('fsub/subscription/payment_request/process', array('subscription' => $subscription->get_id()), 'fsb-payment-request'), 'следующий платёж не запланирован');
		$periodEnd = $subscription->get_current_period_end()->format('c');
		if ($scenario === 'snapshot') {
			update_option('robokassa_payment_tax_source', 'product');
			$product->update_meta_data('_robokassa_tax_rate', 'vat20');
			$product->save();
			foreach ($subscription->get_items() as $item) {
				$item->update_meta_data(MarkingManager::ORDER_ITEM_CODES_META_KEY, array('old-physical-code'));
				$item->update_meta_data(OrderItemSnapshot::META_KEY, array('version' => 1, 'tax' => 'vat10'));
				$item->save();
			}
		}
		$GLOBALS['robokassa_wc_http_requests'] = array();
		$GLOBALS['robokassa_wc_http_response'] = static function ($request) use ($scenario, $check, $product) {
			parse_str($request['body'], $body);
			if ($scenario === 'snapshot') {
				foreach (wc_get_order((int) $body['InvoiceID'])->get_items() as $item) {
					$check($item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY) === '', 'физические коды скопированы в повторный платёж');
					$check(OrderItemSnapshot::get($item)['tax'] === 'vat20', 'данные позиций не подготовлены до списания');
				}
				$product->update_meta_data('_robokassa_tax_rate', 'vat10');
				$product->save();
			}
			if ($scenario === 'timeout') {
				return new WP_Error('http_request_failed', 'fixture timeout');
			}
			return array('headers' => array(), 'response' => array('code' => 200), 'body' => 'OK' . $body['InvoiceID']);
		};
		do_action('fsub/subscription/payment_request/process', $subscription->get_id());
		$subscription = (new SubscriptionFinder())->find($subscription->get_id());
		$renewal = wc_get_order($subscription->get_recent_payment_request_id());
		$check($renewal instanceof WC_Order, 'заказ продления не создан');
		$orders[] = $renewal->get_id();
		if ($scenario === 'snapshot') {
			foreach ($renewal->get_items() as $item) {
				$check(OrderItemSnapshot::get($item)['tax'] === 'vat20', 'поздний хук изменил уже отправленный платёж');
			}
		}
		$requests = $GLOBALS['robokassa_wc_http_requests'];
		$check(count($requests) === 1, 'ожидался один запрос автосписания, получено ' . count($requests));
		$state = wc_get_order($renewal->get_id())->get_meta(SubscriptionPaymentService::META_KEY);
		$check(($state['status'] ?? '') === ($scenario === 'timeout' ? 'uncertain' : 'accepted'), 'неожиданное состояние запроса автосписания');
		parse_str($requests[0]['args']['body'], $body);
		$check((int) $body['PreviousInvoiceID'] === $orderId, 'автосписание привязано не к исходному платежу');
		$check(!$renewal->is_paid(), 'принятие запроса ошибочно отмечено оплатой');
		$check($subscription->get_current_period_end()->format('c') === $periodEnd, 'период продлён до подтверждения оплаты');
		do_action('woocommerce_scheduled_subscription_payment_robokassa', $renewal->get_total(), $renewal);
		$check(count($GLOBALS['robokassa_wc_http_requests']) === 1, 'повторный вызов отправил дополнительное списание');
		if ($scenario === 'timeout') {
			$check(wc_get_order($renewal->get_id())->get_meta(SubscriptionPaymentService::META_KEY)['status'] === 'uncertain', 'таймаут не сохранён как неизвестный результат');
		}
		if ($scenario === 'cancel-before-callback') {
			$subscription->cancel(new DateTimeImmutable('now', new DateTimeZone('UTC')));
			$subscription->cancel(new DateTimeImmutable('now', new DateTimeZone('UTC')));
			$subscription->save();
			$check($subscription->get_status() === 'cancelled', 'подписка не отменена окончательно');
			$notify($renewal);
			$check((new SubscriptionFinder())->find($subscription->get_id())->get_status() === 'cancelled', 'поздний платёж возобновил отменённую подписку');
			do_action('fsub/subscription/payment_request/process', $subscription->get_id());
			$check(count($GLOBALS['robokassa_wc_http_requests']) === 1, 'отменённая подписка отправила новый платёж');
			echo 'PASS flexible/' . $scenario . ' assertions=' . $assertions . "\n";
			return;
		}
		$notify($renewal);
		$subscription = (new SubscriptionFinder())->find($subscription->get_id());
		$check($subscription->is_active(), 'подписка не активна после оплаты продления');
		$nextPeriod = $subscription->get_current_period_end()->format('c');
		$check($nextPeriod > $periodEnd, 'период подписки не продлён');
		$check(as_next_scheduled_action('fsub/subscription/payment_request/process', array('subscription' => $subscription->get_id()), 'fsb-payment-request') === $subscription->get_current_period_end()->getTimestamp(), 'следующий платёж не перенесён на новый период');
		$notify($renewal);
		$check((new SubscriptionFinder())->find($subscription->get_id())->get_current_period_end()->format('c') === $nextPeriod, 'повторный ResultURL повторно продлил период');
		$subscription = (new SubscriptionFinder())->find($subscription->get_id());
		$subscription->cancel(new DateTimeImmutable('now', new DateTimeZone('UTC')));
		$subscription->save();
		do_action('fsub/subscription/payment_request/process', $subscription->get_id());
		$check(count($GLOBALS['robokassa_wc_http_requests']) === 1, 'отменённая подписка отправила новое списание: ' . $subscription->get_status() . ' ' . wp_json_encode(array_column($GLOBALS['robokassa_wc_http_requests'], 'url')));
	}
	echo 'PASS [' . (get_option('woocommerce_custom_orders_table_enabled') === 'yes' ? 'HPOS' : 'CPT') . '] flexible/' . $scenario . ' assertions=' . $assertions . "\n";
} finally {
	WC()->cart && WC()->cart->empty_cart();
	foreach (array_reverse(array_unique($orders)) as $id) {
		$entity = wc_get_order($id);
		if ($entity) {
			if ($entity instanceof WPDesk\FlexibleSubscriptions\Subscription\Subscription) {
				foreach (array('fsub/subscription/payment_request/process' => 'fsb-payment-request', 'fsub/subscription/cancel' => 'fsb-subscription-cancel', 'fsub/subscription/expire' => 'fsb-subscription-expire') as $hook => $group) {
					as_unschedule_all_actions($hook, array('subscription' => $id), $group);
				}
			}
			$entity->delete(true);
		}
	}
	foreach (array_reverse($products) as $id) {
		$product = wc_get_product($id);
		if ($product) {
			$product->delete(true);
		}
	}
	foreach ($savedOptions as $key => $value) {
		$value === null ? delete_option($key) : update_option($key, $value);
	}
}
