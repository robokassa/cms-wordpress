<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || !defined('WP_CLI')) {
	throw new RuntimeException('конкурентность проверяется только на локальном стенде');
}
$fixture = get_option('robokassa_concurrency_fixture');
$order = wc_get_order($fixture['order_id']);
$product = wc_get_product($fixture['product_id']);
try {
	$notes = wc_get_order_notes(array('order_id' => $order->get_id(), 'limit' => -1));
	if (($fixture['mode'] ?? 'paid') === 'mismatch') {
		$mismatchNotes = array_filter($notes, static function ($note) { return strpos($note->content, 'PAYMENT CONTEXT MISMATCH') !== false; });
		if ($order->get_status() !== 'pending' || $order->get_date_paid() !== null || $product->get_stock_quantity() !== 10 || count($mismatchNotes) !== 1 || $order->get_meta('_robokassa_result_processed', true) !== '' || $order->get_meta('_robokassa_result_progress', true) !== '') {
			throw new RuntimeException('два отклонённых уведомления повторили заметку или изменили оплату/остатки');
		}
		echo "PASS concurrent mismatches: one diagnostic note, no payment or stock reduction\n";
		return;
	}
	$paidNotes = array_filter($notes, static function ($note) { return $note->content === 'Заказ успешно оплачен!'; });
	if (!$order->is_paid() || $product->get_stock_quantity() !== 9 || count($paidNotes) !== 1 || $order->get_meta('_robokassa_result_processed', true) !== 'yes') {
		throw new RuntimeException('два процесса повторили эффект оплаты либо потеряли результат');
	}
	echo "PASS concurrent callbacks: one payment note and one stock reduction\n";
} finally {
	$order->delete(true);
	$product->delete(true);
	delete_option('robokassa_concurrency_fixture');
}
