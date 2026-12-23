/* Erkennt an der geerbten Textfarbe, ob das Theme dunkel ist, und wählt dazu passende Akzentfarben. */
( function () {
	'use strict';

	const canvas = document.createElement( 'canvas' );
	canvas.width = canvas.height = 1;
	const context = canvas.getContext( '2d', { willReadFrequently: true } );

	// Über ein Pixel, weil Browser Farben je nach Theme auch als oklch() oder color() melden.
	function isLight( color ) {
		context.clearRect( 0, 0, 1, 1 );
		context.fillStyle = color;
		context.fillRect( 0, 0, 1, 1 );
		const [ r, g, b ] = context.getImageData( 0, 0, 1, 1 ).data;
		return 0.299 * r + 0.587 * g + 0.114 * b > 140;
	}

	function update() {
		document.querySelectorAll( '.lranm, .lranm-event, .lranm-list-events' ).forEach( ( root ) => {
			root.toggleAttribute( 'data-lranm-dark', isLight( getComputedStyle( root ).color ) );
		} );
	}

	update();
	window.addEventListener( 'load', update );
	// Umschalter für Hell und Dunkel, im Theme oder im Betriebssystem.
	window.matchMedia( '(prefers-color-scheme: dark)' ).addEventListener( 'change', update );
	const observer = new MutationObserver( () => setTimeout( update, 50 ) );
	[ document.documentElement, document.body ].forEach( ( node ) => observer.observe( node, { attributes: true, attributeFilter: [ 'class', 'style', 'data-theme', 'data-color-scheme' ] } ) );
}() );
