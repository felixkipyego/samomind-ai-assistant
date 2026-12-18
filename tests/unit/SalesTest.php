<?php
/**
 * Sales after a chat: the ref pattern, saving it on checkout orders, the paid
 * trigger, the payload, every answer code, retries and the full refund.
 *
 * @package SAMOMIND
 */

use Brain\Monkey\Functions;

/**
 * A client that records what it is asked to send and answers from a list.
 */
class SAMOMIND_Sales_Fake_Client extends SAMOMIND_Client {

	public $calls   = array();
	public $answers = array();

	public function __construct() {
		unset( $this->calls );
		$this->calls = array();
	}

	public function post( $endpoint, array $payload, $idempotency_key ) {
		$this->calls[] = array( $endpoint, $payload, $idempotency_key );
		return count( $this->answers ) > 0 ? array_shift( $this->answers ) : array();
	}
}

class SalesTest extends SAMOMIND_TestCase {

	const REF    = 'sr1.AbCdEfGhIjKlMnOpQrStUv';
	const SECRET = 'smik_EXAMPLE-ONLY-not-a-real-secret-0000000000';

	private $options   = array();
	private $orders    = array();
	public $scheduled = array();
	private $client;
	private $sales;

	protected function setUp(): void {
		parent::setUp();

		$this->options   = array();
		$this->orders    = array();
		$this->scheduled = array();
		$_COOKIE         = array();
		$this->client    = new SAMOMIND_Sales_Fake_Client();

		$test      = $this;
		$helpers   = new class() {
			public $credentials = true;

			public function has_credentials() {
				return $this->credentials;
			}

			public function get_secret() {
				return SalesTest::SECRET;
			}

			public function format_time( $time ) {
				return 'T' . $time;
			}
		};
		$scheduler = new class( $test ) {
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function schedule_job( $hook, $when, array $args ) {
				$this->test->scheduled[] = array( $hook, $when, $args );
			}
		};

		$GLOBALS['samomind_test_plugin'] = (object) array(
			'helpers'   => $helpers,
			'scheduler' => $scheduler,
		);

		$options = &$this->options;
		$orders  = &$this->orders;
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) use ( &$options ) {
				return array_key_exists( $name, $options ) ? $options[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) use ( &$options ) {
				$options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
		Functions\when( 'wc_get_order' )->alias(
			function ( $id ) use ( &$orders ) {
				return isset( $orders[ $id ] ) ? $orders[ $id ] : false;
			}
		);

		$this->sales = new SAMOMIND_Sales( $this->client );
	}

	protected function tearDown(): void {
		$_COOKIE = array();
		unset( $GLOBALS['samomind_test_plugin'] );
		parent::tearDown();
	}

	private function order( $id = 41, array $fields = array() ) {
		$order = new WC_Order( $id );
		foreach ( $fields as $name => $value ) {
			$order->$name = $value;
		}
		$this->orders[ $id ] = $order;
		return $order;
	}

	private function paid_order( $id = 41 ) {
		$order            = $this->order( $id, array( 'paid' => true, 'total' => '2500.5', 'currency' => 'KES' ) );
		$order->items     = array( new WC_Order_Item_Stub( 2 ), new WC_Order_Item_Stub( 1 ) );
		$order->date_paid = new class() {
			public function getTimestamp() {
				return 1793620800;
			}
		};
		$order->meta[ SAMOMIND_Sales::META_REF ] = self::REF;
		return $order;
	}

	/**
	 * @dataProvider ref_cases
	 */
	public function test_ref_pattern( $value, $good ) {
		$this->assertSame( $good, SAMOMIND_Sales::is_ref( $value ) );
	}

	public function ref_cases() {
		return array(
			'good'               => array( 'sr1.AbCdEfGhIjKlMnOpQrStUv', true ),
			'dash and underline' => array( 'sr1.Ab-dEfGhIjKl_nOpQrStUv', true ),
			'too short'          => array( 'sr1.AbCdEfGhIjKlMnOpQrStU', false ),
			'too long'           => array( 'sr1.AbCdEfGhIjKlMnOpQrStUvW', false ),
			'wrong prefix'       => array( 'sr2.AbCdEfGhIjKlMnOpQrStUv', false ),
			'bad character'      => array( 'sr1.AbCdEfGhIjKlMnOpQrSt U', false ),
			'trailing newline'   => array( "sr1.AbCdEfGhIjKlMnOpQrStUv\n", false ),
			'empty'              => array( '', false ),
			'not a string'       => array( array( 'sr1.AbCdEfGhIjKlMnOpQrStUv' ), false ),
			'null'               => array( null, false ),
		);
	}

	public function test_cookie_ref_reads_a_good_value_and_ignores_anything_else() {
		$this->assertSame( '', $this->sales->cookie_ref(), 'No cookie.' );
		$_COOKIE['samomind_sale_ref'] = self::REF;
		$this->assertSame( self::REF, $this->sales->cookie_ref() );
		$_COOKIE['samomind_sale_ref'] = 'sr1.<script>alert(1)</script>';
		$this->assertSame( '', $this->sales->cookie_ref() );
		$_COOKIE['samomind_sale_ref'] = array( self::REF );
		$this->assertSame( '', $this->sales->cookie_ref() );
	}

	public function test_registers_the_hooks_for_both_checkouts_the_paid_trigger_and_the_refund() {
		\Brain\Monkey\Actions\expectAdded( 'woocommerce_checkout_order_processed' )->once();
		\Brain\Monkey\Actions\expectAdded( 'woocommerce_store_api_checkout_order_processed' )->once();
		\Brain\Monkey\Actions\expectAdded( 'woocommerce_order_status_changed' )->once();
		\Brain\Monkey\Actions\expectAdded( 'woocommerce_order_fully_refunded' )->once();
		\Brain\Monkey\Actions\expectAdded( SAMOMIND_Sales::JOB_HOOK )->once();
		\Brain\Monkey\Actions\expectAdded( 'admin_init' )->once();
		$this->sales->register_hooks();
		$this->assertTrue( true );
	}

	public function test_classic_checkout_saves_the_ref_with_one_save() {
		$_COOKIE['samomind_sale_ref'] = self::REF;
		$order                        = $this->order( 41, array( 'created_via' => 'checkout' ) );

		$this->sales->on_classic_checkout( 41, array( 'billing_email' => 'x@example.com' ), $order );

		$this->assertSame( self::REF, $order->meta[ SAMOMIND_Sales::META_REF ] );
		$this->assertSame( 1, $order->saves );
	}

	public function test_classic_checkout_finds_the_order_when_the_hook_does_not_pass_it() {
		$_COOKIE['samomind_sale_ref'] = self::REF;
		$order                        = $this->order( 41 );

		$this->sales->on_classic_checkout( 41 );

		$this->assertSame( self::REF, $order->meta[ SAMOMIND_Sales::META_REF ] );
	}

	public function test_store_api_checkout_saves_the_ref() {
		$_COOKIE['samomind_sale_ref'] = self::REF;
		$order                        = $this->order( 42, array( 'created_via' => 'store-api' ) );

		$this->assertTrue( $this->sales->save_ref( $order ) );
		$this->sales->on_store_api_checkout( $order );

		$this->assertSame( self::REF, $order->meta[ SAMOMIND_Sales::META_REF ] );
		$this->assertSame( 1, $order->saves, 'A ref already saved is not written again.' );
	}

	/**
	 * @dataProvider other_sources
	 */
	public function test_orders_made_elsewhere_get_no_ref( $source ) {
		$_COOKIE['samomind_sale_ref'] = self::REF;
		$order                        = $this->order( 43, array( 'created_via' => $source ) );

		$this->assertFalse( $this->sales->save_ref( $order ) );
		$this->assertSame( array(), $order->meta );
		$this->assertSame( 0, $order->saves );
	}

	public function other_sources() {
		return array(
			'admin'        => array( 'admin' ),
			'rest api'     => array( 'rest-api' ),
			'renewal'      => array( 'subscription' ),
			'unset'        => array( '' ),
			'unknown app'  => array( 'my-app' ),
		);
	}

	public function test_no_cookie_or_a_bad_cookie_saves_nothing() {
		$order = $this->order( 44 );
		$this->assertFalse( $this->sales->save_ref( $order ) );
		$_COOKIE['samomind_sale_ref'] = 'sr1.short';
		$this->assertFalse( $this->sales->save_ref( $order ) );
		$this->assertSame( array(), $order->meta );
		$this->assertSame( 0, $order->saves );
		$this->assertFalse( $this->sales->save_ref( null ) );
	}

	public function test_paid_order_with_a_ref_is_queued_once() {
		$order = $this->paid_order();

		$this->assertTrue( $this->sales->on_status_changed( 41, 'pending', 'processing', $order ) );

		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( array( 'SAMOMIND/sales_job', array( 'sale', 41, 1 ) ), array( $this->scheduled[0][0], $this->scheduled[0][2] ) );
		$this->assertNotSame( '', $order->meta[ SAMOMIND_Sales::META_REPORTED ] );
	}

	public function test_status_flips_do_not_queue_a_second_report() {
		$order = $this->paid_order();

		$this->sales->on_status_changed( 41, 'pending', 'processing', $order );
		$this->assertFalse( $this->sales->on_status_changed( 41, 'processing', 'completed', $order ) );
		$this->assertFalse( $this->sales->on_status_changed( 41, 'completed', 'on-hold', $order ) );
		$this->assertFalse( $this->sales->on_status_changed( 41, 'on-hold', 'processing', $order ) );

		$this->assertCount( 1, $this->scheduled );
	}

	public function test_unpaid_or_ref_less_orders_are_not_queued() {
		$unpaid = $this->paid_order( 50 );
		$unpaid->paid = false;
		$this->assertFalse( $this->sales->on_status_changed( 50, 'pending', 'on-hold', $unpaid ) );

		$no_ref = $this->paid_order( 51 );
		unset( $no_ref->meta[ SAMOMIND_Sales::META_REF ] );
		$this->assertFalse( $this->sales->on_status_changed( 51, 'pending', 'processing', $no_ref ) );

		$bad_ref = $this->paid_order( 52 );
		$bad_ref->meta[ SAMOMIND_Sales::META_REF ] = 'sr1.bad';
		$this->assertFalse( $this->sales->on_status_changed( 52, 'pending', 'processing', $bad_ref ) );

		$this->assertSame( array(), $this->scheduled );
	}

	public function test_nothing_is_queued_when_the_site_is_not_connected() {
		$GLOBALS['samomind_test_plugin']->helpers->credentials = false;
		$order = $this->paid_order();

		$this->assertFalse( $this->sales->on_status_changed( 41, 'pending', 'processing', $order ) );
		$this->assertSame( array(), $this->scheduled );
		$this->assertArrayNotHasKey( SAMOMIND_Sales::META_REPORTED, $order->meta );
	}

	public function test_status_change_finds_the_order_when_the_hook_does_not_pass_it() {
		$this->paid_order();
		$this->assertTrue( $this->sales->on_status_changed( 41, 'pending', 'processing' ) );
	}

	public function test_payload_has_exactly_the_six_fields() {
		$payload = $this->sales->sale_payload( $this->paid_order() );

		$this->assertSame(
			array(
				'ref'      => self::REF,
				'order'    => hash_hmac( 'sha256', 'sale|41', self::SECRET ),
				'total'    => '2500.50',
				'currency' => 'KES',
				'items'    => 3,
				'paid_at'  => '2026-11-02T12:00:00Z',
			),
			$payload
		);
		$this->assertSame( 64, strlen( $payload['order'] ) );
	}

	/**
	 * @dataProvider total_cases
	 */
	public function test_total_uses_the_shops_decimals_but_never_more_than_four( $total, $decimals, $expected ) {
		$this->assertSame( $expected, SAMOMIND_Sales::format_total( $total, $decimals ) );
	}

	public function total_cases() {
		return array(
			'0 decimals'              => array( '2500.5', 0, '2501' ),
			'0 decimals whole'        => array( '1200', 0, '1200' ),
			'2 decimals'              => array( '2500.5', 2, '2500.50' ),
			'4 decimals'              => array( '19.12345', 4, '19.1235' ),
			'6 decimals cut to 4'     => array( '0.123456', 6, '0.1235' ),
			'6 decimals half up'      => array( '10.000050', 6, '10.0001' ),
			'6 decimals exact'        => array( '7.250000', 6, '7.2500' ),
			'more than 4 stays under' => array( '5', 8, '5.0000' ),
			'string total'            => array( '99', 2, '99.00' ),
		);
	}

	public function test_a_six_decimal_shop_sends_four_decimals_and_its_refund_matches_the_sale() {
		Functions\when( 'wc_get_price_decimals' )->justReturn( 6 );
		$order        = $this->paid_order();
		$order->total = '12.345678';

		$this->assertSame( '12.3457', $this->sales->sale_payload( $order )['total'] );

		$this->sales->run_job( 'sale', 41, 1 );
		$this->sales->run_job( 'refund', 41, 1 );
		$this->assertSame( $this->client->calls[0][1]['order'], $this->client->calls[1][1]['order'], 'The refund names the sale it removes.' );
	}

	public function test_payload_never_holds_a_customer_field() {
		$order = $this->paid_order();
		$json  = json_encode( $this->sales->sale_payload( $order ) );

		$this->assertSame( array( 'ref', 'order', 'total', 'currency', 'items', 'paid_at' ), array_keys( $this->sales->sale_payload( $order ) ), 'Adding a field needs a decision from Felix.' );
		foreach ( array( 'CUSTOMER-EMAIL-MARKER', 'CUSTOMER-NAME-MARKER', 'CUSTOMER-ADDRESS-MARKER', 'PRODUCT-NAME-MARKER', 'x@example.com' ) as $marker ) {
			$this->assertStringNotContainsString( $marker, $json );
		}

		$this->orders[41] = $order;
		$this->sales->run_job( 'sale', 41, 1 );
		$this->sales->run_job( 'refund', 41, 1 );
		foreach ( $this->client->calls as $call ) {
			$this->assertStringNotContainsString( 'MARKER', json_encode( $call ) );
		}
	}

	public function test_a_sale_job_posts_to_sales_with_a_steady_idempotency_key() {
		$this->paid_order();

		$this->assertSame( 'sent', $this->sales->run_job( 'sale', 41, 1 ) );
		$this->sales->run_job( 'sale', 41, 2 );

		$this->assertSame( '/sales', $this->client->calls[0][0] );
		$this->assertSame( $this->client->calls[0][2], $this->client->calls[1][2] );
		$this->assertMatchesRegularExpression( '/^wp-[0-9a-f]{40}$/', $this->client->calls[0][2] );
		$state = $this->sales->state();
		$this->assertGreaterThan( 0, $state['last_report_at'] );
		$this->assertSame( '', $state['last_error'] );
	}

	public function test_a_counted_false_answer_is_done_with_no_retry() {
		$this->paid_order();
		$this->client->answers = array( array( 'counted' => false ) );

		$this->assertSame( 'sent', $this->sales->run_job( 'sale', 41, 1 ) );
		$this->assertSame( array(), $this->scheduled );
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_401_and_403_stop_with_a_status_line_and_no_retry( $status ) {
		$this->paid_order();
		$this->client->answers = array( new WP_Error( 'http_' . $status, 'no', array( 'status' => $status, 'retryable' => false, 'retry_after' => 0 ) ) );

		$this->assertSame( 'stopped', $this->sales->run_job( 'sale', 41, 1 ) );

		$this->assertSame( array(), $this->scheduled );
		$this->assertStringContainsString( 'HTTP ' . $status, $this->sales->status_line() );
	}

	public function refusals() {
		return array( array( 401 ), array( 403 ) );
	}

	public function test_another_client_error_is_dropped_without_a_retry() {
		$this->paid_order();
		$this->client->answers = array( new WP_Error( 'invalid_request', 'x', array( 'status' => 422, 'retryable' => false, 'retry_after' => 0 ) ) );

		$this->assertSame( 'dropped', $this->sales->run_job( 'sale', 41, 1 ) );
		$this->assertSame( array(), $this->scheduled );
	}

	/**
	 * @dataProvider retryable_statuses
	 */
	public function test_5xx_and_network_errors_retry_with_backoff( $status ) {
		$this->paid_order();
		$error = new WP_Error( 'x', 'x', array( 'status' => $status, 'retryable' => true, 'retry_after' => 0 ) );

		$this->client->answers = array( $error );
		$this->assertSame( 'retry', $this->sales->run_job( 'sale', 41, 1 ) );
		$this->client->answers = array( $error );
		$this->assertSame( 'retry', $this->sales->run_job( 'sale', 41, 2 ) );

		$this->assertSame( array( 'sale', 41, 2 ), $this->scheduled[0][2] );
		$this->assertSame( array( 'sale', 41, 3 ), $this->scheduled[1][2] );
		$this->assertEqualsWithDelta( time() + 300, $this->scheduled[0][1], 5 );
		$this->assertEqualsWithDelta( time() + 1800, $this->scheduled[1][1], 5 );
	}

	public function retryable_statuses() {
		return array( array( 500 ), array( 503 ), array( 0 ) );
	}

	public function test_the_retry_limit_is_five_tries_inside_24_hours() {
		$this->paid_order();
		$error = new WP_Error( 'x', 'x', array( 'status' => 503, 'retryable' => true, 'retry_after' => 0 ) );

		$this->assertLessThan( DAY_IN_SECONDS, array_sum( SAMOMIND_Sales::BACKOFF ) );
		$this->assertCount( SAMOMIND_Sales::MAX_TRIES - 1, SAMOMIND_Sales::BACKOFF );

		$outcomes = array();
		for ( $attempt = 1; $attempt <= 5; $attempt++ ) {
			$this->client->answers = array( $error );
			$outcomes[]            = $this->sales->run_job( 'sale', 41, $attempt );
		}

		$this->assertSame( array( 'retry', 'retry', 'retry', 'retry', 'gave_up' ), $outcomes );
		$this->assertCount( 4, $this->scheduled, 'The fifth failure schedules nothing.' );
		$this->assertCount( 5, $this->client->calls );
	}

	public function test_a_job_for_a_missing_order_or_ref_sends_nothing() {
		$this->assertSame( 'dropped', $this->sales->run_job( 'sale', 999, 1 ) );
		$this->order( 60 );
		$this->assertSame( 'dropped', $this->sales->run_job( 'sale', 60, 1 ) );
		$this->paid_order( 61 );
		$this->assertSame( 'dropped', $this->sales->run_job( 'other', 61, 1 ) );
		$this->assertSame( array(), $this->client->calls );
	}

	public function test_a_full_refund_of_a_reported_order_queues_one_removal() {
		$order = $this->paid_order();
		$this->sales->on_status_changed( 41, 'pending', 'processing', $order );
		$this->scheduled = array();

		$this->assertTrue( $this->sales->on_fully_refunded( 41 ) );
		$this->assertFalse( $this->sales->on_fully_refunded( 41 ), 'Only once.' );

		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( array( 'refund', 41, 1 ), $this->scheduled[0][2] );
	}

	public function test_a_full_refund_of_an_order_never_reported_queues_nothing() {
		$this->paid_order();
		$this->assertFalse( $this->sales->on_fully_refunded( 41 ) );
		$this->assertFalse( $this->sales->on_fully_refunded( 999 ) );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_the_refund_job_posts_only_the_same_order_hash() {
		$this->paid_order();

		$this->assertSame( 'sent', $this->sales->run_job( 'refund', 41, 1 ) );

		$this->assertSame(
			array( '/sales/refund', array( 'order' => hash_hmac( 'sha256', 'sale|41', self::SECRET ) ) ),
			array( $this->client->calls[0][0], $this->client->calls[0][1] )
		);
		$sale_key = SAMOMIND_Client::event_key( 'sales-sale', array( '41' ) );
		$this->assertNotSame( $sale_key, $this->client->calls[0][2], 'A refund does not share the sale key.' );
	}

	public function test_a_refund_retries_like_a_sale() {
		$this->paid_order();
		$this->client->answers = array( new WP_Error( 'x', 'x', array( 'status' => 502, 'retryable' => true, 'retry_after' => 0 ) ) );

		$this->assertSame( 'retry', $this->sales->run_job( 'refund', 41, 1 ) );
		$this->assertSame( array( 'refund', 41, 2 ), $this->scheduled[0][2] );
	}

	public function test_status_line_has_no_order_details() {
		$this->assertSame( 'On.', $this->sales->status_line() );
		$this->paid_order();
		$this->sales->run_job( 'sale', 41, 1 );
		$line = $this->sales->status_line();
		$this->assertStringStartsWith( 'On. Last report: T', $line );
		$this->assertStringNotContainsString( '41', str_replace( 'Last report: T' . $this->sales->state()['last_report_at'], '', $line ) );
	}

	public function test_privacy_paragraph_names_the_cookie_and_what_is_sent() {
		$captured = array();
		Functions\when( 'wp_add_privacy_policy_content' )->alias(
			function ( $name, $text ) use ( &$captured ) {
				$captured = array( $name, $text );
			}
		);
		Functions\when( 'wp_kses_post' )->returnArg( 1 );

		$this->sales->add_privacy_text();

		$this->assertSame( 'Samomind AI Assistant', $captured[0] );
		foreach ( array( 'samomind_sale_ref', '3 days', 'total, currency and number of items', 'full refund' ) as $phrase ) {
			$this->assertStringContainsString( $phrase, $captured[1] );
		}
		$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]|n\'t|\'s\b/u', $captured[1] );
	}
}
