<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class payment_robokassa_pay_method_request_credit extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_credit';
		$this->method_title = 'Robokassa - Рассрочка или кредит';
		$this->long_name    = 'Рассрочка или кредит через Robokassa';
		$this->title        = 'Рассрочка или кредит';

		parent::__construct();
	}
}
