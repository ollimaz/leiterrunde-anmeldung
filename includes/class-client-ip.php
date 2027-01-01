<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Client-IP für Rate-Limits. X-Forwarded-For nur über vertrauenswürdige Proxys. */
final class ClientIp {

	public static function resolve( array $server, string $trusted ): string {
		$remote = self::clean( (string) ( $server['REMOTE_ADDR'] ?? '' ) );
		$ranges = preg_split( '/[\s,;]+/', $trusted, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $ranges || ! self::in_ranges( $remote, $ranges ) ) {
			return $remote;
		}
		// Von rechts nach links: der erste nicht vertrauenswürdige Eintrag ist der Client.
		foreach ( array_reverse( explode( ',', (string) ( $server['HTTP_X_FORWARDED_FOR'] ?? '' ) ) ) as $hop ) {
			$hop = self::clean( $hop );
			if ( '' === $hop ) {
				break;
			}
			if ( ! self::in_ranges( $hop, $ranges ) ) {
				return $hop;
			}
		}
		return $remote;
	}

	/** Gehashter Bezeichner. IPv6 wird auf /64 gekürzt (ein Anschluss). */
	public static function bucket(): string {
		$ip  = self::resolve( $_SERVER, (string) Settings::get( 'trusted_proxies' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$bin = '' !== $ip ? inet_pton( $ip ) : false;
		if ( is_string( $bin ) && 16 === strlen( $bin ) ) {
			$ip = bin2hex( substr( $bin, 0, 8 ) );
		}
		return Crypto::hash( 'ip', $ip );
	}

	/**
	 * Adresse eines Proxys, der nicht eingetragen ist: Dann sähen alle Familien
	 * wie eine aus und würden gemeinsam gesperrt. '' = kein Hinweis darauf.
	 */
	public static function unknown_proxy( array $server, string $trusted ): string {
		$remote = self::clean( (string) ( $server['REMOTE_ADDR'] ?? '' ) );
		foreach ( array( 'HTTP_X_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP' ) as $h ) {
			$for = self::clean( explode( ',', (string) ( $server[ $h ] ?? '' ) )[0] );
			if ( '' !== $for && $for !== $remote && self::resolve( $server, $trusted ) === $remote ) {
				return $remote;
			}
		}
		return '';
	}

	private static function clean( string $ip ): string {
		$ip = trim( $ip );
		if ( preg_match( '/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m ) ) {
			$ip = $m[1];
		}
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	public static function valid_range( string $range ): bool {
		$parts = explode( '/', $range, 2 );
		if ( false === filter_var( $parts[0], FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$max = false !== strpos( $parts[0], ':' ) ? 128 : 32;
		return ! isset( $parts[1] ) || ( ctype_digit( $parts[1] ) && (int) $parts[1] >= 1 && (int) $parts[1] <= $max );
	}

	/** Leere Liste: keine Einschränkung. */
	public static function allowed( string $ip, string $list ): bool {
		$ranges = preg_split( '/[\s,;]+/', $list, -1, PREG_SPLIT_NO_EMPTY );
		return ! $ranges || self::in_ranges( $ip, $ranges );
	}

	private static function in_ranges( string $ip, array $ranges ): bool {
		$bin = '' !== $ip ? inet_pton( $ip ) : false;
		if ( false === $bin ) {
			return false;
		}
		foreach ( $ranges as $range ) {
			if ( ! self::valid_range( $range ) ) {
				continue;
			}
			$parts = explode( '/', $range, 2 );
			$net   = inet_pton( $parts[0] );
			if ( strlen( $net ) !== strlen( $bin ) ) {
				continue;
			}
			$bits  = isset( $parts[1] ) ? (int) $parts[1] : 8 * strlen( $net );
			$bytes = intdiv( $bits, 8 );
			$rest  = $bits % 8;
			if ( substr( $bin, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
				continue;
			}
			$mask = 0xff & ( 0xff << ( 8 - $rest ) );
			if ( 0 === $rest || ( ord( $bin[ $bytes ] ) & $mask ) === ( ord( $net[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}
		return false;
	}
}
