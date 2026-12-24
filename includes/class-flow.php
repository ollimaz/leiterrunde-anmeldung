<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serverseitiger Zustand eines Anmeldevorgangs.
 *
 * Der Browser erhält nur eine zufällige Kennung als HttpOnly-Cookie. Tokens
 * liegen verschlüsselt in einem Transient, dessen Name ein Hash der Kennung ist.
 */
final class Flow {

	const COOKIE       = 'lranm_flow';
	const MERGE_COOKIE = 'lranm_merge';
	const TTL          = 2 * HOUR_IN_SECONDS;
	const FAMILY_COOKIE = 'lranm_familie';
	const FAMILY_IDLE   = 30 * MINUTE_IN_SECONDS;

	private string $id;
	private string $cookie;
	public array $data;

	private function __construct( string $id, string $cookie, array $data ) {
		$this->id     = $id;
		$this->cookie = $cookie;
		$this->data   = $data;
	}

	public static function start( array $data, string $cookie = self::COOKIE ): self {
		$old = self::load( $cookie );
		if ( $old ) {
			$old->destroy();
		}
		$flow = new self( bin2hex( random_bytes( 32 ) ), $cookie, $data );
		$flow->save();
		// Die Familienseite endet mit dem Browser, sonst nach einer halben Stunde ohne Aufruf.
		$flow->send_cookie( $flow->id, self::FAMILY_COOKIE === $cookie ? 0 : time() + self::TTL );
		$_COOKIE[ $cookie ] = $flow->id;
		return $flow;
	}

	public static function load( string $cookie = self::COOKIE ): ?self {
		$id = $_COOKIE[ $cookie ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9]{64}$/D', $id ) ) {
			return null;
		}
		$plain = Crypto::decrypt( (string) get_transient( self::key( $id ) ) );
		$data  = null !== $plain ? json_decode( $plain, true ) : null;
		return is_array( $data ) ? new self( $id, $cookie, $data ) : null;
	}

	private static function key( string $id ): string {
		return 'lranm_f_' . substr( Crypto::hash( 'flow', $id ), 0, 40 );
	}

	public function save(): void {
		set_transient( self::key( $this->id ), Crypto::encrypt( (string) wp_json_encode( $this->data ) ), self::FAMILY_COOKIE === $this->cookie ? self::FAMILY_IDLE : self::TTL );
	}

	public function destroy(): void {
		delete_transient( self::key( $this->id ) );
		unset( $_COOKIE[ $this->cookie ] );
		$this->send_cookie( '', 1 );
	}

	private function send_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			$this->cookie,
			$value,
			array(
				'expires'  => $expires,
				'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
				'secure'   => is_ssl() || ( self::FAMILY_COOKIE === $this->cookie && 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) ),
				'httponly' => true,
				// Der Merge-Link kommt aus einer E-Mail; „Strict“ würde dort nicht mitgesendet.
				'samesite' => self::MERGE_COOKIE === $this->cookie ? 'Lax' : 'Strict',
			)
		);
	}
}
