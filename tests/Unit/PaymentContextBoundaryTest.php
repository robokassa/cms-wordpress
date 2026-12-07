<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\PaymentContext;
use Robokassa\Tests\Support\TestCase;

class PaymentContextBoundaryTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant', 'robokassa_payment_shoppass1' => 'secret-one', 'robokassa_payment_shoppass2' => 'secret-two'));
		$GLOBALS['robokassa_test_orders'][42] = array(
			'id' => 42,
			'total' => 100,
			'currency' => 'RUB',
			'payment_method' => 'robokassa',
			'items' => array(new \WC_Order_Item_Product(new \WC_Product('исходный товар'), 1, 100, array(), 7, 'исходный товар')),
		);
	}

	public function testSameTotalWithDifferentPositionsCannotReuseTheOriginalInvoice(): void {
		$service = new PaymentContext();
		$receipt = array('items' => array(array('name' => 'исходный товар', 'quantity' => 1, 'sum' => '100.00')));
		$original = $service->prepare(wc_get_order(42), 'robokassa', $receipt);
		$this->assertIsArray($original);
		$GLOBALS['robokassa_test_orders'][42]['items'] = array(new \WC_Order_Item_Product(new \WC_Product('другой товар'), 2, 100, array(), 8, 'другой товар'));
		$this->assertFalse($service->matchesAmount(wc_get_order(42), '100.00'));
		$result = $service->prepare(wc_get_order(42), 'robokassa', array('items' => array(array('sum' => '100.00'))));
		$this->assertSame('robokassa_payment_context_changed', $result->get_error_code());
		$this->assertSame($original, $service->get(wc_get_order(42)));
	}

	public function testCurrencyChangeCannotBeHiddenByTheSameNumericAmount(): void {
		$service = new PaymentContext();
		$original = $service->prepare(wc_get_order(42), 'robokassa');
		$GLOBALS['robokassa_test_orders'][42]['currency'] = 'KZT';
		$this->assertFalse($service->matchesAmount(wc_get_order(42), '100.00'));
		$this->assertSame('robokassa_payment_context_changed', $service->prepare(wc_get_order(42), 'robokassa')->get_error_code());
		$this->assertSame($original, $service->get(wc_get_order(42)));
	}

	public function testMismatchingReceiptNeverReservesAnInvoiceAndACorrectedReceiptCanBePrepared(): void {
		$service = new PaymentContext();
		$result = $service->prepare(wc_get_order(42), 'robokassa', array('items' => array(array('sum' => '99.99'))));
		$this->assertSame('robokassa_receipt_total_mismatch', $result->get_error_code());
		$this->assertNull($service->get(wc_get_order(42)));
		$this->assertSame('', wc_get_order(42)->get_meta(PaymentContext::META_KEY, true));
		$this->assertIsArray($service->prepare(wc_get_order(42), 'robokassa', array('items' => array(array('sum' => '100.00')))));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testFailedContextPersistenceDoesNotReserveAnInvoiceOrLeakTheLock(): void {
		$GLOBALS['robokassa_test_meta_save_callback'] = static function () { throw new \RuntimeException('storage unavailable'); };
		$service = new PaymentContext();
		$result = $service->prepare(wc_get_order(42), 'robokassa');
		$this->assertSame('robokassa_payment_context_storage_failed', $result->get_error_code());
		$this->assertNull($service->get(wc_get_order(42)));
		$this->assertSame('', wc_get_order(42)->get_meta(PaymentContext::META_KEY, true));
		unset($GLOBALS['robokassa_test_meta_save_callback']);
		$this->assertIsArray($service->prepare(wc_get_order(42), 'robokassa'));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}
}
