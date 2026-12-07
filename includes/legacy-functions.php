<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Robokassa\Payment\RoboDataBase;
use Robokassa\Payment\RobokassaPayAPI;
use Robokassa\Payment\RobokassaSms;
use Robokassa\Payment\Util;
use Robokassa\Payment\AgentManager;
use Robokassa\Payment\MarkingManager;
use Robokassa\Payment\PaymentObjectManager;
use Robokassa\Payment\TaxManager;
use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;

if ( ! function_exists( 'robokassa_chosen_payment_method' ) ) {
	/**
	 * Добавляет наценку для выбранных методов Robokassa.
	 *
	 * @param WC_Cart $cart
	 * @return void
	 */
	function robokassa_chosen_payment_method( WC_Cart $cart ) {
		( new \Robokassa\Payment\Checkout() )->addFees( $cart );
	}
}

function refresh_payment_methods() {
	wp_enqueue_script( 'robokassa-checkout' );
}

function robokassa_enqueue_frontend_assets() {
	if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
		return;
	}
	wp_enqueue_script( 'robokassa-checkout', plugins_url( 'assets/js/robokassa-checkout.js', ROBOKASSA_PLUGIN_FILE ), array( 'jquery' ), filemtime( ROBOKASSA_PLUGIN_DIR . '/assets/js/robokassa-checkout.js' ), true );
	wp_localize_script( 'robokassa-checkout', 'robokassaCheckoutMethods', ( new \Robokassa\Payment\PaymentMethodRegistry() )->all() );

	$stylePath       = plugin_dir_path( ROBOKASSA_PLUGIN_FILE ) . 'assets/css/robokassa-redirect.css';
	$scriptPath      = plugin_dir_path( ROBOKASSA_PLUGIN_FILE ) . 'assets/js/robokassa-redirect.js';
	$graphScriptPath = plugin_dir_path( ROBOKASSA_PLUGIN_FILE ) . 'assets/js/robokassa-graph-init.js';
	if ( file_exists( $stylePath ) ) {
		wp_enqueue_style(
			'robokassa-redirect',
			plugins_url( 'assets/css/robokassa-redirect.css', ROBOKASSA_PLUGIN_FILE ),
			array(),
			filemtime( $stylePath )
		);
	}
	if ( file_exists( $scriptPath ) ) {
		wp_enqueue_script(
			'robokassa-redirect',
			plugins_url( 'assets/js/robokassa-redirect.js', ROBOKASSA_PLUGIN_FILE ),
			array(),
			filemtime( $scriptPath ),
			true
		);
	}
	if ( robokassa_should_enqueue_graph_assets() && file_exists( $graphScriptPath ) ) {
		wp_enqueue_script(
			'robokassa-badge-widget',
			'https://auth.robokassa.ru/Merchant/bundle/robokassa-iframe-badge.js',
			array(),
			ROBOKASSA_VERSION,
			true
		);

		wp_enqueue_script(
			'robokassa-graph-init',
			plugins_url( 'assets/js/robokassa-graph-init.js', ROBOKASSA_PLUGIN_FILE ),
			array( 'robokassa-badge-widget' ),
			filemtime( $graphScriptPath ),
			true
		);
	}
	$config = robokassa_prepare_redirect_config();
	if ( $config !== null && wp_script_is( 'robokassa-redirect', 'enqueued' ) ) {
		wp_localize_script( 'robokassa-redirect', 'robokassaRedirectConfig', $config );
	}
}

/**
 * Определяет, можно ли подключать скрипты графика оплат на текущей checkout-странице.
 *
 * @return bool
 */
function robokassa_should_enqueue_graph_assets() {
	if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
		return false;
	}

	if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
		return false;
	}

	return get_option( 'robokassa_graph_enabled', 'true' ) === 'true';
}

/**
 * Разрешает HTML-тег графика платежей Robokassa в описаниях способов оплаты.
 *
 * @param array[] $tags
 * @param string  $context
 *
 * @return array[]
 */
function robokassa_allow_graph_html( $tags, $context ) {
	if ( $context !== 'post' ) {
		return $tags;
	}

	$tags['robokassa-graph'] = array(
		'merchantlogin' => true,
		'outsum'        => true,
		'paymentmethod' => true,
		'class'         => true,
	);
	if ( ! isset( $tags['div'] ) || ! is_array( $tags['div'] ) ) {
		$tags['div'] = array();
	}
	$tags['div']['class'] = true;

	return $tags;
}

/**
 * Добавляет график платежей Robokassa к описанию поддерживаемого способа оплаты.
 *
 * @param string $description
 * @param string $gateway_id
 *
 * @return string
 */
function robokassa_append_payment_graph_to_description( $description, $gateway_id ) {
	$graph = robokassa_get_payment_graph_html( $gateway_id );

	if ( $graph === '' || strpos( (string) $description, '<robokassa-graph' ) !== false ) {
		return (string) $description;
	}

	return trim( (string) $description . "\n" . $graph );
}

/**
 * Формирует HTML мини-виджета графика оплат для checkout.
 *
 * @param string $gateway_id
 *
 * @return string
 */
function robokassa_get_payment_graph_html( $gateway_id ) {
	if ( get_option( 'robokassa_graph_enabled', 'true' ) !== 'true' ) {
		return '';
	}

	$payment_method = robokassa_get_payment_graph_method( $gateway_id );

	if ( $payment_method === '' ) {
		return '';
	}

	$merchant_login = sanitize_text_field( get_option( 'robokassa_payment_MerchantLogin' ) );

	if ( $merchant_login === '' ) {
		return '';
	}

	$out_sum = robokassa_get_checkout_graph_amount();

	if ( $out_sum === null || $out_sum <= 0 ) {
		return '';
	}

	return sprintf(
		'<div class="robokassa-payment-graph"><robokassa-graph merchantLogin="%s" outSum="%s" paymentMethod="%s"></robokassa-graph></div>',
		esc_attr( $merchant_login ),
		esc_attr( number_format( (float) $out_sum, 2, '.', '' ) ),
		esc_attr( $payment_method )
	);
}

/**
 * Возвращает paymentMethod для графика оплат.
 *
 * @param string $gateway_id
 *
 * @return string
 */
function robokassa_get_payment_graph_method( $gateway_id ) {
	$methods = array(
		'robokassa_podeli' => 'Podeli',
		'robokassa_mokka'  => 'Mokka',
		'robokassa_split'  => 'YandexPaySplit',
	);

	return isset( $methods[ $gateway_id ] ) ? $methods[ $gateway_id ] : '';
}

/**
 * Возвращает текущую сумму checkout для графика оплат.
 *
 * @return float|null
 */
function robokassa_get_checkout_graph_amount() {
	if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
		$order_id = absint( get_query_var( 'order-pay' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- ключ используется только для чтения суммы заказа
		$order_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

		if ( $order_id > 0 ) {
			$order = wc_get_order( $order_id );

			if ( $order instanceof \WC_Order && ( $order_key === '' || $order->get_order_key() === $order_key ) ) {
				return robokassa_normalize_amount_value( $order->get_total() );
			}
		}
	}

	if ( ! function_exists( 'WC' ) || ! is_object( WC()->cart ) ) {
		return null;
	}

	$total = WC()->cart->get_total( 'edit' );

	if ( $total === '' || $total === null ) {
		return null;
	}

	return robokassa_normalize_amount_value( $total );
}

/**
 * Готовит конфигурацию для проверки статуса заказа при iframe-оплате.
 *
 * @return array|null
 */
function robokassa_prepare_redirect_config() {
	if ( ! function_exists( 'is_checkout_pay_page' ) || ! is_checkout_pay_page() ) {
		return null;
	}

	$order_id = absint( get_query_var( 'order-pay' ) );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- конфигурация только для чтения, доступ проверяется ключом заказа
	$order_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

	if ( $order_id <= 0 || $order_key === '' ) {
		return null;
	}

	$order = wc_get_order( $order_id );

	if ( ! $order instanceof \WC_Order || $order->get_order_key() !== $order_key ) {
		return null;
	}

	if ( ! robokassa_should_track_payment_redirect( $order ) ) {
		return null;
	}

	return array(
		'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
		'orderId'       => $order_id,
		'orderKey'      => $order_key,
		'successUrl'    => robokassa_payment_get_success_fail_url( get_option( 'robokassa_payment_SuccessURL' ), $order_id ),
		'checkInterval' => 5000,
		'maxAttempts'   => 120,
	);
}

/**
 * Применяет стандартную WooCommerce-логику успешной оплаты и опциональный кастомный статус.
 *
 * @param \WC_Order $order
 * @param string    $order_status
 *
 * @return bool
 */
function robokassa_mark_order_payment_complete( WC_Order $order, $order_status ) {
	if ( ! $order->payment_complete() ) {
		return false;
	}

	$custom_status = str_replace( 'wc-', '', (string) $order_status );

	if ( $custom_status !== '' && $order->get_status() !== $custom_status ) {
		return $order->update_status( $custom_status );
	}

	return true;
}

/**
 * Определяет необходимость отслеживания оплаты и автоперехода на страницу успеха.
 *
 * @param \WC_Order $order
 *
 * @return bool
 */
function robokassa_should_track_payment_redirect( \WC_Order $order ) {
	if ( (int) get_option( 'robokassa_iframe' ) === 1 ) {
		return true;
	}

	if ( $order->get_payment_method() === 'robokassa_sbp' ) {
		return true;
	}

	if ( ! function_exists( 'WC' ) ) {
		return false;
	}

	$session = WC()->session;

	if ( ! is_object( $session ) ) {
		return false;
	}

	return $session->get( 'chosen_payment_method' ) === 'robokassa_sbp';
}

/**
 * Возвращает статус заказа для перенаправления после iframe-оплаты.
 *
 * @return void
 */
function robokassa_check_order_status() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- endpoint только читает статус по секретному ключу заказа, ниже проверяется его совпадение
	$order_id  = isset( $_POST['orderId'] ) ? absint( $_POST['orderId'] ) : 0;
	$order_key = isset( $_POST['orderKey'] ) ? sanitize_text_field( wp_unslash( $_POST['orderKey'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	if ( $order_id <= 0 || $order_key === '' ) {
		wp_send_json_error( array( 'message' => 'invalid_request' ) );
	}

	$order = wc_get_order( $order_id );

	if ( ! $order instanceof \WC_Order || $order->get_order_key() !== $order_key ) {
		wp_send_json_error( array( 'message' => 'invalid_order' ) );
	}

	wp_send_json_success(
		array(
			'paid'   => $order->is_paid(),
			'status' => $order->get_status(),
		)
	);
}

// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- сохраняется сигнатура фильтра woocommerce
function robokassa_get_privacy_policy_text( $text, $type ) {
	if ( function_exists( 'wcs_order_contains_subscription' ) ) {
		$format = get_option( 'robokassa_agreement_text', '' );
		if ( ! is_string( $format ) || $format === ''
			|| strpos( str_replace( array( '%%', '%s' ), '', $format ), '%' ) !== false
			|| substr_count( $format, '%s' ) > 2 ) {
			return $text;
		}
		$privacy_link = get_option( 'robokassa_agreement_pd_link', '' );
		$offer_link   = get_option( 'robokassa_agreement_oferta_link', '' );
		$textAlt      = sprintf(
			wp_kses_post( $format ),
			is_string( $privacy_link ) ? esc_url( $privacy_link ) : '',
			is_string( $offer_link ) ? esc_url( $offer_link ) : ''
		);

		$text = $textAlt ?: $text;
	}

	return $text;
}

function robokassa_payment_legacy_debug_notice() {
	if ( current_user_can( 'manage_woocommerce' ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html( 'Robokassa: не удалось удалить старый журнал data/robokassa_DEBUG.txt. Удалите его вручную: он может содержать персональные данные.' ) . '</p></div>';
	}
}

function robokassa_payment_DEBUG( $event, array $context = array() ) {
	if ( ROBOKASSA_PAYMENT_DEBUG_STATUS !== true ) {
		return;
	}

	( new \Robokassa\Payment\DebugLogger() )->log( $event, $context );
}

/**
 * Возвращает сервис управления налоговыми ставками.
 *
 * @return TaxManager
 */
function robokassa_payment_get_tax_manager() {
	global $robokassa_payment_tax_manager;

	if ( ! $robokassa_payment_tax_manager instanceof TaxManager ) {
		$robokassa_payment_tax_manager = new TaxManager();
	}

	return $robokassa_payment_tax_manager;
}

/**
 * Возвращает сервис управления источником предмета расчёта.
 *
 * @return PaymentObjectManager
 */
function robokassa_payment_get_payment_object_manager() {
	global $robokassa_payment_payment_object_manager;

	if ( ! $robokassa_payment_payment_object_manager instanceof PaymentObjectManager ) {
		$robokassa_payment_payment_object_manager = new PaymentObjectManager();
	}

	return $robokassa_payment_payment_object_manager;
}

/**
 * Возвращает сервис управления агенскими полями товаров.
 *
 * @return AgentManager
 */
function robokassa_payment_get_agent_manager() {
	global $robokassa_payment_agent_manager;

	if ( ! $robokassa_payment_agent_manager instanceof AgentManager ) {
		$robokassa_payment_agent_manager = new AgentManager();
	}

	return $robokassa_payment_agent_manager;
}

/**
 * @return MarkingManager
 */
function robokassa_payment_get_marking_manager() {
	global $robokassa_payment_marking_manager;

	if ( ! $robokassa_payment_marking_manager instanceof MarkingManager ) {
		$robokassa_payment_marking_manager = new MarkingManager();
	}

	return $robokassa_payment_marking_manager;
}

/**
 * Вычисляет сумму налога для передачи в Робокассу.
 *
 * @param string    $tax
 * @param float|int $amount
 *
 * @return float
 */
function calculate_tax_sum( $tax, $amount ) {
	return robokassa_payment_get_tax_manager()->calculateTaxSum( $tax, $amount );
}

/**
 * Возвращает налоговую ставку по умолчанию.
 *
 * @return string
 */
function robokassa_payment_get_default_tax() {
	return robokassa_payment_get_tax_manager()->getDefaultTax();
}

/**
 * Определяет налоговую ставку для позиции заказа.
 *
 * @param \WC_Order_Item $item
 *
 * @return string
 */
function robokassa_payment_get_item_tax( $item ) {
	return robokassa_payment_get_tax_manager()->getItemTax( $item );
}

/**
 * Определяет, нужно ли передавать СНО в фискальные данные.
 *
 * @param string $country
 * @param string $sno
 *
 * @return bool
 */
function robokassa_payment_should_send_sno( $country, $sno ) {
	return $country !== 'KZ' && $sno !== 'fckoff';
}

/**
 * Определяет, нужно ли передавать выбранную ставку НДС.
 *
 * @param string $country
 * @param string $sno
 *
 * @return bool
 */
function robokassa_payment_should_send_tax( $country, $sno ) {
	return $country === 'KZ' || $country === 'RU' || $sno === 'osn';
}

/**
 * Определяет предмет расчёта для позиции заказа.
 *
 * @param \WC_Order_Item $item
 *
 * @return string
 */
function robokassa_payment_get_item_payment_object( $item ) {
	return robokassa_payment_get_payment_object_manager()->getItemPaymentObject( $item );
}

/**
 * Отрисовывает поле выбора налоговой ставки в карточке товара.
 *
 * @return void
 */
function robokassa_payment_render_product_tax_field() {
	robokassa_payment_get_tax_manager()->renderProductTaxField();
}

/**
 * Отрисовывает поле выбора предмета расчёта в карточке товара.
 *
 * @return void
 */
function robokassa_payment_render_product_payment_object_field() {
	robokassa_payment_get_payment_object_manager()->renderProductPaymentObjectField();
}

/**
 * Отрисовывает поля агента в карточке товара.
 *
 * @return void
 */
function robokassa_payment_render_product_agent_fields() {
	robokassa_payment_get_agent_manager()->renderProductAgentFields();
}

function robokassa_payment_render_product_marking_field() {
	robokassa_payment_get_marking_manager()->renderProductField();
}

/**
 * Сохраняет выбранную налоговую ставку товара.
 *
 * @param \WC_Product $product
 *
 * @return void
 */
function robokassa_payment_save_product_tax_field( $product ) {
	robokassa_payment_get_tax_manager()->saveProductTaxField( $product );
}

/**
 * Сохраняет выбранный предмет расчёта товара.
 *
 * @param \WC_Product $product
 *
 * @return void
 */
function robokassa_payment_save_product_payment_object_field( $product ) {
	robokassa_payment_get_payment_object_manager()->saveProductPaymentObjectField( $product );
}

/**
 * Сохраняет поля агента в карточке товара.
 *
 * @param \WC_Product $product
 *
 * @return void
 */
function robokassa_payment_save_product_agent_fields( $product ) {
	robokassa_payment_get_agent_manager()->saveProductAgentFields( $product );
}

function robokassa_payment_save_product_marking_field( $product ) {
	robokassa_payment_get_marking_manager()->saveProductField( $product );
}

// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- сохраняется сигнатура хука создания позиции заказа
function robokassa_payment_snapshot_order_item_marking( $item, $cart_item_key, $values, $order ) {
	robokassa_payment_get_marking_manager()->snapshotOrderItem( $item, $cart_item_key, $values );
	( new \Robokassa\Payment\OrderItemSnapshot() )->capture( $item );
}

function robokassa_payment_render_order_marking_header( $order = null ) {
	robokassa_payment_get_marking_manager()->renderOrderItemHeader( $order );
}

function robokassa_payment_render_order_marking_value( $product, $item, $item_id ) {
	robokassa_payment_get_marking_manager()->renderOrderItemValue( $product, $item, $item_id );
}

function robokassa_payment_enqueue_marking_assets() {
	robokassa_payment_get_marking_manager()->enqueueOrderAssets();
}

function robokassa_payment_render_marking_modal() {
	robokassa_payment_get_marking_manager()->renderOrderModal();
}

function robokassa_payment_ajax_get_marking_codes() {
	robokassa_payment_get_marking_manager()->ajaxGetCodes();
}

function robokassa_payment_ajax_save_marking_codes() {
	robokassa_payment_get_marking_manager()->ajaxSaveCodes();
}

/**
 * @param mixed  $order_id
 * @param string $debug
 *
 * @return void
 */
// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- прежний параметр сохраняется для внешних вызовов
function robokassa_payment_smsWhenCompleted( $order_id, $debug = '' ) {
	if ( get_option( 'robokassa_payment_sms2_enabled' ) !== 'on' ) {
		return;
	}
	$order = wc_get_order( $order_id );
	if ( $order instanceof WC_Order ) {
		return robokassa_payment_send_sms( $order, 2 );
	}
}

/**
 * @param string $debug
 *
 * @return void
 */
// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- сохраняется сигнатура прежнего activation callback
function robokassa_payment_wp_robokassa_activate( $debug ) {
	add_option( 'robokassa_payment_wc_robokassa_enabled', 'no' );
	add_option( 'robokassa_payment_test_onoff', 'false' );
	add_option( 'robokassa_payment_type_commission', 'true' );
	add_option( 'robokassa_payment_tax', 'none' );
	add_option( 'robokassa_payment_tax_source', 'global' );
	add_option( 'robokassa_payment_payment_object_source', 'global' );
	add_option( MarkingManager::OPTION_ENABLED, 'no' );
	add_option( 'robokassa_payment_sno', 'fckoff' );
	add_option( 'robokassa_payment_who_commission', 'shop' );
	add_option( 'robokassa_payment_paytype', 'false' );
	add_option( 'robokassa_payment_SuccessURL', 'wc_success' );
	add_option( 'robokassa_payment_FailURL', 'wc_checkout' );
	add_option( 'robokassa_payment_shoppass3', '' );
	robokassa_payment_schedule_currency_labels_refresh();
	( new \Robokassa\Payment\BackgroundJobs() )->activate();
}

/**
 * Проверяет асинхронный статус заявки на возврат Robokassa.
 *
 * @param int    $order_id
 * @param string $request_id
 * @return void
 */
function robokassa_payment_check_refund_status( $order_id, $request_id ) {
	return ( new \Robokassa\Payment\RefundService() )->checkStatus( $order_id, $request_id );
}

/**
 * Не переводит заказ в «Возвращён», пока Robokassa обрабатывает полный возврат.
 * Остальные платёжные шлюзы и частичные возвраты не затрагиваются.
 *
 * @param string|false $status
 * @param int          $order_id
 * @param int          $refund_id
 * @return string|false
 */
// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- сохраняется сигнатура фильтра woocommerce
function robokassa_payment_defer_fully_refunded_status( $status, $order_id, $refund_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order || ! robokassa_payment_is_gateway_order( $order ) ) {
		return $status;
	}

	$requests = $order->get_meta( '_robokassa_refund_requests', true );
	if ( ! is_array( $requests ) ) {
		return $status;
	}

	foreach ( $requests as $request ) {
		if ( is_array( $request )
			&& isset( $request['status'] )
			&& $request['status'] === 'processing'
		) {
			return false;
		}
	}

	return $status;
}

/** @param \WC_Order $order */
function robokassa_payment_is_gateway_order( $order ) {
	return $order instanceof WC_Order && ( new \Robokassa\Payment\PaymentMethodRegistry() )->isKnown( $order->get_payment_method() );
}

/** @return int Задержка до следующей проверки в секундах. */
function robokassa_refund_status_check_delay( $attempts ) {
	$attempts = (int) $attempts;
	if ( $attempts < 6 ) {
		return 5 * MINUTE_IN_SECONDS;
	}
	if ( $attempts < 12 ) {
		return 15 * MINUTE_IN_SECONDS;
	}

	return HOUR_IN_SECONDS;
}

/**
 * Планирует проверку через Action Scheduler WooCommerce.
 * На старых установках используется WP-Cron.
 *
 * @param int    $order_id
 * @param string $request_id
 * @param int    $delay
 * @return int|bool
 */
function robokassa_schedule_refund_status_check( $order_id, $request_id, $delay ) {
	$args      = array( (int) $order_id, (string) $request_id );
	$timestamp = time() + max( 1, (int) $delay );

	if ( function_exists( 'as_schedule_single_action' ) ) {
		return as_schedule_single_action(
			$timestamp,
			'robokassa_refund_check_event',
			$args,
			'robokassa',
			// Повторная проверка ставится из выполняющейся задачи с теми же аргументами.
			// При unique=true Action Scheduler считает текущую задачу дубликатом
			// и не создаёт следующую.
			false
		);
	}

	return wp_schedule_single_event( $timestamp, 'robokassa_refund_check_event', $args );
}

/**
 * @return void
 */
function robokassa_payment_wp_robokassa_deactivate() {
	( new \Robokassa\Payment\BackgroundJobs() )->deactivate();
}

/**
 * Планирует ежедневное обновление списка доступных способов оплаты Robokassa.
 *
 * @return void
 */
function robokassa_payment_schedule_currency_labels_refresh() {
	if ( ! wp_next_scheduled( ROBOKASSA_PAYMENT_CURRENCY_LABELS_CRON_HOOK ) ) {
		wp_schedule_event( time(), 'daily', ROBOKASSA_PAYMENT_CURRENCY_LABELS_CRON_HOOK );
	}
}

/**
 * Обновляет список доступных способов оплаты по расписанию WP-Cron.
 *
 * @return bool
 */
function robokassa_payment_refresh_currency_labels_cron() {
	robokassa_payment_refresh_result_url2_certificate();
	return ( new \Robokassa\Payment\CurrencyCatalog() )->refresh();
}

/**
 * Обновляет публичный сертификат ResultUrl2 с официального адреса.
 * В комплекте остаётся локальная копия на случай сетевой ошибки.
 *
 * @return bool
 */
function robokassa_payment_refresh_result_url2_certificate() {
	$response = wp_remote_get(
		'https://docs.robokassa.ru/media/files/jwtsign.cer',
		array( 'timeout' => 15 )
	);
	if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
		return false;
	}

	$certificate = \Robokassa\Payment\ResultUrl2Notification::normalizeCertificate(
		wp_remote_retrieve_body( $response )
	);
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- некорректный внешний сертификат отклоняем по false без предупреждения в ответе провайдеру
	$x509    = function_exists( 'openssl_x509_read' ) ? @openssl_x509_read( $certificate ) : false;
	$details = $x509 !== false ? openssl_x509_parse( $x509 ) : false;
	if ( ! is_array( $details ) || empty( $details['validTo_time_t'] ) || (int) $details['validTo_time_t'] <= time() ) {
		return false;
	}

	update_option( 'robokassa_result_url2_certificate', $certificate, false );

	return true;
}

/**
 * @return void
 */
function robokassa_payment_initMenu() {
	( new \Robokassa\Payment\AdminSettings() )->registerMenu();
}

/**
 * @param string $name
 * @param mixed  $order_id
 *
 * @return string
 */
function robokassa_payment_get_success_fail_url( $name, $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order ) {
		return wc_get_checkout_url();
	}

	switch ( $name ) {
		case 'wc_success':
			return $order->get_checkout_order_received_url();
		case 'wc_checkout':
			return $order->get_view_order_url();
		case 'wc_payment':
			return $order->get_checkout_payment_url();
		default:
			$page_url = get_page_link( absint( $name ) );

			return $page_url ?: $order->get_checkout_order_received_url();
	}
}

/**
 * Возвращает пароль для проверки входящего callback-запроса.
 *
 * @param int $password_number
 *
 * @return string
 */
function robokassa_payment_get_callback_password( $password_number ) {
	$is_test = get_option( 'robokassa_payment_test_onoff' ) === 'true';
	$option  = $is_test
		? 'robokassa_payment_testshoppass' . absint( $password_number )
		: 'robokassa_payment_shoppass' . absint( $password_number );

	return (string) get_option( $option, '' );
}

/**
 * Вычисляет подпись callback-запроса ResultURL или SuccessURL.
 *
 * @param array  $request
 * @param string $password
 *
 * @return string
 */
function robokassa_payment_build_callback_signature( array $request, $password, $sorted = false, $caseSensitive = false ) {
	if (
		$password === ''
		|| ! isset( $request['OutSum'], $request['InvId'] )
		|| ! is_scalar( $request['OutSum'] )
		|| ! is_scalar( $request['InvId'] )
	) {
		return '';
	}

	$out_sum    = (string) $request['OutSum'];
	$invoice_id = (string) $request['InvId'];

	if ( $out_sum === '' || $invoice_id === '' ) {
		return '';
	}
	$context = null;
	if ( ctype_digit( $invoice_id ) && (int) $invoice_id > 0 ) {
		$order = wc_get_order( (int) $invoice_id );
		if ( $order instanceof WC_Order ) {
			$context = ( new \Robokassa\Payment\PaymentContext() )->get( $order );
		}
	}
	if ( $sorted || ( $context['signature_version'] ?? null ) === 2 ) {
		return \Robokassa\Payment\Signature::callback(
			$out_sum,
			$invoice_id,
			$password,
			\Robokassa\Payment\Signature::customParameters( $context['merchant'] ?? get_option( 'robokassa_payment_MerchantLogin' ), $invoice_id, $context['result_url'] ?? Util::siteUrl( '/?robokassa=result' ) ),
			$caseSensitive
		);
	}

	return strtoupper(
		md5(
			implode(
				':',
				array(
					$out_sum,
					$invoice_id,
					$password,
					'shp_label=official_wordpress',
					'Shp_merchant_id=' . ( $context['merchant'] ?? get_option( 'robokassa_payment_MerchantLogin' ) ),
					'Shp_order_id=' . $invoice_id,
					'Shp_result_url=' . ( $context['result_url'] ?? Util::siteUrl( '/?robokassa=result' ) ),
				)
			)
		)
	);
}

/**
 * Проверяет подпись callback-запроса без изменения заказа.
 *
 * @param array  $request
 * @param string $password
 *
 * @return bool
 */
function robokassa_payment_is_valid_callback_signature( array $request, $password ) {
	if (
		! isset( $request['SignatureValue'] )
		|| ! is_scalar( $request['SignatureValue'] )
	) {
		return false;
	}

	$provided_signature = strtoupper( trim( (string) $request['SignatureValue'] ) );
	$expected_signature = robokassa_payment_build_callback_signature( $request, (string) $password );

	return $expected_signature !== ''
		&& preg_match( '/^[A-F0-9]{32}$/', $provided_signature ) === 1
		&& ( hash_equals( $expected_signature, $provided_signature )
			|| hash_equals( robokassa_payment_build_callback_signature( $request, (string) $password, true ), $provided_signature )
			|| hash_equals( robokassa_payment_build_callback_signature( $request, (string) $password, true, true ), $provided_signature ) );
}

/**
 * Возвращает URL после callback-запроса, не раскрывая данные заказа
 * по неподписанному InvId.
 *
 * @param string $type success|fail
 * @param array  $request
 *
 * @return string
 */
function robokassa_payment_get_callback_redirect_url( $type, array $request ) {
	$option_name = $type === 'success'
		? 'robokassa_payment_SuccessURL'
		: 'robokassa_payment_FailURL';
	$destination = get_option( $option_name );

	if ( ! in_array( $destination, array( 'wc_success', 'wc_checkout', 'wc_payment' ), true ) ) {
		$page_url = get_page_link( absint( $destination ) );

		return $page_url ?: wc_get_checkout_url();
	}

	$order_id = isset( $request['InvId'] ) && is_scalar( $request['InvId'] ) ? absint( $request['InvId'] ) : 0;
	$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
	$password = robokassa_payment_get_callback_password( 1 );
	if ( $order instanceof WC_Order ) {
		$credentials = ( new \Robokassa\Payment\PaymentContext() )->credentials( $order );
		if ( is_wp_error( $credentials ) ) {
			return wc_get_checkout_url();
		}
		$password = $credentials['pass1'];
	}

	if ( ! robokassa_payment_is_valid_callback_signature( $request, $password ) ) {
		return wc_get_checkout_url();
	}

	if ( ! $order instanceof \WC_Order ) {
		return wc_get_checkout_url();
	}

	return robokassa_payment_get_success_fail_url( $destination, $order_id );
}

/**
 * @return void
 */
function robokassa_payment_wp_robokassa_checkPayment() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- внешний протокол провайдера использует подпись вместо nonce, значения проверяет обработчик
	$request = $_REQUEST;
	if ( isset( $request['robokassa'] ) ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			status_header( 503 );
			echo 'WOOCOMMERCE UNAVAILABLE';
			exit;
		}

		/** @var string $returner */
		$returner = '';

		$order_status = get_option( 'robokassa_payment_order_status_after_payment' );
		if ( empty( $order_status ) ) {
			$order_status = 'wc-processing';
		}

		if ( $request['robokassa'] === 'result' ) {
			if ( robokassa_payment_is_result_url2_request() ) {
				robokassa_payment_handle_result_url2();
				return;
			}

			global $wpdb;
			$result = ( new \Robokassa\Payment\ClassicResultNotification( $wpdb ) )->process( $request, $order_status );
			if ( is_wp_error( $result ) ) {
				status_header( $result->get_error_data() );
				echo esc_html( $result->get_error_message() );
				die;
			}
			$returner = $result;
		}

		if ( $request['robokassa'] === 'success' ) {
			wp_safe_redirect( robokassa_payment_get_callback_redirect_url( 'success', $request ) );
			die;
		}

		if ( $request['robokassa'] === 'fail' ) {
			wp_safe_redirect( robokassa_payment_get_callback_redirect_url( 'fail', $request ) );
			die;
		}
		echo esc_html( $returner );
		die;
	}
}

function robokassa_payment_send_result_sms( WC_Order $order ) {
	return robokassa_payment_send_sms( $order, 1 );
}

function robokassa_payment_send_sms( WC_Order $order, $type ) {
	global $wpdb;
	$credentials = ( new \Robokassa\Payment\PaymentContext() )->credentials( $order );
	if ( is_wp_error( $credentials ) ) {
		return $credentials;
	}
	return ( new RobokassaSms(
		new RoboDataBase( $wpdb ),
		new RobokassaPayAPI(
			$credentials['login'],
			$credentials['pass1'],
			$credentials['pass2']
		),
		$order->get_billing_phone(),
		get_option( 'robokassa_payment_sms' . $type . '_text' ),
		get_option( 'robokassa_payment_sms_translit' ) === 'on',
		$order->get_id(),
		$type
	) )->send();
}

/** @return bool */
function robokassa_payment_is_result_url2_request() {
	$content_type = isset( $_SERVER['CONTENT_TYPE'] ) && is_string( $_SERVER['CONTENT_TYPE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) : '';

	return stripos( $content_type, 'application/json' ) !== false
		|| stripos( $content_type, 'application/jose' ) !== false;
}

/**
 * Проверяет ResultUrl2, сохраняет OpKey и обрабатывает состояние холда.
 *
 * @return void
 */
function robokassa_payment_handle_result_url2() {
	$result = ( new \Robokassa\Payment\ResultUrl2Handler() )->process( file_get_contents( 'php://input' ) );
	if ( is_wp_error( $result ) ) {
		status_header( $result->get_error_data() );
		echo esc_html( $result->get_error_message() );
	} else {
		status_header( 200 );
		echo esc_html( $result );
	}
	exit;
}

function formatSignReplace( $string ) {
	return strtr(
		$string,
		array(
			'+' => '-',
			'/' => '_',
		)
	);
}

function formatSignFinish( $string ) {
	return preg_replace( '/^(.*?)(=*)$/', '$1', $string );
}

/**
 *
 * Проверка режимы работы
 *
 * @return array
 */
function getRobokassaPasses() {
	$credentials = ( new \Robokassa\Payment\Settings() )->credentials();
	return array(
		'pass1' => $credentials['pass1'],
		'pass2' => $credentials['pass2'],
	);
}

function robokassa_payment_validate_receipt_quantities( WC_Order $order ) {
	foreach ( array( 'line_item', 'fee' ) as $type ) {
		foreach ( $order->get_items( $type ) as $item_id => $item ) {
			$quantity = $item->get_quantity();
			if ( ! is_numeric( $quantity ) || ! is_finite( (float) $quantity ) || (float) $quantity <= 0 ) {
				throw new InvalidArgumentException(
					sprintf(
						'Robokassa: количество у позиции заказа №%d должно быть больше нуля. Обратитесь в магазин для исправления заказа.',
						(int) $item_id
					)
				);
			}
		}
	}
}

/**
 * Подготовка товарной номенклатуры для формирования чека
 *
 * @param mixed $order_id
 *
 * @return array
 */
function createRobokassaReceipt( $order_id ) {
	return ( new \Robokassa\Payment\ReceiptBuilder() )->build( $order_id );
}

/**
 * Формирование формы, перенаправляющей пользователя на сайт робокассы
 *
 * Включает в себя подготовку данных и рендеринг самой формы
 *
 * @param mixed $order_id
 * @param       $label
 *
 * @return void
 */
function processRobokassaPayment( $order_id, $label ) {
	$order = $order_id instanceof WC_Order ? $order_id : wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order || ! ( new \Robokassa\Payment\PaymentMethodRegistry() )->isKnown( $label ) ) {
		wc_print_notice( 'Заказ или способ оплаты Robokassa не найден.', 'error' );
		return;
	}
	try {
		$receipt = createRobokassaReceipt( $order );
	} catch ( InvalidArgumentException $error ) {
		wc_print_notice( $error->getMessage(), 'error' );
		return;
	}

	$contexts    = new \Robokassa\Payment\PaymentContext();
	$context     = $contexts->prepare( $order, $label, $receipt );
	$credentials = is_wp_error( $context ) ? $context : $contexts->credentials( $order );
	if ( is_wp_error( $credentials ) ) {
		wc_print_notice( $credentials->get_error_message(), 'error' );
		return;
	}
	$order_id = $order->get_id();
	$rb       = new RobokassaPayAPI( $credentials['login'], $credentials['pass1'], $credentials['pass2'] );

	$order_total = $order->get_total();
	$sum = number_format( $order_total, 2, '.', '' );

	$invDesc = "Заказ номер $order_id";

	$recurring = false;

	if ( function_exists( 'wcs_order_contains_subscription' ) ) {
		$order_subscription = wcs_order_contains_subscription( $order_id );

		if ( $order_subscription ) {
			$recurring = true;
		}
	}

	$form = $rb->createForm(
		$sum,
		$order_id,
		$invDesc,
		$context['test_mode'] ? 'true' : 'false',
		$label,
		$receipt,
		$order->get_billing_email(),
		$recurring,
		$label
	);
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paymentrenderer экранирует html и json, фильтрация формы через kses нарушит платёжный протокол
	echo $form;
}

function robokassa_payment_createFormWC( $order_id, $label ) {
	static $rendered = array();

	if ( $order_id instanceof \WC_Order ) {
		$order_key = (string) $order_id->get_id();
	} else {
		$order_key = (string) $order_id;
	}

	$unique_key = $label . '|' . $order_key;

	if ( isset( $rendered[ $unique_key ] ) ) {
		return;
	}

	$rendered[ $unique_key ] = true;

	processRobokassaPayment( $order_id, $label );
}

function robokassa_payment_initWC() {
	if ( ! defined( 'ABSPATH' ) ) {
		exit;
	}

	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}

	require_once ROBOKASSA_PLUGIN_DIR . '/includes/payment-methods.php';

	add_filter( 'woocommerce_payment_gateways', 'robokassa_payment_add_WC_WP_robokassa_class' );
}

/**
 * @return void
 */
function robokassa_payment_main_settings() {
	$_GET['li'] = 'main';
	include ROBOKASSA_PLUGIN_DIR . '/templates/admin/navigation.php';
	include ROBOKASSA_PLUGIN_DIR . '/templates/admin/settings.php';
}

/**
 * @return void
 */
function robokassa_payment_sms_settings() {
	$_GET['li'] = 'sms';
	include ROBOKASSA_PLUGIN_DIR . '/templates/admin/navigation.php';
	include ROBOKASSA_PLUGIN_DIR . '/templates/admin/sms.php';
}

/**
 * @return void
 */
function robokassa_payment_reg() {
	$_GET['li'] = 'registration';
	include ROBOKASSA_PLUGIN_DIR . '/templates/admin/navigation.php';
	include ROBOKASSA_PLUGIN_DIR . '/templates/admin/registration.php';
}

/**
 * @return void
 */
function robokassa_payment_credit() {
	if ( get_option( 'robokassa_country_code', 'RU' ) === 'KZ' ) {
		wp_safe_redirect( admin_url( 'admin.php?page=robokassa_payment_main_rb' ) );
		exit;
	}

	$_GET['li'] = 'credit';
	include ROBOKASSA_PLUGIN_DIR . '/templates/admin/navigation.php';
	include ROBOKASSA_PLUGIN_DIR . '/templates/admin/widget.php';
}

/**
 * @return void
 */
function robokassa_payment_oferta() {
	robokassa_payment_main_settings();
}

/**
 * Возвращает префикс таблиц в базе данных
 *
 * @return string
 *
 * @throws Exception
 */
function robokassa_payment_getDbPrefix() {
	global $wpdb;

	if ( $wpdb instanceof wpdb ) {
		return $wpdb->prefix;
	}

	throw new Exception( 'Объект типа "wpdb" не найден в глобальном пространстве имен по имени "$wpdb"' );
}

if ( ! function_exists( 'getallheaders' ) ) {

	/**
	 * Возвращает заголовки http-запроса
	 *
	 * Не во всех окружениях эта функция есть, а для работы модуля она необходима
	 *
	 * @return array
	 */
	function getallheaders() {
		static $headers = null;

		if ( null === $headers ) {
			$headers = array();

			foreach ( $_SERVER as $name => $value ) {
				if ( substr( $name, 0, 5 ) === 'HTTP_' ) {
					$headers[ str_replace( ' ', '-', ucwords( str_replace( '_', ' ', strtolower( substr( $name, 5 ) ) ) ) ) ] = $value;
				}
			}
		}

		return $headers;
	}
}

/**
 * @return void
 */
function robokassa_2check_send( $order_id, $old_status, $new_status ) {
	return ( new \Robokassa\Payment\SecondReceiptService() )->send( $order_id, $old_status, $new_status );
}

function robokassa_hold_confirm( $order_id, $old_status, $new_status, $order ) {
	return ( new \Robokassa\Payment\HoldService() )->confirm( $order_id, $old_status, $new_status, $order );
}

function robokassa_hold_cancel( $order_id, $old_status, $new_status, $order ) {
	return ( new \Robokassa\Payment\HoldService() )->cancel( $order_id, $old_status, $new_status, $order );
}

function robokassa_hold_cancel_after5( $order_id ) {
	return ( new \Robokassa\Payment\HoldService() )->expire( $order_id );
}

/**
 * Woocommerce blocks support
 */
function declare_cart_checkout_blocks_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ROBOKASSA_PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', ROBOKASSA_PLUGIN_FILE, true );
	}
}

function robokassa_woocommerce_block_support() {
	if ( class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		require_once ROBOKASSA_PLUGIN_DIR . '/includes/class-wc-robokassa-blocks.php';

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( PaymentMethodRegistry $payment_method_registry ) {
				foreach ( robokassa_get_block_gateway_ids() as $gateway_id ) {
					$payment_method_registry->register( new WC_Robokassa_Blocks( $gateway_id ) );
				}
			},
			5
		);
	}
}

/**
 * Возвращает список доступных алиасов способов оплаты.
 *
 * @return array
 */
function robokassa_get_available_currency_aliases() {
		$data    = robokassa_read_currency_data();
		$aliases = array();

	foreach ( $data as $key => $details ) {
		$alias = robokassa_normalize_alias_key( $key, $details );

		if ( $alias === '' ) {
			continue;
		}

		$aliases[ $alias ] = robokassa_prepare_alias_details( $alias, $details );
	}
	return $aliases;
}

/**
 * читает последний корректный справочник способов оплаты
 *
 * @return array
 */
function robokassa_read_currency_data() {
	return ( new \Robokassa\Payment\CurrencyCatalog() )->read();
}

/**
 * Определяет корректный алиас по исходным данным.
 *
 * @param mixed $key
 * @param mixed $details
 *
 * @return string
 */
function robokassa_normalize_alias_key( $key, $details ) {
	if ( is_array( $details ) && isset( $details['Alias'] ) ) {
		$value = $details['Alias'];
	} else {
		$value = $key;
	}

	return strtoupper( trim( (string) $value ) );
}

/**
 * Подготавливает данные по ограничениям суммы для алиаса.
 *
 * @param string $alias
 * @param mixed  $details
 *
 * @return array
 */
function robokassa_prepare_alias_details( $alias, $details ) {
	$details = is_array( $details ) ? $details : array();

	$result = array(
		'Alias' => $alias,
	);

	if ( isset( $details['MinValue'] ) && $details['MinValue'] !== '' ) {
		$result['MinValue'] = (string) $details['MinValue'];
	}

	if ( isset( $details['MaxValue'] ) && $details['MaxValue'] !== '' ) {
		$result['MaxValue'] = (string) $details['MaxValue'];
	}

	return $result;
}

/**
 * Проверяет наличие алиаса в списке доступных способов оплаты.
 *
 * @param string $alias
 *
 * @return bool
 */
function robokassa_is_currency_alias_available( $alias ) {
	$alias = strtoupper( trim( (string) $alias ) );

	if ( $alias === '' ) {
		return false;
	}

	$aliases = robokassa_get_available_currency_aliases();

	return isset( $aliases[ $alias ] );
}

/**
 * Возвращает данные для указанного алиаса Robokassa.
 *
 * @param string $alias
 *
 * @return array
 */
function robokassa_get_currency_alias_details( $alias ) {
	$alias = strtoupper( trim( (string) $alias ) );

	if ( $alias === '' ) {
		return array();
	}

	$aliases = robokassa_get_available_currency_aliases();

	return isset( $aliases[ $alias ] ) ? $aliases[ $alias ] : array();
}

/**
 * Преобразует строковое значение суммы в числовой формат.
 *
 * @param mixed $value
 *
 * @return float
 */
function robokassa_normalize_amount_value( $value ) {
	if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
		return 0.0;
	}

	$normalized = preg_replace( '/[^0-9.,]/', '', (string) $value );
	$normalized = str_replace( ' ', '', (string) $normalized );
	$normalized = str_replace( ',', '.', $normalized );

	return (float) $normalized;
}

/**
 * Проверяет соответствие суммы ограничениям, заданным для алиаса.
 *
 * @param string $alias
 * @param float  $amount
 *
 * @return bool
 */
function robokassa_is_amount_allowed_for_alias( $alias, $amount ) {
	$details = robokassa_get_currency_alias_details( $alias );

	if ( ! is_array( $details ) || empty( $details ) ) {
		return false;
	}

	if ( ! is_numeric( $amount ) ) {
		return false;
	}

	$amount = (float) $amount;

	if ( $amount <= 0 ) {
		return true;
	}

	if ( isset( $details['MaxValue'] ) && $details['MaxValue'] !== '' ) {
		$max_value = robokassa_normalize_amount_value( $details['MaxValue'] );

		if ( $max_value > 0 && $amount > $max_value ) {
			return false;
		}
	}

	if ( isset( $details['MinValue'] ) && $details['MinValue'] !== '' ) {
		$min_value = robokassa_normalize_amount_value( $details['MinValue'] );

		if ( $min_value > 0 && $amount < $min_value ) {
			return false;
		}
	}

	return true;
}

/**
 * Возвращает идентификаторы методов оплаты для блоков оформления заказа.
 *
 * @return array
 */
function robokassa_get_block_gateway_ids() {
	if ( ! function_exists( 'robokassa_payment_add_WC_WP_robokassa_class' ) ) {
		require_once ROBOKASSA_PLUGIN_DIR . '/includes/payment-methods.php';
	}

	return robokassa_get_gateway_ids();
}
