<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! \current_user_can( 'manage_options' ) ) {
	echo '<br /><br />
				<div class="error notice">
	                <p>У Вас не хватает прав на настройку компонента</p>
				</div>
			';
	return;
}

?>

<div class="robokassa-admin-wrapper">
	<div class="robokassa-admin-container">
		<div class="robokassa-card sms-settings">
			<h2 class="robokassa-card__title">Настройки SMS</h2>
			<p class="robokassa-card__description">Управляйте текстами и условиями отправки SMS-сообщений для
				покупателей вашего магазина.</p>
			<p class="description">Счётчик показывает приблизительную длину: метки заменяются данными конкретного заказа при отправке.</p>
			<div class="robokassa-warning">
				<p>В теле сообщения доступны следующие метки:</p>
				<ul class="robokassa-help-list">
					<li><code class="robokassa-code">{address}</code> — адрес доставки заказа.</li>
					<li><code class="robokassa-code">{fio}</code> — ФИО покупателя.</li>
					<li><code class="robokassa-code">{order_number}</code> — номер заказа.</li>
				</ul>
			</div>

			<form method="post" action="options.php">
				<?php settings_fields( \Robokassa\Payment\Settings::SMS_GROUP ); ?>

				<table class="robokassa-form-table form-table">
					<tr valign="top">
						<th scope="row">Транслитерация</th>
						<td>
							<input type="hidden" name="robokassa_payment_sms_translit" value=""/>
							<input type="checkbox" id="sms_translit"
									name="robokassa_payment_sms_translit" <?php echo get_option( 'robokassa_payment_sms_translit' ) === 'on' ? 'checked="checked"' : ''; ?>
									onchange="robokassa_payment_refresher();"><label for="sms_translit">Включить транслитерацию</label>
						</td>
					</tr>

					<tr valign="top">
						<th scope="row">Уведомление об успешной оплате</th>
						<td>
							<input type="hidden" name="robokassa_payment_sms1_enabled" value=""/>
							<input type="checkbox" id="sms1_enabled"
									name="robokassa_payment_sms1_enabled" <?php echo get_option( 'robokassa_payment_sms1_enabled' ) === 'on' ? 'checked="checked"' : ''; ?>
									onchange="robokassa_payment_refresher();"><label for="sms1_enabled">Отправлять после оплаты</label>
						</td>
					</tr>

					<tr valign="top">
						<th scope="row"><label for="sms1_text">Текст сообщения после оплаты</label></th>
						<td>
							<textarea name="robokassa_payment_sms1_text" id="sms1_text" class="custom-settings"
										onkeyup="robokassa_payment_refresher();"><?php echo esc_textarea( get_option( 'robokassa_payment_sms1_text' ) ); ?></textarea>

							<p class="description" id="sms1_translit"></p>
							<p class="description float">
								<span id="counterX1" class="text"></span>
								написано, <span id="counterY1"></span> осталось (<span id="counterZ1"></span> смс )
							</p>
						</td>
					</tr>

					<tr valign="top">
						<th scope="row">Уведомление о завершении заказа</th>
						<td>
							<input type="hidden" name="robokassa_payment_sms2_enabled" value=""/>
							<input type="checkbox" id="sms2_enabled"
									name="robokassa_payment_sms2_enabled" <?php echo get_option( 'robokassa_payment_sms2_enabled' ) === 'on' ? 'checked="checked"' : ''; ?>
									onchange="robokassa_payment_refresher();"><label for="sms2_enabled">Отправлять после завершения заказа</label>
						</td>
					</tr>

					<tr valign="top">
						<th scope="row">Текст сообщения при завершении заказа</th>
						<td>
							<textarea name="robokassa_payment_sms2_text" id="sms2_text" class="custom-settings"
										onkeyup="robokassa_payment_refresher();"><?php echo esc_textarea( get_option( 'robokassa_payment_sms2_text' ) ); ?></textarea>

							<p class="description" id="sms2_translit"></p>
							<p class="description float">
								<span id="counterX2" class="text"></span>
								написано, <span id="counterY2"></span> осталось (<span id="counterZ2"></span> смс )
							</p>
						</td>
					</tr>
				</table>

				<p class="submit">
					<input type="submit" class="button-primary" value="<?php esc_attr_e( 'Сохранить настройки', 'robokassa' ); ?>"/>
				</p>
			</form>
		</div>
	</div>
</div>
