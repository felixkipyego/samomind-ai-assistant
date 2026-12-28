<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Run
 *
 * Thats where we bring the plugin to life
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Run
 * @since       0.1.0
 */
class SAMOMIND_Run {

	/**
	 * Our SAMOMIND_Run constructor to run the plugin logic.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		$this->add_hooks();
	}

	/**
	 * ######################
	 * ###
	 * #### WordPress HOOKS
	 * ###
	 * ######################
	 */

	/**
	 * Registers all WordPress and plugin related hooks
	 *
	 * @access  private
	 * @since   0.1.0
	 * @return  void
	 */
	private function add_hooks() {
		add_action( 'plugin_action_links_' . SAMOMIND_PLUGIN_BASE, array( $this, 'add_plugin_action_link' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_backend_scripts_and_styles' ), 20 );

		// Admin interface.
		$admin = new SAMOMIND_Admin();

		( new SAMOMIND_Details_Admin() )->register_hooks();

		// AJAX handler (logged-in admins only).
		add_action( 'wp_ajax_samomind_sync_progress', array( $admin, 'ajax_sync_progress' ) );
		add_action( 'wp_ajax_samomind_dismiss_notice', array( $admin, 'ajax_dismiss_notice' ) );

		// Widget snippet in the front-end footer.
		new SAMOMIND_Embed();
		new SAMOMIND_Booking();

		// Sales after a chat (docs/SALES_AFTER_CHAT.md): reads the widget's cookie, nothing else.
		SAMOMIND()->sales->register_hooks();

		// Order status: REST endpoints for Samomind and the shopper's browser (docs/ORDERS_CONTRACT.md).
		( new SAMOMIND_Orders_Rest( SAMOMIND()->orders ) )->register_hooks();
		// Catalog search: the live check endpoint (docs/CATALOG_CONTRACT.md 5.7).
		( new SAMOMIND_Catalog_Rest() )->register_hooks();
		add_action( SAMOMIND_Scheduler::HOURLY_HOOK, array( 'SAMOMIND_Orders_State', 'purge_expired' ) );
		add_action( 'before_woocommerce_init', array( $this, 'declare_woocommerce_compatibility' ) );

		// Content events (docs/ARCHITECTURE.md A8).
		$sync = SAMOMIND()->sync;
		add_action( 'transition_post_status', array( $sync, 'on_transition_post_status' ), 10, 3 );
		add_action( 'before_delete_post', array( $sync, 'on_before_delete_post' ), 10, 2 );

		// Saves from the block editor, Classic editor, Quick Edit and REST (docs/ARCHITECTURE.md A8, A11).
		add_action( 'wp_after_insert_post', array( $sync, 'on_after_insert_post' ), 10, 4 );

		// Page builders write their layout to post meta, often after the post itself.
		add_action( 'added_post_meta', array( $sync, 'on_post_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $sync, 'on_post_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $sync, 'on_post_meta_change' ), 10, 3 );

		// WooCommerce stock and price changes that skip the save hooks above: orders, REST, the
		// importer, ERP and POS plugins, variation saves and scheduled sales (which save each
		// product, so woocommerce_update_product covers them).
		foreach ( array(
			'woocommerce_product_set_stock',
			'woocommerce_variation_set_stock',
			'woocommerce_product_set_stock_status',
			'woocommerce_variation_set_stock_status',
			'woocommerce_update_product',
			'woocommerce_update_product_variation',
			'woocommerce_ajax_save_product_variations',
		) as $shop_hook ) {
			add_action( $shop_hook, array( $sync, 'on_shop_product_change' ) );
		}

		// A builder's own "layout saved" action; nothing depends on these.
		add_action( 'elementor/document/after_save', array( $this, 'on_elementor_saved' ) );
		add_action( 'fl_builder_after_save_layout', array( $this, 'on_beaver_saved' ), 10, 2 );
		add_action( 'update_option_samomind_post_types', array( $sync, 'on_post_types_updated' ), 10, 2 );
		add_action( 'add_option_samomind_post_types', array( $sync, 'on_post_types_added' ), 10, 2 );

		// Background work (docs/ARCHITECTURE.md A1).
		add_action( SAMOMIND_Scheduler::WORKER_HOOK, array( $sync, 'run' ) );
		add_action( SAMOMIND_Scheduler::HOURLY_HOOK, array( $sync, 'on_hourly' ) );
		add_action( 'init', array( $sync, 'maybe_repair' ), 19 );
		add_action( 'init', array( $sync, 'maybe_resend_products' ), 20 );
		add_action( 'init', array( $sync, 'maybe_resend_catalog' ), 21 );
		add_action( 'init', array( $sync, 'maybe_resend_details' ), 22 );
		add_action( 'init', array( $sync, 'maybe_resend_any' ), 23 );
		// A quantity pricing plugin's shop-wide rules change every product's tiers.
		foreach ( SAMOMIND_Catalog_Tiers::OPTION_KEYS as $samomind_tier_option ) {
			add_action( 'update_option_' . $samomind_tier_option, array( $sync, 'on_global_tiers_changed' ) );
			add_action( 'add_option_' . $samomind_tier_option, array( $sync, 'on_global_tiers_changed' ) );
		}
		add_action( 'admin_init', array( SAMOMIND()->scheduler, 'ensure_hourly' ) );

		// WP-CLI commands (docs/ARCHITECTURE.md A7).
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'samomind', 'SAMOMIND_CLI' );
		}
	}

	/**
	 * ######################
	 * ###
	 * #### WP HOOK CALLBACKS
	 * ###
	 * ######################
	 */

	/**
	 * Tell WooCommerce this plugin reads orders only through its CRUD layer,
	 * so it works with the order tables (HPOS) on or off.
	 *
	 * @access  public
	 * @since   0.4.0
	 * @return  void
	 */
	public function declare_woocommerce_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SAMOMIND_PLUGIN_FILE, true );
		}
	}

	/**
	 * Elementor finished saving a document (elementor/document/after_save).
	 *
	 * @access  public
	 * @since   0.2.0
	 * @param   object $document  Elementor document.
	 * @return  void
	 */
	public function on_elementor_saved( $document ) {
		if ( is_object( $document ) && method_exists( $document, 'get_main_id' ) ) {
			SAMOMIND()->sync->queue_post_id( (int) $document->get_main_id() );
		}
	}

	/**
	 * Beaver Builder published a layout (fl_builder_after_save_layout). A
	 * draft save is not content that is live, so it is ignored.
	 *
	 * @access  public
	 * @since   0.2.0
	 * @param   int  $post_id  Post id.
	 * @param   bool $publish  Whether the layout was published.
	 * @return  void
	 */
	public function on_beaver_saved( $post_id, $publish = false ) {
		if ( $publish ) {
			SAMOMIND()->sync->queue_post_id( (int) $post_id );
		}
	}

	/**
	 * Add a settings link to the Plugins list page.
	 *
	 * @access  public
	 * @since   0.1.0
	 * @param   array $links  Action links.
	 * @return  array
	 */
	public function add_plugin_action_link( array $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . SAMOMIND_Admin::STATUS_SLUG ) ),
			esc_html__( 'Settings', 'samomind-ai-assistant' )
		);

		array_unshift( $links, $settings_link );

		return $links;
	}

	/**
	 * Enqueue backend scripts and styles.
	 *
	 * @access  public
	 * @since   0.1.0
	 * @return  void
	 */
	public function enqueue_backend_scripts_and_styles() {
		$screen = get_current_screen();

		// Only load on our admin pages.
		if ( ! $screen || false === strpos( $screen->id, 'samomind' ) ) {
			return;
		}

		wp_enqueue_style(
			'samomind-backend-styles',
			SAMOMIND_PLUGIN_URL . 'core/includes/assets/css/backend-styles.css',
			array(),
			SAMOMIND_VERSION,
			'all'
		);

		wp_enqueue_script(
			'samomind-backend-scripts',
			SAMOMIND_PLUGIN_URL . 'core/includes/assets/js/backend-scripts.js',
			array( 'jquery' ),
			SAMOMIND_VERSION,
			true
		);

		wp_localize_script(
			'samomind-backend-scripts',
			'samomind_params',
			array(
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'samomind_nonce' ),
			)
		);
	}
}
