<?php
/**
 * Plugin Name: Kaupang Lean Cart
 * Plugin URI:  https://github.com/nytafar/kaupang-lean-cart
 * Description: A minimal, modular WooCommerce cart built on the Store API. Replaces legacy cart fragments with a vanilla JS state layer and event-driven UI.
 * Version:     0.5.0
 * Author:      Lasse Jellum
 * Author URI:  https://jellum.net
 * Text Domain: kaupang-lean-cart
 * Domain Path: /languages
 * Requires PHP: 8.5
 * Requires at least: 7.0
 * Requires Plugins: woocommerce
 * WC requires at least: 10.0
 * WC tested up to: 11.3
 * License: GPL-2.0-or-later
 *
 * @package Kaupang\LeanCart
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'KAUPANG_LEAN_CART_VERSION', '0.5.0' );
define( 'KAUPANG_LEAN_CART_FILE', __FILE__ );
define( 'KAUPANG_LEAN_CART_PATH', plugin_dir_path( __FILE__ ) );
define( 'KAUPANG_LEAN_CART_URL', plugin_dir_url( __FILE__ ) );

// PSR-4 autoloader without Composer, the suite's convention (conventions.md §2).
spl_autoload_register( static function ( string $class ): void {
	if ( str_starts_with( $class, 'Kaupang\\LeanCart\\' ) ) {
		$file = KAUPANG_LEAN_CART_PATH . 'includes/' . strtr( substr( $class, 17 ), '\\', '/' ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );

// HPOS: never touches orders (Store API cart only). Blocks: a Store API client; notices stay live on cart and checkout.
add_action( 'before_woocommerce_init', static function (): void {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

// On plugins_loaded, not when the file loads: a theme or another plugin can unhook it.
add_action( 'plugins_loaded', [ \Kaupang\LeanCart\Plugin::class, 'boot' ] );
