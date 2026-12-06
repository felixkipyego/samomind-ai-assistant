<?php
/**
 * Small rules of the catalog work that need no WordPress: the image size, the
 * live-check key and signatures (fixed vectors), and the eligibility rule for
 * out of stock products.
 *
 * @package SAMOMIND
 */

class CatalogRulesTest extends SAMOMIND_TestCase {

	const SECRET = 'smik_ContractFixtureIngestSecret000000000000';

	// ---- image size -------------------------------------------------------

	public function test_the_smallest_size_of_at_least_328_px_wide_is_used() {
		$sizes = array(
			'thumbnail'    => 150,
			'medium'       => 300,
			'medium_large' => 768,
			'large'        => 1024,
		);
		$this->assertSame( 'medium_large', SAMOMIND_Catalog_Product::pick_size( $sizes, 2000 ) );
	}

	public function test_a_size_of_exactly_328_px_counts() {
		$this->assertSame( 'shop_catalog', SAMOMIND_Catalog_Product::pick_size( array( 'thumbnail' => 150, 'shop_catalog' => 328 ), 1000 ) );
	}

	public function test_the_original_is_used_when_no_registered_size_is_wide_enough() {
		$this->assertSame( 'full', SAMOMIND_Catalog_Product::pick_size( array( 'thumbnail' => 150, 'medium' => 300 ), 600 ) );
	}

	public function test_the_largest_available_is_used_when_nothing_reaches_328_px() {
		$this->assertSame( 'full', SAMOMIND_Catalog_Product::pick_size( array( 'thumbnail' => 150 ), 200 ) );
		$this->assertSame( 'medium', SAMOMIND_Catalog_Product::pick_size( array( 'thumbnail' => 150, 'medium' => 300 ), 0 ) );
		$this->assertSame( 'thumbnail', SAMOMIND_Catalog_Product::pick_size( array( 'thumbnail' => 150 ), 0 ) );
	}

	public function test_no_image_data_gives_nothing() {
		$this->assertNull( SAMOMIND_Catalog_Product::pick_size( array(), 0 ) );
		$this->assertNull( SAMOMIND_Catalog_Product::pick_size( array( 'broken' => 0 ), 0 ) );
	}

	// ---- the live-check key and signatures ----------------------------------

	public function test_the_key_is_the_hmac_of_the_label_keyed_with_the_ingest_secret() {
		// Vectors computed with Python's hmac and hashlib, not with this code.
		$key = SAMOMIND_Catalog_Rest::derive_key( self::SECRET );

		$this->assertSame( 'b67c64a1b6488d0311c2eda6f1f14a9724c82aed6e4358f14c9423eaded738e1', bin2hex( $key ) );
		$this->assertSame( 'smck_943144724991', SAMOMIND_Catalog_Rest::key_id( $key ) );
	}

	public function test_samominds_published_test_vector_is_reproduced_byte_for_byte() {
		// From SamoMind docs/design/F-45-plugin-0.4.2-contract.md at ebe7220 (a fake secret).
		$key = SAMOMIND_Catalog_Rest::derive_key( 'test-vector-ingest-secret-not-real' );
		$this->assertSame( 'd2aa4b2029c02c5349469f1a7fda3deee6ce5bc5acb102e2718228b5271b662f', bin2hex( $key ) );
		$this->assertSame( 'smck_6cbfcb61bb08', SAMOMIND_Catalog_Rest::key_id( $key ) );

		$nonce   = '0123456789abcdef0123456789abcdef';
		$message = SAMOMIND_Catalog_Rest::canonical( '1796400000', 'smck_6cbfcb61bb08', $nonce, '/wp-json/samomind/v1/catalog/live', '{"ids":["101","102"]}' );
		$this->assertSame(
			"samomind-catalog-v1\n1796400000\nsmck_6cbfcb61bb08\n0123456789abcdef0123456789abcdef\nPOST /wp-json/samomind/v1/catalog/live\n{\"ids\":[\"101\",\"102\"]}",
			$message
		);
		$this->assertSame( 'v1=009bcaaf338c04066f393352c7c93431d03eb33bce3451423175a95d6854a1b2', SAMOMIND_Catalog_Rest::sign( $key, $message ) );
		$this->assertSame( 'v1=699aa3c371f62a8a28e7b6aa9c4737a90f64b92968d079685f6417e3023f4aaa', SAMOMIND_Catalog_Rest::sign_response( $key, $nonce, 200, '{"items":[]}' ) );
	}

	public function test_without_a_secret_there_is_no_key() {
		$this->assertSame( '', SAMOMIND_Catalog_Rest::derive_key( '' ) );
	}

	public function test_the_request_message_and_signature() {
		$key  = SAMOMIND_Catalog_Rest::derive_key( self::SECRET );
		$body = '{"request_id":"r","ids":["1"]}';

		$message = SAMOMIND_Catalog_Rest::canonical( '1796400000', 'smck_x', 'AAAAAAAAAAAAAAAAAAAAAA', '/wp-json/samomind/v1/catalog/live', $body );

		$this->assertSame( "samomind-catalog-v1\n1796400000\nsmck_x\nAAAAAAAAAAAAAAAAAAAAAA\nPOST /wp-json/samomind/v1/catalog/live\n" . $body, $message );
		$this->assertSame( 'v1=232be2e94056d158c27d624346bcdad388848e1c7fd0b825e7169432022c595c', SAMOMIND_Catalog_Rest::sign( $key, $message ) );
	}

	public function test_the_response_signature() {
		$key = SAMOMIND_Catalog_Rest::derive_key( self::SECRET );

		$this->assertSame(
			'v1=8c0600f02b0b61459d913a186d5596f49c6e57f8e3ed5a00bb409523dec51a3e',
			SAMOMIND_Catalog_Rest::sign_response( $key, 'AAAAAAAAAAAAAAAAAAAAAA', 200, '{"items":[],"server_time":1796400000}' )
		);
	}

	public function test_a_catalog_signature_is_not_valid_for_orders_or_the_other_way_round() {
		$key     = SAMOMIND_Catalog_Rest::derive_key( self::SECRET );
		$catalog = SAMOMIND_Catalog_Rest::canonical( '1796400000', 'smck_x', 'AAAAAAAAAAAAAAAAAAAAAA', '/p', '{}' );
		$orders  = SAMOMIND_Orders_Auth::canonical( '1796400000', 'smck_x', 'AAAAAAAAAAAAAAAAAAAAAA', '/p', '{}' );

		$this->assertNotSame( $catalog, $orders, 'The labels differ.' );
		$this->assertNotSame( SAMOMIND_Catalog_Rest::sign( $key, $catalog ), SAMOMIND_Catalog_Rest::sign( $key, $orders ) );
		$this->assertSame( 0, strpos( $catalog, "samomind-catalog-v1\n" ) );
		$this->assertSame( 0, strpos( $orders, "samomind-orders-v1\n" ) );
	}

	public function test_catalog_nonces_are_stored_under_their_own_kind() {
		// The same table holds the order nonces, under another kind, so a nonce can never collide across the two.
		$this->assertNotSame( 'nonce', SAMOMIND_Catalog_Rest::NONCE_KIND );
		$this->assertLessThanOrEqual( 16, strlen( SAMOMIND_Catalog_Rest::NONCE_KIND ), 'The kind column is varchar(16).' );
	}

	// ---- eligibility ------------------------------------------------------------

	public function test_a_product_the_shop_hides_for_being_out_of_stock_is_not_eligible() {
		$data = array(
			'id'        => 7,
			'post_type' => 'product',
			'status'    => 'publish',
			'password'  => '',
			'product'   => array(
				'catalog_visibility'  => 'visible',
				'hidden_out_of_stock' => true,
			),
		);

		$this->assertFalse( SAMOMIND_Content::is_eligible_data( $data, array( 'product' ), array() ) );

		$data['product']['hidden_out_of_stock'] = false;
		$this->assertTrue( SAMOMIND_Content::is_eligible_data( $data, array( 'product' ), array() ) );
	}
}
