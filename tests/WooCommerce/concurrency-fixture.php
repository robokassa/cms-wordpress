<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || !defined('WP_CLI')) {
	throw new RuntimeException('конкурентность проверяется только на локальном стенде');
}
$product = new WC_Product_Simple();
$product->set_name('concurrency fixture');
$product->set_regular_price('100');
$product->set_manage_stock(true);
$product->set_stock_quantity(10);
$product->save();
$order = wc_create_order();
$order->set_payment_method('robokassa');
$order->set_currency('RUB');
$order->set_billing_email('fixture@example.test');
$order->add_product($product);
$order->calculate_totals();
$order->save();
$mode = $args[0] ?? 'paid';
if ($mode === 'mismatch' && !is_array((new Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa'))) {
	throw new RuntimeException('не сохранён контекст конкурентного уведомления');
}
update_option('robokassa_concurrency_fixture', array('order_id' => $order->get_id(), 'product_id' => $product->get_id(), 'mode' => $mode));
echo 'created concurrency fixture ' . $order->get_id() . "\n";
