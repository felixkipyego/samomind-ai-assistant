<?php
/**
 * Step 2 of the repair test, run on the new build right after its files
 * replaced the old ones: nobody clicked anything. The plugin has loaded
 * (WordPress's init ran), so the repair should be under way already.
 */

$full = SAMOMIND()->sync->get_state()['full'];
repair_check( 'the new build is running (' . SAMOMIND_VERSION . ')', defined( 'SAMOMIND_VERSION' ) );
repair_check( 'a full run of every type started by itself', 'running' === $full['state'] && '' === $full['only'] && ! $full['begun'] && 0 === (int) $full['cursor'] );

$server          = repair_server();
$server['mark']  = $server['sends'];
repair_save( $server );
echo 'documents received before the repair: ' . $server['mark'] . "\n";

exit( $GLOBALS['repair_failed'] ? 1 : 0 );
