<?php
/**
 * The [samomind_booking] shortcode: the element it prints, what it leaves out,
 * how it escapes, and what a visitor and an editor see without a site key.
 *
 * @package SAMOMIND
 */

use Brain\Monkey\Functions;

class BookingTest extends SAMOMIND_TestCase {

	const KEY = 'pk_live_Jc3x9Qw2Lm8Vb5Nt0Zr7Yh4Kd1Sf6Ua-_Gp8eTqWcA';

	/**
	 * @var SAMOMIND_Booking
	 */
	private $booking;

	/**
	 * Stored options.
	 *
	 * @var array
	 */
	private $options = array();

	/**
	 * Arguments of every wp_enqueue_script() call.
	 *
	 * @var array
	 */
	private $enqueued = array();

	/**
	 * Whether the current user can edit posts.
	 *
	 * @var bool
	 */
	private $can_edit = false;

	/**
	 * Shortcodes registered, by tag.
	 *
	 * @var array
	 */
	private $shortcodes = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options  = array(
			'samomind_widget_enabled' => '1',
			'samomind_site_key'       => self::KEY,
		);
		$this->enqueued = array();
		$this->can_edit   = false;
		$this->shortcodes = array();
		$options        = &$this->options;
		$enqueued       = &$this->enqueued;
		$can_edit       = &$this->can_edit;

		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) use ( &$options ) {
				return array_key_exists( $name, $options ) ? $options[ $name ] : $default;
			}
		);
		Functions\when( 'wp_enqueue_script' )->alias(
			function () use ( &$enqueued ) {
				$enqueued[] = func_get_args();
			}
		);
		Functions\when( 'shortcode_atts' )->alias(
			function ( $pairs, $atts ) {
				return array_merge( $pairs, array_intersect_key( $atts, $pairs ) );
			}
		);
		Functions\when( 'esc_attr' )->alias(
			function ( $text ) {
				return htmlspecialchars( (string) $text, ENT_QUOTES );
			}
		);
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'admin_url' )->alias(
			function ( $path ) {
				return 'https://example.com/wp-admin/' . $path;
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function ( $capability ) use ( &$can_edit ) {
				return 'edit_posts' === $capability && $can_edit;
			}
		);
		foreach ( array( 'is_admin', 'is_feed', 'is_embed', 'is_preview', 'is_customize_preview', 'wp_is_json_request' ) as $function ) {
			Functions\when( $function )->justReturn( false );
		}
		$shortcodes = &$this->shortcodes;
		Functions\when( 'add_shortcode' )->alias(
			function ( $tag, $callback ) use ( &$shortcodes ) {
				$shortcodes[ $tag ] = $callback;
				return true;
			}
		);
		unset( $GLOBALS['pagenow'] );
		$this->chat_off( false );

		$GLOBALS['samomind_test_plugin'] = (object) array( 'helpers' => new SAMOMIND_Helpers() );
		$this->booking                   = new SAMOMIND_Booking();
	}

	protected function tearDown(): void {
		$this->chat_off( false );
		unset( $GLOBALS['pagenow'], $GLOBALS['samomind_test_plugin'] );
		parent::tearDown();
	}

	/**
	 * The "chat is off" flag is static; every test starts and ends with it down.
	 *
	 * @param bool $value New value.
	 */
	private function chat_off( $value ) {
		$property = $this->chat_off_property();
		$property->setValue( null, $value );
	}

	public function test_registers_the_shortcode() {
		$this->assertSame( array( 'samomind_booking' ), array_keys( $this->shortcodes ) );
		$this->assertSame( array( $this->booking, 'render' ), $this->shortcodes['samomind_booking'] );
	}

	public function test_no_attributes_prints_the_inline_calendar_and_nothing_else() {
		$this->assertSame( '<div data-samomind-booking data-booking="inline" data-via="wordpress"></div>', $this->booking->render( '' ) );
		$this->assertSame( '<div data-samomind-booking data-booking="inline" data-via="wordpress"></div>', $this->booking->render( array() ) );
	}

	public function test_the_example_from_the_contract() {
		$this->assertSame(
			'<div data-samomind-booking data-booking="inline" data-service="site-visit" data-person="mary-wanjiku" data-via="wordpress"></div>',
			$this->booking->render( array( 'service' => 'site-visit', 'person' => 'mary-wanjiku' ) )
		);
	}

	public function test_a_button_with_its_text() {
		$this->assertSame(
			'<div data-samomind-booking data-booking="button" data-service="site-visit" data-button-text="Book a visit" data-via="wordpress"></div>',
			$this->booking->render( array( 'booking' => 'button', 'service' => 'site-visit', 'button_text' => 'Book a visit' ) )
		);
	}

	/**
	 * @dataProvider other_booking_values
	 */
	public function test_anything_but_button_is_inline( $value ) {
		$this->assertStringContainsString( ' data-booking="inline"', $this->booking->render( array( 'booking' => $value ) ) );
	}

	public function other_booking_values() {
		return array(
			'inline' => array( 'inline' ),
			'empty'  => array( '' ),
			'case'   => array( 'Button' ),
			'word'   => array( 'popup' ),
			'markup' => array( '"><script>' ),
		);
	}

	/**
	 * @dataProvider bad_slugs
	 */
	public function test_a_bad_slug_is_left_out( $slug ) {
		$html = $this->booking->render( array( 'service' => $slug, 'person' => $slug ) );

		$this->assertStringNotContainsString( 'data-service', $html );
		$this->assertStringNotContainsString( 'data-person', $html );
		$this->assertSame( '<div data-samomind-booking data-booking="inline" data-via="wordpress"></div>', $html );
	}

	public function bad_slugs() {
		return array(
			'capitals'      => array( 'Site-Visit' ),
			'space'         => array( 'site visit' ),
			'underscore'    => array( 'site_visit' ),
			'quote'         => array( 'a"b' ),
			'script'        => array( '<script>alert(1)</script>' ),
			'too long'      => array( str_repeat( 'a', 61 ) ),
			'empty'         => array( '' ),
			'trailing line' => array( "site-visit\n" ),
		);
	}

	public function test_a_slug_of_sixty_characters_is_kept() {
		$slug = str_repeat( 'a', 60 );

		$this->assertStringContainsString( ' data-service="' . $slug . '"', $this->booking->render( array( 'service' => $slug ) ) );
	}

	public function test_button_text_has_its_tags_stripped_and_is_trimmed() {
		$html = $this->booking->render( array( 'button_text' => '  <b>Book</b> <script>alert(1)</script>now  ' ) );

		$this->assertStringContainsString( ' data-button-text="Book now"', $html );
	}

	public function test_button_text_is_cut_at_forty_characters() {
		$html = $this->booking->render( array( 'button_text' => str_repeat( 'a', 39 ) . 'bc' ) );

		$this->assertStringContainsString( ' data-button-text="' . str_repeat( 'a', 39 ) . 'b"', $html );
	}

	public function test_button_text_counts_characters_not_bytes() {
		$html = $this->booking->render( array( 'button_text' => str_repeat( 'é', 45 ) ) );

		$this->assertStringContainsString( ' data-button-text="' . str_repeat( 'é', 40 ) . '"', $html );
	}

	public function test_an_empty_button_text_is_left_out() {
		$this->assertStringNotContainsString( 'data-button-text', $this->booking->render( array( 'button_text' => '   ' ) ) );
		$this->assertStringNotContainsString( 'data-button-text', $this->booking->render( array( 'button_text' => '<b></b>' ) ) );
	}

	public function test_an_unknown_attribute_is_ignored() {
		$html = $this->booking->render( array( 'service' => 'site-visit', 'color' => 'red', 'onclick' => 'alert(1)', 'data-via' => 'other' ) );

		$this->assertSame( '<div data-samomind-booking data-booking="inline" data-service="site-visit" data-via="wordpress"></div>', $html );
	}

	public function test_quotes_and_script_in_the_button_text_are_escaped() {
		$html = $this->booking->render( array( 'button_text' => '"><script>alert(1)</script><img src=x onerror=alert(2)> "quoted" & \'single\'' ) );

		$this->assertSame(
			'<div data-samomind-booking data-booking="inline" data-button-text="&quot;&gt; &quot;quoted&quot; &amp; &#039;single&#039;" data-via="wordpress"></div>',
			$html
		);
	}

	public function test_a_quote_cannot_close_an_attribute_whatever_the_attribute() {
		$html = $this->booking->render( array( 'booking' => '" onmouseover="x', 'service' => '"x', 'person' => 'a" b="c', 'button_text' => '" onfocus="x' ) );

		$this->assertSame( '<div data-samomind-booking data-booking="inline" data-button-text="&quot; onfocus=&quot;x" data-via="wordpress"></div>', $html );
	}

	public function test_data_via_is_always_the_last_attribute() {
		foreach ( array( array(), array( 'booking' => 'button', 'service' => 'a', 'person' => 'b', 'button_text' => 'Go' ) ) as $atts ) {
			$this->assertStringEndsWith( ' data-via="wordpress"></div>', $this->booking->render( $atts ) );
		}
	}

	public function test_one_element_and_no_script_of_its_own() {
		$html = $this->booking->render( array( 'service' => 'site-visit' ) );

		$this->assertSame( 1, substr_count( $html, '<div' ) );
		$this->assertStringNotContainsString( '<script', $html );
	}

	public function test_asks_for_the_loader_in_the_footer_with_the_chat_on() {
		$this->booking->render( array() );

		$this->assertCount( 1, $this->enqueued );
		list( $handle, $src, , $ver, $args ) = $this->enqueued[0];
		$this->assertSame( 'samomind-widget', $handle );
		$this->assertSame( 'https://widget.samomind.com/widget.js', $src );
		$this->assertNull( $ver );
		$this->assertSame(
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			),
			$args
		);
		$this->assertAttributeFlagIsOff();
	}

	public function test_with_the_chat_off_the_loader_is_still_asked_for_and_the_tag_says_chat_off() {
		$this->options['samomind_widget_enabled'] = '0';
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'admin_url' )->justReturn( 'https://example.com/blog/wp-admin/admin-ajax.php' );
		Functions\when( 'rest_url' )->justReturn( 'https://example.com/blog/wp-json/' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_singular' )->justReturn( false );

		$this->booking->render( array() );
		$attributes = ( new SAMOMIND_Embed() )->add_widget_attributes( array( 'id' => 'samomind-widget-js' ) );

		$this->assertCount( 1, $this->enqueued );
		$this->assertSame( 'off', $attributes['data-chat'] );
		$this->assertSame( self::KEY, $attributes['data-site-key'] );
		$this->assertSame( 'https://api.samomind.com', $attributes['data-base-url'] );
		$this->assertSame( 'false', $attributes['data-cfasync'] );
	}

	public function test_with_the_chat_on_the_tag_has_no_chat_off() {
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'admin_url' )->justReturn( 'https://example.com/blog/wp-admin/admin-ajax.php' );
		Functions\when( 'rest_url' )->justReturn( 'https://example.com/blog/wp-json/' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_singular' )->justReturn( false );

		$this->booking->render( array() );
		$attributes = ( new SAMOMIND_Embed() )->add_widget_attributes( array( 'id' => 'samomind-widget-js' ) );

		$this->assertArrayNotHasKey( 'data-chat', $attributes );
		$this->assertSame( self::KEY, $attributes['data-site-key'] );
	}

	public function test_the_tag_of_a_page_without_a_shortcode_and_with_the_chat_off_gets_nothing() {
		$this->options['samomind_widget_enabled'] = '0';
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );

		$attributes = ( new SAMOMIND_Embed() )->add_widget_attributes( array( 'id' => 'samomind-widget-js' ) );

		$this->assertSame( array( 'id' => 'samomind-widget-js' ), $attributes );
	}

	public function test_no_loader_on_a_page_a_visitor_does_not_see_but_the_element_is_printed() {
		Functions\when( 'is_feed' )->justReturn( true );

		$html = $this->booking->render( array() );

		$this->assertSame( array(), $this->enqueued );
		$this->assertStringContainsString( 'data-samomind-booking', $html );
	}

	public function test_without_a_site_key_a_visitor_sees_nothing_and_no_script_is_asked_for() {
		$this->options['samomind_site_key'] = '';

		$this->assertSame( '', $this->booking->render( array( 'service' => 'site-visit' ) ) );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_a_malformed_site_key_counts_as_not_connected() {
		$this->options['samomind_site_key'] = '"><script>alert(1)</script>';

		$this->assertSame( '', $this->booking->render( array() ) );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_without_a_site_key_an_editor_sees_one_line_with_a_link_to_the_settings() {
		$this->options['samomind_site_key'] = '';
		$this->can_edit                     = true;

		$html = $this->booking->render( array() );

		$this->assertSame(
			'<p class="samomind-booking-notice"><a href="https://example.com/wp-admin/admin.php?page=samomind-settings">Connect Samomind to show the booking calendar</a></p>',
			$html
		);
		$this->assertSame( array(), $this->enqueued );
	}

	private function assertAttributeFlagIsOff() {
		$this->assertFalse( $this->chat_off_property()->getValue() );
	}

	private function chat_off_property() {
		$property = new ReflectionProperty( 'SAMOMIND_Embed', 'chat_off' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true ); // Needed on PHP 7.4 and 8.0, deprecated from 8.5.
		}
		return $property;
	}
}
