<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Catalog
 *
 * The catalog fields of plugin 0.4.2 (docs/CATALOG_CONTRACT.md): what Samomind
 * advertised, what is added to requests while it is advertised, and the
 * fall back when a request carrying them is refused (A4 and A5).
 *
 * Nothing here is sent until a connect or check-in response advertised
 * catalog api "1". Without that, every request is what 0.4.1 sends.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Catalog
 * @since       0.4.2
 */
class SAMOMIND_Catalog {

	/**
	 * Option holding what Samomind advertised. Not autoloaded: it is read by
	 * the worker and the check-in, not by every page.
	 *
	 * @var string
	 */
	const OPTION = 'samomind_catalog';

	/**
	 * Option set when a refusal made the plugin withdraw the catalog fields.
	 *
	 * @var string
	 */
	const WITHDRAWN_OPTION = 'samomind_catalog_withdrawn';

	/**
	 * The catalog API version this plugin speaks.
	 *
	 * @var string
	 */
	const API = '1';

	/**
	 * The most a catalog object may weigh once encoded (contract 5.4).
	 *
	 * @var int
	 */
	const MAX_BYTES = 262144;

	/**
	 * Values of the pricing_plugin capability.
	 *
	 * @var string[]
	 */
	const PRICING_PLUGINS = array( 'tiered_pricing_table', 'wpc_price_by_quantity', 'none', 'other' );

	/**
	 * Values of symbol_pos (contract 5.3).
	 *
	 * @var string[]
	 */
	const SYMBOL_POSITIONS = array( 'left', 'right', 'left_space', 'right_space' );

	/**
	 * What was advertised, with defaults.
	 *
	 * @since   0.4.2
	 * @return  array  Keys api (bool), paths (bool, category_paths offered), resend (bool), resend_state (none, pending, running, done).
	 */
	public function get_state() {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'api'          => ! empty( $state['api'] ),
			'paths'        => ! empty( $state['paths'] ),
			'resend'       => ! empty( $state['resend'] ),
			'resend_state' => isset( $state['resend_state'] ) && in_array( $state['resend_state'], array( 'pending', 'running', 'done' ), true ) ? $state['resend_state'] : 'none',
		);
	}

	/**
	 * Save the state, or remove the option when nothing is advertised.
	 *
	 * @since   0.4.2
	 * @param   array $state  Output of get_state(), changed.
	 * @return  void
	 */
	private function save_state( array $state ) {
		if ( empty( $state['api'] ) ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Stop sending category paths: a request that carried them was refused.
	 *
	 * @since   0.5.0
	 * @return  void
	 */
	public function drop_paths() {
		$state = $this->get_state();
		if ( $state['paths'] ) {
			$state['paths'] = false;
			$this->save_state( $state );
		}
	}

	/**
	 * Whether Samomind advertised catalog api "1" and the shop can build the
	 * catalog: WooCommerce is active and the site address is https (a
	 * product address and image that are not https are refused).
	 *
	 * @since   0.4.2
	 * @return  bool
	 */
	public function is_active() {
		if ( ! $this->get_state()['api'] ) {
			return false;
		}
		return $this->can_build();
	}

	/**
	 * Whether this shop can build the catalog part at all.
	 *
	 * @since   0.4.2
	 * @return  bool
	 */
	public function can_build() {
		return function_exists( 'wc_get_product' ) && 0 === strpos( (string) home_url(), 'https://' );
	}

	/**
	 * Forget everything that was advertised (a disconnect, a reconnect, or a
	 * refusal of the catalog fields).
	 *
	 * @since   0.4.2
	 * @return  void
	 */
	public function forget() {
		delete_option( self::OPTION );
	}

	/**
	 * Read the advertisement from a connect or check-in response, and drop
	 * it when the response no longer carries one. Only a real response is
	 * read: a failed request says nothing about what is advertised.
	 *
	 * @since   0.4.2
	 * @param   mixed $result  Decoded response.
	 * @return  void
	 */
	public function read_advertisement( $result ) {
		$before = $this->get_state();
		$offer  = is_array( $result ) && isset( $result['catalog'] ) && is_array( $result['catalog'] ) ? $result['catalog'] : array();
		$api    = isset( $offer['api'] ) ? array_map( 'strval', (array) $offer['api'] ) : array();

		if ( ! in_array( self::API, $api, true ) ) {
			if ( $before['api'] ) {
				$this->forget();
			}
			return;
		}

		$resend = isset( $offer['resend'] ) && true === $offer['resend'];
		$state  = $before;
		// The backend clears its resend flag once it has our resend_done; then a later flag means another resend.
		if ( ! $resend && 'done' === $state['resend_state'] ) {
			$state['resend_state'] = 'none';
		}
		if ( ! $resend && 'pending' === $state['resend_state'] ) {
			$state['resend_state'] = 'none';
		}
		if ( $resend && 'none' === $state['resend_state'] ) {
			$state['resend_state'] = 'pending';
		}
		// Offered again after a refusal: the products went out without it meanwhile.
		if ( '1' === (string) get_option( self::WITHDRAWN_OPTION, '' ) ) {
			delete_option( self::WITHDRAWN_OPTION );
			$state['resend_state'] = 'pending';
		}
		$state['api']    = true;
		$state['paths']  = in_array( 'category_paths', $api, true );
		$state['resend'] = $resend;
		if ( $state !== $before ) {
			$this->save_state( $state );
		}
		// The state table also holds the live check's nonces.
		SAMOMIND_Orders_State::maybe_install();
	}

	/**
	 * Add the catalog fields to a connect or check-in body, when advertised.
	 * Capabilities are merged beside the orders capability.
	 *
	 * @since   0.4.2
	 * @param   array $payload  Request body.
	 * @return  array
	 */
	public function augment_request( array $payload ) {
		if ( ! $this->is_active() ) {
			return $payload;
		}
		$shop = $this->shop_object();
		if ( null === $shop ) {
			return $payload;
		}
		$state = $this->get_state();
		$caps  = array(
			'api'            => 1,
			'live_check'     => true,
			'pricing_plugin' => SAMOMIND_Catalog_Tiers::detect(),
			'resend_done'    => 'done' === $state['resend_state'],
		);

		$payload['catalog_shop'] = $shop;
		if ( ! isset( $payload['capabilities'] ) || ! is_array( $payload['capabilities'] ) ) {
			$payload['capabilities'] = array();
		}
		$payload['capabilities']['catalog'] = $caps;
		return $payload;
	}

	/**
	 * Add catalog_shop to a /documents body, when advertised.
	 *
	 * @since   0.4.2
	 * @param   array $payload  Push body.
	 * @return  array
	 */
	public function augment_push( array $payload ) {
		if ( ! $this->is_active() ) {
			return $payload;
		}
		$shop = $this->shop_object();
		if ( null !== $shop ) {
			$payload['catalog_shop'] = $shop;
		}
		return $payload;
	}

	/**
	 * The shop's money format and tax display (contract 5.3).
	 *
	 * @since   0.4.2
	 * @return  array|null  Null when the shop cannot say (no WooCommerce).
	 */
	public function shop_object() {
		if ( ! function_exists( 'get_woocommerce_currency' ) || ! function_exists( 'wc_get_price_decimals' ) ) {
			return null;
		}

		$position = (string) get_option( 'woocommerce_currency_pos', 'left' );
		$symbol   = trim( html_entity_decode( wp_strip_all_tags( (string) get_woocommerce_currency_symbol() ), ENT_QUOTES, 'UTF-8' ) );

		$shop = array(
			'currency'     => (string) get_woocommerce_currency(),
			'price_format' => array(
				'decimals'     => (int) wc_get_price_decimals(),
				'decimal_sep'  => (string) wc_get_price_decimal_separator(),
				'thousand_sep' => (string) wc_get_price_thousand_separator(),
				'symbol'       => $symbol,
				'symbol_pos'   => in_array( $position, self::SYMBOL_POSITIONS, true ) ? $position : 'left',
			),
			'tax_display'  => $this->tax_display(),
		);

		$home = untrailingslashit( (string) home_url() );
		if ( 0 === strpos( $home, 'https://' ) ) {
			$shop['search_url_template'] = $home . '/?s={q}&post_type=product';
		}
		return $shop;
	}

	/**
	 * How the shop shows prices: incl or excl when taxes are on, otherwise
	 * unknown (a shop without tax has nothing to add or leave out).
	 *
	 * @since   0.4.2
	 * @return  string  incl, excl or unknown.
	 */
	private function tax_display() {
		if ( ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() ) {
			return 'unknown';
		}
		$mode = (string) get_option( 'woocommerce_tax_display_shop', 'excl' );
		return in_array( $mode, array( 'incl', 'excl' ), true ) ? $mode : 'unknown';
	}

	/**
	 * Whether a request body carries any catalog field.
	 *
	 * @since   0.4.2
	 * @param   array $payload  Request body.
	 * @return  bool
	 */
	public static function carries_catalog( array $payload ) {
		if ( isset( $payload['catalog_shop'] ) || isset( $payload['capabilities']['catalog'] ) ) {
			return true;
		}
		foreach ( isset( $payload['documents'] ) && is_array( $payload['documents'] ) ? $payload['documents'] : array() as $document ) {
			if ( is_array( $document ) && isset( $document['catalog'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The body without any catalog field: what 0.4.1 would have sent.
	 *
	 * @since   0.4.2
	 * @param   array $payload  Request body.
	 * @return  array
	 */
	public static function without_catalog( array $payload ) {
		unset( $payload['catalog_shop'] );
		if ( isset( $payload['capabilities'] ) && is_array( $payload['capabilities'] ) ) {
			unset( $payload['capabilities']['catalog'] );
			if ( empty( $payload['capabilities'] ) ) {
				unset( $payload['capabilities'] );
			}
		}
		if ( isset( $payload['documents'] ) && is_array( $payload['documents'] ) ) {
			foreach ( $payload['documents'] as $index => $document ) {
				if ( is_array( $document ) ) {
					unset( $payload['documents'][ $index ]['catalog'] );
				}
			}
		}
		return $payload;
	}

	/**
	 * Whether an error is the API refusing the body as invalid (A5): a 400
	 * or 422. Authentication, size and server errors are other cases.
	 *
	 * @since   0.4.2
	 * @param   WP_Error $error  Error from the client.
	 * @return  bool
	 */
	public static function is_validation_refusal( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) && in_array( (int) $data['status'], array( 400, 422 ), true );
	}

	/**
	 * Post a request and, when one that carries catalog fields is refused as
	 * invalid, forget the advertisement and send it once more without them
	 * (A5). Writes one log line that holds no data. The second request gets
	 * its own idempotency key, because its body is different.
	 *
	 * @since   0.4.2
	 * @param   SAMOMIND_Client $client           Client.
	 * @param   string          $endpoint         Endpoint.
	 * @param   array           $payload          Body.
	 * @param   string          $idempotency_key  Key.
	 * @return  array|WP_Error
	 */
	public function post( $client, $endpoint, array $payload, $idempotency_key ) {
		$result = $client->post( $endpoint, $payload, $idempotency_key );
		if ( ! self::is_validation_refusal( $result ) ) {
			return $result;
		}

		// The cart capability first (0.5.0): it is the newest field, so it is the first to go.
		if ( SAMOMIND_Cart::carries_cart( $payload ) ) {
			SAMOMIND()->details->withdraw_cart();
			SAMOMIND()->log->add( $endpoint, 0, 'cart_withdrawn' );
			$payload         = SAMOMIND_Cart::without_cart( $payload );
			$idempotency_key = SAMOMIND_Client::event_key( 'nocart', array( $idempotency_key ) );
			$result          = $client->post( $endpoint, $payload, $idempotency_key );
			if ( ! self::is_validation_refusal( $result ) ) {
				return $result;
			}
		}

		// Details, tabs and category paths next (0.5.0): they are the newest fields, so they are the first to go.
		if ( SAMOMIND_Details::carries_details( $payload ) ) {
			SAMOMIND()->details->withdraw();
			SAMOMIND()->log->add( $endpoint, 0, 'details_withdrawn' );
			$payload         = SAMOMIND_Details::without_details( $payload );
			$idempotency_key = SAMOMIND_Client::event_key( 'nodetails', array( $idempotency_key ) );
			$result          = $client->post( $endpoint, $payload, $idempotency_key );
			if ( ! self::is_validation_refusal( $result ) ) {
				return $result;
			}
		}
		if ( ! self::carries_catalog( $payload ) ) {
			return $result;
		}

		$this->forget();
		// When Samomind offers the catalog again, every product is sent again: the ones sent meanwhile had no catalog part.
		update_option( self::WITHDRAWN_OPTION, '1', false );
		SAMOMIND()->log->add( $endpoint, 0, 'catalog_withdrawn' );
		return $client->post( $endpoint, self::without_catalog( $payload ), SAMOMIND_Client::event_key( 'nocatalog', array( $idempotency_key ) ) );
	}

	/**
	 * Hooked to the catalog resend: a state change after a full sync ended.
	 * A run that began while the catalog was advertised counts as the resend.
	 *
	 * @since   0.4.2
	 * @param   bool $began_with_catalog  Whether the run started with the catalog advertised.
	 * @return  void
	 */
	public function note_full_sync_done( $began_with_catalog ) {
		$state = $this->get_state();
		if ( $began_with_catalog && $state['api'] && in_array( $state['resend_state'], array( 'pending', 'running' ), true ) ) {
			$state['resend_state'] = 'done';
			$this->save_state( $state );
		}
	}

	/**
	 * Whether the catalog resend is waiting for a run: asked for and not yet
	 * started, or, when retrying, started but not finished.
	 *
	 * @since   0.4.2
	 * @param   bool $retry  Whether a run that did not finish counts.
	 * @return  bool
	 */
	public function resend_wanted( $retry = false ) {
		$state = $this->get_state();
		if ( ! $state['api'] || ! $this->can_build() ) {
			return false;
		}
		return 'pending' === $state['resend_state'] || ( $retry && 'running' === $state['resend_state'] );
	}

	/**
	 * Mark the resend as running.
	 *
	 * @since   0.4.2
	 * @return  void
	 */
	public function mark_resend_running() {
		$state = $this->get_state();
		if ( $state['api'] ) {
			$state['resend_state'] = 'running';
			$this->save_state( $state );
		}
	}

	/**
	 * Run a callback as a logged-out visitor at the shop's base location, so
	 * no role price, wholesale price or customer price reaches Samomind
	 * whatever request the push runs in. The user and the filters are put
	 * back in all cases.
	 *
	 * @since   0.4.2
	 * @param   callable $callback  What to build.
	 * @return  mixed  What the callback returns.
	 */
	public static function as_guest( $callback ) {
		$previous = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		wp_set_current_user( 0 );
		add_filter( 'woocommerce_customer_taxable_address', array( __CLASS__, 'base_location' ), PHP_INT_MAX );
		add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false', PHP_INT_MAX );
		try {
			return call_user_func( $callback );
		} finally {
			remove_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false', PHP_INT_MAX );
			remove_filter( 'woocommerce_customer_taxable_address', array( __CLASS__, 'base_location' ), PHP_INT_MAX );
			wp_set_current_user( $previous );
		}
	}

	/**
	 * The shop's own address as the taxable address of a guest.
	 *
	 * @since   0.4.2
	 * @return  array  Country, state, postcode, city.
	 */
	public static function base_location() {
		$base = wc_get_base_location();
		return array(
			isset( $base['country'] ) ? $base['country'] : '',
			isset( $base['state'] ) ? $base['state'] : '',
			(string) get_option( 'woocommerce_store_postcode', '' ),
			(string) get_option( 'woocommerce_store_city', '' ),
		);
	}

	/**
	 * Whether a post meta key is one a quantity pricing plugin keeps its
	 * tiers in, so a change to it queues a push (contract 5.5 item 3).
	 *
	 * @since   0.4.2
	 * @param   string $meta_key  Meta key.
	 * @return  bool
	 */
	public function is_tier_meta_key( $meta_key ) {
		return SAMOMIND_Catalog_Tiers::is_meta_key( (string) $meta_key );
	}
}
