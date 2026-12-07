<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class payment_robokassa_pay_method_request_sbp extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_sbp';
		$this->method_title = 'Robokassa - СБП';
		$this->long_name    = 'Оплата через Robokassa по Системе быстрых платежей (СБП)';
		$this->title        = 'Оплата через QR-код СБП';

		parent::__construct();
	}
}
