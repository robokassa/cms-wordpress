<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Payment\WC_WP_robokassa;
use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/WordPressBoundaryFixtures.php';

class GatewayAvailabilityCoverageTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array('robokassa_payment_wc_robokassa_enabled' => 'yes', 'robokassa_payment_MerchantLogin' => 'merchant', 'robokassa_graph_enabled' => 'false', CurrencyCatalog::OPTION => array('version' => 1, 'context' => hash('sha256', 'merchant|RU'), 'aliases' => array('OTP' => array('MinValue' => '50', 'MaxValue' => '150')))));
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'total' => 100, 'order_key' => 'private-key', 'payment_method' => 'robokassa_credit', 'status' => 'pending');
	}

	public function testOrderPayAmountTakesPrecedenceOverCartAndRejectsWrongKey(): void {
		$GLOBALS['robokassa_test_page_flags']['is_checkout_pay_page'] = true;
		$GLOBALS['robokassa_test_query_vars']['order-pay'] = 42;
		$GLOBALS['robokassa_test_wc']->cart = new AvailabilityCart(200);
		$gateway = new GatewayAvailabilityProbe('robokassa_credit');
		$_GET['key'] = 'private-key';
		$this->assertSame(100.0, $gateway->amount());
		$this->assertTrue($gateway->is_available());
		$_GET['key'] = 'wrong';
		$this->assertSame(200.0, $gateway->amount());
		$this->assertFalse($gateway->is_available());
		$GLOBALS['robokassa_test_query_vars']['order-pay'] = 999;
		$this->assertSame(200.0, $gateway->amount());
		$GLOBALS['robokassa_test_query_vars']['order-pay'] = 0;
		$this->assertSame(200.0, $gateway->amount());
	}

	public function testProspectiveMarkupControlsPartnerLimitsBeforePaymentSelection(): void {
		$GLOBALS['robokassa_test_wc']->cart = new AvailabilityCart(100);
		$gateway = new GatewayAvailabilityProbe('robokassa_credit');
		$this->assertSame(100.0, $gateway->amount());
		$this->assertTrue($gateway->is_available());
		$this->setOptions(array('robokassa_patyment_markup' => '60'));
		$this->assertSame(160.0, $gateway->amount());
		$this->assertFalse($gateway->is_available());
	}

	public function testMissingCartDefersAmountLimitsButNeverIgnoresDisabledConfiguration(): void {
		$gateway = new GatewayAvailabilityProbe('robokassa_credit');
		$this->assertNull($gateway->amount());
		$this->assertTrue($gateway->is_available());
		$this->setOptions(array('robokassa_payment_method_credit_enabled' => 'no'));
		$this->assertFalse($gateway->is_available());
		$this->setOptions(array('robokassa_payment_method_credit_enabled' => 'yes', 'robokassa_payment_wc_robokassa_enabled' => 'no'));
		$this->assertFalse($gateway->is_available());
	}

	public function testSubscriptionOrderPayAllowsOnlyPrimaryGateway(): void {
		$GLOBALS['robokassa_test_page_flags']['is_checkout_pay_page'] = true;
		$GLOBALS['robokassa_test_query_vars']['order-pay'] = 42;
		$GLOBALS['robokassa_test_subscriptions'] = array(wc_get_order(42));
		$this->assertFalse((new GatewayAvailabilityProbe('robokassa_credit'))->is_available());
		$this->assertTrue((new GatewayAvailabilityProbe('robokassa'))->is_available());
	}

	public function testSavedGatewayLabelsAndDescriptionsRemainCompatibleWithStoreOverrides(): void {
		$this->setOptions(array('RobokassaOrderPageTitle_robokassa' => 'оплата магазина', 'RobokassaOrderPageDescription_robokassa' => 'описание магазина', 'woocommerce_robokassa_settings' => array('enabled' => 'no')));
		$gateway = new GatewayAvailabilityProbe('robokassa');
		$this->assertSame('оплата магазина', $gateway->title);
		$this->assertSame('описание магазина', $gateway->description);
		$this->assertSame('yes', $gateway->form_fields['enabled']['default']);
		$this->assertSame('no', $gateway->enabled);
		$this->assertFalse($gateway->is_available());
		$this->setOptions(array('robokassa_country_code' => 'KZ'));
		$kz = new GatewayAvailabilityProbe('robokassa');
		$this->assertNotContains('refunds', $kz->supports);
		$this->assertContains('subscriptions', $kz->supports);
	}
}

class GatewayAvailabilityProbe extends WC_WP_robokassa {
	public function __construct(string $id) {
		$this->id = $id;
		$this->title = 'default';
		$this->description = 'default description';
		$this->long_name = 'Robokassa';
		parent::__construct();
	}
	public function amount() { return $this->get_current_payment_amount(); }
}

class AvailabilityCart extends \WC_Cart {
	private $amount;
	public function __construct($amount) { parent::__construct($amount); $this->amount = $amount; }
	public function get_total($context = '') { return $this->amount; }
	public function get_fees() { return array(); }
}
