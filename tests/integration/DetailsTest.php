<?php
/**
 * Product and page details (0.5.0): the brand, the category paths, the
 * details and tabs of an item, the handshake that allows them and the
 * Details screens, against real WordPress, WooCommerce and ACF.
 *
 * Every assertion is on a field the plugin owns, never on a whole payload.
 *
 * @package SAMOMIND
 */

class DetailsTest extends SAMOMIND_Catalog_TestCase {

	protected function setUp(): void {
		parent::setUp();
		SAMOMIND()->connection->forget();
		foreach ( $this->options() as $option ) {
			delete_option( $option );
		}
		SAMOMIND()->details->clear_problems();
	}

	protected function tearDown(): void {
		foreach ( $this->options() as $option ) {
			delete_option( $option );
		}
		delete_option( SAMOMIND_Sync::CARDS_OPTION );
		foreach ( array( 'pa_brand', 'brands' ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}
		remove_all_filters( 'SAMOMIND/catalog/brand_taxonomy' );
		remove_all_filters( 'SAMOMIND/details/item' );
		unset( $_GET['type'], $_GET['view'], $_GET['item'], $_GET['item_id'], $_GET['checked'] );
		// The screens set an admin screen; the next test runs on the front end.
		set_current_screen( 'front' );
		parent::tearDown();
	}

	private function options() {
		return array( SAMOMIND_Details::OPTION, SAMOMIND_Details::STATE_OPTION, SAMOMIND_Details::PROBLEMS_OPTION, SAMOMIND_Details_Discovery::OPTION, 'samomind_catalog' );
	}

	/**
	 * Say what Samomind says in a connect or check-in response.
	 */
	private function accept( array $accepts = array( 'details_v1' ) ) {
		SAMOMIND()->details->read_accepts( array( 'accepts' => $accepts ) );
	}

	/**
	 * The document of a product as the push builds it.
	 */
	private function document( $product ) {
		$id = is_object( $product ) ? $product->get_id() : (int) $product;
		return SAMOMIND()->content->get_document( $id, 200000 );
	}

	private function detail( array $document, $key ) {
		foreach ( isset( $document['details'] ) ? $document['details'] : array() as $detail ) {
			if ( $detail['key'] === $key ) {
				return $detail;
			}
		}
		return null;
	}

	private function with_terms( $product, $taxonomy, array $term_ids ) {
		wp_set_object_terms( $product->get_id(), $term_ids, $taxonomy );
	}

	private function discover() {
		return SAMOMIND()->details->discovery->refresh();
	}

	// ---- the brand ---------------------------------------------------------------------

	public function test_the_brand_comes_from_the_shops_own_brand_list_and_the_child_wins() {
		$parent  = $this->make_term( 'Deye', 'product_brands' );
		$child   = $this->make_term( 'Deye Hybrid', 'product_brands', array( 'parent' => $parent ) );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_brands', array( $parent, $child ) );

		$this->assertSame( 'Deye Hybrid', $this->part( $product )['brand'] );
	}

	public function test_woocommerce_own_brand_field_is_used_first() {
		$this->assertTrue( taxonomy_exists( 'product_brand' ), 'WooCommerce 11 has the brand taxonomy.' );
		$woo     = $this->make_term( 'Victron Energy', 'product_brand' );
		$own     = $this->make_term( 'Other', 'product_brands' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_brand', array( $woo ) );
		$this->with_terms( $product, 'product_brands', array( $own ) );

		$this->assertSame( 'Victron Energy', $this->part( $product )['brand'] );
	}

	public function test_the_brand_attribute_is_the_last_resort() {
		register_taxonomy( 'pa_brand', 'product', array( 'public' => true, 'label' => 'Brand' ) );
		$term    = $this->make_term( 'AllTop Solar', 'pa_brand' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'pa_brand', array( $term ) );

		$this->assertSame( 'AllTop Solar', $this->part( $product )['brand'] );
	}

	public function test_a_product_without_a_brand_has_none() {
		$this->assertNull( $this->part( $this->make_simple() )['brand'] );
	}

	public function test_the_owners_choice_decides_and_none_sends_no_brand() {
		$a       = $this->make_term( 'Deye', 'product_brands' );
		$b       = $this->make_term( 'Victron', 'product_brand' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_brands', array( $a ) );
		$this->with_terms( $product, 'product_brand', array( $b ) );
		$this->discover();

		update_option( SAMOMIND_Details::OPTION, array( 'brand' => 'product_brands' ), false );
		$this->assertSame( 'Deye', $this->part( $product )['brand'] );
		update_option( SAMOMIND_Details::OPTION, array( 'brand' => 'none' ), false );
		$this->assertNull( $this->part( $product )['brand'] );
	}

	public function test_a_developer_can_change_the_brand_taxonomy() {
		$a       = $this->make_term( 'Deye', 'product_brands' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_brands', array( $a ) );
		add_filter(
			'SAMOMIND/catalog/brand_taxonomy',
			function () {
				return '';
			}
		);
		$this->assertNull( $this->part( $product )['brand'] );
	}

	public function test_the_brand_list_is_never_also_sent_as_a_detail() {
		$a       = $this->make_term( 'Deye', 'product_brands' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_brands', array( $a ) );
		$this->discover();
		$this->accept();

		$document = $this->document( $product );
		$this->assertNull( $this->detail( $document, 'product_brands' ) );
	}

	// ---- category paths ----------------------------------------------------------------

	public function test_every_category_is_sent_as_a_path_with_its_ancestors_after_the_offer() {
		$solar     = $this->make_term( 'Solar', 'product_cat' );
		$batteries = $this->make_term( 'Batteries', 'product_cat', array( 'parent' => $solar ) );
		$offers    = $this->make_term( 'Offers', 'product_cat' );
		$black     = $this->make_term( 'Black Friday', 'product_cat', array( 'parent' => $offers ) );
		$kits      = $this->make_term( 'Kits', 'product_cat' );
		$product   = $this->make_simple();
		$this->with_terms( $product, 'product_cat', array( $batteries, $black, $kits ) );

		SAMOMIND()->catalog->read_advertisement( array( 'catalog' => array( 'api' => array( '1' ) ) ) );
		$this->assertArrayNotHasKey( 'category_paths', $this->part( $product ), 'Not offered, not sent.' );
		$this->assertSame( array( 'Solar', 'Batteries' ), $this->part( $product )['category_path'][0] === 'Solar' ? $this->part( $product )['category_path'] : array(), 'The old path stays.' );

		SAMOMIND()->catalog->read_advertisement( array( 'catalog' => array( 'api' => array( '1', 'category_paths' ) ) ) );
		$paths = $this->part( $product )['category_paths'];
		$this->assertCount( 3, $paths );
		$this->assertContains( array( 'Solar', 'Batteries' ), $paths );
		$this->assertContains( array( 'Offers', 'Black Friday' ), $paths );
		$this->assertContains( array( 'Kits' ), $paths );
		$this->assertArrayHasKey( 'category_path', $this->part( $product ) );
	}

	// ---- lists, fields, tables, tabs ----------------------------------------------------

	public function test_lists_become_details_and_a_hidden_list_does_not() {
		$w       = $this->make_term( '5 kW', 'product_wattage' );
		$w2      = $this->make_term( '8 kW', 'product_wattage' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_wattage', array( $w, $w2 ) );
		$this->discover();
		$this->accept();

		$detail = $this->detail( $this->document( $product ), 'product_wattage' );
		$this->assertNotNull( $detail );
		$this->assertSame( 'Wattage', $detail['name'] );
		$this->assertSame( 'list', $detail['source'] );
		$this->assertSame( 'filter', $detail['use'] );
		$this->assertEqualsCanonicalizing( array( '5 kW', '8 kW' ), $detail['values'] );
		$this->assertNull( $this->detail( $this->document( $product ), 'internal_flag' ), 'A list that is not public is not sent.' );
		$this->assertNull( $this->detail( $this->document( $product ), 'product_cat' ), 'Categories have their own field.' );
	}

	public function test_a_tag_list_is_text_by_default_and_the_owner_can_turn_a_list_off() {
		$tag     = $this->make_term( 'Hybrid', 'product_tag' );
		$w       = $this->make_term( '5 kW', 'product_wattage' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_tag', array( $tag ) );
		$this->with_terms( $product, 'product_wattage', array( $w ) );
		$this->discover();
		$this->accept();

		$this->assertSame( 'text', $this->detail( $this->document( $product ), 'product_tag' )['use'] );

		update_option( SAMOMIND_Details::OPTION, array( 'types' => array( 'product' => array( 'lists' => array( 'product_wattage' => array( 'send' => 0, 'use' => 'filter' ) ) ) ) ), false );
		$this->assertNull( $this->detail( $this->document( $product ), 'product_wattage' ) );
	}

	public function test_weight_and_dimensions_are_always_sent_as_platform_data() {
		$product = $this->make_simple();
		$product->set_weight( '120' );
		$product->set_length( '80' );
		$product->set_width( '40' );
		$product->set_height( '30' );
		$product->save();
		update_option( 'woocommerce_weight_unit', 'kg' );
		update_option( 'woocommerce_dimension_unit', 'cm' );
		$this->discover();
		$this->accept();

		$document = $this->document( $product );
		$this->assertSame( array( '120 kg' ), $this->detail( $document, 'std:weight' )['values'] );
		$this->assertSame( 'platform', $this->detail( $document, 'std:weight' )['source'] );
		$this->assertSame( array( '80 x 40 x 30 cm' ), $this->detail( $document, 'std:dimensions' )['values'] );
		$this->assertSame( 'text', $this->detail( $document, 'std:dimensions' )['use'] );
	}

	public function test_a_known_field_is_sent_and_an_unknown_one_waits_for_a_choice() {
		$product = $this->make_simple();
		update_post_meta( $product->get_id(), '_cr_mpn', 'SUN-16K-SG01' );
		update_post_meta( $product->get_id(), 'colour_note', 'Matt black' );
		$this->discover();
		$this->accept();

		$document = $this->document( $product );
		$this->assertSame( array( 'SUN-16K-SG01' ), $this->detail( $document, '_cr_mpn' )['values'] );
		$this->assertSame( 'code', $this->detail( $document, '_cr_mpn' )['use'] );
		$this->assertNull( $this->detail( $document, 'colour_note' ), 'Not identified: off until the owner turns it on.' );
		$this->assertSame( 1, SAMOMIND()->details->waiting_count() );

		update_option( SAMOMIND_Details::OPTION, array( 'types' => array( 'product' => array( 'fields' => array( 'colour_note' => array( 'send' => 1, 'use' => 'text' ) ) ) ) ), false );
		$this->assertSame( array( 'Matt black' ), $this->detail( $this->document( $product ), 'colour_note' )['values'] );
		$this->assertSame( 0, SAMOMIND()->details->waiting_count(), 'A decision clears the wait.' );
	}

	public function test_cost_of_goods_stock_and_private_values_are_never_sent_and_cannot_be_turned_on() {
		$product = $this->make_simple( array( 'stock' => 7 ) );
		update_post_meta( $product->get_id(), '_cogs_total_value', '55.00' );
		update_post_meta( $product->get_id(), '_wc_cog_cost', '40' );
		update_post_meta( $product->get_id(), 'supplier_name', 'Acme' );
		update_post_meta( $product->get_id(), 'wholesale_customer_wholesale_price', '70' );
		update_post_meta( $product->get_id(), '_purchase_note', 'Thanks' );
		update_post_meta( $product->get_id(), 'total_sales', '12' );
		update_post_meta( $product->get_id(), 'contact_line', 'sales@example.com' );
		update_post_meta( $product->get_id(), 'api_key', 'abc' );
		$found = $this->discover();
		$this->accept();

		// The owner tries to turn them all on.
		$choices = array();
		foreach ( array( '_cogs_total_value', '_wc_cog_cost', 'supplier_name', 'wholesale_customer_wholesale_price', '_purchase_note', 'total_sales', 'contact_line', 'api_key', '_stock' ) as $key ) {
			$choices[ $key ] = array( 'send' => 1, 'use' => 'filter' );
		}
		update_option( SAMOMIND_Details::OPTION, array( 'types' => array( 'product' => array( 'fields' => $choices ) ) ), false );

		$document = $this->document( $product );
		$json     = wp_json_encode( isset( $document['details'] ) ? $document['details'] : array() );
		foreach ( array( '55.00', '"40"', 'Acme', '"70"', 'Thanks', 'sales@example.com', 'abc' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json, $secret );
		}
		foreach ( array( '_cogs_total_value', '_wc_cog_cost', 'supplier_name', 'wholesale_customer_wholesale_price', '_purchase_note', 'total_sales', 'contact_line', 'api_key', '_stock' ) as $key ) {
			$this->assertNull( $this->detail( $document, $key ), $key );
		}
		foreach ( array( '_cogs_total_value', 'supplier_name', 'total_sales', 'contact_line' ) as $key ) {
			$this->assertSame( 'never', $found['types']['product']['fields'][ $key ]['bucket'], $key );
			$this->assertSame( '', $found['types']['product']['fields'][ $key ]['example'], 'Private values are not shown as examples.' );
		}
	}

	public function test_internal_keys_that_no_plugin_claims_are_not_listed() {
		$product = $this->make_simple();
		update_post_meta( $product->get_id(), '_yoast_wpseo_title', 'x' );
		update_post_meta( $product->get_id(), '_elementor_data', '[]' );
		$found = $this->discover();

		$this->assertArrayNotHasKey( '_yoast_wpseo_title', $found['types']['product']['fields'] );
		$this->assertArrayNotHasKey( '_elementor_data', $found['types']['product']['fields'] );
		$this->assertArrayNotHasKey( '_price', $found['types']['product']['fields'] );
	}

	public function test_an_acf_repeater_is_one_field_and_its_sub_keys_stay_hidden() {
		$this->assertTrue( function_exists( 'acf_add_local_field_group' ), 'ACF is installed in wp-env.' );
		acf_add_local_field_group(
			array(
				'key'      => 'group_samomind_test',
				'title'    => 'Specs',
				'fields'   => array(
					array(
						'key'        => 'field_samomind_specs',
						'label'      => 'Spec lines',
						'name'       => 'spec_lines',
						'type'       => 'repeater',
						'sub_fields' => array(
							array( 'key' => 'field_samomind_l', 'label' => 'Label', 'name' => 'label', 'type' => 'text' ),
							array( 'key' => 'field_samomind_v', 'label' => 'Value', 'name' => 'value', 'type' => 'text' ),
						),
					),
					array( 'key' => 'field_samomind_w', 'label' => 'Warranty', 'name' => 'warranty', 'type' => 'text' ),
				),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'product' ) ) ),
			)
		);
		$product = $this->make_simple();
		$id      = $product->get_id();
		update_post_meta( $id, 'spec_lines', 2 );
		update_post_meta( $id, '_spec_lines', 'field_samomind_specs' );
		update_post_meta( $id, 'spec_lines_0_label', 'Cycles' );
		update_post_meta( $id, 'spec_lines_0_value', '6000' );
		update_post_meta( $id, 'spec_lines_1_label', 'Depth of discharge' );
		update_post_meta( $id, 'spec_lines_1_value', '90%' );
		update_post_meta( $id, 'warranty', '5 years' );
		update_post_meta( $id, '_warranty', 'field_samomind_w' );
		$found = $this->discover();
		$this->accept();

		$fields = $found['types']['product']['fields'];
		$this->assertArrayHasKey( 'spec_lines', $fields );
		$this->assertSame( 'ACF', $fields['spec_lines']['source'] );
		$this->assertSame( 'Spec lines', $fields['spec_lines']['label'] );
		$this->assertArrayNotHasKey( 'spec_lines_0_label', $fields );
		$this->assertArrayNotHasKey( '_warranty', $fields, 'ACF reference keys never show.' );
		$this->assertSame( 'known', $fields['warranty']['bucket'] );

		$document = $this->document( $product );
		$this->assertSame( array( 'Cycles, 6000', 'Depth of discharge, 90%' ), $this->detail( $document, 'spec_lines' )['values'] );
		$this->assertSame( array( '5 years' ), $this->detail( $document, 'warranty' )['values'] );
		$this->assertSame( 'field', $this->detail( $document, 'warranty' )['source'] );
	}

	public function test_spec_tables_in_the_description_become_filter_details() {
		$product = $this->make_simple();
		wp_update_post(
			array(
				'ID'           => $product->get_id(),
				'post_content' => '<h3>Battery</h3><table><tr><td>Nominal Energy</td><td>16 kWh</td></tr><tr><td>Warranty</td><td>5 years</td></tr></table>'
					. '<table id="tablepress-2" class="tablepress"><thead><tr><th>Specification</th><th>Value</th></tr></thead><tbody><tr><td class="column-1">IP rating</td><td class="column-2">IP65</td></tr></tbody></table>'
					. '<table><tr><td>Size</td><td>Price</td><td>Stock</td></tr><tr><td>S</td><td>1</td><td>2</td></tr></table>',
			)
		);
		$this->discover();
		$this->accept();

		$document = $this->document( $product );
		$energy   = $this->detail( $document, 'table:nominal-energy' );
		$this->assertSame( array( '16 kWh' ), $energy['values'] );
		$this->assertSame( 'table', $energy['source'] );
		$this->assertSame( 'filter', $energy['use'] );
		$this->assertSame( 'Battery', $energy['section'] );
		$this->assertSame( array( 'IP65' ), $this->detail( $document, 'table:ip-rating' )['values'] );
		$this->assertNull( $this->detail( $document, 'table:size' ), 'A three column table is ignored.' );

		update_option( SAMOMIND_Details::OPTION, array( 'tables' => 0 ), false );
		$this->assertNull( $this->detail( $this->document( $product ), 'table:nominal-energy' ), 'The owner can turn spec tables off.' );
	}

	public function test_a_product_tab_is_sent_as_plain_text_and_reviews_are_not() {
		$product = $this->make_simple();
		$this->discover();
		$this->accept();

		$document = $this->document( $product );
		$titles   = array_column( isset( $document['tabs'] ) ? $document['tabs'] : array(), 'title' );
		$this->assertContains( 'Warranty', $titles );
		$this->assertNotContains( 'Reviews', $titles );
		$this->assertNotContains( 'Description', $titles );
		$warranty = $document['tabs'][ array_search( 'Warranty', $titles, true ) ];
		$this->assertStringContainsString( 'Five years on the battery', $warranty['text'] );
		$this->assertStringNotContainsString( '<', $warranty['text'] );
		// The table inside the tab became a detail too.
		$this->assertSame( array( '5 years' ), $this->detail( $document, 'table:battery-warranty' )['values'] );

		$found = SAMOMIND()->details->discovery->get();
		$this->assertSame( 'Warranty', $found['tabs']['fixture_warranty']['title'] );
		$this->assertArrayHasKey( 'reviews', $found['tabs'] );
	}

	public function test_a_tab_that_throws_or_prints_nothing_is_skipped_and_named() {
		$add = function ( $tabs ) {
			$tabs['fixture_throws'] = array(
				'title'    => 'Broken tab',
				'priority' => 50,
				'callback' => function () {
					echo 'half';
					throw new RuntimeException( 'no' );
				},
			);
			$tabs['fixture_empty']  = array(
				'title'    => 'Empty tab',
				'priority' => 51,
				'callback' => function () {},
			);
			return $tabs;
		};
		add_filter( 'woocommerce_product_tabs', $add, 30 );
		$product = $this->make_simple();
		$this->discover();
		$this->accept();
		$level = ob_get_level();

		$document = $this->document( $product );
		remove_filter( 'woocommerce_product_tabs', $add, 30 );

		$this->assertSame( $level, ob_get_level(), 'No output buffer is left open.' );
		$titles = array_column( isset( $document['tabs'] ) ? $document['tabs'] : array(), 'title' );
		$this->assertNotContains( 'Broken tab', $titles );
		$this->assertNotContains( 'Empty tab', $titles );
		$this->assertContains( 'Warranty', $titles, 'The other tabs still go.' );
		$problems = implode( ' | ', SAMOMIND()->details->get_problems() );
		$this->assertStringContainsString( 'Broken tab', $problems );
		$this->assertStringContainsString( 'Empty tab', $problems );
	}

	public function test_a_developer_can_drop_a_detail() {
		$w       = $this->make_term( '5 kW', 'product_wattage' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_wattage', array( $w ) );
		$this->discover();
		$this->accept();
		add_filter(
			'SAMOMIND/details/item',
			function ( $item ) {
				return 'product_wattage' === $item['key'] ? false : $item;
			}
		);
		$this->assertNull( $this->detail( $this->document( $product ), 'product_wattage' ) );
	}

	public function test_details_use_is_always_text_on_a_page_and_pages_get_their_fields() {
		$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'About' ) );
		$this->made( $page );
		update_post_meta( $page, 'team_size', '12' );
		$this->discover();
		$this->accept();
		update_option( SAMOMIND_Details::OPTION, array( 'types' => array( 'page' => array( 'fields' => array( 'team_size' => array( 'send' => 1, 'use' => 'filter' ) ) ) ) ), false );

		$document = SAMOMIND()->content->get_document( $page, 200000 );
		$detail   = $this->detail( $document, 'team_size' );
		$this->assertSame( array( '12' ), $detail['values'] );
		$this->assertSame( 'text', $detail['use'] );
		$this->assertArrayNotHasKey( 'tabs', $document );
	}

	public function test_the_details_obey_the_contract_limits() {
		$product = $this->make_simple();
		$terms   = array();
		for ( $i = 1; $i <= 30; $i++ ) {
			$terms[] = $this->make_term( 'Wattage ' . str_repeat( 'x', 150 ) . $i, 'product_wattage' );
		}
		$this->with_terms( $product, 'product_wattage', $terms );
		$this->discover();
		$this->accept();

		$detail = $this->detail( $this->document( $product ), 'product_wattage' );
		$this->assertLessThanOrEqual( 20, count( $detail['values'] ) );
		foreach ( $detail['values'] as $value ) {
			$this->assertLessThanOrEqual( 300, mb_strlen( $value ) );
		}
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_.:-]{1,100}$/', $detail['key'] );
	}

	public function test_feature_lists_and_option_tables_are_sent_as_text_and_real_specs_stay_filters() {
		$product = $this->make_simple();
		wp_update_post(
			array(
				'ID'           => $product->get_id(),
				'post_content' => '<h3>Features</h3><table><tr><td>1. LCD display</td><td>Yes</td></tr><tr><td>2x RS422 RJ45 socket</td><td>Included</td></tr><tr><td>6 inputs and 4 digital inputs/outputs</td><td>Yes</td></tr></table>'
					. '<h3>Sizes</h3><table><tr><td>150 Liters</td><td>KES 45,000</td></tr><tr><td>200 Liters</td><td>KES 52,000</td></tr></table>'
					. '<h3>Specification</h3><table><tr><td>Nominal Energy</td><td>16 kWh</td></tr><tr><td>Rated Power</td><td>5 kW</td></tr><tr><td>Phase</td><td>Single</td></tr></table>',
			)
		);
		$this->discover();
		$this->accept();

		$document = $this->document( $product );
		foreach ( array( 'table:1-lcd-display', 'table:2x-rs422-rj45-socket', 'table:6-inputs-and-4-digital-inputs-outputs', 'table:150-liters', 'table:200-liters' ) as $key ) {
			$detail = $this->detail( $document, $key );
			$this->assertNotNull( $detail, $key . ' is still sent.' );
			$this->assertSame( 'text', $detail['use'], $key );
		}
		foreach ( array( 'table:nominal-energy', 'table:rated-power', 'table:phase' ) as $key ) {
			$this->assertSame( 'filter', $this->detail( $document, $key )['use'], $key );
		}
	}

	// ---- the handshake ----------------------------------------------------------------

	public function test_nothing_new_is_sent_until_samomind_says_it_takes_details() {
		$w       = $this->make_term( '5 kW', 'product_wattage' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_wattage', array( $w ) );
		$this->discover();

		$document = $this->document( $product );
		$this->assertArrayNotHasKey( 'details', $document );
		$this->assertArrayNotHasKey( 'tabs', $document );

		$this->accept( array( 'something_else' ) );
		$this->assertArrayNotHasKey( 'details', $this->document( $product ), 'An unknown word allows nothing.' );

		$this->accept();
		$this->assertArrayHasKey( 'details', $this->document( $product ) );

		// A later response without it takes it back.
		SAMOMIND()->details->read_accepts( array( 'status' => 'active' ) );
		$this->assertArrayNotHasKey( 'details', $this->document( $product ) );
	}

	public function test_a_failed_request_says_nothing_about_what_is_accepted() {
		$this->accept();
		SAMOMIND()->details->read_accepts( new WP_Error( 'x', 'down' ) );
		$this->assertTrue( SAMOMIND()->details->is_accepted() );
	}

	public function test_unknown_keys_in_the_responses_are_ignored() {
		$this->answers['/connect'] = array(
			'source_id'                => self::SOURCE_ID,
			'checkin_interval_seconds' => 86400,
			'limits'                   => array(),
			'accepts'                  => array( 'details_v1', 'future_thing' ),
			'brand_new_key'            => array( 'a' => 1 ),
		);
		$this->assertIsArray( SAMOMIND()->connection->connect() );
		$this->assertTrue( SAMOMIND()->details->is_accepted() );
	}

	public function test_the_resend_runs_once_after_the_handshake_appears_and_not_before() {
		$this->make_simple();
		$this->make_simple( array( 'name' => 'Second' ) );
		update_option( SAMOMIND_Sync::CARDS_OPTION, SAMOMIND_Sync::CARDS_VERSION, true );
		SAMOMIND()->connection->update_state( array( 'source_id' => self::SOURCE_ID ) );

		// An old Samomind: nothing to resend.
		SAMOMIND()->details->read_accepts( array( 'status' => 'active' ) );
		SAMOMIND()->sync->maybe_resend_details();
		$this->assertSame( 'none', SAMOMIND()->details->get_state()['resend'] );
		$this->assertFalse( SAMOMIND()->sync->has_work() );

		// The handshake appears: one resend.
		$this->accept();
		$this->assertSame( 'pending', SAMOMIND()->details->get_state()['resend'] );
		SAMOMIND()->sync->maybe_resend_details();
		$this->drain();
		$this->assertSame( 'none', SAMOMIND()->details->get_state()['resend'] );
		$sent = count( $this->calls_to( '/documents' ) );
		$this->assertGreaterThan( 0, $sent );

		// The same offer again: nothing more.
		$this->accept();
		SAMOMIND()->sync->maybe_resend_details();
		$this->assertFalse( SAMOMIND()->sync->has_work() );
		$this->assertCount( $sent, $this->calls_to( '/documents' ) );
	}

	public function test_a_refusal_of_details_takes_them_back_and_sends_the_request_without_them() {
		$w       = $this->make_term( '5 kW', 'product_wattage' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_wattage', array( $w ) );
		$this->discover();
		$this->accept();
		SAMOMIND()->connection->update_state( array( 'source_id' => self::SOURCE_ID ) );
		$this->answers['/documents'] = function ( $body, $n ) {
			return 1 === $n ? array(
				'__status' => 422,
				'__body'   => array( 'detail' => array( 'code' => 'invalid', 'message' => 'no' ) ),
			) : null;
		};

		$result = SAMOMIND()->catalog->post(
			new SAMOMIND_Client( 'https://api.samomind.com', 'k', self::INGEST ),
			'/documents',
			array( 'source_id' => self::SOURCE_ID, 'documents' => array( $this->document( $product ) ) ),
			'key-1'
		);

		$this->assertIsArray( $result );
		$calls = $this->calls_to( '/documents' );
		$this->assertCount( 2, $calls );
		$this->assertArrayHasKey( 'details', $calls[0][1]['documents'][0] );
		$this->assertArrayNotHasKey( 'details', $calls[1][1]['documents'][0] );
		$this->assertFalse( SAMOMIND()->details->is_accepted() );
	}

	// ---- the screens --------------------------------------------------------------------

	private function as_admin() {
		wp_set_current_user( $this->make_user( 'administrator' ) );
		set_current_screen( 'samomind_page_samomind-details' );
	}

	private function page_output( array $get = array() ) {
		$_SERVER['HTTP_HOST'] = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'localhost';
		$_GET = array_merge( array( 'page' => SAMOMIND_Details_Admin::PAGE ), $get );
		ob_start();
		( new SAMOMIND_Details_Admin() )->render_page();
		return (string) ob_get_clean();
	}

	public function test_the_details_screen_shows_the_cards_for_products() {
		$a       = $this->make_term( 'Deye', 'product_brands' );
		$w       = $this->make_term( '5 kW', 'product_wattage' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_brands', array( $a ) );
		$this->with_terms( $product, 'product_wattage', array( $w ) );
		update_post_meta( $product->get_id(), 'colour_note', 'Matt black' );
		update_post_meta( $product->get_id(), '_cogs_total_value', '55' );
		$this->as_admin();

		$html = $this->page_output( array( 'type' => 'product' ) );

		foreach ( array( 'Product and page details', 'Brand comes from', 'Automatic: Brands (product_brands)', 'Product lists', 'Product fields', 'Product page tabs', 'Specification tables', 'Save changes', 'Your choice', 'colour_note', 'Never sent (', 'Cost of goods', 'Samomind is not using these details for this site yet', 'Never sent: reviews hold customer names', 'nav-tab-active' ) as $text ) {
			$this->assertStringContainsString( $text, $html, $text );
		}
		$this->assertStringContainsString( 'Warranty', $html, 'The custom tab is listed.' );
		$this->assertStringNotContainsString( '55', strip_tags( substr( $html, strpos( $html, 'Never sent (' ) ) ), 'No private value on the screen.' );
		$this->accept();
		$this->assertStringNotContainsString( 'not using these details', $this->page_output( array( 'type' => 'product' ) ) );
	}

	public function test_the_details_screen_for_pages_has_no_use_as_column() {
		$this->as_admin();
		$html = $this->page_output( array( 'type' => 'page' ) );
		$this->assertStringContainsString( 'Filters are for products only', $html );
		$this->assertStringNotContainsString( 'column-use', $html );
		$this->assertStringNotContainsString( 'Brand comes from', $html );
	}

	public function test_an_unused_list_on_the_posts_tab_says_posts_not_products() {
		$this->as_admin();
		$this->discover();
		$html = $this->page_output( array( 'type' => 'post' ) );
		$this->assertStringContainsString( 'No posts use it yet', $html );
		$this->assertStringNotContainsString( 'No products use it yet', $html );
	}

	public function test_the_details_screen_with_no_synced_types_says_so() {
		$this->as_admin();
		add_filter( 'SAMOMIND/content/post_types', '__return_empty_array', 99 );
		$html = $this->page_output();
		remove_filter( 'SAMOMIND/content/post_types', '__return_empty_array', 99 );
		$this->assertStringContainsString( 'No content is synced yet', $html );
	}

	public function test_the_preview_shows_what_would_be_sent_and_what_is_held_back() {
		$a       = $this->make_term( 'Deye', 'product_brands' );
		$product = $this->make_simple( array( 'name' => 'Deye battery' ) );
		$this->with_terms( $product, 'product_brands', array( $a ) );
		update_post_meta( $product->get_id(), 'colour_note', 'Matt black' );
		update_post_meta( $product->get_id(), '_cogs_total_value', '55' );
		$this->discover();
		$this->as_admin();

		$html = $this->page_output( array( 'type' => 'product', 'view' => 'preview', 'item' => $product->get_id() ) );

		foreach ( array( 'What we send for one product', 'Sent to Samomind', 'Built as a visitor who is not signed in sees it.', 'Deye', 'Brands list', 'Not sent for this product', 'Turn it on under Product fields', 'your buying cost', 'Back to details', 'Edit this product', 'Price, sale price, stock status, photo and options are sent as before.' ) as $text ) {
			$this->assertStringContainsString( $text, $html, $text );
		}
		$this->assertStringNotContainsString( '>55<', $html );
	}

	public function test_the_edit_screen_box_lists_what_the_item_sends() {
		$a       = $this->make_term( 'Deye', 'product_brands' );
		$product = $this->make_simple();
		$this->with_terms( $product, 'product_brands', array( $a ) );
		update_post_meta( $product->get_id(), 'colour_note', 'Matt black' );
		$this->discover();
		$this->as_admin();

		ob_start();
		( new SAMOMIND_Details_Admin() )->render_meta_box( get_post( $product->get_id() ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Brand: Deye', $html );
		$this->assertStringContainsString( 'Colour note is not sent. Decide in Details', $html );
		$this->assertStringContainsString( 'See everything we send', $html );
		$this->assertStringContainsString( 'Change what is sent for all products', $html );
	}

	public function test_the_status_card_and_the_menu_count_show_what_waits() {
		$product = $this->make_simple();
		update_post_meta( $product->get_id(), 'colour_note', 'Matt black' );
		$this->discover();
		$this->as_admin();

		ob_start();
		( new SAMOMIND_Details_Admin() )->render_status_card();
		$html = (string) ob_get_clean();
		foreach ( array( 'Product details', 'Waiting for your choice', 'Could not read', 'None. A tab or table we cannot read is named here.', 'Waiting for Samomind to accept details' ) as $text ) {
			$this->assertStringContainsString( $text, $html, $text );
		}

		global $submenu;
		$submenu = array();
		( new SAMOMIND_Details_Admin() )->register_menu();
		$this->assertStringContainsString( 'awaiting-mod', $submenu[ SAMOMIND_Admin::MENU_SLUG ][0][0] );
	}

	public function test_the_first_run_notice_shows_once_and_can_be_dismissed() {
		$this->discover();
		$this->as_admin();
		set_current_screen( 'plugins' );

		ob_start();
		( new SAMOMIND_Details_Admin() )->render_intro_notice();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Samomind can now use your product lists, fields and spec tables.', $html );
		$this->assertStringContainsString( 'Review details', $html );

		update_user_meta( get_current_user_id(), SAMOMIND_Admin::DISMISSED_NOTICES_META, array( SAMOMIND_Details_Admin::NOTICE_INTRO ) );
		ob_start();
		( new SAMOMIND_Details_Admin() )->render_intro_notice();
		$this->assertSame( '', (string) ob_get_clean() );

		set_current_screen( 'dashboard' );
		delete_user_meta( get_current_user_id(), SAMOMIND_Admin::DISMISSED_NOTICES_META );
		ob_start();
		( new SAMOMIND_Details_Admin() )->render_intro_notice();
		$this->assertSame( '', (string) ob_get_clean(), 'Only on this plugin\'s screens and the Plugins screen.' );
	}

	public function test_the_save_keeps_only_names_that_were_found_and_words_that_are_allowed() {
		$w = $this->make_term( '5 kW', 'product_wattage' );
		unset( $w );
		$product = $this->make_simple();
		update_post_meta( $product->get_id(), 'colour_note', 'x' );
		update_post_meta( $product->get_id(), '_cogs_total_value', '1' );
		$this->discover();
		$this->as_admin();

		$clean = ( new SAMOMIND_Details_Admin() )->sanitize(
			array(
				'type'       => 'product',
				'brand_seen' => 1,
				'brand'      => 'not_a_taxonomy',
				'tables_seen' => 1,
				'types'      => array(
					'product' => array(
						'lists'  => array(
							'product_wattage' => array( 'seen' => 1, 'send' => 1, 'use' => 'menu' ),
							'invented_list'   => array( 'seen' => 1, 'send' => 1, 'use' => 'filter' ),
						),
						'fields' => array(
							'colour_note'       => array( 'seen' => 1, 'send' => 1, 'use' => 'text' ),
							'_cogs_total_value' => array( 'seen' => 1, 'send' => 1, 'use' => 'filter' ),
							'invented_field'    => array( 'seen' => 1, 'send' => 1, 'use' => 'filter' ),
						),
					),
				),
			)
		);

		$this->assertSame( 'auto', $clean['brand'], 'An unknown brand list is not accepted.' );
		$this->assertSame( 0, $clean['tables'], 'An unticked box was posted as missing.' );
		$this->assertSame( 'filter', $clean['types']['product']['lists']['product_wattage']['use'], 'An unknown word becomes the default.' );
		$this->assertArrayNotHasKey( 'invented_list', $clean['types']['product']['lists'] );
		$this->assertSame( 1, $clean['types']['product']['fields']['colour_note']['send'] );
		$this->assertArrayNotHasKey( '_cogs_total_value', $clean['types']['product']['fields'], 'A never sent field cannot be turned on.' );
		$this->assertArrayNotHasKey( 'invented_field', $clean['types']['product']['fields'] );
		$this->assertSame( 'product', $clean['last_type'] );
	}

	public function test_a_save_asks_for_one_resend_of_that_type() {
		$this->accept();
		SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		$state           = SAMOMIND()->details->get_state();
		$state['stamp']  = SAMOMIND_VERSION;
		$state['resend'] = 'none';
		update_option( SAMOMIND_Details::STATE_OPTION, $state, false );
		$this->assertSame( 'none', SAMOMIND()->details->get_state()['resend'] );

		SAMOMIND()->details->request_resend( 'product' );
		$this->assertSame( 'pending', SAMOMIND()->details->get_state()['resend'] );
		$this->assertSame( 'product', SAMOMIND()->details->resend_scope() );
		SAMOMIND()->details->request_resend( 'page' );
		$this->assertSame( '', SAMOMIND()->details->resend_scope(), 'Two types: all.' );
	}
}
