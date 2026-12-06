<?php
/**
 * Plugin Name: Samomind details fixtures
 * Description: Test only. Lists, a tab and fake data for the details tests. Used by the integration suite in wp-env.
 *
 * @package SAMOMIND
 */

add_action(
	'init',
	function () {
		register_taxonomy(
			'product_brands',
			'product',
			array(
				'label'        => 'Brands',
				'labels'       => array(
					'name'          => 'Brands',
					'singular_name' => 'Brand',
				),
				'hierarchical' => true,
				'public'       => true,
				'show_in_rest' => true,
			)
		);
		register_taxonomy(
			'product_wattage',
			'product',
			array(
				'labels'       => array(
					'name'          => 'Wattages',
					'singular_name' => 'Wattage',
				),
				'hierarchical' => false,
				'public'       => true,
			)
		);
		register_taxonomy(
			'product_capacity',
			'product',
			array(
				'labels'       => array(
					'name'          => 'Capacities',
					'singular_name' => 'Capacity',
				),
				'hierarchical' => false,
				'public'       => true,
			)
		);
		register_taxonomy(
			'internal_flag',
			'product',
			array(
				'label'             => 'Internal flags',
				'public'            => false,
				'publicly_queryable' => false,
				'show_ui'           => true,
			)
		);
	},
	5
);

// A custom product tab, as a plugin or a theme adds one.
add_filter(
	'woocommerce_product_tabs',
	function ( $tabs ) {
		$tabs['fixture_warranty'] = array(
			'title'    => 'Warranty',
			'priority' => 40,
			'callback' => function () {
				echo '<h2>Warranty</h2><p>Five years on the battery. Two years on the cables.</p>';
				echo '<table><tr><td>Battery warranty</td><td>5 years</td></tr></table>';
			},
		);
		return $tabs;
	},
	20
);
