<?php

namespace Robokassa\Payment;

class SecondReceiptService {

	const STATE_META_KEY = '_robokassa_second_receipt_state';

	public function send( $orderId, $oldStatus, $newStatus ) {
		$order = wc_get_order( $orderId );
		if ( ! $this->shouldSend( $order, $newStatus ) ) {
			return;
		}
		$lock = OrderOperationLock::acquire( $orderId, 'second_receipt' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$order = OrderOperationLock::freshOrder( $orderId );
			if ( ! $this->shouldSend( $order, $newStatus ) ) {
				return;
			}
			$state = $order->get_meta( self::STATE_META_KEY, true );
			if ( is_array( $state ) && in_array( $state['status'] ?? '', array( 'attempted', 'uncertain', 'accepted', 'pending', 'registered' ), true ) ) {
				return new \WP_Error( 'robokassa_second_receipt_check_required', 'Robokassa: проверьте состояние ранее отправленного второго чека перед повтором.' );
			}
			try {
				\robokassa_payment_validate_receipt_quantities( $order );
			} catch ( \InvalidArgumentException $error ) {
				$order->add_order_note( 'Второй чек не отправлен. ' . $error->getMessage() );
				return;
			}
			$context = ( new PaymentContext() )->get( $order );
			if ( $context === null && $order->get_meta( PaymentContext::META_KEY, true ) !== '' ) {
				$order->add_order_note( 'Robokassa: второй чек не отправлен. Параметры исходного платежа повреждены. Проверьте заказ.' );
				return new \WP_Error( 'robokassa_second_receipt_invalid_context', 'Robokassa: не удалось прочитать параметры платежа.' );
			}
			$isTest = $context !== null ? $context['test_mode'] : get_option( 'robokassa_payment_test_onoff' ) === 'true';
			if ( $isTest ) {
				$order->add_order_note( 'Robokassa: второй чек не отправлен. Фискализация недоступна для тестового платежа.' );
				return new \WP_Error( 'robokassa_second_receipt_test_unsupported', 'Robokassa: второй чек недоступен в тестовом режиме.' );
			}
			$marking = \robokassa_payment_get_marking_manager();
			$errors  = $marking->validateOrder( $order );
			if ( $errors ) {
				$order->add_order_note( 'Robokassa: второй чек не отправлен. Заполните маркировку: ' . implode( '; ', $errors ) );
				return;
			}
			if ( $context !== null ) {
				$paid  = ( new PaymentContext() )->paidAmount( $order );
				$total = (float) $order->get_total();
				if ( ! is_finite( $total ) || $paid <= 0 || abs( $paid - $total ) > 0.000001 ) {
					$order->add_order_note( 'Robokassa: второй чек не отправлен. Сумма заказа отличается от подтверждённой суммы платежа. Проверьте изменения заказа.' );
					return new \WP_Error( 'robokassa_second_receipt_amount_changed', 'Robokassa: сумма второго чека не соответствует платежу.' );
				}
			}
			if ( ! $this->hasVerifiedPayment( $order ) ) {
				$order->add_order_note( 'Robokassa: второй чек не отправлен. Нет сохранённого подтверждения оплаты Robokassa. Требуется ручная сверка оплаты перед фискализацией.' );
				return new \WP_Error( 'robokassa_second_receipt_payment_unconfirmed', 'Robokassa: оплата для второго чека не подтверждена.' );
			}
			if ( $this->hasRefundChanges( $order ) ) {
				$order->add_order_note( 'Robokassa: второй чек не отправлен. После возврата требуется ручная сверка состава, суммы и зачёта предоплаты. Автоматическое распределение возврата по позициям не выполняется.' );
				return new \WP_Error( 'robokassa_second_receipt_refund_check_required', 'Robokassa: после возврата требуется ручная сверка второго чека.' );
			}
			$operationId = (int) $order->get_meta( '_robokassa_second_receipt_operation_id', true );
			if ( $operationId <= 0 ) {
				$operationId = (int) ( time() * 1000000 + ( $order->get_id() % 1000000 ) );
				$order->update_meta_data( '_robokassa_second_receipt_operation_id', $operationId );
				$order->save_meta_data();
			}
			$credentials = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->credentials( $order )
				: array(
					'login' => get_option( 'robokassa_payment_MerchantLogin' ),
					'pass1' => \getRobokassaPasses()['pass1'],
				);
			if ( is_wp_error( $credentials ) ) {
				$order->add_order_note( $credentials->get_error_message() );
				return $credentials;
			}
			$fields  = array(
				'merchantId' => $credentials['login'],
				'id'         => $operationId,
				'originId'   => $order->get_id(),
				'operation'  => 'sell',
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- сохраняем кодирование url в подписываемом payload второго чека
				'url'        => urlencode( Util::siteUrl() ),
				'total'      => $order->get_total(),
				'items'      => ( new ReceiptBuilder() )->buildSecond( $order, $marking ),
				'client'     => array(
					'email' => $order->get_billing_email(),
					'phone' => $order->get_billing_phone(),
				),
				'payments'   => array(
					array(
						'type' => 2,
						'sum'  => $order->get_total(),
					),
				),
			);
			$builder = new ReceiptBuilder();
			$country = $builder->country( $order );
			$sno     = $builder->setting( $order, 'robokassa_payment_sno' );
			if ( \robokassa_payment_should_send_sno( $country, $sno ) ) {
				$fields['sno'] = $sno;
			}
			$json = wp_json_encode( $fields, JSON_UNESCAPED_UNICODE );
			if ( ! is_string( $json ) ) {
				throw new \InvalidArgumentException( 'Robokassa: не удалось закодировать второй чек.' );
			}
			$payload = $this->base64Url( $json );
			$body    = $payload . '.' . $this->base64Url( md5( $payload . $credentials['pass1'] ) );
			$state   = array(
				'version'      => 1,
				'status'       => 'attempted',
				'operation_id' => $operationId,
				'attempted_at' => time(),
			);
			$this->saveState( $order, $state );
			$response = wp_remote_post(
				'https://ws.roboxchange.com/RoboFiscal/Receipt/Attach',
				array(
					'timeout'     => 30,
					'redirection' => 0,
					'headers'     => array( 'Content-Type' => 'application/json' ),
					'body'        => $body,
				)
			);
			$data     = ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) === 200
				? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
			$explicitCode = is_array( $data ) && isset( $data['ResultCode'] ) && is_scalar( $data['ResultCode'] )
				&& preg_match( '/^-?\d+$/D', (string) $data['ResultCode'] );
			$code     = $explicitCode ? (string) $data['ResultCode'] : '';
			$statuses = array(
				'0'    => 'accepted',
				'1'    => 'pending',
				'2'    => 'registered',
				'3'    => 'rejected',
				'1000' => 'rejected',
			);
			$state['status']        = $statuses[ $code ] ?? 'uncertain';
			$state['provider_code'] = $code;
			$this->saveState( $order, $state );
			if ( in_array( $state['status'], array( 'accepted', 'pending', 'registered' ), true ) ) {
				$order->update_meta_data( '_robokassa_second_receipt_sent', 'yes' );
				$order->update_meta_data( '_robokassa_second_receipt_response', $data );
				$order->save_meta_data();
				$message = $state['status'] === 'registered' ? 'Robokassa: второй чек зарегистрирован.' : 'Robokassa: второй чек принят и ожидает регистрации.';
				$order->add_order_note( $message . ' ID операции: ' . $operationId );
				return true;
			}
			$order->add_order_note(
				$state['status'] === 'uncertain'
				? 'Robokassa: результат отправки второго чека неизвестен. Проверьте чек перед повтором. ID операции: ' . $operationId
				: 'Robokassa: второй чек отклонён. Код ответа: ' . (string) $data['ResultCode']
			);
			return new \WP_Error( 'robokassa_second_receipt_' . $state['status'], 'Robokassa: второй чек не подтверждён.' );
		} catch ( \Throwable $error ) {
			if ( $order instanceof \WC_Order ) {
				$order->add_order_note( 'Robokassa: второй чек не подтверждён. ' . ( $error instanceof \InvalidArgumentException ? $error->getMessage() : 'Проверьте результат операции перед повтором.' ) );
			}
			return new \WP_Error( 'robokassa_second_receipt_failed', 'Robokassa: второй чек не подтверждён.' );
		} finally {
			$lock->release();
		}
	}

	private function shouldSend( $order, $newStatus ) {
		return $order instanceof \WC_Order
			&& ( $order->get_meta( '_robokassa_result2_state', true ) !== 'HOLD'
				|| $this->hasVerifiedPayment( $order ) )
			&& in_array( $order->get_payment_method(), array_column( \robokassa_get_payment_methods_config(), 'gateway_id' ), true )
			&& in_array( ( new ReceiptBuilder() )->setting( $order, 'robokassa_payment_paymentMethod' ), array( 'advance', 'full_prepayment', 'prepayment' ), true )
			&& ( new ReceiptBuilder() )->setting( $order, 'robokassa_payment_sno' ) !== 'fckoff'
			&& $newStatus === preg_replace( '/^wc-/', '', get_option( 'robokassa_payment_order_status_for_second_check', 'completed' ) )
			&& $order->get_meta( '_robokassa_second_receipt_sent', true ) !== 'yes';
	}

	private function hasVerifiedPayment( \WC_Order $order ) {
		if ( $order->get_meta( ClassicResultNotification::PROCESSED_META_KEY, true ) === 'yes' ) {
			return true;
		}
		$progress = $order->get_meta( ClassicResultNotification::PROGRESS_META_KEY, true );
		if ( is_array( $progress ) && ( $progress['payment_verified'] ?? false ) === true && $order->get_date_paid( 'edit' ) ) {
			return true;
		}
		// в 1.9.2 payment_status сохранялся с оплатой только после проверки подписи resulturl
		if ( $order->get_meta( PaymentContext::META_KEY, true ) === '' && is_array( $progress )
			&& ! array_key_exists( 'payment_verified', $progress ) && ( $progress['version'] ?? null ) === 1
			&& isset( $progress['target_status'], $progress['done'], $progress['sms'] )
			&& is_string( $progress['target_status'] ) && is_array( $progress['done'] ) && is_string( $progress['sms'] )
			&& is_string( $progress['payment_status'] ?? null ) && $progress['payment_status'] !== '' && $order->get_date_paid( 'edit' ) ) {
			return true;
		}
		if ( $order->get_meta( '_robokassa_result2_state', true ) === 'OK'
			&& (string) $order->get_meta( '_robokassa_operation_key', true ) !== '' && $order->get_date_paid( 'edit' ) ) {
			return true;
		}
		$hold = $order->get_meta( HoldService::META_KEY, true );
		return is_array( $hold ) && ( $hold['status'] ?? '' ) === 'finished' && ( $hold['provider_state'] ?? '' ) === '100';
	}

	private function hasRefundChanges( \WC_Order $order ) {
		if ( (float) $order->get_total_refunded() > 0 || $order->get_refunds() ) {
			return true;
		}
		foreach ( $order->get_items() as $item ) {
			if ( (float) $order->get_qty_refunded_for_item( $item->get_id() ) !== 0.0 ) {
				return true;
			}
		}
		$requests = $order->get_meta( '_robokassa_refund_requests', true );
		foreach ( is_array( $requests ) ? $requests : array() as $request ) {
			if ( ! is_array( $request ) || ( $request['status'] ?? '' ) !== 'canceled' ) {
				return true;
			}
		}
		$uncertain = $order->get_meta( '_robokassa_refund_uncertain', true );
		if ( is_array( $uncertain ) && $uncertain ) {
			return true;
		}
		$attempts = $order->get_meta( '_robokassa_refund_attempts', true );
		foreach ( is_array( $attempts ) ? $attempts : array() as $attempt ) {
			if ( is_array( $attempt ) && in_array( $attempt['status'] ?? '', array( 'attempted', 'uncertain' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private function saveState( \WC_Order $order, array $state ) {
		$order->update_meta_data( self::STATE_META_KEY, $state );
		$order->save_meta_data();
		$order->read_meta_data( true );
		if ( $order->get_meta( self::STATE_META_KEY, true ) !== $state ) {
			throw new \RuntimeException( 'second receipt state was not saved' );
		}
	}

	private function base64Url( $value ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- обязательное кодирование сегментов jwt по протоколу второго чека
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}
}
