<?php
/**
 * Tests for Payfast subscription token handling in WC_Gateway_PayFast.
 *
 * @package WooCommerce Gateway Payfast
 */

/**
 * Token cancellation on renewal and change payment method ITNs.
 *
 * Subscriptions are stood in for by orders: the gateway only reads and writes their meta and ID.
 */
class WC_Gateway_PayFast_Subscription_Token_Test extends WC_Payfast_Unit_Test_Case {

	private const API_URL       = 'https://api.payfast.co.za/';
	private const VALIDATE_PATH = '/eng/query/validate';
	private const OLD_TOKEN     = 'old-token-0000-1111';
	private const NEW_TOKEN     = 'new-token-2222-3333';

	/**
	 * Messages the gateway logged during the test.
	 *
	 * @var string[]
	 */
	private $logged_messages = array();

	/**
	 * Set up each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		// Real Subscriptions functions would ignore WC_Payfast_Test_Subscriptions and query their own data.
		if ( class_exists( 'WC_Subscriptions' ) ) {
			$this->markTestSkipped( 'These tests stub WooCommerce Subscriptions and cannot run with it loaded.' );
		}

		$this->logged_messages = array();

		$logged = &$this->logged_messages;
		$this->set_gateway_property(
			'logger',
			new class( $logged ) extends WC_Logger {
				/**
				 * Messages added, shared with the test.
				 *
				 * @var string[]
				 */
				private $messages;

				/**
				 * Keep a reference to the test's message list.
				 *
				 * @param string[] $messages Message list.
				 */
				public function __construct( array &$messages ) {
					$this->messages = &$messages;
				}

				/**
				 * Record a message instead of writing it to a log file.
				 *
				 * @param string $handle  Log handle.
				 * @param string $message Message.
				 * @param string $level   Log level.
				 * @return bool
				 */
				public function add( $handle, $message, $level = WC_Log_Levels::NOTICE ) {
					$this->messages[] = $message;
					return true;
				}
			}
		);

		$this->mock_http_response( self::API_URL, 200, $this->payfast_api_response( array( 'response' => true ) ) );
		$this->mock_http_response( self::VALIDATE_PATH, 200, 'VALID' );
	}

	/**
	 * Tear down each test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		// The gateway is shared between tests, so the spy logger must not outlive this one.
		$this->set_gateway_property( 'logger', null );

		parent::tear_down();
	}

	/**
	 * Create a stand-in subscription carrying a Payfast token.
	 *
	 * @param string $token        Stored Payfast token, or empty for none.
	 * @param bool   $renewal_flag Whether the renewal flag is set.
	 * @return WC_Order
	 */
	private function create_subscription( string $token, bool $renewal_flag = false ): WC_Order {
		$subscription = $this->create_order();
		if ( '' !== $token ) {
			$subscription->update_meta_data( '_payfast_subscription_token', $token );
		}
		if ( $renewal_flag ) {
			$subscription->update_meta_data( '_payfast_renewal_flag', 'true' );
		}
		$subscription->save();

		WC_Payfast_Test_Subscriptions::set_is_subscription( $subscription );

		return $subscription;
	}

	/**
	 * Get cancel requests sent to the Payfast API.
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
	 * Build COMPLETE ITN data, as Payfast posts it after a payment.
	 *
	 * @param WC_Order $order Order the ITN is for.
	 * @param string   $token Token in the ITN.
	 * @return array
	 */
	private function payment_itn_data( WC_Order $order, string $token ): array {
		return array(
			'pf_payment_id'  => '1234567',
			'payment_status' => 'COMPLETE',
			'amount_fee'     => '-2.30',
			'amount_net'     => '97.70',
			'm_payment_id'   => (string) $order->get_id(),
			'token'          => $token,
		);
	}

	/**
	 * Build a signed change payment method ITN for a subscription, as Payfast would post it.
	 *
	 * @param WC_Order $subscription Subscription whose payment method changed.
	 * @param string   $token        Token in the ITN.
	 * @return array
	 */
	private function change_payment_method_itn_data( WC_Order $subscription, string $token ): array {
		$data = array(
			'm_payment_id'     => (string) $subscription->get_id(),
			'pf_payment_id'    => '1234567',
			'payment_status'   => 'COMPLETE',
			'item_name'        => 'Test Store - ' . $subscription->get_order_number(),
			'item_description' => 'Change payment method',
			'amount_gross'     => '0.00',
			'amount_fee'       => '0.00',
			'amount_net'       => '0.00',
			'custom_str1'      => $subscription->get_order_key(),
			'custom_str2'      => '',
			'custom_str3'      => (string) $subscription->get_id(),
			'custom_str4'      => 'change_pay_method',
			'name_first'       => $subscription->get_billing_first_name(),
			'name_last'        => $subscription->get_billing_last_name(),
			'email_address'    => $subscription->get_billing_email(),
			'merchant_id'      => self::MERCHANT_ID,
			'token'            => $token,
		);

		$data['signature'] = WC_Payfast_Test_Signature::sign_posted_data( $data, self::PASS_PHRASE );
		return $data;
	}

	/**
	 * A payment ITN after a failed renewal carries a new token, so the stored one is cancelled and replaced.
	 *
	 * @return void
	 */
	public function test_payment_complete_with_new_token_cancels_old_token(): void {
		$subscription = $this->create_subscription( self::OLD_TOKEN, true );
		$order        = $this->create_order();

		$this->gateway->handle_itn_payment_complete( $this->payment_itn_data( $order, self::NEW_TOKEN ), $order, array( $subscription ) );

		$cancel_requests = $this->get_cancel_requests();
		$this->assertCount( 1, $cancel_requests );
		$this->assertSame( self::API_URL . 'subscriptions/' . self::OLD_TOKEN . '/cancel?testing=true', $cancel_requests[0]['url'] );

		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( self::NEW_TOKEN, $subscription->get_meta( '_payfast_subscription_token' ) );
		$this->assertSame( '', $subscription->get_meta( '_payfast_renewal_flag' ) );
		$this->assertContains(
			sprintf( 'Sending cancellation request for Payfast token %s for subscription %d', self::OLD_TOKEN, $subscription->get_id() ),
			$this->logged_messages
		);
	}

	/**
	 * A payment ITN carrying the stored token must not cancel it, or the subscription is left with a dead token.
	 *
	 * @return void
	 */
	public function test_payment_complete_with_stored_token_skips_cancellation(): void {
		$subscription = $this->create_subscription( self::OLD_TOKEN, true );
		$order        = $this->create_order();

		$this->gateway->handle_itn_payment_complete( $this->payment_itn_data( $order, self::OLD_TOKEN ), $order, array( $subscription ) );

		$this->assertCount( 0, $this->get_cancel_requests() );

		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( self::OLD_TOKEN, $subscription->get_meta( '_payfast_subscription_token' ) );
		$this->assertSame( '', $subscription->get_meta( '_payfast_renewal_flag' ) );
		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertContains(
			'ITN token matches the stored Payfast token, skipping cancellation on Subscription: ' . $subscription->get_id(),
			$this->logged_messages
		);
	}

	/**
	 * Without the renewal flag no token is cancelled, whatever token the ITN carries.
	 *
	 * @return void
	 */
	public function test_payment_complete_without_renewal_flag_does_not_cancel(): void {
		$subscription = $this->create_subscription( self::OLD_TOKEN );
		$order        = $this->create_order();

		$this->gateway->handle_itn_payment_complete( $this->payment_itn_data( $order, self::NEW_TOKEN ), $order, array( $subscription ) );

		$this->assertCount( 0, $this->get_cancel_requests() );
		$this->assertSame( self::NEW_TOKEN, wc_get_order( $subscription->get_id() )->get_meta( '_payfast_subscription_token' ) );
	}

	/**
	 * Changing to a new Payfast token cancels the stored token and saves the new one.
	 *
	 * @return void
	 */
	public function test_change_payment_method_with_new_token_cancels_old_token(): void {
		$subscription = $this->create_subscription( self::OLD_TOKEN );

		$this->gateway->handle_itn_request( $this->change_payment_method_itn_data( $subscription, self::NEW_TOKEN ) );

		$cancel_requests = $this->get_cancel_requests();
		$this->assertCount( 1, $cancel_requests );
		$this->assertSame( self::API_URL . 'subscriptions/' . self::OLD_TOKEN . '/cancel?testing=true', $cancel_requests[0]['url'] );
		$this->assertSame( self::NEW_TOKEN, wc_get_order( $subscription->get_id() )->get_meta( '_payfast_subscription_token' ) );
		$this->assertContains( 'Payfast token updated on Subscription: ' . $subscription->get_id(), $this->logged_messages );
	}

	/**
	 * A replayed change payment method ITN carries the stored token, which must stay active.
	 *
	 * @return void
	 */
	public function test_replayed_change_payment_method_keeps_stored_token(): void {
		$subscription = $this->create_subscription( self::OLD_TOKEN );

		$this->gateway->handle_itn_request( $this->change_payment_method_itn_data( $subscription, self::OLD_TOKEN ) );

		$this->assertCount( 0, $this->get_cancel_requests() );
		$this->assertSame( self::OLD_TOKEN, wc_get_order( $subscription->get_id() )->get_meta( '_payfast_subscription_token' ) );
		$this->assertContains( 'Possible ITN replay detected, Payfast token already stored on Subscription: ' . $subscription->get_id(), $this->logged_messages );
		$this->assertNotContains( 'Payfast token updated on Subscription: ' . $subscription->get_id(), $this->logged_messages );
	}

	/**
	 * A subscription switching to Payfast from another method has no token to cancel.
	 *
	 * @return void
	 */
	public function test_change_payment_method_without_stored_token_saves_token(): void {
		$subscription = $this->create_subscription( '' );

		$this->gateway->handle_itn_request( $this->change_payment_method_itn_data( $subscription, self::NEW_TOKEN ) );

		$this->assertCount( 0, $this->get_cancel_requests() );
		$this->assertSame( self::NEW_TOKEN, wc_get_order( $subscription->get_id() )->get_meta( '_payfast_subscription_token' ) );
	}
}
