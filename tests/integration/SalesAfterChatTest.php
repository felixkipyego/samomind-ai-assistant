<?php
/**
 * Sales after a chat against real WooCommerce, with HPOS on and off: the ref
 * saved at both checkouts, one report after payment, cash on delivery, and the
 * full refund. The requests are caught before they leave the machine.
 *
 * @package SAMOMIND
 */

class SalesAfterChatTest extends SAMOMIND_Integration_TestCase {

	const REF = 'sr1.AbCdEfGhIjKlMnOpQrStUv';

	/**
	 * Options a test changes, put back afterwards.
	 *
	 * @var array
	 */
	private $saved = array();

	/**
	 * Requests caught: array( url, decoded body ).
	 *
	 * @var array
	 */
	private $requests = array();

	/**
	 * HTTP status the caught requests answer with.
	 *
	 * @var int
	 */
	private $answer = 200;

	/**
	 * Whether this test registered the hooks itself.
	 *
	 * @var bool
	 */
	private $registered = false;

	protected function setUp(): void {
		parent::setUp();
		foreach ( array( 'samomind_key_id', 'samomind_api_secret', 'samomind_api_base_url', SAMOMIND_Sales::OPTION, 'woocommerce_price_num_decimals' ) as $name ) {
			$this->saved[ $name ] = get_option( $name, null );
		}
		update_option( 'samomind_key_id', '3f2b6c1e-8d4a-4f0b-9a7e-2c5d1b6e9f10' );
		update_option( 'samomind_api_secret', 'smik_EXAMPLE-ONLY-not-a-real-secret-0000000000' );
		update_option( 'samomind_api_base_url', 'https://api.example.test' );
		delete_option( SAMOMIND_Sales::OPTION );
		// The shop's own decimals: a test that changes them must not leave them behind for the next one.
		update_option( 'woocommerce_price_num_decimals', 2 );

		$this->requests = array();
		$this->answer   = 200;
		add_filter( 'pre_http_request', array( $this, 'catch_request' ), 20, 3 );

		// The bootstrap loads WordPress inside a function; make sure the hooks are there.
		if ( ! has_action( 'woocommerce_order_status_changed', array( SAMOMIND()->sales, 'on_status_changed' ) ) ) {
			SAMOMIND()->sales->register_hooks();
			$this->registered = true;
		}
		$this->clear_jobs();
		unset( $_COOKIE[ SAMOMIND_Sales::COOKIE ] );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'catch_request' ), 20 );
		unset( $_COOKIE[ SAMOMIND_Sales::COOKIE ] );
		$this->clear_jobs();
		foreach ( $this->saved as $name => $value ) {
			null === $value ? delete_option( $name ) : update_option( $name, $value );
		}
		$this->saved = array();
		parent::tearDown();
	}

	public function catch_request( $pre, $args, $url ) {
		$this->requests[] = array( $url, json_decode( (string) $args['body'], true ) );
		return array(
			'response' => array(
				'code'    => $this->answer,
				'message' => '',
			),
			'body'     => '{}',
			'headers'  => array(),
		);
	}

	private function clear_jobs() {
		as_unschedule_all_actions( SAMOMIND_Sales::JOB_HOOK );
	}

	/**
	 * The jobs waiting in Action Scheduler, as their argument lists.
	 *
	 * @return array[]
	 */
	private function jobs() {
		$jobs = array();
		foreach ( as_get_scheduled_actions( array( 'hook' => SAMOMIND_Sales::JOB_HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50 ) ) as $action ) {
			$jobs[] = array_values( $action->get_args() );
		}
		return $jobs;
	}

	/**
	 * Run every waiting job, the way the scheduler would, and forget them.
	 */
	private function run_jobs() {
		$jobs = $this->jobs();
		$this->clear_jobs();
		foreach ( $jobs as $args ) {
			do_action_ref_array( SAMOMIND_Sales::JOB_HOOK, $args );
		}
	}

	private function meta( WC_Order $order, $key ) {
		return wc_get_order( $order->get_id() )->get_meta( $key );
	}

	/**
	 * A pending order as checkout leaves it, before payment.
	 *
	 * @param string $via  created_via value.
	 * @return WC_Order
	 */
	private function pending_order( $via ) {
		$order = $this->make_order(
			array(
				'status' => 'pending',
				'total'  => '2500.5',
			)
		);
		$order->set_created_via( $via );
		$order->save();
		return $order;
	}

	public function test_classic_checkout_saves_the_ref_and_one_paid_report_follows() {
		$_COOKIE[ SAMOMIND_Sales::COOKIE ] = self::REF;
		$order                             = $this->pending_order( 'checkout' );

		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$this->assertSame( self::REF, $this->meta( $order, SAMOMIND_Sales::META_REF ) );
		$this->assertSame( array(), $this->jobs(), 'Nothing is queued before payment.' );

		$order->update_status( 'processing' );
		$this->assertCount( 1, $this->jobs() );
		$this->assertSame( array(), $this->requests, 'Nothing is sent inside checkout.' );

		$this->run_jobs();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'https://api.example.test/api/v1/plugin/sales', $this->requests[0][0] );
		$body = $this->requests[0][1];
		$this->assertSame( array( 'ref', 'order', 'total', 'currency', 'items', 'paid_at' ), array_keys( $body ) );
		$this->assertSame( self::REF, $body['ref'] );
		$this->assertSame( hash_hmac( 'sha256', 'sale|' . $order->get_id(), 'smik_EXAMPLE-ONLY-not-a-real-secret-0000000000' ), $body['order'] );
		$this->assertSame( '2500.50', $body['total'] );
		$this->assertSame( 2, $body['items'] );
		$this->assertStringNotContainsString( 'buyer@example.com', wp_json_encode( $body ) );
		$this->assertStringNotContainsString( 'Secret Street', wp_json_encode( $body ) );
		$this->assertStringNotContainsString( 'Blue mug', wp_json_encode( $body ) );
		$this->assertNotSame( '', $this->meta( $order, SAMOMIND_Sales::META_REPORTED ) );
	}

	public function test_block_checkout_saves_the_ref_and_one_paid_report_follows() {
		$_COOKIE[ SAMOMIND_Sales::COOKIE ] = self::REF;
		$order                             = $this->pending_order( 'store-api' );

		do_action( 'woocommerce_store_api_checkout_order_processed', $order );
		$this->assertSame( self::REF, $this->meta( $order, SAMOMIND_Sales::META_REF ) );

		$order->update_status( 'processing' );
		$this->run_jobs();

		$this->assertCount( 1, $this->requests );
		$this->assertStringEndsWith( '/api/v1/plugin/sales', $this->requests[0][0] );
	}

	public function test_no_cookie_means_no_ref_and_no_report() {
		$order = $this->pending_order( 'checkout' );

		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->update_status( 'processing' );
		$this->run_jobs();

		$this->assertSame( '', $this->meta( $order, SAMOMIND_Sales::META_REF ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_bad_cookie_is_never_saved() {
		$_COOKIE[ SAMOMIND_Sales::COOKIE ] = 'sr1.<b>nope</b>';
		$order                             = $this->pending_order( 'checkout' );

		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );

		$this->assertSame( '', $this->meta( $order, SAMOMIND_Sales::META_REF ) );
	}

	public function test_an_admin_order_gets_no_ref_even_with_a_cookie() {
		$_COOKIE[ SAMOMIND_Sales::COOKIE ] = self::REF;
		$order                             = $this->pending_order( 'admin' );

		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );

		$this->assertSame( '', $this->meta( $order, SAMOMIND_Sales::META_REF ) );
	}

	public function test_cash_on_delivery_reports_only_when_the_order_is_processing_or_completed() {
		$_COOKIE[ SAMOMIND_Sales::COOKIE ] = self::REF;
		$order                             = $this->pending_order( 'checkout' );
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );

		$order->update_status( 'on-hold' );
		$this->assertSame( array(), $this->jobs(), 'On hold is not paid.' );

		$order->update_status( 'processing' );
		$order->update_status( 'completed' );
		$order->update_status( 'on-hold' );
		$order->update_status( 'processing' );
		$this->assertCount( 1, $this->jobs(), 'Status flips do not report twice.' );

		$this->run_jobs();
		$this->assertCount( 1, $this->requests );
	}

	public function test_a_full_refund_reports_the_removal_once() {
		$_COOKIE[ SAMOMIND_Sales::COOKIE ] = self::REF;
		$order                             = $this->pending_order( 'checkout' );
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->update_status( 'processing' );
		$this->run_jobs();
		$this->requests = array();

		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => $order->get_total(),
			)
		);
		$this->assertCount( 1, $this->jobs() );
		$this->run_jobs();

		$this->assertCount( 1, $this->requests );
		$this->assertStringEndsWith( '/api/v1/plugin/sales/refund', $this->requests[0][0] );
		$this->assertSame( array( 'order' => hash_hmac( 'sha256', 'sale|' . $order->get_id(), 'smik_EXAMPLE-ONLY-not-a-real-secret-0000000000' ) ), $this->requests[0][1] );
	}

	public function test_a_six_decimal_shop_sends_a_total_with_four_decimals() {
		update_option( 'woocommerce_price_num_decimals', 6 );
		$_COOKIE[ SAMOMIND_Sales::COOKIE ] = self::REF;
		$order                             = $this->pending_order( 'checkout' );
		$order->set_total( '12.345678' );
		$order->save();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->update_status( 'processing' );
		$this->run_jobs();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '12.3457', $this->requests[0][1]['total'] );
	}

	public function test_a_partial_refund_reports_nothing() {
		$_COOKIE[ SAMOMIND_Sales::COOKIE ] = self::REF;
		$order                             = $this->pending_order( 'checkout' );
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->update_status( 'processing' );
		$this->run_jobs();
		$this->requests = array();

		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
			)
		);
		$this->assertSame( array(), $this->jobs() );
	}

	public function test_a_server_error_queues_one_retry_and_the_status_line_shows_it() {
		$_COOKIE[ SAMOMIND_Sales::COOKIE ] = self::REF;
		$order                             = $this->pending_order( 'checkout' );
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->update_status( 'processing' );
		$this->answer = 503;
		$this->run_jobs();

		$jobs = $this->jobs();
		$this->assertCount( 1, $jobs );
		$this->assertSame( 2, $jobs[0][2] );
		$this->assertStringContainsString( 'Last error', SAMOMIND()->sales->status_line() );
	}
}
