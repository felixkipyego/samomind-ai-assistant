<?php
/**
 * Step 3 of the repair test: the repair run has ended (the scheduler ran it
 * in the background). Every item is on the server, the numbers add up and
 * nothing started a second full run.
 */

$progress = SAMOMIND()->sync->get_progress();
$server   = repair_server();
$excluded = array_map( 'intval', (array) get_option( 'repair_excluded', array() ) );
$ids      = array_map( 'intval', get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids' ) ) );
$eligible = array_values( array_diff( $ids, $excluded ) );

repair_check( 'the repair run is complete', 'complete' === $progress['state'] );
$missed = 0;
foreach ( $eligible as $id ) {
	if ( ! isset( $server['docs'][ (string) $id ] ) || $server['docs'][ (string) $id ] <= $server['mark'] ) {
		++$missed;
	}
}
repair_check( 'every eligible item was sent in the repair run (' . count( $eligible ) . ' items, ' . $missed . ' missed)', 0 === $missed );
repair_check( 'the repair run sent each item once (' . ( $server['sends'] - $server['mark'] ) . ' documents)', $server['sends'] - $server['mark'] === count( $eligible ) );
repair_check( 'checked equals the items to check (' . $progress['checked'] . ' of ' . $progress['total_end'] . ')', $progress['checked'] === $progress['total_end'] && $progress['checked'] === count( $ids ) );
repair_check( 'the bar is full', 100 === $progress['percent'] );
repair_check( 'the items left out are counted as not sendable (' . $progress['not_sendable'] . ')', count( $excluded ) === $progress['not_sendable'] && ! empty( $progress['reasons']['excluded'] ) );
echo 'status line: ' . SAMOMIND_Sync::summary_line( $progress ) . "\n";

// It runs once: asking again starts nothing.
$run_id = SAMOMIND()->sync->get_state()['full']['run_id'];
SAMOMIND()->sync->maybe_repair();
repair_check( 'asking again does not start a second run', $run_id === SAMOMIND()->sync->get_state()['full']['run_id'] );

exit( $GLOBALS['repair_failed'] ? 1 : 0 );
