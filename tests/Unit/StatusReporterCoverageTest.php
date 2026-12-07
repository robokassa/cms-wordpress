<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/WordPressBoundaryFixtures.php';

class StatusReporterCoverageTest extends TestCase {
	public function testInvalidStatusDoesNotSendTelemetry(): void {
		$this->assertFalse(\robokassa_notify_status_change('pending'));
		$this->assertFalse(\robokassa_notify_status_change(array('enabled')));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testActivationAndDeactivationSendOneBoundedRequestWithThePluginVersion(): void {
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant +&', 'robokassa_payment_shoppass1' => 'private-one', 'robokassa_payment_shoppass2' => 'private-two'));
		$GLOBALS['robokassa_test_http_callback'] = static function () { return array('response' => array('code' => 204)); };
		\robokassa_plugin_activated();
		\robokassa_plugin_deactivated();
		$this->assertCount(2, $GLOBALS['robokassa_test_http_requests']);
		foreach ($GLOBALS['robokassa_test_http_requests'] as $index => $request) {
			$this->assertSame('https://pulse.robokassa.com/api/module-status', $request['url']);
			$this->assertSame('POST', $request['method']);
			$this->assertSame(5, $request['args']['timeout']);
			$this->assertSame(0, $request['args']['redirection']);
			$this->assertSame('application/json', $request['args']['headers']['Content-Type']);
			$body = json_decode($request['args']['body'], true);
			$this->assertSame('wordpress', $body['cms']);
			$this->assertSame('merchant +&', $body['merchant_id']);
			$this->assertSame('https://shop.example.test', $body['site_id']);
			$this->assertSame($index === 0 ? 'enabled' : 'disabled', $body['status']);
			$this->assertSame(ROBOKASSA_VERSION, $body['version']);
			$this->assertArrayHasKey('reported_at', $body);
			$this->assertStringNotContainsString('private-', $request['args']['body']);
		}
	}

	/** @dataProvider reportingResponses */
	public function testOnlySuccessfulHttpStatusConfirmsTheReport($response, bool $expected): void {
		$GLOBALS['robokassa_test_http_callback'] = static function () use ($response) { return $response; };
		$this->assertSame($expected, \robokassa_notify_status_change('enabled'));
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame('unknown', json_decode($GLOBALS['robokassa_test_http_requests'][0]['args']['body'], true)['merchant_id']);
	}

	public static function reportingResponses(): array {
		return array(
			array(new \WP_Error('timeout', 'fixture timeout'), false),
			array(array('response' => array('code' => 199)), false),
			array(array('response' => array('code' => 200)), true),
			array(array('response' => array('code' => 299)), true),
			array(array('response' => array('code' => 300)), false),
			array(array('response' => array('code' => 500)), false),
		);
	}
}
