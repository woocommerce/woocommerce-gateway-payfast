<?php
/**
 * Tests for ITN handling in WC_Gateway_PayFast.
 *
 * @package WooCommerce Gateway Payfast
 */

/**
 * ITN callback, payment handling, and validation tests.
 */
class WC_Gateway_PayFast_ITN_Test extends WC_Payfast_Unit_Test_Case {

	/**
	 * Matched by path, because the gateway's validate URL is always the sandbox one in tests.
	 */
	private const VALIDATE_PATH = '/eng/query/validate';

	private const DEFAULT_PAYMENT_ID = '1234567';
	private const DEFAULT_AMOUNT_FEE = '-2.30';
	private const DEFAULT_AMOUNT_NET = '97.70';
	private const VALIDATION_NOTE    = 'The payment notification could not be verified with Payfast.';

	/**
	 * Build signed ITN data for an order, as Payfast would post it.
	 *
	 * @param WC_Order $order     Order the ITN is for.
	 * @param array    $overrides Fields that differ from a complete payment of the full total.
	 * @return array
	 */
	private function build_itn_data( WC_Order $order, array $overrides = array() ): array {
		$data = array_merge(
			array(
				'm_payment_id'     => (string) $order->get_id(),
				'pf_payment_id'    => self::DEFAULT_PAYMENT_ID,
				'payment_status'   => 'COMPLETE',
				'item_name'        => 'Test Store - ' . $order->get_order_number(),
				'item_description' => 'New order from Test Store',
				'amount_gross'     => $order->get_total(),
				'amount_fee'       => self::DEFAULT_AMOUNT_FEE,
				'amount_net'       => self::DEFAULT_AMOUNT_NET,
				'custom_str1'      => $order->get_order_key(),
				'custom_str2'      => '',
				'custom_str3'      => (string) $order->get_id(),
				'name_first'       => $order->get_billing_first_name(),
				'name_last'        => $order->get_billing_last_name(),
				'email_address'    => $order->get_billing_email(),
				'merchant_id'      => self::MERCHANT_ID,
			),
			$overrides
		);

		$data['signature'] = WC_Payfast_Test_Signature::sign_posted_data( $data, self::PASS_PHRASE );
		return $data;
	}

	/**
	 * Mock Payfast's validate endpoint.
	 *
	 * @param string $answer Response body, VALID or INVALID.
	 * @return void
	 */
	private function mock_payfast_validation( string $answer = 'VALID' ): void {
		$this->mock_http_response( self::VALIDATE_PATH, 200, $answer );
	}

	/**
	 * Dispatch the ITN callback and record the status requested from WordPress.
	 *
	 * @param array $data Signed ITN payload.
	 * @return int
	 */
	private function dispatch_itn( array $data ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Preserve the original test state.
		$original_post = $_POST;
		$status        = 0;
		$record_status = static function ( $header, $code ) use ( &$status ) {
			$status = $code;
			return $header;
		};
		add_filter( 'status_header', $record_status, 10, 2 );

		try {
			$_POST = wp_slash( $data );
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Exercise the existing callback registration.
			do_action( 'woocommerce_api_wc_gateway_payfast' );
		} finally {
			$_POST = $original_post;
			remove_filter( 'status_header', $record_status, 10 );
		}

		return $status;
	}

	/**
	 * A valid COMPLETE ITN pays the order and stores the Payfast fee and net amount.
	 *
	 * @return void
	 */
	public function test_complete_itn_pays_order(): void {
		$this->mock_payfast_validation();
		$order       = $this->create_order();
		$actions_ran = did_action( 'woocommerce_payfast_handle_itn_payment_complete' );

		$this->assertSame( 200, $this->dispatch_itn( $this->build_itn_data( $order ) ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( self::DEFAULT_PAYMENT_ID, $order->get_transaction_id() );
		$this->assertSame( self::DEFAULT_AMOUNT_FEE, $order->get_meta( 'payfast_amount_fee' ) );
		$this->assertSame( self::DEFAULT_AMOUNT_NET, $order->get_meta( 'payfast_amount_net' ) );
		$this->assertSame( $actions_ran + 1, did_action( 'woocommerce_payfast_handle_itn_payment_complete' ) );
	}

	/**
	 * The data is confirmed with Payfast's sandbox validate endpoint, without the signature.
	 *
	 * @return void
	 */
	public function test_itn_data_is_validated_with_payfast(): void {
		$this->mock_payfast_validation();
		$order = $this->create_order();

		$this->gateway->handle_itn_request( $this->build_itn_data( $order ) );

		$this->assertCount( 1, $this->http_requests );
		$this->assertSame( 'https://sandbox.payfast.co.za/eng/query/validate', $this->http_requests[0]['url'] );
		$this->assertArrayNotHasKey( 'signature', $this->http_requests[0]['args']['body'] );
		$this->assertSame( '1234567', $this->http_requests[0]['args']['body']['pf_payment_id'] );
	}

	/**
	 * Data changed after signing is rejected before Payfast is asked to validate it.
	 *
	 * @return void
	 */
	public function test_itn_with_invalid_signature_is_rejected(): void {
		$this->mock_payfast_validation();
		$order = $this->create_order();

		$data                 = $this->build_itn_data( $order );
		$data['amount_gross'] = '1.00';
		$this->assertSame( 200, $this->dispatch_itn( $data ) );

		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertCount( 0, $this->http_requests );
	}

	/**
	 * An ITN that Payfast does not confirm is rejected.
	 *
	 * @return void
	 */
	public function test_itn_not_confirmed_by_payfast_is_rejected(): void {
		$this->mock_payfast_validation( 'INVALID' );
		$order = $this->create_order();

		$this->assertSame( 200, $this->dispatch_itn( $this->build_itn_data( $order ) ) );

		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertSame( array(), wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	/**
	 * Responses that cannot prove or disprove an ITN.
	 *
	 * @return array[]
	 */
	public static function data_unavailable_validation_responses(): array {
		return array(
			'timeout'           => array( null, '' ),
			'HTTP 403'          => array( 403, '<html>Forbidden</html>' ),
			'HTTP 503'          => array( 503, 'VALID' ),
			'empty body'        => array( 200, '' ),
			'whitespace body'   => array( 200, " \r\n" ),
			'unrecognized body' => array( 200, 'VALID=1' ),
		);
	}

	/**
	 * An unavailable validation response will return an HTTP error without applying a payment.
	 *
	 * @dataProvider data_unavailable_validation_responses
	 *
	 * @param int|null $response_code HTTP status code, or null for a transport error.
	 * @param string   $response_body Response body.
	 * @return void
	 */
	public function test_unavailable_validation_returns_http_error( ?int $response_code, string $response_body ): void {
		if ( null === $response_code ) {
			add_filter(
				'pre_http_request',
				static function ( $preempt, $args, $url ) {
					if ( false === $preempt && str_contains( $url, self::VALIDATE_PATH ) ) {
						return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
					}
					return $preempt;
				},
				10,
				3
			);
		} else {
			$this->mock_http_response( self::VALIDATE_PATH, $response_code, $response_body );
		}
		$order       = $this->create_order();
		$actions_ran = did_action( 'woocommerce_payfast_handle_itn_payment_complete' );

		$this->assertSame( 503, $this->dispatch_itn( $this->build_itn_data( $order ) ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertNull( $order->get_date_paid() );
		$this->assertSame( '', $order->get_transaction_id() );
		$this->assertSame( '', $order->get_meta( 'payfast_amount_fee' ) );
		$this->assertSame( '', $order->get_meta( 'payfast_amount_net' ) );
		$this->assertSame( $actions_ran, did_action( 'woocommerce_payfast_handle_itn_payment_complete' ) );
		$notes = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'type'     => 'internal',
			)
		);
		$this->assertSame( array( self::VALIDATION_NOTE ), wp_list_pluck( $notes, 'content' ) );
	}

	/**
	 * A retryable validation error cannot add a note to an order with a different key.
	 *
	 * @return void
	 */
	public function test_unavailable_validation_does_not_add_note_to_unmatched_order(): void {
		$order = $this->create_order();
		$data  = $this->build_itn_data( $order, array( 'custom_str1' => 'wc_order_wrongkey' ) );

		$this->assertSame( 503, $this->dispatch_itn( $data ) );
		$this->assertSame( array(), wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	/**
	 * An initial validation failure leaves the next delivery free to complete the payment.
	 *
	 * @return void
	 */
	public function test_valid_itn_replay_completes_payment_after_validation_failure(): void {
		$order = $this->create_order();
		$data  = $this->build_itn_data( $order );

		// The bootstrap blocks unmocked HTTP requests.
		$this->assertSame( 503, $this->dispatch_itn( $data ) );
		$this->assertSame( 200, $this->dispatch_itn( array_merge( $data, array( 'signature' => 'invalid' ) ) ) );
		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );

		$this->mock_payfast_validation( "VALID\r\n" );
		$this->assertSame( 200, $this->dispatch_itn( $data ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( self::DEFAULT_PAYMENT_ID, $order->get_transaction_id() );
	}

	/**
	 * Invalid ITNs that are signed correctly and confirmed by Payfast.
	 *
	 * @return array[]
	 */
	public static function data_rejected_itn_overrides(): array {
		return array(
			'amount below the order total' => array( array( 'amount_gross' => '50.00' ) ),
			'amount above the order total' => array( array( 'amount_gross' => '100.02' ) ),
			'wrong order key'              => array( array( 'custom_str1' => 'wc_order_wrongkey' ) ),
		);
	}

	/**
	 * A signed and confirmed ITN is still rejected when it does not match the order.
	 *
	 * @dataProvider data_rejected_itn_overrides
	 *
	 * @param array $overrides ITN fields.
	 * @return void
	 */
	public function test_itn_not_matching_order_is_rejected( array $overrides ): void {
		$this->mock_payfast_validation();
		$order = $this->create_order();

		$this->assertSame( 200, $this->dispatch_itn( $this->build_itn_data( $order, $overrides ) ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'pending', $order->get_status() );
	}

	/**
	 * Amounts within a cent of the order total are accepted, so float rounding cannot fail a payment.
	 *
	 * @return void
	 */
	public function test_itn_amount_within_a_cent_is_accepted(): void {
		$this->mock_payfast_validation();
		$order = $this->create_order();

		$this->gateway->handle_itn_request( $this->build_itn_data( $order, array( 'amount_gross' => '100.001' ) ) );

		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
	}

	/**
	 * Payfast only charges ZAR, so an ITN for an order in another currency is rejected.
	 *
	 * @return void
	 */
	public function test_itn_for_non_zar_order_is_rejected(): void {
		$this->mock_payfast_validation();
		$order = $this->create_order( array( 'currency' => 'USD' ) );

		$this->gateway->handle_itn_request( $this->build_itn_data( $order ) );

		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
	}

	/**
	 * A Blocks checkout draft can still be changed by the customer, so an ITN for one is rejected.
	 *
	 * @return void
	 */
	public function test_itn_for_checkout_draft_order_is_rejected(): void {
		$this->mock_payfast_validation();
		$order = $this->create_order( array( 'status' => 'checkout-draft' ) );

		$this->gateway->handle_itn_request( $this->build_itn_data( $order ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'checkout-draft', $order->get_status() );
	}

	/**
	 * Change an order while Payfast is validating an ITN for it.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $props    Order properties to save during the validation request.
	 * @return void
	 */
	private function change_order_during_validation( int $order_id, array $props ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $order_id, $props ) {
				if ( false !== strpos( $url, self::VALIDATE_PATH ) ) {
					$order = wc_get_order( $order_id );
					$order->set_props( $props );
					$order->save();
				}
				return $preempt;
			},
			5,
			3
		);
	}

	/**
	 * Order changes made while Payfast validates the ITN, which the order data was checked against.
	 *
	 * @return array[]
	 */
	public static function data_order_changes_during_validation(): array {
		return array(
			'total changed'       => array( array( 'total' => '200.00' ) ),
			'reverted to a draft' => array( array( 'status' => 'checkout-draft' ) ),
		);
	}

	/**
	 * The order is checked as it is after Payfast's validation request, not as it was when the ITN arrived,
	 * so a change made during that request cannot slip through.
	 *
	 * @dataProvider data_order_changes_during_validation
	 *
	 * @param array $props Order properties changed during validation.
	 * @return void
	 */
	public function test_itn_checks_order_as_it_is_after_validation( array $props ): void {
		$this->mock_payfast_validation();
		$order = $this->create_order();
		$data  = $this->build_itn_data( $order );
		$this->change_order_during_validation( $order->get_id(), $props );

		$this->gateway->handle_itn_request( $data );

		$this->assertCount( 1, $this->http_requests );
		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
	}

	/**
	 * Non-complete payment statuses and the order status each one leads to.
	 *
	 * @return array[]
	 */
	public static function data_payment_statuses(): array {
		return array(
			'failed'  => array( 'FAILED', 'failed' ),
			'pending' => array( 'PENDING', 'on-hold' ),
		);
	}

	/**
	 * Failed and pending ITNs update the order status without paying it.
	 *
	 * @dataProvider data_payment_statuses
	 *
	 * @param string $payment_status  Payfast payment status.
	 * @param string $expected_status Expected order status.
	 * @return void
	 */
	public function test_itn_payment_status_updates_order( string $payment_status, string $expected_status ): void {
		$this->mock_payfast_validation();
		$order = $this->create_order();

		$this->gateway->handle_itn_request( $this->build_itn_data( $order, array( 'payment_status' => $payment_status ) ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $expected_status, $order->get_status() );
		$this->assertFalse( $order->is_paid() );
	}

	/**
	 * A completed order is not changed by a later ITN, for example a replayed or delayed one.
	 *
	 * @return void
	 */
	public function test_itn_for_completed_order_is_ignored(): void {
		$this->mock_payfast_validation();
		$order = $this->create_order( array( 'status' => 'completed' ) );

		$this->gateway->handle_itn_request( $this->build_itn_data( $order, array( 'payment_status' => 'FAILED' ) ) );

		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * In live mode, an ITN from an address outside Payfast's ranges is rejected before validation.
	 *
	 * @return void
	 */
	public function test_live_mode_rejects_itn_from_unknown_ip(): void {
		$this->update_gateway_settings( array( 'testmode' => 'no' ) );
		$this->mock_payfast_validation();
		$order                  = $this->create_order();
		$_SERVER['REMOTE_ADDR'] = self::UNKNOWN_IP;

		$this->gateway->handle_itn_request( $this->build_itn_data( $order ) );

		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertCount( 0, $this->http_requests );
	}

	/**
	 * In live mode, an ITN from a documented Payfast address is processed.
	 *
	 * @return void
	 */
	public function test_live_mode_accepts_itn_from_payfast_ip(): void {
		$this->update_gateway_settings( array( 'testmode' => 'no' ) );
		$this->mock_payfast_validation();
		$order                  = $this->create_order();
		$_SERVER['REMOTE_ADDR'] = self::PAYFAST_ITN_IP;

		$this->gateway->handle_itn_request( $this->build_itn_data( $order ) );

		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
	}

	/**
	 * Get the notes on an order that report a Payfast payment that could not be applied.
	 *
	 * @param WC_Order    $order            The order.
	 * @param string|null $expect_note_type The type of note the original order should get, or null if no specific note is expected.
	 * @return string[] Note contents.
	 * @throws InvalidArgumentException If the note type is invalid.
	 */
	private function get_unapplied_payment_notes( WC_Order $order, ?string $expect_note_type = null ): array {
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );

		$subscription_note_check = function ( $content ) {
			return str_contains( $content, 'for this subscription was not applied: we could not link it to a renewal order.' );
		};
		$no_order_note_check     = function ( $content ) {
			return str_contains( $content, 'was not applied: the order it was charged for could not be found.' );
		};

		if ( null === $expect_note_type ) {
			$filter_function = function ( $content ) use ( $subscription_note_check, $no_order_note_check ) {
				return $subscription_note_check( $content ) || $no_order_note_check( $content );
			};
		} elseif ( 'no_order' === $expect_note_type ) {
			$filter_function = $no_order_note_check;
		} elseif ( 'subscription' === $expect_note_type ) {
			$filter_function = $subscription_note_check;
		} else {
			throw new InvalidArgumentException( 'Invalid note type: ' . $expect_note_type ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return array_values(
			array_filter(
				wp_list_pluck( $notes, 'content' ),
				$filter_function
			)
		);
	}

	/**
	 * Verify that an ITN left the order unpaid, and that it got an unapplied payment note only when expected.
	 *
	 * @param WC_Order    $order            Order the ITN was for.
	 * @param int         $actions_ran      Count of the payment complete action before the ITN.
	 * @param string|null $expect_note_type The type of note the original order should get, or null if no note is expected.
	 * @return void
	 */
	private function verify_itn_not_applied( WC_Order $order, int $actions_ran, ?string $expect_note_type ): void {
		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( '', $order->get_transaction_id() );
		$this->assertSame( $actions_ran, did_action( 'woocommerce_payfast_handle_itn_payment_complete' ) );

		$unapplied_payment_notes = $this->get_unapplied_payment_notes( $order, $expect_note_type );
		if ( null === $expect_note_type ) {
			$this->assertSame( array(), $unapplied_payment_notes );
			return;
		}

		$this->assertCount( 1, $unapplied_payment_notes );
		$this->assertStringContainsString( self::DEFAULT_PAYMENT_ID, $unapplied_payment_notes[0] );
		$this->assertStringContainsString( self::DEFAULT_ORDER_TOTAL, $unapplied_payment_notes[0] );
	}

	/**
	 * Combine each case with the ITN variations that decide whether an unapplied payment note is added.
	 * Only a complete payment with the right order key gets a note.
	 *
	 * @param array $cases Test case values, keyed by name.
	 * @return array[] Each entry is the case value, the ITN overrides, and whether a note is expected.
	 */
	private static function with_unapplied_payment_note_cases( array $cases ): array {
		$note_cases = array(
			'payment complete' => array( array( 'payment_status' => 'COMPLETE' ), true ),
			'payment pending'  => array( array( 'payment_status' => 'PENDING' ), false ),
			'payment failed'   => array( array( 'payment_status' => 'FAILED' ), false ),
			'wrong order key'  => array( array( 'custom_str1' => 'wc_order_wrongkey' ), false ),
		);

		$test_cases = array();
		foreach ( $cases as $case_name => $case ) {
			foreach ( $note_cases as $note_case_name => list( $itn_overrides, $expect_note ) ) {
				$test_cases[ "{$case_name} - {$note_case_name}" ] = array( $case, $itn_overrides, $expect_note );
			}
		}
		return $test_cases;
	}

	/**
	 * Renewal order IDs that cannot be resolved to a renewal order. Subscriptions is not loaded in
	 * the tests, so no order counts as a renewal order, whether it exists or not.
	 *
	 * @return array[]
	 */
	public static function provide_unresolvable_renewal_orders(): array {
		return self::with_unapplied_payment_note_cases(
			array(
				'order that does not exist'     => 'missing',
				'existing order, not a renewal' => 'existing',
			)
		);
	}

	/**
	 * An ITN that specifies a renewal order that cannot be found should not be processed, and the
	 * original order should get a note if the payment was complete.
	 *
	 * @dataProvider provide_unresolvable_renewal_orders
	 *
	 * @param string $renewal_order    Whether the renewal order ID points at a missing or an existing order.
	 * @param array  $itn_overrides    ITN fields that differ from the defaults.
	 * @param bool   $expect_note      Whether the original order should get a note.
	 * @return void
	 */
	public function test_itn_for_unresolvable_renewal_order_is_rejected_and_maybe_gets_order_note( string $renewal_order, array $itn_overrides, bool $expect_note ): void {
		$this->mock_payfast_validation();
		$order       = $this->create_order();
		$other_order = $this->create_order();
		$renewal_id  = 'existing' === $renewal_order ? $other_order->get_id() : $other_order->get_id() + 1000;
		$actions_ran = did_action( 'woocommerce_payfast_handle_itn_payment_complete' );

		$itn_overrides['item_description'] = wp_json_encode( array( 'renewal_order_id' => $renewal_id ) );
		$this->gateway->handle_itn_request( $this->build_itn_data( $order, $itn_overrides ) );

		$this->verify_itn_not_applied( $order, $actions_ran, $expect_note ? 'no_order' : null );
		$other_order = wc_get_order( $other_order->get_id() );
		$this->assertFalse( $other_order->is_paid() );
		$this->assertSame( 'pending', $other_order->get_status() );
	}

	/**
	 * Get a mocked gateway that treats one order as a subscription via is_subscription().
	 *
	 * @param int $subscription_id ID of the order to treat as a subscription.
	 * @return WC_Gateway_PayFast
	 */
	private function get_mock_gateway_with_subscription( int $subscription_id ): WC_Gateway_PayFast {
		return new class( $this->gateway, $subscription_id ) extends WC_Gateway_PayFast {
			/**
			 * ID of the order to treat as a subscription.
			 *
			 * @var int
			 */
			private $subscription_id;

			/**
			 * Copy the state of an existing gateway, but don't run the parent constructor.
			 *
			 * @param WC_Gateway_PayFast $gateway         Gateway to copy.
			 * @param int                $subscription_id ID of the order to treat as a subscription.
			 */
			public function __construct( WC_Gateway_PayFast $gateway, int $subscription_id ) {
				foreach ( get_object_vars( $gateway ) as $name => $value ) {
					$this->$name = $value;
				}
				$this->subscription_id = $subscription_id;
			}

			/**
			 * Whether the order is the one treated as a subscription.
			 *
			 * @param WC_Order|int $order Order or order ID.
			 * @return bool
			 */
			public function is_subscription( $order ) {
				$order_id = $order instanceof WC_Order ? $order->get_id() : absint( $order );
				return $order_id === $this->subscription_id;
			}
		};
	}

	/**
	 * Item descriptions that give no usable renewal order ID.
	 *
	 * @return array[]
	 */
	public static function provide_subscription_itns_without_renewal_order_id(): array {
		return self::with_unapplied_payment_note_cases(
			array(
				'description is not JSON' => 'New order from Test Store',
				'empty renewal order ID'  => wp_json_encode( array( 'renewal_order_id' => 0 ) ),
				'no renewal order ID'     => wp_json_encode( array( 'other' => 'value' ) ),
			)
		);
	}

	/**
	 * An ITN for a subscription, rather than one of its orders, should not be processed, and the
	 * subscription should get a note if the payment was complete.
	 *
	 * @dataProvider provide_subscription_itns_without_renewal_order_id
	 *
	 * @param string $item_description ITN item description.
	 * @param array  $itn_overrides    ITN fields that differ from the defaults.
	 * @param bool   $expect_note      Whether the original order should get a note.
	 * @return void
	 */
	public function test_itn_for_subscription_without_renewal_order_is_rejected_and_maybe_gets_order_note( string $item_description, array $itn_overrides, bool $expect_note ): void {
		$this->mock_payfast_validation();
		$subscription = $this->create_order();
		$gateway      = $this->get_mock_gateway_with_subscription( $subscription->get_id() );
		$actions_ran  = did_action( 'woocommerce_payfast_handle_itn_payment_complete' );

		// The ITN amount matches the order total, so only the subscription check can reject it.
		$itn_overrides['item_description'] = $item_description;
		$gateway->handle_itn_request( $this->build_itn_data( $subscription, $itn_overrides ) );

		$this->verify_itn_not_applied( $subscription, $actions_ran, $expect_note ? 'subscription' : null );
	}

	/**
	 * Control case for {@see test_itn_for_subscription_without_renewal_order_is_rejected_and_maybe_gets_order_note()}:
	 * the same ITN is applied when the order is not a subscription, so the subscription check is what rejects it.
	 *
	 * @return void
	 */
	public function test_itn_for_order_that_is_not_subscription_is_applied_by_gateway_copy(): void {
		$this->mock_payfast_validation();
		$order   = $this->create_order();
		$gateway = $this->get_mock_gateway_with_subscription( $order->get_id() + 1000 );

		$gateway->handle_itn_request( $this->build_itn_data( $order ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( array(), $this->get_unapplied_payment_notes( $order ) );
	}

	/**
	 * ITN data is valid when Payfast's validate endpoint answers VALID.
	 *
	 * @return void
	 */
	public function test_validate_response_data_accepts_valid_response(): void {
		$this->mock_payfast_validation();

		$this->assertTrue( $this->gateway->validate_response_data( array( 'pf_payment_id' => '1' ) ) );
		$this->assertCount( 1, $this->http_requests );
	}

	/**
	 * ITN data is rejected when the validation request fails, which is what an unmocked request does in tests.
	 *
	 * @return void
	 */
	public function test_validate_response_data_rejects_failed_request(): void {
		$this->assertFalse( $this->gateway->validate_response_data( array( 'pf_payment_id' => '1' ) ) );
	}
}
