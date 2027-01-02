<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Regelmäßige Treffs ohne Anmeldung: Rhythmus, Ort und die nächsten Termine.
 * Block oder Shortcode [leiterrunde_treffs], außerdem in der Übersicht aller Veranstaltungen.
 *
 * Nextcloud sendet immer die ganze Liste samt den Tagen für etwa ein Jahr und
 * rechnet Pausen schon heraus. Hier fallen nur vergangene Tage weg.
 */
final class Meetups {

	const SHORTCODE = 'leiterrunde_treffs';
	const OPTION    = 'lranm_meetups';
	const MAX       = 200;

	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		register_block_type(
			'leiterrunde-anmeldung/treffs',
			array(
				'api_version'     => 3,
				'title'           => __( 'Regelmäßige Treffs', 'leiterrunde-anmeldung' ),
				'category'        => 'widgets',
				'icon'            => 'update',
				'attributes'      => array( 'count' => array( 'type' => 'integer', 'default' => 3 ) ),
				'supports'        => array( 'align' => array( 'wide', 'full' ) ),
				'editor_script'   => 'lranm-block',
				'render_callback' => static function ( $a ) {
					$html = self::shortcode( array( 'termine' => $a['count'] ) );
					return '' === $html ? '' : '<div class="' . esc_attr( empty( $a['align'] ) ? '' : 'align' . $a['align'] ) . '">' . $html . '</div>';
				},
			)
		);
	}

	/* ------------------------------------------------------------ Empfangen */

	/** @throws \InvalidArgumentException Bei ungültigen Daten. */
	public static function receive( $v ): void {
		if ( ! is_array( $v ) || ! array_is_list( $v ) || count( $v ) > self::MAX ) {
			throw new \InvalidArgumentException( 'meetups' );
		}
		$new = array_map( array( __CLASS__, 'parse' ), $v );
		if ( get_option( self::OPTION, array() ) !== $new ) {
			update_option( self::OPTION, $new, false );
			Live::purge();
		}
	}

	private static function parse( $v ): array {
		if ( ! is_array( $v ) || ! is_int( $v['id'] ?? null ) || ! is_array( $v['dates'] ?? null ) || count( $v['dates'] ) > 400 || ! is_array( $v['breaks'] ?? null ) || count( $v['breaks'] ) > 100
			|| ! is_string( $v['freq'] ?? null ) || ! preg_match( '/^[a-z_]{1,20}$/D', $v['freq'] ) ) {
			throw new \InvalidArgumentException( 'meetups' );
		}
		$out = array(
			'id'          => $v['id'],
			'title'       => self::text( $v['title'] ?? null, 800 ),
			'description' => self::text( $v['description'] ?? '', 20000 ),
			'freq'        => $v['freq'],
			'start_date'  => self::day( $v['start_date'] ?? null ),
			'start_time'  => self::time( $v['start_time'] ?? '' ),
			'end_time'    => self::time( $v['end_time'] ?? '' ),
			'dates'       => array_map( array( __CLASS__, 'day' ), array_values( $v['dates'] ) ),
			'breaks'      => array(),
			'location'    => self::text( $v['location'] ?? '', 1100 ),
			'address'     => '',
			'point'       => null,
			'age_min'     => self::age( $v['age_min'] ?? null ),
			'age_max'     => self::age( $v['age_max'] ?? null ),
			'contact'     => self::text( $v['contact'] ?? '', 800 ),
		);
		foreach ( $v['breaks'] as $b ) {
			if ( ! is_array( $b ) ) {
				throw new \InvalidArgumentException( 'meetups' );
			}
			$out['breaks'][] = array( 'from' => self::day( $b['from'] ?? null ), 'to' => self::day( $b['to'] ?? null ), 'note' => self::text( $b['note'] ?? '', 400 ) );
		}
		$place = $v['place'] ?? null;
		if ( null !== $place ) {
			if ( ! is_array( $place ) ) {
				throw new \InvalidArgumentException( 'meetups' );
			}
			$out['address'] = self::text( $place['address'] ?? '', 1100 );
			$lat            = $place['lat'] ?? null;
			$lon            = $place['lon'] ?? null;
			if ( null !== $lat && null !== $lon ) {
				if ( ! ( is_int( $lat ) || is_float( $lat ) ) || ! ( is_int( $lon ) || is_float( $lon ) ) || abs( $lat ) > 90 || abs( $lon ) > 180 ) {
					throw new \InvalidArgumentException( 'meetups' );
				}
				$out['point'] = array( 'lat' => (float) $lat, 'lon' => (float) $lon );
			}
		}
		return $out;
	}

	private static function text( $v, int $max ): string {
		if ( ! is_string( $v ) || strlen( $v ) > $max || ! mb_check_encoding( $v, 'UTF-8' ) ) {
			throw new \InvalidArgumentException( 'meetups' );
		}
		return trim( (string) preg_replace( '/[^\P{Cc}\n\t]/u', '', $v ) );
	}

	private static function day( $v ): string {
		if ( ! is_string( $v ) || ! preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/D', $v, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			throw new \InvalidArgumentException( 'meetups' );
		}
		return $v;
	}

	private static function time( $v ): string {
		if ( ! is_string( $v ) || ( '' !== $v && ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/D', $v ) ) ) {
			throw new \InvalidArgumentException( 'meetups' );
		}
		return $v;
	}

	private static function age( $v ): ?int {
		if ( null !== $v && ( ! is_int( $v ) || $v < 0 || $v > 99 ) ) {
			throw new \InvalidArgumentException( 'meetups' );
		}
		return $v;
	}

	/* -------------------------------------------------------------- Anzeigen */

	/** „Jeden Donnerstag“, „Jeden letzten Dienstag im Monat“ */
	public static function rhythm( array $m ): string {
		$weekday = Event::format( 'l', $m['start_date'] );
		$day     = (int) substr( $m['start_date'], 8 );
		switch ( $m['freq'] ) {
			case 'weekly':
				/* translators: %s: Wochentag */
				return sprintf( __( 'Jeden %s', 'leiterrunde-anmeldung' ), $weekday );
			case 'biweekly':
				/* translators: %s: Wochentag */
				return sprintf( __( 'Alle zwei Wochen am %s', 'leiterrunde-anmeldung' ), $weekday );
			case 'monthly_last':
				/* translators: %s: Wochentag */
				return sprintf( __( 'Jeden letzten %s im Monat', 'leiterrunde-anmeldung' ), $weekday );
			case 'monthly_pos':
				/* translators: 1: Zahl, 2: Wochentag */
				return sprintf( __( 'Jeden %1$d. %2$s im Monat', 'leiterrunde-anmeldung' ), (int) ceil( $day / 7 ), $weekday );
			case 'monthly_day':
				/* translators: %d: Tag im Monat */
				return sprintf( __( 'Am %d. jedes Monats', 'leiterrunde-anmeldung' ), $day );
			case 'yearly':
				/* translators: %s: Tag, z. B. „6. Januar“ */
				return sprintf( __( 'Jedes Jahr am %s', 'leiterrunde-anmeldung' ), Event::short_day( $m['start_date'] ) );
			default:
				return '';
		}
	}

	private static function time_text( array $m ): string {
		if ( '' === $m['start_time'] ) {
			return '';
		}
		/* translators: 1: Anfang, 2: Ende */
		return '' !== $m['end_time'] ? sprintf( __( '%1$s bis %2$s Uhr', 'leiterrunde-anmeldung' ), $m['start_time'], $m['end_time'] )
			/* translators: %s: Anfang */
			: sprintf( __( 'ab %s Uhr', 'leiterrunde-anmeldung' ), $m['start_time'] );
	}

	private static function age_text( array $m ): string {
		if ( null === $m['age_min'] && null === $m['age_max'] ) {
			return '';
		}
		if ( null === $m['age_max'] ) {
			/* translators: %d: Alter */
			return sprintf( __( 'ab %d Jahren', 'leiterrunde-anmeldung' ), $m['age_min'] );
		}
		if ( null === $m['age_min'] ) {
			/* translators: %d: Alter */
			return sprintf( __( 'bis %d Jahre', 'leiterrunde-anmeldung' ), $m['age_max'] );
		}
		/* translators: 1: jüngstes, 2: höchstes Alter */
		return sprintf( __( '%1$d bis %2$d Jahre', 'leiterrunde-anmeldung' ), $m['age_min'], $m['age_max'] );
	}

	/** Attribut: termine="3" sagt, wie viele der nächsten Termine dastehen. Ohne Treffs bleibt es leer. */
	public static function shortcode( $atts = array() ): string {
		$atts = shortcode_atts( array( 'termine' => 3 ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		$html = self::rows( min( 20, max( 0, (int) $atts['termine'] ) ) );
		return '' === $html ? '' : '<div class="lranm-list-events">' . $html . '</div>';
	}

	private static function rows( int $n ): string {
		$list = get_option( self::OPTION, array() );
		$html = '';
		foreach ( is_array( $list ) ? $list : array() as $m ) {
			$html .= self::row( $m, $n );
		}
		if ( '' === $html ) {
			return '';
		}
		Live::visit(); // „Heute“ stimmt nur, wenn die Seite nicht aus einem Cache kommt.
		wp_enqueue_style( 'lranm-events' );
		wp_enqueue_script( 'lranm-theme' );
		return '<ul class="lranm-meetups">' . $html . '</ul>';
	}

	private static function row( array $m, int $n ): string {
		$today = Event::today();
		$dates = array_values( array_filter( $m['dates'], static fn( $d ) => $d >= $today ) );
		if ( ! $dates ) {
			return ''; // Zu Ende.
		}
		$place = implode( ', ', array_filter( array( $m['location'], false === mb_stripos( $m['location'], $m['address'] ) ? $m['address'] : '' ) ) );
		$html  = '<li><h3>' . esc_html( $m['title'] ) . '</h3><p class="lranm-rhythm">' . esc_html( implode( ', ', array_filter( array( self::rhythm( $m ), self::time_text( $m ) ) ) ) ) . '</p>';
		if ( '' !== $place ) {
			$html .= '<p>' . esc_html( $place ) . ( $m['point'] ? ' · ' . Map::link( $m['point'], __( 'Karte', 'leiterrunde-anmeldung' ) ) : '' ) . '</p>';
		}
		$who = implode( ' · ', array_filter( array( self::age_text( $m ), '' !== $m['contact'] ? __( 'Fragen an', 'leiterrunde-anmeldung' ) . ' ' . $m['contact'] : '' ) ) );
		if ( '' !== $who ) {
			$html .= '<p>' . esc_html( $who ) . '</p>';
		}
		if ( '' !== $m['description'] ) {
			$html .= '<div class="lranm-meetup-text">' . wpautop( esc_html( $m['description'] ) ) . '</div>';
		}
		if ( $n ) {
			$html .= '<p class="lranm-meetup-dates">' . esc_html__( 'Nächste Termine:', 'leiterrunde-anmeldung' ) . ' ' . implode( ', ', array_map( static fn( $d ) => '<time datetime="' . esc_attr( $d ) . '">' . esc_html( str_replace( ' ', "\u{00A0}", Event::short_day( $d ) ) ) . '</time>', array_slice( $dates, 0, $n ) ) ) . '</p>';
		}
		// Eine Pause, die bald kommt, sonst wundern sich Familien über die Lücke.
		$soon = gmdate( 'Y-m-d', strtotime( $today . ' +42 days' ) );
		foreach ( $m['breaks'] as $b ) {
			if ( $b['to'] >= $today && $b['from'] <= $soon ) {
				$days  = $b['from'] === $b['to'] ? Event::short_day( $b['from'] ) : Event::short_day( $b['from'] ) . ' bis ' . Event::short_day( $b['to'] );
				$html .= '<p class="lranm-meetup-break">' . esc_html( __( 'Fällt aus:', 'leiterrunde-anmeldung' ) . ' ' . $days . ( '' !== $b['note'] ? ' (' . $b['note'] . ')' : '' ) ) . '</p>';
			}
		}
		return $html . '</li>';
	}

	/** Abschnitt in der Übersicht aller Veranstaltungen. */
	public static function section(): string {
		$html = self::rows( 3 );
		return '' === $html ? '' : '<section class="lranm-meetups-section"><h2>' . esc_html__( 'Regelmäßige Treffs', 'leiterrunde-anmeldung' ) . '</h2>' . $html . '</section>';
	}
}
