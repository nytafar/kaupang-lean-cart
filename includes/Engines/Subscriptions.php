<?php
declare( strict_types=1 );

namespace Kaupang\LeanCart\Engines;

use Kaupang\LeanCart\Assets;

defined( 'ABSPATH' ) || exit;

/** WooCommerce Subscriptions in the cart. It serves its data in the Store API itself; this names its periods. */
final class Subscriptions {

	/** @return array{module: string, data: array<string, mixed>} */
	public static function extension(): array {
		return [
			'module' => Assets::module( 'subscriptions', 'modules/subscriptions.js' ),
			'data'   => [
				'periods'      => [
					'day'   => \__( 'day', 'kaupang-lean-cart' ),
					'week'  => \__( 'week', 'kaupang-lean-cart' ),
					'month' => \__( 'month', 'kaupang-lean-cart' ),
					'year'  => \__( 'year', 'kaupang-lean-cart' ),
				],
				/* translators: %s: period name (e.g., "month") */
				'every'        => \__( 'Every %s', 'kaupang-lean-cart' ),
				/* translators: %1$d: interval number, %2$s: period name */
				'everyN'       => \__( 'Every %1$d %2$s', 'kaupang-lean-cart' ),
				'subscription' => \__( 'Subscription', 'kaupang-lean-cart' ),
				'signupFee'    => \__( 'Sign-up fee', 'kaupang-lean-cart' ),
				'freeTrial'    => \__( 'Free trial', 'kaupang-lean-cart' ),
			],
		];
	}
}
