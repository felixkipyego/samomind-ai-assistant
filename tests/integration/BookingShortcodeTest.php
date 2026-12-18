<?php
/**
 * The [samomind_booking] shortcode against real WordPress: the element it
 * prints, and that widget.js is on the page once, with or without the chat.
 *
 * @package SAMOMIND
 */

class BookingShortcodeTest extends SAMOMIND_Integration_TestCase {

	const SCRIPT_ID = 'samomind-widget-js';

	/**
	 * Options a test changes, put back afterwards.
	 *
	 * @var array
	 */
	private $saved = array();

	protected function setUp(): void {
		parent::setUp();
		foreach ( array( 'samomind_widget_enabled', 'samomind_site_key' ) as $name ) {
			$this->saved[ $name ] = get_option( $name, null );
		}
		update_option( 'samomind_site_key', 'pk_live_' . str_repeat( 'a', 43 ) );
		set_current_screen( 'front' );
		wp_set_current_user( 0 );
		$this->chat_off( false );
		// The plugin registers the shortcode when it loads. The bootstrap loads WordPress inside a function, so the global list of shortcodes is empty by the time a test runs.
		if ( ! shortcode_exists( SAMOMIND_Booking::TAG ) ) {
			new SAMOMIND_Booking();
		}
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $name => $value ) {
			null === $value ? delete_option( $name ) : update_option( $name, $value );
		}
		$this->saved = array();
		$this->chat_off( false );
		$GLOBALS['wp_scripts'] = new WP_Scripts();
		set_current_screen( 'front' );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Forget that an earlier page asked for the loader with the chat off.
	 *
	 * @param bool $value New value.
	 */
	private function chat_off( $value ) {
		$property = new ReflectionProperty( 'SAMOMIND_Embed', 'chat_off' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true ); // Needed on PHP 7.4 and 8.0, deprecated from 8.5.
		}
		$property->setValue( null, $value );
	}

	/**
	 * One front-end page: scripts are enqueued, the content is rendered, the
	 * footer scripts are printed.
	 *
	 * @param string $content  Post content.
	 * @param bool   $chat_on  Whether the chat widget setting is on.
	 * @return array  The rendered content and the printed footer scripts.
	 */
	private function page( $content, $chat_on ) {
		update_option( 'samomind_widget_enabled', $chat_on ? '1' : '0' );
		$this->chat_off( false );
		$GLOBALS['wp_scripts'] = new WP_Scripts();
		do_action( 'wp_enqueue_scripts' );
		$body = do_shortcode( $content );
		ob_start();
		wp_print_footer_scripts();
		return array( $body, ob_get_clean() );
	}

	private function tags( $footer ) {
		preg_match_all( '/<script\b[^>]*\bsrc=[\'"]https:\/\/widget\.samomind\.com\/widget\.js[\'"][^>]*>/', $footer, $match );
		return $match[0];
	}

	public function test_the_chat_on_one_shortcode_one_script() {
		list( $body, $footer ) = $this->page( '[samomind_booking service="site-visit" person="mary-wanjiku"]', true );

		$this->assertSame( '<div data-samomind-booking data-booking="inline" data-service="site-visit" data-person="mary-wanjiku" data-via="wordpress"></div>', $body );
		$tags = $this->tags( $footer );
		$this->assertCount( 1, $tags );
		$this->assertStringContainsString( 'id="' . self::SCRIPT_ID . '"', $tags[0] );
		$this->assertStringContainsString( 'data-site-key="pk_live_' . str_repeat( 'a', 43 ) . '"', $tags[0] );
		$this->assertStringContainsString( 'data-base-url="https://api.samomind.com"', $tags[0] );
		$this->assertStringNotContainsString( 'data-chat', $tags[0] );
	}

	public function test_the_chat_off_one_shortcode_one_script_with_chat_off() {
		list( $body, $footer ) = $this->page( '[samomind_booking]', false );

		$this->assertStringContainsString( 'data-samomind-booking', $body );
		$tags = $this->tags( $footer );
		$this->assertCount( 1, $tags );
		$this->assertStringContainsString( 'data-chat="off"', $tags[0] );
		$this->assertStringContainsString( 'data-site-key="pk_live_' . str_repeat( 'a', 43 ) . '"', $tags[0] );
		$this->assertStringContainsString( 'data-base-url="https://api.samomind.com"', $tags[0] );
		$this->assertStringContainsString( 'data-cfasync="false"', $tags[0] );
		$this->assertStringContainsString( 'defer', $tags[0] );
	}

	public function test_two_shortcodes_two_elements_one_script() {
		foreach ( array( true, false ) as $chat_on ) {
			list( $body, $footer ) = $this->page( '[samomind_booking service="site-visit"] text [samomind_booking booking="button" button_text="Book"]', $chat_on );

			$this->assertSame( 2, substr_count( $body, '<div data-samomind-booking' ), 'Chat on: ' . var_export( $chat_on, true ) );
			$this->assertCount( 1, $this->tags( $footer ), 'Chat on: ' . var_export( $chat_on, true ) );
			$this->assertSame( 1, substr_count( $footer, 'widget.samomind.com/widget.js' ), 'Chat on: ' . var_export( $chat_on, true ) );
		}
	}

	public function test_a_page_without_the_shortcode_and_with_the_chat_off_has_no_script() {
		list( , $footer ) = $this->page( 'No calendar here.', false );

		$this->assertSame( array(), $this->tags( $footer ) );
	}

	public function test_a_page_without_the_shortcode_and_with_the_chat_on_has_the_script_and_no_chat_off() {
		list( , $footer ) = $this->page( 'No calendar here.', true );

		$tags = $this->tags( $footer );
		$this->assertCount( 1, $tags );
		$this->assertStringNotContainsString( 'data-chat', $tags[0] );
	}

	public function test_the_chat_off_marker_does_not_leak_into_the_next_page() {
		$this->page( '[samomind_booking]', false );
		list( , $footer ) = $this->page( 'Plain page.', true );

		$this->assertStringNotContainsString( 'data-chat', implode( '', $this->tags( $footer ) ) );
	}

	public function test_without_a_site_key_a_visitor_sees_nothing_and_there_is_no_script() {
		delete_option( 'samomind_site_key' );

		list( $body, $footer ) = $this->page( '[samomind_booking service="site-visit"]', false );

		$this->assertSame( '', $body );
		$this->assertSame( array(), $this->tags( $footer ) );
	}

	public function test_without_a_site_key_an_editor_sees_the_line_with_the_settings_link() {
		delete_option( 'samomind_site_key' );
		wp_set_current_user( $this->make_user( 'editor' ) );

		list( $body, $footer ) = $this->page( '[samomind_booking]', true );

		$this->assertStringContainsString( 'Connect Samomind to show the booking calendar', $body );
		$this->assertStringContainsString( 'page=samomind-settings', $body );
		$this->assertSame( array(), $this->tags( $footer ) );
	}

	public function test_a_subscriber_sees_nothing_without_a_site_key() {
		delete_option( 'samomind_site_key' );
		wp_set_current_user( $this->make_user( 'subscriber' ) );

		list( $body ) = $this->page( '[samomind_booking]', true );

		$this->assertSame( '', $body );
	}

	public function test_no_script_in_a_feed_but_the_element_is_there() {
		$GLOBALS['wp_query']     = new WP_Query();
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		$GLOBALS['wp_query']->is_feed = true;

		list( $body, $footer ) = $this->page( '[samomind_booking]', false );

		$this->assertStringContainsString( 'data-samomind-booking', $body );
		$this->assertSame( array(), $this->tags( $footer ) );

		$GLOBALS['wp_query'] = new WP_Query();
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	}

	public function test_the_cache_plugin_exclusions_still_cover_the_script() {
		$url = 'widget.samomind.com/widget.js';
		foreach ( array( 'rocket_exclude_js', 'rocket_exclude_defer_js', 'rocket_delay_js_exclusions', 'sgo_javascript_combine_excluded_external_paths', 'wphb_delay_js_exclusions', 'perfmatters_delay_js_exclusions', 'perfmatters_defer_js_exclusions', 'perfmatters_minify_js_exclusions', 'flying_press_exclude_from_minify:js', 'flying_press_exclude_from_defer:js', 'flying_press_exclude_from_delay:js' ) as $filter ) {
			$this->assertContains( $url, apply_filters( $filter, array() ), $filter );
		}
		foreach ( array( 'litespeed_optimize_js_excludes', 'litespeed_optm_js_defer_exc' ) as $filter ) {
			$this->assertContains( 'widget.samomind.com', apply_filters( $filter, array() ), $filter );
		}
		$this->assertStringContainsString( 'widget.samomind.com', apply_filters( 'autoptimize_filter_js_exclude', '' ) );
		$this->assertContains( 'samomind-widget-js', apply_filters( 'sgo_javascript_combine_exclude_ids', array() ) );
		$this->assertContains( 'samomind-widget', apply_filters( 'sgo_js_async_exclude', array() ) );
		$this->assertTrue( apply_filters( 'wphb_dont_combine_handles', false, 'samomind-widget' ) );

		// And the tag a shortcode makes carries the markers the optimisers read.
		list( , $footer ) = $this->page( '[samomind_booking]', false );
		$tag = $this->tags( $footer )[0];
		foreach ( array( 'data-no-optimize="1"', 'data-noptimize="1"', 'data-cfasync="false"', 'data-jetpack-boost="ignore"', 'nitro-exclude' ) as $marker ) {
			$this->assertStringContainsString( $marker, $tag, $marker );
		}
	}
}
