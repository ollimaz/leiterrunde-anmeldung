/* Karte erst nach dem Klick laden: Leaflet von der eigenen Website, die Bilder von OpenStreetMap. */
( function () {
	'use strict';
	var loading = null;

	function load( box ) {
		loading = loading || new Promise( function ( resolve, reject ) {
			var css = document.createElement( 'link' );
			css.rel = 'stylesheet';
			css.href = box.dataset.lranmCss;
			var js = document.createElement( 'script' );
			js.src = box.dataset.lranmJs;
			js.onload = resolve;
			js.onerror = reject;
			// Ohne das Stylesheet misst Leaflet falsch.
			css.onload = css.onerror = function () {
				document.head.appendChild( js );
			};
			document.head.appendChild( css );
		} );
		return loading;
	}

	function popup( place ) {
		var el = document.createElement( 'div' );
		var add = function ( tag, text, parent ) {
			var node = document.createElement( tag );
			node.textContent = text;
			( parent || el ).appendChild( node );
			return node;
		};
		add( 'strong', place.name );
		if ( place.text ) {
			add( 'div', place.text );
		}
		place.events.forEach( function ( event ) {
			var row = add( 'div', '' );
			var title = add( event.url ? 'a' : 'span', event.title, row );
			if ( event.url ) {
				title.href = event.url;
			}
			add( 'div', event.date, row );
		} );
		return el;
	}

	function show( box ) {
		var L = window.L;
		var places = JSON.parse( box.dataset.lranmPlaces );
		box.textContent = '';
		box.classList.add( 'is-shown' );
		var map = L.map( box, { scrollWheelZoom: false } );
		map.attributionControl.setPrefix( '<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>' );
		L.tileLayer( 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
			maxZoom: 19,
			// OpenStreetMap verlangt, dass der Browser die Website nennt.
			referrerPolicy: 'strict-origin-when-cross-origin',
			attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>'
		} ).addTo( map );
		var icon = L.divIcon( {
			className: 'lranm-pin',
			html: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12,2A7,7 0 0,0 5,9C5,14.25 12,22 12,22C12,22 19,14.25 19,9A7,7 0 0,0 12,2Z"/><circle cx="12" cy="9" r="2.6"/></svg>',
			iconSize: [ 36, 36 ],
			iconAnchor: [ 18, 34 ],
			popupAnchor: [ 0, -30 ]
		} );
		places.forEach( function ( place ) {
			L.marker( [ place.lat, place.lon ], { icon: icon, title: place.name, alt: place.name } ).addTo( map ).bindPopup( popup( place ) );
		} );
		map.fitBounds( places.map( function ( place ) {
			return [ place.lat, place.lon ];
		} ), { padding: [ 45, 45 ], maxZoom: 14 } );
		map.on( 'focus', function () {
			map.scrollWheelZoom.enable();
		} );
		map.on( 'blur', function () {
			map.scrollWheelZoom.disable();
		} );
		box.focus( { preventScroll: true } );
	}

	document.querySelectorAll( '[data-lranm-places]' ).forEach( function ( box ) {
		var button = box.querySelector( 'button' );
		button.hidden = false;
		button.addEventListener( 'click', function () {
			button.disabled = true;
			load( box ).then( function () {
				show( box );
			} ).catch( function () {
				loading = null;
				button.disabled = false;
				box.querySelector( 'p' ).textContent = box.dataset.lranmError;
			} );
		} );
	} );
}() );
