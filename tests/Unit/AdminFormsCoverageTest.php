<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\AdminSettings;
use Robokassa\Payment\BackgroundJobs;
use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Payment\Settings;
use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/AdminFormFixtures.php';

class AdminFormsCoverageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array(CurrencyCatalog::LEGACY_IMPORTED_OPTION => true));
		$GLOBALS['robokassa_test_current_user_can'] = true;
		$GLOBALS['robokassa_test_settings_fields'] = array();
		$GLOBALS['robokassa_test_enqueued_scripts'] = array();
		$GLOBALS['robokassa_test_enqueued_styles'] = array();
		$GLOBALS['robokassa_test_submenus'] = array();
		$GLOBALS['robokassa_test_pages'] = array();
		$GLOBALS['robokassa_test_wc_tax_rates'] = array();
		$GLOBALS['robokassa_test_tax_class_lookups'] = array();
		unset($GLOBALS['robokassa_test_order_statuses']);
	}

	protected function tearDown(): void {
		unset($GLOBALS['robokassa_test_current_user_can'], $GLOBALS['robokassa_test_pages'], $GLOBALS['robokassa_test_wc_tax_rates'], $GLOBALS['robokassa_test_order_statuses']);
		parent::tearDown();
	}

	/** @dataProvider protectedPages */
	public function testUnauthorizedUsersCannotReadCredentialsOrRenderSettings(string $file): void {
		$this->setOptions(array('robokassa_payment_MerchantLogin' => 'private-merchant', 'robokassa_payment_shoppass1' => 'private-secret'));
		$GLOBALS['robokassa_test_current_user_can'] = false;
		$html = $this->render($file);
		$this->assertStringNotContainsString('<form', $html);
		$this->assertStringNotContainsString('private-', $html);
		$this->assertStringNotContainsString('<iframe', $html);
		$this->assertStringNotContainsString('<nav', $html);
		$this->assertSame(array(), $GLOBALS['robokassa_test_settings_fields']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function protectedPages(): array {
		return array_map(static function ($file) { return array($file); }, array('main_settings_rb.php', 'main_settings_credit.php', 'main_settings_registration.php', 'sms_settings_rb.php', 'menu_rb.php'));
	}

	public function testMainFormKeepsExactCredentialBytesAndEscapesEveryAttribute(): void {
		$secrets = array(
			'robokassa_payment_MerchantLogin' => ' merchant +&"<shop> ',
			'robokassa_payment_shoppass1' => ' pass1 " onfocus="alert(1) <& ',
			'robokassa_payment_shoppass2' => " pass2 ' \\ &+ ",
			'robokassa_payment_shoppass3' => " pass3\n<&> ",
			'robokassa_payment_testshoppass1' => ' test1 <script>alert(1)</script> ',
			'robokassa_payment_testshoppass2' => ' test2 +&" ',
			'RobokassaOrderPageTitle_robokassa' => '<img src=x onerror=alert(1)>',
			'RobokassaOrderPageDescription_robokassa' => 'описание " onclick="alert(1)',
		);
		$this->setOptions($secrets);
		$before = $GLOBALS['robokassa_test_options'];
		$html = $this->render('main_settings_rb.php');
		$xpath = $this->document($html);
		foreach ($secrets as $name => $value) {
			$input = $this->node($xpath, '//input[@name="' . $name . '"]');
			$this->assertSame($value, $input->getAttribute('value'), $name);
			$this->assertFalse($input->hasAttribute('onfocus'), $name);
			$this->assertFalse($input->hasAttribute('onclick'), $name);
		}
		$this->assertSame(0, $xpath->query('//script|//img')->length);
		$this->assertSame(Settings::MAIN_GROUP, $this->node($xpath, '//input[@name="option_page"]')->getAttribute('value'));
		$this->assertSame('update', $this->node($xpath, '//input[@name="action"]')->getAttribute('value'));
		$this->assertSame('fixture-' . Settings::MAIN_GROUP . '-options', $this->node($xpath, '//input[@name="_wpnonce"]')->getAttribute('value'));
		foreach (array('result', 'success', 'fail') as $route) {
			$this->assertStringContainsString('https://shop.example.test/?robokassa=' . $route, $xpath->document->textContent);
		}
		$this->assertSame($before, $GLOBALS['robokassa_test_options']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	/** @dataProvider mainFormModes */
	public function testMainFormReflectsPaymentFiscalAndDestinationSettings(string $country, bool $enabled): void {
		$this->setOptions(array(
			'robokassa_country_code' => $country,
			'robokassa_payment_wc_robokassa_enabled' => $enabled ? 'yes' : 'no',
			'robokassa_payment_test_onoff' => $enabled ? 'true' : 'false',
			'robokassa_iframe' => $enabled ? '1' : '0',
			'robokassa_payment_hold_onoff' => $enabled ? '1' : '0',
			'robokassa_payment_sno' => $enabled ? 'usn_income' : 'osn',
			'robokassa_payment_tax' => $country === 'KZ' ? 'vat16' : 'vat7',
			'robokassa_payment_tax_source' => $enabled ? 'product' : 'global',
			'robokassa_payment_payment_object_source' => $enabled ? 'product' : 'global',
			'robokassa_payment_paymentMethod' => 'full_payment',
			'robokassa_payment_paymentObject' => 'service',
			'robokassa_payment_paymentObject_shipping' => 'job',
			'robokassa_payment_paymentObject_fee' => $enabled ? 'payment' : 'service',
			'robokassa_payment_second_check_paymentObject' => 'commodity',
			'robokassa_payment_marking_enabled' => $enabled ? 'yes' : 'no',
			'robokassa_payment_agent_fields_enabled' => $enabled ? 'yes' : 'no',
			'robokassa_payment_order_status_after_payment' => $enabled ? 'wc-completed' : '',
			'robokassa_payment_order_status_for_second_check' => 'wc-completed',
			'robokassa_payment_SuccessURL' => $enabled ? '123' : 'wc_success',
			'robokassa_payment_FailURL' => $enabled ? 'wc_payment' : 'wc_checkout',
			'robokassa_culture' => 'en',
			'woocommerce_prices_include_tax' => $enabled ? 'yes' : 'no',
			'woocommerce_calc_taxes' => $enabled ? 'yes' : 'no',
		));
		$GLOBALS['robokassa_test_pages'] = array((object)array('ID' => 123, 'post_title' => '<custom destination>'));
		$GLOBALS['robokassa_test_wc_tax_rates'] = array('reduced' => array(1 => array('rate' => 7)), 'later' => array(2 => array('rate' => 20)));
		$html = $this->render('main_settings_rb.php');
		$xpath = $this->document($html);
		$this->assertSame($enabled, $this->node($xpath, '//input[@id="enabled_on"]')->hasAttribute('checked'));
		$this->assertSame(!$enabled, $this->node($xpath, '//input[@id="enabled_off"]')->hasAttribute('checked'));
		$this->assertSame($enabled, $this->node($xpath, '//input[@id="test_on"]')->hasAttribute('checked'));
		$this->assertSame(!$enabled, $this->node($xpath, '//input[@id="test_off"]')->hasAttribute('checked'));
		$selections = array(
			'robokassa_country_code' => $country,
			'robokassa_iframe' => $enabled ? '1' : '0',
			'robokassa_payment_hold_onoff' => $enabled ? '1' : '0',
			'robokassa_payment_sno' => $enabled ? 'usn_income' : 'osn',
			'robokassa_payment_tax' => $country === 'KZ' ? 'vat16' : 'vat7',
			'robokassa_payment_tax_source' => $enabled ? 'product' : 'global',
			'robokassa_payment_payment_object_source' => $enabled ? 'product' : 'global',
			'robokassa_payment_paymentMethod' => 'full_payment',
			'robokassa_payment_paymentObject' => 'service',
			'robokassa_payment_paymentObject_shipping' => 'job',
			'robokassa_payment_paymentObject_fee' => $enabled ? 'payment' : 'service',
			'robokassa_payment_second_check_paymentObject' => 'commodity',
			'robokassa_payment_order_status_after_payment' => $enabled ? 'wc-completed' : 'wc-processing',
			'robokassa_payment_order_status_for_second_check' => 'wc-completed',
			'robokassa_payment_SuccessURL' => $enabled ? '123' : 'wc_success',
			'robokassa_payment_FailURL' => $enabled ? 'wc_payment' : 'wc_checkout',
			'robokassa_culture' => 'en',
		);
		foreach ($selections as $name => $value) { $this->assertSelected($xpath, $name, $value); }
		foreach (array('robokassa_payment_marking_enabled', 'robokassa_payment_agent_fields_enabled') as $name) {
			$this->assertSame($enabled, $this->node($xpath, '//input[@type="checkbox"][@name="' . $name . '"]')->hasAttribute('checked'));
			$this->assertSame('no', $this->node($xpath, '//input[@type="hidden"][@name="' . $name . '"]')->getAttribute('value'));
		}
		$this->assertSame('<custom destination>', $this->node($xpath, '//select[@name="robokassa_payment_SuccessURL"]/option[@value="123"]')->textContent);
		$this->assertStringNotContainsString('<custom destination>', $html);
		$this->assertSame($enabled, strpos($html, 'Включено добавление налога') !== false);
		$this->assertSame($enabled, strpos($html, 'robokassa-tax-warning') !== false);
		$this->assertSame($enabled ? array('', 'reduced') : array(), $GLOBALS['robokassa_test_tax_class_lookups']);
	}

	public static function mainFormModes(): array {
		return array('RU enabled' => array('RU', true), 'RU disabled' => array('RU', false), 'KZ enabled' => array('KZ', true), 'KZ disabled' => array('KZ', false));
	}

	public function testUnavailableOptionalMethodsKeepTheirStoredChoiceWithoutAnEditableNamedCheckbox(): void {
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_method_credit_enabled' => 'yes',
			'robokassa_payment_method_podeli_enabled' => 'no',
			'robokassa_payment_method_mokka_enabled' => 'yes',
			'robokassa_payment_method_split_enabled' => 'no',
			CurrencyCatalog::OPTION => array('version' => 1, 'context' => hash('sha256', 'merchant|RU'), 'aliases' => array('OTP' => array('Alias' => 'OTP'), 'PODELI' => array('Alias' => 'PODELI'))),
		));
		$xpath = $this->document($this->render('main_settings_rb.php'));
		foreach (array('credit' => true, 'podeli' => false) as $id => $enabled) {
			$name = 'robokassa_payment_method_' . $id . '_enabled';
			$input = $this->node($xpath, '//input[@type="checkbox"][@name="' . $name . '"]');
			$this->assertFalse($input->hasAttribute('disabled'));
			$this->assertSame($enabled, $input->hasAttribute('checked'));
			$this->assertSame('no', $this->node($xpath, '//input[@type="hidden"][@name="' . $name . '"]')->getAttribute('value'));
		}
		foreach (array('mokka' => 'yes', 'split' => 'no') as $id => $value) {
			$name = 'robokassa_payment_method_' . $id . '_enabled';
			$this->assertSame(0, $xpath->query('//input[@type="checkbox"][@name="' . $name . '"]')->length);
			$hidden = $this->node($xpath, '//input[@type="hidden"][@name="' . $name . '"]');
			$this->assertSame($value, $hidden->getAttribute('value'));
			$this->assertSame(1, $xpath->query('ancestor::td//input[@type="checkbox"][@disabled]', $hidden)->length);
		}
		$this->setOptions(array('robokassa_country_code' => 'KZ'));
		$this->assertSame(0, $this->document($this->render('main_settings_rb.php'))->query('//input[starts-with(@name,"robokassa_payment_method_")]')->length);
	}

	public function testSubscriptionAgreementDefaultsAndCustomValuesStayEditableAndEscaped(): void {
		$xpath = $this->document($this->render('main_settings_rb.php'));
		$this->assertStringContainsString('href="%s"', $this->node($xpath, '//input[@name="robokassa_agreement_text"]')->getAttribute('value'));
		$values = array('robokassa_agreement_text' => 'Согласие "<a href="%s">%s</a>', 'robokassa_agreement_pd_link' => 'https://shop.test/pd?a="&b=1', 'robokassa_agreement_oferta_link' => 'https://shop.test/oferta?<script>');
		$this->setOptions($values);
		$xpath = $this->document($this->render('main_settings_rb.php'));
		foreach ($values as $name => $value) { $this->assertSame($value, $this->node($xpath, '//input[@name="' . $name . '"]')->getAttribute('value')); }
	}

	public function testSmsFormPreservesTemplatesAndSupportsDisablingEveryCheckbox(): void {
		$template = "Заказ {order_number}\n</textarea><script>alert(1)</script> & {fio}";
		foreach (array(true, false) as $enabled) {
			$this->setOptions(array('robokassa_payment_sms_translit' => $enabled ? 'on' : '', 'robokassa_payment_sms1_enabled' => $enabled ? 'on' : '', 'robokassa_payment_sms2_enabled' => $enabled ? 'on' : '', 'robokassa_payment_sms1_text' => $template, 'robokassa_payment_sms2_text' => '{address} & "получатель"'));
			$xpath = $this->document($this->render('sms_settings_rb.php'));
			$this->assertSame(Settings::SMS_GROUP, $this->node($xpath, '//input[@name="option_page"]')->getAttribute('value'));
			foreach (array('robokassa_payment_sms_translit', 'robokassa_payment_sms1_enabled', 'robokassa_payment_sms2_enabled') as $name) {
				$this->assertSame('', $this->node($xpath, '//input[@type="hidden"][@name="' . $name . '"]')->getAttribute('value'));
				$this->assertSame($enabled, $this->node($xpath, '//input[@type="checkbox"][@name="' . $name . '"]')->hasAttribute('checked'));
			}
			$this->assertSame($template, $this->node($xpath, '//textarea[@name="robokassa_payment_sms1_text"]')->textContent);
			$this->assertSame('{address} & "получатель"', $this->node($xpath, '//textarea[@name="robokassa_payment_sms2_text"]')->textContent);
			$this->assertSame(0, $xpath->query('//script')->length);
		}
	}

	public function testWidgetSettingsUseDedicatedGroupAndEverySavedChoice(): void {
		$this->setOptions(array('robokassa_widget_enabled' => 'true', 'robokassa_widget_component' => 'badge', 'robokassa_widget_theme' => 'dark', 'robokassa_catalog_badge_enabled' => 'true', 'robokassa_catalog_badge_size' => 's', 'robokassa_catalog_badge_theme' => 'dark', 'robokassa_graph_enabled' => 'false', 'robokassa_widget_size' => 's', 'robokassa_widget_show_logo' => 'false', 'robokassa_widget_type' => 'invalid', 'robokassa_widget_border_radius' => '12px" onfocus="alert(1)', 'robokassa_widget_has_second_line' => 'true', 'robokassa_widget_description_position' => 'right', 'robokassa_widget_color_scheme' => 'accent'));
		$xpath = $this->document($this->render('main_settings_credit.php'));
		$this->assertSame(Settings::WIDGET_GROUP, $this->node($xpath, '//input[@name="option_page"]')->getAttribute('value'));
		foreach (array('robokassa_widget_component' => 'badge', 'robokassa_widget_theme' => 'dark', 'robokassa_catalog_badge_size' => 's', 'robokassa_catalog_badge_theme' => 'dark', 'robokassa_widget_size' => 's', 'robokassa_widget_type' => '', 'robokassa_widget_description_position' => 'right', 'robokassa_widget_color_scheme' => 'accent') as $name => $value) { $this->assertSelected($xpath, $name, $value); }
		foreach (array('robokassa_widget_enabled' => 'true', 'robokassa_catalog_badge_enabled' => 'true', 'robokassa_graph_enabled' => 'false', 'robokassa_widget_show_logo' => 'false', 'robokassa_widget_has_second_line' => 'true') as $name => $value) { $this->assertSame($value, $this->node($xpath, '//input[@name="' . $name . '"][@checked]')->getAttribute('value')); }
		$radius = $this->node($xpath, '//input[@name="robokassa_widget_border_radius"]');
		$this->assertSame('12px" onfocus="alert(1)', $radius->getAttribute('value'));
		$this->assertFalse($radius->hasAttribute('onfocus'));
	}

	public function testRegistrationPayloadContainsOnlyExpectedCallbackUrlsAndPinsPostMessageOrigin(): void {
		$html = $this->render('main_settings_registration.php');
		$xpath = $this->document($html);
		$this->assertSame('https://reg2.robokassa.ru/register/wordpress', $this->node($xpath, '//iframe')->getAttribute('src'));
		$this->assertSame(1, preg_match('/const robokassaRegistrationData\s*=\s*(\{.*?\})\s*;/s', $html, $match));
		$data = json_decode($match[1], true);
		$this->assertSame(array('rk_reg' => true, 'site_url' => 'https://shop.example.test', 'result_url' => 'https://shop.example.test/?robokassa=result', 'success_url' => 'https://shop.example.test/?robokassa=success', 'fail_url' => 'https://shop.example.test/?robokassa=fail', 'callback_url' => 'https://shop.example.test/?robokassa=registration'), $data);
		$this->assertStringContainsString("postMessage(robokassaRegistrationData, 'https://reg2.robokassa.ru')", $html);
	}

	/** @dataProvider menuRequests */
	public function testMenuUsesAllowedTabsAndHidesWidgetSettingsInKazakhstan(array $request, string $country, string $expected): void {
		$_GET = $request;
		$this->setOptions(array('robokassa_country_code' => $country));
		$html = $this->render('menu_rb.php');
		$xpath = $this->document($html);
		$active = $xpath->query('//a[@aria-current="page"]');
		$this->assertSame(1, $active->length);
		parse_str(parse_url($active->item(0)->getAttribute('href'), PHP_URL_QUERY), $query);
		$this->assertSame($expected, $query['li']);
		$this->assertSame($country === 'KZ' ? 3 : 4, $xpath->query('//nav//a')->length);
		$this->assertSame(0, $xpath->query('//script')->length);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function menuRequests(): array {
		return array(
			'primary' => array(array('page' => 'robokassa_payment_main_settings_rb'), 'RU', 'main'),
			'sms' => array(array('page' => 'robokassa_payment_sms_rb'), 'RU', 'sms'),
			'widget' => array(array('page' => 'robokassa_payment_credit'), 'RU', 'credit'),
			'registration' => array(array('page' => 'robokassa_payment_registration'), 'RU', 'registration'),
			'legacy tab' => array(array('li' => 'sms'), 'RU', 'sms'),
			'unknown fallback' => array(array('li' => 'unknown'), 'RU', 'main'),
			'non scalar' => array(array('page' => array('robokassa_payment_credit'), 'li' => array('sms')), 'RU', 'main'),
			'kz main' => array(array(), 'KZ', 'main'),
			'page wins over legacy tab' => array(array('page' => 'robokassa_payment_sms_rb', 'li' => 'credit'), 'RU', 'sms'),
			'kz direct widget page' => array(array('page' => 'robokassa_payment_credit'), 'KZ', 'main'),
			'kz rejected legacy widget tab' => array(array('li' => 'credit'), 'KZ', 'main'),
		);
	}

	/** @dataProvider adminPages */
	public function testAdminAssetsHaveExpectedDependenciesAndFileVersions(string $page, ?string $specialScript): void {
		$_GET['page'] = $page;
		(new AdminSettings())->enqueueAssets();
		$scripts = $GLOBALS['robokassa_test_enqueued_scripts'];
		$styles = $GLOBALS['robokassa_test_enqueued_styles'];
		$this->assertSame(array('robokassa_payment_admin_style_menu'), array_keys($styles));
		$this->assertSame(array('jquery', 'robokassa_payment_clipboard'), $scripts['robokassa_payment_admin_config']['deps']);
		$this->assertSame((string)filemtime(dirname(__DIR__, 2) . '/assets/js/admin-config.js'), $scripts['robokassa_payment_admin_config']['version']);
		$this->assertTrue($scripts['robokassa_payment_admin_config']['inFooter']);
		$this->assertSame((string)filemtime(dirname(__DIR__, 2) . '/assets/css/admin-style.css'), $styles['robokassa_payment_admin_style_menu']['version']);
		$this->assertSame($specialScript === null ? 2 : 3, count($scripts));
		if ($specialScript !== null) { $this->assertSame(array('jquery'), $scripts[$specialScript]['deps']); }
	}

	public static function adminPages(): array {
		return array(
			array('robokassa_payment_main_settings_rb', 'robokassa_payment_admin_main_payment'),
			array('robokassa_payment_main_rb', 'robokassa_payment_admin_main_payment'),
			array('robokassa_payment_credit', 'robokassa_payment_admin_main_payment'),
			array('robokassa_payment_sms_rb', 'robokassa_payment_admin_sms_settings'),
			array('robokassa_payment_registration', null),
			array('robokassa_payment_YMLGenerator', null),
		);
	}

	public function testAdminHooksAndMenuRetainLegacyCallbacksAndCapabilities(): void {
		$previous = $GLOBALS['robokassa_test_actions'] ?? array();
		$GLOBALS['robokassa_test_actions'] = array();
		try {
			$settings = new Settings();
			$admin = new AdminSettings($settings);
			$admin->registerHooks();
			$admin->registerMenu();
			$this->assertSame(array($settings, 'register'), $GLOBALS['robokassa_test_actions']['admin_init'][0][0]);
			$this->assertSame(3, $GLOBALS['robokassa_test_actions']['updated_option'][0][1]);
			$this->assertSame(2, $GLOBALS['robokassa_test_actions']['added_option'][0][1]);
			$menus = $GLOBALS['robokassa_test_submenus'];
			$this->assertCount(6, $menus);
			$this->assertSame('woocommerce', $menus['robokassa_payment_main_settings_rb']['parent']);
			$this->assertSame('robokassa_payment_main_settings', $menus['robokassa_payment_main_rb']['callback']);
			$this->assertSame(array($admin, 'renderUnavailableYml'), $menus['robokassa_payment_YMLGenerator']['callback']);
			foreach ($menus as $menu) { $this->assertSame('manage_options', $menu['capability']); }
		} finally {
			$GLOBALS['robokassa_test_actions'] = $previous;
		}
	}

	public function testAdminNoticesAndUnavailableYmlRespectCapabilitiesAndAllowedPages(): void {
		$admin = new AdminSettings();
		$this->setOptions(array('robokassa_currency_labels_last_error' => 123));
		$_GET['page'] = 'robokassa_payment_main_rb';
		ob_start(); $admin->renderNotices(); $notice = ob_get_clean();
		$this->assertStringContainsString('Последние корректные данные сохранены', $notice);
		ob_start(); $admin->renderUnavailableYml(); $yml = ob_get_clean();
		$this->assertStringContainsString('отсутствует реализация генератора', $yml);
		$this->setOptions(array('robokassa_currency_labels_last_error' => false));
		ob_start(); $admin->renderNotices(); $this->assertSame('', ob_get_clean());
		foreach (array(array('page' => 'another_plugin'), array('page' => array('robokassa_payment_main_rb'))) as $request) {
			$_GET = $request;
			ob_start(); $admin->renderNotices(); $this->assertSame('', ob_get_clean());
			$admin->enqueueAssets();
		}
		$this->assertSame(array(), $GLOBALS['robokassa_test_enqueued_scripts']);
		$_GET['page'] = 'robokassa_payment_main_rb';
		$GLOBALS['robokassa_test_current_user_can'] = false;
		ob_start(); $admin->renderNotices(); $admin->renderUnavailableYml(); $this->assertSame('', ob_get_clean());
		$admin->enqueueAssets();
		$this->assertSame(array(), $GLOBALS['robokassa_test_enqueued_styles']);
	}

	public function testLegacyOfferPageUsesCurrentAgreementSettingsAndProtectsSecrets(): void {
		$this->setOptions(array('robokassa_agreement_text' => 'согласие %s и %s', 'robokassa_payment_shoppass1' => 'private-offer-secret'));
		$xpath = $this->document($this->render('oferta'));
		$this->assertSame('согласие %s и %s', $this->node($xpath, '//input[@name="robokassa_agreement_text"]')->getAttribute('value'));
		$this->assertSame(Settings::MAIN_GROUP, $this->node($xpath, '//input[@name="option_page"]')->getAttribute('value'));
		$this->assertSame('main', $_GET['li']);
		$GLOBALS['robokassa_test_current_user_can'] = false;
		$html = $this->render('oferta');
		$this->assertStringNotContainsString('<form', $html);
		$this->assertStringNotContainsString('private-offer-secret', $html);
		$this->assertStringContainsString('не хватает прав', $html);
	}

	/** @dataProvider settingsCallbacks */
	public function testLegacySettingsCallbacksRenderTheirOwnActiveTab(string $file, string $tab): void {
		$xpath = $this->document($this->render($file));
		$active = $this->node($xpath, '//a[@aria-current="page"]');
		parse_str(parse_url($active->getAttribute('href'), PHP_URL_QUERY), $query);
		$this->assertSame($tab, $query['li']);
		$this->assertSame($tab, $_GET['li']);
	}

	public static function settingsCallbacks(): array {
		return array(array('main_settings_rb.php', 'main'), array('sms_settings_rb.php', 'sms'), array('main_settings_registration.php', 'registration'), array('main_settings_credit.php', 'credit'));
	}

	private function render(string $file): string {
		ob_start();
		try {
			$callbacks = array('main_settings_rb.php' => 'robokassa_payment_main_settings', 'sms_settings_rb.php' => 'robokassa_payment_sms_settings', 'main_settings_registration.php' => 'robokassa_payment_reg', 'main_settings_credit.php' => 'robokassa_payment_credit', 'oferta' => 'robokassa_payment_oferta');
			if (isset($callbacks[$file])) { $callbacks[$file](); }
			else { require dirname(__DIR__, 2) . '/' . $file; }
			return ob_get_contents();
		}
		finally { ob_end_clean(); }
	}

	private function document(string $html): \DOMXPath {
		$document = new \DOMDocument('1.0', 'UTF-8');
		$previous = libxml_use_internal_errors(true);
		try { $document->loadHTML('<meta charset="utf-8">' . $html); }
		finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
		return new \DOMXPath($document);
	}

	private function node(\DOMXPath $xpath, string $expression): \DOMElement {
		$nodes = $xpath->query($expression);
		$this->assertSame(1, $nodes->length, $expression);
		return $nodes->item(0);
	}

	private function assertSelected(\DOMXPath $xpath, string $name, string $expected): void {
		$select = $this->node($xpath, '//select[@name="' . $name . '"]');
		$options = $xpath->query('option[@selected]', $select);
		$this->assertSame(1, $options->length, $name);
		$this->assertSame($expected, $options->item(0)->getAttribute('value'), $name);
	}
}
