<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Details
 *
 * Product and page details of plugin 0.5.0 (docs/CATALOG_CONTRACT.md,
 * "details v1"): the owner's choices, what Samomind accepts, the brand and
 * category paths of a product, and the details and tabs of one item.
 *
 * Nothing new is sent until a connect or check-in response listed
 * "details_v1" in `accepts`. Without it every request is what 0.4.2 sends,
 * apart from the brand, which uses a field that already exists.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Details
 * @since       0.5.0
 */
class SAMOMIND_Details {

	/**
	 * Option holding the owner's choices. Not autoloaded.
	 *
	 * @var string
	 */
	const OPTION = 'samomind_details';

	/**
	 * Option holding what Samomind accepts and the state of the resend.
	 *
	 * @var string
	 */
	const STATE_OPTION = 'samomind_details_state';

	/**
	 * Option holding tabs that could not be read, named on the Status screen.
	 *
	 * @var string
	 */
	const PROBLEMS_OPTION = 'samomind_details_problems';

	/**
	 * The word in `accepts` that allows details and tabs.
	 *
	 * @var string
	 */
	const ACCEPTS = 'details_v1';

	/**
	 * Tabs that are never sent as tab text: the description is the item's own
	 * text, reviews hold customer names, and "Additional information" only
	 * repeats the attributes, weight and dimensions that have their own
	 * fields.
	 *
	 * @var string[]
	 */
	const SKIPPED_TABS = array( 'description', 'reviews', 'additional_information' );

	/**
	 * The discovery object.
	 *
	 * @var SAMOMIND_Details_Discovery
	 */
	public $discovery;

	/**
	 * Tabs of the item being built, read once.
	 *
	 * @var array
	 */
	private $problems_seen = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->discovery = new SAMOMIND_Details_Discovery();
	}

	/**
	 * ######################
	 * ###
	 * #### THE HANDSHAKE
	 * ###
	 * ######################
	 */

	/**
	 * State with defaults.
	 *
	 * @return  array  accepted (bool), cart (bool), stamp (string), resend (none, pending, running), types (string[] or empty for all), began (string[]).
	 */
	public function get_state() {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'accepted' => ! empty( $state['accepted'] ),
			'cart'     => ! empty( $state['cart'] ),
			'stamp'    => isset( $state['stamp'] ) ? (string) $state['stamp'] : '',
			'resend'   => isset( $state['resend'] ) && in_array( $state['resend'], array( 'pending', 'running' ), true ) ? $state['resend'] : 'none',
			'types'    => isset( $state['types'] ) && is_array( $state['types'] ) ? array_values( array_map( 'strval', $state['types'] ) ) : array(),
			'began'    => isset( $state['began'] ) && is_array( $state['began'] ) ? array_values( array_map( 'strval', $state['began'] ) ) : array(),
		);
	}

	/**
	 * Save the state.
	 *
	 * @param   array $state  State.
	 * @return  void
	 */
	private function save_state( array $state ) {
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Whether Samomind said it takes details and tabs.
	 *
	 * @return  bool
	 */
	public function is_accepted() {
		return $this->get_state()['accepted'];
	}

	/**
	 * Whether category paths may be sent: the catalog advert listed
	 * "category_paths" and the shop can build the catalog part.
	 *
	 * @return  bool
	 */
	public function paths_accepted() {
		return SAMOMIND()->catalog->is_active() && SAMOMIND()->catalog->get_state()['paths'];
	}

	/**
	 * The mark of what a finished resend covered. When it differs from the
	 * mark of what is accepted now, the synced types go out once more.
	 *
	 * @return  string
	 */
	private function stamp() {
		return SAMOMIND_VERSION . ( $this->paths_accepted() ? ':paths' : '' );
	}

	/**
	 * Read `accepts` from a connect or check-in response. Only a real
	 * response is read; a failed request says nothing. Unknown words and
	 * unknown response keys are ignored.
	 *
	 * @param   mixed $result  Decoded response.
	 * @return  void
	 */
	public function read_accepts( $result ) {
		if ( ! is_array( $result ) ) {
			return;
		}
		$list     = isset( $result['accepts'] ) && is_array( $result['accepts'] ) ? array_map( 'strval', $result['accepts'] ) : array();
		$accepted = in_array( self::ACCEPTS, $list, true );
		$state    = $this->get_state();
		$before   = $state;

		// The cart capability is read the same way, from the same answer (docs/CATALOG_CONTRACT.md, cart v1).
		$state['cart']     = in_array( SAMOMIND_Cart::ACCEPTS, $list, true );
		$state['accepted'] = $accepted;
		if ( ! $accepted ) {
			$state['stamp']  = '';
			$state['resend'] = 'none';
			$state['types']  = array();
		} elseif ( $state['stamp'] !== $this->stamp() ) {
			// First time it is accepted, or the plugin or the offer changed since the last resend.
			$state['resend'] = 'pending';
			$state['types']  = array();
		}
		if ( $state !== $before ) {
			$this->save_state( $state );
		}
	}

	/**
	 * Forget what was accepted: a disconnect, a reconnect, or a refusal.
	 *
	 * @return  void
	 */
	public function forget() {
		delete_option( self::STATE_OPTION );
	}

	/**
	 * Whether a request body carries details, tabs or category paths.
	 *
	 * @param   array $payload  Body.
	 * @return  bool
	 */
	public static function carries_details( array $payload ) {
		foreach ( isset( $payload['documents'] ) && is_array( $payload['documents'] ) ? $payload['documents'] : array() as $document ) {
			if ( ! is_array( $document ) ) {
				continue;
			}
			if ( isset( $document['details'] ) || isset( $document['tabs'] ) || ( isset( $document['catalog'] ) && is_array( $document['catalog'] ) && isset( $document['catalog']['category_paths'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The body without details, tabs and category paths: what 0.4.2 sends.
	 *
	 * @param   array $payload  Body.
	 * @return  array
	 */
	public static function without_details( array $payload ) {
		if ( isset( $payload['documents'] ) && is_array( $payload['documents'] ) ) {
			foreach ( $payload['documents'] as $index => $document ) {
				if ( is_array( $document ) ) {
					unset( $payload['documents'][ $index ]['details'], $payload['documents'][ $index ]['tabs'] );
					if ( isset( $document['catalog'] ) && is_array( $document['catalog'] ) ) {
						unset( $payload['documents'][ $index ]['catalog']['category_paths'] );
					}
				}
			}
		}
		return $payload;
	}

	/**
	 * A request carrying these fields was refused as invalid: stop sending
	 * them, and send them again when Samomind offers them again.
	 *
	 * @return  void
	 */
	public function withdraw() {
		$state             = $this->get_state();
		$state['accepted'] = false;
		$state['stamp']    = '';
		$state['resend']   = 'none';
		$this->save_state( $state );
		SAMOMIND()->catalog->drop_paths();
	}

	/**
	 * A request carrying the cart capability was refused as invalid: stop
	 * sending it until a later response offers it again.
	 *
	 * @return  void
	 */
	public function withdraw_cart() {
		$state         = $this->get_state();
		$state['cart'] = false;
		$this->save_state( $state );
	}

	/**
	 * ######################
	 * ###
	 * #### THE RESEND
	 * ###
	 * ######################
	 */

	/**
	 * Ask for the synced types to be sent again, after a Details save.
	 *
	 * @param   string $type  Post type that changed, or empty for all.
	 * @return  void
	 */
	public function request_resend( $type = '' ) {
		$state = $this->get_state();
		if ( 'none' === $state['resend'] ) {
			$state['resend'] = 'pending';
			$state['types']  = '' === $type ? array() : array( $type );
		} elseif ( '' === $type || empty( $state['types'] ) ) {
			$state['types'] = array();
		} elseif ( ! in_array( $type, $state['types'], true ) ) {
			$state['types'][] = $type;
		}
		$this->save_state( $state );
	}

	/**
	 * Whether a resend is waiting for a run (or, when retrying, started and
	 * not finished).
	 *
	 * @param   bool $retry  Whether a run that did not finish counts.
	 * @return  bool
	 */
	public function resend_wanted( $retry = false ) {
		$state = $this->get_state();
		if ( ! $state['accepted'] ) {
			return false;
		}
		return 'pending' === $state['resend'] || ( $retry && 'running' === $state['resend'] );
	}

	/**
	 * The post type a resend covers, or an empty string for all synced types.
	 *
	 * @return  string
	 */
	public function resend_scope() {
		$state = $this->get_state();
		return 1 === count( $state['types'] ) ? $state['types'][0] : '';
	}

	/**
	 * Mark the resend as running.
	 *
	 * @return  void
	 */
	public function mark_resend_running() {
		$state = $this->get_state();
		if ( $state['accepted'] ) {
			$state['resend'] = 'running';
			$state['began']  = $state['types'];
			$this->save_state( $state );
		}
	}

	/**
	 * A full sync ended. When it began with details accepted and covered the
	 * types that were waiting, the resend is done.
	 *
	 * @param   bool   $began_with_details  Whether the run started with details accepted.
	 * @param   string $only                The type the run was limited to, empty for all.
	 * @return  void
	 */
	public function note_full_sync_done( $began_with_details, $only ) {
		$state = $this->get_state();
		if ( ! $state['accepted'] || ! $began_with_details ) {
			return;
		}
		$covers = '' === $only || ( ! empty( $state['began'] ) && array( $only ) === $state['began'] ) || ( 'pending' === $state['resend'] && array( $only ) === $state['types'] );
		if ( ! $covers ) {
			return;
		}
		$state['resend'] = 'none';
		$state['types']  = array();
		$state['began']  = array();
		$state['stamp']  = $this->stamp();
		$this->save_state( $state );
	}

	/**
	 * ######################
	 * ###
	 * #### THE OWNER'S CHOICES
	 * ###
	 * ######################
	 */

	/**
	 * The choices, with defaults.
	 *
	 * @return  array  brand, tables (bool), types (type to lists and fields), tabs (id to bool), saved (int).
	 */
	public function settings() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'brand'  => isset( $stored['brand'] ) ? (string) $stored['brand'] : 'auto',
			'tables' => ! isset( $stored['tables'] ) || ! empty( $stored['tables'] ),
			'types'  => isset( $stored['types'] ) && is_array( $stored['types'] ) ? $stored['types'] : array(),
			'tabs'   => isset( $stored['tabs'] ) && is_array( $stored['tabs'] ) ? $stored['tabs'] : array(),
			'saved'  => isset( $stored['saved'] ) ? (int) $stored['saved'] : 0,
		);
	}

	/**
	 * Whether a list (taxonomy) is sent for a post type, and how it is used.
	 *
	 * @param   string $type      Post type.
	 * @param   string $taxonomy  Taxonomy.
	 * @param   array  $settings  Output of settings().
	 * @return  array|null  send (bool) and use (filter or text), null when the list is not a choice.
	 */
	public function list_choice( $type, $taxonomy, array $settings ) {
		if ( in_array( $taxonomy, SAMOMIND_Details_Discovery::CATEGORY_TAXONOMIES, true ) ) {
			return null;
		}
		$default = ( 'product' === $type && 'product_tag' !== $taxonomy ) ? 'filter' : 'text';
		$stored  = isset( $settings['types'][ $type ]['lists'][ $taxonomy ] ) ? $settings['types'][ $type ]['lists'][ $taxonomy ] : null;
		$use     = is_array( $stored ) && isset( $stored['use'] ) && in_array( $stored['use'], array( 'filter', 'text' ), true ) ? $stored['use'] : $default;
		return array(
			'send' => is_array( $stored ) ? ! empty( $stored['send'] ) : true,
			'use'  => 'product' === $type ? $use : 'text',
		);
	}

	/**
	 * Whether a field is sent for a post type, and how it is used.
	 *
	 * @param   string $type      Post type.
	 * @param   string $key       Meta key.
	 * @param   array  $entry     The field as discovery found it.
	 * @param   array  $settings  Output of settings().
	 * @return  array  send (bool), use (filter, text or code), decided (bool).
	 */
	public function field_choice( $type, $key, array $entry, array $settings ) {
		$bucket  = isset( $entry['bucket'] ) ? $entry['bucket'] : 'choice';
		$default = isset( $entry['use'] ) && 'code' === $entry['use'] ? 'code' : ( 'product' === $type ? 'filter' : 'text' );
		if ( 'never' === $bucket ) {
			return array(
				'send'    => false,
				'use'     => 'text',
				'decided' => true,
			);
		}
		if ( 'always' === $bucket ) {
			return array(
				'send'    => true,
				'use'     => 'text',
				'decided' => true,
			);
		}
		$stored = isset( $settings['types'][ $type ]['fields'][ $key ] ) ? $settings['types'][ $type ]['fields'][ $key ] : null;
		$use    = is_array( $stored ) && isset( $stored['use'] ) && in_array( $stored['use'], array( 'filter', 'text' ), true ) ? $stored['use'] : $default;
		if ( 'code' === $default ) {
			$use = 'code';
		}
		return array(
			'send'    => is_array( $stored ) ? ! empty( $stored['send'] ) : 'known' === $bucket,
			'use'     => 'product' === $type ? $use : 'text',
			'decided' => is_array( $stored ) || 'known' === $bucket,
		);
	}

	/**
	 * Whether a product page tab is sent. Every visible tab is, except the
	 * ones that are never sent as tab text.
	 *
	 * @param   string $id        Tab id.
	 * @param   array  $settings  Output of settings().
	 * @return  bool
	 */
	public function tab_choice( $id, array $settings ) {
		if ( in_array( $id, self::SKIPPED_TABS, true ) ) {
			return false;
		}
		return isset( $settings['tabs'][ $id ] ) ? ! empty( $settings['tabs'][ $id ] ) : true;
	}

	/**
	 * How many fields wait for the owner's choice, in one type or all.
	 *
	 * @param   string $type  Post type, or empty for all.
	 * @return  int
	 */
	public function waiting_count( $type = '' ) {
		$found    = $this->discovery->get();
		$settings = $this->settings();
		$waiting  = 0;
		foreach ( isset( $found['types'] ) ? (array) $found['types'] : array() as $name => $info ) {
			if ( '' !== $type && $name !== $type ) {
				continue;
			}
			foreach ( isset( $info['fields'] ) ? (array) $info['fields'] : array() as $key => $entry ) {
				if ( isset( $entry['bucket'] ) && 'choice' === $entry['bucket'] && ! isset( $settings['types'][ $name ]['fields'][ $key ] ) ) {
					++$waiting;
				}
			}
		}
		return $waiting;
	}

	/**
	 * ######################
	 * ###
	 * #### THE BRAND AND THE CATEGORY PATHS
	 * ###
	 * ######################
	 */

	/**
	 * The taxonomy a product's brand comes from, or null. The owner's choice
	 * first; then, in order, WooCommerce's own brand list, the shop's own
	 * brand lists of the usual plugins, and the brand attribute. A developer
	 * can change it with SAMOMIND/catalog/brand_taxonomy.
	 *
	 * @param   WC_Product $product  Product.
	 * @return  string|null
	 */
	public function brand_taxonomy( $product ) {
		$choice = $this->settings()['brand'];
		if ( 'none' === $choice ) {
			return null;
		}
		$candidates = ( 'auto' !== $choice && taxonomy_exists( $choice ) ) ? array( $choice ) : SAMOMIND_Details_Discovery::BRAND_TAXONOMIES;
		$found      = null;
		foreach ( $candidates as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$terms = get_the_terms( $product->get_id(), $taxonomy );
			if ( is_array( $terms ) && ! empty( $terms ) ) {
				$found = $taxonomy;
				break;
			}
		}
		/**
		 * Filter the taxonomy a product's brand is read from.
		 *
		 * @since 0.5.0
		 * @param string|null $taxonomy  The taxonomy found, or null.
		 * @param WC_Product  $product   The product.
		 */
		$taxonomy = apply_filters( 'SAMOMIND/catalog/brand_taxonomy', $found, $product );
		return is_string( $taxonomy ) && '' !== $taxonomy && taxonomy_exists( $taxonomy ) ? $taxonomy : null;
	}

	/**
	 * A product's brand: the name of its most specific brand term.
	 *
	 * @param   WC_Product $product  Product.
	 * @return  string|null
	 */
	public function brand_for( $product ) {
		$taxonomy = $this->brand_taxonomy( $product );
		if ( null === $taxonomy ) {
			return null;
		}
		$terms = get_the_terms( $product->get_id(), $taxonomy );
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return null;
		}
		$list  = array();
		$index = 0;
		foreach ( $terms as $term ) {
			$list[] = array(
				'id'     => (int) $term->term_id,
				'parent' => (int) $term->parent,
				'name'   => (string) $term->name,
				'order'  => isset( $term->term_order ) ? (int) $term->term_order : $index,
			);
			++$index;
		}
		$name = SAMOMIND_Details_Rules::pick_brand( $list );
		return null === $name ? null : SAMOMIND_Catalog_Product::text_or_null( $name );
	}

	/**
	 * Every category of a product, each with its ancestors, most general
	 * first (contract: category_paths).
	 *
	 * @param   WC_Product $product  Product.
	 * @return  array[]
	 */
	public function category_paths( $product ) {
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return array();
		}
		$chains = array();
		foreach ( $terms as $term ) {
			$chain = array();
			foreach ( array_reverse( array_map( 'intval', get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) ) ) as $ancestor_id ) {
				$ancestor = get_term( $ancestor_id, 'product_cat' );
				if ( $ancestor instanceof WP_Term ) {
					$chain[] = $ancestor->name;
				}
			}
			$chain[]  = $term->name;
			$chains[] = $chain;
		}
		return SAMOMIND_Details_Rules::category_paths( $chains );
	}

	/**
	 * ######################
	 * ###
	 * #### THE DETAILS AND TABS OF ONE ITEM
	 * ###
	 * ######################
	 */

	/**
	 * The details and tabs of one published item, as a logged-out visitor
	 * would see them. The caller runs this as a guest.
	 *
	 * @param   WP_Post $post  The item.
	 * @param   string  $html  Its rendered description or content.
	 * @return  array  details (list), tabs (list) and rows (name, value, from) for the screens.
	 */
	public function build( $post, $html ) {
		$type     = $post->post_type;
		$product  = ( 'product' === $type && function_exists( 'wc_get_product' ) ) ? wc_get_product( $post->ID ) : null;
		$settings = $this->settings();
		$found    = $this->discovery->get();
		$items    = array();

		$brand_taxonomy = $product ? $this->brand_taxonomy( $product ) : null;
		$items          = array_merge( $items, $this->list_items( $post, $settings, $brand_taxonomy ) );
		$items          = array_merge( $items, $this->field_items( $post, $product, $settings, isset( $found['types'][ $type ]['fields'] ) ? (array) $found['types'][ $type ]['fields'] : array() ) );

		$tabs   = array();
		$tables = array();
		if ( $product ) {
			$rendered = $this->render_tabs( $post, $settings );
			$tabs     = $rendered['tabs'];
			if ( $settings['tables'] ) {
				$tables = $this->table_items( $html, __( 'Description', 'samomind-ai-assistant' ), $rendered['html'] );
			}
		}
		$items = array_merge( $items, $tables );

		$details = array();
		$rows    = array();
		$seen    = array();
		foreach ( SAMOMIND_Details_Rules::cap( $items ) as $item ) {
			/**
			 * Filter one detail before it is sent. Return false to drop it.
			 *
			 * @since 0.5.0
			 * @param array   $item  name, key, values, section, source, use.
			 * @param WP_Post $post  The item.
			 */
			$item = apply_filters( 'SAMOMIND/details/item', $item, $post );
			$item = is_array( $item ) ? $this->clean_item( $item, 'product' === $type ) : null;
			if ( null === $item || isset( $seen[ $item['key'] ] ) ) {
				continue;
			}
			$seen[ $item['key'] ] = true;
			$from                 = $item['from'];
			unset( $item['from'] );
			$details[] = $item;
			$rows[]    = array( $item['name'], implode( ', ', $item['values'] ), $from );
		}
		foreach ( $tabs as $tab ) {
			$rows[] = array(
				/* translators: %s: tab title */
				sprintf( __( '%s tab', 'samomind-ai-assistant' ), $tab['title'] ),
				sprintf(
					/* translators: %s: number of characters */
					__( '%s characters of text', 'samomind-ai-assistant' ),
					number_format_i18n( mb_strlen( $tab['text'], 'UTF-8' ) )
				),
				__( 'Product page tab', 'samomind-ai-assistant' ),
			);
		}
		return array(
			'details' => $details,
			'tabs'    => $tabs,
			'rows'    => $rows,
		);
	}

	/**
	 * Check one detail against the contract and clean it. Anything that does
	 * not fit is dropped here, so Samomind never has to refuse it.
	 *
	 * @param   array $item     Detail with from.
	 * @param   bool  $product  Whether the item is a product.
	 * @return  array|null
	 */
	private function clean_item( array $item, $product ) {
		$name = isset( $item['name'] ) ? SAMOMIND_Details_Rules::plain( $item['name'], SAMOMIND_Details_Rules::MAX_NAME ) : '';
		$key  = isset( $item['key'] ) ? substr( (string) preg_replace( '/[^A-Za-z0-9_.:-]/', '_', (string) $item['key'] ), 0, SAMOMIND_Details_Rules::MAX_KEY ) : '';
		if ( '' === $name || '' === $key ) {
			return null;
		}
		$values = array();
		foreach ( isset( $item['values'] ) ? (array) $item['values'] : array() as $value ) {
			$value = SAMOMIND_Details_Rules::plain( $value, SAMOMIND_Details_Rules::MAX_VALUE );
			if ( '' !== $value && ! SAMOMIND_Details_Rules::looks_private( $value ) && ! in_array( $value, $values, true ) ) {
				$values[] = $value;
			}
		}
		$values = array_slice( $values, 0, SAMOMIND_Details_Rules::MAX_VALUES );
		if ( empty( $values ) ) {
			return null;
		}
		$use = isset( $item['use'] ) && in_array( $item['use'], array( 'filter', 'text', 'code' ), true ) ? $item['use'] : 'text';
		if ( ! $product ) {
			$use = 'text';
		}
		$source  = isset( $item['source'] ) && in_array( $item['source'], array( 'list', 'field', 'table', 'platform' ), true ) ? $item['source'] : 'field';
		$clean   = array(
			'name'   => $name,
			'key'    => $key,
			'values' => $values,
			'source' => $source,
			'use'    => $use,
			'from'   => isset( $item['from'] ) ? (string) $item['from'] : '',
		);
		$section = isset( $item['section'] ) ? SAMOMIND_Details_Rules::plain( $item['section'], SAMOMIND_Details_Rules::MAX_SECTION ) : '';
		if ( '' !== $section ) {
			$clean['section'] = $section;
		}
		return $clean;
	}

	/**
	 * The lists (taxonomies) an item uses and the owner allows.
	 *
	 * @param   WP_Post     $post            The item.
	 * @param   array       $settings        Output of settings().
	 * @param   string|null $brand_taxonomy  The taxonomy used for the brand, never repeated here.
	 * @return  array[]
	 */
	private function list_items( $post, array $settings, $brand_taxonomy ) {
		$items = array();
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( ! SAMOMIND_Details_Discovery::is_list_taxonomy( $taxonomy ) || $taxonomy->name === $brand_taxonomy ) {
				continue;
			}
			$choice = $this->list_choice( $post->post_type, $taxonomy->name, $settings );
			if ( null === $choice || ! $choice['send'] ) {
				continue;
			}
			$terms = wp_get_post_terms( $post->ID, $taxonomy->name );
			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}
			$ranked = array();
			foreach ( $terms as $position => $term ) {
				$ranked[] = array( count( get_ancestors( $term->term_id, $taxonomy->name, 'taxonomy' ) ), $position, $term->name );
			}
			usort(
				$ranked,
				function ( $a, $b ) {
					return $a[0] === $b[0] ? $a[1] - $b[1] : $b[0] - $a[0];
				}
			);
			$label   = isset( $taxonomy->labels->singular_name ) && '' !== $taxonomy->labels->singular_name ? $taxonomy->labels->singular_name : $taxonomy->label;
			$items[] = array(
				'name'   => $label,
				'key'    => $taxonomy->name,
				'values' => array_column( $ranked, 2 ),
				'source' => 'list',
				'use'    => $choice['use'],
				'from'   => sprintf(
					/* translators: %s: name of a list, for example Capacities */
					__( '%s list', 'samomind-ai-assistant' ),
					isset( $taxonomy->labels->name ) ? $taxonomy->labels->name : $taxonomy->label
				),
			);
		}
		return $items;
	}

	/**
	 * The custom fields and the WooCommerce data of an item that are sent.
	 *
	 * @param   WP_Post         $post      The item.
	 * @param   WC_Product|null $product   The product, for products.
	 * @param   array           $settings  Output of settings().
	 * @param   array           $fields    Fields as discovery found them.
	 * @return  array[]
	 */
	private function field_items( $post, $product, array $settings, array $fields ) {
		$items = array();
		foreach ( $fields as $key => $entry ) {
			$choice = $this->field_choice( $post->post_type, $key, $entry, $settings );
			if ( ! $choice['send'] ) {
				continue;
			}
			if ( 'std:weight' === $key || 'std:dimensions' === $key ) {
				if ( $product ) {
					$values = 'std:weight' === $key ? $this->weight_values( $product ) : $this->dimension_values( $product );
					if ( ! empty( $values ) ) {
						$items[] = array(
							'name'   => $entry['label'],
							'key'    => $key,
							'values' => $values,
							'source' => 'platform',
							'use'    => 'text',
							'from'   => __( 'WooCommerce', 'samomind-ai-assistant' ),
						);
					}
				}
				continue;
			}
			if ( '' !== SAMOMIND_Details_Rules::never_reason( $key ) ) {
				continue;
			}
			$values = $this->field_values( $post->ID, $key, $entry );
			if ( empty( $values ) ) {
				continue;
			}
			$items[] = array(
				'name'   => $entry['label'],
				'key'    => $key,
				'values' => $values,
				'source' => 'field',
				'use'    => $choice['use'],
				'from'   => sprintf(
					/* translators: %s: where the field comes from, for example ACF */
					__( '%s field', 'samomind-ai-assistant' ),
					isset( $entry['source'] ) ? $entry['source'] : __( 'Custom', 'samomind-ai-assistant' )
				),
			);
		}
		return $items;
	}

	/**
	 * The values of one custom field of one item. A repeater is one value per
	 * row, a group one value, with the sub field values joined.
	 *
	 * @param   int    $post_id  Item id.
	 * @param   string $key      Meta key.
	 * @param   array  $entry    The field as discovery found it.
	 * @return  string[]
	 */
	private function field_values( $post_id, $key, array $entry ) {
		if ( isset( $entry['acf']['type'] ) && 'repeater' === $entry['acf']['type'] ) {
			$rows = min( 20, (int) get_post_meta( $post_id, $key, true ) );
			$out  = array();
			for ( $i = 0; $i < $rows; $i++ ) {
				$parts = array();
				foreach ( (array) $entry['acf']['subs'] as $sub ) {
					$parts = array_merge( $parts, SAMOMIND_Details_Rules::flatten( get_post_meta( $post_id, $key . '_' . $i . '_' . $sub, true ) ) );
				}
				if ( ! empty( $parts ) ) {
					$out[] = implode( ', ', $parts );
				}
			}
			return $out;
		}
		if ( isset( $entry['acf']['type'] ) && 'group' === $entry['acf']['type'] ) {
			$parts = array();
			foreach ( (array) $entry['acf']['subs'] as $sub ) {
				$parts = array_merge( $parts, SAMOMIND_Details_Rules::flatten( get_post_meta( $post_id, $key . '_' . $sub, true ) ) );
			}
			return empty( $parts ) ? array() : array( implode( ', ', $parts ) );
		}
		return SAMOMIND_Details_Rules::flatten( get_post_meta( $post_id, $key, false ) );
	}

	/**
	 * A product's weight with its unit.
	 *
	 * @param   WC_Product $product  Product.
	 * @return  string[]
	 */
	private function weight_values( $product ) {
		$weight = (string) $product->get_weight();
		if ( '' === $weight || ! is_numeric( $weight ) || (float) $weight <= 0 ) {
			return array();
		}
		return array( trim( wc_format_decimal( $weight, '', true ) . ' ' . get_option( 'woocommerce_weight_unit', '' ) ) );
	}

	/**
	 * A product's length, width and height as one value with the unit.
	 *
	 * @param   WC_Product $product  Product.
	 * @return  string[]
	 */
	private function dimension_values( $product ) {
		$parts = array();
		foreach ( array( $product->get_length(), $product->get_width(), $product->get_height() ) as $size ) {
			if ( is_numeric( $size ) && (float) $size > 0 ) {
				$parts[] = wc_format_decimal( $size, '', true );
			}
		}
		return empty( $parts ) ? array() : array( trim( implode( ' x ', $parts ) . ' ' . get_option( 'woocommerce_dimension_unit', '' ) ) );
	}

	/**
	 * Two-column tables in the description and in the tab texts as details
	 * that can be used as filters.
	 *
	 * @param   string $description  Rendered description.
	 * @param   string $tab_title    Section used for the description's tables.
	 * @param   array  $tab_html     Rendered tab html by tab title.
	 * @return  array[]
	 */
	private function table_items( $description, $tab_title, array $tab_html ) {
		$rows   = SAMOMIND_Details_Rules::parse_tables( $description, $tab_title );
		$offset = count( $rows ) > 0 ? max( array_column( $rows, 'table' ) ) + 1 : 0;
		foreach ( $tab_html as $title => $html ) {
			foreach ( SAMOMIND_Details_Rules::parse_tables( $html, (string) $title ) as $row ) {
				$row['table'] += $offset;
				$rows[]        = $row;
			}
			$offset = count( $rows ) > 0 ? max( array_column( $rows, 'table' ) ) + 1 : 0;
		}
		// Tables across the description and the tabs get their own numbers, so a table is judged as a whole.
		$flags = SAMOMIND_Details_Rules::filter_flags( $rows );
		$items = array();
		foreach ( $rows as $position => $row ) {
			if ( count( $items ) >= SAMOMIND_Details_Rules::MAX_TABLE_ROWS ) {
				break;
			}
			$key = SAMOMIND_Details_Rules::table_key( $row['name'] );
			if ( isset( $items[ $key ] ) ) {
				$items[ $key ]['values'][] = $row['value'];
				continue;
			}
			$items[ $key ] = array(
				'name'    => $row['name'],
				'key'     => $key,
				'values'  => array( $row['value'] ),
				'section' => $row['section'],
				'source'  => 'table',
				'use'     => $flags[ $position ] ? 'filter' : 'text',
				'from'    => __( 'Spec table', 'samomind-ai-assistant' ),
			);
		}
		return array_values( $items );
	}

	/**
	 * The product page tabs a visitor sees for a product. The filter that
	 * builds them is WooCommerce's own; its default tabs are added here when
	 * the request is not a front end one.
	 *
	 * @param   WP_Post $post  Product post.
	 * @return  array  Tab id to the tab array of WooCommerce (title, priority, callback).
	 */
	public function tabs_for( $post ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return array();
		}
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return array();
		}

		$restore_post    = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$restore_product = isset( $GLOBALS['product'] ) ? $GLOBALS['product'] : null;
		$added           = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the tab callbacks of WooCommerce read the current product and post, so they are set for the call and put back.
		$GLOBALS['post'] = $post;
		setup_postdata( $post );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- as above.
		$GLOBALS['product'] = $product;

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, so the tabs are the ones the product page shows.
			if ( ! has_filter( 'woocommerce_product_tabs', 'woocommerce_default_product_tabs' ) ) {
				if ( ! function_exists( 'woocommerce_default_product_tabs' ) && defined( 'WC_ABSPATH' ) && file_exists( WC_ABSPATH . 'includes/wc-template-functions.php' ) ) {
					include_once WC_ABSPATH . 'includes/wc-template-functions.php';
				}
				foreach ( array(
					'woocommerce_default_product_tabs' => 10,
					'woocommerce_sort_product_tabs'    => 99,
				) as $callback => $priority ) {
					if ( function_exists( $callback ) ) {
						add_filter( 'woocommerce_product_tabs', $callback, $priority );
						$added[ $callback ] = $priority;
					}
				}
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
			$tabs = apply_filters( 'woocommerce_product_tabs', array() );
		} finally {
			foreach ( $added as $callback => $priority ) {
				remove_filter( 'woocommerce_product_tabs', $callback, $priority );
			}
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- put back.
			$GLOBALS['post'] = $restore_post;
			if ( $restore_post ) {
				setup_postdata( $restore_post );
			} else {
				wp_reset_postdata();
			}
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- put back.
			$GLOBALS['product'] = $restore_product;
		}
		return is_array( $tabs ) ? $tabs : array();
	}

	/**
	 * Render the tabs the owner allows, one by one, as a visitor who is not
	 * signed in. A tab that throws or prints nothing is skipped and its name
	 * is kept for the Status screen.
	 *
	 * @param   WP_Post $post      Product post.
	 * @param   array   $settings  Output of settings().
	 * @return  array  tabs (title and text, ready to send) and html (rendered, by title).
	 */
	private function render_tabs( $post, array $settings ) {
		$out     = array(
			'tabs' => array(),
			'html' => array(),
		);
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return $out;
		}
		$all = $this->tabs_for( $post );
		foreach ( $all as $id => $tab ) {
			if ( count( $out['tabs'] ) >= SAMOMIND_Details_Rules::MAX_TABS ) {
				break;
			}
			if ( ! $this->tab_choice( (string) $id, $settings ) || empty( $tab['callback'] ) || ! is_callable( $tab['callback'] ) ) {
				continue;
			}
			$title = SAMOMIND_Details_Rules::plain( isset( $tab['title'] ) ? $tab['title'] : $id, SAMOMIND_Details_Rules::MAX_TAB_TITLE );
			if ( '' === $title ) {
				continue;
			}
			$html = $this->render_callback( $post, $product, (string) $id, $tab );
			if ( null === $html ) {
				$this->note_problem( $title, __( 'it could not be read', 'samomind-ai-assistant' ) );
				continue;
			}
			$text = $this->tab_text( $html );
			if ( '' === $text ) {
				$this->note_problem( $title, __( 'it showed no text', 'samomind-ai-assistant' ) );
				continue;
			}
			$out['tabs'][]         = array(
				'title' => $title,
				'text'  => $text,
			);
			$out['html'][ $title ] = $html;
		}
		return $out;
	}

	/**
	 * Run one tab's callback and catch what it prints.
	 *
	 * @param   WP_Post    $post     Product post.
	 * @param   WC_Product $product  Product.
	 * @param   string     $id       Tab id.
	 * @param   array      $tab      The tab.
	 * @return  string|null  The printed html, null when the callback threw.
	 */
	private function render_callback( $post, $product, $id, array $tab ) {
		$restore_post    = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$restore_product = isset( $GLOBALS['product'] ) ? $GLOBALS['product'] : null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the callback reads the current post and product.
		$GLOBALS['post'] = $post;
		setup_postdata( $post );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- as above.
		$GLOBALS['product'] = $product;
		$level              = ob_get_level();
		$html               = null;
		try {
			ob_start();
			call_user_func( $tab['callback'], $id, $tab );
			$html = (string) ob_get_clean();
		} catch ( Throwable $e ) {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			$html = null;
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- put back.
			$GLOBALS['post'] = $restore_post;
			if ( $restore_post ) {
				setup_postdata( $restore_post );
			} else {
				wp_reset_postdata();
			}
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- put back.
			$GLOBALS['product'] = $restore_product;
		}
		return $html;
	}

	/**
	 * The plain text of a tab: no markup, no angle brackets, line breaks and
	 * tabs kept, cut to the limit at a word boundary.
	 *
	 * @param   string $html  Printed html.
	 * @return  string
	 */
	private function tab_text( $html ) {
		$text = SAMOMIND_Content::to_text( $html );
		$text = (string) preg_replace( '/[^\P{C}\n\t]+/u', ' ', $text );
		$text = trim( str_replace( array( '<', '>' ), ' ', $text ) );
		return SAMOMIND_Details_Rules::cut( $text, SAMOMIND_Details_Rules::MAX_TAB_TEXT );
	}

	/**
	 * ######################
	 * ###
	 * #### TABS THAT COULD NOT BE READ
	 * ###
	 * ######################
	 */

	/**
	 * Remember a tab that could not be read, once, for the Status screen.
	 *
	 * @param   string $title   Tab title.
	 * @param   string $reason  Plain reason.
	 * @return  void
	 */
	private function note_problem( $title, $reason ) {
		$name = $title . ' (' . $reason . ')';
		if ( isset( $this->problems_seen[ $name ] ) ) {
			return;
		}
		$this->problems_seen[ $name ] = true;
		$list                         = $this->get_problems();
		if ( in_array( $name, $list, true ) ) {
			return;
		}
		$list[] = $name;
		update_option( self::PROBLEMS_OPTION, array_slice( $list, -10 ), false );
	}

	/**
	 * The tabs and tables that could not be read.
	 *
	 * @return  string[]
	 */
	public function get_problems() {
		$list = get_option( self::PROBLEMS_OPTION, array() );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}

	/**
	 * Forget the tabs named as unreadable, so the next run names them again
	 * if they still are.
	 *
	 * @return  void
	 */
	public function clear_problems() {
		delete_option( self::PROBLEMS_OPTION );
		$this->problems_seen = array();
	}
}
