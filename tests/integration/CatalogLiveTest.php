<?php
/**
 * The live check endpoint (docs/CATALOG_CONTRACT.md 5.7 and A2): signature,
 * clock, replay, the shape of the answer, what a guest sees, and the answer's
 * own signature.
 *
 * @package SAMOMIND
 */

class CatalogLiveTest extends SAMOMIND_Catalog_TestCase {

	/**
	 * A different nonce each time, 22 characters.
	 */
	private function nonce( $label = '' ) {
		return substr( strtr( base64_encode( hash( 'sha256', $label . random_bytes( 8 ), true ) ), '+/', '-_' ), 0, 22 );
	}

	public function test_a_good_signature_is_answered_with_the_public_data_of_a_product() {
		$product = $this->make_simple( array( 'price' => '110', 'sale' => '89' ) );

		$response = $this->live( array( $product->get_id() ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'items', 'server_time' ), array_keys( $data ) );
		$this->assertEqualsWithDelta( time(), $data['server_time'], 5 );
		$item = $data['items'][0];
		$this->assertSame( (string) $product->get_id(), $item['id'] );
		$this->assertTrue( $item['found'] );
		$this->assertTrue( $item['visible'] );
		$this->assertSame( '89.00', $item['price'] );
		$this->assertSame( '110.00', $item['regular_price'] );
		$this->assertSame( '89.00', $item['sale_price'] );
		$this->assertSame( 'in_stock', $item['availability'] );
		$this->assertSame( array( 'min' => 1, 'max' => null, 'step' => 1 ), $item['qty_rules'] );
		$this->assertNull( $item['breaks'] );
		$this->assertSame( array(), $item['variants'] );
		$this->assertSame( array( 'id', 'found', 'visible', 'price', 'regular_price', 'sale_price', 'availability', 'qty_rules', 'breaks', 'variants' ), array_keys( $item ) );
	}

	public function test_variants_and_breaks_are_listed() {
		$product = $this->make_variable();
		$this->set_tpt_tiers( $product->get_id(), array( 101 => '9500', 501 => '8000' ) );
		$children = $product->get_children();
		wc_get_product( $children[1] )->set_stock_status( 'outofstock' );
		$second = wc_get_product( $children[1] );
		$second->set_stock_status( 'outofstock' );
		$second->save();

		$item = $this->live( array( $product->get_id() ) )->get_data()['items'][0];

		$this->assertSame( 'whole_order', $item['breaks']['method'] );
		$this->assertCount( 2, $item['variants'] );
		$this->assertSame( array( 'id', 'price', 'regular_price', 'sale_price', 'availability', 'breaks' ), array_keys( $item['variants'][0] ) );
		$this->assertSame( (string) $children[0], $item['variants'][0]['id'] );
		$this->assertSame( 'in_stock', $item['variants'][0]['availability'] );
		$this->assertSame( 'out_of_stock', $item['variants'][1]['availability'] );
		$this->assertNull( $item['variants'][0]['breaks'], 'The product breaks apply.' );
	}

	public function test_a_hidden_or_gone_or_excluded_product_answers_the_same_way_as_one_that_never_existed() {
		$hidden = $this->make_simple();
		$hidden->set_catalog_visibility( 'hidden' );
		$hidden->save();
		$draft    = $this->make_simple( array( 'status' => 'draft' ) );
		$private  = $this->make_simple( array( 'status' => 'private' ) );
		$excluded = $this->make_simple();
		$exclude  = function () use ( $excluded ) {
			return array( $excluded->get_id() );
		};
		add_filter( 'SAMOMIND/content/excluded_ids', $exclude );
		$post = $this->make_simple();
		wp_delete_post( $post->get_id(), true );
		$ids = array( $hidden->get_id(), $draft->get_id(), $private->get_id(), $excluded->get_id(), $post->get_id(), 999999 );

		$items = $this->live( $ids )->get_data()['items'];

		remove_filter( 'SAMOMIND/content/excluded_ids', $exclude );
		$this->assertCount( 6, $items );
		foreach ( $items as $index => $item ) {
			$this->assertSame(
				array(
					'id'      => (string) $ids[ $index ],
					'found'   => false,
					'visible' => false,
				),
				$item,
				'Nothing tells which of these it is.'
			);
		}
	}

	public function test_a_password_protected_page_or_an_unsupported_type_is_not_found() {
		$locked = $this->make_simple();
		wp_update_post( array( 'ID' => $locked->get_id(), 'post_password' => 'secret' ) );
		$page = wp_insert_post( array( 'post_title' => 'A page', 'post_status' => 'publish', 'post_type' => 'page' ) );
		$this->made( $page );

		$items = $this->live( array( $locked->get_id(), $page ) )->get_data()['items'];

		$this->assertFalse( $items[0]['found'] );
		$this->assertFalse( $items[1]['found'], 'Only products are answered.' );
	}

	public function test_a_product_the_shop_hides_for_being_out_of_stock_is_not_visible() {
		update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
		$product = $this->make_simple( array( 'stock_status' => 'outofstock' ) );

		$item = $this->live( array( $product->get_id() ) )->get_data()['items'][0];

		$this->assertFalse( $item['visible'] );
	}

	public function test_more_than_ten_ids_are_clamped_to_ten() {
		$ids = array();
		for ( $i = 0; $i < 11; $i++ ) {
			$ids[] = $this->make_simple( array( 'name' => 'Mug ' . $i ) )->get_id();
		}

		$response = $this->live( $ids );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 10, $response->get_data()['items'] );
		$this->assertSame( (string) $ids[9], $response->get_data()['items'][9]['id'] );
	}

	public function test_a_role_price_never_shows_in_the_live_answer() {
		$admin   = $this->make_user( 'administrator' );
		$product = $this->make_simple( array( 'price' => '100' ) );
		$wholesale = function ( $price ) {
			return current_user_can( 'manage_options' ) ? '60' : $price;
		};
		add_filter( 'woocommerce_product_get_price', $wholesale );
		wp_set_current_user( $admin );

		$item = $this->live( array( $product->get_id() ) )->get_data()['items'][0];

		remove_filter( 'woocommerce_product_get_price', $wholesale );
		$this->assertSame( '100.00', $item['price'] );
		$this->assertSame( $admin, get_current_user_id() );
	}

	public function test_no_stock_count_is_in_the_answer() {
		$product = $this->make_simple( array( 'stock' => 4731 ) );

		$response = $this->live( array( $product->get_id() ) );

		$this->assertStringNotContainsString( '4731', (string) wp_json_encode( $response->get_data() ) );
	}

	// ---- refusals ------------------------------------------------------------------

	public function test_a_bad_signature_is_refused_like_the_order_endpoints_do() {
		$product = $this->make_simple();

		$catalog = $this->live( array( $product->get_id() ), array( 'signature' => 'v1=' . str_repeat( '0', 64 ) ) );
		$orders  = $this->call( 'ping', array(), array( 'signature' => 'v1=' . str_repeat( '0', 64 ) ) );

		$this->assertSame( 401, $catalog->get_status() );
		$this->assertSame( $orders->get_status(), $catalog->get_status() );
		$this->assertSame( array_keys( $orders->get_data() ), array_keys( $catalog->get_data() ) );
		$this->assertSame( 'invalid_signature', $catalog->get_data()['code'] );
	}

	public function test_a_request_without_a_connected_source_is_refused_the_same_way() {
		$product = $this->make_simple();
		SAMOMIND()->connection->forget();
		$request = $this->live_signed( array( 'request_id' => 'r', 'ids' => array( (string) $product->get_id() ) ) );

		$response = ( new SAMOMIND_Catalog_Rest() )->handle( $request );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'invalid_signature', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'items', $response->get_data(), 'Nothing about the products.' );
	}

	public function test_a_request_signed_with_another_key_or_for_another_path_is_refused() {
		$product = $this->make_simple();
		$other   = SAMOMIND_Catalog_Rest::derive_key( 'smik_SomeoneElsesSecret' );

		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'key' => $other ) )->get_status() );
		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'path' => '/elsewhere' ) )->get_status() );
		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'key_id' => 'smck_000000000000' ) )->get_status() );
		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'version' => '2' ) )->get_status() );
	}

	public function test_a_signature_made_with_the_orders_key_or_label_is_refused() {
		$product = $this->make_simple();
		$body    = wp_json_encode( array( 'request_id' => 'r', 'ids' => array( (string) $product->get_id() ) ) );
		$stamp   = (string) time();
		$nonce   = $this->nonce( 'orders' );
		$path    = SAMOMIND_Orders_Auth::request_path( '/samomind/v1/catalog/live' );
		$key     = SAMOMIND_Catalog_Rest::derive_key( self::INGEST );
		$key_id  = SAMOMIND_Catalog_Rest::key_id( $key );

		// The right key but the orders label.
		$signature = SAMOMIND_Catalog_Rest::sign( $key, SAMOMIND_Orders_Auth::canonical( $stamp, $key_id, $nonce, $path, $body ) );
		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'raw_body' => $body, 'timestamp' => $stamp, 'nonce' => $nonce, 'signature' => $signature ) )->get_status() );

		// The ingest secret itself as the key.
		$signature = SAMOMIND_Catalog_Rest::sign( self::INGEST, SAMOMIND_Catalog_Rest::canonical( $stamp, $key_id, $nonce, $path, $body ) );
		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'raw_body' => $body, 'timestamp' => $stamp, 'nonce' => $nonce, 'signature' => $signature ) )->get_status() );
	}

	public function test_an_old_or_future_timestamp_is_refused() {
		$product = $this->make_simple();

		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'timestamp' => time() - 121 ) )->get_status() );
		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'timestamp' => time() + 121 ) )->get_status() );
		$this->assertSame( 200, $this->live( array( $product->get_id() ), array( 'timestamp' => time() - 100 ) )->get_status(), 'Inside the 120 second window.' );
	}

	public function test_a_replayed_nonce_is_refused() {
		$product = $this->make_simple();
		$nonce   = $this->nonce( 'replay' );

		$first  = $this->live( array( $product->get_id() ), array( 'nonce' => $nonce ) );
		$second = $this->live( array( $product->get_id() ), array( 'nonce' => $nonce ) );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 401, $second->get_status() );
	}

	public function test_a_refused_request_does_not_spend_its_nonce() {
		$product = $this->make_simple();
		$nonce   = $this->nonce( 'unspent' );
		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'nonce' => $nonce, 'signature' => 'v1=' . str_repeat( 'a', 64 ) ) )->get_status() );

		// Only a request whose signature passed stores its nonce: a stranger cannot fill the store.
		$this->assertCount( 0, $this->state_rows( 'cnonce' ) );
		$this->assertSame( 200, $this->live( array( $product->get_id() ), array( 'nonce' => $nonce ) )->get_status() );
		$this->assertCount( 1, $this->state_rows( 'cnonce' ) );
	}

	public function test_when_the_nonce_cannot_be_stored_the_request_is_refused() {
		global $wpdb;
		$product = $this->make_simple();
		SAMOMIND_Orders_State::drop();

		$suppress = $wpdb->suppress_errors( true );
		$response = $this->live( array( $product->get_id() ) );
		$wpdb->suppress_errors( $suppress );

		SAMOMIND_Orders_State::install();
		$this->assertSame( 401, $response->get_status(), 'Fail closed.' );
	}

	public function test_a_catalog_nonce_and_an_order_nonce_never_collide() {
		$product = $this->make_simple();
		$nonce   = $this->nonce( 'shared' );

		$orders  = $this->call( 'ping', array(), array( 'nonce' => $nonce ) );
		$catalog = $this->live( array( $product->get_id() ), array( 'nonce' => $nonce ) );

		$this->assertSame( 200, $orders->get_status() );
		$this->assertSame( 200, $catalog->get_status(), 'The same string was spent for orders, and is still new for the catalog.' );
		$this->assertCount( 1, $this->state_rows( 'cnonce' ) );
		$this->assertCount( 1, $this->state_rows( 'nonce' ) );
		// And each is spent for its own endpoint.
		$this->assertSame( 401, $this->call( 'ping', array(), array( 'nonce' => $nonce ) )->get_status() );
		$this->assertSame( 401, $this->live( array( $product->get_id() ), array( 'nonce' => $nonce ) )->get_status() );
	}

	public function test_a_body_that_is_not_a_request_is_a_bad_request() {
		foreach ( array( '[]', '{"ids":"1"}', '{"request_id":"r"}', 'not json', '{"request_id":5,"ids":[]}' ) as $raw ) {
			$response = $this->live( array(), array( 'raw_body' => $raw ) );
			$this->assertSame( 400, $response->get_status(), $raw );
			$this->assertSame( 'bad_request', $response->get_data()['code'] );
		}
	}

	// ---- the answer is signed ---------------------------------------------------------------

	public function test_the_answer_carries_a_signature_that_verifies() {
		$product = $this->make_simple();
		$nonce   = $this->nonce( 'reply' );
		$rest    = new SAMOMIND_Catalog_Rest();
		$request = $this->live_signed( array( 'request_id' => 'r', 'ids' => array( (string) $product->get_id() ) ), array( 'nonce' => $nonce ) );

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

		$this->assertTrue( $served );
		$key = SAMOMIND_Catalog_Rest::derive_key( self::INGEST );
		$this->assertSame( SAMOMIND_Catalog_Rest::sign_response( $key, $nonce, 200, $raw ), $server->headers['X-SamoMind-Catalog-Signature'] );
		$this->assertSame( 1, preg_match( '/^v1=[0-9a-f]{64}$/', $server->headers['X-SamoMind-Catalog-Signature'] ) );
		$this->assertSame( $response->get_data(), json_decode( $raw, true ) );
	}

	public function test_a_refused_request_is_not_signed() {
		$rest     = new SAMOMIND_Catalog_Rest();
		$request  = $this->live_signed( array( 'request_id' => 'r', 'ids' => array() ), array( 'signature' => 'v1=' . str_repeat( '0', 64 ) ) );
		$response = $rest->handle( $request );
		$server   = new class() {
			public $headers = array();
			public function send_header( $key, $value ) {
				$this->headers[ $key ] = $value;
			}
		};

		$served = $rest->serve_signed( false, $response, $request, $server );

		$this->assertFalse( $served );
		$this->assertSame( array(), $server->headers );
	}

	public function test_the_orders_filter_does_not_sign_the_catalog_route_and_the_catalog_one_ignores_orders() {
		$orders  = new SAMOMIND_Orders_Rest( SAMOMIND()->orders );
		$rest    = new SAMOMIND_Catalog_Rest();
		$request = $this->live_signed( array( 'request_id' => 'r', 'ids' => array() ) );
		$response = $rest->handle( $request );
		$server   = new class() {
			public $headers = array();
			public function send_header( $key, $value ) {
				$this->headers[ $key ] = $value;
			}
		};

		$this->assertFalse( $orders->serve_signed( false, $response, $request, $server ), 'The orders filter leaves the route alone.' );
		$this->assertSame( array(), $server->headers );

		$ping = $this->signed( 'ping' );
		$this->assertFalse( $rest->serve_signed( false, new WP_REST_Response( array(), 200 ), $ping, $server ), 'And the catalog filter leaves the orders routes alone.' );
	}

	public function test_the_route_is_registered_and_dispatches_through_the_rest_server() {
		$product = $this->make_simple();
		$request = $this->live_signed( array( 'request_id' => 'r', 'ids' => array( (string) $product->get_id() ) ) );

		$response = rest_ensure_response( rest_get_server()->dispatch( $request ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['items'][0]['found'] );
		$headers = ( new SAMOMIND_Catalog_Rest() )->add_private_headers( $response, rest_get_server(), $request )->get_headers();
		$this->assertSame( 'no-store, private', $headers['Cache-Control'] );
	}

	public function test_a_get_request_is_not_a_route() {
		$request  = new WP_REST_Request( 'GET', '/samomind/v1/catalog/live' );
		$response = rest_ensure_response( rest_get_server()->dispatch( $request ) );

		$this->assertSame( 404, $response->get_status() );
	}

	// ---- speed -------------------------------------------------------------------------

	public function test_ten_ids_cost_about_one_query_per_variant() {
		$ids = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$product = $this->make_variable( array( 'Size' => array( 'S', 'M', 'L', 'XL' ) ), array( 'name' => 'Tee ' . $i ), 20 );
			$this->set_tpt_tiers( $product->get_id(), array( 10 => '900', 50 => '800' ) );
			$ids[] = $product->get_id();
		}
		// A first run warms the caches a real host has; the second is what a request to a running site costs.
		$this->live( $ids );
		wp_cache_flush();

		global $wpdb;
		$queries_before = $wpdb->num_queries;
		$response       = $this->live( $ids );
		$queries        = $wpdb->num_queries - $queries_before;

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 10, $response->get_data()['items'] );
		$this->assertCount( 20, $response->get_data()['items'][0]['variants'] );
		// Measured: 395 queries (about one per variant). A time limit depends on the machine, so the test counts queries,
		// which are the same on every machine, and fails when the cost per variant grows past two queries.
		$this->assertLessThanOrEqual( 2 * 200 + 10 * 20, $queries, 'The live check should cost about one query per variant.' );
	}

	public function test_ten_ids_with_a_hundred_variants_each_cost_about_one_query_per_variant() {
		$ids = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$product = $this->make_variable( array( 'Size' => array( 'S', 'M', 'L', 'XL' ) ), array( 'name' => 'Big tee ' . $i ), 100 );
			$ids[]   = $product->get_id();
		}
		$this->live( $ids );
		wp_cache_flush();

		global $wpdb;
		$queries_before = $wpdb->num_queries;
		$response       = $this->live( $ids );
		$queries        = $wpdb->num_queries - $queries_before;

		$this->assertCount( 100, $response->get_data()['items'][9]['variants'] );
		// Measured: 1,195 queries (about one per variant); the worst case grows with the variants, not faster.
		$this->assertLessThanOrEqual( 2 * 1000 + 10 * 20, $queries, 'The live check should cost about one query per variant.' );
	}
}
