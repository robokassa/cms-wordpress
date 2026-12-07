<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\RobokassaPayAPI;
use Robokassa\Tests\Support\TestCase;

class PaymentRenderingBoundaryTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_wc_robokassa_enabled' => 'yes',
			'robokassa_culture' => 'ru',
			'robokassa_iframe' => 0,
		));
	}

	/** @dataProvider scriptRenderers */
	public function testScriptPayloadPreservesBuyerDataWithoutCreatingExecutableMarkup(string $gateway, bool $iframe, string $country): void {
		$this->setOptions(array('robokassa_iframe' => $iframe, 'robokassa_country_code' => $country));
		$description = '</script><img src=x onerror="alert(1)"> + & ? заказ';
		$email = 'buyer+tag@example.invalid</script><script>alert(2)</script>';
		$receipt = array('items' => array(array('name' => $description, 'quantity' => 1, 'sum' => 100, 'tax' => 'none')));
		$html = (new RobokassaPayAPI('merchant', 'pass-one', 'pass-two'))->createForm('100.00', 42, $description, 'true', 'all', $receipt, $email, false, $gateway);
		$dom = $this->document($html);
		$this->assertCount(2, $dom->getElementsByTagName('script'));
		$this->assertCount(0, $dom->getElementsByTagName('img'));
		$this->assertStringNotContainsString('<script>alert(', $html);
		if ($gateway === 'robokassa_sbp') {
			$options = $this->scriptPayload($dom, 'window.Robokassa.pay.startOp(', true);
			$this->assertSame($receipt, json_decode($options['receipt'], true));
			$this->assertSame($email, $options['email']);
			$this->assertSame('SBP', $options['paymentMethod']);
			$this->assertSame('callback', $options['onpaymentlink']);
			$this->assertSame($dom->getElementById($options['qrContainerId'])->getAttribute('id'), $options['qrContainerId']);
			$parts = array($options['merchantLogin'], $options['outSum'], $options['invId'], $options['receipt'], 'pass-one');
			foreach (array('shp_label', 'Shp_merchant_id', 'Shp_order_id', 'Shp_result_url') as $key) {
				$parts[] = $key . '=' . $options[$key];
			}
			$this->assertSame(md5(implode(':', $parts)), $options['signature']);
		} else {
			$call = $iframe ? 'window.Robokassa.StartPayment(' : 'window.Robo.directPayment.startOp(';
			$options = $this->scriptPayload($dom, $call);
			$this->assertSame($receipt, json_decode(urldecode($options['Receipt']), true));
			$this->assertSame($description, $options['Desc']);
			$this->assertSame($email, $options['Email']);
			$this->assertSame(1, $options['IsTest']);
			if ($country === 'KZ') {
				$this->assertSame('https://auth.robokassa.kz/Merchant/bundle/robokassa_iframe.js', $dom->getElementsByTagName('script')->item(0)->getAttribute('src'));
			}
		}
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function scriptRenderers(): array {
		return array(
			'iframe RU' => array('robokassa', true, 'RU'),
			'iframe KZ' => array('robokassa', true, 'KZ'),
			'direct partner' => array('robokassa_podeli', false, 'RU'),
			'SBP' => array('robokassa_sbp', false, 'RU'),
		);
	}

	public function testSbpSignsTheMerchantActuallySentWhenConstructorDiffersFromCurrentSettings(): void {
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'current-merchant'));
		$html = (new RobokassaPayAPI('snapshot-merchant', 'snapshot-pass', 'pass-two'))->createForm('100.00', 42, 'order', 'false', 'all', null, 'buyer@example.invalid', false, 'robokassa_sbp');
		$options = $this->scriptPayload($this->document($html), 'window.Robokassa.pay.startOp(', true);
		$this->assertSame('snapshot-merchant', $options['merchantLogin']);
		$this->assertSame('snapshot-merchant', $options['Shp_merchant_id']);
		$parts = array($options['merchantLogin'], $options['outSum'], $options['invId'], 'snapshot-pass');
		foreach (array('shp_label', 'Shp_merchant_id', 'Shp_order_id', 'Shp_result_url') as $key) {
			$parts[] = $key . '=' . $options[$key];
		}
		$this->assertSame(md5(implode(':', $parts)), $options['signature']);
	}

	public function testClassicFormEscapesAttributesAndKeepsManualAndNoscriptPaymentPaths(): void {
		$description = '"><img src=x onerror=alert(1)> + & заказ';
		$html = (new RobokassaPayAPI('merchant', 'pass-one', 'pass-two'))->createForm('100.00', 42, $description, 'false', 'all', null, 'buyer+tag@example.invalid', false, 'robokassa');
		$dom = $this->document($html);
		$this->assertCount(0, $dom->getElementsByTagName('img'));
		$this->assertCount(0, $dom->getElementsByTagName('script'));
		$fields = array();
		foreach ($dom->getElementsByTagName('input') as $input) {
			$fields[$input->getAttribute('name')] = $input->getAttribute('value');
		}
		parse_str(http_build_query($fields), $submitted);
		$this->assertSame($description, $submitted['Desc']);
		$this->assertSame('buyer+tag@example.invalid', $submitted['Email']);
		$form = $dom->getElementsByTagName('form')->item(0);
		$this->assertSame('POST', $form->getAttribute('method'));
		$this->assertSame('https://auth.robokassa.ru/Merchant/Index.aspx', $form->getAttribute('action'));
		$this->assertCount(1, $dom->getElementsByTagName('noscript'));
		$this->assertSame($form->getAttribute('id'), $dom->getElementsByTagName('button')->item(0)->getAttribute('form'));
	}

	private function document(string $html): \DOMDocument {
		$dom = new \DOMDocument();
		$dom->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>');
		return $dom;
	}

	private function scriptPayload(\DOMDocument $dom, string $call, bool $sbp = false): array {
		foreach ($dom->getElementsByTagName('script') as $script) {
			$position = strpos($script->textContent, $call);
			if ($position === false) {
				continue;
			}
			$payload = substr($script->textContent, $position + strlen($call));
			$this->assertStringEndsWith(');}});', $payload);
			$payload = substr($payload, 0, -strlen(');}});'));
			if ($sbp) {
				$payload = str_replace('function(url){ window.robokassaSbpLink = url; return url; }', '"callback"', $payload);
			}
			$result = json_decode($payload, true);
			$this->assertIsArray($result, json_last_error_msg());
			return $result;
		}
		$this->fail('payment script was not rendered');
	}
}
