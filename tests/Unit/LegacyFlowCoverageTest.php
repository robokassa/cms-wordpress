<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\PaymentContext;
use Robokassa\Payment\Plugin;
use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/WordPressBoundaryFixtures.php';

class LegacyFlowCoverageTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant', 'robokassa_payment_shoppass1' => 'pass1', 'robokassa_payment_shoppass2' => 'pass2', 'robokassa_graph_enabled' => 'true', 'robokassa_payment_wc_robokassa_enabled' => 'yes', 'robokassa_culture' => '', 'robokassa_payment_sno' => 'osn', 'robokassa_payment_tax' => 'none', 'robokassa_payment_hold_onoff' => '0', 'robokassa_iframe' => '0'));
		$GLOBALS['robokassa_test_page_flags'] = array();
		$GLOBALS['robokassa_test_query_vars'] = array();
		$GLOBALS['robokassa_test_current_user_can'] = true;
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'total' => 100, 'status' => 'pending', 'currency' => 'RUB', 'order_key' => 'private-key', 'payment_method' => 'robokassa', 'billing_email' => 'buyer@example.test', 'items' => array(new \WC_Order_Item_Product(new \WC_Product('товар'), 1, 100)));
	}

	private function output(callable $callback): string {
		ob_start();
		try { $callback(); return ob_get_contents(); } finally { ob_end_clean(); }
	}

	public function testGraphHtmlIsScopedToSupportedMethodsAndEscapesMerchant(): void {
		$GLOBALS['robokassa_test_wc']->cart = new LegacyGraphCart('123,45');
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'shop" & merchant'));
		$html = \robokassa_get_payment_graph_html('robokassa_podeli');
		$this->assertStringContainsString('merchantLogin="shop&quot; &amp; merchant"', $html);
		$this->assertStringContainsString('outSum="123.45"', $html);
		$this->assertStringContainsString('paymentMethod="Podeli"', $html);
		$this->assertSame('', \robokassa_get_payment_graph_html('robokassa'));
		$this->assertSame($html, \robokassa_append_payment_graph_to_description($html, 'robokassa_podeli'));
		$this->assertSame('description' . "\n" . $html, \robokassa_append_payment_graph_to_description('description', 'robokassa_podeli'));
		$this->setOptions(array('robokassa_payment_MerchantLogin' => ''));
		$this->assertSame('', \robokassa_get_payment_graph_html('robokassa_podeli'));
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant', 'robokassa_graph_enabled' => 'false'));
		$this->assertSame('', \robokassa_get_payment_graph_html('robokassa_podeli'));
	}

	public function testGraphAmountUsesOrderOnlyWithMatchingKeyAndFallsBackToCart(): void {
		$GLOBALS['robokassa_test_page_flags']['is_checkout_pay_page'] = true;
		$GLOBALS['robokassa_test_query_vars']['order-pay'] = 42;
		$_GET['key'] = 'private-key';
		$this->assertSame(100.0, \robokassa_get_checkout_graph_amount());
		$_GET['key'] = 'wrong';
		$this->assertNull(\robokassa_get_checkout_graph_amount());
		$GLOBALS['robokassa_test_wc']->cart = new LegacyGraphCart('75,50');
		$this->assertSame(75.5, \robokassa_get_checkout_graph_amount());
		$GLOBALS['robokassa_test_wc']->cart = new LegacyGraphCart('');
		$this->assertNull(\robokassa_get_checkout_graph_amount());
		$GLOBALS['robokassa_test_page_flags'] = array();
		$GLOBALS['robokassa_test_wc']->cart = null;
		$this->assertSame('', \robokassa_get_payment_graph_html('robokassa_mokka'));
		$GLOBALS['robokassa_test_wc']->cart = new LegacyGraphCart(0);
		$this->assertSame('', \robokassa_get_payment_graph_html('robokassa_mokka'));
	}

	public function testGraphAllowedHtmlOnlyExtendsPostContext(): void {
		$original = array('a' => array('href' => true), 'div' => false);
		$this->assertSame($original, \robokassa_allow_graph_html($original, 'data'));
		$allowed = \robokassa_allow_graph_html($original, 'post');
		$this->assertSame(array('class' => true), $allowed['div']);
		$this->assertSame(array('merchantlogin' => true, 'outsum' => true, 'paymentmethod' => true, 'class' => true), $allowed['robokassa-graph']);
		$this->assertSame($original['a'], $allowed['a']);
	}

	public function testRedirectTrackingRequiresOrderKeyAndOptInPaymentMethod(): void {
		$this->assertNull(\robokassa_prepare_redirect_config());
		$GLOBALS['robokassa_test_page_flags']['is_checkout_pay_page'] = true;
		$this->assertNull(\robokassa_prepare_redirect_config());
		$GLOBALS['robokassa_test_query_vars']['order-pay'] = 42;
		$_GET['key'] = 'wrong';
		$this->assertNull(\robokassa_prepare_redirect_config());
		$_GET['key'] = 'private-key';
		$this->assertNull(\robokassa_prepare_redirect_config());
		$this->setOptions(array('robokassa_iframe' => '1', 'robokassa_payment_SuccessURL' => 'wc_success'));
		$config = \robokassa_prepare_redirect_config();
		$this->assertSame(42, $config['orderId']);
		$this->assertSame('private-key', $config['orderKey']);
		$this->assertSame('https://shop.example.test/wp-admin/admin-ajax.php', $config['ajaxUrl']);
		$this->assertStringContainsString('/order-received/42/?key=private-key', $config['successUrl']);
		$this->assertSame(5000, $config['checkInterval']);
		$this->assertSame(120, $config['maxAttempts']);
	}

	public function testSbpTracksPaymentThroughOrderOrCheckoutSession(): void {
		$this->assertFalse(\robokassa_should_track_payment_redirect(wc_get_order(42)));
		$GLOBALS['robokassa_test_wc']->session->set('chosen_payment_method', 'robokassa_sbp');
		$this->assertTrue(\robokassa_should_track_payment_redirect(wc_get_order(42)));
		$GLOBALS['robokassa_test_wc']->session = null;
		$this->assertFalse(\robokassa_should_track_payment_redirect(wc_get_order(42)));
		$GLOBALS['robokassa_test_orders'][42]['payment_method'] = 'robokassa_sbp';
		$this->assertTrue(\robokassa_should_track_payment_redirect(wc_get_order(42)));
	}

	/** @dataProvider statusRequests */
	public function testOrderStatusEndpointNeverDisclosesWithoutTheExactKey(array $post, bool $success, array $data): void {
		$_POST = $post;
		$before = $GLOBALS['robokassa_test_orders'];
		try { \robokassa_check_order_status(); $this->fail('endpoint должен завершить JSON-ответ'); }
		catch (\Robokassa_Test_Json_Response $response) {
			$this->assertSame($success, $response->success);
			$this->assertSame($data, $response->data);
		}
		$this->assertSame($before, $GLOBALS['robokassa_test_orders']);
	}

	public static function statusRequests(): array {
		return array(
			array(array(), false, array('message' => 'invalid_request')),
			array(array('orderId' => 42), false, array('message' => 'invalid_request')),
			array(array('orderId' => 43, 'orderKey' => 'private-key'), false, array('message' => 'invalid_order')),
			array(array('orderId' => 42, 'orderKey' => 'wrong'), false, array('message' => 'invalid_order')),
			array(array('orderId' => 42, 'orderKey' => 'private-key'), true, array('paid' => false, 'status' => 'pending')),
		);
	}

	public function testFrontendAssetsAreScopedAndDoNotLoadGraphsOnPaymentOrThankYouPage(): void {
		$GLOBALS['robokassa_test_enqueued_scripts'] = array();
		\robokassa_enqueue_frontend_assets();
		$this->assertSame(array(), $GLOBALS['robokassa_test_enqueued_scripts']);
		$GLOBALS['robokassa_test_page_flags']['is_checkout'] = true;
		\robokassa_enqueue_frontend_assets();
		$this->assertArrayHasKey('robokassa-checkout', $GLOBALS['robokassa_test_enqueued_scripts']);
		$this->assertArrayHasKey('robokassa-badge-widget', $GLOBALS['robokassa_test_enqueued_scripts']);
		$this->assertArrayHasKey('robokassa-graph-init', $GLOBALS['robokassa_test_enqueued_scripts']);
		$this->assertCount(6, $GLOBALS['robokassa_test_localized_scripts']['robokassa-checkout']['robokassaCheckoutMethods']);
		$GLOBALS['robokassa_test_page_flags']['is_checkout_pay_page'] = true;
		$this->assertFalse(\robokassa_should_enqueue_graph_assets());
		$GLOBALS['robokassa_test_page_flags'] = array('is_order_received_page' => true);
		$this->assertFalse(\robokassa_should_enqueue_graph_assets());
		$GLOBALS['robokassa_test_page_flags'] = array();
		$this->assertTrue(\robokassa_should_enqueue_graph_assets());
		\refresh_payment_methods();
		$this->assertArrayHasKey('robokassa-checkout', $GLOBALS['robokassa_test_enqueued_scripts']);
	}

	public function testLegacyPaymentEntryPersistsSnapshotAndProducesSignedRecurringForm(): void {
		$GLOBALS['robokassa_test_subscriptions'] = array(new \WC_Order(42));
		$html = $this->output(static function () { \processRobokassaPayment(42, 'robokassa'); });
		$document = new \DOMDocument();
		$document->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>');
		$this->assertCount(1, $document->getElementsByTagName('form'));
		$form = $document->getElementsByTagName('form')->item(0);
		$this->assertSame('POST', $form->getAttribute('method'));
		$this->assertSame('https://auth.robokassa.ru/Merchant/Index.aspx', $form->getAttribute('action'));
		$fields = array();
		foreach ($form->getElementsByTagName('input') as $input) {
			$fields[$input->getAttribute('name')] = $input->getAttribute('value');
		}
		$this->assertSame('merchant', $fields['MrchLogin']);
		$this->assertSame('100.00', $fields['OutSum']);
		$this->assertSame('42', $fields['InvId']);
		$this->assertSame('true', $fields['recurring']);
		$this->assertSame('buyer@example.test', $fields['Email']);
		$this->assertSame(urlencode('https://shop.example.test/?robokassa=result'), $fields['ResultUrl2']);
		$this->assertSame('official_wordpress', $fields['shp_label']);
		$this->assertSame('merchant', $fields['Shp_merchant_id']);
		$this->assertSame('42', $fields['Shp_order_id']);
		$this->assertSame('https://shop.example.test/?robokassa=result', $fields['Shp_result_url']);
		$signatureParts = array(
			'merchant', '100.00', '42', $fields['Receipt'], urlencode('https://shop.example.test/?robokassa=result'), 'pass1',
			'shp_label=official_wordpress', 'Shp_merchant_id=merchant', 'Shp_order_id=42', 'Shp_result_url=https://shop.example.test/?robokassa=result',
		);
		$this->assertSame(strtoupper(md5(implode(':', $signatureParts))), $fields['SignatureValue']);
		$receipt = json_decode(urldecode($fields['Receipt']), true);
		$this->assertIsArray($receipt);
		$this->assertSame('товар', $receipt['items'][0]['name']);
		$this->assertSame(100.0, array_sum(array_column($receipt['items'], 'sum')));
		$context = (new PaymentContext())->get(wc_get_order(42));
		$this->assertIsArray($context);
		$this->assertSame(urlencode(json_encode($context['receipt'], JSON_UNESCAPED_UNICODE)), $fields['Receipt']);
		$this->assertNull(wc_get_order(42)->get_date_paid());
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testLegacyPaymentEntryRejectsMissingGatewayAndChangedSnapshotBeforeRendering(): void {
		$this->assertStringContainsString('способ оплаты', $this->output(static function () { \processRobokassaPayment(42, 'unknown'); }));
		$this->assertIsArray((new PaymentContext())->prepare(wc_get_order(42), 'robokassa'));
		$GLOBALS['robokassa_test_orders'][42]['total'] = 110;
		$this->assertStringContainsString('Параметры ранее созданного платежа изменились', $this->output(static function () { \processRobokassaPayment(42, 'robokassa'); }));
		$this->assertNull(wc_get_order(42)->get_date_paid());
	}

	public function testReceiptEntryIsRenderedOnlyOnceForSameGatewayAndOrder(): void {
		$GLOBALS['robokassa_test_orders'][4201] = array_merge($GLOBALS['robokassa_test_orders'][42], array('id' => 4201));
		$first = $this->output(static function () { \robokassa_payment_createFormWC(4201, 'robokassa'); });
		$second = $this->output(static function () { \robokassa_payment_createFormWC(wc_get_order(4201), 'robokassa'); });
		$this->assertStringContainsString('name="InvId" value="4201"', $first);
		$this->assertSame('', $second);
	}

	public function testActivationPreservesExistingSettingsAndSchedulesOnlyOneCatalogRefresh(): void {
		$this->setOptions(array('robokassa_payment_shoppass2' => 'exact <secret> ', 'robokassa_payment_SuccessURL' => 'custom', 'robokassa_payment_test_onoff' => 'true'));
		\robokassa_payment_wp_robokassa_activate('ignored');
		\robokassa_payment_wp_robokassa_activate('ignored');
		$this->assertSame('exact <secret> ', get_option('robokassa_payment_shoppass2'));
		$this->assertSame('custom', get_option('robokassa_payment_SuccessURL'));
		$this->assertSame('true', get_option('robokassa_payment_test_onoff'));
		$this->assertSame('global', get_option('robokassa_payment_tax_source'));
		$events = array_filter($GLOBALS['robokassa_test_scheduled_events'], static function ($event) { return $event['hook'] === ROBOKASSA_PAYMENT_CURRENCY_LABELS_CRON_HOOK; });
		$this->assertCount(1, $events);
		\robokassa_payment_wp_robokassa_deactivate();
		$this->assertFalse(wp_next_scheduled(ROBOKASSA_PAYMENT_CURRENCY_LABELS_CRON_HOOK));
	}

	public function testCertificateRefreshRejectsUntrustedOrMalformedResponsesAndKeepsCachedCertificate(): void {
		$this->setOptions(array('robokassa_result_url2_certificate' => 'existing certificate'));
		foreach (array(new \WP_Error('network', 'unavailable'), array('response' => array('code' => 500), 'body' => 'error'), array('response' => array('code' => 200), 'body' => 'not a certificate')) as $response) {
			$GLOBALS['robokassa_test_http_callback'] = static function () use ($response) { return $response; };
			$this->assertFalse(\robokassa_payment_refresh_result_url2_certificate());
			$this->assertSame('existing certificate', get_option('robokassa_result_url2_certificate'));
		}
	}

	public function testValidCertificateRefreshStoresNormalizedPemAndUsesOnlyOfficialEndpoint(): void {
		$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
		$csr = openssl_csr_new(array('commonName' => 'fixture.example.test'), $key);
		$certificate = openssl_csr_sign($csr, null, $key, 1);
		openssl_x509_export($certificate, $pem);
		$GLOBALS['robokassa_test_http_callback'] = function ($method, $url, $args) use ($pem) {
			$this->assertSame('GET', $method);
			$this->assertSame('https://docs.robokassa.ru/media/files/jwtsign.cer', $url);
			$this->assertSame(15, $args['timeout']);
			return array('response' => array('code' => 200), 'body' => $pem);
		};
		$this->assertTrue(\robokassa_payment_refresh_result_url2_certificate());
		$this->assertSame($pem, get_option('robokassa_result_url2_certificate'));
	}

	public function testLegacyGatewayInitializationAddsExpectedFilterAndDbPrefixErrorsAreExplicit(): void {
		\robokassa_payment_initWC();
		$this->assertContains(array('robokassa_payment_add_WC_WP_robokassa_class', 1), $GLOBALS['robokassa_test_filters']['woocommerce_payment_gateways'][10]);
		$this->assertSame('wp_', \robokassa_payment_getDbPrefix());
		$GLOBALS['wpdb'] = null;
		$this->expectException(\Exception::class);
		\robokassa_payment_getDbPrefix();
	}

	public function testPluginBootRegistersFinancialAndCompatibilityHooksOnce(): void {
		$property = new \ReflectionProperty(Plugin::class, 'booted');
		$property->setAccessible(true);
		$booted = $property->getValue();
		$actions = $GLOBALS['robokassa_test_actions'] ?? array();
		$filters = $GLOBALS['robokassa_test_filters'] ?? array();
		try {
			$property->setValue(null, false);
			$GLOBALS['robokassa_test_actions'] = array();
			$GLOBALS['robokassa_test_filters'] = array();
			Plugin::boot();
			foreach (array(
				'parse_request' => array('robokassa_payment_wp_robokassa_checkPayment', 1),
				'wp_ajax_robokassa_check_order_status' => array('robokassa_check_order_status', 1),
				'wp_ajax_nopriv_robokassa_check_order_status' => array('robokassa_check_order_status', 1),
				'woocommerce_order_status_completed' => array('robokassa_payment_smsWhenCompleted', 1),
				'robokassa_refund_check_event' => array('robokassa_payment_check_refund_status', 2),
				'robokassa_cancel_payment_event' => array('robokassa_hold_cancel_after5', 1),
				'fsub/subscription/payment_request/pay' => array(array(\Robokassa\Payment\SubscriptionPaymentService::class, 'prepareRenewal'), 1),
				'woocommerce_blocks_loaded' => array('robokassa_woocommerce_block_support', 1),
				'plugins_loaded' => array('robokassa_payment_initWC', 1),
			) as $hook => $callback) {
				$this->assertContains($callback, $GLOBALS['robokassa_test_actions'][$hook], $hook);
				$this->assertCount(1, array_filter($GLOBALS['robokassa_test_actions'][$hook], static function ($action) use ($callback) { return $action === $callback; }));
			}
			$this->assertCount(3, $GLOBALS['robokassa_test_actions']['woocommerce_order_status_changed']);
			$this->assertSame(array('robokassa_payment_defer_fully_refunded_status', 3), $GLOBALS['robokassa_test_filters']['woocommerce_order_fully_refunded_status'][10][0]);
			$this->assertSame(array(array(\Robokassa\Payment\SubscriptionPaymentService::class, 'withoutOperationData'), 1), $GLOBALS['robokassa_test_filters']['wc_subscriptions_object_data'][10][0]);
			$first = $GLOBALS['robokassa_test_actions'];
			$firstFilters = $GLOBALS['robokassa_test_filters'];
			Plugin::boot();
			$this->assertSame($first, $GLOBALS['robokassa_test_actions']);
			$this->assertSame($firstFilters, $GLOBALS['robokassa_test_filters']);
			call_user_func($first['robokassa_hold_check_event'][0][0], 999);
			$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
		} finally {
			$property->setValue(null, $booted);
			$GLOBALS['robokassa_test_actions'] = $actions;
			$GLOBALS['robokassa_test_filters'] = $filters;
		}
	}

	public function testDebugNoticeRequiresWooCommerceManagementCapability(): void {
		$GLOBALS['robokassa_test_current_user_can'] = false;
		$this->assertSame('', $this->output(static function () { \robokassa_payment_legacy_debug_notice(); }));
		$GLOBALS['robokassa_test_current_user_can'] = true;
		$this->assertStringContainsString('старый журнал', $this->output(static function () { \robokassa_payment_legacy_debug_notice(); }));
	}
}

class LegacyGraphCart {
	private $total;
	public function __construct($total) { $this->total = $total; }
	public function get_total($context = '') { return $this->total; }
}
