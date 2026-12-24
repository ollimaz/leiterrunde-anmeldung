<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Freigegebenen Flyer (PDF) aus Nextcloud abholen und anzeigen.
 *
 * WordPress fragt selbst nach, weil eine Freigabe in Nextcloud keinen Push
 * auslöst. Kann der Server PDFs umwandeln (Imagick mit Ghostscript), entsteht
 * hier ein Bild je Seite. Sonst zeichnet PDF.js die Seiten im Browser.
 */
final class Flyer {

	const HOOK      = 'lranm_flyer';
	const MAX_BYTES = 20971520; // Wie in Nextcloud.
	const WIDTH     = 1400;
	const MAX_PAGES = 20;
	const GRACE     = 900;
	const TIMEOUT   = 60; // Große PDFs, als Base64 noch ein Drittel größer.

	/** Kurz nach einem Event-Push abholen; vorher kennt Nextcloud die remote_id nicht. */
	public static function schedule( string $remote_id ): void {
		wp_schedule_single_event( time() + 5, self::HOOK, array( $remote_id ) );
	}

	public static function run( $remote_id ): void {
		$event = is_string( $remote_id ) ? Db::event( $remote_id ) : null;
		if ( $event ) {
			self::refresh( $event );
		}
	}

	/**
	 * Fragt Nextcloud nach dem Flyer. Kennt Nextcloud die Veranstaltung nicht mehr, wurde sie dort
	 * gelöscht und verschwindet auch hier.
	 *
	 * @param bool $past Auch Vergangene abfragen.
	 * @return string updated | unchanged | none | deleted | unsupported | error
	 */
	public static function refresh( array $event, bool $past = false ): string {
		if ( ! Event::is_visible( $event ) ) {
			self::remove( $event );
			return 'none';
		}
		if ( self::needs_render( $event ) ) {
			self::render( substr( (string) self::path( $event, 'pdf' ), 0, -4 ) );
		}
		if ( ! $past && Event::is_over( $event ) ) {
			return 'unchanged';
		}
		$known = self::path( $event, 'pdf' ) ? (string) $event['flyer_sha'] : '';
		$res   = Client::call(
			array(
				'action' => 'event_flyer',
				'flyer'  => array(
					'event_id'     => $event['remote_id'],
					'known_sha256' => $known,
				),
			),
			true,
			1,
			false,
			self::TIMEOUT
		);
		if ( ! $res['ok'] ) {
			// Ältere App ohne Flyer-Abruf ist keine Störung, Netzfehler holt der nächste Lauf nach.
			if ( 'unknown action' === $res['error'] ) {
				return 'unsupported';
			}
			if ( 'unknown event' === $res['error'] ) {
				// Nach dem ersten Push kennt Nextcloud die remote_id manchmal noch nicht. Hat sie die
				// Veranstaltung schon einmal bestätigt, ist sie jetzt gelöscht.
				if ( ! (int) $event['confirmed'] && (int) $event['updated_at'] > time() - self::GRACE ) {
					self::remove( $event );
					return 'none';
				}
				Live::remove( $event );
				return 'deleted';
			}
			return 'error';
		}
		if ( ! (int) $event['confirmed'] ) {
			Db::event_set_confirmed( $event['remote_id'] );
		}
		Db::event_set_places( $event['remote_id'], $res['data'] );
		Settings::set_nc_features( $res['data']['features'] ?? null );
		$flyer = $res['data']['flyer'] ?? null;
		if ( ! is_array( $flyer ) ) {
			self::remove( $event );
			return 'none';
		}
		$sha = $flyer['sha256'] ?? null;
		if ( '' !== $known && $sha === $known ) {
			return 'unchanged';
		}
		$pdf = is_string( $flyer['data'] ?? null ) ? base64_decode( $flyer['data'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! is_string( $sha ) || false === $pdf || strlen( $pdf ) > self::MAX_BYTES || 0 !== strncmp( $pdf, '%PDF-', 5 ) || ! hash_equals( hash( 'sha256', $pdf ), $sha ) ) {
			Diagnostics::failure( 'contract', 'event_flyer', 200, 'invalid flyer', $res['ref'] );
			return 'error';
		}
		if ( ! self::store( $event, $sha, $pdf ) ) {
			Diagnostics::failure( 'contract', 'event_flyer', 0, 'flyer not writable', $res['ref'] );
			return 'error';
		}
		return 'updated';
	}

	/* ------------------------------------------------------------- Dateien */

	public static function dir(): string {
		return wp_upload_dir( null, false )['basedir'] . '/lranm-flyer' . Db::$suffix;
	}

	private static function name( string $remote_id, string $sha ): string {
		return sanitize_file_name( $remote_id . '-' . substr( $sha, 0, 16 ) );
	}

	/** Pfad zur Datei der aktuellen Fassung oder null. */
	private static function path( array $event, string $ext ): ?string {
		$sha = (string) ( $event['flyer_sha'] ?? '' );
		$f   = self::dir() . '/' . self::name( $event['remote_id'], $sha ) . '.' . $ext;
		return '' !== $sha && is_file( $f ) ? $f : null;
	}

	private static function url( string $path ): string {
		return set_url_scheme( wp_upload_dir( null, false )['baseurl'] ) . '/lranm-flyer' . Db::$suffix . '/' . basename( $path );
	}

	private static function store( array $event, string $sha, string $pdf ): bool {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! is_file( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$base = $dir . '/' . self::name( $event['remote_id'], $sha );
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( strlen( $pdf ) !== file_put_contents( $base . '.pdf', $pdf, LOCK_EX ) ) {
			wp_delete_file( $base . '.pdf' );
			return false;
		}
		self::render( $base );
		Db::event_set_flyer( $event['remote_id'], $sha );
		self::delete_files( $event['remote_id'], basename( $base ) );
		return true;
	}

	/** Seiten, die der Server als Bild erzeugt hat. 0: Der Browser zeichnet sie. */
	public static function pages( array $event ): int {
		$file = self::path( $event, 'pages' );
		return $file ? (int) file_get_contents( $file ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	private static function can_render(): bool {
		return class_exists( \Imagick::class ) && wp_image_editor_supports( array( 'mime_type' => 'application/pdf' ) );
	}

	/** Alle Seiten als JPEG, sofern der Server das kann. */
	private static function render( string $base ): void {
		if ( ! self::can_render() ) {
			return;
		}
		// Zuerst 0: Bricht der Server bei einem großen Flyer ab, übernimmt der Browser, ohne endlose Versuche.
		file_put_contents( $base . '.pages', '0', LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 180 );
		}
		try {
			$pdf = new \Imagick();
			$pdf->pingImage( $base . '.pdf' );
			$count = min( self::MAX_PAGES, $pdf->getNumberImages() );
			$pdf->clear();
			for ( $n = 1; $n <= $count; $n++ ) {
				$page = new \Imagick();
				$page->setResolution( 160, 160 );
				$page->setOption( 'pdf:use-cropbox', 'true' );
				$page->readImage( $base . '.pdf[' . ( $n - 1 ) . ']' );
				$page->setImageBackgroundColor( 'white' );
				$page->setImageAlphaChannel( \Imagick::ALPHACHANNEL_REMOVE );
				$page->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
				if ( $page->getImageWidth() > self::WIDTH ) {
					$page->resizeImage( self::WIDTH, 0, \Imagick::FILTER_LANCZOS, 1 );
				}
				$page->stripImage();
				$page->setImageFormat( 'jpeg' );
				$page->setImageCompressionQuality( 82 );
				$page->writeImage( self::page_file( $base, $n ) );
				$page->clear();
			}
			file_put_contents( $base . '.pages', (string) $count, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		} catch ( \Exception $e ) {
			Diagnostics::failure( 'contract', 'event_flyer', 0, 'flyer not rendered', '' );
		}
	}

	private static function page_file( string $base, int $n ): string {
		return $base . ( $n > 1 ? '-' . $n : '' ) . '.jpg';
	}

	/** Flyer aus älteren Versionen haben nur ein Bild der ersten Seite. */
	private static function needs_render( array $event ): bool {
		return self::path( $event, 'pdf' ) && ! self::path( $event, 'pages' ) && self::can_render();
	}

	public static function remove( array $event ): void {
		if ( '' !== (string) ( $event['flyer_sha'] ?? '' ) ) {
			Db::event_set_flyer( $event['remote_id'], '' );
			self::delete_files( $event['remote_id'] );
		}
	}

	private static function delete_files( string $remote_id, string $keep = '' ): void {
		foreach ( (array) glob( self::dir() . '/' . sanitize_file_name( $remote_id ) . '-*' ) as $f ) {
			if ( '' === $keep || ! str_starts_with( basename( $f ), $keep ) ) {
				wp_delete_file( $f );
			}
		}
	}

	/* ------------------------------------------------------------- Anzeige */

	public static function html( array $event ): string {
		$pdf = self::path( $event, 'pdf' );
		if ( ! $pdf ) {
			return '';
		}
		/* translators: %s: Titel der Veranstaltung */
		$alt  = sprintf( __( 'Flyer: %s', 'leiterrunde-anmeldung' ), $event['title'] );
		$link = '<a href="' . esc_url( self::url( $pdf ) ) . '" target="_blank" rel="noopener">';
		$text = esc_html__( 'Flyer als PDF öffnen', 'leiterrunde-anmeldung' );
		$base = substr( $pdf, 0, -4 );
		$all  = self::pages( $event );
		$imgs = '';
		for ( $n = 1; $n <= max( 1, $all ); $n++ ) {
			$jpg  = self::page_file( $base, $n );
			$size = is_file( $jpg ) ? wp_getimagesize( $jpg ) : false;
			if ( $size ) {
				$imgs .= '<a href="' . esc_url( self::url( $pdf ) . ( $n > 1 ? '#page=' . $n : '' ) ) . '" target="_blank" rel="noopener"><img src="' . esc_url( self::url( $jpg ) ) . '" width="' . (int) $size[0] . '" height="' . (int) $size[1]
					. '" alt="' . esc_attr( $alt . ( $all > 1 ? " ($n/$all)" : '' ) ) . '" loading="lazy" decoding="async"></a>';
			}
		}
		$caption = '<figcaption>' . $link . $text . '</a></figcaption></figure>';
		if ( $all ) {
			return '<figure class="lranm-flyer">' . $imgs . $caption;
		}
		if ( self::needs_render( $event ) ) {
			self::schedule( $event['remote_id'] );
		}
		wp_enqueue_script( 'lranm-flyer' );
		return '<figure class="lranm-flyer" data-lranm-pdf="' . esc_url( self::url( $pdf ) ) . '" data-lranm-pdfjs="' . esc_url( LRANM_URL . 'assets/pdfjs/' )
			. '" data-lranm-alt="' . esc_attr( $alt ) . '">' . $imgs . $caption;
	}
}
