<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class WC_Robokassa_Blocks extends AbstractPaymentMethodType {

	/**
	 * @var string
	 */
	protected $name;

	/**
	 * @var string
	 */
	private $gateway_id;

	/**
	 * @var \WC_Payment_Gateway|null
	 */
	private $gateway_instance;

	/**
	 * @param string $gateway_id
	 */
	public function __construct( $gateway_id ) {
		$this->gateway_id = $gateway_id;
		$this->name       = $gateway_id;
	}

	/**
	 * Инициализация настроек метода оплаты.
	 *
	 * @return void
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_' . $this->gateway_id . '_settings', array() );
	}

	/**
	 * Регистрирует скрипт интеграции блока оплаты.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		$handles = array( 'robokassa-blocks-integration' );
		$has_payment_graph = $this->has_payment_graph();

		if ( $has_payment_graph && ! wp_script_is( 'robokassa-badge-widget', 'registered' ) ) {
			wp_register_script(
				'robokassa-badge-widget',
				'https://auth.robokassa.ru/Merchant/bundle/robokassa-iframe-badge.js',
				array(),
					// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- версия внешнего скрипта управляется провайдером, лишний параметр ver не передаём
				null,
				true
			);
		}

		if ( ! wp_script_is( 'robokassa-blocks-integration', 'registered' ) ) {
			wp_register_script(
				'robokassa-blocks-integration',
				plugins_url( 'assets/js/robokassa-blocks.js', ROBOKASSA_PLUGIN_FILE ),
				array(
					'wc-blocks-registry',
					'wc-settings',
					'wc-blocks-checkout',
					'wp-element',
					'wp-html-entities',
					'wp-i18n',
					'wp-data',
				),
				filemtime( ROBOKASSA_PLUGIN_DIR . '/assets/js/robokassa-blocks.js' ),
				true
			);
			$methods = array_map(
				static function ( $config ) {
					return array_intersect_key( $config, array_flip( array( 'gateway_id', 'alias', 'title' ) ) );
				},
				( new \Robokassa\Payment\PaymentMethodRegistry() )->all()
			);
			wp_localize_script( 'robokassa-blocks-integration', 'robokassaPaymentMethods', $methods );
		}

		if ( $has_payment_graph ) {
			array_unshift( $handles, 'robokassa-badge-widget' );
		}

		return $handles;
	}

	/**
	 * Возвращает данные для блока метода оплаты.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$gateway     = $this->get_gateway_instance();
		$title       = get_option( 'RobokassaOrderPageTitle_' . $this->gateway_id, null );
		$description = get_option( 'RobokassaOrderPageDescription_' . $this->gateway_id, null );

		if ( ( $title === null || $title === '' ) && $gateway ) {
			$title = $gateway->title;
		}

		if ( ( $description === null || $description === '' ) && $gateway ) {
			$description = $gateway->description;
		} elseif ( function_exists( 'robokassa_append_payment_graph_to_description' ) ) {
			$description = robokassa_append_payment_graph_to_description( $description, $this->gateway_id );
		}

		return array(
			'title'       => $title,
			'description' => wp_kses_post( (string) $description ),
			'supports'    => $this->get_gateway_supports(),
			'limits'      => $this->get_amount_limits(),
			'markup'      => (float) get_option( 'robokassa_patyment_markup', 0 ),
		);
	}

	/**
	 * Проверяет активность метода оплаты в блочном чекауте.
	 *
	 * @return bool
	 */
	public function is_active() {
		$gateway = $this->get_gateway_instance();

		if ( ! $gateway ) {
			return false;
		}

		if ( property_exists( $gateway, 'enabled' ) && 'yes' !== $gateway->enabled ) {
			return false;
		}

		if ( 'yes' !== ( $this->settings['enabled'] ?? 'yes' ) ) {
			return false;
		}

		$registry = new \Robokassa\Payment\PaymentMethodRegistry();
		return get_option( 'robokassa_payment_wc_robokassa_enabled' ) === 'yes'
			&& $registry->isActive( $registry->config( $this->gateway_id ) );
	}

	/**
	 * Возвращает поддерживаемые возможности метода оплаты.
	 *
	 * @return array
	 */
	private function get_gateway_supports() {
		$gateway = $this->get_gateway_instance();

		if ( ! $gateway || ! is_array( $gateway->supports ) ) {
			return array();
		}

		return array_values( $gateway->supports );
	}

	/**
	 * Проверяет, нужен ли методу внешний скрипт графика оплат.
	 *
	 * @return bool
	 */
	private function has_payment_graph() {
		if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
			return false;
		}

		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return false;
		}

		if ( get_option( 'robokassa_graph_enabled', 'true' ) !== 'true' ) {
			return false;
		}

		if ( ! function_exists( 'robokassa_get_payment_graph_method' ) ) {
			return false;
		}

		return robokassa_get_payment_graph_method( $this->gateway_id ) !== '';
	}

	/**
	 * Возвращает экземпляр класса платёжного шлюза.
	 *
	 * @return \WC_Payment_Gateway|null
	 */
	private function get_gateway_instance() {
		if ( $this->gateway_instance instanceof \WC_Payment_Gateway ) {
			return $this->gateway_instance;
		}

		if ( function_exists( 'WC' ) ) {
			$gateways = WC()->payment_gateways();

			if ( $gateways && method_exists( $gateways, 'payment_gateways' ) ) {
				foreach ( (array) $gateways->payment_gateways() as $gateway ) {
					if ( $gateway instanceof \WC_Payment_Gateway && $gateway->id === $this->gateway_id ) {
						$this->gateway_instance = $gateway;
						return $this->gateway_instance;
					}
				}
			}
		}

		return $this->gateway_instance instanceof \WC_Payment_Gateway
			? $this->gateway_instance
			: null;
	}

	private function get_amount_limits() {
		$config  = ( new \Robokassa\Payment\PaymentMethodRegistry() )->config( $this->gateway_id );
		$details = isset( $config['alias'] ) ? robokassa_get_currency_alias_details( $config['alias'] ) : array();
		return array(
			'min' => isset( $details['MinValue'] ) ? robokassa_normalize_amount_value( $details['MinValue'] ) : null,
			'max' => isset( $details['MaxValue'] ) ? robokassa_normalize_amount_value( $details['MaxValue'] ) : null,
		);
	}
}
