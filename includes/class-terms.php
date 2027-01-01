<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Teilnahmebedingungen und Datenschutzerklärung auf je einer Seite der Website:
 * Shortcodes [leiterrunde_teilnahmebedingungen] und [leiterrunde_datenschutz] und
 * Blöcke. Die Texte pflegt das Team in Nextcloud, dieselbe Fassung zeigt auch das
 * Anmeldeformular.
 *
 * phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
 */
final class Terms {

	const TERMS   = 'terms';
	const PRIVACY = 'privacy';
	const PAGES   = array(
		self::TERMS   => array( 'shortcode' => 'leiterrunde_teilnahmebedingungen', 'block' => 'leiterrunde-anmeldung/teilnahmebedingungen', 'option' => 'lranm_terms' ),
		self::PRIVACY => array( 'shortcode' => 'leiterrunde_datenschutz', 'block' => 'leiterrunde-anmeldung/datenschutz', 'option' => 'lranm_privacy' ),
	);

	public static function register(): void {
		foreach ( self::PAGES as $page => $p ) {
			$render = static fn() => self::shortcode( $page );
			add_shortcode( $p['shortcode'], $render );
			register_block_type(
				$p['block'],
				array(
					'api_version'     => 3,
					'title'           => self::title( $page ),
					'category'        => 'widgets',
					'icon'            => 'media-text',
					'editor_script'   => 'lranm-block',
					'render_callback' => $render,
				)
			);
		}
	}

	public static function title( string $page ): string {
		return self::PRIVACY === $page ? __( 'Datenschutzerklärung', 'leiterrunde-anmeldung' ) : __( 'Teilnahmebedingungen', 'leiterrunde-anmeldung' );
	}

	/**
	 * Text aus Nextcloud übernehmen.
	 *
	 * @param mixed  $v
	 * @param string $page TERMS oder PRIVACY.
	 * @return string Adresse der Seite, die ihn zeigt, oder leer.
	 * @throws \InvalidArgumentException Bei ungültigen Daten.
	 */
	public static function receive( $v, string $page = self::TERMS ): string {
		$text = is_array( $v ) ? ( $v['text'] ?? null ) : null;
		$at   = is_array( $v ) ? ( $v['changed_at'] ?? null ) : null;
		if ( ! is_string( $text ) || strlen( $text ) > 150000 || ! mb_check_encoding( $text, 'UTF-8' ) || ! is_int( $at ) || $at < 0 ) {
			throw new \InvalidArgumentException( $page . '_page' );
		}
		$new = array( 'text' => trim( (string) preg_replace( '/[^\P{Cc}\n\t]/u', '', $text ) ), 'changed_at' => $at );
		if ( self::current( $page ) !== $new ) {
			update_option( self::PAGES[ $page ]['option'], $new, false );
			Live::purge();
		}
		return self::url( $page );
	}

	/** @return array{text:string,changed_at:int} */
	private static function current( string $page ): array {
		$v = get_option( self::PAGES[ $page ]['option'] );
		return is_array( $v ) ? $v : array( 'text' => '', 'changed_at' => 0 );
	}

	/** Öffentliche Seite mit Shortcode oder Block. */
	public static function url( string $page = self::TERMS ): string {
		global $wpdb;
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_password = '' AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID LIMIT 1",
				'%' . $wpdb->esc_like( '[' . self::PAGES[ $page ]['shortcode'] ) . '%',
				'%' . $wpdb->esc_like( '<!-- wp:' . self::PAGES[ $page ]['block'] ) . '%'
			)
		);
		return $id ? (string) get_permalink( (int) $id ) : '';
	}

	private static function shortcode( string $page ): string {
		$t = self::current( $page );
		if ( '' === $t['text'] ) {
			return current_user_can( 'edit_pages' )
				/* translators: %s: Teilnahmebedingungen oder Datenschutzerklärung */
				? '<p><em>' . esc_html( sprintf( __( '%s: Hier erscheint der Text, sobald er in Nextcloud unter „Einstellungen → Einverständnis“ steht. Diesen Hinweis sieht nur das Team.', 'leiterrunde-anmeldung' ), self::title( $page ) ) ) . '</em></p>'
				: '';
		}
		$html = '<div class="lranm-terms-page">' . self::html( $t['text'], 'h2' );
		if ( $t['changed_at'] ) {
			/* translators: %s: Datum */
			$html .= '<p><small>' . esc_html( sprintf( __( 'Stand: %s', 'leiterrunde-anmeldung' ), wp_date( 'j. F Y', $t['changed_at'] ) ) ) . '</small></p>';
		}
		return $html . '</div>';
	}

	/** Einfacher Text: „## “ am Zeilenanfang macht eine Überschrift, „- “ eine Liste, Adressen werden zu Links. Kein HTML. */
	public static function html( string $text, string $heading ): string {
		$html  = '';
		$lines = array();
		$items = array();
		$flush = static function () use ( &$html, &$lines, &$items ): void {
			$html .= $lines ? '<p>' . implode( '<br>', $lines ) . '</p>' : '';
			$html .= $items ? '<ul><li>' . implode( '</li><li>', $items ) . '</li></ul>' : '';
			$lines = array();
			$items = array();
		};
		foreach ( explode( "\n", $text ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^#{1,6}\s+(.+)$/u', $line, $m ) ) {
				$flush();
				$html .= '<' . $heading . '>' . esc_html( $m[1] ) . '</' . $heading . '>';
			} elseif ( preg_match( '/^[-*•]\s+(.+)$/u', $line, $m ) ) {
				if ( $lines ) {
					$flush();
				}
				$items[] = esc_html( $m[1] );
			} else {
				if ( '' === $line || $items ) {
					$flush();
				}
				if ( '' !== $line ) {
					$lines[] = esc_html( $line );
				}
			}
		}
		$flush();
		// Im Formular darf ein Link die Seite nicht verlassen.
		return str_replace( '<a href="http', '<a target="_blank" href="http', make_clickable( $html ) );
	}
}
