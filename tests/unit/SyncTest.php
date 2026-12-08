<?php
/**
 * The worker against a scripted API: full sync, resume, reconcile,
 * retries, replays, the page cap and post events (contract 5.4 to 5.7).
 *
 * @package SAMOMIND
 */

use Brain\Monkey\Functions;

/**
 * Client that records requests and returns scripted responses.
 */
class SAMOMIND_Fake_Client extends SAMOMIND_Client {

	public $calls     = array();
	public $responses = array();

	public function __construct() {
		parent::__construct( 'https://api.samomind.com', 'key-id', 'secret' );
	}

	public function post( $endpoint, array $payload, $idempotency_key ) {
		$this->calls[] = array(
			'endpoint' => $endpoint,
			'payload'  => $payload,
			'key'      => $idempotency_key,
		);
		$response = array_shift( $this->responses );
		return null === $response ? array() : $response;
	}
}

/**
 * Content source with a fixed set of posts: id => eligible.
 */
class SAMOMIND_Fake_Content extends SAMOMIND_Content {

	public $posts = array();

	/**
	 * The post types that are synced.
	 *
	 * @var string[]
	 */
	public $synced_types = array( 'page', 'product' );

	public function get_post_types() {
		return $this->synced_types;
	}

	/**
	 * Current text per post id; what a push would carry right now.
	 *
	 * @var array
	 */
	public $texts = array();

	/**
	 * Post type per post id; a post without one is a "page".
	 *
	 * @var array
	 */
	public $types = array();

	/**
	 * What the last get_candidate_ids() call was narrowed to.
	 *
	 * @var array
	 */
	public $last_only = array();

	public function get_candidate_ids( $after_id, $limit, array $only = array() ) {
		$this->last_only = $only;
		$ids             = array_filter(
			array_keys( $this->posts ),
			function ( $id ) use ( $after_id, $only ) {
				$type = isset( $this->types[ $id ] ) ? $this->types[ $id ] : 'page';
				return $id > $after_id && ( empty( $only ) || in_array( $type, $only, true ) );
			}
		);
		sort( $ids );
		return array_slice( $ids, 0, $limit );
	}

	public function count_candidates( array $only = array() ) {
		return count( $this->posts );
	}

	public function get_document( $post_id, $max_text_chars ) {
		if ( empty( $this->posts[ $post_id ] ) ) {
			return null;
		}
		return array(
			'external_id' => (string) $post_id,
			'url'         => 'https://www.example.com/?p=' . $post_id,
			'kind'        => 'page',
			'title'       => 'Page ' . $post_id,
			'text'        => isset( $this->texts[ $post_id ] ) ? $this->texts[ $post_id ] : 'Text ' . $post_id,
			'modified_at' => '2026-11-01T00:00:00+00:00',
		);
	}

	public function not_sendable_reason( $post_id ) {
		return in_array( (int) $post_id, $this->ineligible, true ) ? 'hidden' : 'gone';
	}

	public function get_inventory() {
		$entries = array();
		foreach ( $this->posts as $id => $eligible ) {
			if ( $eligible ) {
				$entries[ $id ] = '2026-11-01T00:00:00+00:00';
			}
		}
		return self::sort_by_external_id( $entries );
	}

	/**
	 * Ids that are published but not eligible (a hidden product, an excluded id).
	 *
	 * @var int[]
	 */
	public $ineligible = array();

	/**
	 * Post types that are not synced; empty means every type is.
	 *
	 * @var string[]
	 */
	public $untracked_types = array();

	public function is_tracked_type( $post_type ) {
		return ! in_array( $post_type, $this->untracked_types, true );
	}

	public function is_eligible( $post ) {
		return 'publish' === $post->post_status && '' === $post->post_password && ! in_array( (int) $post->ID, $this->ineligible, true );
	}

	public $published_by_type = array();

	public function get_published_ids( $post_type ) {
		return isset( $this->published_by_type[ $post_type ] ) ? $this->published_by_type[ $post_type ] : array();
	}

	public function get_included_ids( $post_type ) {
		return $this->get_published_ids( $post_type );
	}

	/**
	 * Pages of ids of a type, as the real content class pages them.
	 */
	public function get_type_ids( $post_type, $after_id, $limit ) {
		$ids = array_values(
			array_filter(
				$this->get_published_ids( $post_type ),
				function ( $id ) use ( $after_id ) {
					return $id > $after_id;
				}
			)
		);
		sort( $ids );
		$ids = array_slice( $ids, 0, $limit );
		return array(
			'ids'     => $ids,
			'last'    => empty( $ids ) ? $after_id : end( $ids ),
			'scanned' => count( $ids ),
		);
	}

	public function get_eligible_type_ids( $post_type, $after_id, $limit ) {
		$page        = $this->get_type_ids( $post_type, $after_id, $limit );
		$page['ids'] = array_values( array_diff( $page['ids'], $this->ineligible ) );
		return $page;
	}
}

/**
 * Sync with the fake client.
 */
class SAMOMIND_Test_Sync extends SAMOMIND_Sync {

	public $fake_client;

	/**
	 * Seconds the test clock is ahead of the real one.
	 *
	 * @var int
	 */
	public $clock = 0;

	protected function now() {
		return time() + $this->clock;
	}

	protected function client() {
		return $this->fake_client;
	}
}

/**
 * Connection with the fake client.
 */
class SAMOMIND_Test_Connection extends SAMOMIND_Connection {

	public $fake_client;

	protected function client() {
		return $this->fake_client;
	}
}

/**
 * Scheduler that only records.
 */
class SAMOMIND_Fake_Orders {
	public function payload_addition() {
		return array();
	}
}

class SAMOMIND_Fake_Scheduler {

	public $scheduled = array();

	public function schedule_worker( $delay = 0 ) {
		$this->scheduled[] = $delay;
	}

	public function unschedule_worker() {
	}
}

/**
 * The part of a WooCommerce product the stock and update actions pass on.
 */
class SAMOMIND_Fake_Shop_Product {

	private $id;

	public function __construct( $id ) {
		$this->id = $id;
	}

	public function get_id() {
		return $this->id;
	}
}

class SyncTest extends SAMOMIND_TestCase {

	/**
	 * In-memory options.
	 *
	 * @var array
	 */
	private $options = array();

	/**
	 * @var SAMOMIND_Test_Sync
	 */
	private $sync;

	/**
	 * @var SAMOMIND_Fake_Client
	 */
	private $client;

	/**
	 * @var SAMOMIND_Fake_Content
	 */
	private $content;

	protected function setUp(): void {
		parent::setUp();

		$this->options = array(
			'samomind_connection' => array( 'source_id' => '8c1d2e3f-4a5b-4c6d-8e7f-9a0b1c2d3e4f' ),
		);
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
		Functions\when( 'add_option' )->alias(
			function ( $name, $value ) use ( &$options ) {
				if ( array_key_exists( $name, $options ) ) {
					return false;
				}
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
		Functions\when( 'wp_parse_args' )->alias(
			function ( $args, $defaults ) {
				return array_merge( $defaults, (array) $args );
			}
		);
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'run-0001' );
		Functions\when( 'number_format_i18n' )->alias(
			function ( $number ) {
				return number_format( $number );
			}
		);
		// Another test may have defined the cache functions; this one has no cache to clear.
		Functions\when( 'wp_cache_supports' )->justReturn( false );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return new WP_Post( array( 'ID' => $id ) );
			}
		);

		$this->client              = new SAMOMIND_Fake_Client();
		$this->content             = new SAMOMIND_Fake_Content();
		$this->sync                = new SAMOMIND_Test_Sync();
		$this->sync->fake_client   = $this->client;
		$connection                = new SAMOMIND_Test_Connection();
		$connection->fake_client   = $this->client;
		$GLOBALS['samomind_test_plugin'] = (object) array(
			'connection' => $connection,
			'content'    => $this->content,
			'builders'   => new SAMOMIND_Builders(),
			'scheduler'  => new SAMOMIND_Fake_Scheduler(),
			'sync'       => $this->sync,
			'orders'     => new SAMOMIND_Fake_Orders(),
			'catalog'    => new SAMOMIND_Catalog(),
			'details'    => new SAMOMIND_Details(),
			'cart'       => new SAMOMIND_Cart(),
		);
	}

	/**
	 * Let queued post events come due (the debounce is 30 seconds).
	 */
	private function wait( $seconds = 31 ) {
		$this->sync->clock += $seconds;
	}

	private function endpoints() {
		return array_column( $this->client->calls, 'endpoint' );
	}

	private function queued( array $ids, $status = 'queued' ) {
		$results = array();
		foreach ( $ids as $id ) {
			$results[] = array(
				'external_id' => (string) $id,
				'status'      => $status,
			);
		}
		return array( 'results' => $results );
	}

	private function error( $status, $code ) {
		return new WP_Error(
			$code,
			'message for ' . $code,
			array(
				'status'      => $status,
				'retryable'   => SAMOMIND_Client::is_retryable( $status ),
				'retry_after' => 0,
			)
		);
	}

	public function test_full_sync_then_reconcile() {
		$this->content->posts = array(
			1  => true,
			2  => false,
			3  => true,
			10 => true,
		);
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			$this->queued( array( 1, 3, 10 ) ),
			array( 'state' => 'complete', 'cursor' => '10' ),
			array( 'missing' => array(), 'stale' => array( '3' ), 'deleted' => array( '99' ) ),
			$this->queued( array( 3 ), 'unchanged' ),
		);

		$this->sync->start_full_sync();
		$this->assertSame( 'idle', $this->sync->run() );

		$this->assertSame( array( '/sync', '/documents', '/sync', '/reconcile', '/documents' ), $this->endpoints() );
		$calls = $this->client->calls;
		$this->assertSame( 'begin', $calls[0]['payload']['action'] );
		$this->assertSame( array( '1', '3', '10' ), array_column( $calls[1]['payload']['documents'], 'external_id' ) );
		$this->assertSame( '10', $calls[1]['payload']['sync_cursor'] );
		$this->assertSame( 'complete', $calls[2]['payload']['action'] );
		$this->assertNull( $calls[3]['payload']['range_start'] );
		$this->assertNull( $calls[3]['payload']['range_end'] );
		$this->assertSame( array( '1', '10', '3' ), array_column( $calls[3]['payload']['entries'], 'external_id' ) );
		$this->assertSame( array( '3' ), array_column( $calls[4]['payload']['documents'], 'external_id' ) );

		$progress = $this->sync->get_progress();
		$this->assertSame( 'complete', $progress['state'] );
		$this->assertSame( 3, $progress['sent'] );
		$this->assertSame( 3, $progress['accepted'] );
		$this->assertSame( 'complete', $progress['reconcile']['state'] );
		$this->assertSame( 1, $progress['reconcile']['stale'] );
		$this->assertSame( 1, $progress['reconcile']['deleted'] );
		$this->assertSame( 0, $progress['pending'] );
	}

	public function test_after_the_update_every_product_is_sent_once_and_only_products() {
		$this->content->posts    = array(
			1 => true,
			2 => true,
			3 => true,
			4 => true,
		);
		$this->content->types    = array(
			2 => 'product',
			3 => 'product',
			4 => 'post',
		);
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			$this->queued( array( 2, 3 ) ),
			array( 'state' => 'complete', 'cursor' => '3' ),
			array( 'missing' => array(), 'stale' => array(), 'deleted' => array() ),
		);

		$this->sync->maybe_resend_products();
		$this->assertNotSame( SAMOMIND_Sync::CARDS_VERSION, get_option( SAMOMIND_Sync::CARDS_OPTION, '' ), 'Not done before it ran.' );
		$this->assertSame( 'idle', $this->sync->run() );

		$calls = $this->client->calls;
		$this->assertSame( array( '2', '3' ), array_column( $calls[1]['payload']['documents'], 'external_id' ), 'Products only: no page, no post.' );
		$this->assertSame( array( 'product' ), $this->content->last_only );
		$this->assertSame( SAMOMIND_Sync::CARDS_VERSION, get_option( SAMOMIND_Sync::CARDS_OPTION, '' ) );

		// Once: another call, or the hourly run, starts nothing.
		$before = count( $this->client->calls );
		$this->sync->maybe_resend_products();
		$this->assertSame( 'idle', $this->sync->run() );
		$this->assertCount( $before, $this->client->calls );
	}

	public function test_the_reconcile_after_the_product_resend_lists_every_eligible_item_not_only_products() {
		// Samomind deletes what is in range and not listed: a product-only list would remove every page and post.
		$this->content->posts    = array(
			1 => true,
			2 => true,
			3 => true,
			4 => true,
			5 => false,
		);
		$this->content->types    = array(
			2 => 'product',
			3 => 'post',
			4 => 'product',
		);
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			$this->queued( array( 2, 4 ) ),
			array( 'state' => 'complete', 'cursor' => '4' ),
			array( 'missing' => array(), 'stale' => array(), 'deleted' => array() ),
		);

		$this->sync->maybe_resend_products();
		$this->sync->run();

		$this->assertSame( array( '/sync', '/documents', '/sync', '/reconcile' ), $this->endpoints() );
		$reconcile = $this->client->calls[3]['payload'];
		$this->assertSame( array( '1', '2', '3', '4' ), array_column( $reconcile['entries'], 'external_id' ), 'Pages, posts and products, every eligible one.' );
		$this->assertNull( $reconcile['range_start'] );
		$this->assertNull( $reconcile['range_end'], 'The whole range, so nothing outside the list is deleted by mistake.' );
	}

	public function test_the_resend_waits_until_the_site_is_connected() {
		unset( $this->options['samomind_connection'] );
		$this->content->posts = array( 2 => true );
		$this->content->types = array( 2 => 'product' );

		$this->sync->maybe_resend_products();

		$this->assertSame( 'not_connected', $this->sync->run() );
		$this->assertSame( array(), $this->client->calls );
		$this->assertArrayNotHasKey( SAMOMIND_Sync::CARDS_OPTION, $this->options, 'Still to do once it is connected.' );
	}

	public function test_a_failed_resend_is_retried_and_finishes_later() {
		$this->content->posts    = array( 2 => true );
		$this->content->types    = array( 2 => 'product' );
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			$this->error( 503, 'http_503' ),
		);

		$this->sync->maybe_resend_products();
		$this->assertSame( 'retry', $this->sync->run() );
		$this->assertArrayNotHasKey( SAMOMIND_Sync::CARDS_OPTION, $this->options, 'Not marked done while it is failing.' );

		// The run is still the product run: asking again does not start a second one.
		$this->sync->maybe_resend_products();
		$this->assertSame( 'running', $this->sync->get_state()['full']['state'] );

		$queue                           = $this->sync->get_queue();
		$queue['retry']['next_at']       = time() - 1;
		$this->options['samomind_queue'] = $queue;
		$this->client->responses         = array(
			$this->queued( array( 2 ) ),
			array( 'state' => 'complete', 'cursor' => '2' ),
			array( 'missing' => array(), 'stale' => array(), 'deleted' => array() ),
		);
		$this->assertSame( 'idle', $this->sync->run() );
		$this->assertSame( SAMOMIND_Sync::CARDS_VERSION, get_option( SAMOMIND_Sync::CARDS_OPTION, '' ) );
	}

	public function test_a_site_that_does_not_sync_products_has_nothing_to_resend() {
		$this->content->synced_types = array( 'page' );

		$this->sync->maybe_resend_products();

		$this->assertSame( array(), $this->client->calls );
		$this->assertSame( SAMOMIND_Sync::CARDS_VERSION, get_option( SAMOMIND_Sync::CARDS_OPTION, '' ) );
		$this->assertSame( 'idle', $this->sync->get_state()['full']['state'] );
	}

	public function test_a_full_sync_covers_the_resend() {
		$this->content->posts = array( 1 => true );

		$this->sync->start_full_sync();

		$this->assertSame( SAMOMIND_Sync::CARDS_VERSION, get_option( SAMOMIND_Sync::CARDS_OPTION, '' ) );
		$this->assertSame( '', $this->sync->get_state()['full']['only'], 'A full sync sends every type.' );
	}

	public function test_a_resend_does_not_interrupt_a_sync_that_is_running() {
		$this->content->posts = array( 1 => true );
		$this->sync->start_full_sync();
		unset( $this->options[ SAMOMIND_Sync::CARDS_OPTION ] );

		$this->sync->maybe_resend_products();

		$this->assertSame( '', $this->sync->get_state()['full']['only'] );
		$this->assertArrayNotHasKey( SAMOMIND_Sync::CARDS_OPTION, $this->options );
	}

	/**
	 * The begin request carries no run id, so a cursor the server returns may belong to an older
	 * unfinished run. A run the plugin starts never skips items because of it.
	 */
	public function test_a_new_run_sends_every_item_when_the_server_holds_an_old_cursor() {
		$this->content->posts    = array(
			1  => true,
			3  => true,
			10 => true,
		);
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => '3' ),
			$this->queued( array( 1, 3, 10 ) ),
		);

		$this->sync->start_full_sync();
		$this->sync->run();

		$this->assertSame( array( '1', '3', '10' ), array_column( $this->client->calls[1]['payload']['documents'], 'external_id' ) );
	}

	/**
	 * @dataProvider provide_resend_starters
	 */
	public function test_every_kind_of_new_run_starts_at_the_first_item_whatever_cursor_the_server_holds( $starter ) {
		$this->content->posts = array(
			1  => true,
			3  => true,
			10 => true,
		);
		$this->content->types = array(
			1  => 'product',
			3  => 'product',
			10 => 'product',
		);
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => '9' ),
			$this->queued( array( 1, 3, 10 ) ),
		);

		$starter( $this );
		$this->sync->run();

		$this->assertSame( array( '1', '3', '10' ), array_column( $this->client->calls[1]['payload']['documents'], 'external_id' ) );
	}

	public function provide_resend_starters() {
		return array(
			'sync now'              => array(
				function ( $test ) {
					$test->sync_for_test()->start_full_sync();
				},
			),
			'the 0.4.1 product run' => array(
				function ( $test ) {
					$test->forget_the_cards_flag();
					$test->sync_for_test()->maybe_resend_products();
				},
			),
		);
	}

	public function sync_for_test() {
		return $this->sync;
	}

	public function forget_the_cards_flag() {
		unset( $this->options[ SAMOMIND_Sync::CARDS_OPTION ] );
	}

	public function test_the_plugins_own_interrupted_run_carries_on_from_its_own_cursor() {
		$this->content->posts    = array(
			1  => true,
			3  => true,
			10 => true,
		);
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			$this->queued( array( 1, 3, 10 ) ),
		);
		$this->sync->start_full_sync();
		$state                   = $this->options[ SAMOMIND_Sync::STATE_OPTION ];
		$state['full']['begun']  = true;
		$state['full']['cursor'] = 3;
		$this->options[ SAMOMIND_Sync::STATE_OPTION ] = $state;

		$this->sync->run();

		$this->assertSame( array( '10' ), array_column( $this->client->calls[0]['payload']['documents'], 'external_id' ) );
	}

	public function test_a_run_counts_what_it_checked_and_why_some_items_were_not_sendable() {
		$this->content->posts      = array(
			1 => true,
			2 => false,
			3 => true,
			4 => false,
			5 => true,
		);
		$this->content->ineligible = array( 2 );
		$this->client->responses   = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			array(
				'results' => array(
					array( 'external_id' => '1', 'status' => 'queued' ),
					array( 'external_id' => '3', 'status' => 'unchanged' ),
					array( 'external_id' => '5', 'status' => 'refused', 'code' => 'off_site_url' ),
				),
			),
		);

		$this->sync->start_full_sync();
		$this->sync->run();
		$progress = $this->sync->get_progress();

		$this->assertSame( 'complete', $progress['state'] );
		$this->assertSame( 5, $progress['checked'] );
		$this->assertSame( 3, $progress['sent'] );
		$this->assertSame( 2, $progress['not_sendable'] );
		$this->assertSame(
			array(
				'hidden' => 1,
				'gone'   => 1,
			),
			$progress['reasons']
		);
		$this->assertSame( 100, $progress['percent'] );
		$this->assertSame( 'Last full sync: all 5 items checked. 1 changed, 1 unchanged, 1 refused. 2 not sendable.', SAMOMIND_Sync::summary_line( $progress ) );
	}

	public function test_the_status_line_says_nothing_about_not_sendable_items_when_there_are_none() {
		$this->content->posts    = array( 1 => true, 2 => true );
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			$this->queued( array( 1, 2 ), 'unchanged' ),
		);

		$this->sync->start_full_sync();
		$this->sync->run();

		$this->assertSame( 'Last full sync: all 2 items checked. 0 changed, 2 unchanged, 0 refused.', SAMOMIND_Sync::summary_line( $this->sync->get_progress() ) );
	}

	public function test_trailing_items_that_are_not_sendable_still_count_before_the_run_completes() {
		$this->content->posts    = array( 1 => true, 2 => false, 3 => false );
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			$this->queued( array( 1 ) ),
		);

		$this->sync->start_full_sync();
		$this->sync->run();
		$progress = $this->sync->get_progress();

		$this->assertSame( 3, $progress['checked'] );
		$this->assertSame( $progress['total'], $progress['checked'] );
		$this->assertSame( $progress['total_end'], $progress['checked'] );
	}

	public function test_items_added_while_the_run_went_on_are_said_in_one_line() {
		$this->content->posts    = array( 1 => true );
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			$this->queued( array( 1 ) ),
		);
		$this->sync->start_full_sync();
		// Two items appear before the run ends.
		$this->content->posts = array( 1 => true, 0 => true, -1 => true );
		$this->sync->run();

		$this->assertStringContainsString( 'added or removed', SAMOMIND_Sync::summary_line( $this->sync->get_progress() ) );
	}

	public function test_a_run_that_stops_says_so_and_shows_what_it_checked() {
		$this->content->posts    = array( 1 => true, 3 => true );
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			array(
				'results' => array(
					array( 'external_id' => '1', 'status' => 'queued' ),
					array( 'external_id' => '3', 'status' => 'refused', 'code' => 'plan_page_cap' ),
				),
			),
		);
		$this->sync->start_full_sync();
		$this->sync->run();

		$progress = $this->sync->get_progress();
		$this->assertSame( 'stopped', $progress['state'] );
		$this->assertStringStartsWith( 'Last full sync stopped after 2 of 2 items checked.', SAMOMIND_Sync::summary_line( $progress ) );
	}

	private function an_old_run( $state, $only = '' ) {
		$this->options[ SAMOMIND_Sync::STATE_OPTION ] = array(
			'full' => array(
				'state'  => $state,
				'run_id' => 'old-run',
				'cursor' => 9,
				'begun'  => true,
				'total'  => 3,
				'sent'   => 1,
				'only'   => $only,
			),
		);
	}

	public function test_a_site_whose_last_run_came_from_an_older_version_is_repaired_once_by_itself() {
		$this->content->posts = array( 1 => true, 3 => true, 10 => true );
		$this->an_old_run( 'complete' );

		$this->sync->maybe_repair();

		$state = $this->sync->get_state()['full'];
		$this->assertSame( 'running', $state['state'] );
		$this->assertSame( 0, $state['cursor'] );
		$this->assertSame( '', $state['only'] );
		$this->assertSame( SAMOMIND_Sync::REPAIR_VERSION, get_option( SAMOMIND_Sync::REPAIR_OPTION, '' ) );

		// It runs once: after it has finished nothing starts again.
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => '9' ),
			$this->queued( array( 1, 3, 10 ), 'unchanged' ),
		);
		$this->sync->run();
		$calls = count( $this->client->calls );
		$this->sync->maybe_repair();
		$this->sync->run();
		$this->assertSame( 'complete', $this->sync->get_state()['full']['state'] );
		$this->assertSame( array( '1', '3', '10' ), array_column( $this->client->calls[1]['payload']['documents'], 'external_id' ) );
		$this->assertSame( $calls, count( $this->client->calls ), 'No second full run.' );
	}

	public function test_an_older_run_that_never_finished_is_replaced_and_starts_at_the_first_item() {
		$this->content->posts = array( 1 => true, 3 => true, 10 => true );
		$this->an_old_run( 'running' );

		$this->sync->maybe_repair();

		$state = $this->sync->get_state()['full'];
		$this->assertSame( 'running', $state['state'] );
		$this->assertFalse( $state['begun'] );
		$this->assertSame( 0, $state['cursor'] );
		$this->assertNotSame( 'old-run', $state['run_id'] );
	}

	public function test_a_full_run_that_is_already_going_is_the_repair() {
		$this->content->posts = array( 1 => true );
		$this->an_old_run( 'complete' );
		$this->options[ SAMOMIND_Sync::CARDS_OPTION ] = SAMOMIND_Sync::CARDS_VERSION;
		$this->sync->start_full_sync();
		$run_id = $this->sync->get_state()['full']['run_id'];
		unset( $this->options[ SAMOMIND_Sync::REPAIR_OPTION ] );

		$this->sync->maybe_repair();

		$this->assertSame( $run_id, $this->sync->get_state()['full']['run_id'] );
		$this->assertSame( SAMOMIND_Sync::REPAIR_VERSION, get_option( SAMOMIND_Sync::REPAIR_OPTION, '' ) );
	}

	public function test_a_run_of_one_type_that_is_going_does_not_count_as_the_repair() {
		$this->content->posts = array( 1 => true );
		$this->content->types = array( 1 => 'product' );
		$this->an_old_run( 'complete' );
		unset( $this->options[ SAMOMIND_Sync::CARDS_OPTION ] );
		$this->sync->maybe_resend_products();

		$this->sync->maybe_repair();

		$this->assertSame( 'product', $this->sync->get_state()['full']['only'] );
		$this->assertArrayNotHasKey( SAMOMIND_Sync::REPAIR_OPTION, $this->options, 'Looks again when that run has ended.' );
	}

	public function test_the_repair_waits_until_the_site_is_connected_and_skips_a_site_that_never_synced() {
		$this->content->posts = array( 1 => true );
		$this->an_old_run( 'complete' );
		unset( $this->options['samomind_connection'] );
		$this->sync->maybe_repair();
		$this->assertArrayNotHasKey( SAMOMIND_Sync::REPAIR_OPTION, $this->options );

		$this->options['samomind_connection'] = array( 'source_id' => '8c1d2e3f-4a5b-4c6d-8e7f-9a0b1c2d3e4f' );
		unset( $this->options[ SAMOMIND_Sync::STATE_OPTION ] );
		$this->sync->maybe_repair();
		$this->assertSame( 'idle', $this->sync->get_state()['full']['state'] );
		$this->assertSame( SAMOMIND_Sync::REPAIR_VERSION, get_option( SAMOMIND_Sync::REPAIR_OPTION, '' ) );
	}

	public function test_server_error_is_retried_later_with_the_same_key() {
		$this->content->posts    = array( 1 => true );
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			$this->error( 503, 'http_503' ),
		);

		$this->sync->start_full_sync();
		$this->assertSame( 'retry', $this->sync->run() );

		$queue = $this->sync->get_queue();
		$this->assertSame( 1, $queue['retry']['attempts'] );
		$this->assertEqualsWithDelta( time() + 60, $queue['retry']['next_at'], 2 );

		// Before the retry time nothing is sent.
		$this->assertSame( 'retry', $this->sync->run() );
		$this->assertCount( 2, $this->client->calls );

		// After it, the same request goes out with the same Idempotency-Key.
		$queue['retry']['next_at']             = time() - 1;
		$this->options['samomind_queue']       = $queue;
		$this->client->responses               = array( $this->queued( array( 1 ) ) );
		$this->sync->run();

		$this->assertSame( '/documents', $this->client->calls[2]['endpoint'] );
		$this->assertSame( $this->client->calls[1]['key'], $this->client->calls[2]['key'] );
		$this->assertSame( 0, $this->sync->get_queue()['retry']['attempts'] );
	}

	public function test_replay_counts_as_applied() {
		$this->sync->on_transition_post_status( 'publish', 'draft', new WP_Post( array( 'ID' => 5 ) ) );
		$this->content->posts    = array( 5 => true );
		$this->client->responses = array( $this->error( 409, 'duplicate_request' ) );

		$this->wait();
		$this->assertSame( 'idle', $this->sync->run() );

		$this->assertSame( array( '/documents' ), $this->endpoints() );
		$this->assertSame( 0, $this->sync->get_progress()['pending'] );
		$this->assertSame( 0, $this->sync->get_queue()['retry']['attempts'] );
	}

	public function test_page_cap_stops_the_sync_and_shows_the_message() {
		$this->content->posts    = array(
			1 => true,
			2 => true,
		);
		$this->client->responses = array(
			array( 'state' => 'in_progress', 'cursor' => null ),
			array(
				'results' => array(
					array( 'external_id' => '1', 'status' => 'queued' ),
					array( 'external_id' => '2', 'status' => 'refused', 'code' => 'plan_page_cap' ),
				),
			),
		);

		$this->sync->start_full_sync();
		$this->sync->run();

		$progress = $this->sync->get_progress();
		$this->assertSame( 'stopped', $progress['state'] );
		$this->assertStringContainsString( 'plan_page_cap', $progress['message'] );
		$this->assertSame( array( '/sync', '/documents' ), $this->endpoints() );
	}

	public function test_blocking_error_stops_background_work() {
		$this->content->posts    = array( 1 => true );
		$this->client->responses = array( $this->error( 401, 'key_revoked' ) );

		$this->sync->start_full_sync();
		$this->assertSame( 'blocked', $this->sync->run() );
		$this->assertSame( 'blocked', $this->sync->run() );

		$this->assertCount( 1, $this->client->calls );
		$this->assertSame( 'key_revoked', SAMOMIND()->connection->get_block()['code'] );
	}

	public function test_trash_after_publish_sends_a_delete_only() {
		$this->sync->on_transition_post_status( 'publish', 'draft', new WP_Post( array( 'ID' => 5 ) ) );
		$this->sync->on_transition_post_status(
			'trash',
			'publish',
			new WP_Post(
				array(
					'ID'                => 5,
					'post_status'       => 'trash',
					'post_modified_gmt' => '2026-11-02 09:00:00',
				)
			)
		);
		$this->client->responses = array( array( 'results' => array( array( 'external_id' => '5', 'status' => 'queued' ) ) ) );

		$this->wait();
		$this->sync->run();

		$this->assertSame( array( '/documents/delete' ), $this->endpoints() );
		$this->assertSame( array( '5' ), $this->client->calls[0]['payload']['external_ids'] );
	}

	public function test_password_protecting_a_published_post_deletes_it() {
		$this->sync->on_transition_post_status( 'publish', 'publish', new WP_Post( array( 'ID' => 7, 'post_password' => 'x' ) ) );

		$this->assertSame( 'delete', $this->sync->get_queue()['items']['7']['op'] );
	}

	public function test_drafts_never_queue_anything() {
		$this->sync->on_transition_post_status( 'draft', 'draft', new WP_Post( array( 'ID' => 8, 'post_status' => 'draft' ) ) );

		$this->assertSame( array(), $this->sync->get_queue()['items'] );
	}

	public function test_events_are_ignored_when_not_connected() {
		unset( $this->options['samomind_connection'] );

		$this->sync->on_transition_post_status( 'publish', 'draft', new WP_Post( array( 'ID' => 5 ) ) );

		$this->assertSame( array(), $this->sync->get_queue()['items'] );
	}

	public function test_a_rerun_of_the_same_work_builds_the_same_key() {
		$this->sync->on_transition_post_status( 'publish', 'draft', new WP_Post( array( 'ID' => 5 ) ) );
		$this->content->posts = array( 5 => true );

		$this->wait();
		$first  = $this->sync->next_request();
		$second = $this->sync->next_request();

		$this->assertSame( $first['key'], $second['key'] );
		$this->assertSame( $first['payload'], $second['payload'] );
	}

	public function test_dashboard_disconnect_leaves_the_worker_idle_and_never_reconnects() {
		Functions\when( 'get_bloginfo' )->justReturn( '7.1' );
		$this->sync->on_transition_post_status( 'publish', 'draft', new WP_Post( array( 'ID' => 5 ) ) );
		$this->content->posts    = array( 5 => true );
		$this->client->responses = array( $this->error( 409, 'source_disconnected' ) );

		$this->wait();
		$this->assertSame( 'detached', $this->sync->run() );

		// Two more worker ticks and two hourly ticks, with a check-in long overdue.
		$this->options['samomind_connection']['last_checkin_at'] = 0;
		$this->assertSame( 'not_connected', $this->sync->run() );
		$this->sync->on_hourly();
		$this->assertSame( 'not_connected', $this->sync->run() );
		$this->sync->on_hourly();

		$this->assertSame( array( '/documents' ), $this->endpoints() );
		$connection = SAMOMIND()->connection;
		$this->assertFalse( $connection->is_connected() );
		$this->assertSame( 'source_disconnected', $connection->get_block()['code'] );
		$this->assertSame( 'Disconnected from the Samomind dashboard.', $connection->get_block()['message'] );
		$this->assertSame( array(), $this->sync->get_queue()['items'] );
		$this->assertFalse( $this->sync->has_work() );
	}

	public function test_unknown_source_on_checkin_detaches_without_reconnecting() {
		Functions\when( 'get_bloginfo' )->justReturn( '7.1' );
		$this->client->responses = array( $this->error( 404, 'unknown_source' ) );

		$result = SAMOMIND()->connection->checkin( false );

		$this->assertSame( 'unknown_source', $result->get_error_code() );
		$this->assertSame( array( '/checkin' ), $this->endpoints() );
		$this->assertFalse( SAMOMIND()->connection->is_connected() );
		$this->assertSame( 'unknown_source', SAMOMIND()->connection->get_block()['code'] );
	}

	public function test_status_page_refresh_checks_in_once_a_minute() {
		Functions\when( 'get_bloginfo' )->justReturn( '7.1' );
		$counter = 0;
		Functions\when( 'wp_generate_uuid4' )->alias(
			function () use ( &$counter ) {
				return 'uuid-' . ( ++$counter );
			}
		);
		$this->client->responses = array( array( 'status' => 'active', 'checkin_interval_seconds' => 86400 ) );
		$this->options['samomind_connection']['last_checkin_at'] = 1000;

		$first  = SAMOMIND()->connection->refresh_status();
		$second = SAMOMIND()->connection->refresh_status();

		$this->assertSame( 'active', $first['status'] );
		$this->assertNull( $second );
		$this->assertSame( array( '/checkin' ), $this->endpoints() );
		// It does not move the daily check-in, so the daily reconcile still runs.
		$this->assertSame( 1000, SAMOMIND()->connection->get_state()['last_checkin_at'] );

		// A minute later it checks in again, with a fresh key.
		$this->options['samomind_connection']['status_checked_at'] = time() - 61;
		SAMOMIND()->connection->refresh_status();
		$this->assertSame( array( '/checkin', '/checkin' ), $this->endpoints() );
		$this->assertNotSame( $this->client->calls[0]['key'], $this->client->calls[1]['key'] );
	}

	public function test_status_page_refresh_shows_a_dashboard_disconnect_and_never_connects() {
		Functions\when( 'get_bloginfo' )->justReturn( '7.1' );
		$this->client->responses = array( $this->error( 409, 'source_disconnected' ) );

		$result = SAMOMIND()->connection->refresh_status();

		$this->assertSame( 'source_disconnected', $result->get_error_code() );
		$this->assertFalse( SAMOMIND()->connection->is_connected() );
		$this->assertSame( 'Disconnected from the Samomind dashboard.', SAMOMIND()->connection->get_block()['message'] );

		// Not connected any more: loading the page again sends nothing.
		$this->assertNull( SAMOMIND()->connection->refresh_status() );
		$this->assertSame( array( '/checkin' ), $this->endpoints() );
	}

	public function test_status_page_refresh_handles_a_deleted_source() {
		Functions\when( 'get_bloginfo' )->justReturn( '7.1' );
		$this->client->responses = array( $this->error( 404, 'unknown_source' ) );

		SAMOMIND()->connection->refresh_status();

		$this->assertFalse( SAMOMIND()->connection->is_connected() );
		$this->assertSame( 'unknown_source', SAMOMIND()->connection->get_block()['code'] );
		$this->assertSame( array( '/checkin' ), $this->endpoints() );
	}

	public function test_status_page_refresh_stays_quiet_after_a_key_problem() {
		$this->options['samomind_connection']['blocked'] = array( 'code' => 'key_revoked', 'message' => 'x', 'at' => 1 );

		$this->assertNull( SAMOMIND()->connection->refresh_status() );
		$this->assertSame( array(), $this->endpoints() );
	}

	private function pushed_texts() {
		$texts = array();
		foreach ( $this->client->calls as $call ) {
			if ( '/documents' === $call['endpoint'] ) {
				foreach ( $call['payload']['documents'] as $document ) {
					$texts[] = $document['external_id'] . ':' . $document['text'];
				}
			}
		}
		return $texts;
	}

	public function test_a_rest_save_queues_the_id_and_pushes_the_new_content() {
		$this->content->posts = array( 5 => true );
		$this->content->texts = array( 5 => 'New sentence from the block editor' );

		$this->sync->on_after_insert_post( 5, new WP_Post( array( 'ID' => 5 ) ), true, new WP_Post( array( 'ID' => 5 ) ) );

		$queue = $this->sync->get_queue();
		$this->assertSame( array( 'op', 'event', 'due' ), array_keys( $queue['items']['5'] ) );

		$this->wait();
		$this->sync->run();

		$this->assertSame( array( '5:New sentence from the block editor' ), $this->pushed_texts() );
	}

	public function test_an_elementor_style_meta_save_queues_and_pushes_the_new_content() {
		$this->content->posts = array( 6 => true );
		$this->content->texts = array( 6 => 'Text with the new unique word zebra' );

		$this->sync->on_post_meta_change( 11, 6, '_elementor_data' );
		$this->assertArrayHasKey( '6', $this->sync->get_queue()['items'] );

		$this->wait();
		$this->sync->run();

		$this->assertSame( array( '6:Text with the new unique word zebra' ), $this->pushed_texts() );
	}

	public function test_a_beaver_builder_meta_save_queues_and_pushes_the_new_content() {
		$this->content->posts = array( 7 => true );
		$this->content->texts = array( 7 => 'Beaver layout with the word giraffe' );

		$this->sync->on_post_meta_change( 12, 7, '_fl_builder_data' );

		$this->wait();
		$this->sync->run();

		$this->assertSame( array( '7:Beaver layout with the word giraffe' ), $this->pushed_texts() );
	}

	public function test_other_meta_keys_queue_nothing() {
		$this->sync->on_post_meta_change( 13, 8, '_edit_lock' );
		$this->sync->on_post_meta_change( 14, 8, '_fl_builder_draft' );

		$this->assertSame( array(), $this->sync->get_queue()['items'] );
	}

	public function test_three_saves_within_the_wait_make_one_push_of_the_last_content() {
		$this->content->posts = array( 9 => true );

		$this->content->texts = array( 9 => 'first' );
		$this->sync->on_after_insert_post( 9, new WP_Post( array( 'ID' => 9 ) ), true );
		$this->wait( 10 );
		$this->content->texts = array( 9 => 'second' );
		$this->sync->on_post_meta_change( 1, 9, '_elementor_data' );
		$this->wait( 10 );
		$this->content->texts = array( 9 => 'third and final' );
		$this->sync->on_after_insert_post( 9, new WP_Post( array( 'ID' => 9 ) ), true );

		// 25 seconds after the first save but only 10 after the last: not yet.
		$this->wait( 10 );
		$this->assertSame( 'more', $this->sync->run() );
		$this->assertSame( array(), $this->client->calls );
		$this->assertCount( 1, $this->sync->get_queue()['items'] );

		$this->wait( 25 );
		$this->sync->run();

		$this->assertSame( array( '9:third and final' ), $this->pushed_texts() );
		$this->assertSame( 0, $this->sync->get_progress()['pending'] );
	}

	public function test_an_early_worker_run_does_not_send_a_post_a_builder_is_still_saving() {
		// The live bug: the post is saved, the worker runs a few seconds
		// later, the builder writes its layout after that.
		$this->content->posts = array( 10 => true );
		$this->content->texts = array( 10 => 'old text' );

		$this->sync->on_transition_post_status( 'publish', 'publish', new WP_Post( array( 'ID' => 10 ) ) );
		$this->wait( 5 );
		$this->assertSame( 'more', $this->sync->run() );
		$this->assertSame( array(), $this->client->calls );

		$this->content->texts = array( 10 => 'new text from the builder' );
		$this->sync->on_post_meta_change( 2, 10, '_elementor_data' );
		$this->wait( 31 );
		$this->sync->run();

		$this->assertSame( array( '10:new text from the builder' ), $this->pushed_texts() );
	}

	public function test_a_meta_only_save_gets_a_new_idempotency_key() {
		// Same post modified time both times: the key must still differ,
		// or the server would replay the first request and drop the second.
		$this->content->posts = array( 11 => true );

		$this->sync->on_post_meta_change( 1, 11, '_elementor_data' );
		$this->wait();
		$this->sync->run();
		$this->sync->on_post_meta_change( 2, 11, '_elementor_data' );
		$this->wait();
		$this->sync->run();

		$this->assertCount( 2, $this->client->calls );
		$this->assertNotSame( $this->client->calls[0]['key'], $this->client->calls[1]['key'] );
	}

	public function test_the_wait_can_be_changed_with_a_filter() {
		\Brain\Monkey\Filters\expectApplied( 'SAMOMIND/sync/debounce_seconds' )->andReturn( 0 );
		$this->content->posts = array( 12 => true );

		$this->sync->on_after_insert_post( 12, new WP_Post( array( 'ID' => 12 ) ), true );
		$this->sync->run();

		$this->assertSame( array( '/documents' ), $this->endpoints() );
	}

	public function test_a_trashed_post_is_deleted_after_its_wait_and_a_draft_save_is_ignored() {
		$draft = new WP_Post( array( 'ID' => 13, 'post_status' => 'draft' ) );
		$this->sync->on_after_insert_post( 13, $draft, true, $draft );
		$this->assertSame( array(), $this->sync->get_queue()['items'] );

		$trashed = new WP_Post( array( 'ID' => 14, 'post_status' => 'trash' ) );
		$this->sync->on_after_insert_post( 14, $trashed, true, new WP_Post( array( 'ID' => 14 ) ) );
		$this->assertSame( 'delete', $this->sync->get_queue()['items']['14']['op'] );
	}

	public function test_unticking_a_type_queues_deletes_in_batches() {
		$this->content->published_by_type = array(
			'book'  => range( 1, 501 ),
			'event' => array( 900 ),
		);
		$this->client->responses          = array( array( 'results' => array() ), array( 'results' => array() ) );

		$this->sync->on_post_types_updated( array( 'event', 'book' ), array( 'event' ) );

		// The change is stored as one small job: no post is read and no list is written yet.
		$this->assertSame( array(), $this->sync->get_queue()['items'] );
		$this->assertCount( 1, $this->options[ SAMOMIND_Sync::JOBS_OPTION ] );
		$this->assertTrue( $this->sync->has_work() );

		$this->sync->run();

		$sent = array();
		foreach ( $this->client->calls as $call ) {
			$this->assertSame( '/documents/delete', $call['endpoint'] );
			$sent = array_merge( $sent, $call['payload']['external_ids'] );
		}
		$this->assertCount( 501, $sent );
		$this->assertNotContains( '900', $sent );
		$this->assertContains( '1', $sent );
		$this->assertContains( '501', $sent );
		$this->assertSame( 0, $this->sync->get_progress()['pending'] );
		$this->assertFalse( $this->sync->has_type_jobs() );
	}

	public function test_a_type_change_is_queued_a_page_at_a_time() {
		$this->content->published_by_type = array( 'book' => range( 1, 3000 ) );
		$this->client->responses          = array();

		$this->sync->on_post_types_updated( array( 'book' ), array() );

		$longest = 0;
		$sent    = 0;
		for ( $guard = 0; $guard < 100 && $this->sync->has_work(); $guard++ ) {
			$request = $this->sync->next_request();
			$longest = max( $longest, count( $this->sync->get_queue()['items'] ) );
			if ( null === $request ) {
				break;
			}
			$sent += count( $request['payload']['external_ids'] );
			// What the API answering would do: take the sent items off the queue.
			$queue = $this->sync->get_queue();
			foreach ( $request['events'] as $external_id => $event ) {
				unset( $queue['items'][ $external_id ] );
			}
			$this->options[ SAMOMIND_Sync::QUEUE_OPTION ] = $queue;
		}

		$this->assertSame( 3000, $sent );
		// The queue option is never longer than one page plus what a delete request takes (500).
		$this->assertLessThanOrEqual( 2 * SAMOMIND_Sync::FEED_CHUNK, $longest );
	}

	public function test_reticking_a_type_does_not_queue_hidden_or_excluded_items() {
		$this->content->published_by_type = array( 'book' => range( 1, 10 ) );
		$this->content->ineligible        = array( 3, 4 );

		$this->sync->on_post_types_updated( array(), array( 'book' ) );
		$this->sync->next_request();

		$ids = array_map( 'intval', array_keys( $this->sync->get_queue()['items'] ) );
		sort( $ids );
		$this->assertSame( array( 1, 2, 5, 6, 7, 8, 9, 10 ), $ids );
	}

	private function existing_site() {
		// A connected 0.3.2 site: no saved selection, one old exclusion.
		$this->options['samomind_excluded_post_types'] = array( 'event' );
		$this->content->published_by_type              = array(
			'book'  => range( 1, 50 ),
			'event' => array( 900 ),
		);
		Functions\when( 'get_post_types' )->justReturn( array( 'book' => 'book', 'event' => 'event' ) );
		$GLOBALS['samomind_test_plugin']->helpers = new SAMOMIND_Helpers();
	}

	public function test_saving_an_existing_sites_form_without_changes_queues_no_delete() {
		$this->existing_site();

		// The form showed post, page, book ticked and posted exactly that.
		$this->sync->on_post_types_added( 'samomind_post_types', array( 'post', 'page', 'book' ) );

		$this->assertSame( array(), $this->sync->get_queue()['items'] );
		$this->assertSame( array(), $this->client->calls );
	}

	public function test_unticking_one_type_on_an_existing_site_deletes_only_that_type() {
		$this->existing_site();

		$this->sync->on_post_types_added( 'samomind_post_types', array( 'post', 'page' ) );
		$this->sync->next_request();

		$items = $this->sync->get_queue()['items'];
		$this->assertCount( 50, $items );
		$this->assertArrayNotHasKey( '900', $items );
		$this->assertSame( 'delete', $items['1']['op'] );
	}

	public function test_untick_then_retick_queues_deletes_then_pushes() {
		$this->content->posts             = array(
			1 => true,
			2 => true,
		);
		$this->content->published_by_type = array( 'book' => array( 1, 2 ) );
		$this->client->responses          = array( $this->queued( array( 1, 2 ) ), $this->queued( array( 1, 2 ) ) );

		// Untick: deletes go out.
		$this->sync->on_post_types_updated( array( 'book' ), array() );
		$this->sync->run();
		// Tick again: pushes for the same items go out at once, without a reconcile.
		$this->sync->on_post_types_updated( array(), array( 'book' ) );
		$this->sync->next_request();
		$this->assertSame( 'push', $this->sync->get_queue()['items']['1']['op'] );
		$this->sync->run();

		$this->assertSame( array( '/documents/delete', '/documents' ), $this->endpoints() );
		$this->assertSame( array( '1', '2' ), array_column( $this->client->calls[1]['payload']['documents'], 'external_id' ) );
		$this->assertSame( 0, $this->sync->get_progress()['pending'] );
		$this->assertNotSame( $this->client->calls[0]['key'], $this->client->calls[1]['key'] );
	}

	public function test_a_retick_before_the_deletes_were_sent_replaces_them() {
		$this->content->posts             = array( 1 => true );
		$this->content->published_by_type = array( 'book' => array( 1 ) );
		$this->client->responses          = array( $this->queued( array( 1 ) ) );

		$this->sync->on_post_types_updated( array( 'book' ), array() );
		$this->sync->on_post_types_updated( array(), array( 'book' ) );
		$this->sync->run();

		$this->assertSame( array( '/documents' ), $this->endpoints() );
	}

	public function test_a_retick_queues_nothing_while_not_connected() {
		unset( $this->options['samomind_connection'] );
		$this->content->published_by_type = array( 'book' => array( 1, 2 ) );

		$this->sync->on_post_types_updated( array(), array( 'book' ) );

		$this->assertSame( array(), $this->sync->get_queue()['items'] );
	}

	public function test_reconcile_after_a_retick_pushes_the_items_the_server_lacks() {
		// The untick's deletes went out earlier; the server now lists both
		// items as missing because their rows are marked deleted.
		$this->content->posts    = array(
			1 => true,
			2 => true,
		);
		$this->client->responses = array(
			array( 'missing' => array( '1', '2' ), 'stale' => array(), 'deleted' => array() ),
			$this->queued( array( 1, 2 ) ),
		);

		$this->sync->request_reconcile( 'manual-1' );
		$this->sync->run();

		$this->assertSame( array( '/reconcile', '/documents' ), $this->endpoints() );
		$this->assertSame( array( '1', '2' ), array_column( $this->client->calls[1]['payload']['documents'], 'external_id' ) );
		$this->assertSame( 2, $this->sync->get_progress()['reconcile']['missing'] );
	}

	public function test_unticking_while_not_connected_queues_nothing() {
		unset( $this->options['samomind_connection'] );
		$this->content->published_by_type = array( 'book' => array( 1, 2 ) );

		$this->sync->on_post_types_updated( array( 'book' ), array() );

		$this->assertSame( array(), $this->sync->get_queue()['items'] );
	}

	public function test_reconcile_pages_over_the_entry_cap() {
		$this->content->posts = array_fill_keys( range( 1, 5003 ), true );
		$ids                  = array_map( 'strval', range( 1, 5003 ) );
		usort( $ids, 'strcmp' );
		$this->client->responses = array(
			array( 'missing' => array( '42' ), 'stale' => array(), 'deleted' => array() ),
			$this->queued( array( 42 ) ),
			array( 'missing' => array(), 'stale' => array( '999' ), 'deleted' => array( '7777' ) ),
			$this->queued( array( 999 ) ),
		);

		$this->sync->request_reconcile( 'test-run' );
		$this->assertSame( 'idle', $this->sync->run() );

		$this->assertSame( array( '/reconcile', '/documents', '/reconcile', '/documents' ), $this->endpoints() );
		$first  = $this->client->calls[0];
		$second = $this->client->calls[2];

		// Page 1: open start, closed end at the 5000th id in byte order.
		$this->assertNull( $first['payload']['range_start'] );
		$this->assertSame( $ids[4999], $first['payload']['range_end'] );
		$this->assertSame( array_slice( $ids, 0, 5000 ), array_column( $first['payload']['entries'], 'external_id' ) );

		// Page 2: starts after page 1's end (exclusive), open end, the last 3 ids.
		$this->assertSame( $ids[4999], $second['payload']['range_start'] );
		$this->assertNull( $second['payload']['range_end'] );
		$this->assertSame( array_slice( $ids, 5000 ), array_column( $second['payload']['entries'], 'external_id' ) );

		// Each page has its own key; missing and stale items were pushed.
		$this->assertNotSame( $first['key'], $second['key'] );
		$this->assertSame( array( '42' ), array_column( $this->client->calls[1]['payload']['documents'], 'external_id' ) );
		$this->assertSame( array( '999' ), array_column( $this->client->calls[3]['payload']['documents'], 'external_id' ) );

		$reconcile = $this->sync->get_progress()['reconcile'];
		$this->assertSame( 'complete', $reconcile['state'] );
		$this->assertSame( 1, $reconcile['missing'] );
		$this->assertSame( 1, $reconcile['stale'] );
		$this->assertSame( 1, $reconcile['deleted'] );
	}

	/**
	 * What a WooCommerce stock or price change fires, per scenario of the
	 * 7.6.l investigation (the number is that report's). Each is a change
	 * that never runs wp_after_insert_post or transition_post_status.
	 */
	public function shop_change_scenarios() {
		$product   = function ( $id ) {
			return new SAMOMIND_Fake_Shop_Product( $id );
		};
		return array(
			'1b an order empties a simple product'          => array( array( array( 'woocommerce_product_set_stock', 'obj' ), array( 'woocommerce_product_set_stock_status', 'id' ), array( 'woocommerce_update_product', 'id' ) ) ),
			'1d orders empty both variations of a product'  => array( array( array( 'woocommerce_variation_set_stock', 'variation' ), array( 'woocommerce_variation_set_stock_status', 'variation-id' ) ) ),
			'2a a cancelled order restores stock'           => array( array( array( 'woocommerce_product_set_stock', 'obj' ) ) ),
			'2b a refund restocks'                          => array( array( array( 'woocommerce_product_set_stock', 'obj' ), array( 'woocommerce_product_set_stock_status', 'id' ) ) ),
			'3c a variation saved on the product screen'    => array( array( array( 'woocommerce_ajax_save_product_variations', 'id' ) ) ),
			'5b/5c a scheduled sale starts or ends'         => array( array( array( 'woocommerce_update_product', 'id' ) ) ),
			'6 the CSV importer'                            => array( array( array( 'woocommerce_update_product', 'id' ) ) ),
			'7 a REST price and stock update'               => array( array( array( 'woocommerce_update_product', 'id' ), array( 'woocommerce_product_set_stock', 'obj' ) ) ),
			'8 wc_update_product_stock() from an ERP'       => array( array( array( 'woocommerce_product_set_stock', 'obj' ), array( 'woocommerce_product_set_stock_status', 'id' ) ) ),
			'9 a sale price on one variation'               => array( array( array( 'woocommerce_update_product_variation', 'variation-id' ) ) ),
		);
	}

	/**
	 * @dataProvider shop_change_scenarios
	 */
	public function test_a_shop_change_is_pushed_within_the_wait( array $fired ) {
		$this->content->posts = array( 50 => true, 51 => true );
		$this->content->texts = array( 50 => 'Mug, in stock', 51 => 'Shirt' );
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return 51 === (int) $id ? new WP_Post( array( 'ID' => 51, 'post_type' => 'product_variation', 'post_parent' => 50 ) ) : new WP_Post( array( 'ID' => $id, 'post_type' => 'product' ) );
			}
		);

		foreach ( $fired as $hook ) {
			switch ( $hook[1] ) {
				case 'obj':
					$this->sync->on_shop_product_change( new SAMOMIND_Fake_Shop_Product( 50 ) );
					break;
				case 'variation':
					$this->sync->on_shop_product_change( new SAMOMIND_Fake_Shop_Product( 51 ) );
					break;
				case 'variation-id':
					$this->sync->on_shop_product_change( 51 );
					break;
				default:
					$this->sync->on_shop_product_change( 50 );
			}
		}

		$this->assertSame( array( '50' ), array_map( 'strval', array_keys( $this->sync->get_queue()['items'] ) ) );
		$this->assertSame( 'push', $this->sync->get_queue()['items']['50']['op'] );

		// Not before the wait is over, then in one push.
		$this->wait( 10 );
		$this->sync->run();
		$this->assertSame( array(), $this->client->calls );
		$this->wait( 25 );
		$this->sync->run();
		$this->assertSame( array( '50:Mug, in stock' ), $this->pushed_texts() );
	}

	public function test_a_variation_change_queues_the_parent_product() {
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return 61 === (int) $id ? new WP_Post( array( 'ID' => 61, 'post_type' => 'product_variation', 'post_parent' => 60 ) ) : new WP_Post( array( 'ID' => $id, 'post_type' => 'product' ) );
			}
		);

		$this->sync->on_shop_product_change( new SAMOMIND_Fake_Shop_Product( 61 ) );

		$this->assertSame( array( '60' ), array_map( 'strval', array_keys( $this->sync->get_queue()['items'] ) ) );
	}

	public function test_repeated_changes_to_one_product_collapse_into_one_push() {
		// An order line fires set_stock, set_stock_status and update_product
		// within milliseconds; a second order a few seconds later restarts the wait.
		$this->content->posts = array( 70 => true );
		$this->content->texts = array( 70 => 'Cap' );
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return new WP_Post( array( 'ID' => $id, 'post_type' => 'product' ) );
			}
		);

		$this->sync->on_shop_product_change( new SAMOMIND_Fake_Shop_Product( 70 ) );
		$this->sync->on_shop_product_change( 70 );
		$this->sync->on_shop_product_change( 70 );
		$this->wait( 20 );
		$this->sync->on_shop_product_change( new SAMOMIND_Fake_Shop_Product( 70 ) );
		$this->wait( 20 );
		$this->sync->run();
		$this->assertSame( array(), $this->client->calls, 'The second order restarted the wait.' );

		$this->wait( 15 );
		$this->sync->run();

		$this->assertSame( array( '70:Cap' ), $this->pushed_texts() );
		$this->assertCount( 1, $this->client->calls );
		$this->assertSame( 0, $this->sync->get_progress()['pending'] );
	}

	public function test_a_draft_product_or_an_untracked_type_is_not_queued() {
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return 81 === (int) $id
					? new WP_Post( array( 'ID' => 81, 'post_type' => 'product', 'post_status' => 'draft' ) )
					: new WP_Post( array( 'ID' => $id, 'post_type' => 'product' ) );
			}
		);
		$this->content->untracked_types = array( 'product' );

		$this->sync->on_shop_product_change( 81 );
		$this->sync->on_shop_product_change( 82 );

		$this->assertSame( array(), $this->sync->get_queue()['items'] );
	}

	public function test_a_published_product_that_stopped_being_eligible_is_deleted() {
		// A product turned hidden by a change that skipped the save hooks
		// (REST, the importer): Samomind may hold it, so it is removed.
		$this->content->ineligible = array( 90 );
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return new WP_Post( array( 'ID' => $id, 'post_type' => 'product' ) );
			}
		);

		$this->sync->on_shop_product_change( 90 );

		$this->assertSame( 'delete', $this->sync->get_queue()['items']['90']['op'] );
	}

	public function test_a_zero_or_unknown_product_id_queues_nothing() {
		Functions\when( 'get_post' )->justReturn( null );

		$this->sync->on_shop_product_change( 0 );
		$this->sync->on_shop_product_change( 12345 );
		$this->sync->on_shop_product_change( null );

		$this->assertSame( array(), $this->sync->get_queue()['items'] );
	}
}
