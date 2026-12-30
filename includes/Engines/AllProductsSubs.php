<?php
declare( strict_types=1 );

namespace Kaupang\LeanCart\Engines;

use Kaupang\LeanCart\Assets;

defined( 'ABSPATH' ) || exit;

/**
 * All Products for WooCommerce Subscriptions in the cart: the plan chosen on the product page goes along when the product is
 * added, and a line says whether it is on one. The plugin puts none of this in the Store API itself.
 */
final class AllProductsSubs {

	/** @return array{module: string, data: array<string, mixed>} */
	public static function extension(): array {
		return [
			'module' => Assets::module( 'all-products-subs', 'modules/all-products-subs.js' ),
			'data'   => [ 'subscription' => \__( 'Subscription', 'kaupang-lean-cart' ) ],
		];
	}

	/**
	 * The plugin reads `convert_to_sub_{id}` from $_REQUEST when a line is added, and what a Store API request carries never
	 * gets there. Put there, its own checks, defaults and prices run as when the form is posted.
	 */
	public static function relayPlan( array $data, \WP_REST_Request $request ): array {
		foreach ( $request->get_params() as $key => $value ) {
			if ( str_starts_with( (string) $key, 'convert_to_sub' ) && is_scalar( $value ) ) {
				$_REQUEST[ $key ] = \wc_clean( (string) $value );
			}
		}
		return $data;
	}

	public static function storeApi(): void {
		\woocommerce_store_api_register_endpoint_data( [
			'endpoint'        => 'cart-item', // =CartItemSchema::IDENTIFIER, a literal so no class loads
			'namespace'       => 'kaupang_lean_cart_apfs',
			'data_callback'   => self::line( ... ),
			'schema_callback' => self::schema( ... ),
			'schema_type'     => ARRAY_A,
		] );
	}

	/** @return array{active_scheme_key: string, is_subscription: bool, scheme_description: string} */
	private static function line( array $item ): array {
		$key = $item['wcsatt_data']['active_subscription_scheme'] ?? null;
		if ( empty( $key ) ) { // null: no plans; false or '0': bought once
			return [ 'active_scheme_key' => '', 'is_subscription' => false, 'scheme_description' => '' ];
		}
		$product = $item['data'] ?? null;
		$scheme  = $product instanceof \WC_Product && class_exists( 'WCS_ATT_Product_Schemes' ) ? \WCS_ATT_Product_Schemes::get_subscription_schemes( $product )[ $key ] ?? null : null;
		$every   = $scheme && \function_exists( 'wcs_get_subscription_period_strings' )
			/* translators: %s: how often ("2nd month"), as WooCommerce Subscriptions says it */
			? sprintf( \__( 'Every %s', 'kaupang-lean-cart' ), \wcs_get_subscription_period_strings( (int) $scheme->get_interval(), $scheme->get_period() ) )
			: '';
		return [
			'active_scheme_key'  => (string) $key,
			'is_subscription'    => true,
			/**
			 * What the line says about its plan.
			 *
			 * @param string $every how often, "Every 2nd month"
			 * @param string $key   the plan's key
			 * @param array  $item  WooCommerce's cart item
			 */
			'scheme_description' => (string) \apply_filters( 'kaupang/lean-cart/apfs_scheme_description', $every, (string) $key, $item ),
		];
	}

	private static function schema(): array {
		$field = static fn( string $type, string $description ): array => [ 'description' => $description, 'type' => $type, 'context' => [ 'view', 'edit' ], 'readonly' => true ];
		return [
			'active_scheme_key'  => $field( 'string', 'Active subscription scheme key' ),
			'is_subscription'    => $field( 'boolean', 'Whether the item is in subscription mode' ),
			'scheme_description' => $field( 'string', 'Human-readable plan description' ),
		];
	}
}
