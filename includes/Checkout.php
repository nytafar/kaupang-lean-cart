<?php
declare( strict_types=1 );

namespace Kaupang\LeanCart;

use Automattic\WooCommerce\Blocks\Domain\Services\Hydration;
use Automattic\WooCommerce\Blocks\Package;

defined( 'ABSPATH' ) || exit;

/** The shortcode checkout: the cart's own lines in the order review, painted from the cart the page was made with. */
final class Checkout {

	/** What the store reads of the Store API's cart (cart-store.js; tools/check-cart-queue.mjs holds the two together). */
	private const array SEED = [
		'cart'        => [ 'items', 'coupons', 'totals', 'needs_shipping', 'shipping_rates', 'extensions' ],
		'cart_totals' => [ 'total_items', 'total_items_tax', 'total_price', 'total_tax', 'total_shipping', 'total_shipping_tax' ],
		'item'        => [ 'key', 'parent_item_key', 'id', 'type', 'name', 'quantity', 'quantity_limits', 'permalink', 'variation', 'item_data', 'extensions', 'prices', 'totals', 'images' ],
		'item_prices' => [ 'price' ],
		'item_totals' => [ 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_total_tax' ],
		'image'       => [ 'src', 'thumbnail', 'srcset', 'alt' ],
		'rate'        => [ 'selected' ],
	];

	/**
	 * Whether the order review gets the cart's lines: on the checkout page, not its endpoints (order-pay, order-received),
	 * and not a FunnelKit checkout, which has its own layout and summary.
	 */
	public static function hasLines(): bool {
		if ( ! \is_checkout() || \is_wc_endpoint_url() || ( \function_exists( 'wfacp_template' ) && \wfacp_template() ) ) {
			return false;
		}
		/**
		 * False keeps WooCommerce's own item rows in the order review.
		 *
		 * @param bool $enabled default true
		 */
		return (bool) \apply_filters( 'kaupang/lean-cart/checkout_lines', true );
	}

	/**
	 * Whether the page carries the cart for them.
	 *
	 * ponytail: the shortcode in the page's content only, not WooCommerce's "classic shortcode" block; that page paints
	 * after the first read.
	 */
	public static function seeds(): bool {
		return self::hasLines() && \wc_post_content_has_shortcode( 'woocommerce_checkout' ) && \WC()->cart && ! \WC()->cart->is_empty();
	}

	/**
	 * The place for the lines, before the review table (woocommerce_order_review runs at 10) and outside the part that
	 * update_order_review replaces. Hidden until modules/checkout-lines.js has shown lines in it; until then, and without
	 * the script, WooCommerce's own rows are the summary.
	 */
	public static function mount(): void {
		if ( ! self::hasLines() ) {
			return;
		}
		// The two rules that make the place a state are here, not in lean-cart.css, so that they hold with
		// kaupang/lean-cart/disable_styles too. !important: themes lay these rows out with long selectors.
		echo '<style>.lean-cart--checkout[hidden]{display:none!important}'
			. '.lean-cart--checkout:not([hidden])~.woocommerce-checkout-review-order-table :is(thead,tr.cart_item){display:none!important}</style>'
			. '<div class="lean-cart lean-cart--checkout" data-lean-cart="checkout-lines" tabindex="-1" hidden>'
			. '<div data-lean-cart="checkout-items" role="list"></div>'
			. '<div data-lean-cart="error" role="alert" hidden></div>'
			. '<div class="screen-reader-text" data-lean-cart="checkout-status" role="status"></div>'
			. '</div>';
	}

	/**
	 * The cart as the Store API answers it, cut down to SEED, or null. Made in the request, by WooCommerce's own
	 * hydration, as its block checkout does it.
	 *
	 * The classic checkout must come out as without it, on WooCommerce 10.x and 11.x alike:
	 * - only a cart the page has calculated: the route would calculate it itself, in block mode (another default shipping
	 *   method, saved; shipping hidden until an address is entered);
	 * - what the read changes is put back however it ends: the cart's context, which WooCommerce restores only from 11.1,
	 *   the shipping packages, the whole session (notices, chosen shipping method), and the Store API's nonce check, which
	 *   before 11.1 an \Error in the route leaves off for the rest of the request.
	 */
	public static function seed(): ?array {
		$wc = \WC();
		if ( ! \did_action( 'woocommerce_after_calculate_totals' ) || ! $wc->cart || ! $wc->session instanceof \WC_Session || ! class_exists( Hydration::class ) || ! class_exists( Package::class ) ) {
			return null;
		}
		$service  = Package::container()->get( Hydration::class );
		$context  = $wc->cart->cart_context;
		$packages = $wc->shipping()->packages;
		// WC_Session has no public way to read or put back all of its data.
		$session = ( fn() => [ $this->_data, $this->_dirty ] )->call( $wc->session );
		try {
			$cart = $service->get_rest_api_response_data( '/wc/store/v1/cart' )['body'] ?? null;
		} catch ( \Throwable ) {
			$cart = null; // the lines are painted after the first read, as without a seed
		} finally {
			$wc->cart->cart_context   = $context;
			$wc->shipping()->packages = $packages;
			( function ( array $saved ): void {
				[ $this->_data, $this->_dirty ] = $saved;
			} )->call( $wc->session, $session );
			\remove_filter( 'woocommerce_store_api_disable_nonce_check', [ $service, 'disable_nonce_check_callback' ] );
		}
		return is_array( $cart ) && ! empty( $cart['items'] ) ? self::cut( $cart ) : null;
	}

	/** No addresses, payment methods, cross-sells or descriptions; of the shipping rates only whether one is selected. */
	private static function cut( array $cart ): array {
		$keep = static fn( mixed $data, string $part ): array => array_intersect_key( (array) $data, array_flip( self::SEED[ $part ] ) );

		$seed           = $keep( $cart, 'cart' );
		$seed['totals'] = $keep( $cart['totals'] ?? [], 'cart_totals' );
		$seed['items']  = array_map( static fn( mixed $item ): array => [
			'prices' => $keep( ( (array) $item )['prices'] ?? [], 'item_prices' ),
			'totals' => $keep( ( (array) $item )['totals'] ?? [], 'item_totals' ),
			'images' => array_map( static fn( mixed $image ): array => $keep( $image, 'image' ), array_slice( array_values( (array) ( ( (array) $item )['images'] ?? [] ) ), 0, 1 ) ),
		] + $keep( $item, 'item' ), $cart['items'] );
		$seed['shipping_rates'] = array_map( static fn( mixed $package ): array => [
			'shipping_rates' => array_map( static fn( mixed $rate ): array => $keep( $rate, 'rate' ), (array) ( ( (array) $package )['shipping_rates'] ?? [] ) ),
		], (array) ( $cart['shipping_rates'] ?? [] ) );
		return $seed;
	}
}
