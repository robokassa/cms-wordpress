<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\AgentManager;
use Robokassa\Payment\Helper;
use Robokassa\Payment\MarkingManager;
use Robokassa\Payment\PaymentObjectManager;
use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/WordPressBoundaryFixtures.php';

class FiscalProductFieldsCoverageTest extends TestCase {

	protected function tearDown(): void {
		unset($GLOBALS['post']);
		parent::tearDown();
	}

	/** @dataProvider productTaxCountries */
	public function testTaxEditorShowsCountrySpecificRatesAndRetainsStoredOverride(string $country, string $selected, string $excluded): void {
		$this->setOptions(array('robokassa_country_code' => $country));
		$GLOBALS['post'] = new \WP_Post(123);
		$GLOBALS['robokassa_test_post_meta'][123]['_robokassa_tax_rate'] = $selected;
		ob_start();
		\robokassa_payment_render_product_tax_field();
		$html = ob_get_clean();
		$field = $GLOBALS['robokassa_test_select_fields'][0];
		$this->assertSame('_robokassa_tax_rate', $field['id']);
		$this->assertSame($selected, $field['value']);
		$this->assertArrayHasKey('', $field['options']);
		$this->assertArrayHasKey($selected, $field['options']);
		$this->assertArrayNotHasKey($excluded, $field['options']);
		$this->assertStringContainsString('value="' . $selected . '" selected="selected"', $html);
		$this->assertSame($selected, get_post_meta(123, '_robokassa_tax_rate', true));
	}

	public static function productTaxCountries(): array {
		return array('RU' => array('RU', 'vat7', 'vat12'), 'KZ' => array('KZ', 'vat12', 'vat20'));
	}

	public function testFiscalProductEditorsDoNotRenderOutsideAProductPost(): void {
		$this->setOptions(array('robokassa_payment_agent_fields_enabled' => 'yes'));
		unset($GLOBALS['post']);
		ob_start();
		\robokassa_payment_render_product_tax_field();
		\robokassa_payment_render_product_payment_object_field();
		\robokassa_payment_render_product_agent_fields();
		$this->assertSame('', ob_get_clean());
		$this->assertSame(array(), $GLOBALS['robokassa_test_select_fields']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_text_fields']);
	}

	public function testPaymentObjectEditorKeepsValidSelectionAndSkipsIncompleteCatalogEntries(): void {
		$GLOBALS['post'] = new \WP_Post(123);
		$GLOBALS['robokassa_test_post_meta'][123]['_robokassa_payment_object'] = 'service';
		$original = Helper::$paymentObjects;
		try {
			Helper::$paymentObjects[] = array('title' => 'без кода');
			Helper::$paymentObjects[] = array('code' => 'missing-title');
			ob_start();
			\robokassa_payment_render_product_payment_object_field();
			$html = ob_get_clean();
			$field = $GLOBALS['robokassa_test_select_fields'][0];
			$this->assertSame('_robokassa_payment_object', $field['id']);
			$this->assertSame('service', $field['value']);
			$this->assertArrayHasKey('', $field['options']);
			$this->assertArrayHasKey('commodity', $field['options']);
			$this->assertArrayNotHasKey('missing-title', $field['options']);
			$this->assertContains('missing-title', (new PaymentObjectManager())->getKnownPaymentObjects());
			$this->assertStringContainsString('value="service" selected="selected"', $html);
			$this->assertStringNotContainsString('без кода', $html);
		} finally {
			Helper::$paymentObjects = $original;
		}
	}

	public function testAgentEditorKeepsSupplierDataAndEscapesItThroughWooCommerceFields(): void {
		$this->setOptions(array('robokassa_payment_agent_fields_enabled' => 'yes'));
		$GLOBALS['post'] = new \WP_Post(123);
		$GLOBALS['robokassa_test_post_meta'][123] = array(
			'_robokassa_agent_type' => 'commission_agent',
			'_robokassa_agent_supplier_name' => 'поставщик " <script>alert(1)</script>',
			'_robokassa_agent_supplier_inn' => '7700000000',
			'_robokassa_agent_supplier_phones' => '+79000000001, +79000000002',
		);
		ob_start();
		\robokassa_payment_render_product_agent_fields();
		$html = ob_get_clean();
		$this->assertCount(1, $GLOBALS['robokassa_test_select_fields']);
		$this->assertSame('commission_agent', $GLOBALS['robokassa_test_select_fields'][0]['value']);
		$this->assertCount(7, $GLOBALS['robokassa_test_select_fields'][0]['options']);
		$this->assertCount(3, $GLOBALS['robokassa_test_text_fields']);
		$this->assertSame('поставщик " <script>alert(1)</script>', $GLOBALS['robokassa_test_text_fields'][0]['value']);
		$this->assertSame('7700000000', $GLOBALS['robokassa_test_text_fields'][1]['value']);
		$this->assertSame('+79000000001, +79000000002', $GLOBALS['robokassa_test_text_fields'][2]['value']);
		$this->assertTrue($GLOBALS['robokassa_test_text_fields'][2]['desc_tip']);
		$this->assertStringContainsString('options_group--robokassa-agent', $html);
		$this->assertStringContainsString('&lt;script&gt;', $html);
		$this->assertStringNotContainsString('<script>', $html);
	}

	/** @dataProvider hiddenAgentFields */
	public function testAgentEditorIsHiddenWhenDisabledOrUnavailableInCountry(array $options): void {
		$this->setOptions($options);
		$GLOBALS['post'] = new \WP_Post(123);
		ob_start();
		\robokassa_payment_render_product_agent_fields();
		$this->assertSame('', ob_get_clean());
		$this->assertSame(array(), $GLOBALS['robokassa_test_select_fields']);
	}

	public static function hiddenAgentFields(): array {
		return array('disabled' => array(array('robokassa_payment_agent_fields_enabled' => 'no')), 'KZ' => array(array('robokassa_payment_agent_fields_enabled' => 'yes', 'robokassa_country_code' => 'KZ')));
	}

	public function testLegacyProductSaveHooksPersistValidatedFiscalAttributesAndSnapshotMarking(): void {
		$this->setOptions(array('robokassa_payment_agent_fields_enabled' => 'yes', MarkingManager::OPTION_ENABLED => 'yes'));
		$product = new \WC_Product('товар');
		$_POST = array(
			'_robokassa_tax_rate' => 'vat118',
			'_robokassa_payment_object' => 'service',
			'_robokassa_agent_type' => 'attorney',
			'_robokassa_agent_supplier_name' => ' поставщик ',
			'_robokassa_agent_supplier_inn' => ' 7700000000 ',
			'_robokassa_agent_supplier_phones' => ' +79000000001 ',
			MarkingManager::PRODUCT_META_KEY => 'yes',
		);
		\robokassa_payment_save_product_tax_field($product);
		\robokassa_payment_save_product_payment_object_field($product);
		\robokassa_payment_save_product_agent_fields($product);
		\robokassa_payment_save_product_marking_field($product);
		$this->assertSame('vat120', $product->get_meta('_robokassa_tax_rate'));
		$this->assertSame('service', $product->get_meta('_robokassa_payment_object'));
		$this->assertSame('поставщик', $product->get_meta('_robokassa_agent_supplier_name'));
		$this->assertSame('7700000000', $product->get_meta('_robokassa_agent_supplier_inn'));
		$this->assertSame('yes', $product->get_meta(MarkingManager::PRODUCT_META_KEY));
		$this->setOptions(array('robokassa_payment_tax_source' => 'product', 'robokassa_payment_payment_object_source' => 'product'));
		$item = new \WC_Order_Item_Product($product);
		\robokassa_payment_snapshot_order_item_marking($item, 'key', array('data' => $product), null);
		$this->assertSame('yes', $item->get_meta(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY));
		$this->setOptions(array('robokassa_payment_tax_source' => 'global', 'robokassa_payment_tax' => 'vat7', 'robokassa_payment_payment_object_source' => 'global', 'robokassa_payment_paymentObject' => 'commodity'));
		$this->assertSame('vat120', \robokassa_payment_get_item_tax($item));
		$this->assertSame('service', \robokassa_payment_get_item_payment_object($item));
		ob_start();
		\robokassa_payment_render_product_marking_field();
		$this->assertStringContainsString('id="_robokassa_marking_required"', ob_get_clean());
	}

	public function testDisabledAgentFeatureDoesNotEraseExistingSupplierInformation(): void {
		$product = new \WC_Product('товар', array('_robokassa_agent_type' => 'attorney', '_robokassa_agent_supplier_name' => 'поставщик'));
		$this->setOptions(array('robokassa_payment_agent_fields_enabled' => 'no'));
		$_POST['_robokassa_agent_supplier_name'] = '';
		(new AgentManager())->saveProductAgentFields($product);
		$this->assertSame('attorney', $product->get_meta('_robokassa_agent_type'));
		$this->assertSame('поставщик', $product->get_meta('_robokassa_agent_supplier_name'));
	}
}
