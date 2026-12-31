<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Einfaches PDF aus Text, ohne Bibliothek: A4, Helvetica, „## “ am Zeilenanfang
 * macht eine Überschrift, „- “ eine Liste, wie bei Terms::html().
 */
final class Pdf {

	const WIDTH  = 595;
	const HEIGHT = 842;
	const MARGIN = 57;

	/** Zeichenbreiten von Helvetica (Adobe-Metrik), Zeichen 32 bis 126. */
	const WIDTHS = array(
		278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
		1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
		333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
	);
	/** Häufige Zeichen darüber, in Windows-1252. Alle anderen zählen als breit. */
	const WIDE = array( 0x82 => 222, 0x84 => 333, 0x91 => 222, 0x92 => 222, 0x93 => 333, 0x94 => 333, 0x95 => 350, 0x96 => 556, 0xA0 => 278, 0xA7 => 556, 0xC4 => 667, 0xD6 => 778, 0xDC => 722, 0xDF => 611, 0xE4 => 556, 0xE9 => 556, 0xF6 => 556, 0xFC => 556 );

	/** @return string|null null, wenn der Text Zeichen enthält, die diese Schrift nicht hat. */
	public static function make( string $title, string $text ): ?string {
		$latin = static function ( string $s ): ?string {
			$out = mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' );
			return mb_convert_encoding( $out, 'UTF-8', 'Windows-1252' ) === $s ? $out : null;
		};
		$text  = $latin( str_replace( "\t", ' ', $text ) );
		$title = $latin( $title );
		if ( null === $text || null === $title ) {
			return null;
		}
		$pages = array( '' );
		$y     = self::HEIGHT - self::MARGIN;
		$put   = static function ( string $line, bool $bold, float $size, float $indent, float $keep = 0 ) use ( &$pages, &$y ): void {
			if ( $y - $size * 1.4 - $keep < self::MARGIN ) {
				$pages[] = '';
				$y       = self::HEIGHT - self::MARGIN;
			}
			$y -= $size * 1.4;
			$pages[ count( $pages ) - 1 ] .= sprintf( "BT /%s %.1F Tf %.1F %.1F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, self::MARGIN + $indent, $y, addcslashes( $line, '\\()' ) );
		};
		foreach ( self::wrap( $title, 16, true, 0 ) as $line ) {
			$put( $line, true, 16, 0 );
		}
		$y -= 6;
		foreach ( explode( "\n", $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				$y -= 5;
			} elseif ( preg_match( '/^#{1,6}\s+(.+)$/', $line, $m ) ) {
				$y -= 5;
				foreach ( self::wrap( $m[1], 11.5, true, 0 ) as $part ) {
					$put( $part, true, 11.5, 0, 30 ); // Nicht allein am Seitenende.
				}
			} else {
				$item = preg_match( '/^[-*\x95]\s+(.+)$/', $line, $m );
				foreach ( self::wrap( $item ? $m[1] : $line, 10, false, $item ? 12 : 0 ) as $n => $part ) {
					if ( $item && 0 === $n ) {
						$put( "\x95", false, 10, 0 );
						$y += 14; // Punkt und Text stehen in derselben Zeile.
					}
					$put( $part, false, 10, $item ? 12 : 0 );
				}
			}
		}
		return self::file( $title, $pages );
	}

	private static function width( string $s, float $size, bool $bold ): float {
		$sum = 0;
		foreach ( unpack( 'C*', $s ) as $c ) {
			$sum += $c >= 32 && $c <= 126 ? self::WIDTHS[ $c - 32 ] : ( self::WIDE[ $c ] ?? 1000 );
		}
		return $sum * $size / 1000 * ( $bold ? 1.1 : 1 );
	}

	/** @return string[] */
	private static function wrap( string $text, float $size, bool $bold, float $indent ): array {
		$max   = self::WIDTH - 2 * self::MARGIN - $indent;
		$lines = array();
		$line  = '';
		foreach ( preg_split( '/ +/', $text ) as $word ) {
			$next = '' === $line ? $word : $line . ' ' . $word;
			if ( self::width( $next, $size, $bold ) <= $max ) {
				$line = $next;
				continue;
			}
			if ( '' !== $line ) {
				$lines[] = $line;
			}
			// Sehr lange Wörter, zum Beispiel Adressen, umbrechen.
			while ( self::width( $word, $size, $bold ) > $max ) {
				$n = strlen( $word );
				while ( self::width( substr( $word, 0, $n ), $size, $bold ) > $max ) {
					--$n;
				}
				$lines[] = substr( $word, 0, $n );
				$word    = substr( $word, $n );
			}
			$line = $word;
		}
		$lines[] = $line;
		return $lines;
	}

	/** @param string[] $pages Inhalt je Seite. */
	private static function file( string $title, array $pages ): string {
		$n    = count( $pages );
		$font = '<< /Type /Font /Subtype /Type1 /BaseFont /%s /Encoding /WinAnsiEncoding >>';
		$objs = array(
			'<< /Type /Catalog /Pages 2 0 R /Lang (de) >>',
			'<< /Type /Pages /Count ' . $n . ' /Kids [' . implode( ' ', array_map( static fn( $i ) => ( 6 + 2 * $i ) . ' 0 R', range( 0, $n - 1 ) ) ) . '] >>',
			sprintf( $font, 'Helvetica' ),
			sprintf( $font, 'Helvetica-Bold' ),
			'<< /Title (' . addcslashes( $title, '\\()' ) . ') >>',
		);
		foreach ( $pages as $i => $body ) {
			$label  = ( $i + 1 ) . ' / ' . $n;
			$body  .= sprintf( "BT /F1 8 Tf %.1F 30 Td (%s) Tj ET\n", ( self::WIDTH - self::width( $label, 8, false ) ) / 2, $label );
			$objs[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::WIDTH . ' ' . self::HEIGHT . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ( 7 + 2 * $i ) . ' 0 R >>';
			$objs[] = '<< /Length ' . strlen( $body ) . " >>\nstream\n" . $body . 'endstream';
		}
		$pdf  = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$xref = "0000000000 65535 f \n";
		foreach ( $objs as $i => $obj ) {
			$xref .= sprintf( "%010d 00000 n \n", strlen( $pdf ) );
			$pdf  .= ( $i + 1 ) . " 0 obj\n" . $obj . "\nendobj\n";
		}
		$count = count( $objs ) + 1;
		return $pdf . "xref\n0 {$count}\n{$xref}trailer\n<< /Size {$count} /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . strlen( $pdf ) . "\n%%EOF\n";
	}
}
