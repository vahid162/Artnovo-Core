<?php

namespace Artnovo\Core;

defined( 'ABSPATH' ) || exit;

add_action( 'wp_enqueue_scripts', static function (): void {
	// WooCommerce shortcodes and blocks can appear outside the main shop pages.
	wp_enqueue_style( 'artnovo-commerce-loading', plugins_url( 'commerce-loading.css', __FILE__ ), [], (string) filemtime( __DIR__ . '/commerce-loading.css' ) );
	wp_enqueue_script( 'artnovo-commerce-loading', plugins_url( 'commerce-loading.js', __FILE__ ), [ 'jquery' ], (string) filemtime( __DIR__ . '/commerce-loading.js' ), true );
}, 20 );
