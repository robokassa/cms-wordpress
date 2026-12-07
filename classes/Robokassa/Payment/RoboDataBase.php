<?php

namespace Robokassa\Payment;

/**
 * Класс-обертка над $wpdb для выполнения запросов.
 */
class RoboDataBase {
	/**
	 * @var \wpdb
	 */
	private $db;

	/**
	 * @param \wpdb $db
	 */
	public function __construct( \wpdb $db ) {
		$this->db = $db;
	}

	/**
	 * Выполняет произвольный SQL-запрос.
	 *
	 * @param string $sql
	 * @param array  $args
	 *
	 * @return int|false
	 */
	public function query( $sql, array $args = array() ) {
		$prepared = $this->prepare( $sql, $args );
		$result   = $this->db->query( $prepared );

		if ( $result === false ) {
			$this->logError();
		}

		return $result;
	}

	/**
	 * Возвращает одиночное значение.
	 *
	 * @param string $sql
	 * @param array  $args
	 *
	 * @return string|null
	 */
	public function getVar( $sql, array $args = array() ) {
		$prepared = $this->prepare( $sql, $args );
		$value    = $this->db->get_var( $prepared );

		if ( $value === null && $this->db->last_error !== '' ) {
			$this->logError();
		}

		return $value;
	}

	/**
	 * Выполняет INSERT-запрос.
	 *
	 * @param string $table
	 * @param array  $data
	 * @param array  $format
	 *
	 * @return int|false
	 */
	public function insert( $table, array $data, array $format = array() ) {
		$result = $this->db->insert( $table, $data, $format ?: null );

		if ( $result === false ) {
			$this->logError();
		}

		return $result;
	}

	/**
	 * Выполняет UPDATE-запрос.
	 *
	 * @param string $table
	 * @param array  $data
	 * @param array  $where
	 * @param array  $data_format
	 * @param array  $where_format
	 *
	 * @return int|false
	 */
	public function update( $table, array $data, array $where, array $data_format = array(), array $where_format = array() ) {
		$result = $this->db->update( $table, $data, $where, $data_format ?: null, $where_format ?: null );

		if ( $result === false ) {
			$this->logError();
		}

		return $result;
	}

	public function hasError() {
		return $this->db->last_error !== '';
	}

	/**
	 * Подготавливает запрос к выполнению.
	 *
	 * @param string $sql
	 * @param array  $args
	 *
	 * @return string
	 */
	private function prepare( $sql, array $args ) {
		return empty( $args ) ? $sql : $this->db->prepare( $sql, $args );
	}

	/**
	 * Логирует ошибки базы данных.
	 *
	 * @return void
	 */
	private function logError() {
		if ( $this->db->last_error === '' ) {
			return;
		}

		( new DebugLogger() )->log( 'database_operation_failed' );
	}
}
