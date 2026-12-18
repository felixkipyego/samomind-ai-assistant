<?php
/**
 * Step 2 of the update test, run on the NEW plugin after its files replaced
 * the old ones, with no activation: keys stay, the admin pages load, a sync
 * runs. Prints no key, secret or answer.
 */

require __DIR__ . '/mock-samomind.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

global $wpdb;

smoke_check( 'new files are running (' . SAMOMIND_VERSION . ')', '0.6.0' === SAMOMIND_VERSION );

// Keys and settings stay.
smoke_check( 'key id stays', SMOKE_KEY_ID === get_option( 'samomind_key_id' ) );
smoke_check( 'secret stays', SMOKE_SECRET === get_option( 'samomind_api_secret' ) );
smoke_check( 'site key stays', SMOKE_SITE_KEY === get_option( 'samomind_site_key' ) );
smoke_check( 'API address stays', SMOKE_API_BASE === get_option( 'samomind_api_base_url' ) );
smoke_check( 'the secret is still not autoloaded', ! isset( wp_load_alloptions()['samomind_api_secret'] ) );
smoke_check( 'still connected', SAMOMIND()->connection->is_connected() );
smoke_check( 'the widget is still on', SAMOMIND()->helpers->widget_is_active() );

// What 0.5.0 needs, with no activation hook. A site from 0.4.1 already has the updated order terms and its cards resend is done.
$from_0_4_1 = version_compare( (string) get_option( 'smoke_from_version', '0.4.0' ), '0.4.1', '>=' );
// A site that starts before 0.4.0 has no order status yet: the shop switches it on, with the 2026-11 terms, after the update.
$from_before_orders = version_compare( (string) get_option( 'smoke_from_version', '0.4.0' ), '0.4.0', '<' );
if ( $from_before_orders ) {
	smoke_check( 'a site from before 0.4.0 has order status off after the update', ! SAMOMIND()->orders->is_enabled() && false === SAMOMIND()->orders->capabilities()['history'] );
	update_option( 'samomind_orders_secret', SMOKE_ORDERS_SECRET, false );
	update_option( 'samomind_orders_enabled', '1', false );
	update_option( 'samomind_orders_share_items', '1', false );
	update_option( 'samomind_orders_terms', array( 'version' => '2026-11', 'user_id' => 1, 'time' => time() ), false );
	SAMOMIND_Orders_State::maybe_install();
}
// The order settings and the accepted terms of the earlier release are kept, and the new terms are not taken for the shop.
smoke_check( 'order status stays on', '1' === get_option( 'samomind_orders_enabled' ) && SMOKE_ORDERS_SECRET === get_option( 'samomind_orders_secret' ) );
$terms_kept = $from_0_4_1 ? '2026-11-26' : '2026-11';
smoke_check( 'the accepted terms stay ' . $terms_kept, $terms_kept === SAMOMIND()->orders->get_terms()['version'] );
smoke_check( 'order status is still enabled with the earlier terms', SAMOMIND()->orders->is_enabled() );
smoke_check( 'order history follows the accepted terms', $from_0_4_1 === SAMOMIND()->orders->capabilities()['history'] );
smoke_check( 'the orders table is there', SAMOMIND_Orders_State::DB_VERSION === (string) get_option( 'samomind_orders_db_version', '' ) );

// A site that already ran 0.5.0 had its repair then: this update does not start a sync by itself.
$from_0_5_0 = version_compare( (string) get_option( 'smoke_from_version', '0.4.0' ), '0.5.0', '>=' );

// The update starts one full sync of every type by itself (the repair of 0.5.0). From 0.4.0 or before it also covers the
// one-time product resend of 0.4.1, so no second run starts. Nobody clicked anything.
$state = SAMOMIND()->sync->get_state();
if ( $from_0_5_0 ) {
	smoke_check( 'an update from 0.5.0 starts no sync by itself', 'running' !== $state['full']['state'] );
	SAMOMIND()->sync->start_full_sync();
} else {
	smoke_check( 'the update started one full sync of every type by itself', 'running' === $state['full']['state'] && '' === $state['full']['only'] && ! $state['full']['begun'] && 0 === (int) $state['full']['cursor'] );
}
smoke_check( 'the product resend of 0.4.1 is covered by it, not run apart', SAMOMIND_Sync::CARDS_VERSION === get_option( SAMOMIND_Sync::CARDS_OPTION, '' ) );
smoke_check( 'the repair is recorded as started', SAMOMIND_Sync::REPAIR_VERSION === get_option( SAMOMIND_Sync::REPAIR_OPTION, '' ) );
$GLOBALS['smoke_requests'] = array();
$progress = smoke_run_sync_to_the_end();
$syncs    = count( array_filter( $GLOBALS['smoke_requests'], function ( $path ) { return '/api/v1/ingest/sync' === $path; } ) );
smoke_check( 'it ran to the end (' . $progress['sent'] . ' sent, ' . $progress['checked'] . ' of ' . $progress['total_end'] . ' items checked)', 'complete' === $progress['state'] && 0 === $progress['refused'] && $progress['checked'] === $progress['total_end'] && $progress['sent'] > 0 );
smoke_check( 'only one full sync ran (begin and complete, ' . $syncs . ' requests)', 2 === $syncs );
smoke_check( 'it sent every item once', count( $GLOBALS['smoke_documents'] ) === $progress['sent'] );
smoke_check( 'the products are in it', in_array( 'product', array_column( $GLOBALS['smoke_documents'], 'kind' ), true ) );
$cards = array_values( array_filter( $GLOBALS['smoke_documents'], function ( $document ) { return 'product' === $document['kind']; } ) );
smoke_check( 'each product carries the three card fields', array_key_exists( 'image_url', (array) $cards[0]['fields'] ) );
smoke_check( 'the prices are shown as the shop shows them', in_array( $cards[0]['fields']['price_display'], array( '$10.00', '$25.00' ), true ) && null === $cards[0]['fields']['regular_price_display'] && null === $cards[0]['fields']['image_url'] );
$GLOBALS['smoke_documents'] = array();
SAMOMIND()->sync->maybe_repair();
SAMOMIND()->sync->maybe_resend_products();
smoke_run_sync_to_the_end();
smoke_check( 'it runs once: nothing more is sent the second time', array() === $GLOBALS['smoke_documents'] && 'complete' === SAMOMIND()->sync->get_state()['full']['state'] );
$orders_table = SAMOMIND_Orders_State::table();
$table_exists = function () use ( $wpdb, $orders_table ) {
	return $orders_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders_table ) );
};
smoke_check( 'the hourly tick is scheduled', false !== wp_next_scheduled( SAMOMIND_Scheduler::HOURLY_HOOK ) );
smoke_check( 'the orders table is in place', $table_exists() );

// The admin pages load, with the new sections.
$admin_id = wp_insert_user(
	array(
		'user_login' => 'updatetest_admin',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'updatetest@example.com',
		'role'       => 'administrator',
	)
);
wp_set_current_user( $admin_id );
$admin = new SAMOMIND_Admin();
$admin->register_admin_menu();
$admin->register_settings();
ob_start();
$admin->render_status_page();
$status = (string) ob_get_clean();
ob_start();
$admin->render_settings_page();
$settings = (string) ob_get_clean();
smoke_check( 'the Status page loads', false !== strpos( $status, 'Samomind Status' ) );
smoke_check( 'the Settings page loads', false !== strpos( $settings, 'Samomind Settings' ) );
smoke_check( 'Settings has the Connect box', false !== strpos( $settings, 'Connect to Samomind' ) );
smoke_check( 'Settings has the Advanced fold', false !== strpos( $settings, 'Advanced: enter keys manually' ) );
smoke_check( 'Settings has the order status card', false !== strpos( $settings, 'samomind_orders_enabled' ) );

// Order status as the earlier release left it: a signed ping, and one order checked with a code (version 1).
smoke_check( 'a signed ping from Samomind is answered (HTTP 200)', 200 === smoke_signed_ping() );
smoke_check( 'the same ping signed with a wrong key is refused', 401 === smoke_signed_ping_with_wrong_key() );
$ping = smoke_signed( 'ping' )->get_data();
smoke_check( 'the ping reports order status on and history as the terms allow', true === $ping['capabilities']['orders']['enabled'] && $from_0_4_1 === $ping['capabilities']['orders']['history'] );
smoke_check( 'the Settings page offers the updated terms with an Accept button', $from_0_4_1 || ( false !== strpos( $settings, 'Updated order terms: customers can see all their orders after one code.' ) && false !== strpos( $settings, 'samomind_accept_orders_terms' ) ) );

$order = new WC_Order();
$order->set_billing_email( 'buyer@example.com' );
$order->set_total( 30 );
$order->set_status( 'processing' );
$order->save();
$session = substr( hash( 'sha256', 'update-test' ), 0, 32 );
$start   = smoke_signed( 'start', array( 'request_id' => wp_generate_uuid4(), 'session_ref' => $session, 'order_number' => (string) $order->get_id(), 'email' => 'buyer@example.com', 'locale' => 'en' ) );
smoke_run_plugin_shutdown();
smoke_check( 'order status of version 1 works: a code is emailed for one order', 202 === $start->get_status() && 1 === count( $GLOBALS['smoke_mails'] ) );
if ( $from_0_4_1 ) {
	// The updated terms were accepted before the update: history works at once, and nothing about it changes.
	$session_h   = substr( hash( 'sha256', 'update-test-h' ), 0, 32 );
	$email_start = smoke_signed( 'start', array( 'request_id' => wp_generate_uuid4(), 'session_ref' => $session_h, 'scope' => 'email', 'email' => 'buyer@example.com', 'locale' => 'en' ) );
	smoke_run_plugin_shutdown();
	smoke_check( 'history still works after the update from 0.4.1', 202 === $email_start->get_status() && 2 === count( $GLOBALS['smoke_mails'] ) );
} else {
	$email_start = smoke_signed( 'start', array( 'request_id' => wp_generate_uuid4(), 'session_ref' => $session, 'scope' => 'email', 'email' => 'buyer@example.com', 'locale' => 'en' ) );
	smoke_check( 'history is refused until the new terms are accepted', 403 === $email_start->get_status() && 1 === count( $GLOBALS['smoke_mails'] ) );
	smoke_check( 'a list is not granted', array( 'granted' => false ) === smoke_signed( 'list', array( 'request_id' => wp_generate_uuid4(), 'session_ref' => $session, 'limit' => 5 ) )->get_data() );

	// The administrator accepts the updated terms: history is on, the key and the opt-in are untouched.
	SAMOMIND()->orders->accept_terms( $admin_id );
	smoke_check( 'accepting the new terms turns history on', SAMOMIND()->orders->history_enabled() && true === smoke_signed( 'ping' )->get_data()['capabilities']['orders']['history'] );
	smoke_check( 'the key and the opt-in are untouched', SMOKE_ORDERS_SECRET === get_option( 'samomind_orders_secret' ) && '1' === get_option( 'samomind_orders_enabled' ) );
	$session2 = substr( hash( 'sha256', 'update-test-2' ), 0, 32 );
	$email_start = smoke_signed( 'start', array( 'request_id' => wp_generate_uuid4(), 'session_ref' => $session2, 'scope' => 'email', 'email' => 'buyer@example.com', 'locale' => 'en' ) );
	smoke_run_plugin_shutdown();
	smoke_check( 'an email code is now sent for an address with orders', 202 === $email_start->get_status() && 2 === count( $GLOBALS['smoke_mails'] ) );
}
$order->delete( true );

// Saving the same settings through the Settings API changes nothing.
update_option( 'samomind_key_id', SMOKE_KEY_ID );
update_option( 'samomind_api_base_url', SMOKE_API_BASE );
smoke_check( 'saving the same key id and address keeps them', SMOKE_KEY_ID === get_option( 'samomind_key_id' ) && SMOKE_API_BASE === get_option( 'samomind_api_base_url' ) );

// 0.4.2: nothing about the catalog is on until the service advertises it, and the live check answers a bad request like the order endpoints do.
smoke_check( 'no catalog advertisement is kept after the update', ! SAMOMIND()->catalog->is_active() );
$bad_live  = rest_do_request( new WP_REST_Request( 'POST', '/samomind/v1/catalog/live' ) );
$bad_order = rest_do_request( new WP_REST_Request( 'POST', '/samomind/v1/orders/ping' ) );
smoke_check( 'a live-check request without a signature is answered like an order request', $bad_live->get_status() === $bad_order->get_status() && $bad_live->get_data() === $bad_order->get_data() );
SAMOMIND()->catalog->read_advertisement( array( 'catalog' => array( 'api' => array( '1' ) ) ) );
// This test shop is plain http, so the catalog part can not be built; the advertisement is still remembered.
smoke_check( 'an advertisement is remembered', SAMOMIND()->catalog->get_state()['api'] && ! SAMOMIND()->catalog->is_active() );
SAMOMIND()->catalog->read_advertisement( array() );
smoke_check( 'a response without it turns the catalog off again', ! SAMOMIND()->catalog->get_state()['api'] );


// 0.5.0: nothing about details is on until the service says "details_v1", the Details screen loads, and one resend follows the handshake.
smoke_check( 'details are not accepted after the update', ! SAMOMIND()->details->is_accepted() && ! SAMOMIND()->details->resend_wanted() );
$details_admin = new SAMOMIND_Details_Admin();
$details_admin->register_menu();
set_current_screen( 'samomind_page_samomind-details' );
$_GET = array( 'page' => 'samomind-details', 'type' => 'page' );
ob_start();
$details_admin->render_page();
$details_page = (string) ob_get_clean();
smoke_check( 'the Details screen loads after the update', false !== strpos( $details_page, 'Product and page details' ) && false !== strpos( $details_page, 'Samomind is not using these details for this site yet' ) );
ob_start();
$details_admin->render_status_card();
smoke_check( 'the Status card for details loads', false !== strpos( (string) ob_get_clean(), 'Waiting for Samomind to accept details' ) );
$GLOBALS['smoke_documents'] = array();
SAMOMIND()->sync->start_full_sync();
smoke_run_sync_to_the_end();
$plain = true;
foreach ( $GLOBALS['smoke_documents'] as $document ) {
	$plain = $plain && ! isset( $document['details'] ) && ! isset( $document['tabs'] );
}
smoke_check( 'a sync before the handshake carries no details or tabs', $plain && count( $GLOBALS['smoke_documents'] ) >= 4 );

SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
smoke_check( 'the handshake asks for one resend', SAMOMIND()->details->resend_wanted() );
$GLOBALS['smoke_documents'] = array();
SAMOMIND()->sync->maybe_resend_details();
$progress = smoke_run_sync_to_the_end();
smoke_check( 'the resend ran to the end (' . $progress['sent'] . ' sent)', 'complete' === $progress['state'] && $progress['sent'] >= 4 && 0 === $progress['refused'] );
smoke_check( 'the resend is marked done', 'none' === SAMOMIND()->details->get_state()['resend'] && ! SAMOMIND()->details->resend_wanted() );
$GLOBALS['smoke_documents'] = array();
SAMOMIND()->details->read_accepts( array( 'accepts' => array( 'details_v1' ) ) );
SAMOMIND()->sync->maybe_resend_details();
smoke_check( 'the same offer again sends nothing more', array() === $GLOBALS['smoke_documents'] && ! SAMOMIND()->sync->has_work() );
SAMOMIND()->details->read_accepts( array() );
smoke_check( 'a response without the word turns details off', ! SAMOMIND()->details->is_accepted() );

// 0.6.0: the chat tag is still printed once, the shortcode prints its one element per use and adds no second script, and each hook is registered once.
$front_scripts = function () {
	// The Details screen above left an admin screen set; a visitor is on the front end.
	set_current_screen( 'front' );
	wp_set_current_user( 0 );
	$GLOBALS['wp_scripts'] = new WP_Scripts();
	do_action( 'wp_enqueue_scripts' );
	$content = do_shortcode( '[samomind_booking service="site-visit" person="mary-wanjiku"] [samomind_booking booking="button" button_text="Book a visit"]' );
	ob_start();
	wp_print_footer_scripts();
	return array( $content, (string) ob_get_clean() );
};
list( $content, $footer ) = $front_scripts();
smoke_check( 'the shortcode is registered', shortcode_exists( 'samomind_booking' ) );
smoke_check( 'two shortcodes print two elements', 2 === substr_count( $content, 'data-samomind-booking' ) && 2 === substr_count( $content, 'data-via="wordpress"' ) );
smoke_check( 'the first element carries its attributes', false !== strpos( $content, 'data-service="site-visit" data-person="mary-wanjiku"' ) );
smoke_check( 'the chat tag is still printed, once, with the site key', 1 === substr_count( $footer, 'id="samomind-widget-js"' ) && false !== strpos( $footer, 'data-site-key="' . SMOKE_SITE_KEY . '"' ) );
update_option( 'samomind_widget_enabled', '0' );
list( , $footer_off ) = $front_scripts();
smoke_check( 'with the chat off the shortcodes still load one script, marked data-chat="off"', 1 === substr_count( $footer_off, 'id="samomind-widget-js"' ) && false !== strpos( $footer_off, 'data-chat="off"' ) );
update_option( 'samomind_widget_enabled', '1' );
smoke_check( 'the chat setting is back as it was', SAMOMIND()->helpers->widget_is_active() );
$cron_hooks = array();
foreach ( (array) _get_cron_array() as $events ) {
	foreach ( $events as $hook => $jobs ) {
		$cron_hooks[ $hook ] = ( isset( $cron_hooks[ $hook ] ) ? $cron_hooks[ $hook ] : 0 ) + count( $jobs );
	}
}
smoke_check( 'the hourly tick is scheduled once', 1 === ( isset( $cron_hooks[ SAMOMIND_Scheduler::HOURLY_HOOK ] ) ? $cron_hooks[ SAMOMIND_Scheduler::HOURLY_HOOK ] : 0 ) );
global $wp_filter;
$once = function ( $hook, $method ) use ( $wp_filter ) {
	$count = 0;
	if ( isset( $wp_filter[ $hook ] ) ) {
		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && is_object( $callback['function'][0] ) && get_class( $callback['function'][0] ) === 'SAMOMIND_Sales' && $method === $callback['function'][1] ) {
					++$count;
				}
			}
		}
	}
	return 1 === $count;
};
smoke_check( 'the sales job runs from one hook', $once( SAMOMIND_Sales::JOB_HOOK, 'run_job' ) );
smoke_check( 'the paid, refund and both checkout hooks are each registered once', $once( 'woocommerce_order_status_changed', 'on_status_changed' ) && $once( 'woocommerce_order_fully_refunded', 'on_fully_refunded' ) && $once( 'woocommerce_checkout_order_processed', 'on_classic_checkout' ) && $once( 'woocommerce_store_api_checkout_order_processed', 'on_store_api_checkout' ) );
smoke_check( 'no sales job is queued and nothing was sent about sales', empty( $cron_hooks[ SAMOMIND_Sales::JOB_HOOK ] ) && ! in_array( '/api/v1/plugin/sales', $GLOBALS['smoke_requests'], true ) );
smoke_check( 'the Status page has the sales line', false !== strpos( $status, 'Sales after a chat' ) );

// A check-in and a full sync run, with a new page in the mix.
$checkin = SAMOMIND()->connection->checkin( true );
smoke_check( 'check-in works', ! is_wp_error( $checkin ) );
wp_insert_post(
	array(
		'post_title'   => 'Update test Four',
		'post_content' => 'Text of Four.',
		'post_status'  => 'publish',
		'post_type'    => 'page',
	)
);
SAMOMIND()->sync->start_full_sync();
$progress = smoke_run_sync_to_the_end();
smoke_check( 'a full sync runs to the end (' . $progress['sent'] . ' sent, ' . $progress['refused'] . ' refused)', 'complete' === $progress['state'] && $progress['sent'] >= 4 && 0 === $progress['refused'] );
smoke_check( 'the sync reached the ingest endpoints only', ! array_diff( $GLOBALS['smoke_requests'], array( '/api/v1/ingest/checkin', '/api/v1/ingest/sync', '/api/v1/ingest/documents', '/api/v1/ingest/reconcile' ) ) );

// Keys still there at the end.
smoke_check( 'keys still there after the sync', SMOKE_KEY_ID === get_option( 'samomind_key_id' ) && SMOKE_SECRET === get_option( 'samomind_api_secret' ) && SMOKE_SITE_KEY === get_option( 'samomind_site_key' ) );

wp_delete_user( $admin_id );
exit( $GLOBALS['smoke_failed'] ? 1 : 0 );
