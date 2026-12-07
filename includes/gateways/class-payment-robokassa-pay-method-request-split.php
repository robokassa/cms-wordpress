<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class payment_robokassa_pay_method_request_split extends \Robokassa\Payment\WC_WP_robokassa {
	public function __construct() {
		$this->id = 'robokassa_split';
		$this->method_title = 'Robokassa - Яндекс Сплит';
		$this->long_name    = 'Оплата частями через Robokassa и Яндекс Сплит';
		$this->title        = 'Robokassa X Яндекс Сплит';

		parent::__construct();
	}
}
