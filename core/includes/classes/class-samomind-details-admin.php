<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Details_Admin
 *
 * The Samomind > Details screen, its preview, the box on the edit screen, the
 * first run notice and the Status card of plugin 0.5.0. Built only from
 * WordPress's own admin parts: a submenu page, nav tabs, the Settings API,
 * list tables, notices, the details element and a meta box.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Details_Admin
 * @since       0.5.0
 */
class SAMOMIND_Details_Admin {

	/**
	 * Page slug.
	 *
	 * @var string
	 */
	const PAGE = 'samomind-details';

	/**
	 * Settings group.
	 *
	 * @var string
	 */
	const GROUP = 'samomind_details_group';

	/**
	 * Id of the first run notice in the dismissed notices user meta.
	 *
	 * @var string
	 */
	const NOTICE_INTRO = 'details_intro';

	/**
	 * Register the hooks.
	 *
	 * @return  void
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_notices', array( $this, 'render_intro_notice' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_post_samomind_details_check', array( $this, 'handle_check' ) );
		add_action( 'admin_post_samomind_details_dismiss', array( $this, 'handle_dismiss' ) );
		add_action( 'update_option_' . SAMOMIND_Details::OPTION, array( $this, 'on_saved' ), 10, 2 );
		add_action( 'add_option_' . SAMOMIND_Details::OPTION, array( $this, 'on_added' ), 10, 2 );
	}

	/**
	 * ######################
	 * ###
	 * #### MENU, SETTINGS, ACTIONS
	 * ###
	 * ######################
	 */

	/**
	 * The Details submenu, after Settings, with a count of fields that wait
	 * for a choice.
	 *
	 * @return  void
	 */
	public function register_menu() {
		$title   = esc_html__( 'Details', 'samomind-ai-assistant' );
		$waiting = SAMOMIND()->details->waiting_count();
		if ( $waiting > 0 ) {
			$title .= sprintf( ' <span class="awaiting-mod">%s</span>', esc_html( number_format_i18n( $waiting ) ) );
		}
		add_submenu_page(
			SAMOMIND_Admin::MENU_SLUG,
			__( 'Product and page details', 'samomind-ai-assistant' ),
			$title,
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the one setting with its strict sanitizer.
	 *
	 * @return  void
	 */
	public function register_settings() {
		register_setting(
			self::GROUP,
			SAMOMIND_Details::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * A save of the choices: send the items of that type again.
	 *
	 * @param   mixed $old  Old value.
	 * @param   mixed $value  New value.
	 * @return  void
	 */
	public function on_saved( $old, $value ) {
		unset( $old );
		$this->request_resend_for( $value );
	}

	/**
	 * The first save creates the option.
	 *
	 * @param   string $option  Option name.
	 * @param   mixed  $value   Value.
	 * @return  void
	 */
	public function on_added( $option, $value ) {
		unset( $option );
		$this->request_resend_for( $value );
	}

	/**
	 * A save sends the items of the type that was saved again.
	 *
	 * @param   mixed $value  The saved option.
	 * @return  void
	 */
	private function request_resend_for( $value ) {
		$type = is_array( $value ) && isset( $value['last_type'] ) ? (string) $value['last_type'] : '';
		SAMOMIND()->details->request_resend( $type );
		SAMOMIND()->scheduler->schedule_worker( 0 );
		SAMOMIND()->sync->maybe_resend_details();
	}

	/**
	 * Check what the owner posted against what was found, and keep only that.
	 * Every name must be one discovery found; every "use" one of the allowed
	 * words. Types that were not on the page keep what they had.
	 *
	 * @param   mixed $input  What was posted.
	 * @return  array
	 */
	public function sanitize( $input ) {
		$details = SAMOMIND()->details;
		$stored  = get_option( SAMOMIND_Details::OPTION, array() );
		$stored  = is_array( $stored ) ? $stored : array();
		$input   = is_array( $input ) ? $input : array();
		$found   = $details->discovery->get();
		$type    = isset( $input['type'] ) ? sanitize_key( $input['type'] ) : '';
		$result  = array(
			'brand'     => isset( $stored['brand'] ) ? (string) $stored['brand'] : 'auto',
			'tables'    => ! isset( $stored['tables'] ) || ! empty( $stored['tables'] ) ? 1 : 0,
			'types'     => isset( $stored['types'] ) && is_array( $stored['types'] ) ? $stored['types'] : array(),
			'tabs'      => isset( $stored['tabs'] ) && is_array( $stored['tabs'] ) ? $stored['tabs'] : array(),
			'saved'     => time(),
			'last_type' => '',
		);
		if ( '' === $type || ! isset( $found['types'][ $type ] ) ) {
			return $result;
		}
		$result['last_type'] = $type;
		$info                = $found['types'][ $type ];

		foreach ( isset( $info['lists'] ) ? array_keys( (array) $info['lists'] ) : array() as $taxonomy ) {
			if ( ! isset( $input['types'][ $type ]['lists'][ $taxonomy ]['seen'] ) ) {
				continue;
			}
			$row = $input['types'][ $type ]['lists'][ $taxonomy ];
			$result['types'][ $type ]['lists'][ $taxonomy ] = array(
				'send' => ! empty( $row['send'] ) ? 1 : 0,
				'use'  => isset( $row['use'] ) && in_array( $row['use'], array( 'filter', 'text' ), true ) ? $row['use'] : 'filter',
			);
		}
		foreach ( isset( $info['fields'] ) ? (array) $info['fields'] : array() as $key => $entry ) {
			if ( ! isset( $input['types'][ $type ]['fields'][ $key ]['seen'] ) || ! in_array( $entry['bucket'], array( 'known', 'choice' ), true ) ) {
				continue;
			}
			$row                                        = $input['types'][ $type ]['fields'][ $key ];
			$result['types'][ $type ]['fields'][ $key ] = array(
				'send' => ! empty( $row['send'] ) ? 1 : 0,
				'use'  => isset( $row['use'] ) && in_array( $row['use'], array( 'filter', 'text' ), true ) ? $row['use'] : 'filter',
			);
		}

		if ( 'product' === $type ) {
			if ( isset( $input['brand_seen'] ) && isset( $input['brand'] ) ) {
				$brand = sanitize_text_field( (string) $input['brand'] );
				if ( 'auto' === $brand || 'none' === $brand || isset( $found['brand'][ $brand ] ) ) {
					$result['brand'] = $brand;
				}
			}
			foreach ( isset( $found['tabs'] ) ? array_keys( (array) $found['tabs'] ) : array() as $id ) {
				if ( isset( $input['tabs'][ $id ]['seen'] ) && ! in_array( $id, SAMOMIND_Details::SKIPPED_TABS, true ) ) {
					$result['tabs'][ $id ] = ! empty( $input['tabs'][ $id ]['send'] ) ? 1 : 0;
				}
			}
			if ( isset( $input['tables_seen'] ) ) {
				$result['tables'] = ! empty( $input['tables'] ) ? 1 : 0;
			}
		}
		return $result;
	}

	/**
	 * Check again: look through the shop now.
	 *
	 * @return  void
	 */
	public function handle_check() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'samomind-ai-assistant' ) );
		}
		check_admin_referer( 'samomind_details_check' );
		SAMOMIND()->details->clear_problems();
		SAMOMIND()->details->discovery->refresh();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce was checked above.
		$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::PAGE,
					'type'    => $type,
					'checked' => 1,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Dismiss the first run notice for this user.
	 *
	 * @return  void
	 */
	public function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'samomind-ai-assistant' ) );
		}
		check_admin_referer( 'samomind_details_dismiss' );
		$user_id   = get_current_user_id();
		$dismissed = get_user_meta( $user_id, SAMOMIND_Admin::DISMISSED_NOTICES_META, true );
		$dismissed = is_array( $dismissed ) ? $dismissed : array();
		if ( ! in_array( self::NOTICE_INTRO, $dismissed, true ) ) {
			$dismissed[] = self::NOTICE_INTRO;
			update_user_meta( $user_id, SAMOMIND_Admin::DISMISSED_NOTICES_META, $dismissed );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * ######################
	 * ###
	 * #### THE FIRST RUN NOTICE
	 * ###
	 * ######################
	 */

	/**
	 * Tell the owner once that details exist. Shown on this plugin's screens
	 * and on the Plugins screen, until it is dismissed.
	 *
	 * @return  void
	 */
	public function render_intro_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! current_user_can( 'manage_options' ) || ! $screen || ( 'plugins' !== $screen->id && false === strpos( $screen->id, 'samomind' ) ) ) {
			return;
		}
		$dismissed = get_user_meta( get_current_user_id(), SAMOMIND_Admin::DISMISSED_NOTICES_META, true );
		if ( is_array( $dismissed ) && in_array( self::NOTICE_INTRO, $dismissed, true ) ) {
			return;
		}
		$found = SAMOMIND()->details->discovery->get();
		if ( empty( $found ) ) {
			return;
		}
		$summary = $this->summary( $found );
		$message = sprintf(
			/* translators: 1: number of products with a brand, 2: number of products with a spec table, 3: text about fields that wait */
			__( 'Samomind can now use your product lists, fields and spec tables. We found brands on %1$s and spec tables on %2$s.%3$s', 'samomind-ai-assistant' ),
			sprintf( /* translators: %s: number */ _n( '%s product', '%s products', $summary['brands'], 'samomind-ai-assistant' ), number_format_i18n( $summary['brands'] ) ),
			sprintf( /* translators: %s: number */ _n( '%s product', '%s products', $summary['tables'], 'samomind-ai-assistant' ), number_format_i18n( $summary['tables'] ) ),
			$summary['waiting'] > 0 ? ' ' . sprintf(
				/* translators: %s: number of fields */
				_n( '%s field waits for your choice.', '%s fields wait for your choice.', $summary['waiting'], 'samomind-ai-assistant' ),
				number_format_i18n( $summary['waiting'] )
			) : ''
		);
		printf(
			'<div class="notice notice-info"><p>%1$s <a class="button button-primary" href="%2$s">%3$s</a> <a class="button-link" href="%4$s">%5$s</a></p></div>',
			esc_html( $message ),
			esc_url( $this->page_url() ),
			esc_html__( 'Review details', 'samomind-ai-assistant' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=samomind_details_dismiss' ), 'samomind_details_dismiss' ) ),
			esc_html__( 'Dismiss', 'samomind-ai-assistant' )
		);
	}

	/**
	 * Numbers for the notice and the Status card.
	 *
	 * @param   array $found  What discovery found.
	 * @return  array  brands, tables, waiting, source.
	 */
	private function summary( array $found ) {
		$brand  = $this->brand_site( $found );
		$tables = 0;
		if ( isset( $found['types']['product']['tables'] ) ) {
			$tables = (int) $found['types']['product']['tables'];
		}
		return array(
			'brands'  => null === $brand ? 0 : (int) $brand['count'],
			'tables'  => $tables,
			'waiting' => SAMOMIND()->details->waiting_count(),
			'source'  => $brand,
		);
	}

	/**
	 * The brand list that is used for the whole shop, as the owner set it or
	 * as the automatic choice finds it.
	 *
	 * @param   array $found  What discovery found.
	 * @return  array|null  name, label, count, examples; null when there is none.
	 */
	private function brand_site( array $found ) {
		$choice = SAMOMIND()->details->settings()['brand'];
		if ( 'none' === $choice || empty( $found['brand'] ) ) {
			return null;
		}
		$name = ( 'auto' !== $choice && isset( $found['brand'][ $choice ] ) ) ? $choice : (string) key( $found['brand'] );
		return array_merge( array( 'name' => $name ), $found['brand'][ $name ] );
	}

	/**
	 * The page's address.
	 *
	 * @param   array $args  Extra query arguments.
	 * @return  string
	 */
	private function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * ######################
	 * ###
	 * #### THE DETAILS PAGE
	 * ###
	 * ######################
	 */

	/**
	 * The post types that are synced.
	 *
	 * @return  string[]
	 */
	private function types() {
		return array_values( array_filter( SAMOMIND()->content->get_post_types(), 'post_type_exists' ) );
	}

	/**
	 * Show the page: the details of one type, or its preview.
	 *
	 * @return  void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		require_once SAMOMIND_PLUGIN_DIR . 'core/includes/classes/tables/class-samomind-details-table.php';

		$found = SAMOMIND()->details->discovery->ensure();
		$types = $this->types();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a tab only changes what is shown.
		$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		if ( ! in_array( $type, $types, true ) ) {
			$type = in_array( 'product', $types, true ) ? 'product' : ( empty( $types ) ? '' : $types[0] );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the preview only reads.
		$preview = isset( $_GET['view'] ) && 'preview' === $_GET['view'];
		?>
		<div class="wrap samomind-admin-wrap">
			<h1><?php esc_html_e( 'Product and page details', 'samomind-ai-assistant' ); ?></h1>
			<hr class="wp-header-end">
			<?php
			settings_errors();
			if ( '' === $type || ! isset( $found['types'][ $type ] ) ) {
				echo '<div class="notice notice-info inline"><p>' . esc_html__( 'No content is synced yet. Choose it under Samomind > Settings > What is synced.', 'samomind-ai-assistant' ) . '</p></div></div>';
				return;
			}
			if ( $preview ) {
				$this->render_preview( $type );
			} else {
				$this->render_tabs( $types, $type, $found );
				$this->render_main( $type, $found );
			}
			?>
		</div>
		<?php
	}

	/**
	 * The nav tabs, one per synced type, each with its count.
	 *
	 * @param   string[] $types  Synced post types.
	 * @param   string   $type   Current type.
	 * @param   array    $found  What discovery found.
	 * @return  void
	 */
	private function render_tabs( array $types, $type, array $found ) {
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Content types', 'samomind-ai-assistant' ) . '">';
		foreach ( $types as $name ) {
			if ( ! isset( $found['types'][ $name ] ) ) {
				continue;
			}
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( $this->page_url( array( 'type' => $name ) ) ),
				$name === $type ? ' nav-tab-active' : '',
				$name === $type ? ' aria-current="page"' : '',
				esc_html( sprintf( '%1$s (%2$s)', $found['types'][ $name ]['label'], number_format_i18n( $found['types'][ $name ]['count'] ) ) )
			);
		}
		echo '</nav>';
	}

	/**
	 * The info line, the intro and the form for one type.
	 *
	 * @param   string $type   Post type.
	 * @param   array  $found  What discovery found.
	 * @return  void
	 */
	private function render_main( $type, array $found ) {
		$details  = SAMOMIND()->details;
		$settings = $details->settings();
		$product  = 'product' === $type;
		$info     = $found['types'][ $type ];
		$waiting  = $details->waiting_count( $type );
		$noun     = $product ? __( 'products', 'samomind-ai-assistant' ) : strtolower( $info['label'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only a confirmation message.
		if ( isset( $_GET['checked'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Checked again. The lists below are up to date.', 'samomind-ai-assistant' ) . '</p></div>';
		}
		$this->render_info_line( $type, $found, $waiting );
		if ( ! $details->is_accepted() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Samomind is not using these details for this site yet. Your choices are saved and sent when it starts.', 'samomind-ai-assistant' ) . '</p></div>';
		}

		echo '<p>';
		if ( $product ) {
			esc_html_e( 'Choose what the assistant may use about each item, besides its text. Lists and fields you turn on can become filters, so customers can ask for "batteries under 100,000". Nothing private is ever sent.', 'samomind-ai-assistant' );
		} else {
			esc_html_e( 'Choose what the assistant may use about each item, besides its text. Nothing private is ever sent.', 'samomind-ai-assistant' );
			echo '</p><p>';
			esc_html_e( 'On posts and pages, details help the assistant answer questions. Filters are for products only, so there is no "Use as" column here.', 'samomind-ai-assistant' );
		}
		echo '</p>';
		?>
		<form method="post" action="options.php">
			<?php settings_fields( self::GROUP ); ?>
			<input type="hidden" name="<?php echo esc_attr( SAMOMIND_Details::OPTION ); ?>[type]" value="<?php echo esc_attr( $type ); ?>">
			<?php
			if ( $product ) {
				$this->render_brand_card( $found, $settings );
			}
			$this->render_lists_card( $type, $info, $found, $settings );
			$this->render_fields_card( $type, $info, $settings );
			if ( $product ) {
				$this->render_tabs_card( $found, $settings );
				$this->render_tables_card( $info, $settings );
			}
			$preview_url = $this->page_url(
				array(
					'view' => 'preview',
					'type' => $type,
				)
			);
			$link_text   = $product ? __( 'Preview what we send for one product', 'samomind-ai-assistant' ) : __( 'Preview what we send for one item', 'samomind-ai-assistant' );
			// WordPress's own submit row: the same gap above it as on core settings screens.
			echo '<p class="submit">';
			submit_button( __( 'Save changes', 'samomind-ai-assistant' ), 'primary', 'submit', false );
			printf( ' <a class="button-link" href="%1$s">%2$s</a>', esc_url( $preview_url ), esc_html( $link_text ) );
			echo '</p>';
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: the type, for example products */
						__( 'Saving sends your %s again in the background.', 'samomind-ai-assistant' ),
						$noun
					)
				)
			);
			?>
		</form>
		<?php
	}

	/**
	 * The info line: how many fields wait and when the shop was last checked.
	 *
	 * @param   string $type     Post type.
	 * @param   array  $found    What discovery found.
	 * @param   int    $waiting  Fields that wait.
	 * @return  void
	 */
	private function render_info_line( $type, array $found, $waiting ) {
		$ago = human_time_diff( (int) $found['at'], time() );
		echo '<div class="notice notice-info inline"><p>';
		if ( $waiting > 0 ) {
			echo esc_html(
				sprintf(
					/* translators: %s: number of fields */
					_n( '%s field waits for your choice.', '%s fields wait for your choice.', $waiting, 'samomind-ai-assistant' ),
					number_format_i18n( $waiting )
				)
			) . ' ' . esc_html__( 'Everything else below is set.', 'samomind-ai-assistant' ) . ' <a href="#samomind-details-fields">' . esc_html__( 'Review the fields.', 'samomind-ai-assistant' ) . '</a> ';
		} else {
			echo esc_html__( 'Everything is set.', 'samomind-ai-assistant' ) . ' ';
		}
		echo esc_html(
			sprintf(
				/* translators: %s: how long ago, for example 10 minutes */
				__( 'Last checked %s ago.', 'samomind-ai-assistant' ),
				$ago
			)
		);
		printf(
			' <a href="%1$s">%2$s</a></p></div>',
			esc_url( wp_nonce_url( add_query_arg( 'type', $type, admin_url( 'admin-post.php?action=samomind_details_check' ) ), 'samomind_details_check' ) ),
			esc_html__( 'Check again', 'samomind-ai-assistant' )
		);
	}

	/**
	 * Card: where the brand comes from.
	 *
	 * @param   array $found     What discovery found.
	 * @param   array $settings  Output of settings().
	 * @return  void
	 */
	private function render_brand_card( array $found, array $settings ) {
		$name   = SAMOMIND_Details::OPTION;
		$shown  = null;
		$choice = $settings['brand'];
		if ( 'none' !== $choice ) {
			$shown = ( 'auto' !== $choice && isset( $found['brand'][ $choice ] ) ) ? array_merge( array( 'name' => $choice ), $found['brand'][ $choice ] ) : $this->first_brand( $found );
		}
		?>
		<div class="samomind-card">
			<h2><?php esc_html_e( 'Brand', 'samomind-ai-assistant' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Customers often ask by brand. Tell us where your brands are kept.', 'samomind-ai-assistant' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="samomind-brand"><?php esc_html_e( 'Brand comes from', 'samomind-ai-assistant' ); ?></label></th>
					<td>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>[brand_seen]" value="1">
						<select id="samomind-brand" name="<?php echo esc_attr( $name ); ?>[brand]">
							<?php
							$first = $this->first_brand( $found );
							printf(
								'<option value="auto"%1$s>%2$s</option>',
								selected( $choice, 'auto', false ),
								esc_html(
									null === $first ? __( 'Automatic: no brand list found', 'samomind-ai-assistant' ) : sprintf(
										/* translators: 1: list name, 2: taxonomy name */
										__( 'Automatic: %1$s (%2$s)', 'samomind-ai-assistant' ),
										$first['label'],
										$first['name']
									)
								)
							);
							foreach ( $found['brand'] as $taxonomy => $source ) {
								printf(
									'<option value="%1$s"%2$s>%3$s</option>',
									esc_attr( $taxonomy ),
									selected( $choice, $taxonomy, false ),
									esc_html( sprintf( '%1$s (%2$s)', $source['label'], $taxonomy ) )
								);
							}
							printf(
								'<option value="none"%1$s>%2$s</option>',
								selected( $choice, 'none', false ),
								esc_html__( 'Do not send a brand', 'samomind-ai-assistant' )
							);
							?>
						</select>
						<?php if ( null !== $shown ) : ?>
							<p class="description">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: products with a brand, 2: all products, 3: example brand names */
										__( 'Found on %1$s of %2$s products, for example %3$s.', 'samomind-ai-assistant' ),
										number_format_i18n( (int) $shown['count'] ),
										number_format_i18n( (int) $found['types']['product']['count'] ),
										implode( ', ', $shown['examples'] )
									)
								);
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * The first brand list found, the one "Automatic" would use.
	 *
	 * @param   array $found  What discovery found.
	 * @return  array|null
	 */
	private function first_brand( array $found ) {
		if ( empty( $found['brand'] ) ) {
			return null;
		}
		$name = (string) key( $found['brand'] );
		return array_merge( array( 'name' => $name ), $found['brand'][ $name ] );
	}

	/**
	 * Card: the lists (taxonomies) of the type.
	 *
	 * @param   string $type      Post type.
	 * @param   array  $info      What discovery found for the type.
	 * @param   array  $found     What discovery found.
	 * @param   array  $settings  Output of settings().
	 * @return  void
	 */
	private function render_lists_card( $type, array $info, array $found, array $settings ) {
		$product = 'product' === $type;
		$name    = SAMOMIND_Details::OPTION . '[types][' . $type . '][lists]';
		$brand   = $product ? $this->brand_site( $found ) : null;
		$rows    = array();

		if ( $product ) {
			$rows[] = array(
				'cb'       => $this->always_box(),
				'list'     => '<strong>' . esc_html__( 'Product categories', 'samomind-ai-assistant' ) . '</strong><br><code>product_cat</code>',
				'products' => esc_html__( 'All', 'samomind-ai-assistant' ),
				'examples' => '',
				'use'      => esc_html__( 'Filter (always)', 'samomind-ai-assistant' ),
			);
		}
		foreach ( isset( $info['lists'] ) ? (array) $info['lists'] : array() as $taxonomy => $list ) {
			if ( in_array( $taxonomy, SAMOMIND_Details_Discovery::CATEGORY_TAXONOMIES, true ) ) {
				if ( ! $product ) {
					$rows[] = array(
						'cb'       => $this->always_box(),
						'list'     => '<strong>' . esc_html( $list['label'] ) . '</strong><br><code>' . esc_html( $taxonomy ) . '</code>',
						'products' => esc_html( number_format_i18n( (int) $list['count'] ) ),
						'examples' => esc_html( implode( ', ', $list['examples'] ) ),
					);
				}
				continue;
			}
			$label = '<strong>' . esc_html( $list['label'] ) . '</strong><br><code>' . esc_html( $taxonomy ) . '</code>';
			$count = esc_html( number_format_i18n( (int) $list['count'] ) );
			$ex    = esc_html( implode( ', ', $list['examples'] ) );
			if ( null !== $brand && $brand['name'] === $taxonomy ) {
				$rows[] = array(
					'cb'       => $this->always_box(),
					'list'     => $label,
					'products' => $count,
					'examples' => $ex,
					'use'      => esc_html__( 'Brand (see above)', 'samomind-ai-assistant' ),
				);
				continue;
			}
			if ( (int) $list['count'] < 1 ) {
				$rows[] = array(
					'cb'       => '',
					'list'     => $label,
					'products' => esc_html(
						$product ? __( 'No products use it yet', 'samomind-ai-assistant' ) : sprintf(
							/* translators: %s: the type, for example posts */
							__( 'No %s use it yet', 'samomind-ai-assistant' ),
							strtolower( $info['label'] )
						)
					),
					'examples' => '',
					'use'      => '',
					'class'    => 'samomind-off',
				);
				continue;
			}
			$choice = SAMOMIND()->details->list_choice( $type, $taxonomy, $settings );
			$key    = $name . '[' . $taxonomy . ']';
			$rows[] = array(
				'cb'       => '<input type="hidden" name="' . esc_attr( $key ) . '[seen]" value="1">' . $this->checkbox( $key . '[send]', $choice['send'], sprintf( /* translators: %s: list name */ __( 'Send %s', 'samomind-ai-assistant' ), $list['label'] ) ),
				'list'     => $label,
				'products' => $count,
				'examples' => $ex,
				'use'      => $product ? $this->use_select( $key . '[use]', $choice['use'], sprintf( /* translators: %s: list name */ __( 'Use %s as', 'samomind-ai-assistant' ), $list['label'] ) ) : '',
			);
		}

		$columns = array(
			'cb'       => __( 'Send', 'samomind-ai-assistant' ),
			'list'     => __( 'List', 'samomind-ai-assistant' ),
			'products' => $product ? __( 'Products', 'samomind-ai-assistant' ) : $info['label'],
			'examples' => __( 'Examples', 'samomind-ai-assistant' ),
		);
		if ( $product ) {
			$columns['use'] = __( 'Use as', 'samomind-ai-assistant' );
		}
		echo '<div class="samomind-card"><h2>';
		echo esc_html( $product ? __( 'Product lists', 'samomind-ai-assistant' ) : sprintf( /* translators: %s: type, for example Posts */ __( '%s lists', 'samomind-ai-assistant' ), $info['label'] ) );
		echo '</h2><p class="description">';
		echo esc_html( $product ? __( 'Categories, tags and the other lists your shop uses to group products. A list used as a filter lets customers narrow results by it.', 'samomind-ai-assistant' ) : __( 'Categories, tags and the other lists used to group this content.', 'samomind-ai-assistant' ) );
		echo '</p>';
		$this->table( $columns, $rows, 'list', __( 'No lists found.', 'samomind-ai-assistant' ) );
		echo '</div>';
	}

	/**
	 * Card: the custom fields of the type, with the never sent fold.
	 *
	 * @param   string $type      Post type.
	 * @param   array  $info      What discovery found for the type.
	 * @param   array  $settings  Output of settings().
	 * @return  void
	 */
	private function render_fields_card( $type, array $info, array $settings ) {
		$product = 'product' === $type;
		$name    = SAMOMIND_Details::OPTION . '[types][' . $type . '][fields]';
		$details = SAMOMIND()->details;
		$fields  = isset( $info['fields'] ) ? (array) $info['fields'] : array();
		$rows    = array();
		$never   = array();
		$sources = array(
			'Not identified' => __( 'Not identified', 'samomind-ai-assistant' ),
		);

		// The ones that wait for a choice first, then the rest.
		uasort(
			$fields,
			function ( $a, $b ) {
				$rank = array(
					'choice' => 0,
					'known'  => 1,
					'always' => 2,
					'never'  => 3,
				);
				return $rank[ $a['bucket'] ] - $rank[ $b['bucket'] ];
			}
		);
		foreach ( $fields as $key => $entry ) {
			if ( 'never' === $entry['bucket'] ) {
				$never[ $key ] = $entry;
				continue;
			}
			$choice  = $details->field_choice( $type, $key, $entry, $settings );
			$waiting = 'choice' === $entry['bucket'] && ! $choice['decided'];
			$label   = '<strong>' . esc_html( $entry['label'] ) . '</strong>' . ( $waiting ? ' <span class="samomind-badge">' . esc_html__( 'Your choice', 'samomind-ai-assistant' ) . '</span>' : '' ) . '<br><code>' . esc_html( $key ) . '</code>';
			$from    = esc_html( isset( $sources[ $entry['source'] ] ) ? $sources[ $entry['source'] ] : $entry['source'] );
			$ex      = esc_html( $entry['example'] );
			$count   = esc_html( number_format_i18n( (int) $entry['count'] ) );
			if ( 'always' === $entry['bucket'] ) {
				$rows[] = array(
					'cb'       => $this->always_box(),
					'field'    => $label,
					'from'     => $from,
					'example'  => $ex,
					'products' => $count,
					'use'      => $product ? esc_html__( 'Text only', 'samomind-ai-assistant' ) : '',
				);
				continue;
			}
			$row_key = $name . '[' . $key . ']';
			if ( 'code' === $entry['use'] ) {
				$use = esc_html__( 'Product code', 'samomind-ai-assistant' );
			} elseif ( $product ) {
				$use = $this->use_select( $row_key . '[use]', $choice['use'], sprintf( /* translators: %s: field name */ __( 'Use %s as', 'samomind-ai-assistant' ), $entry['label'] ) );
			} else {
				$use = '';
			}
			$rows[] = array(
				'cb'       => '<input type="hidden" name="' . esc_attr( $row_key ) . '[seen]" value="1">' . $this->checkbox( $row_key . '[send]', $choice['send'], sprintf( /* translators: %s: field name */ __( 'Send %s', 'samomind-ai-assistant' ), $entry['label'] ) ),
				'field'    => $label,
				'from'     => $from,
				'example'  => $ex,
				'products' => $count,
				'use'      => $use,
			);
		}

		$columns = array(
			'cb'       => __( 'Send', 'samomind-ai-assistant' ),
			'field'    => __( 'Field', 'samomind-ai-assistant' ),
			'from'     => __( 'From', 'samomind-ai-assistant' ),
			'example'  => __( 'Example', 'samomind-ai-assistant' ),
			'products' => $product ? __( 'Products', 'samomind-ai-assistant' ) : $info['label'],
		);
		if ( $product ) {
			$columns['use'] = __( 'Use as', 'samomind-ai-assistant' );
		}
		echo '<div class="samomind-card" id="samomind-details-fields"><h2>';
		echo esc_html( $product ? __( 'Product fields', 'samomind-ai-assistant' ) : sprintf( /* translators: %s: type, for example Posts */ __( '%s fields', 'samomind-ai-assistant' ), $info['label'] ) );
		echo '</h2><p class="description">';
		echo esc_html( $product ? __( 'Extra fields on your products, from WooCommerce and from field plugins such as ACF. Fields we could not identify stay off until you turn them on.', 'samomind-ai-assistant' ) : __( 'Extra fields on this content, from field plugins such as ACF. Fields we could not identify stay off until you turn them on.', 'samomind-ai-assistant' ) );
		echo '</p>';
		$this->table( $columns, $rows, 'field', __( 'No custom fields found.', 'samomind-ai-assistant' ) );
		if ( ! empty( $never ) ) {
			echo '<details class="samomind-advanced"><summary>';
			echo esc_html(
				sprintf(
					/* translators: %s: number of fields */
					_n( 'Never sent (%s field)', 'Never sent (%s fields)', count( $never ), 'samomind-ai-assistant' ),
					number_format_i18n( count( $never ) )
				)
			);
			echo '</summary><p class="description">' . esc_html__( 'These hold private business or customer data. They cannot be turned on.', 'samomind-ai-assistant' ) . '</p><ul>';
			foreach ( $never as $key => $entry ) {
				printf(
					'<li>%1$s <code>%2$s</code>: %3$s</li>',
					esc_html( $entry['label'] ),
					esc_html( $key ),
					esc_html( $entry['reason'] )
				);
			}
			echo '</ul></details>';
		}
		echo '</div>';
	}

	/**
	 * Card: the product page tabs.
	 *
	 * @param   array $found     What discovery found.
	 * @param   array $settings  Output of settings().
	 * @return  void
	 */
	private function render_tabs_card( array $found, array $settings ) {
		$rows = array();
		$tabs = isset( $found['tabs'] ) ? (array) $found['tabs'] : array();
		foreach ( $tabs as $id => $tab ) {
			$label = '<strong>' . esc_html( $tab['title'] ) . '</strong><br><code>' . esc_html( $id ) . '</code>';
			if ( 'description' === $id ) {
				$rows[] = array(
					'cb'       => $this->always_box(),
					'tab'      => $label,
					'by'       => esc_html( $tab['by'] ),
					'products' => esc_html__( 'All', 'samomind-ai-assistant' ),
				);
			} elseif ( 'reviews' === $id ) {
				$rows[] = array(
					'cb'       => '',
					'tab'      => $label,
					'by'       => esc_html( $tab['by'] ),
					'products' => esc_html__( 'Never sent: reviews hold customer names', 'samomind-ai-assistant' ),
					'class'    => 'samomind-off',
				);
			} elseif ( 'additional_information' === $id ) {
				$rows[] = array(
					'cb'       => '',
					'tab'      => $label,
					'by'       => esc_html( $tab['by'] ),
					'products' => esc_html__( 'Not needed: sent as attributes, weight and dimensions', 'samomind-ai-assistant' ),
					'class'    => 'samomind-off',
				);
			} else {
				$key    = SAMOMIND_Details::OPTION . '[tabs][' . $id . ']';
				$rows[] = array(
					'cb'       => '<input type="hidden" name="' . esc_attr( $key ) . '[seen]" value="1">' . $this->checkbox( $key . '[send]', SAMOMIND()->details->tab_choice( $id, $settings ), sprintf( /* translators: %s: tab title */ __( 'Send the %s tab', 'samomind-ai-assistant' ), $tab['title'] ) ),
					'tab'      => $label,
					'by'       => esc_html( $tab['by'] ),
					'products' => esc_html(
						sprintf(
							/* translators: 1: products that show the tab, 2: products checked */
							__( '%1$s of %2$s checked', 'samomind-ai-assistant' ),
							number_format_i18n( (int) $tab['seen'] ),
							number_format_i18n( (int) $tab['sampled'] )
						)
					),
				);
			}
		}
		$columns = array(
			'cb'       => __( 'Send', 'samomind-ai-assistant' ),
			'tab'      => __( 'Tab', 'samomind-ai-assistant' ),
			'by'       => __( 'Added by', 'samomind-ai-assistant' ),
			'products' => __( 'Products', 'samomind-ai-assistant' ),
		);
		echo '<div class="samomind-card"><h2>' . esc_html__( 'Product page tabs', 'samomind-ai-assistant' ) . '</h2><p class="description">';
		esc_html_e( 'The text in each tab a customer sees on a product page. We read them as a visitor who is not signed in.', 'samomind-ai-assistant' );
		echo '</p>';
		$this->table( $columns, $rows, 'tab', __( 'No product page tabs found.', 'samomind-ai-assistant' ) );
		echo '</div>';
	}

	/**
	 * Card: specification tables.
	 *
	 * @param   array $info      What discovery found for products.
	 * @param   array $settings  Output of settings().
	 * @return  void
	 */
	private function render_tables_card( array $info, array $settings ) {
		$name = SAMOMIND_Details::OPTION;
		?>
		<div class="samomind-card">
			<h2><?php esc_html_e( 'Specification tables', 'samomind-ai-assistant' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Read spec tables', 'samomind-ai-assistant' ); ?></th>
					<td>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>[tables_seen]" value="1">
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[tables]" value="1" <?php checked( $settings['tables'] ); ?>>
							<?php esc_html_e( 'Turn two-column tables in descriptions into details', 'samomind-ai-assistant' ); ?>
						</label>
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: products with a table, 2: all products */
									__( 'Found in %1$s of %2$s products.', 'samomind-ai-assistant' ),
									number_format_i18n( (int) $info['tables'] ),
									number_format_i18n( (int) $info['count'] )
								)
							) . ' ';
							esc_html_e( 'Example: "Nominal Energy | 16 kWh" becomes Nominal Energy: 16 kWh, which customers can filter by.', 'samomind-ai-assistant' );
							?>
						</p>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Draw one table with WordPress's list table.
	 *
	 * @param   array  $columns  Column key to heading.
	 * @param   array  $rows     Rows of escaped cell html.
	 * @param   string $primary  Primary column key.
	 * @param   string $empty_text  Text for no rows.
	 * @return  void
	 */
	private function table( array $columns, array $rows, $primary, $empty_text ) {
		$table = new SAMOMIND_Details_Table( $columns, $rows, $primary, $empty_text );
		$table->prepare_items();
		$table->display();
	}

	/**
	 * A checkbox with its own label for screen readers.
	 *
	 * @param   string $name     Field name.
	 * @param   bool   $checked  Whether it is ticked.
	 * @param   string $label    Accessible label.
	 * @return  string  Escaped html.
	 */
	private function checkbox( $name, $checked, $label ) {
		return sprintf(
			'<input type="checkbox" name="%1$s" value="1"%2$s aria-label="%3$s">',
			esc_attr( $name ),
			$checked ? ' checked="checked"' : '',
			esc_attr( $label )
		);
	}

	/**
	 * A ticked box that cannot be changed, for what is always sent.
	 *
	 * @return  string  Escaped html.
	 */
	private function always_box() {
		return '<input type="checkbox" checked="checked" disabled="disabled" aria-label="' . esc_attr__( 'Always sent', 'samomind-ai-assistant' ) . '">';
	}

	/**
	 * The "Use as" select.
	 *
	 * @param   string $name     Field name.
	 * @param   string $current  filter or text.
	 * @param   string $label    Accessible label.
	 * @return  string  Escaped html.
	 */
	private function use_select( $name, $current, $label ) {
		return sprintf(
			'<select name="%1$s" aria-label="%2$s"><option value="filter"%3$s>%4$s</option><option value="text"%5$s>%6$s</option></select>',
			esc_attr( $name ),
			esc_attr( $label ),
			'filter' === $current ? ' selected="selected"' : '',
			esc_html__( 'Filter', 'samomind-ai-assistant' ),
			'text' === $current ? ' selected="selected"' : '',
			esc_html__( 'Text only', 'samomind-ai-assistant' )
		);
	}

	/**
	 * ######################
	 * ###
	 * #### THE PREVIEW
	 * ###
	 * ######################
	 */

	/**
	 * What would be sent for one item, built the way the push builds it.
	 *
	 * @param   WP_Post $post  The item.
	 * @return  array  rows (name, value, from) and the built details and tabs.
	 */
	private function preview_for( $post ) {
		$build = function () use ( $post ) {
			$html = '';
			if ( 'product' === $post->post_type ) {
				$data = SAMOMIND()->content->collect( $post );
				$html = isset( $data['content_html'] ) ? (string) $data['content_html'] : '';
			}
			$built = SAMOMIND()->details->build( $post, $html );
			if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $post->ID );
				$brand   = $product ? SAMOMIND()->details->brand_for( $product ) : null;
				if ( null !== $brand ) {
					$taxonomy = SAMOMIND()->details->brand_taxonomy( $product );
					$object   = null !== $taxonomy ? get_taxonomy( $taxonomy ) : null;
					array_unshift(
						$built['rows'],
						array(
							__( 'Brand', 'samomind-ai-assistant' ),
							$brand,
							$object && isset( $object->labels->name ) ? sprintf( /* translators: %s: name of a list, for example Capacities */ __( '%s list', 'samomind-ai-assistant' ), $object->labels->name ) : __( 'Brand list', 'samomind-ai-assistant' ),
						)
					);
				}
			}
			return $built;
		};
		return function_exists( 'wc_get_base_location' ) && 'product' === $post->post_type ? SAMOMIND_Catalog::as_guest( $build ) : call_user_func( $build );
	}

	/**
	 * The fields of an item that are not sent, with the reason.
	 *
	 * @param   WP_Post $post  The item.
	 * @return  array[]  Each: label, text.
	 */
	private function not_sent_for( $post ) {
		$found    = SAMOMIND()->details->discovery->get();
		$settings = SAMOMIND()->details->settings();
		$out      = array();
		$fields   = isset( $found['types'][ $post->post_type ]['fields'] ) ? (array) $found['types'][ $post->post_type ]['fields'] : array();
		foreach ( $fields as $key => $entry ) {
			if ( 'std:weight' === $key || 'std:dimensions' === $key || 'always' === $entry['bucket'] ) {
				continue;
			}
			$has = metadata_exists( 'post', $post->ID, $key );
			if ( ! $has ) {
				continue;
			}
			if ( 'never' === $entry['bucket'] ) {
				$out[] = array( $entry['label'], $entry['reason'], 'never', $key );
				continue;
			}
			$choice = SAMOMIND()->details->field_choice( $post->post_type, $key, $entry, $settings );
			if ( ! $choice['send'] ) {
				$out[] = array( $entry['label'], __( 'Turn it on under Product fields', 'samomind-ai-assistant' ), 'choice' === $entry['bucket'] && ! $choice['decided'] ? 'waiting' : 'off', $key );
			}
		}
		return $out;
	}

	/**
	 * The preview view of the page.
	 *
	 * @param   string $type  Post type.
	 * @return  void
	 */
	private function render_preview( $type ) {
		$product = 'product' === $type;
		$posts   = get_posts(
			array(
				'post_type'      => $type,
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the preview only reads.
		$wanted = isset( $_GET['item_id'] ) && '' !== $_GET['item_id'] ? absint( wp_unslash( $_GET['item_id'] ) ) : ( isset( $_GET['item'] ) ? absint( wp_unslash( $_GET['item'] ) ) : 0 );
		// phpcs:enable
		$post = $wanted ? get_post( $wanted ) : ( empty( $posts ) ? null : $posts[0] );
		if ( $post && ( $post->post_type !== $type || 'publish' !== $post->post_status ) ) {
			$post = null;
		}
		$noun = $product ? __( 'product', 'samomind-ai-assistant' ) : __( 'item', 'samomind-ai-assistant' );
		?>
		<p class="description">
			<a href="<?php echo esc_url( $this->page_url( array( 'type' => $type ) ) ); ?>"><?php esc_html_e( 'Product and page details', 'samomind-ai-assistant' ); ?></a>
			&rsaquo; <?php esc_html_e( 'Preview', 'samomind-ai-assistant' ); ?>
		</p>
		<h2><?php echo esc_html( sprintf( /* translators: %s: product or item */ __( 'What we send for one %s', 'samomind-ai-assistant' ), $noun ) ); ?></h2>
		<form method="get" class="samomind-preview-form" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
			<input type="hidden" name="view" value="preview">
			<input type="hidden" name="type" value="<?php echo esc_attr( $type ); ?>">
			<label for="samomind-preview-item"><?php echo esc_html( ucfirst( $noun ) ); ?></label>
			<select id="samomind-preview-item" name="item">
				<?php foreach ( $posts as $candidate ) : ?>
					<option value="<?php echo esc_attr( $candidate->ID ); ?>" <?php selected( $post ? $post->ID : 0, $candidate->ID ); ?>><?php echo esc_html( wp_strip_all_tags( get_the_title( $candidate ) ) . ' (#' . $candidate->ID . ')' ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="samomind-preview-id"><?php esc_html_e( 'or id', 'samomind-ai-assistant' ); ?></label>
			<input type="number" min="1" id="samomind-preview-id" name="item_id" value="" class="small-text">
			<?php submit_button( __( 'Show', 'samomind-ai-assistant' ), 'secondary', '', false ); ?>
			<span class="description"><?php echo esc_html( sprintf( /* translators: %s: product or item */ __( 'Or open any %s and use the Samomind box on its edit screen.', 'samomind-ai-assistant' ), $noun ) ); ?></span>
		</form>
		<?php
		if ( ! $post ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Nothing to show. Only published items are sent.', 'samomind-ai-assistant' ) . '</p></div>';
			return;
		}
		$built = $this->preview_for( $post );
		$rows  = array();
		foreach ( $built['rows'] as $row ) {
			$rows[] = array(
				'detail' => '<strong>' . esc_html( $row[0] ) . '</strong>',
				'value'  => esc_html( $row[1] ),
				'from'   => esc_html( $row[2] ),
			);
		}
		echo '<div class="samomind-card"><h2>' . esc_html__( 'Sent to Samomind', 'samomind-ai-assistant' ) . '</h2><p class="description">' . esc_html__( 'Built as a visitor who is not signed in sees it.', 'samomind-ai-assistant' ) . '</p>';
		$this->table(
			array(
				'detail' => __( 'Detail', 'samomind-ai-assistant' ),
				'value'  => __( 'Value', 'samomind-ai-assistant' ),
				'from'   => __( 'From', 'samomind-ai-assistant' ),
			),
			$rows,
			'detail',
			__( 'Nothing besides the text is sent for this item.', 'samomind-ai-assistant' )
		);
		if ( $product ) {
			echo '<p class="description">' . esc_html__( 'Price, sale price, stock status, photo and options are sent as before.', 'samomind-ai-assistant' ) . '</p>';
		}
		echo '</div>';

		$not_sent = array();
		foreach ( $this->not_sent_for( $post ) as $row ) {
			$not_sent[] = array(
				'detail' => '<strong>' . esc_html( $row[0] ) . '</strong><br><code>' . esc_html( $row[3] ) . '</code>',
				'reason' => esc_html( $row[1] ),
			);
		}
		echo '<div class="samomind-card"><h2>' . esc_html( sprintf( /* translators: %s: product or item */ __( 'Not sent for this %s', 'samomind-ai-assistant' ), $noun ) ) . '</h2>';
		$this->table(
			array(
				'detail' => __( 'Field', 'samomind-ai-assistant' ),
				'reason' => __( 'Why', 'samomind-ai-assistant' ),
			),
			$not_sent,
			'detail',
			__( 'Nothing is held back for this item.', 'samomind-ai-assistant' )
		);
		echo '</div><p><a href="' . esc_url( $this->page_url( array( 'type' => $type ) ) ) . '">' . esc_html__( 'Back to details', 'samomind-ai-assistant' ) . '</a>';
		$edit = get_edit_post_link( $post->ID );
		if ( $edit ) {
			echo ' | <a href="' . esc_url( $edit ) . '">' . esc_html( sprintf( /* translators: %s: product or item */ __( 'Edit this %s', 'samomind-ai-assistant' ), $noun ) ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * ######################
	 * ###
	 * #### THE BOX ON THE EDIT SCREEN
	 * ###
	 * ######################
	 */

	/**
	 * Add the "Samomind" box to the edit screen of every synced type.
	 *
	 * @return  void
	 */
	public function add_meta_box() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		foreach ( $this->types() as $type ) {
			add_meta_box( 'samomind-details', __( 'Samomind', 'samomind-ai-assistant' ), array( $this, 'render_meta_box' ), $type, 'side', 'core' );
		}
	}

	/**
	 * What this item sends, in short. No settings here.
	 *
	 * @param   WP_Post $post  The item.
	 * @return  void
	 */
	public function render_meta_box( $post ) {
		$found = SAMOMIND()->details->discovery->get();
		if ( 'publish' !== $post->post_status ) {
			echo '<p>' . esc_html__( 'Only published items are sent to Samomind.', 'samomind-ai-assistant' ) . '</p>';
		} else {
			$built  = $this->preview_for( $post );
			$brand  = '';
			$lists  = array();
			$tables = 0;
			foreach ( $built['rows'] as $row ) {
				if ( __( 'Brand', 'samomind-ai-assistant' ) === $row[0] ) {
					$brand = $row[1];
				} elseif ( __( 'Spec table', 'samomind-ai-assistant' ) === $row[2] ) {
					++$tables;
				} elseif ( false !== strpos( $row[2], ' list' ) && count( $lists ) < 2 ) {
					$lists[] = $row[0] . ': ' . $row[1];
				}
			}
			echo '<ul>';
			if ( '' !== $brand ) {
				echo '<li>' . esc_html( sprintf( /* translators: %s: brand name */ __( 'Brand: %s', 'samomind-ai-assistant' ), $brand ) ) . '</li>';
			}
			foreach ( $lists as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			if ( $tables > 0 ) {
				echo '<li>' . esc_html( sprintf( /* translators: %d: number of details */ __( 'From spec table: %d details', 'samomind-ai-assistant' ), $tables ) ) . '</li>';
			}
			if ( ! empty( $built['tabs'] ) ) {
				echo '<li>' . esc_html( sprintf( /* translators: %s: tab titles */ __( 'Tabs: %s', 'samomind-ai-assistant' ), implode( ', ', array_column( $built['tabs'], 'title' ) ) ) ) . '</li>';
			}
			if ( '' === $brand && empty( $lists ) && 0 === $tables && empty( $built['tabs'] ) ) {
				echo '<li>' . esc_html__( 'No extra details for this item.', 'samomind-ai-assistant' ) . '</li>';
			}
			echo '</ul>';
			foreach ( $this->not_sent_for( $post ) as $row ) {
				if ( 'waiting' === $row[2] ) {
					echo '<p><strong>' . esc_html( sprintf( /* translators: %s: field name */ __( '%s is not sent. Decide in Details', 'samomind-ai-assistant' ), $row[0] ) ) . '</strong></p>';
				}
			}
		}
		unset( $found );
		printf(
			'<p><a href="%1$s">%2$s</a></p><p><a href="%3$s">%4$s</a></p>',
			esc_url(
				$this->page_url(
					array(
						'view' => 'preview',
						'type' => $post->post_type,
						'item' => $post->ID,
					)
				)
			),
			esc_html__( 'See everything we send', 'samomind-ai-assistant' ),
			esc_url( $this->page_url( array( 'type' => $post->post_type ) ) ),
			esc_html( 'product' === $post->post_type ? __( 'Change what is sent for all products', 'samomind-ai-assistant' ) : __( 'Change what is sent for all items', 'samomind-ai-assistant' ) )
		);
	}

	/**
	 * ######################
	 * ###
	 * #### THE STATUS CARD
	 * ###
	 * ######################
	 */

	/**
	 * The "Product details" card of the Status page.
	 *
	 * @return  void
	 */
	public function render_status_card() {
		$details = SAMOMIND()->details;
		$found   = $details->discovery->get();
		$state   = $details->get_state();
		$summary = $this->summary( $found );
		$source  = $summary['source'];
		$sync    = SAMOMIND()->sync->get_progress();
		$names   = $details->get_problems();
		$filters = 0;
		if ( isset( $found['types']['product']['lists'] ) ) {
			$settings = $details->settings();
			foreach ( array_keys( (array) $found['types']['product']['lists'] ) as $taxonomy ) {
				$choice = $details->list_choice( 'product', $taxonomy, $settings );
				if ( null !== $choice && $choice['send'] && 'filter' === $choice['use'] && (int) $found['types']['product']['lists'][ $taxonomy ]['count'] > 0 ) {
					++$filters;
				}
			}
			++$filters;
		}

		if ( ! $state['accepted'] ) {
			$sending = __( 'Waiting for Samomind to accept details. Your choices are saved.', 'samomind-ai-assistant' );
		} elseif ( 'none' !== $state['resend'] ) {
			$sending = 'running' === $sync['state'] ? sprintf(
				/* translators: 1: items checked, 2: items in total */
				__( 'Sending your items again: %1$s of %2$s.', 'samomind-ai-assistant' ),
				number_format_i18n( (int) $sync['checked'] ),
				number_format_i18n( max( (int) $sync['total'], (int) $sync['checked'] ) )
			) : __( 'Waiting to send your items again.', 'samomind-ai-assistant' );
		} else {
			$sending = __( 'Done. Your items are up to date.', 'samomind-ai-assistant' );
		}
		?>
		<div class="samomind-card">
			<h2><?php esc_html_e( 'Product details', 'samomind-ai-assistant' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Sending', 'samomind-ai-assistant' ); ?></th>
					<td><?php echo esc_html( $sending ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Brand', 'samomind-ai-assistant' ); ?></th>
					<td>
						<?php
						echo null === $source ? esc_html__( 'No brand list found', 'samomind-ai-assistant' ) : esc_html(
							sprintf(
								/* translators: 1: number of products, 2: list name */
								__( '%1$s products, from %2$s', 'samomind-ai-assistant' ),
								number_format_i18n( (int) $source['count'] ),
								$source['label']
							)
						);
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Lists used as filters', 'samomind-ai-assistant' ); ?></th>
					<td><?php echo esc_html( number_format_i18n( $filters ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Spec tables read', 'samomind-ai-assistant' ); ?></th>
					<td>
						<?php
						echo esc_html(
							$details->settings()['tables'] ? sprintf(
								/* translators: %s: number of products */
								_n( 'In %s product', 'In %s products', $summary['tables'], 'samomind-ai-assistant' ),
								number_format_i18n( $summary['tables'] )
							) : __( 'Off', 'samomind-ai-assistant' )
						);
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Waiting for your choice', 'samomind-ai-assistant' ); ?></th>
					<td>
						<?php echo esc_html( number_format_i18n( $summary['waiting'] ) ); ?>
						<?php if ( $summary['waiting'] > 0 ) : ?>
							<a href="<?php echo esc_url( $this->page_url() ); ?>"><?php esc_html_e( 'Review details', 'samomind-ai-assistant' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Could not read', 'samomind-ai-assistant' ); ?></th>
					<td><?php echo esc_html( empty( $names ) ? __( 'None. A tab or table we cannot read is named here.', 'samomind-ai-assistant' ) : implode( ', ', $names ) ); ?></td>
				</tr>
			</table>
		</div>
		<?php
	}
}
