<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\MarkingManager;
use Robokassa\Payment\PaymentContext;
use Robokassa\Payment\ReceiptBuilder;
use Robokassa\Tests\Support\TestCase;

class FeeFiscalCompatibilityTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_paymentMethod' => 'prepayment',
			'robokassa_payment_paymentObject' => 'commodity',
			'robokassa_payment_second_check_paymentObject' => 'excise',
			'robokassa_payment_paymentObject_shipping' => 'job',
			'robokassa_payment_sno' => 'osn',
			'robokassa_payment_tax' => 'none',
		));
	}

	private function order(): \WC_Order {
		$GLOBALS['robokassa_test_orders'][42] = array(
			'id' => 42,
			'total' => 115,
			'payment_method' => 'robokassa',
			'items' => array(new \WC_Order_Item_Product(new \WC_Product('товар'), 1, 100, array(), 7, 'товар')),
			'fees' => array(new \Robokassa_Test_Fee_Item('комиссия', 1, 10)),
			'shipping' => 5,
			'meta' => array(),
		);
		return \wc_get_order(42);
	}

	private function refund(): \WC_Order_Refund {
		return new \WC_Order_Refund(array('id' => 43, 'amount' => 10, 'fees' => array(new \Robokassa_Test_Fee_Item('комиссия', 1, -10))));
	}

	public function testNewPaymentDefaultsOnlyFeeToServiceWithoutChangingAmountsOrOtherObjects(): void {
		$order = $this->order();
		$receipt = (new ReceiptBuilder())->build($order);
		$this->assertSame(array('commodity', 'service', 'job'), array_column($receipt['items'], 'payment_object'));
		$this->assertSame(array('100.00', '10.00', '5.00'), array_column($receipt['items'], 'sum'));
		$this->assertSame('', $order->get_meta(PaymentContext::META_KEY, true));
		$this->assertFalse(get_option('robokassa_payment_paymentObject_fee'));
		$context = (new PaymentContext())->prepare($order, 'robokassa', $receipt);
		$this->assertIsArray($context);
		$this->assertSame('service', $context['fiscal']['robokassa_payment_paymentObject_fee']);
	}

	public function testNewFeeChoiceIsFrozenForCaptureSecondReceiptAndRefund(): void {
		$this->setOptions(array('robokassa_payment_paymentObject_fee' => 'payment'));
		$order = $this->order();
		$builder = new ReceiptBuilder();
		$receipt = $builder->build($order);
		$context = (new PaymentContext())->prepare($order, 'robokassa', $receipt);
		$this->assertIsArray($context);
		$this->assertSame('payment', $context['fiscal']['robokassa_payment_paymentObject_fee']);
		$this->setOptions(array('robokassa_payment_paymentObject_fee' => 'service'));
		$order = \wc_get_order(42);
		$this->assertSame($receipt, $builder->build($order));
		$this->assertSame('payment', $builder->buildCapture($order)['items'][1]['payment_object']);
		$this->assertSame('payment', $builder->buildSecond($order, new MarkingManager())[1]['payment_object']);
		$this->assertSame('payment', $builder->buildRefundItems($order, $this->refund(), 10)[0]['PaymentObject']);
		$this->assertSame($context, $order->get_meta(PaymentContext::META_KEY, true));
	}

	public function testPreviousContextKeepsItsOriginalReceiptAndSecondReceiptChoice(): void {
		$order = $this->order();
		$builder = new ReceiptBuilder();
		$receipt = $builder->build($order);
		$receipt['items'][1]['payment_object'] = 'commodity';
		$context = (new PaymentContext())->prepare($order, 'robokassa', $receipt);
		$this->assertIsArray($context);
		unset($context['fiscal']['robokassa_payment_paymentObject_fee']);
		$order = \wc_get_order(42);
		$order->update_meta_data(PaymentContext::META_KEY, $context);
		$order->save();
		$this->setOptions(array(
			'robokassa_payment_paymentObject_fee' => 'payment',
			'robokassa_payment_paymentObject' => 'job',
			'robokassa_payment_second_check_paymentObject' => 'service',
		));
		$this->assertSame($receipt, $builder->build($order));
		$this->assertSame('commodity', $builder->buildCapture($order)['items'][1]['payment_object']);
		$this->assertSame('excise', $builder->buildSecond($order, new MarkingManager())[1]['payment_object']);
		$this->assertSame('commodity', $builder->buildRefundItems($order, $this->refund(), 10)[0]['PaymentObject']);
		$this->assertSame($context, (new PaymentContext())->prepare($order, 'robokassa', $receipt));
		$this->assertArrayNotHasKey('robokassa_payment_paymentObject_fee', \wc_get_order(42)->get_meta(PaymentContext::META_KEY, true)['fiscal']);
	}

	public function testPreviousContextWithoutReceiptKeepsItsSavedGlobalFeeChoice(): void {
		$order = $this->order();
		$builder = new ReceiptBuilder();
		$context = (new PaymentContext())->prepare($order, 'robokassa', $builder->build($order));
		$this->assertIsArray($context);
		unset($context['receipt'], $context['fiscal']['robokassa_payment_paymentObject_fee']);
		$order = \wc_get_order(42);
		$order->update_meta_data(PaymentContext::META_KEY, $context);
		$order->save();
		$this->setOptions(array('robokassa_payment_paymentObject_fee' => 'payment'));
		$this->assertSame('commodity', $builder->build($order)['items'][1]['payment_object']);
		$this->assertSame($context, $order->get_meta(PaymentContext::META_KEY, true));
	}

	/** @dataProvider legacyOperations */
	public function testLegacyOperationsWithoutContextUseTheirPreviousFiscalChoice(string $operation, string $expected): void {
		$this->setOptions(array('robokassa_payment_paymentObject_fee' => 'payment'));
		$order = $this->order();
		$builder = new ReceiptBuilder();
		if ($operation === 'capture') {
			$object = $builder->buildCapture($order)['items'][1]['payment_object'];
		} elseif ($operation === 'second') {
			$object = $builder->buildSecond($order, new MarkingManager())[1]['payment_object'];
		} else {
			$object = $builder->buildRefundItems($order, $this->refund(), 10)[0]['PaymentObject'];
		}
		$this->assertSame($expected, $object);
		$this->assertSame('', $order->get_meta(PaymentContext::META_KEY, true));
	}

	public static function legacyOperations(): array {
		return array(array('capture', 'commodity'), array('second', 'excise'), array('refund', 'commodity'));
	}

	public function testFeeSettingDoesNotEnableAutomaticRecurringReceiptsWithFees(): void {
		$this->setOptions(array('robokassa_payment_paymentObject_fee' => 'service'));
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('неподдерживаемый сбор');
		(new ReceiptBuilder())->buildSubscription($this->order());
	}
}
