<?php

namespace Robokassa\Payment;

class HoldService {

	const META_KEY = '_robokassa_hold_action';

	private static $originalPaidDates = array();

	public static function rememberPaymentDate( $order ) {
		if ( ! $order instanceof \WC_Order || ! method_exists( $order, 'get_changes' ) ) {
			return; }
		$changes = $order->get_changes();
		if ( ( $changes['status'] ?? '' ) !== 'processing' || ! ( new self() )->isHeldOrder( $order ) ) {
			return; }
		$stored = OrderOperationLock::freshOrder( $order->get_id() );
		if ( $stored instanceof \WC_Order && $stored->get_status() === 'on-hold' ) {
			self::$originalPaidDates[ $order->get_id() ] = $stored->get_date_paid( 'edit' );
		}
	}

	private function restorePendingStatus( \WC_Order $order ) {
		$orderId = $order->get_id();
		$changed = false;
		if ( array_key_exists( $orderId, self::$originalPaidDates ) ) {
			$order->set_date_paid( self::$originalPaidDates[ $orderId ] );
			unset( self::$originalPaidDates[ $orderId ] );
			$changed = true;
		}
		if ( $order->get_status() === 'processing' ) {
			$order->set_status( 'on-hold' );
			$changed = true;
		}
		if ( $changed ) {
			$order->get_data_store()->update( $order );
		}
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- сохраняем сигнатуру обработчика смены статуса WooCommerce
	public function confirm( $orderId, $oldStatus, $newStatus, $order ) {
		if ( $oldStatus !== 'on-hold' || $newStatus !== 'processing' ) {
			return;
		}
		return $this->synchronized( $orderId, 'confirm', true );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- сохраняем сигнатуру обработчика смены статуса WooCommerce
	public function cancel( $orderId, $oldStatus, $newStatus, $order ) {
		if ( $oldStatus !== 'on-hold' || $newStatus !== 'cancelled' ) {
			return;
		}
		return $this->synchronized( $orderId, 'cancel' );
	}

	public function expire( $orderId ) {
		return $this->synchronized( $orderId, 'cancel', false, true );
	}

	private function synchronized( $orderId, $action, $restore = false, $requireOnHold = false ) {
		$lock = OrderOperationLock::acquire( $orderId, 'notification' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$order = OrderOperationLock::freshOrder( $orderId );
			if ( ! $this->isHeldOrder( $order ) || ( $requireOnHold && $order->get_status() !== 'on-hold' ) ) {
				unset( self::$originalPaidDates[ $orderId ] );
				return;
			}
			if ( $restore ) {
				$this->restorePendingStatus( $order );
			}
			return $this->execute( $orderId, $action );
		} finally {
			$lock->release();
		}
	}

	public function check( $orderId ) {
		$lock = OrderOperationLock::acquire( $orderId, 'notification' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			return $this->checkLocked( $orderId );
		} finally {
			$lock->release();
		}
	}

	private function checkLocked( $orderId ) {
		$lock = OrderOperationLock::acquire( $orderId, 'hold' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$order = OrderOperationLock::freshOrder( $orderId );
			if ( ! $order instanceof \WC_Order ) {
				return;
			}
			$state = $order->get_meta( self::META_KEY, true );
			if ( ! is_array( $state ) || ( $state['status'] ?? '' ) === 'finished' ) {
				return;
			}
			$credentials = $this->credentials( $order );
			if ( is_wp_error( $credentials ) || $this->isTest( $order ) ) {
				return $credentials;
			}
			$url      = add_query_arg(
				array(
					'MerchantLogin' => $credentials['login'],
					'InvoiceID'     => (int) $orderId,
					'Signature'     => strtoupper( md5( $credentials['login'] . ':' . (int) $orderId . ':' . $credentials['pass2'] ) ),
				),
				$this->host( $order ) . '/Merchant/WebService/Service.asmx/OpStateExt'
			);
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 15,
					'redirection' => 0,
				)
			);
			$state['checks'] = (int) ( $state['checks'] ?? 0 ) + 1;
			$code = null;
			if ( ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) === 200 ) {
				$previous = libxml_use_internal_errors( true );
				$xml      = simplexml_load_string( wp_remote_retrieve_body( $response ) );
				libxml_clear_errors();
				libxml_use_internal_errors( $previous );
				if ( $xml !== false ) {
					$result = $xml->xpath( '//*[local-name()="Result"]/*[local-name()="Code"]' );
					$states = $xml->xpath( '//*[local-name()="State"]/*[local-name()="Code"]' );
					if ( ! empty( $result ) && (string) $result[0] === '0' && ! empty( $states ) ) {
						$code = (string) $states[0];
					}
				}
			}
			if ( $code === '60' || $code === '100' ) {
				$state['status'] = 'finished';
				$state['provider_state'] = $code;
				$this->saveState( $order, $state );
				if ( $code === '60' && $order->get_status() === 'on-hold'
					&& $order->get_meta( ClassicResultNotification::PROCESSED_META_KEY, true ) !== 'yes'
					&& ! $order->get_date_paid( 'edit' ) ) {
					$order->update_meta_data( '_robokassa_result2_state', 'CANCELLED' );
					$order->save_meta_data();
					$order->update_status( 'cancelled' );
				}
				$order->add_order_note( $code === '60' ? 'Robokassa: отмена холда подтверждена.' : 'Robokassa: списание холда подтверждено состоянием операции; обработка оплаты выполняется через ResultURL.' );
				return true;
			}
			$this->saveState( $order, $state );
			if ( $state['checks'] < 24 ) {
				$this->scheduleCheck( $orderId, 5 * MINUTE_IN_SECONDS );
			} else {
				$order->add_order_note( 'Robokassa: автоматическая проверка холда остановлена. Проверьте состояние операции вручную.' );
			}
		} finally {
			$lock->release();
		}
	}

	private function scheduleCheck( $orderId, $delay = 60 ) {
		$args = array( (int) $orderId );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			return as_schedule_single_action( time() + $delay, 'robokassa_hold_check_event', $args, 'robokassa', false );
		}
		return wp_schedule_single_event( time() + $delay, 'robokassa_hold_check_event', $args );
	}

	private function execute( $orderId, $action ) {
		$order = wc_get_order( $orderId );
		if ( ! $this->isHeldOrder( $order ) ) {
			return;
		}
		$lock = OrderOperationLock::acquire( $orderId, 'hold' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$order = OrderOperationLock::freshOrder( $orderId );
			if ( ! $this->isHeldOrder( $order ) ) {
				return;
			}
			$previous = $order->get_meta( self::META_KEY, true );
			if ( is_array( $previous ) && in_array( $previous['status'] ?? '', array( 'attempted', 'accepted', 'uncertain', 'rejected', 'finished' ), true ) ) {
				return new \WP_Error( 'robokassa_hold_check_required', 'Robokassa: запрос по холду уже отправлен. Проверьте состояние операции перед повтором.' );
			}
			$credentials = $this->credentials( $order );
			if ( is_wp_error( $credentials ) ) {
				$order->add_order_note( $credentials->get_error_message() );
				return $credentials;
			}
			if ( $this->isTest( $order ) ) {
				$order->add_order_note( 'Robokassa: подтверждение и отмена холда недоступны для тестового платежа.' );
				return new \WP_Error( 'robokassa_hold_test_unsupported', 'Robokassa: холд недоступен в тестовом режиме.' );
			}
			if ( $credentials['login'] === '' || $credentials['pass1'] === '' ) {
				$order->add_order_note( 'Robokassa: запрос по холду не отправлен. Не заданы платёжные реквизиты магазина.' );
				return new \WP_Error( 'robokassa_hold_credentials_missing', 'Robokassa: не заданы реквизиты магазина.' );
			}
			$context = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->get( $order ) : null;
			if ( $action === 'confirm' && is_array( $context ) && (float) $order->get_total() > (float) $context['amount'] ) {
				$order->add_order_note( 'Robokassa: сумма подтверждения превышает исходную сумму холда. Подтверждение не отправлено.' );
				return new \WP_Error( 'robokassa_hold_amount_exceeded', 'Robokassa: сумма подтверждения превышает холд.' );
			}
			if ( ! is_finite( (float) $order->get_total() ) || (float) $order->get_total() <= 0
				|| ( is_array( $context ) && method_exists( $order, 'get_currency' ) && $context['currency'] !== $order->get_currency() ) ) {
				$order->add_order_note( 'Robokassa: сумма или валюта холда некорректна. Запрос не отправлен.' );
				return new \WP_Error( 'robokassa_hold_invalid_amount', 'Robokassa: некорректные параметры холда.' );
			}
			$sum  = number_format( (float) $order->get_total(), 2, '.', '' );
			$data = array(
				'MerchantLogin' => $credentials['login'],
				'InvoiceID'     => (int) $orderId,
				'OutSum'        => $sum,
			);
			if ( $action === 'confirm' ) {
				try {
					$receipt = ( new ReceiptBuilder() )->buildCapture( $order );
				} catch ( \InvalidArgumentException $error ) {
					$order->add_order_note( 'Подтверждение холда не отправлено. ' . $error->getMessage() );
					return new \WP_Error( 'robokassa_hold_invalid_receipt', $error->getMessage() );
				}
				$encodedReceipt = wp_json_encode( $receipt, JSON_UNESCAPED_UNICODE );
				if ( ! is_string( $encodedReceipt ) ) {
					return new \WP_Error( 'robokassa_hold_invalid_receipt', 'Robokassa: не удалось закодировать чек холда.' );
				}
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- подпись подтверждения холда использует прежнее кодирование чека по контракту Robokassa
				$data['Receipt']        = urlencode( $encodedReceipt );
				$data['SignatureValue'] = md5( implode( ':', array( $credentials['login'], $sum, $orderId, $data['Receipt'], $credentials['pass1'] ) ) );
			} else {
				$data['SignatureValue'] = md5( $credentials['login'] . '::' . $orderId . ':' . $credentials['pass1'] );
			}
			$state = array(
				'version'      => 1,
				'action'       => $action,
				'status'       => 'attempted',
				'attempted_at' => time(),
			);
			if ( $action === 'confirm' ) {
				$state['amount']  = $sum;
				$state['receipt'] = $receipt;
				if ( class_exists( PaymentContext::class ) ) {
					$state['order_fingerprint'] = ( new PaymentContext() )->orderFingerprint( $order );
				}
			}
			$this->saveState( $order, $state );
			$response = wp_remote_post(
				$this->host( $order ) . '/Merchant/Payment/' . ( $action === 'confirm' ? 'Confirm' : 'Cancel' ),
				array(
					'timeout'     => 30,
					'redirection' => 0,
					'body'        => $data,
				)
			);
			$decoded  = ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) === 200
				? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
			$state['status'] = $decoded === 'success: true' ? 'accepted' : ( $decoded === 'success: false' ? 'rejected' : 'uncertain' );
			$this->saveState( $order, $state );
			$this->scheduleCheck( $orderId );
			if ( $state['status'] === 'accepted' ) {
				$order->add_order_note( 'Robokassa: запрос ' . ( $action === 'confirm' ? 'списания' : 'отмены' ) . ' холда принят. Итог операции необходимо подтвердить по состоянию Robokassa.' );
				return true;
			}
			$order->add_order_note( 'Robokassa: ' . ( $state['status'] === 'rejected' ? 'запрос по холду отклонён.' : 'результат запроса по холду неизвестен.' ) . ' Проверьте состояние операции перед повтором.' );
			return new \WP_Error( 'robokassa_hold_' . $state['status'], 'Robokassa: проверьте состояние холда перед повтором.' );
		} catch ( \Throwable $error ) {
			if ( $order instanceof \WC_Order ) {
				$this->scheduleCheck( $orderId );
				$order->add_order_note( 'Robokassa: результат запроса по холду не подтверждён. Проверьте состояние операции перед повтором.' );
			}
			return new \WP_Error( 'robokassa_hold_uncertain', 'Robokassa: результат запроса по холду не подтверждён.' );
		} finally {
			$lock->release();
		}
	}

	private function isHeldOrder( $order ) {
		return $order instanceof \WC_Order
			&& in_array( $order->get_payment_method(), array_column( \robokassa_get_payment_methods_config(), 'gateway_id' ), true )
			&& $order->get_meta( '_robokassa_result2_state', true ) === 'HOLD'
			&& $order->get_meta( ClassicResultNotification::PROCESSED_META_KEY, true ) !== 'yes'
			&& (string) $order->get_meta( '_robokassa_operation_key', true ) !== '';
	}

	private function host( \WC_Order $order ) {
		return ( new ReceiptBuilder() )->country( $order ) === 'KZ' ? 'https://auth.robokassa.kz' : 'https://auth.robokassa.ru';
	}

	private function credentials( \WC_Order $order ) {
		if ( class_exists( PaymentContext::class ) ) {
			return ( new PaymentContext() )->credentials( $order );
		}
		return array(
			'login'     => (string) get_option( 'robokassa_payment_MerchantLogin' ),
			'pass1'     => (string) get_option( 'robokassa_payment_shoppass1' ),
			'test_mode' => get_option( 'robokassa_payment_test_onoff' ) === 'true',
		);
	}

	private function isTest( \WC_Order $order ) {
		$context = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->get( $order ) : null;
		return is_array( $context ) ? ! empty( $context['test_mode'] ) : get_option( 'robokassa_payment_test_onoff' ) === 'true';
	}

	private function saveState( \WC_Order $order, array $state ) {
		$order->update_meta_data( self::META_KEY, $state );
		$order->save_meta_data();
		$order->read_meta_data( true );
		if ( $order->get_meta( self::META_KEY, true ) !== $state ) {
			throw new \RuntimeException( 'hold state was not saved' );
		}
	}
}
