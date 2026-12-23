<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schwärzt alles, was in Logs oder Diagnose landen könnte.
 *
 * Arrays laufen über eine Allowlist: unbekannte Schlüssel (also auch Namen und
 * Adressen, die man an Text nicht erkennen kann) werden immer geschwärzt.
 */
final class Redactor {

	const SAFE_KEYS = array( 'action', 'code', 'ref', 'attempt', 'attempts', 'type', 'time', 'ok', 'count', 'message' );

	public static function context( array $context ): array {
		$out = array();
		foreach ( $context as $key => $value ) {
			$safe        = in_array( (string) $key, self::SAFE_KEYS, true ) && ( is_scalar( $value ) || null === $value );
			$out[ $key ] = $safe ? ( is_string( $value ) ? self::text( $value ) : $value ) : '[geschwärzt]';
		}
		return $out;
	}

	public static function text( string $text ): string {
		$rules = array(
			'/[^\s@<>"\']+@[^\s@<>"\']+/u'            => '[E-Mail]',
			'/\b\d{6,}(?:\.\d+)+\.[A-Fa-f0-9]{16,}\b/' => '[Token]',
			'/[A-Za-z0-9_\-+\/=.]{24,}/'               => '[Token]',
			'/\b\d{4}-\d{2}-\d{2}\b/'                  => '[Datum]',
			'/\b\d{1,2}\.\d{1,2}\.\d{4}\b/'            => '[Datum]',
			'/(?<![\w])\+?\d[\d\s\/().\-]{5,}\d/'      => '[Nummer]',
			'/\b(?=[A-Z0-9]*\d)[A-Z0-9]{8}\b/'         => '[Code]',
		);
		foreach ( $rules as $pattern => $replacement ) {
			$text = (string) preg_replace( $pattern, $replacement, $text );
		}
		return mb_substr( $text, 0, 300 );
	}
}
