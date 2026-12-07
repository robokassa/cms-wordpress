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

?>

<div class="robokassa-admin-wrapper">
	<div class="robokassa-admin-container">
		<div class="robokassa-card robokassa-card--compact">
			<h2 class="robokassa-card__title">Регистрация в сервисе Robokassa</h2>
			<p class="robokassa-card__description">Отправьте заявку на подключение Robokassa прямо из админ-панели и начните принимать платежи без лишних шагов.</p>
			<div class="robokassa-frame-wrapper">
				<iframe onload="robokassaRegistrationInit();" id="robokassa-registration-frame" src="https://reg2.robokassa.ru/register/wordpress" title="Регистрация Robokassa" height="1000"></iframe>
			</div>
		</div>
	</div>
</div>

<script>
	const robokassaRegistrationData =
	<?php
	echo wp_json_encode(
		array(
			'rk_reg'       => true,
			'site_url'     => Util::siteUrl(),
			'result_url'   => Util::siteUrl( '/?robokassa=result' ),
			'success_url'  => Util::siteUrl( '/?robokassa=success' ),
			'fail_url'     => Util::siteUrl( '/?robokassa=fail' ),
			'callback_url' => Util::siteUrl( '/?robokassa=registration' ),
		),
		JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
	);
	?>
	;

	function robokassaRegistrationInit() {
		const frame = document.getElementById('robokassa-registration-frame');
		if (!frame) {
			return;
		}
		frame.contentWindow.postMessage(robokassaRegistrationData, 'https://reg2.robokassa.ru');
	}
</script>
