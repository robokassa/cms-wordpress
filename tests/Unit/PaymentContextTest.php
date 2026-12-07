<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\PaymentContext;
use Robokassa\Tests\Support\TestCase;

class PaymentContextTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_shoppass1' => 'live-1',
			'robokassa_payment_shoppass2' => 'live-2',
			'robokassa_payment_testshoppass1' => 'test-1',
			'robokassa_payment_testshoppass2' => 'test-2',
		));
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'total' => 100, 'payment_method' => 'robokassa');
	}

	public function testPersistsReceiptWithoutCredentialsAndReusesSnapshot(): void {
		$service = new PaymentContext();
		$order = \wc_get_order(42);
		$receipt = array('items' => array(array('name' => 'старое название', 'sum' => '100.00')));
		$original = $service->prepare($order, 'robokassa', $receipt);
		$this->assertSame($original, $service->prepare(\wc_get_order(42), 'robokassa', array('changed' => true)));
		$this->assertSame($receipt, $original['receipt']);
		$this->assertStringNotContainsString('live-1', json_encode($original));
		$this->assertStringNotContainsString('live-2', json_encode($original));
	}

	/** @dataProvider amounts */
	public function testComparesCallbackAmountsWithoutRounding($amount, bool $matches): void {
		$service = new PaymentContext();
		$order = \wc_get_order(42);
		$service->prepare($order, 'robokassa');
		$this->assertSame($matches, $service->matchesAmount($order, $amount));
	}

	public static function amounts(): array {
		return array(array('100.000000', true), array('00100', true), array('100.001', false), array('100.01', false), array('1e2', false), array(array(100), false));
	}

	public function testChangedAmountCannotOverwriteAnUnfinishedInvoice(): void {
		$service = new PaymentContext();
		$original = $service->prepare(\wc_get_order(42), 'robokassa');
		$GLOBALS['robokassa_test_orders'][42]['total'] = 101;
		$result = $service->prepare(\wc_get_order(42), 'robokassa');
		$this->assertSame('robokassa_payment_context_changed', $result->get_error_code());
		$this->assertSame($original, $service->get(\wc_get_order(42)));
	}

	public function testChangedGatewayExplainsWhyOriginalInvoiceCannotBeReused(): void {
		$service = new PaymentContext();
		$original = $service->prepare(\wc_get_order(42), 'robokassa');
		$result = $service->prepare(\wc_get_order(42), 'robokassa_sbp');
		$this->assertSame('robokassa_payment_context_changed', $result->get_error_code());
		$this->assertStringContainsString('другим способом оплаты', $result->get_error_message());
		$this->assertStringContainsString('создайте новый заказ', $result->get_error_message());
		$this->assertSame($original, $service->get(\wc_get_order(42)));
	}

	public function testCredentialModeBelongsToThePayment(): void {
		$service = new PaymentContext();
		$this->setOptions(array('robokassa_payment_test_onoff' => 'true'));
		$service->prepare(\wc_get_order(42), 'robokassa');
		$this->setOptions(array('robokassa_payment_test_onoff' => 'false'));
		$this->assertSame('test-2', $service->credentials(\wc_get_order(42))['pass2']);
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'other'));
		$this->assertSame('robokassa_payment_merchant_changed', $service->credentials(\wc_get_order(42))->get_error_code());
	}

	public function testCorruptContextCannotFallBackToLegacy(): void {
		$GLOBALS['robokassa_test_orders'][42]['meta'][PaymentContext::META_KEY] = 'invalid';
		$service = new PaymentContext();
		$order = \wc_get_order(42);
		$this->assertFalse($service->matchesAmount($order, '100'));
		$this->assertSame('robokassa_payment_context_invalid', $service->credentials($order)->get_error_code());
	}
}
