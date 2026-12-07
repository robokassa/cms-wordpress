<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Payment\Settings;
use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/AdminFormFixtures.php';

class AdminRedesignContractTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['robokassa_test_current_user_can'] = true;
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'fixture-merchant',
			CurrencyCatalog::LEGACY_IMPORTED_OPTION => true,
			CurrencyCatalog::OPTION => array(
				'version' => 1,
				'context' => hash('sha256', 'fixture-merchant|RU'),
				'aliases' => array_fill_keys(array('OTP', 'PODELI', 'MOKKA', 'YANDEXPAYSPLIT', 'SBP'), array()),
			),
		));
	}

	public function testMainSettingsRemainOneCompleteSettingsApiForm(): void {
		$xpath = $this->document($this->render('main_settings_rb.php'));
		$form = $this->node($xpath, '//form');
		$this->assertSame('options.php', $form->getAttribute('action'));
		$this->assertSame('POST', strtoupper($form->getAttribute('method')));
		$this->assertSame(Settings::MAIN_GROUP, $this->node($xpath, '//form/input[@name="option_page"]')->getAttribute('value'));
		$this->assertSame('update', $this->node($xpath, '//form/input[@name="action"]')->getAttribute('value'));
		$this->assertSame('fixture-' . Settings::MAIN_GROUP . '-options', $this->node($xpath, '//form/input[@name="_wpnonce"]')->getAttribute('value'));
		$this->assertSame(1, $xpath->query('//form//input[@type="submit"]')->length);
		$this->assertSame(0, $xpath->query('//form//input[@type="submit"][@disabled]')->length);
		$this->assertSame(0, $xpath->query('//form//fieldset[@disabled]')->length);
		$expected = array_merge(...array_values(self::panelFields()));
		$actual = array();
		foreach ($xpath->query('//form//*[self::input or self::select or self::textarea][@name]') as $control) {
			$name = $control->getAttribute('name');
			if (!in_array($name, array('option_page', 'action', '_wpnonce'), true)) { $actual[$name] = true; }
		}
		sort($expected);
		$actual = array_keys($actual);
		sort($actual);
		$this->assertSame($expected, $actual);
	}

	public function testAllPanelsAndTheirFieldsAreAvailableBeforeJavascriptEnhancement(): void {
		$xpath = $this->document($this->render('main_settings_rb.php'));
		$this->assertSame(5, $xpath->query('//section[@data-settings-section]')->length);
		foreach (self::panelFields() as $key => $fields) {
			$panel = $this->node($xpath, '//section[@data-settings-section="' . $key . '"]');
			$this->assertSame('robokassa-' . $key, $panel->getAttribute('id'));
			$this->assertFalse($panel->hasAttribute('hidden'));
			$this->assertSame('', $panel->getAttribute('style'));
			$this->assertSame(0, $xpath->query('ancestor::*[@hidden or @disabled]', $panel)->length);
			$headingId = $panel->getAttribute('aria-labelledby');
			$this->assertNotSame('', $headingId);
			$this->assertSame(1, $xpath->query('.//h2[@id="' . $headingId . '"]', $panel)->length);
			$link = $this->node($xpath, '//nav[@aria-label="Разделы настроек"]/a[@data-section="' . $key . '"]');
			$this->assertSame('#' . $panel->getAttribute('id'), $link->getAttribute('href'));
			foreach ($fields as $name) {
				$controls = $xpath->query('.//*[@name="' . $name . '"]', $panel);
				$this->assertGreaterThan(0, $controls->length, $name);
				foreach ($controls as $control) { $this->assertFalse($control->hasAttribute('disabled'), $name); }
			}
		}
	}

	public function testLegacyControlMultiplicityAndCheckboxFallbacksArePreserved(): void {
		$xpath = $this->document($this->render('main_settings_rb.php'));
		$double = array('robokassa_payment_wc_robokassa_enabled', 'robokassa_payment_test_onoff', 'robokassa_payment_marking_enabled', 'robokassa_payment_agent_fields_enabled');
		foreach (self::optionalNames() as $name) { $double[] = $name; }
		foreach (array_merge(...array_values(self::panelFields())) as $name) {
			$this->assertSame(in_array($name, $double, true) ? 2 : 1, $xpath->query('//*[@name="' . $name . '"]')->length, $name);
		}
		foreach (array_merge(self::optionalNames(), array('robokassa_payment_marking_enabled', 'robokassa_payment_agent_fields_enabled')) as $name) {
			$this->assertSame('no', $this->node($xpath, '//input[@type="hidden"][@name="' . $name . '"]')->getAttribute('value'));
			$this->assertSame('yes', $this->node($xpath, '//input[@type="checkbox"][@name="' . $name . '"]')->getAttribute('value'));
		}
	}

	public function testUnavailableMethodsKeepTheirStoredValueWithoutAnEditableNamedCheckbox(): void {
		$this->setOptions(array(CurrencyCatalog::OPTION => array('version' => 1, 'context' => hash('sha256', 'fixture-merchant|RU'), 'aliases' => array())));
		foreach (self::optionalNames() as $index => $name) { $this->setOptions(array($name => $index % 2 === 0 ? 'yes' : 'no')); }
		$xpath = $this->document($this->render('main_settings_rb.php'));
		foreach (self::optionalNames() as $index => $name) {
			$hidden = $this->node($xpath, '//input[@type="hidden"][@name="' . $name . '"]');
			$this->assertSame($index % 2 === 0 ? 'yes' : 'no', $hidden->getAttribute('value'));
			$this->assertSame(0, $xpath->query('//input[@type="checkbox"][@name="' . $name . '"]')->length);
			$this->assertSame(1, $xpath->query('ancestor::td//input[@type="checkbox"][@disabled][not(@name)]', $hidden)->length);
		}
	}

	/** @dataProvider countryModes */
	public function testControlIdsAreUniqueAndEditableFieldsHaveAssociatedLabels(string $country, bool $available): void {
		$this->setOptions(array('robokassa_country_code' => $country));
		if (!$available) { $this->setOptions(array(CurrencyCatalog::OPTION => array())); }
		$xpath = $this->document($this->render('main_settings_rb.php'));
		$ids = array();
		foreach ($xpath->query('//*[@id]') as $element) {
			$id = $element->getAttribute('id');
			$this->assertNotSame('', $id);
			$this->assertArrayNotHasKey($id, $ids, $id);
			$ids[$id] = true;
		}
		foreach ($xpath->query('//label[@for]') as $label) {
			$this->assertSame(1, $xpath->query('//*[@id="' . $label->getAttribute('for') . '"]')->length, $label->getAttribute('for'));
		}
		foreach ($xpath->query('//form//*[self::select or self::textarea or self::input][@name][not(@type="hidden")][not(@type="submit")][not(@disabled)]') as $control) {
			$id = $control->getAttribute('id');
			$this->assertNotSame('', $id, $control->getAttribute('name'));
			$this->assertGreaterThan(0, $xpath->query('//label[@for="' . $id . '"]')->length, $id);
		}
	}

	public static function countryModes(): array {
		return array('RU available methods' => array('RU', true), 'RU unavailable methods' => array('RU', false), 'KZ' => array('KZ', false));
	}

	public function testSecretsKeepTheirExactBytesAndRemainPasswordControls(): void {
		$secrets = array(
			'robokassa_payment_shoppass1' => ' live +&"<one> ',
			'robokassa_payment_shoppass2' => " live \\ ' two ",
			'robokassa_payment_shoppass3' => " third\n<&> ",
			'robokassa_payment_testshoppass1' => ' test " onfocus="alert(1) ',
			'robokassa_payment_testshoppass2' => ' test <script>alert(1)</script> ',
		);
		$this->setOptions($secrets);
		$before = $GLOBALS['robokassa_test_options'];
		$xpath = $this->document($this->render('main_settings_rb.php'));
		foreach ($secrets as $name => $value) {
			$control = $this->node($xpath, '//form//input[@name="' . $name . '"]');
			$this->assertSame('password', $control->getAttribute('type'));
			$this->assertSame($value, $control->getAttribute('value'));
			$this->assertFalse($control->hasAttribute('disabled'));
			$this->assertFalse($control->hasAttribute('onfocus'));
		}
		$this->assertSame(0, $xpath->query('//script')->length);
		$this->assertSame($before, $GLOBALS['robokassa_test_options']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public function testCallbackUrlsRemainReadOnlyAndCopyButtonsCannotSubmitTheFormWithoutJavascript(): void {
		$xpath = $this->document($this->render('main_settings_rb.php'));
		foreach (array('ResultURL' => 'result', 'SuccessURL' => 'success', 'FailURL' => 'fail') as $id => $route) {
			$code = $this->node($xpath, '//code[@id="' . $id . '"]');
			$this->assertSame('https://shop.example.test/?robokassa=' . $route, trim($code->textContent));
			$this->assertFalse($code->hasAttribute('contenteditable'));
			$this->assertSame(0, $xpath->query('//input[@id="' . $id . '"]')->length);
			$button = $this->node($xpath, '//button[@data-clipboard-target="#' . $id . '"]');
			$this->assertSame('button', $button->getAttribute('type'));
		}
	}

	/** @dataProvider savedModes */
	public function testHeaderDescribesOnlySavedSettingsAndNeverClaimsAConfirmedConnection(string $enabled, $testMode, string $paymentLabel, string $modeLabel): void {
		$this->setOptions(array('robokassa_payment_wc_robokassa_enabled' => $enabled, 'robokassa_payment_test_onoff' => $testMode, 'robokassa_payment_MerchantLogin' => '', 'robokassa_payment_shoppass1' => '', 'robokassa_payment_shoppass2' => ''));
		$xpath = $this->document($this->render('menu_rb.php'));
		$status = $this->node($xpath, '//*[@aria-label="Сохранённые настройки"]');
		$this->assertSame(2, $xpath->query('./span', $status)->length);
		$this->assertStringContainsString($paymentLabel, $status->textContent);
		$this->assertStringContainsString($modeLabel, $status->textContent);
		$this->assertSame(0, preg_match('/подключ[её]н|проверен/iu', $status->textContent));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function savedModes(): array {
		return array(
			array('yes', 'true', 'Платежи включены', 'Тестовый режим'), array('yes', 'false', 'Платежи включены', 'Рабочий режим'),
			array('yes', true, 'Платежи включены', 'Тестовый режим'), array('yes', '1', 'Платежи включены', 'Тестовый режим'),
			array('no', 'true', 'Платежи выключены', 'Тестовый режим'), array('no', 'false', 'Платежи выключены', 'Рабочий режим'),
		);
	}

	private static function optionalNames(): array {
		return array('robokassa_payment_method_credit_enabled', 'robokassa_payment_method_podeli_enabled', 'robokassa_payment_method_mokka_enabled', 'robokassa_payment_method_split_enabled', 'robokassa_payment_method_sbp_enabled');
	}

	private static function panelFields(): array {
		return array(
			'connection' => array('robokassa_payment_wc_robokassa_enabled', 'robokassa_country_code', 'robokassa_payment_MerchantLogin', 'robokassa_payment_shoppass1', 'robokassa_payment_shoppass2', 'robokassa_payment_shoppass3', 'robokassa_payment_test_onoff', 'robokassa_payment_testshoppass1', 'robokassa_payment_testshoppass2'),
			'methods' => array_merge(array('RobokassaOrderPageTitle_robokassa', 'RobokassaOrderPageDescription_robokassa', 'robokassa_culture', 'robokassa_iframe'), self::optionalNames()),
			'receipts' => array('robokassa_payment_sno', 'robokassa_payment_paymentMethod', 'robokassa_payment_paymentObject', 'robokassa_payment_payment_object_source', 'robokassa_payment_second_check_paymentObject', 'robokassa_payment_marking_enabled', 'robokassa_payment_paymentObject_shipping', 'robokassa_payment_paymentObject_fee', 'robokassa_payment_tax_source', 'robokassa_payment_tax', 'robokassa_payment_agent_fields_enabled', 'robokassa_payment_order_status_for_second_check'),
			'subscriptions' => array('robokassa_agreement_text', 'robokassa_agreement_pd_link', 'robokassa_agreement_oferta_link'),
			'advanced' => array('robokassa_payment_order_status_after_payment', 'robokassa_payment_hold_onoff', 'robokassa_payment_SuccessURL', 'robokassa_payment_FailURL'),
		);
	}

	private function render(string $file): string {
		ob_start();
		try { include dirname(__DIR__, 2) . '/' . $file; return ob_get_contents(); }
		finally { ob_end_clean(); }
	}

	private function document(string $html): \DOMXPath {
		$previous = libxml_use_internal_errors(true);
		try { $document = new \DOMDocument(); $document->loadHTML('<meta charset="UTF-8">' . $html); return new \DOMXPath($document); }
		finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
	}

	private function node(\DOMXPath $xpath, string $expression): \DOMElement {
		$nodes = $xpath->query($expression);
		$this->assertSame(1, $nodes->length, $expression);
		return $nodes->item(0);
	}
}
