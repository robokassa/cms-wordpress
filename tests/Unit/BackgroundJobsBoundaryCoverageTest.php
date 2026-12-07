<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\BackgroundJobs;
use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/ActionSchedulerFixtures.php';

class BackgroundJobsBoundaryCoverageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['robokassa_test_as_actions'] = array();
		$GLOBALS['robokassa_test_as_queries'] = array();
		$GLOBALS['robokassa_test_as_unscheduled'] = array();
	}

	public function testHookRegistrationWiresCatalogRefreshWithoutMakingANetworkRequest(): void {
		$previous = $GLOBALS['robokassa_test_actions'] ?? array();
		$GLOBALS['robokassa_test_actions'] = array();
		$catalog = new class extends CurrencyCatalog {
			public $refreshes = 0;
			public function refresh($displayErrors = false) { $this->refreshes++; return true; }
		};
		try {
			$jobs = new BackgroundJobs($catalog);
			$jobs->registerHooks();
			$this->assertSame(array($jobs, 'upgrade'), $GLOBALS['robokassa_test_actions']['init'][0][0]);
			$this->assertSame(array($jobs, 'ensureScheduled'), $GLOBALS['robokassa_test_actions']['init'][1][0]);
			$this->assertSame(array($jobs, 'restorePending'), $GLOBALS['robokassa_test_actions']['action_scheduler_init'][0][0]);
			$this->assertSame(array($jobs, 'restorePending'), $GLOBALS['robokassa_test_actions'][BackgroundJobs::RESTORE_HOOK][0][0]);
			do_action(BackgroundJobs::CATALOG_REFRESH_HOOK);
			$this->assertSame(1, $catalog->refreshes);
			$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
		} finally {
			$GLOBALS['robokassa_test_actions'] = $previous;
		}
	}

	public function testDeactivationReadsEveryPendingActionPageBeforeUnscheduling(): void {
		$GLOBALS['robokassa_test_action_counts']['action_scheduler_init'] = 1;
		$timestamp = time() + 600;
		for ($number = 0; $number < 101; $number++) {
			$GLOBALS['robokassa_test_as_actions']['robokassa_refund_check_event'][] = $this->action(array(42, 'request-' . $number), new \DateTimeImmutable('@' . $timestamp), 'refund-group');
		}
		$GLOBALS['robokassa_test_as_actions']['robokassa_hold_check_event'][] = $this->action(array(43), null, 'hold-group');
		$this->setOptions(array('cron' => array('version' => 2, 'invalid' => array('robokassa_hold_check_event' => array()), $timestamp => 'malformed')));
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'meta' => array('_robokassa_refund_requests' => array('request-0' => array('status' => 'processing'))));
		$orders = $GLOBALS['robokassa_test_orders'];
		(new BackgroundJobs())->deactivate();
		$suspended = get_option(BackgroundJobs::SUSPENDED_OPTION);
		$this->assertCount(102, $suspended);
		$this->assertSame(array(42, 'request-100'), $suspended[100]['args']);
		$this->assertSame($timestamp, $suspended[100]['at']);
		$this->assertSame('refund-group', $suspended[100]['group']);
		$this->assertSame('action_scheduler', $suspended[100]['source']);
		$this->assertSame('hold-group', $suspended[101]['group']);
		$this->assertGreaterThanOrEqual(time() - 2, $suspended[101]['at']);
		$refundQueries = array_values(array_filter($GLOBALS['robokassa_test_as_queries'], static function ($query) { return $query['hook'] === 'robokassa_refund_check_event'; }));
		$this->assertSame(array(0, 100), array_column($refundQueries, 'offset'));
		$this->assertSame(array('pending', 'pending'), array_column($refundQueries, 'status'));
		$this->assertCount(102, $GLOBALS['robokassa_test_as_unscheduled']);
		$this->assertSame(array('hook' => 'robokassa_hold_check_event', 'args' => array(43), 'group' => 'hold-group'), $GLOBALS['robokassa_test_as_unscheduled'][101]);
		$this->assertSame($orders, $GLOBALS['robokassa_test_orders']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testRestoringActionSchedulerJobsPreservesGroupAndExistingSchedule(): void {
		$GLOBALS['robokassa_test_action_counts']['action_scheduler_init'] = 1;
		$existing = time() + 300;
		as_schedule_single_action($existing, 'robokassa_refund_check_event', array(42, 'existing'), 'refunds', true);
		$this->setOptions(array(BackgroundJobs::SUSPENDED_OPTION => array(
			array('hook' => 'robokassa_refund_check_event', 'args' => array(42, 'existing'), 'at' => $existing, 'group' => 'refunds'),
			array('hook' => 'robokassa_hold_check_event', 'args' => array(43), 'at' => time() - 300, 'group' => 'holds'),
		)));
		$jobs = new BackgroundJobs();
		$jobs->restorePending();
		$this->assertSame(array(), get_option(BackgroundJobs::SUSPENDED_OPTION));
		$this->assertCount(2, $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertSame($existing, as_next_scheduled_action('robokassa_refund_check_event', array(42, 'existing'), 'refunds'));
		$this->assertGreaterThan(time(), as_next_scheduled_action('robokassa_hold_check_event', array(43), 'holds'));
		$this->assertFalse(as_next_scheduled_action('robokassa_hold_check_event', array(43), 'another-group'));
		$this->assertTrue($GLOBALS['robokassa_test_scheduled_events'][1]['unique']);
		$jobs->restorePending();
		$this->assertCount(2, $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testDuplicateCronAndActionSchedulerIntentKeepsEarliestFinancialCheck(): void {
		$GLOBALS['robokassa_test_action_counts']['action_scheduler_init'] = 1;
		$early = time() + 100;
		$late = $early + 200;
		$GLOBALS['robokassa_test_as_actions']['robokassa_hold_check_event'][] = $this->action(array(42), new \DateTimeImmutable('@' . $late), 'robokassa');
		$this->setOptions(array(BackgroundJobs::SUSPENDED_OPTION => array(array('hook' => 'robokassa_hold_check_event', 'args' => array(42), 'at' => $early, 'source' => 'wp_cron', 'group' => 'robokassa'))));
		(new BackgroundJobs())->deactivate();
		$suspended = get_option(BackgroundJobs::SUSPENDED_OPTION);
		$this->assertCount(1, $suspended);
		$this->assertSame($early, $suspended[0]['at']);
		$this->assertSame('wp_cron', $suspended[0]['source']);
		$this->assertCount(1, $GLOBALS['robokassa_test_as_unscheduled']);
	}

	private function action(array $args, ?\DateTimeImmutable $date, string $group) {
		return new class($args, $date, $group) {
			private $args;
			private $date;
			private $group;
			public function __construct($args, $date, $group) { $this->args = $args; $this->date = $date; $this->group = $group; }
			public function get_args() { return $this->args; }
			public function get_group() { return $this->group; }
			public function get_schedule() {
				return new class($this->date) {
					private $date;
					public function __construct($date) { $this->date = $date; }
					public function get_date() { return $this->date; }
				};
			}
		};
	}
}
