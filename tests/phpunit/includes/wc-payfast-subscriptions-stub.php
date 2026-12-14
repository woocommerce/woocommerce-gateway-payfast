<?php
/**
 * Stand-ins for WooCommerce Subscriptions functions, which the PHPUnit bootstrap does not load.
 *
 * Defining them changes what the gateway sees for every later test in the run, so only test files
 * that need them load this file.
 *
 * @package WooCommerce Gateway Payfast
 */

if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
	/**
	 * Stand-in for the WooCommerce Subscriptions function, which the tests do not load.
	 *
	 * Subscriptions are orders stored by the active order data store. Like Subscriptions, this queries
	 * posts with WP_Query and the HPOS tables with wc_get_orders(), passing the meta query through as-is.
	 *
	 * @param array $args Query arguments.
	 * @return WC_Order[]
	 */
	function wcs_get_subscriptions( $args ) {
		$statuses = array_intersect(
			array_map(
				function ( $status ) {
					return 'wc-' . $status;
				},
				$args['subscription_status']
			),
			array_keys( wc_get_order_statuses() )
		);

		if ( ! Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$ids = get_posts(
				array(
					'post_type'      => 'shop_order',
					'post_status'    => $statuses,
					'posts_per_page' => $args['subscriptions_per_page'],
					'fields'         => 'ids',
					'meta_query'     => $args['meta_query'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				)
			);

			return array_map( 'wc_get_order', $ids );
		}

		return wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => $args['subscriptions_per_page'],
				'status'     => $statuses,
				'meta_query' => $args['meta_query'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
	}
}
