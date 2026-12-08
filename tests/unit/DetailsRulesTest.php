<?php
/**
 * The plain rules of product and page details: what is never sent, how a
 * value is cleaned, how a spec table is read and how the limits are kept.
 *
 * @package SAMOMIND
 */

class DetailsRulesTest extends SAMOMIND_TestCase {

	/**
	 * @dataProvider never_keys
	 */
	public function test_private_keys_can_never_be_sent( $key ) {
		$this->assertNotSame( '', SAMOMIND_Details_Rules::never_reason( $key ), $key );
	}

	public function never_keys() {
		return array(
			array( '_cogs_total_value' ),
			array( '_wc_cog_cost' ),
			array( '_alg_wc_cog_cost' ),
			array( 'purchase_price' ),
			array( 'cost_price' ),
			array( '_wholesale_price' ),
			array( 'wholesale_customer_wholesale_price' ),
			array( '_role_based_price' ),
			array( 'customer_group_price' ),
			array( 'supplier_name' ),
			array( '_supplier_sku' ),
			array( '_stock' ),
			array( '_low_stock_amount' ),
			array( 'total_sales' ),
			array( '_purchase_note' ),
			array( '_downloadable_files' ),
			array( '_download_limit' ),
			array( '_customer_user' ),
			array( 'user_id' ),
			array( 'admin_password' ),
			array( 'api_key' ),
			array( 'my_secret_note' ),
			array( 'access_token' ),
		);
	}

	/**
	 * @dataProvider allowed_keys
	 */
	public function test_ordinary_keys_are_not_blocked( $key ) {
		$this->assertSame( '', SAMOMIND_Details_Rules::never_reason( $key ), $key );
	}

	public function allowed_keys() {
		return array(
			array( 'warranty' ),
			array( 'capacity' ),
			array( '_cr_mpn' ),
			array( 'wpcf-colour' ),
			array( 'nominal_energy' ),
			array( 'std:weight' ),
		);
	}

	public function test_emails_and_phone_numbers_are_private_values() {
		$this->assertTrue( SAMOMIND_Details_Rules::looks_private( 'sales@example.com' ) );
		$this->assertTrue( SAMOMIND_Details_Rules::looks_private( '+254 700 123 456' ) );
		$this->assertTrue( SAMOMIND_Details_Rules::looks_private( '0700123456' ) );
		$this->assertTrue( SAMOMIND_Details_Rules::looks_private( '(020) 555-1234' ) );
		$this->assertFalse( SAMOMIND_Details_Rules::looks_private( '5 years' ) );
		$this->assertFalse( SAMOMIND_Details_Rules::looks_private( '16 kWh' ) );
		$this->assertFalse( SAMOMIND_Details_Rules::looks_private( '5.1 - 10 KWh' ) );
		$this->assertFalse( SAMOMIND_Details_Rules::looks_private( '6194066180014' ), 'a 13 digit product code is not a phone number' );
	}

	public function test_a_value_is_one_clean_line_without_angle_brackets() {
		$this->assertSame( 'Five years', SAMOMIND_Details_Rules::plain( "  <b>Five</b>\n  years " ) );
		$this->assertSame( 'under 5 mm', SAMOMIND_Details_Rules::plain( 'under < 5 mm' ) );
		$this->assertStringNotContainsString( '<', SAMOMIND_Details_Rules::plain( 'a < b > c' ) );
		$this->assertStringNotContainsString( '>', SAMOMIND_Details_Rules::plain( 'a < b > c' ) );
	}

	public function test_a_long_value_is_cut_at_a_word_boundary() {
		$text = str_repeat( 'alpha beta ', 40 );
		$cut  = SAMOMIND_Details_Rules::plain( $text, 300 );
		$this->assertLessThanOrEqual( 300, mb_strlen( $cut ) );
		$this->assertStringEndsWith( 'beta', $cut );
		$this->assertSame( 'short', SAMOMIND_Details_Rules::plain( 'short', 300 ) );
	}

	public function test_a_repeater_value_is_flattened_to_plain_strings() {
		$value = array( 'one', array( 'two', 'x@y.com' ), 3, true, null, '' );
		$this->assertSame( array( 'one', 'two', '3' ), SAMOMIND_Details_Rules::flatten( $value ) );
	}

	public function test_a_table_key_fits_the_contract_pattern() {
		foreach ( array( 'Nominal Energy', 'Gewicht (kg)', '電池容量', 'A/B & C' ) as $name ) {
			$key = SAMOMIND_Details_Rules::table_key( $name );
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_.:-]{1,100}$/', $key, $name );
			$this->assertStringStartsWith( 'table:', $key );
		}
		$this->assertSame( 'table:nominal-energy', SAMOMIND_Details_Rules::table_key( 'Nominal Energy' ) );
		$this->assertLessThanOrEqual( 100, strlen( SAMOMIND_Details_Rules::table_key( str_repeat( 'a', 300 ) ) ) );
	}

	public function test_a_plain_two_column_table_gives_name_and_value_pairs() {
		$html = '<h3>Battery</h3><table><tr><td>Nominal Energy</td><td>16 kWh</td></tr><tr><td>Warranty:</td><td>5 years</td></tr></table>';
		$rows = SAMOMIND_Details_Rules::parse_tables( $html, 'Description' );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'Nominal Energy', $rows[0]['name'] );
		$this->assertSame( '16 kWh', $rows[0]['value'] );
		$this->assertSame( 'Battery', $rows[0]['section'] );
		$this->assertSame( 'Warranty', $rows[1]['name'] );
		$this->assertSame( '5 years', $rows[1]['value'] );
	}

	public function test_a_table_without_a_heading_uses_the_fallback_section() {
		$rows = SAMOMIND_Details_Rules::parse_tables( '<table><tr><td>A</td><td>1</td></tr></table>', 'Description' );
		$this->assertSame( 'Description', $rows[0]['section'] );
	}

	public function test_a_caption_is_the_section() {
		$rows = SAMOMIND_Details_Rules::parse_tables( '<h2>Other</h2><table><caption>Electrical data</caption><tr><td>Voltage</td><td>48 V</td></tr></table>', 'Description' );
		$this->assertSame( 'Electrical data', $rows[0]['section'] );
	}

	public function test_tablepress_markup_is_read_and_its_header_row_is_skipped() {
		$html = '<table id="tablepress-3" class="tablepress tablepress-id-3"><thead><tr class="row-1"><th class="column-1">Specification</th><th class="column-2">Value</th></tr></thead>'
			. '<tbody class="row-striping row-hover"><tr class="row-2"><td class="column-1">Max Power</td><td class="column-2">8 kW</td></tr>'
			. '<tr class="row-3"><td class="column-1">IP rating</td><td class="column-2">IP65</td></tr></tbody></table>';
		$rows = SAMOMIND_Details_Rules::parse_tables( $html, 'Specs' );
		$this->assertSame( array( 'Max Power', 'IP rating' ), array_column( $rows, 'name' ) );
		$this->assertSame( array( '8 kW', 'IP65' ), array_column( $rows, 'value' ) );
	}

	public function test_a_first_row_of_two_header_cells_is_skipped_without_a_thead() {
		$rows = SAMOMIND_Details_Rules::parse_tables( '<table><tr><th>Name</th><th>Value</th></tr><tr><th>Colour</th><td>Black</td></tr></table>', '' );
		$this->assertSame( array( 'Colour' ), array_column( $rows, 'name' ) );
	}

	public function test_a_three_column_table_is_ignored() {
		$html = '<table><tr><td>Size</td><td>Price</td><td>Stock</td></tr><tr><td>S</td><td>1</td><td>2</td></tr></table>';
		$this->assertSame( array(), SAMOMIND_Details_Rules::parse_tables( $html, '' ) );
	}

	public function test_empty_cells_and_long_names_are_skipped() {
		$html = '<table><tr><td></td><td>x</td></tr><tr><td>Empty</td><td> </td></tr><tr><td>' . str_repeat( 'n', 141 ) . '</td><td>v</td></tr><tr><td>Fine</td><td>ok</td></tr></table>';
		$rows = SAMOMIND_Details_Rules::parse_tables( $html, '' );
		$this->assertSame( array( 'Fine' ), array_column( $rows, 'name' ) );
	}

	public function test_a_wide_header_cell_sets_the_section_of_the_rows_below() {
		$html = '<table><tr><th colspan="2">Dimensions</th></tr><tr><td>Width</td><td>40 cm</td></tr><tr><th colspan="2">Electrical</th></tr><tr><td>Voltage</td><td>48 V</td></tr></table>';
		$rows = SAMOMIND_Details_Rules::parse_tables( $html, 'Description' );
		$this->assertSame( array( 'Dimensions', 'Electrical' ), array_column( $rows, 'section' ) );
	}

	public function test_a_table_inside_a_table_is_left_alone() {
		$html = '<table><tr><td><table><tr><td>A</td><td>1</td></tr></table></td><td>x</td></tr></table>';
		$this->assertSame( array(), SAMOMIND_Details_Rules::parse_tables( $html, '' ) );
	}

	public function test_a_table_gives_at_most_sixty_rows() {
		$html = '<table>';
		for ( $i = 1; $i <= 90; $i++ ) {
			$html .= '<tr><td>Row ' . $i . '</td><td>v' . $i . '</td></tr>';
		}
		$html .= '</table>';
		$this->assertCount( 60, SAMOMIND_Details_Rules::parse_tables( $html, '' ) );
	}

	public function test_list_items_become_one_comma_value() {
		$rows = SAMOMIND_Details_Rules::parse_tables( '<table><tr><td>Includes</td><td><ul><li>Cable</li><li>Bracket</li></ul></td></tr></table>', '' );
		$this->assertSame( 'Cable, Bracket', $rows[0]['value'] );
	}

	public function test_html_without_a_table_is_cheap_and_empty() {
		$this->assertSame( array(), SAMOMIND_Details_Rules::parse_tables( '<p>No table here</p>', '' ) );
		$this->assertSame( array(), SAMOMIND_Details_Rules::parse_tables( '', '' ) );
	}

	public function test_more_than_eighty_details_keep_filters_then_codes_then_text_in_screen_order() {
		$details = array();
		for ( $i = 1; $i <= 40; $i++ ) {
			$details[] = array( 'key' => 't' . $i, 'use' => 'text' );
		}
		for ( $i = 1; $i <= 30; $i++ ) {
			$details[] = array( 'key' => 'f' . $i, 'use' => 'filter' );
		}
		for ( $i = 1; $i <= 5; $i++ ) {
			$details[] = array( 'key' => 'c' . $i, 'use' => 'code' );
		}
		for ( $i = 41; $i <= 60; $i++ ) {
			$details[] = array( 'key' => 't' . $i, 'use' => 'text' );
		}
		$kept = SAMOMIND_Details_Rules::cap( $details );
		$keys = array_column( $kept, 'key' );
		$this->assertCount( 80, $kept );
		$this->assertContains( 'f30', $keys );
		$this->assertContains( 'c5', $keys );
		// 80 - 30 filters - 5 codes = 45 text details, the first 45 in order.
		$this->assertContains( 't45', $keys );
		$this->assertNotContains( 't46', $keys );
		// The screen order is kept: the first text detail still comes before the first filter.
		$this->assertLessThan( array_search( 'f1', $keys, true ), array_search( 't1', $keys, true ) );
	}

	public function test_a_short_list_of_details_is_returned_unchanged() {
		$details = array( array( 'key' => 'a', 'use' => 'text' ), array( 'key' => 'b', 'use' => 'filter' ) );
		$this->assertSame( $details, SAMOMIND_Details_Rules::cap( $details ) );
	}

	public function test_the_most_specific_brand_term_wins() {
		$terms = array(
			array( 'id' => 1, 'parent' => 0, 'name' => 'Deye', 'order' => 0 ),
			array( 'id' => 2, 'parent' => 1, 'name' => 'Deye Hybrid', 'order' => 1 ),
		);
		$this->assertSame( 'Deye Hybrid', SAMOMIND_Details_Rules::pick_brand( $terms ) );
	}

	public function test_brand_terms_that_tie_go_by_term_order_then_name() {
		$terms = array(
			array( 'id' => 1, 'parent' => 0, 'name' => 'Zeta', 'order' => 2 ),
			array( 'id' => 2, 'parent' => 0, 'name' => 'Beta', 'order' => 2 ),
			array( 'id' => 3, 'parent' => 0, 'name' => 'Omega', 'order' => 1 ),
		);
		$this->assertSame( 'Omega', SAMOMIND_Details_Rules::pick_brand( $terms ) );
		array_pop( $terms );
		$this->assertSame( 'Beta', SAMOMIND_Details_Rules::pick_brand( $terms ) );
		$this->assertNull( SAMOMIND_Details_Rules::pick_brand( array() ) );
	}

	public function test_category_paths_keep_every_branch_and_drop_a_path_that_is_inside_another() {
		$paths = SAMOMIND_Details_Rules::category_paths(
			array(
				array( 'Solar', 'Batteries' ),
				array( 'Solar' ),
				array( 'Solar', 'Batteries' ),
				array( 'Offers', 'Black Friday' ),
			)
		);
		$this->assertSame( array( array( 'Solar', 'Batteries' ), array( 'Offers', 'Black Friday' ) ), $paths );
	}

	public function test_category_paths_obey_the_limits() {
		$chains = array();
		for ( $i = 1; $i <= 15; $i++ ) {
			$chains[] = array( 'Top ' . $i, str_repeat( 'x', 120 ) );
		}
		$paths = SAMOMIND_Details_Rules::category_paths( $chains );
		$this->assertCount( 10, $paths );
		$this->assertLessThanOrEqual( 80, mb_strlen( $paths[0][1] ) );
		$long = SAMOMIND_Details_Rules::category_paths( array( range( 1, 14 ) ) );
		$this->assertCount( 10, $long[0] );
	}

	// ---- feature lists are text, not filters ----------------------------------------------

	private function uses( $html ) {
		$rows  = SAMOMIND_Details_Rules::parse_tables( $html, '' );
		$flags = SAMOMIND_Details_Rules::filter_flags( $rows );
		$out   = array();
		foreach ( $rows as $key => $row ) {
			$out[ $row['name'] ] = $flags[ $key ] ? 'filter' : 'text';
		}
		return $out;
	}

	public function test_a_numbered_feature_list_is_all_text() {
		$html = '<table><tr><td>1. LCD display</td><td>Yes</td></tr><tr><td>2. Remote monitoring</td><td>Wi-Fi</td></tr><tr><td>3) Surge protection</td><td>Type II</td></tr><tr><td>Weight</td><td>12 kg</td></tr></table>';
		$this->assertSame( array( '1. LCD display' => 'text', '2. Remote monitoring' => 'text', '3) Surge protection' => 'text', 'Weight' => 'text' ), $this->uses( $html ), 'Most rows are list lines, so the whole table is text.' );
	}

	public function test_an_options_and_prices_table_is_text() {
		$html = '<table><tr><td>150 Liters</td><td>KES 45,000</td></tr><tr><td>200 Liters</td><td>KES 52,000</td></tr><tr><td>300 Liters</td><td>KES 68,000</td></tr></table>';
		$this->assertSame( array( '150 Liters' => 'text', '200 Liters' => 'text', '300 Liters' => 'text' ), $this->uses( $html ) );
	}

	public function test_a_real_spec_table_stays_a_filter_table() {
		$html = '<table><tr><td>Nominal Energy</td><td>16 kWh</td></tr><tr><td>Rated Power</td><td>5 kW</td></tr><tr><td>Phase</td><td>Single</td></tr></table>';
		$this->assertSame( array( 'Nominal Energy' => 'filter', 'Rated Power' => 'filter', 'Phase' => 'filter' ), $this->uses( $html ) );
	}

	public function test_in_a_mixed_table_only_the_list_like_rows_become_text() {
		$html = '<table><tr><td>Nominal Energy</td><td>16 kWh</td></tr><tr><td>Rated Power</td><td>5 kW</td></tr><tr><td>Phase</td><td>Single</td></tr><tr><td>2x RS422 RJ45 socket</td><td>Included</td></tr><tr><td>Communication interfaces for the monitoring and control system</td><td>RS485</td></tr></table>';
		$this->assertSame( array( 'Nominal Energy' => 'filter', 'Rated Power' => 'filter', 'Phase' => 'filter', '2x RS422 RJ45 socket' => 'text', 'Communication interfaces for the monitoring and control system' => 'text' ), $this->uses( $html ) );
	}

	public function test_a_long_value_makes_the_row_text() {
		$long = 'Suitable for homes, shops and small offices that need steady power during the long evening hours';
		$this->assertSame( array( 'Use' => 'text', 'Phase' => 'filter', 'Colour' => 'filter' ), $this->uses( '<table><tr><td>Use</td><td>' . $long . '</td></tr><tr><td>Phase</td><td>Single</td></tr><tr><td>Colour</td><td>Black</td></tr></table>' ) );
		$this->assertSame( array( 'Inputs' => 'text', 'Phase' => 'filter', 'Colour' => 'filter' ), $this->uses( '<table><tr><td>Inputs</td><td>6 inputs and 4 digital inputs/outputs with relay switching and a long cable</td></tr><tr><td>Phase</td><td>Single</td></tr><tr><td>Colour</td><td>Black</td></tr></table>' ) );
	}

	public function test_tablepress_markup_is_judged_the_same_way() {
		$list = '<table id="tablepress-9" class="tablepress"><thead><tr><th>Feature</th><th>Detail</th></tr></thead><tbody><tr><td class="column-1">&bull; Fast charging</td><td class="column-2">Yes</td></tr><tr><td class="column-1">&bull; Quiet fan</td><td class="column-2">Yes</td></tr><tr><td class="column-1">Warranty</td><td class="column-2">5 years</td></tr></tbody></table>';
		$uses = $this->uses( $list );
		$this->assertContains( 'text', $uses );
		$this->assertSame( 'text', $uses['Warranty'], 'A feature table is all text.' );
		$spec = '<table id="tablepress-2" class="tablepress"><thead><tr><th>Specification</th><th>Value</th></tr></thead><tbody><tr><td class="column-1">Max Power</td><td class="column-2">8 kW</td></tr><tr><td class="column-1">IP rating</td><td class="column-2">IP65</td></tr></tbody></table>';
		$this->assertSame( array( 'Max Power' => 'filter', 'IP rating' => 'filter' ), $this->uses( $spec ) );
	}

	public function test_each_table_is_judged_on_its_own() {
		$html = '<table><tr><td>1. Feature</td><td>x</td></tr><tr><td>2. Feature</td><td>y</td></tr></table><table><tr><td>Voltage</td><td>48 V</td></tr><tr><td>Colour</td><td>Black</td></tr></table>';
		$this->assertSame( array( '1. Feature' => 'text', '2. Feature' => 'text', 'Voltage' => 'filter', 'Colour' => 'filter' ), $this->uses( $html ) );
	}

	/**
	 * @dataProvider feature_names
	 */
	public function test_names_that_read_like_list_lines( $name, $expected ) {
		$this->assertSame( $expected, SAMOMIND_Details_Rules::is_feature_row( $name, 'Yes' ), $name );
	}

	public function feature_names() {
		return array(
			array( '1. LCD display', true ),
			array( '2) Remote', true ),
			array( '- Bullet', true ),
			array( '* Star', true ),
			array( "\u{2022} Dot", true ),
			array( '150 Liters', true ),
			array( '2x 10A', true ),
			array( 'Six words are in this', false ),
			array( 'This name has far more than six words in it', true ),
			array( 'Nominal Energy', false ),
			array( 'Rated Power', false ),
			array( 'Phase', false ),
		);
	}
}
