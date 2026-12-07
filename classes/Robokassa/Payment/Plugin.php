<?php

namespace Robokassa\Payment;

class Plugin {

	private static $booted = false;

	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		require_once ROBOKASSA_PLUGIN_DIR . '/includes/legacy-functions.php';
		require_once ROBOKASSA_PLUGIN_DIR . '/includes/labels-generator.php';
		require_once ROBOKASSA_PLUGIN_DIR . '/includes/payment-widget.php';
		require_once ROBOKASSA_PLUGIN_DIR . '/includes/status-reporter.php';
		( new AdminSettings() )->registerHooks();
		( new BackgroundJobs() )->registerHooks();
		( new Checkout() )->registerHooks();
		if ( ! DebugLogger::removeLegacyLog( ROBOKASSA_PLUGIN_DIR . '/data/robokassa_DEBUG.txt' ) ) {
			add_action( 'admin_notices', 'robokassa_payment_legacy_debug_notice' );
		}
		add_action( 'woocommerce_cart_calculate_fees', 'robokassa_chosen_payment_method' );
		add_action( 'wp_enqueue_scripts', 'robokassa_enqueue_frontend_assets' );
		add_filter( 'wp_kses_allowed_html', 'robokassa_allow_graph_html', 10, 2 );
		add_action( 'woocommerce_review_order_before_payment', 'refresh_payment_methods' );
		add_action( 'woocommerce_product_options_general_product_data', 'robokassa_payment_render_product_tax_field' );
		add_action( 'woocommerce_product_options_general_product_data', 'robokassa_payment_render_product_payment_object_field' );
		add_action( 'woocommerce_product_options_general_product_data', 'robokassa_payment_render_product_agent_fields' );
		add_action( 'woocommerce_product_options_general_product_data', 'robokassa_payment_render_product_marking_field' );
		add_action( 'woocommerce_admin_process_product_object', 'robokassa_payment_save_product_tax_field' );
		add_action( 'woocommerce_admin_process_product_object', 'robokassa_payment_save_product_payment_object_field' );
		add_action( 'woocommerce_admin_process_product_object', 'robokassa_payment_save_product_agent_fields' );
		add_action( 'woocommerce_admin_process_product_object', 'robokassa_payment_save_product_marking_field' );
		add_action( 'woocommerce_checkout_create_order_line_item', 'robokassa_payment_snapshot_order_item_marking', 10, 4 );
		add_action( 'woocommerce_admin_order_item_headers', 'robokassa_payment_render_order_marking_header' );
		add_action( 'woocommerce_admin_order_item_values', 'robokassa_payment_render_order_marking_value', 10, 3 );
		add_action( 'admin_enqueue_scripts', 'robokassa_payment_enqueue_marking_assets' );
		add_action( 'admin_footer', 'robokassa_payment_render_marking_modal' );
		add_action( 'wp_ajax_robokassa_get_marking_codes', 'robokassa_payment_ajax_get_marking_codes' );
		add_action( 'wp_ajax_robokassa_save_marking_codes', 'robokassa_payment_ajax_save_marking_codes' );
		add_action( 'admin_menu', 'robokassa_payment_initMenu' );
		add_action( 'plugins_loaded', 'robokassa_payment_initWC' );
		add_action( 'init', 'robokassa_payment_schedule_currency_labels_refresh' );
		add_action( 'parse_request', 'robokassa_payment_wp_robokassa_checkPayment' );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( RobokassaSms::class, 'renderOrderStatus' ) );
		add_action( 'woocommerce_order_status_completed', 'robokassa_payment_smsWhenCompleted' );
		add_action( 'woocommerce_order_status_changed', 'robokassa_2check_send', 10, 3 );
		add_action( 'woocommerce_order_status_changed', 'robokassa_hold_confirm', 10, 4 );
		add_action( 'woocommerce_order_status_changed', 'robokassa_hold_cancel', 10, 4 );
		add_action( 'woocommerce_before_order_object_save', array( HoldService::class, 'rememberPaymentDate' ), 1, 2 );
		add_action( 'robokassa_cancel_payment_event', 'robokassa_hold_cancel_after5', 10, 1 );
		add_action(
			'robokassa_hold_check_event',
			function ( $orderId ) {
				( new \Robokassa\Payment\HoldService() )->check( $orderId );
			},
			10,
			1
		);
		add_action( 'robokassa_refund_check_event', 'robokassa_payment_check_refund_status', 10, 2 );
		add_action( 'woocommerce_cleanup_logs', array( \Robokassa\Payment\DebugLogger::class, 'clearExpiredLogs' ) );
		add_action( ROBOKASSA_PAYMENT_CURRENCY_LABELS_CRON_HOOK, 'robokassa_payment_refresh_currency_labels_cron' );
		add_action( 'wp_ajax_robokassa_check_order_status', 'robokassa_check_order_status' );
		add_action( 'wp_ajax_nopriv_robokassa_check_order_status', 'robokassa_check_order_status' );
		add_filter( 'woocommerce_order_fully_refunded_status', 'robokassa_payment_defer_fully_refunded_status', 10, 3 );
		register_activation_hook( ROBOKASSA_PLUGIN_FILE, 'robokassa_payment_wp_robokassa_activate' );
		register_deactivation_hook( ROBOKASSA_PLUGIN_FILE, 'robokassa_payment_wp_robokassa_deactivate' );
		add_filter( 'woocommerce_get_privacy_policy_text', 'robokassa_get_privacy_policy_text', 10, 2 );
		add_filter( 'wc_subscriptions_object_data', array( SubscriptionPaymentService::class, 'withoutOperationData' ) );
		add_filter( 'wcs_renewal_order_created', array( SubscriptionPaymentService::class, 'prepareRenewal' ), 10, 2 );
		// flexible вызывает хук создания продления после запроса оплаты
		add_action( 'fsub/subscription/payment_request/pay', array( SubscriptionPaymentService::class, 'prepareRenewal' ), 5 );
		add_action( 'before_woocommerce_init', 'declare_cart_checkout_blocks_compatibility' );
		add_action( 'woocommerce_blocks_loaded', 'robokassa_woocommerce_block_support' );
	}
}
