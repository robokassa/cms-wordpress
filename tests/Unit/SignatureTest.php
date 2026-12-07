<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\Signature;
use Robokassa\Payment\RobokassaPayAPI;
use Robokassa\Tests\Support\TestCase;

class SignatureTest extends TestCase {

	public function testPaymentSignatureUsesDocumentedModifiersAndProviderVerifiedPairOrder(): void {
		$this->assertSame(
			'merchant:100.00:42:%7B%7D:true:https%3A%2F%2Fshop.test%2Fresult:password:shp_label=official_wordpress:Shp_merchant_id=merchant:Shp_order_id=42:Shp_result_url=https://shop.test/result',
			Signature::paymentString('merchant', '100.00', 42, 'password', '%7B%7D', true, 'https://shop.test/result')
		);
	}

	public function testNewCallbackSignatureMatchesSortedSdkFormulaAndLegacyRemainsAccepted(): void {
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant'));
		$request = array('OutSum' => '100.000000', 'InvId' => '42');
		$request['SignatureValue'] = md5('100.000000:42:pass:Shp_merchant_id=merchant:Shp_order_id=42:Shp_result_url=https://shop.example.test/?robokassa=result:shp_label=official_wordpress');
		$this->assertTrue(\robokassa_payment_is_valid_callback_signature($request, 'pass'));
		$request['SignatureValue'] = \robokassa_payment_build_callback_signature($request, 'pass');
		$this->assertTrue(\robokassa_payment_is_valid_callback_signature($request, 'pass'));
	}

	public function testPreviouslyCreatedExactCaseContextCallbacksRemainAccepted(): void {
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant'));
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'total' => 100, 'payment_method' => 'robokassa');
		$this->assertIsArray((new \Robokassa\Payment\PaymentContext())->prepare(\wc_get_order(42), 'robokassa'));
		$request = array('OutSum' => '100.000000', 'InvId' => '42');
		$request['SignatureValue'] = md5('100.000000:42:pass:Shp_merchant_id=merchant:Shp_order_id=42:Shp_result_url=https://shop.example.test/?robokassa=result:shp_label=official_wordpress');
		$this->assertTrue(\robokassa_payment_is_valid_callback_signature($request, 'pass'));
		$request['SignatureValue'] = md5('100.000000:42:pass:shp_label=official_wordpress:Shp_merchant_id=merchant:Shp_order_id=42:Shp_result_url=https://shop.example.test/?robokassa=result');
		$this->assertTrue(\robokassa_payment_is_valid_callback_signature($request, 'pass'));
	}

	/** @dataProvider holdFlagValues */
	public function testFinalFormUsesProviderVerifiedPairOrderAndConsistentHoldFlag($option, bool $hold, bool $includeReceipt = false): void {
		$this->paymentOptions();
		$this->setOptions(array('robokassa_payment_hold_onoff' => $option));
		$receipt = $includeReceipt ? array('items' => array(array('name' => 'товар + & ?', 'quantity' => 1, 'sum' => 100, 'tax' => 'none'))) : null;
		$html = (new RobokassaPayAPI('merchant', 'pass', 'pass2'))->createForm('100.00', 42, 'order', 'false', 'all', $receipt);
		$dom = new \DOMDocument();
		$dom->loadHTML($html);
		$fields = array();
		foreach ($dom->getElementsByTagName('input') as $input) {
			$fields[$input->getAttribute('name')] = $input->getAttribute('value');
		}
		parse_str(http_build_query($fields), $wire);
		$this->assertSame($hold, array_key_exists('StepByStep', $wire));
		if ($hold) { $this->assertSame('true', $wire['StepByStep']); }
		$this->assertSame(array('shp_label' => 'official_wordpress', 'Shp_merchant_id' => 'merchant', 'Shp_order_id' => '42',
			'Shp_result_url' => 'https://shop.example.test/?robokassa=result'), array_intersect_key($wire, array_flip(array('shp_label', 'Shp_merchant_id', 'Shp_order_id', 'Shp_result_url'))));
		$parts = array($wire['MrchLogin'], $wire['OutSum'], $wire['InvId']);
		if ($includeReceipt) {
			$this->assertSame($receipt, json_decode(urldecode($wire['Receipt']), true));
			$parts[] = $wire['Receipt'];
		}
		if (isset($wire['StepByStep'])) { $parts[] = $wire['StepByStep']; }
		$parts[] = $wire['ResultUrl2'];
		$parts[] = 'pass';
		foreach (array('shp_label', 'Shp_merchant_id', 'Shp_order_id', 'Shp_result_url') as $key) {
			$parts[] = $key . '=' . $wire[$key];
		}
		$this->assertSame(strtoupper(md5(implode(':', $parts))), $wire['SignatureValue']);
	}

	public static function holdFlagValues(): array {
		return array(array(0, false), array('no', false), array('false', false), array(1, true), array('1', true),
			array('yes', true), array('true', true), array('on', true), array(true, true),
			array(0, false, true), array('yes', true, true));
	}

	public function testExplicitGatewayOverridesSessionAndPreservesPartnerInIframe(): void {
		$this->paymentOptions();
		$GLOBALS['robokassa_test_wc']->session->set('chosen_payment_method', 'robokassa_sbp');
		$html = (new RobokassaPayAPI('merchant', 'pass', 'pass2'))->createForm(100, 42, 'order', 'false', 'all', null, 'buyer@example.invalid', false, 'robokassa_podeli');
		$this->assertStringContainsString('DirectPayment.js', $html);
		$this->assertStringContainsString('"IncCurrLabel":"Podeli"', $html);
		$this->assertStringNotContainsString('robokassa-sbp-wrapper', $html);
		$this->setOptions(array('robokassa_iframe' => 1));
		$html = (new RobokassaPayAPI('merchant', 'pass', 'pass2'))->createForm(100, 42, 'order', 'false', 'all', null, 'buyer@example.invalid', false, 'robokassa_podeli');
		$this->assertStringContainsString('Robokassa.StartPayment', $html);
		$this->assertStringContainsString('"IncCurrLabel":"Podeli"', $html);
	}

	public function testUnusedLegacyCurrencyCannotChangeThePaymentSignature(): void {
		$this->paymentOptions();
		$api = new RobokassaPayAPI('merchant', 'pass', 'pass2');
		$first = $api->createForm(100, 42, 'order');
		$this->setOptions(array('robokassa_out_currency' => 'USD'));
		$second = $api->createForm(100, 42, 'order');
		preg_match('/name="SignatureValue" value="([A-F0-9]+)"/', $first, $a);
		preg_match('/name="SignatureValue" value="([A-F0-9]+)"/', $second, $b);
		$this->assertNotEmpty($a[1]);
		$this->assertSame($a[1], $b[1]);
	}

	public function testInlinePayloadCannotCloseItsScriptElement(): void {
		$this->paymentOptions();
		$this->setOptions(array('robokassa_iframe' => 1));
		$description = '</script><script>alert(1)</script>';
		$html = (new RobokassaPayAPI('merchant', 'pass', 'pass2'))->createForm(100, 42, $description);
		$this->assertStringNotContainsString($description, $html);
		$this->assertStringContainsString('\\u003C', $html);
	}

	private function paymentOptions(): void {
		$this->setOptions(array('robokassa_country_code' => 'RU', 'robokassa_payment_wc_robokassa_enabled' => 'yes'));
		$GLOBALS['robokassa_test_wc']->session->set('chosen_payment_method', 'robokassa');
	}
}
