<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Catalog_Rest
 *
 * The live check (docs/CATALOG_CONTRACT.md 5.7): Samomind asks the shop for
 * the current public data of up to ten products. The request is signed with a
 * key derived from the ingest secret, the answer is signed back, and the
 * signature is checked in the handler (WordPress has no user for it). It is
 * built like the order endpoints and answers a bad or missing signature
 * exactly as they do.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Catalog_Rest
 * @since       0.4.2
 */
class SAMOMIND_Catalog_Rest {

	const REST_NAMESPACE = 'samomind/v1';
	const ROUTE          = '/samomind/v1/catalog/live';

	/**
	 * Label of the signed request message. Its own, so a catalog signature
	 * is never valid for the order endpoints or for ingest.
	 *
	 * @var string
	 */
	const REQUEST_LABEL = 'samomind-catalog-v1';

	/**
	 * Label of the signed response message.
	 *
	 * @var string
	 */
	const RESPONSE_LABEL = 'samomind-catalog-v1-response';

	/**
	 * Label the live-check key is derived with.
	 *
	 * @var string
	 */
	const KEY_LABEL = 'samomind-catalog-live-v1';

	/**
	 * Accepted clock difference in seconds, either way.
	 *
	 * @var int
	 */
	const WINDOW = 120;

	/**
	 * Seconds a nonce is remembered: twice the window.
	 *
	 * @var int
	 */
	const NONCE_TTL = 300;

	/**
	 * Kind of the nonce rows. Different from the order endpoints' kind, so
	 * the two never collide in the shared table.
	 *
	 * @var string
	 */
	const NONCE_KIND = 'cnonce';

	/**
	 * The most products one request may ask for.
	 *
	 * @var int
	 */
	const MAX_IDS = 10;

	/**
	 * Nonce of the request being answered, so the answer can be signed.
	 *
	 * @var string|null
	 */
	private $reply_nonce = null;

	/**
	 * Register the hooks.
	 *
	 * @since   0.4.2
	 * @return  void
	 */
	public function register_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'add_private_headers' ), 10, 3 );
		add_filter( 'rest_pre_serve_request', array( $this, 'drop_cors_handler' ), 5, 3 );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_signed' ), 20, 4 );
		add_filter( 'rocket_cache_reject_uri', array( $this, 'exclude_from_rocket' ) );
	}

	/**
	 * Register the route. The signature is checked in the handler.
	 *
	 * @since   0.4.2
	 * @return  void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/catalog/live',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true', // The signature is checked in handle().
			)
		);
	}

	/**
	 * Whether a request belongs to the live check.
	 *
	 * @since   0.4.2
	 * @param   WP_REST_Request $request  Request.
	 * @return  bool
	 */
	private static function is_catalog_route( $request ) {
		return self::ROUTE === (string) $request->get_route();
	}

	/**
	 * Keep every answer out of shared caches.
	 *
	 * @since   0.4.2
	 * @param   WP_HTTP_Response $result   Response.
	 * @param   WP_REST_Server   $server   Server.
	 * @param   WP_REST_Request  $request  Request.
	 * @return  WP_HTTP_Response
	 */
	public function add_private_headers( $result, $server, $request ) {
		if ( self::is_catalog_route( $request ) ) {
			$result->header( 'Cache-Control', 'no-store, private' );
		}
		return $result;
	}

	/**
	 * Add the path to WP Rocket's list of pages never cached.
	 *
	 * @since   0.4.2
	 * @param   array $uris  Paths, as regular expressions.
	 * @return  array
	 */
	public function exclude_from_rocket( $uris ) {
		$uris   = is_array( $uris ) ? $uris : array();
		$uris[] = '/wp-json/samomind/v1/catalog/(.*)';
		return $uris;
	}

	/**
	 * Answers carry no cross-origin headers: core's handler would let any
	 * origin read them. For this route it is taken off before it runs.
	 *
	 * @since   0.4.2
	 * @param   bool             $served   Whether another filter served it.
	 * @param   WP_HTTP_Response $result   Response.
	 * @param   WP_REST_Request  $request  Request.
	 * @return  bool
	 */
	public function drop_cors_handler( $served, $result, $request ) {
		if ( self::is_catalog_route( $request ) ) {
			remove_filter( 'rest_pre_serve_request', 'rest_send_cors_headers' );
		}
		return $served;
	}

	/**
	 * Send the answer to a signed request ourselves, so the signature covers
	 * the exact bytes (the same as the order endpoints do for their route).
	 *
	 * @since   0.4.2
	 * @param   bool             $served   Whether another filter served it.
	 * @param   WP_HTTP_Response $result   Response.
	 * @param   WP_REST_Request  $request  Request.
	 * @param   WP_REST_Server   $server   Server.
	 * @return  bool
	 */
	public function serve_signed( $served, $result, $request, $server ) {
		if ( $served || ! self::is_catalog_route( $request ) || null === $this->reply_nonce ) {
			return $served;
		}

		$status = (int) $result->get_status();
		$body   = (string) wp_json_encode( $result->get_data() );
		$server->send_header( 'X-SamoMind-Catalog-Signature', self::sign_response( self::derive_key( $this->secret() ), $this->reply_nonce, $status, $body ) );
		$this->reply_nonce = null;

		// This echo is a JSON body made by wp_json_encode() above, signed as it is.
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		return true;
	}

	/**
	 * The ingest secret the live-check key comes from. Empty when the site is
	 * not connected.
	 *
	 * @since   0.4.2
	 * @return  string
	 */
	private function secret() {
		return SAMOMIND()->connection->is_connected() ? (string) SAMOMIND()->helpers->get_secret() : '';
	}

	/**
	 * The live-check key: HMAC-SHA256 of the label, keyed with the ingest
	 * secret (docs/CATALOG_CONTRACT.md A2). It is the raw 32 bytes. Nothing
	 * is pasted anywhere: Samomind holds the ingest secret and derives the
	 * same key.
	 *
	 * @since   0.4.2
	 * @param   string $ingest_secret  The ingest secret.
	 * @return  string  Raw key bytes, or an empty string without a secret.
	 */
	public static function derive_key( $ingest_secret ) {
		return '' === $ingest_secret ? '' : hash_hmac( 'sha256', self::KEY_LABEL, $ingest_secret, true );
	}

	/**
	 * The key id: "smck_" and the first 12 hex characters of the SHA-256 of
	 * the key.
	 *
	 * @since   0.4.2
	 * @param   string $key  Output of derive_key().
	 * @return  string
	 */
	public static function key_id( $key ) {
		return 'smck_' . substr( hash( 'sha256', $key ), 0, 12 );
	}

	/**
	 * The message that is signed.
	 *
	 * @since   0.4.2
	 * @param   string $timestamp  Unix seconds, as sent.
	 * @param   string $key_id     Key id, as sent.
	 * @param   string $nonce      Nonce, as sent.
	 * @param   string $path       The shop's own path.
	 * @param   string $body       Raw body bytes.
	 * @return  string
	 */
	public static function canonical( $timestamp, $key_id, $nonce, $path, $body ) {
		return self::REQUEST_LABEL . "\n" . $timestamp . "\n" . $key_id . "\n" . $nonce . "\nPOST " . $path . "\n" . $body;
	}

	/**
	 * "v1=" and the hex HMAC-SHA256 of a message.
	 *
	 * @since   0.4.2
	 * @param   string $key      The live-check key.
	 * @param   string $message  Message to sign.
	 * @return  string
	 */
	public static function sign( $key, $message ) {
		return 'v1=' . hash_hmac( 'sha256', $message, $key );
	}

	/**
	 * The signature header value for an answer.
	 *
	 * @since   0.4.2
	 * @param   string $key     The live-check key.
	 * @param   string $nonce   The request's nonce.
	 * @param   int    $status  HTTP status.
	 * @param   string $body    Exact body bytes.
	 * @return  string
	 */
	public static function sign_response( $key, $nonce, $status, $body ) {
		return self::sign( $key, self::RESPONSE_LABEL . "\n" . $nonce . "\n" . (int) $status . "\n" . $body );
	}

	/**
	 * Check method, headers, clock, key id, signature and replay, in that
	 * order. The nonce is stored only after the signature has passed, so a
	 * stranger cannot fill the store, and a failure to store it refuses the
	 * request (fail closed).
	 *
	 * @since   0.4.2
	 * @param   WP_REST_Request $request  The request.
	 * @param   string          $key      The live-check key; empty refuses.
	 * @return  bool
	 */
	public function verify( $request, $key ) {
		if ( '' === $key || 'POST' !== $request->get_method() ) {
			return false;
		}

		$timestamp = (string) $request->get_header( 'X-SamoMind-Catalog-Timestamp' );
		$key_id    = (string) $request->get_header( 'X-SamoMind-Catalog-Key-Id' );
		$nonce     = (string) $request->get_header( 'X-SamoMind-Catalog-Nonce' );
		$given     = (string) $request->get_header( 'X-SamoMind-Catalog-Signature' );

		if ( '1' !== (string) $request->get_header( 'X-SamoMind-Catalog-Version' )
			|| 1 !== preg_match( '/^[0-9]{9,12}$/', $timestamp )
			|| 1 !== preg_match( '/^[A-Za-z0-9_-]{22}$/', $nonce )
			|| 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $key_id )
			|| 1 !== preg_match( '/^v1=[0-9a-f]{64}$/', $given )
		) {
			return false;
		}
		if ( abs( time() - (int) $timestamp ) > self::WINDOW ) {
			return false;
		}
		if ( ! hash_equals( self::key_id( $key ), $key_id ) ) {
			return false;
		}
		if ( ! SAMOMIND_Orders_Auth::path_matches_route( $request->get_route() ) ) {
			return false;
		}

		$expected = self::sign(
			$key,
			self::canonical( $timestamp, $key_id, $nonce, SAMOMIND_Orders_Auth::signed_path( $request->get_route() ), (string) $request->get_body() )
		);
		if ( ! hash_equals( $expected, $given ) ) {
			return false;
		}

		// One INSERT against a UNIQUE key decides: a nonce already there is a replay, and an error refuses (fail closed).
		return 1 === SAMOMIND_Orders_State::claim( self::NONCE_KIND, SAMOMIND_Orders_State::key( array( $nonce ) ), time() + self::NONCE_TTL );
	}

	/**
	 * Answer the live check.
	 *
	 * @since   0.4.2
	 * @param   WP_REST_Request $request  Request.
	 * @return  WP_REST_Response
	 */
	public function handle( $request ) {
		if ( ! $this->verify( $request, self::derive_key( $this->secret() ) ) ) {
			$this->log_once( 401, 'invalid_signature' );
			return new WP_REST_Response(
				array(
					'code'        => 'invalid_signature',
					'server_time' => time(),
				),
				401
			);
		}
		$this->reply_nonce = (string) $request->get_header( 'X-SamoMind-Catalog-Nonce' );

		$data = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $data ) || ! isset( $data['ids'] ) || ! is_array( $data['ids'] ) || ! isset( $data['request_id'] ) || ! is_string( $data['request_id'] ) ) {
			return new WP_REST_Response( array( 'code' => 'bad_request' ), 400 );
		}

		// The shop's own ceiling: more than ten ids are cut, never refused.
		$ids   = array_slice( array_values( $data['ids'] ), 0, self::MAX_IDS );
		$items = array();
		foreach ( $ids as $id ) {
			$items[] = $this->item( is_scalar( $id ) ? (string) $id : '' );
		}

		return new WP_REST_Response(
			array(
				'items'       => $items,
				'server_time' => time(),
			),
			200
		);
	}

	/**
	 * The public data of one product, as a logged-out visitor sees it. A
	 * product that does not exist, is not sent to Samomind (hidden, private,
	 * protected, a draft, excluded, out of stock while the shop hides those,
	 * or a type without a catalog part) all answer the same way, so the
	 * answer never tells which of them it is.
	 *
	 * @since   0.4.2
	 * @param   string $id  Product id as sent.
	 * @return  array
	 */
	private function item( $id ) {
		$gone = array(
			'id'      => $id,
			'found'   => false,
			'visible' => false,
		);
		if ( 1 !== preg_match( '/^[0-9]{1,18}$/', $id ) ) {
			return $gone;
		}

		$post = get_post( (int) $id );
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || ! SAMOMIND()->content->is_eligible( $post ) ) {
			return $gone;
		}

		$item = SAMOMIND_Catalog::as_guest(
			function () use ( $post ) {
				return SAMOMIND_Catalog_Product::live( wc_get_product( $post->ID ) );
			}
		);
		return null === $item ? $gone : array_merge(
			array(
				'id'      => $id,
				'found'   => true,
				'visible' => true,
			),
			$item
		);
	}

	/**
	 * Log a failure once a minute, with no data.
	 *
	 * @since   0.4.2
	 * @param   int    $status  HTTP status.
	 * @param   string $code    Generic result code.
	 * @return  void
	 */
	private function log_once( $status, $code ) {
		$name = SAMOMIND_Orders_Store::PREFIX . 'log_' . substr( hash( 'sha256', 'catalog/live' . $code ), 0, 16 );
		if ( false !== get_transient( $name ) ) {
			return;
		}
		set_transient( $name, '1', MINUTE_IN_SECONDS );
		SAMOMIND()->log->add( 'catalog/live', $status, $code );
	}
}
