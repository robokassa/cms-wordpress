<?php

namespace Robokassa\Payment;

class RefundService {

	private const INSUFFICIENT_OPERATION_FUNDS_MESSAGE = 'Robokassa отклонила возврат: NotEnoughOperationFunds. Сверьте сумму оплаты, выполненные возвраты и доступный остаток операции в личном кабинете Robokassa перед повторной отправкой.';

	private $api;
	private $receiptBuilder;
	private $refundFinder;

	public function __construct( ?RefundApi $api = null, ?callable $receiptBuilder = null, ?callable $refundFinder = null ) {
		$this->api = $api;
		$this->receiptBuilder = $receiptBuilder;
		$this->refundFinder   = $refundFinder;
	}

	public function canRefund( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return false; }
		$context = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->get( $order ) : null;
		if ( ( $context['country'] ?? get_option( 'robokassa_country_code', 'RU' ) ) !== 'RU'
			|| ( is_array( $context ) ? ! empty( $context['test_mode'] ) : get_option( 'robokassa_payment_test_onoff' ) === 'true' ) ) {
			return false;
		}
		$credentials = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->credentials( $order )
			: array( 'pass3' => get_option( 'robokassa_payment_shoppass3' ) );
		return ! is_wp_error( $credentials ) && (string) $credentials['pass3'] !== '';
	}

	public function process( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'robokassa_refund_order_not_found', 'Заказ для возврата не найден.' );
		}

		$context = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->get( $order ) : null;
		if ( ( $context['country'] ?? get_option( 'robokassa_country_code', 'RU' ) ) !== 'RU' ) {
			return new \WP_Error( 'robokassa_refund_country_unsupported', 'API возвратов доступно только для Robokassa Россия.' );
		}

		if ( is_array( $context ) ? ! empty( $context['test_mode'] ) : get_option( 'robokassa_payment_test_onoff' ) === 'true' ) {
			return new \WP_Error( 'robokassa_refund_test_unsupported', 'API возвратов Robokassa не поддерживает тестовые платежи.' );
		}

		$paidTotal = ( new PaymentContext() )->paidAmount( $order );
		$amount    = $amount === null ? $paidTotal : $amount;
		if ( ! is_numeric( $amount ) || ! is_finite( (float) $amount ) || (float) $amount <= 0
			|| (float) $amount > $paidTotal || abs( (float) $amount * 100 - round( (float) $amount * 100 ) ) > 0.000001 ) {
			return new \WP_Error( 'robokassa_refund_invalid_amount', 'Указана некорректная сумма возврата Robokassa.' );
		}
		$amount = (float) $amount;

		if ( class_exists( PaymentContext::class ) ) {
			$credentials = ( new PaymentContext() )->credentials( $order );
			if ( is_wp_error( $credentials ) ) {
				return $credentials; }
		}
		$lock = OrderOperationLock::acquire( $order_id, 'refund' );
		if ( is_wp_error( $lock ) ) {
			return $lock; }
		try {
			$order = OrderOperationLock::freshOrder( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				return new \WP_Error( 'robokassa_refund_order_not_found', 'Заказ для возврата не найден.' );
			}
			$api       = $this->getRefundApi();
			$wooRefund = $this->refundFinder !== null
				? ( $this->refundFinder )( $order, $amount, $reason ) : $this->findRefund( $order, $amount, $reason );
			if ( $wooRefund && (string) $wooRefund->get_meta( '_robokassa_refund_request_id', true ) !== '' ) {
				// повторный вызов WooCommerce для уже отправленного возврата
				return true;
			}
			try {
				$invoiceItems = $this->receiptBuilder !== null
					? ( $this->receiptBuilder )( $order, $amount, $wooRefund ) : $this->buildReceipt( $order, $amount, $wooRefund );
			} catch ( \InvalidArgumentException $error ) {
				$order->add_order_note( 'Robokassa: возврат не отправлен. ' . $error->getMessage() );
				return new \WP_Error( 'robokassa_refund_invalid_receipt', $error->getMessage() );
			}
			$operationKey = (string) $order->get_meta( '_robokassa_operation_key', true );

			if ( $operationKey === '' ) {
				$operationKey = $api->getOperationKey( $order_id );
				if ( is_wp_error( $operationKey ) ) {
					return $operationKey;
				}
				$order->update_meta_data( '_robokassa_operation_key', $operationKey );
				$order->save();
			}

			$fingerprint = hash(
				'sha256',
				implode(
					'|',
					array(
						(int) $order_id,
						$wooRefund ? (int) $wooRefund->get_id() : 0,
						wc_format_decimal( $amount, 2 ),
						(string) $reason,
						wp_json_encode( $invoiceItems ),
					)
				)
			);
			$uncertain   = $order->get_meta( '_robokassa_refund_uncertain', true );
			if ( is_array( $uncertain ) && ! empty( $uncertain ) ) {
				return new \WP_Error(
					'robokassa_refund_submission_uncertain',
					'Предыдущая отправка этого возврата завершилась без однозначного ответа. Проверьте возврат в личном кабинете Robokassa перед повтором.'
				);
			}

			$attempts = $order->get_meta( '_robokassa_refund_attempts', true );
			$attempts = is_array( $attempts ) ? $attempts : array();
			if ( isset( $attempts[ $fingerprint ] ) ) {
				$previous = $attempts[ $fingerprint ];
				if ( ( $previous['status'] ?? '' ) === 'accepted' && ! empty( $previous['request_id'] ) ) {
					return true; }
				if ( in_array( $previous['status'] ?? '', array( 'attempted', 'uncertain' ), true ) ) {
					return new \WP_Error( 'robokassa_refund_submission_uncertain', 'Robokassa: проверьте результат предыдущего возврата перед повтором.' );
				}
			}
			foreach ( $attempts as $attempt ) {
				if ( is_array( $attempt ) && in_array( $attempt['status'] ?? '', array( 'attempted', 'uncertain' ), true ) ) {
					return new \WP_Error( 'robokassa_refund_submission_uncertain', 'Robokassa: результат предыдущего возврата неизвестен. Проверьте его перед созданием нового возврата.' );
				}
			}
			$requests = $order->get_meta( '_robokassa_refund_requests', true );
			$requests = is_array( $requests ) ? $requests : array();
			$reserved = 0.0;
			foreach ( $requests as $request ) {
				if ( is_array( $request ) && ( $request['status'] ?? '' ) !== 'canceled' ) {
					$reserved += (float) ( $request['amount'] ?? 0 );
				}
			}
			$paidTotal = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->paidAmount( $order ) : (float) $order->get_total();
			if ( $reserved + $amount > $paidTotal + 0.005 ) {
				return new \WP_Error( 'robokassa_refund_amount_exceeded', 'Robokassa: сумма возвратов превышает сумму платежа.' );
			}
			$refundSum = $amount;
			if ( $reserved === 0.0 && abs( $paidTotal - $amount ) <= 0.005 ) {
				$refundSum = null;
			}
			$attempts[ $fingerprint ] = array(
				'status'       => 'attempted',
				'refund_id'    => $wooRefund ? (int) $wooRefund->get_id() : 0,
				'amount'       => $amount,
				'refund_sum'   => $refundSum,
				'attempted_at' => time(),
			);
			$this->saveAttempts( $order, $attempts );
			$result = $api->create( $operationKey, $refundSum, $invoiceItems );

			if ( is_wp_error( $result ) ) {
				$errorData = $result->get_error_data();
				$status    = is_array( $errorData ) && isset( $errorData['status'] ) ? (int) $errorData['status'] : 0;
				$definitelyRejected      = in_array(
					$result->get_error_code(),
					array(
						'robokassa_refund_password3_missing',
						'robokassa_refund_credentials_missing',
					),
					true
				);
				$responseCouldBeAccepted = $status === 0 || $status >= 500 || ( $status >= 200 && $status < 300 );
				if ( ! $definitelyRejected && $responseCouldBeAccepted ) {
					$order->update_meta_data(
						'_robokassa_refund_uncertain',
						array(
							'fingerprint' => $fingerprint,
							'expires_at'  => time() + HOUR_IN_SECONDS,
							'error'       => $result->get_error_message(),
						)
					);
					$order->add_order_note( 'Robokassa: результат отправки возврата неизвестен. Перед повтором проверьте личный кабинет, чтобы не вернуть деньги дважды.' );
					$order->save();
				}
				$attempts[ $fingerprint ]['status'] = ! $definitelyRejected && $responseCouldBeAccepted ? 'uncertain' : 'rejected';
				if ( $status >= 400 && $status < 500 && strpos( $result->get_error_message(), 'NotEnoughOperationFunds' ) !== false ) {
					$attempts[ $fingerprint ]['error_code'] = 'NotEnoughOperationFunds';
					$result = new \WP_Error( $result->get_error_code(), self::INSUFFICIENT_OPERATION_FUNDS_MESSAGE, $result->get_error_data() );
				}
				$this->saveAttempts( $order, $attempts );
				return $result;
			}

			if ( ! is_array( $result ) || ( $result['success'] ?? null ) !== true || ! is_string( $result['requestId'] ?? null ) || trim( $result['requestId'] ) === '' ) {
				$message = ! empty( $result['message'] ) ? (string) $result['message'] : 'Robokassa отклонила заявку на возврат.';
				$attempts[ $fingerprint ]['status'] = is_array( $result ) && ( $result['success'] ?? null ) === false ? 'rejected' : 'uncertain';
				if ( $message === 'NotEnoughOperationFunds' ) {
					$attempts[ $fingerprint ]['error_code'] = $message;
					$message = self::INSUFFICIENT_OPERATION_FUNDS_MESSAGE;
				}
				$this->saveAttempts( $order, $attempts );
				return new \WP_Error( 'robokassa_refund_' . $attempts[ $fingerprint ]['status'], $message );
			}

			$requestId = sanitize_text_field( $result['requestId'] );
			$attempts[ $fingerprint ]['status']     = 'accepted';
			$attempts[ $fingerprint ]['request_id'] = $requestId;
			$requests = $order->get_meta( '_robokassa_refund_requests', true );
			$requests = is_array( $requests ) ? $requests : array();
			$requests[ $requestId ] = array(
				'amount'     => $amount,
				'reason'     => sanitize_text_field( $reason ),
				'refund_id'  => $wooRefund ? (int) $wooRefund->get_id() : 0,
				'is_full'    => $refundSum === null,
				'status'     => 'processing',
				'attempts'   => 0,
				'created_at' => current_time( 'mysql' ),
			);
			$order->update_meta_data( '_robokassa_refund_requests', $requests );
			$order->update_meta_data( '_robokassa_refund_attempts', $attempts );
			$this->saveAttempts( $order, $attempts );
			if ( method_exists( $order, 'delete_meta_data' ) ) {
				$order->delete_meta_data( '_robokassa_refund_uncertain' );
			}
			if ( $wooRefund ) {
				$wooRefund->update_meta_data( '_robokassa_refund_request_id', $requestId );
				$wooRefund->update_meta_data( '_robokassa_refund_status', 'processing' );
				$wooRefund->save();
			}
			$order->add_order_note(
				sprintf(
					'Robokassa: заявка на возврат %s принята. ID заявки: %s%s',
					wc_format_decimal( $amount, 2 ),
					$requestId,
					empty( $invoiceItems ) ? ' (без формирования фискального чека)' : ''
				)
			);
			$order->save();

			if ( function_exists( 'robokassa_schedule_refund_status_check' ) ) {
				robokassa_schedule_refund_status_check( $order_id, $requestId, MINUTE_IN_SECONDS );
			}

			return true;
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'robokassa_refund_submission_uncertain', 'Robokassa: результат отправки возврата не подтверждён. Проверьте операцию перед повтором.' );
		} finally {
			$lock->release();
		}
	}

	public function checkStatus( $order_id, $request_id ) {
		$lock = OrderOperationLock::acquire( $order_id, 'refund' );
		if ( is_wp_error( $lock ) ) {
			return $lock; }
		try {
			$order = OrderOperationLock::freshOrder( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				return;
			}

			$requests = $order->get_meta( '_robokassa_refund_requests', true );
			$requests = is_array( $requests ) ? $requests : array();

			if ( ! isset( $requests[ $request_id ] ) ) {
				return;
			}
			$current_status = isset( $requests[ $request_id ]['status'] ) ? $requests[ $request_id ]['status'] : '';
			if ( in_array( $current_status, array( 'finished', 'canceled' ), true ) ) {
				return;
			}

			if ( class_exists( PaymentContext::class ) ) {
				$credentials = ( new PaymentContext() )->credentials( $order );
				if ( is_wp_error( $credentials ) ) {
					return $credentials; }
			}
			$api    = $this->getRefundApi();
			$result = $api->getState( $request_id );

			$requests[ $request_id ]['attempts'] = isset( $requests[ $request_id ]['attempts'] )
				? (int) $requests[ $request_id ]['attempts'] + 1
				: 1;
			$max_attempts = (int) apply_filters( 'robokassa_refund_status_max_attempts', 24 );
			$next_delay   = robokassa_refund_status_check_delay( $requests[ $request_id ]['attempts'] );

			if ( ! is_wp_error( $result ) && ( ! is_array( $result ) || ! is_string( $result['requestId'] ?? null ) || $result['requestId'] !== (string) $request_id ) ) {
				$result = new \WP_Error( 'robokassa_refund_state_mismatch', 'Robokassa: получен статус другого возврата.' );
			}
			if ( ! is_wp_error( $result ) && ( ! is_string( $result['label'] ?? null ) || ! in_array( $result['label'], array( 'processing', 'finished', 'canceled' ), true ) ) ) {
				$result = new \WP_Error( 'robokassa_refund_state_invalid', 'Robokassa: получен неизвестный статус возврата.' );
			}
			if ( ! is_wp_error( $result ) && ( ! isset( $result['amount'] ) || ! is_numeric( $result['amount'] )
				|| ! is_finite( (float) $result['amount'] ) || abs( (float) $result['amount'] - (float) $requests[ $request_id ]['amount'] ) > 0.005 ) ) {
				$result = new \WP_Error( 'robokassa_refund_state_amount_mismatch', 'Robokassa: сумма статуса возврата отсутствует или не соответствует заявке.' );
			}

			if ( is_wp_error( $result ) ) {
				$requests[ $request_id ]['last_error'] = $result->get_error_message();
				$order->update_meta_data( '_robokassa_refund_requests', $requests );
				$order->save();
				if ( $requests[ $request_id ]['attempts'] < $max_attempts ) {
					robokassa_schedule_refund_status_check( $order_id, $request_id, $next_delay );
				} else {
					$order->add_order_note( 'Robokassa: не удалось автоматически получить итоговый статус возврата. ID заявки: ' . $request_id );
					$order->save();
				}
				return;
			}

			$status = isset( $result['label'] ) ? sanitize_text_field( $result['label'] ) : '';
			$requests[ $request_id ]['status']     = $status;
			$requests[ $request_id ]['checked_at'] = current_time( 'mysql' );
			$order->update_meta_data( '_robokassa_refund_requests', $requests );
			$refund_id = isset( $requests[ $request_id ]['refund_id'] ) ? absint( $requests[ $request_id ]['refund_id'] ) : 0;
			$refund    = $refund_id > 0 ? wc_get_order( $refund_id ) : false;
			if ( $refund instanceof \WC_Order_Refund ) {
				$refund->update_meta_data( '_robokassa_refund_status', $status );
				$refund->save();
			}

			if ( $status === 'finished' ) {
				if ( $this->isFullyRefunded( $order, $requests )
					&& robokassa_payment_is_gateway_order( $order )
					&& $order->get_status() !== 'refunded'
				) {
					$order->update_status( 'refunded' );
				}
				$order->add_order_note( 'Robokassa: возврат успешно завершён. ID заявки: ' . $request_id );
			} elseif ( $status === 'canceled' ) {
				$order->add_order_note( 'Robokassa: возврат отменён. Проверьте заказ и верните локальный возврат WooCommerce вручную. ID заявки: ' . $request_id );
			} elseif ( $requests[ $request_id ]['attempts'] < $max_attempts ) {
				robokassa_schedule_refund_status_check( $order_id, $request_id, $next_delay );
			} else {
				$order->add_order_note( 'Robokassa: автоматическая проверка возврата остановлена. Проверьте статус вручную. ID заявки: ' . $request_id );
			}

			$order->save();
		} finally {
			$lock->release();
		}
	}

	private function isFullyRefunded( \WC_Order $order, array $requests ) {
		$finished = 0.0;
		foreach ( $requests as $request ) {
			if ( ! is_array( $request ) || ! in_array( $request['status'] ?? '', array( 'finished', 'canceled' ), true ) ) {
				return false;
			}
			if ( $request['status'] === 'finished' ) {
				$finished += (float) ( $request['amount'] ?? 0 );
			}
		}
		$uncertain = $order->get_meta( '_robokassa_refund_uncertain', true );
		if ( is_array( $uncertain ) && $uncertain ) {
			return false;
		}
		$attempts = $order->get_meta( '_robokassa_refund_attempts', true );
		foreach ( is_array( $attempts ) ? $attempts : array() as $attempt ) {
			if ( is_array( $attempt ) && in_array( $attempt['status'] ?? '', array( 'attempted', 'uncertain' ), true ) ) {
				return false;
			}
		}
		$paidTotal  = ( new PaymentContext() )->paidAmount( $order );
		$localTotal = method_exists( $order, 'get_total_refunded' ) ? (float) $order->get_total_refunded() : 0.0;
		return $paidTotal > 0 && ( $finished >= $paidTotal - 0.005 || $localTotal >= $paidTotal - 0.005 );
	}

	private function saveAttempts( \WC_Order $order, array $attempts ) {
		$order->update_meta_data( '_robokassa_refund_attempts', $attempts );
		$order->save_meta_data();
		$order->read_meta_data( true );
		if ( $order->get_meta( '_robokassa_refund_attempts', true ) !== $attempts ) {
			throw new \RuntimeException( 'refund attempt was not saved' ); }
	}

	private function getRefundApi() {
		return $this->api ?: new RefundApi( get_option( 'robokassa_payment_MerchantLogin' ), get_option( 'robokassa_payment_shoppass2' ), get_option( 'robokassa_payment_shoppass3' ) );
	}

	public function buildReceipt( $order, $amount, $refund = null ) {
		$refund = $refund ?: $this->findRefund( $order, $amount, '' );
		return ( new ReceiptBuilder() )->buildRefundItems( $order, $refund, $amount );
	}

	public function findRefund( $order, $amount, $reason ) {
		if ( method_exists( $order, 'get_refunds' ) ) {
			$refunds = $order->get_refunds();
		} elseif ( function_exists( 'wc_get_order_refunds' ) ) {
			// совместимость со старыми версиями WooCommerce
			$refunds = wc_get_order_refunds( $order->get_id() );
		} else {
			$refunds = array();
		}

		usort(
			$refunds,
			static function ( $left, $right ) {
				return (int) $right->get_id() <=> (int) $left->get_id();
			}
		);
		foreach ( $refunds as $refund ) {
			if ( ! method_exists( $refund, 'get_amount' ) || abs( (float) $refund->get_amount() - $amount ) > 0.005 ) {
				continue;
			}
			if ( $reason !== '' && method_exists( $refund, 'get_reason' ) && (string) $refund->get_reason() !== (string) $reason ) {
				continue;
			}

			return $refund;
		}

		return null;
	}
}
