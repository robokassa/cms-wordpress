<?php

require_once __DIR__ . '/WordPressBoundaryFixtures.php';

if (!class_exists('WC_Order_Factory')) {
	class WC_Order_Factory {
		public static function get_order_item($itemId) {
			$GLOBALS['robokassa_test_order_item_reads'][] = $itemId;
			return $GLOBALS['robokassa_test_order_items'][$itemId] ?? false;
		}
	}
}
