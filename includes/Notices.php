<?php
declare( strict_types=1 );

namespace Kaupang\LeanCart;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce's notices beside a page cache.
 *
 * The cart gives its own feedback, and its Store API calls make no notices. They come only from forms posted without the
 * script. Two rules keep those working without a notice ending up in a page that others get from the cache:
 *
 * 1. A page that is looked at (GET) prints notices inside <noscript>: seen without the script, not with it. The cart, the
 *    checkout and the account print them as always, and so does the answer to a posted form, which is never cached and may
 *    say what was wrong with it.
 * 2. While a notice waits, a cookie is set. A page cache should let a request with it through, so that the page that prints
 *    the notice is made fresh and never kept. The cookie goes with the first request that has nothing waiting.
 */
final class Notices {

	private const string PRINTER = 'woocommerce_output_all_notices';

	public static function wrap(): void {
		$posted = ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', [ 'GET', 'HEAD' ], true );
		/**
		 * True prints notices as WooCommerce does on this request.
		 *
		 * @param bool $live default: the cart, the checkout, the account, or a posted form
		 */
		if ( \apply_filters( 'kaupang/lean-cart/live_notices', $posted || \is_cart() || \is_checkout() || \is_account_page() ) ) {
			return;
		}
		// On every hook that has it: WooCommerce's own, and any a theme added.
		foreach ( $GLOBALS['wp_filter'] as $hook => $callbacks ) {
			$priority = $callbacks->has_filter( $hook, self::PRINTER );
			if ( false !== $priority ) {
				\remove_action( $hook, self::PRINTER, $priority );
				\add_action( $hook, [ self::class, 'print' ], $priority );
			}
		}
	}

	public static function print(): void {
		echo '<noscript>';
		\woocommerce_output_all_notices();
		echo '</noscript>';
	}

	public static function syncCookie(): void {
		if ( ! \WC()->session || headers_sent() ) {
			return;
		}
		/**
		 * The name of the cookie that says a notice waits.
		 *
		 * @param string $name default 'lc_notice'
		 */
		$name    = (string) \apply_filters( 'kaupang/lean-cart/notice_cookie', 'lc_notice' );
		$waiting = \wc_notice_count() > 0;
		if ( $waiting !== isset( $_COOKIE[ $name ] ) ) {
			\wc_setcookie( $name, $waiting ? '1' : '', $waiting ? 0 : time() - HOUR_IN_SECONDS );
		}
	}

	/** A posted form (add to cart, sign in) adds its notice and redirects before template_redirect. */
	public static function onRedirect( mixed $location ): mixed {
		self::syncCookie();
		return $location;
	}
}
