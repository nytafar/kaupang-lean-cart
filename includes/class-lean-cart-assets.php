<?php
/**
 * Script modules and the drawer stylesheet.
 *
 * Core script modules (one import map, printed by core): the entry point
 * @kaupang/lean-cart/init with its static imports preloaded, and the extension
 * and classic-page modules as dynamic imports. The config goes through
 * script_module_data_@kaupang/lean-cart/config.
 */

defined( 'ABSPATH' ) || exit;

class Lean_Cart_Assets {

	/** Statically imported modules: id suffix => [ file, static deps ]. */
	private const array CORE = [
		'config' => [ 'cart-config.js', [] ],
		'api'    => [ 'cart-api.js', [ 'config' ] ],
		'store'  => [ 'cart-store.js', [ 'api', 'config' ] ],
		'ui'     => [ 'cart-ui.js', [ 'config' ] ],
		'add'    => [ 'cart-add.js', [ 'store' ] ],
	];

	/** Extension modules (modules/<name>.js) => their key in config.modules. */
	private const array EXTENSIONS = [
		'subscriptions'         => 'subscriptions',
		'mix-and-match'         => 'mixAndMatch',
		'all-products-subs'     => 'allProductsSubs',
		'sublium-subscriptions' => 'subliumSubscriptions',
		'kaupang-subscriptions' => 'kaupangSubscriptions',
	];

	private string $css_url = '';

	public function __construct() {
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		add_filter( 'script_module_data_@kaupang/lean-cart/config', [ $this, 'module_data' ] );
	}

	/** Which extension modules this shop runs: modules/<name> => active. */
	private static function extensions(): array {
		return [
			'subscriptions'         => class_exists( 'WC_Subscriptions' ),
			'mix-and-match'         => class_exists( 'WC_Mix_and_Match' ),
			'all-products-subs'     => class_exists( 'WCS_ATT' ),
			'sublium-subscriptions' => class_exists( '\Sublium_WCS\Plugin' ) || function_exists( 'sublium_init' ),
			'kaupang-subscriptions' => class_exists( 'Lean_Cart_Kaupang_Subscriptions', false ), // loaded where it runs (Lean_Cart::load_modules())
		];
	}

	public function enqueue(): void {
		$this->register_styles();
		$this->enqueue_modules();
	}

	private function register_styles(): void {
		$this->css_url = '';

		/**
		 * Filter: kaupang/lean-cart/disable_styles
		 *
		 * Return true to prevent the plugin from loading its CSS.
		 * Useful when the theme provides its own cart styles.
		 *
		 * @param bool $disable Default false.
		 */
		if ( apply_filters( 'kaupang/lean-cart/disable_styles', false ) ) {
			return;
		}

		$css_file = KAUPANG_LEAN_CART_PATH . 'assets/css/lean-cart.css';
		$ver      = file_exists( $css_file ) ? (string) filemtime( $css_file ) : KAUPANG_LEAN_CART_VERSION;

		wp_register_style( 'kaupang-lean-cart-styles', KAUPANG_LEAN_CART_URL . 'assets/css/lean-cart.css', [], $ver );
		$this->css_url = add_query_arg( 'ver', $ver, KAUPANG_LEAN_CART_URL . 'assets/css/lean-cart.css' );

		// The checkout lines show with the page. Elsewhere everything it styles
		// sits in the closed drawer, and cart-init.js fetches it on the first
		// interaction (config.drawerCss).
		if ( Lean_Cart_Hooks::checkout_lines() ) {
			wp_enqueue_style( 'kaupang-lean-cart-styles' );
		}
	}

	private function enqueue_modules(): void {
		$id  = static fn( string $name ): string => '@kaupang/lean-cart/' . $name;
		$url = static fn( string $file ): string => KAUPANG_LEAN_CART_URL . 'assets/js/' . $file;
		$ver = static fn( string $file ): string => (string) filemtime( KAUPANG_LEAN_CART_PATH . 'assets/js/' . $file );

		foreach ( self::CORE as $name => [ $file, $deps ] ) {
			wp_register_script_module( $id( $name ), $url( $file ), array_map( $id, $deps ), $ver( $file ) );
		}

		// A page with the checkout lines runs the bridge, the lines and the
		// extensions at once (imported by cart-init.js): preload them there.
		// The JS still import()s them, so one that fails to load leaves the drawer.
		$import  = Lean_Cart_Hooks::seeds_checkout() ? 'static' : 'dynamic';
		$dynamic = [];
		foreach ( array_keys( array_filter( self::extensions() ) ) as $name ) {
			wp_register_script_module( $id( $name ), $url( "modules/{$name}.js" ), [ $id( 'config' ) ], $ver( "modules/{$name}.js" ) );
			$dynamic[] = [ 'id' => $id( $name ), 'import' => $import ];
		}
		// No imports of their own (cart-init.js passes what they need).
		foreach ( [ 'classic-pages', 'checkout-lines' ] as $name ) {
			wp_register_script_module( $id( $name ), $url( "modules/{$name}.js" ), [], $ver( "modules/{$name}.js" ) );
			$dynamic[] = [ 'id' => $id( $name ), 'import' => $import ];
		}

		wp_enqueue_script_module(
			$id( 'init' ),
			$url( 'cart-init.js' ),
			array_merge( array_map( $id, array_keys( self::CORE ) ), $dynamic ),
			$ver( 'cart-init.js' )
		);

		/**
		 * Action: kaupang/lean-cart/enqueue_scripts
		 *
		 * Fires after lean cart's script modules are enqueued.
		 * Use this to enqueue additional scripts that depend on the cart.
		 */
		do_action( 'kaupang/lean-cart/enqueue_scripts' );
	}

	/**
	 * The config, printed by core in the footer as JSON for cart-config.js.
	 * Built when it prints: on the shortcode checkout the cart is calculated by then.
	 */
	public function module_data( array $data ): array {
		$config = $this->build_config();

		$config['drawerCss'] = $this->css_url && ! wp_style_is( 'kaupang-lean-cart-styles', 'enqueued' ) && ! wp_style_is( 'kaupang-lean-cart-styles', 'done' )
			? $this->css_url
			: '';

		$cart = Lean_Cart_Hooks::seeds_checkout() ? Lean_Cart_Hooks::cart_seed() : null;
		if ( $cart ) {
			$config['cart'] = $cart;
		}

		return $data + $config;
	}

	/**
	 * How WooCommerce prints an amount: wc_price()'s own inputs (its `wc_price_args`
	 * filter, the store's currency position and separators, `woocommerce_price_trim_zeros`),
	 * so the cart's amounts read as WooCommerce's totals rows do ("kr 327", "kr 1 813,20").
	 * `minorUnit` is what the Store API's integer amounts are in; `decimals` is what is shown.
	 * Not covered: the `raw_woocommerce_price` and `formatted_woocommerce_price` filters,
	 * which act on the number itself.
	 */
	private static function price_format(): array {
		$args   = apply_filters( 'wc_price_args', [
			'ex_tax_label'       => false,
			'currency'           => '',
			'decimal_separator'  => wc_get_price_decimal_separator(),
			'thousand_separator' => wc_get_price_thousand_separator(),
			'decimals'           => wc_get_price_decimals(),
			'price_format'       => get_woocommerce_price_format(),
			'in_span'            => true,
			'aria-hidden'        => false,
		] );
		$symbol = get_woocommerce_currency_symbol( $args['currency'] );
		// The format around the number: "%1$s&nbsp;%2$s" is the prefix "kr" + a no-break space.
		[ $prefix, $suffix ] = array_pad( explode( "\0", sprintf( $args['price_format'], $symbol, "\0" ), 2 ), 2, '' );

		return [
			'code'              => $args['currency'] ?: get_woocommerce_currency(),
			'symbol'            => html_entity_decode( $symbol, ENT_QUOTES, 'UTF-8' ),
			'minorUnit'         => wc_get_price_decimals(),
			'decimals'          => (int) $args['decimals'],
			'decimalSeparator'  => html_entity_decode( (string) $args['decimal_separator'], ENT_QUOTES, 'UTF-8' ),
			'thousandSeparator' => html_entity_decode( (string) $args['thousand_separator'], ENT_QUOTES, 'UTF-8' ),
			'prefix'            => html_entity_decode( $prefix, ENT_QUOTES, 'UTF-8' ),
			'suffix'            => html_entity_decode( $suffix, ENT_QUOTES, 'UTF-8' ),
			'trimZeros'         => (bool) apply_filters( 'woocommerce_price_trim_zeros', false ),
		];
	}

	private function build_config(): array {
		$config = [
			'storeApiBase' => esc_url_raw( rest_url( 'wc/store/v1/' ) ),
			'nonce'        => wp_create_nonce( 'wc_store_api' ),
			'checkoutUrl'  => wc_get_checkout_url(),
			'cartUrl'      => wc_get_cart_url(),
			'currency'     => self::price_format(),
			'showVariationLabels' => apply_filters( 'kaupang/lean-cart/show_variation_labels', false ),
			// The line thumbnail's `sizes`: its rendered width (a theme that draws it larger sets that here).
			'imageSizes'   => '56px',
			'modules'      => array_combine( self::EXTENSIONS, self::extensions() ),
			'i18n'         => apply_filters( 'kaupang/lean-cart/i18n', [
				'emptyCart'    => __( 'Your cart is empty', 'kaupang-lean-cart' ),
				'item'         => __( 'item', 'kaupang-lean-cart' ),
				'items'        => __( 'items', 'kaupang-lean-cart' ),
				'remove'       => __( 'Remove', 'kaupang-lean-cart' ),
				/* translators: link on a cart line, to the page where its choices can be changed */
				'edit'         => __( 'Edit', 'kaupang-lean-cart' ),
				'subtotal'     => __( 'Subtotal', 'kaupang-lean-cart' ),
				'total'        => __( 'Total', 'kaupang-lean-cart' ),
				'shipping'     => __( 'Shipping', 'kaupang-lean-cart' ),
				'freeShipping' => __( 'Free', 'kaupang-lean-cart' ),
				/* translators: shipping row before a shipping rate is chosen (no address yet) */
				'shippingPending' => __( 'Calculated at checkout', 'kaupang-lean-cart' ),
				'updateError'  => __( 'Could not update', 'kaupang-lean-cart' ),
				/* translators: the classic checkout's order lines (screen reader name) */
				'checkoutLines' => __( 'Items in the order', 'kaupang-lean-cart' ),
				/* translators: screen reader, after a quantity change: 1: product name, 2: new quantity */
				'lineQuantity' => __( '%1$s, quantity %2$s', 'kaupang-lean-cart' ),
				/* translators: screen reader, after a line was removed: product name */
				'lineRemoved'  => __( '%s has been removed', 'kaupang-lean-cart' ),
				/* translators: screen reader, the cart line's minus button: product name */
				'decreaseQuantity' => __( 'Decrease quantity of %s', 'kaupang-lean-cart' ),
				/* translators: screen reader, the cart line's quantity */
				'quantity'     => __( 'Quantity', 'kaupang-lean-cart' ),
				/* translators: screen reader, the cart line's plus button: product name */
				'increaseQuantity' => __( 'Increase quantity of %s', 'kaupang-lean-cart' ),
			] ),
		];

		/**
		 * Filter: kaupang/lean-cart/config
		 *
		 * Modify the configuration object passed to the JS cart.
		 * Extension modules use this to add their own config keys.
		 *
		 * @param array $config The configuration array.
		 */
		return apply_filters( 'kaupang/lean-cart/config', $config );
	}
}
