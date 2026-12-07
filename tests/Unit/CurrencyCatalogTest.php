<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Payment\Settings;
use Robokassa\Tests\Support\TestCase;

class CurrencyCatalogTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant'));
	}

	private function xml($currencies = '<Currency Alias="Podeli" MinValue="100" MaxValue="50000"/>'): string
	{
		return '<Currencies xmlns="http://merchant.roboxchange.com/WebService/"><Result><Code>0</Code></Result><Groups><Group><Items>' . $currencies . '</Items></Group></Groups></Currencies>';
	}

	private function respond($body, $code = 200): void
	{
		$GLOBALS['robokassa_test_http_callback'] = function () use ($body, $code) {
			return array('response' => array('code' => $code), 'body' => $body);
		};
	}

	public function testRefreshUsesWordPressHttpAndStoresMerchantScopedCatalog(): void
	{
		$this->respond($this->xml());
		$catalog = new CurrencyCatalog();
		$this->assertTrue($catalog->refresh());
		$this->assertSame(array('PODELI' => array('Alias' => 'PODELI', 'MinValue' => '100', 'MaxValue' => '50000')), $catalog->read());
		$this->assertStringContainsString('MerchantLogin=merchant', $GLOBALS['robokassa_test_http_requests'][0]['url']);
		$this->assertSame('GET', $GLOBALS['robokassa_test_http_requests'][0]['method']);
		$this->assertSame(0, $GLOBALS['robokassa_test_http_requests'][0]['args']['redirection']);
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'other-merchant'));
		$this->assertSame(array(), $catalog->read());
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'merchant', 'robokassa_country_code' => 'KZ'));
		$this->assertSame(array(), $catalog->read());
	}

	/** @dataProvider badResponses */
	public function testFailedRefreshRetainsLastKnownGoodCatalog($body, $code): void
	{
		$catalog = new CurrencyCatalog();
		$this->respond($this->xml());
		$this->assertTrue($catalog->refresh());
		$before = get_option(CurrencyCatalog::OPTION);
		$this->respond($body, $code);
		$this->assertFalse($catalog->refresh());
		$this->assertSame($before, get_option(CurrencyCatalog::OPTION));
		$this->assertNotEmpty($catalog->read());
		$this->assertGreaterThan(0, get_option('robokassa_currency_labels_last_error'));
	}

	public static function badResponses(): array
	{
		return array(
			'HTTP error' => array('<Currencies/>', 500),
			'redirect' => array('<Currencies/>', 302),
			'invalid XML' => array('not xml', 200),
			'API rejection' => array('<Currencies><Result><Code>1</Code></Result><Groups/></Currencies>', 200),
			'no result' => array('<Currencies><Groups/></Currencies>', 200),
			'no groups' => array('<Currencies><Result><Code>0</Code></Result></Currencies>', 200),
			'bad limit' => array('<Currencies><Result><Code>0</Code></Result><Groups><Currency Alias="SBP" MinValue="invalid"/></Groups></Currencies>', 200),
			'no alias' => array('<Currencies><Result><Code>0</Code></Result><Groups><Currency/></Groups></Currencies>', 200),
			'document type' => array('<!DOCTYPE Currencies SYSTEM "file:///etc/passwd"><Currencies/>', 200),
		);
	}

	public function testNetworkFailureDoesNotEraseData(): void
	{
		$catalog = new CurrencyCatalog();
		$this->respond($this->xml());
		$this->assertTrue($catalog->refresh());
		$before = $catalog->read();
		$GLOBALS['robokassa_test_http_callback'] = function () { return new \WP_Error('timeout', 'timeout'); };
		$this->assertFalse($catalog->refresh());
		$this->assertSame($before, $catalog->read());
	}

	public function testExplicitSuccessfulEmptyCatalogIsAccepted(): void
	{
		$this->respond($this->xml(''));
		$catalog = new CurrencyCatalog();
		$this->assertTrue($catalog->refresh());
		$this->assertSame(array(), $catalog->read());
		$this->assertFalse(get_option('robokassa_currency_labels_last_error'));
	}

	public function testMerchantChangeDuringRequestDoesNotBindOldResponseToNewMerchant(): void
	{
		$xml = $this->xml();
		$GLOBALS['robokassa_test_http_callback'] = function () use ($xml) {
			update_option('robokassa_payment_MerchantLogin', 'other-merchant');
			return array('response' => array('code' => 200), 'body' => $xml);
		};
		$this->assertFalse((new CurrencyCatalog())->refresh());
		$this->assertFalse(get_option(CurrencyCatalog::OPTION));
	}

	public function testLegacyImportIsReadOnlyAndDoesNotRunAgainAfterMerchantChange(): void
	{
		$path = tempnam(sys_get_temp_dir(), 'robokassa-catalog-');
		$data = json_encode(array('SBP' => array('Alias' => 'SBP', 'MinValue' => '1')));
		file_put_contents($path, $data);
		try {
			$catalog = new CurrencyCatalog(new Settings(), $path);
			$this->assertSame(array('SBP' => array('Alias' => 'SBP', 'MinValue' => '1')), $catalog->read());
			$this->assertSame($data, file_get_contents($path));
			$this->assertTrue(get_option(CurrencyCatalog::LEGACY_IMPORTED_OPTION));
			$this->setOptions(array('robokassa_payment_MerchantLogin' => 'other'));
			$this->assertSame(array(), $catalog->read());
		} finally {
			unlink($path);
		}
	}
}
