<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\MarkingManager;
use Robokassa\Payment\ClassicResultNotification;
use Robokassa\Payment\PaymentContext;
use Robokassa\Payment\ReceiptBuilder;
use Robokassa\Payment\RefundApi;
use Robokassa\Payment\RefundService;
use Robokassa\Tests\Support\TestCase;

class IndependentPaymentRegressionTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpdb'] = new IndependentPaymentDatabase();
		$this->setOptions( array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_shoppass1' => 'pass1',
			'robokassa_payment_shoppass2' => 'pass2',
			'robokassa_payment_shoppass3' => 'pass3',
			'robokassa_payment_test_onoff' => 'false',
			'robokassa_payment_sno' => 'osn',
			'robokassa_payment_paymentMethod' => 'prepayment',
			'robokassa_payment_paymentObject' => 'commodity',
		) );
	}

	private function order( array $data = array() ): \WC_Order {
		$GLOBALS['robokassa_test_orders'][42] = array_merge( array(
			'id' => 42,
			'status' => 'processing',
			'payment_method' => 'robokassa',
			'total' => 100,
			'items' => array( $this->item( 100, 0 ) ),
			'meta' => array( '_robokassa_operation_key' => 'operation-key' ),
		), $data );
		return \wc_get_order( 42 );
	}

	private function item( $total, $tax, $quantity = 1, $name = 'товар' ): \WC_Order_Item_Product {
		return new class( null, $quantity, $total, array(), 7, $name, $tax ) extends \WC_Order_Item_Product {
			private $tax;
			public function __construct( $product, $quantity, $total, $meta, $id, $name, $tax ) {
				parent::__construct( $product, $quantity, $total, $meta, $id, $name );
				$this->tax = $tax;
			}
			public function get_total_tax() { return $this->tax; }
		};
	}

	/** @dataProvider receiptOperations */
	public function testReceiptsIncludeDiscountedLineFeeAndShippingTaxes( string $operation ): void {
		$fee = new class( 'сбор', 1, 10 ) extends \Robokassa_Test_Fee_Item {
			public function get_total_tax() { return 2; }
		};
		$order = $this->order( array(
			'items' => array( $this->item( 100, 20, 2 ) ),
			'fees' => array( $fee ),
			'shipping' => 5,
			'shipping_tax' => 1,
			'cart_tax' => 22,
			'total' => 138,
		) );
		$builder = new ReceiptBuilder();
		if ( $operation === 'second' ) {
			$items = $builder->buildSecond( $order, new MarkingManager() );
		} else {
			$receipt = $operation === 'capture' ? $builder->buildCapture( $order ) : $builder->build( $order );
			$items = $receipt['items'];
		}
		$this->assertSame( array( '120.00', '12.00', '6.00' ), array_column( $items, 'sum' ) );
		$this->assertEquals( 138, array_sum( array_column( $items, 'sum' ) ) );
		if ( $operation === 'payment' ) {
			$context = ( new PaymentContext() )->prepare( $order, 'robokassa', $receipt );
			$this->assertIsArray( $context );
			$this->assertSame( '138.00', $context['amount'] );
		}
	}

	public static function receiptOperations(): array {
		return array( array( 'payment' ), array( 'capture' ), array( 'second' ) );
	}

	public function testSubscriptionReceiptUsesEachLineTaxOnceWithoutGlobalRedistribution(): void {
		$order = $this->order( array(
			'items' => array( $this->item( 100, 20, 2 ), $this->item( 50, 5, 1, 'второй товар' ) ),
			'shipping' => 5,
			'shipping_tax' => 1,
			'cart_tax' => 25,
			'total' => 181,
		) );
		$receipt = ( new ReceiptBuilder() )->buildSubscription( $order );
		$this->assertEquals( array( 60, 55, 6 ), array_column( $receipt['items'], 'cost' ) );
		$this->assertEquals( 181, array_sum( array_map( static function ( $item ) { return $item['cost'] * $item['quantity']; }, $receipt['items'] ) ) );
		$this->assertIsArray( ( new PaymentContext() )->prepare( $order, 'robokassa', $receipt ) );
	}

	/** @dataProvider priorRefundStates */
	public function testRefundForPartOfOriginalPaymentAlwaysKeepsItsExplicitAmount( $state, $expectedAmount ): void {
		$requests = $state === 'manual' ? array() : array( 'previous' => array( 'amount' => 40, 'status' => $state ) );
		$this->order( array(
			'total_refunded' => 100,
			'meta' => array( '_robokassa_operation_key' => 'operation-key', '_robokassa_refund_requests' => $requests ),
		) );
		$GLOBALS['robokassa_test_refunds'][42] = array(
			new \WC_Order_Refund( array( 'id' => 101, 'amount' => 40 ) ),
			new \WC_Order_Refund( array( 'id' => 102, 'amount' => 60 ) ),
		);
		$api = new IndependentRecordingRefundApi();
		$this->assertTrue( ( new RefundService( $api ) )->process( 42, 60 ) );
		$this->assertSame( array( $expectedAmount ), $api->amounts );
	}

	public static function priorRefundStates(): array {
		return array(
			'local manual refund' => array( 'manual', 60.0 ),
			'pending provider refund' => array( 'processing', 60.0 ),
			'canceled provider refund' => array( 'canceled', 60.0 ),
			'finished provider refund' => array( 'finished', 60.0 ),
		);
	}

	/** @dataProvider signedRefundAmounts */
	public function testSignedRefundPayloadDistinguishesOriginalFullPaymentFromRemainder( $previousAmount, $requested, $expectedAmount ): void {
		$previous = $previousAmount > 0 ? array( 'previous' => array( 'amount' => $previousAmount, 'status' => 'finished', 'is_full' => false ) ) : array();
		$this->order( array(
			'total' => 2,
			'total_refunded' => $previousAmount + $requested,
			'items' => array( $this->item( 2, 0 ) ),
			'meta' => array( '_robokassa_operation_key' => 'operation-key', '_robokassa_refund_requests' => $previous ),
		) );
		$sent = array();
		$GLOBALS['robokassa_test_http_callback'] = function ( $method, $url, $args ) use ( &$sent, $requested, $expectedAmount ) {
			if ( $method === 'POST' ) {
				$this->assertSame( RefundApi::CREATE_URL, $url );
				$token = json_decode( $args['body'], true );
				$this->assertIsString( $token );
				$segments = explode( '.', $token );
				$this->assertCount( 3, $segments );
				$this->assertSame( rtrim( strtr( base64_encode( hash_hmac( 'sha256', $segments[0] . '.' . $segments[1], 'pass3', true ) ), '+/', '-_' ), '=' ), $segments[2] );
				$payload = json_decode( base64_decode( strtr( $segments[1], '-_', '+/' ) ), true );
				$this->assertSame( 'operation-key', $payload['OpKey'] );
				if ( $expectedAmount === null ) {
					$this->assertArrayNotHasKey( 'RefundSum', $payload );
				} else {
					$this->assertArrayHasKey( 'RefundSum', $payload );
					$this->assertEquals( $expectedAmount, $payload['RefundSum'] );
				}
				$sent[] = $payload;
				$body = array( 'success' => true, 'requestId' => 'current-refund' );
			} else {
				$this->assertSame( 'GET', $method );
				$this->assertStringContainsString( RefundApi::STATE_URL . '?id=current-refund', $url );
				$body = array( 'requestId' => 'current-refund', 'amount' => $requested, 'label' => 'finished' );
			}
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $body ) );
		};
		$service = new RefundService( new RefundApi( 'merchant', 'pass2', 'pass3' ), static function () { return array(); } );
		$this->assertTrue( $service->process( 42, $requested, 'проверка суммы' ) );
		$this->assertTrue( $service->process( 42, $requested, 'проверка суммы' ) );
		$this->assertCount( 1, $sent );
		$order = \wc_get_order( 42 );
		$requests = $order->get_meta( '_robokassa_refund_requests', true );
		$this->assertEquals( $requested, $requests['current-refund']['amount'] );
		$this->assertSame( $expectedAmount === null, $requests['current-refund']['is_full'] );
		$this->assertSame( 'processing', $requests['current-refund']['status'] );
		$this->assertSame( 'processing', $order->get_status() );
		if ( $previous ) { $this->assertSame( $previous['previous'], $requests['previous'] ); }
		$service->checkStatus( 42, 'current-refund' );
		$this->assertSame( $previousAmount + $requested === 2 ? 'refunded' : 'processing', \wc_get_order( 42 )->get_status() );
	}

	public static function signedRefundAmounts(): array {
		return array(
			'first full refund' => array( 0, 2, null ),
			'first partial refund' => array( 0, 1, 1.0 ),
			'remainder after finished partial refund' => array( 1, 1, 1.0 ),
		);
	}

	/** @dataProvider rejectedRefundHttpStatuses */
	public function testInsufficientOperationFundsKeepsRejectionAndExplainsRequiredReconciliation( int $httpStatus, string $expectedCode ): void {
		$this->order( array(
			'total' => 2,
			'items' => array( $this->item( 2, 0 ) ),
			'meta' => array( '_robokassa_operation_key' => 'operation-key', '_robokassa_refund_requests' => array( 'previous' => array( 'amount' => 1, 'status' => 'finished' ) ) ),
		) );
		$GLOBALS['robokassa_test_http_callback'] = static function () use ( $httpStatus ) {
			return array( 'response' => array( 'code' => $httpStatus ), 'body' => '{"success":false,"message":"NotEnoughOperationFunds","requestId":null}' );
		};
		$result = ( new RefundService( new RefundApi( 'merchant', 'pass2', 'pass3' ), static function () { return array(); } ) )->process( 42, 1 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $expectedCode, $result->get_error_code() );
		$this->assertStringContainsString( 'NotEnoughOperationFunds', $result->get_error_message() );
		$this->assertStringContainsString( 'Сверьте сумму оплаты', $result->get_error_message() );
		$this->assertStringContainsString( 'перед повторной отправкой', $result->get_error_message() );
		$order = \wc_get_order( 42 );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertCount( 1, $order->get_meta( '_robokassa_refund_requests', true ) );
		$attempts = $order->get_meta( '_robokassa_refund_attempts', true );
		$attempt = reset( $attempts );
		$this->assertSame( 'rejected', $attempt['status'] );
		$this->assertSame( 1.0, $attempt['amount'] );
		$this->assertSame( 1.0, $attempt['refund_sum'] );
		$this->assertSame( 'NotEnoughOperationFunds', $attempt['error_code'] );
		$this->assertSame( array(), $GLOBALS['robokassa_test_scheduled_events'] );
		$this->assertCount( 1, $GLOBALS['robokassa_test_http_requests'] );
	}

	public static function rejectedRefundHttpStatuses(): array {
		return array(
			'json rejection with HTTP 200' => array( 200, 'robokassa_refund_rejected' ),
			'json rejection with HTTP 400' => array( 400, 'robokassa_refund_create_failed' ),
		);
	}

	public function testInsufficientFundsTextInServerErrorKeepsUnknownOutcomeAndStopsRepeat(): void {
		$this->order();
		$GLOBALS['robokassa_test_http_callback'] = static function () {
			return array( 'response' => array( 'code' => 500 ), 'body' => '{"success":false,"message":"NotEnoughOperationFunds","requestId":null}' );
		};
		$service = new RefundService( new RefundApi( 'merchant', 'pass2', 'pass3' ), static function () { return array(); } );
		$this->assertInstanceOf( \WP_Error::class, $service->process( 42, 1 ) );
		$result = $service->process( 42, 1 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'robokassa_refund_submission_uncertain', $result->get_error_code() );
		$order = \wc_get_order( 42 );
		$attempts = $order->get_meta( '_robokassa_refund_attempts', true );
		$attempt = reset( $attempts );
		$this->assertSame( 'uncertain', $attempt['status'] );
		$this->assertNotEmpty( $order->get_meta( '_robokassa_refund_uncertain', true ) );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertCount( 1, $GLOBALS['robokassa_test_http_requests'] );
	}

	public function testTwoPendingPartialRefundsFinishBeforeWooOrderBecomesRefunded(): void {
		$this->order( array( 'total_refunded' => 100, 'meta' => array(
			'_robokassa_refund_requests' => array(
				'first' => array( 'amount' => 50, 'status' => 'processing', 'is_full' => false ),
				'second' => array( 'amount' => 50, 'status' => 'processing', 'is_full' => false ),
			),
		) ) );
		$api = new IndependentRecordingRefundApi();
		$api->states = array(
			'first' => array( 'requestId' => 'first', 'label' => 'finished', 'amount' => 50 ),
			'second' => array( 'requestId' => 'second', 'label' => 'finished', 'amount' => 50 ),
		);
		$service = new RefundService( $api );
		$service->checkStatus( 42, 'first' );
		$this->assertSame( 'processing', \wc_get_order( 42 )->get_status() );
		$service->checkStatus( 42, 'second' );
		$this->assertSame( 'refunded', \wc_get_order( 42 )->get_status() );
	}

	/** @dataProvider completedRefundAmounts */
	public function testFinalRefundStatusUsesLocalRefundOrFinishedProviderAggregate( $localTotal, array $previousRequests ): void {
		$requests = $previousRequests + array( 'current' => array( 'amount' => 60, 'status' => 'processing', 'is_full' => false ) );
		$this->order( array( 'total_refunded' => $localTotal, 'meta' => array( '_robokassa_refund_requests' => $requests ) ) );
		$api = new IndependentRecordingRefundApi();
		$api->states = array( 'current' => array( 'requestId' => 'current', 'label' => 'finished', 'amount' => 60 ) );
		( new RefundService( $api ) )->checkStatus( 42, 'current' );
		$this->assertSame( 'refunded', \wc_get_order( 42 )->get_status() );
	}

	public static function completedRefundAmounts(): array {
		return array(
			'manual and provider mixed' => array( 100, array() ),
			'provider only without local refund records' => array( 0, array( 'previous' => array( 'amount' => 40, 'status' => 'finished' ) ) ),
		);
	}

	public function testUnknownRefundAttemptKeepsStatusPendingEvenAfterKnownRequestsFinish(): void {
		$this->order( array( 'total_refunded' => 100, 'meta' => array(
			'_robokassa_refund_attempts' => array( 'unknown' => array( 'status' => 'uncertain' ) ),
			'_robokassa_refund_requests' => array( 'current' => array( 'amount' => 100, 'status' => 'processing' ) ),
		) ) );
		$api = new IndependentRecordingRefundApi();
		$api->states = array( 'current' => array( 'requestId' => 'current', 'label' => 'finished', 'amount' => 100 ) );
		( new RefundService( $api ) )->checkStatus( 42, 'current' );
		$this->assertSame( 'processing', \wc_get_order( 42 )->get_status() );
	}

	/** @dataProvider invalidTaxes */
	public function testInvalidTaxCannotReachPaymentContext( $tax ): void {
		$order = $this->order( array( 'items' => array( $this->item( 100, $tax ) ) ) );
		$this->expectException( \InvalidArgumentException::class );
		( new ReceiptBuilder() )->build( $order );
	}

	public static function invalidTaxes(): array {
		return array( array( INF ), array( NAN ), array( 'not-a-tax' ) );
	}

	public function testClassicCallbackCannotPayOrderOwnedByAnotherGateway(): void {
		$this->order( array( 'payment_method' => 'cod', 'status' => 'pending' ) );
		$request = array( 'OutSum' => '100.00', 'InvId' => '42' );
		$request['SignatureValue'] = \robokassa_payment_build_callback_signature( $request, 'pass2' );
		$result = ( new ClassicResultNotification( $GLOBALS['wpdb'] ) )->process( $request, 'processing' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'robokassa_result_wrong_gateway', $result->get_error_code() );
		$this->assertSame( 'pending', \wc_get_order( 42 )->get_status() );
		$this->assertSame( '', \wc_get_order( 42 )->get_meta( ClassicResultNotification::PROGRESS_META_KEY ) );
	}

	public function testProcessedCallbackStillAcknowledgesHistoricalOrderAfterGatewayWasChanged(): void {
		$this->order( array( 'payment_method' => 'cod', 'meta' => array( ClassicResultNotification::PROCESSED_META_KEY => 'yes' ) ) );
		$request = array( 'OutSum' => '100.00', 'InvId' => '42' );
		$request['SignatureValue'] = \robokassa_payment_build_callback_signature( $request, 'pass2' );
		$this->assertSame( 'OK42', ( new ClassicResultNotification( $GLOBALS['wpdb'] ) )->process( $request, 'processing' ) );
	}

	/** @dataProvider refundsAfterOrderWasEdited */
	public function testRefundUsesOriginalPaymentAmountAfterOrderTotalWasEdited( $requested, $expected ): void {
		$order = $this->order();
		$this->assertIsArray( ( new PaymentContext() )->prepare( $order, 'robokassa', ( new ReceiptBuilder() )->build( $order ) ) );
		$GLOBALS['robokassa_test_orders'][42]['total'] = 60;
		$api = new IndependentRecordingRefundApi();
		$this->assertTrue( ( new RefundService( $api ) )->process( 42, $requested ) );
		$this->assertSame( array( $expected ), $api->amounts );
	}

	public static function refundsAfterOrderWasEdited(): array {
		return array( 'explicit amount above edited order' => array( 80, 80.0 ), 'default full original payment' => array( null, null ) );
	}

	/** @dataProvider invalidRefundAmounts */
	public function testRefundRejectsUnrepresentableOrMalformedAmountsBeforeHttp( $amount ): void {
		$this->order();
		$api = new IndependentRecordingRefundApi();
		$result = ( new RefundService( $api ) )->process( 42, $amount );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'robokassa_refund_invalid_amount', $result->get_error_code() );
		$this->assertSame( array(), $api->amounts );
	}

	public static function invalidRefundAmounts(): array {
		return array( array( 1.001 ), array( '100invalid' ), array( INF ), array( NAN ), array( array( 100 ) ) );
	}

	/** @dataProvider invalidProviderRefundStates */
	public function testInvalidProviderStateCannotFinishRefundAndSchedulesReadOnlyRetry( array $state ): void {
		$this->order( array( 'total_refunded' => 100, 'meta' => array(
			'_robokassa_refund_requests' => array( 'current' => array( 'amount' => 100, 'status' => 'processing' ) ),
		) ) );
		$api = new IndependentRecordingRefundApi();
		$api->states = array( 'current' => $state );
		( new RefundService( $api ) )->checkStatus( 42, 'current' );
		$order = \wc_get_order( 42 );
		$request = $order->get_meta( '_robokassa_refund_requests' )['current'];
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'processing', $request['status'] );
		$this->assertNotEmpty( $request['last_error'] );
		$this->assertNotEmpty( $GLOBALS['robokassa_test_scheduled_events'] );
		$this->assertSame( array(), $api->amounts );
	}

	public static function invalidProviderRefundStates(): array {
		return array(
			'missing amount' => array( array( 'requestId' => 'current', 'label' => 'finished' ) ),
			'null amount' => array( array( 'requestId' => 'current', 'label' => 'finished', 'amount' => null ) ),
			'nonfinite amount' => array( array( 'requestId' => 'current', 'label' => 'finished', 'amount' => INF ) ),
			'not-a-number amount' => array( array( 'requestId' => 'current', 'label' => 'finished', 'amount' => NAN ) ),
			'different amount' => array( array( 'requestId' => 'current', 'label' => 'finished', 'amount' => 25 ) ),
			'unknown status' => array( array( 'requestId' => 'current', 'label' => 'successful', 'amount' => 100 ) ),
			'non-string status' => array( array( 'requestId' => 'current', 'label' => array( 'finished' ), 'amount' => 100 ) ),
			'non-string request identifier' => array( array( 'requestId' => array( 'current' ), 'label' => 'finished', 'amount' => 100 ) ),
		);
	}
}

class IndependentRecordingRefundApi extends RefundApi {
	public $amounts = array();
	public $states = array();
	public function __construct() { parent::__construct( 'merchant', 'pass2', 'pass3' ); }
	public function create( $operationKey, $amount = null, array $invoiceItems = array() ) {
		$this->amounts[] = $amount;
		return array( 'success' => true, 'requestId' => 'request-' . count( $this->amounts ) );
	}
	public function getState( $requestId ) { return $this->states[$requestId]; }
}

class IndependentPaymentDatabase extends \wpdb {
	public function get_var( $sql ) { return '1'; }
}
