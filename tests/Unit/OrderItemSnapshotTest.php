<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\OrderItemSnapshot;
use Robokassa\Payment\TaxManager;
use Robokassa\Payment\PaymentObjectManager;
use Robokassa\Tests\Support\TestCase;

class OrderItemSnapshotTest extends TestCase {

	public function testChangingProductAndDefaultsCannotRewriteOrderFiscalAttributes(): void {
		$this->setOptions(array('robokassa_payment_tax_source' => 'product', 'robokassa_payment_payment_object_source' => 'product'));
		$product = new \WC_Product('товар', array('_robokassa_tax_rate' => 'vat10', '_robokassa_payment_object' => 'service'));
		$item = new \WC_Order_Item_Product($product, 1, 100);
		(new OrderItemSnapshot())->capture($item);
		$product->update_meta_data('_robokassa_tax_rate', 'vat20');
		$product->update_meta_data('_robokassa_payment_object', 'commodity');
		$this->assertSame('vat10', (new TaxManager())->getItemTax($item));
		$this->assertSame('service', (new PaymentObjectManager())->getItemPaymentObject($item));
		(new OrderItemSnapshot())->capture($item);
		$this->assertSame('vat10', (new TaxManager())->getItemTax($item));
	}

	public function testLegacyItemRetainsExplicitFallbackWithoutInventingHistory(): void {
		$this->setOptions(array('robokassa_payment_tax' => 'vat10'));
		$item = new \WC_Order_Item_Product(null, 1, 100);
		$this->assertNull(OrderItemSnapshot::get($item));
		$this->assertSame('vat10', (new TaxManager())->getItemTax($item));
	}
}
