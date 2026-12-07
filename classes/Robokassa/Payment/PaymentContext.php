<?php

namespace Robokassa\Payment;

class PaymentContext {

	const META_KEY = '_robokassa_payment_context';
	const VERSION  = 1;

	public function get( \WC_Order $order ) {
		$context = $order->get_meta( self::META_KEY, true );
		if ( ! is_array( $context ) || ( $context['version'] ?? null ) !== self::VERSION || ! isset( $context['test_mode'] ) || ! is_bool( $context['test_mode'] ) ) {
			return null;
		}
		foreach ( array( 'amount', 'currency', 'merchant', 'country', 'gateway', 'result_url' ) as $key ) {
			if ( ! isset( $context[ $key ] ) || ! is_string( $context[ $key ] ) || $context[ $key ] === '' ) {
				return null;
			}
		}
		return $this->canonicalAmount( $context['amount'] ) !== null ? $context : null;
	}

	public function prepare( \WC_Order $order, $gatewayId, $receipt = null ) {
		$lock = OrderOperationLock::acquire( $order->get_id(), 'payment_context' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$fresh = OrderOperationLock::freshOrder( $order->get_id() );
			if ( ! $fresh instanceof \WC_Order || $this->orderFingerprint( $order ) !== $this->orderFingerprint( $fresh ) ) {
				return new \WP_Error( 'robokassa_payment_order_changed', 'Заказ изменился во время подготовки оплаты. Обновите страницу.' );
			}
			$result = $this->prepareLocked( $fresh, $gatewayId, $receipt );
			$order->read_meta_data( true );
			return $result;
		} finally {
			$lock->release();
		}
	}

	private function prepareLocked( \WC_Order $order, $gatewayId, $receipt ) {
		$settings    = new Settings();
		$credentials = $settings->credentials();
		$context     = array(
			'version'           => self::VERSION,
			'signature_version' => 2,
			'amount'            => number_format( (float) $order->get_total(), 2, '.', '' ),
			'currency'          => $this->currency( $order ),
			'merchant'          => (string) $credentials['login'],
			'country'           => (string) get_option( 'robokassa_country_code', 'RU' ),
			'gateway'           => (string) $gatewayId,
			'test_mode'         => $settings->isTest(),
			'hold_enabled'      => $settings->flag( 'robokassa_payment_hold_onoff' ),
			'result_url'        => Util::siteUrl( '/?robokassa=result' ),
			'order_fingerprint' => $this->orderFingerprint( $order ),
			'created_at'        => time(),
		);
		$context['fiscal'] = array();
		foreach ( array( 'sno', 'tax', 'paymentMethod', 'paymentObject', 'paymentObject_shipping', 'paymentObject_fee', 'second_check_paymentObject', 'marking_enabled' ) as $key ) {
			$option = 'robokassa_payment_' . $key;
			$context['fiscal'][ $option ] = $key === 'tax' ? ( new TaxManager() )->getDefaultTax() : get_option( $option, $key === 'paymentObject_fee' ? 'service' : false );
		}
		$saved = $this->get( $order );
		if ( $saved !== null ) {
			foreach ( array( 'amount', 'currency', 'merchant', 'country', 'gateway', 'test_mode', 'hold_enabled', 'result_url', 'order_fingerprint' ) as $key ) {
				if ( ! array_key_exists( $key, $saved ) || $saved[ $key ] !== $context[ $key ] ) {
					$message = $key === 'gateway' && array_key_exists( 'gateway', $saved )
						? 'Для этого заказа уже сформирован счёт Robokassa с другим способом оплаты. Проверьте, что предыдущая оплата не прошла. Для смены способа оплаты создайте новый заказ.'
						: 'Параметры ранее созданного платежа изменились. Проверьте его состояние в Robokassa. Для оплаты с другими параметрами создайте отдельный заказ.';
					return new \WP_Error( 'robokassa_payment_context_changed', $message );
				}
			}
			return $saved;
		}
		if ( $order->get_meta( self::META_KEY, true ) !== '' ) {
			return new \WP_Error( 'robokassa_payment_context_invalid', 'Не удалось прочитать параметры ранее созданного платежа. Обратитесь в магазин.' );
		}
		if ( ! is_finite( (float) $order->get_total() ) || (float) $order->get_total() <= 0 || $credentials['login'] === '' ) {
			return new \WP_Error( 'robokassa_payment_context_invalid', 'Не заданы корректные сумма платежа или идентификатор магазина Robokassa.' );
		}
		if ( is_array( $receipt ) ) {
			$total = 0.0;
			foreach ( $receipt['items'] ?? array() as $item ) {
				$sum = isset( $item['sum'] ) ? (float) $item['sum'] : (float) ( $item['cost'] ?? 0 ) * (float) ( $item['quantity'] ?? 0 );
				if ( ! is_finite( $sum ) || $sum < 0 ) {
					return new \WP_Error( 'robokassa_receipt_invalid_amount', 'Чек Robokassa содержит некорректную сумму позиции. Проверьте скидки, сборы и налоги заказа.' );
				}
				$total += $sum;
			}
			if ( number_format( $total, 2, '.', '' ) !== $context['amount'] ) {
				return new \WP_Error( 'robokassa_receipt_total_mismatch', 'Сумма позиций чека Robokassa не совпадает с суммой заказа. Проверьте скидки, сборы и настройки налогов.' );
			}
			$context['receipt'] = $receipt;
		}
		$order->update_meta_data( self::META_KEY, $context );
		try {
			$order->save_meta_data();
			$order->read_meta_data( true );
			if ( $order->get_meta( self::META_KEY, true ) !== $context ) {
				throw new \RuntimeException( 'payment context was not saved' );
			}
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'robokassa_payment_context_storage_failed', 'Не удалось сохранить параметры платежа. Повторите попытку позже.' );
		}
		return $context;
	}

	public function credentials( \WC_Order $order ) {
		$context = $this->get( $order );
		if ( $context === null && $order->get_meta( self::META_KEY, true ) !== '' ) {
			return new \WP_Error( 'robokassa_payment_context_invalid', 'Не удалось прочитать параметры платежа Robokassa.' );
		}
		$credentials = ( new Settings() )->credentials( $context === null ? null : ! empty( $context['test_mode'] ) );
		if ( $context !== null && ( $context['merchant'] ?? '' ) !== $credentials['login'] ) {
			return new \WP_Error( 'robokassa_payment_merchant_changed', 'Идентификатор магазина изменён после создания платежа. Восстановите настройки соответствующего магазина перед обработкой операции.' );
		}
		return $credentials;
	}

	public function paidAmount( \WC_Order $order ) {
		$context = $this->get( $order );
		if ( $context === null && $order->get_meta( self::META_KEY, true ) !== '' ) {
			return 0.0;
		}
		$amount  = $context !== null ? (float) $context['amount'] : (float) $order->get_total();
		$capture = $order->get_meta( HoldService::META_KEY, true );
		if ( is_array( $capture ) && ( $capture['action'] ?? '' ) === 'confirm'
			&& in_array( $capture['status'] ?? '', array( 'attempted', 'accepted', 'uncertain', 'finished' ), true ) ) {
			if ( ( $capture['provider_state'] ?? '' ) === '60' ) {
				return 0.0;
			}
			if ( $this->canonicalAmount( $capture['amount'] ?? '' ) === null || (float) $capture['amount'] <= 0 ) {
				return 0.0;
			}
			$amount = min( $amount, (float) $capture['amount'] );
		}
		return is_finite( $amount ) && $amount > 0 ? $amount : 0.0;
	}

	public function matchesAmount( \WC_Order $order, $amount ) {
		return $this->amountMismatchReasons( $order, $amount ) === array();
	}

	public function amountMismatchReasons( \WC_Order $order, $amount ) {
		$context = $this->get( $order );
		if ( $context === null && $order->get_meta( self::META_KEY, true ) !== '' ) {
			return array( 'Сохранённые параметры платежа повреждены или имеют неподдерживаемый формат.' );
		}
		$current     = $this->canonicalAmount( number_format( (float) $order->get_total(), 2, '.', '' ) );
		$expected    = $context === null ? $current : $this->canonicalAmount( $context['amount'] );
		$fingerprint = $context['order_fingerprint'] ?? '';
		$reasons     = array();
		$capture     = $order->get_meta( HoldService::META_KEY, true );
		if ( $context !== null && is_array( $capture ) && ( $capture['action'] ?? '' ) === 'confirm'
			&& in_array( $capture['status'] ?? '', array( 'attempted', 'accepted', 'uncertain', 'finished' ), true )
			&& isset( $capture['amount'], $capture['order_fingerprint'] ) ) {
			if ( ( $capture['provider_state'] ?? '' ) === '60' ) {
				$reasons[] = 'Robokassa подтвердила отмену холда.';
			}
			$expected    = $this->canonicalAmount( $capture['amount'] );
			$fingerprint = $capture['order_fingerprint'];
		}
		$received = $this->canonicalAmount( $amount );
		if ( $expected === null ) {
			$reasons[] = 'Сохранённая ожидаемая сумма платежа некорректна.';
		}
		if ( $received === null ) {
			$reasons[] = 'Сумма из уведомления имеет некорректный формат.';
		} elseif ( $expected !== null && $expected !== $received ) {
			$reasons[] = $context === null ? 'Сумма из уведомления отличается от текущей суммы заказа; снимок исходного платежа отсутствует.' : 'Сумма из уведомления отличается от сохранённой ожидаемой суммы платежа.';
		}
		if ( $expected !== $current ) {
			$reasons[] = 'Текущая сумма заказа отличается от сохранённой ожидаемой суммы платежа.';
		}
		if ( $context !== null && $context['currency'] !== $this->currency( $order ) ) {
			$reasons[] = 'Валюта заказа изменена после создания платежа.';
		}
		if ( $context !== null && $fingerprint !== $this->orderFingerprint( $order ) ) {
			$reasons[] = 'Состав заказа изменён после создания платежа: позиции, количество, названия или суммы товаров, сборов либо доставки не совпадают с сохранённым снимком.';
		}
		return $reasons;
	}

	public function mismatchMessage( \WC_Order $order, $amount, array $reasons ) {
		$context  = $this->get( $order );
		$currency = $context === null ? $this->currency( $order ) : $context['currency'];
		$saved    = $context === null ? ( $order->get_meta( self::META_KEY, true ) === '' ? 'не сохранена (заказ без снимка платежа)' : 'недоступна (параметры платежа повреждены)' ) : $this->displayAmount( $context['amount'], $currency );
		$message  = 'Robokassa: уведомление об оплате отклонено (PAYMENT CONTEXT MISMATCH). Причина: ' . implode( ' ', $reasons );
		$message .= ' Сохранённая сумма платежа: ' . $saved . '.';
		$capture  = $order->get_meta( HoldService::META_KEY, true );
		if ( $context !== null && is_array( $capture ) && ( $capture['action'] ?? '' ) === 'confirm'
			&& in_array( $capture['status'] ?? '', array( 'attempted', 'accepted', 'uncertain', 'finished' ), true )
			&& isset( $capture['amount'], $capture['order_fingerprint'] ) ) {
			$message .= ' Ожидаемая сумма подтверждения холда: ' . $this->displayAmount( $capture['amount'], $currency ) . '.';
		}
		$message .= ' Сумма из уведомления: ' . $this->displayAmount( $amount, $currency ) . '.';
		$message .= ' Текущая сумма заказа: ' . $this->displayAmount( number_format( (float) $order->get_total(), 2, '.', '' ), $this->currency( $order ) ) . '.';
		return $message . ' Уведомление не засчитано как оплата. Сверьте платёж в личном кабинете Robokassa и изменения заказа перед дальнейшими действиями.';
	}

	private function displayAmount( $amount, $currency ) {
		$canonical = $this->canonicalAmount( $amount );
		if ( $canonical === null || strlen( $canonical ) > 64 ) {
			return 'некорректна или отсутствует';
		}
		list( $integer, $fraction ) = explode( '.', $canonical, 2 );
		return $integer . '.' . str_pad( $fraction, 2, '0' ) . ' ' . sanitize_text_field( $currency );
	}

	private function canonicalAmount( $amount ) {
		if ( ! is_scalar( $amount ) || ! preg_match( '/^([0-9]+)(?:\.([0-9]+))?$/D', (string) $amount, $matches ) ) {
			return null;
		}
		$integer  = ltrim( $matches[1], '0' );
		$fraction = rtrim( $matches[2] ?? '', '0' );
		return ( $integer === '' ? '0' : $integer ) . '.' . $fraction;
	}

	private function currency( \WC_Order $order ) {
		return method_exists( $order, 'get_currency' )
			? (string) $order->get_currency()
			: (string) get_option( 'woocommerce_currency', 'RUB' );
	}

	public function orderFingerprint( \WC_Order $order ) {
		$positions = array();
		foreach ( array( 'line_item', 'fee', 'shipping' ) as $type ) {
			foreach ( $order->get_items( $type ) as $id => $item ) {
				$positions[] = array( $type, $id, (string) $item->get_name(), (string) $item->get_quantity(), (string) $item->get_total() );
			}
		}
		return hash( 'sha256', wp_json_encode( $positions ) );
	}
}
