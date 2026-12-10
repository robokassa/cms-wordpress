<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\ClassicResultNotification;
use Robokassa\Payment\HoldService;
use Robokassa\Payment\PaymentContext;
use Robokassa\Payment\ReceiptBuilder;
use Robokassa\Tests\Support\TestCase;

class PaymentContextRecreatedItemsTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        $this->setOptions(array(
            'robokassa_payment_MerchantLogin' => 'merchant',
            'robokassa_payment_shoppass2' => 'test-password',
            'robokassa_payment_sno' => 'usn_income',
            'robokassa_payment_tax' => 'vat105',
            'robokassa_payment_paymentMethod' => 'full_prepayment',
            'robokassa_payment_paymentObject' => 'commodity',
        ));
        $GLOBALS['robokassa_test_orders'][108990] = array(
            'id' => 108990, 'status' => 'pending', 'payment_method' => 'robokassa',
            'currency' => 'RUB', 'total' => '11970', 'shipping' => 0,
            'items' => array(248659 => $this->product(248659)),
            'shipping_items' => array(248660 => new \Robokassa_Test_Fee_Item('СДЭК: Пункт выдачи', 1, '0')),
        );
    }

    private function product($id, $quantity = 3, $total = '11970', $name = 'Активатор роста волос', $productId = 39) {
        return new class(null, $quantity, $total, array(), $id, $name, $productId) extends \WC_Order_Item_Product {
            private $productId;
            public function __construct($product, $quantity, $total, $meta, $id, $name, $productId) {
                parent::__construct($product, $quantity, $total, $meta, $id, $name);
                $this->productId = $productId;
            }
            public function get_product_id() { return $this->productId; }
            public function get_variation_id() { return 0; }
        };
    }

    private function reserve($legacy): array {
        $order = wc_get_order(108990);
        $context = (new PaymentContext())->prepare($order, 'robokassa', (new ReceiptBuilder())->build($order));
        $this->assertIsArray($context);
        if ($legacy) {
            unset($context['content_fingerprint']);
            $GLOBALS['robokassa_test_orders'][108990]['meta'][PaymentContext::META_KEY] = $context;
        }
        return $context;
    }

    private function recreate(): void {
        $GLOBALS['robokassa_test_orders'][108990]['items'] = array(248691 => $this->product(248691));
        $GLOBALS['robokassa_test_orders'][108990]['shipping_items'] = array(248692 => new \Robokassa_Test_Fee_Item('СДЭК: Пункт выдачи', 1, '0'));
    }

    public static function contexts(): array { return array('new' => array(false), 'legacy 2.0.0' => array(true)); }

    /** @dataProvider contexts */
    public function testRecreatedRowsReuseTheOriginalInvoiceAndReceiptWithoutRewritingSnapshot(bool $legacy): void {
        $context = $this->reserve($legacy);
        $this->assertSame('b57a5cfff7e8b2a344e43e70bf85822caf04df00c26c5da65c143450d69850a7', $context['order_fingerprint']);
        $this->recreate();
        $order = wc_get_order(108990);
        $service = new PaymentContext();
        $this->assertTrue($service->matchesAmount($order, '11970.000000'));
        $this->assertSame($context, $service->prepare($order, 'robokassa', array('ignored' => true)));
        $this->assertSame($context, $service->get(wc_get_order(108990)));
        $this->assertSame($context['receipt'], (new ReceiptBuilder())->build($order));
    }

    public function testSignedNotificationForTheReportedLegacyOrderCompletesExactlyOnce(): void {
        $context = $this->reserve(true);
        $this->recreate();
        $request = array('InvId' => '108990', 'OutSum' => '11970.000000');
        $request['SignatureValue'] = robokassa_payment_build_callback_signature($request, 'test-password');
        $handler = new ClassicResultNotification($GLOBALS['wpdb']);
        $this->assertSame('OK108990', $handler->process($request, 'wc-processing'));
        $this->assertSame('OK108990', $handler->process($request, 'wc-processing'));
        $this->assertSame(1, $GLOBALS['robokassa_test_orders'][108990]['payment_complete_calls']);
        $this->assertNotNull(wc_get_order(108990)->get_date_paid());
        $this->assertSame($context, (new PaymentContext())->get(wc_get_order(108990)));
        $this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
    }

    public static function changedComposition(): array {
        $cases = array();
        foreach (array(false, true) as $legacy) {
            foreach (array('name','quantity','product_amount','fee','shipping','currency','callback_amount','current_total') as $change) {
                $cases[($legacy ? 'legacy ' : 'new ') . $change] = array($legacy, $change);
            }
        }
        return $cases;
    }

    /** @dataProvider changedComposition */
    public function testRealChangesRemainRejectedWithoutCompletingPayment(bool $legacy, string $change): void {
        $context = $this->reserve($legacy);
        $this->recreate();
        $data =& $GLOBALS['robokassa_test_orders'][108990];
        $amount = '11970.000000';
        if ($change === 'name') { $data['items'] = array(248691 => $this->product(248691, 3, '11970', 'другой товар')); }
        if ($change === 'quantity') { $data['items'] = array(248691 => $this->product(248691, 2)); }
        if ($change === 'product_amount') { $data['items'] = array(248691 => $this->product(248691, 3, '11969')); }
        if ($change === 'fee' || $change === 'shipping') {
            $data['items'] = array(248691 => $this->product(248691, 3, '11960'));
            if ($change === 'fee') { $data['fees'] = array(248693 => new \Robokassa_Test_Fee_Item('сбор', 1, 10)); }
            else { $data['shipping'] = 10; $data['shipping_items'] = array(248692 => new \Robokassa_Test_Fee_Item('СДЭК: Пункт выдачи', 1, '10')); }
        }
        if ($change === 'currency') { $data['currency'] = 'KZT'; }
        if ($change === 'callback_amount') { $amount = '11969.000000'; }
        if ($change === 'current_total') { $data['total'] = '11969'; }
        $request = array('InvId' => '108990', 'OutSum' => $amount);
        $request['SignatureValue'] = robokassa_payment_build_callback_signature($request, 'test-password');
        $result = (new ClassicResultNotification($GLOBALS['wpdb']))->process($request, 'wc-processing');
        $this->assertSame('robokassa_result_context_mismatch', $result->get_error_code());
        $this->assertNull(wc_get_order(108990)->get_date_paid());
        $this->assertSame($context, (new PaymentContext())->get(wc_get_order(108990)));
    }

    public function testNewSnapshotKeepsProductIdentityAndFreeShippingNameProtected(): void {
        $this->reserve(false);
        $this->recreate();
        $GLOBALS['robokassa_test_orders'][108990]['items'] = array(248691 => $this->product(248691, 3, '11970', 'Активатор роста волос', 40));
        $this->assertFalse((new PaymentContext())->matchesAmount(wc_get_order(108990), '11970'));
        $this->recreate();
        $GLOBALS['robokassa_test_orders'][108990]['shipping_items'] = array(248692 => new \Robokassa_Test_Fee_Item('другая доставка', 1, '0'));
        $this->assertFalse((new PaymentContext())->matchesAmount(wc_get_order(108990), '11970'));
    }

    /** @dataProvider invalidSnapshots */
    public function testLegacyFallbackFailsClosedForMissingOrInvalidEvidence(string $change): void {
        $this->reserve(true);
        $this->recreate();
        $context =& $GLOBALS['robokassa_test_orders'][108990]['meta'][PaymentContext::META_KEY];
        if ($change === 'missing receipt') { unset($context['receipt']); }
        if ($change === 'invalid hash') { $context['order_fingerprint'] = 'invalid'; }
        if ($change === 'empty items') { $context['receipt']['items'] = array(); }
        if ($change === 'invalid quantity') { $context['receipt']['items'][0]['quantity'] = 0; }
        if ($change === 'invalid amount') { $context['receipt']['items'][0]['sum'] = 'NaN'; }
        if ($change === 'missing amount') { unset($context['receipt']['items'][0]['sum']); }
        if ($change === 'changed fiscal attribute') { $context['receipt']['items'][0]['tax'] = 'vat20'; }
        $this->assertFalse((new PaymentContext())->matchesAmount(wc_get_order(108990), '11970'));
        $this->assertNull(wc_get_order(108990)->get_date_paid());
    }

    public static function invalidSnapshots(): array {
        return array_map(static function ($change) { return array($change); }, array('missing receipt','invalid hash','empty items','invalid quantity','invalid amount','missing amount','changed fiscal attribute'));
    }

    public function testPartialCaptureCannotUseTheOriginalFullReceiptToBypassItsOwnSnapshot(): void {
        $this->reserve(true);
        $GLOBALS['robokassa_test_orders'][108990]['meta'][HoldService::META_KEY] = array('action' => 'confirm', 'status' => 'accepted', 'amount' => '11970', 'order_fingerprint' => (new PaymentContext())->orderFingerprint(wc_get_order(108990)));
        $this->recreate();
        $this->assertFalse((new PaymentContext())->matchesAmount(wc_get_order(108990), '11970'));
    }
}
