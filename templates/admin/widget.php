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
		<div class="robokassa-card">
			<h2 class="robokassa-card__title">Виджет и бейдж Robokassa</h2>
			<p class="robokassa-card__description">Настройте внешний вид и сценарии отображения фирменных компонентов Robokassa на витрине магазина.</p>

			<form action="options.php" method="POST">
				<?php settings_fields( \Robokassa\Payment\Settings::WIDGET_GROUP ); ?>

				<?php require __DIR__ . '/widget-badge-menu-form.php'; ?>

				<p class="submit">
					<input type="submit" class="button-primary" value="<?php esc_attr_e( 'Сохранить настройки', 'robokassa' ); ?>"/>
				</p>
			</form>
		</div>
	</div>
</div>
