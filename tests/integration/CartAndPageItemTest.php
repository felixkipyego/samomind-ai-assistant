<?php
/**
 * Add to cart in the chat and the page item (0.5.0 fix-up), against real
 * WordPress and WooCommerce: what the shop reports, when it may be sent, the
 * way back after a refusal, and the id on the widget's script tag.
 *
 * @package SAMOMIND
 */

class CartAndPageItemTest extends SAMOMIND_Catalog_TestCase {

	/**
	 * The request address before a test, put back afterwards (other tests read it).
	 *
	 * @var string|null
	 */
	private $request_uri;

	protected function setUp(): void {
		parent::setUp();
		$this->request_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		SAMOMIND()->connection->forget();
		foreach ( $this->options() as $option ) {
			delete_option( $option );
		}
		// A shop with a cart page and a checkout page, as WooCommerce's setup makes them.
		$this->set_page( 'woocommerce_cart_page_id', $this->page( 'Cart' ) );
		$this->set_page( 'woocommerce_checkout_page_id', $this->page( 'Checkout' ) );
		$this->set_page( 'woocommerce_myaccount_page_id', $this->page( 'My account' ) );
	}

	protected function tearDown(): void {
		foreach ( $this->options() as $option ) {
			delete_option( $option );
		}
		remove_all_filters( 'woocommerce_get_cart_url' );
		remove_all_filters( 'woocommerce_get_checkout_url' );
		remove_all_filters( 'SAMOMIND/embed/page_item' );
		remove_all_filters( 'SAMOMIND/content/excluded_ids' );
		remove_all_filters( 'rest_endpoints' );
		remove_all_filters( 'wc_rest_should_load_namespace' );
		remove_filter( 'wp_doing_cron', '__return_true' );
		$this->restore_request_uri();
		$GLOBALS['wp_rest_server'] = null;
		foreach ( $this->saved as $name => $value ) {
			update_option( $name, $value );
		}
		$this->saved = array();
		$GLOBALS['wp_query']     = new WP_Query();
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		set_current_screen( 'front' );
		unset( $_GET['preview'] );
		parent::tearDown();
	}

	/**
	 * Page option values changed by a test.
	 *
	 * @var array
	 */
	private $saved = array();

	private function restore_request_uri() {
		if ( null === $this->request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->request_uri;
		}
	}

	private function options() {
		return array( SAMOMIND_Details::STATE_OPTION, SAMOMIND_Details::OPTION, SAMOMIND_Details_Discovery::OPTION, 'samomind_widget_enabled', 'samomind_site_key' );
	}

	private function accept( array $words = array( 'cart_v1' ) ) {
		SAMOMIND()->details->read_accepts( array( 'accepts' => $words ) );
	}

	private function set_page( $option, $value ) {
		if ( ! array_key_exists( $option, $this->saved ) ) {
			$this->saved[ $option ] = get_option( $option );
		}
		update_option( $option, $value );
	}

	private function recorded( $endpoint ) {
		$calls = $this->calls_to( $endpoint );
		return $calls ? $calls[ count( $calls ) - 1 ][1] : array();
	}

	// ---- what the shop reports ----------------------------------------------------------------

	public function test_a_shop_with_cart_and_checkout_pages_is_ready() {
		$cart = SAMOMIND()->cart->capability();
		$this->assertSame( 1, $cart['api'] );
		$this->assertSame( 'woocommerce', $cart['platform'] );
		$this->assertTrue( $cart['add_to_cart'], wp_json_encode( $cart ) );
		$this->assertArrayNotHasKey( 'reason', $cart );
		$this->assertSame( wc_get_cart_url(), $cart['cart_url'] );
		$this->assertSame( wc_get_checkout_url(), $cart['checkout_url'] );
		$this->assertSame( rest_url( 'wc/store/v1/' ), $cart['store_api_url'] );
		$this->assertStringStartsWith( 'https://shop.example/', $cart['cart_url'] );
	}

	public function test_a_missing_or_unpublished_cart_or_checkout_page_gives_its_reason() {
		$real_cart = get_option( 'woocommerce_cart_page_id' );
		update_option( 'woocommerce_cart_page_id', 0 );
		$this->assertSame( 'no_cart_page', SAMOMIND()->cart->capability()['reason'] );
		update_option( 'woocommerce_cart_page_id', $real_cart );

		$draft = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Draft cart' ) );
		$this->made( $draft );
		update_option( 'woocommerce_cart_page_id', $draft );
		$this->assertSame( 'no_cart_page', SAMOMIND()->cart->capability()['reason'], 'A draft page is not a cart page.' );
		update_option( 'woocommerce_cart_page_id', $real_cart );

		update_option( 'woocommerce_checkout_page_id', 0 );
		$cart = SAMOMIND()->cart->capability();
		$this->assertSame( 'no_checkout_page', $cart['reason'] );
		$this->assertFalse( $cart['add_to_cart'] );
	}

	public function test_a_shop_on_plain_http_gives_not_https() {
		remove_filter( 'pre_option_home', array( $this, 'https_home' ) );
		remove_filter( 'pre_option_siteurl', array( $this, 'https_home' ) );
		$cart = SAMOMIND()->cart->capability();
		add_filter( 'pre_option_home', array( $this, 'https_home' ) );
		add_filter( 'pre_option_siteurl', array( $this, 'https_home' ) );
		$this->assertSame( 'not_https', $cart['reason'] );
		$this->assertArrayNotHasKey( 'cart_url', $cart );
	}

	public function test_a_cart_page_on_another_address_gives_other_host() {
		add_filter(
			'woocommerce_get_cart_url',
			function () {
				return 'https://pay.other.example/cart/';
			}
		);
		$this->assertSame( 'other_host', SAMOMIND()->cart->capability()['reason'] );
	}

	/**
	 * Run a callback the way an admin page does: WooCommerce's Store API was
	 * never started, so its routes are never registered, and nothing here
	 * starts the REST server.
	 */
	private function as_if_store_api_never_started( callable $callback ) {
		global $wp_filter;
		$saved                     = isset( $wp_filter['rest_api_init'] ) ? $wp_filter['rest_api_init'] : null;
		$GLOBALS['wp_rest_server'] = null;
		unset( $wp_filter['rest_api_init'] );
		try {
			return $callback();
		} finally {
			if ( null !== $saved ) {
				$wp_filter['rest_api_init'] = $saved;
			}
			$GLOBALS['wp_rest_server'] = null;
		}
	}

	public function test_the_store_api_check_gives_the_same_answer_in_every_kind_of_request() {
		$contexts = array(
			'cli'   => function () {},
			'admin' => function () {
				set_current_screen( 'dashboard' );
			},
			'cron'  => function () {
				add_filter( 'wp_doing_cron', '__return_true' );
			},
			'rest'  => function () {
				$_SERVER['REQUEST_URI']                        = '/wp-json/wc/store/v1/cart';
				$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/cart';
			},
		);
		foreach ( $contexts as $name => $enter ) {
			call_user_func( $enter );
			$before = did_action( 'rest_api_init' );
			$cart   = $this->as_if_store_api_never_started(
				function () {
					return SAMOMIND()->cart->capability();
				}
			);
			$this->assertTrue( $cart['add_to_cart'], $name . ': ' . wp_json_encode( $cart ) );
			$this->assertSame( $before, did_action( 'rest_api_init' ), $name . ': the check does not start the REST server.' );
			remove_filter( 'wp_doing_cron', '__return_true' );
			unset( $GLOBALS['wp']->query_vars['rest_route'] );
			set_current_screen( 'front' );
		}
		$this->restore_request_uri();
	}

	public function test_regression_a_page_where_the_store_api_never_started_is_still_ready() {
		$routes = $this->as_if_store_api_never_started(
			function () {
				return rest_get_server()->get_routes( 'wc/store/v1' );
			}
		);
		$this->assertCount( 0, $routes, 'This is what an admin page sees: the route list is empty.' );

		$cart = $this->as_if_store_api_never_started(
			function () {
				return SAMOMIND()->cart->capability();
			}
		);
		$this->assertTrue( $cart['add_to_cart'], 'The old check read that empty list and said store_api_missing here.' );
		$this->assertArrayNotHasKey( 'reason', $cart );
	}

	public function test_a_shop_that_switches_the_store_api_off_gives_store_api_missing() {
		$off = function ( $should, $namespace ) {
			return 'wc/store/' === $namespace ? false : $should;
		};
		add_filter( 'wc_rest_should_load_namespace', $off, 10, 2 );
		$cart = SAMOMIND()->cart->capability();
		remove_filter( 'wc_rest_should_load_namespace', $off, 10 );
		$this->assertFalse( $cart['add_to_cart'] );
		$this->assertSame( 'store_api_missing', $cart['reason'] );
		$this->assertTrue( SAMOMIND()->cart->capability()['add_to_cart'], 'With the switch back, it is ready.' );
	}

	public function test_the_status_line_says_ready_or_why_not() {
		$this->assertSame( '', SAMOMIND()->cart->status_line(), 'Not accepted: no line.' );
		$this->accept();
		$this->assertSame( 'Add to cart in the chat: ready.', SAMOMIND()->cart->status_line() );
		update_option( 'woocommerce_cart_page_id', 0 );
		$this->assertSame( 'Add to cart in the chat: not available. Set a cart page in WooCommerce > Settings > Advanced.', SAMOMIND()->cart->status_line() );
	}

	// ---- the handshake -------------------------------------------------------------------------

	public function test_connect_and_checkin_carry_the_cart_only_after_cart_v1() {
		$this->assertIsArray( SAMOMIND()->connection->connect() );
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		foreach ( array( '/connect', '/checkin' ) as $endpoint ) {
			$body = $this->recorded( $endpoint );
			$this->assertArrayNotHasKey( 'cart', isset( $body['capabilities'] ) ? $body['capabilities'] : array(), $endpoint . ' without the word carries no cart.' );
		}

		$this->accept( array( 'details_v1' ) );
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$caps = $this->recorded( '/checkin' );
		$this->assertArrayNotHasKey( 'cart', isset( $caps['capabilities'] ) ? $caps['capabilities'] : array(), 'details_v1 does not allow the cart.' );

		$this->answers['/checkin'] = array(
			'status'                   => 'active',
			'checkin_interval_seconds' => 86400,
			'supported_api_versions'   => array( '1' ),
			'accepts'                  => array( 'details_v1', 'cart_v1' ),
		);
		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$this->assertArrayNotHasKey( 'cart', isset( $this->recorded( '/checkin' )['capabilities'] ) ? $this->recorded( '/checkin' )['capabilities'] : array(), 'The request that heard the word still does not carry it.' );

		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$caps = $this->recorded( '/checkin' )['capabilities'];
		$this->assertTrue( $caps['cart']['add_to_cart'] );
		$this->assertSame( 'woocommerce', $caps['cart']['platform'] );

		$this->assertIsArray( SAMOMIND()->connection->connect() );
		$this->assertArrayHasKey( 'cart', $this->recorded( '/connect' )['capabilities'] );
	}

	public function test_a_refusal_of_the_cart_drops_it_and_the_request_is_sent_again_without_it() {
		SAMOMIND()->connection->update_state( array( 'source_id' => self::SOURCE_ID ) );
		$this->accept();
		$this->answers['/checkin'] = function ( $body, $n ) {
			return 1 === $n ? array(
				'__status' => 422,
				'__body'   => array( 'detail' => array( 'code' => 'invalid', 'message' => 'no' ) ),
			) : array(
				'status'                   => 'active',
				'checkin_interval_seconds' => 86400,
				'supported_api_versions'   => array( '1' ),
			);
		};

		$this->assertIsArray( SAMOMIND()->connection->checkin( true ) );
		$calls = $this->calls_to( '/checkin' );
		$this->assertCount( 2, $calls );
		$this->assertArrayHasKey( 'cart', $calls[0][1]['capabilities'] );
		$this->assertArrayNotHasKey( 'cart', isset( $calls[1][1]['capabilities'] ) ? $calls[1][1]['capabilities'] : array() );
		$this->assertFalse( SAMOMIND()->cart->is_accepted() );
	}

	// ---- the page item -------------------------------------------------------------------------

	private function visit( array $query ) {
		$GLOBALS['wp_query']     = new WP_Query( $query );
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		$GLOBALS['post']         = $GLOBALS['wp_query']->post;
		return new SAMOMIND_Embed();
	}

	private function page( $title = 'About', array $args = array() ) {
		return $this->made( wp_insert_post( array_merge( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title ), $args ) ) );
	}

	public function test_a_single_item_of_a_synced_type_has_its_id() {
		$product = $this->make_simple( array( 'name' => 'Item page product' ) );
		$page    = $this->page();
		$post    = $this->made( wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'News' ) ) );

		$this->assertSame( (string) $product->get_id(), $this->visit( array( 'p' => $product->get_id(), 'post_type' => 'product' ) )->page_item() );
		$this->assertSame( (string) $page, $this->visit( array( 'page_id' => $page ) )->page_item() );
		$this->assertSame( (string) $post, $this->visit( array( 'p' => $post ) )->page_item() );
	}

	public function test_an_excluded_a_password_protected_and_a_hidden_item_have_none() {
		$excluded = $this->page( 'Excluded' );
		$locked   = $this->page( 'Locked', array( 'post_password' => 'secret' ) );
		$hidden   = $this->make_simple( array( 'name' => 'Hidden item' ) );
		$hidden->set_catalog_visibility( 'hidden' );
		$hidden->save();
		add_filter(
			'SAMOMIND/content/excluded_ids',
			function () use ( $excluded ) {
				return array( $excluded );
			}
		);

		$this->assertSame( '', $this->visit( array( 'page_id' => $excluded ) )->page_item() );
		$this->assertSame( '', $this->visit( array( 'page_id' => $locked ) )->page_item() );
		$this->assertSame( '', $this->visit( array( 'p' => $hidden->get_id(), 'post_type' => 'product' ) )->page_item() );
	}

	public function test_a_draft_seen_by_an_editor_has_none() {
		$editor = $this->make_user( 'administrator' );
		wp_set_current_user( $editor );
		$draft = $this->page( 'Draft page', array( 'post_status' => 'draft' ) );
		$_GET['preview'] = 'true';
		$embed           = $this->visit( array( 'page_id' => $draft, 'post_status' => 'any' ) );
		$this->assertSame( '', $embed->page_item() );
	}

	public function test_lists_search_cart_checkout_and_account_pages_have_none() {
		$this->make_simple( array( 'name' => 'Listed' ) );
		$this->assertSame( '', $this->visit( array( 'post_type' => 'product' ) )->page_item(), 'An archive.' );
		$this->assertSame( '', $this->visit( array( 's' => 'Listed' ) )->page_item(), 'Search.' );
		$this->assertSame( '', $this->visit( array( 'page_id' => wc_get_page_id( 'cart' ) ) )->page_item(), 'Cart.' );
		$this->assertSame( '', $this->visit( array( 'page_id' => wc_get_page_id( 'checkout' ) ) )->page_item(), 'Checkout.' );
		$this->assertSame( '', $this->visit( array( 'page_id' => wc_get_page_id( 'myaccount' ) ) )->page_item(), 'Account.' );
	}

	public function test_a_custom_type_has_an_id_only_when_it_is_synced() {
		register_post_type( 'samomind_book', array( 'public' => true, 'label' => 'Books' ) );
		$book = $this->made( wp_insert_post( array( 'post_type' => 'samomind_book', 'post_status' => 'publish', 'post_title' => 'A book' ) ) );

		$this->assertSame( '', $this->visit( array( 'p' => $book, 'post_type' => 'samomind_book' ) )->page_item(), 'Not synced.' );

		$synced = function ( $types ) {
			$types[] = 'samomind_book';
			return $types;
		};
		add_filter( 'SAMOMIND/content/post_types', $synced );
		$this->assertSame( (string) $book, $this->visit( array( 'p' => $book, 'post_type' => 'samomind_book' ) )->page_item() );
		remove_filter( 'SAMOMIND/content/post_types', $synced );
		unregister_post_type( 'samomind_book' );
	}

	public function test_a_developer_can_change_or_remove_the_id() {
		$page = $this->page();
		add_filter(
			'SAMOMIND/embed/page_item',
			function () {
				return '';
			}
		);
		$this->assertSame( '', $this->visit( array( 'page_id' => $page ) )->page_item() );
		remove_all_filters( 'SAMOMIND/embed/page_item' );
		add_filter(
			'SAMOMIND/embed/page_item',
			function () {
				return 'bad id with spaces';
			}
		);
		$this->assertSame( '', $this->visit( array( 'page_id' => $page ) )->page_item(), 'An id that does not fit is dropped.' );
	}

	public function test_the_id_is_added_to_the_widget_script_tag_beside_the_site_key() {
		update_option( 'samomind_widget_enabled', '1' );
		update_option( 'samomind_site_key', 'pk_live_' . str_repeat( 'a', 43 ) );
		$page  = $this->page();
		$embed = $this->visit( array( 'page_id' => $page ) );

		$attributes = $embed->add_widget_attributes( array( 'id' => 'samomind-widget-js' ) );
		$this->assertSame( (string) $page, $attributes['data-samomind-page-item'] );
		$this->assertArrayHasKey( 'data-site-key', $attributes );

		$embed      = $this->visit( array( 'post_type' => 'page' ) );
		$attributes = $embed->add_widget_attributes( array( 'id' => 'samomind-widget-js' ) );
		$this->assertArrayNotHasKey( 'data-samomind-page-item', $attributes );
		$this->assertArrayHasKey( 'data-site-key', $attributes );
	}
}
