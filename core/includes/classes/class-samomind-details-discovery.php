<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Details_Discovery
 *
 * Finds what the shop could send beside an item's text: its lists
 * (taxonomies), custom fields, product page tabs and specification tables.
 * The result is kept in one option that is not autoloaded. It is made in the
 * admin, by the daily run, on "Check again" and after a plugin update, never
 * on a visitor's request.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Details_Discovery
 * @since       0.5.0
 */
class SAMOMIND_Details_Discovery {

	/**
	 * Option holding the last result.
	 *
	 * @var string
	 */
	const OPTION = 'samomind_details_discovery';

	/**
	 * The most meta keys read per post type.
	 *
	 * @var int
	 */
	const MAX_KEYS = 500;

	/**
	 * Products looked at to learn which tabs a visitor sees.
	 *
	 * @var int
	 */
	const TAB_SAMPLE = 20;

	/**
	 * Taxonomies that are never lists of details: WooCommerce internals,
	 * attributes (sent already), and the language lists of translation
	 * plugins.
	 *
	 * @var string[]
	 */
	const SKIPPED_TAXONOMIES = array(
		'product_type',
		'product_visibility',
		'product_shipping_class',
		'post_format',
		'nav_menu',
		'link_category',
		'language',
		'post_translations',
		'term_language',
		'term_translations',
	);

	/**
	 * The lists that already travel as the item's categories. They are never
	 * also sent as a detail.
	 *
	 * @var string[]
	 */
	const CATEGORY_TAXONOMIES = array( 'product_cat', 'category' );

	/**
	 * Brand lists, in the order the brand is looked for.
	 *
	 * @var string[]
	 */
	const BRAND_TAXONOMIES = array( 'product_brand', 'product_brands', 'pwb-brand', 'yith_product_brand', 'berocket_brand', 'brand', 'brands', 'pa_brand' );

	/**
	 * Fields of known plugins that hold an identifier or the brand: key,
	 * source label, use. Google for WooCommerce, Customer Reviews for
	 * WooCommerce, Yoast, Rank Math and the common GTIN plugins.
	 *
	 * @var array[]
	 */
	const KNOWN_IDENTIFIERS = array(
		'_wc_gla_gtin'         => array( 'Google for WooCommerce', 'GTIN', 'code' ),
		'_wc_gla_mpn'          => array( 'Google for WooCommerce', 'MPN', 'code' ),
		'_wc_gla_brand'        => array( 'Google for WooCommerce', 'Brand', 'text' ),
		'_cr_gtin'             => array( 'Customer Reviews for WooCommerce', 'GTIN', 'code' ),
		'_cr_mpn'              => array( 'Customer Reviews for WooCommerce', 'MPN', 'code' ),
		'_cr_brand'            => array( 'Customer Reviews for WooCommerce', 'Brand', 'text' ),
		'_rank_math_gtin_code' => array( 'Rank Math', 'GTIN', 'code' ),
		'_ean'                 => array( 'WooCommerce', 'EAN', 'code' ),
		'_upc'                 => array( 'WooCommerce', 'UPC', 'code' ),
		'_isbn'                => array( 'WooCommerce', 'ISBN', 'code' ),
		'_gtin'                => array( 'WooCommerce', 'GTIN', 'code' ),
		'_mpn'                 => array( 'WooCommerce', 'MPN', 'code' ),
		'_alg_ean'             => array( 'WooCommerce', 'EAN', 'code' ),
		'hwp_product_gtin'     => array( 'WooCommerce', 'GTIN', 'code' ),
	);

	/**
	 * What the last discovery found, or an empty array before the first one.
	 *
	 * @return  array
	 */
	public function get() {
		$found = get_option( self::OPTION, array() );
		return is_array( $found ) ? $found : array();
	}

	/**
	 * Find things now when nothing was found yet or the plugin was updated
	 * since. Called where discovery may run: the admin and the daily run.
	 *
	 * @return  array
	 */
	public function ensure() {
		$found = $this->get();
		if ( empty( $found ) || ! isset( $found['v'] ) || SAMOMIND_VERSION !== $found['v'] ) {
			return $this->refresh();
		}
		return $found;
	}

	/**
	 * Find things again when the last result is a day old.
	 *
	 * @return  void
	 */
	public function maybe_refresh() {
		$found = $this->get();
		if ( empty( $found ) || ! isset( $found['at'] ) || time() - (int) $found['at'] >= DAY_IN_SECONDS || ! isset( $found['v'] ) || SAMOMIND_VERSION !== $found['v'] ) {
			$this->refresh();
		}
	}

	/**
	 * Look through the shop and keep the result.
	 *
	 * @return  array
	 */
	public function refresh() {
		$found = array(
			'at'    => time(),
			'v'     => SAMOMIND_VERSION,
			'types' => array(),
			'tabs'  => array(),
			'brand' => array(),
		);

		foreach ( SAMOMIND()->content->get_post_types() as $type ) {
			$found['types'][ $type ] = $this->discover_type( $type );
		}
		if ( isset( $found['types']['product'] ) && function_exists( 'wc_get_product' ) ) {
			$found['tabs']  = $this->discover_tabs();
			$found['brand'] = $this->discover_brands();
		}

		update_option( self::OPTION, $found, false );
		return $found;
	}

	/**
	 * Everything found for one post type.
	 *
	 * @param   string $type  Post type.
	 * @return  array
	 */
	private function discover_type( $type ) {
		$object = get_post_type_object( $type );
		$counts = wp_count_posts( $type );
		return array(
			'label'  => $object && isset( $object->labels->name ) ? (string) $object->labels->name : $type,
			'count'  => isset( $counts->publish ) ? (int) $counts->publish : 0,
			'lists'  => $this->discover_lists( $type ),
			'fields' => $this->discover_fields( $type ),
			'tables' => $this->count_tables( $type ),
		);
	}

	/**
	 * The public lists of a post type, with how many items use each and the
	 * two terms used most.
	 *
	 * @param   string $type  Post type.
	 * @return  array  Taxonomy name to label, count and examples.
	 */
	private function discover_lists( $type ) {
		$lists = array();
		foreach ( get_object_taxonomies( $type, 'objects' ) as $taxonomy ) {
			if ( ! self::is_list_taxonomy( $taxonomy ) ) {
				continue;
			}
			$examples = array();
			$terms    = get_terms(
				array(
					'taxonomy'   => $taxonomy->name,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 2,
					'hide_empty' => true,
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$examples[] = SAMOMIND_Details_Rules::plain( $term->name, 40 );
			}
			$lists[ $taxonomy->name ] = array(
				'label'    => isset( $taxonomy->labels->name ) ? (string) $taxonomy->labels->name : $taxonomy->name,
				'count'    => $this->count_with_terms( $taxonomy->name, $type ),
				'examples' => $examples,
			);
		}
		return $lists;
	}

	/**
	 * Whether a taxonomy can be a list of details.
	 *
	 * @param   WP_Taxonomy $taxonomy  Taxonomy object.
	 * @return  bool
	 */
	public static function is_list_taxonomy( $taxonomy ) {
		if ( empty( $taxonomy->public ) && empty( $taxonomy->publicly_queryable ) ) {
			return false;
		}
		return ! in_array( $taxonomy->name, self::SKIPPED_TAXONOMIES, true ) && 0 !== strpos( $taxonomy->name, 'pa_' );
	}

	/**
	 * How many published items of a type have at least one term of a list.
	 *
	 * @param   string $taxonomy  Taxonomy.
	 * @param   string $type      Post type.
	 * @return  int
	 */
	private function count_with_terms( $taxonomy, $type ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one count for the Details screen, kept in an option.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT tr.object_id) FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				WHERE tt.taxonomy = %s AND p.post_type = %s AND p.post_status = 'publish'",
				$taxonomy,
				$type
			)
		);
	}

	/**
	 * The custom fields of a post type: one query, capped, then each key is
	 * given its source, label and bucket.
	 *
	 * @param   string $type  Post type.
	 * @return  array  Key to field details.
	 */
	protected function discover_fields( $type ) {
		$claims = $this->claims( $type );
		$fields = array();

		foreach ( $this->read_meta_keys( $type ) as $row ) {
			$key = (string) $row['k'];
			if ( isset( $claims['alias'] ) && $this->is_alias( $key, $claims['alias'] ) ) {
				continue;
			}
			$example = $this->example( $row['ex'] );
			$claim   = isset( $claims['fields'][ $key ] ) ? $claims['fields'][ $key ] : null;
			$reason  = SAMOMIND_Details_Rules::never_reason( $key );
			if ( '' === $reason && SAMOMIND_Details_Rules::looks_private( (string) $row['ex'] ) ) {
				$reason = 'may hold an email address or a phone number';
			}

			if ( '' !== $reason ) {
				$fields[ $key ] = $this->entry( $key, $claim, $row, $example, 'never', $reason );
				continue;
			}
			if ( null === $claim && SAMOMIND_Details_Rules::is_internal_key( $key ) ) {
				continue;
			}
			$bucket         = null === $claim ? 'choice' : 'known';
			$fields[ $key ] = $this->entry( $key, $claim, $row, $example, $bucket, '' );
		}

		if ( 'product' === $type && function_exists( 'wc_get_product' ) ) {
			$fields = array_merge( $this->platform_fields(), $fields );
		}
		return $fields;
	}

	/**
	 * One field's entry.
	 *
	 * @param   string     $key      Meta key.
	 * @param   array|null $claim    What a known source says about it.
	 * @param   array      $row      The query row.
	 * @param   string     $example  Example value.
	 * @param   string     $bucket   always, known, choice or never.
	 * @param   string     $reason   Why it is never sent.
	 * @return  array
	 */
	private function entry( $key, $claim, array $row, $example, $bucket, $reason ) {
		$label = null !== $claim && '' !== $claim['label'] ? $claim['label'] : ( 'never' === $bucket && '' !== SAMOMIND_Details_Rules::never_label( $key ) ? SAMOMIND_Details_Rules::never_label( $key ) : ucfirst( trim( str_replace( array( '_', '-' ), ' ', preg_replace( '/^_+|^wpcf-/', '', $key ) ) ) ) );
		$entry = array(
			'label'   => SAMOMIND_Details_Rules::plain( $label, 80 ),
			'source'  => null !== $claim ? $claim['source'] : 'Not identified',
			'count'   => (int) $row['c'],
			'example' => 'never' === $bucket ? '' : $example,
			'bucket'  => $bucket,
			'use'     => null !== $claim && isset( $claim['use'] ) ? $claim['use'] : 'text',
			'reason'  => $reason,
		);
		if ( null !== $claim && isset( $claim['acf'] ) ) {
			$entry['acf'] = $claim['acf'];
		}
		return $entry;
	}

	/**
	 * The meta keys of published items of a type, with how many items hold
	 * each and one example value. One query.
	 *
	 * @param   string $type  Post type.
	 * @return  array[]  Rows with k, c and ex.
	 */
	protected function read_meta_keys( $type ) {
		global $wpdb;
		$private = array_merge( array_keys( self::KNOWN_IDENTIFIERS ), array( '_stock', '_low_stock_amount', '_purchase_note', '_downloadable_files', '_downloadable', '_download_limit', '_download_expiry', '_download_type', 'total_sales', '_backorders' ) );
		$holders = implode( ', ', array_fill( 0, count( $private ), '%s' ) );
		$args    = array_merge(
			array( $type, $wpdb->esc_like( '_' ) . '%' ),
			$private,
			array(
				'%' . $wpdb->esc_like( 'cog' ) . '%',
				'%' . $wpdb->esc_like( 'cost' ) . '%',
				'%' . $wpdb->esc_like( 'wholesale' ) . '%',
				'%' . $wpdb->esc_like( 'supplier' ) . '%',
				'%' . $wpdb->esc_like( 'purchase' ) . '%',
				self::MAX_KEYS,
			)
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one grouped read for the Details screen, kept in an option; the placeholders are built from a fixed list.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_key AS k, COUNT(DISTINCT pm.post_id) AS c, MIN(NULLIF(LEFT(pm.meta_value, 200), '')) AS ex
				FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE p.post_type = %s AND p.post_status = 'publish'
				AND ( pm.meta_key NOT LIKE %s OR pm.meta_key IN ( {$holders} ) OR pm.meta_key LIKE %s OR pm.meta_key LIKE %s OR pm.meta_key LIKE %s OR pm.meta_key LIKE %s OR pm.meta_key LIKE %s )
				GROUP BY pm.meta_key ORDER BY c DESC, pm.meta_key ASC LIMIT %d",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * An example value for the screen: short, a list shown as "(list)".
	 *
	 * @param   mixed $raw  Stored value (may be serialized).
	 * @return  string
	 */
	private function example( $raw ) {
		if ( null === $raw || '' === (string) $raw ) {
			return '';
		}
		$value = maybe_unserialize( $raw );
		if ( is_array( $value ) || is_object( $value ) ) {
			return '(list)';
		}
		return SAMOMIND_Details_Rules::plain( $value, 60 );
	}

	/**
	 * Whether a key belongs to a group or repeater field of a form plugin
	 * and is shown as part of it.
	 *
	 * @param   string $key    Meta key.
	 * @param   array  $alias  Parent field names.
	 * @return  bool
	 */
	private function is_alias( $key, array $alias ) {
		foreach ( $alias as $parent ) {
			if ( 0 === strpos( $key, $parent . '_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * WooCommerce's own public product data that is always sent.
	 *
	 * @return  array
	 */
	private function platform_fields() {
		return array(
			'std:weight'     => array(
				'label'   => __( 'Weight', 'samomind-ai-assistant' ),
				'source'  => 'WooCommerce',
				'count'   => $this->count_meta( '_weight' ),
				'example' => '',
				'bucket'  => 'always',
				'use'     => 'text',
				'reason'  => '',
			),
			'std:dimensions' => array(
				'label'   => __( 'Dimensions', 'samomind-ai-assistant' ),
				'source'  => 'WooCommerce',
				'count'   => $this->count_meta( '_length' ),
				'example' => '',
				'bucket'  => 'always',
				'use'     => 'text',
				'reason'  => '',
			),
		);
	}

	/**
	 * How many published products have a non empty value for a meta key.
	 *
	 * @param   string $meta_key  Meta key.
	 * @return  int
	 */
	protected function count_meta( $meta_key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one count for the Details screen, kept in an option.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s AND pm.meta_value <> '' AND p.post_type = 'product' AND p.post_status = 'publish'",
				$meta_key
			)
		);
	}

	/**
	 * What the form and field plugins say about their fields.
	 *
	 * @param   string $type  Post type.
	 * @return  array  fields (key to source, label, use, acf) and alias (parent names).
	 */
	protected function claims( $type ) {
		$fields = array();
		$alias  = array();

		foreach ( self::KNOWN_IDENTIFIERS as $key => $known ) {
			$fields[ $key ] = array(
				'source' => $known[0],
				'label'  => $known[1],
				'use'    => $known[2],
			);
		}
		$fields = array_merge( $fields, $this->claims_acf( $type ) );
		$fields = array_merge( $fields, $this->claims_meta_box( $type ) );
		$fields = array_merge( $fields, $this->claims_pods( $type ) );
		$fields = array_merge( $fields, $this->claims_jet_engine( $type ) );
		$fields = array_merge( $fields, $this->claims_toolset( $type ) );
		$fields = array_merge( $fields, $this->claims_registered( $type ) );

		foreach ( $fields as $key => $claim ) {
			if ( isset( $claim['acf']['type'] ) && in_array( $claim['acf']['type'], array( 'repeater', 'group' ), true ) ) {
				$alias[] = $key;
			}
		}
		return array(
			'fields' => $fields,
			'alias'  => $alias,
		);
	}

	/**
	 * Advanced Custom Fields and Secure Custom Fields. A repeater or group is
	 * one row: its sub field names are kept so its values can be joined.
	 *
	 * @param   string $type  Post type.
	 * @return  array
	 */
	private function claims_acf( $type ) {
		$out = array();
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return $out;
		}
		$skip = array( 'image', 'file', 'gallery', 'relationship', 'post_object', 'page_link', 'user', 'taxonomy', 'link', 'oembed', 'google_map', 'clone', 'flexible_content', 'tab', 'message', 'accordion', 'true_false' );
		foreach ( (array) acf_get_field_groups( array( 'post_type' => $type ) ) as $group ) {
			foreach ( (array) acf_get_fields( $group['key'] ) as $field ) {
				if ( empty( $field['name'] ) || in_array( $field['type'], $skip, true ) ) {
					continue;
				}
				$claim = array(
					'source' => 'ACF',
					'label'  => isset( $field['label'] ) ? (string) $field['label'] : (string) $field['name'],
					'use'    => 'text',
				);
				if ( in_array( $field['type'], array( 'repeater', 'group' ), true ) ) {
					$subs = array();
					foreach ( isset( $field['sub_fields'] ) ? (array) $field['sub_fields'] : array() as $sub ) {
						if ( ! empty( $sub['name'] ) && ! in_array( $sub['type'], $skip, true ) ) {
							$subs[] = (string) $sub['name'];
						}
					}
					$claim['acf'] = array(
						'type' => $field['type'],
						'subs' => $subs,
					);
				}
				$out[ (string) $field['name'] ] = $claim;
			}
		}
		return $out;
	}

	/**
	 * Meta Box.
	 *
	 * @param   string $type  Post type.
	 * @return  array
	 */
	private function claims_meta_box( $type ) {
		$out = array();
		if ( ! function_exists( 'rwmb_get_object_fields' ) ) {
			return $out;
		}
		foreach ( (array) rwmb_get_object_fields( $type, 'post' ) as $id => $field ) {
			if ( isset( $field['type'] ) && in_array( $field['type'], array( 'image', 'image_advanced', 'file', 'file_advanced', 'post', 'user', 'taxonomy', 'group', 'divider', 'heading', 'custom_html' ), true ) ) {
				continue;
			}
			$out[ (string) $id ] = array(
				'source' => 'Meta Box',
				'label'  => isset( $field['name'] ) ? (string) $field['name'] : (string) $id,
				'use'    => 'text',
			);
		}
		return $out;
	}

	/**
	 * Pods.
	 *
	 * @param   string $type  Post type.
	 * @return  array
	 */
	private function claims_pods( $type ) {
		$out = array();
		if ( ! function_exists( 'pods_api' ) ) {
			return $out;
		}
		$pod = pods_api()->load_pod( array( 'name' => $type ) );
		foreach ( is_array( $pod ) && isset( $pod['fields'] ) ? (array) $pod['fields'] : array() as $name => $field ) {
			if ( isset( $field['type'] ) && in_array( $field['type'], array( 'file', 'pick', 'avatar', 'oembed', 'code', 'password' ), true ) ) {
				continue;
			}
			$out[ (string) $name ] = array(
				'source' => 'Pods',
				'label'  => isset( $field['label'] ) ? (string) $field['label'] : (string) $name,
				'use'    => 'text',
			);
		}
		return $out;
	}

	/**
	 * JetEngine.
	 *
	 * @param   string $type  Post type.
	 * @return  array
	 */
	private function claims_jet_engine( $type ) {
		$out = array();
		if ( ! function_exists( 'jet_engine' ) || ! is_object( jet_engine() ) || ! isset( jet_engine()->meta_boxes ) || ! method_exists( jet_engine()->meta_boxes, 'get_fields_for_context' ) ) {
			return $out;
		}
		foreach ( (array) jet_engine()->meta_boxes->get_fields_for_context( 'post_type', $type ) as $field ) {
			if ( empty( $field['name'] ) || ( isset( $field['type'] ) && in_array( $field['type'], array( 'media', 'gallery', 'repeater', 'posts', 'html', 'iconpicker', 'wysiwyg_none' ), true ) ) ) {
				continue;
			}
			$out[ (string) $field['name'] ] = array(
				'source' => 'JetEngine',
				'label'  => isset( $field['title'] ) ? (string) $field['title'] : (string) $field['name'],
				'use'    => 'text',
			);
		}
		return $out;
	}

	/**
	 * Toolset Types: its fields are stored with the "wpcf-" prefix.
	 *
	 * @param   string $type  Post type.
	 * @return  array
	 */
	private function claims_toolset( $type ) {
		unset( $type );
		$out    = array();
		$fields = get_option( 'wpcf-fields', array() );
		if ( ! is_array( $fields ) ) {
			return $out;
		}
		foreach ( $fields as $slug => $field ) {
			if ( ! is_array( $field ) || ( isset( $field['type'] ) && in_array( $field['type'], array( 'image', 'file', 'embed', 'skype', 'email', 'phone' ), true ) ) ) {
				continue;
			}
			$out[ 'wpcf-' . $slug ] = array(
				'source' => 'Toolset',
				'label'  => isset( $field['name'] ) ? (string) $field['name'] : (string) $slug,
				'use'    => 'text',
			);
		}
		return $out;
	}

	/**
	 * Meta a plugin registered for the REST API with register_post_meta.
	 *
	 * @param   string $type  Post type.
	 * @return  array
	 */
	private function claims_registered( $type ) {
		$out = array();
		foreach ( (array) get_registered_meta_keys( 'post', $type ) as $key => $args ) {
			if ( empty( $args['show_in_rest'] ) || ( isset( $args['type'] ) && in_array( $args['type'], array( 'object', 'array' ), true ) ) ) {
				continue;
			}
			$out[ (string) $key ] = array(
				'source' => 'WordPress',
				'label'  => ! empty( $args['description'] ) ? (string) $args['description'] : '',
				'use'    => 'text',
			);
		}
		return $out;
	}

	/**
	 * How many published items of a type carry at least one specification
	 * table. Read from the stored content, in small pages; a table shortcode
	 * counts as a table.
	 *
	 * @param   string $type  Post type.
	 * @return  int
	 */
	private function count_tables( $type ) {
		global $wpdb;
		$found = 0;
		$after = 0;
		$got   = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a paged read of stored content for one count kept in an option.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts}
					WHERE post_type = %s AND post_status = 'publish' AND ID > %d
					AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s )
					ORDER BY ID ASC LIMIT 200",
					$type,
					$after,
					'%' . $wpdb->esc_like( '<table' ) . '%',
					'%' . $wpdb->esc_like( '[table ' ) . '%',
					'%' . $wpdb->esc_like( '[tablepress' ) . '%'
				)
			);
			foreach ( (array) $rows as $row ) {
				$after = (int) $row->ID;
				if ( false !== strpos( $row->post_content, '[table ' ) || false !== strpos( $row->post_content, '[tablepress' ) || ! empty( SAMOMIND_Details_Rules::parse_tables( $row->post_content, '', 1 ) ) ) {
					++$found;
				}
			}
			$got = is_array( $rows ) ? count( $rows ) : 0;
		} while ( 200 === $got );
		return $found;
	}

	/**
	 * The product page tabs a visitor sees, read on a sample of products, with
	 * the plugin or theme that added each.
	 *
	 * @return  array  Tab id to title, by, seen and sampled.
	 */
	private function discover_tabs() {
		$ids   = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'posts_per_page'   => self::TAB_SAMPLE,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		$tabs  = array();
		$total = count( $ids );
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$list = SAMOMIND_Catalog::as_guest(
				function () use ( $post ) {
					return SAMOMIND()->details->tabs_for( $post );
				}
			);
			foreach ( $list as $tab_id => $tab ) {
				if ( ! isset( $tabs[ $tab_id ] ) ) {
					$tabs[ $tab_id ] = array(
						'title'   => SAMOMIND_Details_Rules::plain( isset( $tab['title'] ) ? $tab['title'] : $tab_id, SAMOMIND_Details_Rules::MAX_TAB_TITLE ),
						'by'      => $this->added_by( isset( $tab['callback'] ) ? $tab['callback'] : null ),
						'seen'    => 0,
						'sampled' => $total,
					);
				}
				++$tabs[ $tab_id ]['seen'];
			}
		}
		return $tabs;
	}

	/**
	 * The name of the plugin or theme that holds a callback.
	 *
	 * @param   mixed $callback  A callable.
	 * @return  string
	 */
	private function added_by( $callback ) {
		try {
			if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
				$reflection = new ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$reflection = new ReflectionMethod( $callback );
			} elseif ( is_object( $callback ) && ! $callback instanceof Closure && method_exists( $callback, '__invoke' ) ) {
				$reflection = new ReflectionMethod( $callback, '__invoke' );
			} elseif ( is_string( $callback ) || $callback instanceof Closure ) {
				$reflection = new ReflectionFunction( $callback );
			} else {
				return __( 'Not identified', 'samomind-ai-assistant' );
			}
			$file = (string) $reflection->getFileName();
		} catch ( ReflectionException $e ) {
			return __( 'Not identified', 'samomind-ai-assistant' );
		}
		return $this->owner_of_file( $file );
	}

	/**
	 * The plugin, theme or WordPress part a file belongs to.
	 *
	 * @param   string $file  Absolute path.
	 * @return  string
	 */
	private function owner_of_file( $file ) {
		$file = wp_normalize_path( $file );
		$dir  = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		if ( 0 === strpos( $file, $dir ) ) {
			$slug = strtok( substr( $file, strlen( $dir ) ), '/' );
			if ( 'woocommerce' === $slug ) {
				return 'WooCommerce';
			}
			if ( function_exists( 'get_plugins' ) ) {
				foreach ( get_plugins() as $path => $data ) {
					if ( 0 === strpos( $path, $slug . '/' ) && ! empty( $data['Name'] ) ) {
						return (string) $data['Name'];
					}
				}
			}
			return (string) $slug;
		}
		$must_use = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/';
		if ( 0 === strpos( $file, $must_use ) ) {
			return str_replace( array( '-', '_' ), ' ', ucfirst( basename( substr( $file, strlen( $must_use ) ), '.php' ) ) );
		}
		if ( 0 === strpos( $file, wp_normalize_path( ABSPATH ) . 'wp-' ) ) {
			return 'WordPress';
		}
		$themes = wp_normalize_path( get_theme_root() ) . '/';
		if ( 0 === strpos( $file, $themes ) ) {
			$slug  = strtok( substr( $file, strlen( $themes ) ), '/' );
			$theme = wp_get_theme( (string) $slug );
			return $theme->exists() ? (string) $theme->get( 'Name' ) : (string) $slug;
		}
		return __( 'Not identified', 'samomind-ai-assistant' );
	}

	/**
	 * The brand lists the shop has, with how many products use each, so the
	 * owner can pick the right one.
	 *
	 * @return  array  Taxonomy name to label, count and examples.
	 */
	private function discover_brands() {
		$brands = array();
		foreach ( self::BRAND_TAXONOMIES as $name ) {
			if ( ! taxonomy_exists( $name ) ) {
				continue;
			}
			$taxonomy = get_taxonomy( $name );
			$count    = $this->count_with_terms( $name, 'product' );
			if ( $count < 1 ) {
				continue;
			}
			$examples = array();
			$terms    = get_terms(
				array(
					'taxonomy'   => $name,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 3,
					'hide_empty' => true,
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$examples[] = SAMOMIND_Details_Rules::plain( $term->name, 40 );
			}
			$brands[ $name ] = array(
				'label'    => isset( $taxonomy->labels->name ) ? (string) $taxonomy->labels->name : $name,
				'count'    => $count,
				'examples' => $examples,
			);
		}
		return $brands;
	}
}
