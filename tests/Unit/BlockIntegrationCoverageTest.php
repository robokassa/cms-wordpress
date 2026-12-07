<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/WordPressBoundaryFixtures.php';
require_once dirname(__DIR__) . '/Support/BlockIntegrationFixtures.php';
require_once dirname(__DIR__, 2) . '/includes/class-wc-robokassa-blocks.php';

class BlockIntegrationCoverageTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant', 'robokassa_payment_wc_robokassa_enabled' => 'yes', 'robokassa_graph_enabled' => 'false'));
		$GLOBALS['robokassa_test_page_flags'] = array();
		$GLOBALS['robokassa_test_query_vars'] = array();
		$GLOBALS['robokassa_test_registered_scripts'] = array();
		$GLOBALS['robokassa_test_localized_scripts'] = array();
		$GLOBALS['robokassa_test_wc'] = new BlockGatewayContainer();
		$this->setOptions(array(\Robokassa\Payment\CurrencyCatalog::OPTION => array('version' => 1, 'context' => hash('sha256', 'merchant|RU'), 'aliases' => array_fill_keys(array('OTP', 'PODELI', 'MOKKA', 'YANDEXPAYSPLIT', 'SBP'), array('MinValue' => '10', 'MaxValue' => '500')))));
	}

	private function gateway(string $id = 'robokassa'): \WC_Payment_Gateway {
		$gateway = new \WC_Payment_Gateway();
		$gateway->id = $id;
		$gateway->title = 'gateway title';
		$gateway->description = '<strong>gateway description</strong>';
		$gateway->supports = array('products', 'refunds');
		$GLOBALS['robokassa_test_wc']->gateways[] = $gateway;
		return $gateway;
	}

	public function testGatewayDefaultsRemainAvailableWithoutDuplicatingGraphMarkup(): void {
		$this->gateway();
		$blocks = new \WC_Robokassa_Blocks('robokassa');
		$blocks->initialize();
		$this->assertSame('robokassa', $blocks->get_name());
		$this->assertTrue($blocks->is_active());
		$data = $blocks->get_payment_method_data();
		$this->assertSame('gateway title', $data['title']);
		$this->assertStringContainsString('gateway description', $data['description']);
		$this->assertSame(array('products', 'refunds'), $data['supports']);
		$this->assertSame(array('min' => null, 'max' => null), $data['limits']);
		$this->assertSame(0.0, $data['markup']);
	}

	public function testMissingGatewayNeverAdvertisesAnActiveMethodOrInventsSupports(): void {
		$blocks = new \WC_Robokassa_Blocks('unknown');
		$blocks->initialize();
		$this->assertFalse($blocks->is_active());
		$data = $blocks->get_payment_method_data();
		$this->assertSame(array(), $data['supports']);
		$this->assertSame('', $data['description']);
	}

	/** @dataProvider disabledSources */
	public function testDisabledSettingsCannotBeOverriddenByAnotherEnabledLayer(string $source): void {
		$gateway = $this->gateway();
		if ($source === 'gateway') { $gateway->enabled = 'no'; }
		if ($source === 'integration') { $this->setOptions(array('woocommerce_robokassa_settings' => array('enabled' => 'no'))); }
		if ($source === 'global') { $this->setOptions(array('robokassa_payment_wc_robokassa_enabled' => 'no')); }
		$blocks = new \WC_Robokassa_Blocks('robokassa');
		$blocks->initialize();
		$this->assertFalse($blocks->is_active());
	}

	public static function disabledSources(): array {
		return array(array('gateway'), array('integration'), array('global'));
	}

	public function testConfiguredTitlesDescriptionsAndMarkupAreExposedWithoutChangingGateway(): void {
		$gateway = $this->gateway();
		$gateway->supports = 'invalid';
		$this->setOptions(array('RobokassaOrderPageTitle_robokassa' => 'custom title', 'RobokassaOrderPageDescription_robokassa' => '<b>custom</b><script>alert(1)</script>', 'robokassa_patyment_markup' => '7.5'));
		$blocks = new \WC_Robokassa_Blocks('robokassa');
		$blocks->initialize();
		$data = $blocks->get_payment_method_data();
		$this->assertSame('custom title', $data['title']);
		$this->assertStringNotContainsString('<script>', $data['description']);
		$this->assertSame(array(), $data['supports']);
		$this->assertSame(7.5, $data['markup']);
		$this->assertSame('gateway title', $gateway->title);
	}

	public function testGatewayInstanceIsCachedAfterWooCommerceRegistrationChanges(): void {
		$this->gateway();
		$blocks = new \WC_Robokassa_Blocks('robokassa');
		$blocks->initialize();
		$this->assertSame('gateway title', $blocks->get_payment_method_data()['title']);
		$GLOBALS['robokassa_test_wc']->gateways = array();
		$this->assertTrue($blocks->is_active());
	}

	public function testIntegrationScriptsRegisterOnceWithOnlyPublicMethodMetadata(): void {
		$blocks = new \WC_Robokassa_Blocks('robokassa');
		$this->assertSame(array('robokassa-blocks-integration'), $blocks->get_payment_method_script_handles());
		$script = $GLOBALS['robokassa_test_registered_scripts']['robokassa-blocks-integration'];
		$this->assertStringEndsWith('/assets/js/robokassa-blocks.js', $script['src']);
		$this->assertContains('wc-blocks-checkout', $script['deps']);
		$this->assertContains('wp-data', $script['deps']);
		$this->assertTrue($script['inFooter']);
		$methods = $GLOBALS['robokassa_test_localized_scripts']['robokassa-blocks-integration']['robokassaPaymentMethods'];
		$this->assertCount(6, $methods);
		foreach ($methods as $method) {
			$this->assertArrayHasKey('gateway_id', $method);
			$this->assertArrayNotHasKey('class', $method);
			$this->assertArrayNotHasKey('option', $method);
		}
		$GLOBALS['robokassa_test_registered_scripts']['robokassa-blocks-integration']['fixture_registration_marker'] = true;
		$GLOBALS['robokassa_test_localized_scripts']['robokassa-blocks-integration']['robokassaPaymentMethods'][] = array('gateway_id' => 'fixture-existing-method');
		$registered = $GLOBALS['robokassa_test_registered_scripts'];
		$localized = $GLOBALS['robokassa_test_localized_scripts'];
		$this->assertSame(array('robokassa-blocks-integration'), $blocks->get_payment_method_script_handles());
		$this->assertSame($registered, $GLOBALS['robokassa_test_registered_scripts']);
		$this->assertSame($localized, $GLOBALS['robokassa_test_localized_scripts']);
	}

	public function testGraphScriptOnlyLoadsForPartnerAndRegularCheckout(): void {
		$this->setOptions(array('robokassa_graph_enabled' => 'true'));
		$blocks = new \WC_Robokassa_Blocks('robokassa_podeli');
		$this->assertSame(array('robokassa-badge-widget', 'robokassa-blocks-integration'), $blocks->get_payment_method_script_handles());
		$this->assertStringContainsString('robokassa-iframe-badge.js', $GLOBALS['robokassa_test_registered_scripts']['robokassa-badge-widget']['src']);
		$GLOBALS['robokassa_test_page_flags']['is_checkout_pay_page'] = true;
		$this->assertSame(array('robokassa-blocks-integration'), $blocks->get_payment_method_script_handles());
		$GLOBALS['robokassa_test_page_flags'] = array('is_order_received_page' => true);
		$this->assertSame(array('robokassa-blocks-integration'), $blocks->get_payment_method_script_handles());
	}

	public function testBlocksRegistrationKeepsAllSixKnownMethods(): void {
		$before = $GLOBALS['robokassa_test_actions']['woocommerce_blocks_payment_method_type_registration'] ?? array();
		\robokassa_woocommerce_block_support();
		$actions = $GLOBALS['robokassa_test_actions']['woocommerce_blocks_payment_method_type_registration'];
		$this->assertCount(count($before) + 1, $actions);
		$registry = new \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry();
		call_user_func(end($actions)[0], $registry);
		$this->assertSame((new \Robokassa\Payment\PaymentMethodRegistry())->ids(), array_map(static function ($method) { return $method->get_name(); }, $registry->methods));
		\Automattic\WooCommerce\Utilities\FeaturesUtil::$declarations = array();
		\declare_cart_checkout_blocks_compatibility();
		$this->assertSame(array(
			array('feature' => 'custom_order_tables', 'file' => ROBOKASSA_PLUGIN_FILE, 'enabled' => true),
			array('feature' => 'cart_checkout_blocks', 'file' => ROBOKASSA_PLUGIN_FILE, 'enabled' => true),
		), \Automattic\WooCommerce\Utilities\FeaturesUtil::$declarations);
	}
}

class BlockGatewayContainer extends \Robokassa_Test_WC_Container {
	public $gateways = array();
	public function payment_gateways() { return new BlockGatewayRegistry($this->gateways); }
}

class BlockGatewayRegistry {
	private $gateways;
	public function __construct(array $gateways) { $this->gateways = $gateways; }
	public function payment_gateways() { return $this->gateways; }
}
