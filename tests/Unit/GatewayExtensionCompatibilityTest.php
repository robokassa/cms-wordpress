<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\RefundApi;
use Robokassa\Payment\RobokassaPayAPI;
use Robokassa\Payment\WC_WP_robokassa;
use Robokassa\Tests\Support\TestCase;

class GatewayExtensionCompatibilityTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_shoppass1' => 'pass-one',
			'robokassa_payment_shoppass2' => 'pass-two',
			'robokassa_payment_shoppass3' => 'pass-three',
			'robokassa_payment_test_onoff' => 'false',
			'robokassa_payment_wc_robokassa_enabled' => 'yes',
			'robokassa_payment_hold_onoff' => '0',
			'robokassa_iframe' => '0',
			'robokassa_culture' => '',
		));
		$GLOBALS['wpdb'] = new GatewayExtensionDatabase();
		$GLOBALS['robokassa_test_orders'][77] = array(
			'id' => 77,
			'total' => 100,
			'payment_method' => 'robokassa',
			'meta' => array('_robokassa_operation_key' => 'fixture-operation'),
		);
	}

	public function testLegacyProtectedRefundOverridesRunUnderLockWithFreshOrder(): void {
		$gateway = new GatewayExtensionProbe();
		$gateway->invoiceItems = array(array('Name' => 'custom fiscal line', 'Cost' => 100, 'Quantity' => 1));

		$this->assertTrue($gateway->process_refund(77, 100, 'custom reason'));

		$this->assertSame(array('api', 'matching', 'invoice'), $gateway->calls);
		$this->assertSame($gateway->invoiceItems, $gateway->api->requests[0]['items']);
		$this->assertSame(array(
			array('matching', true, 'after-lock'),
			array('invoice', true, 'after-lock'),
		), $gateway->snapshots);
		$this->assertFalse($GLOBALS['wpdb']->held);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testDefaultReceiptUsesOverriddenFinderInsteadOfMatchingAnotherRefund(): void {
		$gateway = new GatewayExtensionProbe();
		$gateway->useDefaultReceipt = true;
		$GLOBALS['robokassa_test_refunds'][77] = array(new \WC_Order_Refund(array(
			'id' => 901,
			'amount' => 100,
			'total' => -100,
			'items' => array(new \WC_Order_Item_Product(new \WC_Product('unrelated refund'), -1, -100)),
		)));

		$this->assertTrue($gateway->process_refund(77, 100, ''));

		$this->assertSame(array('api', 'matching', 'invoice', 'matching'), $gateway->calls);
		$this->assertSame(array(), $gateway->api->requests[0]['items']);
		$this->assertFalse($GLOBALS['wpdb']->held);
	}

	public function testOverrideReceiptErrorStopsBeforeHttpAndAttemptReservation(): void {
		$gateway = new GatewayExtensionProbe();
		$gateway->rejectReceipt = true;

		$result = $gateway->process_refund(77, 100, '');

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('robokassa_refund_invalid_receipt', $result->get_error_code());
		$this->assertSame(array(), $gateway->api->requests);
		$this->assertSame('', \wc_get_order(77)->get_meta('_robokassa_refund_attempts', true));
		$this->assertFalse($GLOBALS['wpdb']->held);
	}

	public function testOverriddenRefundIdentityRetainsExistingRequestIdempotency(): void {
		$gateway = new GatewayExtensionProbe();
		$gateway->refund = new \WC_Order_Refund(array(
			'id' => 902,
			'amount' => 100,
			'total' => -100,
			'meta' => array('_robokassa_refund_request_id' => 'existing-request'),
		));

		$this->assertTrue($gateway->process_refund(77, 100, ''));

		$this->assertSame(array('api', 'matching'), $gateway->calls);
		$this->assertSame(array(), $gateway->api->requests);
		$this->assertFalse($GLOBALS['wpdb']->held);
	}

	public function testPublicSignatureDefaultRetainsLegacyMd5WithConfiguredConstructor(): void {
		$api = new RobokassaPayAPI('merchant', 'pass-one', 'pass-two', 'sha256');

		$this->assertSame('E8F65FD8D973F9985DC7EA3CF1614AE1', $api->getSignature('stub'));
		$this->assertSame('725C546B990DD1B41F3D5791B37C3C0EDCB1F08CF150BDAE32A73DFD166E02D7', $api->getSignature('stub', 'sha256'));
		$method = new \ReflectionMethod(RobokassaPayAPI::class, 'getSignature');
		$this->assertSame('md5', $method->getParameters()[1]->getDefaultValue());
	}

	public function testPaymentFormStillUsesExplicitlyConfiguredConstructorAlgorithm(): void {
		$api = new RobokassaPayAPI('merchant', 'pass-one', 'pass-two', 'sha256');
		$html = $api->createForm('100.00', 77, 'fixture', 'false', 'all', null, null, false, 'robokassa');
		$dom = new \DOMDocument();
		$dom->loadHTML($html);
		$signatures = (new \DOMXPath($dom))->query('//input[@name="SignatureValue"]');
		$this->assertCount(1, $signatures);
		$this->assertMatchesRegularExpression('/^[A-F0-9]{64}$/D', $signatures[0]->getAttribute('value'));
	}

	public function testSmsStillUsesExplicitlyConfiguredConstructorAlgorithm(): void {
		$GLOBALS['robokassa_test_http_callback'] = function ($method, $url) {
			parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
			$this->assertSame('GET', $method);
			$this->assertSame(strtoupper(hash('sha256', 'merchant:79001234567:fixture:pass-one')), $parameters['signature']);
			return array('response' => array('code' => 200), 'body' => '{"result":true}');
		};
		$api = new RobokassaPayAPI('merchant', 'pass-one', 'pass-two', 'sha256');

		$this->assertTrue($api->sendSms('79001234567', 'fixture'));
	}

	public function testLegacyPublicMethodDeclarationsRemainExactForSubclasses(): void {
		$form = new \ReflectionMethod(RobokassaPayAPI::class, 'createForm');
		$this->assertSame(array('sum', 'invId', 'invDesc', 'test', 'incCurrLabel', 'receipt', 'email', 'recurring'), array_map(static function ($parameter) {
			return $parameter->getName();
		}, $form->getParameters()));
		$this->assertSame(3, $form->getNumberOfRequiredParameters());
		$header = new \ReflectionMethod(\Robokassa\Payment\MarkingManager::class, 'renderOrderItemHeader');
		$this->assertCount(0, $header->getParameters());
	}

	/** @dataProvider legacySubclassDeclarations */
	public function testLegacySubclassDeclarationsLoadAndKeepTheirOverrides(string $file, string $declaration, string $invocation, string $expected): void {
		$script = 'require ' . var_export(dirname(__DIR__, 2) . '/' . $file, true) . ';'
			. $declaration . ';' . $invocation;
		$output = array();
		exec(escapeshellarg(ROBOKASSA_TEST_PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $status);

		$this->assertSame(0, $status, implode("\n", $output));
		$this->assertSame($expected, implode("\n", $output));
	}

	public static function legacySubclassDeclarations(): array {
		return array(
			'payment form override with eight parameters' => array(
				'classes/Robokassa/Payment/RobokassaPayAPI.php',
				'class LegacyFormCompatibilityProbe extends Robokassa\\Payment\\RobokassaPayAPI { public function createForm($sum, $invId, $invDesc, $test = "false", $incCurrLabel = "all", $receipt = null, $email = null, $recurring = false) { return "legacy-form"; } }',
				'echo (new LegacyFormCompatibilityProbe("dummy", "dummy", "dummy"))->createForm(100, 42, "fixture", "false", "all", null, null, false, "robokassa_sbp");',
				'legacy-form',
			),
			'marking header override without parameters' => array(
				'classes/Robokassa/Payment/MarkingManager.php',
				'class LegacyHeaderCompatibilityProbe extends Robokassa\\Payment\\MarkingManager { public function renderOrderItemHeader() { echo "legacy-header"; } }',
				'(new LegacyHeaderCompatibilityProbe())->renderOrderItemHeader("additional-order-context");',
				'legacy-header',
			),
		);
	}
}

class GatewayExtensionProbe extends WC_WP_robokassa {

	public $api;
	public $calls = array();
	public $snapshots = array();
	public $invoiceItems = array();
	public $refund;
	public $useDefaultReceipt = false;
	public $rejectReceipt = false;

	public function __construct() {
		$this->api = new GatewayExtensionRefundApi();
	}

	protected function getRefundApi() {
		$this->calls[] = 'api';
		return $this->api;
	}

	protected function getMatchingWooRefund($order, $amount, $reason) {
		$this->record('matching', $order);
		return $this->refund;
	}

	protected function getRefundInvoiceItems($order, $amount, $refund = null) {
		$this->record('invoice', $order);
		if ($this->rejectReceipt) {
			throw new \InvalidArgumentException('fixture receipt rejected');
		}
		return $this->useDefaultReceipt ? parent::getRefundInvoiceItems($order, $amount, $refund) : $this->invoiceItems;
	}

	private function record(string $method, $order): void {
		$this->calls[] = $method;
		$this->snapshots[] = array($method, $GLOBALS['wpdb']->held, $order->get_meta('_compat_fresh_marker', true));
	}
}

class GatewayExtensionRefundApi extends RefundApi {

	public $requests = array();

	public function __construct() {}

	public function create($operationKey, $amount = null, array $invoiceItems = array()) {
		$this->requests[] = array('operation' => $operationKey, 'amount' => $amount, 'items' => $invoiceItems);
		return array('success' => true, 'requestId' => 'fixture-request');
	}
}

class GatewayExtensionDatabase extends \wpdb {

	public $held = false;

	public function get_var($query) {
		if (strpos($query, 'GET_LOCK') !== false) {
			$this->held = true;
			$GLOBALS['robokassa_test_orders'][77]['meta']['_compat_fresh_marker'] = 'after-lock';
		}
		if (strpos($query, 'RELEASE_LOCK') !== false) {
			$this->held = false;
		}
		return '1';
	}
}
