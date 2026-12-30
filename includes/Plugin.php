<?php
declare( strict_types=1 );

namespace Kaupang\LeanCart;

defined( 'ABSPATH' ) || exit;

/**
 * Boot wiring: which class answers which hook. A class loads when its hook fires, so wp-admin loads this file only.
 */
final class Plugin {

	public static function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		\load_plugin_textdomain( 'kaupang-lean-cart', false, dirname( \plugin_basename( KAUPANG_LEAN_CART_FILE ) ) . '/languages' );

		\add_filter( 'rest_post_dispatch', [ self::class, 'syncCookies' ], 10, 3 );
		if ( class_exists( 'WCS_ATT' ) ) {
			\add_filter( 'woocommerce_store_api_add_to_cart_data', [ Engines\AllProductsSubs::class, 'relayPlan' ], 10, 2 );
			\add_action( 'woocommerce_blocks_loaded', [ Engines\AllProductsSubs::class, 'storeApi' ] );
		}
		if ( \is_admin() ) {
			return;
		}

		\add_action( 'wp_enqueue_scripts', [ Assets::class, 'enqueue' ] );
		// WooCommerce's own cart refresh: HTML over AJAX, with the session locked meanwhile.
		\add_action( 'wp_enqueue_scripts', static fn() => \wp_dequeue_script( 'wc-cart-fragments' ), 20 );
		\add_filter( 'script_module_data_@kaupang/lean-cart/config', [ Assets::class, 'config' ] );
		\add_filter( 'kaupang/lean-cart/extensions', [ self::class, 'engines' ], 5 );
		\add_action( 'woocommerce_checkout_order_review', [ Checkout::class, 'mount' ], 5 );
		\add_action( 'template_redirect', [ Notices::class, 'wrap' ] );
		\add_action( 'template_redirect', [ Notices::class, 'syncCookie' ], PHP_INT_MAX, 0 );
		\add_filter( 'wp_redirect', [ Notices::class, 'onRedirect' ] );
	}

	/** WooCommerce's own subscription plugins don't know the cart, so their extensions are here. */
	public static function engines( array $extensions ): array {
		if ( class_exists( 'WC_Subscriptions' ) ) {
			$extensions['subscriptions'] = Engines\Subscriptions::extension();
		}
		if ( class_exists( 'WCS_ATT' ) ) {
			$extensions['all-products-subs'] = Engines\AllProductsSubs::extension();
		}
		return $extensions;
	}

	/**
	 * Set the cart cookies again once a Store API request has its answer.
	 *
	 * WooCommerce sets them on woocommerce_add_to_cart, before the totals are calculated, so woocommerce_cart_hash comes
	 * out different from what every later page writes for the same cart; a changed or removed line sets none at all. The
	 * count shown before the cart is read is kept by that hash, so the two must agree.
	 */
	public static function syncCookies( mixed $response, mixed $server, \WP_REST_Request $request ): mixed {
		if ( str_starts_with( $request->get_route(), '/wc/store/' ) && \WC()->cart ) {
			\WC()->cart->maybe_set_cart_cookies();
		}
		return $response;
	}
}
