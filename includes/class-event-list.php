<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shortcode [leiterrunde_veranstaltungen] und Block: kommende Veranstaltungen,
 * auf Wunsch mit den vergangenen, die beim Scrollen nachgeladen werden.
 */
final class EventList {

	const SHORTCODE = 'leiterrunde_veranstaltungen';
	const PER_PAGE  = 12;
	const PAGE_VAR  = 'lranm_seite';

	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		wp_register_style( 'lranm-events', LRANM_URL . 'assets/events.css', array(), LRANM_VERSION );
		wp_register_script( 'lranm-events', LRANM_URL . 'assets/events.js', array(), LRANM_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		register_block_type(
			'leiterrunde-anmeldung/veranstaltungen',
			array(
				'api_version'     => 3,
				'title'           => __( 'Veranstaltungen (Liste)', 'leiterrunde-anmeldung' ),
				'category'        => 'widgets',
				'icon'            => 'calendar-alt',
				'attributes'      => array(
					'count' => array( 'type' => 'integer', 'default' => 0 ),
					'past'  => array( 'type' => 'boolean', 'default' => false ),
					'tag'   => array( 'type' => 'string', 'default' => '' ),
				),
				'supports'        => array( 'align' => array( 'wide', 'full' ) ),
				'editor_script'   => 'lranm-block',
				'render_callback' => static fn( $a ) => '<div class="' . esc_attr( empty( $a['align'] ) ? '' : 'align' . $a['align'] ) . '">'
					. self::shortcode( array( 'anzahl' => $a['count'], 'vergangene' => $a['past'] ? 'ja' : 'nein', 'schlagwort' => $a['tag'] ) ) . '</div>',
			)
		);
	}

	/**
	 * @param string[] $tags Nur Veranstaltungen mit einem dieser Schlagwörter; leer: die allgemeine Liste.
	 * @return array{0:array,1:array} [kommende und laufende, vergangene (neueste zuerst)]
	 */
	public static function split( array $tags ): array {
		$next = array();
		$past = array();
		foreach ( Db::events() as $e ) {
			if ( $tags ? Event::has_tag( $e, $tags ) : Event::is_listed( $e ) ) {
				if ( Event::is_over( $e ) ) {
					$past[] = $e;
				} else {
					$next[] = $e;
				}
			}
		}
		return array( $next, array_reverse( $past ) );
	}

	/** Attribute: anzahl="3" begrenzt die Liste, vergangene="ja" zeigt auch das Archiv, schlagwort="minis" (oder tag) wählt aus. */
	public static function shortcode( $atts = array() ): string {
		$atts = shortcode_atts( array( 'anzahl' => 0, 'vergangene' => 'nein', 'schlagwort' => '', 'tag' => '' ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		Live::visit();
		wp_enqueue_style( 'lranm-events' );
		wp_enqueue_script( 'lranm-theme' );
		$tags = Event::tags( $atts['schlagwort'] . ',' . $atts['tag'] );
		list( $next, $past ) = self::split( $tags );
		$with_past = in_array( strtolower( (string) $atts['vergangene'] ), array( 'ja', '1', 'true', 'yes' ), true );
		$limit     = max( 0, (int) $atts['anzahl'] );

		$html = '<div class="lranm-list-events">';
		if ( $next ) {
			$html .= '<ol class="lranm-next">' . implode( '', array_map( array( __CLASS__, 'row' ), $limit ? array_slice( $next, 0, $limit ) : $next ) ) . '</ol>';
		} else {
			$html .= '<p class="lranm-none">' . esc_html__( 'Gerade ist nichts geplant. Schau bald wieder vorbei.', 'leiterrunde-anmeldung' ) . '</p>';
		}
		if ( ! $tags && Page::is_list() ) {
			$html .= Meetups::section();
		}
		if ( ! $with_past ) {
			// Die Übersicht zeigt andere Veranstaltungen als eine Liste mit Schlagwort.
			if ( ! $tags && ( $past || ( $limit && count( $next ) > $limit ) ) && ! Page::is_list() ) {
				$html .= '<p class="lranm-all"><a href="' . esc_url( Page::list_url() ) . '">' . esc_html__( 'Alle Veranstaltungen', 'leiterrunde-anmeldung' ) . '</a></p>';
			}
		} elseif ( $past ) {
			wp_enqueue_script( 'lranm-events' );
			$page  = $_GET[ self::PAGE_VAR ] ?? 1; // phpcs:ignore WordPress.Security
			$page  = is_numeric( $page ) ? max( 1, (int) $page ) : 1;
			$html .= '<section class="lranm-past" id="vergangene" data-lranm-api="' . esc_url( add_query_arg( $tags ? array( 'schlagwort' => rawurlencode( implode( ',', $tags ) ) ) : array(), rest_url( Rest::NS . '/public/past' ) ) ) . '"><h2>' . esc_html__( 'Schon gewesen', 'leiterrunde-anmeldung' ) . '</h2>'
				. '<ol>' . self::past_rows( $past, $page ) . '</ol>' . self::more_link( $past, $page ) . '</section>';
		}
		return $html . '</div>';
	}

	/** Nächster Abschnitt für das Nachladen. */
	public static function past_page( int $page, string $tags = '' ): array {
		$past = self::split( Event::tags( $tags ) )[1];
		return array( 'html' => self::past_rows( $past, $page ), 'more' => self::more( $past, $page ) );
	}

	private static function more( array $past, int $page ): int {
		return count( $past ) > $page * self::PER_PAGE ? $page + 1 : 0;
	}

	private static function more_link( array $past, int $page ): string {
		$more = self::more( $past, $page );
		return $more ? '<p class="lranm-older"><a href="' . esc_url( add_query_arg( self::PAGE_VAR, $more ) . '#vergangene' ) . '" data-lranm-page="' . $more . '">' . esc_html__( 'Ältere anzeigen', 'leiterrunde-anmeldung' ) . '</a></p>' : '';
	}

	/* --------------------------------------------------------------- Zeilen */

	private static function title( array $e ): string {
		$url = Page::url( $e );
		return '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $e['title'] ) . '</a>' : esc_html( $e['title'] );
	}

	private static function row( array $e ): string {
		list( $days, $month ) = Event::date_parts( $e );
		$image = (int) $e['post_id'] ? get_the_post_thumbnail( (int) $e['post_id'], 'medium', array( 'loading' => 'lazy', 'alt' => '' ) ) : '';
		// Umbruch nach dem Strich erlauben, damit „28.7.–3.8.“ in die schmale Spalte passt.
		$days  = str_replace( '–', '–<wbr>', esc_html( $days ) );
		$state = $e['start_date'] <= Event::today() ? 'running' : Event::view_state( $e );
		return '<li><p class="lranm-date"><b>' . $days . '</b> <span>' . esc_html( $month ) . '</span></p>'
			. '<div class="lranm-what"><h3>' . self::title( $e ) . '</h3>' . ( '' !== $e['location'] ? '<p>' . esc_html( $e['location'] ) . '</p>' : '' ) . '</div>'
			. ( 'none' === $state ? '' : '<p class="lranm-state is-' . esc_attr( $state ) . '">' . esc_html( self::state_text( $e ) ) . '</p>' ) . $image . '</li>';
	}

	private static function state_text( array $e ): string {
		if ( $e['start_date'] <= Event::today() ) {
			return __( 'Läuft gerade', 'leiterrunde-anmeldung' );
		}
		switch ( Event::view_state( $e ) ) {
			case 'waitlist':
				return __( 'Ausgebucht, Warteliste offen', 'leiterrunde-anmeldung' );
			case 'open':
				$until = Event::presale_until( $e );
				if ( null !== $until ) {
					/* translators: %s: letzter Tag des Vorverkaufs, z. B. „5. Januar“ */
					return sprintf( __( 'Vorverkauf für Mitglieder bis %s', 'leiterrunde-anmeldung' ), str_replace( ' ', "\u{00A0}", Event::short_day( $until ) ) );
				}
				return __( 'Anmeldung offen', 'leiterrunde-anmeldung' );
			case 'soon':
				$at = Event::options( $e )['starts_at'];
				/* translators: 1: Datum, 2: Uhrzeit */
				return sprintf( __( 'Anmeldung ab %1$s, %2$s Uhr', 'leiterrunde-anmeldung' ), str_replace( ' ', "\u{00A0}", Event::german_date( 'j. F', $at ) ), wp_date( 'H:i', $at ) );
			case 'paused':
				return __( 'Anmeldung pausiert', 'leiterrunde-anmeldung' );
			default:
				return __( 'Anmeldung beendet', 'leiterrunde-anmeldung' );
		}
	}

	/** Eine Überschrift, sobald das Jahr wechselt, auch über Nachlade-Grenzen hinweg. */
	private static function past_rows( array $past, int $page ): string {
		$from = ( $page - 1 ) * self::PER_PAGE;
		$html = '';
		foreach ( array_slice( $past, $from, self::PER_PAGE ) as $i => $e ) {
			$year = substr( $e['start_date'], 0, 4 );
			$prev = $past[ $from + $i - 1 ] ?? null;
			if ( 0 === $from + $i || substr( $prev['start_date'], 0, 4 ) !== $year ) {
				$html .= '<li class="lranm-year"><h3>' . esc_html( $year ) . '</h3></li>';
			}
			$html .= '<li><span class="lranm-date">' . esc_html( implode( ' ', Event::date_parts( $e, false ) ) ) . '</span><span class="lranm-what">' . self::title( $e ) . '</span>'
				. '<span class="lranm-where">' . esc_html( $e['location'] ) . '</span></li>';
		}
		return $html;
	}
}
