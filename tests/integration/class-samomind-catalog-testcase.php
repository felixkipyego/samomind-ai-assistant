<?php
/**
 * Base class for the catalog tests: an https shop address, products made with
 * WooCommerce's own CRUD, a scripted Samomind API, and signed live-check
 * requests. Fake product data only.
 *
 * @package SAMOMIND
 */

// The parts of the two tier plugins that the readers ask. Only where the real plugin is not loaded.
namespace TierPricingTable {
	if ( ! class_exists( __NAMESPACE__ . '\PriceManager', false ) ) {
		class PriceManager {
			public static $percentage_available = false;
			public static $store_has_tiers      = false;

			public static function isPricingTypeAvailable( $type ) {
				return 'percentage' !== $type || self::$percentage_available;
			}

			public static function storeHasTieredPrices() {
				return self::$store_has_tiers;
			}
		}
	}
	if ( ! class_exists( __NAMESPACE__ . '\CalculationLogic', false ) ) {
		class CalculationLogic {
			public static $based_on_regular = false;

			public static function calculateDiscountBasedOnRegularPrice() {
				return self::$based_on_regular;
			}
		}
	}
}

namespace {

	abstract class SAMOMIND_Catalog_TestCase extends SAMOMIND_Integration_TestCase {

		const SOURCE_ID = '8c1d2e3f-4a5b-4c6d-8e7f-9a0b1c2d3e4f';
		const INGEST    = 'smik_CatalogFixtureIngestSecret0000000000000';

		/**
		 * Product, attachment and term ids to remove in tearDown.
		 *
		 * @var int[]
		 */
		protected $made = array();

		/**
		 * Requests the plugin sent to the API: array( path, body (array), key ).
		 *
		 * @var array[]
		 */
		protected $api = array();

		/**
		 * What the scripted API answers, by path: a callable( body, call number ) returning an array or a WP_Error-like array( status, body ).
		 *
		 * @var array
		 */
		protected $answers = array();

		protected function setUp(): void {
			parent::setUp();
			$this->made    = array();
			$this->api     = array();
			$this->answers = array();

			// An https shop: a product address and an image that are not https are not sent.
			add_filter( 'pre_option_home', array( $this, 'https_home' ) );
			add_filter( 'pre_option_siteurl', array( $this, 'https_home' ) );
			add_filter( 'wp_get_attachment_url', array( $this, 'https_upload' ) );
			add_filter( 'pre_http_request', array( $this, 'fake_api' ), 20, 3 );
			add_filter( 'SAMOMIND/content/post_types', array( $this, 'with_products' ) );
			add_filter( 'SAMOMIND/sync/debounce_seconds', '__return_zero' );

			update_option( 'samomind_api_base_url', 'https://api.samomind.com', false );
			update_option( 'samomind_key_id', '5a1c7e2b-9d3f-4b8a-8c6d-1e2f3a4b5c6d', false );
			update_option( 'samomind_api_secret', self::INGEST, false );
			SAMOMIND()->connection->update_state( array( 'source_id' => self::SOURCE_ID ) );
			SAMOMIND_Catalog_Tiers::$installed_override = array();
			\TierPricingTable\PriceManager::$percentage_available = false;
			\TierPricingTable\PriceManager::$store_has_tiers      = false;
			\TierPricingTable\CalculationLogic::$based_on_regular = false;
		}

		protected function tearDown(): void {
			foreach ( $this->made as $id ) {
				wp_delete_post( $id, true );
			}
			$this->made = array();
			foreach ( array_reverse( $this->made_terms ) as $term ) {
				wp_delete_term( $term[0], $term[1] );
			}
			$this->made_terms = array();
			remove_filter( 'pre_option_home', array( $this, 'https_home' ) );
			remove_filter( 'pre_option_siteurl', array( $this, 'https_home' ) );
			remove_filter( 'wp_get_attachment_url', array( $this, 'https_upload' ) );
			remove_filter( 'pre_http_request', array( $this, 'fake_api' ), 20 );
			remove_filter( 'SAMOMIND/content/post_types', array( $this, 'with_products' ) );
			remove_filter( 'SAMOMIND/sync/debounce_seconds', '__return_zero' );
			foreach ( array( 'samomind_api_base_url', 'samomind_key_id', 'samomind_api_secret', 'samomind_connection', 'samomind_sync', 'samomind_queue', 'samomind_lock', SAMOMIND_Catalog::OPTION, SAMOMIND_Catalog::WITHDRAWN_OPTION, SAMOMIND_Sync::JOBS_OPTION, 'woocommerce_hide_out_of_stock_items', 'woocommerce_calc_taxes', 'woocommerce_tax_display_shop', 'woocommerce_price_num_decimals', 'woocommerce_currency_pos', 'woocommerce_default_country' ) as $name ) {
				delete_option( $name );
			}
			SAMOMIND_Catalog_Tiers::$installed_override = null;
			SAMOMIND()->scheduler->unschedule_worker();
			wp_set_current_user( 0 );
			parent::tearDown();
		}

		public function https_home() {
			return 'https://shop.example';
		}

		/**
		 * Uploads live under the real host of the test site; the shop here is https.
		 */
		public function https_upload( $url ) {
			return (string) preg_replace( '#^http://[^/]+#', 'https://shop.example', (string) $url );
		}

		public function with_products( $types ) {
			return array_merge( (array) $types, array( 'page', 'post', 'product' ) );
		}

		/**
		 * Answer the ingest API as scripted and keep what was sent.
		 */
		public function fake_api( $pre, $args, $url ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( 0 !== strpos( $path, '/api/v1/ingest/' ) ) {
				return $pre;
			}
			$endpoint = substr( $path, strlen( '/api/v1/ingest' ) );
			$body     = isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : array();
			$key      = isset( $args['headers']['Idempotency-Key'] ) ? $args['headers']['Idempotency-Key'] : '';
			$this->api[] = array( $endpoint, $body, $key );

			$answer = null;
			if ( isset( $this->answers[ $endpoint ] ) ) {
				$answer = is_callable( $this->answers[ $endpoint ] ) ? call_user_func( $this->answers[ $endpoint ], $body, count( $this->calls_to( $endpoint ) ) ) : $this->answers[ $endpoint ];
			}
			$status = 200;
			if ( is_array( $answer ) && isset( $answer['__status'] ) ) {
				$status = (int) $answer['__status'];
				$answer = $answer['__body'];
			}
			if ( null === $answer ) {
				$answer = $this->default_answer( $endpoint, $body );
			}
			return array(
				'response' => array(
					'code'    => $status,
					'message' => 'x',
				),
				'body'     => wp_json_encode( $answer ),
				'headers'  => array(),
			);
		}

		/**
		 * What the API answers when a test did not script it.
		 */
		private function default_answer( $endpoint, $body ) {
			switch ( $endpoint ) {
				case '/connect':
					return array(
						'source_id'                => self::SOURCE_ID,
						'checkin_interval_seconds' => 86400,
						'limits'                   => array(),
					);
				case '/checkin':
					return array(
						'status'                   => 'active',
						'checkin_interval_seconds' => 86400,
						'supported_api_versions'   => array( '1' ),
					);
				case '/documents':
					$results = array();
					foreach ( isset( $body['documents'] ) ? (array) $body['documents'] : array() as $document ) {
						$results[] = array(
							'external_id' => $document['external_id'],
							'status'      => 'queued',
						);
					}
					return array( 'results' => $results );
				case '/documents/delete':
					$results = array();
					foreach ( isset( $body['external_ids'] ) ? (array) $body['external_ids'] : array() as $id ) {
						$results[] = array(
							'external_id' => $id,
							'status'      => 'queued',
						);
					}
					return array( 'results' => $results );
				case '/sync':
					return array(
						'state'  => 'begin' === $body['action'] ? 'in_progress' : 'complete',
						'cursor' => null,
					);
				case '/reconcile':
					return array(
						'missing' => array(),
						'stale'   => array(),
						'deleted' => array(),
					);
			}
			return array();
		}

		/**
		 * An error answer for the scripted API.
		 */
		protected function api_error( $status, $code ) {
			return array(
				'__status' => $status,
				'__body'   => array(
					'detail' => array(
						'code'    => $code,
						'message' => 'refused',
					),
				),
			);
		}

		/**
		 * The requests sent to one endpoint.
		 */
		protected function calls_to( $endpoint ) {
			return array_values(
				array_filter(
					$this->api,
					function ( $call ) use ( $endpoint ) {
						return $call[0] === $endpoint;
					}
				)
			);
		}

		/**
		 * Say what Samomind advertises, as a connect or check-in response does.
		 */
		protected function advertise( $resend = false ) {
			SAMOMIND()->catalog->read_advertisement(
				array(
					'catalog' => array(
						'api'    => array( '1' ),
						'resend' => $resend,
					),
				)
			);
			$this->assertTrue( SAMOMIND()->catalog->is_active() );
		}

		/**
		 * Run the worker until nothing is left to send.
		 */
		protected function drain( $rounds = 40 ) {
			for ( $i = 0; $i < $rounds && SAMOMIND()->sync->has_work(); $i++ ) {
				SAMOMIND()->sync->run();
			}
		}

		// ---- products ---------------------------------------------------------

		protected function made( $id ) {
			$this->made[] = (int) $id;
			return (int) $id;
		}

		/**
		 * Terms made by a test: taxonomy => ids, removed in tearDown.
		 *
		 * @var array
		 */
		private $made_terms = array();

		/**
		 * A term, made once: an earlier interrupted run may have left it.
		 *
		 * @return int Term id.
		 */
		protected function make_term( $name, $taxonomy, array $args = array() ) {
			$existing = term_exists( $name, $taxonomy );
			if ( $existing ) {
				wp_delete_term( (int) $existing['term_id'], $taxonomy );
			}
			$made = wp_insert_term( $name, $taxonomy, $args );
			$this->assertIsArray( $made, 'The term could not be made.' );
			$this->made_terms[] = array( (int) $made['term_id'], $taxonomy );
			return (int) $made['term_id'];
		}

		/**
		 * A published simple product.
		 *
		 * @param array $args name, price, sale, sku, status, stock (quantity), stock_status.
		 * @return WC_Product_Simple
		 */
		protected function make_simple( array $args = array() ) {
			$args    = array_merge(
				array(
					'name'  => 'Blue mug',
					'price' => '9.50',
				),
				$args
			);
			$product = new WC_Product_Simple();
			$product->set_name( $args['name'] );
			$product->set_status( isset( $args['status'] ) ? $args['status'] : 'publish' );
			$product->set_regular_price( $args['price'] );
			if ( isset( $args['sale'] ) ) {
				$product->set_sale_price( $args['sale'] );
			}
			if ( isset( $args['sku'] ) ) {
				$product->set_sku( $args['sku'] );
			}
			if ( isset( $args['stock'] ) ) {
				$product->set_manage_stock( true );
				$product->set_stock_quantity( $args['stock'] );
			}
			if ( isset( $args['stock_status'] ) ) {
				$product->set_stock_status( $args['stock_status'] );
			}
			$this->made( $product->save() );
			return wc_get_product( $product->get_id() );
		}

		/**
		 * A published variable product with custom attributes.
		 *
		 * @param array $options  Attribute label => list of values (all used for variations).
		 * @param array $args     name, price (base; each variation adds 1000 per index), sku, any (index of a variation left on "Any").
		 * @param int   $count    Number of variations to make; they take the values in turn.
		 * @return WC_Product_Variable
		 */
		protected function make_variable( array $options = array( 'Power' => array( '5 kW', '8 kW' ) ), array $args = array(), $count = 0 ) {
			$args   = array_merge(
				array(
					'name'  => 'Deye inverter',
					'price' => 10000,
				),
				$args
			);
			$parent = new WC_Product_Variable();
			$parent->set_name( $args['name'] );
			$parent->set_status( 'publish' );
			if ( isset( $args['sku'] ) ) {
				$parent->set_sku( $args['sku'] );
			}
			$attributes = array();
			foreach ( $options as $label => $values ) {
				$attribute = new WC_Product_Attribute();
				$attribute->set_name( $label );
				$attribute->set_options( $values );
				$attribute->set_visible( true );
				$attribute->set_variation( true );
				$attributes[] = $attribute;
			}
			$parent->set_attributes( $attributes );
			$parent_id = $this->made( $parent->save() );

			$first = reset( $options );
			$count = $count > 0 ? $count : count( $first );
			for ( $i = 0; $i < $count; $i++ ) {
				$variation = new WC_Product_Variation();
				$variation->set_parent_id( $parent_id );
				$set = array();
				foreach ( $options as $label => $values ) {
					$set[ sanitize_title( $label ) ] = $values[ $i % count( $values ) ];
				}
				if ( isset( $args['any'] ) && $args['any'] === $i ) {
					$set[ sanitize_title( key( $options ) ) ] = '';
				}
				$variation->set_attributes( $set );
				$variation->set_regular_price( (string) ( $args['price'] + 1000 * $i ) );
				$variation->set_stock_status( 'instock' );
				$variation->set_status( 'publish' );
				$this->made( $variation->save() );
			}
			WC_Product_Variable::sync( $parent_id );
			return wc_get_product( $parent_id );
		}

		/**
		 * The catalog part of a product as it is built for a push.
		 */
		protected function part( $product ) {
			$id = is_object( $product ) ? $product->get_id() : (int) $product;
			return SAMOMIND_Catalog::as_guest(
				function () use ( $id ) {
					return SAMOMIND_Catalog_Product::build( wc_get_product( $id ) );
				}
			);
		}

		/**
		 * Set the fixed price tiers Tiered Pricing Table keeps, and say that plugin is installed.
		 */
		protected function set_tpt_tiers( $id, array $rules, $type = 'fixed' ) {
			SAMOMIND_Catalog_Tiers::$installed_override = array( 'tiered_pricing_table' => '8.4.11' );
			update_post_meta( $id, '_' . $type . '_price_rules', $rules );
			update_post_meta( $id, '_tiered_price_rules_type', $type );
		}

		// ---- live check -------------------------------------------------------------

		/**
		 * A live-check request signed the way Samomind signs it.
		 *
		 * @param array $body     JSON body.
		 * @param array $override timestamp, nonce, key, key_id, signature, version, raw_body, path.
		 * @return WP_REST_Request
		 */
		protected function live_signed( array $body, array $override = array() ) {
			$route     = '/samomind/v1/catalog/live';
			$raw       = isset( $override['raw_body'] ) ? $override['raw_body'] : wp_json_encode( $body );
			$timestamp = isset( $override['timestamp'] ) ? (string) $override['timestamp'] : (string) time();
			$nonce     = isset( $override['nonce'] ) ? $override['nonce'] : substr( strtr( base64_encode( random_bytes( 16 ) ), '+/', '-_' ), 0, 22 );
			$key       = isset( $override['key'] ) ? $override['key'] : SAMOMIND_Catalog_Rest::derive_key( self::INGEST );
			$key_id    = isset( $override['key_id'] ) ? $override['key_id'] : SAMOMIND_Catalog_Rest::key_id( $key );
			$path      = isset( $override['path'] ) ? $override['path'] : SAMOMIND_Orders_Auth::request_path( $route );

			$request = new WP_REST_Request( 'POST', $route );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_header( 'X-SamoMind-Catalog-Key-Id', $key_id );
			$request->set_header( 'X-SamoMind-Catalog-Timestamp', $timestamp );
			$request->set_header( 'X-SamoMind-Catalog-Nonce', $nonce );
			$request->set_header( 'X-SamoMind-Catalog-Version', isset( $override['version'] ) ? $override['version'] : '1' );
			$request->set_header(
				'X-SamoMind-Catalog-Signature',
				isset( $override['signature'] ) ? $override['signature'] : SAMOMIND_Catalog_Rest::sign( $key, SAMOMIND_Catalog_Rest::canonical( $timestamp, $key_id, $nonce, $path, $raw ) )
			);
			$request->set_body( $raw );
			return $request;
		}

		/**
		 * Ask the live check for ids.
		 *
		 * @return WP_REST_Response
		 */
		protected function live( array $ids, array $override = array() ) {
			$body = array(
				'request_id' => wp_generate_uuid4(),
				'ids'        => array_map( 'strval', $ids ),
			);
			return ( new SAMOMIND_Catalog_Rest() )->handle( $this->live_signed( $body, $override ) );
		}
	}
}
