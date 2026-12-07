<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\Settings;
use Robokassa\Tests\Support\TestCase;

class SettingsTest extends TestCase
{
	/** @dataProvider flags */
	public function testReadsLegacyFlagsWithoutChangingStoredEncoding($value, $expected): void
	{
		$this->setOptions(array('robokassa_payment_test_onoff' => $value));
		$this->assertSame($expected, (new Settings())->isTest());
		$this->assertSame($value, get_option('robokassa_payment_test_onoff'));
	}

	public static function flags(): array
	{
		return array_map(function ($value) {
			return array($value, in_array($value, array(true, 1, '1', 'yes', 'true', 'on'), true));
		}, array(true, false, 1, 0, '1', '0', 'yes', 'no', 'true', 'false', 'on', '', 'unknown', null));
	}

	public function testSelectsCredentialsByExplicitModeWithoutChangingCurrentSettings(): void
	{
		$this->setOptions(array(
			'robokassa_payment_MerchantLogin' => 'merchant',
			'robokassa_payment_shoppass1' => 'live1',
			'robokassa_payment_shoppass2' => 'live2',
			'robokassa_payment_shoppass3' => 'live3',
			'robokassa_payment_testshoppass1' => 'test1',
			'robokassa_payment_testshoppass2' => 'test2',
			'robokassa_payment_test_onoff' => 'true',
		));
		$settings = new Settings();
		$this->assertSame(array('login' => 'merchant', 'pass1' => 'test1', 'pass2' => 'test2', 'pass3' => ''), $settings->credentials());
		$this->assertSame(array('login' => 'merchant', 'pass1' => 'live1', 'pass2' => 'live2', 'pass3' => 'live3'), $settings->credentials(false));
		$this->assertSame($settings->credentials(), $settings->credentials(true));
		$this->assertTrue($settings->isTest());
	}

	public function testPasswordSanitizerPreservesEveryMeaningfulCharacter(): void
	{
		$password = " secret:<>&\"'\\%:+ ";
		$this->assertSame($password, (new Settings())->sanitize('robokassa_payment_shoppass1', $password));
	}

	public function testCorruptStoredCredentialsAreNotConvertedToArrayStrings(): void
	{
		$this->setOptions(array('robokassa_payment_MerchantLogin' => array('unexpected'), 'robokassa_payment_shoppass1' => new \stdClass()));
		$this->assertSame('', (new Settings())->credentials(false)['login']);
		$this->assertSame('', (new Settings())->credentials(false)['pass1']);
	}

	/** @dataProvider invalidSettings */
	public function testRejectsInvalidValuesAndPreservesPreviousSetting($key, $previous, $invalid): void
	{
		$this->setOptions(array($key => $previous));
		$this->assertSame($previous, (new Settings())->sanitize($key, $invalid));
	}

	public static function invalidSettings(): array
	{
		return array(
			array('robokassa_country_code', 'RU', 'US'),
			array('robokassa_payment_test_onoff', 'false', 'yes'),
			array('robokassa_payment_marking_enabled', 'yes', array('no')),
			array('robokassa_payment_shoppass1', 'secret', "broken\0secret"),
			array('robokassa_patyment_markup', '3', '-1'),
			array('robokassa_patyment_markup', '3', 'Infinity'),
			array('robokassa_widget_border_radius', '12px', 'url(javascript:alert(1))'),
			array('robokassa_payment_SuccessURL', 'wc_success', 'https://outside.example/'),
			array('robokassa_payment_order_status_after_payment', 'wc-processing', 'processing<script>'),
		);
	}

	public function testMissingFieldsRetainHiddenAndDisabledSettings(): void
	{
		$this->setOptions(array('robokassa_payment_sms1_text' => 'old text', 'RobokassaOrderPageTitle_robokassa_sbp' => 'СБП'));
		$settings = new Settings();
		$this->assertSame('old text', $settings->sanitize('robokassa_payment_sms1_text', null));
		$this->assertSame('СБП', $settings->sanitize('RobokassaOrderPageTitle_robokassa_sbp', null));
	}

	public function testFeePaymentObjectHasAnIndependentDefaultAndRejectsUnsupportedChoices(): void {
		$settings = new Settings();
		$this->assertSame('service', $settings->get('robokassa_payment_paymentObject_fee'));
		$this->assertSame('payment', $settings->sanitize('robokassa_payment_paymentObject_fee', 'payment'));
		$this->setOptions(array('robokassa_payment_paymentObject_fee' => 'commodity'));
		$this->assertSame('commodity', $settings->sanitize('robokassa_payment_paymentObject_fee', 'unknown'));
		$this->assertSame('commodity', $settings->sanitize('robokassa_payment_paymentObject_fee', ''));
		$this->assertSame('commodity', $settings->sanitize('robokassa_payment_paymentObject_fee', null));
	}

	public function testSchemaKeepsPublicKeysAndStorageConventions(): void
	{
		$schema = (new Settings())->schema();
		$this->assertArrayHasKey('robokassa_patyment_markup', $schema);
		$this->assertSame(array('yes', 'no'), $schema['robokassa_payment_marking_enabled']['choices']);
		$this->assertSame(array('true', 'false'), $schema['robokassa_payment_test_onoff']['choices']);
		$this->assertSame(array('0', '1'), $schema['robokassa_payment_hold_onoff']['choices']);
		$this->assertSame(array('', 'on'), $schema['robokassa_payment_sms1_enabled']['choices']);
		$this->assertSame(Settings::SMS_GROUP, $schema['robokassa_payment_sms1_text']['group']);
		$this->assertSame(Settings::WIDGET_GROUP, $schema['robokassa_catalog_badge_enabled']['group']);
	}

	public function testSavingExplicitCheckboxOffDoesNotRetainPreviousOn(): void
	{
		$this->setOptions(array('robokassa_payment_sms1_enabled' => 'on'));
		$this->assertSame('', (new Settings())->sanitize('robokassa_payment_sms1_enabled', ''));
	}

	public function testRegistersSeparateSettingsGroupsWithPrivateCredentialsAndValidation(): void
	{
		$settings = new Settings();
		$settings->register();
		$registered = $GLOBALS['robokassa_test_registered_settings'];
		$this->assertArrayHasKey(Settings::MAIN_GROUP, $registered);
		$this->assertArrayHasKey(Settings::SMS_GROUP, $registered);
		$this->assertArrayHasKey(Settings::WIDGET_GROUP, $registered);
		$password = $registered[Settings::MAIN_GROUP]['robokassa_payment_shoppass1'];
		$this->assertFalse($password['show_in_rest']);
		$this->assertSame('a<&b', call_user_func($password['sanitize_callback'], 'a<&b'));
		$testMode = $registered[Settings::MAIN_GROUP]['robokassa_payment_test_onoff'];
		$this->assertSame('false', call_user_func($testMode['sanitize_callback'], 'yes'));
	}

	public function testInvalidAgreementFormatCannotIntroduceUnexpectedSprintfDirectives(): void
	{
		$this->setOptions(array('robokassa_agreement_text' => 'old agreement'));
		$this->assertSame('old agreement', (new Settings())->sanitize('robokassa_agreement_text', '%s %s %s'));
		$this->assertSame('old agreement', (new Settings())->sanitize('robokassa_agreement_text', '%d'));
	}
}
