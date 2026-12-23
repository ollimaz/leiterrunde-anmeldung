/* Vergangene Veranstaltungen nachladen, sobald das Ende der Liste in Sicht
 * kommt. Ohne dieses Skript führt derselbe Link zur nächsten Seite. */
( function () {
	'use strict';

	document.querySelectorAll( '.lranm-past' ).forEach( function ( root ) {
		var list = root.querySelector( 'ol' );
		var link = root.querySelector( '[data-lranm-page]' );
		if ( ! link || ! window.fetch ) {
			return;
		}
		var busy = false;
		var observer = 'IntersectionObserver' in window ? new IntersectionObserver( function ( entries ) {
			if ( entries.some( function ( entry ) {
				return entry.isIntersecting;
			} ) ) {
				load( false );
			}
		}, { rootMargin: '300px' } ) : null;

		function load( clicked ) {
			if ( busy ) {
				return;
			}
			busy = true;
			root.setAttribute( 'aria-busy', 'true' );
			var api = root.getAttribute( 'data-lranm-api' );
			fetch( api + ( api.indexOf( '?' ) < 0 ? '?' : '&' ) + 'page=' + link.getAttribute( 'data-lranm-page' ), { credentials: 'omit' } ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( response.status );
				}
				return response.json();
			} ).then( function ( data ) {
				var last = list.lastElementChild;
				list.insertAdjacentHTML( 'beforeend', data.html );
				if ( clicked ) {
					var target = last.nextElementSibling && list.querySelectorAll( 'a' )[ Array.prototype.indexOf.call( list.querySelectorAll( 'a' ), last.querySelector( 'a' ) ) + 1 ];
					if ( target ) {
						target.focus( { preventScroll: true } );
					}
				}
				if ( ! data.more ) {
					if ( observer ) {
						observer.disconnect();
					}
					link.parentNode.remove();
					return;
				}
				link.setAttribute( 'data-lranm-page', data.more );
				if ( observer ) {
					// Neu beobachten: Der Link kann noch immer in Sicht sein.
					observer.unobserve( link );
					observer.observe( link );
				}
			} ).catch( function () {
				// Der Link bleibt stehen und lädt auf Klick.
				if ( observer ) {
					observer.disconnect();
				}
			} ).then( function () {
				busy = false;
				root.removeAttribute( 'aria-busy' );
			} );
		}

		link.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			load( true );
		} );
		if ( observer ) {
			observer.observe( link );
		}
	} );
}() );
