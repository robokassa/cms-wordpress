<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\AgentManager;
use Robokassa\Payment\MarkingManager;
use Robokassa\Payment\OrderItemSnapshot;
use Robokassa\Payment\PaymentObjectManager;
use Robokassa\Payment\TaxManager;
use Robokassa\Tests\Support\TestCase;

class FiscalBoundaryCoverageTest extends TestCase {

	protected function tearDown(): void {
		unset($GLOBALS['post']);
		parent::tearDown();
	}

	/** @dataProvider markingBytes */
	public function testMarkingByteBoundaries(string $code, bool $valid): void {
		$manager = new MarkingManager();
		$this->assertSame($valid, $manager->isValidCode($code));
		if ($valid || $code === '') {
			$this->assertSame(array($code), $manager->decodeCodes(array(base64_encode($code))));
		} else {
			$this->expectException(\InvalidArgumentException::class);
			$manager->decodeCodes(array(base64_encode($code)));
		}
	}

	public static function markingBytes(): array {
		return array(
			'one byte' => array('A', true),
			'1024 bytes' => array(str_repeat('A', 1024), true),
			'1025 bytes' => array(str_repeat('A', 1025), false),
			'empty' => array('', false),
			'group separator' => array("01A\x1D91B", true),
			'newline' => array("01A\n91B", false),
			'null byte' => array("01A\0B", false),
			'utf8' => array('А', false),
		);
	}

	public function testMarkingDecoderRejectsInvalidTransportAndKeepsEmptySlots(): void {
		$manager = new MarkingManager();
		$this->assertSame(array('', '', '', 'code'), $manager->decodeCodes(array('', null, array('bad'), base64_encode('code'))));
		try {
			$manager->decodeCodes('code');
			$this->fail('список кодов должен быть массивом');
		} catch (\InvalidArgumentException $error) {
			$this->assertSame('Некорректный список кодов маркировки.', $error->getMessage());
		}
		$this->expectException(\InvalidArgumentException::class);
		$manager->decodeCodes(array('%%%invalid-base64%%%'));
	}

	public function testMarkingSnapshotRejectsForeignObjectsAndUnmarkedProducts(): void {
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'yes'));
		$manager = new MarkingManager();
		$this->assertFalse($manager->isProductMarked(null));
		$this->assertFalse($manager->isOrderItemMarked(new \WC_Order_Item()));
		$manager->saveProductField(new \stdClass());
		$manager->snapshotOrderItem(new \stdClass(), '', array());
		$item = new \WC_Order_Item_Product(new \WC_Product());
		$manager->snapshotOrderItem($item, '', array('data' => new \WC_Product()));
		$this->assertSame('', $item->get_meta(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY));
		$manager->snapshotOrderItem($item, '', array());
		$this->assertSame('', $item->get_meta(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY));
	}

	public function testMarkingFiscalSnapshotCanExplicitlyDisableCurrentProductFlag(): void {
		$marked = new \WC_Product('товар', array(MarkingManager::PRODUCT_META_KEY => 'yes'));
		$item = new \WC_Order_Item_Product($marked, 1, 10, array(OrderItemSnapshot::META_KEY => array('version' => 1, 'marking_required' => false)));
		$this->assertFalse((new MarkingManager())->isOrderItemMarked($item));
		$this->assertSame(array(), (new MarkingManager())->getCodes($item));
	}

	public function testMarkingValidationStopsFractionalAndRefundedPhysicalItems(): void {
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'yes'));
		$fractional = new \WC_Order_Item_Product(null, 1.5, 15, array(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY => 'yes'), 7, 'дробный');
		$refunded = new \WC_Order_Item_Product(null, 2, 20, array(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY => 'yes'), 8, 'возвращённый');
		$order = new \WC_Order(array('id' => 42, 'items' => array($fractional, $refunded), 'refunded' => array(8 => -1)));
		$manager = new MarkingManager();
		$errors = $manager->validateOrder($order);
		$this->assertCount(2, $errors);
		$this->assertStringContainsString('дробный: количество маркированного товара должно быть целым', $errors[0]);
		$this->assertStringContainsString('возвращённый: после возврата', $errors[1]);
		$this->assertSame(1, $manager->getRemainingQuantity($refunded));
		$this->assertSame(array(), $manager->validateOrder(null));
	}

	public function testNoRemainingPhysicalUnitsCannotProduceMarkedSecondReceipt(): void {
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'yes'));
		$item = new \WC_Order_Item_Product(null, 1, 10, array(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY => 'yes'), 7);
		new \WC_Order(array('id' => 42, 'items' => array($item), 'refunded' => array(7 => -2)));
		$manager = new MarkingManager();
		$this->assertSame(0, $manager->getRemainingQuantity($item));
		$this->expectException(\InvalidArgumentException::class);
		$manager->buildSecondReceiptItems($item, array('sum' => '10.00', 'quantity' => 1));
	}

	public function testMarkingColumnEscapesItemIdentifierAndDistinguishesCompleteness(): void {
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'yes'));
		$manager = new MarkingManager();
		$item = new \WC_Order_Item_Product(null, 1, 10, array(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY => 'yes', MarkingManager::ORDER_ITEM_CODES_META_KEY => array('code')), 7);
		ob_start();
		\robokassa_payment_render_order_marking_value(null, new \WC_Order_Item(), 9);
		\robokassa_payment_render_order_marking_value(null, $item, '7" onclick="alert(1)');
		$html = ob_get_clean();
		$this->assertStringContainsString('is-complete', $html);
		$this->assertStringContainsString('1 из 1', $html);
		$this->assertStringContainsString('data-item-id="7&quot; onclick=&quot;alert(1)"', $html);
		$this->assertStringNotContainsString('data-item-id="7" onclick=', $html);
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'no'));
		ob_start();
		\robokassa_payment_render_order_marking_header();
		$manager->renderOrderItemValue(null, $item, 7);
		$this->assertSame('', ob_get_clean());
	}

	/** @dataProvider fiscalSaveFields */
	public function testInvalidPostedFiscalFieldDoesNotEraseExistingProductValue(string $managerClass, string $method, string $meta, string $saved): void {
		$this->setOptions(array('robokassa_payment_agent_fields_enabled' => 'yes'));
		$product = new \WC_Product('товар', array($meta => $saved));
		$manager = new $managerClass();
		$_POST[$meta] = array('malformed');
		$manager->$method($product);
		$this->assertSame($saved, $product->get_meta($meta));
		$manager->$method(new \stdClass());
		$_POST = array();
		$manager->$method($product);
		$this->assertSame($saved, $product->get_meta($meta));
	}

	public static function fiscalSaveFields(): array {
		return array(
			'tax' => array(TaxManager::class, 'saveProductTaxField', '_robokassa_tax_rate', 'vat10'),
			'payment object' => array(PaymentObjectManager::class, 'saveProductPaymentObjectField', '_robokassa_payment_object', 'service'),
			'agent' => array(AgentManager::class, 'saveProductAgentFields', '_robokassa_agent_supplier_name', 'поставщик'),
		);
	}

	public function testEmptyTaxOverrideRestoresGlobalDefaultAndLegacyTaxRemainsCompatible(): void {
		$this->setOptions(array('robokassa_payment_tax' => 'vat7', 'robokassa_payment_tax_source' => 'product'));
		$product = new \WC_Product('товар', array('_robokassa_tax_rate' => 'vat10'));
		$manager = new TaxManager();
		$_POST['_robokassa_tax_rate'] = '';
		$manager->saveProductTaxField($product);
		$this->assertSame('', $product->get_meta('_robokassa_tax_rate'));
		$this->assertSame('vat7', $manager->getItemTax(new \WC_Order_Item_Product($product)));
		$this->assertSame('vat118', $manager->prepareTaxValueForDisplay('vat118'));
		$this->assertSame($manager->getTaxCodesForCountry('RU'), $manager->getTaxCodesForCountry('unknown'));
	}

	public function testDeletingPaymentObjectOverrideRestoresGlobalDefaultForMissingProduct(): void {
		$this->setOptions(array('robokassa_payment_paymentObject' => 'service', 'robokassa_payment_payment_object_source' => 'product'));
		$product = new \WC_Product('товар', array('_robokassa_payment_object' => 'excise'));
		$_POST['_robokassa_payment_object'] = '';
		$manager = new PaymentObjectManager();
		$manager->saveProductPaymentObjectField($product);
		$this->assertSame('', $product->get_meta('_robokassa_payment_object'));
		$this->assertSame('service', $manager->getItemPaymentObject(new \WC_Order_Item_Product(null)));
	}

	/** @dataProvider optionalGateways */
	public function testLegacyGatewayClassesKeepTheirIdentityAndSubscriptionCapabilities(string $class, string $id, string $title, string $adminTitle): void {
		$this->setOptions(array('robokassa_country_code' => 'KZ'));
		$gateway = new $class();
		$this->assertSame($id, $gateway->id);
		$this->assertSame($title, $gateway->title);
		$this->assertSame($adminTitle, $gateway->method_title);
		$this->assertSame(array('products'), $gateway->supports);
	}

	public static function optionalGateways(): array {
		return array(
			array('payment_robokassa_pay_method_request_podeli', 'robokassa_podeli', 'Robokassa Х Подели', 'Robokassa - Подели'),
			array('payment_robokassa_pay_method_request_credit', 'robokassa_credit', 'Рассрочка или кредит', 'Robokassa - Рассрочка или кредит'),
			array('payment_robokassa_pay_method_request_mokka', 'robokassa_mokka', 'Robokassa X Mokka', 'Robokassa - Mokka'),
			array('payment_robokassa_pay_method_request_split', 'robokassa_split', 'Robokassa X Яндекс Сплит', 'Robokassa - Яндекс Сплит'),
			array('payment_robokassa_pay_method_request_sbp', 'robokassa_sbp', 'Оплата через QR-код СБП', 'Robokassa - СБП'),
		);
	}

	public function testOptionalRegistryCompatibilityWrappersDoNotTreatPrimaryAsOptional(): void {
		$configs = \robokassa_get_optional_payment_methods_config();
		$this->assertCount(5, $configs);
		$this->assertNotContains('robokassa', array_column($configs, 'gateway_id'));
		$this->assertFalse(\robokassa_is_optional_method_enabled(array('gateway_id' => 'robokassa')));
		$this->setOptions(array('robokassa_payment_method_sbp_enabled' => 'no'));
		$this->assertFalse(\robokassa_is_optional_method_enabled(\robokassa_get_optional_method_config_by_gateway('robokassa_sbp')));
		$this->assertFalse(\robokassa_is_optional_method_active(\robokassa_get_optional_method_config_by_gateway('robokassa_sbp')));
	}
}
