<?php

namespace Robokassa\Payment;

class ResultUrl2Handler {

	private $verifier;

	public function __construct( ?ResultUrl2Notification $verifier = null ) {
		$this->verifier = $verifier ?: new ResultUrl2Notification( get_option( 'robokassa_payment_MerchantLogin' ) );
	}

	public function process( $input ) {
		$data = $this->verifier->verify( $input );
		if ( is_wp_error( $data ) ) {
			\robokassa_payment_DEBUG( 'result2_verification_failed' );
			return new \WP_Error( 'robokassa_result2_bad_signature', 'BAD SIGN', 400 );
		}
		$invoice = isset( $data['invId'] ) && is_scalar( $data['invId'] ) ? (string) $data['invId'] : '';
		$orderId = (int) $invoice;
		if ( ! ctype_digit( $invoice ) || $orderId <= 0 || ltrim( $invoice, '0' ) !== (string) $orderId ) {
			return new \WP_Error( 'robokassa_result2_bad_invoice', 'INVALID INVOICE', 400 );
		}
		$lock = OrderOperationLock::acquire( $orderId, 'notification' );
		if ( is_wp_error( $lock ) ) {
			return new \WP_Error( 'robokassa_result2_busy', 'RETRY LATER', 503 );
		}
		try {
			$order = OrderOperationLock::freshOrder( $orderId );
			if ( ! $order instanceof \WC_Order ) {
				return new \WP_Error( 'robokassa_result2_order_missing', 'ORDER NOT FOUND', 404 );
			}
			if ( ! ( new PaymentMethodRegistry() )->isKnown( $order->get_payment_method() ) ) {
				return new \WP_Error( 'robokassa_result2_wrong_gateway', 'WRONG PAYMENT METHOD', 409 );
			}
			$contexts = new PaymentContext();
			$context  = $contexts->get( $order );

			$credentials = $contexts->credentials( $order );
			if ( is_wp_error( $credentials ) || ( $context !== null && ! empty( $context['test_mode'] ) ) ) {
				$reason  = is_wp_error( $credentials ) ? $credentials->get_error_message() : 'Сохранённый платёж создан в тестовом режиме, а ResultURL2 предназначен для боевых операций.';
				$message = 'Robokassa: уведомление ResultURL2 отклонено (PAYMENT CONTEXT MISMATCH). Причина: ' . $reason . ' Данные операции не изменены. Сверьте настройки и платёж в личном кабинете Robokassa.';
				NotificationNote::ensure( $order, 'result2_context_' . hash( 'sha256', $message ), $message );
				return new \WP_Error( 'robokassa_result2_wrong_context', 'PAYMENT CONTEXT MISMATCH', 409 );
			}
			$timestamp = (int) $data['_notificationTimestamp'];
			$previousTimestamp = (int) $order->get_meta( '_robokassa_result2_timestamp', true );
			$previousState     = (string) $order->get_meta( '_robokassa_result2_state', true );
			$operationKey      = (string) $order->get_meta( '_robokassa_operation_key', true );
			if ( $previousTimestamp > $timestamp || ( $previousState === 'OK' && $data['state'] === 'HOLD' ) ) {
				return 'OK' . $orderId;
			}
			if ( $operationKey !== '' && $operationKey !== (string) $data['opKey'] ) {
				$message = 'Robokassa: уведомление ResultURL2 отклонено (OPERATION MISMATCH). Идентификатор операции в уведомлении отличается от уже сохранённого для заказа. Исходная операция не заменена. Сверьте операции и возможную повторную оплату в личном кабинете Robokassa.';
				NotificationNote::ensure( $order, 'result2_operation_mismatch', $message );
				return new \WP_Error( 'robokassa_result2_operation_changed', 'OPERATION MISMATCH', 409 );
			}
			$order->update_meta_data( '_robokassa_operation_key', sanitize_text_field( $data['opKey'] ) );
			$order->update_meta_data( '_robokassa_payment_method', sanitize_text_field( $data['paymentMethod'] ?? '' ) );
			$order->update_meta_data( '_robokassa_result2_state', $data['state'] );
			$order->update_meta_data( '_robokassa_result2_timestamp', $timestamp );
			if ( method_exists( $order, 'set_transaction_id' ) && $order->get_transaction_id() === '' ) {
				$order->set_transaction_id( sanitize_text_field( $data['opKey'] ) );
			}
			$order->save();
			if ( $data['state'] === 'HOLD' && ! $order->get_date_paid( 'edit' ) && in_array( $order->get_status(), array( 'pending', 'on-hold' ), true ) ) {
				$expiresAt = (int) $order->get_meta( '_robokassa_hold_expires_at', true );
				if ( $expiresAt <= 0 ) {
					$expiresAt = time() + 5 * 24 * HOUR_IN_SECONDS;
					$order->update_meta_data( '_robokassa_hold_expires_at', $expiresAt );
					$order->save_meta_data();
					$order->add_order_note( 'Robokassa: средства зарезервированы и ожидают подтверждения списания.' );
				}
				$args = array( $orderId );
				if ( ! wp_next_scheduled( 'robokassa_cancel_payment_event', $args ) ) {
					if ( wp_schedule_single_event( $expiresAt, 'robokassa_cancel_payment_event', $args ) === false ) {
						throw new \RuntimeException( 'hold expiration was not scheduled' );
					}
				}
				if ( $order->get_status() === 'pending' && ! $order->update_status( 'on-hold' ) ) {
					throw new \RuntimeException( 'hold status was not saved' );
				}
			}
			return 'OK' . $orderId;
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'robokassa_result2_failed', 'RETRY LATER', 503 );
		} finally {
			$lock->release();
		}
	}
}
