<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Familienseite: Eltern sehen und ändern ihre Daten, ohne Konto.
 *
 * Den Code verschickt Nextcloud an die gespeicherte Adresse und öffnet damit
 * die Seite für höchstens eine Stunde. Die Daten kommen bei jedem Aufruf frisch
 * aus Nextcloud, WordPress speichert davon nichts.
 */
final class Family {

	const PATH    = 'meine-familie';
	const FEATURE = 'family_profile';
	const LINK    = 'zugang';
	const PLAIN   = 'lranm_familie';
	const ACTION  = 'lranm_familie_do';
	/** Antworten auf die Code-Anfrage dauern ein Vielfaches davon, egal ob die Adresse bekannt ist. */
	const PAD_US  = 2500000;

	private const PARTS = array( 'data', 'add', 'cancel' );
	/** Ein Formular, in Nextcloud aber zwei getrennte Änderungen. */
	private const DATA = array(
		'contact' => array( 'mobile', 'phone' ),
		'address' => array( 'street', 'house_number', 'zip', 'city' ),
	);

	/** Kann die Nextcloud-App die Familienseite? */
	public static function enabled(): bool {
		return Settings::nc_can( self::FEATURE );
	}

	public static function url( array $args = array() ): string {
		return Sheet::url( self::PATH, self::PLAIN, $args );
	}

	/**
	 * Link für E-Mails zu dieser Anmeldung. Er läuft nicht ab, zeigt aber auch
	 * nichts: Er erspart nur das Eintippen der Adresse, der Code geht immer an sie.
	 */
	public static function link( string $reg_id ): string {
		return self::url( array( self::LINK => $reg_id . '.' . self::link_mac( $reg_id ) ) );
	}

	private static function link_mac( string $reg_id ): string {
		return substr( Crypto::hash( 'family-link', $reg_id ), 0, 32 );
	}

	/** E-Mail-Adresse zum Link, '' wenn er ungültig oder die Anmeldung schon gelöscht ist. */
	private static function link_email( $link ): string {
		if ( ! is_string( $link ) || ! preg_match( '/^([a-z0-9-]{4,64})\.([a-f0-9]{32})$/D', $link, $m ) || ! hash_equals( self::link_mac( $m[1] ), $m[2] ) ) {
			return '';
		}
		return (string) ( Db::reg( $m[1] )['email'] ?? '' );
	}

	public static function mask( string $email ): string {
		list( $local, $domain ) = explode( '@', $email, 2 ) + array( 1 => '' );
		$dot = strrpos( $domain, '.' );
		return mb_substr( $local, 0, 1 ) . '***@' . mb_substr( $domain, 0, 1 ) . '***' . ( false === $dot ? '' : substr( $domain, $dot ) );
	}

	/* ------------------------------------------------------------- Aufruf */

	public static function maybe_render(): void {
		if ( Sheet::requested( self::PATH, self::PLAIN ) ) {
			Sheet::serve( array( __CLASS__, 'get' ), array( __CLASS__, 'post' ) );
		}
	}

	private static function to(): array {
		return Sheet::to( self::url() );
	}

	/* ------------------------------------------------------------ Ansichten */

	/** Angezeigte Seite zu einem GET-Aufruf. */
	public static function get( array $in ): array {
		if ( ! self::enabled() ) {
			return Sheet::view( __( 'Gerade nicht verfügbar', 'leiterrunde-anmeldung' ), '<p>' . esc_html__( 'Eure Daten lassen sich hier gerade nicht anzeigen. Bitte versuche es später noch einmal.', 'leiterrunde-anmeldung' ) . '</p>', 503 );
		}
		$flow = Flow::load( Flow::FAMILY_COOKIE );
		if ( ! $flow ) {
			return self::start_view( $in );
		}
		if ( ! isset( $flow->data['token'] ) ) {
			return isset( $in['neu'] ) || isset( $in[ self::LINK ] ) || ! isset( $flow->data['challenge'] ) ? self::start_view( $in ) : self::code_view();
		}
		$res = self::load( $flow );
		if ( isset( $res['title'] ) ) {
			return $res;
		}
		$notice = (string) ( $flow->data['notice'] ?? '' );
		unset( $flow->data['notice'] );
		$flow->save(); // Verlängert die halbe Stunde ohne Aktivität.
		$part   = $in['aendern'] ?? null;
		$i      = is_scalar( $in['familie'] ?? null ) ? (int) $in['familie'] : 0;
		if ( in_array( $part, self::PARTS, true ) && isset( $res['families'][ $i ] ) ) {
			if ( 'cancel' === $part ) {
				$found = self::registration( $res['families'][ $i ], $in['anmeldung'] ?? null );
				return $found ? self::cancel_view( $i, $res['families'][ $i ], $found, $flow ) : self::profile_view( $res['families'], $flow, $notice );
			}
			return self::edit_view( $part, $i, $res['families'][ $i ], $flow );
		}
		return self::profile_view( $res['families'], $flow, $notice );
	}

	/** Daten frisch aus Nextcloud, oder die Ansicht mit dem Fehler. */
	private static function load( Flow $flow ): array {
		$res = Client::call( array( 'action' => 'profile_show', 'profile' => array( 'session_token' => $flow->data['token'] ) ), true );
		if ( $res['ok'] ) {
			$list = self::families( $res['data']['families'] ?? null );
			if ( $list ) {
				return array( 'families' => $list );
			}
		}
		if ( 403 === $res['code'] ) {
			return self::expired( $flow );
		}
		return self::trouble( $res['ref'] );
	}

	private static function expired( ?Flow $flow = null ): array {
		if ( $flow ) {
			$flow->destroy();
		}
		return self::start_view( array(), __( 'Aus Sicherheitsgründen ist der Zugang abgelaufen. Lass dir einfach einen neuen Code schicken.', 'leiterrunde-anmeldung' ), array(), 403 );
	}

	private static function trouble( string $ref ): array {
		/* translators: %s: Referenz */
		return Sheet::view( __( 'Gerade nicht möglich', 'leiterrunde-anmeldung' ), '<p>' . esc_html__( 'Eure Daten lassen sich gerade nicht laden. Es ist nichts verloren gegangen. Bitte versuche es in ein paar Minuten noch einmal.', 'leiterrunde-anmeldung' ) . '</p><p class="lranm-hint">' . esc_html( sprintf( __( 'Referenz: %s', 'leiterrunde-anmeldung' ), $ref ) ) . '</p>', 502 );
	}

	/** Nur bekannte Felder mit erwartetem Typ übernehmen. */
	private static function families( $list ): array {
		$str = static fn( $v ): string => is_string( $v ) ? $v : '';
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $f ) {
			if ( ! is_array( $f ) || '' === $str( $f['ref'] ?? null ) || '' === $str( $f['version'] ?? null ) ) {
				continue;
			}
			$row = array( 'contacts' => array(), 'children' => array() );
			foreach ( array( 'ref', 'version', 'name', 'email', 'mobile', 'phone', 'street', 'house_number', 'zip', 'city' ) as $k ) {
				$row[ $k ] = $str( $f[ $k ] ?? null );
			}
			foreach ( is_array( $f['emergency_contacts'] ?? null ) ? $f['emergency_contacts'] : array() as $c ) {
				$row['contacts'][] = array( 'ref' => $str( $c['ref'] ?? null ), 'name' => $str( $c['name'] ?? null ), 'phone' => $str( $c['masked_phone'] ?? null ) );
			}
			foreach ( is_array( $f['children'] ?? null ) ? $f['children'] : array() as $c ) {
				$regs = array_filter( is_array( $c['registrations'] ?? null ) ? $c['registrations'] : array(), static fn( $r ) => is_array( $r ) && Input::is_date( $r['start_date'] ?? null ) );
				$row['children'][] = array(
					'name'      => trim( $str( $c['first_name'] ?? null ) . ' ' . $str( $c['last_name'] ?? null ) ),
					'birthdate' => $str( $c['birthdate'] ?? null ),
					'regs'      => array_map(
						static fn( $r ) => array(
							'ref'        => $str( $r['ref'] ?? null ),
							'id'         => $str( $r['id'] ?? null ),
							'can_cancel' => true === ( $r['can_cancel'] ?? null ),
							'until'      => Input::is_date( $r['cancel_until'] ?? null ) ? $r['cancel_until'] : '',
							'title'      => $str( $r['title'] ?? null ),
							'start_date' => $r['start_date'],
							'end_date'   => Input::is_date( $r['end_date'] ?? null ) ? $r['end_date'] : '',
							'location'   => $str( $r['location'] ?? null ),
							'status'     => $str( $r['status'] ?? null ),
							'waitlisted' => true === ( $r['waitlisted'] ?? null ),
							'declined'   => true === ( $r['declined'] ?? null ),
							'price'      => is_numeric( $r['price'] ?? null ) ? (float) $r['price'] : 0.0,
							'paid'       => $str( $r['payment_state'] ?? null ),
							'reference'  => $str( $r['payment_ref'] ?? null ),
							'photos'     => array(
								'view'   => self::web_link( $r['photo_view'] ?? null ),
								'upload' => self::web_link( $r['photo_upload'] ?? null ),
							),
						),
						array_values( $regs )
					),
				);
			}
			$out[] = $row;
		}
		return $out;
	}

	/** Adresse in Nextcloud oder nichts. */
	private static function web_link( $v ): string {
		return is_string( $v ) && strlen( $v ) <= 500 && preg_match( '~^https?://[^\s"\'<>]+$~D', $v ) ? $v : '';
	}

	/** Links zu den Fotos, soweit das Team sie eingeschaltet hat. */
	private static function photo_links( array $r ): string {
		$html = '';
		foreach ( array(
			'view'   => __( 'Fotos ansehen', 'leiterrunde-anmeldung' ),
			'upload' => __( 'Fotos hochladen', 'leiterrunde-anmeldung' ),
		) as $kind => $label ) {
			if ( 'active' === $r['status'] && '' !== $r['photos'][ $kind ] ) {
				$html .= '<a href="' . esc_url( $r['photos'][ $kind ] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '<span class="lranm-sr"> (' . esc_html( $r['title'] ) . ')</span></a> ';
			}
		}
		return $html;
	}

	/* ------------------------------------------------------------ Absenden */

	/** Verarbeitet einen POST. Rückgabe wie get() oder eine Weiterleitung. */
	public static function post( array $in ): array {
		if ( ! self::enabled() ) {
			return self::get( array() );
		}
		if ( ! Controller::same_origin() ) {
			return self::start_view( array(), __( 'Ungültige Anfrage.', 'leiterrunde-anmeldung' ), array(), 400 );
		}
		$action = $in[ self::ACTION ] ?? null;
		if ( 'code' === $action ) {
			return self::send_code( $in );
		}
		$flow = Flow::load( Flow::FAMILY_COOKIE );
		if ( ! $flow ) {
			return self::expired();
		}
		if ( 'verify' === $action ) {
			return self::verify( $in, $flow );
		}
		if ( ! isset( $flow->data['token'], $flow->data['csrf'] ) || ! is_string( $in['csrf'] ?? null ) || ! hash_equals( $flow->data['csrf'], $in['csrf'] ) ) {
			return self::expired( $flow );
		}
		if ( 'close' === $action ) {
			$flow->destroy();
			return Sheet::view( __( 'Zugang beendet', 'leiterrunde-anmeldung' ), '<p>' . esc_html__( 'Eure Daten sind in diesem Browser nicht mehr zu sehen.', 'leiterrunde-anmeldung' ) . '</p>' );
		}
		return self::save( $in, $flow );
	}

	private static function send_code( array $in ): array {
		$link  = is_string( $in[ self::LINK ] ?? null ) ? $in[ self::LINK ] : '';
		$email = self::link_email( $link );
		$back  = '' !== $email ? array( self::LINK => $link ) : array();
		if ( '' === $email ) {
			$email = (string) Input::text( $in['guardian_email'] ?? null, Input::LIMITS['email'] );
			if ( ! is_email( $email ) ) {
				return self::start_view( $in, '', array( 'guardian_email' => __( 'Bitte eine gültige E-Mail-Adresse angeben.', 'leiterrunde-anmeldung' ) ), 422 );
			}
		}
		$email = mb_strtolower( $email );
		$ip    = ClientIp::bucket();
		// Eng je Adresse, damit niemand ein fremdes Postfach mit Codes füllt. Gezählt wird auch bei unbekannten.
		$rules = array( array( "family|$ip", 10, 10 * MINUTE_IN_SECONDS ), array( "family-day|$ip", 40, DAY_IN_SECONDS ), array( "family-mail|$email", 4, HOUR_IN_SECONDS ), array( "family-mail-day|$email", 10, DAY_IN_SECONDS ) );
		if ( ! empty( $in['lranm_hp_url'] ) || ! RateLimiter::hit( $rules ) ) {
			return self::start_view( $back, __( 'Zu viele Versuche. Bitte warte eine Weile und versuche es dann noch einmal.', 'leiterrunde-anmeldung' ), array(), 429 );
		}
		$start = microtime( true );
		$res   = Client::call( array( 'action' => 'profile_code', 'profile' => array( 'email' => $email ) ), false );
		self::pad( $start );
		$token = $res['data']['challenge_token'] ?? null;
		if ( ! $res['ok'] || ! is_string( $token ) || '' === $token || strlen( $token ) > 4096 ) {
			if ( $res['transient'] && 'network' !== $res['error'] ) {
				RateLimiter::undo( ...array_column( $rules, 0 ) );
			}
			return self::trouble( $res['ref'] );
		}
		Flow::start( array( 'email' => $email, 'challenge' => $token ), Flow::FAMILY_COOKIE );
		return self::to();
	}

	/** Eine bekannte Adresse dauert länger, weil Nextcloud dann eine Mail verschickt. Das soll niemand messen können. */
	private static function pad( float $start ): void {
		$step = (int) apply_filters( 'lranm_family_pad_us', self::PAD_US );
		if ( $step > 0 ) {
			$used = (int) ( ( microtime( true ) - $start ) * 1000000 );
			usleep( $step - $used % $step );
		}
	}

	private static function verify( array $in, Flow $flow ): array {
		if ( isset( $flow->data['token'] ) ) {
			return self::to(); // Doppelt abgeschickt.
		}
		$code = Input::code( $in['code'] ?? null );
		if ( null === $code ) {
			return self::code_view( __( 'Der Code besteht aus 8 Buchstaben und Ziffern.', 'leiterrunde-anmeldung' ), 422 );
		}
		$ip    = ClientIp::bucket();
		$tries = 'family-try|' . hash( 'sha256', $flow->data['challenge'] );
		if ( ! RateLimiter::hit( array( array( "family-verify|$ip", 30, 10 * MINUTE_IN_SECONDS ), array( $tries, 5, DAY_IN_SECONDS ) ) ) ) {
			return self::code_view( __( 'Zu viele Versuche. Bitte lass dir einen neuen Code schicken.', 'leiterrunde-anmeldung' ), 429 );
		}
		$res   = Client::call( array( 'action' => 'profile_open', 'profile' => array( 'email' => $flow->data['email'], 'challenge_token' => $flow->data['challenge'], 'code' => $code ) ), false );
		$token = $res['data']['session_token'] ?? null;
		if ( $res['ok'] && is_string( $token ) && '' !== $token && strlen( $token ) <= 4096 ) {
			// Neue Kennung nach dem Zugang; Code und Adresse werden nicht mehr gebraucht.
			Flow::start( array( 'token' => $token, 'csrf' => bin2hex( random_bytes( 16 ) ) ), Flow::FAMILY_COOKIE );
			return self::to();
		}
		if ( $res['ok'] || $res['transient'] ) {
			RateLimiter::undo( "family-verify|$ip", $tries );
			return self::trouble( $res['ref'] );
		}
		return self::code_view( __( 'Der Code ist ungültig oder abgelaufen.', 'leiterrunde-anmeldung' ), 403 );
	}

	private static function save( array $in, Flow $flow ): array {
		$part = is_string( $in['part'] ?? null ) ? $in['part'] : '';
		if ( ! in_array( $part, array_merge( self::PARTS, array( 'remove' ) ), true ) ) {
			return self::to();
		}
		$res = self::load( $flow );
		if ( isset( $res['title'] ) ) {
			return $res;
		}
		$i      = is_scalar( $in['familie'] ?? null ) ? (int) $in['familie'] : -1;
		$family = $res['families'][ $i ] ?? null;
		if ( ! $family || ! is_string( $in['version'] ?? null ) || ! hash_equals( $family['version'], $in['version'] ) ) {
			return self::stale( $flow );
		}
		if ( ! RateLimiter::hit( array( array( 'family-save|' . ClientIp::bucket(), 60, 10 * MINUTE_IN_SECONDS ) ) ) ) {
			return self::edit_or_list( $part, $i, $res['families'], $flow, __( 'Zu viele Versuche. Bitte warte eine Weile und versuche es dann noch einmal.', 'leiterrunde-anmeldung' ), $in, array(), 429 );
		}
		if ( 'cancel' === $part ) {
			return self::cancel( $family, self::registration( $family, $in['anmeldung'] ?? null ), is_string( $in['weg'] ?? null ) ? $in['weg'] : '', $flow );
		}
		$errors = array();
		if ( 'remove' === $part ) {
			$ref    = $family['contacts'][ is_scalar( $in['n'] ?? null ) ? (int) $in['n'] : -1 ]['ref'] ?? '';
			$change = array( 'remove_emergency_contact' => $ref );
		} elseif ( 'add' === $part ) {
			list( $rows, $errors ) = Input::contacts( $in, array( array( 'name' => '', 'phone' => '' ) ), true );
			$change                = array( 'add_emergency_contact' => $rows[0] ?? array() );
		} else {
			// Nur prüfen und senden, was sich geändert hat. So hält eine fehlende Adresse keine neue Handynummer auf.
			$change = array();
			foreach ( self::DATA as $name => $keys ) {
				list( $clean, $wrong ) = Input::guardian( $in, $keys, array_diff( $keys, array( 'phone' ) ) );
				$typed = array_map( static fn( $k ) => is_string( $in[ "guardian_$k" ] ?? null ) ? trim( $in[ "guardian_$k" ] ) : '', array_combine( $keys, $keys ) );
				if ( array_diff_assoc( $typed, array_intersect_key( $family, $typed ) ) ) {
					$change[ $name ] = $clean;
					$errors         += $wrong;
				}
			}
		}
		if ( $errors ) {
			return self::edit_or_list( $part, $i, $res['families'], $flow, __( 'Bitte prüfe die markierten Felder.', 'leiterrunde-anmeldung' ), $in, $errors, 422 );
		}
		$version = $family['version'];
		$saved   = 0;
		$done    = array( 'ok' => true );
		foreach ( $change as $name => $value ) {
			$done = Client::call( array( 'action' => 'profile_update', 'profile' => array( 'session_token' => $flow->data['token'], 'change' => array( 'family' => $family['ref'], 'version' => $version, $name => $value ) ) ), false );
			if ( ! $done['ok'] ) {
				break;
			}
			++$saved;
			foreach ( self::families( $done['data']['families'] ?? null ) as $f ) {
				$version = $f['ref'] === $family['ref'] ? $f['version'] : $version;
			}
		}
		if ( ! $done['ok'] && $saved ) {
			$flow->data['notice'] = __( 'Die Telefonnummern sind gespeichert, die Adresse noch nicht. Bitte trage sie noch einmal ein.', 'leiterrunde-anmeldung' );
			$flow->save();
			return self::to();
		}
		if ( $done['ok'] ) {
			$flow->data['notice'] = __( 'Gespeichert. Danke!', 'leiterrunde-anmeldung' );
			$flow->save();
			return self::to();
		}
		if ( 403 === $done['code'] ) {
			return self::expired( $flow );
		}
		if ( 409 === $done['code'] ) {
			return self::stale( $flow );
		}
		if ( 'last emergency contact' === $done['error'] ) {
			return self::edit_or_list( $part, $i, $res['families'], $flow, __( 'Eine Person brauchen wir für den Notfall. Bitte trage zuerst jemand anderen ein.', 'leiterrunde-anmeldung' ), $in, array(), 422 );
		}
		if ( 422 === $done['code'] ) {
			return self::edit_or_list( $part, $i, $res['families'], $flow, __( 'Diese Angabe konnten wir nicht speichern. Bitte prüfe sie oder wende dich an das Team.', 'leiterrunde-anmeldung' ), $in, array(), 422 );
		}
		return self::trouble( $done['ref'] );
	}

	/** Anmeldung der Familie, die noch bevorsteht und nicht storniert ist. @return array{reg:array,child:string}|null */
	private static function registration( array $family, $ref ): ?array {
		foreach ( $family['children'] as $c ) {
			foreach ( $c['regs'] as $r ) {
				if ( is_string( $ref ) && '' !== $ref && hash_equals( $r['ref'], $ref ) && self::may_leave( $r ) ) {
					return array( 'reg' => $r, 'child' => $c['name'] );
				}
			}
		}
		return null;
	}

	private static function may_leave( array $r ): bool {
		return '' !== $r['ref'] && in_array( $r['status'], array( 'active', 'pending' ), true ) && $r['start_date'] > Event::today();
	}

	/** Innerhalb der Frist sofort stornieren, danach das Team fragen. */
	private static function cancel( array $family, ?array $found, string $way, Flow $flow ): array {
		// Der Weg muss der sein, den die Familie gesehen hat: Um Mitternacht kann die Frist enden.
		if ( ! $found || ( $found['reg']['can_cancel'] ? 'self' : 'ask' ) !== $way ) {
			return self::stale( $flow );
		}
		$r    = $found['reg'];
		$data = array(
			'child' => $found['child'],
			'event' => $r['title'],
			'range' => Event::long_label( $r ),
			'name'  => $family['name'],
			'email' => $family['email'],
			'paid'  => 'paid' === $r['paid'],
		);
		if ( 'self' === $way ) {
			$done = Client::call( array( 'action' => 'profile_update', 'profile' => array( 'session_token' => $flow->data['token'], 'change' => array( 'family' => $family['ref'], 'version' => $family['version'], 'cancel_registration' => $r['ref'] ) ) ), false );
			if ( ! $done['ok'] ) {
				return 403 === $done['code'] ? self::expired( $flow ) : ( $done['transient'] ? self::trouble( $done['ref'] ) : self::stale( $flow ) );
			}
		}
		$saved = Withdrawal::record( 'self' === $way ? 'cancelled' : 'asked', $data );
		if ( $saved && 'self' === $way && '' !== $r['id'] && Db::reg( $r['id'] ) ) {
			// Die Bestätigung mit Datum und Uhrzeit ersetzt die übliche Storno-Mail.
			Db::reg_update( $r['id'], array( 'status' => 'cancelled', 'mail_cancelled' => 2, 'change_from' => null, 'payload_enc' => null ) );
		}
		if ( ! $saved && 'ask' === $way ) {
			return self::trouble( '–' );
		}
		$flow->data['notice'] = 'self' === $way
			/* translators: %s: Name des Kindes */
			? sprintf( __( 'Die Anmeldung für %s ist storniert. Eine Bestätigung kommt per E-Mail.', 'leiterrunde-anmeldung' ), $found['child'] )
			: __( 'Deine Anfrage ist beim Team. Wir melden uns bei dir.', 'leiterrunde-anmeldung' );
		$flow->save();
		return self::to();
	}

	private static function stale( Flow $flow ): array {
		$flow->data['notice'] = __( 'Eure Daten haben sich in der Zwischenzeit geändert. Deine Eingabe wurde nicht gespeichert. Bitte schau noch einmal nach.', 'leiterrunde-anmeldung' );
		$flow->save();
		return self::to();
	}

	private static function edit_or_list( string $part, int $i, array $families, Flow $flow, string $message, array $in, array $errors, int $http ): array {
		return array( 'http' => $http ) + ( in_array( $part, array( 'remove', 'cancel' ), true )
			? self::profile_view( $families, $flow, $message, true )
			: self::edit_view( $part, $i, $families[ $i ], $flow, $message, $in, $errors ) );
	}

	/* ------------------------------------------------------------ Ausgabe */

	private static function open_form( string $action, array $hidden = array() ): string {
		return Sheet::open_form( self::url(), array( self::ACTION => $action ) + $hidden );
	}

	private static function start_view( array $in, string $message = '', array $errors = array(), int $http = 200 ): array {
		$link  = is_string( $in[ self::LINK ] ?? null ) ? $in[ self::LINK ] : '';
		$email = self::link_email( $link );
		$trap  = Sheet::trap();
		$html  = Sheet::message( $message );
		if ( '' !== $email && ! $errors ) {
			/* translators: %s: maskierte E-Mail-Adresse */
			$html .= '<p class="lranm-lead">' . esc_html( sprintf( __( 'Damit nur ihr eure Daten seht, schicken wir einen Code an %s.', 'leiterrunde-anmeldung' ), self::mask( $email ) ) ) . '</p>'
				. self::open_form( 'code', array( self::LINK => $link ) ) . $trap . Form::submit( __( 'Code schicken', 'leiterrunde-anmeldung' ) ) . '</form>'
				. '<p class="lranm-secondary"><a href="' . esc_url( self::url( array( 'neu' => 1 ) ) ) . '">' . esc_html__( 'Andere E-Mail-Adresse', 'leiterrunde-anmeldung' ) . '</a></p>';
		} else {
			Form::fill_with( array_intersect_key( $in, array( 'guardian_email' => 1 ) ), $errors );
			$html .= '<p class="lranm-lead">' . esc_html__( 'Hier könnt ihr eure Kontaktdaten, Notfallkontakte und Anmeldungen ansehen und Änderungen eintragen. Ein Passwort brauchst du nicht: Wir schicken dir einen Code per E-Mail.', 'leiterrunde-anmeldung' ) . '</p>'
				. self::open_form( 'code' ) . $trap
				. Form::field( 'guardian_email', __( 'E-Mail-Adresse, mit der ihr angemeldet seid', 'leiterrunde-anmeldung' ), array( 'type' => 'email', 'max' => 191, 'autocomplete' => 'email' ) )
				. Form::submit( __( 'Code schicken', 'leiterrunde-anmeldung' ) ) . '</form>';
		}
		return Sheet::view( __( 'Eure Daten', 'leiterrunde-anmeldung' ), $html, $http );
	}

	/** Sagt absichtlich nicht, ob die Adresse bekannt ist. */
	private static function code_view( string $error = '', int $http = 200 ): array {
		Form::fill_with( array(), '' === $error ? array() : array( 'code' => $error ) );
		return Sheet::view(
			__( 'Schau in dein Postfach', 'leiterrunde-anmeldung' ),
			'<p class="lranm-lead">' . esc_html__( 'Wenn wir die E-Mail-Adresse kennen, ist ein Code unterwegs. Er gilt 15 Minuten.', 'leiterrunde-anmeldung' ) . '</p>'
			. self::open_form( 'verify' )
			. Form::field( 'code', __( 'Code (8 Zeichen)', 'leiterrunde-anmeldung' ), array( 'max' => 20, 'class' => 'lranm-code', 'autocomplete' => 'one-time-code', 'hint' => __( 'Nichts da? Schau auch im Spam-Ordner nach. Vielleicht seid ihr auch mit einer anderen Adresse angemeldet.', 'leiterrunde-anmeldung' ) ) )
			. Form::submit( __( 'Weiter', 'leiterrunde-anmeldung' ) ) . '</form>'
			. '<p class="lranm-secondary"><a href="' . esc_url( self::url( array( 'neu' => 1 ) ) ) . '">' . esc_html__( 'Neuen Code anfordern', 'leiterrunde-anmeldung' ) . '</a></p>',
			$http
		);
	}

	private static function edit_view( string $part, int $i, array $f, Flow $flow, string $message = '', array $in = array(), array $errors = array() ): array {
		$titles = array(
			'data' => __( 'Kontakt und Adresse', 'leiterrunde-anmeldung' ),
			'add'  => __( 'Wen rufen wir im Notfall an?', 'leiterrunde-anmeldung' ),
		);
		$values = $in;
		foreach ( $in ? array() : array( 'mobile', 'phone', 'street', 'house_number', 'zip', 'city' ) as $k ) {
			$values[ 'guardian_' . $k ] = $f[ $k ];
		}
		Form::fill_with( $values, $errors );
		if ( 'data' === $part ) {
			$field  = static fn( string $k, string $label, array $o ): string => Form::field( "guardian_$k", $label, $o + array( 'required' => '' !== $f[ $k ] ) );
			$fields = $field( 'mobile', __( 'Handynummer', 'leiterrunde-anmeldung' ), array( 'type' => 'tel', 'max' => 100, 'autocomplete' => 'tel' ) )
				. $field( 'phone', __( 'Weitere Nummer', 'leiterrunde-anmeldung' ), array( 'type' => 'tel', 'max' => 100, 'required' => false, 'nofill' => true ) )
				. $field( 'street', __( 'Straße', 'leiterrunde-anmeldung' ), array( 'max' => 255, 'autocomplete' => 'address-line1' ) )
				. $field( 'house_number', __( 'Hausnummer', 'leiterrunde-anmeldung' ), array( 'max' => 30, 'nofill' => true ) )
				. $field( 'zip', __( 'Postleitzahl', 'leiterrunde-anmeldung' ), array( 'max' => 20, 'autocomplete' => 'postal-code' ) )
				. $field( 'city', __( 'Ort', 'leiterrunde-anmeldung' ), array( 'max' => 255, 'autocomplete' => 'address-level2' ) );
		} else {
			$fields = Form::field( 'emergency_name_0', __( 'Name', 'leiterrunde-anmeldung' ), array( 'max' => 255, 'nofill' => true ) )
				. Form::field( 'emergency_phone_0', __( 'Telefon', 'leiterrunde-anmeldung' ), array( 'type' => 'tel', 'max' => 100, 'nofill' => true ) );
		}
		// Bei einem Fehler zählt weiter der Stand, den die Familie beim Öffnen gesehen hat.
		$html = Sheet::message( $message ) . self::open_form( 'save', array( 'csrf' => $flow->data['csrf'], 'part' => $part, 'familie' => $i, 'version' => $f['version'] ) )
			. '<div class="lranm-grid">' . $fields . '</div>' . Form::submit( __( 'Speichern', 'leiterrunde-anmeldung' ) ) . '</form>'
			. '<p class="lranm-secondary"><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Abbrechen', 'leiterrunde-anmeldung' ) . '</a></p>';
		return Sheet::view( $titles[ $part ], $html );
	}

	private static function cancel_view( int $i, array $f, array $found, Flow $flow ): array {
		$r    = $found['reg'];
		$self = $r['can_cancel'];
		$text = $self
			? __( 'Die Anmeldung wird sofort storniert und der Platz wird frei. Zurücknehmen kannst du das nicht, nur neu anmelden, solange es Plätze gibt.', 'leiterrunde-anmeldung' )
			/* translators: %s: Datum */
			: sprintf( __( 'Selbst stornieren ging bis %s. Wir geben deine Anfrage an das Team weiter, das sich bei dir meldet. Bis dahin bleibt die Anmeldung bestehen.', 'leiterrunde-anmeldung' ), Event::date_label( $r['until'] ) );
		if ( $self && 'paid' === $r['paid'] ) {
			$text .= ' ' . __( 'Wegen des bezahlten Beitrags meldet sich das Team.', 'leiterrunde-anmeldung' );
		}
		return Sheet::view(
			$self ? __( 'Anmeldung stornieren?', 'leiterrunde-anmeldung' ) : __( 'Abmeldung anfragen?', 'leiterrunde-anmeldung' ),
			'<dl class="lranm-facts-list">' . self::row( __( 'Kind', 'leiterrunde-anmeldung' ), $found['child'] ) . self::row( __( 'Veranstaltung', 'leiterrunde-anmeldung' ), $r['title'] ) . self::row( __( 'Wann', 'leiterrunde-anmeldung' ), Event::long_label( $r ) ) . '</dl>'
			. '<p>' . esc_html( $text ) . '</p>'
			. self::open_form( 'save', array( 'csrf' => $flow->data['csrf'], 'part' => 'cancel', 'familie' => $i, 'version' => $f['version'], 'anmeldung' => $r['ref'], 'weg' => $self ? 'self' : 'ask' ) )
			. Form::submit( $self ? __( 'Anmeldung stornieren', 'leiterrunde-anmeldung' ) : __( 'Anfrage senden', 'leiterrunde-anmeldung' ) ) . '</form>'
			. '<p class="lranm-secondary"><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Angemeldet bleiben', 'leiterrunde-anmeldung' ) . '</a></p>'
		);
	}

	private static function row( string $label, string $value ): string {
		return '<div><dt>' . esc_html( $label ) . '</dt><dd>' . ( '' !== $value ? esc_html( $value ) : '–' ) . '</dd></div>';
	}

	private static function profile_view( array $families, Flow $flow, string $notice = '', bool $bad = false ): array {
		$html = '<div class="lranm-head lranm-top"><span>' . esc_html__( 'Stimmt noch alles? Dann musst du nichts tun.', 'leiterrunde-anmeldung' ) . '</span>'
			. self::open_form( 'close', array( 'csrf' => $flow->data['csrf'] ) ) . '<button type="submit" class="lranm-link">' . esc_html__( 'Zugang beenden', 'leiterrunde-anmeldung' ) . '</button></form></div>'
			. Sheet::message( $notice, $bad );
		foreach ( $families as $i => $f ) {
			$edit  = static fn( string $part, string $label, string $about ): string => '<a href="' . esc_url( self::url( array( 'aendern' => $part, 'familie' => $i ) ) ) . '">' . esc_html( $label ) . '<span class="lranm-sr"> (' . esc_html( $about ) . ')</span></a>';
			$head  = static fn( string $title, string $link = '' ): string => '<div class="lranm-head"><h2>' . esc_html( $title ) . '</h2>' . $link . '</div>';
			$html .= '<div class="lranm-family">' . self::open_payments( $f['children'] );
			foreach ( $f['children'] as $c ) {
				$html .= '<section class="lranm-card">' . self::child( $c, $i ) . '</section>';
			}
			$lines = array( $f['name'], $f['mobile'], $f['phone'], $f['email'], trim( $f['street'] . ' ' . $f['house_number'] ), trim( $f['zip'] . ' ' . $f['city'] ) );
			$title = __( 'Kontakt und Adresse', 'leiterrunde-anmeldung' );
			$html .= '<section class="lranm-card">' . $head( $title, $edit( 'data', __( 'Ändern', 'leiterrunde-anmeldung' ), $title ) )
				. '<p>' . implode( '<br>', array_map( 'esc_html', array_filter( $lines, 'strlen' ) ) ) . '</p></section>';
			$title = __( 'Im Notfall erreichbar', 'leiterrunde-anmeldung' );
			$html .= '<section class="lranm-card">' . $head( $title, $edit( 'add', __( 'Person hinzufügen', 'leiterrunde-anmeldung' ), $title ) );
			if ( ! $f['contacts'] ) {
				$html .= '<p class="lranm-note lranm-note--warn">' . esc_html__( 'Hier fehlt noch jemand. Bitte trage eine Person ein, die wir im Notfall erreichen.', 'leiterrunde-anmeldung' ) . '</p>';
			}
			foreach ( $f['contacts'] as $n => $c ) {
				$html .= '<div class="lranm-contact"><div><strong>' . esc_html( '' !== $c['name'] ? $c['name'] : __( 'Ohne Namen', 'leiterrunde-anmeldung' ) ) . '</strong><span>'
					/* translators: %s: die letzten beiden Ziffern */
					. esc_html( sprintf( __( 'Telefon endet auf %s', 'leiterrunde-anmeldung' ), ltrim( $c['phone'], '*' ) ) ) . '</span></div>';
				if ( count( $f['contacts'] ) > 1 ) {
					$html .= self::open_form( 'save', array( 'csrf' => $flow->data['csrf'], 'part' => 'remove', 'familie' => $i, 'version' => $f['version'], 'n' => $n ) )
						. '<button type="submit" class="lranm-link">' . esc_html__( 'Entfernen', 'leiterrunde-anmeldung' ) . '<span class="lranm-sr"> (' . esc_html( $c['name'] ) . ')</span></button></form>';
				}
				$html .= '</div>';
			}
			$html .= ( $f['contacts'] ? '<p class="lranm-hint">' . esc_html__( 'Hat sich eine Nummer geändert? Trage die Person neu ein und entferne dann den alten Eintrag.', 'leiterrunde-anmeldung' ) . '</p>' : '' ) . '</section></div>';
		}
		$mail  = Settings::contact_email();
		$html .= '<p class="lranm-hint">' . esc_html__( 'Name, Geburtsdatum und E-Mail-Adresse kann nur das Team ändern. Auch wenn sich etwas an der Gesundheit oder an Allergien geändert hat, schreib uns bitte.', 'leiterrunde-anmeldung' )
			. ( is_email( $mail ) ? ' <a href="mailto:' . esc_attr( $mail ) . '">' . esc_html( $mail ) . '</a>' : '' ) . '</p>'
			. ( '' !== Withdrawal::label() ? '<p class="lranm-hint">' . Withdrawal::link() . '</p>' : '' );
		return Sheet::view( __( 'Eure Familie', 'leiterrunde-anmeldung' ), $html );
	}

	/** Was noch zu zahlen ist, steht ganz oben. */
	private static function open_payments( array $children ): string {
		$html = '';
		foreach ( $children as $c ) {
			foreach ( $c['regs'] as $r ) {
				if ( 'active' !== $r['status'] || $r['price'] <= 0 || in_array( $r['paid'], array( 'paid', 'waived' ), true ) || Event::is_over( $r ) ) {
					continue;
				}
				$html .= '<p><strong>' . esc_html( Ticket::money( $r['price'] ) ) . '</strong> '
					/* translators: 1: Kind, 2: Veranstaltung */
					. esc_html( sprintf( __( 'für %1$s, %2$s', 'leiterrunde-anmeldung' ), $c['name'], $r['title'] ) )
					. ( '' !== $r['reference'] ? '<span>' . esc_html( __( 'Verwendungszweck: ', 'leiterrunde-anmeldung' ) . $r['reference'] ) . '</span>' : '' ) . '</p>';
			}
		}
		return '' === $html ? '' : '<section class="lranm-card lranm-due"><h2>' . esc_html__( 'Noch offen', 'leiterrunde-anmeldung' ) . '</h2>' . $html . '</section>';
	}

	private static function child( array $c, int $family ): string {
		$html = '<div class="lranm-head"><h2>' . esc_html( $c['name'] ) . '</h2><span>'
			/* translators: %s: Datum */
			. esc_html( sprintf( __( 'geboren am %s', 'leiterrunde-anmeldung' ), Event::date_label( $c['birthdate'] ) ) ) . '</span></div>';
		$next = array_filter( $c['regs'], static fn( $r ) => ! Event::is_over( $r ) );
		$past = array_reverse( array_filter( $c['regs'], array( Event::class, 'is_over' ) ) );
		if ( ! $next ) {
			$html .= '<p>' . esc_html__( 'Zurzeit nirgends angemeldet.', 'leiterrunde-anmeldung' ) . '</p>';
		}
		$html .= $next ? '<ul class="lranm-list">' : '';
		foreach ( $next as $r ) {
			$states = array(
				'active'    => __( 'Bestätigt', 'leiterrunde-anmeldung' ),
				'pending'   => $r['waitlisted'] ? __( 'Auf der Warteliste', 'leiterrunde-anmeldung' ) : __( 'Eingegangen, noch nicht bestätigt', 'leiterrunde-anmeldung' ),
				'cancelled' => $r['declined'] ? __( 'Abgelehnt', 'leiterrunde-anmeldung' ) : __( 'Storniert', 'leiterrunde-anmeldung' ),
			);
			$lines  = array( $states[ $r['status'] ] ?? '', Event::long_label( $r ) . ( '' !== $r['location'] ? ' · ' . $r['location'] : '' ) );
			if ( 'active' === $r['status'] && $r['price'] > 0 && in_array( $r['paid'], array( 'paid', 'waived' ), true ) ) {
				$lines[] = 'paid' === $r['paid'] ? __( 'Beitrag bezahlt', 'leiterrunde-anmeldung' ) : __( 'Beitrag erlassen', 'leiterrunde-anmeldung' );
			}
			$html .= '<li' . ( 'active' === $r['status'] ? ' class="is-ok"' : '' ) . '><div><strong>' . esc_html( $r['title'] ) . '</strong><span>' . implode( '</span><span>', array_map( 'esc_html', array_filter( $lines ) ) ) . '</span>'
				. self::photo_links( $r )
				. ( self::may_leave( $r ) ? '<a href="' . esc_url( self::url( array( 'aendern' => 'cancel', 'familie' => $family, 'anmeldung' => $r['ref'] ) ) ) . '">' . esc_html( $r['can_cancel'] ? __( 'Stornieren', 'leiterrunde-anmeldung' ) : __( 'Abmeldung anfragen', 'leiterrunde-anmeldung' ) ) . '<span class="lranm-sr"> (' . esc_html( $c['name'] . ', ' . $r['title'] ) . ')</span></a>' : '' )
				. '</div></li>';
		}
		$html .= $next ? '</ul>' : '';
		if ( $past ) {
			$html .= '<details class="lranm-more"><summary>' . esc_html__( 'Vergangene Veranstaltungen', 'leiterrunde-anmeldung' ) . '</summary><ul class="lranm-list">';
			foreach ( $past as $r ) {
				$html .= '<li><div><strong>' . esc_html( $r['title'] ) . '</strong><span>' . esc_html( Event::long_label( $r ) ) . '</span>' . self::photo_links( $r ) . '</div></li>';
			}
			$html .= '</ul></details>';
		}
		return $html;
	}
}
