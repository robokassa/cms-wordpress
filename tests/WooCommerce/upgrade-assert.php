<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true || !defined('WP_CLI')) {
	throw new RuntimeException('обновление проверяется только на локальном тестовом стенде');
}
$fixture = get_option('robokassa_upgrade_fixture_v1');
if (!is_array($fixture) || !in_array($fixture['old_version'] ?? '', array('1.9.1', '1.9.2'), true)) {
	throw new RuntimeException('не найдены исходные данные настоящей версии 1.9.1 или 1.9.2');
}
$assertions = 0;
$check = static function ($condition, $message) use (&$assertions) {
	$assertions++;
	if (!$condition) {
		throw new RuntimeException($message);
	}
};
$notes = static function (WC_Abstract_Order $order) {
	return array_map(static function ($note) {
		return array('id' => $note->id, 'content' => $note->content, 'created' => $note->date_created->getTimestamp(), 'meta' => get_comment_meta($note->id));
	}, wc_get_order_notes(array('order_id' => $order->get_id(), 'limit' => 1000, 'orderby' => 'comment_ID', 'order' => 'ASC')));
};
$checkOrder = static function (WC_Abstract_Order $order, array $snapshot) use ($check, $notes) {
	foreach ($snapshot['fields'] as $method => $expected) {
		$check(method_exists($order, $method), 'обновление изменило API исторического типа заказа: ' . $method);
		$check($order->$method() === $expected, 'обновление изменило поле ' . $method . ' заказа ' . $order->get_id());
	}
	if (array_key_exists('paid_at', $snapshot)) {
		$check(method_exists($order, 'get_date_paid'), 'обновление изменило API даты оплаты исторического заказа');
		$check(($order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : null) === $snapshot['paid_at'], 'обновление изменило дату оплаты');
	}
	$metadata = array_map(static function ($value) { return $value->get_data(); }, $order->get_meta_data());
	usort($metadata, static function ($left, $right) { return $left['id'] <=> $right['id']; });
	$check($metadata === $snapshot['meta'], 'обновление изменило историю metadata заказа ' . $order->get_id() . ': expected=' . wp_json_encode($snapshot['meta']) . '; actual=' . wp_json_encode($metadata));
	$items = array();
	foreach ($order->get_items(array('line_item', 'fee', 'shipping')) as $id => $item) {
		$data = $item->get_data();
		$data['meta_data'] = array_map(static function ($value) { return $value->get_data(); }, $item->get_meta_data());
		$items[$id] = $data;
		$check($item->get_meta('_robokassa_fiscal_snapshot', true) === '', 'обновление выдумало фискальный снимок старой позиции');
	}
	$check($items === $snapshot['items'], 'обновление изменило старые позиции или физические коды маркировки');
	$check($notes($order) === $snapshot['notes'], 'обновление изменило исторические заметки');
	$check($order->get_meta('_order_stock_reduced', true) === $snapshot['stock_reduced'], 'обновление изменило признак уменьшения остатков');
	$check($order->get_data_store()->get_current_class_name() === $snapshot['store'], 'обновление изменило хранилище заказов');
	$check($order->get_meta('_robokassa_payment_context', true) === '', 'обновление выдумало платёжный контекст старого заказа');
};
$GLOBALS['robokassa_wc_http_requests'] = array();
try {
	$features = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_features_for_plugin(plugin_basename(ROBOKASSA_PLUGIN_FILE));
	$check(in_array('custom_order_tables', $features['compatible'], true), 'после обновления WooCommerce не распознаёт совместимость с HPOS');
	foreach ($fixture['settings'] as $key => $value) {
		$check(get_option($key) === $value, 'обновление изменило настройку ' . $key);
	}
	$aliases = (new Robokassa\Payment\CurrencyCatalog())->read();
	$check(($aliases['UPGRADE']['MinValue'] ?? '') === '12.50' && !isset($aliases['LEGACY-FILE-ONLY']), 'обновление не сохранило кэш магазина');
	$check(trim(file_get_contents(WP_PLUGIN_DIR . '/robokassa-release/data/currencies.json')) === '{}', 'релиз содержит старый файловый кэш магазина');
	foreach ($fixture['orders'] as $record) {
		$order = wc_get_order($record['id']);
		$check($order instanceof WC_Abstract_Order, 'исторический заказ или возврат исчез после обновления');
		$checkOrder($order, $record['snapshot']);
	}
	foreach ($fixture['products'] as $record) {
		$product = wc_get_product($record['id']);
		$check($product instanceof WC_Product && $product->get_stock_quantity() === $record['stock'], 'обновление изменило остатки');
		$check($product->get_meta('_robokassa_tax_rate', true) === $record['tax'], 'обновление переписало исторический налоговый код товара');
		$check($product->get_meta('_robokassa_marking_required', true) === $record['marking'], 'обновление переписало признак маркировки товара');
	}
	foreach ($fixture['jobs'] as $job) {
		if ($job['engine'] === 'action_scheduler') {
			$actions = as_get_scheduled_actions(array('hook' => $job['hook'], 'args' => $job['args'], 'group' => $job['group'], 'status' => 'pending', 'per_page' => 100));
			$check(count($actions) === 1, 'обновление потеряло или продублировало отложенную проверку возврата');
			$action = reset($actions);
			$check($action->get_schedule()->get_date()->getTimestamp() === $job['at'], 'обновление изменило срок отложенной проверки возврата');
		} else {
			$check(wp_next_scheduled($job['hook'], $job['args']) === $job['at'], 'обновление потеряло или изменило cron-задачу ' . $job['hook']);
		}
	}
	$pending = wc_get_order($fixture['orders']['pending']['id']);
	$pendingItems = $pending->get_items();
	$pendingItem = reset($pendingItems);
	$check((new Robokassa\Payment\MarkingManager())->isOrderItemMarked($pendingItem), 'старый признак маркировки позиции потерян после изменения товара');
	$check((new Robokassa\Payment\TaxManager())->getItemTax($pendingItem) === 'vat7', 'путь совместимости старого заказа должен использовать текущий товар без выдуманного снимка налога');
	$handler = new Robokassa\Payment\ClassicResultNotification($GLOBALS['wpdb']);
	parse_str($fixture['callbacks']['paid'], $request);
	$check($handler->process($request, 'wc-completed') === 'OK' . $request['InvId'], 'старое подписанное уведомление оплаченного заказа больше не принимается');
	$checkOrder(wc_get_order($fixture['orders']['paid']['id']), $fixture['orders']['paid']['snapshot']);
	$check(wc_get_product($fixture['products']['paid']['id'])->get_stock_quantity() === $fixture['products']['paid']['stock'], 'повтор уведомления старого оплаченного заказа снова уменьшил остатки');
	parse_str($fixture['callbacks']['other'], $request);
	$result = $handler->process($request, 'wc-processing');
	$check(is_wp_error($result) && $result->get_error_code() === 'robokassa_result_wrong_gateway', 'старое подписанное уведомление затронуло чужой платёжный шлюз');
	$checkOrder(wc_get_order($fixture['orders']['other']['id']), $fixture['orders']['other']['snapshot']);
	parse_str($fixture['callbacks']['wrong_amount'], $request);
	$result = $handler->process($request, 'wc-processing');
	$check(is_wp_error($result) && $result->get_error_code() === 'robokassa_result_context_mismatch', 'старый заказ принимает подписанное уведомление на неверную сумму');
	$pendingAfterMismatch = wc_get_order($fixture['orders']['pending']['id']);
	$pendingSnapshot = $fixture['orders']['pending']['snapshot'];
	$mismatchNotes = $notes($pendingAfterMismatch);
	$check(count($mismatchNotes) === count($pendingSnapshot['notes']) + 1, 'старый заказ должен получить одну диагностическую заметку');
	$check(array_slice($mismatchNotes, 0, -1) === $pendingSnapshot['notes'], 'отказ изменил исторические заметки');
	$diagnostic = end($mismatchNotes);
	$check(strpos($diagnostic['content'], 'Сохранённая сумма платежа: не сохранена') !== false, 'диагностика выдумала сохранённую сумму старого платежа');
	$pendingSnapshot['notes'] = $mismatchNotes;
	$checkOrder($pendingAfterMismatch, $pendingSnapshot);
	$check(is_wp_error($handler->process($request, 'wc-processing')), 'повтор неверной суммы старого заказа должен отклоняться');
	$check($notes(wc_get_order($pending->get_id())) === $mismatchNotes, 'повтор неверной суммы продублировал заметку');
	$payments = 0;
	$pendingId = $pending->get_id();
	$countPayment = static function ($orderId) use (&$payments, $pendingId) { if ((int)$orderId === $pendingId) { $payments++; } };
	add_action('woocommerce_payment_complete', $countPayment);
	try {
		parse_str($fixture['callbacks']['pending'], $request);
		$check($handler->process($request, 'wc-processing') === 'OK' . $pendingId, 'старый ожидающий заказ не обработал исходную подпись 1.9.2');
		$first = wc_get_order($pendingId);
		$firstDate = $first->get_date_paid() ? $first->get_date_paid()->getTimestamp() : null;
		$firstNotes = $notes($first);
		$check($handler->process($request, 'wc-completed') === 'OK' . $pendingId, 'повтор старого уведомления не подтверждён');
		$fresh = wc_get_order($pendingId);
		$check($payments === 1, 'старое уведомление вызвало оплату больше одного раза');
		$check($fresh->is_paid() && $fresh->get_status() === 'processing' && $firstDate !== null && $fresh->get_date_paid()->getTimestamp() === $firstDate, 'повтор изменил итог или дату оплаты');
		$check($notes($fresh) === $firstNotes, 'повтор продублировал заметки об оплате');
		$check(wc_get_product($fixture['products']['pending']['id'])->get_stock_quantity() === $fixture['products']['pending']['stock'] - 2, 'старый ожидающий заказ уменьшил остаток не ровно на две единицы');
		$check($fresh->get_meta('_robokassa_result_processed', true) === 'yes' && $fresh->get_meta('_robokassa_payment_context', true) === '', 'обработка старого уведомления потеряла маркер или выдумала платёжный контекст');
	} finally {
		remove_action('woocommerce_payment_complete', $countPayment);
	}
	$check($GLOBALS['robokassa_wc_http_requests'] === array(), 'обновление или обработка старых уведомлений выполнили HTTP-запрос');
	$check(get_option('robokassa_data_version') === '2.0.0', 'добавочная миграция не выполнилась после старой версии');
	echo 'PASS upgrade ' . $fixture['old_version'] . ' -> 2.0 [' . (get_option('woocommerce_custom_orders_table_enabled') === 'yes' ? 'HPOS' : 'CPT') . ']: settings, authentic historical paid/pending/refund/HOLD orders, SMS/marking/tax/history, jobs and legacy callback idempotency; assertions=' . $assertions . "\n";
} finally {
	foreach ($fixture['jobs'] as $job) {
		wp_clear_scheduled_hook($job['hook'], $job['args']);
		if ($job['engine'] === 'action_scheduler' && function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions($job['hook'], $job['args'], $job['group']);
		}
	}
	foreach (array_reverse($fixture['orders']) as $record) {
		$order = wc_get_order($record['id']);
		if ($order) {
			$order->delete(true);
		}
	}
	foreach ($fixture['products'] as $record) {
		$product = wc_get_product($record['id']);
		if ($product) {
			$product->delete(true);
		}
	}
	delete_option('robokassa_upgrade_fixture_v1');
}
