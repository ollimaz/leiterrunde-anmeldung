<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verschlüsselung für Werte, die kurz in der Datenbank liegen müssen
 * (Shared Secret, Flow-Tokens, wartende Payloads). Schlüssel aus wp_salt().
 * WordPress liefert sodium_compat mit, daher ist keine Erweiterung nötig.
 */
final class Crypto {

	const PREFIX = 'lrenc1:';

	private static function key(): string {
		return hash_hmac( 'sha256', 'lranm-storage-v1', wp_salt( 'auth' ), true );
	}

	public static function encrypt( string $plain ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	public static function decrypt( string $stored ): ?string {
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::key()
			);
		} catch ( \Throwable $e ) {
			return null;
		}
		return false === $plain ? null : $plain;
	}

	/** Schlüsselgebundener Hash für IPs, Tokens und Dubletten-Erkennung. */
	public static function hash( string $context, string $value ): string {
		return hash_hmac( 'sha256', $context . '|' . $value, self::key() );
	}
}
