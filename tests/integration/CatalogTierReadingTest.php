<?php
/**
 * The two tier plugin readers against real WooCommerce products, with the
 * data each plugin stored (tests/fixtures/catalog). The plugins themselves
 * are not loaded: their stored data is.
 *
 * @package SAMOMIND
 */

class CatalogTierReadingTest extends SAMOMIND_Catalog_TestCase {

	private function wpc_fixture() {
		return include SAMOMIND_PLUGIN_DIR . 'tests/fixtures/catalog/wpc-price-by-quantity-5.5.1.php';
	}

	private function use_wpc( $id, array $rules, $enable = 'override' ) {
		SAMOMIND_Catalog_Tiers::$installed_override = array( 'wpc_price_by_quantity' => '5.5.1' );
		update_post_meta( $id, 'wpcpq_enable', $enable );
		update_post_meta( $id, 'wpcpq_prices', $rules );
	}

	protected function tearDown(): void {
		delete_option( 'wpcpq_prices' );
		parent::tearDown();
	}

	// ---- Tiered Pricing Table -------------------------------------------------

	public function test_tiered_pricing_table_fixed_tiers() {
		$product = $this->make_simple( array( 'price' => '10000' ) );
		$meta    = include SAMOMIND_PLUGIN_DIR . 'tests/fixtures/catalog/tiered-pricing-table-8.4.11.php';
		$this->set_tpt_tiers( $product->get_id(), $meta['tpt']['fixed_and_amount']['_fixed_price_rules'] );

		$part = $this->part( $product );

		$this->assertSame( 'tiered_pricing_table', $part['pricing_plugin'] );
		$this->assertSame( 'whole_order', $part['breaks']['method'] );
		$this->assertSame( array( '10000.00', '9500.00', '8000.00' ), array_column( $part['breaks']['bands'], 'unit_price' ) );
	}

	public function test_tiered_pricing_table_amount_tiers_use_the_price_the_plugin_names() {
		$product = $this->make_simple( array( 'price' => '10000', 'sale' => '9000' ) );
		$this->set_tpt_tiers( $product->get_id(), array( 101 => '500', 501 => '2000' ), 'amount' );

		// By default the amount comes off the current (sale) price.
		$bands = $this->part( $product )['breaks']['bands'];
		$this->assertSame( array( '9000.00', '8500.00', '7000.00' ), array_column( $bands, 'unit_price' ) );

		// With the plugin's setting "based on the regular price" it comes off the regular price.
		\TierPricingTable\CalculationLogic::$based_on_regular = true;
		$bands = $this->part( $product )['breaks']['bands'];
		$this->assertSame( array( '9000.00', '9500.00', '8000.00' ), array_column( $bands, 'unit_price' ) );
	}

	public function test_tiered_pricing_table_percentage_tiers_are_a_paid_feature_and_read_only_when_available() {
		$product = $this->make_simple( array( 'price' => '10000' ) );
		SAMOMIND_Catalog_Tiers::$installed_override = array( 'tiered_pricing_table' => '8.4.11' );
		update_post_meta( $product->get_id(), '_percentage_price_rules', array( 101 => '5', 501 => '20' ) );
		update_post_meta( $product->get_id(), '_fixed_price_rules', array( 101 => '9900' ) );
		update_post_meta( $product->get_id(), '_tiered_price_rules_type', 'percentage' );

		// Not available: the plugin itself prices by the fixed tiers.
		$bands = $this->part( $product )['breaks']['bands'];
		$this->assertSame( array( '10000.00', '9900.00' ), array_column( $bands, 'unit_price' ) );

		\TierPricingTable\PriceManager::$percentage_available = true;
		$bands = $this->part( $product )['breaks']['bands'];
		$this->assertSame( array( '10000.00', '9500.00', '8000.00' ), array_column( $bands, 'unit_price' ) );
	}

	public function test_tiered_pricing_table_tiers_are_displayed_with_the_shops_tax_display() {
		update_option( 'woocommerce_default_country', 'KE' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_display_shop', 'incl' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'KE',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
		$product = $this->make_simple( array( 'price' => '100' ) );
		$this->set_tpt_tiers( $product->get_id(), array( 10 => '90' ) );

		$part = $this->part( $product );

		$this->assertSame( '110.00', $part['price'] );
		$this->assertSame( array( '110.00', '99.00' ), array_column( $part['breaks']['bands'], 'unit_price' ) );
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore
	}

	public function test_a_role_tier_of_tiered_pricing_table_is_never_read() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		$this->set_tpt_tiers( $product->get_id(), array( 10 => '90' ) );
		update_post_meta( $product->get_id(), '_wholesale_fixed_price_rules', array( 2 => '1' ) );
		update_post_meta( $product->get_id(), '_wholesale_tiered_price_rules_type', 'fixed' );

		$bands = $this->part( $product )['breaks']['bands'];

		$this->assertSame( array( '100.00', '90.00' ), array_column( $bands, 'unit_price' ), 'The wholesale tier for a role is dropped.' );
	}

	public function test_tiers_that_come_from_outside_the_product_give_no_breaks() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		$this->set_tpt_tiers( $product->get_id(), array( 10 => '90' ) );

		// Category tiers, global rules or role prices exist in the store: they cannot be read from the product.
		\TierPricingTable\PriceManager::$store_has_tiers = true;
		$this->assertNull( $this->part( $product )['breaks'] );
		\TierPricingTable\PriceManager::$store_has_tiers = false;

		// Code that supplies tiers through the plugin's own filters.
		add_filter( 'tiered_pricing_table/price/product_price_rules', '__return_empty_array' );
		$breaks = $this->part( $product )['breaks'];
		remove_filter( 'tiered_pricing_table/price/product_price_rules', '__return_empty_array' );
		$this->assertNull( $breaks );
	}

	public function test_a_variation_without_tiers_uses_its_parents_and_one_with_its_own_keeps_them() {
		$product = $this->make_variable();
		$this->set_tpt_tiers( $product->get_id(), array( 10 => '9000' ) );
		$children = $product->get_children();
		$this->set_tpt_tiers( $children[1], array( 5 => '12000' ) );

		$part = $this->part( $product );

		// The parent's own breaks stay; the first variation has them (sends none), the second sends its own.
		$this->assertNotNull( $part['breaks'] );
		$this->assertNull( $part['variants'][0]['breaks'] );
		$this->assertSame( array( '11000.00', '12000.00' ), array_column( $part['variants'][1]['breaks']['bands'], 'unit_price' ) );
	}

	public function test_when_one_variant_has_no_breaks_the_product_sends_none() {
		SAMOMIND_Catalog_Tiers::$installed_override = array( 'wpc_price_by_quantity' => '5.5.1' );
		$product  = $this->make_variable();
		$children = $product->get_children();
		// The product has a rule; the second variation is switched off.
		$rule = array( 'ab12' => array( 'role' => 'all', 'apply' => 'all', 'method' => 'volume', 'tiers' => array( array( 'quantity' => '10', 'price' => '9000' ) ) ) );
		update_post_meta( $product->get_id(), 'wpcpq_enable', 'override' );
		update_post_meta( $product->get_id(), 'wpcpq_prices', $rule );
		update_post_meta( $children[1], 'wpcpq_enable', 'disable' );

		$part = $this->part( $product );

		$this->assertNull( $part['breaks'], 'The contract cannot say "this variant has none", so the product sends none.' );
		$this->assertNotNull( $part['variants'][0]['breaks'] );
		$this->assertNull( $part['variants'][1]['breaks'] );
	}

	// ---- WPC Price by Quantity ----------------------------------------------------

	public function test_wpc_the_captured_rules_for_a_guest() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		$this->use_wpc( $product->get_id(), $this->wpc_fixture()['wpc']['prices'] );

		$part = $this->part( $product );

		$this->assertSame( 'wpc_price_by_quantity', $part['pricing_plugin'] );
		$this->assertSame( 'per_band', $part['breaks']['method'] );
		$this->assertSame( array( '100.00', '90.00', '80.00', '70.00' ), array_column( $part['breaks']['bands'], 'unit_price' ) );
	}

	public function test_wpc_a_rule_for_a_role_only_gives_no_breaks() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		$rules   = array( 'ab12' => $this->wpc_fixture()['wpc']['prices']['ab12'] );
		$this->use_wpc( $product->get_id(), $rules );

		$this->assertNull( $this->part( $product )['breaks'] );
	}

	public function test_wpc_global_rules_apply_when_the_product_uses_them() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		SAMOMIND_Catalog_Tiers::$installed_override = array( 'wpc_price_by_quantity' => '5.5.1' );
		update_option( 'wpcpq_prices', $this->wpc_fixture()['wpc']['global'] );

		$part = $this->part( $product );

		$this->assertSame( 'whole_order', $part['breaks']['method'] );
		$this->assertSame( array( '100.00', '95.00' ), array_column( $part['breaks']['bands'], 'unit_price' ), 'The guest rule: 95 percent of the price from 5 units.' );
	}

	public function test_wpc_a_disabled_product_has_no_breaks() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		$this->use_wpc( $product->get_id(), $this->wpc_fixture()['wpc']['prices'], 'disable' );

		$this->assertNull( $this->part( $product )['breaks'] );
	}

	public function test_a_rule_that_leaves_out_products_on_sale_does_not_apply_to_one_on_sale() {
		$product = $this->make_simple( array( 'price' => '100', 'sale' => '80' ) );
		$rules   = array( 'ab12' => array( 'role' => 'all', 'apply' => 'all', 'method' => 'volume', 'exclude_onsale' => 'yes', 'tiers' => array( array( 'quantity' => '10', 'price' => '50' ) ) ) );
		$this->use_wpc( $product->get_id(), $rules );

		$this->assertNull( $this->part( $product )['breaks'] );
	}

	public function test_a_product_with_data_that_cannot_be_parsed_gives_null_breaks_and_the_rest_is_still_sent() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		$rules   = array( 'ab12' => array( 'role' => 'all', 'apply' => 'all', 'method' => 'volume', 'tiers' => array( array( 'quantity' => '10', 'price' => 'about 90' ) ) ) );
		$this->use_wpc( $product->get_id(), $rules );

		$part = $this->part( $product );

		$this->assertNull( $part['breaks'] );
		$this->assertSame( '100.00', $part['price'] );
		$this->assertSame( 'wpc_price_by_quantity', $part['pricing_plugin'] );
	}

	// ---- no plugin, other plugin ------------------------------------------------------

	public function test_without_a_pricing_plugin_there_are_no_breaks() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		update_post_meta( $product->get_id(), '_fixed_price_rules', array( 10 => '90' ) );
		SAMOMIND_Catalog_Tiers::$installed_override = array();

		$part = $this->part( $product );

		$this->assertNull( $part['breaks'] );
		$this->assertSame( 'none', $part['pricing_plugin'] );
	}

	public function test_an_unsupported_pricing_plugin_is_other_with_no_breaks() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		update_post_meta( $product->get_id(), '_fixed_price_rules', array( 10 => '90' ) );
		$other = function () {
			return true;
		};
		add_filter( 'SAMOMIND/catalog/other_pricing_plugin', $other );
		SAMOMIND_Catalog_Tiers::$installed_override = array();

		$part = $this->part( $product );

		remove_filter( 'SAMOMIND/catalog/other_pricing_plugin', $other );
		$this->assertNull( $part['breaks'] );
		$this->assertSame( 'other', $part['pricing_plugin'] );
	}

	// ---- a change to the tiers queues a push -------------------------------------------

	public function test_a_change_to_a_tier_meta_key_queues_a_push_of_the_product() {
		$product = $this->make_simple( array( 'price' => '100' ) );
		SAMOMIND()->sync->reset();
		SAMOMIND()->connection->update_state( array( 'source_id' => self::SOURCE_ID ) );

		update_post_meta( $product->get_id(), '_fixed_price_rules', array( 10 => '90' ) );

		$this->assertSame( 'push', SAMOMIND()->sync->get_queue()['items'][ (string) $product->get_id() ]['op'] );
	}

	public function test_a_change_to_a_variations_tier_queues_a_push_of_its_product() {
		$product = $this->make_variable();
		SAMOMIND()->sync->reset();
		SAMOMIND()->connection->update_state( array( 'source_id' => self::SOURCE_ID ) );
		$children = $product->get_children();

		update_post_meta( $children[0], 'wpcpq_prices', array( 'ab12' => array( 'role' => 'all' ) ) );

		$items = SAMOMIND()->sync->get_queue()['items'];
		$this->assertArrayHasKey( (string) $product->get_id(), $items );
		$this->assertArrayNotHasKey( (string) $children[0], $items );
	}

	public function test_a_change_to_the_shops_global_wpc_rules_pushes_every_product_a_page_at_a_time() {
		$this->advertise();
		$one = $this->make_simple();
		$two = $this->make_simple( array( 'name' => 'Red mug' ) );
		SAMOMIND()->sync->reset();
		SAMOMIND()->connection->update_state( array( 'source_id' => self::SOURCE_ID ) );

		update_option( 'wpcpq_prices', $this->wpc_fixture()['wpc']['global'] );

		$this->assertTrue( SAMOMIND()->sync->has_type_jobs() );
		$this->assertSame( array(), SAMOMIND()->sync->get_queue()['items'], 'The ids are queued when the worker runs, not here.' );
		$this->drain();
		$sent = array();
		foreach ( $this->calls_to( '/documents' ) as $call ) {
			$sent = array_merge( $sent, array_column( $call[1]['documents'], 'external_id' ) );
		}
		$this->assertContains( (string) $one->get_id(), $sent );
		$this->assertContains( (string) $two->get_id(), $sent );
	}
}
