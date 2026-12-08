<?php
/**
 * Step 1 of the repair test, run on the build that is being replaced: a
 * shop with 1,500 pages, connected, whose Samomind source holds an
 * unfinished run from before (about 58 percent of the items received, the
 * sync state "in_progress" with its cursor). The owner then clicks Sync now.
 */

$count = 1500;
update_option( 'permalink_structure', '/%postname%/' );
update_option( 'samomind_api_base_url', 'https://api.samomind.com', false );
update_option( 'samomind_key_id', REPAIR_KEY_ID, false );
update_option( 'samomind_api_secret', REPAIR_SECRET, false );
update_option( 'samomind_site_key', REPAIR_SITE_KEY );
update_option( 'samomind_post_types', array( 'page' ) );

global $wpdb;
$ids = array();
for ( $i = 1; $i <= $count; $i++ ) {
	$ids[] = wp_insert_post(
		array(
			'post_title'   => 'Repair test page ' . $i,
			'post_content' => 'Text of page ' . $i . '.',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		)
	);
}
sort( $ids );
// The shop leaves twelve of them out.
update_option( 'repair_excluded', array_slice( $ids, 100, 12 ), false );

repair_check( 'the old build is running (' . SAMOMIND_VERSION . ')', defined( 'SAMOMIND_VERSION' ) );
$connected = SAMOMIND()->connection->connect();
repair_check( 'the old build connects', ! is_wp_error( $connected ) && SAMOMIND()->connection->is_connected() );
// Connect starts a first full sync; let it end, then reset the server to the state an unfinished run leaves.
repair_run_to_the_end();

$cut    = $ids[ (int) floor( $count * 0.58 ) ];
$server = repair_server();
$server['sync'] = array(
	'state'  => 'in_progress',
	'cursor' => (string) $cut,
);
$server['docs'] = array();
foreach ( $ids as $id ) {
	if ( $id <= $cut && ! in_array( $id, get_option( 'repair_excluded' ), true ) ) {
		$server['docs'][ (string) $id ] = 1;
	}
}
$server['sends'] = 1;
repair_save( $server );
echo 'the server holds an unfinished run at id ' . $cut . ' with ' . count( $server['docs'] ) . " items\n";

// The owner clicks Sync now.
SAMOMIND()->sync->start_full_sync();
$progress = repair_run_to_the_end();
$server   = repair_server();
echo 'full sync state: ' . $progress['state'] . ', sent ' . $progress['sent'] . ' of ' . $progress['total'] . "\n";
$resent = 0;
foreach ( $server['docs'] as $send ) {
	if ( $send > 1 ) {
		++$resent;
	}
}
echo 'items the new run sent: ' . $resent . " (items it skipped: " . ( count( $ids ) - 12 - $resent ) . ")\n";
update_option( 'repair_resent_before', $resent, false );

exit( $GLOBALS['repair_failed'] ? 1 : 0 );
