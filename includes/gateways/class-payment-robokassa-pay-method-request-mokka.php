<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class payment_robokassa_pay_method_request_mokka extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_mokka';
		$this->method_title = 'Robokassa - Mokka';
		$this->long_name    = 'Оплата через Robokassa и сервис Mokka';
		$this->title        = 'Robokassa X Mokka';

		parent::__construct();
	}
}
