/* Zeichnet die erste Seite des Flyers. Ohne JavaScript bleibt der Link zur PDF. */
( function () {
	'use strict';

	async function draw( figure ) {
		const base = figure.dataset.lranmPdfjs;
		const link = figure.querySelector( 'a' );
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
			} );
			const page = await ( await task.promise ).getPage( 1 );
			const natural = page.getViewport( { scale: 1 } );
			const width = Math.min( 1600, figure.clientWidth * Math.min( 2, window.devicePixelRatio || 1 ) );
			const viewport = page.getViewport( { scale: width / natural.width } );
			const canvas = document.createElement( 'canvas' );
			canvas.width = Math.floor( viewport.width );
			canvas.height = Math.floor( viewport.height );
			await page.render( { canvas, viewport } ).promise;

			// Als Bild einsetzen, damit es sich wie jedes andere Bild verhält.
			const blob = await new Promise( ( resolve ) => canvas.toBlob( resolve, 'image/jpeg', 0.9 ) );
			const img = document.createElement( 'img' );
			img.alt = figure.dataset.lranmAlt;
			img.width = canvas.width;
			img.height = canvas.height;
			img.src = URL.createObjectURL( blob );
			await img.decode();
			const wrap = link.cloneNode( false );
			wrap.append( img );
			figure.prepend( wrap );
		} catch ( e ) {
			// Der Link zur PDF bleibt stehen.
		} finally {
			if ( task ) {
				task.destroy();
			}
		}
	}

	const figures = document.querySelectorAll( '[data-lranm-pdf]' );
	if ( ! ( 'IntersectionObserver' in window ) ) {
		figures.forEach( draw );
		return;
	}
	// Erst laden, wenn der Flyer in die Nähe des sichtbaren Bereichs kommt.
	const observer = new IntersectionObserver( ( entries ) => {
		entries.filter( ( e ) => e.isIntersecting ).forEach( ( e ) => {
			observer.unobserve( e.target );
			draw( e.target );
		} );
	}, { rootMargin: '400px' } );
	figures.forEach( ( f ) => observer.observe( f ) );
}() );
