<?php

namespace Robokassa\Payment;

class Checkout {
	const MARKUP_FEE_ID = 'robokassa-markup';

	public function registerHooks() {
		add_filter( 'woocommerce_default_payment_method', array( $this, 'defaultMethod' ) );
		add_action( 'woocommerce_blocks_loaded', array( $this, 'registerCartUpdate' ) );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'updateCheckoutPaymentMethod' ), 10, 2 );
	}

	public function addFees( \WC_Cart $cart ) {
		$woocommerce = function_exists( 'WC' ) ? WC() : null;
		$session     = is_object( $woocommerce ) ? $woocommerce->session : null;
		$markup      = (float) get_option( 'robokassa_patyment_markup', 0 );
		if ( get_option( 'robokassa_payment_wc_robokassa_enabled' ) !== 'yes' || ! is_finite( $markup ) || $markup <= 0 || ! is_object( $session ) ) {
			return;
		}
		$method   = $session->get( 'chosen_payment_method' );
		$registry = new PaymentMethodRegistry();
		$gatewaySettings = is_string( $method ) ? get_option( 'woocommerce_' . $method . '_settings', array() ) : array();
		if ( $registry->isKnown( $method ) && $registry->isActive( $registry->config( $method ) ) && ( $gatewaySettings['enabled'] ?? 'yes' ) === 'yes' ) {
			$cart->fees_api()->add_fee(
				array(
					'id'      => self::MARKUP_FEE_ID,
					'name'    => 'Наценка',
					'amount'  => $cart->get_cart_contents_total() * $markup / 100,
					'taxable' => false,
				)
			);
		}
	}

	public function defaultMethod( $method ) {
		if ( get_option( 'robokassa_payment_wc_robokassa_enabled' ) !== 'yes' ) {
			return $method;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- ссылка только выбирает проверенный шлюз, оформление защищает woocommerce
		$requested = isset( $_GET['payment_method'] ) && is_string( $_GET['payment_method'] )
			? strtolower( sanitize_text_field( wp_unslash( $_GET['payment_method'] ) ) ) : '';
		if ( $requested === '' && isset( $_GET['source'] ) && $_GET['source'] === 'robokassa_widget' ) {
			$requested = 'robokassa';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( $requested === '' ) {
			return $method;
		}
		$registry = new PaymentMethodRegistry();
		foreach ( $registry->all() as $config ) {
			$gatewaySettings = get_option( 'woocommerce_' . $config['gateway_id'] . '_settings', array() );
			if ( ( $requested === $config['gateway_id'] || $requested === strtolower( $config['alias'] ?? '' ) ) && $registry->isActive( $config ) && ( $gatewaySettings['enabled'] ?? 'yes' ) === 'yes' ) {
				return $config['gateway_id'];
			}
		}
		return $method;
	}

	public function registerCartUpdate() {
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => 'robokassa',
					'callback'  => array( $this, 'updatePaymentMethod' ),
				)
			);
		}
		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) && class_exists( '\Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema' ) ) {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
					'namespace'       => 'robokassa',
					'data_callback'   => array( $this, 'cartData' ),
					'schema_callback' => static function () {
						return array(
							'markup_applied'         => array(
								'type'     => 'string',
								'readonly' => true,
							),
							'markup_amount'          => array(
								'type'     => 'string',
								'readonly' => true,
							),
							'subscription_agreement' => array(
								'type'     => 'string',
								'readonly' => true,
							),
						);
					},
					'schema_type'     => ARRAY_A,
				)
			);
		}
	}

	public function cartData( ?\WC_Cart $cart = null ) {
		$cart    = $cart ?: ( function_exists( 'WC' ) && is_object( WC() ) ? WC()->cart : null );
		$applied = 0.0;
		$amount  = 0.0;
		if ( $cart instanceof \WC_Cart ) {
			foreach ( $cart->get_fees() as $fee ) {
				if ( $fee->id === self::MARKUP_FEE_ID ) {
					$applied += (float) ( $fee->total ?? $fee->amount );
				}
			}
			$markup = (float) get_option( 'robokassa_patyment_markup', 0 );
			if ( get_option( 'robokassa_payment_wc_robokassa_enabled' ) === 'yes' && is_finite( $markup ) && $markup > 0 ) {
				$amount = $cart->get_cart_contents_total() * $markup / 100;
			}
		}
		$decimals = (int) get_option( 'woocommerce_price_num_decimals', 2 );
		return array(
			'markup_applied'         => number_format( $applied, $decimals, '.', '' ),
			'markup_amount'          => number_format( $amount, $decimals, '.', '' ),
			'subscription_agreement' => $cart instanceof \WC_Cart ? $this->subscriptionAgreement() : '',
		);
	}

	private function subscriptionAgreement() {
		if ( get_option( 'robokassa_payment_wc_robokassa_enabled' ) !== 'yes' ) {
			return '';
		}
		$containsSubscription = ( function_exists( 'wcs_cart_contains_subscription' ) && wcs_cart_contains_subscription() )
			|| ( is_callable( array( 'WC_Subscriptions_Cart', 'cart_contains_subscription' ) ) && \WC_Subscriptions_Cart::cart_contains_subscription() );
		return $containsSubscription ? \robokassa_get_privacy_policy_text( '', 'checkout' ) : '';
	}

	public function prospectiveAmount( \WC_Cart $cart ) {
		$pricing = $this->cartData( $cart );
		return round( (float) $cart->get_total( 'edit' ) - (float) $pricing['markup_applied'] + (float) $pricing['markup_amount'], (int) get_option( 'woocommerce_price_num_decimals', 2 ) );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- сигнатура штатного хука woocommerce
	public function updateCheckoutPaymentMethod( $customer, $request ) {
		$markup = (float) get_option( 'robokassa_patyment_markup', 0 );
		if ( $request->get_method() !== 'POST' || rtrim( $request->get_route(), '/' ) !== '/wc/store/v1/checkout'
			|| get_option( 'robokassa_payment_wc_robokassa_enabled' ) !== 'yes' || ! is_finite( $markup ) || $markup <= 0 ) {
			return;
		}
		$before = $this->cartData();
		$this->updatePaymentMethod( array( 'payment_method' => $request->get_param( 'payment_method' ) ) );
		$after = $this->cartData();
		if ( $before['markup_applied'] !== $after['markup_applied'] ) {
			$this->invalidMethod( 'Способ оплаты изменил сумму заказа. Проверьте обновлённую корзину и подтвердите оформление ещё раз.', 'robokassa_cart_updated', 409 );
		}
	}

	public function updatePaymentMethod( $data ) {
		$woocommerce = function_exists( 'WC' ) ? WC() : null;
		$session     = is_object( $woocommerce ) ? $woocommerce->session : null;
		if ( ! is_array( $data ) || ! isset( $data['payment_method'] ) || ! is_string( $data['payment_method'] )
			|| ! is_object( $session ) || ! is_callable( array( $session, 'set' ) ) || ! is_callable( array( $session, 'get' ) )
			|| ! is_callable( array( $woocommerce, 'payment_gateways' ) ) ) {
			$this->invalidMethod( 'Robokassa: не удалось обновить выбранный способ оплаты.' );
		}
		$method = $data['payment_method'];
		$gatewayRegistry = $woocommerce->payment_gateways();
		$gateways        = is_object( $gatewayRegistry ) && is_callable( array( $gatewayRegistry, 'payment_gateways' ) ) ? $gatewayRegistry->payment_gateways() : array();
		if ( ! isset( $gateways[ $method ] ) || ! $gateways[ $method ] instanceof \WC_Payment_Gateway || $gateways[ $method ]->enabled !== 'yes' ) {
			$this->invalidMethod( 'Robokassa: выбранный способ оплаты недоступен.' );
		}
		$registry = new PaymentMethodRegistry();
		if ( $registry->isKnown( $method ) && ( get_option( 'robokassa_payment_wc_robokassa_enabled' ) !== 'yes' || ! $registry->isActive( $registry->config( $method ) ) ) ) {
			$this->invalidMethod( 'Robokassa: выбранный способ оплаты недоступен.' );
		}
		$previous = $session->get( 'chosen_payment_method' );
		$cart     = $woocommerce->cart;
		if ( ! $cart instanceof \WC_Cart ) {
			$this->invalidMethod( 'Robokassa: корзина для оплаты недоступна.' );
		}
		$session->set( 'chosen_payment_method', $method );
		try {
			$cart->calculate_totals();
			if ( ! $gateways[ $method ]->is_available() ) {
				$this->invalidMethod( 'Robokassa: выбранный способ оплаты недоступен для этой корзины.' );
			}
		} catch ( \Throwable $error ) {
			$session->set( 'chosen_payment_method', $previous );
			$cart->calculate_totals();
			throw $error;
		}
	}

	private function invalidMethod( $message, $code = 'robokassa_invalid_payment_method', $status = 400 ) {
		$class = '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException';
		if ( class_exists( $class ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- store api сериализует текст и код ошибки в json
			throw new $class( $code, $message, $status );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- обычное исключение не является html, текст экранируется при выводе
		throw new \InvalidArgumentException( $message, $status );
	}
}
