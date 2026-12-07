<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\AgentManager;
use Robokassa\Payment\DebugLogger;
use Robokassa\Payment\MarkingManager;
use Robokassa\Payment\PaymentObjectManager;
use Robokassa\Payment\RoboDataBase;
use Robokassa\Payment\TaxManager;
use Robokassa\Tests\Support\TestCase;

class StandardsBoundaryRegressionTest extends TestCase {

	public function testMalformedProductFieldsPreserveExistingFiscalValues(): void {
		$this->setOptions(array(
			'robokassa_payment_agent_fields_enabled' => 'yes',
			MarkingManager::OPTION_ENABLED => 'yes',
			'robokassa_country_code' => 'RU',
		));
		$original = array(
			'_robokassa_agent_type' => 'attorney',
			'_robokassa_agent_supplier_name' => 'supplier',
			'_robokassa_agent_supplier_inn' => '7700000000',
			'_robokassa_agent_supplier_phones' => '+79990000000',
			'_robokassa_tax_rate' => 'vat20',
			'_robokassa_payment_object' => 'commodity',
			MarkingManager::PRODUCT_META_KEY => 'yes',
		);
		$product = new \WC_Product('item', $original);
		foreach ($original as $key => $value) {
			$_POST[$key] = array($value);
		}

		(new AgentManager())->saveProductAgentFields($product);
		(new TaxManager())->saveProductTaxField($product);
		(new PaymentObjectManager())->saveProductPaymentObjectField($product);
		(new MarkingManager())->saveProductField($product);

		foreach ($original as $key => $value) {
			$this->assertSame($value, $product->get_meta($key), $key);
		}
	}

	/** @dataProvider failedDatabaseOperations */
	public function testDatabaseFailuresNeverLogSqlOrPrivateValues(string $method): void {
		$database = new FailingStandardsWpdb();
		$database->last_error = 'private@example.invalid secret-password private-sql';
		$wrapper = new RoboDataBase($database);
		if ($method === 'query') {
			$result = $wrapper->query('DELETE FROM private_table WHERE private_token = %s', array('secret-password'));
		} elseif ($method === 'getVar') {
			$result = $wrapper->getVar('SELECT private_email FROM private_table');
		} elseif ($method === 'insert') {
			$result = $wrapper->insert('private_table', array('email' => 'private@example.invalid'));
		} else {
			$result = $wrapper->update('private_table', array('password' => 'secret-password'), array('email' => 'private@example.invalid'));
		}

		$this->assertSame($method === 'getVar' ? null : false, $result);
		$this->assertCount(1, $GLOBALS['robokassa_test_log_entries']);
		$entry = $GLOBALS['robokassa_test_log_entries'][0];
		$this->assertSame('database_operation_failed', $entry['message']);
		$this->assertSame(array('source' => 'robokassa'), $entry['context']);
		$this->assertStringNotContainsString('private', json_encode($entry));
		$this->assertStringNotContainsString('secret-password', json_encode($entry));
	}

	public static function failedDatabaseOperations(): array {
		return array(array('query'), array('getVar'), array('insert'), array('update'));
	}

	public function testLogCleanupUsesUtcEvenAfterTimezoneChanges(): void {
		$previousTimezone = date_default_timezone_get();
		$previousDatabase = $GLOBALS['wpdb'];
		$database = new CapturingStandardsWpdb();
		$GLOBALS['wpdb'] = $database;
		date_default_timezone_set('Pacific/Kiritimati');
		try {
			$before = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
			DebugLogger::clearExpiredLogs();
			$after = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
			$this->assertStringContainsString("source = 'robokassa'", $database->query);
			preg_match("/timestamp < '([^']+)'/", $database->query, $matches);
			$this->assertNotEmpty($matches);
			$this->assertGreaterThanOrEqual($before, $matches[1]);
			$this->assertLessThanOrEqual($after, $matches[1]);
		} finally {
			date_default_timezone_set($previousTimezone);
			$GLOBALS['wpdb'] = $previousDatabase;
		}
	}
}

class FailingStandardsWpdb extends \wpdb {

	public function query($sql) {
		return false;
	}

	public function get_var($sql) {
		return null;
	}

	public function insert($table, $data, $format = null) {
		return false;
	}

	public function update($table, $data, $where, $dataFormat = null, $whereFormat = null) {
		return false;
	}
}

class CapturingStandardsWpdb extends \wpdb {

	public $query = '';

	public function query($sql) {
		$this->query = $sql;
		return 0;
	}
}
