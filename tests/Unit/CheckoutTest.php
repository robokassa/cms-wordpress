<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\Checkout;
use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Tests\Support\TestCase;

class CheckoutTest extends TestCase
{
	private $cart;

	protected function setUp(): void
	{
		parent::setUp();
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_wc_robokassa_enabled' => 'yes',
			'robokassa_patyment_markup' => '10',
			CurrencyCatalog::OPTION => array('version' => 1, 'context' => hash('sha256', 'merchant|RU'), 'aliases' => array('PODELI' => array('Alias' => 'PODELI'))),
		));
		$this->cart = new CheckoutCartFixture(95);
		$gateways = array(
			'robokassa' => new CheckoutGatewayFixture('robokassa', 0, 10000),
			'robokassa_podeli' => new CheckoutGatewayFixture('robokassa_podeli', 100, 110),
			'bacs' => new CheckoutGatewayFixture('bacs', 0, 10000),
		);
		$session = new \Robokassa_Test_Session();
		$session->set('chosen_payment_method', 'bacs');
		$GLOBALS['robokassa_test_wc'] = new CheckoutContainerFixture($this->cart, $session, $gateways);
	}

	public function testProspectiveAvailabilityUsesCartTotalWithCandidateMarkup(): void
	{
		$this->assertSame(104.5, (new Checkout())->prospectiveAmount($this->cart));
		(new Checkout())->updatePaymentMethod(array('payment_method' => 'robokassa_podeli'));
		$this->assertSame('robokassa_podeli', WC()->session->get('chosen_payment_method'));
		$this->assertSame(104.5, $this->cart->get_total());
		$this->assertSame(array('markup_applied' => '9.50', 'markup_amount' => '9.50', 'subscription_agreement' => ''), (new Checkout())->cartData());
		$this->assertCount(1, $this->cart->get_fees());
		$this->assertSame(104.5, (new Checkout())->prospectiveAmount($this->cart));
		(new Checkout())->updatePaymentMethod(array('payment_method' => 'bacs'));
		$this->assertSame(95.0, $this->cart->get_total());
		$this->assertSame(array(), $this->cart->get_fees());
	}

	public function testUnavailableProspectiveAmountRestoresPreviousSelectionAndTotals(): void
	{
		WC()->payment_gateways()->payment_gateways()['robokassa_podeli']->maximum = 100;
		try {
			(new Checkout())->updatePaymentMethod(array('payment_method' => 'robokassa_podeli'));
			$this->fail('недоступный способ оплаты должен отклоняться');
		} catch (\InvalidArgumentException $error) {
			$this->assertSame('bacs', WC()->session->get('chosen_payment_method'));
			$this->assertSame(95.0, $this->cart->get_total());
			$this->assertSame(2, $this->cart->calculations);
		}
	}

	public function testSubscriptionAgreementUsesClassicTextAndFollowsCartContents(): void {
		$this->setOptions(array(
			'robokassa_agreement_text' => 'Согласие на регулярные списания: <a href="%s">политика</a> и <a href="%s">оферта</a>',
			'robokassa_agreement_pd_link' => 'https://shop.example.test/privacy',
			'robokassa_agreement_oferta_link' => 'https://shop.example.test/offer',
		));
		$checkout = new Checkout();
		$this->assertSame('', $checkout->cartData()['subscription_agreement']);
		$GLOBALS['robokassa_test_cart_subscription'] = true;
		$this->assertSame(\robokassa_get_privacy_policy_text('', 'checkout'), $checkout->cartData()['subscription_agreement']);
		$this->assertStringContainsString('https://shop.example.test/privacy', $checkout->cartData()['subscription_agreement']);
		$this->assertStringContainsString('https://shop.example.test/offer', $checkout->cartData()['subscription_agreement']);
		$GLOBALS['robokassa_test_cart_subscription'] = false;
		$this->assertSame('', $checkout->cartData()['subscription_agreement']);
	}

	public function testSubscriptionAgreementCannotBeAdvertisedForDisabledModuleOrInvalidTemplate(): void {
		$GLOBALS['robokassa_test_cart_subscription'] = true;
		$this->setOptions(array('robokassa_agreement_text' => 'незавершённый %'));
		$this->assertSame('', (new Checkout())->cartData()['subscription_agreement']);
		$this->setOptions(array('robokassa_agreement_text' => 'Согласие на регулярные списания', 'robokassa_payment_wc_robokassa_enabled' => 'no'));
		$this->assertSame('', (new Checkout())->cartData()['subscription_agreement']);
		$this->setOptions(array('robokassa_payment_wc_robokassa_enabled' => 'yes'));
		$GLOBALS['robokassa_test_wc']->cart = null;
		$this->assertSame('', (new Checkout())->cartData()['subscription_agreement']);
	}

	/** @dataProvider unavailableMethods */
	public function testUnavailableSelectionCannotChangeSession($options, $method): void
	{
		$this->setOptions($options);
		try {
			(new Checkout())->updatePaymentMethod(array('payment_method' => $method));
			$this->fail('недоступный способ оплаты должен отклоняться');
		} catch (\InvalidArgumentException $error) {
			$this->assertSame('bacs', WC()->session->get('chosen_payment_method'));
			$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
		}
	}

	public static function unavailableMethods(): array
	{
		return array(
			array(array('robokassa_payment_wc_robokassa_enabled' => 'no'), 'robokassa'),
			array(array('robokassa_payment_method_podeli_enabled' => 'no'), 'robokassa_podeli'),
			array(array('robokassa_country_code' => 'KZ'), 'robokassa_podeli'),
			array(array(), 'missing_gateway'),
		);
	}

	/** @dataProvider disabledMarkup */
	public function testDisabledGatewayOrModuleDoesNotAddMarkup($options): void
	{
		$this->setOptions($options);
		WC()->session->set('chosen_payment_method', 'robokassa');
		(new Checkout())->addFees($this->cart);
		$this->assertSame(array(), $this->cart->get_fees());
	}

	public static function disabledMarkup(): array
	{
		return array(
			array(array('robokassa_payment_wc_robokassa_enabled' => 'no')),
			array(array('woocommerce_robokassa_settings' => array('enabled' => 'no'))),
			array(array('robokassa_patyment_markup' => '0')),
			array(array('robokassa_patyment_markup' => '1e999')),
		);
	}

	public function testDefaultSelectionRespectsGlobalAndGatewaySwitches(): void
	{
		$_GET['payment_method'] = 'podeli';
		$this->assertSame('robokassa_podeli', (new Checkout())->defaultMethod('bacs'));
		$this->setOptions(array('woocommerce_robokassa_podeli_settings' => array('enabled' => 'no')));
		$this->assertSame('bacs', (new Checkout())->defaultMethod('bacs'));
		$this->setOptions(array('robokassa_payment_wc_robokassa_enabled' => 'no'));
		$_GET['payment_method'] = 'robokassa';
		$this->assertSame('bacs', (new Checkout())->defaultMethod('bacs'));
	}

	public function testDisabledWooGatewayCannotBeSelected(): void
	{
		WC()->payment_gateways()->payment_gateways()['robokassa']->enabled = 'no';
		$this->expectException(\InvalidArgumentException::class);
		(new Checkout())->updatePaymentMethod(array('payment_method' => 'robokassa'));
	}

	public function testMissingWooSessionDoesNotCrashFeeCalculation(): void
	{
		$GLOBALS['robokassa_test_wc'] = null;
		(new Checkout())->addFees($this->cart);
		$this->assertSame(array(), $this->cart->get_fees());
		$this->expectException(\InvalidArgumentException::class);
		(new Checkout())->updatePaymentMethod(array('payment_method' => 'robokassa'));
	}

	public function testMalformedSelectionDoesNotChangeSession(): void
	{
		try {
			(new Checkout())->updatePaymentMethod(array('payment_method' => array('robokassa')));
			$this->fail('некорректный способ оплаты должен отклоняться');
		} catch (\InvalidArgumentException $error) {
			$this->assertSame('bacs', WC()->session->get('chosen_payment_method'));
		}
	}
}

class CheckoutContainerFixture
{
	public $cart;
	public $session;
	private $gateways;

	public function __construct($cart, $session, $gateways) {
		$this->cart = $cart;
		$this->session = $session;
		$this->gateways = $gateways;
	}

	public function payment_gateways() {
		return new class($this->gateways) {
			private $gateways;
			public function __construct($gateways) { $this->gateways = $gateways; }
			public function payment_gateways() { return $this->gateways; }
		};
	}
}

class CheckoutGatewayFixture extends \WC_Payment_Gateway
{
	private $minimum;
	public $maximum;

	public function __construct($id, $minimum, $maximum) {
		$this->id = $id;
		$this->enabled = 'yes';
		$this->minimum = $minimum;
		$this->maximum = $maximum;
	}

	public function is_available() {
		$amount = WC()->cart->get_total();
		return $this->enabled === 'yes' && $amount >= $this->minimum && $amount <= $this->maximum;
	}
}

class CheckoutCartFixture extends \WC_Cart
{
	public $calculations = 0;

	public function fees_api() {
		return new class($this) {
			private $cart;
			public function __construct($cart) { $this->cart = $cart; }
			public function add_fee($fee) { $this->cart->fees[$fee['id']] = (object)$fee; }
		};
	}

	public function get_fees() { return $this->fees; }

	public function get_total($context = 'edit') {
		return (float)$this->get_cart_contents_total() + array_sum(array_map(static function ($fee) { return $fee->amount; }, $this->fees));
	}

	public function calculate_totals() {
		$this->calculations++;
		$this->fees = array();
		(new Checkout())->addFees($this);
	}
}
