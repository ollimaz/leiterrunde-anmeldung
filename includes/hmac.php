<?php
/**
 * Signatur des Sync-Protokolls (beide Richtungen).
 *
 * @package LeiterrundeAnmeldung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const LR_MAX_CLOCK_SKEW = 300;

if ( ! function_exists( 'lr_sign_body' ) ) {
	/**
	 * Exakt den übertragenen Roh-Body signieren.
	 */
	function lr_sign_body( string $rawBody, string $timestamp, string $secret ): string {
		return hash_hmac( 'sha256', $timestamp . "\n" . $rawBody, $secret );
	}
}

if ( ! function_exists( 'lr_verify_body' ) ) {
	/**
	 * Eingehende Signatur über den exakt empfangenen Roh-Body prüfen.
	 */
	function lr_verify_body( string $rawBody, ?string $timestamp, ?string $signature, string $secret, ?int $now = null ): bool {
		if ( '' === $secret || null === $timestamp || null === $signature ) {
			return false;
		}
		if ( ! preg_match( '/^\d{1,12}$/D', $timestamp ) ) {
			return false;
		}
		if ( abs( ( $now ?? time() ) - (int) $timestamp ) > LR_MAX_CLOCK_SKEW ) {
			return false;
		}
		return hash_equals( lr_sign_body( $rawBody, $timestamp, $secret ), $signature );
	}
}
