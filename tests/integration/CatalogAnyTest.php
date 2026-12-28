<?php
/**
 * Variations that leave an attribute on "Any" (docs/CATALOG_CONTRACT.md 5.11):
 * built from real WooCommerce products, taxonomy and custom attributes.
 *
 * @package SAMOMIND
 */

class CatalogAnyTest extends SAMOMIND_Catalog_TestCase {

	/**
	 * Taxonomy attribute ids made by a test: slug => id.
	 *
	 * @var int[]
	 */
	private $attributes = array();

	protected function tearDown(): void {
		foreach ( $this->attributes as $slug => $id ) {
			wc_delete_attribute( $id );
			$taxonomy = wc_attribute_taxonomy_name( $slug );
			unset( $GLOBALS['wc_product_attributes'][ $taxonomy ] );
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}
		$this->attributes = array();
		delete_transient( 'wc_attribute_taxonomies' );
		parent::tearDown();
	}

	/**
	 * A taxonomy attribute (pa_<slug>) with these terms, made once.
	 *
	 * @param string   $label  Label.
	 * @param string[] $names  Term names; the slug is sanitize_title of the name.
	 * @return array  taxonomy, term ids.
	 */
	private function taxonomy( $label, array $names ) {
		$slug     = sanitize_title( $label );
		$taxonomy = wc_attribute_taxonomy_name( $slug );
		$old      = wc_attribute_taxonomy_id_by_name( $taxonomy );
		if ( $old ) {
			wc_delete_attribute( $old );
		}
		$created = wc_create_attribute( array( 'name' => $label, 'slug' => $slug ) );
		$this->assertIsInt( $created );
		delete_transient( 'wc_attribute_taxonomies' );
		register_taxonomy( $taxonomy, 'product', array( 'hierarchical' => false ) );
		$GLOBALS['wc_product_attributes'][ $taxonomy ] = (object) array(
			'attribute_id'      => $created,
			'attribute_name'    => $slug,
			'attribute_label'   => $label,
			'attribute_type'    => 'select',
			'attribute_orderby' => 'menu_order',
			'attribute_public'  => 0,
		);
		$this->attributes[ $slug ] = $created;
		$ids                       = array();
		foreach ( $names as $name ) {
			$ids[] = $this->make_term( $name, $taxonomy, array( 'slug' => sanitize_title( $name ) ) );
		}
		return array( $taxonomy, $ids );
	}

	/**
	 * A variable product.
	 *
	 * @param array[] $attributes  Each: label, values (term names or custom values), taxonomy (bool).
	 * @param array[] $variations  Each: label => value ('' for Any), plus price.
	 * @return WC_Product_Variable
	 */
	private function product( array $attributes, array $variations ) {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Plain Tee' );
		$parent->set_status( 'publish' );
		$list = array();
		$keys = array();
		foreach ( $attributes as $spec ) {
			$attribute = new WC_Product_Attribute();
			if ( ! empty( $spec['taxonomy'] ) ) {
				list( $taxonomy, $ids ) = $this->taxonomy( $spec['label'], $spec['values'] );
				$attribute->set_id( (int) $this->attributes[ sanitize_title( $spec['label'] ) ] );
				$attribute->set_name( $taxonomy );
				$attribute->set_options( $ids );
				$keys[ $spec['label'] ] = $taxonomy;
			} else {
				$attribute->set_name( $spec['label'] );
				$attribute->set_options( $spec['values'] );
				$keys[ $spec['label'] ] = sanitize_title( $spec['label'] );
			}
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$list[] = $attribute;
		}
		$parent->set_attributes( $list );
		$parent_id = $this->made( $parent->save() );

		foreach ( $variations as $row ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$set = array();
			foreach ( $keys as $label => $key ) {
				$value = isset( $row[ $label ] ) ? $row[ $label ] : '';
				// A taxonomy attribute stores the term slug, a custom one the text.
				$set[ $key ] = ( 0 === strpos( $key, 'pa_' ) && '' !== $value ) ? sanitize_title( $value ) : $value;
			}
			$variation->set_attributes( $set );
			$variation->set_regular_price( isset( $row['price'] ) ? $row['price'] : '10.00' );
			$variation->set_stock_status( 'instock' );
			$variation->set_status( 'publish' );
			$this->made( $variation->save() );
		}
		WC_Product_Variable::sync( $parent_id );
		return wc_get_product( $parent_id );
	}

	private function plain_tee() {
		return $this->product(
			array(
				array( 'label' => 'Color', 'values' => array( 'Blue', 'Red' ), 'taxonomy' => true ),
				array( 'label' => 'Size', 'values' => array( 'Small', 'Large' ), 'taxonomy' => true ),
			),
			array(
				array( 'Color' => 'Blue', 'Size' => '', 'price' => '10.00' ),
				array( 'Color' => 'Red', 'Size' => 'Large', 'price' => '12.00' ),
			)
		);
	}

	private function not_null( array $value ) {
		array_walk_recursive(
			$value,
			function ( $leaf ) {
				$this->assertNotNull( $leaf );
			}
		);
	}

	public function test_the_plain_tee_of_the_spec_one_taxonomy_option_left_on_any() {
		$part = $this->part( $this->plain_tee() );

		$this->assertSame(
			array(
				array( 'name' => 'Color', 'values' => array( 'Blue', 'Red' ) ),
				array(
					'name'   => 'Size',
					// The shop's own term order (by name); each slug sits at its value.
					'values' => array( 'Large', 'Small' ),
					'slugs'  => array( 'large', 'small' ),
					'param'  => 'attribute_pa_size',
				),
			),
			$part['options'],
			'The open option is described; the fixed one stays as before.'
		);
		$this->assertCount( 2, $part['variants'] );
		$this->assertSame( array( 'Color' => 'Blue', 'Size' => null ), $part['variants'][0]['options'] );
		$this->assertSame( array( 'Color' => 'Red', 'Size' => 'Large' ), $part['variants'][1]['options'] );
		$this->assertSame( '10.00', $part['variants'][0]['price'] );
		$this->assertSame( '12.00', $part['variants'][1]['price'] );
		$this->assertStringContainsString( 'attribute_pa_color=blue', $part['variants'][0]['url'] );
		$this->assertStringNotContainsString( 'attribute_pa_size', $part['variants'][0]['url'], 'The open option is not in the address.' );
		$this->assertStringContainsString( 'attribute_pa_color=red', $part['variants'][1]['url'] );
		$this->assertStringContainsString( 'attribute_pa_size=large', $part['variants'][1]['url'] );
		$this->assertFalse( $part['variants_truncated'] );
	}

	public function test_a_custom_attribute_left_on_any_keeps_the_values_as_the_variation_stores_them() {
		$product = $this->product(
			array(
				array( 'label' => 'Size', 'values' => array( 'Small', 'Extra large' ) ),
				array( 'label' => 'Fit', 'values' => array( 'Slim', 'Wide' ) ),
			),
			array(
				array( 'Size' => '', 'Fit' => 'Slim' ),
				array( 'Size' => 'Small', 'Fit' => 'Wide' ),
			)
		);

		$part = $this->part( $product );

		$this->assertSame( array( 'Small', 'Extra large' ), $part['options'][0]['values'] );
		$this->assertSame( array( 'Small', 'Extra large' ), $part['options'][0]['slugs'] );
		$this->assertSame( 'attribute_size', $part['options'][0]['param'] );
		$this->assertSame( array( 'name', 'values' ), array_keys( $part['options'][1] ), 'Fit is never open.' );
		$this->assertNull( $part['variants'][0]['options']['Size'] );
		$this->assertSame( 'Slim', $part['variants'][0]['options']['Fit'] );
		$this->assertStringNotContainsString( 'attribute_size', $part['variants'][0]['url'] );
	}

	public function test_two_options_left_on_any_on_the_same_variation_are_both_null_and_both_described() {
		$product = $this->product(
			array(
				array( 'label' => 'Color', 'values' => array( 'Blue', 'Red' ), 'taxonomy' => true ),
				array( 'label' => 'Size', 'values' => array( 'S', 'M', 'L' ) ),
			),
			array(
				array( 'Color' => '', 'Size' => '' ),
			)
		);

		$part = $this->part( $product );

		$this->assertCount( 1, $part['variants'] );
		$this->assertSame( array( 'Color' => null, 'Size' => null ), $part['variants'][0]['options'] );
		$this->assertSame( array( 'Blue', 'Red' ), $part['options'][0]['values'] );
		$this->assertSame( array( 'blue', 'red' ), $part['options'][0]['slugs'] );
		$this->assertSame( 'attribute_pa_color', $part['options'][0]['param'] );
		$this->assertSame( array( 'S', 'M', 'L' ), $part['options'][1]['slugs'] );
		$this->assertSame( 'attribute_size', $part['options'][1]['param'] );
	}

	public function test_a_mix_of_fixed_open_and_fully_open_variations() {
		$product = $this->product(
			array(
				array( 'label' => 'Color', 'values' => array( 'Blue', 'Red' ), 'taxonomy' => true ),
				array( 'label' => 'Size', 'values' => array( 'S', 'M' ) ),
			),
			array(
				array( 'Color' => 'Blue', 'Size' => 'S' ),
				array( 'Color' => 'Blue', 'Size' => '' ),
				array( 'Color' => '', 'Size' => 'M' ),
				array( 'Color' => '', 'Size' => '' ),
			)
		);

		$part = $this->part( $product );

		$this->assertSame(
			array(
				array( 'Color' => 'Blue', 'Size' => 'S' ),
				array( 'Color' => 'Blue', 'Size' => null ),
				array( 'Color' => null, 'Size' => 'M' ),
				array( 'Color' => null, 'Size' => null ),
			),
			array_column( $part['variants'], 'options' )
		);
		$this->assertArrayHasKey( 'param', $part['options'][0] );
		$this->assertArrayHasKey( 'param', $part['options'][1] );
	}

	public function test_a_product_with_no_any_value_is_sent_as_before_with_no_null_slugs_or_param() {
		$product = $this->product(
			array(
				array( 'label' => 'Color', 'values' => array( 'Blue', 'Red' ), 'taxonomy' => true ),
				array( 'label' => 'Size', 'values' => array( 'S', 'M' ) ),
			),
			array(
				array( 'Color' => 'Blue', 'Size' => 'S' ),
				array( 'Color' => 'Red', 'Size' => 'M' ),
			)
		);

		$part = $this->part( $product );

		$this->assertSame(
			array(
				array( 'name' => 'Color', 'values' => array( 'Blue', 'Red' ) ),
				array( 'name' => 'Size', 'values' => array( 'S', 'M' ) ),
			),
			$part['options']
		);
		$this->assertSame(
			array( array( 'Color' => 'Blue', 'Size' => 'S' ), array( 'Color' => 'Red', 'Size' => 'M' ) ),
			array_column( $part['variants'], 'options' )
		);
		$this->not_null( array_column( $part['variants'], 'options' ) );
		$this->assertStringNotContainsString( '"slugs"', (string) wp_json_encode( $part ) );
		$this->assertStringNotContainsString( '"param"', (string) wp_json_encode( $part ) );
	}

	public function test_an_open_option_with_more_than_20_values_sends_no_variants_and_no_null() {
		$sizes = array();
		for ( $i = 1; $i <= 21; $i++ ) {
			$sizes[] = 'Size ' . $i;
		}
		$product = $this->product(
			array(
				array( 'label' => 'Color', 'values' => array( 'Blue', 'Red' ) ),
				array( 'label' => 'Size', 'values' => $sizes ),
			),
			array(
				array( 'Color' => 'Blue', 'Size' => '' ),
				array( 'Color' => 'Red', 'Size' => 'Size 1' ),
			)
		);

		$part = $this->part( $product );

		$this->assertSame( array(), $part['variants'] );
		$this->assertFalse( $part['variants_truncated'] );
		$this->assertStringNotContainsString( 'null', (string) wp_json_encode( $part['variants'] ) );
		foreach ( $part['options'] as $option ) {
			$this->assertArrayNotHasKey( 'slugs', $option );
			$this->assertArrayNotHasKey( 'param', $option );
		}
	}

	public function test_a_product_with_more_than_10_options_and_an_open_one_sends_no_variants() {
		$attributes = array();
		$row        = array();
		for ( $i = 1; $i <= 11; $i++ ) {
			$attributes[]        = array( 'label' => 'Option ' . $i, 'values' => array( 'A', 'B' ) );
			$row[ 'Option ' . $i ] = 1 === $i ? '' : 'A';
		}

		$part = $this->part( $this->product( $attributes, array( $row ) ) );

		$this->assertSame( array(), $part['variants'] );
	}

	public function test_more_than_100_variations_are_cut_and_marked_with_open_ones_kept_inside_the_cut() {
		$rows = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$rows[] = array( 'Size' => 0 === $i ? '' : 'S', 'Fit' => 'Fit ' . ( $i % 4 ) );
		}
		$product = $this->product(
			array(
				array( 'label' => 'Size', 'values' => array( 'S', 'M' ) ),
				array( 'label' => 'Fit', 'values' => array( 'Fit 0', 'Fit 1', 'Fit 2', 'Fit 3' ) ),
			),
			$rows
		);

		$part = $this->part( $product );

		$this->assertCount( 100, $part['variants'] );
		$this->assertTrue( $part['variants_truncated'] );
		$this->assertNull( $part['variants'][0]['options']['Size'] );
	}

	public function test_slugs_are_left_out_when_a_value_has_no_usable_slug_but_the_param_stays() {
		$long    = str_repeat( 'x', 90 );
		$product = $this->product(
			array(
				array( 'label' => 'Size', 'values' => array( 'S', $long ) ),
			),
			array(
				array( 'Size' => '' ),
			)
		);

		$part = $this->part( $product );

		$this->assertCount( 1, $part['variants'] );
		$this->assertNull( $part['variants'][0]['options']['Size'] );
		$this->assertArrayNotHasKey( 'slugs', $part['options'][0] );
		$this->assertSame( 'attribute_size', $part['options'][0]['param'] );
	}

	public function test_the_live_check_still_lists_every_variation_with_its_own_price() {
		$product = $this->plain_tee();

		$live = SAMOMIND_Catalog::as_guest(
			function () use ( $product ) {
				return SAMOMIND_Catalog_Product::live( wc_get_product( $product->get_id() ) );
			}
		);

		$this->assertSame( array( '10.00', '12.00' ), array_column( $live['variants'], 'price' ) );
	}

	/**
	 * The documents sent in /documents batches: external id => document.
	 */
	private function sent_documents() {
		$documents = array();
		foreach ( $this->calls_to( '/documents' ) as $call ) {
			foreach ( $call[1]['documents'] as $document ) {
				$documents[ (int) $document['external_id'] ] = $document;
			}
		}
		return $documents;
	}

	private function forget_earlier_pushes() {
		delete_option( SAMOMIND_Sync::QUEUE_OPTION );
		delete_option( SAMOMIND_Sync::JOBS_OPTION );
		delete_option( SAMOMIND_Sync::ANY_OPTION );
		$this->api = array();
	}

	public function test_an_update_sends_only_the_products_with_an_any_value_once() {
		$this->advertise();
		$any   = $this->plain_tee();
		$fixed = $this->product(
			array( array( 'label' => 'Size', 'values' => array( 'S', 'M' ) ) ),
			array( array( 'Size' => 'S' ), array( 'Size' => 'M' ) )
		);
		$simple = $this->make_simple();
		$this->forget_earlier_pushes();

		SAMOMIND()->sync->maybe_resend_any();
		$this->drain();

		$sent = $this->sent_documents();
		$this->assertSame( array( $any->get_id() ), array_keys( $sent ), 'Only the product with an Any value is sent again.' );
		$this->assertNull( $sent[ $any->get_id() ]['catalog']['variants'][0]['options']['Size'] );
		$this->assertSame( SAMOMIND_Sync::ANY_VERSION, get_option( SAMOMIND_Sync::ANY_OPTION ) );

		$this->api = array();
		SAMOMIND()->sync->maybe_resend_any();
		$this->drain();
		$this->assertSame( array(), $this->sent_documents(), 'It is queued once for this version.' );
		$this->assertNotContains( $fixed->get_id(), array_keys( $sent ) );
		$this->assertNotContains( $simple->get_id(), array_keys( $sent ) );
	}

	public function test_the_resend_waits_until_the_catalog_is_in_use_and_skips_a_hidden_product() {
		$any = $this->plain_tee();
		$this->forget_earlier_pushes();

		SAMOMIND()->sync->maybe_resend_any();
		$this->drain();

		$this->assertSame( array(), $this->sent_documents() );
		$this->assertSame( '', get_option( SAMOMIND_Sync::ANY_OPTION, '' ), 'Not marked done: it tries again later.' );

		$this->advertise();
		wp_update_post( array( 'ID' => $any->get_id(), 'post_status' => 'private' ) );
		$this->forget_earlier_pushes();
		SAMOMIND()->sync->maybe_resend_any();
		$this->drain();
		$this->assertArrayNotHasKey( $any->get_id(), $this->sent_documents(), 'What is not eligible now is not queued.' );
	}
}
