<?php
/**
 * Stand-ins for the WooCommerce functions the plugin calls.
 *
 * @package Euromail
 */

function wc_get_order( $id ) {
	return WC_Order::$orders[ $id ] ?? false;
}

function WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
	return new class() {
		public function mailer() {
			return $this;
		}

		public function get_emails() {
			return array( new WC_Email( 'customer_processing_order' ), new WC_Email( 'new_order' ) );
		}
	};
}
