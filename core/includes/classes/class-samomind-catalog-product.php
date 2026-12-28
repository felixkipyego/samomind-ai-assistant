<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Catalog_Product
 *
 * The `catalog` part of a product document and the same data for the live
 * check (docs/CATALOG_CONTRACT.md 5.3 and 5.4). Everything is plain data, as
 * a logged-out visitor sees it: callers run it inside
 * SAMOMIND_Catalog::as_guest(). No HTML, no stock quantity, no role price.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Catalog_Product
 * @since       0.4.2
 */
class SAMOMIND_Catalog_Product {

	/**
	 * Product types that get a catalog part. Any other type (subscription,
	 * bundle, composite and so on) is sent as text only.
	 *
	 * @var string[]
	 */
	const TYPES = array( 'simple', 'variable', 'grouped', 'external' );

	const MAX_VARIANTS   = 100;
	const MAX_BANDS      = 12;
	const MAX_ATTRIBUTES = 30;
	const MAX_VALUES     = 20;
	const MAX_OPTIONS    = 10;
	const MAX_CHARS      = 80;
	const MAX_TAGS       = 20;
	const MAX_PATH       = 10;
	const MIN_IMAGE_PX   = 328;

	/**
	 * WooCommerce's own default for a maximum quantity (QuantityLimits).
	 *
	 * @var int
	 */
	const DEFAULT_MAX = 9999;

	/**
	 * Build the catalog part for a product, or null when it has none: a type
	 * the contract does not cover, a shop that cannot build it, or an object
	 * over the size limit. The text push still goes in every one of those.
	 *
	 * @since   0.4.2
	 * @param   WC_Product|mixed $product  Product.
	 * @return  array|null
	 */
	public static function build( $product ) {
		if ( ! $product instanceof WC_Product || ! in_array( $product->get_type(), self::TYPES, true ) ) {
			return null;
		}
		$availability = self::availability( $product );
		if ( null === $availability ) {
			return null;
		}

		$type      = $product->get_type();
		$prices    = self::prices( $product );
		$qty_rules = self::qty_rules( $product );
		$breaks    = SAMOMIND_Catalog_Tiers::breaks( $product );

		$attributes = self::attributes( $product );
		$options    = array();
		$variants   = array();
		$truncated  = false;
		if ( 'variable' === $type ) {
			$options   = self::options( $product, $attributes );
			$result    = self::variants( $product, $attributes, $options );
			$variants  = $result['variants'];
			$truncated = $result['truncated'];
			$options   = $result['options'];

			// A variant that has the product's breaks sends none; one that differs sends its own.
			$combined = SAMOMIND_Catalog_Tiers::combine( $breaks, array_column( $variants, 'breaks', 'id' ) );
			$breaks   = $combined['product'];
			foreach ( $variants as $index => $variant ) {
				$variants[ $index ]['breaks'] = $combined['variants'][ $variant['id'] ];
			}
		}

		$part = array(
			'v'                  => 1,
			'type'               => $type,
			'price'              => $prices['price'],
			'regular_price'      => $prices['regular_price'],
			'sale_price'         => $prices['sale_price'],
			'price_on_request'   => $prices['price_on_request'],
			'availability'       => $availability,
			'brand'              => self::brand( $product ),
			'category_path'      => self::category_path( $product ),
			'tags'               => self::tags( $product ),
			'sku'                => self::text_or_null( $product->get_sku(), 100 ),
			'gtin'               => self::gtin( $product ),
			'position'           => (int) $product->get_menu_order(),
			'image_url'          => self::image_url( (int) $product->get_image_id() ),
			'attributes'         => array_map(
				function ( $attribute ) {
					return array(
						'name'      => $attribute['name'],
						'slug'      => $attribute['slug'],
						'values'    => $attribute['values'],
						'variation' => $attribute['variation'],
					);
				},
				$attributes
			),
			'options'            => $options,
			'variants'           => $variants,
			'qty_rules'          => $qty_rules,
			'breaks'             => $breaks,
			'pricing_plugin'     => SAMOMIND_Catalog_Tiers::detect(),
			'variants_truncated' => $truncated,
		);

		// Every category of the product, only after Samomind offered them (0.5.0).
		if ( SAMOMIND()->details->paths_accepted() ) {
			$paths = SAMOMIND()->details->category_paths( $product );
			if ( ! empty( $paths ) ) {
				$part['category_paths'] = $paths;
			}
		}

		// A product that has no readable quantity rule sends none, rather than a guess (A1).
		if ( null === $qty_rules ) {
			unset( $part['qty_rules'] );
		}

		if ( strlen( (string) wp_json_encode( $part ) ) > SAMOMIND_Catalog::MAX_BYTES ) {
			return null;
		}
		return $part;
	}

	/**
	 * The live data of a product (contract 5.7): current prices, availability,
	 * quantity rules and breaks, and the same for each variation, as a
	 * guest sees them now. Only what changes between syncs; nothing else.
	 *
	 * @since   0.4.2
	 * @param   WC_Product|mixed $product  Product.
	 * @return  array|null  Null for a type without a catalog part.
	 */
	public static function live( $product ) {
		if ( ! $product instanceof WC_Product || ! in_array( $product->get_type(), self::TYPES, true ) ) {
			return null;
		}
		$availability = self::availability( $product );
		if ( null === $availability ) {
			return null;
		}

		$prices    = self::prices( $product );
		$breaks    = SAMOMIND_Catalog_Tiers::breaks( $product );
		$variants  = array();
		$variant_b = array();
		if ( $product->is_type( 'variable' ) ) {
			$ids = array_slice( array_map( 'intval', (array) $product->get_visible_children() ), 0, self::MAX_VARIANTS );
			self::prime( $ids );
			foreach ( $ids as $id ) {
				$variation = wc_get_product( $id );
				if ( ! $variation instanceof WC_Product_Variation ) {
					continue;
				}
				$state = self::availability( $variation );
				if ( null === $state ) {
					continue;
				}
				$own              = self::variation_prices( $variation );
				$variant_b[ $id ] = SAMOMIND_Catalog_Tiers::breaks( $variation );
				$variants[]       = array(
					'id'            => (string) $id,
					'price'         => $own['price'],
					'regular_price' => $own['regular_price'],
					'sale_price'    => $own['sale_price'],
					'availability'  => $state,
					'breaks'        => null,
				);
			}
			$combined = SAMOMIND_Catalog_Tiers::combine( $breaks, $variant_b );
			$breaks   = $combined['product'];
			foreach ( $variants as $index => $variant ) {
				$variants[ $index ]['breaks'] = $combined['variants'][ (int) $variant['id'] ];
			}
			SAMOMIND_Content::release_runtime_cache();
		}

		$item  = array(
			'price'         => $prices['price'],
			'regular_price' => $prices['regular_price'],
			'sale_price'    => $prices['sale_price'],
			'availability'  => $availability,
		);
		$rules = self::qty_rules( $product );
		if ( null !== $rules ) {
			$item['qty_rules'] = $rules;
		}
		$item['breaks']   = $breaks;
		$item['variants'] = $variants;
		return $item;
	}

	/**
	 * Read the posts and meta of some variations in two queries, so building
	 * each one afterwards is served from the cache (a hundred variations of
	 * a product would otherwise cost a few queries each).
	 *
	 * @since   0.4.2
	 * @param   int[] $ids  Post ids.
	 * @return  void
	 */
	private static function prime( array $ids ) {
		if ( ! empty( $ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}
	}

	/**
	 * Stock status as the contract names it. No quantity, ever.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product or variation.
	 * @return  string|null  in_stock, out_of_stock, backorder, or null for a status this plugin does not know.
	 */
	public static function availability( $product ) {
		$map    = array(
			'instock'     => 'in_stock',
			'outofstock'  => 'out_of_stock',
			'onbackorder' => 'backorder',
		);
		$status = (string) $product->get_stock_status();
		return isset( $map[ $status ] ) ? $map[ $status ] : null;
	}

	/**
	 * A price as a decimal string: a dot, no symbol, no separators, rounded to
	 * the shop's decimals.
	 *
	 * @since   0.4.2
	 * @param   float|string $amount  Amount.
	 * @return  string
	 */
	public static function decimal( $amount ) {
		return (string) wc_format_decimal( $amount, wc_get_price_decimals() );
	}

	/**
	 * The price of a product as a guest sees it at quantity 1: the display
	 * function applies the shop's tax display setting.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product or variation.
	 * @return  array  price, regular_price, sale_price (strings or null), price_on_request.
	 */
	public static function prices( $product ) {
		$none = array(
			'price'            => null,
			'regular_price'    => null,
			'sale_price'       => null,
			'price_on_request' => false,
		);

		if ( $product->is_type( 'grouped' ) ) {
			// A group has no price of its own: a range is not a price.
			return $none;
		}

		$hidden = '' === trim( wp_strip_all_tags( (string) $product->get_price_html() ) ) || '' === (string) $product->get_price();
		if ( $hidden ) {
			$none['price_on_request'] = true;
			return $none;
		}

		if ( $product->is_type( 'variable' ) ) {
			$low     = $product->get_variation_price( 'min', true );
			$regular = $product->get_variation_regular_price( 'min', true );
			if ( '' === (string) $low ) {
				$none['price_on_request'] = true;
				return $none;
			}
			// Which variation is on sale is told by the variants, so the product itself has no sale price.
			$none['price']         = self::decimal( $low );
			$none['regular_price'] = '' === (string) $regular ? null : self::decimal( $regular );
			return $none;
		}

		return array(
			'price'            => self::decimal( wc_get_price_to_display( $product ) ),
			'regular_price'    => self::regular_price( $product ),
			'sale_price'       => self::sale_price( $product ),
			'price_on_request' => false,
		);
	}

	/**
	 * Prices of one variation, as a guest sees them.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $variation  Variation.
	 * @return  array  price, regular_price, sale_price.
	 */
	public static function variation_prices( $variation ) {
		if ( '' === (string) $variation->get_price() ) {
			return array(
				'price'         => null,
				'regular_price' => null,
				'sale_price'    => null,
			);
		}
		return array(
			'price'         => self::decimal( wc_get_price_to_display( $variation ) ),
			'regular_price' => self::regular_price( $variation ),
			'sale_price'    => self::sale_price( $variation ),
		);
	}

	/**
	 * The regular price, displayed, or null when there is none.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product or variation.
	 * @return  string|null
	 */
	private static function regular_price( $product ) {
		$regular = (string) $product->get_regular_price();
		return '' === $regular ? null : self::decimal( wc_get_price_to_display( $product, array( 'price' => $regular ) ) );
	}

	/**
	 * The sale price, only while the sale is active now (WooCommerce checks
	 * the sale dates in is_on_sale()).
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product or variation.
	 * @return  string|null
	 */
	private static function sale_price( $product ) {
		$sale = (string) $product->get_sale_price();
		if ( '' === $sale || ! $product->is_on_sale() ) {
			return null;
		}
		return self::decimal( wc_get_price_to_display( $product, array( 'price' => $sale ) ) );
	}

	/**
	 * Minimum, maximum and step the way the Store API computes them
	 * (Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits,
	 * get_add_to_cart_limits()), so a min/max plugin that uses
	 * WooCommerce's quantity filters is covered.
	 *
	 * WooCommerce caps the maximum by the stock level and defaults it to
	 * 9999. The limits are read on a copy of the product that does not manage
	 * stock, so the stock level cannot reach the answer; then a maximum below
	 * the default can only come from a rule (sold individually, or a plugin's
	 * filter). A maximum that equals the stock level is not trusted.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product or variation.
	 * @return  array|null  min, max, step; null when no rule can be read for sure.
	 */
	public static function qty_rules( $product ) {
		$rules = array(
			'min'  => 1,
			'max'  => null,
			'step' => 1,
		);

		if ( ! class_exists( '\Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits' ) ) {
			// Older WooCommerce: "no rules" only when nothing could set one.
			$ruled = $product->is_sold_individually()
				|| has_filter( 'woocommerce_quantity_input_min' )
				|| has_filter( 'woocommerce_quantity_input_max' )
				|| has_filter( 'woocommerce_quantity_input_step' )
				|| has_filter( 'woocommerce_quantity_input_args' );
			return $ruled ? null : $rules;
		}

		// A copy: nothing is saved, and the original keeps its stock settings.
		$copy = clone $product;
		$copy->set_manage_stock( false );
		$stock = $product->managing_stock() ? $product->get_stock_quantity() : null;

		try {
			$limits = ( new \Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits() )->get_add_to_cart_limits( $copy );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! is_array( $limits ) || ! isset( $limits['minimum'], $limits['maximum'], $limits['multiple_of'] ) ) {
			return null;
		}

		$min  = self::whole( $limits['minimum'] );
		$step = self::whole( $limits['multiple_of'] );
		$max  = self::whole( $limits['maximum'] );
		if ( null === $min || null === $step || null === $max || $min < 1 || $step < 1 ) {
			return null;
		}

		$rules['min']  = $min;
		$rules['step'] = $step;
		$from_a_rule   = $max < self::DEFAULT_MAX && ( null === $stock || (int) $stock !== $max );
		$rules['max']  = $from_a_rule ? $max : null;
		return $rules;
	}

	/**
	 * A whole number from a number WooCommerce returned, or null.
	 *
	 * @since   0.4.2
	 * @param   mixed $value  Number.
	 * @return  int|null
	 */
	private static function whole( $value ) {
		if ( ! is_numeric( $value ) || (float) (int) $value !== (float) $value ) {
			return null;
		}
		return (int) $value;
	}

	/**
	 * Plain text, no markup or control characters, at most $max characters,
	 * or null when nothing is left.
	 *
	 * @since   0.4.2
	 * @param   mixed $value  Text from the shop.
	 * @param   int   $max    Length limit.
	 * @return  string|null
	 */
	public static function text_or_null( $value, $max = self::MAX_CHARS ) {
		$text = trim( (string) preg_replace( '/[\p{C}\s]+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) ) );
		return '' === $text ? null : mb_substr( $text, 0, $max, 'UTF-8' );
	}

	/**
	 * The product's brand: the owner's choice, WooCommerce's brand list, the
	 * shop's own brand list or the brand attribute (SAMOMIND_Details).
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product.
	 * @return  string|null
	 */
	private static function brand( $product ) {
		return SAMOMIND()->details->brand_for( $product );
	}

	/**
	 * One primary category path, most general first: the deepest category the
	 * product is in, with its ancestors.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product.
	 * @return  string[]
	 */
	private static function category_path( $product ) {
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return array();
		}

		$best      = null;
		$best_path = array();
		foreach ( $terms as $term ) {
			$chain = array_reverse( array_map( 'intval', get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) ) );
			if ( null === $best || count( $chain ) > count( $best_path ) ) {
				$best      = $term;
				$best_path = $chain;
			}
		}

		$names = array();
		foreach ( array_merge( $best_path, array( (int) $best->term_id ) ) as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );
			$name = $term instanceof WP_Term ? self::text_or_null( $term->name, 100 ) : null;
			if ( null !== $name ) {
				$names[] = $name;
			}
		}
		return array_slice( $names, 0, self::MAX_PATH );
	}

	/**
	 * Tag names.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product.
	 * @return  string[]
	 */
	private static function tags( $product ) {
		$terms = get_the_terms( $product->get_id(), 'product_tag' );
		$tags  = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$name = self::text_or_null( $term->name );
			if ( null !== $name && ! in_array( $name, $tags, true ) ) {
				$tags[] = $name;
			}
		}
		return array_slice( $tags, 0, self::MAX_TAGS );
	}

	/**
	 * The GTIN WooCommerce keeps in global_unique_id (WooCommerce 9.2 and
	 * later): digits and dashes only, else null.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product.
	 * @return  string|null
	 */
	private static function gtin( $product ) {
		if ( ! method_exists( $product, 'get_global_unique_id' ) ) {
			return null;
		}
		$gtin = trim( (string) $product->get_global_unique_id() );
		return ( '' !== $gtin && strlen( $gtin ) <= 64 && 1 === preg_match( '/^[0-9-]+$/', $gtin ) ) ? $gtin : null;
	}

	/**
	 * The registered size to use: the smallest that is at least 328 px wide,
	 * else the largest there is. "full" is the original file.
	 *
	 * @since   0.4.2
	 * @param   array $sizes       Size name => width in pixels.
	 * @param   int   $full_width  Width of the original.
	 * @return  string|null  A size name, "full", or null when there is nothing.
	 */
	public static function pick_size( array $sizes, $full_width ) {
		if ( (int) $full_width > 0 ) {
			$sizes['full'] = (int) $full_width;
		}
		$sizes = array_filter(
			array_map( 'intval', $sizes ),
			function ( $width ) {
				return $width > 0;
			}
		);
		if ( empty( $sizes ) ) {
			return null;
		}

		$enough = array_filter(
			$sizes,
			function ( $width ) {
				return $width >= self::MIN_IMAGE_PX;
			}
		);
		if ( ! empty( $enough ) ) {
			asort( $enough, SORT_NUMERIC );
			return (string) key( $enough );
		}
		arsort( $sizes, SORT_NUMERIC );
		return (string) key( $sizes );
	}

	/**
	 * The address of an attachment at the size pick_size() chooses: https, or
	 * null.
	 *
	 * @since   0.4.2
	 * @param   int $image_id  Attachment id.
	 * @return  string|null
	 */
	public static function image_url( $image_id ) {
		if ( $image_id < 1 ) {
			return null;
		}
		$meta  = wp_get_attachment_metadata( $image_id );
		$sizes = array();
		if ( is_array( $meta ) && isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $name => $size ) {
				if ( isset( $size['width'] ) ) {
					$sizes[ (string) $name ] = (int) $size['width'];
				}
			}
		}
		$name = self::pick_size( $sizes, is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 0 );
		if ( null === $name ) {
			return SAMOMIND_Content::safe_image_url( wp_get_attachment_url( $image_id ) );
		}
		$url = 'full' === $name ? wp_get_attachment_url( $image_id ) : wp_get_attachment_image_url( $image_id, $name );
		return SAMOMIND_Content::safe_image_url( is_string( $url ) ? $url : null );
	}

	/**
	 * The attributes the shop shows, in the shop's order, within the limits.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product.
	 * @return  array[]  Each: name, slug, values, variation, key (the variation meta key), names (slug => display value).
	 */
	private static function attributes( $product ) {
		$list = array();
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}
			if ( ! $attribute->get_visible() && ! $attribute->get_variation() ) {
				continue;
			}

			$raw   = $attribute->get_name();
			$names = array();
			if ( $attribute->is_taxonomy() ) {
				foreach ( (array) wc_get_product_terms( $product->get_id(), $raw, array( 'fields' => 'all' ) ) as $term ) {
					$display = self::text_or_null( $term->name );
					if ( null !== $display ) {
						$names[ (string) $term->slug ] = $display;
					}
				}
			} else {
				foreach ( $attribute->get_options() as $option ) {
					$display = self::text_or_null( $option );
					if ( null !== $display ) {
						$names[ (string) $option ] = $display;
					}
				}
			}

			$label = self::text_or_null( wc_attribute_label( $raw, $product ) );
			if ( null === $label || empty( $names ) ) {
				continue;
			}
			$list[] = array(
				'name'      => $label,
				'slug'      => (string) ( $attribute->is_taxonomy() ? $raw : sanitize_title( $raw ) ),
				'values'    => array_slice( array_values( array_unique( $names ) ), 0, self::MAX_VALUES ),
				'variation' => (bool) $attribute->get_variation(),
				'key'       => sanitize_title( $raw ),
				'names'     => $names,
			);
		}
		return array_slice( $list, 0, self::MAX_ATTRIBUTES );
	}

	/**
	 * The variation options with their values, in the shop's order: only the
	 * values some visible variation uses (an "Any" variation uses them all).
	 *
	 * @since   0.4.2
	 * @param   WC_Product_Variable $product     Variable product.
	 * @param   array[]             $attributes  Output of attributes().
	 * @return  array[]  Each: name, values.
	 */
	private static function options( $product, array $attributes ) {
		$used    = (array) $product->get_variation_attributes();
		$options = array();
		foreach ( $attributes as $attribute ) {
			if ( ! $attribute['variation'] ) {
				continue;
			}
			$slugs = array();
			foreach ( $used as $name => $values ) {
				if ( sanitize_title( (string) $name ) === $attribute['key'] ) {
					$slugs = (array) $values;
				}
			}
			$values = array();
			foreach ( $attribute['names'] as $slug => $display ) {
				if ( in_array( (string) $slug, array_map( 'strval', $slugs ), true ) && ! in_array( $display, $values, true ) ) {
					$values[] = $display;
				}
			}
			$options[] = array(
				'name'   => $attribute['name'],
				'values' => array_slice( $values, 0, self::MAX_VALUES ),
			);
		}
		return $options;
	}

	/**
	 * The variants: the first 100 visible children by menu order, read in a
	 * batch of ids and built one at a time (get_available_variations() is
	 * not used: it is heavy and builds HTML).
	 *
	 * A variation with an "Any" value sends null for that option, and the
	 * option lists every value the product allows, with the shop's own
	 * slugs and add-to-cart key when each value has one (contract 5.11). When
	 * an open option cannot be listed in full (no values, over 20 values, or
	 * the product has over 10 options) the product sends no variants, as
	 * before 0.7.0. A variant whose value is not in the (capped) options is
	 * left out and the product is marked truncated.
	 *
	 * @since   0.4.2
	 * @param   WC_Product_Variable $product     Variable product.
	 * @param   array[]             $attributes  Output of attributes().
	 * @param   array[]             $options     Output of options().
	 * @return  array  variants, truncated, options.
	 */
	private static function variants( $product, array $attributes, array $options ) {
		$ids       = array_map( 'intval', (array) $product->get_visible_children() );
		$truncated = count( $ids ) > self::MAX_VARIANTS;
		$ids       = array_slice( $ids, 0, self::MAX_VARIANTS );
		self::prime( $ids );

		$option_names = array();
		foreach ( $attributes as $attribute ) {
			if ( $attribute['variation'] ) {
				$option_names[ $attribute['key'] ] = $attribute;
			}
		}
		$allowed = array();
		foreach ( $options as $option ) {
			$allowed[ $option['name'] ] = $option['values'];
		}

		$variants = array();
		$open     = array();
		foreach ( $ids as $id ) {
			$variation = wc_get_product( $id );
			if ( ! $variation instanceof WC_Product_Variation ) {
				continue;
			}

			$chosen = array();
			$left   = array();
			$any    = false;
			$set    = (array) $variation->get_attributes();
			foreach ( $option_names as $attribute ) {
				$value = isset( $set[ $attribute['key'] ] ) ? (string) $set[ $attribute['key'] ] : '';
				if ( '' === $value ) {
					if ( ! self::listable( $attribute, $allowed, count( $option_names ) ) ) {
						$any = true;
						break;
					}
					$chosen[ $attribute['name'] ] = null;
					$left[ $attribute['key'] ]    = $attribute;
					continue;
				}
				// A taxonomy attribute keeps the slug, a custom one the text.
				$display = isset( $attribute['names'][ $value ] ) ? $attribute['names'][ $value ] : self::text_or_null( $value );
				if ( null === $display ) {
					$any = true;
					break;
				}
				$chosen[ $attribute['name'] ] = $display;
			}
			if ( $any ) {
				// An option that cannot be listed in full (or a value that cannot be shown): send the product without variants.
				return array(
					'variants'  => array(),
					'truncated' => false,
					'options'   => $options,
				);
			}

			$inside = true;
			foreach ( $chosen as $name => $display ) {
				if ( null === $display ) {
					continue;
				}
				if ( ! isset( $allowed[ $name ] ) || ! in_array( $display, $allowed[ $name ], true ) ) {
					$inside = false;
				}
			}
			if ( ! $inside ) {
				$truncated = true;
				continue;
			}

			$availability = self::availability( $variation );
			$url          = (string) $variation->get_permalink();
			if ( null === $availability || 0 !== strpos( $url, 'https://' ) ) {
				$truncated = true;
				continue;
			}

			// Only a variant that is sent makes its open options "open".
			$open       = array_merge( $open, $left );
			$prices     = self::variation_prices( $variation );
			$variants[] = array(
				'id'            => (string) $id,
				'sku'           => self::text_or_null( $variation->get_sku(), 100 ),
				'url'           => $url,
				'image_url'     => self::image_url( (int) $variation->get_image_id( 'edit' ) ),
				'options'       => $chosen,
				'price'         => $prices['price'],
				'regular_price' => $prices['regular_price'],
				'sale_price'    => $prices['sale_price'],
				'availability'  => $availability,
				'qty_rules'     => self::qty_rules( $variation ),
				'breaks'        => SAMOMIND_Catalog_Tiers::breaks( $variation ),
			);
		}

		SAMOMIND_Content::release_runtime_cache();
		return array(
			'variants'  => $variants,
			'truncated' => $truncated,
			'options'   => self::describe_open( $options, $open ),
		);
	}

	/**
	 * Whether an option a variation leaves open can be sent as null: the
	 * product must list every value it allows, within the limits.
	 *
	 * @since   0.7.0
	 * @param   array   $attribute  One entry of attributes().
	 * @param   array[] $allowed    Option name => listed values.
	 * @param   int     $count      Number of variation options of the product.
	 * @return  bool
	 */
	private static function listable( array $attribute, array $allowed, $count ) {
		if ( $count > self::MAX_OPTIONS || empty( $allowed[ $attribute['name'] ] ) ) {
			return false;
		}
		$every = count( array_unique( $attribute['names'] ) );
		return $every <= self::MAX_VALUES && count( $allowed[ $attribute['name'] ] ) === $every;
	}

	/**
	 * Add the shop's own value for each listed value ("slugs") and the
	 * add-to-cart key ("param") to the options a variant leaves open, each
	 * only when it is complete. Other options are left as they were.
	 *
	 * @since   0.7.0
	 * @param   array[] $options  Output of options().
	 * @param   array[] $open     Attributes some variant leaves open, by key.
	 * @return  array[]
	 */
	private static function describe_open( array $options, array $open ) {
		foreach ( $options as $index => $option ) {
			foreach ( $open as $attribute ) {
				if ( $attribute['name'] !== $option['name'] ) {
					continue;
				}
				$slugs = array();
				foreach ( $option['values'] as $display ) {
					$slug = array_search( $display, $attribute['names'], true );
					if ( false === $slug || '' === (string) $slug || mb_strlen( (string) $slug, 'UTF-8' ) > self::MAX_CHARS ) {
						$slugs = array();
						break;
					}
					$slugs[] = (string) $slug;
				}
				if ( count( $slugs ) === count( $option['values'] ) ) {
					$options[ $index ]['slugs'] = $slugs;
				}
				$param = 'attribute_' . $attribute['key'];
				if ( 1 === preg_match( '/\A[A-Za-z0-9_-]+\z/', $attribute['key'] ) ) {
					$options[ $index ]['param'] = $param;
				}
			}
		}
		return $options;
	}
}
