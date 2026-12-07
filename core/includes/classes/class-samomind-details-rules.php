<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMDocument's own property names (parentNode, textContent and so on).

/**
 * Class SAMOMIND_Details_Rules
 *
 * The plain rules behind the product and page details of 0.5.0
 * (docs/CATALOG_CONTRACT.md, "details v1"): what is never sent, what is
 * hidden, how a value is cleaned, how a specification table is read and how
 * a list of details is cut to its limit. Nothing here reads the database, so
 * every rule can be tested alone.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Details_Rules
 * @since       0.5.0
 */
class SAMOMIND_Details_Rules {

	/**
	 * The limits of "details v1".
	 */
	const MAX_DETAILS    = 80;
	const MAX_NAME       = 140;
	const MAX_KEY        = 100;
	const MAX_VALUES     = 20;
	const MAX_VALUE      = 300;
	const MAX_SECTION    = 140;
	const MAX_TABS       = 10;
	const MAX_TAB_TITLE  = 100;
	const MAX_TAB_TEXT   = 20000;
	const MAX_TABLE_ROWS = 60;
	const MAX_PATHS      = 10;
	const MAX_PATH_NAMES = 10;
	const MAX_PATH_NAME  = 80;
	const USE_RANK       = array(
		'filter' => 0,
		'code'   => 1,
		'text'   => 2,
	);

	/**
	 * Keys that hold private business or customer data, each with the plain
	 * reason shown on the Details screen. A pattern is matched against the
	 * lower case key. These can never be turned on.
	 *
	 * @var array[]  Pairs of regular expression and reason.
	 */
	const NEVER = array(
		array( '/(^|[_\-.])(cogs?|cost|costs|cost_price|purchase_price|buying_price)([_\-.]|$)|cogs|cost_of_goods|purchase.?price|buying.?price|_cost$|^cost/', 'your buying cost' ),
		array( '/wholesale|role_?based|role_?price|customer_?group|user_?role_?price|b2b_?price|_wwp|wwpp|dealer_?price|reseller/', 'prices for some customers only' ),
		array( '/supplier|vendor_?cost|vendor_?price|dropship/', 'supplier details' ),
		array( '/^_?stock$|^_?low_stock_amount$|^_?stock_quantity$|^_?backorders$|^_?manage_stock$/', 'we send only in stock or out of stock' ),
		array( '/^_?total_sales$/', 'your sales numbers' ),
		array( '/^_?purchase_note$/', 'shown to buyers after they pay' ),
		array( '/^_?downloadable|^_?download_|^_?downloadable_files$/', 'download files and settings' ),
		array( '/(^|[_\-.])(customer_user|user_id|userid|author_id|customer_id)([_\-.]|$)/', 'a user or customer id' ),
		array( '/password|passwd|secret|token|api_?key|apikey|private_?key|access_?key/', 'a password, key or token' ),
	);

	/**
	 * Key patterns of plugin and WordPress internals. A key that starts with
	 * an underscore and that no known source claims is not listed at all.
	 *
	 * @param   string $key  Meta key.
	 * @return  bool
	 */
	public static function is_internal_key( $key ) {
		return 0 === strpos( (string) $key, '_' );
	}

	/**
	 * Why a field can never be sent, or an empty string when it can.
	 *
	 * @param   string $key  Meta key.
	 * @return  string  A short plain reason, empty when the key is allowed.
	 */
	public static function never_reason( $key ) {
		$lower = strtolower( (string) $key );
		foreach ( self::NEVER as $rule ) {
			if ( 1 === preg_match( $rule[0], $lower ) ) {
				return $rule[1];
			}
		}
		return '';
	}

	/**
	 * A plain name for a field that is never sent, so the owner can tell what
	 * it is. An empty string when the key gives no clue.
	 *
	 * @param   string $key  Meta key.
	 * @return  string
	 */
	public static function never_label( $key ) {
		$lower = strtolower( (string) $key );
		$names = array(
			'/cog|cost|purchase.?price|buying/'     => 'Cost of goods',
			'/wholesale|role|customer_?group|b2b/'  => 'Wholesale price',
			'/supplier|vendor|dropship/'            => 'Supplier',
			'/^_?stock$|stock_quantity|backorders/' => 'Stock quantity',
			'/low_stock/'                           => 'Low stock level',
			'/total_sales/'                         => 'Total sales',
			'/purchase_note/'                       => 'Purchase note',
			'/download/'                            => 'Downloads',
			'/user|customer|author/'                => 'Customer or user id',
			'/password|secret|token|api_?key/'      => 'Key or password',
		);
		foreach ( $names as $pattern => $label ) {
			if ( 1 === preg_match( $pattern, $lower ) ) {
				return $label;
			}
		}
		return '';
	}

	/**
	 * Whether a value looks like an email address or a phone number. Such a
	 * value is never sent, whatever field holds it.
	 *
	 * @param   string $value  Value.
	 * @return  bool
	 */
	public static function looks_private( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return false;
		}
		if ( 1 === preg_match( '/[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+/', $value ) ) {
			return true;
		}
		$short = preg_replace( '/\s+/', ' ', $value );
		if ( 1 === preg_match( '/^\+\d[\d\s().\-]{6,}$/', $short ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^\(?\d{2,4}\)?[\s.\-]\d{3}[\s.\-]?\d{3,4}$/', $short ) ) {
			return true;
		}
		return 1 === preg_match( '/^0\d{8,11}$/', $short );
	}

	/**
	 * A value as one line of plain text: no markup, no angle brackets, no
	 * control characters, cut at a word boundary.
	 *
	 * @param   mixed $value  Value.
	 * @param   int   $max    Most characters.
	 * @return  string  Empty when nothing is left.
	 */
	public static function plain( $value, $max = self::MAX_VALUE ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
		$text = (string) preg_replace( '/[\p{C}\s]+/u', ' ', $text );
		$text = trim( str_replace( array( '<', '>' ), ' ', $text ) );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );
		return self::cut( $text, $max );
	}

	/**
	 * Cut a text at a word boundary when it is longer than the limit.
	 *
	 * @param   string $text  Text.
	 * @param   int    $max   Most characters.
	 * @return  string
	 */
	public static function cut( $text, $max ) {
		if ( mb_strlen( $text, 'UTF-8' ) <= $max ) {
			return $text;
		}
		$head  = mb_substr( $text, 0, $max, 'UTF-8' );
		$space = mb_strrpos( $head, ' ', 0, 'UTF-8' );
		if ( false !== $space && $space > (int) ( $max * 0.6 ) ) {
			$head = mb_substr( $head, 0, $space, 'UTF-8' );
		}
		return rtrim( $head, " \t,;:-" );
	}

	/**
	 * Flatten what a custom field holds to plain strings: arrays are walked,
	 * objects and empty values are left out.
	 *
	 * @param   mixed $value  Meta value.
	 * @return  string[]
	 */
	public static function flatten( $value ) {
		$out = array();
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$out = array_merge( $out, self::flatten( $item ) );
			}
			return $out;
		}
		if ( is_bool( $value ) ) {
			return array();
		}
		if ( is_scalar( $value ) ) {
			$text = self::plain( $value );
			if ( '' !== $text && ! self::looks_private( $text ) ) {
				$out[] = $text;
			}
		}
		return $out;
	}

	/**
	 * The key of a detail read from a table row: "table:" and a slug of the
	 * row name that fits the contract's key pattern.
	 *
	 * @param   string $name  Row name.
	 * @return  string
	 */
	public static function table_key( $name ) {
		$slug = strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', function_exists( 'remove_accents' ) ? remove_accents( $name ) : $name ) );
		$slug = trim( $slug, '-' );
		if ( '' === $slug ) {
			$slug = 'row-' . substr( md5( $name ), 0, 8 );
		}
		return substr( 'table:' . $slug, 0, self::MAX_KEY );
	}

	/**
	 * Read every two-column table in a piece of HTML as name and value rows.
	 * The first cell is the name and the second the value. Header rows, rows
	 * with an empty cell and rows with a name over 140 characters are skipped;
	 * a table that has a row with three or more cells is not a specification
	 * table and is ignored. A row with one wide cell sets the section of the
	 * rows below it. Works on plain WordPress tables and on TablePress markup.
	 *
	 * @param   string $html      HTML.
	 * @param   string $fallback  Section used when a table has no caption or heading.
	 * @param   int    $limit     Most rows to return.
	 * @return  array[]  Each: name, value, section.
	 */
	public static function parse_tables( $html, $fallback = '', $limit = self::MAX_TABLE_ROWS ) {
		$html = (string) $html;
		if ( false === stripos( $html, '<table' ) || ! class_exists( 'DOMDocument' ) ) {
			return array();
		}

		$previous = libxml_use_internal_errors( true );
		$dom      = new DOMDocument();
		$loaded   = $dom->loadHTML( '<?xml encoding="UTF-8"?><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			return array();
		}

		$root  = $dom->getElementsByTagName( 'div' )->item( 0 );
		$rows  = array();
		$index = 0;
		foreach ( iterator_to_array( $dom->getElementsByTagName( 'table' ) ) as $table ) {
			if ( count( $rows ) >= $limit ) {
				break;
			}
			if ( self::is_nested( $table ) || 0 < $table->getElementsByTagName( 'table' )->length ) {
				continue;
			}
			foreach ( self::table_rows( $table, $fallback, $root ) as $row ) {
				$row['table'] = $index;
				$rows[]       = $row;
			}
			++$index;
		}
		return array_slice( $rows, 0, $limit );
	}

	/**
	 * Whether a table sits inside another table.
	 *
	 * @param   DOMNode $node  Table.
	 * @return  bool
	 */
	private static function is_nested( $node ) {
		for ( $parent = $node->parentNode; $parent; $parent = $parent->parentNode ) {
			if ( 'table' === strtolower( $parent->nodeName ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The rows of one table, or none when it is not a two-column table.
	 *
	 * @param   DOMElement $table     Table.
	 * @param   string     $fallback  Section when there is no caption or heading.
	 * @param   DOMNode    $root      The wrapper the HTML was loaded into.
	 * @return  array[]
	 */
	private static function table_rows( $table, $fallback, $root ) {
		$grid = array();
		foreach ( $table->getElementsByTagName( 'tr' ) as $tr ) {
			$cells = array();
			foreach ( $tr->childNodes as $child ) {
				$tag = strtolower( $child->nodeName );
				if ( 'td' === $tag || 'th' === $tag ) {
					$cells[] = $child;
				}
			}
			if ( empty( $cells ) ) {
				continue;
			}
			$grid[] = array(
				'cells' => $cells,
				'head'  => 'thead' === strtolower( (string) ( $tr->parentNode ? $tr->parentNode->nodeName : '' ) ),
			);
		}
		if ( empty( $grid ) ) {
			return array();
		}
		foreach ( $grid as $row ) {
			if ( count( $row['cells'] ) > 2 ) {
				return array();
			}
		}

		$section = self::table_section( $table, $fallback, $root );
		$out     = array();
		foreach ( $grid as $position => $row ) {
			$cells = $row['cells'];
			if ( 1 === count( $cells ) ) {
				$title = self::plain( $cells[0]->textContent, self::MAX_SECTION );
				if ( '' !== $title && ( $cells[0]->hasAttribute( 'colspan' ) || 'th' === strtolower( $cells[0]->nodeName ) ) ) {
					$section = $title;
				}
				continue;
			}
			$both_heads = 'th' === strtolower( $cells[0]->nodeName ) && 'th' === strtolower( $cells[1]->nodeName );
			if ( $row['head'] || ( 0 === $position && $both_heads ) || 'th' === strtolower( $cells[1]->nodeName ) ) {
				continue;
			}
			$name  = self::plain( $cells[0]->textContent, 400 );
			$name  = trim( rtrim( $name, ':' ) );
			$value = self::plain( self::cell_text( $cells[1] ) );
			if ( '' === $name || '' === $value || mb_strlen( $name, 'UTF-8' ) > self::MAX_NAME || self::looks_private( $value ) ) {
				continue;
			}
			$out[] = array(
				'name'    => $name,
				'value'   => $value,
				'section' => self::plain( $section, self::MAX_SECTION ),
			);
		}
		return $out;
	}

	/**
	 * The text of a cell, with list items and line breaks kept apart.
	 *
	 * @param   DOMElement $cell  Cell.
	 * @return  string
	 */
	private static function cell_text( $cell ) {
		$parts = array();
		foreach ( $cell->getElementsByTagName( 'li' ) as $item ) {
			$parts[] = $item->textContent;
		}
		return empty( $parts ) ? $cell->textContent : implode( ', ', $parts );
	}

	/**
	 * The caption of a table, else the nearest heading above it, else the
	 * fallback.
	 *
	 * @param   DOMElement $table     Table.
	 * @param   string     $fallback  Fallback.
	 * @param   DOMNode    $root      The wrapper the HTML was loaded into.
	 * @return  string
	 */
	private static function table_section( $table, $fallback, $root ) {
		$captions = $table->getElementsByTagName( 'caption' );
		if ( $captions->length > 0 ) {
			$caption = self::plain( $captions->item( 0 )->textContent, self::MAX_SECTION );
			if ( '' !== $caption ) {
				return $caption;
			}
		}
		for ( $node = $table; $node && $node !== $root; $node = $node->parentNode ) {
			for ( $sibling = $node->previousSibling; $sibling; $sibling = $sibling->previousSibling ) {
				if ( XML_ELEMENT_NODE !== $sibling->nodeType ) {
					continue;
				}
				$heading = self::heading_in( $sibling );
				if ( '' !== $heading ) {
					return $heading;
				}
			}
		}
		return $fallback;
	}

	/**
	 * The text of a heading that is, or sits inside, an element. The last one
	 * inside it counts, because it is the nearest to what follows.
	 *
	 * @param   DOMElement $element  Element.
	 * @return  string  Empty when there is none.
	 */
	private static function heading_in( $element ) {
		if ( 1 === preg_match( '/^h[1-6]$/', strtolower( $element->nodeName ) ) ) {
			return self::plain( $element->textContent, self::MAX_SECTION );
		}
		$last = '';
		foreach ( array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ) as $level ) {
			$found = $element->getElementsByTagName( $level );
			if ( $found->length > 0 ) {
				$last = self::plain( $found->item( $found->length - 1 )->textContent, self::MAX_SECTION );
				if ( '' !== $last ) {
					return $last;
				}
			}
		}
		return '';
	}

	/**
	 * Whether a row of a table reads like a line of a feature list or an
	 * option list rather than a specification to filter by: its name starts
	 * with a digit or a list marker, is long, or is mostly a number with a
	 * unit, or its value is long.
	 *
	 * @param   string $name   Row name.
	 * @param   string $value  Row value.
	 * @return  bool
	 */
	public static function is_feature_row( $name, $value ) {
		$name  = trim( (string) $name );
		$value = trim( (string) $value );
		if ( 1 === preg_match( '/^[\d\x{2022}\x{00B7}\x{25CF}\x{25AA}\x{2023}\x{25E6}\-\*\x{2013}]/u', $name ) ) {
			return true;
		}
		if ( mb_strlen( $name, 'UTF-8' ) > 40 || count( preg_split( '/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY ) ) > 6 ) {
			return true;
		}
		$digits = preg_match_all( '/\d/', $name );
		if ( $digits > 0 && $digits >= 0.3 * mb_strlen( $name, 'UTF-8' ) ) {
			return true;
		}
		return mb_strlen( $value, 'UTF-8' ) > 60 || count( preg_split( '/\s+/u', $value, -1, PREG_SPLIT_NO_EMPTY ) ) > 10;
	}

	/**
	 * Which rows of the parsed tables may be filters. A row that reads like a
	 * feature list line is text. A table where most rows read that way is a
	 * feature list, and all its rows are text.
	 *
	 * @param   array[] $rows  Rows from parse_tables(), each with a table index.
	 * @return  bool[]  Same keys; true where the row may be a filter.
	 */
	public static function filter_flags( array $rows ) {
		$total   = array();
		$feature = array();
		foreach ( $rows as $key => $row ) {
			$table             = isset( $row['table'] ) ? $row['table'] : 0;
			$total[ $table ]   = ( isset( $total[ $table ] ) ? $total[ $table ] : 0 ) + 1;
			$feature[ $table ] = ( isset( $feature[ $table ] ) ? $feature[ $table ] : 0 ) + ( self::is_feature_row( $row['name'], $row['value'] ) ? 1 : 0 );
		}
		$flags = array();
		foreach ( $rows as $key => $row ) {
			$table         = isset( $row['table'] ) ? $row['table'] : 0;
			$whole         = $feature[ $table ] * 2 > $total[ $table ];
			$flags[ $key ] = ! $whole && ! self::is_feature_row( $row['name'], $row['value'] );
		}
		return $flags;
	}

	/**
	 * Cut a list of details to the limit: filters first, then codes, then
	 * text, each group in the order it came in.
	 *
	 * @param   array[] $details  Details with a use key.
	 * @param   int     $limit    Most details.
	 * @return  array[]
	 */
	public static function cap( array $details, $limit = self::MAX_DETAILS ) {
		if ( count( $details ) <= $limit ) {
			return array_values( $details );
		}
		$ranked = array();
		foreach ( array_values( $details ) as $position => $detail ) {
			$ranked[] = array( self::USE_RANK[ isset( $detail['use'] ) && isset( self::USE_RANK[ $detail['use'] ] ) ? $detail['use'] : 'text' ], $position, $detail );
		}
		usort(
			$ranked,
			function ( $a, $b ) {
				return $a[0] === $b[0] ? $a[1] - $b[1] : $a[0] - $b[0];
			}
		);
		$kept = array_slice( $ranked, 0, $limit );
		// Back in the order they came in, so the screen order is kept.
		usort(
			$kept,
			function ( $a, $b ) {
				return $a[1] - $b[1];
			}
		);
		return array_column( $kept, 2 );
	}

	/**
	 * The name of the most specific term in a product's brand list: a term
	 * with no child among the product's terms, then the term order, then the
	 * name.
	 *
	 * @param   array[] $terms  Each: id, parent, name, order.
	 * @return  string|null
	 */
	public static function pick_brand( array $terms ) {
		if ( empty( $terms ) ) {
			return null;
		}
		$parents = array();
		foreach ( $terms as $term ) {
			$parents[ (int) $term['parent'] ] = true;
		}
		$leaves = array_values(
			array_filter(
				$terms,
				function ( $term ) use ( $parents ) {
					return ! isset( $parents[ (int) $term['id'] ] );
				}
			)
		);
		if ( empty( $leaves ) ) {
			$leaves = array_values( $terms );
		}
		usort(
			$leaves,
			function ( $a, $b ) {
				if ( (int) $a['order'] !== (int) $b['order'] ) {
					return (int) $a['order'] - (int) $b['order'];
				}
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);
		return (string) $leaves[0]['name'];
	}

	/**
	 * Category paths of a product: each path is the names from the top
	 * category down. A path that is the start of a longer one adds nothing and
	 * is left out; identical paths count once.
	 *
	 * @param   array[] $chains  Each a list of names, most general first.
	 * @return  array[]
	 */
	public static function category_paths( array $chains ) {
		$clean = array();
		foreach ( $chains as $chain ) {
			$names = array();
			foreach ( (array) $chain as $name ) {
				$name = self::plain( $name, self::MAX_PATH_NAME );
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
			$names = array_slice( $names, 0, self::MAX_PATH_NAMES );
			if ( ! empty( $names ) ) {
				$clean[ wp_json_encode( $names ) ] = $names;
			}
		}
		$paths = array();
		foreach ( $clean as $names ) {
			$covered = false;
			foreach ( $clean as $other ) {
				if ( count( $other ) > count( $names ) && array_slice( $other, 0, count( $names ) ) === $names ) {
					$covered = true;
					break;
				}
			}
			if ( ! $covered ) {
				$paths[] = $names;
			}
		}
		return array_slice( $paths, 0, self::MAX_PATHS );
	}
}
