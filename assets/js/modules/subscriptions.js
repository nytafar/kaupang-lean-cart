/**
 * WooCommerce Subscriptions on a cart line: its badge, how often it renews, the sign-up fee and the trial.
 * An extension of the cart (README, "Extending the cart").
 *
 * @param {object} store
 * @param {object} t - Engines\Subscriptions::extension(): the texts and the periods' names
 */
export function init( store, t ) {
	const period = ( name ) => t.periods[ name ] || name;

	store.addNormalizer( ( item, raw ) => {
		const ext = raw.extensions?.subscriptions;
		if ( ! ext?.billing_period ) return item;

		const every = parseInt( ext.billing_interval, 10 ) || 1;
		const fee = parseInt( ext.sign_up_fees || 0, 10 );
		const trial = parseInt( ext.trial_length || 0, 10 );
		item.type = 'subscription';
		item.subscriptionSummary = every === 1 ? t.every.replace( '%s', period( ext.billing_period ) ) : t.everyN.replace( '%1$d', every ).replace( '%2$s', period( ext.billing_period ) );
		item.badges.push( t.subscription );
		if ( fee > 0 ) item.metaRows.push( { key: 'signup_fee', value: `${ t.signupFee }: ${ store.formatPrice( fee ) }` } );
		if ( trial > 0 ) item.metaRows.push( { key: 'trial', value: `${ t.freeTrial }: ${ trial } ${ period( ext.trial_period ) }` } );
		return item;
	} );
}
