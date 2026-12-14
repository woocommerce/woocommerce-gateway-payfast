<?php
/**
 * Tests for cancelling Payfast subscription tokens in WC_Gateway_PayFast.
 *
 * @package WooCommerce Gateway Payfast
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;

require_once __DIR__ . '/includes/wc-payfast-subscriptions-stub.php';

/**
 * Tests related to WC_Gateway_PayFast subscription handling.
 */
class WC_Gateway_PayFast_Subscription_Test extends WC_Payfast_Unit_Test_Case {

	private const TOKEN = 'shared-token';

	/**
	 * Mock the Payfast cancel endpoint, so a cancel request is recorded rather than blocked.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->mock_http_response(
			'https://api.payfast.co.za/subscriptions/',
			200,
			$this->payfast_api_response( array( 'response' => true ) )
		);
	}

	/**
	 * Order storage to run each test with.
	 *
	 * @return array[]
	 */
	public static function provide_woocommerce_order_storage(): array {
		return array(
			'posts' => array( false ),
			'HPOS'  => array( true ),
		);
	}

	/**
	 * Set WooCommerce order storage. Sync is disabled so the tables are not mirrored.
	 *
	 * @param bool $use_hpos Whether to enable or disable HPOS.
	 * @return void
	 */
	private function set_woocommerce_order_storage( bool $use_hpos ): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, wc_bool_to_string( $use_hpos ) );
		update_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION, 'no' );
	}

	/**
	 * Create a mock subscription holding a Payfast token.
	 *
	 * @param string $token          Payfast subscription token.
	 * @param string $payment_method Payment method id.
	 * @param string $status         Order status.
	 * @return WC_Order
	 */
	private function create_subscription( string $token, string $payment_method = 'payfast', string $status = 'on-hold' ): WC_Order {
		$subscription = $this->create_order(
			array(
				'payment_method' => $payment_method,
				'status'         => $status,
			)
		);
		$subscription->update_meta_data( '_payfast_subscription_token', $token );
		$subscription->save();

		return $subscription;
	}

	/**
	 * Get the HTTP requests that cancel a subscription.
	 *
	 * @return array[]
	 */
	private function get_cancel_requests(): array {
		return array_values(
			array_filter(
				$this->http_requests,
				function ( $request ) {
					return false !== strpos( $request['url'], '/cancel' );
				}
			)
		);
	}

	/**
	 * The token is cancelled when no other subscription uses it.
	 *
	 * @dataProvider provide_woocommerce_order_storage
	 *
	 * @param bool $use_hpos Whether to store orders in the HPOS tables.
	 * @return void
	 */
	public function test_cancels_token_used_only_by_this_subscription( bool $use_hpos ): void {
		$this->set_woocommerce_order_storage( $use_hpos );
		$subscription = $this->create_subscription( self::TOKEN );
		$this->create_subscription( 'other-token' );

		$this->gateway->cancel_subscription_listener( $subscription );

		$requests = $this->get_cancel_requests();
		$this->assertCount( 1, $requests );
		$this->assertStringContainsString( 'subscriptions/' . self::TOKEN . '/cancel', $requests[0]['url'] );
		$this->assertSame( 'PUT', $requests[0]['args']['method'] );
	}

	/**
	 * The token is kept when another active Payfast subscription still charges it.
	 *
	 * @dataProvider provide_woocommerce_order_storage
	 *
	 * @param bool $use_hpos Whether to store orders in the HPOS tables.
	 * @return void
	 */
	public function test_keeps_token_used_by_another_payfast_subscription( bool $use_hpos ): void {
		$this->set_woocommerce_order_storage( $use_hpos );
		$subscription = $this->create_subscription( self::TOKEN );
		$this->create_subscription( self::TOKEN );

		$this->gateway->cancel_subscription_listener( $subscription );

		$this->assertSame( array(), $this->get_cancel_requests() );
	}

	/**
	 * The token is cancelled when the other subscription holding it has moved to another payment method.
	 *
	 * @dataProvider provide_woocommerce_order_storage
	 *
	 * @param bool $use_hpos Whether to store orders in the HPOS tables.
	 * @return void
	 */
	public function test_cancels_token_left_on_subscription_with_another_payment_method( bool $use_hpos ): void {
		$this->set_woocommerce_order_storage( $use_hpos );
		$subscription = $this->create_subscription( self::TOKEN );
		$this->create_subscription( self::TOKEN, 'bacs' );

		$this->gateway->cancel_subscription_listener( $subscription );

		$this->assertCount( 1, $this->get_cancel_requests() );
	}

	/**
	 * No request is sent for a subscription without a token.
	 *
	 * @return void
	 */
	public function test_skips_subscription_without_token(): void {
		$subscription = $this->create_subscription( '' );
		$this->create_subscription( self::TOKEN );

		$this->gateway->cancel_subscription_listener( $subscription );

		$this->assertSame( array(), $this->http_requests );
	}
}
