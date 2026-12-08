<?php
/**
 * The plugin's side of the contract with Samomind: one real example of every
 * answer the shop gives and every request the plugin sends, recorded as JSON
 * for tests/contract/validate.py, which checks them against Samomind's own
 * models. Without SAMOMIND_CONTRACT_WRITE=1 nothing is written; the shapes
 * that matter most are still asserted here.
 *
 * Fake keys and fake order data only.
 *
 * @package SAMOMIND
 */

class ContractExamplesTest extends SAMOMIND_Integration_TestCase {

	const KEY_ID    = '3f2b6c1e-8d4a-4f0b-9a7e-2c5d1b6e9f10';
	const INGEST_ID = '5a1c7e2b-9d3f-4b8a-8c6d-1e2f3a4b5c6d';
	const INGEST    = 'smik_ContractFixtureIngestSecret000000000000';
	const SITE_KEY  = 'pk_live_Jc3x9Qw2Lm8Vb5Nt0Zr7Yh4Kd1Sf6Ua-_Gp8eTqWcA';
	const SOURCE_ID = '8c1d2e3f-4a5b-4c6d-8e7f-9a0b1c2d3e4f';
	const CODE      = 'smc_ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	/**
	 * Examples collected during a test, name => array.
	 *
	 * @var array
	 */
	private static $examples = array();

	/**
	 * Requests the plugin sent to Samomind: array( url, args ).
	 *
	 * @var array
	 */
	private $sent = array();

	/**
	 * Whether the scripted Samomind advertises the catalog in its connect and check-in answers.
	 *
	 * @var bool
	 */
	private $advertises = false;

	/**
	 * Whether the scripted Samomind says "details_v1" and offers category paths (SamoMind F-45.1).
	 *
	 * @var bool
	 */
	private $accepts_details = false;

	/**
	 * Whether the scripted Samomind also says "cart_v1" (add to cart in the chat).
	 *
	 * @var bool
	 */
	private $accepts_cart = false;

	protected function setUp(): void {
		parent::setUp();
		$this->sent            = array();
		$this->advertises      = false;
		$this->accepts_details = false;
		$this->accepts_cart    = false;
		add_filter( 'pre_http_request', array( $this, 'fake_samomind' ), 20, 3 );
		add_filter( 'woocommerce_order_number', array( $this, 'sequential_number' ), 10, 2 );
		add_filter( 'image_downsize', array( $this, 'image_for' ), 10, 2 );
	}

	/**
	 * Image address by attachment id, for the image_downsize filter.
	 *
	 * @var array
	 */
	private $images = array();

	public function image_for( $out, $id ) {
		return isset( $this->images[ $id ] ) ? array( $this->images[ $id ], 300, 300, true ) : $out;
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_samomind' ), 20 );
		remove_filter( 'woocommerce_order_number', array( $this, 'sequential_number' ), 10 );
		remove_filter( 'image_downsize', array( $this, 'image_for' ), 10 );
		WC_Shipment_Tracking_Actions::$items = array();
		foreach ( array( 'samomind_api_base_url', 'samomind_key_id', 'samomind_api_secret', 'samomind_site_key', 'samomind_connection', 'samomind_log', SAMOMIND_Orders_Settings::REPORTED ) as $name ) {
			delete_option( $name );
		}
		SAMOMIND()->scheduler->unschedule_worker();
		parent::tearDown();
	}

	/**
	 * What a sequential order numbers plugin does: show the number it keeps in the order's meta.
	 *
	 * @param string   $number Number WooCommerce shows.
	 * @param WC_Order $order  Order.
	 * @return string
	 */
	public function sequential_number( $number, $order ) {
		$kept = (string) $order->get_meta( '_order_number', true );
		return '' !== $kept ? $kept : $number;
	}

	public static function tearDownAfterClass(): void {
		if ( '1' !== getenv( 'SAMOMIND_CONTRACT_WRITE' ) ) {
			return;
		}
		$dir = dirname( __DIR__ ) . '/contract/examples/plugin-to-samomind';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true );
		}
		foreach ( self::$examples as $name => $example ) {
			file_put_contents( $dir . '/' . $name . '.json', wp_json_encode( $example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
		}
	}

	// ---- the shop's answers ---------------------------------------------

	/**
	 * Run a signed request through the real handler and the real signing
	 * filter, and keep what the shop would send back.
	 *
	 * @param string $name     File name of the example.
	 * @param string $model    The Samomind model the body must fit, or "" for none.
	 * @param string $action   Endpoint.
	 * @param array  $body     Request body.
	 * @param array  $override Overrides for signed().
	 * @return array status, body (decoded), raw
	 */
	private function answer( $name, $model, $action, array $body, array $override = array() ) {
		$nonce   = substr( strtr( base64_encode( hash( 'sha256', $name, true ) ), '+/', '-_' ), 0, 22 );
		$request = $this->signed( $action, $body, array_merge( array( 'nonce' => $nonce ), $override ) );

		$rest     = new SAMOMIND_Orders_Rest( SAMOMIND()->orders );
		$response = $rest->handle( $action, $request );
		$server   = new class() {
			public $headers = array();
			public function send_header( $key, $value ) {
				$this->headers[ $key ] = $value;
			}
		};
		ob_start();
		$served = $rest->serve_signed( false, $response, $request, $server );
		$raw    = ob_get_clean();
		if ( ! $served ) {
			$raw = 204 === $response->get_status() ? '' : (string) wp_json_encode( $response->get_data() );
		}
		$signature = isset( $server->headers['X-SamoMind-Orders-Signature'] ) ? $server->headers['X-SamoMind-Orders-Signature'] : null;

		self::$examples[ $name ] = array(
			'message'   => $name,
			'direction' => 'shop to Samomind',
			'model'     => $model,
			'status'    => $response->get_status(),
			'nonce'     => $nonce,
			'secret'    => self::SECRET,
			'signature' => $signature,
			'body_raw'  => $raw,
		);
		return array( $response->get_status(), json_decode( $raw, true ), $raw );
	}

	private function limits() {
		return array(
			'code_ttl_minutes'      => 10,
			'code_tries'            => 3,
			'shop_emails_per_hour'  => 20,
			'grant_minutes'         => 30,
			'account_proof_seconds' => 60,
			'resend_gap_seconds'    => 60,
			'sends_per_session_hour' => 3,
		);
	}

	private function request_body( array $extra ) {
		return array_merge(
			array(
				'request_id'  => wp_generate_uuid4(),
				'session_ref' => $this->session_ref( 'contract' ),
			),
			$extra
		);
	}

	private function grant_through_the_code( WC_Order $order, $session ) {
		$code = $this->start_and_get_code( $order, $session );
		$this->assertTrue( $this->call( 'verify', $this->verify_body( $order, $code, $session ) )->get_data()['verified'] );
	}

	public function test_the_ping_answer_wraps_the_capabilities_in_orders() {
		$request  = $this->signed( 'ping', array( 'request_id' => wp_generate_uuid4(), 'limits' => $this->limits() ) );
		$response = ( new SAMOMIND_Orders_Rest( SAMOMIND()->orders ) )->handle( 'ping', $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'plugin_version', 'api', 'capabilities', 'server_time' ), array_keys( $data ) );
		// Samomind's PingResponse takes {"capabilities": {"orders": {...}}}, as at check-in, and refuses any other field.
		$this->assertSame( array( 'orders' ), array_keys( $data['capabilities'] ) );
		$this->assertSame( SAMOMIND()->orders->capabilities(), $data['capabilities']['orders'] );
		$this->assertArrayNotHasKey( 'api', $data['capabilities'] );
	}

	public function test_the_ping_answer_and_the_checkin_report_the_same_capabilities() {
		$ping = ( new SAMOMIND_Orders_Rest( SAMOMIND()->orders ) )->handle( 'ping', $this->signed( 'ping' ) )->get_data();

		$this->assertSame( SAMOMIND()->orders->payload_addition()['capabilities'], $ping['capabilities'] );
	}

	public function test_every_answer_the_shop_gives() {
		$order = $this->make_order( array( 'billing_email' => 'buyer@example.com', 'items' => array( 'Blue mug' => 2 ), 'number_meta' => 'SM-1234' ) );
		$limit = $this->limits();

		// ping, opted in and not.
		$this->answer( 'shop-ping', 'PingResponse', 'ping', array( 'request_id' => wp_generate_uuid4(), 'limits' => $limit ) );
		update_option( 'permalink_structure', '' );
		$this->answer( 'shop-ping-plain-permalinks', 'PingResponse', 'ping', array( 'request_id' => wp_generate_uuid4(), 'limits' => $limit ) );
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '0', false );
		$this->answer( 'shop-ping-not-opted-in', 'PingResponse', 'ping', array( 'request_id' => wp_generate_uuid4(), 'limits' => $limit ) );
		$this->answer( 'shop-403-not-enabled', '', 'start', $this->request_body( array( 'order_number' => 'SM-1234', 'email' => 'buyer@example.com', 'locale' => 'en', 'limits' => $limit ) ) );
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '1', false );

		// Failures.
		list( $status, $body ) = $this->answer( 'shop-401-invalid-signature', 'InvalidSignatureBody', 'ping', array( 'request_id' => wp_generate_uuid4(), 'limits' => $limit ), array( 'secret' => 'smok_wrong' ) );
		$this->assertSame( 401, $status );
		$this->assertSame( array( 'code', 'server_time' ), array_keys( $body ) );
		$this->answer( 'shop-400-bad-request', '', 'start', array( 'request_id' => wp_generate_uuid4(), 'session_ref' => 'not-a-ref', 'limits' => $limit ) );

		// start, with and without the shop's mail cap.
		list( $status, $body ) = $this->answer( 'shop-start', 'StartResponse', 'start', $this->request_body( array( 'order_number' => 'SM-1234', 'email' => 'buyer@example.com', 'locale' => 'en', 'limits' => $limit ) ) );
		$this->assertSame( 202, $status );
		$this->assertSame( array( 'accepted' => true ), $body );
		$this->run_plugin_shutdown();
		$code = $this->emailed_code();

		$capped = $limit;
		$capped['shop_emails_per_hour'] = 1;
		list( $status, $body ) = $this->answer(
			'shop-start-mail-capped',
			'StartResponse',
			'start',
			array(
				'request_id'  => wp_generate_uuid4(),
				'session_ref' => $this->session_ref( 'capped' ),
				'order_number' => 'SM-1234',
				'email'       => 'buyer@example.com',
				'locale'      => 'en',
				'limits'      => $capped,
			)
		);
		$this->assertSame( 202, $status );
		$this->assertSame( array( 'accepted' => true, 'mail_capped' => true ), $body );

		// verify, wrong and right.
		list( , $body ) = $this->answer( 'shop-verify-wrong', 'VerifyResponse', 'verify', $this->request_body( array( 'order_number' => 'SM-1234', 'code' => '000000' === $code ? '111111' : '000000', 'limits' => $limit ) ) );
		$this->assertSame( array( 'verified' => false ), $body );
		list( , $body ) = $this->answer( 'shop-verify', 'VerifyResponse', 'verify', $this->request_body( array( 'order_number' => 'SM-1234', 'code' => $code, 'limits' => $limit ) ) );
		$this->assertTrue( $body['verified'] );

		// lookup: everything shared, with a tracking link.
		WC_Shipment_Tracking_Actions::$items = array(
			array(
				'tracking_provider'           => 'dhl',
				'formatted_tracking_provider' => 'DHL',
				'tracking_number'             => 'JD014600',
				'formatted_tracking_link'     => 'https://www.dhl.example/track?id=JD014600',
				'date_shipped'                => strtotime( '2026-11-10 12:00:00' ),
			),
		);
		$share = array( 'items' => true, 'tracking' => true );
		list( , $body ) = $this->answer( 'shop-lookup-full', 'LookupResponse', 'lookup', $this->request_body( array( 'order_number' => 'SM-1234', 'share' => $share ) ) );
		$this->assertTrue( $body['found'] );
		$this->assertSame( 'https://www.dhl.example/track?id=JD014600', $body['order']['tracking']['url'] );

		// Not shared: the request asks for less.
		$none = array( 'items' => false, 'tracking' => false );
		list( , $body ) = $this->answer( 'shop-lookup-not-shared', 'LookupResponse', 'lookup', $this->request_body( array( 'order_number' => 'SM-1234', 'share' => $none ) ) );
		$this->assertArrayNotHasKey( 'items', $body['order'] );
		$this->assertArrayNotHasKey( 'tracking', $body['order'] );

		// Shared, but the carrier gave no usable link, then no tracking at all.
		WC_Shipment_Tracking_Actions::$items[0]['formatted_tracking_link'] = 'http://carrier.example/t';
		list( , $body ) = $this->answer( 'shop-lookup-tracking-without-link', 'LookupResponse', 'lookup', $this->request_body( array( 'order_number' => 'SM-1234', 'share' => $share ) ) );
		$this->assertNull( $body['order']['tracking']['url'] );
		WC_Shipment_Tracking_Actions::$items = array();
		list( , $body ) = $this->answer( 'shop-lookup-no-tracking', 'LookupResponse', 'lookup', $this->request_body( array( 'order_number' => 'SM-1234', 'share' => $share ) ) );
		$this->assertNull( $body['order']['tracking'] );

		// Not found.
		list( , $body ) = $this->answer( 'shop-lookup-not-found', 'LookupResponse', 'lookup', array_merge( $this->request_body( array( 'order_number' => 'SM-1234', 'share' => $share ) ), array( 'session_ref' => $this->session_ref( 'nobody' ) ) ) );
		$this->assertSame( array( 'found' => false ), $body );

		// end.
		list( $status, , $raw ) = $this->answer( 'shop-end', '', 'end', $this->request_body( array() ) );
		$this->assertSame( 204, $status );
		$this->assertSame( '', $raw );
	}

	public function test_every_order_history_answer_the_shop_gives() {
		$this->accept_history_terms();
		$limit = $this->limits();
		$this->images[ 8201 ] = 'https://acme.example/wp-content/uploads/blue-mug-300x300.jpg';
		$mug = new WC_Product_Simple();
		$mug->set_name( 'Blue mug' );
		$mug->set_regular_price( '10' );
		$mug->set_image_id( 8201 );
		$mug->save();

		$newest = $this->make_order( array( 'billing_email' => 'buyer@example.com', 'items' => array( 'Blue mug' => 2 ), 'number_meta' => 'SM-1236', 'total' => 129, 'date' => strtotime( '2026-11-20 10:00:00' ) ) );
		$item   = new WC_Order_Item_Product();
		$item->set_product( $mug );
		$item->set_name( 'Blue mug' );
		$item->set_quantity( 1 );
		$item->set_total( 10 );
		$newest->add_item( $item );
		$newest->save();
		$this->make_order( array( 'billing_email' => 'buyer@example.com', 'items' => array( 'Red scarf' => 1 ), 'number_meta' => 'SM-1235', 'status' => 'completed', 'total' => 45, 'date' => strtotime( '2026-10-02 10:00:00' ) ) );
		$this->make_order( array( 'billing_email' => 'buyer@example.com', 'items' => array( 'Green hat' => 3 ), 'number_meta' => 'SM-1234', 'status' => 'cancelled', 'total' => 1500, 'currency' => 'KES', 'date' => strtotime( '2026-09-01 10:00:00' ) ) );

		// capabilities with history on.
		list( , $body ) = $this->answer( 'shop-ping-history', 'PingResponse', 'ping', array( 'request_id' => wp_generate_uuid4(), 'limits' => $limit ) );
		$this->assertTrue( $body['capabilities']['orders']['history'] );

		// start by email: the same answer for an address with orders and one without.
		list( $status, $body ) = $this->answer( 'shop-start-email', 'StartResponse', 'start', $this->request_body( array( 'scope' => 'email', 'email' => 'buyer@example.com', 'locale' => 'en', 'limits' => $limit ) ) );
		$this->assertSame( 202, $status );
		$this->assertSame( array( 'accepted' => true ), $body );
		$this->run_plugin_shutdown();
		$code = $this->emailed_code();
		list( $status, $body ) = $this->answer( 'shop-start-email-no-orders', 'StartResponse', 'start', array_merge( $this->request_body( array( 'scope' => 'email', 'email' => 'nobody@example.com', 'locale' => 'en', 'limits' => $limit ) ), array( 'session_ref' => $this->session_ref( 'nobody' ) ) ) );
		$this->assertSame( array( 202, array( 'accepted' => true ) ), array( $status, $body ) );

		// verify by email.
		list( , $body ) = $this->answer( 'shop-verify-email-wrong', 'VerifyResponse', 'verify', $this->request_body( array( 'scope' => 'email', 'email' => 'buyer@example.com', 'code' => '000000' === $code ? '111111' : '000000', 'limits' => $limit ) ) );
		$this->assertSame( array( 'verified' => false ), $body );
		list( , $body ) = $this->answer( 'shop-verify-email', 'VerifyResponse', 'verify', $this->request_body( array( 'scope' => 'email', 'email' => 'buyer@example.com', 'code' => $code, 'limits' => $limit ) ) );
		$this->assertTrue( $body['verified'] );

		// list: with orders, with more, and without a grant.
		list( , $body ) = $this->answer( 'shop-list', 'ListResponse', 'list', $this->request_body( array( 'limit' => 20 ) ) );
		$this->assertTrue( $body['granted'] );
		$this->assertSame( array( 'SM-1236', 'SM-1235', 'SM-1234' ), array_column( $body['orders'], 'order_number' ) );
		$this->assertFalse( $body['more'] );
		list( , $body ) = $this->answer( 'shop-list-more', 'ListResponse', 'list', $this->request_body( array( 'limit' => 2 ) ) );
		$this->assertTrue( $body['more'] );
		$this->assertCount( 2, $body['orders'] );
		list( , $body ) = $this->answer( 'shop-list-not-granted', 'ListResponse', 'list', array_merge( $this->request_body( array( 'limit' => 20 ) ), array( 'session_ref' => $this->session_ref( 'nobody' ) ) ) );
		$this->assertSame( array( 'granted' => false ), $body );

		// lookup of any order of that email: a total, and the item images.
		$share = array( 'items' => true, 'tracking' => true );
		list( , $body ) = $this->answer( 'shop-lookup-history', 'LookupResponse', 'lookup', $this->request_body( array( 'order_number' => 'SM-1236', 'share' => $share ) ) );
		$this->assertTrue( $body['found'] );
		$this->assertArrayHasKey( 'total', $body['order'] );
		$this->assertSame( 'https://acme.example/wp-content/uploads/blue-mug-300x300.jpg', $body['order']['items'][1]['image_url'] );
		list( , $body ) = $this->answer( 'shop-lookup-history-not-shared', 'LookupResponse', 'lookup', $this->request_body( array( 'order_number' => 'SM-1235', 'share' => array( 'items' => false, 'tracking' => false ) ) ) );
		$this->assertArrayNotHasKey( 'items', $body['order'] );
		$this->assertSame( '$45.00', $body['order']['total'] );

		// redeem for the whole account: no order number, scope "account".
		$user = $this->make_user();
		$this->make_order( array( 'customer_id' => $user, 'billing_email' => 'account@example.com', 'number_meta' => 'SM-2000' ) );
		$this->log_in( $user );
		$challenge = $this->challenge();
		$this->assertTrue( $this->proof( $challenge, wp_create_nonce( 'wp_rest' ) )->get_data()['loggedIn'] );
		list( , $body ) = $this->answer( 'shop-redeem-account', 'RedeemResponse', 'account/redeem', $this->request_body( array( 'scope' => 'account', 'challenge' => $challenge, 'limits' => $limit ) ) );
		$this->assertSame( array( 'granted' => true, 'grant_expires_in' => 1800 ), $body );
		list( , $body ) = $this->answer( 'shop-redeem-account-refused', 'RedeemResponse', 'account/redeem', $this->request_body( array( 'scope' => 'account', 'challenge' => $this->challenge(), 'limits' => $limit ) ) );
		$this->assertSame( array( 'granted' => false ), $body );
		wp_set_current_user( 0 );

		// history off again (the earlier terms): the email scope is refused.
		update_option( SAMOMIND_Orders_Settings::TERMS, array( 'version' => '2026-11', 'user_id' => 1, 'time' => time() ), false );
		list( $status, $body ) = $this->answer( 'shop-403-history-off', '', 'start', $this->request_body( array( 'scope' => 'email', 'email' => 'buyer@example.com', 'locale' => 'en', 'limits' => $limit ) ) );
		$this->assertSame( 403, $status );
		$this->assertSame( array( 'code' => 'not_enabled' ), $body );
		list( , $body ) = $this->answer( 'shop-ping-history-off', 'PingResponse', 'ping', array( 'request_id' => wp_generate_uuid4(), 'limits' => $limit ) );
		$this->assertFalse( $body['capabilities']['orders']['history'] );
		$mug->delete( true );
	}

	public function test_the_account_path_answers() {
		$user  = $this->make_user();
		$order = $this->make_order( array( 'customer_id' => $user, 'number_meta' => 'SM-5678' ) );
		$limit = $this->limits();

		$this->log_in( $user );
		$challenge = $this->challenge();
		$response  = $this->proof( $challenge, wp_create_nonce( 'wp_rest' ) );
		$this->assertTrue( $response->get_data()['loggedIn'] );
		$proof = $response->get_data()['proof'];
		self::$examples['shop-account-proof'] = array(
			'message'   => 'shop-account-proof',
			'direction' => 'shop to the widget, then Samomind',
			'model'     => 'AccountProof',
			'secret'    => self::SECRET,
			'body_raw'  => wp_json_encode( $proof ),
		);
		$this->assertSame( $challenge, $proof['challenge'] );

		list( , $body ) = $this->answer( 'shop-redeem', 'RedeemResponse', 'account/redeem', $this->request_body( array( 'challenge' => $challenge, 'order_number' => 'SM-5678', 'limits' => $limit ) ) );
		$this->assertTrue( $body['granted'] );
		list( , $body ) = $this->answer( 'shop-redeem-refused', 'RedeemResponse', 'account/redeem', $this->request_body( array( 'challenge' => $this->challenge(), 'order_number' => 'SM-5678', 'limits' => $limit ) ) );
		$this->assertSame( array( 'granted' => false ), $body );
		$this->assertNotEmpty( $order->get_id() );
	}

	public function test_the_checkin_reports_the_reasons_and_values_the_server_accepts() {
		// What the capabilities can say, whatever the shop's state; the validator checks each value.
		$caps = SAMOMIND()->orders->capabilities();
		$this->assertContains( $caps['tracking'], array( 'wc_shipment_tracking', 'ast', 'none' ) );
		$this->assertContains( $caps['mail_dispatch'], array( 'shutdown', 'cron_fallback' ) );
		$this->assertNull( $caps['reason'] );
	}

	// ---- what the plugin sends to Samomind ------------------------------

	public function fake_samomind( $pre, $args, $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 0 !== strpos( $path, '/api/v1/' ) ) {
			return $pre;
		}
		$this->sent[] = array( $url, $args );

		$body   = isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : array();
		$answer = array();
		switch ( $path ) {
			case '/api/v1/plugin/connect':
				$answer = array(
					'site_key'         => self::SITE_KEY,
					'ingest_key_id'    => self::INGEST_ID,
					'ingest_secret'    => self::INGEST,
					'api_base'         => 'https://api.samomind.com',
					'site_name'        => 'Acme Studio',
					'home_url_allowed' => true,
				);
				break;
			case '/api/v1/ingest/connect':
				$answer = array(
					'source_id'                => self::SOURCE_ID,
					'checkin_interval_seconds' => 86400,
					'limits'                   => array(
						'max_documents_per_push' => 100,
						'max_body_bytes'         => 1048576,
						'max_text_chars'         => 50000,
						'max_delete_ids'         => 500,
						'max_reconcile_entries'  => 2000,
					),
					'sync'                     => array( 'state' => 'none', 'cursor' => null ),
				);
				if ( $this->advertises ) {
					$answer['catalog'] = array( 'api' => $this->accepts_details ? array( '1', 'category_paths' ) : array( '1' ), 'resend' => false );
				}
				if ( $this->accepts_details || $this->accepts_cart ) {
					$answer['accepts'] = array_merge( $this->accepts_details ? array( 'details_v1' ) : array(), $this->accepts_cart ? array( 'cart_v1' ) : array() );
				}
				break;
			case '/api/v1/ingest/checkin':
				$answer = array(
					'status'                   => 'active',
					'checkin_interval_seconds' => 86400,
					'supported_api_versions'   => array( '1' ),
				);
				if ( $this->advertises ) {
					$answer['catalog'] = array( 'api' => $this->accepts_details ? array( '1', 'category_paths' ) : array( '1' ), 'resend' => false );
				}
				if ( $this->accepts_details || $this->accepts_cart ) {
					$answer['accepts'] = array_merge( $this->accepts_details ? array( 'details_v1' ) : array(), $this->accepts_cart ? array( 'cart_v1' ) : array() );
				}
				break;
			case '/api/v1/ingest/documents':
				$results = array();
				foreach ( isset( $body['documents'] ) ? (array) $body['documents'] : array() as $document ) {
					$results[] = array( 'external_id' => $document['external_id'], 'status' => 'queued' );
				}
				$answer = array( 'results' => $results );
				break;
			case '/api/v1/ingest/documents/delete':
				$results = array();
				foreach ( (array) $body['external_ids'] as $id ) {
					$results[] = array( 'external_id' => $id, 'status' => 'queued' );
				}
				$answer = array( 'results' => $results );
				break;
			case '/api/v1/ingest/sync':
				$answer = array( 'state' => 'begin' === $body['action'] ? 'in_progress' : 'complete', 'cursor' => null );
				break;
			case '/api/v1/ingest/reconcile':
				$answer = array( 'missing' => array(), 'stale' => array(), 'deleted' => array() );
				break;
			case '/api/v1/ingest/disconnect':
				$answer = array( 'state' => 'disconnected' );
				break;
		}

		return array(
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'body'     => wp_json_encode( $answer ),
			'headers'  => array(),
		);
	}

	/**
	 * Keep the requests sent since the last call, by endpoint.
	 *
	 * @param string $label Prefix of the example names.
	 * @return string[] Names saved.
	 */
	private function keep_sent( $label ) {
		$names = array();
		foreach ( $this->sent as $request ) {
			list( $url, $args ) = $request;
			$path               = (string) wp_parse_url( $url, PHP_URL_PATH );
			$base               = $label . '-' . trim( str_replace( array( '/api/v1/', '/' ), array( '', '-' ), $path ), '-' );
			$name               = $base;
			for ( $n = 2; isset( self::$examples[ $name ] ); $n++ ) {
				$name = $base . '-' . $n;
			}
			$headers            = isset( $args['headers'] ) ? $args['headers'] : array();

			self::$examples[ $name ] = array(
				'message'   => $name,
				'direction' => 'plugin to Samomind',
				'path'      => $path,
				'secret'    => self::INGEST,
				'headers'   => $headers,
				'body_raw'  => (string) $args['body'],
			);
			$names[] = $name;
		}
		$this->sent = array();
		return $names;
	}

	/**
	 * Run a signed live-check request through the real handler and the real
	 * signing filter, and keep what the shop would send back.
	 *
	 * @param string $name   File name of the example.
	 * @param array  $body   Request body.
	 * @param array  $override Overrides for live_signed().
	 * @return array status, body (decoded)
	 */
	private function catalog_answer( $name, array $body, array $override = array() ) {
		$nonce   = substr( strtr( base64_encode( hash( 'sha256', $name, true ) ), '+/', '-_' ), 0, 22 );
		$request = $this->live_signed( $body, array_merge( array( 'nonce' => $nonce ), $override ) );

		$rest     = new SAMOMIND_Catalog_Rest();
		$response = $rest->handle( $request );
		$server   = new class() {
			public $headers = array();
			public function send_header( $key, $value ) {
				$this->headers[ $key ] = $value;
			}
		};
		ob_start();
		$served = $rest->serve_signed( false, $response, $request, $server );
		$raw    = ob_get_clean();
		if ( ! $served ) {
			$raw = (string) wp_json_encode( $response->get_data() );
		}
		self::$examples[ $name ] = array(
			'message'   => $name,
			'direction' => 'shop to Samomind',
			'model'     => 'catalog live check',
			'status'    => $response->get_status(),
			'nonce'     => $nonce,
			'secret'    => self::INGEST,
			'signature' => isset( $server->headers['X-SamoMind-Catalog-Signature'] ) ? $server->headers['X-SamoMind-Catalog-Signature'] : null,
			'body_raw'  => $raw,
		);
		return array( $response->get_status(), json_decode( $raw, true ) );
	}

	public function test_every_catalog_message_the_plugin_sends_and_answers() {
		$https = function () {
			return 'https://shop.example';
		};
		add_filter( 'pre_option_home', $https );
		add_filter( 'pre_option_siteurl', $https );
		add_filter( 'SAMOMIND/sync/debounce_seconds', '__return_zero' );
		$with_products = function ( $types ) {
			return array_merge( (array) $types, array( 'page', 'post', 'product' ) );
		};
		add_filter( 'SAMOMIND/content/post_types', $with_products );
		update_option( 'samomind_api_base_url', 'https://api.samomind.com', false );
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '1', false );
		SAMOMIND_Catalog_Tiers::$installed_override = array( 'tiered_pricing_table' => '8.4.11' );

		// A clean shop: an interrupted run may have left products behind (their SKUs must be free).
		foreach ( get_posts( array( 'post_type' => array( 'product', 'product_variation' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $left_over ) {
			wp_delete_post( $left_over, true );
		}

		// The shop of the contract: the Deye 5 kW example with its quantity prices, a sale, a group, a product with no price, an external one.
		$ensure = function ( $name, $parent = 0 ) {
			$found = term_exists( $name, 'product_cat' );
			if ( $found ) {
				wp_delete_term( (int) $found['term_id'], 'product_cat' );
			}
			$made = wp_insert_term( $name, 'product_cat', array( 'parent' => $parent ) );
			return array( 'term_id' => (int) $made['term_id'] );
		};
		$cat    = $ensure( 'Inverters' );
		$child  = $ensure( 'Single phase', $cat['term_id'] );
		$deye   = new WC_Product_Variable();
		$deye->set_name( 'Deye 5 kW inverter' );
		$deye->set_status( 'publish' );
		$deye->set_sku( 'SUN-5K-SG04LP1' );
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Power' );
		$attribute->set_options( array( '5 kW', '8 kW' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$deye->set_attributes( array( $attribute ) );
		$deye->set_menu_order( 12 );
		$deye_id = $deye->save();
		foreach ( array( '5 kW' => '10000', '8 kW' => '14000' ) as $value => $price ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $deye_id );
			$variation->set_attributes( array( 'power' => $value ) );
			$variation->set_regular_price( $price );
			$variation->set_sku( 'SUN-' . substr( $value, 0, 1 ) . 'K' );
			$variation->set_status( 'publish' );
			$variation->save();
		}
		WC_Product_Variable::sync( $deye_id );
		wp_set_object_terms( $deye_id, array( $child['term_id'] ), 'product_cat' );
		wp_set_object_terms( $deye_id, array( 'hybrid' ), 'product_tag' );
		update_post_meta( $deye_id, '_fixed_price_rules', array( 101 => '9500', 501 => '8000' ) );
		update_post_meta( $deye_id, '_tiered_price_rules_type', 'fixed' );

		$kettle = new WC_Product_Simple();
		$kettle->set_name( 'Red kettle' );
		$kettle->set_regular_price( '110' );
		$kettle->set_sale_price( '89' );
		$kettle->set_status( 'publish' );
		$kettle->set_sold_individually( true );
		$kettle->save();
		$ask = new WC_Product_Simple();
		$ask->set_name( 'Ask us' );
		$ask->set_status( 'publish' );
		$ask->save();
		$set = new WC_Product_Grouped();
		$set->set_name( 'Starter set' );
		$set->set_status( 'publish' );
		$set->set_children( array( $kettle->get_id() ) );
		$set->save();

		// Connect, with nothing advertised yet: the request holds only what 0.4.1 sends.
		$this->assertIsArray( SAMOMIND()->plugin_connect->connect( self::CODE ) );
		$this->keep_sent( 'plugin-catalog-before' );
		$this->assertArrayNotHasKey( 'catalog_shop', json_decode( self::$examples['plugin-catalog-before-ingest-connect']['body_raw'], true ) );
		unset( self::$examples['plugin-catalog-before-plugin-connect'], self::$examples['plugin-catalog-before-ingest-connect'] );
		$this->sent = array();

		// Samomind advertises the catalog in a check-in answer. The next requests carry it.
		$this->advertises = true;
		SAMOMIND()->catalog->read_advertisement( array( 'catalog' => array( 'api' => array( '1' ), 'resend' => false ) ) );
		$this->assertIsArray( SAMOMIND()->connection->connect() );
		$this->keep_sent( 'plugin-catalog-reconnect' );
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->keep_sent( 'plugin-catalog' );
		SAMOMIND()->sync->start_full_sync();
		for ( $i = 0; $i < 30 && SAMOMIND()->sync->has_work(); $i++ ) {
			SAMOMIND()->sync->run();
		}
		$this->keep_sent( 'plugin-catalog-sync' );

		$by_title = array();
		foreach ( self::$examples as $name => $example ) {
			if ( 0 === strpos( $name, 'plugin-catalog-sync-ingest-documents' ) ) {
				$body = json_decode( $example['body_raw'], true );
				$this->assertArrayHasKey( 'catalog_shop', $body );
				foreach ( $body['documents'] as $document ) {
					$by_title[ $document['title'] ] = $document;
				}
			}
		}
		$deye_part = $by_title['Deye 5 kW inverter']['catalog'];
		$this->assertSame( array( 'method' => 'whole_order', 'bands' => array( array( 'from' => 1, 'to' => 100, 'unit_price' => '10000.00' ), array( 'from' => 101, 'to' => 500, 'unit_price' => '9500.00' ), array( 'from' => 501, 'to' => null, 'unit_price' => '8000.00' ) ) ), $deye_part['breaks'] );
		$this->assertSame( 'tiered_pricing_table', $deye_part['pricing_plugin'] );
		$this->assertSame( '89.00', $by_title['Red kettle']['catalog']['sale_price'] );
		$this->assertSame( 1, $by_title['Red kettle']['catalog']['qty_rules']['max'] );
		$this->assertTrue( $by_title['Ask us']['catalog']['price_on_request'] );
		$this->assertSame( 'grouped', $by_title['Starter set']['catalog']['type'] );
		$checkin = json_decode( self::$examples['plugin-catalog-ingest-checkin']['body_raw'], true );
		$this->assertSame( array( 'orders', 'catalog' ), array_keys( $checkin['capabilities'] ) );
		$this->assertArrayHasKey( 'catalog_shop', $checkin );

		// The live check: an answer, a gone product, a refused signature.
		list( $status, $body ) = $this->catalog_answer( 'shop-catalog-live', array( 'request_id' => wp_generate_uuid4(), 'ids' => array( (string) $deye_id, (string) $kettle->get_id() ) ) );
		$this->assertSame( 200, $status );
		$this->assertSame( 'whole_order', $body['items'][0]['breaks']['method'] );
		list( $status, $body ) = $this->catalog_answer( 'shop-catalog-live-gone', array( 'request_id' => wp_generate_uuid4(), 'ids' => array( '999999' ) ) );
		$this->assertSame( array( 'id' => '999999', 'found' => false, 'visible' => false ), $body['items'][0] );
		list( $status, $body ) = $this->catalog_answer( 'shop-catalog-live-invalid-signature', array( 'request_id' => wp_generate_uuid4(), 'ids' => array() ), array( 'signature' => 'v1=' . str_repeat( '0', 64 ) ) );
		$this->assertSame( 401, $status );
		$this->assertNull( self::$examples['shop-catalog-live-invalid-signature']['signature'] );

		// What Samomind sends: a signed request, for the plugin's own handler to check (tests/contract/make_requests.py builds the same one).
		$request = $this->live_signed( array( 'request_id' => '6d3b1f6e-0c3a-4f4e-9d2b-7a1f5e9c8b21', 'ids' => array( '1234', '1235' ) ), array( 'nonce' => 'AAAAAAAAAAAAAAAAAAAAAA', 'timestamp' => time() ) );
		$this->assertSame( 200, ( new SAMOMIND_Catalog_Rest() )->handle( $request )->get_status() );

		$this->assertTrue( SAMOMIND()->connection->disconnect( 'admin' ) );
		$this->sent = array();
		foreach ( array( $kettle, $ask, $set, $deye ) as $product ) {
			$product->delete( true );
		}
		wp_delete_term( $child['term_id'], 'product_cat' );
		wp_delete_term( $cat['term_id'], 'product_cat' );
		SAMOMIND_Catalog_Tiers::$installed_override = null;
		remove_filter( 'pre_option_home', $https );
		remove_filter( 'pre_option_siteurl', $https );
		remove_filter( 'SAMOMIND/sync/debounce_seconds', '__return_zero' );
		remove_filter( 'SAMOMIND/content/post_types', $with_products );
		delete_option( SAMOMIND_Catalog::OPTION );
	}

	public function test_every_details_message_the_plugin_sends() {
		$https = function () {
			return 'https://shop.example';
		};
		add_filter( 'pre_option_home', $https );
		add_filter( 'pre_option_siteurl', $https );
		add_filter( 'SAMOMIND/sync/debounce_seconds', '__return_zero' );
		$with_products = function ( $types ) {
			return array_merge( (array) $types, array( 'page', 'post', 'product' ) );
		};
		add_filter( 'SAMOMIND/content/post_types', $with_products );
		update_option( 'samomind_api_base_url', 'https://api.samomind.com', false );
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '0', false );
		foreach ( get_posts( array( 'post_type' => array( 'product', 'product_variation' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $left_over ) {
			wp_delete_post( $left_over, true );
		}

		$made   = array();
		$insert = function ( $name, $taxonomy, $parent = 0 ) use ( &$made ) {
			$found = term_exists( $name, $taxonomy );
			if ( $found ) {
				wp_delete_term( (int) $found['term_id'], $taxonomy );
			}
			$term = wp_insert_term( $name, $taxonomy, array( 'parent' => $parent ) );
			$made[] = array( (int) $term['term_id'], $taxonomy );
			return (int) $term['term_id'];
		};
		$deye_brand = $insert( 'Deye', 'product_brands' );
		$hybrid     = $insert( 'Deye Hybrid', 'product_brands', $deye_brand );
		$solar      = $insert( 'Solar', 'product_cat' );
		$inverters  = $insert( 'Inverters', 'product_cat', $solar );
		$offers     = $insert( 'Offers', 'product_cat' );
		$watt       = $insert( '5 kW', 'product_wattage' );

		$product = new WC_Product_Simple();
		$product->set_name( 'Deye 5 kW hybrid inverter' );
		$product->set_regular_price( '1200' );
		$product->set_status( 'publish' );
		$product->set_weight( '27' );
		$product->set_description( '<h3>Electrical</h3><table><tr><td>Nominal Energy</td><td>16 kWh</td></tr><tr><td>Warranty</td><td>5 years</td></tr></table>' );
		$product_id = $product->save();
		wp_set_object_terms( $product_id, array( $deye_brand, $hybrid ), 'product_brands' );
		wp_set_object_terms( $product_id, array( $inverters, $offers ), 'product_cat' );
		wp_set_object_terms( $product_id, array( $watt ), 'product_wattage' );
		update_post_meta( $product_id, '_cr_mpn', 'SUN-5K-SG04LP1' );
		$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Delivery', 'post_content' => 'We deliver in two days.' ) );
		update_post_meta( $page_id, 'delivery_zone', 'Nairobi' );
		update_option( SAMOMIND_Details::OPTION, array( 'types' => array( 'page' => array( 'fields' => array( 'delivery_zone' => array( 'send' => 1, 'use' => 'text' ) ) ) ) ), false );
		SAMOMIND()->details->discovery->refresh();

		// Samomind says "details_v1" and offers category paths in its answers.
		$this->advertises      = true;
		$this->accepts_details = true;
		$this->assertIsArray( SAMOMIND()->plugin_connect->connect( self::CODE ) );
		$this->assertTrue( SAMOMIND()->details->is_accepted() );
		$this->assertTrue( SAMOMIND()->catalog->get_state()['paths'] );
		$this->sent = array();
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->keep_sent( 'plugin-catalog-details' );
		SAMOMIND()->sync->start_full_sync();
		for ( $i = 0; $i < 30 && SAMOMIND()->sync->has_work(); $i++ ) {
			SAMOMIND()->sync->run();
		}
		$this->keep_sent( 'plugin-catalog-details-sync' );

		$by_title = array();
		foreach ( self::$examples as $name => $example ) {
			if ( 0 === strpos( $name, 'plugin-catalog-details-sync-ingest-documents' ) ) {
				foreach ( json_decode( $example['body_raw'], true )['documents'] as $document ) {
					$by_title[ $document['title'] ] = $document;
				}
			}
		}
		$item = $by_title['Deye 5 kW hybrid inverter'];
		$this->assertSame( 'Deye Hybrid', $item['catalog']['brand'] );
		$this->assertContains( array( 'Solar', 'Inverters' ), $item['catalog']['category_paths'] );
		$this->assertContains( array( 'Offers' ), $item['catalog']['category_paths'] );
		$keys = array_column( $item['details'], 'key' );
		$this->assertContains( 'product_wattage', $keys );
		$this->assertContains( 'table:nominal-energy', $keys );
		$this->assertContains( 'std:weight', $keys );
		$this->assertContains( '_cr_mpn', $keys );
		$this->assertContains( 'Warranty', array_column( $item['tabs'], 'title' ) );
		$this->assertSame( array( 'Nairobi' ), $by_title['Delivery']['details'][0]['values'] );
		$this->assertArrayNotHasKey( 'tabs', $by_title['Delivery'] );

		$this->assertTrue( SAMOMIND()->connection->disconnect( 'admin' ) );
		$this->sent = array();
		wp_delete_post( $product_id, true );
		wp_delete_post( $page_id, true );
		foreach ( array_reverse( $made ) as $term ) {
			wp_delete_term( $term[0], $term[1] );
		}
		remove_filter( 'pre_option_home', $https );
		remove_filter( 'pre_option_siteurl', $https );
		remove_filter( 'SAMOMIND/sync/debounce_seconds', '__return_zero' );
		remove_filter( 'SAMOMIND/content/post_types', $with_products );
		foreach ( array( SAMOMIND_Catalog::OPTION, SAMOMIND_Details::OPTION, SAMOMIND_Details::STATE_OPTION, SAMOMIND_Details_Discovery::OPTION ) as $option ) {
			delete_option( $option );
		}
	}

	public function test_every_cart_message_the_plugin_sends() {
		$https = function () {
			return 'https://shop.example';
		};
		add_filter( 'pre_option_home', $https );
		add_filter( 'pre_option_siteurl', $https );
		update_option( 'samomind_api_base_url', 'https://api.samomind.com', false );
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '0', false );
		$saved = array();
		foreach ( array( 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id' ) as $name ) {
			$saved[ $name ] = get_option( $name );
		}
		foreach ( array( 'cart', 'checkout' ) as $slug ) {
			$left = get_page_by_path( $slug );
			if ( $left ) {
				wp_delete_post( $left->ID, true );
			}
		}
		$cart_page     = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Cart', 'post_name' => 'cart' ) );
		$checkout_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Checkout', 'post_name' => 'checkout' ) );
		update_option( 'woocommerce_cart_page_id', $cart_page );
		update_option( 'woocommerce_checkout_page_id', $checkout_page );

		// Samomind says "cart_v1" in its answers. The request after that carries the capability.
		$this->accepts_cart = true;
		$this->assertIsArray( SAMOMIND()->plugin_connect->connect( self::CODE ) );
		$this->assertTrue( SAMOMIND()->cart->is_accepted() );
		$this->sent = array();
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->keep_sent( 'plugin-catalog-cart-ready' );
		$ready = json_decode( self::$examples['plugin-catalog-cart-ready-ingest-checkin']['body_raw'], true );
		$this->assertSame( 'https://shop.example/', substr( $ready['capabilities']['cart']['cart_url'], 0, 21 ) );

		$this->assertSame( 'https://shop.example/cart/', $ready['capabilities']['cart']['cart_url'] );
		$this->assertSame( 'https://shop.example/checkout/', $ready['capabilities']['cart']['checkout_url'] );
		$this->assertSame( 'https://shop.example/wp-json/wc/store/v1/', $ready['capabilities']['cart']['store_api_url'] );

		// A shop that switched the Store API off (WooCommerce's own filter): add to cart is off, with its reason.
		$off_switch = function ( $should, $namespace ) {
			return 'wc/store/' === $namespace ? false : $should;
		};
		add_filter( 'wc_rest_should_load_namespace', $off_switch, 10, 2 );
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->keep_sent( 'plugin-catalog-cart-no-store-api' );
		remove_filter( 'wc_rest_should_load_namespace', $off_switch, 10 );
		$off = json_decode( self::$examples['plugin-catalog-cart-no-store-api-ingest-checkin']['body_raw'], true );
		$this->assertFalse( $off['capabilities']['cart']['add_to_cart'] );
		$this->assertSame( 'store_api_missing', $off['capabilities']['cart']['reason'] );

		$this->assertTrue( SAMOMIND()->connection->disconnect( 'admin' ) );
		$this->sent = array();
		foreach ( $saved as $name => $value ) {
			update_option( $name, $value );
		}
		wp_delete_post( $cart_page, true );
		wp_delete_post( $checkout_page, true );
		remove_filter( 'pre_option_home', $https );
		remove_filter( 'pre_option_siteurl', $https );
		delete_option( SAMOMIND_Details::STATE_OPTION );
	}

	public function test_every_request_the_plugin_sends() {
		update_option( 'samomind_api_base_url', 'https://api.samomind.com', false );
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '0', false );
		// Send products too, and send a deleted page at the next run instead of after the wait.
		$with_products = function ( $types ) {
			return array_merge( (array) $types, array( 'page', 'post', 'product' ) );
		};
		add_filter( 'SAMOMIND/content/post_types', $with_products );
		add_filter( 'SAMOMIND/sync/debounce_seconds', '__return_zero' );

		$page = wp_insert_post(
			array(
				'post_title'   => 'About us',
				'post_content' => 'We make mugs.',
				'post_status'  => 'publish',
				'post_type'    => 'page',
			)
		);
		$mug  = new WC_Product_Simple();
		$mug->set_name( 'Blue mug' );
		$mug->set_regular_price( '9.50' );
		$mug->set_description( 'A mug.' );
		$mug->set_status( 'publish' );
		$this->images[ 8101 ] = 'https://acme.example/wp-content/uploads/blue-mug-300x300.jpg';
		$mug->set_image_id( 8101 );
		$mug->save();

		// A sale, a range, and values the plugin must not send: each is checked and sent as null.
		$sale = new WC_Product_Simple();
		$sale->set_name( 'Red kettle' );
		$sale->set_regular_price( '110' );
		$sale->set_sale_price( '89' );
		$sale->set_status( 'publish' );
		$sale->save();
		$range = new WC_Product_Variable();
		$range->set_name( 'Shirt' );
		$range->set_status( 'publish' );
		$range->save();
		foreach ( array( '39', '45' ) as $amount ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $range->get_id() );
			$variation->set_regular_price( $amount );
			$variation->set_status( 'publish' );
			$variation->save();
		}
		WC_Product_Variable::sync( $range->get_id() );
		$this->images[ 8102 ] = 'http://acme.example/insecure.jpg';
		$plain = new WC_Product_Simple();
		$plain->set_name( 'Insecure picture' );
		$plain->set_regular_price( '5' );
		$plain->set_image_id( 8102 );
		$plain->set_status( 'publish' );
		$plain->save();

		// Connect with a code, opted out: no capabilities.
		$result = SAMOMIND()->plugin_connect->connect( self::CODE );
		$this->assertIsArray( $result );
		$names = $this->keep_sent( 'plugin-opted-out' );
		$this->assertContains( 'plugin-opted-out-plugin-connect', $names );
		$this->assertContains( 'plugin-opted-out-ingest-connect', $names );
		$this->assertArrayNotHasKey( 'capabilities', json_decode( self::$examples['plugin-opted-out-ingest-connect']['body_raw'], true ) );

		// The first full sync: begin, a batch, complete.
		for ( $i = 0; $i < 30; $i++ ) {
			SAMOMIND()->sync->run();
			$progress = SAMOMIND()->sync->get_progress();
			if ( in_array( $progress['state'], array( 'complete', 'stopped', 'failed' ), true ) ) {
				break;
			}
		}
		$this->assertSame( 'complete', $progress['state'] );
		$this->keep_sent( 'plugin-sync' );
		$documents = array();
		foreach ( self::$examples as $name => $example ) {
			if ( 0 === strpos( $name, 'plugin-sync-ingest-documents' ) ) {
				foreach ( json_decode( $example['body_raw'], true )['documents'] as $document ) {
					if ( isset( $document['fields'] ) ) {
						$documents[ $document['title'] ] = $document['fields'];
					}
				}
			}
		}
		$this->assertSame( 'https://acme.example/wp-content/uploads/blue-mug-300x300.jpg', $documents['Blue mug']['image_url'] );
		$this->assertSame( '$9.50', $documents['Blue mug']['price_display'] );
		$this->assertNull( $documents['Blue mug']['regular_price_display'] );
		$this->assertSame( '$89.00', $documents['Red kettle']['price_display'] );
		$this->assertSame( '$110.00', $documents['Red kettle']['regular_price_display'] );
		$this->assertNull( $documents['Red kettle']['image_url'], 'No image is null, never the placeholder.' );
		$this->assertSame( '$39.00 to $45.00', $documents['Shirt']['price_display'] );
		$this->assertNull( $documents['Shirt']['regular_price_display'] );
		$this->assertNull( $documents['Insecure picture']['image_url'], 'An http address is sent as null.' );

		// A reconcile.
		SAMOMIND()->sync->request_reconcile( 'contract' );
		for ( $i = 0; $i < 10 && SAMOMIND()->sync->has_work(); $i++ ) {
			SAMOMIND()->sync->run();
		}
		$this->keep_sent( 'plugin-reconcile' );

		// A delete.
		wp_delete_post( $page, true );
		for ( $i = 0; $i < 10 && SAMOMIND()->sync->has_work(); $i++ ) {
			SAMOMIND()->sync->run();
		}
		$this->keep_sent( 'plugin-delete' );

		// A check-in with order status on, with its capabilities.
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '1', false );
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->keep_sent( 'plugin-opted-in' );

		// A check-in once the shop accepted the terms that cover order history.
		$this->accept_history_terms();
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->keep_sent( 'plugin-history' );
		$this->assertTrue( json_decode( self::$examples['plugin-history-ingest-checkin']['body_raw'], true )['capabilities']['orders']['history'] );
		update_option( SAMOMIND_Orders_Settings::TERMS, array( 'version' => '2026-11', 'user_id' => 1, 'time' => time() ), false );

		// A check-in right after the shop switched it off, with the reason.
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '0', false );
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$names = $this->keep_sent( 'plugin-switched-off' );
		$this->assertSame( 'not_opted_in', json_decode( self::$examples['plugin-switched-off-ingest-checkin']['body_raw'], true )['capabilities']['orders']['reason'] );
		$this->assertNotEmpty( $names );

		// A connect with order status on.
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '1', false );
		$this->assertIsArray( SAMOMIND()->connection->connect() );
		$this->keep_sent( 'plugin-opted-in-reconnect' );
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->sent = array();

		// Disconnect.
		$this->assertTrue( SAMOMIND()->connection->disconnect( 'admin' ) );
		$this->keep_sent( 'plugin-disconnect' );

		$this->assert_same_as_the_recorded_requests();

		foreach ( array( $mug, $sale, $range, $plain ) as $product ) {
			$product->delete( true );
		}
		remove_filter( 'SAMOMIND/content/post_types', $with_products );
		remove_filter( 'SAMOMIND/sync/debounce_seconds', '__return_zero' );
		$this->assertNotEmpty( self::$examples );
	}

	/**
	 * The keys of a value, all the way down: what a request is made of, whatever its values.
	 */
	private static function shape( $value ) {
		if ( ! is_array( $value ) ) {
			return gettype( $value );
		}
		$shape = array();
		foreach ( $value as $key => $item ) {
			if ( is_int( $key ) ) {
				$shape['[]'][] = self::shape( $item );
				continue;
			}
			$shape[ $key ] = self::shape( $item );
		}
		if ( isset( $shape['[]'] ) ) {
			$shape['[]'] = array_values( array_unique( $shape['[]'], SORT_REGULAR ) );
		}
		return $shape;
	}

	/**
	 * Nothing is advertised in this scenario, so every request must be what the recorded
	 * examples hold (they were recorded by 0.4.1): the same body, apart from the versions;
	 * for batches of documents, which hold post ids and times, the same keys.
	 */
	private function assert_same_as_the_recorded_requests() {
		$dir      = dirname( __DIR__ ) . '/contract/examples/plugin-to-samomind';
		$compared = 0;
		foreach ( self::$examples as $name => $example ) {
			$file = $dir . '/' . $name . '.json';
			if ( 0 !== strpos( $name, 'plugin-' ) || false !== strpos( $name, 'catalog' ) || ! file_exists( $file ) ) {
				continue;
			}
			$recorded = json_decode( (string) file_get_contents( $file ), true );
			$now      = json_decode( $example['body_raw'], true );
			$then     = json_decode( $recorded['body_raw'], true );
			if ( false !== strpos( $name, 'ingest-documents' ) || false !== strpos( $name, 'ingest-reconcile' ) ) {
				$this->assertSame( self::shape( $then ), self::shape( $now ), $name );
			} else {
				foreach ( array( 'connector_version', 'plugin_version', 'platform_version', 'wp_version' ) as $volatile ) {
					unset( $now[ $volatile ], $then[ $volatile ] );
				}
				// The order tables mode and the WooCommerce version belong to the shop the test runs on.
				array_walk_recursive(
					$now,
					function ( &$value, $key ) {
						$value = in_array( $key, array( 'hpos', 'woocommerce' ), true ) ? null : $value;
					}
				);
				array_walk_recursive(
					$then,
					function ( &$value, $key ) {
						$value = in_array( $key, array( 'hpos', 'woocommerce' ), true ) ? null : $value;
					}
				);
				$this->assertSame( $then, $now, $name );
			}
			$this->assertSame( array_keys( $recorded['headers'] ), array_keys( $example['headers'] ), $name );
			++$compared;
		}
		$this->assertGreaterThanOrEqual( 8, $compared );
	}
}
