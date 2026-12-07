<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\Checkout;
use Robokassa\Tests\Support\TestCase;

class CheckoutRequestBoundaryTest extends TestCase {

	private $cart;
	private $gateway;

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array('robokassa_payment_wc_robokassa_enabled' => 'yes', 'robokassa_patyment_markup' => '10'));
		$this->cart = new class(100) extends \WC_Cart {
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
		};
		$this->gateway = new \WC_Payment_Gateway();
		$this->gateway->id = 'robokassa';
		$this->gateway->enabled = 'yes';
		$other = new \WC_Payment_Gateway();
		$other->id = 'cod';
		$other->enabled = 'yes';
		$GLOBALS['robokassa_test_wc'] = new class($this->cart, $this->gateway, $other) {
			public $cart;
			public $session;
			private $gateways;
			public function __construct($cart, $gateway, $other) {
				$this->cart = $cart;
				$this->session = new \Robokassa_Test_Session();
				$this->session->set('chosen_payment_method', 'cod');
				$this->gateways = array('robokassa' => $gateway, 'cod' => $other);
			}
			public function payment_gateways() {
				return new class($this->gateways) {
					private $gateways;
					public function __construct($gateways) { $this->gateways = $gateways; }
					public function payment_gateways() { return $this->gateways; }
				};
			}
		};
	}

	public function testUnsynchronizedSelectionUpdatesCartButRequiresBuyerToConfirmTheNewPrice(): void {
		$this->assertSame(100.0, $this->cart->get_total());
		$this->assertConflict($this->request('robokassa'));
		$this->assertSame('robokassa', WC()->session->get('chosen_payment_method'));
		$this->assertSame(110.0, $this->cart->get_total());
		$this->assertSame('10.00', (new Checkout())->cartData()['markup_applied']);
		$this->assertSame(1, $this->cart->calculations);
		(new Checkout())->updateCheckoutPaymentMethod(null, $this->request('robokassa'));
		$this->assertSame(110.0, $this->cart->get_total());
		$this->assertSame(2, $this->cart->calculations);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testSwitchAwayFromRobokassaRemovesItsFeeBeforeConfirmingTheNewPrice(): void {
		WC()->session->set('chosen_payment_method', 'robokassa');
		$this->cart->calculate_totals();
		$this->assertSame(110.0, $this->cart->get_total());
		$this->assertConflict($this->request('cod'));
		$this->assertSame('cod', WC()->session->get('chosen_payment_method'));
		$this->assertSame(100.0, $this->cart->get_total());
		$this->assertSame(array(), $this->cart->get_fees());
		(new Checkout())->updateCheckoutPaymentMethod(null, $this->request('cod'));
		$this->assertSame(100.0, $this->cart->get_total());
	}

	/** @dataProvider ignoredRequestBoundaries */
	public function testOnlyCartCheckoutPostCanSynchronizeTheMethod(string $method, string $route, array $options): void {
		$this->setOptions($options);
		(new Checkout())->updateCheckoutPaymentMethod(null, $this->request('robokassa', $method, $route));
		$this->assertSame('cod', WC()->session->get('chosen_payment_method'));
		$this->assertSame(0, $this->cart->calculations);
		$this->assertSame(100.0, $this->cart->get_total());
	}

	public static function ignoredRequestBoundaries(): array {
		return array(
			'GET' => array('GET', '/wc/store/v1/checkout', array()),
			'PUT' => array('PUT', '/wc/store/v1/checkout', array()),
			'existing order' => array('POST', '/wc/store/v1/checkout/42', array()),
			'cart extension' => array('POST', '/wc/store/v1/cart/extensions', array()),
			'disabled module' => array('POST', '/wc/store/v1/checkout', array('robokassa_payment_wc_robokassa_enabled' => 'no')),
			'zero markup' => array('POST', '/wc/store/v1/checkout', array('robokassa_patyment_markup' => '0')),
			'negative markup' => array('POST', '/wc/store/v1/checkout', array('robokassa_patyment_markup' => '-10')),
			'nonfinite markup' => array('POST', '/wc/store/v1/checkout', array('robokassa_patyment_markup' => '1e999')),
		);
	}

	/** @dataProvider invalidMethods */
	public function testInvalidOrDisabledMethodCannotMutateCartOrSession($method, bool $disabled): void {
		if ($disabled) {
			$this->gateway->enabled = 'no';
		}
		try {
			(new Checkout())->updateCheckoutPaymentMethod(null, $this->request($method));
			$this->fail('недоступный способ оплаты должен отклоняться');
		} catch (\Exception $error) {
			$this->assertSame(400, $error->getCode());
		}
		$this->assertSame('cod', WC()->session->get('chosen_payment_method'));
		$this->assertSame(0, $this->cart->calculations);
		$this->assertSame(100.0, $this->cart->get_total());
	}

	public static function invalidMethods(): array {
		return array(array(null, false), array(array('robokassa'), false), array('unknown-gateway', false), array('robokassa', true));
	}

	private function assertConflict($request): void {
		try {
			(new Checkout())->updateCheckoutPaymentMethod(null, $request);
			$this->fail('изменившаяся цена требует повторного подтверждения');
		} catch (\Exception $error) {
			$this->assertSame(409, $error->getCode());
		}
	}

	private function request($paymentMethod, string $method = 'POST', string $route = '/wc/store/v1/checkout') {
		return new class($paymentMethod, $method, $route) {
			private $paymentMethod;
			private $method;
			private $route;
			public function __construct($paymentMethod, $method, $route) { $this->paymentMethod = $paymentMethod; $this->method = $method; $this->route = $route; }
			public function get_method() { return $this->method; }
			public function get_route() { return $this->route; }
			public function get_param($key) { return $key === 'payment_method' ? $this->paymentMethod : null; }
		};
	}
}
