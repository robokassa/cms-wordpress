<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\OrderOperationLock;
use Robokassa\Payment\PaymentContext;
use Robokassa\Payment\ResultUrl2Handler;
use Robokassa\Payment\ResultUrl2Notification;
use Robokassa\Tests\Support\TestCase;

class ResultUrl2HandlerBoundaryTest extends TestCase {

	private static $privateKey;
	private static $publicKey;

	public static function setUpBeforeClass(): void {
		self::$privateKey = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
		$details = openssl_pkey_get_details(self::$privateKey);
		self::$publicKey = $details['key'];
	}

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_shoppass1' => 'live-one',
			'robokassa_payment_shoppass2' => 'live-two',
			'robokassa_payment_testshoppass1' => 'test-one',
			'robokassa_payment_testshoppass2' => 'test-two',
		));
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'status' => 'pending', 'total' => 100, 'payment_method' => 'robokassa', 'meta' => array());
	}

	public function testInvalidSignatureNeverChangesAnOrder(): void {
		$before = $GLOBALS['robokassa_test_orders'];
		$result = $this->handler()->process('invalid-jws');
		$this->assertSame('robokassa_result2_bad_signature', $result->get_error_code());
		$this->assertSame(400, $result->get_error_data());
		$this->assertSame($before, $GLOBALS['robokassa_test_orders']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	/** @dataProvider invalidInvoices */
	public function testSignedInvalidInvoiceCannotBeCoercedToAnExistingOrder(string $invoice): void {
		$before = $GLOBALS['robokassa_test_orders'];
		$result = $this->handler()->process($this->notification(array('invId' => $invoice)));
		$this->assertSame('robokassa_result2_bad_invoice', $result->get_error_code());
		$this->assertSame($before, $GLOBALS['robokassa_test_orders']);
	}

	public static function invalidInvoices(): array {
		return array(array('42garbage'), array('-42'), array('4.2'), array('4e1'), array(str_repeat('9', 30)));
	}

	public function testSignedMissingOrderReturnsNotFoundWithoutCreatingIt(): void {
		$result = $this->handler()->process($this->notification(array('invId' => '43')));
		$this->assertSame('robokassa_result2_order_missing', $result->get_error_code());
		$this->assertSame(404, $result->get_error_data());
		$this->assertArrayNotHasKey(43, $GLOBALS['robokassa_test_orders']);
	}

	public function testSignedNotificationDoesNotTouchAnotherGateway(): void {
		$GLOBALS['robokassa_test_orders'][42]['payment_method'] = 'cod';
		$before = $GLOBALS['robokassa_test_orders'];
		$result = $this->handler()->process($this->notification());
		$this->assertSame('robokassa_result2_wrong_gateway', $result->get_error_code());
		$this->assertSame($before, $GLOBALS['robokassa_test_orders']);
	}

	public function testLiveNotificationCannotBeAppliedToASavedTestPayment(): void {
		$this->setOptions(array('robokassa_payment_test_onoff' => 'true'));
		$this->assertIsArray((new PaymentContext())->prepare(wc_get_order(42), 'robokassa'));
		$this->setOptions(array('robokassa_payment_test_onoff' => 'false'));
		$before = $GLOBALS['robokassa_test_orders'];
		$result = $this->handler()->process($this->notification());
		$this->assertSame('robokassa_result2_wrong_context', $result->get_error_code());
		$first = $GLOBALS['robokassa_test_orders'];
		$this->assertSame($result->get_error_code(), $this->handler()->process($this->notification())->get_error_code());
		$this->assertSame($first, $GLOBALS['robokassa_test_orders']);
		$after = $GLOBALS['robokassa_test_orders'];
		$this->assertCount(1, $after[42]['notes']);
		$this->assertStringContainsString('тестовом режиме', $after[42]['notes'][0]);
		unset($after[42]['notes'], $after[42]['note_meta']);
		$this->assertSame($before, $after);
	}

	public function testMerchantDriftCannotApplyAnOtherwiseValidNotification(): void {
		$this->assertIsArray((new PaymentContext())->prepare(wc_get_order(42), 'robokassa'));
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'other-merchant'));
		$before = $GLOBALS['robokassa_test_orders'];
		$result = $this->handler()->process($this->notification());
		$this->assertSame('robokassa_result2_wrong_context', $result->get_error_code());
		$first = $GLOBALS['robokassa_test_orders'];
		$this->assertSame($result->get_error_code(), $this->handler()->process($this->notification())->get_error_code());
		$this->assertSame($first, $GLOBALS['robokassa_test_orders']);
		$after = $GLOBALS['robokassa_test_orders'];
		$this->assertCount(1, $after[42]['notes']);
		$this->assertStringContainsString('Идентификатор магазина изменён', $after[42]['notes'][0]);
		unset($after[42]['notes'], $after[42]['note_meta']);
		$this->assertSame($before, $after);
	}

	public function testHoldReplayKeepsOneExpirationAndOneNoteWithoutCompletingPayment(): void {
		$jws = $this->notification(array('state' => 'HOLD'));
		$handler = $this->handler();
		$this->assertSame('OK42', $handler->process($jws));
		$first = wc_get_order(42)->get_meta('_robokassa_hold_expires_at', true);
		$this->assertSame('OK42', $handler->process($jws));
		$order = wc_get_order(42);
		$this->assertSame('on-hold', $order->get_status());
		$this->assertSame($first, $order->get_meta('_robokassa_hold_expires_at', true));
		$this->assertCount(1, $GLOBALS['robokassa_test_scheduled_events']);
		$this->assertSame('robokassa_cancel_payment_event', $GLOBALS['robokassa_test_scheduled_events'][0]['hook']);
		$this->assertSame(array(42), $GLOBALS['robokassa_test_scheduled_events'][0]['args']);
		$this->assertCount(1, $GLOBALS['robokassa_test_orders'][42]['notes']);
		$this->assertNull($order->get_date_paid('edit'));
		$this->assertArrayNotHasKey('payment_complete_calls', $GLOBALS['robokassa_test_orders'][42]);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testOkNotificationStoresOperationButWaitsForClassicPaymentConfirmation(): void {
		$this->assertSame('OK42', $this->handler()->process($this->notification()));
		$order = wc_get_order(42);
		$this->assertSame('operation-key', $order->get_meta('_robokassa_operation_key', true));
		$this->assertSame('OK', $order->get_meta('_robokassa_result2_state', true));
		$this->assertSame('BankCard', $order->get_meta('_robokassa_payment_method', true));
		$this->assertSame('operation-key', $order->get_transaction_id());
		$this->assertSame('pending', $order->get_status());
		$this->assertNull($order->get_date_paid('edit'));
		$this->assertSame(array(), $GLOBALS['robokassa_test_scheduled_events']);
	}

	public function testOlderHoldCannotRegressANewerOkOperation(): void {
		$handler = $this->handler();
		$this->assertSame('OK42', $handler->process($this->notification()));
		$before = $GLOBALS['robokassa_test_orders'];
		$this->assertSame('OK42', $handler->process($this->notification(array('state' => 'HOLD'), time() - 60)));
		$this->assertSame($before, $GLOBALS['robokassa_test_orders']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_scheduled_events']);
	}

	public function testNewerHoldAlsoCannotRegressAnOkOperation(): void {
		$handler = $this->handler();
		$this->assertSame('OK42', $handler->process($this->notification()));
		$before = $GLOBALS['robokassa_test_orders'];
		$this->assertSame('OK42', $handler->process($this->notification(array('state' => 'HOLD'), time() + 60)));
		$this->assertSame($before, $GLOBALS['robokassa_test_orders']);
	}

	public function testDifferentOperationCannotReplaceTheSavedOperation(): void {
		$handler = $this->handler();
		$this->assertSame('OK42', $handler->process($this->notification()));
		$before = $GLOBALS['robokassa_test_orders'];
		$result = $handler->process($this->notification(array('opKey' => 'different-operation'), time() + 60));
		$this->assertSame('robokassa_result2_operation_changed', $result->get_error_code());
		$first = $GLOBALS['robokassa_test_orders'];
		$this->assertSame($result->get_error_code(), $handler->process($this->notification(array('opKey' => 'different-operation'), time() + 60))->get_error_code());
		$this->assertSame($first, $GLOBALS['robokassa_test_orders']);
		$after = $GLOBALS['robokassa_test_orders'];
		$this->assertCount(1, $after[42]['notes']);
		$this->assertStringContainsString('Идентификатор операции', $after[42]['notes'][0]);
		unset($after[42]['notes'], $after[42]['note_meta']);
		$this->assertSame($before, $after);
	}

	public function testBusyNotificationIsRetryableAndDoesNotChangeTheOrder(): void {
		$lock = OrderOperationLock::acquire(42, 'notification');
		$this->assertInstanceOf(OrderOperationLock::class, $lock);
		try {
			$before = $GLOBALS['robokassa_test_orders'];
			$result = $this->handler()->process($this->notification());
			$this->assertSame('robokassa_result2_busy', $result->get_error_code());
			$this->assertSame(503, $result->get_error_data());
			$this->assertSame($before, $GLOBALS['robokassa_test_orders']);
		} finally {
			$lock->release();
		}
		$this->assertSame('OK42', $this->handler()->process($this->notification()));
	}

	public function testStorageExceptionReturnsRetryAndReleasesTheNotificationLock(): void {
		$GLOBALS['robokassa_test_order_save_callback'] = static function () { throw new \RuntimeException('storage unavailable'); };
		$result = $this->handler()->process($this->notification());
		$this->assertSame('robokassa_result2_failed', $result->get_error_code());
		$this->assertSame(503, $result->get_error_data());
		unset($GLOBALS['robokassa_test_order_save_callback']);
		$this->assertSame('OK42', $this->handler()->process($this->notification()));
	}

	private function handler(): ResultUrl2Handler {
		return new ResultUrl2Handler(new ResultUrl2Notification('merchant', self::$publicKey));
	}

	private function notification(array $changes = array(), ?int $timestamp = null): string {
		$header = $this->base64Url(json_encode(array('typ' => 'JWT', 'alg' => 'RS256')));
		$payload = $this->base64Url(json_encode(array(
			'header' => array('type' => 'PaymentStateNotification', 'version' => '1.0.0', 'timestamp' => (string)($timestamp ?? time())),
			'data' => array_merge(array('shop' => 'merchant', 'opKey' => 'operation-key', 'invId' => '42', 'state' => 'OK', 'paymentMethod' => 'BankCard', 'incSum' => '100.00'), $changes),
		)));
		openssl_sign($header . '.' . $payload, $signature, self::$privateKey, OPENSSL_ALGO_SHA256);
		return $header . '.' . $payload . '.' . $this->base64Url($signature);
	}

	private function base64Url(string $value): string {
		return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
	}
}
