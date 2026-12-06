<?php
/**
 * What the plugin sends while Samomind does and does not advertise the
 * catalog, the way back when a request is refused, and the catalog resend
 * (docs/CATALOG_CONTRACT.md 5.2, A4 and A5), through the real client against
 * a scripted API.
 *
 * @package SAMOMIND
 */

class CatalogHandshakeTest extends SAMOMIND_Catalog_TestCase {

	/**
	 * The keys of a connect request in 0.4.1 (shop not opted in to order status).
	 */
	const CONNECT_KEYS_0_4_1 = array( 'site_url', 'connector', 'connector_version', 'platform_version' );

	protected function setUp(): void {
		parent::setUp();
		SAMOMIND()->connection->forget();
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '0', false );
		delete_option( SAMOMIND_Orders_Settings::REPORTED );
	}

	protected function tearDown(): void {
		delete_option( SAMOMIND_Orders_Settings::REPORTED );
		delete_option( SAMOMIND_Sync::CARDS_OPTION );
		parent::tearDown();
	}

	private function product_documents() {
		$documents = array();
		foreach ( array_merge( $this->calls_to( '/documents' ) ) as $call ) {
			foreach ( $call[1]['documents'] as $document ) {
				$documents[ $document['external_id'] ] = $document;
			}
		}
		return $documents;
	}

	// ---- A4: no advertisement, nothing new ------------------------------------

	public function test_without_an_advertisement_every_request_is_what_0_4_1_sends() {
		$product = $this->make_simple( array( 'price' => '9.50' ) );

		$this->assertIsArray( SAMOMIND()->connection->connect() );
		$this->drain();
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );

		$connect = $this->calls_to( '/connect' )[0][1];
		$this->assertSame( self::CONNECT_KEYS_0_4_1, array_keys( $connect ) );
		$this->assertSame( SAMOMIND_VERSION, $connect['connector_version'] );

		$checkin = $this->calls_to( '/checkin' )[0][1];
		$this->assertSame( array( 'source_id', 'connector_version', 'platform_version' ), array_keys( $checkin ) );

		foreach ( $this->calls_to( '/documents' ) as $call ) {
			$this->assertSame( array( 'source_id', 'documents', 'sync_cursor' ), array_keys( $call[1] ) );
			foreach ( $call[1]['documents'] as $document ) {
				$this->assertArrayNotHasKey( 'catalog', $document );
				$this->assertSame( array( 'external_id', 'url', 'kind', 'title', 'text', 'modified_at' ), array_slice( array_keys( $document ), 0, 6 ) );
				$this->assertLessThanOrEqual( 7, count( $document ), 'Only the fields of 0.4.1.' );
			}
		}
		$this->assertArrayHasKey( (string) $product->get_id(), $this->product_documents() );
		$this->assertFalse( SAMOMIND()->catalog->get_state()['api'] );
	}

	public function test_with_order_status_on_and_no_advertisement_the_capabilities_hold_only_orders() {
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '1', false );

		$this->assertIsArray( SAMOMIND()->connection->connect() );
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );

		foreach ( array( '/connect', '/checkin' ) as $endpoint ) {
			$body = $this->calls_to( $endpoint )[0][1];
			$this->assertSame( array( 'orders' ), array_keys( $body['capabilities'] ), $endpoint );
			$this->assertArrayNotHasKey( 'catalog_shop', $body, $endpoint );
		}
	}

	public function test_the_first_connect_never_carries_catalog_fields_even_if_a_response_advertises_them() {
		$this->answers['/connect'] = array(
			'source_id'                => self::SOURCE_ID,
			'checkin_interval_seconds' => 86400,
			'limits'                   => array(),
			'catalog'                  => array( 'api' => array( '1' ), 'resend' => false ),
		);

		$this->assertIsArray( SAMOMIND()->connection->connect() );

		$this->assertSame( self::CONNECT_KEYS_0_4_1, array_keys( $this->calls_to( '/connect' )[0][1] ) );
		$this->assertTrue( SAMOMIND()->catalog->get_state()['api'], 'The advertisement in the answer is kept.' );
	}

	// ---- advertisement on ---------------------------------------------------------

	public function test_after_an_advertisement_pushes_carry_catalog_shop_and_the_catalog_part() {
		$product = $this->make_variable();
		$this->answers['/connect'] = array(
			'source_id' => self::SOURCE_ID,
			'limits'    => array(),
			'catalog'   => array( 'api' => array( '1' ), 'resend' => false ),
		);

		$this->assertIsArray( SAMOMIND()->connection->connect() );
		$this->drain();

		$calls = $this->calls_to( '/documents' );
		$this->assertNotEmpty( $calls );
		$shop = $calls[0][1]['catalog_shop'];
		$this->assertSame( array( 'currency', 'price_format', 'tax_display', 'search_url_template' ), array_keys( $shop ) );
		$this->assertSame( array( 'decimals', 'decimal_sep', 'thousand_sep', 'symbol', 'symbol_pos' ), array_keys( $shop['price_format'] ) );
		$this->assertSame( 2, $shop['price_format']['decimals'] );
		$this->assertSame( '.', $shop['price_format']['decimal_sep'] );
		$this->assertSame( ',', $shop['price_format']['thousand_sep'] );
		$this->assertSame( '$', $shop['price_format']['symbol'] );
		$this->assertSame( 'left', $shop['price_format']['symbol_pos'] );
		$this->assertSame( 'unknown', $shop['tax_display'] );
		$this->assertSame( 'https://shop.example/?s={q}&post_type=product', $shop['search_url_template'] );
		$this->assertSame( 1, substr_count( $shop['search_url_template'], '{q}' ) );

		$document = $this->product_documents()[ (string) $product->get_id() ];
		$this->assertSame( 'variable', $document['catalog']['type'] );
		$this->assertCount( 2, $document['catalog']['variants'] );
	}

	public function test_catalog_shop_has_no_search_url_when_the_site_is_not_https() {
		$this->advertise();
		remove_filter( 'pre_option_home', array( $this, 'https_home' ) );
		add_filter(
			'pre_option_home',
			$http = function () {
				return 'http://shop.example';
			}
		);
		$this->assertArrayNotHasKey( 'search_url_template', SAMOMIND()->catalog->shop_object() );
		$this->assertFalse( SAMOMIND()->catalog->is_active(), 'Product addresses and images that are not https are refused: nothing is built.' );
		$this->assertSame( array( 'a' => 1 ), SAMOMIND()->catalog->augment_request( array( 'a' => 1 ) ) );
		remove_filter( 'pre_option_home', $http );
		add_filter( 'pre_option_home', array( $this, 'https_home' ) );
	}

	public function test_the_price_format_follows_the_shop_settings() {
		update_option( 'woocommerce_currency', 'KES' );
		update_option( 'woocommerce_currency_pos', 'right_space' );
		update_option( 'woocommerce_price_thousand_sep', ' ' );
		update_option( 'woocommerce_price_decimal_sep', ',' );
		update_option( 'woocommerce_price_num_decimals', '0' );

		$shop = SAMOMIND()->catalog->shop_object();

		$this->assertSame( 'KES', $shop['currency'] );
		$this->assertSame( 'right_space', $shop['price_format']['symbol_pos'] );
		$this->assertSame( ' ', $shop['price_format']['thousand_sep'] );
		$this->assertSame( ',', $shop['price_format']['decimal_sep'] );
		$this->assertSame( 0, $shop['price_format']['decimals'] );
		$this->assertSame( 'KSh', $shop['price_format']['symbol'] );

		foreach ( array( 'woocommerce_currency' => 'USD', 'woocommerce_currency_pos' => 'left', 'woocommerce_price_thousand_sep' => ',', 'woocommerce_price_decimal_sep' => '.', 'woocommerce_price_num_decimals' => '2' ) as $name => $value ) {
			update_option( $name, $value );
		}
	}

	public function test_a_checkin_after_an_advertisement_carries_catalog_shop_and_the_capability_beside_orders() {
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '1', false );
		SAMOMIND()->connection->connect();
		$this->advertise();
		SAMOMIND_Catalog_Tiers::$installed_override = array( 'tiered_pricing_table' => '8.4.11' );

		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );

		$body = $this->calls_to( '/checkin' )[0][1];
		$this->assertSame( array( 'orders', 'catalog' ), array_keys( $body['capabilities'] ) );
		$this->assertSame(
			array(
				'api'            => 1,
				'live_check'     => true,
				'pricing_plugin' => 'tiered_pricing_table',
				'resend_done'    => false,
			),
			$body['capabilities']['catalog']
		);
		$this->assertSame( 'USD', $body['catalog_shop']['currency'], 'The object is at the top level, not inside capabilities.' );
		$this->assertArrayNotHasKey( 'catalog_shop', $body['capabilities'] );
	}

	public function test_a_connect_after_an_advertisement_carries_them_too() {
		SAMOMIND()->connection->connect();
		$this->advertise();

		SAMOMIND()->connection->connect();

		$body = $this->calls_to( '/connect' )[1][1];
		$this->assertSame( 'USD', $body['catalog_shop']['currency'] );
		$this->assertSame( 1, $body['capabilities']['catalog']['api'] );
	}

	public function test_a_response_that_no_longer_advertises_it_stops_the_catalog_fields() {
		$this->make_simple();
		SAMOMIND()->connection->connect();
		$this->advertise();
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->assertArrayHasKey( 'catalog_shop', $this->calls_to( '/checkin' )[0][1] );

		// The default check-in answer has no "catalog": the advertisement is withdrawn.
		$this->assertFalse( SAMOMIND()->catalog->get_state()['api'] );
		SAMOMIND()->sync->start_full_sync();
		$this->drain();

		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->assertArrayNotHasKey( 'catalog_shop', $this->calls_to( '/checkin' )[1][1] );
		foreach ( $this->calls_to( '/documents' ) as $call ) {
			$this->assertArrayNotHasKey( 'catalog_shop', $call[1] );
			foreach ( $call[1]['documents'] as $document ) {
				$this->assertArrayNotHasKey( 'catalog', $document );
			}
		}
	}

	// ---- A5: a refusal -------------------------------------------------------------

	public function test_a_422_on_a_catalog_push_resends_once_without_catalog_fields() {
		$product = $this->make_simple();
		SAMOMIND()->connection->connect();
		$this->advertise();
		$this->api = array();
		$this->answers['/documents'] = function ( $body, $n ) {
			return ! empty( $body['catalog_shop'] ) || isset( $body['documents'][0]['catalog'] ) ? $this->api_error( 422, 'validation_error' ) : null;
		};
		SAMOMIND()->sync->start_full_sync();

		$this->drain();

		$calls = $this->calls_to( '/documents' );
		$this->assertCount( 2, $calls, 'One request with the catalog, one without: no loop.' );
		$this->assertArrayHasKey( 'catalog_shop', $calls[0][1] );
		$this->assertArrayNotHasKey( 'catalog_shop', $calls[1][1] );
		$this->assertArrayNotHasKey( 'catalog', $calls[1][1]['documents'][0] );
		$this->assertContains( (string) $product->get_id(), array_column( $calls[1][1]['documents'], 'external_id' ) );
		$this->assertNotSame( $calls[0][2], $calls[1][2] );
		$this->assertFalse( SAMOMIND()->catalog->get_state()['api'], 'The advertisement is forgotten.' );
		$this->assertSame( 'complete', SAMOMIND()->sync->get_progress()['state'], 'The shop keeps syncing.' );

		$rows = array_filter(
			SAMOMIND()->log->get_rows(),
			function ( $row ) {
				return false !== strpos( wp_json_encode( $row ), 'catalog_withdrawn' );
			}
		);
		$this->assertCount( 1, $rows, 'One line is logged.' );
	}

	public function test_later_pushes_carry_no_catalog_fields_until_it_is_advertised_again() {
		$this->make_simple();
		SAMOMIND()->connection->connect();
		$this->advertise();
		$this->answers['/documents'] = function ( $body ) {
			return isset( $body['catalog_shop'] ) ? $this->api_error( 422, 'validation_error' ) : null;
		};
		SAMOMIND()->sync->start_full_sync();
		$this->drain();
		$this->api = array();

		$second = $this->make_simple( array( 'name' => 'Red mug' ) );
		SAMOMIND()->sync->on_shop_product_change( $second );
		$this->drain();
		$this->assertNotEmpty( $this->calls_to( '/documents' ) );
		foreach ( $this->calls_to( '/documents' ) as $call ) {
			$this->assertArrayNotHasKey( 'catalog_shop', $call[1] );
		}

		// A later response advertises it again: the catalog is sent again, and every product is resent.
		$this->answers = array();
		$this->advertise();
		$this->assertSame( 'pending', SAMOMIND()->catalog->get_state()['resend_state'] );
		$this->api = array();
		SAMOMIND()->sync->maybe_resend_catalog();
		$this->drain();
		foreach ( $this->calls_to( '/documents' ) as $call ) {
			$this->assertArrayHasKey( 'catalog_shop', $call[1] );
		}
	}

	public function test_a_422_on_a_checkin_with_catalog_fields_resends_without_them() {
		SAMOMIND()->connection->connect();
		$this->advertise();
		$this->api = array();
		$this->answers['/checkin'] = function ( $body ) {
			return isset( $body['catalog_shop'] ) ? $this->api_error( 422, 'validation_error' ) : null;
		};

		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );

		$calls = $this->calls_to( '/checkin' );
		$this->assertCount( 2, $calls );
		$this->assertArrayHasKey( 'catalog_shop', $calls[0][1] );
		$this->assertSame( array( 'source_id', 'connector_version', 'platform_version' ), array_keys( $calls[1][1] ) );
		$this->assertFalse( SAMOMIND()->catalog->get_state()['api'] );
	}

	public function test_an_authentication_failure_is_not_a_catalog_refusal() {
		SAMOMIND()->connection->connect();
		$this->advertise();
		$this->api = array();
		$this->answers['/checkin'] = $this->api_error( 401, 'invalid_key' );

		$result = SAMOMIND()->connection->checkin( true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertCount( 1, $this->calls_to( '/checkin' ) );
		$this->assertTrue( SAMOMIND()->catalog->get_state()['api'] );
	}

	// ---- the resend -------------------------------------------------------------------

	public function test_a_resend_request_sends_the_catalog_part_of_every_product_and_is_reported_done() {
		update_option( SAMOMIND_Sync::CARDS_OPTION, SAMOMIND_Sync::CARDS_VERSION, true );
		$mug    = $this->make_simple();
		$shirt  = $this->make_variable();
		$page   = wp_insert_post( array( 'post_title' => 'About', 'post_content' => 'Us', 'post_status' => 'publish', 'post_type' => 'page' ) );
		$this->made( $page );
		SAMOMIND()->connection->connect();
		$this->drain();
		$this->api = array();

		// The check-in answer asks for the catalog and says resend.
		$this->answers['/checkin'] = array(
			'status'  => 'active',
			'catalog' => array( 'api' => array( '1' ), 'resend' => true ),
		);
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->assertSame( 'pending', SAMOMIND()->catalog->get_state()['resend_state'] );

		$this->api = array();
		SAMOMIND()->sync->maybe_resend_catalog();
		$this->assertSame( 'running', SAMOMIND()->catalog->get_state()['resend_state'] );
		$this->drain();

		$documents = $this->product_documents();
		$this->assertEqualsCanonicalizing( array( (string) $mug->get_id(), (string) $shirt->get_id() ), array_keys( $documents ), 'Products only: a full sync restricted to products.' );
		foreach ( $documents as $document ) {
			$this->assertArrayHasKey( 'catalog', $document );
		}
		$this->assertSame( 'done', SAMOMIND()->catalog->get_state()['resend_state'] );

		// The next check-in reports it; the answer no longer asks, which resets it.
		$this->answers['/checkin'] = array(
			'status'  => 'active',
			'catalog' => array( 'api' => array( '1' ), 'resend' => false ),
		);
		$this->api = array();
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->assertTrue( $this->calls_to( '/checkin' )[0][1]['capabilities']['catalog']['resend_done'] );
		$this->assertSame( 'none', SAMOMIND()->catalog->get_state()['resend_state'] );
		$this->api = array();
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->assertFalse( $this->calls_to( '/checkin' )[0][1]['capabilities']['catalog']['resend_done'] );
	}

	public function test_the_resend_waits_for_a_sync_that_is_running() {
		$this->make_simple();
		SAMOMIND()->connection->connect();
		$this->advertise( true );
		$this->assertSame( 'running', SAMOMIND()->sync->get_state()['full']['state'] );

		SAMOMIND()->sync->maybe_resend_catalog();

		$this->assertSame( 'pending', SAMOMIND()->catalog->get_state()['resend_state'], 'It starts when the running sync has finished.' );
	}

	public function test_a_full_sync_that_began_with_the_catalog_counts_as_the_resend() {
		$this->make_simple();
		SAMOMIND()->connection->connect();
		$this->drain();
		$this->advertise( true );
		SAMOMIND()->sync->start_full_sync();
		$this->drain();

		$this->assertSame( 'done', SAMOMIND()->catalog->get_state()['resend_state'] );
	}

	public function test_a_run_that_began_before_the_advertisement_does_not_count() {
		$this->make_simple();
		SAMOMIND()->connection->connect();
		SAMOMIND()->sync->start_full_sync();
		$this->advertise( true );
		$this->drain();

		$this->assertSame( 'pending', SAMOMIND()->catalog->get_state()['resend_state'], 'Its documents were built without the catalog part.' );
		SAMOMIND()->sync->maybe_resend_catalog();
		$this->assertSame( 'running', SAMOMIND()->catalog->get_state()['resend_state'] );
	}

	public function test_a_disconnect_forgets_the_advertisement() {
		SAMOMIND()->connection->connect();
		$this->advertise( true );

		SAMOMIND()->connection->forget();

		$this->assertFalse( SAMOMIND()->catalog->get_state()['api'] );
		$this->assertFalse( get_option( SAMOMIND_Catalog::OPTION ) );
	}

	// ---- bytes, not only count --------------------------------------------------------

	public function test_a_batch_is_cut_by_bytes_under_the_limit_and_every_document_is_sent() {
		// Each product weighs about 20 KB with its catalog part; the limit leaves room for three or four per request.
		for ( $i = 0; $i < 7; $i++ ) {
			$this->make_variable( array( 'Size' => array( 'Size ' . str_repeat( 'x', 70 ) . ' A', 'Size ' . str_repeat( 'y', 70 ) . ' B' ) ), array( 'name' => 'Big ' . $i ), 40 );
		}
		SAMOMIND()->connection->connect();
		$this->advertise();
		SAMOMIND()->connection->update_state(
			array(
				'limits' => array_merge(
					SAMOMIND_Connection::DEFAULT_LIMITS,
					array( 'max_body_bytes' => 70000 )
				),
			)
		);

		SAMOMIND()->sync->start_full_sync();
		$this->drain( 80 );

		$sent  = array();
		$calls = $this->calls_to( '/documents' );
		foreach ( $calls as $call ) {
			$this->assertLessThanOrEqual( 70000, strlen( SAMOMIND_Client::encode( $call[1] ) ) );
			foreach ( $call[1]['documents'] as $document ) {
				$sent[] = $document['title'];
			}
		}
		$this->assertGreaterThan( 2, count( $calls ), 'The count limit alone (50) would have sent them in one request.' );
		for ( $i = 0; $i < 7; $i++ ) {
			$this->assertContains( 'Big ' . $i, $sent );
		}
	}

	public function test_the_state_table_is_created_when_the_catalog_is_advertised_on_a_shop_without_order_status() {
		global $wpdb;
		delete_option( SAMOMIND_Orders_Settings::SECRET );
		update_option( SAMOMIND_Orders_Settings::OPT_IN, '0', false );
		SAMOMIND_Orders_State::drop();
		$table = SAMOMIND_Orders_State::table();
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ); // phpcs:ignore

		SAMOMIND_Orders_State::maybe_install();
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), 'Without the catalog or order status it is not made.' ); // phpcs:ignore

		$this->advertise();

		$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ); // phpcs:ignore
		update_option( SAMOMIND_Orders_Settings::SECRET, self::SECRET, false );
	}
}
