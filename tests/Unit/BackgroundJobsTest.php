<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\BackgroundJobs;
use Robokassa\Tests\Support\TestCase;

class BackgroundJobsTest extends TestCase
{
	public function testUpgradeIsIdempotentAndDoesNotRewriteLegacySettingsOrOrders(): void
	{
		$this->setOptions(array('robokassa_payment_test_onoff' => 'false', 'robokassa_payment_wc_robokassa_enabled' => 'yes'));
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'meta' => array('_robokassa_second_receipt_sent' => 'yes', '_robokassa_sms_1' => array('status' => 'sent')));
		$orders = $GLOBALS['robokassa_test_orders'];
		$jobs = new BackgroundJobs();
		$jobs->upgrade();
		$first = $GLOBALS['robokassa_test_options'];
		$jobs->upgrade();
		$this->assertSame($first, $GLOBALS['robokassa_test_options']);
		$this->assertSame($orders, $GLOBALS['robokassa_test_orders']);
		$this->assertSame('false', get_option('robokassa_payment_test_onoff'));
		$this->assertSame('yes', get_option('robokassa_payment_wc_robokassa_enabled'));
		$this->assertSame(BackgroundJobs::DATA_VERSION, get_option(BackgroundJobs::VERSION_OPTION));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testActivationCreatesOnlyOneMaintenanceSchedule(): void
	{
		$jobs = new BackgroundJobs();
		$jobs->activate();
		$jobs->activate();
		$this->assertCount(1, $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertSame(BackgroundJobs::DAILY_HOOK, $GLOBALS['robokassa_test_scheduled_events'][0]['hook']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testUpgradeSchedulesMissingCatalogRefreshWithoutWaitingForDailyCron(): void
	{
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'configured-merchant'));
		$jobs = new BackgroundJobs();
		$jobs->upgrade();
		$jobs->upgrade();
		$this->assertCount(1, $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertSame(BackgroundJobs::CATALOG_REFRESH_HOOK, $GLOBALS['robokassa_test_scheduled_events'][0]['hook']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testDeactivationPersistsPendingFinancialTasksBeforeUnschedulingAndKeepsHistory(): void
	{
		$timestamp = time() + 600;
		$this->setOptions(array('cron' => array($timestamp => array(
			'robokassa_refund_check_event' => array('refund' => array('args' => array(42, 'request-1'))),
			'robokassa_hold_check_event' => array('hold' => array('args' => array(43))),
			'robokassa_cancel_payment_event' => array('cancel' => array('args' => array(44))),
			'other_plugin_event' => array('other' => array('args' => array(45))),
		))));
		foreach (array('robokassa_refund_check_event' => array(42, 'request-1'), 'robokassa_hold_check_event' => array(43), 'robokassa_cancel_payment_event' => array(44), 'other_plugin_event' => array(45)) as $hook => $args) {
			wp_schedule_single_event($timestamp, $hook, $args);
		}
		wp_schedule_event($timestamp, 'daily', BackgroundJobs::DAILY_HOOK);
		$GLOBALS['robokassa_test_orders'][42] = array('meta' => array('_robokassa_refund_requests' => array('request-1' => array('status' => 'processing'))));
		$before = $GLOBALS['robokassa_test_orders'];
		$jobs = new BackgroundJobs();
		$jobs->deactivate();
		$intents = get_option(BackgroundJobs::SUSPENDED_OPTION);
		$this->assertCount(3, $intents);
		$this->assertSame(array('robokassa_refund_check_event', 'robokassa_cancel_payment_event', 'robokassa_hold_check_event'), array_column($intents, 'hook'));
		$this->assertCount(1, $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertSame('other_plugin_event', $GLOBALS['robokassa_test_scheduled_events'][0]['hook']);
		$this->assertSame($before, $GLOBALS['robokassa_test_orders']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
		$jobs->restorePending();
		$this->assertSame(array(), get_option(BackgroundJobs::SUSPENDED_OPTION));
		$this->assertCount(4, $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertSame($timestamp, wp_next_scheduled('robokassa_refund_check_event', array(42, 'request-1')));
		$jobs->restorePending();
		$this->assertCount(4, $GLOBALS['robokassa_test_scheduled_events']);
	}

	public function testRestoringOverdueTaskDoesNotPerformFinancialRequestOrDuplicateExistingTask(): void
	{
		$this->setOptions(array(BackgroundJobs::SUSPENDED_OPTION => array(
			array('hook' => 'robokassa_refund_check_event', 'args' => array(42, 'request-1'), 'at' => time() - 100),
			array('hook' => 'robokassa_hold_check_event', 'args' => array(43), 'at' => time() - 100),
		)));
		wp_schedule_single_event(time() + 10, 'robokassa_refund_check_event', array(42, 'request-1'));
		(new BackgroundJobs())->restorePending();
		$this->assertCount(2, $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertGreaterThan(time(), wp_next_scheduled('robokassa_hold_check_event', array(43)));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testUnknownPersistedTaskIsRetainedWithoutExecutingOrScheduling(): void
	{
		$unknown = array('hook' => 'untrusted_hook', 'args' => array(42), 'at' => time());
		$this->setOptions(array(BackgroundJobs::SUSPENDED_OPTION => array($unknown)));
		(new BackgroundJobs())->restorePending();
		$this->assertSame(array($unknown), get_option(BackgroundJobs::SUSPENDED_OPTION));
		$this->assertSame(array(), $GLOBALS['robokassa_test_scheduled_events']);
	}
}
