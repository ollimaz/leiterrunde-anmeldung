<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Karte mit Leaflet und OpenStreetMap: auf der Veranstaltungsseite und als
 * Shortcode [leiterrunde_karte] oder Block, zum Beispiel für die Startseite.
 *
 * Die Bilder der Karte kommen vom Server von OpenStreetMap, der dabei die
 * IP-Adresse der Besucher erfährt. Deshalb lädt sie erst nach einem Klick;
 * Orte und Links stehen vorher schon da.
 */
final class Map {

	const SHORTCODE = 'leiterrunde_karte';

	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		wp_register_script( 'lranm-map', LRANM_URL . 'assets/map.js', array(), LRANM_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		register_block_type(
			'leiterrunde-anmeldung/karte',
			array(
				'api_version'     => 3,
				'title'           => __( 'Veranstaltungen (Karte)', 'leiterrunde-anmeldung' ),
				'category'        => 'widgets',
				'icon'            => 'location-alt',
				'attributes'      => array(
					'past' => array( 'type' => 'boolean', 'default' => false ),
					'tag'  => array( 'type' => 'string', 'default' => '' ),
				),
				'supports'        => array( 'align' => array( 'wide', 'full' ) ),
				'editor_script'   => 'lranm-block',
				'render_callback' => static function ( $a ) {
					$html = self::shortcode( array( 'vergangene' => $a['past'] ? 'ja' : 'nein', 'schlagwort' => $a['tag'] ) );
					return '' === $html ? '' : '<div class="' . esc_attr( empty( $a['align'] ) ? '' : 'align' . $a['align'] ) . '">' . $html . '</div>';
				},
			)
		);
	}

	/** Ort mit Punkt auf der Karte oder null. */
	private static function point( array $event ): ?array {
		$place = Event::options( $event )['place'];
		return $place && null !== $place['lat'] ? $place : null;
	}

	/** Adresse, wenn sie nicht schon im Ort steht. */
	public static function address( array $event ): string {
		$address = Event::options( $event )['place']['address'] ?? '';
		return '' !== $address && false === mb_stripos( $event['location'], $address ) ? $address : '';
	}

	/** Für die Seite einer Veranstaltung. */
	public static function event( array $event ): string {
		$point = self::point( $event );
		if ( ! $point ) {
			return '';
		}
		$name = '' !== $event['location'] ? $event['location'] : $event['title'];
		return '<section class="lranm-place"><h2>' . esc_html__( 'So findet ihr hin', 'leiterrunde-anmeldung' ) . '</h2>'
			. self::box( array( array( 'lat' => $point['lat'], 'lon' => $point['lon'], 'name' => $name, 'text' => self::address( $event ), 'events' => array() ) ) )
			. '<p class="lranm-place-link">' . self::link( $point, __( 'In OpenStreetMap öffnen', 'leiterrunde-anmeldung' ) ) . '</p></section>';
	}

	/** Attribute: vergangene="ja" zeigt auch, wo schon etwas war, schlagwort="minis" (oder tag) wählt aus. Ohne Ort auf der Karte bleibt es leer. */
	public static function shortcode( $atts = array() ): string {
		$atts = shortcode_atts( array( 'vergangene' => 'nein', 'schlagwort' => '', 'tag' => '' ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		$past = in_array( strtolower( (string) $atts['vergangene'] ), array( 'ja', '1', 'true', 'yes' ), true );
		Live::visit();
		list( $next, $old ) = EventList::split( Event::tags( $atts['schlagwort'] . ',' . $atts['tag'] ) );
		$places = array();
		foreach ( $past ? array_merge( $next, $old ) : $next as $e ) {
			$point = self::point( $e );
			if ( ! $point ) {
				continue;
			}
			$key = $point['lat'] . ',' . $point['lon'];
			$places[ $key ] ??= array( 'lat' => $point['lat'], 'lon' => $point['lon'], 'name' => $e['location'], 'text' => self::address( $e ), 'events' => array() );
			$places[ $key ]['events'][] = array( 'title' => $e['title'], 'url' => Page::url( $e ), 'date' => Event::long_label( $e ) );
		}
		if ( ! $places ) {
			return '';
		}
		wp_enqueue_style( 'lranm-events' );
		wp_enqueue_script( 'lranm-theme' );
		$html = '';
		foreach ( $places as $p ) {
			$html .= '<li><strong>' . esc_html( $p['name'] ) . '</strong><ul>';
			foreach ( $p['events'] as $e ) {
				$html .= '<li>' . ( '' !== $e['url'] ? '<a href="' . esc_url( $e['url'] ) . '">' . esc_html( $e['title'] ) . '</a>' : esc_html( $e['title'] ) ) . ' <span>' . esc_html( $e['date'] ) . '</span></li>';
			}
			$html .= '</ul></li>';
		}
		return '<div class="lranm-event lranm-places">' . self::box( array_values( $places ) ) . '<ul class="lranm-places-list">' . $html . '</ul></div>';
	}

	private static function link( array $p, string $text ): string {
		$at = $p['lat'] . '/' . $p['lon'];
		return '<a href="' . esc_url( 'https://www.openstreetmap.org/?mlat=' . $p['lat'] . '&mlon=' . $p['lon'] . '#map=16/' . $at ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '</a>';
	}

	private static function box( array $places ): string {
		wp_enqueue_script( 'lranm-map' );
		$leaflet = LRANM_URL . 'assets/leaflet/leaflet.';
		return '<div class="lranm-map" data-lranm-places="' . esc_attr( wp_json_encode( $places ) ) . '" data-lranm-js="' . esc_url( $leaflet . 'js?ver=' . LRANM_VERSION ) . '" data-lranm-css="' . esc_url( $leaflet . 'css?ver=' . LRANM_VERSION ) . '" data-lranm-error="' . esc_attr__( 'Die Karte lässt sich gerade nicht laden.', 'leiterrunde-anmeldung' ) . '">'
			. '<div class="lranm-map-ask"><button type="button" hidden>' . esc_html__( 'Karte anzeigen', 'leiterrunde-anmeldung' ) . '</button><p>'
			/* translators: %s: Link „OpenStreetMap“ zur Datenschutzerklärung */
			. sprintf( esc_html__( 'Die Karte kommt von %s. Erst beim Anzeigen erfährt der Dienst eure IP-Adresse.', 'leiterrunde-anmeldung' ), '<a href="https://osmfoundation.org/wiki/Privacy_Policy" target="_blank" rel="noopener">OpenStreetMap</a>' ) . '</p></div></div>';
	}
}
