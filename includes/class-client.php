<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Signierte Aufrufe an Nextcloud. Fehlertexte enthalten nie Nutzdaten. */
final class Client {

	const TIMEOUT = 15;

	/** Nur diese festen Texte aus Nextcloud werden in die Diagnose übernommen. */
	const KNOWN_ERRORS = array(
		'invalid signature',
		'address not allowed',
		'unknown action',
		'unknown event',
		'unknown registration',
		'invalid lookup input',
		'invalid lookup token',
		'invalid or expired verification code',
		'invalid or expired merge token',
		'verification email could not be sent',
		'merge token mismatch',
		'registration not open',
		'member number not confirmed',
		'sibling ticket not available',
		'unknown ticket',
		'invalid or expired profile session',
		'family changed meanwhile',
		'unknown family',
		'last emergency contact',
		'cancellation period over',
		'too many emergency contacts',
		'invalid email',
		'internal error',
	);

	/**
	 * @param bool $idempotent Nur dann nach unklarem Ausgang (Timeout, 5xx) wiederholen.
	 *                         Sonst nur, wenn gar keine Verbindung zustande kam.
	 * @param bool $record     false beim Verbindungstest, damit er keine Störung meldet.
	 * @param int  $timeout    Sekunden; nur der Flyer braucht mehr.
	 * @return array{ok:bool,code:int,data:array,error:string,ref:string,transient:bool}
	 */
	public static function call( array $payload, bool $idempotent, int $attempts = 2, bool $record = true, int $timeout = self::TIMEOUT ): array {
		$action = (string) $payload['action'];
		$ref    = Diagnostics::reference();
		$url    = Settings::sync_url();
		$secret = Settings::secret();
		if ( '' === $url || '' === $secret ) {
			return self::fail( $action, 0, 'not_configured', $ref, true, $record );
		}
		$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $body ) {
			return self::fail( $action, 0, 'encoding', $ref, false, $record );
		}

		$result = null;
		for ( $i = 1; $i <= $attempts; $i++ ) {
			if ( $i > 1 ) {
				usleep( (int) apply_filters( 'lranm_retry_delay_us', 500000 * ( 2 ** ( $i - 2 ) ) ) );
			}
			$ts  = (string) time();
			$res = wp_remote_post(
				$url,
				array(
					'timeout'     => $timeout,
					'redirection' => 0, // Signierte Personendaten nie an ein anderes Ziel weiterreichen.
					'sslverify'   => true,
					'headers'     => array(
						'Content-Type'   => 'application/json; charset=utf-8',
						'Accept'         => 'application/json',
						'X-LR-Timestamp' => $ts,
						'X-LR-Signature' => lr_sign_body( $body, $ts, $secret ),
					),
					'body'        => $body,
				)
			);
			if ( is_wp_error( $res ) ) {
				$not_sent = (bool) preg_match( '/cURL error (5|6|7|35|60)\b/', $res->get_error_message() );
				$result   = array( 0, $not_sent ? 'connect' : 'network', true, array() );
				if ( $not_sent || $idempotent ) {
					continue;
				}
				break;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			$data = is_array( $data ) ? $data : array();
			if ( $code >= 200 && $code < 300 && true === ( $data['ok'] ?? null ) ) {
				Diagnostics::success( 'sync' );
				return array( 'ok' => true, 'code' => $code, 'data' => $data, 'error' => '', 'ref' => $ref, 'transient' => false );
			}
			$error = in_array( $data['error'] ?? null, self::KNOWN_ERRORS, true ) ? $data['error'] : ( $code < 300 ? 'bad_response' : 'http_error' );
			// 401 deutet auf ein falsches Secret hin: für Anmeldungen später erneut versuchen.
			$transient = $code < 400 || $code >= 500 || in_array( $code, array( 401, 408, 425, 429 ), true );
			$result    = array( $code, $error, $transient, $data );
			if ( ! $idempotent || $code < 500 ) {
				break;
			}
		}
		return self::fail( $action, $result[0], $result[1], $ref, $result[2], $record );
	}

	private static function fail( string $action, int $code, string $error, string $ref, bool $transient, bool $record ): array {
		// Ein falscher Code, ein abgelaufener Link eine überholte Eingabe oder eine gelöschte Anmeldung ist kein Betriebsproblem.
		if ( $record && 403 !== $code && ! in_array( $error, array( 'unknown registration', 'family changed meanwhile', 'last emergency contact', 'too many emergency contacts', 'cancellation period over' ), true ) ) {
			Diagnostics::failure( 'sync', $action, $code, $error, $ref );
		}
		return array( 'ok' => false, 'code' => $code, 'data' => array(), 'error' => $error, 'ref' => $ref, 'transient' => $transient );
	}
}
