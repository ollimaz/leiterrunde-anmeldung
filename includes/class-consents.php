<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Einverständnis vor dem Abschicken: Teilnahmebedingungen, Datenschutzhinweise,
 * Gesundheitsangaben und Fotos. Texte und Fassung kommen aus Nextcloud, damit
 * dort nachweisbar ist, welchem Text eine Familie zugestimmt hat.
 */
final class Consents {

	/** Frage nach Fotos für ältere Plugins, siehe Event::from_push(). */
	const OLD_FIELD = 'photo_consent';

	/** @throws \InvalidArgumentException Bei ungültigen Daten. */
	public static function parse( $v ): ?array {
		if ( null === $v ) {
			return null; // Nextcloud-App vor 0.0.48.
		}
		$photos  = is_array( $v ) ? ( $v['photos'] ?? null ) : null;
		$health  = is_array( $v ) ? ( $v['health'] ?? null ) : null;
		$options = is_array( $photos ) ? ( $photos['options'] ?? null ) : null;
		$keys    = is_array( $health ) ? ( $health['fields'] ?? array() ) : null;
		if ( ! is_string( $v['version'] ?? null ) || ! preg_match( '/^[0-9a-f]{32}$/D', $v['version'] )
			|| ! is_array( $options ) || ! $options || count( $options ) > 10 || ! is_array( $keys ) || count( $keys ) > Event::MAX_FIELDS ) {
			throw new \InvalidArgumentException( 'consents' );
		}
		$out = array(
			'version' => $v['version'],
			'terms'   => isset( $v['terms'] ) ? self::box( $v['terms'] ) : null,
			// Ab App 0.0.51 kann der Text mitkommen. Er steht nicht in „privacy“, weil ältere Plugins ihn dort falsch zeigen würden.
			'privacy' => array_replace( self::box( $v['privacy'] ?? null ), array( 'text' => self::text( $v['privacy_text'] ?? '', 150000 ) ) ),
			'health'  => self::box( $health ) + array( 'fields' => array() ),
			'photos'  => array( 'label' => self::text( $photos['label'] ?? null, 500 ), 'hint' => self::text( $photos['hint'] ?? '', 4000 ), 'options' => array() ),
		);
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9_]{1,64}$/D', $key ) ) {
				throw new \InvalidArgumentException( 'consents' );
			}
			$out['health']['fields'][] = $key;
		}
		foreach ( $options as $o ) {
			if ( ! is_array( $o ) || ! is_string( $o['id'] ?? null ) || ! preg_match( '/^[a-z]{1,16}$/D', $o['id'] ) ) {
				throw new \InvalidArgumentException( 'consents' );
			}
			$out['photos']['options'][] = array( 'id' => $o['id'], 'label' => self::text( $o['label'] ?? null, 200 ) );
		}
		return $out;
	}

	private static function box( $v ): array {
		$url = is_array( $v ) ? ( $v['url'] ?? '' ) : null;
		if ( ! is_string( $url ) || strlen( $url ) > 2000 || ( '' !== $url && ! preg_match( '#^https?://[^\s<>"]+$#iD', $url ) ) ) {
			throw new \InvalidArgumentException( 'consents' );
		}
		return array( 'label' => self::text( $v['label'] ?? null, 2000 ), 'url' => $url, 'text' => self::text( $v['text'] ?? '', 150000 ) );
	}

	private static function text( $v, int $max ): string {
		if ( ! is_string( $v ) || strlen( $v ) > $max || ! mb_check_encoding( $v, 'UTF-8' ) ) {
			throw new \InvalidArgumentException( 'consents' );
		}
		return trim( (string) preg_replace( '/[^\P{Cc}\n\t]/u', '', $v ) );
	}

	/** Hat jemand eine Frage zur Gesundheit beantwortet? */
	private static function has_health( array $c, array $person ): bool {
		return (bool) array_filter( array_intersect_key( $person['data'], array_flip( $c['health']['fields'] ) ), static fn( $a ) => '' !== $a );
	}

	/** Die Häkchen, die alle für diese Anmeldung setzen müssen. @return array<string, array{label:string,url:string,text:string}> */
	public static function boxes( array $c, array $persons ): array {
		$out = array();
		if ( $c['terms'] ) {
			$out['terms'] = $c['terms'];
		}
		if ( array_filter( $persons, static fn( $p ) => self::has_health( $c, $p ) ) ) {
			$out['health'] = $c['health'];
		}
		// Datenschutz steht immer am Schluss. Ohne Text und Seite entfällt der Satz, der auf sie verweist.
		$c['privacy']['url'] = '' === $c['privacy']['text'] ? self::privacy_url( $c ) : '';
		if ( '' === $c['privacy']['url'] . $c['privacy']['text'] ) {
			$c['privacy']['label'] = trim( (string) preg_replace( '/[^.!?]*\[[^\[\]]+\][^.!?]*[.!?]?/u', '', $c['privacy']['label'] ) );
		}
		if ( '' !== $c['privacy']['label'] ) { // Leer bei Apps vor 0.0.49: Dort gibt es nur den Verweis.
			$out['privacy'] = $c['privacy'];
		}
		return $out;
	}

	/** Adresse aus Nextcloud, sonst die Seite mit dem Text aus Nextcloud, sonst die Datenschutzseite von WordPress. */
	private static function privacy_url( array $c ): string {
		$url = $c['privacy']['url'];
		if ( '' === $url && '' !== $c['privacy']['text'] ) {
			$url = Terms::url( Terms::PRIVACY );
		}
		return '' !== $url ? $url : (string) get_privacy_policy_url();
	}

	/** Was die Familie gelesen hat, für die erste E-Mail. @return array{terms_text:string,terms_url:string,privacy_url:string} */
	public static function documents( array $c ): array {
		return array(
			'terms_text'  => $c['terms']['text'] ?? '',
			'terms_url'   => $c['terms']['url'] ?? '',
			'privacy_url' => self::privacy_url( $c ),
		);
	}

	/** Prüft die Antworten. @return array{0: array<int, array>, 1: array<string, string>} je Person für Nextcloud, Fehler */
	public static function check( array $c, array $persons, array $in ): array {
		$boxes  = self::boxes( $c, $persons );
		$errors = array();
		$common = array( 'version' => $c['version'], 'at' => time() );
		foreach ( $boxes as $key => $box ) {
			if ( ! in_array( $in[ 'agree_' . $key ] ?? null, array( true, 1, '1', 'on' ), true ) ) {
				$errors[ 'agree_' . $key ] = __( 'Bitte setze dieses Häkchen, damit wir die Anmeldung annehmen können.', 'leiterrunde-anmeldung' );
			}
			$common[ $key ] = true;
		}
		if ( '' !== ( $boxes['privacy']['url'] ?? '' ) ) {
			$common['privacy_url'] = $boxes['privacy']['url'];
		}
		$out = array();
		foreach ( $persons as $i => $p ) {
			$answer = $in[ 'photos_' . $i ] ?? null;
			if ( ! in_array( $answer, array_column( $c['photos']['options'], 'id' ), true ) ) {
				$errors = array( 'photos_' . $i => __( 'Bitte wähle eine Antwort.', 'leiterrunde-anmeldung' ) ) + $errors;
				continue;
			}
			$out[ $i ] = array( 'photos' => $answer ) + $common;
			if ( ! self::has_health( $c, $p ) ) {
				unset( $out[ $i ]['health'] );
			}
		}
		return array( $out, $errors );
	}
}
