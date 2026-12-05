<?php
/**
 * The two tier plugin readers and the shaping of bands, against the data the
 * plugins really stored (tests/fixtures/catalog, captured from a local install
 * of each). No network, no plugin code.
 *
 * @package SAMOMIND
 */

class CatalogTiersTest extends SAMOMIND_TestCase {

	/**
	 * Unit price as a two decimal string, as a shop with two decimals shows it.
	 *
	 * @var callable
	 */
	private $format;

	protected function setUp(): void {
		parent::setUp();
		$this->format = function ( $unit ) {
			return number_format( (float) $unit, 2, '.', '' );
		};
	}

	private function tpt() {
		return include SAMOMIND_PLUGIN_DIR . 'tests/fixtures/catalog/tiered-pricing-table-8.4.11.php';
	}

	private function wpc() {
		return include SAMOMIND_PLUGIN_DIR . 'tests/fixtures/catalog/wpc-price-by-quantity-5.5.1.php';
	}

	// ---- bands ----------------------------------------------------------

	public function test_bands_start_at_one_do_not_overlap_and_the_last_is_open() {
		$breaks = SAMOMIND_Catalog_Tiers::build_bands( 'whole_order', 10000.0, array( 501 => 8000.0, 101 => 9500.0 ), $this->format );

		$this->assertSame(
			array(
				'method' => 'whole_order',
				'bands'  => array(
					array( 'from' => 1, 'to' => 100, 'unit_price' => '10000.00' ),
					array( 'from' => 101, 'to' => 500, 'unit_price' => '9500.00' ),
					array( 'from' => 501, 'to' => null, 'unit_price' => '8000.00' ),
				),
			),
			$breaks,
			'The Deye 5 kW example of the contract.'
		);
	}

	public function test_a_tier_at_quantity_one_replaces_the_base_band() {
		$breaks = SAMOMIND_Catalog_Tiers::build_bands( 'per_band', 100.0, array( 1 => 90.0, 10 => 80.0 ), $this->format );
		$this->assertSame( array( 1, 10 ), array_column( $breaks['bands'], 'from' ) );
		$this->assertSame( '90.00', $breaks['bands'][0]['unit_price'] );
	}

	public function test_twelve_bands_are_sent_and_thirteen_are_not() {
		$twelve = array();
		for ( $i = 1; $i <= 11; $i++ ) {
			$twelve[ $i * 10 ] = 100.0 - $i;
		}
		$this->assertCount( 12, SAMOMIND_Catalog_Tiers::build_bands( 'whole_order', 100.0, $twelve, $this->format )['bands'] );

		$twelve[200] = 50.0;
		$this->assertNull( SAMOMIND_Catalog_Tiers::build_bands( 'whole_order', 100.0, $twelve, $this->format ), 'Thirteen bands: no breaks, so no quote.' );
	}

	public function test_bad_tiers_give_no_bands() {
		$this->assertNull( SAMOMIND_Catalog_Tiers::build_bands( 'whole_order', 100.0, array(), $this->format ) );
		$this->assertNull( SAMOMIND_Catalog_Tiers::build_bands( 'cheapest', 100.0, array( 10 => 5.0 ), $this->format ) );
		$this->assertNull( SAMOMIND_Catalog_Tiers::build_bands( 'whole_order', 100.0, array( 10 => -5.0 ), $this->format ) );
		$this->assertNull( SAMOMIND_Catalog_Tiers::build_bands( 'whole_order', 100.0, array( 0 => 5.0 ), $this->format ) );
		$this->assertNull( SAMOMIND_Catalog_Tiers::build_bands( 'whole_order', 100.0, array( 10 => 'cheap' ), $this->format ) );
	}

	// ---- Tiered Pricing Table for WooCommerce 8.4.11 ----------------------

	public function test_tiered_pricing_table_fixed_tiers_are_whole_order() {
		$meta  = $this->tpt()['tpt']['fixed_and_amount'];
		$rules = SAMOMIND_Catalog_Tiers::tpt_rules( $meta['_fixed_price_rules'] );
		$unit  = SAMOMIND_Catalog_Tiers::tpt_unit_prices( 'fixed', $rules, 10000.0 );

		$this->assertSame( array( 101 => 9500.0, 501 => 8000.0 ), $unit );
		$breaks = SAMOMIND_Catalog_Tiers::build_bands( 'whole_order', 10000.0, $unit, $this->format );
		$this->assertSame( array( '10000.00', '9500.00', '8000.00' ), array_column( $breaks['bands'], 'unit_price' ) );
	}

	public function test_tiered_pricing_table_amount_tiers_take_an_amount_off_the_price() {
		$meta  = $this->tpt()['tpt']['fixed_and_amount'];
		$rules = SAMOMIND_Catalog_Tiers::tpt_rules( $meta['_amount_price_rules'] );
		$unit  = SAMOMIND_Catalog_Tiers::tpt_unit_prices( 'amount', $rules, 10000.0 );

		// The plugin itself priced 101 units at 9500 and 501 at 8000 for these tiers (checked in the local install).
		$this->assertSame( array( 101 => 9500.0, 501 => 8000.0 ), $unit );
		$this->assertSame( array( 101 => 0.0 ), SAMOMIND_Catalog_Tiers::tpt_unit_prices( 'amount', array( 101 => 500.0 ), 300.0 ), 'Never below zero.' );
	}

	public function test_tiered_pricing_table_percentage_tiers_become_unit_prices_on_the_base() {
		// The percentage is the discount; the base is the price the plugin's setting names.
		$unit = SAMOMIND_Catalog_Tiers::tpt_unit_prices( 'percentage', array( 101 => 5.0, 501 => 20.0 ), 10000.0 );
		$this->assertSame( array( 101 => 9500.0, 501 => 8000.0 ), $unit );

		$this->assertNull( SAMOMIND_Catalog_Tiers::tpt_unit_prices( 'percentage', array( 101 => 120.0 ), 10000.0 ), 'More than 100 percent off cannot be priced.' );
		$this->assertNull( SAMOMIND_Catalog_Tiers::tpt_unit_prices( 'percentage', array( 101 => 5.0 ), 0.0 ), 'No base, no price.' );
		$this->assertNull( SAMOMIND_Catalog_Tiers::tpt_unit_prices( 'surprise', array( 101 => 5.0 ), 10.0 ), 'A type this reader does not know.' );
	}

	public function test_tiered_pricing_table_reads_rules_as_the_plugin_does() {
		// Zero values dropped, sorted by quantity, only quantities above one.
		$rules = SAMOMIND_Catalog_Tiers::tpt_rules(
			array(
				501 => '8000',
				1   => '1',
				101 => '9500',
				300 => '0',
				400 => 'free',
			)
		);
		$this->assertSame( array( 101 => 9500.0, 501 => 8000.0 ), $rules );
		$this->assertSame( array(), SAMOMIND_Catalog_Tiers::tpt_rules( '' ) );
		$this->assertSame( array(), SAMOMIND_Catalog_Tiers::tpt_rules( null ) );
	}

	// ---- WPC Price by Quantity 5.5.1 -------------------------------------

	public function test_wpc_picks_the_rule_a_guest_gets_and_drops_role_rules() {
		$rules = $this->wpc()['wpc']['prices'];
		$rule  = SAMOMIND_Catalog_Tiers::wpc_pick_rule( $rules, false );

		// The fixture's first rule is for administrators: never sent. The next one is for everyone.
		$this->assertSame( 'all', $rule['role'] );
		$this->assertSame( 'tiered', $rule['method'] );
	}

	public function test_wpc_drops_rules_for_logged_in_users_and_for_a_role() {
		foreach ( array( 'wpcpq_user', 'wholesale_customer', 'administrator' ) as $role ) {
			$only = array(
				'aa11' => array(
					'role'  => $role,
					'tiers' => array( array( 'quantity' => '5', 'price' => '1' ) ),
				),
			);
			$this->assertNull( SAMOMIND_Catalog_Tiers::wpc_pick_rule( $only, false ), $role );
		}
		foreach ( array( 'all', 'wpcpq_all', 'wpcpq_guest' ) as $role ) {
			$only = array(
				'aa11' => array(
					'role'  => $role,
					'tiers' => array( array( 'quantity' => '5', 'price' => '1' ) ),
				),
			);
			$this->assertIsArray( SAMOMIND_Catalog_Tiers::wpc_pick_rule( $only, false ), $role );
		}
	}

	public function test_wpc_skips_a_rule_that_leaves_out_products_on_sale() {
		$rules = array(
			'aa11' => array(
				'role'           => 'all',
				'exclude_onsale' => 'yes',
				'tiers'          => array( array( 'quantity' => '5', 'price' => '1' ) ),
			),
		);
		$this->assertNull( SAMOMIND_Catalog_Tiers::wpc_pick_rule( $rules, true ) );
		$this->assertIsArray( SAMOMIND_Catalog_Tiers::wpc_pick_rule( $rules, false ) );
	}

	public function test_wpc_the_old_all_rule_is_tried_last() {
		$rules = array(
			'all'  => array( 'role' => 'all', 'method' => 'volume', 'tiers' => array( array( 'quantity' => '2', 'price' => '1' ) ) ),
			'bb22' => array( 'role' => 'all', 'method' => 'tiered', 'tiers' => array( array( 'quantity' => '3', 'price' => '2' ) ) ),
		);
		$this->assertSame( 'tiered', SAMOMIND_Catalog_Tiers::wpc_pick_rule( $rules, false )['method'] );
	}

	public function test_wpc_a_rule_limited_to_terms_is_not_judged_here() {
		$rules = array(
			'aa11' => array(
				'role'      => 'all',
				'apply'     => 'product_cat',
				'apply_val' => 'inverters',
				'tiers'     => array( array( 'quantity' => '5', 'price' => '1' ) ),
			),
		);
		$this->assertFalse( SAMOMIND_Catalog_Tiers::wpc_pick_rule( $rules, false ), 'Which products it covers depends on their terms: no breaks, no guess.' );
	}

	public function test_wpc_volume_is_whole_order_and_tiered_is_per_band() {
		$tiers = array( array( 'quantity' => '10', 'price' => '90' ) );

		$volume = SAMOMIND_Catalog_Tiers::wpc_bands( array( 'method' => 'volume', 'tiers' => $tiers ), 100.0, $this->format );
		$tiered = SAMOMIND_Catalog_Tiers::wpc_bands( array( 'method' => 'tiered', 'tiers' => $tiers ), 100.0, $this->format );

		$this->assertSame( 'whole_order', $volume['method'] );
		$this->assertSame( 'per_band', $tiered['method'] );
		$this->assertNull( SAMOMIND_Catalog_Tiers::wpc_bands( array( 'method' => 'average', 'tiers' => $tiers ), 100.0, $this->format ) );
	}

	public function test_wpc_percentage_and_amount_tiers_become_unit_prices_on_the_base() {
		// The fixture's tiered rule: 90 flat, 80% of the base, base minus 30. Checked against the plugin's own arithmetic in the local install.
		$rule   = $this->wpc()['wpc']['prices']['cd34'];
		$breaks = SAMOMIND_Catalog_Tiers::wpc_bands( $rule, 100.0, $this->format );

		$this->assertSame( 'per_band', $breaks['method'] );
		$this->assertSame(
			array(
				array( 'from' => 1, 'to' => 9, 'unit_price' => '100.00' ),
				array( 'from' => 10, 'to' => 49, 'unit_price' => '90.00' ),
				array( 'from' => 50, 'to' => 99, 'unit_price' => '80.00' ),
				array( 'from' => 100, 'to' => null, 'unit_price' => '70.00' ),
			),
			$breaks['bands']
		);
	}

	public function test_wpc_unit_prices_follow_the_plugins_forms() {
		$this->assertSame( 100.0, SAMOMIND_Catalog_Tiers::wpc_unit_price( '', 100.0 ) );
		$this->assertSame( 100.0, SAMOMIND_Catalog_Tiers::wpc_unit_price( '100%', 100.0 ) );
		$this->assertSame( 12.5, SAMOMIND_Catalog_Tiers::wpc_unit_price( '12.5', 100.0 ) );
		$this->assertSame( 95.0, SAMOMIND_Catalog_Tiers::wpc_unit_price( '-5', 100.0 ) );
		$this->assertSame( 105.0, SAMOMIND_Catalog_Tiers::wpc_unit_price( '+5', 100.0 ) );
		$this->assertSame( 80.0, SAMOMIND_Catalog_Tiers::wpc_unit_price( '80%', 100.0 ) );
	}

	public function test_wpc_data_that_cannot_be_read_with_certainty_gives_no_breaks() {
		foreach ( array( 'about 5', '5 euro', '1,5', '--5', '5%%', 'free' ) as $price ) {
			$this->assertNull( SAMOMIND_Catalog_Tiers::wpc_unit_price( $price, 100.0 ), $price );
			$rule = array( 'method' => 'volume', 'tiers' => array( array( 'quantity' => '5', 'price' => $price ) ) );
			$this->assertNull( SAMOMIND_Catalog_Tiers::wpc_bands( $rule, 100.0, $this->format ), $price );
		}
		// A fractional or missing quantity.
		foreach ( array( '2.5', '', 'ten', '0' ) as $quantity ) {
			$rule = array( 'method' => 'volume', 'tiers' => array( array( 'quantity' => $quantity, 'price' => '5' ) ) );
			$this->assertNull( SAMOMIND_Catalog_Tiers::wpc_bands( $rule, 100.0, $this->format ), 'quantity ' . $quantity );
		}
		$this->assertNull( SAMOMIND_Catalog_Tiers::wpc_bands( array( 'method' => 'volume', 'tiers' => 'nope' ), 100.0, $this->format ) );
		$this->assertNull( SAMOMIND_Catalog_Tiers::wpc_bands( array( 'method' => 'volume', 'tiers' => array( 'x' ) ), 100.0, $this->format ) );
	}

	// ---- product and variants ----------------------------------------------

	public function test_a_variant_that_has_the_products_breaks_sends_none() {
		$breaks = array( 'method' => 'whole_order', 'bands' => array( array( 'from' => 1, 'to' => null, 'unit_price' => '5.00' ) ) );
		$own    = array( 'method' => 'per_band', 'bands' => array( array( 'from' => 1, 'to' => null, 'unit_price' => '4.00' ) ) );

		$combined = SAMOMIND_Catalog_Tiers::combine( $breaks, array( 11 => $breaks, 12 => $own ) );

		$this->assertSame( $breaks, $combined['product'] );
		$this->assertNull( $combined['variants'][11] );
		$this->assertSame( $own, $combined['variants'][12] );
	}

	public function test_when_a_variant_has_none_the_product_cannot_stand_for_it() {
		$breaks = array( 'method' => 'whole_order', 'bands' => array( array( 'from' => 1, 'to' => null, 'unit_price' => '5.00' ) ) );

		$combined = SAMOMIND_Catalog_Tiers::combine( $breaks, array( 11 => $breaks, 12 => null ) );

		$this->assertNull( $combined['product'], 'The contract cannot say "this variant has none", so the product sends none.' );
		$this->assertSame( array( 11 => $breaks, 12 => null ), $combined['variants'], 'Each variant that has breaks keeps its own.' );
	}

	// ---- which plugin ------------------------------------------------------

	protected function tearDown(): void {
		SAMOMIND_Catalog_Tiers::$installed_override = null;
		parent::tearDown();
	}

	public function test_the_pricing_plugin_names() {
		\Brain\Monkey\Functions\when( 'apply_filters' )->alias(
			function ( $hook, $value ) {
				return $value;
			}
		);

		SAMOMIND_Catalog_Tiers::$installed_override = array();
		$this->assertSame( 'none', SAMOMIND_Catalog_Tiers::detect() );

		SAMOMIND_Catalog_Tiers::$installed_override = array( 'tiered_pricing_table' => '8.4.11' );
		$this->assertSame( 'tiered_pricing_table', SAMOMIND_Catalog_Tiers::detect() );
		SAMOMIND_Catalog_Tiers::$installed_override = array( 'tiered_pricing_table' => '8.9.0' );
		$this->assertSame( 'tiered_pricing_table', SAMOMIND_Catalog_Tiers::detect() );

		SAMOMIND_Catalog_Tiers::$installed_override = array( 'wpc_price_by_quantity' => '5.5.1' );
		$this->assertSame( 'wpc_price_by_quantity', SAMOMIND_Catalog_Tiers::detect() );
	}

	public function test_a_version_outside_the_tested_range_is_other() {
		foreach ( array(
			array( 'tiered_pricing_table', '8.4.10' ),
			array( 'tiered_pricing_table', '9.0.0' ),
			array( 'wpc_price_by_quantity', '5.5.0' ),
			array( 'wpc_price_by_quantity', '6.0.0' ),
		) as $case ) {
			SAMOMIND_Catalog_Tiers::$installed_override = array( $case[0] => $case[1] );
			$this->assertSame( 'other', SAMOMIND_Catalog_Tiers::detect(), $case[0] . ' ' . $case[1] );
		}
	}

	public function test_two_pricing_plugins_at_once_are_other() {
		SAMOMIND_Catalog_Tiers::$installed_override = array(
			'tiered_pricing_table'  => '8.4.11',
			'wpc_price_by_quantity' => '5.5.1',
		);
		$this->assertSame( 'other', SAMOMIND_Catalog_Tiers::detect() );
	}

	public function test_the_meta_keys_that_queue_a_push() {
		foreach ( array( '_fixed_price_rules', '_percentage_price_rules', '_amount_price_rules', '_tiered_price_rules_type', 'wpcpq_enable', 'wpcpq_prices' ) as $key ) {
			$this->assertTrue( SAMOMIND_Catalog_Tiers::is_meta_key( $key ), $key );
		}
		$this->assertFalse( SAMOMIND_Catalog_Tiers::is_meta_key( '_price' ) );
		$this->assertFalse( SAMOMIND_Catalog_Tiers::is_meta_key( '_wholesale_fixed_price_rules' ), 'Role price meta is never watched, never read.' );
	}
}
