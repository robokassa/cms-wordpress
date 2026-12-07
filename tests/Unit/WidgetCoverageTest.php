<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\CurrencyCatalog;
use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/WordPressBoundaryFixtures.php';

class WidgetCoverageTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array(
			'robokassa_widget_enabled' => 'true',
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_shoppass1' => 'live secret',
			'robokassa_payment_testshoppass1' => 'test secret',
		));
	}

	protected function tearDown(): void {
		unset($GLOBALS['product']);
		parent::tearDown();
	}

	/** @dataProvider unavailableWidgets */
	public function testUnavailableWidgetsNeverExposeAPartialPaymentComponent(array $options, $price): void {
		$this->setOptions($options);
		$product = $price === null ? null : new WidgetProductFixture($price);
		$this->assertSame('', $this->output(static function () use ($product) { \robokassa_widget_render_for_product($product); }));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function unavailableWidgets(): array {
		return array(
			array(array(), null), array(array(), 0), array(array(), -1),
			array(array('robokassa_widget_enabled' => 'false'), 100),
			array(array('robokassa_country_code' => 'KZ'), 100),
			array(array('robokassa_payment_MerchantLogin' => ''), 100),
			array(array('robokassa_payment_shoppass1' => array('malformed')), 100),
			array(array('robokassa_payment_test_onoff' => 'true', 'robokassa_payment_testshoppass1' => ''), 100),
		);
	}

	/** @dataProvider paymentModes */
	public function testRenderedWidgetSignsDisplayedPriceWithTheSelectedPassword(bool $testMode, string $password): void {
		$this->setOptions(array('robokassa_payment_test_onoff' => $testMode ? 'true' : 'false'));
		$GLOBALS['product'] = new WidgetProductFixture(123.456);
		$html = $this->output('payment_product_widget');
		$nodes = $this->document($html)->query('//robokassa-widget');
		$this->assertSame(1, $nodes->length);
		$widget = $nodes->item(0);
		$this->assertSame('123.46', $widget->getAttribute('outsum'));
		$this->assertSame('merchant', $widget->getAttribute('merchantlogin'));
		$this->assertSame(md5('merchant:123.46::' . $password), $widget->getAttribute('signature'));
		$this->assertSame('https://shop.example.test/checkout/?add-to-cart=77', $widget->getAttribute('checkouturl'));
		$this->assertSame('checkout', $widget->getAttribute('mode'));
		$this->assertSame('robokassaWidgetHandleCheckout', $widget->getAttribute('oncheckout'));
		$this->assertStringNotContainsString($password, $html);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function paymentModes(): array {
		return array(array(false, 'live secret'), array(true, 'test secret'));
	}

	public function testTaxInclusiveDisplayPriceIsUsedForTheWidgetAmountAndSignature(): void {
		$GLOBALS['robokassa_test_display_prices'][77] = 120;
		$html = $this->output(static function () { \robokassa_widget_render_for_product(new WidgetProductFixture(100)); });
		$widget = $this->document($html)->query('//robokassa-widget')->item(0);
		$this->assertSame('120.00', $widget->getAttribute('outsum'));
		$this->assertSame(md5('merchant:120.00::live secret'), $widget->getAttribute('signature'));
		$this->assertNotSame(md5('merchant:100.00::live secret'), $widget->getAttribute('signature'));
	}

	public function testOptionalPresentationAttributesAreEscapedWithoutChangingTheirValues(): void {
		$radius = '12px" onclick="alert(1)';
		$this->setOptions(array('robokassa_widget_theme' => 'dark', 'robokassa_widget_show_logo' => 'false', 'robokassa_widget_type' => 'bnpl', 'robokassa_widget_border_radius' => $radius, 'robokassa_widget_has_second_line' => 'true', 'robokassa_widget_description_position' => 'right'));
		$html = $this->output(static function () { \robokassa_widget_render_for_product(new WidgetProductFixture(100)); });
		$widget = $this->document($html)->query('//robokassa-widget')->item(0);
		$this->assertSame('dark', $widget->getAttribute('theme'));
		$this->assertSame('false', $widget->getAttribute('showlogo'));
		$this->assertSame('bnpl', $widget->getAttribute('type'));
		$this->assertSame($radius, $widget->getAttribute('borderradius'));
		$this->assertSame('true', $widget->getAttribute('hassecondline'));
		$this->assertSame('right', $widget->getAttribute('descriptionposition'));
		$this->assertFalse($widget->hasAttribute('onclick'));
		$this->assertSame(0, $this->document($html)->query('//script')->length);
	}

	public function testUnknownChoicesFallBackToSupportedPresentationWithoutInventingAttributes(): void {
		$this->setOptions(array('robokassa_widget_component' => 'unknown', 'robokassa_widget_theme' => 'unknown', 'robokassa_widget_size' => 'xl', 'robokassa_widget_type' => 'unknown', 'robokassa_widget_description_position' => 'unknown', 'robokassa_widget_color_scheme' => 'unknown'));
		$settings = \robokassa_widget_get_settings();
		$this->assertSame('widget', $settings['component']);
		$this->assertSame('light', $settings['theme']);
		$this->assertSame('m', $settings['size']);
		$signature = \robokassa_widget_get_signature_data(100);
		$attributes = \robokassa_widget_prepare_attributes($settings, $signature, 'https://shop.example.test/checkout/');
		$this->assertArrayNotHasKey('showLogo', $attributes);
		$this->assertArrayNotHasKey('type', $attributes);
		$this->assertArrayNotHasKey('borderRadius', $attributes);
		$this->assertArrayNotHasKey('hasSecondLine', $attributes);
		$this->assertSame('left', $attributes['descriptionPosition']);
	}

	public function testLoopBadgeUsesCompactSizeAndUniqueIdsWithAProductSpecificClickTarget(): void {
		$this->setOptions(array('robokassa_widget_color_scheme' => 'accent'));
		$html = $this->output(static function () {
			\robokassa_widget_render_for_product(new WidgetProductFixture(100), 'badge', 'loop');
			\robokassa_widget_render_for_product(new WidgetProductFixture(100), 'badge', 'loop');
		});
		$xpath = $this->document($html);
		$badges = $xpath->query('//robokassa-badge');
		$this->assertSame(2, $badges->length);
		$ids = array();
		foreach ($badges as $badge) {
			$this->assertSame('s', $badge->getAttribute('size'));
			$this->assertSame('accent', $badge->getAttribute('colorscheme'));
			$this->assertFalse($badge->hasAttribute('checkouturl'));
			$ids[] = $badge->getAttribute('id');
			$this->assertStringContainsString("getElementById('" . $badge->getAttribute('id') . "')", $html);
		}
		$this->assertNotSame($ids[0], $ids[1]);
		$this->assertSame(2, $xpath->query('//div[contains(@class,"--loop")]')->length);
		$this->assertStringContainsString('https://shop.example.test/checkout/?add-to-cart=77', $html);
		$this->assertSame('', $this->output(static function () { \robokassa_widget_output_component('widget', array(), 77, '', array()); }));
		$this->assertSame('<robokassa-badge></robokassa-badge>', \robokassa_widget_build_tag('robokassa-badge', array('omitted' => '')));
		$this->assertSame(array('outSum' => '100.00'), \robokassa_widget_apply_badge_attributes(array('outSum' => '100.00'), array('color_scheme' => '')));
	}

	/** @dataProvider storefrontPages */
	public function testAssetsAreLoadedOnlyOnRelevantPagesAndOnlyProductPagesLoadProviderScript(string $page, bool $enabled, bool $catalog, bool $style, bool $script): void {
		$GLOBALS['robokassa_test_page_flags'][$page] = true;
		$this->setOptions(array('robokassa_widget_enabled' => $enabled ? 'true' : 'false', 'robokassa_catalog_badge_enabled' => $catalog ? 'true' : 'false'));
		\robokassa_widget_enqueue_assets();
		$this->assertSame($style, isset($GLOBALS['robokassa_test_enqueued_styles']['robokassa-widget']));
		$this->assertSame($script, isset($GLOBALS['robokassa_test_enqueued_scripts']['robokassa-badge-widget']));
		$this->assertSame($script, isset($GLOBALS['robokassa_test_enqueued_scripts']['robokassa-badge-widget-init']));
		if ($script) {
			$provider = $GLOBALS['robokassa_test_enqueued_scripts']['robokassa-badge-widget'];
			$this->assertSame('https://auth.robokassa.ru/merchant/bundle/robokassa-iframe-badge.js', $provider['src']);
			$this->assertNull($provider['version']);
			$this->assertTrue($provider['inFooter']);
			$this->assertSame(array('robokassa-badge-widget'), $GLOBALS['robokassa_test_enqueued_scripts']['robokassa-badge-widget-init']['deps']);
		}
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function storefrontPages(): array {
		return array(
			array('is_product', true, false, true, true), array('is_product', false, true, false, false),
			array('is_shop', false, true, true, false), array('is_shop', true, false, true, false),
			array('is_product_taxonomy', false, true, true, false), array('is_shop', false, false, false, false),
			array('unrelated', true, true, false, false),
		);
	}

	public function testCatalogBadgeUsesAnAvailableInstallmentMethodAndFallbackDimensions(): void {
		$catalog = new CurrencyCatalog();
		$this->setOptions(array(
			'robokassa_catalog_badge_enabled' => 'true', 'robokassa_catalog_badge_size' => 's', 'robokassa_catalog_badge_theme' => 'dark',
		));
		$GLOBALS['robokassa_test_http_callback'] = static function () {
			return array('response' => array('code' => 200), 'body' => '<Currencies><Result><Code>0</Code></Result><Groups><Currency Alias="Podeli"/></Groups></Currencies>');
		};
		$this->assertTrue($catalog->refresh());
		unset($GLOBALS['robokassa_test_http_callback']);
		$GLOBALS['robokassa_test_http_requests'] = array();
		$GLOBALS['product'] = new WidgetProductFixture(100);
		$html = $this->output('robokassa_product_loop_badge');
		$image = $this->document($html)->query('//img')->item(0);
		$this->assertNotNull($image);
		$this->assertSame('88', $image->getAttribute('width'));
		$this->assertSame('48', $image->getAttribute('height'));
		$this->assertStringContainsString('s-catalog-badge-dark.svg', $image->getAttribute('src'));
		$this->assertSame('lazy', $image->getAttribute('loading'));
		$this->assertTrue(\robokassa_catalog_badge_has_installment_method());
		$this->setOptions(array('robokassa_catalog_badge_size' => 'invalid', 'robokassa_catalog_badge_theme' => 'invalid', 'robokassa_catalog_badge_variant' => 'dark'));
		$this->assertSame(array('size' => 'xs', 'theme' => 'dark', 'file' => 'xs-catalog-badge-dark.svg', 'width' => 74, 'height' => 42), \robokassa_catalog_badge_get_settings());
		$this->setOptions(array('robokassa_catalog_badge_enabled' => 'false'));
		$this->assertSame('', $this->output('robokassa_product_loop_badge'));
		$GLOBALS['product'] = null;
		$this->assertSame('', $this->output('robokassa_product_loop_badge'));
	}

	public function testWidgetSettingsFormPreservesSelectionsAndEscapesBorderRadius(): void {
		$this->setOptions(array('robokassa_widget_enabled' => 'false', 'robokassa_widget_component' => 'badge', 'robokassa_widget_size' => 's', 'robokassa_widget_type' => 'unsupported', 'robokassa_widget_color_scheme' => 'accent', 'robokassa_widget_border_radius' => '8px" autofocus onfocus="alert(1)'));
		$html = $this->output(static function () { include dirname(__DIR__, 2) . '/templates/admin/widget-badge-menu-form.php'; });
		$xpath = $this->document($html);
		$this->assertSame('false', $xpath->query('//input[@name="robokassa_widget_enabled" and @checked]')->item(0)->getAttribute('value'));
		$this->assertSame('badge', $xpath->query('//select[@name="robokassa_widget_component"]/option[@selected]')->item(0)->getAttribute('value'));
		$this->assertSame('s', $xpath->query('//select[@name="robokassa_widget_size"]/option[@selected]')->item(0)->getAttribute('value'));
		$this->assertSame('', $xpath->query('//select[@name="robokassa_widget_type"]/option[@selected]')->item(0)->getAttribute('value'));
		$radius = $xpath->query('//input[@name="robokassa_widget_border_radius"]')->item(0);
		$this->assertSame('8px" autofocus onfocus="alert(1)', $radius->getAttribute('value'));
		$this->assertFalse($radius->hasAttribute('onfocus'));
		$this->assertFalse($radius->hasAttribute('autofocus'));
		$this->assertSame(0, $xpath->query('//script')->length);
	}

	private function output(callable $callback): string {
		ob_start();
		try { $callback(); return ob_get_contents(); } finally { ob_end_clean(); }
	}

	private function document(string $html): \DOMXPath {
		$previous = libxml_use_internal_errors(true);
		try {
			$document = new \DOMDocument();
			$document->loadHTML('<?xml encoding="UTF-8">' . $html);
			return new \DOMXPath($document);
		} finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
	}
}

class WidgetProductFixture extends \WC_Product {
	private $price;
	public function __construct($price) { parent::__construct('виджет'); $this->price = $price; }
	public function get_price() { return $this->price; }
	public function get_id() { return 77; }
}
