<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Cart
 *
 * Add to cart in the chat (docs/CATALOG_CONTRACT.md, "cart v1"): what the shop
 * tells Samomind about its cart and checkout, so a customer who presses Add to
 * cart in the chat gets the product in their own cart on this site.
 *
 * `capabilities.cart` is sent with connect and check-in only after a response
 * listed "cart_v1" in `accepts`. WooCommerce not active: it is left out.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Cart
 * @since       0.5.0
 */
class SAMOMIND_Cart {

	/**
	 * The word in `accepts` that allows the cart capability.
	 *
	 * @var string
	 */
	const ACCEPTS = 'cart_v1';

	/**
	 * Reasons add to cart is not available, in the order they are checked.
	 *
	 * @var string[]
	 */
	const REASONS = array( 'store_api_missing', 'no_cart_page', 'no_checkout_page', 'not_https', 'other_host' );

	/**
	 * The most characters of an address Samomind takes.
	 *
	 * @var int
	 */
	const MAX_URL = 500;

	/**
	 * WooCommerce's own class for the Store API route that adds an item to the
	 * cart. It is autoloaded, so its presence says this WooCommerce has the
	 * route, in every kind of request.
	 *
	 * @var string
	 */
	const ADD_ITEM_CLASS = 'Automattic\\WooCommerce\\StoreApi\\Routes\\V1\\CartAddItem';

	/**
	 * The route as WooCommerce names it when it asks whether the Store API is
	 * allowed to load.
	 *
	 * @var string
	 */
	const ADD_ITEM_ROUTE = 'wc/store/v1/cart/add-item';

	/**
	 * Whether Samomind said it takes the cart capability.
	 *
	 * @return  bool
	 */
	public function is_accepted() {
		return SAMOMIND()->details->get_state()['cart'];
	}

	/**
	 * Add `capabilities.cart` to a connect or check-in body, only while it is
	 * accepted and WooCommerce is active.
	 *
	 * @param   array $payload  Request body.
	 * @return  array
	 */
	public function augment_request( array $payload ) {
		if ( ! $this->is_accepted() ) {
			return $payload;
		}
		$cart = $this->capability();
		if ( null === $cart ) {
			return $payload;
		}
		if ( ! isset( $payload['capabilities'] ) || ! is_array( $payload['capabilities'] ) ) {
			$payload['capabilities'] = array();
		}
		$payload['capabilities']['cart'] = $cart;
		return $payload;
	}

	/**
	 * Whether a request body carries the cart capability.
	 *
	 * @param   array $payload  Request body.
	 * @return  bool
	 */
	public static function carries_cart( array $payload ) {
		return isset( $payload['capabilities'] ) && is_array( $payload['capabilities'] ) && isset( $payload['capabilities']['cart'] );
	}

	/**
	 * The body without the cart capability.
	 *
	 * @param   array $payload  Request body.
	 * @return  array
	 */
	public static function without_cart( array $payload ) {
		if ( isset( $payload['capabilities'] ) && is_array( $payload['capabilities'] ) ) {
			unset( $payload['capabilities']['cart'] );
			if ( empty( $payload['capabilities'] ) ) {
				unset( $payload['capabilities'] );
			}
		}
		return $payload;
	}

	/**
	 * What the shop can say about its cart now.
	 *
	 * @return  array|null  The capability, or null when WooCommerce is not active.
	 */
	public function capability() {
		return self::evaluate( $this->facts() );
	}

	/**
	 * Read what the shop has, with no request to any address.
	 *
	 * @return  array  See evaluate().
	 */
	public function facts() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_cart_url' ) ) {
			return array( 'woocommerce' => false );
		}
		$page = function ( $name ) {
			$id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( $name ) : 0;
			return $id > 0 && 'publish' === get_post_status( $id );
		};
		return array(
			'woocommerce'   => true,
			'store_api'     => $this->store_api_is_available(),
			'cart_page'     => $page( 'cart' ),
			'checkout_page' => $page( 'checkout' ),
			'site_url'      => (string) SAMOMIND()->helpers->get_site_url(),
			'cart_url'      => (string) wc_get_cart_url(),
			'checkout_url'  => (string) wc_get_checkout_url(),
			'store_api_url' => (string) rest_url( 'wc/store/v1/' ),
		);
	}

	/**
	 * Whether this shop has the Store API route that adds an item, the same
	 * answer in an admin page, in WP-Cron, in WP-CLI and in a REST request.
	 *
	 * WooCommerce only registers its Store API routes in some requests (not on
	 * admin pages), so the REST server's route list is no use here. Instead:
	 * the route's own class must exist (this WooCommerce has the route), and
	 * WooCommerce's own switch, the filter behind wc_rest_should_load_namespace(),
	 * must not say the "wc/store" namespace is off. No request is made and no
	 * route is registered.
	 *
	 * @return  bool
	 */
	protected function store_api_is_available() {
		if ( ! class_exists( self::ADD_ITEM_CLASS ) ) {
			return false;
		}
		return ! function_exists( 'wc_rest_should_load_namespace' ) || wc_rest_should_load_namespace( 'wc/store', self::ADD_ITEM_ROUTE );
	}

	/**
	 * The capability for a set of facts. Pure, so every condition can be tested.
	 *
	 * @param   array $facts  woocommerce, store_api, cart_page, checkout_page, site_url, cart_url, checkout_url, store_api_url.
	 * @return  array|null  Null when WooCommerce is not active.
	 */
	public static function evaluate( array $facts ) {
		if ( empty( $facts['woocommerce'] ) ) {
			return null;
		}
		$host = self::host( isset( $facts['site_url'] ) ? $facts['site_url'] : '' );
		$cart = array(
			'api'         => 1,
			'platform'    => 'woocommerce',
			'add_to_cart' => false,
		);

		$urls    = array();
		$all_ok  = true;
		$secure  = true;
		$same    = true;
		$sources = array(
			'cart_url'      => isset( $facts['cart_url'] ) ? $facts['cart_url'] : '',
			'checkout_url'  => isset( $facts['checkout_url'] ) ? $facts['checkout_url'] : '',
			'store_api_url' => isset( $facts['store_api_url'] ) ? $facts['store_api_url'] : '',
		);
		foreach ( $sources as $name => $url ) {
			$url = (string) $url;
			if ( 0 !== strpos( $url, 'https://' ) ) {
				$secure = false;
				$all_ok = false;
				continue;
			}
			if ( '' === $host || self::host( $url ) !== $host ) {
				$same   = false;
				$all_ok = false;
				continue;
			}
			if ( strlen( $url ) > self::MAX_URL || ( 'store_api_url' === $name && '/wc/store/v1/' !== substr( $url, -13 ) ) ) {
				$all_ok = false;
				continue;
			}
			$urls[ $name ] = $url;
		}

		$reason = '';
		if ( empty( $facts['store_api'] ) ) {
			$reason = 'store_api_missing';
		} elseif ( empty( $facts['cart_page'] ) ) {
			$reason = 'no_cart_page';
		} elseif ( empty( $facts['checkout_page'] ) ) {
			$reason = 'no_checkout_page';
		} elseif ( ! $secure ) {
			$reason = 'not_https';
		} elseif ( ! $same || ! $all_ok ) {
			$reason = 'other_host';
		}

		if ( '' === $reason ) {
			$cart['add_to_cart'] = true;
		} else {
			$cart['reason'] = $reason;
		}
		return array_merge( $cart, $urls );
	}

	/**
	 * The host of an address without a leading "www.", lower case.
	 *
	 * @param   string $url  Address.
	 * @return  string  Empty when there is none.
	 */
	private static function host( $url ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		return is_string( $host ) ? (string) preg_replace( '/^www\./', '', strtolower( $host ) ) : '';
	}

	/**
	 * A plain sentence for the Status screen: ready, or why not. Empty when
	 * the capability is not accepted or WooCommerce is off.
	 *
	 * @return  string
	 */
	public function status_line() {
		if ( ! $this->is_accepted() ) {
			return '';
		}
		$cart = $this->capability();
		if ( null === $cart ) {
			return '';
		}
		if ( ! empty( $cart['add_to_cart'] ) ) {
			return __( 'Add to cart in the chat: ready.', 'samomind-ai-assistant' );
		}
		$words  = array(
			'store_api_missing' => __( 'The WooCommerce Store API is not available on this site.', 'samomind-ai-assistant' ),
			'no_cart_page'      => __( 'Set a cart page in WooCommerce > Settings > Advanced.', 'samomind-ai-assistant' ),
			'no_checkout_page'  => __( 'Set a checkout page in WooCommerce > Settings > Advanced.', 'samomind-ai-assistant' ),
			'not_https'         => __( 'Your site must use https.', 'samomind-ai-assistant' ),
			'other_host'        => __( 'Your cart or checkout page is on another site address.', 'samomind-ai-assistant' ),
		);
		$reason = isset( $cart['reason'] ) && isset( $words[ $cart['reason'] ] ) ? $words[ $cart['reason'] ] : '';
		return trim(
			sprintf(
				/* translators: %s: the reason in words */
				__( 'Add to cart in the chat: not available. %s', 'samomind-ai-assistant' ),
				$reason
			)
		);
	}
}
