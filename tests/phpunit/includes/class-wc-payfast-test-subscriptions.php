<?php
/**
 * State for the WooCommerce Subscriptions stubs.
 *
 * @package WooCommerce Gateway Payfast
 */

/**
 * Decides which orders the `wcs_*` stubs in wcs-function-stubs.php treat as subscriptions.
 *
 * The state is static because the stubs are global functions with no other way to reach it.
 * It outlives a single test, so WC_Payfast_Unit_Test_Case::tear_down() calls reset() after every test.
 */
final class WC_Payfast_Test_Subscriptions {

	/**
	 * Whether each order is a subscription, keyed by order ID. Orders not listed are not considered subscriptions.
	 *
	 * @var bool[]
	 */
	private static $subscriptions = array();

	/**
	 * Set whether an order is a subscription.
	 *
	 * @param WC_Order|int $order           Order or order ID.
	 * @param bool         $is_subscription Whether the order is a subscription.
	 * @return void
	 */
	public static function set_is_subscription( $order, bool $is_subscription = true ): void {
		self::$subscriptions[ self::get_order_id( $order ) ] = $is_subscription;
	}

	/**
	 * Whether an order is a subscription.
	 *
	 * @param WC_Order|int $order Order or order ID.
	 * @return bool
	 */
	public static function is_subscription( $order ): bool {
		return self::$subscriptions[ self::get_order_id( $order ) ] ?? false;
	}

	/**
	 * Reset state.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$subscriptions = array();
	}

	/**
	 * Order ID for an order or order ID; 0 for anything else.
	 *
	 * @param WC_Order|int $order Order or order ID.
	 * @return int
	 */
	private static function get_order_id( $order ): int {
		if ( $order instanceof WC_Order ) {
			return $order->get_id();
		}
		if ( is_int( $order ) ) {
			return $order;
		}
		if ( is_scalar( $order ) && ctype_digit( (string) $order ) ) {
			return absint( $order );
		}
		return 0;
	}
}
