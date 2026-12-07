<?php

namespace Robokassa\Payment;

class SubscriptionPaymentService {

	const META_KEY = '_robokassa_subscription_payment';

	public static function withoutOperationData( $data ) {
		if ( ! is_array( $data ) ) {
			return $data; }
		foreach ( array(
			'_robokassa_payment_context',
			'_robokassa_operation_key',
			'_robokassa_payment_method',
			'_robokassa_result_processed',
			'_robokassa_result_progress',
			'_robokassa_result_note',
			'_robokassa_result2_state',
			'_robokassa_result2_timestamp',
			'_robokassa_hold_expires_at',
			'_robokassa_hold_action',
			'_robokassa_second_receipt_sent',
			'_robokassa_second_receipt_state',
			'_robokassa_second_receipt_operation_id',
			'_robokassa_second_receipt_response',
			'_robokassa_refund_requests',
			'_robokassa_refund_attempts',
			'_robokassa_refund_uncertain',
			'_robokassa_sms_1',
			'_robokassa_sms_2',
			'_robokassa_subscription_payment',
		) as $key ) {
			unset( $data[ $key ] );
		}
		return $data;
	}

	public static function prepareRenewal( $order, $subscription = null ) {
		if ( ! $order instanceof \WC_Order ) {
			return $order;
		}
		$method = $order->get_payment_method();
		if ( $method === '' && $subscription instanceof \WC_Order ) {
			$method = $subscription->get_payment_method();
		}
		if ( ! ( new PaymentMethodRegistry() )->isKnown( $method ) ) {
			return $order;
		}
		// обработчик оплаты мог сохранить контекст через другой экземпляр заказа
		$order->read_meta_data( true );
		if ( $order->get_meta( PaymentContext::META_KEY, true ) !== '' || $order->get_meta( self::META_KEY, true ) !== '' ) {
			return $order;
		}
		foreach ( $order->get_items() as $item ) {
			$item->delete_meta_data( MarkingManager::ORDER_ITEM_CODES_META_KEY );
			$item->delete_meta_data( MarkingManager::ORDER_ITEM_REQUIRED_META_KEY );
			$item->delete_meta_data( OrderItemSnapshot::META_KEY );
			( new OrderItemSnapshot() )->capture( $item );
			$item->save();
		}
		return $order;
	}

	public function process( $amount, $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'robokassa_subscription_order_missing', 'Robokassa: заказ повторного платежа не найден.' );
		}
		$lock = OrderOperationLock::acquire( $order->get_id(), 'subscription' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$order = OrderOperationLock::freshOrder( $order->get_id() );
			if ( ! $order instanceof \WC_Order ) {
				return new \WP_Error( 'robokassa_subscription_order_missing', 'Robokassa: заказ повторного платежа не найден.' );
			}
			try {
				\robokassa_payment_validate_receipt_quantities( $order );
				$receipt = ( new ReceiptBuilder() )->buildSubscription( $order );
			} catch ( \InvalidArgumentException $error ) {
				$order->add_order_note( 'Платёж по подписке не отправлен. ' . $error->getMessage() );
				return new \WP_Error( 'robokassa_subscription_invalid_receipt', $error->getMessage() );
			}
			if ( ! is_numeric( $amount ) || ! is_finite( (float) $amount ) || (float) $amount <= 0
				|| wc_format_decimal( $amount, 2 ) !== wc_format_decimal( $order->get_total(), 2 ) ) {
				$order->add_order_note( 'Robokassa: сумма повторного платежа не соответствует сумме заказа. Проверьте заказ перед повтором.' );
				return new \WP_Error( 'robokassa_subscription_invalid_amount', 'Robokassa: некорректная сумма повторного платежа.' );
			}
			$previous = $order->get_meta( self::META_KEY, true );
			if ( is_array( $previous ) && in_array( $previous['status'] ?? '', array( 'attempted', 'accepted', 'uncertain' ), true ) ) {
				return ( $previous['status'] ?? '' ) === 'accepted' ? true
					: new \WP_Error( 'robokassa_subscription_check_required', 'Robokassa: результат предыдущей попытки неизвестен. Проверьте оплату перед повтором.' );
			}
			$contextService = class_exists( PaymentContext::class ) ? new PaymentContext() : null;
			if ( $contextService ) {
				$context = $contextService->prepare( $order, $order->get_payment_method(), $receipt );
				if ( is_wp_error( $context ) ) {
					$order->add_order_note( $context->get_error_message() );
					return $context;
				}
				$credentials = $contextService->credentials( $order );
				if ( is_wp_error( $credentials ) ) {
					$order->add_order_note( $credentials->get_error_message() );
					return $credentials;
				}
				$receipt = isset( $context['receipt'] ) && is_array( $context['receipt'] ) ? $context['receipt'] : $receipt;
				$isTest  = ! empty( $context['test_mode'] );
			} else {
				$credentials = array(
					'login' => get_option( 'robokassa_payment_MerchantLogin' ),
					'pass1' => \getRobokassaPasses()['pass1'],
					'pass2' => \getRobokassaPasses()['pass2'],
				);
				$isTest      = get_option( 'robokassa_payment_test_onoff' ) === 'true';
			}
			if ( $isTest ) {
				$order->add_order_note( 'Robokassa: автоматический повторный платёж не отправлен. Merchant/Recurring не поддерживает тестовый режим.' );
				return new \WP_Error( 'robokassa_subscription_test_unsupported', 'Robokassa: повторный платёж недоступен в тестовом режиме.' );
			}
			$subscriptions = function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ? wcs_get_subscriptions_for_renewal_order( $order ) : array();
			$subscription  = $subscriptions ? reset( $subscriptions ) : null;
			$parent        = is_object( $subscription ) && is_callable( array( $subscription, 'get_parent' ) ) ? $subscription->get_parent() : null;
			if ( ! $parent instanceof \WC_Order || $parent->get_id() <= 0 ) {
				$order->add_order_note( 'Robokassa: повторный платёж не отправлен. Исходный заказ подписки не найден.' );
				return new \WP_Error( 'robokassa_subscription_parent_missing', 'Robokassa: исходный платёж подписки не найден.' );
			}
			if ( $contextService ) {
				$parentContext     = $contextService->get( $parent );
				$parentCredentials = $contextService->credentials( $parent );
				if ( is_wp_error( $parentCredentials ) || ( $parentContext !== null && (
					$parentContext['merchant'] !== $context['merchant'] || $parentContext['country'] !== $context['country']
					|| $parentContext['test_mode'] !== $context['test_mode'] ) ) ) {
					$order->add_order_note( 'Robokassa: повторный платёж не отправлен. Магазин, регион или режим исходного платежа отличается от текущего. Проверьте настройки подписки.' );
					return new \WP_Error( 'robokassa_subscription_parent_context_mismatch', 'Robokassa: параметры исходного платежа подписки изменились.' );
				}
			}
			$api   = new RobokassaPayAPI( $credentials['login'], $credentials['pass1'], $credentials['pass2'] );
			$data  = $api->getRecurringPaymentData( $order->get_id(), $parent->get_id(), wc_format_decimal( $amount, 2 ), $receipt, 'Оплата подписки' );
			$state = array(
				'version'      => 1,
				'status'       => 'attempted',
				'attempted_at' => time(),
			);
			$this->saveState( $order, $state );
			$host     = ( new ReceiptBuilder() )->country( $order ) === 'KZ' ? 'https://auth.robokassa.kz' : 'https://auth.robokassa.ru';
			$response = wp_remote_post(
				$host . '/Merchant/Recurring',
				array(
					'timeout'     => 30,
					'redirection' => 0,
					'headers'     => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
					'body'        => http_build_query( $data ),
				)
			);
			$body     = ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) === 200 ? trim( wp_remote_retrieve_body( $response ) ) : '';
			$state['status'] = preg_match( '/^OK\+?' . $order->get_id() . '$/iD', $body ) === 1 ? 'accepted' : 'uncertain';
			$this->saveState( $order, $state );
			$order->add_order_note(
				$state['status'] === 'accepted'
				? 'Robokassa: повторный платёж принят. Итог оплаты ожидается через ResultURL.'
				: 'Robokassa: результат повторного платежа неизвестен. Проверьте оплату перед повтором.'
			);
			return $state['status'] === 'accepted' ? true : new \WP_Error( 'robokassa_subscription_uncertain', 'Robokassa: повторный платёж не подтверждён.' );
		} catch ( \Throwable $error ) {
			$order->add_order_note( 'Robokassa: повторный платёж не подтверждён. Проверьте оплату перед повтором.' );
			return new \WP_Error( 'robokassa_subscription_uncertain', 'Robokassa: повторный платёж не подтверждён.' );
		} finally {
			$lock->release();
		}
	}

	private function saveState( \WC_Order $order, array $state ) {
		$order->update_meta_data( self::META_KEY, $state );
		$order->save_meta_data();
		$order->read_meta_data( true );
		if ( $order->get_meta( self::META_KEY, true ) !== $state ) {
			throw new \RuntimeException( 'subscription payment state was not saved' );
		}
	}
}
