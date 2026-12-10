<?php

namespace Robokassa\Payment;

class ReceiptBuilder {

	public function build( $orderId ) {
		$order   = $this->getOrder( $orderId );
		$context = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->get( $order ) : null;
		if ( is_array( $context ) && isset( $context['receipt'] ) && is_array( $context['receipt'] ) ) {
			return $context['receipt'];
		}
		return $this->buildCurrent( $order );
	}

	public function buildCurrent( \WC_Order $order ) {
		$receipt = $this->buildPaymentReceipt( $order, false );
		if ( $this->sumItems( $receipt['items'] ?? array() ) !== $this->money( $order->get_total() ) ) {
			\robokassa_payment_DEBUG( 'receipt_total_mismatch' );
		}
		return apply_filters( 'wc_robokassa_receipt', $receipt );
	}

	public function buildCapture( \WC_Order $order ) {
		$receipt = $this->buildPaymentReceipt( $order, true );
		$this->assertTotal( $receipt['items'] ?? array(), $order->get_total() );
		return array( 'items' => $receipt['items'] ?? array() );
	}

	public function buildSubscription( \WC_Order $order ) {
		\robokassa_payment_validate_receipt_quantities( $order );
		$country = $this->country( $order );
		$sno     = $this->setting( $order, 'robokassa_payment_sno' );
		$receipt = array();
		if ( \robokassa_payment_should_send_sno( $country, $sno ) ) {
			$receipt['sno'] = $sno;
		}
		$positions = $this->getPositions( $order );
		foreach ( $positions as $position ) {
			if ( $position['type'] === 'fee' ) {
				throw new \InvalidArgumentException( 'Robokassa: чек повторного платежа содержит неподдерживаемый сбор. Проверьте состав чека перед повторной оплатой.' );
			}
		}
		foreach ( $positions as $position ) {
			$amount = (float) $position['sum'];
			$receipt['items'][] = array(
				'name'           => $position['name'],
				'quantity'       => $position['quantity'],
				'cost'           => $amount / $position['quantity'],
				'payment_object' => $position['type'] === 'line_item'
					? \robokassa_payment_get_item_payment_object( $position['item'] )
					: ( $this->setting( $order, 'robokassa_payment_paymentObject_shipping' ) ?: $this->setting( $order, 'robokassa_payment_paymentObject' ) ),
				'payment_method' => $this->setting( $order, 'robokassa_payment_paymentMethod' ),
				'tax'            => \robokassa_payment_should_send_tax( $country, $sno ) ? $position['tax'] : 'none',
			);
		}
		return $receipt;
	}

	public function buildSecond( \WC_Order $order, MarkingManager $markingManager ) {
		$country = $this->country( $order );
		$sno     = $this->setting( $order, 'robokassa_payment_sno' );
		$paymentObject = $this->setting( $order, 'robokassa_payment_second_check_paymentObject' )
			?: $this->setting( $order, 'robokassa_payment_paymentObject' );
		$items = array();
		foreach ( $this->getPositions( $order ) as $position ) {
			$current = array(
				'name'           => $position['name'],
				'quantity'       => $position['quantity'],
				'sum'            => $position['sum'],
				'tax'            => \robokassa_payment_should_send_tax( $country, $sno ) ? $position['tax'] : 'none',
				'payment_method' => 'full_payment',
				'payment_object' => $position['type'] === 'shipping'
					? ( $this->setting( $order, 'robokassa_payment_paymentObject_shipping' ) ?: $this->setting( $order, 'robokassa_payment_paymentObject' ) )
					: ( $position['type'] === 'fee' ? $this->feePaymentObject( $order, true, $paymentObject ) : $paymentObject ),
			);
			if ( $position['type'] === 'shipping' ) {
				$current['cost'] = $position['sum'];
			}
			if ( $position['type'] === 'line_item' ) {
				foreach ( $markingManager->buildSecondReceiptItems( $position['item'], $current ) as $item ) {
					$items[] = $item;
				}
			} else {
				$items[] = $current;
			}
		}
		$this->assertTotal( $items, $order->get_total() );
		return $items;
	}

	public function buildRefundItems( \WC_Order $order, $refund, $amount ) {
		if ( ! $refund ) {
			return array();
		}
		$items = array();
		$total = 0.0;
		foreach ( array( 'line_item', 'shipping', 'fee' ) as $type ) {
			foreach ( $refund->get_items( $type ) as $item ) {
				$quantity  = $type === 'line_item' ? abs( (float) $item->get_quantity() ) : 1;
				$lineTotal = abs( (float) $item->get_total() );
				if ( method_exists( $item, 'get_total_tax' ) ) {
					$lineTotal += abs( (float) $item->get_total_tax() );
				}
				if ( $quantity <= 0 || $lineTotal <= 0 || ! is_finite( $quantity ) || ! is_finite( $lineTotal ) ) {
					continue;
				}
				$original = null;
				if ( $type === 'line_item' && method_exists( $order, 'get_item' ) && method_exists( $item, 'get_meta' ) ) {
					$original = $order->get_item( absint( $item->get_meta( '_refunded_item_id', true ) ) );
				}
				if ( $type === 'fee' ) {
					$paymentObject = $this->feePaymentObject( $order, true, $this->setting( $order, 'robokassa_payment_paymentObject' ) ?: 'commodity' );
				} elseif ( $original ) {
					$paymentObject = \robokassa_payment_get_item_payment_object( $original );
				} elseif ( $type === 'shipping' ) {
					$paymentObject = $this->setting( $order, 'robokassa_payment_paymentObject_shipping' ) ?: 'service';
				} else {
					$paymentObject = $this->setting( $order, 'robokassa_payment_paymentObject' ) ?: 'commodity';
				}
				$current = array(
					'Name'          => (string) $item->get_name(),
					'Quantity'      => $quantity,
					'Cost'          => round( $lineTotal / $quantity, 2 ),
					'Tax'           => $original ? \robokassa_payment_get_item_tax( $original ) : ( $this->setting( $order, 'robokassa_payment_tax', 'none' ) ?: 'none' ),
					'PaymentMethod' => 'full_payment',
					'PaymentObject' => $paymentObject,
				);
				$cents   = (int) round( $lineTotal * 100 );
				if ( abs( $lineTotal * 100 - $cents ) > 0.000001 || $quantity > PHP_INT_MAX ) {
					throw new \InvalidArgumentException( 'Robokassa: сумму позиции возврата невозможно точно представить в копейках. Проверьте состав чека возврата.' );
				}
				if ( floor( $quantity ) === $quantity ) {
					$count     = (int) $quantity;
					$unitCents = intdiv( $cents, $count );
					$remainder = $cents % $count;
					if ( $count - $remainder > 0 ) {
						$current['Quantity'] = $count - $remainder;
						$current['Cost']     = $unitCents / 100;
						$items[] = $current;
					}
					if ( $remainder > 0 ) {
						$current['Quantity'] = $remainder;
						$current['Cost']     = ( $unitCents + 1 ) / 100;
						$items[] = $current;
					}
				} else {
					if ( abs( $current['Cost'] * $quantity * 100 - $cents ) > 0.000001 ) {
						throw new \InvalidArgumentException( 'Robokassa: дробное количество позиции возврата не позволяет точно передать сумму чека. Проверьте состав возврата вручную.' );
					}
					$items[] = $current;
				}
				$total += $lineTotal;
			}
		}
		return $items && abs( $total - (float) $amount ) <= 0.01 ? $items : array();
	}

	public function getPositions( \WC_Order $order ) {
		\robokassa_payment_validate_receipt_quantities( $order );
		$positions = array();
		foreach ( array( 'line_item', 'fee' ) as $type ) {
			foreach ( $order->get_items( $type ) as $item ) {
				$sum = $item->get_total();
				$tax = method_exists( $item, 'get_total_tax' ) ? $item->get_total_tax() : 0;
				if ( ! is_numeric( $sum ) || ! is_finite( (float) $sum ) || ! is_numeric( $tax ) || ! is_finite( (float) $tax ) ) {
					throw new \InvalidArgumentException( 'Robokassa: сумма позиции заказа некорректна.' );
				}
				$positions[] = array(
					'type'     => $type,
					'item'     => $item,
					'name'     => (string) $item->get_name(),
					'quantity' => $item->get_quantity(),
					'sum'      => $this->money( (float) $sum + (float) $tax ),
					'tax'      => $type === 'line_item' ? \robokassa_payment_get_item_tax( $item ) : $this->setting( $order, 'robokassa_payment_tax', \robokassa_payment_get_default_tax() ),
				);
			}
		}
		$shipping    = $order->get_shipping_total();
		$shippingTax = $order->get_shipping_tax();
		if ( ! is_numeric( $shipping ) || ! is_finite( (float) $shipping ) || ! is_numeric( $shippingTax ) || ! is_finite( (float) $shippingTax ) ) {
			throw new \InvalidArgumentException( 'Robokassa: сумма доставки заказа некорректна.' );
		}
		if ( (float) $shipping + (float) $shippingTax > 0 ) {
			$positions[] = array(
				'type'     => 'shipping',
				'item'     => null,
				'name'     => 'Доставка',
				'quantity' => 1,
				'sum'      => $this->money( (float) $shipping + (float) $shippingTax ),
				'tax'      => $this->setting( $order, 'robokassa_payment_tax', \robokassa_payment_get_default_tax() ),
			);
		}
		return $positions;
	}

	private function buildPaymentReceipt( \WC_Order $order, $capture ) {
		$country = $this->country( $order );
		$sno     = $this->setting( $order, 'robokassa_payment_sno' );
		$receipt = array();
		if ( \robokassa_payment_should_send_sno( $country, $sno ) ) {
			$receipt['sno'] = $sno;
		}
		foreach ( $this->getPositions( $order ) as $position ) {
			$current = array(
				'name'     => $position['name'],
				'quantity' => $position['quantity'],
				'sum'      => $position['sum'],
				'cost'     => (float) $position['sum'] / $position['quantity'],
			);
			if ( $country === 'RU' || $position['type'] === 'fee' || ( $capture && $position['type'] === 'shipping' ) ) {
				$current['payment_object'] = $position['type'] === 'line_item'
					? \robokassa_payment_get_item_payment_object( $position['item'] )
					: ( $position['type'] === 'shipping' ? ( $this->setting( $order, 'robokassa_payment_paymentObject_shipping' ) ?: $this->setting( $order, 'robokassa_payment_paymentObject' ) )
						: $this->feePaymentObject( $order, $capture ) );
				$current['payment_method'] = $capture && $position['type'] === 'shipping' ? 'full_payment' : $this->setting( $order, 'robokassa_payment_paymentMethod' );
			}
			$current['tax'] = \robokassa_payment_should_send_tax( $country, $sno ) ? $position['tax'] : 'none';
			if ( ! $capture && $position['type'] === 'line_item' ) {
				$current = array_merge( $current, \robokassa_payment_get_agent_manager()->getItemAgentData( $position['item'] ) );
			}
			$receipt['items'][] = $current;
		}
		return $receipt;
	}

	private function feePaymentObject( \WC_Order $order, $legacyFallback = false, $legacyPaymentObject = null ) {
		$context = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->get( $order ) : null;
		$fiscal  = is_array( $context ) && is_array( $context['fiscal'] ?? null ) ? $context['fiscal'] : array();
		$key     = 'robokassa_payment_paymentObject_fee';
		if ( array_key_exists( $key, $fiscal ) ) {
			return $fiscal[ $key ];
		}
		if ( is_array( $context ) || $legacyFallback ) {
			return $legacyPaymentObject !== null ? $legacyPaymentObject : $this->setting( $order, 'robokassa_payment_paymentObject' );
		}
		return get_option( $key, 'service' );
	}

	public function setting( \WC_Order $order, $key, $default = false ) {
		$context = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->get( $order ) : null;
		if ( is_array( $context ) && isset( $context['fiscal'] ) && is_array( $context['fiscal'] ) && array_key_exists( $key, $context['fiscal'] ) ) {
			return $context['fiscal'][ $key ];
		}
		return get_option( $key, $default );
	}

	public function country( \WC_Order $order ) {
		$context = class_exists( PaymentContext::class ) ? ( new PaymentContext() )->get( $order ) : null;
		return is_array( $context ) ? $context['country'] : get_option( 'robokassa_country_code', 'RU' );
	}

	private function assertTotal( array $items, $amount ) {
		if ( $this->sumItems( $items ) !== $this->money( $amount ) ) {
			throw new \InvalidArgumentException( 'Robokassa: сумма позиций чека не соответствует сумме заказа. Проверьте налоги, сборы и скидки.' );
		}
	}

	private function getOrder( $orderId ) {
		$order = $orderId instanceof \WC_Order ? $orderId : wc_get_order( $orderId );
		if ( ! $order instanceof \WC_Order ) {
			throw new \InvalidArgumentException( 'Robokassa: заказ для формирования чека не найден.' );
		}
		return $order;
	}

	private function money( $amount ) {
		return wc_format_decimal( $amount, (int) get_option( 'woocommerce_price_num_decimals', 2 ) );
	}

	private function sumItems( array $items ) {
		return $this->money( array_sum( array_column( $items, 'sum' ) ) );
	}
}
