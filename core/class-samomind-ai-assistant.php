<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'SamoMind_AI_Assistant' ) ) :

	/**
	 * Main SamoMind_AI_Assistant Class.
	 *
	 * @package     SAMOMIND
	 * @subpackage  Classes/SamoMind_AI_Assistant
	 * @since       0.1.0
	 */
	final class SamoMind_AI_Assistant {

		/**
		 * The real instance
		 *
		 * @access  private
		 * @since   0.1.0
		 * @var     object|SamoMind_AI_Assistant
		 */
		private static $instance;

		/**
		 * SAMOMIND helpers object.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @var     object|SAMOMIND_Helpers
		 */
		public $helpers;

		/**
		 * SAMOMIND settings object.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @var     object|SAMOMIND_Settings
		 */
		public $settings;

		/**
		 * SAMOMIND request log object.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @var     object|SAMOMIND_Log
		 */
		public $log;

		/**
		 * SAMOMIND page builder adapters.
		 *
		 * @access  public
		 * @since   0.2.0
		 * @var     object|SAMOMIND_Builders
		 */
		public $builders;

		/**
		 * SAMOMIND content object.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @var     object|SAMOMIND_Content
		 */
		public $content;

		/**
		 * SAMOMIND scheduler object.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @var     object|SAMOMIND_Scheduler
		 */
		public $scheduler;

		/**
		 * SAMOMIND connection object.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @var     object|SAMOMIND_Connection
		 */
		public $connection;

		/**
		 * SAMOMIND connect-with-a-code object.
		 *
		 * @access  public
		 * @since   0.4.0
		 * @var     object|SAMOMIND_Plugin_Connect
		 */
		public $plugin_connect;

		/**
		 * SAMOMIND order status settings.
		 *
		 * @access  public
		 * @since   0.4.0
		 * @var     object|SAMOMIND_Orders_Settings
		 */
		public $orders;

		/**
		 * SAMOMIND catalog fields and live check (0.4.2).
		 *
		 * @access  public
		 * @since   0.4.2
		 * @var     object|SAMOMIND_Catalog
		 */
		public $catalog;

		/**
		 * SAMOMIND product and page details (0.5.0).
		 *
		 * @access  public
		 * @since   0.5.0
		 * @var     object|SAMOMIND_Details
		 */
		public $details;

		/**
		 * SAMOMIND add to cart capability (0.5.0).
		 *
		 * @access  public
		 * @since   0.5.0
		 * @var     object|SAMOMIND_Cart
		 */
		public $cart;

		/**
		 * SAMOMIND sales after a chat (0.6.0).
		 *
		 * @access  public
		 * @since   0.6.0
		 * @var     object|SAMOMIND_Sales
		 */
		public $sales;

		/**
		 * SAMOMIND sync object.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @var     object|SAMOMIND_Sync
		 */
		public $sync;

		/**
		 * Throw error on object clone.
		 *
		 * Cloning instances of the class is forbidden.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @return  void
		 */
		public function __clone() {
			_doing_it_wrong( __FUNCTION__, esc_html__( 'You are not allowed to clone this class.', 'samomind-ai-assistant' ), '0.1.0' );
		}

		/**
		 * Disable unserializing of the class.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @return  void
		 */
		public function __wakeup() {
			_doing_it_wrong( __FUNCTION__, esc_html__( 'You are not allowed to unserialize this class.', 'samomind-ai-assistant' ), '0.1.0' );
		}

		/**
		 * Main SamoMind_AI_Assistant Instance.
		 *
		 * Insures that only one instance of SamoMind_AI_Assistant exists in memory at any one
		 * time. Also prevents needing to define globals all over the place.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @static
		 * @return  object|SamoMind_AI_Assistant  The one true SamoMind_AI_Assistant
		 */
		public static function instance() {
			if ( ! isset( self::$instance ) && ! ( self::$instance instanceof SamoMind_AI_Assistant ) ) {
				self::$instance = new SamoMind_AI_Assistant();
				self::$instance->includes();
				self::$instance->helpers        = new SAMOMIND_Helpers();
				self::$instance->settings       = new SAMOMIND_Settings();
				self::$instance->log            = new SAMOMIND_Log();
				self::$instance->builders       = new SAMOMIND_Builders();
				self::$instance->content        = new SAMOMIND_Content();
				self::$instance->scheduler      = new SAMOMIND_Scheduler();
				self::$instance->connection     = new SAMOMIND_Connection();
				self::$instance->sync           = new SAMOMIND_Sync();
				self::$instance->orders         = new SAMOMIND_Orders_Settings();
				self::$instance->catalog        = new SAMOMIND_Catalog();
				self::$instance->details        = new SAMOMIND_Details();
				self::$instance->cart           = new SAMOMIND_Cart();
				self::$instance->sales          = new SAMOMIND_Sales();
				self::$instance->plugin_connect = new SAMOMIND_Plugin_Connect();

				// Fire the plugin logic.
				new SAMOMIND_Run();

				/**
				 * Fire a custom action to allow dependencies
				 * after the successful plugin setup
				 */
				do_action( 'SAMOMIND/plugin_loaded' );
			}

			return self::$instance;
		}

		/**
		 * Include required files.
		 *
		 * @access  private
		 * @since   0.1.0
		 * @return  void
		 */
		private function includes() {
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-helpers.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-settings.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-log.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-client.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/builders/interface-samomind-builder-adapter.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/builders/class-samomind-builder-base.php';
			foreach ( array( 'core', 'elementor', 'beaver', 'bricks', 'oxygen', 'divi', 'wpbakery', 'avada' ) as $samomind_builder ) {
				require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/builders/class-samomind-builder-' . $samomind_builder . '.php';
			}
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-builders.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-content.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-embed.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-booking.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-scheduler.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-connection.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-sync.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-plugin-connect.php';
			foreach ( array( 'settings', 'state', 'auth', 'store', 'lookup', 'mail', 'rest' ) as $samomind_orders_part ) {
				require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-orders-' . $samomind_orders_part . '.php';
			}
			foreach ( array( '', '-tiers', '-product', '-rest' ) as $samomind_catalog_part ) {
				require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-catalog' . $samomind_catalog_part . '.php';
			}
			foreach ( array( '-rules', '-discovery', '', '-admin' ) as $samomind_details_part ) {
				require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-details' . $samomind_details_part . '.php';
			}
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-cart.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-sales.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-admin.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-cli.php';
			require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/class-samomind-run.php';
		}

		/**
		 * Activation: create the options with autoload off and schedule the
		 * hourly tick.
		 *
		 * @access  public
		 * @since   0.1.0
		 * @return  void
		 */
		public function activate() {
			// add_option() leaves existing values alone.
			add_option( 'samomind_api_base_url', SAMOMIND_Helpers::DEFAULT_API_BASE_URL, '', false );
			add_option( 'samomind_key_id', '', '', false );
			add_option( 'samomind_api_secret', '', '', false );
			add_option( 'samomind_widget_enabled', '0', '', true );
			add_option( 'samomind_site_key', '', '', true );
			$this->content->save_default_post_types();
			$this->scheduler->ensure_hourly();
			SAMOMIND_Orders_State::maybe_install();
		}

		/**
		 * Deactivation: clear scheduled work and the lock. Nothing is sent;
		 * the source id and settings stay, so reactivating resumes without a
		 * full sync (Felix, 2026-11-03).
		 *
		 * @access  public
		 * @since   0.1.0
		 * @return  void
		 */
		public function deactivate() {
			$this->scheduler->clear_all();
			delete_option( SAMOMIND_Sync::LOCK_OPTION );
		}
	}

endif; // End if class_exists check.
