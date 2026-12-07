<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Подготавливает список элементов в массив.
 *
 * @param mixed $value
 *
 * @return array
 */
if ( ! function_exists( 'robokassa_labels_wrap_list' ) ) {
	function robokassa_labels_wrap_list( $value ) {
		if ( ! is_array( $value ) ) {
			return $value === null ? array() : array( $value );
		}

		return $value === array() || array_keys( $value ) === range( 0, count( $value ) - 1 ) ? $value : array( $value );
	}
}

/**
 * Добавляет данные по алиасу в результирующий массив.
 *
 * @param array $aliases
 * @param array $attributes
 *
 * @return void
 */
if ( ! function_exists( 'robokassa_labels_register_alias' ) ) {
	function robokassa_labels_register_alias( array &$aliases, array $attributes ) {
		$alias = strtoupper( trim( (string) ( $attributes['Alias'] ?? '' ) ) );
		if ( $alias === '' ) {
			return;
		}
		if ( ! isset( $aliases[ $alias ] ) ) {
			$aliases[ $alias ] = array(
				'Alias' => $alias,
			);
		}
		if ( isset( $attributes['MinValue'] ) && $attributes['MinValue'] !== '' ) {
			$aliases[ $alias ]['MinValue'] = (string) $attributes['MinValue'];
		}
		if ( isset( $attributes['MaxValue'] ) && $attributes['MaxValue'] !== '' ) {
			$aliases[ $alias ]['MaxValue'] = (string) $attributes['MaxValue'];
		}
	}
}

/**
 * Формирует карту доступных алиасов с ограничениями сумм.
 *
 * @param mixed $currencies
 *
 * @return array
 */
if ( ! function_exists( 'robokassa_labels_collect_aliases' ) ) {
	function robokassa_labels_collect_aliases( $currencies ) {
		$data = json_decode( wp_json_encode( $currencies ), true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$aliases = array();
		$groups  = $data['Groups']['Group'] ?? array();
		foreach ( robokassa_labels_wrap_list( $groups ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$items = $group['Items']['Currency'] ?? array();
			foreach ( robokassa_labels_wrap_list( $items ) as $currency ) {
				if ( ! is_array( $currency ) ) {
					continue;
				}
				$attributes = $currency['@attributes'] ?? array();
				if ( ! is_array( $attributes ) ) {
					continue;
				}
				robokassa_labels_register_alias( $aliases, $attributes );
			}
		}
		ksort( $aliases );
		return $aliases;
	}
}

/**
 * Обновляет локальный список доступных способов оплаты Robokassa.
 *
 * @param bool $display_errors
 *
 * @return bool
 */
if ( ! function_exists( 'robokassa_update_currency_labels' ) ) {
	function robokassa_update_currency_labels( $display_errors = false ) {
		return ( new \Robokassa\Payment\CurrencyCatalog() )->refresh( $display_errors );
	}
}
