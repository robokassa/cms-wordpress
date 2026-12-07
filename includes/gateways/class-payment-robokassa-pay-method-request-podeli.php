<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class payment_robokassa_pay_method_request_podeli extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_podeli';
		$this->method_title = 'Robokassa - Подели';
		$this->long_name    = 'Оплата частями через Robokassa и сервис «Подели»';
		$this->title        = 'Robokassa Х Подели';

		parent::__construct();
	}
}
