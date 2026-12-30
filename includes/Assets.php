<?php
declare( strict_types=1 );

namespace Kaupang\LeanCart;

defined( 'ABSPATH' ) || exit;

/**
 * The script modules, their config and the drawer's stylesheet.
 *
 * WordPress' own script modules: one import map, the entry point `@kaupang/lean-cart/init` with its static imports
 * preloaded, and the extensions and the classic pages' modules as dynamic imports.
 */
final class Assets {

	public const string STYLE = 'kaupang-lean-cart-styles';

	/** Imported by the entry point: name => [ file, what it imports itself ]. */
	private const array CORE = [
		'config' => [ 'cart-config.js', [] ],
		'api'    => [ 'cart-api.js', [ 'config' ] ],
		'store'  => [ 'cart-store.js', [ 'api', 'config' ] ],
		'ui'     => [ 'cart-ui.js', [ 'config' ] ],
		'add'    => [ 'cart-add.js', [ 'store' ] ],
	];

	/** @var list<array{module: string, data: array<string, mixed>}> what enqueue() found, for config() */
	private static array $extensions = [];

	public static function enqueue(): void {
		self::style();

		foreach ( self::CORE as $name => [ $file, $imports ] ) {
			self::module( $name, $file, $imports );
		}
		self::module( 'classic-pages', 'modules/classic-pages.js' );
		self::module( 'checkout-lines', 'modules/checkout-lines.js' );
		self::$extensions = self::extensions();

		// The checkout's lines need them all at once: preloaded there. The script still import()s them, so one that
		// fails to load leaves the drawer.
		$import  = Checkout::seeds() ? 'static' : 'dynamic';
		$dynamic = [ ...array_column( self::$extensions, 'module' ), self::id( 'classic-pages' ), self::id( 'checkout-lines' ) ];
		self::module( 'init', 'cart-init.js', array_keys( self::CORE ), array_map( static fn( string $id ): array => [ 'id' => $id, 'import' => $import ], $dynamic ) );
		\wp_enqueue_script_module( self::id( 'init' ) );

		/** The cart's script modules are registered and enqueued: a script that imports `@kaupang/lean-cart/store` can be too. */
		\do_action( 'kaupang/lean-cart/enqueue_scripts' );
	}

	/**
	 * Register one of the cart's modules.
	 *
	 * @param list<string>                             $imports the cart's own modules it imports
	 * @param list<array{id: string, import: string}> $more    other modules it may import
	 * @return string its id
	 */
	public static function module( string $name, string $file, array $imports = [], array $more = [] ): string {
		\wp_register_script_module( self::id( $name ), KAUPANG_LEAN_CART_URL . "assets/js/{$file}", [ ...array_map( self::id( ... ), $imports ), ...$more ], (string) filemtime( KAUPANG_LEAN_CART_PATH . "assets/js/{$file}" ) );
		return self::id( $name );
	}

	private static function id( string $name ): string {
		return "@kaupang/lean-cart/{$name}";
	}

	/** @return list<array{module: string, data: array<string, mixed>}> */
	private static function extensions(): array {
		/**
		 * Who extends the cart on this page (README, "Extending the cart").
		 *
		 * An extension registers a script module (`wp_register_script_module()`) and adds itself. The cart imports the
		 * module, and calls its `init( store, data )` before it shows a cart.
		 *
		 * @param array<string, array{module: string, data?: array<string, mixed>}> $extensions
		 */
		$extensions = [];
		foreach ( (array) \apply_filters( 'kaupang/lean-cart/extensions', [] ) as $name => $extension ) {
			$module = is_array( $extension ) ? (string) ( $extension['module'] ?? '' ) : '';
			if ( \wp_script_modules()->get_registered( $module ) === null ) {
				\_doing_it_wrong( 'kaupang/lean-cart/extensions', \esc_html( "«{$name}» names a script module that is not registered." ), '0.6.0' );
				continue; // WordPress prints no module that depends on one it doesn't know: the cart would be gone
			}
			$extensions[] = [ 'module' => $module, 'data' => (array) ( $extension['data'] ?? [] ) ];
		}
		return $extensions;
	}

	private static function style(): void {
		/**
		 * True leaves the cart without the plugin's stylesheet, for a theme with its own.
		 *
		 * @param bool $disable default false
		 */
		if ( \apply_filters( 'kaupang/lean-cart/disable_styles', false ) ) {
			return;
		}
		$file = 'assets/css/lean-cart.css';
		\wp_register_style( self::STYLE, KAUPANG_LEAN_CART_URL . $file, [], (string) filemtime( KAUPANG_LEAN_CART_PATH . $file ) );
		if ( Checkout::hasLines() ) {
			\wp_enqueue_style( self::STYLE ); // they show with the page; elsewhere the drawer is closed (drawerCss)
		}
	}

	/** The stylesheet's address where the page doesn't load it itself: cart-init.js fetches it on the first interaction. */
	private static function drawerCss(): string {
		$style = \wp_styles()->registered[ self::STYLE ] ?? null;
		return $style && ! \wp_style_is( self::STYLE, 'enqueued' ) && ! \wp_style_is( self::STYLE, 'done' ) ? \add_query_arg( 'ver', $style->ver, $style->src ) : '';
	}

	/** What cart-config.js reads. Built when WordPress prints it in the footer: the checkout has calculated the cart by then. */
	public static function config( array $data ): array {
		$seed = Checkout::seeds() ? Checkout::seed() : null;
		return $data + self::settings() + [ 'drawerCss' => self::drawerCss() ] + ( $seed === null ? [] : [ 'cart' => $seed ] );
	}

	/** @return array<string, mixed> */
	private static function settings(): array {
		$api = \esc_url_raw( \rest_url( 'wc/store/v1/' ) );
		/**
		 * The config the cart's scripts read.
		 *
		 * @param array<string, mixed> $config
		 */
		return (array) \apply_filters( 'kaupang/lean-cart/config', [
			'storeApiBase'        => $api,
			/** Put on every address of the Store API. The Store API has no page behind it, so kaupang-languages says the page's language here. */
			'storeApiQuery'       => ltrim( substr( (string) \apply_filters( 'kaupang/languages/carry', $api ), strlen( $api ) ), '?&' ),
			'nonce'               => \wp_create_nonce( 'wc_store_api' ),
			'checkoutUrl'         => \wc_get_checkout_url(),
			'cartUrl'             => \wc_get_cart_url(),
			'currency'            => self::currency(),
			/** True shows the names of a variation's attributes beside their values. */
			'showVariationLabels' => \apply_filters( 'kaupang/lean-cart/show_variation_labels', false ),
			'imageSizes'          => '56px', // the thumbnail's `sizes`: a theme that draws it larger sets its width here
			'extensions'          => self::$extensions,
			/** The cart's texts. */
			'i18n'                => \apply_filters( 'kaupang/lean-cart/i18n', self::texts() ),
		] );
	}

	/** @return array<string, string> */
	private static function texts(): array {
		return [
			'emptyCart'        => \__( 'Your cart is empty', 'kaupang-lean-cart' ),
			'item'             => \__( 'item', 'kaupang-lean-cart' ),
			'items'            => \__( 'items', 'kaupang-lean-cart' ),
			'remove'           => \__( 'Remove', 'kaupang-lean-cart' ),
			/* translators: link on a cart line, to the page where its choices can be changed */
			'edit'             => \__( 'Edit', 'kaupang-lean-cart' ),
			'subtotal'         => \__( 'Subtotal', 'kaupang-lean-cart' ),
			'total'            => \__( 'Total', 'kaupang-lean-cart' ),
			'shipping'         => \__( 'Shipping', 'kaupang-lean-cart' ),
			'freeShipping'     => \__( 'Free', 'kaupang-lean-cart' ),
			/* translators: shipping row before a shipping rate is chosen (no address yet) */
			'shippingPending'  => \__( 'Calculated at checkout', 'kaupang-lean-cart' ),
			'updateError'      => \__( 'Could not update', 'kaupang-lean-cart' ),
			/* translators: the classic checkout's order lines (screen reader name) */
			'checkoutLines'    => \__( 'Items in the order', 'kaupang-lean-cart' ),
			/* translators: screen reader, after a quantity change: 1: product name, 2: new quantity */
			'lineQuantity'     => \__( '%1$s, quantity %2$s', 'kaupang-lean-cart' ),
			/* translators: screen reader, after a line was removed: product name */
			'lineRemoved'      => \__( '%s has been removed', 'kaupang-lean-cart' ),
			/* translators: screen reader, the cart line's minus button: product name */
			'decreaseQuantity' => \__( 'Decrease quantity of %s', 'kaupang-lean-cart' ),
			/* translators: screen reader, the cart line's quantity */
			'quantity'         => \__( 'Quantity', 'kaupang-lean-cart' ),
			/* translators: screen reader, the cart line's plus button: product name */
			'increaseQuantity' => \__( 'Increase quantity of %s', 'kaupang-lean-cart' ),
		];
	}

	/**
	 * How WooCommerce prints an amount: what wc_price() goes by, so the cart's amounts read as WooCommerce's totals do
	 * ("kr 327", "kr 1 813,20"). `minorUnit` is what the Store API's whole numbers are in, `decimals` what is shown. Not
	 * covered: the filters `raw_woocommerce_price` and `formatted_woocommerce_price`, which change the number itself.
	 */
	private static function currency(): array {
		$args   = \apply_filters( 'wc_price_args', [
			'ex_tax_label'       => false,
			'currency'           => '',
			'decimal_separator'  => \wc_get_price_decimal_separator(),
			'thousand_separator' => \wc_get_price_thousand_separator(),
			'decimals'           => \wc_get_price_decimals(),
			'price_format'       => \get_woocommerce_price_format(),
			'in_span'            => true,
			'aria-hidden'        => false,
		] );
		$symbol = \get_woocommerce_currency_symbol( $args['currency'] );
		$text   = static fn( mixed $html ): string => html_entity_decode( (string) $html, ENT_QUOTES, 'UTF-8' );
		// What stands around the number: "%1$s&nbsp;%2$s" is the prefix "kr" and a no-break space.
		[ $prefix, $suffix ] = array_pad( explode( "\0", sprintf( $args['price_format'], $symbol, "\0" ), 2 ), 2, '' );

		return [
			'code'              => $args['currency'] ?: \get_woocommerce_currency(),
			'symbol'            => $text( $symbol ),
			'minorUnit'         => \wc_get_price_decimals(),
			'decimals'          => (int) $args['decimals'],
			'decimalSeparator'  => $text( $args['decimal_separator'] ),
			'thousandSeparator' => $text( $args['thousand_separator'] ),
			'prefix'            => $text( $prefix ),
			'suffix'            => $text( $suffix ),
			'trimZeros'         => (bool) \apply_filters( 'woocommerce_price_trim_zeros', false ),
		];
	}
}
