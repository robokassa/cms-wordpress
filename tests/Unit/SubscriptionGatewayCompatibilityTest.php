<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\PaymentMethodRegistry;
use Robokassa\Payment\WC_WP_robokassa;
use Robokassa\Tests\Support\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SubscriptionGatewayCompatibilityTest extends TestCase {

	/** @dataProvider subscriptionPlugins */
	public function testFlexibleRegistrationPreservesHistoricalWcsGatewayHooks(bool $withWcs): void {
		$this->assertFalse(class_exists('WC_Subscriptions_Order'));
		if ($withWcs) {
			class_alias(LegacySubscriptionOrderProbe::class, 'WC_Subscriptions_Order');
		}
		$registered = new \ReflectionProperty(WC_WP_robokassa::class, 'registered_subscription_hooks');
		$registered->setAccessible(true);
		$registered->setValue(null, array());
		$GLOBALS['robokassa_test_actions'] = array();
		foreach ((new PaymentMethodRegistry())->ids() as $id) {
			$gateway = new SubscriptionGatewayRegistrationProbe($id);
			$gateway->register();
			(new SubscriptionGatewayRegistrationProbe($id))->register();
			$hook = 'woocommerce_scheduled_subscription_payment_' . $id;
			$actions = $GLOBALS['robokassa_test_actions'][$hook] ?? array();
			if ($id === 'robokassa' || $withWcs) {
				$this->assertCount(1, $actions, $hook);
				$this->assertSame(array($gateway, 'scheduled_subscription_payment'), $actions[0][0]);
				$this->assertSame(2, $actions[0][1]);
			} else {
				$this->assertSame(array(), $actions, $hook);
			}
		}
	}

	public static function subscriptionPlugins(): array {
		return array('without legacy WCS class' => array(false), 'with legacy WCS class' => array(true));
	}
}

class SubscriptionGatewayRegistrationProbe extends WC_WP_robokassa {

	public function __construct(string $id) {
		$this->id = $id;
	}

	public function register(): void {
		$this->register_subscription_hooks();
	}
}

class LegacySubscriptionOrderProbe {
}
