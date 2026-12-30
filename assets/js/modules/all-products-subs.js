/**
 * All Products for WooCommerce Subscriptions: the plan chosen on the product page goes along to the cart, and a line says
 * whether it is on one. An extension of the cart (README, "Extending the cart").
 *
 * @param {object} store
 * @param {object} t - Engines\AllProductsSubs::extension(): { subscription }
 */
export function init( store, t ) {
	// The fields a posted form would carry; Engines\AllProductsSubs::relayPlan() puts them where the plugin reads them.
	store.addFormExtractor( ( form ) => {
		const chosen = form.querySelectorAll( 'input[name^="convert_to_sub"]:checked' );
		return chosen.length ? Object.fromEntries( Array.from( chosen, ( input ) => [ input.name, input.value ] ) ) : null;
	} );

	store.addNormalizer( ( item, raw ) => {
		const ext = raw.extensions?.kaupang_lean_cart_apfs;
		if ( ! ext ) return item;
		item.purchaseMode = ext.is_subscription ? 'subscription' : 'one-time';
		if ( ext.is_subscription ) {
			item.subscriptionSummary ||= ext.scheme_description || null;
			item.badges.push( t.subscription ); // shown once, also when WooCommerce Subscriptions badges the line too
		}
		return item;
	} );
}
