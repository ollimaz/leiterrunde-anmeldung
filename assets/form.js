/* Leiterrunde Anmeldung: Schritte ohne Neuladen. Ohne dieses Skript werden
 * dieselben Formulare normal abgeschickt. Hier liegen keine Zugangsdaten. */
( function () {
	'use strict';

	function toObject( form, button ) {
		var out = {};
		new FormData( form ).forEach( function ( value, name ) {
			var match = name.match( /^fields\[([a-z0-9_]+)\]$/ );
			if ( match ) {
				out.fields = out.fields || {};
				out.fields[ match[ 1 ] ] = value;
			} else {
				out[ name ] = value;
			}
		} );
		if ( button && button.name ) {
			out[ button.name ] = button.value; // Zum Beispiel „Weitere Person hinzufügen“.
		}
		return out;
	}

	function showMessage( root, text ) {
		var box = root.querySelector( '.lranm-message' );
		box.textContent = text || '';
		box.hidden = ! text;
	}

	function showErrors( form, errors ) {
		var first = null;
		form.querySelectorAll( '[data-lranm-for]' ).forEach( function ( slot ) {
			var text = errors[ slot.getAttribute( 'data-lranm-for' ) ] || '';
			var input = document.getElementById( slot.id.replace( /-e$/, '' ) );
			slot.textContent = text;
			if ( ! input ) {
				return;
			}
			if ( text ) {
				input.setAttribute( 'aria-invalid', 'true' );
				first = first || input;
			} else {
				input.removeAttribute( 'aria-invalid' );
			}
		} );
		return first;
	}

	function show( root, html ) {
		root.querySelector( '.lranm-step' ).outerHTML = html;
	}

	/* Startansicht aktuell halten: beim Laden (gecachte Seiten), beim
	 * Zurückkehren in den Tab und genau zum Anmeldestart. */
	function refresh( root ) {
		var id = root.getAttribute( 'data-lranm-event' );
		if ( ! id || ! window.fetch ) {
			return;
		}
		var api = root.getAttribute( 'data-lranm-api' ) + 'view';
		fetch( api + ( api.indexOf( '?' ) < 0 ? '?' : '&' ) + 'event=' + encodeURIComponent( id ) + ( root.hasAttribute( 'data-lranm-compact' ) ? '&compact=1' : '' ), { credentials: 'omit', cache: 'no-store' } ).then( function ( response ) {
			return response.json();
		} ).then( function ( view ) {
			if ( view.html && root.hasAttribute( 'data-lranm-event' ) && view.state !== root.getAttribute( 'data-lranm-state' ) ) {
				root.setAttribute( 'data-lranm-state', view.state );
				show( root, view.html );
				countdown( root );
			}
		} ).catch( function () {} );
	}

	function countdown( root ) {
		var slot = root.querySelector( '[data-lranm-opens]' );
		if ( ! slot ) {
			return;
		}
		var left = Number( slot.getAttribute( 'data-lranm-opens' ) ) - Math.floor( Date.now() / 1000 );
		if ( left <= 0 ) {
			// Leicht versetzt, damit nicht alle im selben Moment laden.
			slot.textContent = 'Gleich geht es los …';
			setTimeout( function () {
				refresh( root );
				countdown( root );
			}, 1000 + Math.random() * 3000 );
			return;
		}
		var d = Math.floor( left / 86400 ), h = Math.floor( left / 3600 ) % 24, m = Math.floor( left / 60 ) % 60;
		slot.textContent = 'Noch ' + ( d ? d + ( d === 1 ? ' Tag ' : ' Tage ' ) + h + ' Std.' : ( h ? h + ' Std. ' + m + ' Min.' : ( m ? m + ' Min. ' : '' ) + left % 60 + ' Sek.' ) );
		setTimeout( function () {
			countdown( root );
		}, left < 3660 ? 1000 : 30000 );
	}

	function roots( fn ) {
		document.querySelectorAll( '.lranm' ).forEach( fn );
	}
	/* Lange Texte (Teilnahmebedingungen, Datenschutz) als Dialog. Ohne Skript stehen sie aufklappbar darunter. */
	if ( window.HTMLDialogElement ) {
		roots( function ( root ) {
			root.setAttribute( 'data-lranm-dialogs', '' );
		} );
		document.addEventListener( 'click', function ( event ) {
			var link = event.target.closest ? event.target.closest( '[data-lranm-dialog]' ) : null;
			var source = link && document.getElementById( link.getAttribute( 'data-lranm-dialog' ) );
			if ( ! source ) {
				return;
			}
			event.preventDefault();
			var dialog = document.createElement( 'dialog' );
			var title = document.createElement( 'h4' );
			var text = source.querySelector( 'div' ).cloneNode( true );
			var close = document.createElement( 'button' );
			dialog.className = 'lranm-dialog';
			title.id = 'lranm-dialog-title';
			title.textContent = source.getAttribute( 'data-lranm-title' );
			dialog.setAttribute( 'aria-labelledby', title.id );
			close.type = 'button';
			close.className = 'lranm-button';
			close.textContent = 'Schließen';
			dialog.append( title, text, close );
			dialog.addEventListener( 'click', function ( e ) {
				if ( e.target === dialog || e.target === close ) { // Neben dem Dialog oder „Schließen“.
					dialog.close();
				}
			} );
			dialog.addEventListener( 'close', function () {
				dialog.remove();
				link.focus();
			} );
			link.closest( '.lranm' ).append( dialog );
			dialog.showModal();
			text.focus();
		} );
	}

	roots( countdown );
	roots( refresh );
	document.addEventListener( 'visibilitychange', function () {
		if ( ! document.hidden ) {
			roots( refresh );
		}
	} );

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		var root = form.closest( '.lranm' );
		if ( ! root || ! window.fetch ) {
			return;
		}
		if ( form.hasAttribute( 'data-lranm-restart' ) ) {
			event.preventDefault();
			window.location.assign( window.location.href.split( '#' )[ 0 ] ); // Zurück zur Startansicht.
			return;
		}
		var step = form.getAttribute( 'data-lranm-step' );
		if ( ! step ) {
			return;
		}
		event.preventDefault();
		if ( root.getAttribute( 'aria-busy' ) === 'true' ) {
			return;
		}
		root.setAttribute( 'aria-busy', 'true' );
		showMessage( root, '' );

		fetch( root.getAttribute( 'data-lranm-api' ) + step, {
			method: 'POST',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
			body: JSON.stringify( toObject( form, event.submitter ) )
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( result ) {
			if ( result.ok && result.html ) {
				root.removeAttribute( 'data-lranm-event' ); // Ab hier läuft eine Anmeldung.
				show( root, result.html );
				var heading = root.querySelector( '.lranm-step h3' );
				root.scrollIntoView( { block: 'start' } );
				if ( heading ) {
					heading.focus( { preventScroll: true } );
				}
				return;
			}
			var errors = result.errors || {};
			showMessage( root, [ result.message, errors.form ].filter( Boolean ).join( ' ' ) );
			var first = showErrors( form, errors );
			if ( first ) {
				first.focus();
			} else {
				root.querySelector( '.lranm-message' ).scrollIntoView( { block: 'center' } );
			}
		} ).catch( function () {
			showMessage( root, root.getAttribute( 'data-lranm-error' ) );
			root.querySelector( '.lranm-message' ).scrollIntoView( { block: 'center' } );
		} ).then( function () {
			root.removeAttribute( 'aria-busy' );
		} );
	} );
}() );
