<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Widerruf ohne Anmeldung auf der Website (§ 356a BGB) und die E-Mails dazu.
 *
 * Die Seite storniert nichts selbst: Jeder kann sie ausfüllen, also prüft das
 * Team. Sie sagt nie, ob es die Anmeldung gibt. Die Erklärung bleibt
 * verschlüsselt gespeichert, bis beide E-Mails unterwegs sind.
 */
final class Withdrawal {

	const PATH   = 'vertrag-widerrufen';
	const PLAIN  = 'lranm_widerruf';
	const EVENT  = 'veranstaltung';
	const OTHER  = 'andere';
	const DAYS   = 14;
	const TRIES  = 8; // Empfangsbestätigung; das Team wird immer weiter versucht.

	/** Beschriftung ist einstellbar; leer blendet Links und Seite aus. */
	public static function label(): string {
		return trim( (string) Settings::get( 'withdraw_label' ) );
	}

	private static function confirm_label(): string {
		$v = trim( (string) Settings::get( 'withdraw_confirm' ) );
		return '' !== $v ? $v : __( 'Widerruf bestätigen', 'leiterrunde-anmeldung' );
	}

	public static function url( string $event = '' ): string {
		return Sheet::url( self::PATH, self::PLAIN, '' !== $event ? array( self::EVENT => $event ) : array() );
	}

	public static function link( string $event = '' ): string {
		return '' === self::label() ? '' : '<a href="' . esc_url( self::url( $event ) ) . '">' . esc_html( self::label() ) . '</a>';
	}

	public static function maybe_render(): void {
		if ( '' !== self::label() && Sheet::requested( self::PATH, self::PLAIN ) ) {
			Sheet::serve( array( __CLASS__, 'get' ), array( __CLASS__, 'post' ) );
		}
	}

	/* -------------------------------------------------------------- Formular */

	/**
	 * Veranstaltungen, die noch nicht vorbei sind. Eine nur mit Schlagwort gezeigte steht
	 * bloß dabei, wenn der Aufruf von ihrer Seite kommt.
	 *
	 * @return array<string,string>
	 */
	private static function events( $from = '' ): array {
		$out = array();
		foreach ( Db::events() as $e ) {
			if ( ( Event::is_listed( $e ) || ( $from === $e['remote_id'] && Event::is_visible( $e ) ) ) && ! Event::is_over( $e ) ) {
				$out[ $e['remote_id'] ] = $e['title'] . ' (' . Event::range_label( $e ) . ')';
			}
		}
		return $out;
	}

	public static function get( array $in ): array {
		return self::form_view( array( 'w_event' => is_string( $in[ self::EVENT ] ?? null ) ? $in[ self::EVENT ] : '' ) );
	}

	private static function form_view( array $in, string $message = '', array $errors = array(), int $http = 200 ): array {
		$events = self::events( $in['w_event'] ?? '' );
		if ( 1 === count( $events ) && '' === ( $in['w_event'] ?? '' ) ) {
			$in['w_event'] = (string) array_key_first( $events );
		}
		$events += array( self::OTHER => __( 'Andere Veranstaltung', 'leiterrunde-anmeldung' ) );
		Form::fill_with( $in, $errors );
		return Sheet::view(
			self::label(),
			Sheet::message( $message )
			. '<p class="lranm-lead">' . esc_html(
				/* translators: %d: Tage */
				sprintf( __( 'Hier kannst du eine Anmeldung bis %d Tage nach dem Absenden widerrufen, ohne Gründe zu nennen. Danach geben wir deine Erklärung an das Team weiter, das sich bei dir meldet.', 'leiterrunde-anmeldung' ), self::DAYS )
			) . '</p>'
			. Sheet::open_form( self::url(), array() ) . Sheet::trap() . '<div class="lranm-grid">'
			. Form::field( 'w_name', __( 'Dein Name', 'leiterrunde-anmeldung' ), array( 'max' => 255, 'autocomplete' => 'name' ) )
			. Form::field( 'w_email', __( 'E-Mail-Adresse, mit der ihr angemeldet seid', 'leiterrunde-anmeldung' ), array( 'type' => 'email', 'max' => 191, 'autocomplete' => 'email', 'hint' => __( 'Hierhin schicken wir die Empfangsbestätigung.', 'leiterrunde-anmeldung' ) ) )
			. ( count( $events ) > 1 ? Form::field( 'w_event', __( 'Veranstaltung', 'leiterrunde-anmeldung' ), array( 'type' => 'select', 'options' => array_map( 'strval', array_keys( $events ) ), 'labels' => $events ) ) : '' )
			. Form::field( 'w_child', __( 'Wer ist angemeldet?', 'leiterrunde-anmeldung' ), array( 'max' => 255, 'hint' => __( 'Vor- und Nachname, bei mehreren mit Komma.', 'leiterrunde-anmeldung' ) ) )
			. '</div>' . Form::submit( self::confirm_label() ) . '</form>',
			$http
		);
	}

	public static function post( array $in ): array {
		if ( ! Controller::same_origin() ) {
			return self::form_view( array(), __( 'Ungültige Anfrage.', 'leiterrunde-anmeldung' ), array(), 400 );
		}
		$err  = array();
		$data = array();
		foreach ( array( 'name', 'child' ) as $k ) {
			$v = Input::text( $in[ "w_$k" ] ?? null, 255 );
			if ( null === $v || ! preg_match( '/\p{L}/u', $v ) ) {
				$err[ "w_$k" ] = __( 'Bitte ausfüllen.', 'leiterrunde-anmeldung' );
			} elseif ( Input::has_link( $v ) ) {
				$err[ "w_$k" ] = __( 'Bitte nur den Namen eingeben.', 'leiterrunde-anmeldung' );
			}
			$data[ $k ] = (string) $v;
		}
		$data['email'] = mb_strtolower( (string) Input::text( $in['w_email'] ?? null, Input::LIMITS['email'] ) );
		if ( ! is_email( $data['email'] ) ) {
			$err['w_email'] = __( 'Bitte eine gültige E-Mail-Adresse angeben.', 'leiterrunde-anmeldung' );
		}
		$events = self::events( $in['w_event'] ?? '' );
		$id     = is_string( $in['w_event'] ?? null ) ? $in['w_event'] : '';
		if ( $events && ! isset( $events[ $id ] ) && self::OTHER !== $id ) {
			$err['w_event'] = __( 'Bitte wählen.', 'leiterrunde-anmeldung' );
		}
		if ( $err ) {
			return self::form_view( $in, __( 'Bitte prüfe die markierten Felder.', 'leiterrunde-anmeldung' ), $err, 422 );
		}
		$event         = isset( $events[ $id ] ) ? Db::event( $id ) : null;
		$data['event'] = $event ? $event['title'] : __( 'Andere Veranstaltung', 'leiterrunde-anmeldung' );
		$data['range'] = $event ? Event::range_label( $event ) : '';
		$ip            = ClientIp::bucket();
		// Je Adresse eng: Die Bestätigung geht an ein Postfach, das hier jeder eintragen kann.
		$rules = array( array( "withdraw|$ip", 10, 10 * MINUTE_IN_SECONDS ), array( "withdraw-day|$ip", 40, DAY_IN_SECONDS ), array( 'withdraw-mail|' . $data['email'], 5, DAY_IN_SECONDS ) );
		if ( ! empty( $in['lranm_hp_url'] ) || ! RateLimiter::hit( $rules ) ) {
			return self::form_view( $in, self::fallback( __( 'Zu viele Versuche.', 'leiterrunde-anmeldung' ) ), array(), 429 );
		}
		$data['match'] = $event ? self::match( $data, $event ) : '';
		$at            = self::record( 'withdrawn', $data );
		if ( ! $at ) {
			return self::form_view( $in, self::fallback( __( 'Das hat gerade nicht geklappt.', 'leiterrunde-anmeldung' ) ), array(), 500 );
		}
		return Sheet::view(
			__( 'Dein Widerruf ist angekommen', 'leiterrunde-anmeldung' ),
			'<p class="lranm-lead">' . esc_html__( 'Eine Empfangsbestätigung kommt per E-Mail. Das Team kümmert sich um den Rest.', 'leiterrunde-anmeldung' ) . '</p>'
			. '<p class="lranm-receipt">' . esc_html( self::content( $data, $at ) ) . '</p>'
		);
	}

	/** Der Widerruf muss auch bei einer Störung möglich bleiben. */
	private static function fallback( string $text ): string {
		$mail = Settings::contact_email();
		return $text . ' ' . ( is_email( $mail )
			/* translators: %s: E-Mail-Adresse */
			? sprintf( __( 'Schick deinen Widerruf bitte per E-Mail an %s.', 'leiterrunde-anmeldung' ), $mail )
			: __( 'Bitte versuche es später noch einmal.', 'leiterrunde-anmeldung' ) );
	}

	/** Hinweis nur für das Team; auf der Website steht davon nichts. */
	private static function match( array $data, array $event ): string {
		$norm  = static fn( string $v ): string => trim( (string) preg_replace( '/[^\p{L}]+/u', ' ', mb_strtolower( $v ) ) );
		$child = $norm( $data['child'] );
		foreach ( Db::regs_by_email( $data['email'] ) as $r ) {
			if ( $r['event_remote_id'] === $event['remote_id'] && ! in_array( $r['status'], array( 'cancelled', 'deleted' ), true ) && '' !== $norm( $r['child_name'] ) && str_contains( " $child ", ' ' . $norm( $r['child_name'] ) . ' ' ) ) {
				/* translators: 1: Name, 2: Datum, 3: Datum */
				return sprintf( __( 'Dazu passt die Anmeldung von %1$s vom %2$s. Die 14 Tage enden am %3$s.', 'leiterrunde-anmeldung' ), $r['child_name'], self::day( (int) $r['created_at'] ), self::day( (int) $r['created_at'], self::DAYS ) );
			}
		}
		return '';
	}

	private static function day( int $time, int $plus = 0 ): string {
		return ( new \DateTimeImmutable( "@$time" ) )->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) )->modify( "+$plus days" )->format( 'd.m.Y' );
	}

	/* --------------------------------------------------------------- E-Mails */

	/**
	 * Erklärung sichern und beide E-Mails senden.
	 *
	 * @param string $kind withdrawn (Formular) | cancelled (auf der Familienseite storniert) | asked (dort angefragt).
	 * @return int Zeitpunkt des Eingangs, 0 wenn nichts gespeichert wurde.
	 */
	public static function record( string $kind, array $data ): int {
		$now  = time();
		$data = array_map( static fn( $v ) => is_string( $v ) ? trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', $v ) ) : $v, $data );
		$id  = Db::notice_insert( Crypto::encrypt( (string) wp_json_encode( array( 'kind' => $kind, 'at' => $now ) + $data ) ), $now + Mailer::LEASE );
		if ( ! $id ) {
			return 0;
		}
		self::send( Db::notice( $id ) );
		return $now;
	}

	/** Offene E-Mails nachholen. */
	public static function dispatch_due( int $until ): void {
		foreach ( Db::notices_due( time() ) as $row ) {
			if ( time() > $until ) {
				return;
			}
			if ( Db::notice_claim( (int) $row['id'], (int) $row['next_at'], time() + Mailer::LEASE ) ) {
				self::send( $row );
			}
		}
	}

	private static function send( ?array $row ): void {
		$data = $row ? json_decode( (string) Crypto::decrypt( $row['payload_enc'] ), true ) : null;
		if ( ! $row || ! is_array( $data ) ) {
			return;
		}
		$n      = (int) $row['attempts'] + 1;
		$family = (int) $row['sent_family'] || Mailer::notice( $data['email'], ...array( ...self::family_mail( $data ), true ) );
		$team   = (int) $row['sent_team'] || Mailer::notice( self::team(), ...array( ...self::team_mail( $data ), false ) );
		if ( ! $family || ! $team ) {
			Diagnostics::failure( 'mail', 'withdrawal', 0, 'wp_mail_failed', '' );
		}
		if ( $team && ( $family || $n >= self::TRIES ) ) {
			Db::notice_delete( (int) $row['id'] );
			return;
		}
		Db::notice_update( (int) $row['id'], array( 'sent_family' => (int) $family, 'sent_team' => (int) $team, 'attempts' => $n, 'next_at' => time() + Registrar::backoff( min( $n, self::TRIES ) ) ) );
	}

	private static function team(): string {
		return is_email( Settings::contact_email() ) ? Settings::contact_email() : Settings::ops_email();
	}

	/** Inhalt der Erklärung mit Datum und Uhrzeit des Eingangs. */
	private static function content( array $d, int $at ): string {
		$time = ( new \DateTimeImmutable( "@$at" ) )->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) );
		return __( 'Veranstaltung: ', 'leiterrunde-anmeldung' ) . $d['event'] . ( '' !== $d['range'] ? ', ' . $d['range'] : '' )
			. "\n" . __( 'Angemeldet: ', 'leiterrunde-anmeldung' ) . $d['child']
			. "\n" . __( 'Von: ', 'leiterrunde-anmeldung' ) . $d['name'] . ', ' . $d['email']
			/* translators: 1: Datum, 2: Uhrzeit */
			. "\n" . sprintf( __( 'Eingegangen: %1$s um %2$s Uhr', 'leiterrunde-anmeldung' ), $time->format( 'd.m.Y' ), $time->format( 'H:i:s' ) );
	}

	/** @return array{0:string,1:string} Betreff und Text */
	private static function family_mail( array $d ): array {
		$texts = array(
			'withdrawn' => array( __( 'Widerruf erhalten: %s', 'leiterrunde-anmeldung' ), __( 'wir haben diesen Widerruf erhalten:', 'leiterrunde-anmeldung' ), __( 'Diese E-Mail bestätigt den Eingang. Das Team kümmert sich um die Anmeldung und meldet sich, wenn etwas unklar ist.', 'leiterrunde-anmeldung' ) . "\n\n" . __( 'Du hast nichts widerrufen? Dann antworte bitte auf diese E-Mail.', 'leiterrunde-anmeldung' ) ),
			'cancelled' => array( __( 'Anmeldung storniert: %s', 'leiterrunde-anmeldung' ), __( 'die Anmeldung ist storniert:', 'leiterrunde-anmeldung' ), ( ! empty( $d['paid'] ) ? __( 'Der Beitrag war schon bezahlt. Das Team meldet sich deswegen bei dir.', 'leiterrunde-anmeldung' ) . "\n\n" : '' ) . __( 'Das warst du nicht? Dann antworte bitte gleich auf diese E-Mail.', 'leiterrunde-anmeldung' ) ),
			'asked'     => array( __( 'Anfrage zur Abmeldung: %s', 'leiterrunde-anmeldung' ), __( 'wir haben deine Anfrage zur Abmeldung erhalten:', 'leiterrunde-anmeldung' ), __( 'Das Team meldet sich bei dir. Bis dahin bleibt die Anmeldung bestehen.', 'leiterrunde-anmeldung' ) ),
		)[ $d['kind'] ];
		return array( sprintf( $texts[0], $d['event'] ), __( 'Hallo,', 'leiterrunde-anmeldung' ) . "\n\n" . $texts[1] . "\n\n" . self::content( $d, $d['at'] ) . "\n\n" . $texts[2] );
	}

	/** @return array{0:string,1:string} Betreff und Text */
	private static function team_mail( array $d ): array {
		$texts = array(
			'withdrawn' => array(
				__( 'Widerruf: %s', 'leiterrunde-anmeldung' ),
				__( 'über die Website ist ein Widerruf eingegangen. Storniert ist noch nichts, das macht ihr in Nextcloud.', 'leiterrunde-anmeldung' ),
				'' !== ( $d['match'] ?? '' )
					? $d['match']
					: __( 'Achtung: Auf der Website haben wir dazu keine passende Anmeldung gefunden. Das Formular kann jeder ausfüllen. Fragt vor dem Stornieren bei der Familie nach, über die Kontaktdaten in Nextcloud.', 'leiterrunde-anmeldung' ),
			),
			'cancelled' => array( __( 'Storniert: %s', 'leiterrunde-anmeldung' ), __( 'eine Familie hat ihre Anmeldung auf der Website selbst storniert. In Nextcloud ist das schon eingetragen.', 'leiterrunde-anmeldung' ), ! empty( $d['paid'] ) ? __( 'Der Beitrag war schon bezahlt. Bitte kümmert euch um die Rückzahlung.', 'leiterrunde-anmeldung' ) : '' ),
			'asked'     => array( __( 'Abmeldung angefragt: %s', 'leiterrunde-anmeldung' ), __( 'eine Familie möchte ihr Kind abmelden, die 14 Tage sind aber vorbei. Bitte meldet euch bei ihr. Storniert ist noch nichts.', 'leiterrunde-anmeldung' ), ! empty( $d['paid'] ) ? __( 'Der Beitrag ist schon bezahlt.', 'leiterrunde-anmeldung' ) : '' ),
		)[ $d['kind'] ];
		return array( sprintf( $texts[0], $d['event'] ), __( 'Hallo,', 'leiterrunde-anmeldung' ) . "\n\n" . $texts[1] . "\n\n" . self::content( $d, $d['at'] ) . ( '' !== $texts[2] ? "\n\n" . $texts[2] : '' ) );
	}
}
