<?php

namespace Robokassa\Payment;

class NotificationNote {

	const META_KEY = '_robokassa_result_note';

	// вызывается под блокировкой notification, общей для обоих обработчиков уведомлений
	public static function ensure( \WC_Order $order, $key, $message ) {
		if ( wc_get_order_notes(
			array(
				'order_id'   => $order->get_id(),
				'limit'      => 1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- поиск ограничен одним заказом и одной служебной заметкой для защиты от повторной записи
				'meta_key'   => self::META_KEY,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- поиск ограничен одним заказом и одной служебной заметкой для защиты от повторной записи
				'meta_value' => $key,
			)
		) ) {
			return;
		}
		// учитываем сбой между вставкой заметки и сохранением её метаданных
		foreach ( wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'search'   => $message,
			)
		) as $note ) {
			if ( $note->content === $message ) {
				return;
			}
		}
		// метка позволяет найти заметку после сбоя обработчиков
		$markNote = function ( $data, $args ) use ( $order, $key, $message ) {
			if ( (int) $args['order_id'] === $order->get_id() && $data['comment_content'] === $message ) {
				$data['comment_meta'][ self::META_KEY ] = $key;
			}
			return $data;
		};
		add_filter( 'woocommerce_new_order_note_data', $markNote, PHP_INT_MAX, 2 );
		try {
			if ( ! $order->add_order_note( $message ) ) {
				throw new \RuntimeException( 'payment note was not saved' );
			}
		} finally {
			remove_filter( 'woocommerce_new_order_note_data', $markNote, PHP_INT_MAX );
		}
	}
}
