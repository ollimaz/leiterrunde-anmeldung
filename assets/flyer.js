/* Zeichnet die Seiten des Flyers. Ohne JavaScript bleiben der Link zur PDF und, wenn der Server
 * PDFs umwandeln kann, das Bild der ersten Seite. */
( function () {
	'use strict';

	// Erst laden, wenn etwas in die Nähe des sichtbaren Bereichs kommt.
	function whenNear( node, callback ) {
		const observer = new IntersectionObserver( ( entries ) => {
			if ( entries.some( ( e ) => e.isIntersecting ) ) {
				observer.disconnect();
				callback();
			}
		}, { rootMargin: '400px' } );
		observer.observe( node );
	}

	async function draw( page, link, alt ) {
		const natural = page.getViewport( { scale: 1 } );
		const width = Math.min( 1600, link.clientWidth * Math.min( 2, window.devicePixelRatio || 1 ) );
		const viewport = page.getViewport( { scale: width / natural.width } );
		const canvas = document.createElement( 'canvas' );
		canvas.width = Math.floor( viewport.width );
		canvas.height = Math.floor( viewport.height );
		await page.render( { canvas, viewport } ).promise;

		// Als Bild einsetzen, damit es sich wie jedes andere Bild verhält. Als data:, weil manche
		// Seiten blob: in ihrer Content-Security-Policy nicht erlauben.
		const img = document.createElement( 'img' );
		img.alt = alt;
		img.width = canvas.width;
		img.height = canvas.height;
		img.src = canvas.toDataURL( 'image/jpeg', 0.9 );
		await img.decode();
		link.style.aspectRatio = '';
		link.append( img );
		page.cleanup();
	}

	async function open( figure ) {
		const base = figure.dataset.lranmPdfjs;
		const caption = figure.querySelector( 'figcaption' );
		const ready = figure.querySelector( ':scope > a' ); // Erste Seite als Bild vom Server.
		let task;
		try {
			const pdfjs = await import( base + 'pdf.min.js' );
			pdfjs.GlobalWorkerOptions.workerSrc = base + 'pdf.worker.min.js';
			task = pdfjs.getDocument( {
				url: figure.dataset.lranmPdf,
				standardFontDataUrl: base + 'standard_fonts/',
				wasmUrl: base + 'wasm/',
				iccUrl: base + 'iccs/',
				isEvalSupported: false,
				disableAutoFetch: true, // Nur laden, was die sichtbaren Seiten brauchen.
				disableStream: true,
			} );
			const pdf = await task.promise;
			let queue = Promise.resolve();
			let left = pdf.numPages - ( ready ? 1 : 0 );
			const done = () => --left < 1 && task.destroy();
			if ( ! left ) {
				task.destroy();
			}
			for ( let n = ready ? 2 : 1; n <= pdf.numPages; n++ ) {
				const page = await pdf.getPage( n );
				const size = page.getViewport( { scale: 1 } );
				const link = caption.querySelector( 'a' ).cloneNode( false );
				if ( n > 1 ) {
					link.href += '#page=' + n;
				}
				link.style.display = 'block';
				link.style.aspectRatio = size.width + ' / ' + size.height; // Platz freihalten.
				caption.before( link );
				const alt = figure.dataset.lranmAlt + ( pdf.numPages > 1 ? ' (' + n + '/' + pdf.numPages + ')' : '' );
				whenNear( link, () => {
					// Nacheinander, damit große Flyer das Handy nicht überlasten.
					queue = queue.then( () => draw( page, link, alt ) ).catch( () => link.remove() ).then( done );
				} );
			}
		} catch ( e ) {
			// Der Link zur PDF bleibt stehen.
			window.console.warn( 'Flyer:', e );
			if ( task ) {
				task.destroy();
			}
		}
	}

	if ( 'IntersectionObserver' in window ) {
		document.querySelectorAll( '[data-lranm-pdf]' ).forEach( ( figure ) => whenNear( figure, () => open( figure ) ) );
	}
}() );
