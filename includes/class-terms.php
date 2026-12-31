<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Teilnahmebedingungen auf einer Seite der Website: Shortcode
 * [leiterrunde_teilnahmebedingungen] und Block. Den Text pflegt das Team in
 * Nextcloud, dieselbe Fassung zeigt auch das Anmeldeformular.
 *
 * phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
 */
final class Terms {

	const SHORTCODE = 'leiterrunde_teilnahmebedingungen';
	const BLOCK     = 'leiterrunde-anmeldung/teilnahmebedingungen';
	const OPTION    = 'lranm_terms';

	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		register_block_type(
			self::BLOCK,
			array(
				'api_version'     => 3,
				'title'           => __( 'Teilnahmebedingungen', 'leiterrunde-anmeldung' ),
				'category'        => 'widgets',
				'icon'            => 'media-text',
				'editor_script'   => 'lranm-block',
				'render_callback' => array( __CLASS__, 'shortcode' ),
			)
		);
	}

	/**
	 * Text aus Nextcloud übernehmen.
	 *
	 * @param mixed $v
	 * @return string Adresse der Seite, die ihn zeigt, oder leer.
	 * @throws \InvalidArgumentException Bei ungültigen Daten.
	 */
	public static function receive( $v ): string {
		$text = is_array( $v ) ? ( $v['text'] ?? null ) : null;
		$at   = is_array( $v ) ? ( $v['changed_at'] ?? null ) : null;
		if ( ! is_string( $text ) || strlen( $text ) > 150000 || ! mb_check_encoding( $text, 'UTF-8' ) || ! is_int( $at ) || $at < 0 ) {
			throw new \InvalidArgumentException( 'terms_page' );
		}
		$new = array( 'text' => trim( (string) preg_replace( '/[^\P{Cc}\n\t]/u', '', $text ) ), 'changed_at' => $at );
		if ( self::current() !== $new ) {
			update_option( self::OPTION, $new, false );
			Live::purge();
		}
		return self::url();
	}

	/** @return array{text:string,changed_at:int} */
	private static function current(): array {
		$v = get_option( self::OPTION );
		return is_array( $v ) ? $v : array( 'text' => '', 'changed_at' => 0 );
	}

	/** Öffentliche Seite mit Shortcode oder Block. */
	public static function url(): string {
		global $wpdb;
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_password = '' AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID LIMIT 1",
				'%' . $wpdb->esc_like( '[' . self::SHORTCODE ) . '%',
				'%' . $wpdb->esc_like( '<!-- wp:' . self::BLOCK ) . '%'
			)
		);
		return $id ? (string) get_permalink( (int) $id ) : '';
	}

	public static function shortcode(): string {
		$t = self::current();
		if ( '' === $t['text'] ) {
			return current_user_can( 'edit_pages' )
				? '<p><em>' . esc_html__( 'Hier erscheinen die Teilnahmebedingungen, sobald sie in Nextcloud unter „Einstellungen → Einverständnis“ stehen. Diesen Hinweis sieht nur das Team.', 'leiterrunde-anmeldung' ) . '</em></p>'
				: '';
		}
		$html = '<div class="lranm-terms-page">' . self::html( $t['text'], 'h2' );
		if ( $t['changed_at'] ) {
			/* translators: %s: Datum */
			$html .= '<p><small>' . esc_html( sprintf( __( 'Stand: %s', 'leiterrunde-anmeldung' ), wp_date( 'j. F Y', $t['changed_at'] ) ) ) . '</small></p>';
		}
		return $html . '</div>';
	}

	/** Einfacher Text: „## “ am Zeilenanfang macht eine Überschrift, „- “ eine Liste. Kein HTML. */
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
		return $html;
	}
}
