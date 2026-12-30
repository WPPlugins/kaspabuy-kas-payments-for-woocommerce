( function () {
	'use strict';

	if ( ! window.wc || ! window.wc.wcBlocksRegistry || ! window.wc.wcSettings ||
		! window.wp || ! window.wp.element || ! window.wp.htmlEntities ) {
		return;
	}

	const settings = window.wc.wcSettings.getSetting( 'kaspa_gateway_data', {} );
	const createElement = window.wp.element.createElement;
	const decodeEntities = window.wp.htmlEntities.decodeEntities;
	const title = decodeEntities( settings.title || 'KaspaPay' );

	const Label = function () {
		return createElement(
			'span',
			{ className: 'kaspa-gateway-block-label' },
			settings.icon ? createElement( 'img', { src: settings.icon, alt: '', style: { height: '24px', marginRight: '8px', verticalAlign: 'middle' } } ) : null,
			title
		);
	};

	const Content = function () {
		return createElement( 'div', null, decodeEntities( settings.description || '' ) );
	};

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'kaspa_gateway',
		label: createElement( Label ),
		content: createElement( Content ),
		edit: createElement( Content ),
		canMakePayment: function () { return true; },
		ariaLabel: title,
		supports: { features: settings.supports || [ 'products' ] }
	} );
}() );
