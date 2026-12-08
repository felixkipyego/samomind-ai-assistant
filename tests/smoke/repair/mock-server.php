<?php
/**
 * Plugin Name: Repair test API stand-in
 *
 * Stands in for the Samomind API in the repair test. It keeps the state a
 * real server keeps, in an option, so it survives from one command to the
 * next: the source's sync state with its stored cursor (an unfinished run
 * stays "in_progress" with its cursor, and /sync begin returns it, as the
 * real server does) and, for every document, the number of the request that
 * last carried it. Every other request is blocked, so nothing leaves the site.
 *
 * Fixed fake values only. No real key, secret or code is used or printed.
 */

define( 'REPAIR_KEY_ID', '3f2b6c1e-8d4a-4f0b-9a7e-2c5d1b6e9f10' );
define( 'REPAIR_SECRET', 'smik_RepairTestFakeSecret00000000000000000000' );
define( 'REPAIR_SITE_KEY', 'pk_live_Jc3x9Qw2Lm8Vb5Nt0Zr7Yh4Kd1Sf6Ua-_Gp8eTqWcA' );

/**
 * The stand-in server's state.
 */
function repair_server() {
	$state = get_option( 'repair_server', array() );
	return wp_parse_args(
		is_array( $state ) ? $state : array(),
		array(
			'sync'   => array(
				'state'  => 'none',
				'cursor' => null,
			),
			'docs'   => array(),
			'sends'  => 0,
			'checks' => 0,
		)
	);
}

function repair_save( array $server ) {
	update_option( 'repair_server', $server, false );
}

// Ids the shop leaves out, so some items are not sendable.
add_filter(
	'SAMOMIND/content/excluded_ids',
	function () {
		return array_map( 'intval', (array) get_option( 'repair_excluded', array() ) );
	}
);

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 0 !== strpos( $path, '/api/v1/ingest/' ) ) {
			return new WP_Error( 'repair_blocked', 'The repair test allows only the Samomind ingest endpoints.' );
		}

		$body   = isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : array();
		$server = repair_server();
		$answer = array();
		switch ( substr( $path, strlen( '/api/v1/ingest' ) ) ) {
			case '/connect':
				$answer = array(
					'source_id'                => '8c1d2e3f-4a5b-4c6d-8e7f-9a0b1c2d3e4f',
					'checkin_interval_seconds' => 86400,
				);
				break;
			case '/checkin':
				$answer = array(
					'status'                   => 'active',
					'checkin_interval_seconds' => 86400,
				);
				break;
			case '/sync':
				$action = isset( $body['action'] ) ? $body['action'] : '';
				if ( 'begin' === $action ) {
					if ( 'in_progress' !== $server['sync']['state'] ) {
						$server['sync'] = array(
							'state'  => 'in_progress',
							'cursor' => null,
						);
					}
				} else {
					$server['sync'] = array(
						'state'  => 'complete',
						'cursor' => $server['sync']['cursor'],
					);
				}
				repair_save( $server );
				$answer = $server['sync'];
				break;
			case '/documents':
				$results = array();
				foreach ( isset( $body['documents'] ) ? (array) $body['documents'] : array() as $document ) {
					$id = (string) $document['external_id'];
					++$server['sends'];
					$results[]            = array(
						'external_id' => $id,
						'status'      => isset( $server['docs'][ $id ] ) ? 'unchanged' : 'queued',
					);
					$server['docs'][ $id ] = $server['sends'];
				}
				if ( isset( $body['sync_cursor'] ) && 'in_progress' === $server['sync']['state'] ) {
					$server['sync']['cursor'] = (string) $body['sync_cursor'];
				}
				repair_save( $server );
				$answer = array( 'results' => $results );
				break;
			case '/reconcile':
				$answer = array(
					'missing' => array(),
					'stale'   => array(),
					'deleted' => array(),
				);
				break;
		}

		return array(
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => wp_json_encode( $answer ),
			'headers'  => array(),
		);
	},
	1,
	3
);

$GLOBALS['repair_failed'] = false;

function repair_check( $label, $condition ) {
	echo ( $condition ? 'ok    ' : 'FAIL  ' ) . $label . "\n";
	if ( ! $condition ) {
		$GLOBALS['repair_failed'] = true;
	}
}

/**
 * Run the worker until the full sync is over, as the scheduler would.
 */
function repair_run_to_the_end() {
	for ( $i = 0; $i < 200; $i++ ) {
		SAMOMIND()->sync->run();
		if ( in_array( SAMOMIND()->sync->get_progress()['state'], array( 'complete', 'stopped', 'idle' ), true ) && ! SAMOMIND()->sync->has_work() ) {
			break;
		}
	}
	return SAMOMIND()->sync->get_progress();
}
