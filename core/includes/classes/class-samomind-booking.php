<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Booking
 *
 * The [samomind_booking] shortcode (docs/BOOKING_SHORTCODE.md). It prints one
 * empty element that Samomind's loader fills with the booking calendar, and
 * asks SAMOMIND_Embed to put widget.js on the page once. It prints no script
 * of its own.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Booking
 * @since       0.6.0
 */
class SAMOMIND_Booking {

	/**
	 * Shortcode tag.
	 *
	 * @var string
	 */
	const TAG = 'samomind_booking';

	/**
	 * Longest button text, in characters.
	 *
	 * @var int
	 */
	const BUTTON_TEXT_MAX = 40;

	/**
	 * Register the shortcode.
	 *
	 * @since 0.6.0
	 */
	public function __construct() {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * The shortcode's output.
	 *
	 * @since   0.6.0
	 * @param   mixed $atts  Attributes the author wrote, or an empty string.
	 * @return  string
	 */
	public function render( $atts = array() ) {
		if ( '' === SAMOMIND()->helpers->get_site_key() ) {
			return $this->not_connected();
		}
		SAMOMIND_Embed::ensure_loader();

		$atts = shortcode_atts(
			array(
				'booking'     => 'inline',
				'service'     => '',
				'person'      => '',
				'button_text' => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::TAG
		);

		$values = array(
			'data-booking' => 'button' === $atts['booking'] ? 'button' : 'inline',
		);
		foreach ( array(
			'data-service' => $atts['service'],
			'data-person'  => $atts['person'],
		) as $name => $slug ) {
			if ( self::is_slug( $slug ) ) {
				$values[ $name ] = $slug;
			}
		}
		$text = self::clean_button_text( $atts['button_text'] );
		if ( '' !== $text ) {
			$values['data-button-text'] = $text;
		}
		$values['data-via'] = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the contract's value, in lower case.

		$html = '<div data-samomind-booking';
		foreach ( $values as $name => $value ) {
			$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		return $html . '></div>';
	}

	/**
	 * Whether a value is a slug: 1 to 60 of a-z, 0-9 and hyphen.
	 *
	 * @since   0.6.0
	 * @param   mixed $value  Candidate.
	 * @return  bool
	 */
	public static function is_slug( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9-]{1,60}\z/', $value );
	}

	/**
	 * Button text: tags stripped, trimmed, cut at 40 characters.
	 *
	 * @since   0.6.0
	 * @param   mixed $value  Text the author wrote.
	 * @return  string  Plain text, empty when there is none.
	 */
	public static function clean_button_text( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		return mb_substr( trim( wp_strip_all_tags( $value ) ), 0, self::BUTTON_TEXT_MAX );
	}

	/**
	 * Without a site key a visitor sees nothing. Someone who can edit posts
	 * sees one line that links to the settings page.
	 *
	 * @since   0.6.0
	 * @return  string
	 */
	private function not_connected() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		return '<p class="samomind-booking-notice"><a href="' . esc_url( admin_url( 'admin.php?page=' . SAMOMIND_Admin::SETTINGS_SLUG ) ) . '">'
			. esc_html__( 'Connect Samomind to show the booking calendar', 'samomind-ai-assistant' ) . '</a></p>';
	}
}
