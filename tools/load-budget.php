<?php
PHP_SAPI === 'cli' || exit;
// Read by `wp kaupang-assets audit --budget`. Unlisted page types fall back to '*', then to the default (2 files, nothing else).
// Lean Cart renders on every page (header count, drawer): see README "Load map".

// Main, Plugin, Assets, Checkout, Notices and the nb_NO catalogue, plus one class per WooCommerce subscription plugin that runs.
$files = 6 + ( class_exists( 'WC_Subscriptions' ) ? 1 : 0 ) + ( class_exists( 'WCS_ATT' ) ? 1 : 0 );

return [
	'autoload' => [],
	'pages'    => [
		'*'             => [ 'files' => $files, 'handles' => [], 'modules' => [ '@kaupang/lean-cart/init' ] ],
		// The order review's lines show with the page, so the stylesheet is in <head>.
		'checkout'      => [ 'handles' => [ 'kaupang-lean-cart-styles' ] ],
		// lean-checkout's summary is Lean Cart's markup; lean-checkout enqueues the sheet there.
		'lean_checkout' => [ 'handles' => [ 'kaupang-lean-cart-styles' ] ],
	],
];
