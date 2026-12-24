<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Eigene, schlanke Seite ohne Theme und ohne Skripte.
 *
 * So sieht kein Plugin, kein Analysewerkzeug und kein fremder Server, was
 * Familien hier lesen oder eingeben.
 */
final class Sheet {

	/** Adresse der Seite, ohne schöne Permalinks mit Parameter. */
	public static function url( string $path, string $plain, array $args = array() ): string {
		$pretty = '' !== (string) get_option( 'permalink_structure' );
		return add_query_arg( $args, $pretty ? home_url( user_trailingslashit( $path ) ) : home_url( '/?' . $plain . '=1' ) );
	}

	/** Gilt der aktuelle Aufruf dieser Seite? */
	public static function requested( string $path, string $plain ): bool {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		if ( isset( $_GET[ $plain ] ) ) {
			return true;
		}
		$asked = wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		return is_string( $asked ) && untrailingslashit( $asked ) === untrailingslashit( (string) wp_parse_url( home_url( $path ), PHP_URL_PATH ) );
		// phpcs:enable
	}

	/**
	 * Antwortet und beendet den Aufruf.
	 *
	 * @param callable $get  Ansicht zu einem GET-Aufruf, bekommt die Parameter.
	 * @param callable $post Ansicht oder Weiterleitung (to) nach einem POST.
	 */
	public static function serve( callable $get, callable $post ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		$nonce = bin2hex( random_bytes( 16 ) );
		nocache_headers();
		header( 'Referrer-Policy: same-origin' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: DENY' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cross-Origin-Opener-Policy: same-origin' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'nonce-{$nonce}'; img-src data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" );
		header( 'Content-Type: text/html; charset=utf-8' );
		// phpcs:disable WordPress.Security.NonceVerification
		$res = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? $post( wp_unslash( $_POST ) ) : $get( wp_unslash( $_GET ) );
		// phpcs:enable
		if ( isset( $res['to'] ) ) {
			wp_safe_redirect( $res['to'], 303 );
			exit;
		}
		status_header( $res['http'] );
		self::document( $res['title'], $res['html'], $nonce );
		exit;
	}

	public static function view( string $title, string $html, int $http = 200 ): array {
		return compact( 'title', 'html', 'http' );
	}

	/** Nach jedem erfolgreichen Absenden weiterleiten, damit Neuladen nichts wiederholt. */
	public static function to( string $url ): array {
		return array( 'to' => $url );
	}

	public static function message( string $text, bool $bad = true ): string {
		return '' === $text ? '' : '<p class="' . ( $bad ? 'lranm-message' : 'lranm-note' ) . '" role="' . ( $bad ? 'alert' : 'status' ) . '">' . esc_html( $text ) . '</p>';
	}

	public static function open_form( string $url, array $hidden ): string {
		$html = '<form method="post" action="' . esc_url( $url ) . '">';
		foreach ( $hidden as $k => $v ) {
			$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		return $html;
	}

	/** Für Menschen unsichtbar; nur Programme füllen es aus. */
	public static function trap(): string {
		return '<div class="lranm-hp" aria-hidden="true"><label>' . esc_html__( 'Dieses Feld bitte leer lassen', 'leiterrunde-anmeldung' ) . '<input type="text" name="lranm_hp_url" tabindex="-1" autocomplete="off"></label></div>';
	}

	/** Farben des Themes, wenn es ein Block-Theme ist. @return array{0:string,1:string,2:bool} Hintergrund, Schrift, dunkel */
	private static function colors(): array {
		$c    = wp_is_block_theme() ? wp_get_global_styles( array( 'color' ), array( 'transforms' => array( 'resolve-variables' ) ) ) : array();
		$back = is_array( $c ) ? ( $c['background'] ?? '' ) : '';
		$text = is_array( $c ) ? ( $c['text'] ?? '' ) : '';
		foreach ( array( $back, $text ) as $v ) {
			if ( ! is_string( $v ) || ! preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/iD', $v ) ) {
				return array( '#f6f6f4', '#1d2327', false );
			}
		}
		$hex = substr( $text, 1 );
		$hex = 3 === strlen( $hex ) ? preg_replace( '/(.)/', '$1$1', $hex ) : $hex;
		list( $r, $g, $b ) = array_map( 'hexdec', str_split( $hex, 2 ) );
		return array( $back, $text, 0.299 * $r + 0.587 * $g + 0.114 * $b > 140 );
	}

	private static function document( string $title, string $html, string $nonce ): void {
		list( $back, $text, $dark ) = self::colors();
		$css = (string) file_get_contents( LRANM_DIR . 'assets/form.css' ) . (string) file_get_contents( LRANM_DIR . 'assets/family.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo esc_html( $title . ' – ' . $site ); ?></title>
<style nonce="<?php echo esc_attr( $nonce ); ?>">body{background:<?php echo $back; // phpcs:ignore WordPress.Security.EscapeOutput ?>;color:<?php echo $text; // phpcs:ignore WordPress.Security.EscapeOutput ?>}<?php echo $css; // phpcs:ignore WordPress.Security.EscapeOutput ?></style>
</head>
<body class="lranm-body"><p class="lranm-site"><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( $site ); ?></a></p>
<main class="lranm"<?php echo $dark ? ' data-lranm-dark' : ''; ?>>
<h1 class="lranm-title"><?php echo esc_html( $title ); ?></h1>
		<?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- überall oben maskiert. ?>
</main></body></html>
		<?php
	}
}
