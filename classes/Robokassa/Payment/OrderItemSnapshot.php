<?php

namespace Robokassa\Payment;

class OrderItemSnapshot {

	const META_KEY = '_robokassa_fiscal_snapshot';

	public function capture( $item ) {
		if ( ! $item instanceof \WC_Order_Item_Product || $item->get_meta( self::META_KEY, true ) !== '' ) {
			return;
		}
		$item->add_meta_data(
			self::META_KEY,
			array(
				'version'          => 1,
				'tax'              => ( new TaxManager() )->getItemTax( $item ),
				'payment_object'   => ( new PaymentObjectManager() )->getItemPaymentObject( $item ),
				'agent'            => ( new AgentManager() )->getItemAgentData( $item ),
				'marking_required' => ( new MarkingManager() )->isEnabled() && ( new MarkingManager() )->isProductMarked( $item->get_product() ),
			),
			true
		);
	}

	public static function get( $item ) {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return null;
		}
		$snapshot = $item->get_meta( self::META_KEY, true );
		return is_array( $snapshot ) && ( $snapshot['version'] ?? null ) === 1 ? $snapshot : null;
	}
}
