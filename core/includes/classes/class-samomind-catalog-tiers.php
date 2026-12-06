<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SAMOMIND_Catalog_Tiers
 *
 * Quantity price tiers (the `breaks` of docs/CATALOG_CONTRACT.md 5.3) read
 * from two plugins, each from its own stored data:
 *
 *  - Tiered Pricing Table for WooCommerce (tested 8.4.11 up to 9.0): the
 *    highest tier at or below the quantity prices ALL units, so
 *    whole_order.
 *  - WPC Price by Quantity (tested 5.5.1 up to 6.0): the rule's method
 *    "volume" is whole_order, "tiered" is per_band.
 *
 * Only what a logged-out visitor can see is read. A tier set for a role, a
 * wholesale group or a customer is dropped. Data that cannot be read with
 * certainty gives no breaks at all, never a guess.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Catalog_Tiers
 * @since       0.4.2
 */
class SAMOMIND_Catalog_Tiers {

	const TIERED_PRICING_TABLE  = 'tiered_pricing_table';
	const WPC_PRICE_BY_QUANTITY = 'wpc_price_by_quantity';

	/**
	 * Tested versions: from the one read, up to the next major.
	 *
	 * @var array
	 */
	const TESTED = array(
		'tiered_pricing_table'  => array( '8.4.11', '9.0.0' ),
		'wpc_price_by_quantity' => array( '5.5.1', '6.0.0' ),
	);

	/**
	 * Post meta keys the two plugins keep their tiers in. A change to one of
	 * them on a product or a variation queues a push of the product.
	 *
	 * @var string[]
	 */
	const META_KEYS = array(
		'_fixed_price_rules',
		'_percentage_price_rules',
		'_amount_price_rules',
		'_tiered_price_rules_type',
		'wpcpq_enable',
		'wpcpq_prices',
	);

	/**
	 * Options that hold rules for every product (WPC's global rules).
	 *
	 * @var string[]
	 */
	const OPTION_KEYS = array( 'wpcpq_prices' );

	/**
	 * Tests only: the plugins to take as installed, name => version, instead of
	 * looking for them. Null looks for them.
	 *
	 * @var array|null
	 */
	public static $installed_override = null;

	/**
	 * The quantity pricing plugin of this shop.
	 *
	 * @since   0.4.2
	 * @return  string  tiered_pricing_table, wpc_price_by_quantity, none or other.
	 */
	public static function detect() {
		$found = self::$installed_override;
		if ( null === $found ) {
			$found = array();
			$tpt   = self::tpt_version();
			if ( null !== $tpt ) {
				$found[ self::TIERED_PRICING_TABLE ] = $tpt;
			}
			$wpc = self::wpc_version();
			if ( null !== $wpc ) {
				$found[ self::WPC_PRICE_BY_QUANTITY ] = $wpc;
			}
		}

		if ( 1 === count( $found ) ) {
			$name    = key( $found );
			$version = current( $found );
			$range   = self::TESTED[ $name ];
			$premium = self::WPC_PRICE_BY_QUANTITY === $name && defined( 'WPCPQ_PREMIUM' );
			if ( ! $premium && version_compare( $version, $range[0], '>=' ) && version_compare( $version, $range[1], '<' ) ) {
				return $name;
			}
			return 'other';
		}
		if ( count( $found ) > 1 ) {
			return 'other';
		}

		/**
		 * Filter: whether another quantity pricing plugin is active, one this
		 * plugin cannot read. Then no quantity prices are sent.
		 *
		 * @since 0.4.2
		 * @param bool $other Whether such a plugin is active.
		 */
		$other = (bool) apply_filters( 'SAMOMIND/catalog/other_pricing_plugin', class_exists( 'WC_Dynamic_Pricing' ) );
		return $other ? 'other' : 'none';
	}

	/**
	 * Version of Tiered Pricing Table for WooCommerce, or null.
	 *
	 * @since   0.4.2
	 * @return  string|null
	 */
	private static function tpt_version() {
		if ( ! class_exists( '\TierPricingTable\TierPricingTablePlugin' ) ) {
			return null;
		}
		return defined( '\TierPricingTable\TierPricingTablePlugin::VERSION' ) ? (string) constant( '\TierPricingTable\TierPricingTablePlugin::VERSION' ) : '0';
	}

	/**
	 * Version of WPC Price by Quantity, or null.
	 *
	 * @since   0.4.2
	 * @return  string|null
	 */
	private static function wpc_version() {
		if ( ! function_exists( 'Wpcpq_Helper' ) ) {
			return null;
		}
		return defined( 'WPCPQ_VERSION' ) ? (string) WPCPQ_VERSION : '0';
	}

	/**
	 * Whether a meta key holds tiers of one of the two plugins.
	 *
	 * @since   0.4.2
	 * @param   string $meta_key  Meta key.
	 * @return  bool
	 */
	public static function is_meta_key( $meta_key ) {
		return in_array( $meta_key, self::META_KEYS, true );
	}

	/**
	 * The breaks of a product or a variation, or null.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product or variation.
	 * @return  array|null
	 */
	public static function breaks( $product ) {
		try {
			$plugin = self::detect();
			if ( self::TIERED_PRICING_TABLE === $plugin ) {
				return self::tpt_breaks( $product );
			}
			if ( self::WPC_PRICE_BY_QUANTITY === $plugin ) {
				return self::wpc_breaks( $product );
			}
		} catch ( \Throwable $e ) {
			// A plugin that changed under us: no quantity prices, never a guess.
			return null;
		}
		return null;
	}

	/**
	 * Decide the product-level breaks and the variants' own breaks. A variant
	 * that has the product's breaks sends none (the product's apply). When a
	 * variant has no breaks but the product has, the product's cannot stand
	 * for it, so the product sends none and each variant sends its own.
	 *
	 * @since   0.4.2
	 * @param   array|null   $whole     Breaks of the product.
	 * @param   array[]|null $variants  Variant id => breaks (array or null).
	 * @return  array  Keys product (array|null) and variants (id => array|null).
	 */
	public static function combine( $whole, array $variants ) {
		$mixed = false;
		foreach ( $variants as $breaks ) {
			if ( $breaks !== $whole && null === $breaks ) {
				$mixed = true;
			}
		}
		$product = $mixed ? null : $whole;
		$result  = array();
		foreach ( $variants as $id => $breaks ) {
			$result[ $id ] = ( $breaks === $product ) ? null : $breaks;
		}
		return array(
			'product'  => $product,
			'variants' => $result,
		);
	}

	/**
	 * Bands from tiers: "from" quantities with a unit price each. Below the
	 * first tier the base price applies. At most 12 bands, else none.
	 *
	 * @since   0.4.2
	 * @param   string   $method    whole_order or per_band.
	 * @param   float    $base      Unit price below the first tier.
	 * @param   array    $tiers     Quantity (int) => unit price (float), any order.
	 * @param   callable $format    Turns a unit price into the contract's decimal string.
	 * @return  array|null  method and bands, or null.
	 */
	public static function build_bands( $method, $base, array $tiers, $format ) {
		if ( ! in_array( $method, array( 'whole_order', 'per_band' ), true ) || empty( $tiers ) ) {
			return null;
		}

		$from = array();
		foreach ( $tiers as $quantity => $price ) {
			if ( ! is_int( $quantity ) || $quantity < 1 || ! is_numeric( $price ) || (float) $price < 0 ) {
				return null;
			}
			$from[ $quantity ] = (float) $price;
		}
		ksort( $from, SORT_NUMERIC );

		$starts = array_keys( $from );
		if ( 1 !== $starts[0] ) {
			$from = array( 1 => (float) $base ) + $from;
		}
		$starts = array_keys( $from );

		if ( count( $starts ) > SAMOMIND_Catalog_Product::MAX_BANDS ) {
			return null;
		}

		$bands = array();
		foreach ( $starts as $index => $start ) {
			$bands[] = array(
				'from'       => $start,
				'to'         => isset( $starts[ $index + 1 ] ) ? $starts[ $index + 1 ] - 1 : null,
				'unit_price' => (string) call_user_func( $format, $from[ $start ] ),
			);
		}
		return array(
			'method' => $method,
			'bands'  => $bands,
		);
	}

	/**
	 * ######################
	 * ###
	 * #### TIERED PRICING TABLE FOR WOOCOMMERCE
	 * ###
	 * ######################
	 */

	/**
	 * Tiers stored for a product id by Tiered Pricing Table: the type and the
	 * rules (quantity => value), from the product itself, else from its
	 * parent for a variation. Null when the data cannot be read for sure.
	 *
	 * Meta: _tiered_price_rules_type (fixed, percentage or amount), and
	 * _fixed_price_rules, _percentage_price_rules, _amount_price_rules.
	 *
	 * @since   0.4.2
	 * @param   int $product_id  Product or variation id.
	 * @param   int $parent_id   Parent id of a variation, else 0.
	 * @return  array|null  type, rules.
	 */
	public static function tpt_stored( $product_id, $parent_id = 0 ) {
		$read = self::tpt_stored_for( $product_id );
		if ( null === $read ) {
			return null;
		}
		if ( empty( $read['rules'] ) && $parent_id > 0 ) {
			return self::tpt_stored_for( $parent_id );
		}
		return $read;
	}

	/**
	 * One post's own tiers (see tpt_stored()).
	 *
	 * @since   0.4.2
	 * @param   int $post_id  Post id.
	 * @return  array|null
	 */
	private static function tpt_stored_for( $post_id ) {
		$type = (string) get_post_meta( $post_id, '_tiered_price_rules_type', true );
		$type = in_array( $type, array( 'fixed', 'percentage', 'amount' ), true ) ? $type : 'fixed';
		if ( 'percentage' === $type ) {
			// Percentage tiers are a paid feature: without it the plugin prices by the fixed tiers.
			if ( ! class_exists( '\TierPricingTable\PriceManager' ) ) {
				return null;
			}
			if ( ! \TierPricingTable\PriceManager::isPricingTypeAvailable( 'percentage' ) ) {
				$type = 'fixed';
			}
		}
		$raw = get_post_meta( $post_id, '_' . $type . '_price_rules', true );
		return array(
			'type'  => $type,
			'rules' => self::tpt_rules( $raw ),
		);
	}

	/**
	 * The plugin's own reading of a stored rule list: numbers, zero values
	 * dropped, sorted by quantity, only quantities above 1.
	 *
	 * @since   0.4.2
	 * @param   mixed $raw  Stored meta value.
	 * @return  array  Quantity (int) => number.
	 */
	public static function tpt_rules( $raw ) {
		$rules = array();
		foreach ( is_array( $raw ) ? $raw : array() as $quantity => $value ) {
			$value = is_numeric( $value ) ? (float) $value : 0.0;
			if ( 0.0 !== $value && (int) $quantity > 1 ) {
				$rules[ (int) $quantity ] = $value;
			}
		}
		ksort( $rules, SORT_NUMERIC );
		return $rules;
	}

	/**
	 * Unit prices for Tiered Pricing Table's tiers: a fixed value is the unit
	 * price, a percentage tier takes that percentage off, an amount tier takes
	 * that amount off (never below zero), both from the sale price or, when
	 * the plugin's setting says so, the regular price.
	 *
	 * @since   0.4.2
	 * @param   string $type     fixed, percentage or amount.
	 * @param   array  $rules    Quantity => value.
	 * @param   float  $basis    The price percentage and amount tiers start from.
	 * @return  array|null  Quantity => unit price, or null when a tier cannot be priced.
	 */
	public static function tpt_unit_prices( $type, array $rules, $basis ) {
		$prices = array();
		foreach ( $rules as $quantity => $value ) {
			if ( 'fixed' === $type ) {
				$price = (float) $value;
			} elseif ( 'percentage' === $type ) {
				if ( $basis <= 0 || $value > 100 || $value < 0 ) {
					return null;
				}
				$price = $basis - ( $basis / 100 * $value );
			} elseif ( 'amount' === $type ) {
				$price = max( 0.0, $basis - max( 0.0, (float) $value ) );
			} else {
				return null;
			}
			$prices[ (int) $quantity ] = $price;
		}
		return $prices;
	}

	/**
	 * Breaks for a product from Tiered Pricing Table.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product or variation.
	 * @return  array|null
	 */
	private static function tpt_breaks( $product ) {
		// Tiers can also come from rules the product itself does not hold (category tiers, global rules, role or customer prices) or from code: those cannot be read from here.
		if ( class_exists( '\TierPricingTable\PriceManager' ) && \TierPricingTable\PriceManager::storeHasTieredPrices() ) {
			return null;
		}
		foreach ( array( 'tiered_pricing_table/price/product_price_rules', 'tiered_pricing_table/price/type' ) as $hook ) {
			if ( has_filter( $hook ) ) {
				return null;
			}
		}

		$parent_id = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : 0;
		$stored    = self::tpt_stored( (int) $product->get_id(), $parent_id );
		if ( null === $stored || empty( $stored['rules'] ) ) {
			return null;
		}

		$basis = 0.0;
		if ( 'fixed' !== $stored['type'] ) {
			if ( ! class_exists( '\TierPricingTable\CalculationLogic' ) ) {
				return null;
			}
			$basis = (float) ( \TierPricingTable\CalculationLogic::calculateDiscountBasedOnRegularPrice() ? $product->get_regular_price() : $product->get_price() );
		}
		$prices = self::tpt_unit_prices( $stored['type'], $stored['rules'], $basis );
		if ( null === $prices ) {
			return null;
		}
		return self::build_bands( 'whole_order', (float) $product->get_price(), $prices, self::display_formatter( $product ) );
	}

	/**
	 * ######################
	 * ###
	 * #### WPC PRICE BY QUANTITY
	 * ###
	 * ######################
	 */

	/**
	 * The rule a logged-out visitor gets from a list of WPC rules: the first
	 * that applies to everyone or to guests, skipping rules for a role or for
	 * logged-in users, rules that leave out products on sale when this one is
	 * on sale, and rules limited to some terms (those need the product's
	 * terms and are not read here).
	 *
	 * @since   0.4.2
	 * @param   array $rules    Rule key => rule (role, apply, apply_val, method, exclude_onsale, tiers).
	 * @param   bool  $on_sale  Whether the product is on sale now.
	 * @return  array|null|false  The rule, null when no rule applies, false when a rule cannot be judged.
	 */
	public static function wpc_pick_rule( array $rules, $on_sale ) {
		if ( isset( $rules['all'] ) ) {
			// WPC tries the old "all" rule last.
			$all = $rules['all'];
			unset( $rules['all'] );
			$rules['all'] = $all;
		}

		foreach ( $rules as $rule ) {
			if ( empty( $rule ) || ! is_array( $rule ) ) {
				continue;
			}
			$exclude = isset( $rule['exclude_onsale'] ) && in_array( $rule['exclude_onsale'], array( 'yes', 'true', '1', 1, true ), true );
			if ( $exclude && $on_sale ) {
				continue;
			}
			$role = isset( $rule['role'] ) ? (string) $rule['role'] : 'wpcpq_all';
			// A guest has the role "all": only rules for everyone or for guests.
			if ( ! in_array( $role, array( 'all', 'wpcpq_all', 'wpcpq_guest' ), true ) ) {
				continue;
			}
			$apply = ! empty( $rule['apply'] ) ? (string) $rule['apply'] : 'all';
			if ( 'all' !== $apply ) {
				// Which terms it covers depends on the product: not judged here.
				return false;
			}
			return $rule;
		}
		return null;
	}

	/**
	 * A WPC tier price as a unit price from the base price, as the plugin
	 * computes it: empty or "100%" is the base, "-5" and "+5" take off or add
	 * an amount, "10%" is that percentage of the base, a number is the price.
	 *
	 * @since   0.4.2
	 * @param   mixed $text  Stored value.
	 * @param   float $base  Base price.
	 * @return  float|null  Null for a value this reader does not know.
	 */
	public static function wpc_unit_price( $text, $base ) {
		$text = trim( (string) $text );
		if ( '' === $text || '100%' === $text ) {
			return (float) $base;
		}
		if ( 1 === preg_match( '/^[0-9]+(\.[0-9]+)?$/', $text ) ) {
			return (float) $text;
		}
		if ( 1 === preg_match( '/^-[0-9]+(\.[0-9]+)?$/', $text ) ) {
			return (float) $base - (float) substr( $text, 1 );
		}
		if ( 1 === preg_match( '/^\+[0-9]+(\.[0-9]+)?$/', $text ) ) {
			return (float) $base + (float) substr( $text, 1 );
		}
		if ( 1 === preg_match( '/^[0-9]+(\.[0-9]+)?%$/', $text ) ) {
			return (float) $base * (float) rtrim( $text, '%' ) / 100;
		}
		return null;
	}

	/**
	 * Breaks from a WPC rule: the rule's method "volume" is whole_order and
	 * "tiered" is per_band. Quantities must be whole numbers.
	 *
	 * @since   0.4.2
	 * @param   array    $rule    A rule from wpc_pick_rule().
	 * @param   float    $base    The product's current price.
	 * @param   callable $format  Unit price to decimal string.
	 * @return  array|null
	 */
	public static function wpc_bands( array $rule, $base, $format ) {
		$method = isset( $rule['method'] ) ? (string) $rule['method'] : 'volume';
		if ( 'volume' === $method ) {
			$method = 'whole_order';
		} elseif ( 'tiered' === $method ) {
			$method = 'per_band';
		} else {
			return null;
		}

		$tiers = array();
		foreach ( isset( $rule['tiers'] ) && is_array( $rule['tiers'] ) ? $rule['tiers'] : array() as $tier ) {
			if ( ! is_array( $tier ) || ! isset( $tier['quantity'] ) || ! is_numeric( $tier['quantity'] ) ) {
				return null;
			}
			$quantity = (float) $tier['quantity'];
			if ( $quantity < 1 || (float) (int) $quantity !== $quantity ) {
				return null;
			}
			$price = self::wpc_unit_price( isset( $tier['price'] ) ? $tier['price'] : '', $base );
			if ( null === $price || $price < 0 ) {
				return null;
			}
			$tiers[ (int) $quantity ] = $price;
		}
		return self::build_bands( $method, $base, $tiers, $format );
	}

	/**
	 * The rules WPC applies to a product: its own list, or the shop's global
	 * list. A variation uses its own enable setting, then its parent's.
	 *
	 * @since   0.4.2
	 * @param   int $product_id  Product or variation id.
	 * @param   int $parent_id   Parent id of a variation, else 0.
	 * @return  array|null  Rules, an empty array for none, null when disabled.
	 */
	public static function wpc_stored( $product_id, $parent_id = 0 ) {
		$enable_own = (string) get_post_meta( $product_id, 'wpcpq_enable', true );
		if ( $parent_id > 0 ) {
			$enable_own = '' === $enable_own ? 'parent' : $enable_own;
			$enable     = $enable_own;
			if ( 'parent' === $enable_own ) {
				$enable = (string) get_post_meta( $parent_id, 'wpcpq_enable', true );
				$enable = '' === $enable ? 'global' : $enable;
			}
		} else {
			$enable = '' === $enable_own ? 'global' : $enable_own;
		}

		if ( 'disable' === $enable ) {
			return null;
		}
		if ( 'override' === $enable ) {
			$from = ( $parent_id > 0 && 'parent' === $enable_own ) ? $parent_id : $product_id;
			$rows = get_post_meta( $from, 'wpcpq_prices', true );
			return is_array( $rows ) ? $rows : array();
		}
		$rows = get_option( 'wpcpq_prices', array() );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Breaks for a product from WPC Price by Quantity.
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product or variation.
	 * @return  array|null
	 */
	private static function wpc_breaks( $product ) {
		$parent_id = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : 0;
		$rules     = self::wpc_stored( (int) $product->get_id(), $parent_id );
		if ( empty( $rules ) ) {
			return null;
		}
		$rule = self::wpc_pick_rule( $rules, (bool) $product->is_on_sale() );
		if ( empty( $rule ) ) {
			return null;
		}
		return self::wpc_bands( $rule, (float) $product->get_price(), self::display_formatter( $product ) );
	}

	/**
	 * A function that turns a unit price into the decimal string a guest
	 * would be shown for this product (tax display applied).
	 *
	 * @since   0.4.2
	 * @param   WC_Product $product  Product.
	 * @return  callable
	 */
	private static function display_formatter( $product ) {
		return function ( $unit ) use ( $product ) {
			return SAMOMIND_Catalog_Product::decimal( wc_get_price_to_display( $product, array( 'price' => $unit ) ) );
		};
	}
}
