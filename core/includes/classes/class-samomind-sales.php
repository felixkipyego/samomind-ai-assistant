<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Sales
 *
 * Sales after a chat (docs/SALES_AFTER_CHAT.md). Samomind's widget sets the
 * samomind_sale_ref cookie after the assistant answers. This class only reads
 * it: at checkout it saves a valid value on the order, when that order is paid
 * it reports the total, currency and item count from the scheduler, and when
 * it is fully refunded it reports that so the sale is removed.
 *
 * Nothing about the customer, the address or the products is ever sent, and
 * no cookie means nothing is sent.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Sales
 * @since       0.6.0
 */
class SAMOMIND_Sales {

	/**
	 * Scheduler hook that sends one report.
	 *
	 * @var string
	 */
	const JOB_HOOK = 'SAMOMIND/sales_job';

	/**
	 * Name of the cookie the widget sets.
	 *
	 * @var string
	 */
	const COOKIE = 'samomind_sale_ref';

	/**
	 * What a good cookie value looks like: sr1. and 22 URL-safe characters.
	 *
	 * @var string
	 */
	const REF_PATTERN = '/^sr1\.[A-Za-z0-9_-]{22}\z/';

	/**
	 * Order meta: the ref saved at checkout.
	 *
	 * @var string
	 */
	const META_REF = '_samomind_sale_ref';

	/**
	 * Order meta: the time the paid order was queued for reporting.
	 *
	 * @var string
	 */
	const META_REPORTED = '_samomind_sale_reported';

	/**
	 * Order meta: the time the full refund was queued for reporting.
	 *
	 * @var string
	 */
	const META_REFUNDED = '_samomind_sale_refunded';

	/**
	 * Option holding the last report time and last error.
	 *
	 * @var string
	 */
	const OPTION = 'samomind_sales_state';

	/**
	 * Most decimals in a reported total (contract: up to 4).
	 *
	 * @var int
	 */
	const MAX_DECIMALS = 4;

	/**
	 * Most tries for one report.
	 *
	 * @var int
	 */
	const MAX_TRIES = 5;

	/**
	 * Seconds to wait after try 1, 2, 3 and 4 failed. The sum is under 24 hours.
	 *
	 * @var int[]
	 */
	const BACKOFF = array( 300, 1800, 7200, 28800 );

	/**
	 * Ways an order may be created that carry the cookie. Admin, REST and
	 * renewal orders use other values.
	 *
	 * @var string[]
	 */
	const CHECKOUT_SOURCES = array( 'checkout', 'store-api' );

	/**
	 * Client for the plugin endpoints, null until needed.
	 *
	 * @var SAMOMIND_Client|null
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @since   0.6.0
	 * @param   SAMOMIND_Client|null $client  Already pointed at the plugin endpoints; tests pass one.
	 */
	public function __construct( $client = null ) {
		$this->client = $client;
	}

	/**
	 * Register the hooks.
	 *
	 * @since   0.6.0
	 * @return  void
	 */
	public function register_hooks() {
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_classic_checkout' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_store_api_checkout' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_order_fully_refunded', array( $this, 'on_fully_refunded' ), 10, 1 );
		add_action( self::JOB_HOOK, array( $this, 'run_job' ), 10, 3 );
		add_action( 'admin_init', array( $this, 'add_privacy_text' ) );
	}

	/**
	 * Whether a value is a good ref.
	 *
	 * @since   0.6.0
	 * @param   mixed $value  Anything.
	 * @return  bool
	 */
	public static function is_ref( $value ) {
		return is_string( $value ) && 1 === preg_match( self::REF_PATTERN, $value );
	}

	/**
	 * The ref in this request's cookie, or an empty string.
	 *
	 * @since   0.6.0
	 * @return  string
	 */
	public function cookie_ref() {
		if ( ! isset( $_COOKIE[ self::COOKIE ] ) || ! is_string( $_COOKIE[ self::COOKIE ] ) ) {
			return '';
		}
		// Only a value that matches the pattern is used, and nothing else is kept.
		$value = wp_unslash( $_COOKIE[ self::COOKIE ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked against REF_PATTERN right below.
		return self::is_ref( $value ) ? $value : '';
	}

	/**
	 * Classic checkout created an order.
	 *
	 * @since   0.6.0
	 * @param   int   $order_id     Order id.
	 * @param   array $posted_data  Unused, and never read: it holds customer fields.
	 * @param   mixed $order        The order.
	 * @return  void
	 */
	public function on_classic_checkout( $order_id, $posted_data = array(), $order = null ) {
		unset( $posted_data );
		if ( ! $order instanceof WC_Order ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		}
		$this->save_ref( $order );
	}

	/**
	 * Block or Store API checkout created an order.
	 *
	 * @since   0.6.0
	 * @param   mixed $order  The order.
	 * @return  void
	 */
	public function on_store_api_checkout( $order ) {
		$this->save_ref( $order );
	}

	/**
	 * Save the cookie value on a new checkout order. One meta write at most.
	 *
	 * @since   0.6.0
	 * @param   mixed $order  The order.
	 * @return  bool  Whether a ref was saved.
	 */
	public function save_ref( $order ) {
		if ( ! $order instanceof WC_Order || ! in_array( $order->get_created_via(), self::CHECKOUT_SOURCES, true ) ) {
			return false;
		}
		$ref = $this->cookie_ref();
		if ( '' === $ref || '' !== (string) $order->get_meta( self::META_REF ) ) {
			return false;
		}
		$order->update_meta_data( self::META_REF, $ref );
		$order->save();
		return true;
	}

	/**
	 * An order changed status. The first time it is paid with a ref, queue its report.
	 *
	 * @since   0.6.0
	 * @param   int    $order_id  Order id.
	 * @param   string $from      Old status.
	 * @param   string $to        New status.
	 * @param   mixed  $order     The order.
	 * @return  bool  Whether a report was queued.
	 */
	public function on_status_changed( $order_id, $from = '', $to = '', $order = null ) {
		unset( $from, $to );
		if ( ! $order instanceof WC_Order ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		}
		if ( ! $order instanceof WC_Order || ! $order->is_paid() ) {
			return false;
		}
		if ( ! self::is_ref( $order->get_meta( self::META_REF ) ) || '' !== (string) $order->get_meta( self::META_REPORTED ) ) {
			return false;
		}
		if ( ! SAMOMIND()->helpers->has_credentials() ) {
			return false;
		}
		$order->update_meta_data( self::META_REPORTED, (string) time() );
		$order->save();
		$this->queue( 'sale', (int) $order->get_id(), 1, 0 );
		return true;
	}

	/**
	 * An order was refunded in full. Queue the removal when its sale was reported.
	 *
	 * @since   0.6.0
	 * @param   int $order_id  Order id.
	 * @return  bool  Whether a report was queued.
	 */
	public function on_fully_refunded( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		if ( '' === (string) $order->get_meta( self::META_REPORTED ) || '' !== (string) $order->get_meta( self::META_REFUNDED ) ) {
			return false;
		}
		$order->update_meta_data( self::META_REFUNDED, (string) time() );
		$order->save();
		$this->queue( 'refund', (int) $order->get_id(), 1, 0 );
		return true;
	}

	/**
	 * The anonymous order number: an HMAC of the order id, keyed with the
	 * connection secret, so Samomind cannot read the id from it.
	 *
	 * @since   0.6.0
	 * @param   int $order_id  Order id.
	 * @return  string  64 hex characters.
	 */
	public function order_hash( $order_id ) {
		return hash_hmac( 'sha256', 'sale|' . (int) $order_id, SAMOMIND()->helpers->get_secret() );
	}

	/**
	 * The body of a sale report. Exactly six fields, none about the customer.
	 *
	 * @since   0.6.0
	 * @param   WC_Order $order  A paid order that has a ref.
	 * @return  array
	 */
	public function sale_payload( $order ) {
		$items = 0;
		foreach ( $order->get_items() as $item ) {
			$items += (int) $item->get_quantity();
		}
		$paid = $order->get_date_paid();
		$time = $paid ? (int) $paid->getTimestamp() : time();

		return array(
			'ref'      => (string) $order->get_meta( self::META_REF ),
			'order'    => $this->order_hash( $order->get_id() ),
			'total'    => self::format_total( $order->get_total(), wc_get_price_decimals() ),
			'currency' => (string) $order->get_currency(),
			'items'    => $items,
			'paid_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $time ),
		);
	}

	/**
	 * The total as a decimal string with the shop's own decimals, but never
	 * more than MAX_DECIMALS (the contract allows 4). Above that it is rounded
	 * half up, with WooCommerce's own rounding when it is there.
	 *
	 * @since   0.6.0
	 * @param   mixed $total     The order total.
	 * @param   mixed $decimals  The shop's price decimals.
	 * @return  string
	 */
	public static function format_total( $total, $decimals ) {
		$decimals = max( 0, min( self::MAX_DECIMALS, (int) $decimals ) );
		$total    = (float) $total;
		$rounded  = class_exists( 'Automattic\\WooCommerce\\Utilities\\NumberUtil' )
			? \Automattic\WooCommerce\Utilities\NumberUtil::round( $total, $decimals )
			: round( $total, $decimals, PHP_ROUND_HALF_UP );
		return number_format( (float) $rounded, $decimals, '.', '' );
	}

	/**
	 * Put a report in the scheduler.
	 *
	 * @since   0.6.0
	 * @param   string $kind      sale or refund.
	 * @param   int    $order_id  Order id.
	 * @param   int    $attempt   Which try this is, from 1.
	 * @param   int    $delay     Seconds from now.
	 * @return  void
	 */
	private function queue( $kind, $order_id, $attempt, $delay ) {
		SAMOMIND()->scheduler->schedule_job( self::JOB_HOOK, time() + $delay, array( $kind, $order_id, $attempt ) );
	}

	/**
	 * Send one report. Runs from the scheduler, never inside checkout.
	 *
	 * @since   0.6.0
	 * @param   string $kind      sale or refund.
	 * @param   int    $order_id  Order id.
	 * @param   int    $attempt   Which try this is.
	 * @return  string  Outcome: sent, dropped, retry, gave_up or stopped.
	 */
	public function run_job( $kind, $order_id = 0, $attempt = 1 ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
		if ( ! $order instanceof WC_Order || ! in_array( $kind, array( 'sale', 'refund' ), true ) ) {
			return 'dropped';
		}

		if ( 'sale' === $kind ) {
			if ( ! self::is_ref( $order->get_meta( self::META_REF ) ) ) {
				return 'dropped';
			}
			$endpoint = '/sales';
			$payload  = $this->sale_payload( $order );
		} else {
			$endpoint = '/sales/refund';
			$payload  = array( 'order' => $this->order_hash( $order->get_id() ) );
		}

		$result = $this->client()->post( $endpoint, $payload, SAMOMIND_Client::event_key( 'sales-' . $kind, array( (string) $order->get_id() ) ) );
		if ( ! is_wp_error( $result ) ) {
			// 200, or 202 with counted false (outside the window or unknown ref): done either way.
			$this->record(
				array(
					'last_report_at' => time(),
					'last_error'     => '',
				)
			);
			return 'sent';
		}

		$data   = $result->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 401 === $status || 403 === $status ) {
			$this->record( array( 'last_error' => sprintf( 'Samomind refused the report (HTTP %d).', $status ) ) );
			return 'stopped';
		}
		if ( ! SAMOMIND_Client::is_retryable( $status ) ) {
			$this->record( array( 'last_error' => '' !== $result->get_error_code() ? 'Samomind did not accept the report (' . sanitize_key( $result->get_error_code() ) . ').' : 'Samomind did not accept the report.' ) );
			return 'dropped';
		}

		$attempt = max( 1, (int) $attempt );
		if ( $attempt >= self::MAX_TRIES ) {
			$this->record( array( 'last_error' => 'Samomind could not be reached, so a report was dropped after 5 tries.' ) );
			return 'gave_up';
		}
		$this->record( array( 'last_error' => 'Samomind could not be reached. A report will be tried again.' ) );
		$this->queue( $kind, (int) $order->get_id(), $attempt + 1, self::BACKOFF[ $attempt - 1 ] );
		return 'retry';
	}

	/**
	 * The client for the plugin endpoints.
	 *
	 * @since   0.6.0
	 * @return  SAMOMIND_Client
	 */
	private function client() {
		if ( null === $this->client ) {
			$this->client = SAMOMIND_Client::from_settings()->for_plugin_api();
		}
		return $this->client;
	}

	/**
	 * Merge a change into the saved state.
	 *
	 * @since   0.6.0
	 * @param   array $changes  last_report_at and or last_error.
	 * @return  void
	 */
	private function record( array $changes ) {
		update_option( self::OPTION, array_merge( $this->state(), $changes ), false );
	}

	/**
	 * The saved state.
	 *
	 * @since   0.6.0
	 * @return  array  last_report_at (int) and last_error (string).
	 */
	public function state() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'last_report_at' => isset( $saved['last_report_at'] ) ? (int) $saved['last_report_at'] : 0,
			'last_error'     => isset( $saved['last_error'] ) ? (string) $saved['last_error'] : '',
		);
	}

	/**
	 * The line for the Status page. No order details.
	 *
	 * @since   0.6.0
	 * @return  string
	 */
	public function status_line() {
		$state = $this->state();
		$line  = __( 'On.', 'samomind-ai-assistant' );
		if ( $state['last_report_at'] > 0 ) {
			/* translators: %s: date and time of the last report */
			$line .= ' ' . sprintf( __( 'Last report: %s.', 'samomind-ai-assistant' ), SAMOMIND()->helpers->format_time( $state['last_report_at'] ) );
		}
		if ( '' !== $state['last_error'] ) {
			/* translators: %s: what went wrong, in words */
			$line .= ' ' . sprintf( __( 'Last error: %s', 'samomind-ai-assistant' ), $state['last_error'] );
		}
		return $line;
	}

	/**
	 * Suggested text for the WordPress privacy policy guide.
	 *
	 * @since   0.6.0
	 * @return  void
	 */
	public function add_privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Samomind AI Assistant',
			wp_kses_post(
				'<p>' . __( 'When a visitor chats with the Samomind assistant, Samomind sets a first-party cookie named samomind_sale_ref that lasts 3 days. If the visitor pays for an order in that time, this site sends Samomind the order total, currency and number of items, with an anonymous order number, so the sale can be counted. The customer, the address, the email and the products are never sent. A full refund is reported so the sale is removed.', 'samomind-ai-assistant' ) . '</p>'
			)
		);
	}
}
