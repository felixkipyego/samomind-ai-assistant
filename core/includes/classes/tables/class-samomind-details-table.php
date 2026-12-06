<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Class SAMOMIND_Details_Table
 *
 * One table of the Details screen, drawn by WordPress's own list table: a
 * primary column, no bulk actions, no pagination. The page builds each cell
 * already escaped; the table only lets the few tags a cell needs through.
 *
 * @package     SAMOMIND
 * @subpackage  Classes/SAMOMIND_Details_Table
 * @since       0.5.0
 */
class SAMOMIND_Details_Table extends WP_List_Table {

	/**
	 * Column key to heading.
	 *
	 * @var string[]
	 */
	private $table_columns;

	/**
	 * Rows: column key to the cell's html, and an optional "class" key.
	 *
	 * @var array[]
	 */
	private $table_rows;

	/**
	 * The primary column, the one that stays when a phone folds the rest.
	 *
	 * @var string
	 */
	private $primary;

	/**
	 * Text shown when there are no rows.
	 *
	 * @var string
	 */
	private $empty_text;

	/**
	 * Constructor.
	 *
	 * @param   array  $columns     Column key to heading.
	 * @param   array  $rows        Rows.
	 * @param   string $primary     Primary column key.
	 * @param   string $empty_text  Text for no rows.
	 */
	public function __construct( array $columns, array $rows, $primary, $empty_text = '' ) {
		parent::__construct(
			array(
				'singular' => 'samomind-detail',
				'plural'   => 'samomind-details',
				'ajax'     => false,
			)
		);
		$this->table_columns = $columns;
		$this->table_rows    = $rows;
		$this->primary       = $primary;
		$this->empty_text    = $empty_text;
	}

	/**
	 * Load the rows. No pagination is set, so every row shows.
	 *
	 * @return  void
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->table_columns, array(), array(), $this->primary );
		$this->items           = $this->table_rows;
	}

	/**
	 * Columns.
	 *
	 * @return  array
	 */
	public function get_columns() {
		return $this->table_columns;
	}

	/**
	 * The primary column.
	 *
	 * @return  string
	 */
	protected function get_default_primary_column_name() {
		return $this->primary;
	}

	/**
	 * No top or bottom bar: no bulk actions and no pages here.
	 *
	 * @param   string $which  top or bottom.
	 * @return  void
	 */
	protected function display_tablenav( $which ) {
		unset( $which );
	}

	/**
	 * A cell. The html was escaped by the page; only the tags a cell needs
	 * are let through.
	 *
	 * @param   array  $item         Row.
	 * @param   string $column_name  Column key.
	 * @return  string
	 */
	protected function column_default( $item, $column_name ) {
		$html = isset( $item[ $column_name ] ) ? $item[ $column_name ] : '';
		return wp_kses( $html, self::allowed_html() );
	}

	/**
	 * The heading row. WordPress would draw a "select all" box above the first
	 * column; there is nothing to select all of here, so the heading is a
	 * label for screen readers.
	 *
	 * @param   bool $with_id  Whether the cells get an id (the top row does).
	 * @return  void
	 */
	public function print_column_headers( $with_id = true ) {
		foreach ( $this->table_columns as $key => $label ) {
			$id = $with_id ? ' id="' . esc_attr( $key ) . '"' : '';
			if ( 'cb' === $key ) {
				echo '<td' . $id . ' class="manage-column column-cb check-column"><span class="screen-reader-text">' . esc_html( $label ) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $id is escaped above.
				continue;
			}
			$class = 'manage-column column-' . $key . ( $key === $this->primary ? ' column-primary' : '' );
			echo '<th scope="col"' . $id . ' class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $id is escaped above.
		}
	}

	/**
	 * The first column, a tick box, stays visible when a phone folds the rest.
	 *
	 * @param   array $item  Row.
	 * @return  string
	 */
	protected function column_cb( $item ) {
		return wp_kses( isset( $item['cb'] ) ? $item['cb'] : '', self::allowed_html() );
	}

	/**
	 * The row's class, so a row that is off or never sent can look quiet.
	 *
	 * @param   array $item  Row.
	 * @return  void
	 */
	public function single_row( $item ) {
		echo '<tr' . ( ! empty( $item['class'] ) ? ' class="' . esc_attr( $item['class'] ) . '"' : '' ) . '>';
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * What to show when there is nothing to list.
	 *
	 * @return  void
	 */
	public function no_items() {
		echo esc_html( $this->empty_text );
	}

	/**
	 * The tags a cell may hold: text styling, a link, and the form controls
	 * of one row.
	 *
	 * @return  array
	 */
	public static function allowed_html() {
		return array(
			'code'   => array(),
			'strong' => array(),
			'em'     => array(),
			'br'     => array(),
			'span'   => array(
				'class' => true,
			),
			'a'      => array(
				'href' => true,
			),
			'label'  => array(
				'for'   => true,
				'class' => true,
			),
			'input'  => array(
				'type'       => true,
				'name'       => true,
				'value'      => true,
				'id'         => true,
				'checked'    => true,
				'disabled'   => true,
				'aria-label' => true,
			),
			'select' => array(
				'name'       => true,
				'id'         => true,
				'disabled'   => true,
				'aria-label' => true,
			),
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
		);
	}
}
