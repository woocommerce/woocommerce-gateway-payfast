<?php
/**
 * WooCommerce Subscriptions function stubs.
 *
 * @package WooCommerce Gateway Payfast
 */

/*
 * WooCommerce Subscriptions is not loaded in the PHPUnit environment, but the change payment
 * method ITN path calls wcs_is_subscription() and wcs_get_subscription() directly. These stubs
 * allow tests to manage the return values via WC_Payfast_Test_Subscriptions.
 */
if ( ! function_exists( 'wcs_is_subscription' ) ) {
	/**
	 * Test stub for wcs_is_subscription().
	 *
	 * @param mixed $subscription Order ID or object.
	 * @return bool
	 */
	function wcs_is_subscription( $subscription ) {
		return WC_Payfast_Test_Subscriptions::is_subscription( $subscription );
	}
}

if ( ! function_exists( 'wcs_get_subscription' ) ) {
	/**
	 * Test stub for wcs_get_subscription().
	 *
	 * @param mixed $subscription Order ID or object.
	 * @return WC_Order|false
	 */
	function wcs_get_subscription( $subscription ) {
		if ( ! WC_Payfast_Test_Subscriptions::is_subscription( $subscription ) ) {
			return false;
		}

		return wc_get_order( $subscription instanceof WC_Order ? $subscription->get_id() : $subscription );
	}
}
