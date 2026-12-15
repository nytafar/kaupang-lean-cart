<?php
/**
 * Check: Lean Cart loads through core script modules (one import map, static
 * imports preloaded, config as module data) and keeps its cross-context hooks.
 *
 *   gp wp <site> eval-file wp-content/plugins/kaupang-lean-cart/tools/check.php
 *
 * Calls only Lean Cart's own wp_enqueue_scripts callback (firing the whole
 * action under CLI runs every plugin's), then prints what core would print in
 * the footer. Writes nothing. Exits non-zero on failure. No admin assets, so no
 * foreign-screen check (Pattern E): the plugin hooks no admin_enqueue_scripts.
 *
 * i18n (kaupang-docs#50): the source is English and the Norwegian comes from languages/; under nb_NO every string
 * comes out as it did before the source became English, under en_US none of it is Norwegian.
 */

PHP_SAPI === 'cli' || exit;
defined( 'ABSPATH' ) || exit;

$failed = 0;
$ok     = static function ( bool $cond, string $msg ) use ( &$failed ): void {
	WP_CLI::log( ( $cond ? 'ok   ' : 'FAIL ' ) . $msg );
	$failed += $cond ? 0 : 1;
};

$ok( class_exists( 'Lean_Cart_Assets', false ), 'Lean Cart is loaded (WooCommerce active)' );
if ( $failed ) {
	WP_CLI::error( 'nothing to check' );
}

/** Lean Cart's callbacks on a hook, as "Class::method". */
$own = static function ( string $hook ): array {
	$found = [];
	foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [] as $cbs ) {
		foreach ( $cbs as $cb ) {
			$fn = $cb['function'];
			if ( is_array( $fn ) && is_object( $fn[0] ) && str_starts_with( get_class( $fn[0] ), 'Lean_Cart' ) ) {
				$found[ get_class( $fn[0] ) . '::' . $fn[1] ] = $fn;
			}
		}
	}
	return $found;
};

/** A fresh front-end request's script state, Lean Cart's enqueue run, and what core prints in the footer. */
$render = static function () use ( $own ): string {
	$GLOBALS['wp_script_modules'] = null;
	$GLOBALS['wp_styles']         = null;
	foreach ( $own( 'wp_enqueue_scripts' ) as $name => $fn ) {
		if ( 'Lean_Cart_Assets::enqueue' === $name ) {
			call_user_func( $fn );
		}
	}
	$m = wp_script_modules();
	ob_start();
	$m->print_import_map();
	$m->print_enqueued_script_modules();
	$m->print_script_module_preloads();
	$m->print_script_module_data();
	return (string) ob_get_clean();
};

$data = static function ( string $html ): array {
	preg_match( '#<script[^>]*\bid="wp-script-module-data-@kaupang/lean-cart/config"[^>]*>(.*?)</script>#s', $html, $m );
	return json_decode( $m[1] ?? 'null', true ) ?: [];
};

// ── Loading: no own map, no tag rewrite ─────────────────────────
$ok( [] === $own( 'script_loader_tag' ), 'no script_loader_tag filter of its own' );
$ok( [] === array_filter( array_keys( $own( 'wp_head' ) ), static fn( $n ) => str_contains( $n, 'importmap' ) ), 'no import map printed of its own' );
$ok( [] === $own( 'admin_enqueue_scripts' ), 'no admin assets' );

// ── A catalogue page ────────────────────────────────────────────
$html = $render();
$ok( 1 === substr_count( $html, 'type="importmap"' ), 'one import map (core\'s)' );
foreach ( [ 'config', 'api', 'store', 'ui', 'add' ] as $name ) {
	$ok( (bool) preg_match( '#<link rel="modulepreload" href="[^"]+" id="@kaupang/lean-cart/' . $name . '-js-modulepreload"#', $html ), "static import @kaupang/lean-cart/{$name} is preloaded" );
}
$ok( (bool) preg_match( '#<script(?=[^>]*\btype="module")(?=[^>]*\bsrc="[^"]+/cart-init\.js\?ver=\d+")[^>]*\bid="@kaupang/lean-cart/init-js-module"#', $html ), 'the entry point prints as a module' );
$ok( ! str_contains( $html, 'classic-pages-js-modulepreload' ) && str_contains( $html, '"@kaupang/lean-cart/classic-pages"' ), 'the classic-pages bridge is in the map, not preloaded (dynamic)' );
$config = $data( $html );
$ok( isset( $config['storeApiBase'], $config['nonce'], $config['i18n'], $config['modules'] ), 'config printed as module data' );
$ok( ! empty( $config['drawerCss'] ) && str_contains( $config['drawerCss'], 'lean-cart.css?ver=' ), 'drawer CSS is left to the first interaction (drawerCss set)' );
$ok( ! in_array( 'kaupang-lean-cart-styles', wp_styles()->queue, true ), 'no stylesheet in <head>' );

// ── Prices: the config carries what wc_price() prints ───────────
// formatPrice() (cart-store.js) puts prefix + number + suffix together as below;
// tools/check-cart-queue.mjs proves the JS against staging's wc_price() output.
$as_config = static function ( array $c, int $minor ): string {
	$n = number_format( abs( $minor ) / 10 ** $c['minorUnit'], $c['decimals'], $c['decimalSeparator'], $c['thousandSeparator'] );
	if ( $c['trimZeros'] && $c['decimals'] > 0 ) {
		$n = preg_replace( '/' . preg_quote( $c['decimalSeparator'], '/' ) . '0++$/', '', $n );
	}
	return ( $minor < 0 ? '-' : '' ) . $c['prefix'] . $n . $c['suffix'];
};
$wc_says = static fn( int $minor ): string => html_entity_decode( wp_strip_all_tags( wc_price( $minor / 10 ** wc_get_price_decimals() ) ), ENT_QUOTES, 'UTF-8' );
$prices  = static function ( string $label ) use ( $render, $data, $as_config, $wc_says, $ok ): void {
	$c = $data( $render() )['currency'] ?? [];
	$ok( isset( $c['minorUnit'], $c['decimals'], $c['decimalSeparator'], $c['thousandSeparator'], $c['prefix'], $c['suffix'], $c['trimZeros'] ), "{$label}: config.currency has wc_price()'s inputs" );
	if ( ! isset( $c['prefix'] ) ) {
		return;
	}
	$amounts = [ 32700, 17820, 181320, 0, -5000, 5, 123456789 ];
	$got     = array_map( static fn( $m ) => $as_config( $c, $m ), $amounts );
	$want    = array_map( $wc_says, $amounts );
	$ok( $got === $want, "{$label}: reads as wc_price() (" . implode( ' | ', $want ) . ( $got === $want ? '' : '; got ' . implode( ' | ', $got ) ) . ')' );
};
$prices( 'this store' );
// Another store's settings: the symbol after the number, zeros kept, other separators.
$other = static fn( $v, $o ) => [ 'woocommerce_currency_pos' => 'right_space', 'woocommerce_price_decimal_sep' => '.', 'woocommerce_price_thousand_sep' => ',' ][ $o ] ?? $v;
foreach ( [ 'woocommerce_currency_pos', 'woocommerce_price_decimal_sep', 'woocommerce_price_thousand_sep' ] as $opt ) {
	add_filter( "option_{$opt}", $other, 99, 2 );
}
add_filter( 'woocommerce_price_trim_zeros', '__return_false', 99 );
$prices( 'right_space, no trim' );
remove_filter( 'woocommerce_price_trim_zeros', '__return_false', 99 );
foreach ( [ 'woocommerce_currency_pos', 'woocommerce_price_decimal_sep', 'woocommerce_price_thousand_sep' ] as $opt ) {
	remove_filter( "option_{$opt}", $other, 99 );
}

// ── The shortcode checkout: the lines show with the page ────────
add_filter( 'woocommerce_is_checkout', '__return_true' );
$html = $render();
remove_filter( 'woocommerce_is_checkout', '__return_true' );
$ok( in_array( 'kaupang-lean-cart-styles', wp_styles()->queue, true ), 'checkout: the stylesheet is in <head>' );
$ok( '' === ( $data( $html )['drawerCss'] ?? null ), 'checkout: drawerCss empty' );

// ── Styles off ──────────────────────────────────────────────────
add_filter( 'kaupang/lean-cart/disable_styles', '__return_true' );
$html = $render();
remove_filter( 'kaupang/lean-cart/disable_styles', '__return_true' );
$ok( '' === ( $data( $html )['drawerCss'] ?? null ) && ! wp_style_is( 'kaupang-lean-cart-styles', 'registered' ), 'disable_styles: no sheet, no drawerCss' );

// ── JS: every import is a registered id (a relative path would load a second store) ──
$html   = $render();
$mapped = array_keys( json_decode( preg_replace( '#^.*?<script[^>]*\btype="importmap"[^>]*>(.*?)</script>.*$#s', '$1', $html ), true )['imports'] ?? [] );
$mapped[] = '@kaupang/lean-cart/init';
$dir      = KAUPANG_LEAN_CART_PATH . 'assets/js/';
foreach ( array_merge( glob( $dir . '*.js' ), glob( $dir . 'modules/*.js' ) ) as $file ) {
	$src = (string) file_get_contents( $file );
	preg_match_all( '#(?:^import\b[^\'"]*|\bimport\s*\(\s*)[\'"]([^\'"]+)[\'"]#m', $src, $m );
	$active = $config['modules'] ?? [];
	foreach ( $m[1] as $spec ) {
		$ext = substr( $spec, strlen( '@kaupang/lean-cart/' ) );
		$off = isset( array_flip( [ 'subscriptions', 'mix-and-match', 'all-products-subs', 'sublium-subscriptions', 'kaupang-subscriptions' ] )[ $ext ] ) && ! in_array( $spec, $mapped, true );
		$ok( str_starts_with( $spec, '@kaupang/lean-cart/' ) && ( in_array( $spec, $mapped, true ) || $off ), basename( $file ) . " imports {$spec}" . ( $off ? ' (extension inactive here, not mapped)' : '' ) );
	}
	$ok( ! str_contains( $src, 'window.leanCartConfig' ), basename( $file ) . ' reads no window.leanCartConfig' );
}

// ── Hooks that work outside the page view ───────────────────────
$ok( isset( $own( 'rest_post_dispatch' )['Lean_Cart_Hooks::sync_cart_cookies'] ), 'Store API responses sync the cart cookies (rest_post_dispatch)' );
$ok( false === apply_filters( 'woocommerce_cart_fragment_refresh', true ), 'legacy cart fragments are off' );
$ok( isset( $own( 'woocommerce_checkout_order_review' )['Lean_Cart_Hooks::print_checkout_lines'] ), 'the checkout lines mount prints in the order review' );
$ok( isset( $own( 'template_redirect' )['Lean_Cart_Notices::wrap_notices'] ), 'page-cache-safe notices are hooked' );

// ── i18n (kaupang-docs#50): English in the code, the Norwegian from languages/ ──
// The before-list: every string the plugin showed in Norwegian before its source became English, English source =>
// the Norwegian as it was (kaupang-docs kaupang-languages/research/before-list-2026-12-15.md), plus «Edit», which the
// catalogue translated already. Under nb_NO each must come out exactly so; under en_US as its English source, with no
// Norwegian left. A new string goes in this table and in languages/ (README, "Translations").
$before = [
	'Your cart is empty'      => 'Handlekurven er tom',
	'item'                    => 'vare',
	'items'                   => 'varer',
	'Remove'                  => 'Fjern',
	'Subtotal'                => 'Delsum',
	'Total'                   => 'Totalt',
	'Shipping'                => 'Frakt',
	'Free'                    => 'Gratis',
	'Calculated at checkout'  => 'Beregnes i kassen',
	'Could not update'        => 'Kunne ikke oppdatere',
	'Items in the order'      => 'Varer i bestillingen',
	'%1$s, quantity %2$s'     => '%1$s, antall %2$s',
	'%s has been removed'     => '%s er fjernet',
	'Decrease quantity of %s' => 'Reduser antall %s',
	'Quantity'                => 'Antall',
	'Increase quantity of %s' => 'Øk antall %s',
	'day'                     => 'dag',
	'week'                    => 'uke',
	'month'                   => 'måned',
	'year'                    => 'år',
	'Every %s'                => 'Hver %s',
	'Every %1$d %2$s'         => 'Hver %1$d. %2$s',
	'Subscription'            => 'Abonnement',
	'Sign-up fee'             => 'Oppstartsavgift',
	'Free trial'              => 'Gratis prøveperiode',
	'One-time purchase'       => 'Engangskjøp',
	'Renews'                  => 'Fornyes',
	'Due today'               => 'Betales i dag',
	'Next payment'            => 'Neste betaling',
	'Trial period'            => 'Prøveperiode',
	'Purchase'                => 'Kjøp',
	'Joins your package, %s'  => 'Blir med i pakken din, %s',
	'every delivery'          => 'hver levering',
	'every other delivery'    => 'annenhver levering',
	'every %d deliveries'     => 'hver %d. levering',
	'Selection'               => 'Sammensetning',
	'%d chosen'               => '%d valgt',
	'Edit'                    => 'Endre',
];
$domain = 'kaupang-lean-cart';
$norsk  = static fn( string $s ): bool => (bool) preg_match( '/[æøåÆØÅ]/u', $s );

// Every gettext msgid of this domain in the shipped PHP; no Norwegian left in a PHP string literal or inline HTML.
$msgids = [];
foreach ( array_merge( [ KAUPANG_LEAN_CART_PATH . 'kaupang-lean-cart.php' ], glob( KAUPANG_LEAN_CART_PATH . 'includes/*.php' ), glob( KAUPANG_LEAN_CART_PATH . 'includes/*/*.php' ) ) as $file ) {
	$src = (string) file_get_contents( $file );
	preg_match_all( "#\b(?:__|_e|_x|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(\s*'((?:[^'\\\\]|\\\\.)*)'\s*,\s*'" . $domain . "'#", $src, $mm );
	$msgids = array_merge( $msgids, $mm[1] );
	foreach ( token_get_all( $src ) as $t ) {
		if ( is_array( $t ) && in_array( $t[0], [ T_CONSTANT_ENCAPSED_STRING, T_INLINE_HTML, T_ENCAPSED_AND_WHITESPACE ], true ) && $norsk( $t[1] ) ) {
			$ok( false, basename( $file ) . ":{$t[2]} has Norwegian in the code: " . trim( $t[1] ) );
		}
	}
}
// English that was English before and shows in English under nb_NO too (Store API schema descriptions, one notice):
// not in the table, and not translated.
$english = [
	'Please choose your items before adding this product to the cart.',
	'Active subscription scheme key', 'Whether the item is in subscription mode', 'Human-readable plan description',
	'Whether this item is a Sublium subscription item.', 'Sublium plan ID.', 'Sublium plan type.', 'Sublium plan summary.',
	'Sign-up fee in minor currency units.', 'Initial price in minor currency units.', 'Whether this item has a Sublium downpayment.',
	'Trial duration in days.', 'Next payment date.', 'Recurring cart grouping key.',
	'Whether the cart contains Sublium subscriptions.', 'Recurring totals for Sublium subscription groups.',
];
$loose = array_diff( array_unique( $msgids ), array_keys( $before ), $english );
$ok( [] === $loose, 'every gettext string in the code is in the before-list' . ( $loose ? ': missing ' . implode( ' | ', $loose ) : '' ) );

// The JS: no Norwegian in its code (comments aside), and no Norwegian of the table as a literal. Its strings come from
// the config; its fallbacks are the English sources.
foreach ( array_merge( glob( $dir . '*.js' ), glob( $dir . 'modules/*.js' ) ) as $file ) {
	$code = preg_replace( '#/\*.*?\*/|(?<![:\'"`\\\\])//[^\n]*#s', '', (string) file_get_contents( $file ) );
	$left = array_filter( $before, static fn( string $nb ): bool => (bool) preg_match( '#[\'"`]' . preg_quote( $nb, '#' ) . '[\'"`]#u', $code ) );
	$ok( ! $norsk( $code ) && ! $left, basename( $file ) . ' has no Norwegian in its code' . ( $left ? ': ' . implode( ' | ', $left ) : '' ) );
}

// The compiled catalogues say what the .po says, and the .po what the table says.
$lang = KAUPANG_LEAN_CART_PATH . 'languages/' . $domain . '-nb_NO';
$mo   = new MO();
$php  = is_readable( "{$lang}.l10n.php" ) ? ( include "{$lang}.l10n.php" ) : [];
$ok( $mo->import_from_file( "{$lang}.mo" ) && is_readable( "{$lang}.po" ) && is_readable( KAUPANG_LEAN_CART_PATH . "languages/{$domain}.pot" ), 'languages/ holds the .pot and the nb_NO .po, .mo and .l10n.php' );
foreach ( $before as $en => $nb ) {
	if ( ( $mo->entries[ $en ]->translations[0] ?? null ) !== $nb || ( $php['messages'][ $en ] ?? null ) !== $nb ) {
		$ok( false, "the nb_NO .mo and .l10n.php translate «{$en}» as «{$nb}»" );
	}
}
$extra = array_diff( array_keys( array_filter( $php['messages'] ?? [] ) ), array_keys( $before ) );
$ok( [] === $extra, 'the catalogue translates nothing that is not in the table' . ( $extra ? ': ' . implode( ' | ', $extra ) : '' ) );

/** What a request in $locale shows: the table, and the drawer's config as every module extends it. */
$shows = static function ( string $locale ) use ( $before, $domain ): array {
	switch_to_locale( $locale );
	$out = [];
	foreach ( array_keys( $before ) as $en ) {
		$out[ "__( {$en} )" ] = __( $en, $domain );
	}
	$assets = new ReflectionClass( 'Lean_Cart_Assets' );
	$config = $assets->getMethod( 'build_config' )->invoke( $assets->newInstanceWithoutConstructor() );
	// Modules whose extension is not active here: their config as it would be.
	foreach ( [ 'subscriptions', 'mix-and-match', 'all-products-subs', 'sublium-subscriptions', 'kaupang-subscriptions' ] as $module ) {
		require_once KAUPANG_LEAN_CART_PATH . "includes/modules/class-{$module}.php";
	}
	foreach ( [ 'Lean_Cart_Subscriptions', 'Lean_Cart_Mix_And_Match', 'Lean_Cart_All_Products_Subs', 'Lean_Cart_Sublium_Subscriptions', 'Lean_Cart_Kaupang_Subscriptions' ] as $class ) {
		$config = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor()->extend_config( $config );
	}
	foreach ( [ 'i18n', 'subscriptionPeriods', 'subscriptionIntervals' ] as $group ) {
		foreach ( $config[ $group ] ?? [] as $key => $text ) {
			$out[ "config.{$group}.{$key}" ] = $text;
		}
	}
	restore_current_locale();
	return $out;
};
$en_us = $shows( 'en_US' );
$nb_no = $shows( 'nb_NO' );
$bad   = [];
foreach ( $nb_no as $where => $text ) {
	$source = $en_us[ $where ] ?? '';
	if ( ! isset( $before[ $source ] ) ) {
		$bad[] = "{$where}: «{$source}» is not in the before-list";
	} elseif ( $before[ $source ] !== $text ) {
		$bad[] = "{$where}: nb_NO «{$text}», before «{$before[ $source ]}»";
	}
	if ( $norsk( $source ) || ( isset( $before[ $source ] ) && $source === $before[ $source ] ) ) {
		$bad[] = "{$where}: en_US «{$source}» is Norwegian";
	}
}
$ok( [] === $bad && count( $nb_no ) > count( $before ), 'under nb_NO all ' . count( $nb_no ) . ' strings come out as before, under en_US in English' . ( $bad ? ":\n       " . implode( "\n       ", $bad ) : '' ) );

// Storefront load budget (conventions.md §5B).
if (class_exists('WP_CLI') && is_array(WP_CLI::get_runner()->find_command_to_run(['kaupang-assets', 'audit']))) {
	$audit = WP_CLI::runcommand('kaupang-assets audit --plugins=kaupang-lean-cart --budget', ['return' => 'all', 'exit_error' => false]);
	echo $audit->stdout . "\n";
	$ok($audit->return_code === 0 && $audit->stdout !== '', 'kaupang-assets audit --plugins=kaupang-lean-cart --budget exits 0');
} else {
	echo "  skip storefront budget: `wp kaupang-assets audit` is not available here\n";
}

$failed ? WP_CLI::error( "{$failed} check(s) failed" ) : WP_CLI::success( 'Lean Cart loads through core script modules, and speaks Norwegian from its catalogue.' );
