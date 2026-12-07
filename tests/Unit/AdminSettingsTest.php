<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\AdminSettings;
use Robokassa\Payment\BackgroundJobs;
use Robokassa\Tests\Support\TestCase;

class AdminSettingsTest extends TestCase
{
	public function testAccountChangesScheduleOneRefreshWithoutCallingRemoteApi(): void
	{
		$admin = new AdminSettings();
		$admin->optionUpdated('robokassa_payment_MerchantLogin', 'old', 'new');
		$admin->optionUpdated('robokassa_country_code', 'RU', 'KZ');
		$admin->optionAdded('robokassa_payment_MerchantLogin', 'new');
		$this->assertCount(1, $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertSame(BackgroundJobs::CATALOG_REFRESH_HOOK, $GLOBALS['robokassa_test_scheduled_events'][0]['hook']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testUnchangedAccountAndUnrelatedSettingsDoNotRefreshCatalog(): void
	{
		$admin = new AdminSettings();
		$admin->optionUpdated('robokassa_payment_MerchantLogin', 'merchant', 'merchant');
		$admin->optionUpdated('robokassa_payment_shoppass1', 'old', 'new');
		$admin->optionAdded('other_plugin_option', 'value');
		$this->assertSame(array(), $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}
}
