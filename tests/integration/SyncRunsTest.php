<?php
/**
 * Full sync runs against the real content and a scripted API: a run the
 * plugin starts always begins at the first item, whatever cursor the server
 * keeps from an older run, and the run counts what it checked (docs/SYNC_RUNS.md).
 *
 * @package SAMOMIND
 */

class SyncRunsTest extends SAMOMIND_Catalog_TestCase {

	/**
	 * Saving content queues its own change pushes; the tests look at the full sync alone.
	 */
	private function forget_the_change_pushes() {
		delete_option( SAMOMIND_Sync::QUEUE_OPTION );
		$this->api = array();
	}

	/**
	 * The ids of the documents sent in /documents batches.
	 */
	private function sent_ids() {
		$ids = array();
		foreach ( $this->calls_to( '/documents' ) as $call ) {
			foreach ( $call[1]['documents'] as $document ) {
				$ids[] = (int) $document['external_id'];
			}
		}
		sort( $ids );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * A server that kept an unfinished run: begin returns its stored cursor.
	 */
	private function server_holds_an_old_run( $cursor ) {
		$this->answers['/sync'] = function ( $body ) use ( $cursor ) {
			return array(
				'state'  => 'begin' === $body['action'] ? 'in_progress' : 'complete',
				'cursor' => (string) $cursor,
			);
		};
	}

	private function the_pages_of_the_shop() {
		$ids = array();
		foreach ( array( 'Page one', 'Page two', 'Page three', 'Page four' ) as $title ) {
			$ids[] = $this->made( wp_insert_post( array( 'post_title' => $title, 'post_content' => 'Text.', 'post_status' => 'publish', 'post_type' => 'page' ) ) );
		}
		return $ids;
	}

	public function test_sync_now_sends_every_item_when_the_server_holds_an_old_cursor() {
		$pages = $this->the_pages_of_the_shop();
		$this->forget_the_change_pushes();
		$this->server_holds_an_old_run( $pages[2] );

		SAMOMIND()->sync->start_full_sync();
		$this->drain();

		$sent = $this->sent_ids();
		foreach ( $pages as $id ) {
			$this->assertContains( $id, $sent, 'Item ' . $id . ' was not sent, but it comes before the old cursor.' );
		}
		$this->assertSame( 'complete', SAMOMIND()->sync->get_progress()['state'] );
	}

	public function test_a_product_resend_sends_every_product_when_the_server_holds_an_old_cursor() {
		$products = array();
		foreach ( array( 'Mug', 'Cup', 'Bowl', 'Jug' ) as $name ) {
			$products[] = $this->make_simple( array( 'name' => $name ) )->get_id();
		}
		$this->forget_the_change_pushes();
		$this->server_holds_an_old_run( $products[2] );
		delete_option( SAMOMIND_Sync::CARDS_OPTION );

		SAMOMIND()->sync->maybe_resend_products();
		$this->drain();

		$sent = $this->sent_ids();
		foreach ( $products as $id ) {
			$this->assertContains( $id, $sent );
		}
	}

	public function test_the_numbers_add_up_and_the_status_line_says_what_was_not_sendable() {
		$this->the_pages_of_the_shop();
		$hidden = $this->make_simple( array( 'name' => 'Secret mug' ) );
		$hidden->set_catalog_visibility( 'hidden' );
		$hidden->save();
		$this->forget_the_change_pushes();

		SAMOMIND()->sync->start_full_sync();
		$this->drain();
		$progress = SAMOMIND()->sync->get_progress();

		$this->assertSame( 'complete', $progress['state'] );
		$this->assertSame( $progress['sent'] + $progress['not_sendable'], $progress['checked'] );
		$this->assertSame( SAMOMIND()->content->count_candidates(), $progress['checked'] );
		$this->assertSame( $progress['total_end'], $progress['checked'] );
		$this->assertSame( 100, $progress['percent'] );
		$this->assertGreaterThanOrEqual( 1, $progress['reasons']['hidden'] );
		$this->assertStringContainsString( 'not sendable', SAMOMIND_Sync::summary_line( $progress ) );
		$this->assertStringContainsString( 'hidden from the catalog', SAMOMIND_Sync::reasons_line( $progress['reasons'] ) );
	}

	public function test_a_site_with_an_older_run_is_repaired_once_by_itself_and_every_item_is_sent() {
		$pages = $this->the_pages_of_the_shop();
		update_option(
			SAMOMIND_Sync::STATE_OPTION,
			array(
				'full' => array(
					'state'  => 'complete',
					'run_id' => 'older',
					'cursor' => $pages[2],
					'begun'  => true,
					'total'  => 10,
					'sent'   => 3,
				),
			)
		);
		delete_option( SAMOMIND_Sync::REPAIR_OPTION );
		$this->forget_the_change_pushes();

		SAMOMIND()->sync->maybe_repair();
		$this->drain();

		$sent = $this->sent_ids();
		foreach ( $pages as $id ) {
			$this->assertContains( $id, $sent );
		}
		$progress = SAMOMIND()->sync->get_progress();
		$this->assertTrue( $progress['counted'] );
		$this->assertSame( $progress['total_end'], $progress['checked'] );

		$syncs = count( $this->calls_to( '/sync' ) );
		SAMOMIND()->sync->maybe_repair();
		$this->drain();
		$this->assertSame( $syncs, count( $this->calls_to( '/sync' ) ), 'The repair runs once.' );
	}
}
