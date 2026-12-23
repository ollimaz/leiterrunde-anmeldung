<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bestätigung einer Familien-Zusammenführung über den Link aus der E-Mail.
 *
 * Eigene, schlanke Seite ohne Theme, damit weder Analytics noch externe
 * Einbindungen des Themes die Adresse mit dem Token sehen.
 */
final class Merge {

	const QUERY = 'lranm_merge';
	const PAGE  = 'lranm_zusammenfuehren';

	public static function plausible( $token ): bool {
		return is_string( $token ) && 1 === preg_match( '/^[A-Za-z0-9._~\-]{20,1000}$/D', $token );
	}

	/** Nur Komfort: Nextcloud entscheidet verbindlich. */
	public static function looks_expired( string $token ): bool {
		return preg_match( '/^(\d{10})\./', $token, $m ) && (int) $m[1] < time();
	}

	public static function link( string $token ): string {
		return add_query_arg( self::QUERY, rawurlencode( $token ), home_url( '/' ) );
	}

	public static function maybe_render(): void {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		if ( isset( $_GET[ self::QUERY ] ) ) {
			self::headers();
			$token = wp_unslash( $_GET[ self::QUERY ] );
			if ( ! self::plausible( $token ) || self::looks_expired( $token ) ) {
				self::page( 'invalid' );
			}
			// Token sofort aus der Adresszeile nehmen. Der Aufruf allein löst
			// nichts aus, denn Mailprogramme rufen Links oft automatisch ab.
			Flow::start( array( 'merge_token' => $token ), Flow::MERGE_COOKIE );
			wp_safe_redirect( add_query_arg( self::PAGE, '1', home_url( '/' ) ), 303 );
			exit;
		}
		if ( ! isset( $_GET[ self::PAGE ] ) ) {
			return;
		}
		self::headers();
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$res = Controller::merge_confirm();
			self::page( $res['ok'] ? 'done' : ( $res['retry'] ? 'retry' : 'invalid' ) );
		}
		$flow = Flow::load( Flow::MERGE_COOKIE );
		self::page( $flow && isset( $flow->data['merge_token'] ) ? 'confirm' : 'invalid' );
		// phpcs:enable
	}

	private static function headers(): void {
		nocache_headers();
		header( 'Referrer-Policy: same-origin' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" );
	}

	private static function page( string $state ): void {
		$titles = array(
			'confirm' => __( 'Familiendaten zusammenführen?', 'leiterrunde-anmeldung' ),
			'done'    => __( 'Erledigt', 'leiterrunde-anmeldung' ),
			'retry'   => __( 'Gerade nicht möglich', 'leiterrunde-anmeldung' ),
			'invalid' => __( 'Link nicht gültig', 'leiterrunde-anmeldung' ),
		);
		$texts = array(
			'confirm' => __( 'Mit dieser E-Mail-Adresse gibt es bei uns bereits einen Eintrag. Wenn du die Anmeldung selbst abgeschickt hast, kannst du beide Einträge jetzt zusammenführen. Wenn nicht, schließe diese Seite einfach.', 'leiterrunde-anmeldung' ),
			'done'    => __( 'Die Einträge wurden zusammengeführt. Du musst nichts weiter tun.', 'leiterrunde-anmeldung' ),
			'retry'   => __( 'Das hat gerade nicht geklappt. Bitte versuche es in ein paar Minuten noch einmal.', 'leiterrunde-anmeldung' ),
			'invalid' => __( 'Dieser Link ist abgelaufen, wurde schon benutzt oder ist unvollständig. Deine Anmeldung ist davon nicht betroffen.', 'leiterrunde-anmeldung' ),
		);
		status_header( 'invalid' === $state ? 400 : ( 'retry' === $state ? 503 : 200 ) );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo esc_html( $titles[ $state ] ); ?></title>
<style>body{font:17px/1.55 system-ui,sans-serif;margin:0;padding:12vh 20px;color:#1d2327;background:#f6f6f4}main{max-width:34rem;margin:auto}h1{font-size:1.6rem;line-height:1.25}button{font:inherit;font-weight:600;padding:.7em 1.4em;border:0;border-radius:6px;background:#9a4a00;color:#fff;cursor:pointer}button:focus-visible{outline:3px solid #1d2327;outline-offset:2px}</style>
</head>
<body><main>
<h1><?php echo esc_html( $titles[ $state ] ); ?></h1>
<p><?php echo esc_html( $texts[ $state ] ); ?></p>
		<?php if ( 'confirm' === $state || 'retry' === $state ) : ?>
<form method="post" action="<?php echo esc_url( add_query_arg( self::PAGE, '1', home_url( '/' ) ) ); ?>">
<button type="submit"><?php esc_html_e( 'Ja, zusammenführen', 'leiterrunde-anmeldung' ); ?></button>
</form>
		<?php endif; ?>
</main></body></html>
		<?php
		exit;
	}
}
