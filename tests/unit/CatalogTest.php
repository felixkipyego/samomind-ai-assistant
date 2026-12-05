<?php
/**
 * The catalog handshake: what Samomind advertised, what is added to a
 * request while it is, and the way back when a request carrying it is
 * refused (docs/CATALOG_CONTRACT.md 5.2, A4 and A5).
 *
 * @package SAMOMIND
 */

use Brain\Monkey\Functions;

/**
 * Client that answers from a script and keeps every body it was sent.
 */
class SAMOMIND_Catalog_Fake_Client extends SAMOMIND_Client {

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
 * Log that keeps what it is told.
 */
class SAMOMIND_Catalog_Fake_Log {

	public $rows = array();

	public function add( $endpoint, $status, $code ) {
		$this->rows[] = array( $endpoint, $status, $code );
	}
}

class CatalogTest extends SAMOMIND_TestCase {

	/**
	 * @var array
	 */
	private $options = array();

	/**
	 * @var SAMOMIND_Catalog
	 */
	private $catalog;

	/**
	 * @var SAMOMIND_Catalog_Fake_Log
	 */
	private $log;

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

		// A shop address that is not https: the catalog cannot be built for it, whatever else is defined in this process.
		Functions\when( 'home_url' )->justReturn( 'http://shop.example' );

		$this->catalog = new SAMOMIND_Catalog();
		$this->log     = new SAMOMIND_Catalog_Fake_Log();
		$GLOBALS['samomind_test_plugin'] = (object) array(
			'catalog' => $this->catalog,
			'log'     => $this->log,
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['samomind_test_plugin'] );
		parent::tearDown();
	}

	private function advertise( $resend = false ) {
		$this->catalog->read_advertisement(
			array(
				'catalog' => array(
					'api'    => array( '1' ),
					'resend' => $resend,
				),
			)
		);
	}

	private function refused( $status = 422, $code = 'validation_error' ) {
		return new WP_Error(
			$code,
			'refused',
			array(
				'status'      => $status,
				'retryable'   => false,
				'retry_after' => 0,
			)
		);
	}

	public function test_nothing_is_advertised_until_a_response_says_so() {
		$state = $this->catalog->get_state();
		$this->assertFalse( $state['api'] );
		$this->assertArrayNotHasKey( SAMOMIND_Catalog::OPTION, $this->options );

		$this->catalog->read_advertisement( array( 'status' => 'active' ) );
		$this->assertFalse( $this->catalog->get_state()['api'] );
	}

	public function test_an_advertised_api_one_is_stored_with_the_resend_flag() {
		$this->advertise( true );

		$state = $this->catalog->get_state();
		$this->assertTrue( $state['api'] );
		$this->assertTrue( $state['resend'] );
		$this->assertSame( 'pending', $state['resend_state'] );
	}

	public function test_a_version_this_plugin_does_not_speak_is_not_an_advertisement() {
		$this->catalog->read_advertisement( array( 'catalog' => array( 'api' => array( '2' ), 'resend' => false ) ) );
		$this->assertFalse( $this->catalog->get_state()['api'] );

		$this->catalog->read_advertisement( array( 'catalog' => array( 'api' => array( 2, '1' ), 'resend' => false ) ) );
		$this->assertTrue( $this->catalog->get_state()['api'], 'A list that includes "1" counts, whatever else it lists.' );
	}

	public function test_a_response_without_the_field_withdraws_the_advertisement() {
		$this->advertise();
		$this->assertTrue( $this->catalog->get_state()['api'] );

		$this->catalog->read_advertisement( array( 'status' => 'active' ) );

		$this->assertFalse( $this->catalog->get_state()['api'] );
		$this->assertArrayNotHasKey( SAMOMIND_Catalog::OPTION, $this->options );
	}

	public function test_an_error_says_nothing_about_what_is_advertised() {
		$this->advertise();
		$this->catalog->read_advertisement( $this->refused( 500, 'server_error' ) );
		$this->assertFalse( $this->catalog->get_state()['api'], 'An error is not a response that carries the field: the caller does not read it.' );
	}

	public function test_the_resend_goes_pending_running_done_and_the_backend_clearing_it_resets_it() {
		$this->advertise( true );
		$this->assertSame( 'pending', $this->catalog->get_state()['resend_state'] );

		$this->catalog->mark_resend_running();
		$this->assertSame( 'running', $this->catalog->get_state()['resend_state'] );

		// A run that began without the catalog does not count.
		$this->catalog->note_full_sync_done( false );
		$this->assertSame( 'running', $this->catalog->get_state()['resend_state'] );

		$this->catalog->note_full_sync_done( true );
		$this->assertSame( 'done', $this->catalog->get_state()['resend_state'] );

		// The backend still asks while it has not seen resend_done: nothing starts again.
		$this->advertise( true );
		$this->assertSame( 'done', $this->catalog->get_state()['resend_state'] );

		// It stopped asking: a later "true" is a new resend.
		$this->advertise( false );
		$this->assertSame( 'none', $this->catalog->get_state()['resend_state'] );
		$this->advertise( true );
		$this->assertSame( 'pending', $this->catalog->get_state()['resend_state'] );
	}

	public function test_a_refusal_withdraws_the_catalog_and_resends_once_without_it() {
		$this->advertise();
		$client            = new SAMOMIND_Catalog_Fake_Client();
		$client->responses = array( $this->refused(), array( 'results' => array() ) );
		$payload           = array(
			'source_id'    => 'src',
			'catalog_shop' => array( 'currency' => 'KES' ),
			'documents'    => array(
				array(
					'external_id' => '5',
					'catalog'     => array( 'v' => 1 ),
				),
			),
		);

		$result = $this->catalog->post( $client, '/documents', $payload, 'push-key-0001' );

		$this->assertSame( array( 'results' => array() ), $result );
		$this->assertCount( 2, $client->calls );
		$this->assertTrue( SAMOMIND_Catalog::carries_catalog( $client->calls[0]['payload'] ) );
		$this->assertFalse( SAMOMIND_Catalog::carries_catalog( $client->calls[1]['payload'] ) );
		$this->assertSame( '5', $client->calls[1]['payload']['documents'][0]['external_id'] );
		$this->assertNotSame( $client->calls[0]['key'], $client->calls[1]['key'], 'A different body gets its own key.' );
		$this->assertFalse( $this->catalog->get_state()['api'], 'The advertisement is forgotten.' );
		$this->assertSame( array( array( '/documents', 0, 'catalog_withdrawn' ) ), $this->log->rows, 'One line, no data.' );
	}

	public function test_a_second_refusal_is_not_retried_again() {
		$this->advertise();
		$client            = new SAMOMIND_Catalog_Fake_Client();
		$client->responses = array( $this->refused(), $this->refused() );

		$result = $this->catalog->post( $client, '/documents', array( 'source_id' => 'x', 'catalog_shop' => array( 'currency' => 'KES' ) ), 'push-key-0002' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertCount( 2, $client->calls, 'One resend, no loop.' );
	}

	public function test_only_a_validation_refusal_of_a_request_that_carries_catalog_fields_is_resent() {
		$this->advertise();

		// A request without catalog fields: the refusal is not about them.
		$client            = new SAMOMIND_Catalog_Fake_Client();
		$client->responses = array( $this->refused() );
		$this->catalog->post( $client, '/documents', array( 'source_id' => 'x', 'documents' => array() ), 'push-key-0003' );
		$this->assertCount( 1, $client->calls );
		$this->assertTrue( $this->catalog->get_state()['api'] );

		// A server error or an authentication failure is not a validation refusal.
		foreach ( array( array( 500, 'server_error' ), array( 401, 'invalid_signature' ), array( 413, 'body_too_large' ) ) as $case ) {
			$client            = new SAMOMIND_Catalog_Fake_Client();
			$client->responses = array( $this->refused( $case[0], $case[1] ) );
			$this->catalog->post( $client, '/documents', array( 'source_id' => 'x', 'catalog_shop' => array( 'currency' => 'KES' ) ), 'push-key-0004' );
			$this->assertCount( 1, $client->calls, $case[1] );
			$this->assertTrue( $this->catalog->get_state()['api'], $case[1] );
		}

		// A 400 is a validation refusal too.
		$client            = new SAMOMIND_Catalog_Fake_Client();
		$client->responses = array( $this->refused( 400, 'invalid_body' ), array() );
		$this->catalog->post( $client, '/connect', array( 'capabilities' => array( 'catalog' => array( 'api' => 1 ) ) ), 'connect-key-0001' );
		$this->assertCount( 2, $client->calls );
		$this->assertArrayNotHasKey( 'capabilities', $client->calls[1]['payload'] );
	}

	public function test_catalog_fields_come_back_only_after_a_later_response_advertises_them() {
		$this->advertise();
		$client            = new SAMOMIND_Catalog_Fake_Client();
		$client->responses = array( $this->refused(), array() );
		$this->catalog->post( $client, '/checkin', array( 'source_id' => 'x', 'catalog_shop' => array( 'currency' => 'KES' ) ), 'checkin-key-0001' );

		$this->assertFalse( $this->catalog->is_active() );
		$this->assertSame( array( 'source_id' => 'x' ), $this->catalog->augment_request( array( 'source_id' => 'x' ) ) );
		$this->assertSame( array( 'source_id' => 'x' ), $this->catalog->augment_push( array( 'source_id' => 'x' ) ) );

		// Offered again: it is active, and every product is sent again, because the ones sent meanwhile had no catalog part.
		$this->advertise();
		$this->assertTrue( $this->catalog->get_state()['api'] );
		$this->assertSame( 'pending', $this->catalog->get_state()['resend_state'] );
	}

	public function test_without_catalog_removes_every_catalog_field_and_nothing_else() {
		$body = array(
			'source_id'    => 'src',
			'capabilities' => array(
				'orders'  => array( 'enabled' => true ),
				'catalog' => array( 'api' => 1 ),
			),
			'catalog_shop' => array( 'currency' => 'KES' ),
			'documents'    => array(
				array(
					'external_id' => '1',
					'title'       => 'A',
					'catalog'     => array( 'v' => 1 ),
				),
				array(
					'external_id' => '2',
					'title'       => 'B',
				),
			),
		);

		$this->assertTrue( SAMOMIND_Catalog::carries_catalog( $body ) );
		$plain = SAMOMIND_Catalog::without_catalog( $body );

		$this->assertSame(
			array(
				'source_id'    => 'src',
				'capabilities' => array( 'orders' => array( 'enabled' => true ) ),
				'documents'    => array(
					array(
						'external_id' => '1',
						'title'       => 'A',
					),
					array(
						'external_id' => '2',
						'title'       => 'B',
					),
				),
			),
			$plain
		);
		$this->assertFalse( SAMOMIND_Catalog::carries_catalog( $plain ) );
	}

	public function test_empty_capabilities_are_dropped_when_only_the_catalog_was_in_them() {
		$plain = SAMOMIND_Catalog::without_catalog( array( 'capabilities' => array( 'catalog' => array( 'api' => 1 ) ) ) );
		$this->assertSame( array(), $plain );
	}

	public function test_the_catalog_needs_an_https_shop() {
		$this->advertise();
		// A shop address that is not https is refused for product addresses and images: advertised but not usable, so nothing is added to a request.
		$this->assertFalse( $this->catalog->can_build() );
		$this->assertFalse( $this->catalog->is_active() );
		$this->assertSame( array( 'a' => 1 ), $this->catalog->augment_request( array( 'a' => 1 ) ) );
	}
}
