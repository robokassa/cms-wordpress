<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\HoldService;
use Robokassa\Payment\MarkingManager;
use Robokassa\Payment\ReceiptBuilder;
use Robokassa\Payment\RefundService;
use Robokassa\Payment\SecondReceiptService;
use Robokassa\Payment\SubscriptionPaymentService;
use Robokassa\Tests\Support\TestCase;

class PaymentOperationsTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$GLOBALS['wpdb'] = new OperationsDatabase();
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'merchant', 'robokassa_payment_shoppass1' => 'pass1',
			'robokassa_payment_shoppass2' => 'pass2', 'robokassa_payment_shoppass3' => 'pass3',
			'robokassa_payment_test_onoff' => 'false', 'robokassa_payment_paymentMethod' => 'prepayment',
			'robokassa_payment_sno' => 'osn', 'robokassa_payment_order_status_for_second_check' => 'wc-completed',
		));
	}

	private function order(array $data = array()): \WC_Order
	{
		$GLOBALS['robokassa_test_orders'][42] = array_merge(array(
			'id' => 42, 'status' => 'on-hold', 'payment_method' => 'robokassa', 'total' => 100,
			'billing_email' => 'buyer@example.test',
			'items' => array(new \WC_Order_Item_Product(new \WC_Product('товар'), 1, 100)),
			'meta' => array('_robokassa_operation_key' => 'operation-key'),
		), $data);
		return \wc_get_order(42);
	}

	private function reply($body, $code = 200): array
	{
		return array('response' => array('code' => $code), 'body' => $body);
	}

	private function paidOrder(array $data = array()): \WC_Order
	{
		$data['status'] = $data['status'] ?? 'processing';
		$data['date_paid'] = time();
		$data['meta'] = array_merge(array('_robokassa_operation_key' => 'operation-key', '_robokassa_result_processed' => 'yes'), $data['meta'] ?? array());
		return $this->order($data);
	}

	public function testReceiptUsesOrderItemNameWhenProductWasDeleted(): void
	{
		$order = $this->order(array('items' => array(new \WC_Order_Item_Product(null, 2, 100, array(), 7, 'историческое название'))));
		$receipt = (new ReceiptBuilder())->build($order);
		$this->assertSame('историческое название', $receipt['items'][0]['name']);
		$this->assertEquals(50, $receipt['items'][0]['cost']);
	}

	public function testSecondReceiptContainsEachFeeOnlyOnce(): void
	{
		$this->paidOrder(array('total' => 110, 'fees' => array(new \Robokassa_Test_Fee_Item('сбор', 1, 10))));
		$GLOBALS['robokassa_test_http_callback'] = function ($method, $url, $args) {
			$this->assertSame('POST', $method);
			$this->assertSame('https://ws.roboxchange.com/RoboFiscal/Receipt/Attach', $url);
			$payload = explode('.', $args['body'])[0];
			$data = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
			$this->assertSame(array('товар', 'сбор'), array_column($data['items'], 'name'));
			$this->assertEquals(110, array_sum(array_column($data['items'], 'sum')));
			return $this->reply('{"ResultCode":0}');
		};
		$this->assertTrue((new SecondReceiptService())->send(42, 'processing', 'completed'));
		$this->assertSame('yes', \wc_get_order(42)->get_meta('_robokassa_second_receipt_sent'));
	}

	/** @dataProvider uncertainReceiptResponses */
	public function testUnknownSecondReceiptResponseIsNotAutomaticallyRepeated($response): void
	{
		$this->paidOrder();
		$GLOBALS['robokassa_test_http_callback'] = function () use ($response) { return $response; };
		$service = new SecondReceiptService();
		$this->assertInstanceOf(\WP_Error::class, $service->send(42, 'processing', 'completed'));
		$id = \wc_get_order(42)->get_meta('_robokassa_second_receipt_operation_id');
		$this->assertInstanceOf(\WP_Error::class, $service->send(42, 'processing', 'completed'));
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame($id, \wc_get_order(42)->get_meta('_robokassa_second_receipt_operation_id'));
		$this->assertSame('uncertain', \wc_get_order(42)->get_meta(SecondReceiptService::STATE_META_KEY)['status']);
	}

	public static function uncertainReceiptResponses(): array
	{
		return array(
			array(new \WP_Error('timeout', 'timeout')),
			array(array('response' => array('code' => 200), 'body' => '{}')),
			array(array('response' => array('code' => 500), 'body' => '{"ResultCode":0}')),
		);
	}

	public function testSecondReceiptReentrantInvocationDoesNotSendAgain(): void
	{
		$this->paidOrder();
		$GLOBALS['robokassa_test_http_callback'] = function () {
			$this->assertInstanceOf(\WP_Error::class, (new SecondReceiptService())->send(42, 'processing', 'completed'));
			return $this->reply('{"ResultCode":0}');
		};
		$this->assertTrue((new SecondReceiptService())->send(42, 'processing', 'completed'));
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
	}

	public function testSecondReceiptSaveFailureAfterResponseDoesNotRepeatRequest(): void
	{
		$this->paidOrder();
		$GLOBALS['robokassa_test_http_callback'] = function () { return $this->reply('{"ResultCode":0}'); };
		$GLOBALS['robokassa_test_meta_save_callback'] = function ($order) {
			if (($order->get_meta(SecondReceiptService::STATE_META_KEY)['status'] ?? '') === 'accepted') {
				throw new \RuntimeException('storage unavailable');
			}
		};
		$this->assertInstanceOf(\WP_Error::class, (new SecondReceiptService())->send(42, 'processing', 'completed'));
		unset($GLOBALS['robokassa_test_meta_save_callback']);
		$this->assertInstanceOf(\WP_Error::class, (new SecondReceiptService())->send(42, 'processing', 'completed'));
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
	}

	public function testPartialRefundOfMarkedItemBlocksSecondReceiptWithoutGuessingCodesOrAmounts(): void
	{
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'yes'));
		$item = new \WC_Order_Item_Product(new \WC_Product('маркированный товар'), 2, 100,
			array(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY => 'yes', MarkingManager::ORDER_ITEM_CODES_META_KEY => array('remaining-code')), 7);
		$this->order(array('items' => array($item), 'refunded' => array(7 => -1)));
		(new SecondReceiptService())->send(42, 'processing', 'completed');
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
		$this->assertStringContainsString('после возврата', $GLOBALS['robokassa_test_orders'][42]['notes'][0]);
	}

	/** @dataProvider nonHeldOrders */
	public function testHoldDoesNotTouchUnrelatedOrUnverifiedOrders(array $data): void
	{
		$order = $this->order($data);
		$before = $GLOBALS['robokassa_test_orders'][42];
		(new HoldService())->confirm(42, 'on-hold', 'processing', $order);
		(new HoldService())->cancel(42, 'on-hold', 'cancelled', $order);
		(new HoldService())->expire(42);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame($before, $GLOBALS['robokassa_test_orders'][42]);
	}

	public static function nonHeldOrders(): array
	{
		return array(array(array('payment_method' => 'cod')), array(array('meta' => array())), array(array('meta' => array('_robokassa_result2_state' => 'OK', '_robokassa_operation_key' => 'operation-key'))));
	}

	public function testHoldCancelAcceptanceDoesNotPretendFinalCancellation(): void
	{
		$this->order(array('meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		$GLOBALS['robokassa_test_http_callback'] = function () { return $this->reply('"success: true"'); };
		$this->assertTrue((new HoldService())->expire(42));
		$this->assertSame('on-hold', \wc_get_order(42)->get_status());
		$this->assertSame('accepted', \wc_get_order(42)->get_meta(HoldService::META_KEY)['status']);
		(new HoldService())->expire(42);
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
	}

	public function testConfirmedCancellationDoesNotSendCancelFromStatusHookAgain(): void
	{
		$this->order(array('meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		$GLOBALS['robokassa_test_http_callback'] = function ($method) {
			return $method === 'POST' ? $this->reply('"success: true"')
				: $this->reply('<OperationStateResponse><Result><Code>0</Code></Result><State><Code>60</Code></State></OperationStateResponse>');
		};
		$service = new HoldService();
		$this->assertTrue($service->expire(42));
		$GLOBALS['robokassa_test_status_callback'] = function ($order, $status) use ($service) {
			$service->cancel($order->get_id(), 'on-hold', $status, $order);
		};
		$this->assertTrue($service->check(42));
		$this->assertSame('cancelled', \wc_get_order(42)->get_status());
		$this->assertCount(2, $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame(array('POST', 'GET'), array_column($GLOBALS['robokassa_test_http_requests'], 'method'));
	}

	public function testUnknownHoldResponsePreservesOrderAndBlocksBlindRetry(): void
	{
		$this->order(array('meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		$GLOBALS['robokassa_test_http_callback'] = function () { return new \WP_Error('timeout', 'timeout'); };
		$service = new HoldService();
		$this->assertInstanceOf(\WP_Error::class, $service->expire(42));
		$this->assertInstanceOf(\WP_Error::class, $service->expire(42));
		$this->assertSame('on-hold', \wc_get_order(42)->get_status());
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
	}

	public function testHoldTestModeNeverCallsLiveEndpoint(): void
	{
		$this->setOptions(array('robokassa_payment_test_onoff' => 'true'));
		$this->order(array('meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		(new HoldService())->expire(42);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testConfirmRestoresOnlyAutomaticallyAssignedPaidDateUntilActualResult(): void
	{
		$held = $this->order(array('meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		$changing = new class($held->get_id()) extends \WC_Order {
			public function get_changes() { return array('status' => 'processing'); }
		};
		HoldService::rememberPaymentDate($changing);
		$GLOBALS['robokassa_test_orders'][42]['status'] = 'processing';
		$GLOBALS['robokassa_test_orders'][42]['date_paid'] = time();
		$GLOBALS['robokassa_test_http_callback'] = function () { return $this->reply('"success: true"'); };
		$this->assertTrue((new HoldService())->confirm(42, 'on-hold', 'processing', \wc_get_order(42)));
		$this->assertSame('on-hold', \wc_get_order(42)->get_status());
		$this->assertNull(\wc_get_order(42)->get_date_paid('edit'));
	}

	public function testCaptureReservesReducedAmountReceiptAndFingerprintBeforeHttp(): void
	{
		$order = $this->order(array('meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		$this->assertIsArray((new \Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa', (new ReceiptBuilder())->build($order)));
		$GLOBALS['robokassa_test_orders'][42]['total'] = 90;
		$GLOBALS['robokassa_test_orders'][42]['items'] = array(new \WC_Order_Item_Product(new \WC_Product('товар'), 1, 90));
		$GLOBALS['robokassa_test_http_callback'] = function () {
			$order = \wc_get_order(42);
			$state = $order->get_meta(HoldService::META_KEY);
			$this->assertSame('attempted', $state['status']);
			$this->assertSame('90.00', $state['amount']);
			$this->assertSame('90.00', $state['receipt']['items'][0]['sum']);
			$this->assertSame((new \Robokassa\Payment\PaymentContext())->orderFingerprint($order), $state['order_fingerprint']);
			return $this->reply('"success: true"');
		};
		$this->assertTrue((new HoldService())->confirm(42, 'on-hold', 'processing', \wc_get_order(42)));
		$this->assertSame('100.00', (new \Robokassa\Payment\PaymentContext())->get(\wc_get_order(42))['amount']);
	}

	public function testConfirmPreservesPreviouslyStoredPaidDate(): void
	{
		$held = $this->order(array('date_paid' => 100, 'meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		$changing = new class($held->get_id()) extends \WC_Order {
			public function get_changes() { return array('status' => 'processing'); }
		};
		HoldService::rememberPaymentDate($changing);
		$GLOBALS['robokassa_test_orders'][42]['status'] = 'processing';
		$GLOBALS['robokassa_test_http_callback'] = function () { return $this->reply('"success: true"'); };
		(new HoldService())->confirm(42, 'on-hold', 'processing', \wc_get_order(42));
		$this->assertSame(100, \wc_get_order(42)->get_date_paid('edit'));
	}

	public function testPendingHoldCannotSendSecondReceiptFromManualProcessingTransition(): void
	{
		$this->setOptions(array('robokassa_payment_order_status_for_second_check' => 'processing'));
		$this->order(array('status' => 'processing', 'meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		(new SecondReceiptService())->send(42, 'on-hold', 'processing');
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testSecondReceiptKeepsSavedFiscalSettingsAfterCountryAndConfigurationChange(): void
	{
		$this->setOptions(array('robokassa_payment_tax' => 'vat10', 'robokassa_payment_second_check_paymentObject' => 'service'));
		$order = $this->order(array('status' => 'processing', 'date_paid' => time(), 'meta' => array('_robokassa_operation_key' => 'operation-key', '_robokassa_result_processed' => 'yes')));
		foreach ($order->get_items() as $item) { (new \Robokassa\Payment\OrderItemSnapshot())->capture($item); }
		$this->assertIsArray((new \Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa', (new ReceiptBuilder())->build($order)));
		$this->setOptions(array('robokassa_country_code' => 'KZ', 'robokassa_payment_paymentMethod' => 'full_payment', 'robokassa_payment_sno' => 'fckoff', 'robokassa_payment_tax' => 'vat16', 'robokassa_payment_second_check_paymentObject' => 'commodity'));
		$GLOBALS['robokassa_test_http_callback'] = function ($method, $url, $args) {
			$data = json_decode(base64_decode(strtr(explode('.', $args['body'])[0], '-_', '+/')), true);
			$this->assertSame('osn', $data['sno']);
			$this->assertSame('vat10', $data['items'][0]['tax']);
			$this->assertSame('service', $data['items'][0]['payment_object']);
			return $this->reply('{"ResultCode":0}');
		};
		$this->assertTrue((new SecondReceiptService())->send(42, 'processing', 'completed'));
	}

	public function testRefundCannotExceedAmountAlreadyReservedByEarlierRequests(): void
	{
		$this->order(array('meta' => array('_robokassa_operation_key' => 'operation-key', '_robokassa_refund_requests' => array(
			'previous' => array('amount' => 80, 'status' => 'processing'),
		))));
		$this->assertSame('robokassa_refund_amount_exceeded', (new RefundService())->process(42, 25)->get_error_code());
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testRenewalCopyRemovesPaymentOperationStateAndKeepsSubscriptionConfiguration(): void
	{
		$data = array('_robokassa_payment_context' => array('version' => 1), '_robokassa_result_processed' => 'yes',
			'_robokassa_operation_key' => 'parent-operation', '_robokassa_second_receipt_sent' => 'yes',
			'_robokassa_sms_1' => array('status' => 'sent'), '_robokassa_subscription_payment' => array('status' => 'accepted'),
			'_schedule_next_payment' => '2026-12-01', 'third_party_setting' => 'keep');
		$this->assertSame(array('_schedule_next_payment' => '2026-12-01', 'third_party_setting' => 'keep'), SubscriptionPaymentService::withoutOperationData($data));
	}

	public function testRenewalWithFeesIsBlockedBeforeHttp(): void
	{
		$order = $this->order(array('fees' => array(new \Robokassa_Test_Fee_Item('сбор', 1, 10)), 'total' => 110));
		$this->assertSame('robokassa_subscription_invalid_receipt', (new SubscriptionPaymentService())->process(110, $order)->get_error_code());
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
		$this->assertStringContainsString('неподдерживаемый сбор', $GLOBALS['robokassa_test_orders'][42]['notes'][0]);
	}

	public function testRenewalWithMissingParentIsBlocked(): void
	{
		$order = $this->order();
		$this->assertSame('robokassa_subscription_parent_missing', (new SubscriptionPaymentService())->process(100, $order)->get_error_code());
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testRenewalIsSentOnceAndWaitsForCallback(): void
	{
		$order = $this->order();
		$GLOBALS['robokassa_test_orders'][7] = array('id' => 7);
		$GLOBALS['robokassa_test_renewal_subscriptions'] = array(new class {
			public function get_parent() { return \wc_get_order(7); }
		});
		$GLOBALS['robokassa_test_http_callback'] = function () { return $this->reply('OK42'); };
		$service = new SubscriptionPaymentService();
		$this->assertTrue($service->process(100, $order));
		$this->assertTrue($service->process(100, \wc_get_order(42)));
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame('on-hold', \wc_get_order(42)->get_status());
		$this->assertSame('accepted', \wc_get_order(42)->get_meta(SubscriptionPaymentService::META_KEY)['status']);
	}

	/** @dataProvider changedParentContexts */
	public function testRenewalCannotReuseParentPaymentFromDifferentContext(string $key, $value): void
	{
		$order = $this->order();
		$context = (new \Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa', (new ReceiptBuilder())->build($order));
		$context[$key] = $value;
		$GLOBALS['robokassa_test_orders'][7] = array('id' => 7, 'meta' => array('_robokassa_payment_context' => $context));
		$GLOBALS['robokassa_test_renewal_subscriptions'] = array(new class {
			public function get_parent() { return \wc_get_order(7); }
		});
		$this->assertSame('robokassa_subscription_parent_context_mismatch', (new SubscriptionPaymentService())->process(100, $order)->get_error_code());
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function changedParentContexts(): array
	{
		return array(array('merchant', 'another-merchant'), array('country', 'KZ'), array('test_mode', true));
	}

	public function testRenewalTestModeNeverCallsLiveEndpoint(): void
	{
		$this->setOptions(array('robokassa_payment_test_onoff' => 'true'));
		$order = $this->order();
		$this->assertSame('robokassa_subscription_test_unsupported', (new SubscriptionPaymentService())->process(100, $order)->get_error_code());
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testRefundHoldsLockUntilAcceptedRequestWasSaved(): void
	{
		$this->order();
		$GLOBALS['robokassa_test_http_callback'] = function () {
			$this->assertSame(0, $GLOBALS['wpdb']->releases);
			return $this->reply('{"success":true,"requestId":"request-1"}');
		};
		$GLOBALS['robokassa_test_order_save_callback'] = function ($data) {
			if (!empty($data['meta']['_robokassa_refund_requests'])) {
				$this->assertSame(0, $GLOBALS['wpdb']->releases);
			}
		};
		$this->assertTrue((new RefundService())->process(42, 25, 'возврат'));
		$this->assertSame(1, $GLOBALS['wpdb']->releases);
		$this->assertArrayHasKey('request-1', \wc_get_order(42)->get_meta('_robokassa_refund_requests'));
	}

	public function testAmbiguousRefundCannotRepeatAfterOneHourExpires(): void
	{
		$this->order();
		$GLOBALS['robokassa_test_http_callback'] = function () { return new \WP_Error('timeout', 'timeout'); };
		$service = new RefundService();
		$this->assertInstanceOf(\WP_Error::class, $service->process(42, 25));
		$order = \wc_get_order(42);
		$uncertain = $order->get_meta('_robokassa_refund_uncertain');
		$uncertain['expires_at'] = time() - 1;
		$order->update_meta_data('_robokassa_refund_uncertain', $uncertain);
		$order->save_meta_data();
		$this->assertSame('robokassa_refund_submission_uncertain', $service->process(42, 25)->get_error_code());
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
	}

	public function testUnknownRefundBlocksDifferentRefundIdentity(): void
	{
		$this->order();
		$first = new \WC_Order_Refund(array('id' => 101, 'amount' => 25, 'reason' => 'возврат'));
		$second = new \WC_Order_Refund(array('id' => 102, 'amount' => 25, 'reason' => 'возврат'));
		$GLOBALS['robokassa_test_refunds'][42] = array($first);
		$GLOBALS['robokassa_test_http_callback'] = function () { return new \WP_Error('timeout', 'timeout'); };
		$service = new RefundService();
		$this->assertInstanceOf(\WP_Error::class, $service->process(42, 25, 'возврат'));
		$GLOBALS['robokassa_test_refunds'][42] = array($first, $second);
		$this->assertSame('robokassa_refund_submission_uncertain', $service->process(42, 25, 'возврат')->get_error_code());
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
	}

	public function testRefundReservationsCannotExceedReducedCaptureAmount(): void
	{
		$order = $this->order();
		$this->assertIsArray((new \Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa', (new ReceiptBuilder())->build($order)));
		$GLOBALS['robokassa_test_orders'][42]['total'] = 100;
		$GLOBALS['robokassa_test_orders'][42]['meta'][HoldService::META_KEY] = array('action' => 'confirm', 'status' => 'accepted', 'amount' => '90.00');
		$GLOBALS['robokassa_test_orders'][42]['meta']['_robokassa_refund_requests'] = array('previous' => array('amount' => 80, 'status' => 'processing'));
		$this->assertSame('robokassa_refund_amount_exceeded', (new RefundService())->process(42, 20)->get_error_code());
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testFullRefundUsesImmutableCaptureAmountAfterOrderWasEdited(): void
	{
		$order = $this->order();
		$this->assertIsArray((new \Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa', (new ReceiptBuilder())->build($order)));
		$GLOBALS['robokassa_test_orders'][42]['meta'][HoldService::META_KEY] = array('action' => 'confirm', 'status' => 'accepted', 'amount' => '90.00');
		$GLOBALS['robokassa_test_http_callback'] = function ($method, $url, $args) {
			$token = json_decode($args['body'], true);
			$payload = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
			$this->assertArrayNotHasKey('RefundSum', $payload);
			return $this->reply('{"success":true,"requestId":"full-refund"}');
		};
		$this->assertTrue((new RefundService())->process(42, 90));
		$this->assertTrue(\wc_get_order(42)->get_meta('_robokassa_refund_requests')['full-refund']['is_full']);
	}

	public function testAlreadyProcessedHoldCannotRestoreStatusOrSendConfirm(): void
	{
		$this->order(array('status' => 'processing', 'date_paid' => 123, 'meta' => array('_robokassa_result2_state' => 'HOLD',
			'_robokassa_operation_key' => 'operation-key', '_robokassa_result_processed' => 'yes')));
		$this->assertNull((new HoldService())->confirm(42, 'on-hold', 'processing', \wc_get_order(42)));
		$this->assertSame('processing', \wc_get_order(42)->get_status());
		$this->assertSame(123, \wc_get_order(42)->get_date_paid('edit'));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testHoldRestoreSerializesWithNotificationsWithoutReplayingStatusHooks(): void
	{
		$this->order(array('status' => 'processing', 'meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		$GLOBALS['robokassa_test_status_callback'] = function () { $this->fail('restoration replayed status hooks'); };
		$GLOBALS['robokassa_test_http_callback'] = function () {
			$this->assertInstanceOf(\WP_Error::class, \Robokassa\Payment\OrderOperationLock::acquire(42, 'notification'));
			return $this->reply('"success: true"');
		};
		$this->assertTrue((new HoldService())->confirm(42, 'on-hold', 'processing', \wc_get_order(42)));
		$this->assertSame('on-hold', \wc_get_order(42)->get_status());
		$lock = \Robokassa\Payment\OrderOperationLock::acquire(42, 'notification');
		$this->assertInstanceOf(\Robokassa\Payment\OrderOperationLock::class, $lock);
		$lock->release();
	}

	public function testRenewalItemCodesAreClearedAndFiscalSnapshotIsRecreated(): void
	{
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'yes', 'robokassa_payment_tax_source' => 'product'));
		$product = new \WC_Product('товар', array('_robokassa_tax_rate' => 'vat20', MarkingManager::PRODUCT_META_KEY => 'yes'));
		$item = new \WC_Order_Item_Product($product, 1, 100, array(
			MarkingManager::ORDER_ITEM_CODES_META_KEY => array('old-physical-code'),
			\Robokassa\Payment\OrderItemSnapshot::META_KEY => array('version' => 1, 'tax' => 'vat10', 'marking_required' => true),
			'permanent_subscription_config' => 'keep',
		), 7);
		$order = $this->order(array('items' => array($item)));
		$this->assertSame($order, SubscriptionPaymentService::prepareRenewal($order));
		$this->assertSame('', $item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY));
		$this->assertSame('vat20', \Robokassa\Payment\OrderItemSnapshot::get($item)['tax']);
		$this->assertTrue(\Robokassa\Payment\OrderItemSnapshot::get($item)['marking_required']);
		$this->assertSame('keep', $item->get_meta('permanent_subscription_config'));
	}

	/** @dataProvider renewalPaymentMethods */
	public function testRenewalOwnershipUsesSubscriptionOnlyWhenPaymentMethodIsBlank(string $method, ?string $subscriptionMethod, bool $shouldClear): void
	{
		$item = new \WC_Order_Item_Product(new \WC_Product('товар'), 1, 100, array(
			MarkingManager::ORDER_ITEM_CODES_META_KEY => array('old-physical-code'),
			\Robokassa\Payment\OrderItemSnapshot::META_KEY => array('version' => 1, 'tax' => 'vat10'),
			'permanent_subscription_config' => 'keep',
		), 7);
		$order = $this->order(array('payment_method' => $method, 'items' => array($item)));
		$subscription = $subscriptionMethod === null ? null : new \WC_Order(array('id' => 7, 'payment_method' => $subscriptionMethod));
		$this->assertSame($order, SubscriptionPaymentService::prepareRenewal($order, $subscription));
		$this->assertSame($method, $order->get_payment_method());
		$this->assertSame($shouldClear ? '' : array('old-physical-code'), $item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY));
		$this->assertSame($shouldClear ? 'none' : 'vat10', \Robokassa\Payment\OrderItemSnapshot::get($item)['tax']);
		$this->assertSame('keep', $item->get_meta('permanent_subscription_config'));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function renewalPaymentMethods(): array
	{
		return array(
			'manual robokassa renewal' => array('', 'robokassa', true),
			'blank foreign renewal' => array('', 'cod', false),
			'explicit foreign method overrides subscription' => array('cod', 'robokassa', false),
			'explicit robokassa method overrides subscription' => array('robokassa', 'cod', true),
			'blank method without subscription' => array('', null, false),
		);
	}

	/** @dataProvider submittedRenewalStates */
	public function testLateRenewalHookPreservesPreparedPaymentItems(string $key, array $value): void
	{
		$item = new \WC_Order_Item_Product(new \WC_Product('товар'), 1, 100, array(
			MarkingManager::ORDER_ITEM_CODES_META_KEY => array('current-physical-code'),
			\Robokassa\Payment\OrderItemSnapshot::META_KEY => array('version' => 1, 'tax' => 'vat10'),
		), 7);
		$order = $this->order(array('items' => array($item), 'meta' => array($key => $value)));
		SubscriptionPaymentService::prepareRenewal($order);
		$this->assertSame(array('current-physical-code'), $item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY));
		$this->assertSame('vat10', \Robokassa\Payment\OrderItemSnapshot::get($item)['tax']);
	}

	public static function submittedRenewalStates(): array
	{
		return array(
			'prepared context' => array(\Robokassa\Payment\PaymentContext::META_KEY, array('version' => 1)),
			'accepted request' => array(SubscriptionPaymentService::META_KEY, array('status' => 'accepted')),
			'uncertain request' => array(SubscriptionPaymentService::META_KEY, array('status' => 'uncertain')),
		);
	}

	public function testTestModeSecondReceiptDoesNotAllocateOperationOrCallHttp(): void
	{
		$this->setOptions(array('robokassa_payment_test_onoff' => 'true'));
		$order = $this->order();
		$this->assertSame('robokassa_second_receipt_test_unsupported', (new SecondReceiptService())->send(42, 'processing', 'completed')->get_error_code());
		$this->assertSame('', \wc_get_order(42)->get_meta('_robokassa_second_receipt_operation_id'));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	/** @dataProvider acceptedSecondReceiptCodes */
	public function testPendingAndRegisteredSecondReceiptCannotBeSentAgain(string $code, string $status): void
	{
		$this->paidOrder();
		$GLOBALS['robokassa_test_http_callback'] = function () use ($code) { return $this->reply(json_encode(array('ResultCode' => $code))); };
		$service = new SecondReceiptService();
		$this->assertTrue($service->send(42, 'processing', 'completed'));
		$service->send(42, 'processing', 'completed');
		$this->assertSame($status, \wc_get_order(42)->get_meta(SecondReceiptService::STATE_META_KEY)['status']);
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
	}

	public static function acceptedSecondReceiptCodes(): array
	{
		return array(array('1', 'pending'), array('2', 'registered'));
	}

	public function testSavedMarkingRemainsEditableAfterSettingsChange(): void
	{
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'yes'));
		$item = new \WC_Order_Item_Product(new \WC_Product('маркированный товар'), 1, 100,
			array(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY => 'yes'), 7);
		$order = $this->order(array('items' => array($item)));
		$this->assertIsArray((new \Robokassa\Payment\PaymentContext())->prepare($order, 'robokassa', (new ReceiptBuilder())->build($order)));
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'no', 'robokassa_country_code' => 'KZ'));
		$manager = new MarkingManager();
		ob_start();
		$manager->renderOrderItemHeader($order);
		$items = $order->get_items();
		$manager->renderOrderItemValue(null, reset($items), 7);
		$html = ob_get_clean();
		$this->assertStringContainsString('Маркировка', $html);
		$this->assertStringContainsString('robokassa-marking-open', $html);
	}

	public function testRefundSaveFailureBeforeRequestSendsNothing(): void
	{
		$this->order();
		$GLOBALS['robokassa_test_meta_save_callback'] = function () { throw new \RuntimeException('storage unavailable'); };
		$this->assertInstanceOf(\WP_Error::class, (new RefundService())->process(42, 25));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame(1, $GLOBALS['wpdb']->releases);
	}

	public function testRefundSaveFailureAfterRequestDoesNotRepeatRequest(): void
	{
		$this->order();
		$GLOBALS['robokassa_test_http_callback'] = function () { return $this->reply('{"success":true,"requestId":"request-1"}'); };
		$GLOBALS['robokassa_test_meta_save_callback'] = function ($order) {
			foreach ($order->get_meta('_robokassa_refund_attempts') ?: array() as $attempt) {
				if (($attempt['status'] ?? '') === 'accepted') { throw new \RuntimeException('storage unavailable'); }
			}
		};
		$service = new RefundService();
		$this->assertInstanceOf(\WP_Error::class, $service->process(42, 25));
		unset($GLOBALS['robokassa_test_meta_save_callback']);
		$this->assertInstanceOf(\WP_Error::class, $service->process(42, 25));
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame(2, $GLOBALS['wpdb']->releases);
	}

	/** @dataProvider mismatchedRefundStates */
	public function testRefundStatusMismatchCannotMarkOrderRefunded(array $reply): void
	{
		$this->order(array('status' => 'processing', 'meta' => array('_robokassa_refund_requests' => array(
			'request-1' => array('amount' => 100, 'is_full' => true, 'status' => 'processing', 'attempts' => 0),
		))));
		$GLOBALS['robokassa_test_http_callback'] = function () use ($reply) { return $this->reply(json_encode($reply)); };
		(new RefundService())->checkStatus(42, 'request-1');
		$this->assertSame('processing', \wc_get_order(42)->get_status());
		$this->assertSame('processing', \wc_get_order(42)->get_meta('_robokassa_refund_requests')['request-1']['status']);
	}

	public static function mismatchedRefundStates(): array
	{
		return array(
			array(array('requestId' => 'request-2', 'label' => 'finished', 'amount' => 100)),
			array(array('requestId' => 'request-1', 'label' => 'finished', 'amount' => 25)),
		);
	}

	public function testCaptureWithMismatchedReceiptIsBlockedBeforeHttp(): void
	{
		$order = $this->order(array('total' => 120, 'meta' => array('_robokassa_result2_state' => 'HOLD', '_robokassa_operation_key' => 'operation-key')));
		$this->assertSame('robokassa_hold_invalid_receipt', (new HoldService())->confirm(42, 'on-hold', 'processing', $order)->get_error_code());
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testRefundDistributesRemainderWithoutLosingCentsOrFiscalFields(): void
	{
		$this->setOptions(array('robokassa_payment_tax' => 'vat10', 'robokassa_payment_paymentObject' => 'commodity'));
		$this->order();
		$item = new \WC_Order_Item_Product(new \WC_Product('товар'), -3, -100, array(), 7);
		$refund = new \WC_Order_Refund(array('id' => 101, 'amount' => 100, 'items' => array($item)));
		$GLOBALS['robokassa_test_refunds'][42] = array($refund);
		$GLOBALS['robokassa_test_http_callback'] = function ($method, $url, $args) {
			$token = json_decode($args['body'], true);
			$payload = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
			$items = $payload['InvoiceItems'];
			$this->assertSame(array(2, 1), array_column($items, 'Quantity'));
			$this->assertSame(array(33.33, 33.34), array_column($items, 'Cost'));
			$this->assertSame(array('vat10', 'vat10'), array_column($items, 'Tax'));
			$this->assertSame(array('commodity', 'commodity'), array_column($items, 'PaymentObject'));
			$this->assertSame(array('товар', 'товар'), array_column($items, 'Name'));
			$this->assertSame(10000, array_sum(array_map(static function ($item) { return $item['Quantity'] * (int)round($item['Cost'] * 100); }, $items)));
			return $this->reply('{"success":true,"requestId":"refund-with-cents"}');
		};
		$this->assertTrue((new RefundService())->process(42, 100));
	}

	public function testFractionalRefundWithInexactUnitCostIsBlockedBeforeHttpOrReservation(): void
	{
		$this->order(array('meta' => array()));
		$item = new \WC_Order_Item_Product(new \WC_Product('товар'), -1.5, -100, array(), 7);
		$refund = new \WC_Order_Refund(array('id' => 101, 'amount' => 100, 'items' => array($item)));
		$GLOBALS['robokassa_test_refunds'][42] = array($refund);
		$this->assertSame('robokassa_refund_invalid_receipt', (new RefundService())->process(42, 100)->get_error_code());
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame('', \wc_get_order(42)->get_meta('_robokassa_refund_attempts'));
		$this->assertStringContainsString('дробное количество', $GLOBALS['robokassa_test_orders'][42]['notes'][0]);
	}

	public function testFractionalRefundWithExactUnitCostRemainsSupported(): void
	{
		$order = $this->order();
		$item = new \WC_Order_Item_Product(new \WC_Product('товар'), -1.5, -90, array(), 7);
		$refund = new \WC_Order_Refund(array('id' => 101, 'amount' => 90, 'items' => array($item)));
		$items = (new ReceiptBuilder())->buildRefundItems($order, $refund, 90);
		$this->assertSame(1.5, $items[0]['Quantity']);
		$this->assertSame(60.0, $items[0]['Cost']);
	}

	public function testDifferentWooRefundsOfSameAmountRemainIndependent(): void
	{
		$this->order();
		$first = new \WC_Order_Refund(array('id' => 101, 'amount' => 25, 'reason' => 'возврат'));
		$second = new \WC_Order_Refund(array('id' => 102, 'amount' => 25, 'reason' => 'возврат'));
		$GLOBALS['robokassa_test_refunds'][42] = array($first);
		$index = 0;
		$GLOBALS['robokassa_test_http_callback'] = function () use (&$index) { return $this->reply(json_encode(array('success' => true, 'requestId' => 'request-' . ++$index))); };
		$service = new RefundService();
		$this->assertTrue($service->process(42, 25, 'возврат'));
		$GLOBALS['robokassa_test_refunds'][42] = array($first, $second);
		$this->assertTrue($service->process(42, 25, 'возврат'));
		$this->assertCount(2, $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame('request-1', $first->get_meta('_robokassa_refund_request_id'));
		$this->assertSame('request-2', $second->get_meta('_robokassa_refund_request_id'));
	}
}

class OperationsDatabase extends \wpdb
{
	public $releases = 0;
	public function prepare($sql, ...$args) { return $sql; }
	public function get_var($sql) {
		if (strpos($sql, 'RELEASE_LOCK') !== false) { $this->releases++; }
		return '1';
	}
}
