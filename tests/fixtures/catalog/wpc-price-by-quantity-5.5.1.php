<?php
/**
 * What WPC Price by Quantity keeps for a product, captured from a local install of the plugin
 * (version 5.5.1) after its own save code ran. Fake product data only.
 *
 * @package SAMOMIND
 */

return array (
  'wpc' => 
  array (
    'version' => '5.5.1',
    'enable' => 'override',
    'prices' => 
    array (
      'ab12' => 
      array (
        'role' => 'administrator',
        'apply' => 'all',
        'apply_val' => '',
        'method' => 'volume',
        'layout' => 'default',
        'tiers' => 
        array (
          0 => 
          array (
            'quantity' => '2',
            'price' => '1',
            'text' => '',
          ),
        ),
      ),
      'cd34' => 
      array (
        'role' => 'all',
        'apply' => 'all',
        'apply_val' => '',
        'method' => 'tiered',
        'layout' => 'default',
        'tiers' => 
        array (
          0 => 
          array (
            'quantity' => '10',
            'price' => '90',
            'text' => '',
          ),
          1 => 
          array (
            'quantity' => '50',
            'price' => '80%',
            'text' => '',
          ),
          2 => 
          array (
            'quantity' => '100',
            'price' => '-30',
            'text' => '',
          ),
        ),
      ),
    ),
    'global' => 
    array (
      'ef56' => 
      array (
        'role' => 'wpcpq_guest',
        'apply' => 'all',
        'apply_val' => '',
        'method' => 'volume',
        'layout' => 'default',
        'tiers' => 
        array (
          0 => 
          array (
            'quantity' => '5',
            'price' => '95%',
            'text' => '',
          ),
        ),
      ),
    ),
  ),
);
