<?php
/**
 * The catalog part of a product, built from real WooCommerce products
 * (docs/CATALOG_CONTRACT.md 5.3 and 5.4): prices as a guest sees them, types,
 * variants, quantity rules, images and the limits.
 *
 * @package SAMOMIND
 */

/**
 * A product of a type the catalog contract does not cover.
 */
class SAMOMIND_Test_Subscription_Product extends WC_Product_Simple {

	public function get_type() {
		return 'subscription';
	}
}

class CatalogProductTest extends SAMOMIND_Catalog_TestCase {

	public function test_the_deye_example_of_the_contract() {
		$registered = false;
		if ( ! taxonomy_exists( 'product_brand' ) ) {
			// WooCommerce before 9.6 may lack it; a brand plugin registers the same name.
			register_taxonomy( 'product_brand', 'product', array( 'public' => true ) );
			$registered = true;
		}
		$cat_parent = $this->make_term( 'Inverters', 'product_cat' );
		$cat_child  = $this->make_term( 'Single phase', 'product_cat', array( 'parent' => $cat_parent ) );
		$product    = $this->make_variable( array( 'Power' => array( '5 kW', '8 kW' ) ), array( 'name' => 'Deye 5 kW inverter', 'sku' => 'SUN-5K-SG04LP1' ) );
		wp_set_object_terms( $product->get_id(), array( $cat_child ), 'product_cat' );
		wp_set_object_terms( $product->get_id(), array( 'hybrid' ), 'product_tag' );
		$brand = $this->make_term( 'Deye', 'product_brand' );
		wp_set_object_terms( $product->get_id(), array( $brand ), 'product_brand' );
		$product->set_menu_order( 12 );
		$product->save();
		$this->set_tpt_tiers( $product->get_id(), array( 101 => '9500', 501 => '8000' ) );

		$part = $this->part( $product );

		$this->assertSame( 1, $part['v'] );
		$this->assertSame( 'variable', $part['type'] );
		$this->assertSame( '10000.00', $part['price'] );
		$this->assertSame( '10000.00', $part['regular_price'] );
		$this->assertNull( $part['sale_price'] );
		$this->assertFalse( $part['price_on_request'] );
		$this->assertSame( 'in_stock', $part['availability'] );
		$this->assertSame( 'Deye', $part['brand'] );
		if ( $registered ) {
			unregister_taxonomy( 'product_brand' );
		}
		$this->assertSame( array( 'Inverters', 'Single phase' ), $part['category_path'] );
		$this->assertSame( array( 'hybrid' ), $part['tags'] );
		$this->assertSame( 'SUN-5K-SG04LP1', $part['sku'] );
		$this->assertNull( $part['gtin'] );
		$this->assertSame( 12, $part['position'] );
		$this->assertSame( array( array( 'name' => 'Power', 'values' => array( '5 kW', '8 kW' ) ) ), $part['options'] );
		$this->assertSame( array( 'min' => 1, 'max' => null, 'step' => 1 ), $part['qty_rules'] );
		$this->assertSame(
			array(
				'method' => 'whole_order',
				'bands'  => array(
					array( 'from' => 1, 'to' => 100, 'unit_price' => '10000.00' ),
					array( 'from' => 101, 'to' => 500, 'unit_price' => '9500.00' ),
					array( 'from' => 501, 'to' => null, 'unit_price' => '8000.00' ),
				),
			),
			$part['breaks']
		);
		$this->assertSame( 'tiered_pricing_table', $part['pricing_plugin'] );
		$this->assertFalse( $part['variants_truncated'] );

		$this->assertCount( 2, $part['variants'] );
		$first = $part['variants'][0];
		$this->assertSame( array( 'Power' => '5 kW' ), $first['options'] );
		$this->assertSame( '10000.00', $first['price'] );
		$this->assertSame( 'in_stock', $first['availability'] );
		$this->assertNull( $first['breaks'], 'The variant has the product breaks: it sends none.' );
		$this->assertStringStartsWith( 'https://shop.example/', $first['url'] );
		$this->assertStringContainsString( 'attribute_power=', $first['url'] );
		$this->assertSame( array( 'id', 'sku', 'url', 'image_url', 'options', 'price', 'regular_price', 'sale_price', 'availability', 'qty_rules', 'breaks' ), array_keys( $first ) );
		$this->assertSame( '11000.00', $part['variants'][1]['price'] );

		// The key order and names are the contract's.
		$this->assertSame(
			array( 'v', 'type', 'price', 'regular_price', 'sale_price', 'price_on_request', 'availability', 'brand', 'category_path', 'tags', 'sku', 'gtin', 'position', 'image_url', 'attributes', 'options', 'variants', 'qty_rules', 'breaks', 'pricing_plugin', 'variants_truncated' ),
			array_keys( $part )
		);
	}

	public function test_prices_are_decimal_strings_rounded_to_the_shops_decimals() {
		$product = $this->make_simple( array( 'price' => '1234.5678' ) );
		$this->assertSame( '1234.57', $this->part( $product )['price'] );

		update_option( 'woocommerce_price_num_decimals', '0' );
		$this->assertSame( '1235', $this->part( $product )['price'] );

		update_option( 'woocommerce_price_num_decimals', '3' );
		$this->assertSame( '1234.568', $this->part( $product )['price'] );
	}

	public function test_a_sale_price_is_sent_only_while_the_sale_is_active() {
		$on = $this->make_simple( array( 'price' => '110', 'sale' => '89' ) );
		$part = $this->part( $on );
		$this->assertSame( '89.00', $part['price'] );
		$this->assertSame( '110.00', $part['regular_price'] );
		$this->assertSame( '89.00', $part['sale_price'] );

		$later = $this->make_simple( array( 'price' => '110', 'sale' => '89' ) );
		$later->set_date_on_sale_from( gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ) );
		$later->save();
		$part = $this->part( $later );
		$this->assertNull( $part['sale_price'], 'A sale that starts later is not active now.' );
		$this->assertSame( '110.00', $part['price'] );

		$ended = $this->make_simple( array( 'price' => '110', 'sale' => '89' ) );
		$ended->set_date_on_sale_from( gmdate( 'Y-m-d', time() - 9 * DAY_IN_SECONDS ) );
		$ended->set_date_on_sale_to( gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) );
		$ended->save();
		$this->assertNull( $this->part( $ended )['sale_price'], 'A sale that ended is not active.' );
	}

	public function test_an_empty_or_hidden_price_is_null_with_price_on_request() {
		$empty = new WC_Product_Simple();
		$empty->set_name( 'Ask us' );
		$empty->set_status( 'publish' );
		$this->made( $empty->save() );
		$part = $this->part( $empty );
		$this->assertNull( $part['price'] );
		$this->assertTrue( $part['price_on_request'] );

		$hidden = $this->make_simple( array( 'price' => '50' ) );
		add_filter( 'woocommerce_get_price_html', '__return_empty_string' );
		$part = $this->part( $hidden );
		remove_filter( 'woocommerce_get_price_html', '__return_empty_string' );
		$this->assertNull( $part['price'] );
		$this->assertNull( $part['regular_price'] );
		$this->assertTrue( $part['price_on_request'], 'A price the guest cannot see.' );
	}

	public function test_the_price_follows_the_shops_tax_display_for_a_guest_at_the_base_location() {
		update_option( 'woocommerce_default_country', 'KE' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'KE',
				'tax_rate'          => '16.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
		$product = $this->make_simple( array( 'price' => '100' ) );

		update_option( 'woocommerce_tax_display_shop', 'incl' );
		$this->assertSame( '116.00', $this->part( $product )['price'] );
		$this->assertSame( 'incl', SAMOMIND()->catalog->shop_object()['tax_display'] );

		update_option( 'woocommerce_tax_display_shop', 'excl' );
		$this->assertSame( '100.00', $this->part( $product )['price'] );
		$this->assertSame( 'excl', SAMOMIND()->catalog->shop_object()['tax_display'] );

		update_option( 'woocommerce_calc_taxes', 'no' );
		$this->assertSame( 'unknown', SAMOMIND()->catalog->shop_object()['tax_display'], 'A shop without tax: "Estimate before delivery" is true.' );

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore
	}

	public function test_a_role_price_that_changes_the_price_for_an_admin_never_reaches_the_push() {
		$admin   = $this->make_user( 'administrator' );
		$product = $this->make_simple( array( 'price' => '100' ) );
		$wholesale = function ( $price ) {
			return current_user_can( 'manage_options' ) ? '60' : $price;
		};
		add_filter( 'woocommerce_product_get_price', $wholesale );
		add_filter( 'woocommerce_product_get_regular_price', $wholesale );

		wp_set_current_user( $admin );
		$this->assertSame( 60.0, (float) wc_get_product( $product->get_id() )->get_price(), 'The filter does change the price for an admin.' );

		// The push is built while the admin is the current user (a worker run in an admin request).
		$before = SAMOMIND()->content->get_document( $product->get_id(), 50000 );
		$this->advertise();
		$document = SAMOMIND()->content->get_document( $product->get_id(), 50000 );

		remove_filter( 'woocommerce_product_get_price', $wholesale );
		remove_filter( 'woocommerce_product_get_regular_price', $wholesale );

		$this->assertSame( '100.00', $document['catalog']['price'], 'The guest price, not the admin price.' );
		$this->assertSame( '100.00', $document['catalog']['regular_price'] );
		$this->assertSame( $admin, get_current_user_id(), 'The admin is the current user again.' );
	}

	public function test_the_text_and_the_price_fields_show_the_guest_price_in_an_admin_request() {
		$admin   = $this->make_user( 'administrator' );
		$product = $this->make_simple( array( 'price' => '100' ) );
		$wholesale = function ( $price ) {
			return current_user_can( 'manage_options' ) ? '60' : $price;
		};
		add_filter( 'woocommerce_product_get_price', $wholesale );
		add_filter( 'woocommerce_product_get_regular_price', $wholesale );

		// Nothing is advertised: this is the 0.4.1 document, built under an admin.
		wp_set_current_user( $admin );
		$as_admin = SAMOMIND()->content->get_document( $product->get_id(), 50000 );
		$this->assertSame( $admin, get_current_user_id(), 'The admin is the current user again.' );
		wp_set_current_user( 0 );
		$as_guest = SAMOMIND()->content->get_document( $product->get_id(), 50000 );

		remove_filter( 'woocommerce_product_get_price', $wholesale );
		remove_filter( 'woocommerce_product_get_regular_price', $wholesale );

		$this->assertArrayNotHasKey( 'catalog', $as_admin, 'No advertisement, no catalog part.' );
		$this->assertSame( $as_guest, $as_admin, 'An admin request gives the same document as a visitor.' );
		$this->assertStringContainsString( '100', wp_json_encode( $as_admin['fields'] ) );
		$this->assertStringNotContainsString( '60', wp_json_encode( $as_admin['fields'] ), 'No role price in the fields.' );
	}

	public function test_the_user_is_restored_when_the_build_throws() {
		$admin = $this->make_user( 'administrator' );
		wp_set_current_user( $admin );

		try {
			SAMOMIND_Catalog::as_guest(
				function () {
					$this->assertSame( 0, get_current_user_id() );
					throw new RuntimeException( 'boom' );
				}
			);
			$this->fail( 'The exception should come out.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}

		$this->assertSame( $admin, get_current_user_id() );
		$this->assertFalse( has_filter( 'woocommerce_customer_taxable_address', array( 'SAMOMIND_Catalog', 'base_location' ) ), 'The tax filter is taken off again.' );
		$this->assertFalse( has_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' ) );
	}

	public function test_a_cron_run_gives_the_same_prices_as_an_admin_run() {
		$admin   = $this->make_user( 'administrator' );
		$product = $this->make_simple( array( 'price' => '100' ) );
		$this->advertise();

		wp_set_current_user( 0 );
		$cron = SAMOMIND()->content->get_document( $product->get_id(), 50000 );
		wp_set_current_user( $admin );
		$admin_run = SAMOMIND()->content->get_document( $product->get_id(), 50000 );

		$this->assertSame( $cron['catalog'], $admin_run['catalog'] );
	}

	public function test_a_grouped_product_has_no_price_and_no_variants() {
		$child = $this->make_simple( array( 'price' => '20' ) );
		$group = new WC_Product_Grouped();
		$group->set_name( 'Starter set' );
		$group->set_status( 'publish' );
		$group->set_children( array( $child->get_id() ) );
		$this->made( $group->save() );

		$part = $this->part( $group );

		$this->assertSame( 'grouped', $part['type'] );
		$this->assertNull( $part['price'] );
		$this->assertFalse( $part['price_on_request'], 'A range is not a price, and it is not "on request" either.' );
		$this->assertSame( array(), $part['variants'] );
	}

	public function test_an_external_product_is_a_simple_priced_product() {
		$external = new WC_Product_External();
		$external->set_name( 'Elsewhere' );
		$external->set_status( 'publish' );
		$external->set_regular_price( '30' );
		$external->set_sale_price( '25' );
		$external->set_product_url( 'https://other.example/buy' );
		$this->made( $external->save() );

		$part = $this->part( $external );

		$this->assertSame( 'external', $part['type'] );
		$this->assertSame( '25.00', $part['price'] );
		$this->assertSame( '30.00', $part['regular_price'] );
		$this->assertSame( '25.00', $part['sale_price'] );
		$this->assertSame( array(), $part['variants'] );
	}

	public function test_any_other_product_type_gets_no_catalog_part_and_the_text_push_is_unchanged() {
		$this->advertise();
		$bundle = new class() extends WC_Product_Simple {
			public function get_type() {
				return 'bundle';
			}
		};
		$bundle->set_name( 'Kit' );
		$bundle->set_status( 'publish' );
		$bundle->set_regular_price( '10' );
		$this->made( $bundle->save() );
		$this->assertNull( SAMOMIND_Catalog_Product::build( $bundle ) );
		$this->assertNull( SAMOMIND_Catalog_Product::live( $bundle ) );

		// A product the shop stores as a type this plugin does not cover: the document is built, with no catalog part.
		$bundle_id = $bundle->get_id();
		$map       = function ( $class, $type, $post_type, $id = 0 ) use ( $bundle_id ) {
			return (int) $id === $bundle_id ? 'SAMOMIND_Test_Subscription_Product' : $class;
		};
		add_filter( 'woocommerce_product_class', $map, 10, 4 );
		$document = SAMOMIND()->content->get_document( $bundle_id, 50000 );
		remove_filter( 'woocommerce_product_class', $map, 10 );
		$this->assertNotNull( $document );
		$this->assertArrayNotHasKey( 'catalog', $document );
		$this->assertSame( 'Kit', $document['title'] );
	}

	public function test_a_product_with_an_any_attribute_value_sends_its_variants_with_null_for_the_open_option() {
		$product = $this->make_variable( array( 'Power' => array( '5 kW', '8 kW', '10 kW' ) ), array( 'any' => 1 ) );

		$part = $this->part( $product );

		$this->assertCount( 3, $part['variants'] );
		$this->assertSame( array( '5 kW', null, '10 kW' ), array_column( array_column( $part['variants'], 'options' ), 'Power' ) );
		$this->assertSame( array( '5 kW', '8 kW', '10 kW' ), $part['options'][0]['values'], 'Every allowed value is listed.' );
		$this->assertFalse( $part['variants_truncated'] );
		$this->assertSame( 'variable', $part['type'] );
		$this->assertSame( '10000.00', $part['price'] );
		$this->assertNotEmpty( $part['attributes'] );
	}

	public function test_a_variant_has_one_value_per_option_name() {
		$product = $this->make_variable(
			array(
				'Power' => array( '5 kW', '8 kW' ),
				'Phase' => array( 'Single', 'Three' ),
			)
		);

		$part = $this->part( $product );

		$this->assertCount( 2, $part['variants'] );
		foreach ( $part['variants'] as $variant ) {
			$this->assertSame( array( 'Power', 'Phase' ), array_keys( $variant['options'] ) );
		}
		$this->assertSame( array( 'Power', 'Phase' ), array_column( $part['options'], 'name' ) );
	}

	public function test_more_than_a_hundred_variants_are_cut_and_marked() {
		$product = $this->make_variable( array( 'Size' => array( 'S', 'M', 'L', 'XL' ) ), array(), 101 );

		$part = $this->part( $product );

		$this->assertCount( 100, $part['variants'] );
		$this->assertTrue( $part['variants_truncated'] );
		$this->assertSame( 'S', $part['variants'][0]['options']['Size'], 'In menu order.' );
	}

	public function test_a_catalog_object_over_256_kb_is_not_sent_but_the_text_push_still_goes() {
		$this->advertise();
		$product = $this->make_variable( array( 'Size' => array( 'S', 'M', 'L', 'XL' ) ), array(), 100 );
		// Every variant address is long: 100 of them weigh far more than 256 KB.
		$long = function ( $link ) {
			return $link . '?' . str_repeat( 'x', 3000 );
		};
		add_filter( 'post_type_link', $long, 10 );

		$this->assertNull( $this->part( $product ) );
		$document = SAMOMIND()->content->get_document( $product->get_id(), 50000 );

		remove_filter( 'post_type_link', $long, 10 );

		$this->assertNotNull( $document );
		$this->assertArrayNotHasKey( 'catalog', $document );
		$this->assertSame( 'Deye inverter', $document['title'] );
	}

	public function test_thirteen_bands_give_no_breaks_and_twelve_do() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		$rules   = array();
		for ( $i = 1; $i <= 11; $i++ ) {
			$rules[ $i * 10 ] = (string) ( 100 - $i );
		}
		$this->set_tpt_tiers( $product->get_id(), $rules );
		$this->assertCount( 12, $this->part( $product )['breaks']['bands'] );

		$rules[200] = '50';
		$this->set_tpt_tiers( $product->get_id(), $rules );
		$this->assertNull( $this->part( $product )['breaks'] );
	}

	public function test_attributes_are_cut_to_30_by_20_values_by_80_characters() {
		$options = array();
		for ( $a = 1; $a <= 32; $a++ ) {
			$options[ 'Attribute ' . $a ] = array( 'only' );
		}
		$options['Colour'] = array_map(
			function ( $n ) {
				return 'Colour number ' . $n . ' ' . str_repeat( 'z', 90 );
			},
			range( 1, 25 )
		);
		$product = $this->make_simple();
		$attrs   = array();
		foreach ( $options as $label => $values ) {
			$attribute = new WC_Product_Attribute();
			$attribute->set_name( $label );
			$attribute->set_options( $values );
			$attribute->set_visible( true );
			$attrs[] = $attribute;
		}
		$product->set_attributes( $attrs );
		$product->save();

		$part = $this->part( $product );

		$this->assertCount( 30, $part['attributes'] );
		foreach ( $part['attributes'] as $attribute ) {
			$this->assertLessThanOrEqual( 20, count( $attribute['values'] ) );
			foreach ( $attribute['values'] as $value ) {
				$this->assertLessThanOrEqual( 80, mb_strlen( $value ) );
			}
		}
	}

	public function test_a_taxonomy_attribute_uses_the_term_names_for_options_and_variants() {
		$taxonomy = wc_attribute_taxonomy_name( 'size' );
		$old      = wc_attribute_taxonomy_id_by_name( $taxonomy );
		if ( $old ) {
			wc_delete_attribute( $old );
		}
		$created = wc_create_attribute( array( 'name' => 'Size', 'slug' => 'size' ) );
		$this->assertIsInt( $created );
		delete_transient( 'wc_attribute_taxonomies' );
		register_taxonomy( $taxonomy, 'product', array( 'hierarchical' => false ) );
		$GLOBALS['wc_product_attributes'][ $taxonomy ] = (object) array(
			'attribute_id'      => $created,
			'attribute_name'    => 'size',
			'attribute_label'   => 'Size',
			'attribute_type'    => 'select',
			'attribute_orderby' => 'menu_order',
			'attribute_public'  => 0,
		);
		$small = array( 'term_id' => $this->make_term( 'Small one', $taxonomy, array( 'slug' => 'small-one' ) ) );
		$large = array( 'term_id' => $this->make_term( 'Large one', $taxonomy, array( 'slug' => 'large-one' ) ) );

		$parent = new WC_Product_Variable();
		$parent->set_name( 'Tee' );
		$parent->set_status( 'publish' );
		$attribute = new WC_Product_Attribute();
		$attribute->set_id( $created );
		$attribute->set_name( $taxonomy );
		$attribute->set_options( array( $small['term_id'], $large['term_id'] ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$parent->set_attributes( array( $attribute ) );
		$parent_id = $this->made( $parent->save() );
		foreach ( array( 'small-one', 'large-one' ) as $slug ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( $taxonomy => $slug ) );
			$variation->set_regular_price( '20' );
			$variation->set_status( 'publish' );
			$this->made( $variation->save() );
		}
		WC_Product_Variable::sync( $parent_id );

		$part = $this->part( $parent_id );

		$this->assertSame( 'Size', $part['attributes'][0]['name'] );
		$this->assertSame( $taxonomy, $part['attributes'][0]['slug'] );
		$this->assertEqualsCanonicalizing( array( 'Small one', 'Large one' ), $part['options'][0]['values'] );
		$this->assertCount( 2, $part['variants'] );
		$this->assertEqualsCanonicalizing( array( 'Small one', 'Large one' ), array_column( array_column( $part['variants'], 'options' ), 'Size' ) );

		wc_delete_attribute( $created );
		unset( $GLOBALS['wc_product_attributes'][ $taxonomy ] );
		unregister_taxonomy( $taxonomy );
	}

	// ---- quantity rules (A1) ----------------------------------------------------

	public function test_minimum_and_step_come_from_a_rule() {
		$product = $this->make_simple();
		$min     = function () {
			return 6;
		};
		$step    = function () {
			return 3;
		};
		// Older WooCommerce reads only its Store API filters for these; newer reads both.
		add_filter( 'woocommerce_quantity_input_min', $min );
		add_filter( 'woocommerce_quantity_input_step', $step );
		add_filter( 'woocommerce_store_api_product_quantity_minimum', $min );
		add_filter( 'woocommerce_store_api_product_quantity_multiple_of', $step );

		$rules = $this->part( $product )['qty_rules'];

		remove_filter( 'woocommerce_quantity_input_min', $min );
		remove_filter( 'woocommerce_quantity_input_step', $step );
		remove_filter( 'woocommerce_store_api_product_quantity_minimum', $min );
		remove_filter( 'woocommerce_store_api_product_quantity_multiple_of', $step );
		$this->assertSame( array( 'min' => 6, 'max' => null, 'step' => 3 ), $rules );
	}

	public function test_a_product_sold_individually_has_a_maximum_of_one() {
		$product = $this->make_simple();
		$product->set_sold_individually( true );
		$product->save();

		$this->assertSame( array( 'min' => 1, 'max' => 1, 'step' => 1 ), $this->part( $product )['qty_rules'] );
	}

	public function test_a_maximum_from_a_min_max_plugin_is_sent() {
		$product = $this->make_simple();
		$cap     = function () {
			return 50;
		};
		add_filter( 'woocommerce_quantity_input_max', $cap );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', $cap );

		$rules = $this->part( $product )['qty_rules'];

		remove_filter( 'woocommerce_quantity_input_max', $cap );
		remove_filter( 'woocommerce_store_api_product_quantity_maximum', $cap );
		$this->assertSame( 50, $rules['max'] );
	}

	public function test_the_maximum_is_never_the_stock_level_and_no_stock_count_is_sent() {
		$product = $this->make_simple( array( 'stock' => 4731 ) );
		$limits  = ( new \Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits() )->get_add_to_cart_limits( wc_get_product( $product->get_id() ) );
		$this->assertSame( 4731, $limits['maximum'], 'WooCommerce itself caps the maximum at the stock level.' );

		$part = $this->part( $product );

		$this->assertNull( $part['qty_rules']['max'], 'A stock level is not a rule.' );
		$this->assertStringNotContainsString( '4731', (string) wp_json_encode( $part ), 'No field reveals a stock count.' );

		// Low stock below a rule's minimum does not leak either.
		$product->set_stock_quantity( 3 );
		$product->save();
		$this->assertSame( array( 'min' => 1, 'max' => null, 'step' => 1 ), $this->part( $product )['qty_rules'] );
	}

	public function test_the_default_maximum_is_never_sent() {
		$product = $this->make_simple();
		$this->assertNull( $this->part( $product )['qty_rules']['max'] );

		$wide = function () {
			return 9999;
		};
		add_filter( 'woocommerce_quantity_input_max', $wide );
		$max = $this->part( $product )['qty_rules']['max'];
		remove_filter( 'woocommerce_quantity_input_max', $wide );
		$this->assertNull( $max, 'A value equal to the default is not a rule.' );
	}

	public function test_a_variation_has_its_own_rules() {
		$product = $this->make_variable();
		$cap     = function ( $value, $variation ) {
			return $variation instanceof WC_Product_Variation ? 7 : $value;
		};
		add_filter( 'woocommerce_quantity_input_max', $cap, 10, 2 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', $cap, 10, 2 );

		$part = $this->part( $product );

		remove_filter( 'woocommerce_quantity_input_max', $cap, 10 );
		remove_filter( 'woocommerce_store_api_product_quantity_maximum', $cap, 10 );
		$this->assertNull( $part['qty_rules']['max'] );
		$this->assertSame( 7, $part['variants'][0]['qty_rules']['max'] );
	}

	// ---- brand, gtin, image ----------------------------------------------------------

	public function test_gtin_is_digits_and_dashes_only() {
		$product = $this->make_simple();
		if ( ! method_exists( $product, 'set_global_unique_id' ) ) {
			// WooCommerce before 9.2 has no GTIN field.
			$this->assertNull( $this->part( $product )['gtin'] );
			return;
		}
		$product->set_global_unique_id( '4006381333931' );
		$product->save();
		$this->assertSame( '4006381333931', $this->part( $product )['gtin'] );

		$product->set_global_unique_id( '4006-3813-33931' );
		$product->save();
		$this->assertSame( '4006-3813-33931', $this->part( $product )['gtin'] );
	}

	public function test_the_first_brand_term_is_the_brand() {
		$product = $this->make_simple();
		$this->assertNull( $this->part( $product )['brand'] );
		if ( ! taxonomy_exists( 'product_brand' ) ) {
			// WooCommerce before 9.6 may not have the brand taxonomy.
			return;
		}

		$first = $this->make_term( 'Acme brand', 'product_brand' );
		wp_set_object_terms( $product->get_id(), array( $first ), 'product_brand' );
		$this->assertSame( 'Acme brand', $this->part( $product )['brand'] );
	}

	/**
	 * An attachment with the sizes of a typical WooCommerce site, made without files.
	 */
	private function make_attachment( array $sizes, $width = 1200 ) {
		$id = wp_insert_attachment(
			array(
				'post_title'     => 'pic',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			'2026/12/pic.jpg'
		);
		$this->made( $id );
		$meta = array(
			'width'  => $width,
			'height' => $width,
			'file'   => '2026/12/pic.jpg',
			'sizes'  => array(),
		);
		foreach ( $sizes as $name => $px ) {
			$meta['sizes'][ $name ] = array(
				'file'      => 'pic-' . $px . 'x' . $px . '.jpg',
				'width'     => $px,
				'height'    => $px,
				'mime-type' => 'image/jpeg',
			);
		}
		wp_update_attachment_metadata( $id, $meta );
		return $id;
	}

	public function test_the_image_is_the_smallest_size_of_at_least_328_px_not_the_thumbnail() {
		$image   = $this->make_attachment( array( 'thumbnail' => 150, 'woocommerce_thumbnail' => 300, 'woocommerce_single' => 600, 'large' => 1024 ) );
		$product = $this->make_simple();
		$product->set_image_id( $image );
		$product->save();

		$url = $this->part( $product )['image_url'];

		$this->assertStringStartsWith( 'https://shop.example/', $url );
		$this->assertStringEndsWith( 'pic-600x600.jpg', $url );
	}

	public function test_a_variant_has_its_own_image_only_and_no_image_is_null() {
		$image   = $this->make_attachment( array( 'thumbnail' => 150, 'woocommerce_single' => 600 ) );
		$product = $this->make_variable();
		$this->assertNull( $this->part( $product )['image_url'], 'No image is null, never the placeholder.' );

		$variation = wc_get_product( $product->get_children()[0] );
		$variation->set_image_id( $image );
		$variation->save();

		$part = $this->part( $product );
		$this->assertStringEndsWith( 'pic-600x600.jpg', $part['variants'][0]['image_url'] );
		$this->assertNull( $part['variants'][1]['image_url'] );
	}

	public function test_an_image_that_is_not_https_is_null() {
		$image = $this->make_attachment( array( 'woocommerce_single' => 600 ) );
		add_filter( 'wp_get_attachment_image_src', '__return_false' );
		$http = function ( $url ) {
			return str_replace( 'https://', 'http://', $url );
		};
		add_filter( 'wp_get_attachment_image_url', $http );
		$product = $this->make_simple();
		$product->set_image_id( $image );
		$product->save();

		$url = $this->part( $product )['image_url'];

		remove_filter( 'wp_get_attachment_image_src', '__return_false' );
		remove_filter( 'wp_get_attachment_image_url', $http );
		$this->assertNull( $url );
	}

	// ---- eligibility (5.5) --------------------------------------------------------

	public function test_hiding_out_of_stock_products_queues_a_delete_and_back_in_stock_pushes_again() {
		$content = SAMOMIND()->content;
		$product = $this->make_simple( array( 'stock_status' => 'instock' ) );
		update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
		$this->assertTrue( $content->is_eligible( get_post( $product->get_id() ) ) );

		// It goes out of stock through WooCommerce's own save: the stock actions queue a delete.
		$product = wc_get_product( $product->get_id() );
		$product->set_stock_status( 'outofstock' );
		$product->save();
		$queue = SAMOMIND()->sync->get_queue();
		$this->assertSame( 'delete', $queue['items'][ (string) $product->get_id() ]['op'] );
		$this->assertFalse( $content->is_eligible( get_post( $product->get_id() ) ) );
		$this->assertNull( $content->get_document( $product->get_id(), 50000 ) );
		$this->assertNotContains( (string) $product->get_id(), array_column( $content->get_inventory(), 0 ) );

		// It comes back: a push, and it is in the reconcile list again.
		$product = wc_get_product( $product->get_id() );
		$product->set_stock_status( 'instock' );
		$product->save();
		$queue = SAMOMIND()->sync->get_queue();
		$this->assertSame( 'push', $queue['items'][ (string) $product->get_id() ]['op'] );
		$this->assertContains( (string) $product->get_id(), array_column( $content->get_inventory(), 0 ) );
	}

	public function test_an_out_of_stock_product_stays_in_when_the_shop_does_not_hide_them() {
		$product = $this->make_simple( array( 'stock_status' => 'outofstock' ) );
		$this->assertTrue( SAMOMIND()->content->is_eligible( get_post( $product->get_id() ) ) );
		$this->assertSame( 'out_of_stock', $this->part( $product )['availability'] );
	}

	public function test_hidden_private_protected_draft_and_excluded_products_stay_out() {
		$hidden = $this->make_simple();
		$hidden->set_catalog_visibility( 'hidden' );
		$hidden->save();
		$private = $this->make_simple( array( 'status' => 'private' ) );
		$draft   = $this->make_simple( array( 'status' => 'draft' ) );
		$locked  = $this->make_simple();
		wp_update_post( array( 'ID' => $locked->get_id(), 'post_password' => 'secret' ) );
		$excluded = $this->make_simple();
		$exclude  = function () use ( $excluded ) {
			return array( $excluded->get_id() );
		};
		add_filter( 'SAMOMIND/content/excluded_ids', $exclude );

		foreach ( array( $hidden, $private, $draft, $locked, $excluded ) as $product ) {
			$this->assertFalse( SAMOMIND()->content->is_eligible( get_post( $product->get_id() ) ), 'product ' . $product->get_id() );
		}

		remove_filter( 'SAMOMIND/content/excluded_ids', $exclude );
	}
}
