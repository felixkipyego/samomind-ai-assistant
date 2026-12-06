<?php
/**
 * What discovery finds and how it sorts it: lists, fields from form and
 * field plugins (stubs), the buckets, the masking of private examples.
 *
 * @package SAMOMIND
 */

use Brain\Monkey\Functions;

/**
 * Discovery that reads its meta keys from a script instead of the database.
 */
class SAMOMIND_Test_Discovery extends SAMOMIND_Details_Discovery {

	public $rows = array();

	protected function read_meta_keys( $type ) {
		unset( $type );
		return $this->rows;
	}

	protected function count_meta( $meta_key ) {
		unset( $meta_key );
		return 3;
	}

	public function fields( $type ) {
		return $this->discover_fields( $type );
	}

	public function claims_for( $type ) {
		return $this->claims( $type );
	}
}

class DetailsDiscoveryTest extends SAMOMIND_TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'get_registered_meta_keys' )->justReturn( array() );
		// A function a test mocks stays defined for the rest of the run, so each one answers "nothing" unless a test says more.
		Functions\when( 'rwmb_get_object_fields' )->justReturn( array() );
		Functions\when( 'acf_get_field_groups' )->justReturn( array() );
		Functions\when( 'acf_get_fields' )->justReturn( array() );
		Functions\when( 'jet_engine' )->justReturn( false );
		Functions\when( 'pods_api' )->justReturn(
			new class() {
				public function load_pod( $args ) {
					return false;
				}
			}
		);
		Functions\when( 'maybe_unserialize' )->alias(
			function ( $value ) {
				return is_string( $value ) && 'a:' === substr( $value, 0, 2 ) ? unserialize( $value ) : $value; // phpcs:ignore
			}
		);
	}

	private function row( $key, $count = 5, $example = 'x' ) {
		return array( 'k' => $key, 'c' => $count, 'ex' => $example );
	}

	public function test_a_key_no_plugin_claims_waits_for_a_choice_and_an_internal_one_is_hidden() {
		$discovery       = new SAMOMIND_Test_Discovery();
		$discovery->rows = array( $this->row( 'colour_note', 5, 'Matt black' ), $this->row( '_elementor_data' ), $this->row( '_yoast_wpseo_title' ) );
		$fields          = $discovery->fields( 'page' );

		$this->assertSame( 'choice', $fields['colour_note']['bucket'] );
		$this->assertSame( 'Not identified', $fields['colour_note']['source'] );
		$this->assertSame( 'Matt black', $fields['colour_note']['example'] );
		$this->assertArrayNotHasKey( '_elementor_data', $fields );
		$this->assertArrayNotHasKey( '_yoast_wpseo_title', $fields );
	}

	public function test_known_identifier_fields_are_on_by_default_and_are_codes() {
		$discovery       = new SAMOMIND_Test_Discovery();
		$discovery->rows = array( $this->row( '_cr_mpn', 4, 'SUN-1' ), $this->row( '_wc_gla_gtin', 4, '6194066180014' ), $this->row( '_wc_gla_brand', 4, 'Deye' ) );
		$fields          = $discovery->fields( 'page' );

		$this->assertSame( 'known', $fields['_cr_mpn']['bucket'] );
		$this->assertSame( 'code', $fields['_cr_mpn']['use'] );
		$this->assertSame( 'Customer Reviews for WooCommerce', $fields['_cr_mpn']['source'] );
		$this->assertSame( 'code', $fields['_wc_gla_gtin']['use'] );
		$this->assertSame( 'text', $fields['_wc_gla_brand']['use'] );
	}

	/**
	 * @dataProvider never_rows
	 */
	public function test_private_keys_are_never_sent_and_show_no_example( $key, $example, $reason ) {
		$discovery       = new SAMOMIND_Test_Discovery();
		$discovery->rows = array( $this->row( $key, 2, $example ) );
		$fields          = $discovery->fields( 'page' );

		$this->assertSame( 'never', $fields[ $key ]['bucket'], $key );
		$this->assertSame( '', $fields[ $key ]['example'], 'No private value on the screen.' );
		$this->assertStringContainsString( $reason, $fields[ $key ]['reason'] );
	}

	public function never_rows() {
		return array(
			array( '_cogs_total_value', '55.00', 'buying cost' ),
			array( 'wholesale_price', '10', 'some customers' ),
			array( 'supplier_name', 'Acme', 'supplier' ),
			array( '_stock', '4', 'in stock or out of stock' ),
			array( 'total_sales', '9', 'sales' ),
			array( '_purchase_note', 'Thanks', 'after they pay' ),
			array( 'contact', 'sales@example.com', 'email' ),
			array( 'hotline', '+254 700 123 456', 'phone' ),
			array( 'service_api_key', 'abc', 'key' ),
		);
	}

	public function test_a_never_sent_field_gets_a_plain_name() {
		$discovery       = new SAMOMIND_Test_Discovery();
		$discovery->rows = array( $this->row( '_cogs_total_value' ), $this->row( '_stock' ), $this->row( 'total_sales' ) );
		$fields          = $discovery->fields( 'page' );
		$this->assertSame( 'Cost of goods', $fields['_cogs_total_value']['label'] );
		$this->assertSame( 'Stock quantity', $fields['_stock']['label'] );
		$this->assertSame( 'Total sales', $fields['total_sales']['label'] );
	}

	public function test_weight_and_dimensions_are_always_sent_for_products() {
		$discovery       = new SAMOMIND_Test_Discovery();
		$discovery->rows = array();
		Functions\when( 'wc_get_product' )->justReturn( null );
		$fields = $discovery->fields( 'product' );
		$this->assertSame( 'always', $fields['std:weight']['bucket'] );
		$this->assertSame( 'always', $fields['std:dimensions']['bucket'] );
		$this->assertArrayNotHasKey( 'std:weight', $discovery->fields( 'page' ) );
	}

	public function test_meta_box_pods_jet_engine_toolset_and_registered_meta_are_recognised() {
		Functions\when( 'rwmb_get_object_fields' )->justReturn(
			array(
				'mb_year'  => array( 'name' => 'Year', 'type' => 'text' ),
				'mb_photo' => array( 'name' => 'Photo', 'type' => 'image' ),
			)
		);
		Functions\when( 'pods_api' )->justReturn(
			new class() {
				public function load_pod( $args ) {
					return array( 'fields' => array( 'pod_origin' => array( 'label' => 'Origin', 'type' => 'text' ), 'pod_file' => array( 'label' => 'Manual', 'type' => 'file' ) ) );
				}
			}
		);
		$boxes = new class() {
			public function get_fields_for_context( $context, $type ) {
				return array( array( 'name' => 'jet_batch', 'title' => 'Batch', 'type' => 'text' ), array( 'name' => 'jet_pic', 'title' => 'Pic', 'type' => 'media' ) );
			}
		};
		Functions\when( 'jet_engine' )->justReturn( (object) array( 'meta_boxes' => $boxes ) );
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return 'wpcf-fields' === $name ? array( 'colour' => array( 'name' => 'Colour', 'type' => 'textfield' ), 'mail' => array( 'name' => 'Mail', 'type' => 'email' ) ) : $default;
			}
		);
		Functions\when( 'get_registered_meta_keys' )->justReturn( array( 'reg_grade' => array( 'show_in_rest' => true, 'description' => 'Grade', 'type' => 'string' ), 'reg_hidden' => array( 'show_in_rest' => false ), 'reg_list' => array( 'show_in_rest' => true, 'type' => 'array' ) ) );

		$discovery = new SAMOMIND_Test_Discovery();
		$claims    = $discovery->claims_for( 'product' )['fields'];

		$this->assertSame( 'Meta Box', $claims['mb_year']['source'] );
		$this->assertArrayNotHasKey( 'mb_photo', $claims );
		$this->assertSame( 'Pods', $claims['pod_origin']['source'] );
		$this->assertArrayNotHasKey( 'pod_file', $claims );
		$this->assertSame( 'JetEngine', $claims['jet_batch']['source'] );
		$this->assertSame( 'Batch', $claims['jet_batch']['label'] );
		$this->assertArrayNotHasKey( 'jet_pic', $claims );
		$this->assertSame( 'Toolset', $claims['wpcf-colour']['source'] );
		$this->assertArrayNotHasKey( 'wpcf-mail', $claims );
		$this->assertSame( 'WordPress', $claims['reg_grade']['source'] );
		$this->assertSame( 'Grade', $claims['reg_grade']['label'] );
		$this->assertArrayNotHasKey( 'reg_hidden', $claims );
		$this->assertArrayNotHasKey( 'reg_list', $claims );
	}

	public function test_an_acf_repeater_and_group_are_one_row_each_and_their_sub_keys_are_hidden() {
		Functions\when( 'acf_get_field_groups' )->justReturn( array( array( 'key' => 'group_1' ) ) );
		Functions\when( 'acf_get_fields' )->justReturn(
			array(
				array( 'name' => 'spec_lines', 'label' => 'Spec lines', 'type' => 'repeater', 'sub_fields' => array( array( 'name' => 'label', 'type' => 'text' ), array( 'name' => 'file', 'type' => 'file' ) ) ),
				array( 'name' => 'dims', 'label' => 'Dims', 'type' => 'group', 'sub_fields' => array( array( 'name' => 'w', 'type' => 'number' ) ) ),
				array( 'name' => 'gallery', 'label' => 'Gallery', 'type' => 'gallery' ),
				array( 'name' => 'warranty', 'label' => 'Warranty', 'type' => 'text' ),
			)
		);
		$discovery       = new SAMOMIND_Test_Discovery();
		$discovery->rows = array( $this->row( 'spec_lines', 5, '2' ), $this->row( 'spec_lines_0_label' ), $this->row( 'spec_lines_1_label' ), $this->row( 'dims_w' ), $this->row( 'dims', 5, '' ), $this->row( 'warranty', 5, '5 years' ), $this->row( 'gallery', 5, 'a:1:{i:0;i:5;}' ) );
		$fields          = $discovery->fields( 'product' );

		$this->assertSame( 'ACF', $fields['spec_lines']['source'] );
		$this->assertSame( array( 'type' => 'repeater', 'subs' => array( 'label' ) ), $fields['spec_lines']['acf'], 'A file sub field is left out.' );
		$this->assertArrayNotHasKey( 'spec_lines_0_label', $fields );
		$this->assertArrayNotHasKey( 'dims_w', $fields );
		$this->assertSame( 'group', $fields['dims']['acf']['type'] );
		$this->assertSame( 'known', $fields['warranty']['bucket'] );
		$this->assertSame( 'choice', $fields['gallery']['bucket'], 'A gallery is not claimed (ids only), so it is not known to ACF here.' );
		$this->assertSame( '(list)', $fields['gallery']['example'], 'A list shows as (list).' );
	}

	public function test_only_public_lists_that_are_not_internal_can_be_details() {
		$make = function ( $name, $public, $queryable = false ) {
			return (object) array( 'name' => $name, 'public' => $public, 'publicly_queryable' => $queryable );
		};
		$this->assertTrue( SAMOMIND_Details_Discovery::is_list_taxonomy( $make( 'product_wattage', true ) ) );
		$this->assertTrue( SAMOMIND_Details_Discovery::is_list_taxonomy( $make( 'queryable_only', false, true ) ) );
		$this->assertFalse( SAMOMIND_Details_Discovery::is_list_taxonomy( $make( 'internal', false ) ) );
		foreach ( array( 'product_type', 'product_visibility', 'product_shipping_class', 'pa_colour', 'post_format', 'nav_menu', 'language', 'post_translations', 'term_language', 'term_translations' ) as $name ) {
			$this->assertFalse( SAMOMIND_Details_Discovery::is_list_taxonomy( $make( $name, true ) ), $name );
		}
	}
}
