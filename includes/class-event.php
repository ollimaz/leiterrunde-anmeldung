<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Prüfung eingehender Event-Pushes und Regeln zur Anzeige. */
final class Event {

	const FIELD_TYPES = array( 'text', 'textarea', 'email', 'tel', 'number', 'date', 'select', 'checkbox' );
	const MAX_FIELDS  = 50;

	/** Wo die Veranstaltung steht: überall, nur in Listen mit passendem Schlagwort oder nirgends. */
	const WEB_LIST = 'list';
	const WEB_TAG  = 'tag';
	const WEB_OFF  = 'off';

	/**
	 * Push in eine Tabellenzeile übersetzen.
	 *
	 * @throws \InvalidArgumentException Bei ungültigen Daten (nur Feldname, keine Werte).
	 */
	public static function from_push( array $p ): array {
		if ( ! is_int( $p['id'] ?? null ) || $p['id'] < 1 ) {
			throw new \InvalidArgumentException( 'id' );
		}
		$title = self::str( $p, 'title', 255 );
		if ( '' === $title ) {
			throw new \InvalidArgumentException( 'title' );
		}
		foreach ( array( 'fee', 'capacity' ) as $k ) {
			if ( isset( $p[ $k ] ) && ( ! is_numeric( $p[ $k ] ) || $p[ $k ] < 0 || $p[ $k ] > 1000000 ) ) {
				throw new \InvalidArgumentException( $k );
			}
		}
		$description = $p['description'] ?? '';
		if ( ! is_string( $description ) || strlen( $description ) > 65536 ) {
			throw new \InvalidArgumentException( 'description' );
		}
		$options = self::parse_options( $p );
		$fields  = self::fields( $p['reg_fields'] ?? array() );
		if ( $options['consents'] ) {
			// Dieses Feld ist nur für Plugins vor 3.18.0 da, die sonst nicht nach Fotos fragen würden.
			$fields = array_values( array_filter( $fields, static fn( $f ) => Consents::OLD_FIELD !== $f['key'] ) );
		}
		return array(
			'nc_id'        => $p['id'],
			'title'        => $title,
			'description'  => sanitize_textarea_field( $description ),
			'start_date'   => self::date( $p, 'start_date' ),
			'end_date'     => self::date( $p, 'end_date' ),
			'location'     => self::str( $p, 'location', 255 ),
			'fee'          => isset( $p['fee'] ) ? number_format( (float) $p['fee'], 2, '.', '' ) : null,
			'capacity'     => isset( $p['capacity'] ) ? (int) $p['capacity'] : null,
			'reg_deadline' => self::date( $p, 'reg_deadline' ),
			'reg_fields'   => wp_json_encode( $fields ),
			'event_type'   => self::str( $p, 'event_type', 100 ),
			'audience'     => in_array( $p['audience'] ?? null, array( 'kids', 'youth', 'both' ), true ) ? $p['audience'] : '',
			'presale'      => wp_json_encode( self::presale( $p['presale'] ?? null ) ),
			'options'      => wp_json_encode( $options ),
			// Ohne „website“ (ältere Nextcloud-App) gilt: Alles außer „published“ wird nicht
			// angezeigt. Mit „website“ ist der Status nur für ältere Plugins gedacht.
			'status'       => isset( $p['status'] ) && ! isset( $p['website'] ) ? ( 'published' === $p['status'] ? 'published' : 'draft' ) : 'published',
		);
	}

	private static function str( array $p, string $key, int $max ): string {
		$v = $p[ $key ] ?? '';
		if ( ! is_string( $v ) ) {
			throw new \InvalidArgumentException( $key ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		$v = sanitize_text_field( $v );
		if ( mb_strlen( $v ) > $max ) {
			throw new \InvalidArgumentException( $key ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return $v;
	}

	private static function date( array $p, string $key ): string {
		$v = $p[ $key ] ?? '';
		if ( '' !== $v && ! Input::is_date( $v ) ) {
			throw new \InvalidArgumentException( $key ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return $v;
	}

	/** Werte unverändert übernehmen, aber Typen erzwingen. */
	private static function presale( $v ): array {
		if ( null === $v ) {
			return array( 'enabled' => false, 'until' => null, 'verification_valid_days' => null );
		}
		if ( ! is_array( $v ) || ! is_bool( $v['enabled'] ?? null ) ) {
			throw new \InvalidArgumentException( 'presale' );
		}
		$until = $v['until'] ?? null;
		$days  = $v['verification_valid_days'] ?? null;
		if ( ( null !== $until && '' !== $until && ! Input::is_date( $until ) ) || ( null !== $days && ! is_int( $days ) ) ) {
			throw new \InvalidArgumentException( 'presale' );
		}
		return array( 'enabled' => $v['enabled'], 'until' => $until, 'verification_valid_days' => $days );
	}

	/** Anmeldestart, Pause, Ticketarten, Mitgliederprüfung und Alter. Fehlen bei älteren Nextcloud-Apps. */
	private static function parse_options( array $p ): array {
		$out = array( 'starts_at' => null, 'paused' => false, 'tickets' => array(), 'own_list' => false, 'groups' => array(), 'age_min' => null, 'age_max' => null, 'manual' => false, 'mail' => null, 'bank' => null, 'enabled' => true, 'web' => self::WEB_LIST, 'tags' => array(), 'consents' => null, 'team' => array( 'leaders' => array(), 'others' => array() ), 'place' => null );
		$reg = $p['registration'] ?? array();
		$at  = is_array( $reg ) ? ( $reg['starts_at'] ?? null ) : false;
		if ( ( null !== $at && ( ! is_int( $at ) || $at < 0 ) ) || ! is_bool( $reg['paused'] ?? false ) || ! is_bool( $reg['enabled'] ?? true )
			|| ! in_array( $reg['confirmation'] ?? 'auto', array( 'auto', 'manual' ), true ) ) {
			throw new \InvalidArgumentException( 'registration' );
		}
		$out['starts_at'] = $at;
		$out['paused']    = $reg['paused'] ?? false;
		$out['enabled']   = $reg['enabled'] ?? true;
		$out['manual']    = 'manual' === ( $reg['confirmation'] ?? 'auto' );

		$tickets = $p['tickets'] ?? array();
		if ( ! is_array( $tickets ) || count( $tickets ) > 12 ) {
			throw new \InvalidArgumentException( 'tickets' );
		}
		foreach ( $tickets as $t ) {
			$price = is_array( $t ) ? ( $t['price'] ?? null ) : null;
			$id    = is_array( $t ) ? ( $t['id'] ?? null ) : null;
			$label = is_array( $t ) ? ( $t['label'] ?? '' ) : null;
			if ( ! is_string( $id ) || ! preg_match( '/^[a-z0-9]{1,32}$/D', $id ) || Ticket::REGULAR === $id || ! is_string( $label ) || mb_strlen( $label ) > 100
				|| ( ! is_int( $price ) && ! is_float( $price ) ) || $price < 0 || $price > 1000000 ) {
				throw new \InvalidArgumentException( 'tickets' );
			}
			$out['tickets'][] = array( 'id' => $id, 'label' => sanitize_text_field( $label ), 'price' => number_format( (float) $price, 2, '.', '' ) );
		}

		$m      = $p['membership'] ?? array();
		$groups = is_array( $m ) ? ( $m['groups'] ?? array() ) : null;
		if ( ! is_array( $groups ) || count( $groups ) > 50 || ! is_bool( $m['own_list'] ?? false ) ) {
			throw new \InvalidArgumentException( 'membership' );
		}
		foreach ( $groups as $g ) {
			// Unverändert übernehmen: Nextcloud vergleicht den Namen genau.
			if ( ! is_string( $g ) || '' === $g || mb_strlen( $g ) > 200 || ! mb_check_encoding( $g, 'UTF-8' ) ) {
				throw new \InvalidArgumentException( 'membership' );
			}
			$out['groups'][] = $g;
		}
		$out['own_list'] = $m['own_list'] ?? false;

		$age = $p['age'] ?? array();
		foreach ( array( 'min', 'max' ) as $k ) {
			$v = is_array( $age ) ? ( $age[ $k ] ?? null ) : false;
			if ( null !== $v && ( ! is_int( $v ) || $v < 0 || $v > 120 ) ) {
				throw new \InvalidArgumentException( 'age' );
			}
			$out[ 'age_' . $k ] = $v;
		}
		$out['mail'] = self::mail( $p['confirmation_mail'] ?? null );
		$out['bank'] = self::bank( $p['bank_account'] ?? null );
		$out['consents'] = Consents::parse( $p['consents'] ?? null );

		$web  = $p['website'] ?? array();
		$show = is_array( $web ) ? ( $web['visibility'] ?? self::WEB_LIST ) : null;
		$tags = is_array( $web ) ? ( $web['tags'] ?? array() ) : null;
		if ( ! in_array( $show, array( self::WEB_LIST, self::WEB_TAG, self::WEB_OFF ), true ) || ! is_array( $tags ) || count( $tags ) > 20
			|| array_filter( $tags, static fn( $t ) => ! is_string( $t ) || mb_strlen( $t ) > 100 || ! mb_check_encoding( $t, 'UTF-8' ) ) ) {
			throw new \InvalidArgumentException( 'website' );
		}
		$out['web']  = $show;
		$out['tags'] = self::tags( implode( ',', $tags ) );
		$out['team'] = self::team( $p['team'] ?? null );
		$out['place'] = self::place( $p['place'] ?? null );
		return $out;
	}

	/** Schlagwörter aus „Minis, Zeltlager“. Groß- und Kleinschreibung ist egal. @return string[] */
	public static function tags( string $list ): array {
		$tags = array_map( static fn( $t ) => trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', mb_strtolower( $t ) ) ), explode( ',', $list ) );
		return array_values( array_unique( array_filter( $tags, static fn( $t ) => '' !== $t ) ) );
	}

	/** Namen für die Veranstaltungsseite. Alles andere über das Team, auch die Rolle, bleibt in Nextcloud. */
	private static function team( $v ): array {
		$out = array( 'leaders' => array(), 'others' => array() );
		if ( null === $v ) {
			return $out; // App vor 0.0.56.
		}
		foreach ( array_keys( $out ) as $k ) {
			$names = is_array( $v ) ? ( $v[ $k ] ?? array() ) : null;
			if ( ! is_array( $names ) || count( $names ) > 200 ) {
				throw new \InvalidArgumentException( 'team' );
			}
			foreach ( $names as $name ) {
				if ( ! is_string( $name ) || mb_strlen( $name ) > 300 || ! mb_check_encoding( $name, 'UTF-8' ) ) {
					throw new \InvalidArgumentException( 'team' );
				}
				$out[ $k ][] = sanitize_text_field( $name );
			}
			$out[ $k ] = array_values( array_filter( $out[ $k ], static fn( $n ) => '' !== $n ) );
		}
		return $out;
	}

	/** Adresse und Punkt auf der Karte. Die Notizen des Teams zum Ort bleiben in Nextcloud. */
	private static function place( $v ): ?array {
		if ( null === $v ) {
			return null; // App vor 0.0.57 oder kein gespeicherter Ort.
		}
		$address = is_array( $v ) ? ( $v['address'] ?? '' ) : null;
		$lat     = is_array( $v ) ? ( $v['lat'] ?? null ) : null;
		$lon     = is_array( $v ) ? ( $v['lon'] ?? null ) : null;
		$number  = static fn( $n, $max ) => ( is_int( $n ) || is_float( $n ) ) && abs( $n ) <= $max;
		if ( ! is_string( $address ) || mb_strlen( $address ) > 255 || ! mb_check_encoding( $address, 'UTF-8' )
			|| ( ( null !== $lat || null !== $lon ) && ( ! $number( $lat, 90 ) || ! $number( $lon, 180 ) ) ) ) {
			throw new \InvalidArgumentException( 'place' );
		}
		return array( 'address' => sanitize_text_field( $address ), 'lat' => null === $lat ? null : (float) $lat, 'lon' => null === $lon ? null : (float) $lon );
	}

	/** Bankkonto dieser Veranstaltung, in Nextcloud ausgewählt. */
	private static function bank( $v ): ?array {
		if ( null === $v ) {
			return null;
		}
		$out = array();
		foreach ( array( 'holder', 'iban', 'bic', 'bank' ) as $k ) {
			$text = is_array( $v ) ? ( $v[ $k ] ?? '' ) : null;
			if ( ! is_string( $text ) || mb_strlen( $text ) > 200 || ! mb_check_encoding( $text, 'UTF-8' ) ) {
				throw new \InvalidArgumentException( 'bank_account' );
			}
			$out[ $k ] = trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', $text ) );
		}
		$out['iban'] = str_replace( ' ', '', $out['iban'] );
		if ( ! preg_match( '/^[A-Z]{2}[0-9]{2}[A-Z0-9]{10,30}$/D', $out['iban'] ) ) {
			throw new \InvalidArgumentException( 'bank_account' );
		}
		return $out;
	}

	/** Eigene Anmeldebestätigung des Teams. Reiner Text, Links und Zeichen wie < bleiben erhalten. */
	private static function mail( $v ): ?array {
		if ( null === $v ) {
			return null;
		}
		$out = array();
		foreach ( array( 'subject' => 1000, 'body' => 200000 ) as $k => $max ) {
			$text = is_array( $v ) ? ( $v[ $k ] ?? null ) : null;
			if ( ! is_string( $text ) || strlen( $text ) > $max || ! mb_check_encoding( $text, 'UTF-8' ) || '' === trim( $text ) ) {
				throw new \InvalidArgumentException( 'confirmation_mail' );
			}
			$out[ $k ] = 'subject' === $k ? trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', $text ) ) : trim( (string) preg_replace( '/[^\P{Cc}\n\t]/u', '', $text ) );
		}
		return $out;
	}

	/** reg_fields ist nicht vertrauenswürdig: harte Grenzen, sonst Ablehnung. */
	private static function fields( $v ): array {
		if ( ! is_array( $v ) || count( $v ) > self::MAX_FIELDS ) {
			throw new \InvalidArgumentException( 'reg_fields' );
		}
		$out = array();
		foreach ( $v as $f ) {
			$key   = is_array( $f ) ? ( $f['key'] ?? null ) : null;
			$label = is_array( $f ) ? ( $f['label'] ?? null ) : null;
			$type  = is_array( $f ) ? ( $f['type'] ?? null ) : null;
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9_]{1,64}$/D', $key ) || isset( $out[ $key ] )
				|| ! is_string( $label ) || '' === trim( $label ) || mb_strlen( $label ) > 300
				|| ! in_array( $type, self::FIELD_TYPES, true ) ) {
				throw new \InvalidArgumentException( 'reg_fields' );
			}
			$field = array(
				'key'      => $key,
				'label'    => sanitize_text_field( $label ),
				'type'     => $type,
				'required' => ! empty( $f['required'] ),
			);
			if ( 'select' === $type ) {
				$options = $f['options'] ?? null;
				if ( ! is_array( $options ) || ! $options || count( $options ) > 100 ) {
					throw new \InvalidArgumentException( 'reg_fields' );
				}
				foreach ( $options as $o ) {
					if ( ! is_scalar( $o ) || mb_strlen( (string) $o ) > 200 ) {
						throw new \InvalidArgumentException( 'reg_fields' );
					}
					$field['options'][] = sanitize_text_field( (string) $o );
				}
			}
			$out[ $key ] = $field;
		}
		return array_values( $out );
	}

	/* -------------------------------------------------------------- Regeln */

	public static function today(): string {
		return wp_date( 'Y-m-d' );
	}

	public static function reg_fields( array $event ): array {
		$f = json_decode( (string) $event['reg_fields'], true );
		return is_array( $f ) ? $f : array();
	}

	/** Einverständnis vor dem Abschicken, null bei Nextcloud-Apps vor 0.0.48. */
	public static function consents( array $event ): ?array {
		return self::options( $event )['consents'];
	}

	/** Nur veröffentlichte, nicht ausgeblendete Events mit vollständigen Daten. Die Seite ist dann erreichbar. */
	public static function is_visible( ?array $event ): bool {
		return null !== $event
			&& 'published' === $event['status']
			&& ! (int) $event['hidden']
			&& self::WEB_OFF !== self::options( $event )['web']
			&& '' !== $event['title']
			&& '' !== $event['remote_id']
			&& Input::is_date( $event['start_date'] )
			&& is_array( json_decode( (string) $event['reg_fields'], true ) );
	}

	/** Steht sie in den allgemeinen Listen, der Suche und der Sitemap? */
	public static function is_listed( ?array $event ): bool {
		return self::is_visible( $event ) && self::WEB_LIST === self::options( $event )['web'];
	}

	/** Trägt sie eines dieser Schlagwörter? Gilt auch für Veranstaltungen, die überall stehen. */
	public static function has_tag( ?array $event, array $tags ): bool {
		return self::is_visible( $event ) && array_intersect( self::options( $event )['tags'], $tags );
	}

	/** @return array{starts_at:?int,paused:bool,tickets:array,own_list:bool,groups:string[],age_min:?int,age_max:?int,manual:bool,mail:?array{subject:string,body:string},bank:?array{holder:string,iban:string,bic:string,bank:string},enabled:bool,web:string,tags:string[],consents:?array,team:array{leaders:string[],others:string[]},place:?array{address:string,lat:?float,lon:?float}} */
	public static function options( array $event ): array {
		$o = json_decode( (string) ( $event['options'] ?? '' ), true );
		return ( is_array( $o ) ? $o : array() ) + array( 'starts_at' => null, 'paused' => false, 'tickets' => array(), 'own_list' => false, 'groups' => array(), 'age_min' => null, 'age_max' => null, 'manual' => false, 'mail' => null, 'bank' => null, 'enabled' => true, 'web' => self::WEB_LIST, 'tags' => array(), 'consents' => null, 'team' => array( 'leaders' => array(), 'others' => array() ), 'place' => null );
	}

	/**
	 * hidden | none | closed | paused | soon | open. „none“: ohne Anmeldung über die Website. Der Anmeldeschluss gilt einschließlich.
	 */
	public static function state( ?array $event, ?int $now = null ): string {
		if ( ! self::is_visible( $event ) ) {
			return 'hidden';
		}
		$o = self::options( $event );
		if ( ! $o['enabled'] ) {
			return 'none';
		}
		$now  = $now ?? time();
		$last = '' !== $event['reg_deadline'] ? $event['reg_deadline'] : $event['start_date'];
		if ( wp_date( 'Y-m-d', $now ) > $last ) {
			return 'closed';
		}
		if ( null !== $o['starts_at'] && $now < $o['starts_at'] ) {
			return 'soon';
		}
		return $o['paused'] ? 'paused' : 'open';
	}

	/** „6 bis 12 Jahre“ oder leer, wenn das Alter egal ist. */
	public static function age_label( array $event ): string {
		$o   = self::options( $event );
		$min = $o['age_min'];
		$max = $o['age_max'];
		if ( null === $min && null === $max ) {
			return '';
		}
		if ( null === $max ) {
			/* translators: %d: Mindestalter */
			return sprintf( __( 'ab %d Jahren', 'leiterrunde-anmeldung' ), $min );
		}
		if ( null === $min ) {
			/* translators: %d: Höchstalter */
			return sprintf( __( 'bis %d Jahre', 'leiterrunde-anmeldung' ), $max );
		}
		/* translators: 1: Mindestalter, 2: Höchstalter */
		return $min === $max ? sprintf( __( '%d Jahre', 'leiterrunde-anmeldung' ), $min ) : sprintf( __( '%1$d bis %2$d Jahre', 'leiterrunde-anmeldung' ), $min, $max );
	}

	/** Alter am ersten Tag, wenn es nicht zur Veranstaltung passt, sonst null. Nur ein Hinweis, keine Sperre. */
	public static function age_mismatch( array $event, string $birthdate ): ?int {
		$day = $event['start_date'];
		if ( ! Input::is_date( $birthdate ) || ! Input::is_date( $day ) || $birthdate > $day ) {
			return null;
		}
		$o   = self::options( $event );
		$age = ( new \DateTimeImmutable( $birthdate ) )->diff( new \DateTimeImmutable( $day ) )->y;
		return ( null !== $o['age_min'] && $age < $o['age_min'] ) || ( null !== $o['age_max'] && $age > $o['age_max'] ) ? $age : null;
	}

	/** Käme die nächste Anmeldung auf die Warteliste? Die Entscheidung trifft Nextcloud. */
	public static function has_waitlist( ?array $event ): bool {
		return null !== $event && (int) $event['waitlist'] > 0;
	}

	/** Wie state(), unterscheidet aber die volle Veranstaltung: open | waitlist. */
	public static function view_state( ?array $event ): string {
		$state = self::state( $event );
		return 'open' === $state && self::has_waitlist( $event ) ? 'waitlist' : $state;
	}

	public static function is_open( ?array $event, ?int $now = null ): bool {
		return 'open' === self::state( $event, $now );
	}

	/** Bestätigt das Team jede Anmeldung von Hand? */
	public static function is_manual( array $event ): bool {
		return (bool) self::options( $event )['manual'];
	}

	/** Datum des laufenden Vorverkaufs (einschließlich) oder null. Nur für Texte. */
	public static function presale_until( array $event, ?string $today = null ): ?string {
		$p = json_decode( (string) $event['presale'], true );
		if ( ! is_array( $p ) || true !== ( $p['enabled'] ?? null ) || ! Input::is_date( $p['until'] ?? null ) ) {
			return null;
		}
		return $p['until'] >= ( $today ?? self::today() ) ? $p['until'] : null;
	}

	/** Preis dieser Anmeldung; ältere Einträge ohne Preis kosten den Beitrag des Events. */
	public static function price( array $row, array $event ): float {
		return (float) ( $row['price'] ?? $event['fee'] );
	}

	/** Muss oder darf nach einer Mitgliedschaft gefragt werden? */
	public static function asks_member( array $event ): bool {
		$o = self::options( $event );
		return ( $o['own_list'] || $o['groups'] )
			&& ( null !== self::presale_until( $event ) || isset( Ticket::all( $event )[ Ticket::MEMBER ] ) );
	}

	public static function ends_at( array $event ): ?int {
		$date = '' !== $event['end_date'] ? $event['end_date'] : $event['start_date'];
		if ( '' === $date ) {
			return null;
		}
		return ( new \DateTimeImmutable( $date . ' 23:59:59', wp_timezone() ) )->getTimestamp();
	}

	/** Ab wann Familien vor der Veranstaltung ihre Daten prüfen sollen (9 Uhr), oder null. */
	public static function check_from( array $event, ?int $now = null ): ?int {
		$days = (int) Settings::get( 'mail_check_days' );
		if ( $days < 1 || 'published' !== $event['status'] || ! Input::is_date( $event['start_date'] ) || $event['start_date'] <= wp_date( 'Y-m-d', $now ?? time() ) ) {
			return null;
		}
		$from = ( new \DateTimeImmutable( $event['start_date'] . ' 09:00', wp_timezone() ) )->modify( "-{$days} days" )->getTimestamp();
		return $from <= ( $now ?? time() ) ? $from : null;
	}

	/** Der letzte Tag gehört noch dazu. */
	public static function is_over( array $event ): bool {
		return max( $event['start_date'], $event['end_date'] ) < self::today();
	}

	private static function format( string $format, string $date ): string {
		return self::german_date( $format, ( new \DateTimeImmutable( $date . ' 12:00', wp_timezone() ) )->getTimestamp() );
	}

	/** Wie wp_date(), aber immer deutsch: Auch die übrigen Texte sind es, egal welche Sprache die Website hat. */
	public static function german_date( string $format, int $time ): string {
		$months = array( 1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember' );
		$days   = array( 'Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag' );
		$out    = '';
		foreach ( str_split( $format ) as $c ) {
			$out .= 'F' === $c ? $months[ (int) wp_date( 'n', $time ) ] : ( 'l' === $c ? $days[ (int) wp_date( 'w', $time ) ] : ( ctype_alpha( $c ) ? wp_date( $c, $time ) : $c ) );
		}
		return $out;
	}

	/** „2. Juli“ */
	public static function short_day( string $date ): string {
		return self::format( 'j. F', $date );
	}

	/** „Freitag, 2. Juli 2027“ */
	public static function day_label( string $date ): string {
		return self::format( 'l, j. F Y', $date );
	}

	/**
	 * Tage und Monat getrennt: ['1.–5.', 'Juli 2027'], über Monatsgrenzen
	 * ['28.7.–3.8.', '2027'].
	 */
	public static function date_parts( array $event, bool $year = true ): array {
		$a = $event['start_date'];
		$b = $event['end_date'] > $a ? $event['end_date'] : $a;
		if ( substr( $a, 0, 7 ) === substr( $b, 0, 7 ) ) {
			$days = self::format( 'j.', $a );
			return array( $a === $b ? $days : $days . '–' . self::format( 'j.', $b ), self::format( $year ? 'F Y' : 'F', $a ) );
		}
		if ( substr( $a, 0, 4 ) === substr( $b, 0, 4 ) ) {
			return array( self::format( 'j.n.', $a ) . '–' . self::format( 'j.n.', $b ), $year ? self::format( 'Y', $a ) : '' );
		}
		return array( self::format( 'j.n.', $a ) . '–' . self::format( 'j.n.', $b ), self::format( 'Y', $a ) . '/' . self::format( 'y', $b ) );
	}

	/** „1. bis 5. Juli 2027“ */
	public static function long_label( array $event ): string {
		$a = $event['start_date'];
		$b = $event['end_date'];
		if ( $b <= $a ) {
			return self::day_label( $a );
		}
		$from = substr( $a, 0, 7 ) === substr( $b, 0, 7 ) ? 'j.' : ( substr( $a, 0, 4 ) === substr( $b, 0, 4 ) ? 'j. F' : 'j. F Y' );
		/* translators: 1: erster Tag, 2: letzter Tag */
		return sprintf( __( '%1$s bis %2$s', 'leiterrunde-anmeldung' ), self::format( $from, $a ), self::format( 'j. F Y', $b ) );
	}

	public static function date_label( string $date ): string {
		return Input::is_date( $date ) ? substr( $date, 8, 2 ) . '.' . substr( $date, 5, 2 ) . '.' . substr( $date, 0, 4 ) : '';
	}

	public static function range_label( array $event ): string {
		$from = self::date_label( $event['start_date'] );
		$to   = self::date_label( $event['end_date'] );
		return '' === $to || $to === $from ? $from : $from . ' – ' . $to;
	}
}
