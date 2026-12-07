<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Robokassa\Payment\Util;

if ( ! \current_user_can( 'manage_options' ) ) {

	echo '<br /><br />
				<div class="error notice">
							<p>У Вас не хватает прав на настройку компонента</p>
				</div>
			';
	return;
}

$country_code = get_option( 'robokassa_country_code', 'RU' );
$woocommercePricesIncludeTax = false;

if ( function_exists( 'wc_prices_include_tax' ) ) {
	$woocommercePricesIncludeTax = wc_prices_include_tax();
} else {
	$woocommercePricesIncludeTax = get_option( 'woocommerce_prices_include_tax' ) === 'yes';
}
?>

<div class="robokassa-admin-wrapper robokassa-settings-main">
<div class="robokassa-admin-container">
<?php if ( $woocommercePricesIncludeTax ) : ?>
<div class="notice notice-error robokassa-notice-top"><p>Включено добавление налога в цену WooCommerce. Указывайте цены без налога и настраивайте ставки в плагине Robokassa.</p></div><?php endif; ?>
<form action="options.php" method="POST" class="robokassa-settings-form">
<?php settings_fields( \Robokassa\Payment\Settings::MAIN_GROUP ); ?>
<div class="robokassa-settings-layout">
<nav class="robokassa-section-nav" aria-label="Разделы настроек">
<a href="#robokassa-connection" data-section="connection"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span>Подключение</a>
<a href="#robokassa-methods" data-section="methods"><span class="dashicons dashicons-money-alt" aria-hidden="true"></span>Способы оплаты</a>
<a href="#robokassa-receipts" data-section="receipts"><span class="dashicons dashicons-media-text" aria-hidden="true"></span>Чеки и налоги</a>
<a href="#robokassa-subscriptions" data-section="subscriptions"><span class="dashicons dashicons-update" aria-hidden="true"></span>Подписки</a>
<a href="#robokassa-advanced" data-section="advanced"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>Дополнительно</a>
</nav><div class="robokassa-settings-panels">
<section id="robokassa-connection" class="robokassa-settings-panel robokassa-card" data-settings-section="connection" aria-labelledby="robokassa-connection-title">
<header class="robokassa-panel-heading"><h2 id="robokassa-connection-title" class="robokassa-card__title">Подключение магазина</h2><p class="robokassa-card__description">Реквизиты магазина и режим работы платежей. Пароли можно посмотреть в личном кабинете Robokassa.</p></header>
<table class="robokassa-form-table form-table">
<tr valign="top">
								<th scope="row">Приём платежей</th>
								<td>
									<input type="radio" id="enabled_on" name="robokassa_payment_wc_robokassa_enabled"
											value="yes"
										<?php echo get_option( 'robokassa_payment_wc_robokassa_enabled' ) === 'yes' ? 'checked="checked"' : ''; ?>>
									<label for="enabled_on">Включить</label>

									<input type="radio" id="enabled_off" name="robokassa_payment_wc_robokassa_enabled"
											value="no"
										<?php echo get_option( 'robokassa_payment_wc_robokassa_enabled' ) === 'no' ? 'checked="checked"' : ''; ?>>
									<label for="enabled_off">Отключить</label>
								</td>
							</tr>
<tr valign="top">
								<th scope="row"><label for="robokassa_country_code">Страна магазина</label></th>
								<td>
									<select id="robokassa_country_code" name="robokassa_country_code">
										<option value="RU" <?php echo( ( get_option( 'robokassa_country_code' ) === 'RU' ) ? ' selected' : '' ); ?>>
											Россия
										</option>
										<option value="KZ" <?php echo( ( get_option( 'robokassa_country_code' ) === 'KZ' ) ? ' selected' : '' ); ?>>
											Казахстан
										</option>
									</select>
								</td>
							</tr>
<tr valign="top">
								<th scope="row"><label for="robokassa_payment_MerchantLogin">Идентификатор магазина</label></th>
								<td><input type="text" id="robokassa_payment_MerchantLogin" name="robokassa_payment_MerchantLogin" value="<?php echo esc_attr( get_option( 'robokassa_payment_MerchantLogin' ) ); ?>"/></td>
							</tr>
<tr valign="top">
								<th scope="row"><label for="robokassa_payment_shoppass1">Пароль магазина #1</label></th>
								<td><input type="password" id="robokassa_payment_shoppass1" name="robokassa_payment_shoppass1" value="<?php echo esc_attr( get_option( 'robokassa_payment_shoppass1' ) ); ?>"/></td>
							</tr>
<tr valign="top">
								<th scope="row"><label for="robokassa_payment_shoppass2">Пароль магазина #2</label></th>
								<td><input type="password" id="robokassa_payment_shoppass2" name="robokassa_payment_shoppass2" value="<?php echo esc_attr( get_option( 'robokassa_payment_shoppass2' ) ); ?>"/></td>
			</tr>
<tr valign="top">
				<th scope="row"><label for="robokassa_payment_shoppass3">Пароль магазина #3</label></th>
				<td>
					<input type="password" id="robokassa_payment_shoppass3" name="robokassa_payment_shoppass3" value="<?php echo esc_attr( get_option( 'robokassa_payment_shoppass3' ) ); ?>"/>
					<br/><span class="text-description">Используется только для возвратов. Сгенерируйте Password3 в личном кабинете Robokassa.</span>
				</td>
			</tr>
</table>
<p class="robokassa-inline-note" data-country-change-note hidden>После смены страны сохраните настройки. Параметры чеков обновятся после перезагрузки страницы.</p>
<h3 class="robokassa-section-title">Тестовое соединение</h3>
<p class="robokassa-text-note">Для тестовых платежей используйте отдельные пароли из личного кабинета Robokassa.</p>
<table class="robokassa-form-table form-table">
								<tr valign="top">
									<th scope="row">Тестовый режим</th>
									<td>
										<input type="radio" id="test_on" name="robokassa_payment_test_onoff"
												value="true"
											<?php echo ( new \Robokassa\Payment\Settings() )->isTest() ? 'checked="checked"' : ''; ?>>
										<label for="test_on">Включить</label>

										<input type="radio" id="test_off" name="robokassa_payment_test_onoff"
												value="false"
											<?php echo ! ( new \Robokassa\Payment\Settings() )->isTest() ? 'checked="checked"' : ''; ?>>
										<label for="test_off">Отключить</label>
									</td>
								</tr>

								<tr valign="top">
									<th scope="row"><label for="robokassa_payment_testshoppass1">Тестовый пароль магазина #1</label></th>
									<td><input type="password" id="robokassa_payment_testshoppass1" name="robokassa_payment_testshoppass1"
												value="<?php echo esc_attr( get_option( 'robokassa_payment_testshoppass1' ) ); ?>"/>
									</td>
								</tr>

								<tr valign="top">
									<th scope="row"><label for="robokassa_payment_testshoppass2">Тестовый пароль магазина #2</label></th>
									<td><input type="password" id="robokassa_payment_testshoppass2" name="robokassa_payment_testshoppass2"
												value="<?php echo esc_attr( get_option( 'robokassa_payment_testshoppass2' ) ); ?>"/>
									</td>
								</tr>
							</table><details class="robokassa-details"><summary>Адреса уведомлений и инструкция по подключению</summary><div class="robokassa-details__body">
					<ol class="robokassa-info-list">
						<li>Введите данные API в разделе «Основные настройки».</li>
						<li>В личном кабинете Robokassa укажите следующие URL-адреса для уведомлений:</li>
					</ol>
					<table class="robokassa-form-table robokassa-info-table">
						<tr>
							<th scope="row">ResultURL</th>
							<td>
								<code id="ResultURL"
										class="robokassa-code"><?php echo esc_html( Util::siteUrl( '/?robokassa=result' ) ); ?></code>
							</td>
							<td>
								<button type="button" class="robokassa-button-primary btn btn-default btn-clipboard btn-main"
										data-clipboard-target="#ResultURL" onclick="event.preventDefault();">
									Скопировать
								</button>
							</td>
						</tr>
						<tr>
							<th scope="row">SuccessURL</th>
							<td>
								<code id="SuccessURL"
										class="robokassa-code"><?php echo esc_html( Util::siteUrl( '/?robokassa=success' ) ); ?></code>
							</td>
							<td>
								<button type="button" class="robokassa-button-primary btn btn-default btn-clipboard btn-main"
										data-clipboard-target="#SuccessURL" onclick="event.preventDefault();">
									Скопировать
								</button>
							</td>
						</tr>
						<tr>
							<th scope="row">FailURL</th>
							<td>
								<code id="FailURL"
										class="robokassa-code"><?php echo esc_html( Util::siteUrl( '/?robokassa=fail' ) ); ?></code>
							</td>
							<td>
								<button type="button" class="robokassa-button-primary btn btn-default btn-clipboard btn-main"
										data-clipboard-target="#FailURL" onclick="event.preventDefault();">
									Скопировать
								</button>
							</td>
						</tr>
					</table>
					<p class="robokassa-text-note">Метод отсылки данных — <code class="robokassa-code">POST</code></p>
					<p class="robokassa-text-note">Алгоритм расчёта хеша — <code class="robokassa-code">MD5</code></p>
					<p class="robokassa-text-note">После этого заполните логин и пароли магазина в полях ниже.</p>
				</div></details>
</section><section id="robokassa-methods" class="robokassa-settings-panel robokassa-card" data-settings-section="methods" aria-labelledby="robokassa-methods-title">
<header class="robokassa-panel-heading"><h2 id="robokassa-methods-title" class="robokassa-card__title">Способы оплаты</h2><p class="robokassa-card__description">Настройте отображение Robokassa на странице оформления заказа и выберите дополнительные способы оплаты.</p></header>
<table class="robokassa-form-table form-table">
<tr valign="top">
								<th scope="row"><label for="RobokassaOrderPageTitle_robokassa">Название способа оплаты</label></th>
								<td>
									<input type="text" placeholder="Например: Оплата через Robokassa" id="RobokassaOrderPageTitle_robokassa" name="RobokassaOrderPageTitle_robokassa"
											value="<?php echo esc_attr( get_option( 'RobokassaOrderPageTitle_robokassa' ) ); ?>"/>
								</td>
							</tr>
<tr valign="top">
								<th scope="row"><label for="RobokassaOrderPageDescription_robokassa">Описание для покупателя</label></th>
								<td>
									<input type="text" id="RobokassaOrderPageDescription_robokassa" name="RobokassaOrderPageDescription_robokassa"
											value="<?php echo esc_attr( get_option( 'RobokassaOrderPageDescription_robokassa' ) ); ?>"/>
								</td>
							</tr>
<tr valign="top">
								<th scope="row"><label for="robokassa_culture">Язык платёжной страницы</label></th>
								<td>
									<select id="robokassa_culture" name="robokassa_culture">
										<?php foreach ( \Robokassa\Payment\Helper::$culture as $culture ) : ?>
											<option
											<?php
											if ( (string) get_option( 'robokassa_culture' ) === $culture['code'] ) :
												?>
												selected="selected"<?php endif; ?>
													value="<?php echo esc_attr( $culture['code'] ); ?>"><?php echo esc_html( $culture['title'] ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
<tr valign="top">
								<th scope="row"><label for="robokassa_iframe">Оплата во встроенном окне</label></th>
								<td>
									<select id="robokassa_iframe" name="robokassa_iframe">
										<?php if ( ( new \Robokassa\Payment\Settings() )->flag( 'robokassa_iframe' ) ) { ?>
											<option selected="selected" value="1">Включено</option>
											<option value="0">Отключено</option>
										<?php } else { ?>
											<option value="1">Включено</option>
											<option selected="selected" value="0">Отключено</option>
										<?php } ?>
									</select><br/>
									<span class="text-description">При включенном iframe доступно меньше способов оплаты, чем на стандартной платежной странице.<span>
								</td>
							</tr>
</table>
<?php $optional_methods = ( $country_code === 'KZ' ) ? array() : robokassa_get_optional_payment_methods_config(); ?>

						<?php if ( ! empty( $optional_methods ) ) : ?>
							<div class="robokassa-optional-methods">
								<h2 class="robokassa-card__title">Дополнительные способы оплаты</h2>
								<p class="robokassa-text-note">Выберите партнёрские решения Robokassa, которые нужно
									показывать клиентам при оформлении заказа.</p>

								<div class="spoiler_body">
									<table class="robokassa-form-table form-table">
										<?php
										foreach ( $optional_methods as $config ) :
											$option_name  = $config['option'];
											$field_id     = $option_name . '_field';
											$is_available = robokassa_is_optional_method_available( $config );
											$is_enabled   = robokassa_is_optional_method_enabled( $config );
											$hidden_value = $is_available ? 'no' : ( $is_enabled ? 'yes' : 'no' );
											?>
											<tr valign="top">
												<th scope="row"><label for="<?php echo esc_attr( $field_id ); ?>">
													<?php echo esc_html( $config['title'] ); ?>
													<?php if ( ! $is_available ) : ?>
														<br/>
														<span class="text-description">Способ оплаты недоступен для магазина.</span>
													<?php endif; ?>
												</label></th>
												<td>
													<input type="hidden" name="<?php echo esc_attr( $option_name ); ?>"
															value="<?php echo esc_attr( $hidden_value ); ?>"/>

													<?php if ( $is_available ) : ?>
														<label for="<?php echo esc_attr( $field_id ); ?>">
															<input type="checkbox"
																	id="<?php echo esc_attr( $field_id ); ?>"
																	name="<?php echo esc_attr( $option_name ); ?>"
																	value="yes" <?php checked( $is_enabled ); ?>/>
															<span>Отображать способ оплаты</span>
														</label>
													<?php else : ?>
														<label>
															<input type="checkbox" id="<?php echo esc_attr( $field_id ); ?>" <?php checked( $is_enabled ); ?>
																	disabled="disabled"/>
															<span>Отображать способ оплаты</span>
														</label>
													<?php endif; ?>
												</td>
											</tr>
										<?php endforeach; ?>
									</table>
								</div>
							</div>
						<?php endif; ?>


</section><section id="robokassa-receipts" class="robokassa-settings-panel robokassa-card" data-settings-section="receipts" aria-labelledby="robokassa-receipts-title">
<header class="robokassa-panel-heading"><h2 id="robokassa-receipts-title" class="robokassa-card__title">Чеки и налоги</h2><p class="robokassa-card__description">Параметры чеков, налоговые ставки и данные товаров для фискализации.</p></header>
<table class="robokassa-form-table form-table">
								<tr valign="top" id="sno">
									<th scope="row"><label for="sno_select">Система налогообложения</label></th>
									<td>
										<select id="sno_select" name="robokassa_payment_sno" onchange="spoleer();">
											<option value="fckoff" <?php echo( ( get_option( 'robokassa_payment_sno' ) === 'fckoff' ) ? ' selected' : '' ); ?>>
												Не передавать
											</option>
											<option value="osn" <?php echo( ( get_option( 'robokassa_payment_sno' ) === 'osn' ) ? ' selected' : '' ); ?>>
												Общая СН
											</option>
											<option value="usn_income"
											<?php
											echo( ( get_option( 'robokassa_payment_sno' ) === 'usn_income' ) ? ' selected'
												: '' );
											?>
												>Упрощенная СН (доходы)
											</option>
											<option value="usn_income_outcome"
											<?php
											echo( ( get_option( 'robokassa_payment_sno' ) === 'usn_income_outcome' )
												? ' selected' : '' );
											?>
												>Упрощенная СН (доходы минус расходы)
											</option>
											<option value="envd" <?php echo( ( get_option( 'robokassa_payment_sno' ) === 'envd' ) ? ' selected' : '' ); ?>>
												Единый налог на вмененный доход
											</option>
											<option value="esn" <?php echo( ( get_option( 'robokassa_payment_sno' ) === 'esn' ) ? ' selected' : '' ); ?>>
												Единый сельскохозяйственный налог
											</option>
											<option value="patent" <?php echo( ( get_option( 'robokassa_payment_sno' ) === 'patent' ) ? ' selected' : '' ); ?>>
												Патентная СН
											</option>
										</select>
									</td>
								</tr>

								<tr valign="top" id="payment_method">
									<th scope="row"><label for="payment_method_select">Способ расчёта</label></th>
									<td>
										<select id="payment_method_select" name="robokassa_payment_paymentMethod"
												onchange="spoleer();">
											<option value="">Не выбрано</option>
											<?php foreach ( \Robokassa\Payment\Helper::$paymentMethods as $paymentMethod ) : ?>
												<option
												<?php
												if ( \get_option( 'robokassa_payment_paymentMethod' ) === $paymentMethod['code'] ) :
													?>
													selected="selected"<?php endif; ?>
														value="<?php echo esc_attr( $paymentMethod['code'] ); ?>"><?php echo esc_html( $paymentMethod['title'] ); ?></option>
											<?php endforeach; ?>
										</select>
									</td>
								</tr>
								<tr valign="top" id="payment_object">
									<th scope="row"><label for="payment_object_select">Предмет расчёта: товары и услуги</label></th>
									<td>
										<select id="payment_object_select" name="robokassa_payment_paymentObject"
												onchange="spoleer();">
											<option value="">Не выбрано</option>
											<?php foreach ( \Robokassa\Payment\Helper::$paymentObjects as $paymentObject ) : ?>
												<option <?php if ( \get_option( 'robokassa_payment_paymentObject' ) === $paymentObject['code'] ) : ?>
														selected="selected"
														<?php endif; ?>value="<?php echo esc_attr( $paymentObject['code'] ); ?>"><?php echo esc_html( $paymentObject['title'] ); ?></option>
											<?php endforeach; ?>
										</select>
									</td>
								</tr>
								<tr valign="top" id="payment_object_source">
									<th scope="row"><label for="payment_object_source_select">Источник предмета расчёта для товаров/услуг</label></th>
									<td>
										<?php $payment_object_source = get_option( 'robokassa_payment_payment_object_source', 'global' ); ?>
										<select id="payment_object_source_select" name="robokassa_payment_payment_object_source"
												onchange="spoleer();">
											<option value="global" <?php selected( $payment_object_source, 'global' ); ?>>
												Использовать предмет расчёта из настроек плагина
											</option>
											<option value="product" <?php selected( $payment_object_source, 'product' ); ?>>
												Использовать предмет расчёта из карточки товара (при наличии)
											</option>
										</select>
										<br/>
										<span class="text-description">Если в карточке товара значение не задано, используется предмет расчёта из настроек плагина.</span>
									</td>
								</tr>
								<tr valign="top" id="payment_object_second_receipt">
									<th scope="row"><label for="payment_object_second_receipt_select">Предмет расчёта: второй чек</label></th>
									<td>
										<select id="payment_object_second_receipt_select"
												name="robokassa_payment_second_check_paymentObject"
												onchange="spoleer();">
											<option value="">Не выбрано</option>
											<?php foreach ( \Robokassa\Payment\Helper::$paymentObjects as $paymentObject ) : ?>
												<option <?php if ( \get_option( 'robokassa_payment_second_check_paymentObject' ) === $paymentObject['code'] ) : ?>
														selected="selected"
														<?php endif; ?>value="<?php echo esc_attr( $paymentObject['code'] ); ?>"><?php echo esc_html( $paymentObject['title'] ); ?></option>
											<?php endforeach; ?>
										</select>
										<br/>
										<span class="text-description">Если параметр не выбран, используется значение из поля «Предмет расчёта: товары и услуги».</span>
									</td>
								</tr>
								<tr valign="top" id="robokassa_marking_settings">
									<th scope="row"><label for="robokassa_payment_marking_enabled">Маркировка товаров во втором чеке</label></th>
									<td>
										<input type="hidden" name="robokassa_payment_marking_enabled" value="no"/>
										<label for="robokassa_payment_marking_enabled">
											<input type="checkbox" id="robokassa_payment_marking_enabled"
													name="robokassa_payment_marking_enabled" value="yes"
												<?php checked( get_option( 'robokassa_payment_marking_enabled', 'no' ), 'yes' ); ?>/>
											Передавать коды маркировки при формировании второго чека
										</label>
										<p class="description">После включения отметьте маркируемые товары в их карточках и отсканируйте коды в заказе до перевода в статус второго чека.</p>
									</td>
								</tr>

								<tr valign="top" id="payment_object_shipping">
									<th scope="row"><label for="payment_object_shipping_select">Предмет расчёта: доставка</label></th>
									<td>
										<select id="payment_object_shipping_select"
												name="robokassa_payment_paymentObject_shipping"
												onchange="spoleer();">
											<option value="">Не выбрано</option>
											<?php foreach ( \Robokassa\Payment\Helper::$paymentObjects as $paymentObject ) : ?>
												<option <?php if ( \get_option( 'robokassa_payment_paymentObject_shipping' ) === $paymentObject['code'] ) : ?>
														selected="selected"
														<?php endif; ?>value="<?php echo esc_attr( $paymentObject['code'] ); ?>"><?php echo esc_html( $paymentObject['title'] ); ?></option>
											<?php endforeach; ?>
										</select>
									</td>
								</tr>
								<tr valign="top">
									<th scope="row"><label for="payment_object_fee_select">Предмет расчёта: дополнительные сборы</label></th>
									<td>
										<select id="payment_object_fee_select" name="robokassa_payment_paymentObject_fee">
											<?php foreach ( \Robokassa\Payment\Helper::$paymentObjects as $paymentObject ) : ?>
												<option value="<?php echo esc_attr( $paymentObject['code'] ); ?>" <?php selected( get_option( 'robokassa_payment_paymentObject_fee', 'service' ), $paymentObject['code'] ); ?>><?php echo esc_html( $paymentObject['title'] ); ?></option>
											<?php endforeach; ?>
										</select>
										<p class="description">Для комиссий и других доплат. Выберите значение, соответствующее назначению сбора.</p>
									</td>
								</tr>
								<?php
								$woocommerceTaxRates     = array();
								$woocommerceTaxesEnabled = function_exists( 'wc_tax_enabled' ) && wc_tax_enabled();

								if ( $woocommerceTaxesEnabled && class_exists( 'WC_Tax' ) ) {
									$taxClasses = array_merge( array( '' ), WC_Tax::get_tax_class_slugs() );

									foreach ( $taxClasses as $taxClass ) {
										$woocommerceTaxRates = WC_Tax::get_rates( $taxClass );

										if ( ! empty( $woocommerceTaxRates ) ) {
											break;
										}
									}
								}

								if ( $woocommerceTaxesEnabled && ! empty( $woocommerceTaxRates ) ) :
									?>
									<tr>
										<td colspan="2">
											<div class="notice notice-error robokassa-tax-warning">
												<p>
													В WooCommerce включены налоговые ставки.
													В России встроенные налоги WooCommerce не используются — при их
													включении фискализация по 54-ФЗ будет некорректной.
													Отключите налоги в разделе <strong>WooCommerce → Настройки → Общие →
														«Включить налоги и расчёт ставок»</strong>.
													Используйте ставки НДС только в настройках Robokassa и не применяйте
													налоговые классы WooCommerce.
												</p>
											</div>
										</td>
									</tr>
								<?php endif; ?>

								<tr valign="top" id="tax_source">
									<th scope="row"><label for="tax_source_select">Источник налоговой ставки</label></th>
									<td>
										<?php $tax_source = get_option( 'robokassa_payment_tax_source', 'global' ); ?>
										<select id="tax_source_select" name="robokassa_payment_tax_source"
												onchange="spoleer();">
											<option value="global" <?php selected( $tax_source, 'global' ); ?>>
												Использовать ставку из настроек плагина
											</option>
											<option value="product" <?php selected( $tax_source, 'product' ); ?>>
												Использовать ставку из карточки товара (при наличии)
											</option>
										</select>
										<br/>
										<span class="text-description">При выборе варианта с карточкой товара ставка из настроек плагина будет использоваться как значение по умолчанию.</span>
									</td>
								</tr>
								<tr valign="top" id="tax">
									<th scope="row"><label for="tax_select">Налоговая ставка</label></th>
									<td>
										<?php
										$tax_manager  = robokassa_payment_get_tax_manager();
										$selected_tax = $tax_manager->normalizeTaxCodeForCountry(
											(string) get_option( 'robokassa_payment_tax', 'none' ),
											$country_code
										);
										?>
										<select id="tax_select" name="robokassa_payment_tax" onchange="spoleer();">
											<?php foreach ( $tax_manager->getTaxLabels( $country_code ) as $tax_code => $tax_label ) : ?>
												<option value="<?php echo esc_attr( $tax_code ); ?>" <?php selected( $selected_tax, $tax_code ); ?>>
													<?php echo esc_html( $tax_label ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</td>
								</tr>
							<tr valign="top" id="robokassa_agent_settings" onchange="spoleer();">
										<th scope="row"><label for="robokassa_agent_fields_enabled">Агентские товары</label></th>
										<td>
											<?php $agent_enabled = get_option( 'robokassa_payment_agent_fields_enabled', 'no' ); ?>
											<input type="hidden" name="robokassa_payment_agent_fields_enabled"
													value="no"/>
											<label for="robokassa_agent_fields_enabled">
												<input type="checkbox" id="robokassa_agent_fields_enabled"
														name="robokassa_payment_agent_fields_enabled"
														value="yes" <?php checked( $agent_enabled, 'yes' ); ?> />
												Продаёте ли вы агентский товар?
											</label>
											<p class="description">
											<?php
											printf(
												wp_kses(
													/* translators: %s: адрес страницы сервиса робокасса онлайн */
													__( 'Для передачи данных в чек используйте арендованную <a href="%s" target="_blank" rel="noopener noreferrer">Робокасса Онлайн</a>. С решением «Робочеки» агентский признак не будет передан в чек.', 'robokassa' ),
													array(
														'a' => array(
															'href' => array(),
															'target' => array(),
															'rel'  => array(),
														),
													)
												),
												'https://robokassa.com/online-check/robokassa-online/'
											);
											?>
											</p>
											<p class="description"><?php esc_html_e( 'После включения в карточке товара появится блок «Агентский товар Robokassa». Заполните тип агента, наименование, ИНН и телефоны, чтобы данные попали в чек.', 'robokassa' ); ?></p>
										</td>
									</tr>
<tr valign="top" id="second_receipt_status_row">
										<th scope="row"><label for="robokassa_payment_order_status_for_second_check">Статус для отправки второго чека</label></th>
										<td>
											<select id="robokassa_payment_order_status_for_second_check" name="robokassa_payment_order_status_for_second_check">
												<?php
												$selected = get_option( 'robokassa_payment_order_status_for_second_check' );
												$statuses = wc_get_order_statuses();
												foreach ( $statuses as $order_status_key => $label ) {
													echo '<option value="' . esc_attr( $order_status_key ) . '" ' . selected( $selected, $order_status_key, false ) . '>' . esc_html( $label ) . '</option>';
												}
												?>
											</select><br/>
											<span class="text-description">Автоматическая отправка второго чека запускается при переходе заказа в этот статус.</span>
										</td>
									</tr>
</table>
</section><section id="robokassa-subscriptions" class="robokassa-settings-panel robokassa-card" data-settings-section="subscriptions" aria-labelledby="robokassa-subscriptions-title">
<header class="robokassa-panel-heading"><h2 id="robokassa-subscriptions-title" class="robokassa-card__title">Подписки</h2><p class="robokassa-card__description">Согласие покупателя на регулярные списания и ссылки на документы магазина.</p></header>
<?php if ( function_exists( 'wcs_order_contains_subscription' ) ) : ?>
<table class="robokassa-form-table form-table">
									<tr valign="top">
										<th scope="row"><label for="robokassa_agreement_text">Текст согласия с правилами на списания по подписке</label></th>
										<td>
											<input type="text" id="robokassa_agreement_text" name="robokassa_agreement_text"
													value="<?php echo esc_attr( get_option( 'robokassa_agreement_text' ) ?: 'Я даю согласие на регулярные списания, на <a href="%s">обработку персональных данных</a> и принимаю условия <a href="%s">публичной оферты</a>.' ); ?>"/>
										</td>
									</tr>
									<tr valign="top">
										<th scope="row"><label for="robokassa_agreement_pd_link">Ссылка на согласие на обработку ПД</label></th>
										<td>
											<input type="text" id="robokassa_agreement_pd_link" name="robokassa_agreement_pd_link"
													value="<?php echo esc_attr( get_option( 'robokassa_agreement_pd_link' ) ); ?>"/>
										</td>
									</tr>
									<tr valign="top">
										<th scope="row"><label for="robokassa_agreement_oferta_link">Ссылка на оферту</label></th>
										<td>
											<input type="text" id="robokassa_agreement_oferta_link" name="robokassa_agreement_oferta_link"
													value="<?php echo esc_attr( get_option( 'robokassa_agreement_oferta_link' ) ); ?>"/>
										</td>
									</tr>
								</table>
<?php else : ?>
<div class="robokassa-empty-state"><h3>Подключите плагин подписок</h3><p>Настройки согласия появятся после активации WooCommerce Subscriptions или Flexible Subscriptions.</p></div><?php endif; ?>
<p class="robokassa-inline-note">Расписание продлений задаётся в плагине подписок. Для автоматических списаний услуга рекуррентных платежей должна быть подключена в Robokassa.</p>
</section><section id="robokassa-advanced" class="robokassa-settings-panel robokassa-card" data-settings-section="advanced" aria-labelledby="robokassa-advanced-title">
<header class="robokassa-panel-heading"><h2 id="robokassa-advanced-title" class="robokassa-card__title">Дополнительные настройки</h2><p class="robokassa-card__description">Статусы заказа, отложенные платежи и страницы возврата покупателя.</p></header>
<table class="robokassa-form-table form-table">
<tr valign="top">
										<th scope="row"><label for="robokassa_payment_order_status_after_payment">Статус заказа после оплаты</label></th>
										<td>
											<select id="robokassa_payment_order_status_after_payment" name="robokassa_payment_order_status_after_payment">
												<?php
												$selected = get_option( 'robokassa_payment_order_status_after_payment' );
												if ( empty( $selected ) ) {
													$selected = 'wc-processing';
												}
												$statuses = wc_get_order_statuses();
												foreach ( $statuses as $order_status_key => $label ) {
													echo '<option value="' . esc_attr( $order_status_key ) . '" ' . selected( $selected, $order_status_key, false ) . '>' . esc_html( $label ) . '</option>';
												}
												?>
											</select>
											<br/>
											<span class="text-description">Этот статус будет присвоен заказу после успешной оплаты через Робокассу. Применяется только для обычных платежей (не отложенных).</span>
										</td>
									</tr>
<tr valign="top" id="robokassa_hold_settings">
										<th scope="row"><label for="robokassa_payment_hold_onoff">Отложенные платежи</label></th>
										<td>
											<select id="robokassa_payment_hold_onoff" name="robokassa_payment_hold_onoff">
												<?php if ( ( new \Robokassa\Payment\Settings() )->flag( 'robokassa_payment_hold_onoff' ) ) { ?>
													<option selected="selected" value="1">Включено</option>
													<option value="0">Отключено</option>
												<?php } else { ?>
													<option value="1">Включено</option>
													<option selected="selected" value="0">Отключено</option>
												<?php } ?>
											</select><br/>
											<span class="text-description">Данная <a
														href="https://docs.robokassa.ru/holding/">услуга</a> доступна только по предварительному согласованию.<span><br/>
											<span class="text-description">Функционал доступен только при использовании банковских карт.<span><br/>
											<span class="text-description"><a
														href="https://docs.robokassa.ru/media/guides/hold_woocommerce.pdf">Инструкция по настройке</a></span>
										</td>
									</tr>
<tr valign="top">
										<th scope="row"><label for="robokassa-success-destination">Страница успеха платежа</label></th>
										<td>
											<select id="robokassa-success-destination" name="robokassa_payment_SuccessURL">
												<option value="wc_success"
												<?php
												echo( ( get_option( 'robokassa_payment_SuccessURL' ) === 'wc_success' )
													? ' selected' : '' );
												?>
													>Страница "Заказ принят" от WooCommerce
												</option>
												<option value="wc_checkout"
												<?php
												echo( ( get_option( 'robokassa_payment_SuccessURL' ) === 'wc_checkout' )
													? ' selected' : '' );
												?>
													>Страница оформления заказа от WooCommerce
												</option>
												<?php
												if ( get_pages() ) {
													foreach ( get_pages() as $destination_page ) {

														echo '<option value="' . absint( $destination_page->ID ) . '" ' . selected( $destination_page->ID, get_option( 'robokassa_payment_SuccessURL' ), false ) . '>' . esc_html( $destination_page->post_title ) . '</option>';
													}
												}
												?>
											</select><br/>
											<span class="text-description">Эту страницу увидит покупатель, когда оплатит заказ<span>
										</td>
									</tr>
<tr valign="top">
										<th scope="row"><label for="robokassa-fail-destination">Страница отказа</label></th>
										<td>
											<select id="robokassa-fail-destination" name="robokassa_payment_FailURL">
												<option value="wc_checkout"
												<?php
												echo( ( get_option( 'robokassa_payment_FailURL' ) === 'wc_checkout' )
													? ' selected' : '' );
												?>
													>Страница оформления заказа от WooCommerce
												</option>
												<option value="wc_payment"
												<?php
												echo( ( get_option( 'robokassa_payment_FailURL' ) === 'wc_payment' ) ? ' selected'
													: '' );
												?>
													>Страница оплаты заказа от WooCommerce
												</option>
												<?php
												$destination_pages = get_pages();
												if ( $destination_pages ) {
													foreach ( $destination_pages as $destination_page ) {

														echo '<option value="' . absint( $destination_page->ID ) . '" ' . selected( $destination_page->ID, get_option( 'robokassa_payment_FailURL' ), false ) . '>' . esc_html( $destination_page->post_title ) . '</option>';
													}
												}
												?>
											</select><br/>
											<span class="text-description">Эту страницу увидит покупатель, если что-то пойдет не так: например, если ему не хватит денег на карте<span>
										</td>
									</tr>
</table>
</section>
</div>
</div>
<div class="robokassa-save-bar"><span class="robokassa-save-state" aria-live="polite">Изменений нет</span><p class="submit"><input type="submit" class="robokassa-button-primary" value="Сохранить настройки"/></p></div>
</form>
</div>
</div>
