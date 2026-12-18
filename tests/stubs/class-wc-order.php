<?php
/**
 * Minimal WC_Order and line item for unit tests. The customer getters return
 * markers so a test can prove they never reach a request.
 *
 * @package SAMOMIND
 */

class WC_Order {

	public $id          = 0;
	public $created_via = 'checkout';
	public $paid        = false;
	public $total       = '0';
	public $currency    = 'KES';
	public $date_paid   = null;
	public $items       = array();
	public $meta        = array();
	public $saves       = 0;

	public function __construct( $id = 0 ) {
		$this->id = $id;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_created_via() {
		return $this->created_via;
	}

	public function is_paid() {
		return $this->paid;
	}

	public function get_total() {
		return $this->total;
	}

	public function get_currency() {
		return $this->currency;
	}

	public function get_date_paid() {
		return $this->date_paid;
	}

	public function get_items() {
		return $this->items;
	}

	public function get_meta( $key ) {
		return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
	}

	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}

	public function save() {
		++$this->saves;
		return $this->id;
	}

	public function get_billing_email() {
		return 'CUSTOMER-EMAIL-MARKER';
	}

	public function get_billing_first_name() {
		return 'CUSTOMER-NAME-MARKER';
	}

	public function get_billing_address_1() {
		return 'CUSTOMER-ADDRESS-MARKER';
	}
}

class WC_Order_Item_Stub {

	private $quantity;

	public function __construct( $quantity ) {
		$this->quantity = $quantity;
	}

	public function get_quantity() {
		return $this->quantity;
	}

	public function get_name() {
		return 'PRODUCT-NAME-MARKER';
	}
}
