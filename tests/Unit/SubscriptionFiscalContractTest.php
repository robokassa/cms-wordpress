<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\OrderItemSnapshot;
use Robokassa\Payment\ReceiptBuilder;
use Robokassa\Tests\Support\TestCase;

class SubscriptionFiscalContractTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions( array(
			'robokassa_payment_sno' => 'osn',
			'robokassa_payment_tax' => 'none',
			'robokassa_payment_tax_source' => 'global',
			'robokassa_payment_paymentObject' => 'commodity',
			'robokassa_payment_payment_object_source' => 'global',
			'robokassa_payment_paymentObject_shipping' => 'service',
			'robokassa_payment_paymentMethod' => 'prepayment',
		) );
	}

	/** @dataProvider savedFiscalAttributes */
	public function testRenewalReceiptKeepsEachSavedTaxAndPaymentObject( string $country, string $sno, array $taxes ): void {
		$this->setOptions( array( 'robokassa_country_code' => $country, 'robokassa_payment_sno' => $sno ) );
		$items = array();
		foreach ( $taxes as $index => $tax ) {
			$items[] = new \WC_Order_Item_Product( null, 2, 100, array(
				OrderItemSnapshot::META_KEY => array( 'version' => 1, 'tax' => $tax, 'payment_object' => $index === 0 ? 'service' : 'job' ),
			), $index + 1, 'сохранённая позиция' );
		}
		$order = new \WC_Order( array( 'id' => 42, 'items' => $items, 'shipping' => 10, 'total' => 210 ) );
		$receipt = ( new ReceiptBuilder() )->buildSubscription( $order );
		$this->assertSame( array_merge( $taxes, array( 'none' ) ), array_column( $receipt['items'], 'tax' ) );
		$this->assertSame( array( 'service', 'job', 'service' ), array_column( $receipt['items'], 'payment_object' ) );
		$this->assertSame( array( 50.0, 50.0, 10.0 ), array_column( $receipt['items'], 'cost' ) );
		$this->assertSame( array( 'name', 'quantity', 'cost', 'payment_object', 'payment_method', 'tax' ), array_keys( $receipt['items'][0] ) );
	}

	public static function savedFiscalAttributes(): array {
		return array(
			'ru mixed rates' => array( 'RU', 'osn', array( 'vat10', 'vat20' ) ),
			'ru simplified tax system with vat' => array( 'RU', 'usn_income', array( 'vat5', 'vat7' ) ),
			'kz mixed rates' => array( 'KZ', 'osn', array( 'vat12', 'vat16' ) ),
		);
	}

	public function testLegacyRenewalUsesConfiguredProductSourcesWithoutCreatingSnapshots(): void {
		$this->setOptions( array(
			'robokassa_payment_tax_source' => 'product',
			'robokassa_payment_payment_object_source' => 'product',
			'robokassa_payment_paymentObject_shipping' => '',
		) );
		$product = new \WC_Product( 'услуга', array( '_robokassa_tax_rate' => 'vat10', '_robokassa_payment_object' => 'service' ) );
		$item = new \WC_Order_Item_Product( $product, 2, 100 );
		$order = new \WC_Order( array( 'id' => 42, 'items' => array( $item ), 'shipping' => 10, 'total' => 110 ) );
		$receipt = ( new ReceiptBuilder() )->buildSubscription( $order );
		$this->assertSame( array( 'vat10', 'none' ), array_column( $receipt['items'], 'tax' ) );
		$this->assertSame( array( 'service', 'commodity' ), array_column( $receipt['items'], 'payment_object' ) );
		$this->assertSame( '', $item->get_meta( OrderItemSnapshot::META_KEY ) );
	}
}
