<?php
/**
 * The details handshake and the owner's choices: nothing new is sent until
 * Samomind says it takes details, one resend per change, and what is on or
 * off by default (docs/CATALOG_CONTRACT.md, details v1).
 *
 * @package SAMOMIND
 */

use Brain\Monkey\Functions;

class DetailsTest extends SAMOMIND_TestCase {

	/**
	 * @var array
	 */
	private $options = array();

	/**
	 * @var SAMOMIND_Details
	 */
	private $details;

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
		Functions\when( 'home_url' )->justReturn( 'http://shop.example' );

		$this->details = new SAMOMIND_Details();
		$GLOBALS['samomind_test_plugin'] = (object) array(
			'details' => $this->details,
			'catalog' => new SAMOMIND_Catalog(),
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['samomind_test_plugin'] );
		parent::tearDown();
	}

	public function test_nothing_is_accepted_before_samomind_says_so() {
		$this->assertFalse( $this->details->is_accepted() );
		$this->assertFalse( $this->details->resend_wanted() );
		$this->assertSame( 'none', $this->details->get_state()['resend'] );
	}

	public function test_the_word_details_v1_allows_details_and_asks_for_one_resend() {
		$this->details->read_accepts( array( 'accepts' => array( 'details_v1', 'future' ) ) );
		$this->assertTrue( $this->details->is_accepted() );
		$this->assertTrue( $this->details->resend_wanted() );
		$this->assertSame( '', $this->details->resend_scope(), 'All synced types.' );
	}

	public function test_another_word_or_a_missing_key_allows_nothing() {
		$this->details->read_accepts( array( 'accepts' => array( 'something_else' ) ) );
		$this->assertFalse( $this->details->is_accepted() );
		$this->details->read_accepts( array( 'status' => 'active', 'new_unknown_key' => array( 1 ) ) );
		$this->assertFalse( $this->details->is_accepted() );
		$this->details->read_accepts( array( 'accepts' => 'details_v1' ) );
		$this->assertFalse( $this->details->is_accepted(), 'A string is not a list.' );
	}

	public function test_a_failed_request_changes_nothing() {
		$this->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->details->read_accepts( new WP_Error( 'x', 'down' ) );
		$this->details->read_accepts( null );
		$this->assertTrue( $this->details->is_accepted() );
	}

	public function test_a_later_response_without_the_word_takes_it_back() {
		$this->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->details->read_accepts( array( 'status' => 'active' ) );
		$this->assertFalse( $this->details->is_accepted() );
		$this->assertFalse( $this->details->resend_wanted() );
	}

	public function test_a_finished_resend_is_not_repeated_by_the_next_response() {
		$this->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->details->mark_resend_running();
		$this->details->note_full_sync_done( true, '' );
		$this->assertSame( 'none', $this->details->get_state()['resend'] );

		$this->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->assertFalse( $this->details->resend_wanted(), 'The same offer again: nothing to resend.' );
	}

	public function test_a_run_that_began_without_details_does_not_finish_the_resend() {
		$this->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->details->mark_resend_running();
		$this->details->note_full_sync_done( false, '' );
		$this->assertSame( 'running', $this->details->get_state()['resend'] );
		$this->assertTrue( $this->details->resend_wanted( true ), 'A run that did not finish is tried again.' );
		$this->assertFalse( $this->details->resend_wanted( false ) );
	}

	public function test_a_save_resends_only_the_type_that_was_saved() {
		$this->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->details->mark_resend_running();
		$this->details->note_full_sync_done( true, '' );

		$this->details->request_resend( 'product' );
		$this->assertSame( 'product', $this->details->resend_scope() );
		$this->details->mark_resend_running();
		$this->details->note_full_sync_done( true, 'page' );
		$this->assertSame( 'running', $this->details->get_state()['resend'], 'A run of another type does not cover it.' );
		$this->details->note_full_sync_done( true, 'product' );
		$this->assertSame( 'none', $this->details->get_state()['resend'] );

		$this->details->request_resend( 'product' );
		$this->details->request_resend( 'page' );
		$this->assertSame( '', $this->details->resend_scope(), 'Two types: all of them.' );
	}

	public function test_a_save_before_samomind_accepts_waits_and_is_sent_with_the_first_resend() {
		$this->details->request_resend( 'product' );
		$this->assertFalse( $this->details->resend_wanted() );
		$this->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->assertTrue( $this->details->resend_wanted() );
	}

	public function test_a_refusal_takes_details_back_and_forgets_the_paths() {
		$this->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->details->withdraw();
		$this->assertFalse( $this->details->is_accepted() );
		$this->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$this->assertTrue( $this->details->resend_wanted(), 'When it is offered again everything goes again.' );
	}

	public function test_details_tabs_and_paths_are_found_and_taken_out_of_a_body() {
		$body = array(
			'source_id' => 's',
			'documents' => array(
				array(
					'external_id' => '1',
					'title'       => 'A',
					'details'     => array( array( 'name' => 'x' ) ),
					'tabs'        => array( array( 'title' => 'T' ) ),
					'catalog'     => array( 'brand' => 'Deye', 'category_paths' => array( array( 'A' ) ), 'category_path' => array( 'A' ) ),
				),
			),
		);
		$this->assertTrue( SAMOMIND_Details::carries_details( $body ) );
		$plain = SAMOMIND_Details::without_details( $body );
		$this->assertFalse( SAMOMIND_Details::carries_details( $plain ) );
		$this->assertSame( 'Deye', $plain['documents'][0]['catalog']['brand'], 'The catalog part stays.' );
		$this->assertSame( array( 'A' ), $plain['documents'][0]['catalog']['category_path'], 'The old path stays.' );
		$this->assertFalse( SAMOMIND_Details::carries_details( array( 'documents' => array( array( 'external_id' => '1' ) ) ) ) );
		$this->assertFalse( SAMOMIND_Details::carries_details( array( 'source_id' => 's' ) ) );
	}

	public function test_category_paths_are_offered_only_with_the_catalog_advert() {
		$catalog = $GLOBALS['samomind_test_plugin']->catalog;
		$catalog->read_advertisement( array( 'catalog' => array( 'api' => array( '1' ) ) ) );
		$this->assertFalse( $catalog->get_state()['paths'] );
		$catalog->read_advertisement( array( 'catalog' => array( 'api' => array( '1', 'category_paths' ) ) ) );
		$this->assertTrue( $catalog->get_state()['paths'] );
		$catalog->drop_paths();
		$this->assertFalse( $catalog->get_state()['paths'] );
		$catalog->read_advertisement( array( 'status' => 'active' ) );
		$this->assertFalse( $catalog->get_state()['api'] );
	}

	// ---- the choices and their defaults ------------------------------------------------

	public function test_lists_are_on_by_default_filters_for_products_and_text_for_tags_and_pages() {
		$settings = $this->details->settings();
		$this->assertSame( array( 'send' => true, 'use' => 'filter' ), $this->details->list_choice( 'product', 'product_wattage', $settings ) );
		$this->assertSame( array( 'send' => true, 'use' => 'text' ), $this->details->list_choice( 'product', 'product_tag', $settings ) );
		$this->assertSame( array( 'send' => true, 'use' => 'text' ), $this->details->list_choice( 'page', 'topic', $settings ) );
		$this->assertNull( $this->details->list_choice( 'product', 'product_cat', $settings ), 'Categories have their own field.' );
	}

	public function test_a_saved_list_choice_wins_and_a_page_is_always_text() {
		$settings = array( 'types' => array( 'product' => array( 'lists' => array( 'product_wattage' => array( 'send' => 0, 'use' => 'text' ) ) ), 'page' => array( 'lists' => array( 'topic' => array( 'send' => 1, 'use' => 'filter' ) ) ) ) );
		$this->assertSame( array( 'send' => false, 'use' => 'text' ), $this->details->list_choice( 'product', 'product_wattage', $settings ) );
		$this->assertSame( 'text', $this->details->list_choice( 'page', 'topic', $settings )['use'] );
	}

	public function test_fields_known_to_a_plugin_are_on_and_unknown_ones_wait() {
		$settings = $this->details->settings();
		$known    = array( 'bucket' => 'known', 'use' => 'text' );
		$unknown  = array( 'bucket' => 'choice', 'use' => 'text' );
		$code     = array( 'bucket' => 'known', 'use' => 'code' );
		$this->assertSame( array( 'send' => true, 'use' => 'filter', 'decided' => true ), $this->details->field_choice( 'product', 'warranty', $known, $settings ) );
		$this->assertSame( array( 'send' => false, 'use' => 'filter', 'decided' => false ), $this->details->field_choice( 'product', 'colour', $unknown, $settings ) );
		$this->assertSame( 'code', $this->details->field_choice( 'product', '_cr_mpn', $code, $settings )['use'] );
		$this->assertSame( 'text', $this->details->field_choice( 'page', 'warranty', $known, $settings )['use'] );
	}

	public function test_a_private_field_cannot_be_turned_on_whatever_is_saved() {
		$settings = array( 'types' => array( 'product' => array( 'fields' => array( '_cogs_total_value' => array( 'send' => 1, 'use' => 'filter' ) ) ) ) );
		$never    = array( 'bucket' => 'never', 'use' => 'text', 'reason' => 'your buying cost' );
		$this->assertFalse( $this->details->field_choice( 'product', '_cogs_total_value', $never, $settings )['send'] );
	}

	public function test_a_decision_clears_the_wait_for_that_field() {
		$this->options[ SAMOMIND_Details_Discovery::OPTION ] = array(
			'types' => array(
				'product' => array(
					'fields' => array(
						'colour' => array( 'bucket' => 'choice' ),
						'size'   => array( 'bucket' => 'choice' ),
						'known'  => array( 'bucket' => 'known' ),
						'secret' => array( 'bucket' => 'never' ),
					),
				),
			),
		);
		$this->assertSame( 2, $this->details->waiting_count() );
		$this->options[ SAMOMIND_Details::OPTION ] = array( 'types' => array( 'product' => array( 'fields' => array( 'colour' => array( 'send' => 0, 'use' => 'text' ) ) ) ) );
		$this->assertSame( 1, $this->details->waiting_count(), 'Saved as off is still a decision.' );
		$this->assertSame( 0, $this->details->waiting_count( 'page' ) );
	}

	public function test_a_tab_is_sent_unless_it_is_a_tab_that_is_never_sent_or_the_owner_turned_it_off() {
		$settings = $this->details->settings();
		$this->assertTrue( $this->details->tab_choice( 'fixture_warranty', $settings ) );
		foreach ( array( 'description', 'reviews', 'additional_information' ) as $id ) {
			$this->assertFalse( $this->details->tab_choice( $id, $settings ), $id );
		}
		$this->assertFalse( $this->details->tab_choice( 'fixture_warranty', array( 'tabs' => array( 'fixture_warranty' => 0 ) ) ) );
	}

	public function test_spec_tables_are_on_until_the_owner_turns_them_off() {
		$this->assertTrue( $this->details->settings()['tables'] );
		$this->options[ SAMOMIND_Details::OPTION ] = array( 'tables' => 0 );
		$this->assertFalse( $this->details->settings()['tables'] );
	}
}
