<?php
/**
 * Add to cart in the chat: the capability a shop reports and when it may be
 * sent (docs/CATALOG_CONTRACT.md, "cart v1").
 *
 * @package SAMOMIND
 */

use Brain\Monkey\Functions;

/**
 * Cart that reads its facts from a script instead of WooCommerce.
 */
class SAMOMIND_Test_Cart extends SAMOMIND_Cart {

	public $scripted = array();

	public function facts() {
		return $this->scripted;
	}
}

/**
 * Cart that shows the Store API check as it is.
 */
class SAMOMIND_Open_Cart extends SAMOMIND_Cart {

	public function store_api_is_available() {
		return parent::store_api_is_available();
	}
}

class CartTest extends SAMOMIND_TestCase {

	/**
	 * @var array
	 */
	private $options = array();

	protected function setUp(): void {
		parent::setUp();
		$this->options = array( SAMOMIND_Orders_State::DB_OPTION => SAMOMIND_Orders_State::DB_VERSION );
		$options       = &$this->options;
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
		Functions\when( 'delete_option' )->alias(
			function ( $name ) use ( &$options ) {
				unset( $options[ $name ] );
				return true;
			}
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'home_url' )->justReturn( 'http://shop.example' );

		$cart                            = new SAMOMIND_Test_Cart();
		$cart->scripted                  = $this->good();
		$GLOBALS['samomind_test_plugin'] = (object) array(
			'details' => new SAMOMIND_Details(),
			'catalog' => new SAMOMIND_Catalog(),
			'cart'    => $cart,
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['samomind_test_plugin'] );
		parent::tearDown();
	}

	private function good( array $override = array() ) {
		return array_merge(
			array(
				'woocommerce'   => true,
				'store_api'     => true,
				'cart_page'     => true,
				'checkout_page' => true,
				'site_url'      => 'https://shop.example',
				'cart_url'      => 'https://shop.example/cart/',
				'checkout_url'  => 'https://shop.example/checkout/',
				'store_api_url' => 'https://shop.example/wp-json/wc/store/v1/',
			),
			$override
		);
	}

	private function cart() {
		return $GLOBALS['samomind_test_plugin']->cart;
	}

	public function test_a_ready_shop_reports_exactly_the_contract_example() {
		$this->assertSame(
			'{"api":1,"platform":"woocommerce","add_to_cart":true,"cart_url":"https://shop.example/cart/","checkout_url":"https://shop.example/checkout/","store_api_url":"https://shop.example/wp-json/wc/store/v1/"}',
			json_encode( SAMOMIND_Cart::evaluate( $this->good() ), JSON_UNESCAPED_SLASHES )
		);
	}

	public function test_a_shop_without_a_cart_page_reports_exactly_the_false_example() {
		$facts = $this->good( array( 'cart_page' => false, 'cart_url' => 'https://shop.example/' ) );
		$this->assertSame(
			'{"api":1,"platform":"woocommerce","add_to_cart":false,"reason":"no_cart_page","cart_url":"https://shop.example/","checkout_url":"https://shop.example/checkout/","store_api_url":"https://shop.example/wp-json/wc/store/v1/"}',
			json_encode( SAMOMIND_Cart::evaluate( $facts ), JSON_UNESCAPED_SLASHES )
		);
	}

	public function test_without_woocommerce_there_is_no_capability() {
		$this->assertNull( SAMOMIND_Cart::evaluate( array( 'woocommerce' => false ) ) );
	}

	/**
	 * @dataProvider reasons
	 */
	public function test_every_condition_gives_its_reason( array $override, $reason ) {
		$cart = SAMOMIND_Cart::evaluate( $this->good( $override ) );
		$this->assertFalse( $cart['add_to_cart'] );
		$this->assertSame( $reason, $cart['reason'] );
		$this->assertLessThanOrEqual( 64, strlen( $cart['reason'] ) );
		$this->assertSame( 1, $cart['api'] );
		$this->assertSame( 'woocommerce', $cart['platform'] );
	}

	public function reasons() {
		return array(
			'store api'          => array( array( 'store_api' => false ), 'store_api_missing' ),
			'no cart page'       => array( array( 'cart_page' => false ), 'no_cart_page' ),
			'no checkout page'   => array( array( 'checkout_page' => false ), 'no_checkout_page' ),
			'cart not https'     => array( array( 'cart_url' => 'http://shop.example/cart/' ), 'not_https' ),
			'checkout not https' => array( array( 'checkout_url' => 'http://shop.example/checkout/' ), 'not_https' ),
			'store api not https' => array( array( 'store_api_url' => 'http://shop.example/wp-json/wc/store/v1/' ), 'not_https' ),
			'cart other host'    => array( array( 'cart_url' => 'https://pay.other.example/cart/' ), 'other_host' ),
			'checkout other host' => array( array( 'checkout_url' => 'https://pay.other.example/checkout/' ), 'other_host' ),
			'store api elsewhere' => array( array( 'store_api_url' => 'https://api.other.example/wp-json/wc/store/v1/' ), 'other_host' ),
			'too long'           => array( array( 'cart_url' => 'https://shop.example/' . str_repeat( 'a', 500 ) ), 'other_host' ),
			'wrong api path'     => array( array( 'store_api_url' => 'https://shop.example/wp-json/wc/v3/' ), 'other_host' ),
		);
	}

	public function test_the_first_failing_condition_gives_the_reason() {
		$cart = SAMOMIND_Cart::evaluate( $this->good( array( 'store_api' => false, 'cart_page' => false, 'cart_url' => 'http://shop.example/cart/' ) ) );
		$this->assertSame( 'store_api_missing', $cart['reason'] );
		$cart = SAMOMIND_Cart::evaluate( $this->good( array( 'checkout_page' => false, 'cart_url' => 'http://shop.example/cart/' ) ) );
		$this->assertSame( 'no_checkout_page', $cart['reason'] );
	}

	public function test_a_www_difference_is_the_same_host() {
		$cart = SAMOMIND_Cart::evaluate( $this->good( array( 'site_url' => 'https://www.shop.example', 'cart_url' => 'https://shop.example/cart/' ) ) );
		$this->assertTrue( $cart['add_to_cart'] );
	}

	public function test_an_address_that_cannot_be_sent_is_left_out_of_the_report() {
		$cart = SAMOMIND_Cart::evaluate( $this->good( array( 'cart_url' => 'http://shop.example/cart/' ) ) );
		$this->assertArrayNotHasKey( 'cart_url', $cart );
		$this->assertArrayHasKey( 'checkout_url', $cart );
	}

	// ---- the handshake ---------------------------------------------------------------------

	public function test_nothing_is_sent_until_samomind_says_cart_v1() {
		$body = array( 'source_id' => 's', 'capabilities' => array( 'orders' => array( 'enabled' => false ) ) );
		$this->assertSame( $body, $this->cart()->augment_request( $body ) );

		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->assertSame( $body, $this->cart()->augment_request( $body ), 'details_v1 alone does not allow the cart.' );

		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'details_v1', 'cart_v1' ) ) );
		$sent = $this->cart()->augment_request( $body );
		$this->assertSame( array( 'orders', 'cart' ), array_keys( $sent['capabilities'] ) );
		$this->assertTrue( $sent['capabilities']['cart']['add_to_cart'] );
	}

	public function test_cart_alone_is_allowed_without_details() {
		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'cart_v1' ) ) );
		$sent = $this->cart()->augment_request( array( 'source_id' => 's' ) );
		$this->assertSame( array( 'cart' ), array_keys( $sent['capabilities'] ) );
		$this->assertFalse( SAMOMIND()->details->is_accepted() );
	}

	public function test_a_later_response_without_the_word_stops_it() {
		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'cart_v1' ) ) );
		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->assertSame( array( 'source_id' => 's' ), $this->cart()->augment_request( array( 'source_id' => 's' ) ) );
	}

	public function test_a_failed_request_changes_nothing() {
		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'cart_v1' ) ) );
		SAMOMIND()->details->read_accepts( new WP_Error( 'x', 'down' ) );
		$this->assertTrue( $this->cart()->is_accepted() );
	}

	public function test_without_woocommerce_the_cart_key_is_left_out_even_when_accepted() {
		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'cart_v1' ) ) );
		$this->cart()->scripted = array( 'woocommerce' => false );
		$this->assertSame( array( 'source_id' => 's' ), $this->cart()->augment_request( array( 'source_id' => 's' ) ) );
		$this->assertSame( '', $this->cart()->status_line() );
	}

	public function test_a_refusal_stops_the_cart_until_it_is_offered_again() {
		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'cart_v1', 'details_v1' ) ) );
		SAMOMIND()->details->withdraw_cart();
		$this->assertFalse( $this->cart()->is_accepted() );
		$this->assertTrue( SAMOMIND()->details->is_accepted(), 'Details are not touched.' );
		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'cart_v1', 'details_v1' ) ) );
		$this->assertTrue( $this->cart()->is_accepted() );
	}

	public function test_a_body_with_the_cart_is_found_and_the_cart_taken_out() {
		$body = array( 'source_id' => 's', 'capabilities' => array( 'orders' => array( 'enabled' => true ), 'cart' => array( 'api' => 1 ) ) );
		$this->assertTrue( SAMOMIND_Cart::carries_cart( $body ) );
		$plain = SAMOMIND_Cart::without_cart( $body );
		$this->assertFalse( SAMOMIND_Cart::carries_cart( $plain ) );
		$this->assertSame( array( 'orders' ), array_keys( $plain['capabilities'] ) );
		$this->assertArrayNotHasKey( 'capabilities', SAMOMIND_Cart::without_cart( array( 'capabilities' => array( 'cart' => array() ) ) ) );
		$this->assertFalse( SAMOMIND_Cart::carries_cart( array( 'source_id' => 's' ) ) );
	}

	// ---- the Status line -------------------------------------------------------------------

	public function test_the_status_line_is_empty_until_accepted() {
		$this->assertSame( '', $this->cart()->status_line() );
	}

	public function test_the_status_line_says_ready_or_why_not() {
		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'cart_v1' ) ) );
		$this->assertSame( 'Add to cart in the chat: ready.', $this->cart()->status_line() );
		$words = array(
			'store_api_missing' => array( array( 'store_api' => false ), 'The WooCommerce Store API is not available on this site.' ),
			'no_cart_page'      => array( array( 'cart_page' => false ), 'Set a cart page in WooCommerce > Settings > Advanced.' ),
			'no_checkout_page'  => array( array( 'checkout_page' => false ), 'Set a checkout page in WooCommerce > Settings > Advanced.' ),
			'not_https'         => array( array( 'cart_url' => 'http://shop.example/cart/' ), 'Your site must use https.' ),
			'other_host'        => array( array( 'cart_url' => 'https://elsewhere.example/cart/' ), 'Your cart or checkout page is on another site address.' ),
		);
		foreach ( $words as $reason => $case ) {
			$this->cart()->scripted = $this->good( $case[0] );
			$this->assertSame( 'Add to cart in the chat: not available. ' . $case[1], $this->cart()->status_line(), $reason );
		}
	}
	/**
	 * A WooCommerce that has the route but not wc_rest_should_load_namespace() (older ones load every
	 * namespace) counts as loading it. Separate process: the function must not exist.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_woocommerce_without_the_namespace_function_counts_as_loading_the_store_api() {
		eval( 'namespace Automattic\\WooCommerce\\StoreApi\\Routes\\V1; class CartAddItem {}' );
		$this->assertFalse( function_exists( 'wc_rest_should_load_namespace' ) );

		$this->assertTrue( ( new SAMOMIND_Open_Cart() )->store_api_is_available() );
	}

	public function test_a_woocommerce_without_the_add_item_route_has_no_store_api_for_it() {
		$this->assertFalse( ( new SAMOMIND_Open_Cart() )->store_api_is_available() );
	}
}
