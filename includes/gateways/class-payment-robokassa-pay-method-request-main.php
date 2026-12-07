<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class payment_robokassa_pay_method_request_main extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa';
		$this->method_title = 'Robokassa - Основная оплата';
		$this->long_name    = 'Оплата на платёжной странице Robokassa';
		$this->description  = get_option( 'RobokassaOrderPageDescription', 'Оплатить через Robokassa' );

		parent::__construct();
	}
}
