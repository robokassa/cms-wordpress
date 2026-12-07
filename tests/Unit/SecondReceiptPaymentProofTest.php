<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\ClassicResultNotification;
use Robokassa\Payment\HoldService;
use Robokassa\Payment\PaymentContext;
use Robokassa\Payment\ReceiptBuilder;
use Robokassa\Payment\SecondReceiptService;
use Robokassa\Tests\Support\TestCase;

class SecondReceiptPaymentProofTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpdb'] = new ReceiptProofDatabase();
		$this->setOptions( array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_shoppass1' => 'pass1',
			'robokassa_payment_shoppass2' => 'pass2',
			'robokassa_payment_test_onoff' => 'false',
			'robokassa_payment_sno' => 'osn',
			'robokassa_payment_paymentMethod' => 'prepayment',
			'robokassa_payment_order_status_for_second_check' => 'wc-completed',
		) );
		$GLOBALS['robokassa_test_orders'][42] = array(
			'id' => 42, 'total' => 100, 'status' => 'pending', 'payment_method' => 'robokassa',
			'items' => array( new \WC_Order_Item_Product( null, 1, 100 ) ),
		);
		$order = \wc_get_order( 42 );
		$this->assertIsArray( ( new PaymentContext() )->prepare( $order, 'robokassa', ( new ReceiptBuilder() )->build( $order ) ) );
	}

	private function assertBlockedWithoutOperation( $result, string $code ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( '', \wc_get_order( 42 )->get_meta( '_robokassa_second_receipt_operation_id' ) );
		$this->assertSame( array(), $GLOBALS['robokassa_test_http_requests'] );
	}

	public function testManualCompletedStatusAndPaidDateDoNotReplaceProviderConfirmation(): void {
		$GLOBALS['robokassa_test_orders'][42]['status'] = 'completed';
		$GLOBALS['robokassa_test_orders'][42]['date_paid'] = time();
		$this->assertBlockedWithoutOperation( ( new SecondReceiptService() )->send( 42, 'pending', 'completed' ), 'robokassa_second_receipt_payment_unconfirmed' );
	}

	/** @dataProvider changedAmounts */
	public function testEditedOrderAmountCannotFiscalizeMoreOrLessThanOriginalPayment( $amount ): void {
		$GLOBALS['robokassa_test_orders'][42]['total'] = $amount;
		$GLOBALS['robokassa_test_orders'][42]['items'] = array( new \WC_Order_Item_Product( null, 1, $amount ) );
		$GLOBALS['robokassa_test_orders'][42]['meta'][ClassicResultNotification::PROCESSED_META_KEY] = 'yes';
		$this->assertBlockedWithoutOperation( ( new SecondReceiptService() )->send( 42, 'processing', 'completed' ), 'robokassa_second_receipt_amount_changed' );
	}

	public static function changedAmounts(): array {
		return array( array( 150 ), array( 60 ) );
	}

	public function testCorruptPaymentSnapshotDoesNotAllocateFiscalOperation(): void {
		$GLOBALS['robokassa_test_orders'][42]['meta'][PaymentContext::META_KEY] = 'corrupt';
		$this->assertBlockedWithoutOperation( ( new SecondReceiptService() )->send( 42, 'processing', 'completed' ), 'robokassa_second_receipt_invalid_context' );
	}

	/** @dataProvider paymentProofs */
	public function testVerifiedPaymentCanFiscalizeExactlyOnce( array $proof ): void {
		$GLOBALS['robokassa_test_orders'][42]['date_paid'] = time();
		$GLOBALS['robokassa_test_orders'][42]['meta'] += $proof;
		$GLOBALS['robokassa_test_http_callback'] = static function () {
			return array( 'response' => array( 'code' => 200 ), 'body' => '{"ResultCode":2}' );
		};
		$service = new SecondReceiptService();
		$this->assertTrue( $service->send( 42, 'processing', 'completed' ) );
		$service->send( 42, 'processing', 'completed' );
		$this->assertCount( 1, $GLOBALS['robokassa_test_http_requests'] );
	}

	public static function paymentProofs(): array {
		return array(
			'processed notification' => array( array( ClassicResultNotification::PROCESSED_META_KEY => 'yes' ) ),
			'verified notification still completing' => array( array( ClassicResultNotification::PROGRESS_META_KEY => array( 'payment_verified' => true ) ) ),
			'finished capture before classic notification' => array( array( '_robokassa_result2_state' => 'HOLD', HoldService::META_KEY => array( 'status' => 'finished', 'provider_state' => '100' ) ) ),
		);
	}

	public function testSignedCallbackMakesProofAvailableBeforeStatusHooksSendReceipt(): void {
		$GLOBALS['robokassa_test_http_callback'] = static function () {
			return array( 'response' => array( 'code' => 200 ), 'body' => '{"ResultCode":2}' );
		};
		$GLOBALS['robokassa_test_status_callback'] = function ( $order, $status ) {
			$this->assertSame( '', $order->get_meta( ClassicResultNotification::PROCESSED_META_KEY ) );
			$this->assertTrue( $order->get_meta( ClassicResultNotification::PROGRESS_META_KEY )['payment_verified'] );
			$this->assertTrue( ( new SecondReceiptService() )->send( $order->get_id(), $order->get_status(), $status ) );
		};
		$request = array( 'OutSum' => '100.00', 'InvId' => '42' );
		$request['SignatureValue'] = \robokassa_payment_build_callback_signature( $request, 'pass2' );
		$this->assertSame( 'OK42', ( new ClassicResultNotification( $GLOBALS['wpdb'] ) )->process( $request, 'completed' ) );
		$this->assertCount( 1, $GLOBALS['robokassa_test_http_requests'] );
	}

	public function testConfirmedProviderCancellationFinishesOrderEvenWhenLocalIntentWasCapture(): void {
		$GLOBALS['robokassa_test_orders'][42]['status'] = 'on-hold';
		$GLOBALS['robokassa_test_orders'][42]['meta']['_robokassa_result2_state'] = 'HOLD';
		$GLOBALS['robokassa_test_orders'][42]['meta'][HoldService::META_KEY] = array( 'action' => 'confirm', 'status' => 'uncertain' );
		$GLOBALS['robokassa_test_http_callback'] = static function () {
			return array( 'response' => array( 'code' => 200 ), 'body' => '<OperationStateResponse><Result><Code>0</Code></Result><State><Code>60</Code></State></OperationStateResponse>' );
		};
		$this->assertTrue( ( new HoldService() )->check( 42 ) );
		$order = \wc_get_order( 42 );
		$this->assertSame( 'cancelled', $order->get_status() );
		$this->assertSame( 'CANCELLED', $order->get_meta( '_robokassa_result2_state' ) );
		$this->assertSame( array( 'GET' ), array_column( $GLOBALS['robokassa_test_http_requests'], 'method' ) );
	}

	public function testLegacyManualPaidDateRequiresManualVerificationBeforeFiscalization(): void {
		unset( $GLOBALS['robokassa_test_orders'][42]['meta'][PaymentContext::META_KEY] );
		$GLOBALS['robokassa_test_orders'][42]['status'] = 'completed';
		$GLOBALS['robokassa_test_orders'][42]['date_paid'] = time();
		$this->assertBlockedWithoutOperation( ( new SecondReceiptService() )->send( 42, 'pending', 'completed' ), 'robokassa_second_receipt_payment_unconfirmed' );
		$this->assertStringContainsString( 'ручная сверка', $GLOBALS['robokassa_test_orders'][42]['notes'][0] );
	}

	/** @dataProvider legacyPaymentProofs */
	public function testLegacyPaymentProofAllowsOneSecondReceiptWithoutInventingSnapshot( array $proof ): void {
		$GLOBALS['robokassa_test_orders'][42]['meta'] = $proof;
		$GLOBALS['robokassa_test_orders'][42]['date_paid'] = time();
		$GLOBALS['robokassa_test_http_callback'] = static function () {
			return array( 'response' => array( 'code' => 200 ), 'body' => '{"ResultCode":2}' );
		};
		$this->assertTrue( ( new SecondReceiptService() )->send( 42, 'processing', 'completed' ) );
		$this->assertCount( 1, $GLOBALS['robokassa_test_http_requests'] );
		$this->assertSame( '', \wc_get_order( 42 )->get_meta( PaymentContext::META_KEY ) );
	}

	public static function legacyPaymentProofs(): array {
		return array(
			array( array( ClassicResultNotification::PROCESSED_META_KEY => 'yes' ) ),
			array( array( ClassicResultNotification::PROGRESS_META_KEY => array( 'payment_verified' => true ) ) ),
			array( array( ClassicResultNotification::PROGRESS_META_KEY => array( 'version' => 1, 'target_status' => 'completed', 'done' => array(), 'sms' => 'disabled', 'payment_status' => 'processing' ) ) ),
			array( array( '_robokassa_result2_state' => 'OK', '_robokassa_operation_key' => 'verified-provider-operation' ) ),
			array( array( HoldService::META_KEY => array( 'status' => 'finished', 'provider_state' => '100' ) ) ),
		);
	}

	/** @dataProvider incompleteLegacyPaymentProofs */
	public function testIncompleteLegacyProgressCannotReplaceVerifiedPayment( array $progress, bool $datePaid, bool $legacy ): void {
		if ( $legacy ) {
			unset( $GLOBALS['robokassa_test_orders'][42]['meta'][PaymentContext::META_KEY] );
		}
		$GLOBALS['robokassa_test_orders'][42]['meta'][ClassicResultNotification::PROGRESS_META_KEY] = $progress;
		$GLOBALS['robokassa_test_orders'][42]['date_paid'] = $datePaid ? time() : null;
		$this->assertBlockedWithoutOperation( ( new SecondReceiptService() )->send( 42, 'processing', 'completed' ), 'robokassa_second_receipt_payment_unconfirmed' );
	}

	public static function incompleteLegacyPaymentProofs(): array {
		$complete = array( 'version' => 1, 'target_status' => 'completed', 'done' => array(), 'sms' => 'disabled', 'payment_status' => 'processing' );
		$missingStatus = $complete;
		unset( $missingStatus['payment_status'] );
		return array(
			'no persisted payment date' => array( $complete, false, true ),
			'no persisted payment status' => array( $missingStatus, true, true ),
			'incomplete progress schema' => array( array( 'version' => 1, 'payment_status' => 'processing' ), true, true ),
			'unknown progress version' => array( array_merge( $complete, array( 'version' => 2 ) ), true, true ),
			'explicitly unverified payment' => array( array_merge( $complete, array( 'payment_verified' => false ) ), true, true ),
			'new order cannot use legacy fallback' => array( $complete, true, false ),
		);
	}

	/** @dataProvider refundChanges */
	public function testRefundedCompositionRequiresManualVerificationBeforeFiscalOperation( array $data, array $meta ): void {
		$GLOBALS['robokassa_test_orders'][42] = array_merge( $GLOBALS['robokassa_test_orders'][42], $data );
		$GLOBALS['robokassa_test_orders'][42]['meta'] += $meta + array( ClassicResultNotification::PROCESSED_META_KEY => 'yes' );
		$this->assertBlockedWithoutOperation( ( new SecondReceiptService() )->send( 42, 'processing', 'completed' ), 'robokassa_second_receipt_refund_check_required' );
		$this->assertStringContainsString( 'ручная сверка состава', $GLOBALS['robokassa_test_orders'][42]['notes'][0] );
	}

	public static function refundChanges(): array {
		return array(
			'nonmarked returned position' => array( array( 'refunded' => array( 1 => -1 ) ), array() ),
			'amount-only refund with unknown positions' => array( array( 'total_refunded' => 25 ), array() ),
			'provider refund without local record' => array( array(), array( '_robokassa_refund_requests' => array( 'refund' => array( 'amount' => 25, 'status' => 'finished' ) ) ) ),
			'unknown refund submission after Woo rollback' => array( array(), array( '_robokassa_refund_attempts' => array( 'refund' => array( 'status' => 'uncertain' ) ) ) ),
		);
	}
}

class ReceiptProofDatabase extends \wpdb {
	public function get_var( $sql ) { return '1'; }
}
