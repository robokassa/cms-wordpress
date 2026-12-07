<?php

namespace Robokassa\Payment;

if ( ! class_exists( 'WC_Payment_Gateway', false ) ) {
	return;
}

/**
 * Класс выбора типа оплаты на стороне Робокассы
 */
class WC_WP_robokassa extends \WC_Payment_Gateway {
	/**
	 * @var array
	 */
	protected static $registered_subscription_hooks = array();

	/**
	 * @var string
	 */
	public $long_name;

	/**
	 * @var int | float
	 */
	public $commission;

	public function __construct() {

		$this->title = ! empty( get_option( 'RobokassaOrderPageTitle_' . $this->id, null ) )
			? get_option( 'RobokassaOrderPageTitle_' . $this->id, null )
			: $this->title;

		$this->description = ! empty( get_option( 'RobokassaOrderPageDescription_' . $this->id, null ) )
			? get_option( 'RobokassaOrderPageDescription_' . $this->id, null )
			: $this->description;

		if ( function_exists( 'robokassa_append_payment_graph_to_description' ) ) {
			$this->description = robokassa_append_payment_graph_to_description( $this->description, $this->id );
		}

		$this->supports = array( 'products' );

		if ( get_option( 'robokassa_country_code', 'RU' ) === 'RU' ) {
			$this->supports[] = 'refunds';
		}

		if ( $this->id === 'robokassa' ) {
			$this->supports = array_merge(
				$this->supports,
				array(
					'subscriptions',
					'subscription_cancellation',
					'subscription_suspension',
					'subscription_reactivation',
					'subscription_date_changes',
				)
			);
		}

		$this->init_form_fields();
		$this->init_settings();
		$this->enabled = $this->get_option( 'enabled', 'yes' );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		$this->method_description = $this->long_name . '.<br> Настройки в <a href="' . admin_url( '/admin.php?page=robokassa_payment_main_settings_rb' ) . '">панели плагина Robokassa</a>';

		add_action( 'woocommerce_api_wc_' . $this->id, array( $this, 'check_ipn' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );

		$this->register_subscription_hooks();
	}

	/**
	 * Регистрирует подписочные хуки один раз для каждого gateway id.
	 *
	 * @return void
	 */
	protected function register_subscription_hooks() {
		if ( $this->id !== 'robokassa' && ! class_exists( 'WC_Subscriptions_Order' ) ) {
			return;
		}

		$gateway_ids = array( $this->id );

		foreach ( array_unique( array_filter( $gateway_ids ) ) as $gateway_id ) {
			if ( isset( self::$registered_subscription_hooks[ $gateway_id ] ) ) {
				continue;
			}

			add_action(
				'woocommerce_scheduled_subscription_payment_' . $gateway_id,
				array( $this, 'scheduled_subscription_payment' ),
				10,
				2
			);

			self::$registered_subscription_hooks[ $gateway_id ] = true;
		}
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled' => array(
				'title'   => 'Включить/Выключить',
				'type'    => 'checkbox',
				'label'   => $this->long_name,
				'default' => 'yes',
			),
		);
	}

	public function check_ipn() {
		$_REQUEST['robokassa'] = 'result';
		\robokassa_payment_wp_robokassa_checkPayment();
	}

	public function receipt_page( $order ) {
		robokassa_payment_createFormWC( $order, $this->id );
	}

	/**
	 * Проверяет доступность способа оплаты на текущем шаге оформления.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( get_option( 'robokassa_payment_wc_robokassa_enabled', 'no' ) !== 'yes' || ! parent::is_available() ) {
			return false;
		}

		if ( $this->is_subscription_context() && $this->id !== 'robokassa' ) {
			return false;
		}

		if ( ! function_exists( 'robokassa_get_optional_method_config_by_gateway' ) ) {
			return true;
		}

		$config = robokassa_get_optional_method_config_by_gateway( $this->id );

		if ( empty( $config ) || ! isset( $config['alias'] ) ) {
			return true;
		}

		if ( ! robokassa_is_optional_method_active( $config ) ) {
			return false;
		}

		$amount = $this->get_current_payment_amount();

		if ( $amount === null ) {
			return true;
		}

		return robokassa_is_amount_allowed_for_alias( $config['alias'], $amount );
	}

	/**
	 * Проверяет, относится ли текущий checkout к подписке.
	 *
	 * @return bool
	 */
	protected function is_subscription_context() {
		if ( function_exists( 'wcs_cart_contains_subscription' ) && wcs_cart_contains_subscription() ) {
			return true;
		}
		if ( is_callable( array( 'WC_Subscriptions_Cart', 'cart_contains_subscription' ) )
			&& \WC_Subscriptions_Cart::cart_contains_subscription() ) {
			return true;
		}

		if ( ! function_exists( 'wcs_order_contains_subscription' ) ) {
			return false;
		}

		$order_id = absint( get_query_var( 'order-pay' ) );

		if ( $order_id > 0 && wcs_order_contains_subscription( $order_id ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Возвращает сумму текущего платежа для проверки ограничений Robokassa.
	 *
	 * @return float|null
	 */
	protected function get_current_payment_amount() {
		$order_amount = $this->get_order_pay_amount();

		if ( $order_amount !== null ) {
			return $order_amount;
		}

		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$cart = WC()->cart;

		if ( ! is_object( $cart ) ) {
			return null;
		}

		if ( $cart instanceof \WC_Cart ) {
			return ( new Checkout() )->prospectiveAmount( $cart );
		}

		$total = $cart->get_total( 'edit' );

		if ( $total === '' || $total === null ) {
			return null;
		}

		if ( function_exists( 'robokassa_normalize_amount_value' ) ) {
			return robokassa_normalize_amount_value( $total );
		}

		return (float) $total;
	}

	/**
	 * Возвращает сумму заказа на странице оплаты заказа.
	 *
	 * @return float|null
	 */
	protected function get_order_pay_amount() {
		if ( ! function_exists( 'is_checkout_pay_page' ) || ! is_checkout_pay_page() ) {
			return null;
		}

		$order_id = absint( get_query_var( 'order-pay' ) );

		if ( $order_id <= 0 ) {
			return null;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- ключ заказа используется только для чтения суммы доступных способов оплаты
		$order_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

		if ( $order_key !== '' && $order->get_order_key() !== $order_key ) {
			return null;
		}

		$total = $order->get_total();

		if ( function_exists( 'robokassa_normalize_amount_value' ) ) {
			return robokassa_normalize_amount_value( $total );
		}

		return (float) $total;
	}

	/**
	 * @param $amount_to_charge float The amount to charge.
	 * @param $renewal_order WC_Order A WC_Order object created to record the renewal payment.
	 */
	public function scheduled_subscription_payment( $amount_to_charge, $renewal_order ) {
		$this->process_subscription_payment( $amount_to_charge, $renewal_order, true, false );
	}


	/**
	 * Выполняем процесс оплаты подписки
	 *
	 * @param float  $amount
	 * @param mixed  $renewal_order
	 * @param bool   $retry Should we retry the process?
	 * @param object $previous_error
	 */
	public function process_subscription_payment( $amount, $renewal_order, $retry = true, $previous_error = false ) {
		return ( new SubscriptionPaymentService() )->process( $amount, $renewal_order );
	}

	/**
	 * @param int $order_id
	 *
	 * @return array
	 */
	public function process_payment( $order_id ) {

		/** @var bool|WC_Order|WC_Refund $order */
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			\wc_add_notice( 'Robokassa: заказ для оплаты не найден.', 'error' );
			return array( 'result' => 'failure' );
		}
		if ( get_option( 'robokassa_payment_wc_robokassa_enabled', 'no' ) !== 'yes' || $this->enabled !== 'yes' ) {
			\wc_add_notice( 'Robokassa: выбранный способ оплаты отключён.', 'error' );
			return array( 'result' => 'failure' );
		}
		$config = \robokassa_get_optional_method_config_by_gateway( $this->id );
		if ( ! empty( $config['option'] ) && ( ! \robokassa_is_optional_method_active( $config )
			|| ! \robokassa_is_amount_allowed_for_alias( $config['alias'], $order->get_total() ) ) ) {
			\wc_add_notice( 'Robokassa: выбранный способ оплаты недоступен для суммы заказа.', 'error' );
			return array( 'result' => 'failure' );
		}
		try {
			\robokassa_payment_validate_receipt_quantities( $order );
		} catch ( \InvalidArgumentException $error ) {
			\wc_add_notice( $error->getMessage(), 'error' );
			return array( 'result' => 'failure' );
		}

		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_payment_url( true ),
		);
	}

	/**
	 * Создаёт полный или частичный возврат через штатный интерфейс WooCommerce.
	 *
	 * @param int        $order_id
	 * @param float|null $amount
	 * @param string     $reason
	 * @return bool|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$service = new RefundService(
			$this->getRefundApi(),
			function ( $order, $refundAmount, $refund ) {
				return $this->getRefundInvoiceItems( $order, $refundAmount, $refund );
			},
			function ( $order, $refundAmount, $refundReason ) {
				return $this->getMatchingWooRefund( $order, $refundAmount, $refundReason );
			}
		);
		return $service->process( $order_id, $amount, $reason );
	}

	/**
	 * Показывает автоматический возврат только когда Refund API настроено.
	 *
	 * @param \WC_Order $order
	 * @return bool
	 */
	public function can_refund_order( $order ) {
		return parent::can_refund_order( $order ) && ( new RefundService() )->canRefund( $order );
	}

	/** @return RefundApi */
	protected function getRefundApi() {
		return new RefundApi(
			get_option( 'robokassa_payment_MerchantLogin' ),
			get_option( 'robokassa_payment_shoppass2' ),
			get_option( 'robokassa_payment_shoppass3' )
		);
	}

	/**
	 * Формирует чек только когда WooCommerce уже создал позиции возврата и их
	 * сумма точно совпадает с суммой запроса. Иначе API выполняет денежный возврат
	 * без чека — это безопаснее, чем фискализировать угаданный состав товаров.
	 *
	 * @param \WC_Order $order
	 * @param float     $amount
	 * @return array
	 */
	protected function getRefundInvoiceItems( $order, $amount, $refund = null ) {
		$refund = $refund ?: $this->getMatchingWooRefund( $order, $amount, '' );
		return ( new ReceiptBuilder() )->buildRefundItems( $order, $refund, $amount );
	}

	/**
	 * Находит связанный WooCommerce refund; WooCommerce сохраняет его до вызова gateway API.
	 *
	 * @param \WC_Order $order
	 * @param float     $amount
	 * @param string    $reason
	 * @return object|null
	 */
	protected function getMatchingWooRefund( $order, $amount, $reason ) {
		return ( new RefundService() )->findRefund( $order, $amount, $reason );
	}
}
