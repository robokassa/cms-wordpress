<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! \current_user_can( 'manage_options' ) ) {
	return;
}

$country_code = get_option( 'robokassa_country_code', 'RU' );

$page_tabs = array(
	'robokassa_payment_main_settings_rb' => 'main',
	'robokassa_payment_main_rb'          => 'main',
	'robokassa_payment_sms_rb'           => 'sms',
	'robokassa_payment_credit'           => 'credit',
	'robokassa_payment_registration'     => 'registration',
);
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- разрешённые параметры определяют только отображаемую вкладку без изменения данных
$page_slug   = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
$current_tab = $page_tabs[ $page_slug ] ?? 'main';

if ( ! isset( $page_tabs[ $page_slug ] ) && isset( $_GET['li'] ) && is_string( $_GET['li'] ) ) {
	$current_tab = sanitize_key( wp_unslash( (string) $_GET['li'] ) );
}

$menu_items = array(
	'main'         => array(
		'label'       => 'Основные настройки',
		'description' => 'API-ключи и параметры подключения магазина.',
		'page'        => 'robokassa_payment_main_rb',
	),
	'credit'       => array(
		'label'       => 'Виджет и бейдж',
		'description' => 'Внешний вид и сценарии работы витринных элементов.',
		'page'        => 'robokassa_payment_credit',
	),
	'sms'          => array(
		'label'       => 'SMS-уведомления',
		'description' => 'Сценарии и шаблоны SMS для клиентов.',
		'page'        => 'robokassa_payment_sms_rb',
	),
	'registration' => array(
		'label'       => 'Регистрация Robokassa',
		'description' => 'Быстрый старт и заявка на подключение сервиса.',
		'page'        => 'robokassa_payment_registration',
	),
);

if ( $country_code === 'KZ' ) {
	unset( $menu_items['credit'] );
}

if ( ! isset( $menu_items[ $current_tab ] ) ) {
	$page_tabs   = array(
		'robokassa_payment_main_settings_rb' => 'main',
		'robokassa_payment_main_rb'          => 'main',
		'robokassa_payment_sms_rb'           => 'sms',
		'robokassa_payment_credit'           => 'credit',
		'robokassa_payment_registration'     => 'registration',
	);
	$page_slug   = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	$current_tab = $page_tabs[ $page_slug ] ?? 'main';
}

$current_tab = isset( $menu_items[ $current_tab ] ) ? $current_tab : 'main';

// phpcs:enable WordPress.Security.NonceVerification.Recommended
$base_url        = admin_url( 'admin.php' );
$admin_test_mode = ( new \Robokassa\Payment\Settings() )->isTest();

?>

<div class="robokassa-admin-wrapper robokassa-admin-top">
	<div class="robokassa-admin-container">
		<header class="robokassa-admin-header">
			<div class="robokassa-brand"><span class="robokassa-wordmark">robokassa</span><span class="robokassa-edition">WooCommerce <span class="robokassa-version"><?php echo esc_html( ROBOKASSA_VERSION ); ?></span></span></div>
			<a class="robokassa-docs-link" href="https://docs.robokassa.ru/ru/quick-start" target="_blank" rel="noopener noreferrer">Документация <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
		</header>
		<div class="robokassa-page-heading"><div><h1 class="robokassa-admin-header__title">Настройки платежей</h1><p class="robokassa-admin-header__subtitle">Подключение магазина, способы оплаты и чеки.</p></div>
			<div class="robokassa-status-list" aria-label="Сохранённые настройки">
				<span class="robokassa-status <?php echo get_option( 'robokassa_payment_wc_robokassa_enabled', 'no' ) === 'yes' ? 'robokassa-status--enabled' : ''; ?>"><?php echo esc_html( get_option( 'robokassa_payment_wc_robokassa_enabled', 'no' ) === 'yes' ? 'Платежи включены' : 'Платежи выключены' ); ?></span>
				<span class="robokassa-status <?php echo $admin_test_mode ? 'robokassa-status--test' : ''; ?>"><?php echo esc_html( $admin_test_mode ? 'Тестовый режим' : 'Рабочий режим' ); ?></span>
			</div>
		</div>
		<nav aria-label="Разделы Robokassa"><ul class="robokassa-admin-nav">
			<?php
			foreach ( $menu_items as $menu_tab => $item ) :
				$is_active = $current_tab === $menu_tab;
				$menu_link = add_query_arg(
					array(
						'page' => $item['page'],
						'li'   => $menu_tab,
					),
					$base_url
				);
				?>
				<li><a href="<?php echo esc_url( $menu_link ); ?>" class="robokassa-admin-nav__item<?php echo $is_active ? ' robokassa-admin-nav__item--active' : ''; ?>" <?php echo $is_active ? 'aria-current="page"' : ''; ?>><span class="robokassa-admin-nav__label"><?php echo esc_html( $item['label'] ); ?></span><span class="robokassa-admin-nav__text"><?php echo esc_html( $item['description'] ); ?></span></a></li>
			<?php endforeach; ?>
		</ul></nav>
	</div>
</div>
