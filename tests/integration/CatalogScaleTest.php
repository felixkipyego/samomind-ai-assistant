<?php
/**
 * A full catalog push for a big shop: 3,000 variable products with 20 variants
 * on average, sent through the real worker. It reports the memory and time and
 * checks that memory does not grow with the shop. Slow (minutes), so it runs
 * only when SAMOMIND_SCALE=1 is set:
 *
 *   npx @wordpress/env@10 run tests-cli --env-cwd=wp-content/plugins/samomind-ai-assistant \
 *     env SAMOMIND_HPOS=0 SAMOMIND_SCALE=1 php vendor/bin/phpunit -c phpunit-integration.xml.dist --filter CatalogScaleTest
 *
 * Every product has a description with a ten row specification table. With SAMOMIND_SCALE_DETAILS=1
 * the details handshake is accepted too (0.5.0): details, tabs and category paths are built
 * and sent; with 0, the run is what 0.4.2 sends for the same shop.
 *
 * @package SAMOMIND
 */

class CatalogScaleTest extends SAMOMIND_Catalog_TestCase {

	const PRODUCTS = 3000;

	/**
	 * Post ids made by this test (parents and variations), to remove in one query.
	 *
	 * @var bool
	 */
	private $generated = false;

	protected function setUp(): void {
		if ( '1' !== getenv( 'SAMOMIND_SCALE' ) ) {
			$this->markTestSkipped( 'The scale test runs only with SAMOMIND_SCALE=1.' );
		}
		parent::setUp();
	}

	protected function tearDown(): void {
		if ( $this->generated ) {
			$this->remove_generated();
		}
		parent::tearDown();
	}

	private function remove_generated() {
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_name LIKE 'scale-product-%'" ); // phpcs:ignore
		foreach ( array_chunk( $ids, 2000 ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in})" ); // phpcs:ignore
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$in})" ); // phpcs:ignore
			$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$in})" ); // phpcs:ignore
		}
		wp_cache_flush();
		$this->generated = false;
	}

	/**
	 * Make the shop with plain SQL: 3,000 variable products, 10 to 30 variations each.
	 *
	 * @return int Number of variations.
	 */
	private function generate() {
		global $wpdb;
		$this->remove_generated();
		$this->generated = true;
		$variable_tt     = (int) get_term_by( 'name', 'variable', 'product_type' )->term_taxonomy_id;
		$now             = gmdate( 'Y-m-d H:i:s' );
		$post_columns    = '(post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_password, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, comment_count)';

		$table = '<h3>Specification</h3><table>';
		for ( $r = 1; $r <= 10; $r++ ) {
			$table .= '<tr><td>Detail ' . $r . '</td><td>Value ' . $r . ' kWh</td></tr>';
		}
		$table .= '</table>';

		$row = function ( $title, $name, $parent, $type, $order ) use ( $now, $table ) {
			return sprintf(
				"(1, '%1\$s', '%1\$s', '%7\$s', '%2\$s', '', 'publish', 'closed', 'closed', '', '%3\$s', '', '', '%1\$s', '%1\$s', '', %4\$d, 'https://shop.example/?p=0', %5\$d, '%6\$s', '', 0)",
				$now,
				esc_sql( $title ),
				esc_sql( $name ),
				$parent,
				$order,
				$type,
				'product' === $type ? esc_sql( $table ) : ''
			);
		};

		$variations_total = 0;
		$parents          = array();
		for ( $chunk = 0; $chunk < self::PRODUCTS; $chunk += 250 ) {
			$rows = array();
			for ( $i = $chunk; $i < min( $chunk + 250, self::PRODUCTS ); $i++ ) {
				$rows[] = $row( 'Scale product ' . $i, 'scale-product-' . $i, 0, 'product', $i );
			}
			$wpdb->query( "INSERT INTO {$wpdb->posts} {$post_columns} VALUES " . implode( ',', $rows ) ); // phpcs:ignore
		}
		$map = $wpdb->get_results( "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_name LIKE 'scale-product-%' AND post_type = 'product'", ARRAY_A ); // phpcs:ignore
		foreach ( $map as $found ) {
			$parents[ (int) substr( $found['post_name'], strlen( 'scale-product-' ) ) ] = (int) $found['ID'];
		}
		$this->assertCount( self::PRODUCTS, $parents );

		$meta_rows = array();
		$flush     = function () use ( &$meta_rows, $wpdb ) {
			if ( ! empty( $meta_rows ) ) {
				$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $meta_rows ) ); // phpcs:ignore
				$meta_rows = array();
			}
		};
		$meta      = function ( $id, $key, $value ) use ( &$meta_rows, $flush ) {
			$meta_rows[] = sprintf( "(%d, '%s', '%s')", $id, $key, esc_sql( $value ) );
			if ( count( $meta_rows ) >= 1500 ) {
				$flush();
			}
		};

		$relationships = array();
		for ( $i = 0; $i < self::PRODUCTS; $i++ ) {
			$id    = $parents[ $i ];
			$count = 10 + ( $i % 21 );
			$sizes = array( 'S', 'M', 'L', 'XL', 'XXL' );
			$cols  = (int) ceil( $count / 5 );
			$colours = array();
			for ( $c = 0; $c < $cols; $c++ ) {
				$colours[] = 'Colour ' . $c;
			}
			$attributes = array(
				'size'   => array( 'name' => 'Size', 'value' => implode( ' | ', $sizes ), 'position' => 0, 'is_visible' => 1, 'is_variation' => 1, 'is_taxonomy' => 0 ),
				'colour' => array( 'name' => 'Colour', 'value' => implode( ' | ', $colours ), 'position' => 1, 'is_visible' => 1, 'is_variation' => 1, 'is_taxonomy' => 0 ),
			);
			$meta( $id, '_sku', 'SCALE-' . $i );
			$meta( $id, '_stock_status', 'instock' );
			$meta( $id, '_price', '100' );
			$meta( $id, '_product_attributes', serialize( $attributes ) ); // phpcs:ignore
			$relationships[] = sprintf( '(%d, %d, 0)', $id, $variable_tt );
		}
		$flush();
		$wpdb->query( "INSERT INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) VALUES " . implode( ',', $relationships ) ); // phpcs:ignore

		for ( $i = 0; $i < self::PRODUCTS; $i++ ) {
			$count = 10 + ( $i % 21 );
			$rows  = array();
			for ( $k = 0; $k < $count; $k++ ) {
				$rows[] = $row( 'Variation ' . $k, 'scale-product-' . $i . '-variation-' . $k, $parents[ $i ], 'product_variation', $k );
			}
			$wpdb->query( "INSERT INTO {$wpdb->posts} {$post_columns} VALUES " . implode( ',', $rows ) ); // phpcs:ignore
			$variations_total += $count;
			if ( 0 === $i % 100 ) {
				$ids = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' ORDER BY ID", $parents[ $i ] ), ARRAY_A ); // phpcs:ignore
				unset( $ids );
			}
		}

		// Variation meta: one query for all of them.
		$variations = $wpdb->get_results( "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_name LIKE 'scale-product-%'", ARRAY_A ); // phpcs:ignore
		foreach ( $variations as $variation ) {
			$k = (int) substr( strrchr( $variation['post_name'], '-' ), 1 );
			$meta( (int) $variation['ID'], 'attribute_size', array( 'S', 'M', 'L', 'XL', 'XXL' )[ $k % 5 ] );
			$meta( (int) $variation['ID'], 'attribute_colour', 'Colour ' . intdiv( $k, 5 ) );
			$meta( (int) $variation['ID'], '_regular_price', (string) ( 100 + $k ) );
			$meta( (int) $variation['ID'], '_price', (string) ( 100 + $k ) );
			$meta( (int) $variation['ID'], '_stock_status', 'instock' );
		}
		$flush();
		wp_cache_flush();
		return $variations_total;
	}

	public function test_a_full_catalog_push_of_three_thousand_products() {
		$variations = $this->generate();
		$this->assertEqualsWithDelta( 20 * self::PRODUCTS, $variations, 100, 'About 20 variants on average.' );

		SAMOMIND()->connection->connect();
		$this->advertise();
		$details = '1' === getenv( 'SAMOMIND_SCALE_DETAILS' );
		if ( $details ) {
			SAMOMIND()->catalog->read_advertisement( array( 'catalog' => array( 'api' => array( '1', 'category_paths' ) ) ) );
			SAMOMIND()->details->discovery->refresh();
			SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
		}
		SAMOMIND()->sync->reset();
		SAMOMIND()->connection->update_state( array( 'source_id' => self::SOURCE_ID ) );
		SAMOMIND()->sync->start_full_sync();
		$this->api = array();

		// The data set built above peaked high; measure only the run (PHP 8.2 and later can reset the peak).
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$started       = microtime( true );
		$baseline      = memory_get_usage();
		$highest       = 0;
		$requests      = 0;
		$bytes         = 0;
		$with_catalog  = 0;
		$variants_sent = 0;
		$with_details  = 0;
		$with_tabs     = 0;
		$tight         = false;
		for ( $run = 0; $run < 400 && SAMOMIND()->sync->has_work(); $run++ ) {
			SAMOMIND()->sync->run();
			$highest = max( $highest, memory_get_peak_usage() - $baseline );
			$tight   = $tight || SAMOMIND_Content::memory_is_tight( 0.7 );
			// The fake API keeps every request it gets; tally and drop them so the
			// numbers are the plugin's own memory, not the test's.
			foreach ( $this->calls_to( '/documents' ) as $call ) {
				++$requests;
				$bytes += strlen( SAMOMIND_Client::encode( $call[1] ) );
				foreach ( $call[1]['documents'] as $document ) {
					$with_details += isset( $document['details'] ) ? 1 : 0;
					$with_tabs    += isset( $document['tabs'] ) ? 1 : 0;
					if ( isset( $document['catalog'] ) ) {
						++$with_catalog;
						$variants_sent += count( $document['catalog']['variants'] );
					}
				}
			}
			$this->api = array();
		}
		$seconds = microtime( true ) - $started;

		fwrite(
			STDERR,
			sprintf(
				"\nscale (details %s): %d products, %d variations. %d with details, %d with tabs. %d /documents requests, %d documents with a catalog part (%d variants), %.1f MB sent. Time %.1f s. Memory above the start: peak %.1f MB (start %.1f MB). Worker hit the 70%% stop: %s\n",
				$details ? 'on' : 'off',
				self::PRODUCTS,
				$variations,
				$with_details,
				$with_tabs,
				$requests,
				$with_catalog,
				$variants_sent,
				$bytes / 1048576,
				$seconds,
				$highest / 1048576,
				$baseline / 1048576,
				$tight ? 'yes' : 'no'
			)
		);

		$this->assertSame( 'complete', SAMOMIND()->sync->get_progress()['state'] );
		$this->assertSame( self::PRODUCTS, $with_catalog, 'Every product has its catalog part.' );
		$this->assertSame( $details ? self::PRODUCTS : 0, $with_details, 'Details only after the handshake.' );
		$this->assertSame( $details ? self::PRODUCTS : 0, $with_tabs, 'Tabs only after the handshake.' );
		$this->assertFalse( $tight, 'The run never reached the 70 percent stop.' );
		$this->assertLessThan( 64 * 1048576, $highest, 'Memory does not grow with the shop.' );
	}
}
