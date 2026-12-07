<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__, 2) . '/includes/labels-generator.php';

class LegacyCatalogAliasContractTest extends TestCase {

	/** @dataProvider xmlCollectionShapes */
	public function testLegacyListAdapterKeepsSingletonAndRepeatedXmlElements($value, array $expected): void {
		$this->assertSame($expected, \robokassa_labels_wrap_list($value));
	}

	public static function xmlCollectionShapes(): array {
		return array(
			'absent' => array(null, array()),
			'empty' => array(array(), array()),
			'scalar' => array('entry', array('entry')),
			'single xml node' => array(array('@attributes' => array('Alias' => 'SBP')), array(array('@attributes' => array('Alias' => 'SBP')))),
			'multiple nodes' => array(array(array('Alias' => 'SBP'), array('Alias' => 'OTP')), array(array('Alias' => 'SBP'), array('Alias' => 'OTP'))),
		);
	}

	public function testLegacyAliasCollectorNormalizesAndSortsWithoutLosingLimitsFromRepeatedEntries(): void {
		$xmlShape = array('Groups' => array('Group' => array(
			array('Items' => array('Currency' => array(
				array('@attributes' => array('Alias' => ' sbp ', 'MinValue' => '10.50', 'MaxValue' => '100.00')),
				'not a currency',
				array('@attributes' => 'not attributes'),
				array('@attributes' => array('Alias' => ' ')),
				array('@attributes' => array('Alias' => 'SBP', 'MinValue' => '', 'MaxValue' => '200.00')),
			))),
			'not a group',
			array('Items' => array('Currency' => array('@attributes' => array('Alias' => 'otp', 'MinValue' => '1000')))),
		)));
		$this->assertSame(array(
			'OTP' => array('Alias' => 'OTP', 'MinValue' => '1000'),
			'SBP' => array('Alias' => 'SBP', 'MinValue' => '10.50', 'MaxValue' => '200.00'),
		), \robokassa_labels_collect_aliases(json_decode(json_encode($xmlShape))));
		$this->assertSame(array(), \robokassa_labels_collect_aliases(null));
		$this->assertSame(array(), \robokassa_labels_collect_aliases('invalid response'));
		$this->assertSame(array(), \robokassa_labels_collect_aliases(array()));
	}

	public function testLegacyCatalogHelpersCanBeLoadedAgainWithoutReplacingTheirContracts(): void {
		$input = array('Groups' => array('Group' => array('Items' => array('Currency' => array('@attributes' => array('Alias' => 'SBP'))))));
		$before = \robokassa_labels_collect_aliases($input);
		require dirname(__DIR__, 2) . '/includes/labels-generator.php';
		require dirname(__DIR__, 2) . '/includes/labels-generator.php';
		$this->assertSame(array('SBP' => array('Alias' => 'SBP')), $before);
		$this->assertSame($before, \robokassa_labels_collect_aliases($input));
		$this->assertSame(array('value'), \robokassa_labels_wrap_list('value'));
	}

	public function testLegacyRefreshReturnsFailureAndSafeDiagnosticWhenMerchantIsMissing(): void {
		ob_start();
		try {
			$result = \robokassa_update_currency_labels(true);
			$output = ob_get_contents();
		} finally { ob_end_clean(); }
		$this->assertFalse($result);
		$this->assertStringContainsString('не удалось обновить способы оплаты', $output);
		$this->assertGreaterThan(0, get_option('robokassa_currency_labels_last_error'));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testLegacyRefreshUsesTheValidatedCatalogAndRetainsItsBooleanContract(): void {
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant'));
		$GLOBALS['robokassa_test_http_callback'] = static function ($method, $url, $args) {
			return array('response' => array('code' => 200), 'body' => '<Result><Code>0</Code><Groups><Group><Items><Currency Alias="SBP" MinValue="10.00" MaxValue="1000.00"/></Items></Group></Groups></Result>');
		};
		$this->assertTrue(\robokassa_update_currency_labels());
		$this->assertSame(array('SBP' => array('Alias' => 'SBP', 'MinValue' => '10.00', 'MaxValue' => '1000.00')), (new CurrencyCatalog())->read());
		$this->assertCount(1, $GLOBALS['robokassa_test_http_requests']);
		$this->assertSame('GET', $GLOBALS['robokassa_test_http_requests'][0]['method']);
		$this->assertSame(false, get_option('robokassa_currency_labels_last_error'));
	}
}
