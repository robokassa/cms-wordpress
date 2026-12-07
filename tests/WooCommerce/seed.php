<?php

if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true || !defined('WP_CLI')) {
	throw new RuntimeException('тестовые данные разрешены только в изолированном wp-env');
}

$options = array(
	'robokassa_country_code' => 'RU',
	'robokassa_payment_wc_robokassa_enabled' => 'yes',
	'robokassa_payment_MerchantLogin' => 'fixture-merchant',
	'robokassa_payment_test_onoff' => 'true',
	'robokassa_payment_testshoppass1' => 'fixture-password-one',
	'robokassa_payment_testshoppass2' => 'fixture-password-two',
	'robokassa_payment_shoppass1' => 'fixture-password-one',
	'robokassa_payment_shoppass2' => 'fixture-password-two',
	'robokassa_payment_shoppass3' => 'fixture-password-three',
	'robokassa_payment_sno' => 'osn',
	'robokassa_payment_tax' => 'none',
	'robokassa_payment_paymentMethod' => 'full_payment',
	'robokassa_payment_paymentObject' => 'commodity',
	'robokassa_iframe' => '0',
	'robokassa_patyment_markup' => '0',
	'robokassa_payment_hold_onoff' => '0',
	'robokassa_payment_sms1_enabled' => '',
	'robokassa_payment_sms2_enabled' => '',
	'robokassa_graph_enabled' => 'false',
	'woocommerce_robokassa_settings' => array('enabled' => 'yes'),
	'woocommerce_default_country' => 'RU',
	'woocommerce_currency' => 'RUB',
	'woocommerce_calc_taxes' => 'no',
	'woocommerce_enable_guest_checkout' => 'yes',
	'woocommerce_coming_soon' => 'no',
	'woocommerce_store_pages_only' => 'no',
	'woocommerce_enable_checkout_login_reminder' => 'no',
);
foreach ($options as $key => $value) {
	update_option($key, $value);
}
$productId = wc_get_product_id_by_sku('robokassa-browser-fixture');
$product = $productId ? wc_get_product($productId) : new WC_Product_Simple();
$product->set_name('Robokassa browser fixture');
$product->set_sku('robokassa-browser-fixture');
$product->set_status('publish');
$product->set_regular_price('100');
$product->set_virtual(true);
$product->set_manage_stock(false);
$productId = $product->save();
$blockContent = new ReflectionMethod(WC_Install::class, 'get_checkout_block_content');
$blockContent->setAccessible(true);
$pages = array();
foreach (array('classic' => '[woocommerce_checkout]', 'blocks' => $blockContent->invoke(null)) as $type => $content) {
	$slug = 'robokassa-' . $type;
	$page = get_page_by_path($slug);
	$pages[$type] = wp_insert_post(array(
		'ID' => $page ? $page->ID : 0,
		'post_type' => 'page',
		'post_status' => 'publish',
		'post_name' => $slug,
		'post_title' => 'Robokassa ' . $type . ' checkout',
		'post_content' => $content,
	));
}
update_option('woocommerce_checkout_page_id', $pages['classic']);
wp_set_password('password', 1);
$state = array('productId' => $productId, 'classicId' => $pages['classic'], 'blocksId' => $pages['blocks'], 'classicUrl' => get_permalink($pages['classic']), 'blocksUrl' => get_permalink($pages['blocks']));
echo 'ROBOKASSA_FIXTURES=' . wp_json_encode($state) . "\n";
