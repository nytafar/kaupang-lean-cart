/**
 * kaupang-subscriptions extension module.
 *
 * Maps the plugin's Store API data (cart item `extensions['kaupang-subscriptions']`,
 * plan §11.2) to the cart's neutral fields, so the cart's UI names no engine:
 * purchaseMode, a badge, the cadence (subscriptionSummary), whether the line
 * joins the customer's package (subscriptionNote), and the choice between
 * one-time and the plan's rhythms (planChoice), each option carrying the
 * `set_plan` update it sends. The product page's plan field reaches the
 * add-to-cart request through kaupang-subscriptions' own form extractor.
 */

import config from '@kaupang/lean-cart/config';

const NS = 'kaupang-subscriptions';

export function init( store ) {
	const t = config.i18n || {};
	const every = ( n ) => n === 1 ? t.everyDelivery || 'every delivery'
		: n === 2 ? t.everyOther || 'every other delivery'
		: ( t.everyNth || 'every %d deliveries' ).replace( '%d', n );
	const price = ( minor ) => Number.isFinite( minor ) ? store.formatPrice( minor ) : '';

	store.addNormalizer( ( item, raw ) => {
		const ext = raw.extensions?.[ NS ];
		if ( ! ext ) return item;
		const options = Array.isArray( ext.options ) ? ext.options : [];

		if ( ext.recurring ) {
			item.purchaseMode = 'subscription';
			item.badges.push( t.subscription || 'Subscription' );
			item.subscriptionSummary = ext.label || null;
			if ( ext.into_package && ext.every > 0 ) {
				item.subscriptionNote = ( t.joinsPackage || 'Joins your package, %s' ).replace( '%s', every( ext.every ) );
			}
		} else if ( options.length ) {
			item.purchaseMode = 'one-time';
		}

		if ( options.length ) {
			const choose = ( rhythm ) => ( { namespace: NS, data: { action: 'set_plan', key: item.key, rhythm } } );
			item.planChoice = {
				label: t.planChoice || 'Purchase',
				options: [
					{ label: t.oneTime || 'One-time purchase', price: price( ext.one_time_price ), selected: ! ext.recurring, update: choose( '0' ) },
					...options.map( o => ( { label: o.label, price: price( o.price ), selected: !! ext.recurring && o.key === ext.rhythm, update: choose( o.key ) } ) ),
				],
			};
		}

		return item;
	} );
}
