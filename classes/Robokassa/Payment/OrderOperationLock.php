<?php

namespace Robokassa\Payment;

class OrderOperationLock {

	private static $active = array();
	private $database;
	private $name;

	private function __construct( $database, $name ) {
		$this->database = $database;
		$this->name     = $name;
	}

	public static function acquire( $orderId, $operation, ?\wpdb $database = null ) {
		global $wpdb;
		$connection = $database ?: $wpdb;
		if ( ! $connection instanceof \wpdb || ! is_callable( array( $connection, 'get_var' ) ) ) {
			return new \WP_Error( 'robokassa_operation_storage_unavailable', 'Robokassa: блокировка операции недоступна.' );
		}
		$name = 'robokassa_op_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . ':' . $connection->prefix . ':' . (int) $orderId . ':' . $operation );
		if ( isset( self::$active[ $name ] ) ) {
			return new \WP_Error( 'robokassa_operation_locked', 'Robokassa: операция уже выполняется.' );
		}
		$locked = $connection->get_var( $connection->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) );
		if ( (string) $locked !== '1' ) {
			return new \WP_Error( 'robokassa_operation_locked', 'Robokassa: операция уже выполняется или блокировка недоступна.' );
		}
		self::$active[ $name ] = true;
		return new self( $connection, $name );
	}

	public static function freshOrder( $orderId ) {
		$store = \WC_Data_Store::load( 'order' );
		if ( method_exists( $store->get_current_class_name(), 'clear_cached_data' ) ) {
			$store->clear_cached_data( array( (int) $orderId ) );
		}
		wp_cache_delete( $orderId, 'posts' );
		wp_cache_delete( $orderId, 'post_meta' );
		$order = wc_get_order( $orderId );
		if ( $order instanceof \WC_Order ) {
			$order->read_meta_data( true );
		}
		return $order;
	}

	public function release() {
		if ( ! isset( self::$active[ $this->name ] ) ) {
			return;
		}
		unset( self::$active[ $this->name ] );
		$this->database->get_var( $this->database->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name ) );
	}
}
