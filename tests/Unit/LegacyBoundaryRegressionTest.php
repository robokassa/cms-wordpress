<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Tests\Support\TestCase;

class LegacyBoundaryRegressionTest extends TestCase {

	/** @dataProvider invalidAgreementFormats */
	public function testInvalidLegacyAgreementCannotBreakCheckout($format): void {
		$this->setOptions(array('robokassa_agreement_text' => $format));
		$this->assertSame('default policy', \robokassa_get_privacy_policy_text('default policy', 'checkout'));
	}

	public static function invalidAgreementFormats(): array {
		return array(array(''), array(false), array(array('bad')), array('unfinished %'), array('%q'), array('%s %s %s'), array('%1$s'));
	}

	public function testAgreementKeepsSupportedPlaceholdersAndLiteralPercent(): void {
		$this->setOptions(array(
			'robokassa_agreement_text' => '<a href="%s">политика</a> <a href="%s">оферта</a> 100%%',
			'robokassa_agreement_pd_link' => 'https://shop.example.test/privacy',
			'robokassa_agreement_oferta_link' => 'https://shop.example.test/offer',
		));
		$this->assertSame('<a href="https://shop.example.test/privacy">политика</a> <a href="https://shop.example.test/offer">оферта</a> 100%', \robokassa_get_privacy_policy_text('default', 'checkout'));
	}

	/** @dataProvider pendingRefundKinds */
	public function testWooStatusWaitsForEveryPendingProviderRefund(bool $full): void {
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'payment_method' => 'robokassa', 'meta' => array(
			'_robokassa_refund_requests' => array('request' => array('is_full' => $full, 'status' => 'processing')),
		));
		$this->assertFalse(\robokassa_payment_defer_fully_refunded_status('refunded', 42, 43));
	}

	public static function pendingRefundKinds(): array {
		return array(array(false), array(true));
	}

	public function testRefundStatusGuardPreservesOtherGatewaysAndFinishedRequests(): void {
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'payment_method' => 'cod', 'meta' => array(
			'_robokassa_refund_requests' => array('request' => array('status' => 'processing')),
		));
		$this->assertSame('refunded', \robokassa_payment_defer_fully_refunded_status('refunded', 42, 43));
		$GLOBALS['robokassa_test_orders'][42]['payment_method'] = 'robokassa';
		$GLOBALS['robokassa_test_orders'][42]['meta']['_robokassa_refund_requests']['request']['status'] = 'finished';
		$this->assertSame('refunded', \robokassa_payment_defer_fully_refunded_status('refunded', 42, 43));
	}
}
