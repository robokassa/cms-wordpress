<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\ClassicResultNotification;
use Robokassa\Payment\HoldService;
use Robokassa\Payment\PaymentContext;
use Robokassa\Tests\Support\TestCase;

class PaymentMismatchNoteTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant', 'robokassa_payment_shoppass2' => 'password2'));
		$GLOBALS['robokassa_test_orders'][42] = array(
			'id' => 42, 'total' => 100, 'status' => 'pending', 'currency' => 'RUB', 'payment_method' => 'robokassa',
			'items' => array(new \WC_Order_Item_Product(new \WC_Product('товар'), 1, 100, array(), 7, 'товар')),
		);
	}

	public function testSignedAmountMismatchRecordsThreeAmountsAndRejectsEveryReplay(): void {
		$this->prepare();
		$this->reject('90.00');
		$note = $this->note();
		$this->assertStringContainsString('Сумма из уведомления отличается от сохранённой ожидаемой суммы', $note);
		$this->assertStringContainsString('Сохранённая сумма платежа: 100.00 RUB', $note);
		$this->assertStringContainsString('Сумма из уведомления: 90.00 RUB', $note);
		$this->assertStringContainsString('Текущая сумма заказа: 100.00 RUB', $note);
		$before = $GLOBALS['robokassa_test_orders'][42];
		$this->reject('90.00');
		$this->reject('00090.0000');
		$this->assertSame($before, $GLOBALS['robokassa_test_orders'][42]);
	}

	public function testCurrentAmountDriftIsExplainedEvenWhenNotificationMatchesSnapshot(): void {
		$this->prepare();
		$GLOBALS['robokassa_test_orders'][42]['total'] = 110;
		$this->reject('100.00');
		$this->assertStringContainsString('Текущая сумма заказа отличается', $this->note());
		$this->assertStringContainsString('Текущая сумма заказа: 110.00 RUB', $this->note());
	}

	public function testChangedCompositionWithSameTotalIsExplainedAndSnapshotIsPreserved(): void {
		$context = $this->prepare();
		$GLOBALS['robokassa_test_orders'][42]['items'] = array(new \WC_Order_Item_Product(new \WC_Product('другой товар'), 2, 100, array(), 8, 'другой товар'));
		$this->reject('100.00');
		$this->assertStringContainsString('Состав заказа изменён', $this->note());
		$this->assertSame($context, (new PaymentContext())->get(wc_get_order(42)));
		$this->reject('100.00');
		$this->assertCount(1, $GLOBALS['robokassa_test_orders'][42]['notes']);
	}

	public function testCurrencyDriftShowsBothCurrencies(): void {
		$this->prepare();
		$GLOBALS['robokassa_test_orders'][42]['currency'] = 'KZT';
		$this->reject('100.00');
		$this->assertStringContainsString('Валюта заказа изменена', $this->note());
		$this->assertStringContainsString('Сохранённая сумма платежа: 100.00 RUB', $this->note());
		$this->assertStringContainsString('Текущая сумма заказа: 100.00 KZT', $this->note());
	}

	public function testLegacyMismatchDoesNotInventASavedAmountOrPaymentContext(): void {
		$this->reject('90.00');
		$this->assertStringContainsString('Сохранённая сумма платежа: не сохранена (заказ без снимка платежа)', $this->note());
		$this->assertStringContainsString('Сумма из уведомления: 90.00 RUB', $this->note());
		$this->assertStringContainsString('Текущая сумма заказа: 100.00 RUB', $this->note());
		$this->assertSame('', wc_get_order(42)->get_meta(PaymentContext::META_KEY, true));
	}

	public function testSubcentAmountIsNotRoundedInTheDiagnosticNote(): void {
		$this->prepare();
		$this->reject('100.001');
		$this->assertStringContainsString('Сумма из уведомления: 100.001 RUB', $this->note());
	}

	public function testChangedMismatchRecordsANewDiagnosticButIdenticalReplayDoesNot(): void {
		$this->prepare();
		$this->reject('90.00');
		$this->reject('80.00');
		$this->reject('90.00');
		$this->reject('80.00');
		$this->assertCount(2, $GLOBALS['robokassa_test_orders'][42]['notes']);
	}

	public function testUntrustedNotificationCannotCreateANote(): void {
		$this->prepare();
		$request = $this->request('90.00');
		$request['SignatureValue'] = 'bad';
		$before = $GLOBALS['robokassa_test_orders'][42];
		$result = $this->handler()->process($request, 'wc-processing');
		$this->assertSame('robokassa_result_bad_signature', $result->get_error_code());
		$this->assertSame($before, $GLOBALS['robokassa_test_orders'][42]);
	}

	public function testCorruptContextIsExplainedOnlyForAnAuthenticatedNotification(): void {
		$GLOBALS['robokassa_test_orders'][42]['meta'][PaymentContext::META_KEY] = 'corrupt';
		$request = $this->request('100.00');
		$request['SignatureValue'] = 'bad';
		$before = $GLOBALS['robokassa_test_orders'][42];
		$this->assertSame(409, $this->handler()->process($request, 'wc-processing')->get_error_data());
		$this->assertSame($before, $GLOBALS['robokassa_test_orders'][42]);
		$this->reject('100.00');
		$this->assertStringContainsString('Не удалось прочитать параметры платежа', $this->note());
		$this->assertStringContainsString('недоступна (параметры платежа повреждены)', $this->note());
		$this->reject('100.00');
		$this->assertCount(1, $GLOBALS['robokassa_test_orders'][42]['notes']);
	}

	public function testMerchantChangeIsExplainedWithoutExposingCredentials(): void {
		$this->prepare();
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'other'));
		$this->reject('100.00');
		$this->assertStringContainsString('Идентификатор магазина изменён', $this->note());
		$this->assertStringNotContainsString('password2', $this->note());
	}

	public function testContextErrorDoesNotAddNotesToAnotherGatewayOrder(): void {
		$this->prepare();
		$GLOBALS['robokassa_test_orders'][42]['payment_method'] = 'cod';
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'other'));
		$before = $GLOBALS['robokassa_test_orders'][42];
		$result = $this->handler()->process($this->request('100.00'), 'wc-processing');
		$this->assertSame('robokassa_result_context_mismatch', $result->get_error_code());
		$this->assertSame($before, $GLOBALS['robokassa_test_orders'][42]);
	}

	public function testHoldMismatchShowsOriginalAndExpectedCaptureAmounts(): void {
		$this->prepare();
		$this->capture('40.00');
		$this->reject('30.00');
		$this->assertStringContainsString('Сохранённая сумма платежа: 100.00 RUB', $this->note());
		$this->assertStringContainsString('Ожидаемая сумма подтверждения холда: 40.00 RUB', $this->note());
		$this->assertStringContainsString('Сумма из уведомления: 30.00 RUB', $this->note());
		$this->assertStringContainsString('Текущая сумма заказа: 40.00 RUB', $this->note());
	}

	public function testMatchingPartialCaptureStillCompletesPayment(): void {
		$this->prepare();
		$this->capture('40.00');
		$this->assertSame('OK42', $this->handler()->process($this->request('40.00'), 'wc-processing'));
		$this->assertNotNull(wc_get_order(42)->get_date_paid());
		$this->assertSame(array('Заказ успешно оплачен!'), $GLOBALS['robokassa_test_orders'][42]['notes']);
	}

	public function testCancelledHoldStillRejectsMatchingAmountWithAnExplanation(): void {
		$this->prepare();
		$this->capture('40.00');
		$GLOBALS['robokassa_test_orders'][42]['meta'][HoldService::META_KEY]['provider_state'] = '60';
		$this->reject('40.00');
		$this->assertStringContainsString('Robokassa подтвердила отмену холда', $this->note());
	}

	public function testRetryAfterNoteHookFailureDoesNotDuplicateTheInsertedNote(): void {
		$this->prepare();
		$GLOBALS['robokassa_test_note_callback'] = static function () { throw new \RuntimeException('note hook failed'); };
		$result = $this->handler()->process($this->request('90.00'), 'wc-processing');
		$this->assertSame(503, $result->get_error_data());
		unset($GLOBALS['robokassa_test_note_callback'], $GLOBALS['robokassa_test_orders'][42]['note_meta']);
		$this->reject('90.00');
		$this->assertCount(1, $GLOBALS['robokassa_test_orders'][42]['notes']);
	}

	private function prepare(): array {
		$context = (new PaymentContext())->prepare(wc_get_order(42), 'robokassa');
		$this->assertIsArray($context);
		return $context;
	}

	private function capture(string $amount): void {
		$GLOBALS['robokassa_test_orders'][42]['total'] = (float)$amount;
		$GLOBALS['robokassa_test_orders'][42]['meta'][HoldService::META_KEY] = array(
			'action' => 'confirm', 'status' => 'accepted', 'amount' => $amount,
			'order_fingerprint' => (new PaymentContext())->orderFingerprint(wc_get_order(42)),
		);
	}

	private function reject(string $amount): void {
		$result = $this->handler()->process($this->request($amount), 'wc-processing');
		$this->assertSame('robokassa_result_context_mismatch', $result->get_error_code());
		$this->assertSame('PAYMENT CONTEXT MISMATCH', $result->get_error_message());
		$this->assertSame(409, $result->get_error_data());
		$order = wc_get_order(42);
		$this->assertSame('pending', $order->get_status());
		$this->assertNull($order->get_date_paid());
		$this->assertSame('', $order->get_meta(ClassicResultNotification::PROCESSED_META_KEY, true));
		$this->assertSame('', $order->get_meta(ClassicResultNotification::PROGRESS_META_KEY, true));
		$this->assertArrayNotHasKey('payment_complete_calls', $GLOBALS['robokassa_test_orders'][42]);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	private function request(string $amount): array {
		$request = array('OutSum' => $amount, 'InvId' => '42');
		$request['SignatureValue'] = \robokassa_payment_build_callback_signature($request, 'password2');
		return $request;
	}

	private function note(): string {
		$this->assertCount(1, $GLOBALS['robokassa_test_orders'][42]['notes']);
		return $GLOBALS['robokassa_test_orders'][42]['notes'][0];
	}

	private function handler(): ClassicResultNotification {
		return new ClassicResultNotification($GLOBALS['wpdb']);
	}
}
