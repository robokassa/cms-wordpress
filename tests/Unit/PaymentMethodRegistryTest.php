<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Payment\PaymentMethodRegistry;
use Robokassa\Payment\Settings;
use Robokassa\Tests\Support\TestCase;

class PaymentMethodRegistryTest extends TestCase
{
	private function registry(): PaymentMethodRegistry
	{
		$catalog = new class extends CurrencyCatalog {
			public function read() { return array('SBP' => array('Alias' => 'SBP')); }
		};
		return new PaymentMethodRegistry(new Settings(), $catalog);
	}

	public function testKnownMethodsRemainKnownWhenDisabledForCheckout(): void
	{
		$registry = $this->registry();
		$this->assertCount(6, $registry->ids());
		$this->assertSame(array('robokassa', 'robokassa_sbp'), $registry->activeIds());
		$this->setOptions(array('robokassa_payment_method_sbp_enabled' => 'no'));
		$this->assertSame(array('robokassa'), $registry->activeIds());
		$this->assertTrue($registry->isKnown('robokassa_sbp'));
		$this->assertFalse($registry->isKnown('robokassa_fake'));
	}

	public function testCountryChangeOnlyChangesCheckoutAvailability(): void
	{
		$registry = $this->registry();
		$known = $registry->ids();
		$this->setOptions(array('robokassa_country_code' => 'KZ'));
		$this->assertSame(array('robokassa'), $registry->activeIds());
		$this->assertSame($known, $registry->ids());
	}

	public function testGatewayClassRegistrationIsIdempotent(): void
	{
		$first = robokassa_payment_add_WC_WP_robokassa_class(array('existing'));
		$this->assertCount(7, $first);
		$this->assertSame($first, robokassa_payment_add_WC_WP_robokassa_class($first));
	}
}
