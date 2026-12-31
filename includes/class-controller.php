<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ablauf des Formulars. REST-Endpunkte (mit JavaScript) und normale
 * Formular-Posts (ohne JavaScript) nutzen dieselben Methoden.
 */
final class Controller {

	const MIN_FILL_START    = 2;
	const MIN_FILL_REGISTER = 3;
	const MAX_PERSONS       = 8;
	const FIELDS_PER_PAGE   = 4;

	/** Bildschirme mit Kontaktdaten: Felder und Pflichtfelder. */
	const GUARDIAN_STEPS = array(
		'contact'   => array( 'name', 'email', 'mobile' ),
		'address'   => array( 'street', 'house_number', 'zip', 'city' ),
		'emergency' => array(),
	);

	const MAX_CONTACTS = 5;

	private static function result( bool $ok, string $step, string $message = '', array $errors = array(), int $http = 200, ?Flow $flow = null ): array {
		return compact( 'ok', 'step', 'message', 'errors', 'http', 'flow' );
	}

	private static function generic( string $ref = '' ): string {
		$text = __( 'Das hat leider nicht geklappt. Bitte versuche es später noch einmal oder wende dich an das Team.', 'leiterrunde-anmeldung' );
		/* translators: %s: Referenz */
		return '' === $ref ? $text : $text . ' ' . sprintf( __( 'Referenz: %s', 'leiterrunde-anmeldung' ), $ref );
	}

	private static function limited( string $step, ?Flow $flow = null ): array {
		return self::result( false, $step, __( 'Zu viele Versuche. Bitte warte eine Weile und versuche es dann noch einmal.', 'leiterrunde-anmeldung' ), array(), 429, $flow );
	}

	/** Anfragen von fremden Websites ablehnen. */
	public static function same_origin(): bool {
		$origin = $_SERVER['HTTP_ORIGIN'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' === $origin ) {
			return 'cross-site' !== ( $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '' );
		}
		$allowed = array_map( array( __CLASS__, 'origin_of' ), array( home_url(), site_url() ) );
		return in_array( self::origin_of( $origin ), array_filter( $allowed ), true );
	}

	private static function origin_of( string $url ): ?string {
		$p = wp_parse_url( $url );
		if ( empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return null;
		}
		$scheme = strtolower( $p['scheme'] );
		$port   = $p['port'] ?? ( 'https' === $scheme ? 443 : 80 );
		return $scheme . '://' . strtolower( $p['host'] ) . ':' . $port;
	}

	/** Signierter Render-Zeitpunkt; funktioniert auch auf gecachten Seiten. */
	public static function time_token(): string {
		$t = (string) time();
		return $t . '.' . substr( Crypto::hash( 'fill', $t ), 0, 24 );
	}

	private static function filled_too_fast( $token ): bool {
		$p = is_string( $token ) ? explode( '.', $token ) : array();
		return 2 !== count( $p ) || ! ctype_digit( $p[0] ) || ! hash_equals( substr( Crypto::hash( 'fill', $p[0] ), 0, 24 ), $p[1] )
			|| time() - (int) $p[0] < self::MIN_FILL_START;
	}

	private static function is_bot( array $in ): bool {
		/** Zusätzliche Prüfung (z. B. Turnstile) einhängen: false zurückgeben, um abzulehnen. */
		return ! empty( $in['lranm_hp_url'] ) || ! apply_filters( 'lranm_allow_request', true, $in );
	}

	private static function too_fast( string $step, ?Flow $flow = null ): array {
		return self::result( false, $step, __( 'Das ging sehr schnell. Bitte prüfe deine Angaben und sende sie noch einmal ab.', 'leiterrunde-anmeldung' ), array(), 422, $flow );
	}

	/**
	 * Zufällige Anmelde-ID (12 Zeichen aus 32, also 60 Bit). Bewusst kürzer als
	 * eine UUID: Nextcloud baut daraus den Verwendungszweck, den Familien abtippen.
	 */
	private static function registration_id(): string {
		return 'wp-' . strtolower( Diagnostics::random( 12 ) );
	}

	private static function check_fields( string $step, array $errors, Flow $flow ): array {
		return self::result( false, $step, $errors['form'] ?? __( 'Bitte prüfe die markierten Felder.', 'leiterrunde-anmeldung' ), $errors, 422, $flow );
	}

	/** Meldung, warum gerade keine Anmeldung möglich ist. */
	public static function closed_text( ?array $event ): string {
		switch ( Event::state( $event ) ) {
			case 'none':
				return __( 'Für diese Veranstaltung gibt es keine Anmeldung über die Website.', 'leiterrunde-anmeldung' );
			case 'soon':
				return __( 'Die Anmeldung ist noch nicht geöffnet.', 'leiterrunde-anmeldung' );
			case 'paused':
				return __( 'Die Anmeldung ist gerade pausiert. Bitte schau später noch einmal vorbei.', 'leiterrunde-anmeldung' );
			default:
				return __( 'Die Anmeldung ist geschlossen.', 'leiterrunde-anmeldung' );
		}
	}

	/* ------------------------------------------------ Reihenfolge der Bildschirme */

	/** Zusatzfelder in kleinen Portionen. */
	public static function field_pages( array $event ): array {
		return array_chunk( Event::reg_fields( $event ), self::FIELDS_PER_PAGE );
	}

	/** Bildschirme zur Person $i, dann beim ersten Mal die Kontaktdaten. */
	public static function path( array $event, array $data ): array {
		$i    = (int) $data['at'];
		$path = array();
		$p    = $data['persons'][ $i ];
		if ( Ticket::free_choice( $event ) || ( 'verified' !== $p['member'] && Event::asks_member( $event ) ) ) {
			$path[] = 'person';
		}
		foreach ( array_keys( self::field_pages( $event ) ) as $n ) {
			$path[] = 'fields:' . $n;
		}
		if ( 0 === $i ) {
			// Verifizierte Familien ändern Adresse und Notfallkontakt nur bei Bedarf.
			$path = array_merge( $path, isset( $data['lookup_token'] ) ? ( isset( $data['known_contacts'] ) ? array( 'contact', 'emergency' ) : array( 'contact' ) ) : array_keys( self::GUARDIAN_STEPS ) );
		}
		return $path;
	}

	private static function go( Flow $flow, string $step ): array {
		$flow->data['step'] = $step;
		$flow->save();
		return self::result( true, $step, '', array(), 200, $flow );
	}

	/** Weiter zum nächsten Bildschirm. Wer die Übersicht schon kennt, kommt direkt dorthin zurück. */
	private static function advance( Flow $flow, array $event ): array {
		$path = self::path( $event, $flow->data );
		$step = $flow->data['step'];
		$next = $path[ (int) array_search( $step, $path, true ) + 1 ] ?? 'summary';
		if ( ! empty( $flow->data['reviewed'] ) && ( isset( self::GUARDIAN_STEPS[ $next ] ) || isset( self::GUARDIAN_STEPS[ $step ] ) ) ) {
			$next = 'summary';
		}
		return self::enter( $flow, $next );
	}

	private static function enter( Flow $flow, string $step ): array {
		if ( 'summary' === $step ) {
			$flow->data['persons'][ $flow->data['at'] ]['ok'] = true;
			$flow->data['reviewed']                           = true;
		}
		return self::go( $flow, $step );
	}

	private static function first_step( Flow $flow, array $event ): array {
		return self::enter( $flow, self::path( $event, $flow->data )[0] ?? 'summary' );
	}

	private static function person_row( array $child ): array {
		return array( 'child' => $child, 'reg_id' => self::registration_id(), 'member' => 'no', 'number' => '', 'group' => '', 'choice' => '', 'data' => array(), 'ok' => false );
	}

	/** Laufenden Vorgang laden, der auf einem der genannten Bildschirme steht. */
	private static function at( string ...$steps ): ?Flow {
		$flow = Flow::load();
		return $flow && in_array( explode( ':', $flow->data['step'] )[0], $steps, true ) ? $flow : null;
	}

	/** „Jetzt anmelden“ auf der Startansicht. */
	public static function begin( array $in ): array {
		$event = is_string( $in['event'] ?? null ) ? Db::event( $in['event'] ) : null;
		if ( ! Event::is_open( $event ) ) {
			return self::result( false, 'intro', self::closed_text( $event ), array(), 409 );
		}
		return self::result( true, 'start' ) + array( 'event' => $event );
	}

	/* ------------------------------------------------------ Schritt A: Suche */

	public static function lookup( array $in ): array {
		$event = is_string( $in['event'] ?? null ) ? Db::event( $in['event'] ) : null;
		if ( ! Event::is_open( $event ) ) {
			return self::result( false, 'start', self::closed_text( $event ), array(), 409 );
		}
		if ( self::is_bot( $in ) ) {
			return self::result( false, 'start', self::generic(), array(), 400 );
		}
		list( $child, $errors ) = Input::child( $in );
		if ( $errors ) {
			return self::result( false, 'start', __( 'Bitte prüfe die markierten Felder.', 'leiterrunde-anmeldung' ), $errors, 422 );
		}
		if ( self::filled_too_fast( $in['lranm_t'] ?? null ) ) {
			return self::too_fast( 'start' );
		}
		$ip = ClientIp::bucket();
		$kid = 'lookup-child|' . mb_strtolower( implode( '|', $child ) );
		// Großzügig je Anschluss, denn im Mobilfunk teilen sich viele Familien eine Adresse.
		// Dafür eng je Kind: Jeder Treffer schickt der Familie eine Code-Mail.
		if ( ! RateLimiter::hit( array( array( "lookup|$ip", 20, 10 * MINUTE_IN_SECONDS ), array( "lookup-day|$ip", 100, DAY_IN_SECONDS ), array( $kid, 6, HOUR_IN_SECONDS ) ) ) ) {
			return self::limited( 'start' );
		}

		// Nicht idempotent: Jeder Treffer löst in Nextcloud eine Code-Mail aus.
		$res = Client::call( array( 'action' => 'family_lookup', 'lookup' => $child ), false );
		if ( ! $res['ok'] ) {
			$no_mail = 503 === $res['code'] && 'verification email could not be sent' === $res['error'];
			if ( $res['transient'] && ! $no_mail ) {
				RateLimiter::undo( "lookup|$ip", "lookup-day|$ip" );
				if ( 'network' !== $res['error'] ) {
					RateLimiter::undo( $kid ); // Nach einem Timeout kann die Code-Mail trotzdem unterwegs sein.
				}
			}
			if ( $no_mail ) {
				return self::result( false, 'start', __( 'Der Bestätigungscode konnte gerade nicht verschickt werden. Bitte versuche es später noch einmal oder wende dich an das Team.', 'leiterrunde-anmeldung' ), array(), 503 );
			}
			return self::result( false, 'start', self::generic( $res['ref'] ), array(), 502 );
		}

		$d    = $res['data'];
		$data = array(
			'event'   => $event['remote_id'],
			'persons' => array( self::person_row( $child ) ),
			'at'      => 0,
			'guardian' => array(),
			'booking' => 'wb-' . strtolower( Diagnostics::random( 24 ) ),
			'step'    => 'start',
			'step_at' => time(),
		);
		if ( 'ambiguous' === ( $d['found'] ?? null ) ) {
			return self::result( true, 'ambiguous' );
		}
		if ( true === ( $d['found'] ?? null ) ) {
			$token = $d['challenge_token'] ?? null;
			if ( ! is_string( $token ) || '' === $token || strlen( $token ) > 4096 ) {
				// Ältere Nextcloud-App ohne Code-Prüfung: niemals als verifiziert behandeln.
				Diagnostics::failure( 'contract', 'family_lookup', 200, 'challenge_missing', $res['ref'] );
				return self::first_step( Flow::start( $data ), $event );
			}
			$mask                      = $d['masked_email'] ?? null;
			$data['step']              = 'code';
			$data['challenge_token']   = $token;
			$data['challenge_expires'] = is_int( $d['expires_at'] ?? null ) ? $d['expires_at'] : time() + 30 * MINUTE_IN_SECONDS;
			// Nur anzeigen, was erkennbar maskiert ist.
			$data['masked_email'] = is_string( $mask ) && strlen( $mask ) < 200 && false !== strpos( $mask, '***' ) ? $mask : '';
			return self::result( true, 'code', '', array(), 200, Flow::start( $data ) );
		}
		if ( false !== ( $d['found'] ?? null ) ) {
			return self::result( false, 'start', self::generic( $res['ref'] ), array(), 502 );
		}
		return self::first_step( Flow::start( $data ), $event );
	}

	/* ------------------------------------------------------- Schritt B: Code */

	private static function expired(): array {
		return self::result( false, 'start', __( 'Die Sitzung ist abgelaufen. Bitte beginne noch einmal.', 'leiterrunde-anmeldung' ), array(), 410 );
	}

	public static function verify( array $in ): array {
		$flow = Flow::load();
		$event = $flow ? Db::event( $flow->data['event'] ) : null;
		if ( ! $flow || ! $event || 'code' !== $flow->data['step'] ) {
			return self::expired();
		}
		if ( ! empty( $in['skip'] ) ) {
			// Kein Zugriff auf das Postfach: weiter ohne Verifizierung.
			unset( $flow->data['challenge_token'], $flow->data['masked_email'] );
			return self::first_step( $flow, $event );
		}
		$code = Input::code( $in['code'] ?? null );
		if ( null === $code ) {
			return self::result( false, 'code', __( 'Bitte prüfe die markierten Felder.', 'leiterrunde-anmeldung' ), array( 'code' => __( 'Der Code besteht aus 8 Buchstaben und Ziffern.', 'leiterrunde-anmeldung' ) ), 422, $flow );
		}
		$token = $flow->data['challenge_token'];
		$ip    = ClientIp::bucket();
		$tries = 'challenge|' . hash( 'sha256', $token );
		if ( ! RateLimiter::hit( array( array( "verify|$ip", 30, 10 * MINUTE_IN_SECONDS ), array( $tries, 5, DAY_IN_SECONDS ) ) ) ) {
			return self::limited( 'code', $flow );
		}
		$res = Client::call(
			array(
				'action' => 'family_verify',
				'verify' => array(
					'challenge_token' => $token,
					'code'            => $code,
					'event_id'        => $flow->data['event'],
				),
			),
			false
		);
		if ( ! $res['ok'] && $res['transient'] ) {
			RateLimiter::undo( "verify|$ip", $tries );
			return self::result( false, 'code', self::generic( $res['ref'] ), array(), 502, $flow );
		}
		$lookup = $res['data']['lookup_token'] ?? null;
		if ( ! $res['ok'] || true !== ( $res['data']['verified'] ?? null ) || ! is_string( $lookup ) || '' === $lookup || strlen( $lookup ) > 4096 ) {
			return self::result( false, 'code', __( 'Der Code ist ungültig oder abgelaufen.', 'leiterrunde-anmeldung' ), array(), 403, $flow );
		}
		unset( $flow->data['challenge_token'], $flow->data['masked_email'] );
		$flow->data['lookup_token']   = $lookup;
		$flow->data['lookup_expires'] = is_int( $res['data']['expires_at'] ?? null ) ? $res['data']['expires_at'] : time() + Flow::TTL;
		$flow->data['presale_access'] = true === ( $res['data']['presale_access'] ?? null );
		$flow->data['sibling']        = true === ( $res['data']['sibling_registered'] ?? null );
		$known = self::known_contacts( $res['data']['emergency_contacts'] ?? null );
		if ( null !== $known ) {
			$flow->data['known_contacts'] = array_column( $known, 'ref' );
			if ( $known ) {
				$flow->data['contacts'] = $known;
			}
		}
		if ( true === ( $res['data']['member'] ?? null ) ) {
			$flow->data['persons'][0]['member'] = 'verified';
		}
		return self::first_step( $flow, $event );
	}

	/**
	 * Gespeicherte Notfallkontakte aus family_verify. Nextcloud schickt nur die
	 * letzten Ziffern; alles, was nach einer ganzen Nummer aussieht, fällt weg.
	 *
	 * @return array<int,array{ref:string,name:string,phone:string}>|null null = die App kann das noch nicht.
	 */
	private static function known_contacts( $list ): ?array {
		if ( ! is_array( $list ) ) {
			return null;
		}
		$out = array();
		foreach ( $list as $c ) {
			$ref = is_array( $c ) ? ( $c['ref'] ?? null ) : null;
			if ( ! is_string( $ref ) || ! preg_match( '/^[0-9a-f]{16,64}$/D', $ref ) ) {
				continue;
			}
			$hint  = $c['masked_phone'] ?? null;
			$out[] = array(
				'ref'   => $ref,
				'name'  => is_string( $c['name'] ?? null ) ? mb_substr( sanitize_text_field( $c['name'] ), 0, 255 ) : '',
				'phone' => is_string( $hint ) && preg_match( '/^\*+\d{0,2}$/D', $hint ) ? $hint : '**',
			);
		}
		return $out;
	}

	/* ------------------------------------------------------- Schritt C: Angaben */

	/** Mitgliedschaft und Ticketart. */
	public static function person( array $in ): array {
		$flow  = self::at( 'person' );
		$event = $flow ? Db::event( $flow->data['event'] ) : null;
		if ( ! $event ) {
			return self::expired();
		}
		$i = $flow->data['at'];
		list( $clean, $errors ) = Input::person( $in, $event );
		if ( $errors ) {
			return self::check_fields( 'person', $errors, $flow );
		}
		if ( 'own' === $clean['member'] ) {
			$ip = ClientIp::bucket();
			$no = 'member-no|' . mb_strtolower( $clean['number'] );
			// Zweites Limit je Nummer: Wer Namen zu einer Nummer durchprobiert, wird auch mit wechselnder IP gebremst.
			if ( ! RateLimiter::hit( array( array( "member|$ip", 20, 10 * MINUTE_IN_SECONDS ), array( "member-day|$ip", 60, DAY_IN_SECONDS ), array( $no, 10, DAY_IN_SECONDS ) ) ) ) {
				return self::limited( 'person', $flow );
			}
			$res = Client::call( array( 'action' => 'member_check', 'member' => array( 'number' => $clean['number'] ) + $flow->data['persons'][ $i ]['child'] ), true );
			if ( ! $res['ok'] ) {
				if ( $res['transient'] ) {
					RateLimiter::undo( "member|$ip", "member-day|$ip", $no );
				}
				return self::result( false, 'person', self::generic( $res['ref'] ), array(), 502, $flow );
			}
			if ( true !== ( $res['data']['valid'] ?? null ) ) {
				return self::check_fields( 'person', array( 'member_number' => __( 'Nummer und Name passen nicht zusammen. Bitte prüfe beides.', 'leiterrunde-anmeldung' ) ), $flow );
			}
		}
		if ( 'verified' === $flow->data['persons'][ $i ]['member'] ) {
			$clean['member'] = 'verified';
		}
		$flow->data['persons'][ $i ] = $clean + $flow->data['persons'][ $i ];
		return self::advance( $flow, $event );
	}

	/** Zusatzfelder des Events. */
	public static function fields( array $in ): array {
		$flow  = self::at( 'fields' );
		$event = $flow ? Db::event( $flow->data['event'] ) : null;
		$page  = $flow ? (int) substr( $flow->data['step'], 7 ) : 0;
		$list  = $event ? ( self::field_pages( $event )[ $page ] ?? null ) : null;
		if ( ! $list ) {
			return self::expired();
		}
		list( $clean, $errors ) = Input::fields( $in, $list );
		$i    = $flow->data['at'];
		$data = $clean + array_diff_key( $flow->data['persons'][ $i ]['data'], array_flip( array_column( $list, 'key' ) ) );
		if ( ! $errors && Input::data_too_long( $data ) ) {
			$errors['form'] = __( 'Die Angaben sind insgesamt zu lang. Bitte kürzen.', 'leiterrunde-anmeldung' );
		}
		if ( $errors ) {
			return self::check_fields( $flow->data['step'], $errors, $flow );
		}
		$flow->data['persons'][ $i ]['data'] = $data;
		return self::advance( $flow, $event );
	}

	/** Kontakt, Adresse, Notfallkontakt. */
	public static function guardian( array $in ): array {
		$flow  = self::at( ...array_keys( self::GUARDIAN_STEPS ) );
		$event = $flow ? Db::event( $flow->data['event'] ) : null;
		if ( ! $event ) {
			return self::expired();
		}
		$step     = $flow->data['step'];
		$known    = isset( $flow->data['lookup_token'] );
		$keys     = self::GUARDIAN_STEPS[ $step ];
		$required = $keys;
		if ( $known && 'contact' === $step ) {
			$keys     = array_merge( ...array_values( self::GUARDIAN_STEPS ) );
			$required = array( 'name', 'email' );
		}
		list( $clean, $errors ) = Input::guardian( $in, $keys, $required );
		$ask  = 'emergency' === $step || ( $known && ! isset( $flow->data['known_contacts'] ) );
		$more = $ask && ! empty( $in['more'] ) && self::can_add_contact( $flow->data );
		$drop = $ask && is_scalar( $in['drop'] ?? null ) && ctype_digit( (string) $in['drop'] ) ? (int) $in['drop'] : -1;
		if ( $ask ) {
			$rows = self::contact_rows( $flow->data );
			if ( isset( $rows[ $drop ] ) ) {
				list( $contacts, $wrong ) = Input::contacts( $in, $rows, false, $drop );
				if ( ! $contacts && ! $wrong ) {
					return self::result( false, $step, __( 'Eine Person brauchen wir für den Notfall. Bitte trage zuerst jemand anderen ein.', 'leiterrunde-anmeldung' ), array(), 422, $flow );
				}
			} else {
				$drop                     = -1;
				list( $contacts, $wrong ) = Input::contacts( $in, $rows, 'emergency' === $step );
			}
			$errors += $wrong;
		}
		if ( $errors ) {
			return self::check_fields( $step, $errors, $flow );
		}
		$old = $flow->data['guardian'];
		if ( ! $ask && isset( $clean['mobile'] ) && isset( $flow->data['contacts'][0] ) && self::own_contact( $old ) === $flow->data['contacts'][0] ) {
			// Selbst als Notfallkontakt übernommen: Änderungen gelten auch dort.
			$flow->data['contacts'][0] = self::own_contact( $clean );
		}
		$flow->data['guardian'] = $clean + $old;
		if ( $ask ) {
			$flow->data['contacts']     = $contacts;
			$flow->data['contact_rows'] = count( $contacts ) + ( $more ? 1 : 0 );
		}
		return $more || $drop >= 0 ? self::go( $flow, $step ) : self::advance( $flow, $event );
	}

	/** Die anmeldende Person als Notfallkontakt. */
	private static function own_contact( array $guardian ): array {
		return array( 'name' => (string) ( $guardian['name'] ?? '' ), 'phone' => (string) ( $guardian['mobile'] ?? '' ) );
	}

	/**
	 * Zeilen des Notfallkontakt-Bildschirms. Bekannte Familien sehen ihre
	 * gespeicherten Kontakte (mit ref, die Nummer verdeckt). Sonst ist die erste
	 * Zeile mit der anmeldenden Person vorbelegt; kennt die App noch keine
	 * verdeckten Kontakte, bleibt sie bei bekannten Familien leer.
	 *
	 * @return array<int,array{name:string,phone:string,ref?:string}>
	 */
	public static function contact_rows( array $data ): array {
		$empty = array( 'name' => '', 'phone' => '' );
		$rows  = $data['contacts'] ?? array( isset( $data['lookup_token'] ) && ! isset( $data['known_contacts'] ) ? $empty : self::own_contact( $data['guardian'] ) );
		return array_pad( $rows, max( 1, (int) ( $data['contact_rows'] ?? 1 ) ), $empty );
	}

	/** Mehrere Kontakte nur, wenn die Nextcloud-App sie auch annimmt. Sonst gingen sie verloren. */
	public static function can_add_contact( array $data ): bool {
		return ( isset( $data['known_contacts'] ) || Settings::nc_can( 'emergency_contacts' ) ) && count( self::contact_rows( $data ) ) < self::MAX_CONTACTS;
	}

	/* ------------------------------------------------------ Schritt D: Übersicht */

	/** Weiteres Geschwisterkind. */
	public static function add( array $in ): array {
		$flow  = self::at( 'summary', 'add' );
		$event = $flow ? Db::event( $flow->data['event'] ) : null;
		if ( ! $event ) {
			return self::expired();
		}
		if ( count( $flow->data['persons'] ) >= self::MAX_PERSONS ) {
			return self::result( false, $flow->data['step'], __( 'Mehr Personen gehen nicht auf einmal. Schick diese Anmeldung ab und beginne danach neu.', 'leiterrunde-anmeldung' ), array(), 422, $flow );
		}
		if ( 'summary' === $flow->data['step'] ) {
			return self::go( $flow, 'add' );
		}
		list( $child, $errors ) = Input::child( $in );
		foreach ( $errors ? array() : $flow->data['persons'] as $p ) {
			if ( mb_strtolower( implode( '|', $p['child'] ) ) === mb_strtolower( implode( '|', $child ) ) ) {
				$errors['child_first_name'] = __( 'Diese Person steht schon auf der Liste.', 'leiterrunde-anmeldung' );
			}
		}
		if ( $errors ) {
			return self::check_fields( 'add', $errors, $flow );
		}
		$flow->data['persons'][] = self::person_row( $child );
		$flow->data['at']        = count( $flow->data['persons'] ) - 1;
		return self::first_step( $flow, $event );
	}

	/** Zurück, Ändern und Entfernen. */
	public static function move( array $in ): array {
		$flow  = Flow::load();
		$event = $flow ? Db::event( $flow->data['event'] ) : null;
		if ( ! $event || empty( $flow->data['persons'] ) || in_array( $flow->data['step'], array( 'code', 'done' ), true ) ) {
			return self::expired();
		}
		$to = is_string( $in['to'] ?? null ) ? $in['to'] : '';
		$n  = is_scalar( $in['n'] ?? null ) ? (int) $in['n'] : -1;
		if ( 'summary' === $flow->data['step'] ) {
			if ( isset( self::GUARDIAN_STEPS[ $to ] ) && in_array( $to, self::path( $event, array( 'at' => 0 ) + $flow->data ), true ) ) {
				$flow->data['at'] = 0;
				return self::go( $flow, $to );
			}
			if ( 'edit' === $to && isset( $flow->data['persons'][ $n ] ) ) {
				$flow->data['at'] = $n;
				return self::first_step( $flow, $event );
			}
			// Die erste Person trägt die Zuordnung zur Familie und bleibt deshalb stehen.
			if ( 'remove' === $to && $n > 0 && isset( $flow->data['persons'][ $n ] ) ) {
				array_splice( $flow->data['persons'], $n, 1 );
				$flow->data['at'] = 0;
			}
			return self::go( $flow, 'summary' );
		}
		if ( 'add' === $flow->data['step'] ) {
			$flow->data['at'] = 0;
			return self::go( $flow, 'summary' );
		}
		$path = self::path( $event, $flow->data );
		$k    = (int) array_search( $flow->data['step'], $path, true );
		if ( $k > 0 && ! ( ! empty( $flow->data['reviewed'] ) && isset( self::GUARDIAN_STEPS[ $flow->data['step'] ] ) ) ) {
			return self::go( $flow, $path[ $k - 1 ] );
		}
		if ( empty( $flow->data['reviewed'] ) ) {
			$child = $flow->data['persons'][0]['child'];
			$flow->destroy();
			return self::result( true, 'start' ) + array( 'event' => $event, 'child' => $child );
		}
		// Halb erfasstes Geschwisterkind: Name noch einmal zeigen.
		$p = $flow->data['persons'][ $flow->data['at'] ];
		if ( ! $p['ok'] ) {
			array_splice( $flow->data['persons'], $flow->data['at'], 1 );
			$flow->data['at'] = 0;
			return self::go( $flow, 'add' ) + array( 'child' => $p['child'] );
		}
		return self::go( $flow, 'summary' );
	}

	/** Übersicht mit Ticket und Preis je Person. */
	public static function tickets( array $event, array $data ): array {
		$out = array();
		$all = Ticket::all( $event );
		foreach ( $data['persons'] as $i => $p ) {
			$id        = Ticket::pick( $event, $p, $i > 0 || ! empty( $data['sibling'] ) );
			$out[ $i ] = array( 'id' => $id ) + $all[ $id ];
		}
		return $out;
	}

	public static function register( array $in ): array {
		$flow = Flow::load();
		if ( ! $flow ) {
			return self::expired();
		}
		if ( 'done' === $flow->data['step'] ) {
			return self::result( true, 'done', '', array(), 200, $flow ); // Doppelt abgeschickt.
		}
		if ( 'summary' !== $flow->data['step'] ) {
			return self::expired();
		}
		$lookup = $flow->data['lookup_token'] ?? null;
		if ( null !== $lookup && $flow->data['lookup_expires'] <= time() ) {
			$flow->destroy();
			return self::expired();
		}
		$event = Db::event( $flow->data['event'] );
		if ( ! Event::is_open( $event ) ) {
			return self::result( false, 'summary', self::closed_text( $event ), array(), 409, $flow );
		}
		if ( self::is_bot( $in ) ) {
			return self::result( false, 'summary', self::generic(), array(), 400, $flow );
		}
		if ( time() - (int) $flow->data['step_at'] < self::MIN_FILL_REGISTER ) {
			return self::too_fast( 'summary', $flow );
		}
		if ( ! RateLimiter::hit( array( array( 'register|' . ClientIp::bucket(), 30, HOUR_IN_SECONDS ) ) ) ) {
			return self::limited( 'summary', $flow );
		}

		$consents = Event::consents( $event );
		if ( $consents && ( $in['consent_version'] ?? null ) !== $consents['version'] ) {
			// Zugestimmt wird nur dem Text, der auf der Seite stand. Der hat sich gerade geändert.
			$flow->data['new_texts'] = true;
			return self::go( $flow, 'summary' );
		}
		list( $answers, $errors ) = $consents ? Consents::check( $consents, $flow->data['persons'], $in ) : array( array(), array() );
		if ( $errors ) {
			return self::check_fields( 'summary', $errors, $flow );
		}

		$persons = $flow->data['persons'];
		$email   = $flow->data['guardian']['email'];
		$booking = $flow->data['booking'];
		$known   = array();
		foreach ( $persons as $i => $p ) {
			$dup = Db::reg_recent_duplicate( Registrar::dedupe_hash( $event['remote_id'], $p['child'], $email ), time() - Registrar::DEDUPE_WINDOW );
			if ( $dup && $dup['reg_id'] !== $p['reg_id'] ) {
				$known[ $i ] = $dup;
			}
		}
		if ( count( $known ) === count( $persons ) ) {
			$names = implode( ', ', array_map( static fn( $p ) => $p['child']['first_name'], $persons ) );
			/* translators: %s: Name */
			return self::result( false, 'summary', sprintf( __( 'Die Anmeldung für %s liegt uns schon vor. Wenn du etwas ändern möchtest, wende dich bitte an das Team.', 'leiterrunde-anmeldung' ), $names ), array(), 409, $flow );
		}

		$ref     = Diagnostics::reference();
		$tickets = self::tickets( $event, $flow->data );
		$consent = in_array( $in['consent'] ?? null, array( true, 1, '1', 'on' ), true );
		$already = array_values( array_map( static fn( $p ) => $p['child']['first_name'], array_intersect_key( $persons, $known ) ) );
		if ( $known && ( null === $lookup || isset( $known[0] ) ) ) {
			// Neue Geschwister gehören zur vorhandenen Buchung: Daran erkennt Nextcloud Familie und Geschwisterpreis.
			$booking = array_values( array_filter( array_column( $known, 'booking_id' ) ) )[0] ?? $booking;
		}
		$persons = array_diff_key( $persons, $known );
		$first   = array_key_first( $persons );
		// Erst alle sichern, dann senden: So geht bei einem Abbruch niemand verloren.
		foreach ( $persons as $i => $p ) {
			$clean   = array( 'guardian' => $flow->data['guardian'], 'contacts' => $flow->data['contacts'] ?? array(), 'known_contacts' => $flow->data['known_contacts'] ?? array(), 'consent' => $consent, 'consents' => $answers[ $i ] ?? array(), 'ticket' => $tickets[ $i ]['id'] ) + $p;
			$payload = Registrar::build_payload( $p['reg_id'], $event['remote_id'], $p['child'], $clean, 0 === $i ? $lookup : null, $booking );
			if ( Registrar::reserve( $payload, $p['child'], $flow->data['lookup_expires'] ?? null, $ref, $tickets[ $i ]['price'], $consents ? Consents::documents( $consents ) : null ) ) {
				continue;
			}
			if ( Db::reg( $p['reg_id'] ) ) {
				return self::result( false, 'summary', __( 'Deine Anmeldung wird gerade verarbeitet. Bitte warte einen Moment.', 'leiterrunde-anmeldung' ), array(), 409, $flow );
			}
			foreach ( $persons as $j => $q ) {
				if ( $j < $i ) {
					Db::reg_delete( $q['reg_id'] );
				}
			}
			Diagnostics::failure( 'sync', 'registration', 0, 'storage', $ref );
			return self::result( false, 'summary', self::generic( $ref ), array(), 500, $flow );
		}

		$sent    = array();
		$refused = array();
		foreach ( $persons as $i => $p ) {
			$res = Registrar::send( $p['reg_id'], 2 );
			if ( $res['ok'] || $res['transient'] ) {
				$sent[] = $p['reg_id'];
				continue;
			}
			// Nextcloud hat eindeutig abgelehnt: nichts behalten, Korrektur erlauben.
			Db::reg_delete( $p['reg_id'] );
			if ( $first === $i ) {
				foreach ( $persons as $q ) {
					Db::reg_delete( $q['reg_id'] );
				}
				return self::refused( $flow, $res, $ref );
			}
			$refused[] = $p['child']['first_name'];
		}
		foreach ( $sent as $id ) {
			Mailer::dispatch( $id ); // Gleichartige Mails einer Buchung werden zusammengefasst.
		}
		// Personendaten und Tokens werden nicht mehr gebraucht.
		$flow->data = array( 'event' => $event['remote_id'], 'step' => 'done', 'reg_ids' => $sent, 'refused' => $refused, 'already' => $already );
		$flow->save();
		return self::result( true, 'done', '', array(), 200, $flow );
	}

	private static function refused( Flow $flow, array $res, string $ref ): array {
		if ( 'invalid lookup token' === $res['error'] ) {
			$flow->destroy();
			return self::expired();
		}
		if ( 'registration not open' === $res['error'] ) {
			return self::result( false, 'summary', __( 'Die Anmeldung ist gerade nicht geöffnet. Bitte versuche es später noch einmal.', 'leiterrunde-anmeldung' ), array(), 409, $flow );
		}
		if ( 'member number not confirmed' === $res['error'] ) {
			return self::result( false, 'summary', __( 'Die Mitgliedsnummer konnte nicht bestätigt werden. Bitte prüfe sie noch einmal.', 'leiterrunde-anmeldung' ), array(), 422, $flow );
		}
		/* translators: %s: Referenz */
		$text = sprintf( __( 'Referenz: %s', 'leiterrunde-anmeldung' ), $res['ref'] ?? $ref );
		return self::result( false, 'summary', __( 'Die Anmeldung wurde nicht angenommen. Bitte prüfe deine Angaben oder wende dich an das Team.', 'leiterrunde-anmeldung' ) . ' ' . $text, array(), 422, $flow );
	}

	/* ----------------------------------------------------- Zusammenführung */

	/** @return array{ok:bool,retry:bool,http:int} */
	public static function merge_confirm(): array {
		$bad  = array( 'ok' => false, 'retry' => false, 'http' => 400 );
		$flow = Flow::load( Flow::MERGE_COOKIE );
		if ( ! self::same_origin() || ! $flow || ! Merge::plausible( $flow->data['merge_token'] ?? null ) ) {
			return $bad;
		}
		if ( ! RateLimiter::hit( array( array( 'merge|' . ClientIp::bucket(), 10, 10 * MINUTE_IN_SECONDS ) ) ) ) {
			return array( 'ok' => false, 'retry' => true, 'http' => 429 );
		}
		$res = Client::call( array( 'action' => 'guardian_verify', 'verify' => array( 'merge_token' => $flow->data['merge_token'] ) ), false );
		if ( ! $res['ok'] && $res['transient'] ) {
			return array( 'ok' => false, 'retry' => true, 'http' => 503 );
		}
		$flow->destroy();
		return $res['ok'] && true === ( $res['data']['verified'] ?? null ) ? array( 'ok' => true, 'retry' => false, 'http' => 200 ) : $bad;
	}
}
