( function ( blocks, element, components, editor ) {
	'use strict';
	var el = element.createElement;
	blocks.registerBlockType( 'leiterrunde-anmeldung/formular', {
		edit: function ( props ) {
			return el( 'div', editor.useBlockProps(),
				el( components.Placeholder, {
					icon: 'clipboard',
					label: 'Leiterrunde Anmeldung',
					instructions: 'Hier erscheint das Anmeldeformular. Ohne Kennung werden alle offenen Veranstaltungen angeboten.'
				}, el( components.TextControl, {
					label: 'Kennung der Veranstaltung (siehe „Anmeldungen“)',
					value: props.attributes.event,
					onChange: function ( value ) {
						props.setAttributes( { event: value.trim() } );
					},
					__nextHasNoMarginBottom: true
				} ) )
			);
		},
		save: function () {
			return null;
		}
	} );

	blocks.registerBlockType( 'leiterrunde-anmeldung/veranstaltungen', {
		edit: function ( props ) {
			return el( 'div', editor.useBlockProps(),
				el( components.Placeholder, {
					icon: 'calendar-alt',
					label: 'Veranstaltungen (Liste)',
					instructions: 'Hier erscheinen alle kommenden Veranstaltungen mit Link zur Anmeldung.'
				}, el( components.TextControl, {
					label: 'Höchstens so viele (0 = alle)',
					type: 'number',
					min: 0,
					value: props.attributes.count,
					onChange: function ( value ) {
						props.setAttributes( { count: Math.max( 0, parseInt( value, 10 ) || 0 ) } );
					},
					__nextHasNoMarginBottom: true
				} ), el( components.ToggleControl, {
					label: 'Auch vergangene zeigen',
					checked: props.attributes.past,
					onChange: function ( value ) {
						props.setAttributes( { past: value } );
					},
					__nextHasNoMarginBottom: true
				} ), el( components.TextControl, {
					label: 'Nur mit Schlagwort (leer = allgemeine Liste)',
					help: 'Schlagwörter stehen in Nextcloud bei der Veranstaltung unter „Website und Flyer“. Mehrere mit Komma trennen.',
					value: props.attributes.tag,
					onChange: function ( value ) {
						props.setAttributes( { tag: value } );
					},
					__nextHasNoMarginBottom: true
				} ) )
			);
		},
		save: function () {
			return null;
		}
	} );

	blocks.registerBlockType( 'leiterrunde-anmeldung/karte', {
		edit: function ( props ) {
			return el( 'div', editor.useBlockProps(),
				el( components.Placeholder, {
					icon: 'location-alt',
					label: 'Veranstaltungen (Karte)',
					instructions: 'Hier erscheint eine Karte mit den Orten der kommenden Veranstaltungen. Die Orte pflegt ihr in Nextcloud unter „Orte“. Liegt noch keiner auf der Karte, bleibt dieser Bereich leer.'
				}, el( components.ToggleControl, {
					label: 'Auch zeigen, wo schon etwas war',
					checked: props.attributes.past,
					onChange: function ( value ) {
						props.setAttributes( { past: value } );
					},
					__nextHasNoMarginBottom: true
				} ), el( components.TextControl, {
					label: 'Nur mit Schlagwort (leer = alle aus der allgemeinen Liste)',
					value: props.attributes.tag,
					onChange: function ( value ) {
						props.setAttributes( { tag: value } );
					},
					__nextHasNoMarginBottom: true
				} ) )
			);
		},
		save: function () {
			return null;
		}
	} );

	blocks.registerBlockType( 'leiterrunde-anmeldung/treffs', {
		edit: function ( props ) {
			return el( 'div', editor.useBlockProps(),
				el( components.Placeholder, {
					icon: 'update',
					label: 'Regelmäßige Treffs',
					instructions: 'Hier erscheinen eure regelmäßigen Treffs mit den nächsten Terminen. Ihr pflegt sie in Nextcloud unter „Regelmäßige Treffs“. Gibt es keine, bleibt dieser Bereich leer.'
				}, el( components.TextControl, {
					label: 'So viele der nächsten Termine (0 = keine)',
					type: 'number',
					min: 0,
					max: 20,
					value: props.attributes.count,
					onChange: function ( value ) {
						props.setAttributes( { count: Math.min( 20, Math.max( 0, parseInt( value, 10 ) || 0 ) ) } );
					},
					__nextHasNoMarginBottom: true
				} ) )
			);
		},
		save: function () {
			return null;
		}
	} );

	[ [ 'teilnahmebedingungen', 'Teilnahmebedingungen' ], [ 'datenschutz', 'Datenschutzerklärung' ] ].forEach( function ( page ) {
		blocks.registerBlockType( 'leiterrunde-anmeldung/' + page[ 0 ], {
			edit: function () {
				return el( 'div', editor.useBlockProps(),
					el( components.Placeholder, {
						icon: 'media-text',
						label: page[ 1 ],
						instructions: 'Hier erscheint der Text aus Nextcloud. Ändern könnt ihr ihn dort unter „Einstellungen → Einverständnis“.'
					} )
				);
			},
			save: function () {
				return null;
			}
		} );
	} );
}( window.wp.blocks, window.wp.element, window.wp.components, window.wp.blockEditor ) );
