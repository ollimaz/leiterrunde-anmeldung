<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Baut die Anmelde-Payload und verarbeitet die Antwort von Nextcloud. */
final class Registrar {

	const POLL_INTERVAL  = 14 * MINUTE_IN_SECONDS; // Etwas kürzer als der 15-Minuten-Cron.
	const POLL_RELAXED   = 6 * HOUR_IN_SECONDS; // Solange Nextcloud Änderungen selbst meldet.
	const MAX_BACKOFF    = 6 * HOUR_IN_SECONDS;
	const SEND_LOCK      = 2 * MINUTE_IN_SECONDS;
	const DEDUPE_WINDOW  = DAY_IN_SECONDS;
	const PAYLOAD_MAX    = 3 * DAY_IN_SECONDS;
	const PAYMENT_STATES = array( 'open', 'paid', 'waived' );

	/**
	 * Payload aus einer festen Liste von Feldern. Kein Status, keine
	 * Zahlungsdaten, keine internen IDs aus dem Browser.
	 *
	 * @param array       $child  Aus dem serverseitigen Flow, nicht aus Schritt C.
	 * @param array       $clean  guardian, contacts, known_contacts, data, consent, consents, ticket, member, number, group (alles geprüft).
	 * @param string|null $lookup Nur aus family_verify.
	 * @param string      $booking Verbindet gemeinsam angemeldete Geschwister; der Browser kennt sie nicht.
	 */
	public static function build_payload( string $reg_id, string $event_id, array $child, array $clean, ?string $lookup, string $booking ): array {
		$g        = $clean['guardian'];
		$guardian = array();
		foreach ( array( 'name', 'email', 'phone', 'mobile', 'street', 'house_number', 'zip', 'city' ) as $k ) {
			$guardian[ $k ] = (string) ( $g[ $k ] ?? '' );
		}
		$contacts                    = $clean['contacts'] ?? array();
		$known                       = $clean['known_contacts'] ?? array();
		$first                       = array_values( array_filter( $contacts, static fn( $c ) => ! isset( $c['ref'] ) ) )[0] ?? array();
		$guardian['emergency_name']  = $first['name'] ?? '';
		$guardian['emergency_phone'] = $first['phone'] ?? '';
		if ( $contacts && ( $known || Settings::nc_can( 'emergency_contacts' ) ) ) {
			// Gespeicherte Kontakte gehen nur als Kennung zurück, ihre Nummern kennt nur Nextcloud.
			$guardian['emergency_contacts'] = array_map( static fn( $c ) => isset( $c['ref'] ) ? array( 'ref' => $c['ref'] ) : $c, $contacts );
			$removed                        = array_values( array_diff( $known, array_column( $contacts, 'ref' ) ) );
			if ( $removed ) {
				$guardian['emergency_contacts_removed'] = $removed;
			}
		}
		$registration = array(
			'id'       => $reg_id,
			'event_id' => $event_id,
			'name'     => self::child_name( $child ),
			'email'    => $guardian['email'],
			'phone'    => '' !== $guardian['mobile'] ? $guardian['mobile'] : $guardian['phone'],
			'data'     => (object) $clean['data'],
			'child'    => array(
				'first_name' => $child['first_name'],
				'last_name'  => $child['last_name'],
				'birthdate'  => $child['birthdate'],
			),
			'guardian' => $guardian,
			'consent'  => (bool) $clean['consent'],
			'ticket'   => $clean['ticket'],
			'booking_id' => $booking,
			// Zeitpunkt der Annahme hier: Eine verspätete Übertragung bleibt gültig,
			// auch wenn die Anmeldung inzwischen pausiert wurde.
			'accepted_at' => time(),
		);
		if ( ! empty( $clean['consents'] ) ) {
			$registration['consents'] = $clean['consents'];
		}
		if ( '' !== $clean['number'] ) {
			$registration['member_number'] = $clean['number'];
		}
		if ( '' !== $clean['group'] ) {
			$registration['membership_group'] = $clean['group'];
		}
		if ( null !== $lookup && '' !== $lookup ) {
			$registration['lookup_token'] = $lookup;
		}
		return array( 'action' => 'registration', 'registration' => $registration );
	}

	public static function child_name( array $child ): string {
		return trim( $child['first_name'] . ' ' . $child['last_name'] );
	}

	public static function dedupe_hash( string $event_id, array $child, string $email ): string {
		return Crypto::hash( 'dedupe', mb_strtolower( implode( '|', array( $event_id, self::child_name( $child ), $child['birthdate'], $email ) ) ) );
	}

	/**
	 * Vor dem Senden lokal anlegen. Die Payload bleibt verschlüsselt liegen,
	 * bis Nextcloud geantwortet hat, damit ein Ausfall keine Anmeldung kostet.
	 */
	public static function reserve( array $payload, array $child, ?int $lookup_expires, string $ref, float $price, ?array $documents = null ): bool {
		$r = $payload['registration'];
		return Db::reg_insert(
			array(
				'reg_id'          => $r['id'],
				'event_remote_id' => $r['event_id'],
				'child_name'      => $r['name'],
				'email'           => $r['email'],
				'status'          => 'sending',
				'ref'             => $ref,
				'booking_id'      => $r['booking_id'],
				'ticket'          => $r['ticket'],
				'price'           => number_format( $price, 2, '.', '' ),
				'dedupe_hash'     => self::dedupe_hash( $r['event_id'], $child, $r['email'] ),
				'documents'       => $documents ? wp_json_encode( $documents ) : null,
				'payload_enc'     => Crypto::encrypt( (string) wp_json_encode( array( 'payload' => $payload, 'lookup_expires' => $lookup_expires ) ) ),
				'next_run_at'     => time() + self::SEND_LOCK,
			)
		);
	}

	/** Reservierte Anmeldung senden. Immer mit derselben Anmelde-ID. */
	public static function send( string $reg_id, int $attempts ): array {
		$row    = Db::reg( $reg_id );
		$stored = $row ? json_decode( (string) Crypto::decrypt( (string) $row['payload_enc'] ), true ) : null;
		if ( ! is_array( $stored ) ) {
			// Nur möglich, wenn die WordPress-Schlüssel gewechselt wurden.
			if ( $row ) {
				Db::reg_update( $reg_id, array( 'status' => 'failed', 'payload_enc' => null ) );
				Diagnostics::failure( 'lost', 'registration', 0, 'payload_unreadable', $row['ref'] );
			}
			return array( 'ok' => false, 'transient' => false, 'code' => 0, 'error' => 'payload_unreadable' );
		}
		// Geschwister erst übertragen, wenn die Anmeldungen davor angekommen sind:
		// Nextcloud braucht sie für Familie und Geschwisterpreis.
		foreach ( Db::regs_by_booking( $row['booking_id'] ) as $other ) {
			if ( (int) $other['id'] < (int) $row['id'] && in_array( $other['status'], array( 'queued', 'sending' ), true )
				&& time() - (int) $row['created_at'] <= self::PAYLOAD_MAX ) {
				Db::reg_update( $reg_id, array( 'status' => 'queued', 'next_run_at' => (int) $other['next_run_at'] + 1 ) );
				return array( 'ok' => false, 'transient' => true, 'code' => 0, 'error' => 'waiting' );
			}
		}
		$payload = $stored['payload'];
		// JSON-Objekt erhalten, auch wenn es keine Zusatzfelder gibt.
		$payload['registration']['data'] = (object) $payload['registration']['data'];
		if ( isset( $payload['registration']['lookup_token'] ) && (int) $stored['lookup_expires'] <= time() ) {
			unset( $payload['registration']['lookup_token'] );
		}
		$res = Client::call( $payload, true, $attempts );
		if ( $res['ok'] ) {
			self::apply_created( $row, $res['data'] );
		} elseif ( $res['transient'] ) {
			$n = (int) $row['attempts'] + 1;
			if ( time() - (int) $row['created_at'] > self::PAYLOAD_MAX ) {
				Db::reg_update( $reg_id, array( 'status' => 'failed', 'payload_enc' => null, 'attempts' => $n ) );
				Diagnostics::failure( 'lost', 'registration', $res['code'], 'gave_up', $row['ref'] );
			} else {
				Db::reg_update( $reg_id, array( 'status' => 'queued', 'attempts' => $n, 'next_run_at' => time() + self::backoff( $n ) ) );
			}
		}
		return $res;
	}

	private static function apply_created( array $row, array $d ): void {
		$status = self::status( $d['status'] ?? null );
		if ( null === $status ) {
			// Ohne eindeutigen Status nie eine Zusage machen.
			$status = 'pending';
			Diagnostics::failure( 'contract', 'registration', 200, 'status_missing', $row['ref'] );
		}
		$event = Db::event( $row['event_remote_id'] );
		if ( 'active' === $status && $event && self::response_price( $d, $row, $event ) > 0 && '' === self::payment_ref( $d ) ) {
			// Aktiv, aber noch ohne Zahlungsreferenz: einmal nachfragen.
			$poll = Client::call( self::status_payload( $row ), true, 1 );
			if ( $poll['ok'] && 'active' === ( $poll['data']['status'] ?? null ) ) {
				$d = array_merge( $d, array_intersect_key( $poll['data'], array( 'payment_ref' => 1, 'payment_state' => 1 ) ) );
			}
		}
		$claim = $d['membership_claim'] ?? null;
		if ( 'invalid_group' === $claim ) {
			// Gruppenliste hier und in Nextcloud stimmen nicht überein.
			Diagnostics::failure( 'contract', 'registration', 200, 'membership_group unknown in Nextcloud', $row['ref'] );
		}
		Db::event_set_places( $row['event_remote_id'], $d );
		$token = $d['merge_token'] ?? null;
		$merge = true === ( $d['email_match'] ?? null ) && Merge::plausible( $token );
		if ( $merge ) {
			// Nextcloud nimmt beim Zusammenführen alle Geschwister mit: eine Mail je Buchung reicht.
			foreach ( Db::regs_by_booking( $row['booking_id'] ) as $other ) {
				$merge = $merge && ( $other['reg_id'] === $row['reg_id'] || ( null === $other['merge_enc'] && 0 === (int) $other['mail_merge'] ) );
			}
		}
		$nc_id = $d['registration_id'] ?? null;
		Db::reg_update(
			$row['reg_id'],
			array(
				'nc_registration_id' => is_int( $nc_id ) && $nc_id > 0 ? $nc_id : null,
				'status'             => $status,
				'waitlisted'         => self::waitlisted( $status, $d ),
				'payment_state'      => self::payment_state( $d ),
				'payment_ref'        => 'active' === $status ? self::payment_ref( $d ) : '',
				'payload_enc'        => null,
				'merge_enc'          => $merge ? Crypto::encrypt( $token ) : null,
				'attempts'           => 0,
				'next_run_at'        => self::next_poll(),
			) + self::ticket_update( $d, $row, $event )
		);
	}

	/**
	 * Vom Team in Nextcloud eingetragene Anmeldung übernehmen, damit die Familie dieselben Mails bekommt
	 * wie nach einer Anmeldung hier. Nextcloud schickt dafür nur Name und E-Mail-Adresse mit.
	 */
	public static function import( array $change ): void {
		$id      = $change['id'] ?? null;
		$m       = $change['manual'];
		$name    = is_array( $m ) && is_string( $m['name'] ?? null ) ? sanitize_text_field( $m['name'] ) : '';
		$email   = is_array( $m ) && is_string( $m['email'] ?? null ) ? trim( $m['email'] ) : '';
		$booking = is_array( $m ) && is_string( $m['booking_id'] ?? null ) ? $m['booking_id'] : '';
		$event   = is_string( $change['event_id'] ?? null ) ? Db::event( $change['event_id'] ) : null;
		if ( ! is_string( $id ) || ! preg_match( '/^nc-[a-z0-9]{12}$/D', $id ) || ! $event || Event::is_over( $event )
			|| '' === $name || mb_strlen( $name ) > 255 || ! is_email( $email ) || strlen( $email ) > 191
			|| ! preg_match( '/^[a-f0-9]{0,64}$/D', $booking ) || 'cancelled' === ( $change['status'] ?? null ) ) {
			return;
		}
		$row    = array(
			'reg_id'          => $id,
			'event_remote_id' => $event['remote_id'],
			'child_name'      => $name,
			'email'           => $email,
			'status'          => 'new',
			'waitlisted'      => 0,
			'payment_state'   => '',
			'ticket'          => '',
			'price'           => null,
			'change_from'     => null,
			'reject_at'       => 0,
			'declined'        => 0,
			'ref'             => Diagnostics::reference(),
			'booking_id'      => $booking,
			'next_run_at'     => self::next_poll(),
		);
		$update = self::remote_update( $row, $change );
		if ( null !== $update ) {
			// Geschwister kommen in derselben Antwort und damit in dieselbe Mail: nicht warten.
			Db::reg_insert( array_merge( $row, $update, array( 'mail_next_at' => 0 ) ) );
		}
	}

	/** Preis und Ticketart legt Nextcloud fest, zum Beispiel nach einer abgelehnten Mitgliedschaft. */
	private static function ticket_update( array $d, array $row, ?array $event ): array {
		$ticket = $d['ticket'] ?? null;
		$out    = array( 'member_pending' => true === ( $d['awaiting_membership'] ?? null ) || 'pending' === ( $d['membership_claim'] ?? null ) ? 1 : 0 );
		if ( is_string( $ticket ) && preg_match( '/^[a-z0-9]{1,32}$/D', $ticket ) ) {
			$out['ticket'] = $ticket;
			$out['price']  = number_format( self::response_price( $d, $row, $event ), 2, '.', '' );
		}
		return $out;
	}

	private static function response_price( array $d, array $row, ?array $event ): float {
		$p = $d['price'] ?? null;
		return is_int( $p ) || is_float( $p ) ? max( 0.0, (float) $p ) : Event::price( $row, $event ?? array( 'fee' => 0 ) );
	}

	public static function status_payload( array $row ): array {
		return array(
			'action'       => 'registration_status',
			'registration' => array(
				'id'       => $row['reg_id'],
				'event_id' => $row['event_remote_id'],
			),
		);
	}

	/** Eine vorgemerkte Anmeldung abfragen. */
	public static function poll( array $row ): void {
		$res    = Client::call( self::status_payload( $row ), true, 1 );
		$status = $res['ok'] ? self::status( $res['data']['status'] ?? null ) : null;
		if ( self::is_gone( $row, $res ) ) {
			Db::reg_set_deleted( $row['reg_id'] );
			return;
		}
		if ( null === $status ) {
			$n = (int) $row['attempts'] + 1;
			Db::reg_update( $row['reg_id'], array( 'attempts' => $n, 'next_run_at' => time() + self::backoff( $n ) ) );
			return;
		}
		Db::event_set_places( $row['event_remote_id'], $res['data'] );
		Db::reg_update( $row['reg_id'], array( 'attempts' => 0, 'next_run_at' => self::next_poll() ) + self::remote_update( $row, $res['data'] ) );
	}

	/** In Nextcloud gelöscht? Bei der Veranstaltung nur, wenn Nextcloud sie vorher kannte. */
	private static function is_gone( array $row, array $res ): bool {
		return 'unknown registration' === $res['error']
			|| ( 'unknown event' === $res['error'] && ( Db::event( $row['event_remote_id'] )['confirmed'] ?? 0 ) );
	}

	/**
	 * Den Stand einer Anmeldung vor einer Mail nachsehen. null, wenn Nextcloud nicht antwortet.
	 *
	 * @param bool $apply false: nur nachsehen, ob es sie noch gibt.
	 */
	public static function refresh( array $row, bool $apply = true ): ?array {
		$res = Client::call( self::status_payload( $row ), true, 1 );
		if ( self::is_gone( $row, $res ) ) {
			Db::reg_set_deleted( $row['reg_id'] );
		} elseif ( 'unknown action' !== $res['error'] ) { // Ältere Apps kennen die Abfrage nicht.
			$update = $res['ok'] ? self::remote_update( $row, $res['data'] ) : null;
			if ( null === $update ) {
				// Eine endgültige Absage betrifft nur diese Anmeldung: auslassen, statt alle anderen aufzuhalten.
				return $res['ok'] || $res['transient'] ? null : array( 'status' => 'deleted' );
			}
			if ( $apply ) {
				Db::reg_update( $row['reg_id'], $update );
			}
		}
		return Db::reg( $row['reg_id'] );
	}

	/**
	 * Stand aus Nextcloud in eine Tabellenzeile übersetzen und vormerken, welche Mails daraus folgen.
	 *
	 * @return array|null null ohne gültigen Status.
	 */
	public static function remote_update( array $row, array $d ): ?array {
		$status = self::status( $d['status'] ?? null );
		if ( null === $status ) {
			return null;
		}
		$update = array(
			'status'        => $status,
			'waitlisted'    => self::waitlisted( $status, $d ),
			'payment_state' => self::payment_state( $d ),
		);
		if ( 'active' === $status ) {
			$update['payment_ref'] = self::payment_ref( $d );
		}
		$event = Db::event( $row['event_remote_id'] );
		if ( isset( $d['ticket'] ) ) {
			$update += self::ticket_update( $d, $row, $event );
		}
		if ( 'paid' !== $update['payment_state'] ) {
			$update['mail_paid'] = 0;
		}
		$update  += self::reason_update( $status, $d, $row );
		$rejected = isset( $update['mail_rejected'] );
		if ( $status !== $row['status'] || $update['waitlisted'] !== (int) $row['waitlisted'] ) {
			// Neuer Stand, neue Mail. Das gilt auch, wenn es diesen Stand schon einmal gab.
			$type = 'active' === $status ? 'confirmed' : ( 'cancelled' === $status ? 'cancelled' : ( $update['waitlisted'] ? 'waitlist' : 'pending' ) );
			return array(
				'mail_' . $type => 0,
				'mail_attempts' => 0,
				// Bestätigt das Team Geschwister nacheinander, sollen sie in eine Mail.
				'mail_next_at'  => 'confirmed' === $type ? time() + Mailer::GATHER : 0,
				'change_from'   => 'cancelled' === $status ? null : Changes::keep_event( $row ),
			) + $update;
		}
		$old = array();
		if ( 'cancelled' !== $status && $event ) {
			// Den neuen Preis nach einer abgelehnten Mitgliedschaft nennt schon deren Mail.
			if ( ! $rejected && isset( $update['price'] ) && round( (float) $update['price'], 2 ) !== round( Event::price( $row, $event ), 2 ) ) {
				$old['price'] = Event::price( $row, $event );
			}
			if ( ! $rejected && isset( $update['ticket'] ) && '' !== $row['ticket'] && $update['ticket'] !== $row['ticket'] ) {
				$old['ticket'] = $row['ticket'];
			}
			$paid = '' === $row['payment_state'] ? 'open' : $row['payment_state'];
			if ( 'active' === $status && '' !== $update['payment_state'] && $update['payment_state'] !== $paid ) {
				$old['payment_state'] = $paid;
			}
		}
		return $old ? $update + Changes::remember( $row, $old, Changes::REG_DELAY ) : $update;
	}

	/**
	 * Gründe des Teams übernehmen. Ältere Apps senden sie nicht, dann bleibt alles, wie es ist.
	 * Ein neuer Zeitpunkt der Ablehnung heißt: Die Familie weiß noch nichts davon.
	 */
	private static function reason_update( string $status, array $d, array $row ): array {
		$out = array( 'declined' => 'cancelled' === $status && true === ( $d['declined'] ?? null ) ? 1 : 0 );
		if ( array_key_exists( 'cancel_reason', $d ) ) {
			$out['cancel_reason'] = 'cancelled' === $status ? self::reason( $d['cancel_reason'] ) : null;
		}
		if ( ! array_key_exists( 'membership_rejection', $d ) ) {
			return $out;
		}
		$r  = $d['membership_rejection'];
		$at = is_array( $r ) && is_int( $r['at'] ?? null ) ? max( 0, $r['at'] ) : 0;
		$out['reject_at']     = $at;
		$out['reject_reason'] = $at ? self::reason( $r['reason'] ?? null ) : null;
		if ( $at && $at !== (int) $row['reject_at'] && 'cancelled' !== $status ) {
			// Kurz warten: So kommen Geschwister in eine Mail, und ein Versehen lässt sich noch zurücknehmen.
			$out += array( 'mail_rejected' => 0, 'mail_attempts' => 0, 'mail_next_at' => time() + Mailer::GATHER );
		}
		return $out;
	}

	private static function reason( $v ): ?string {
		$v = is_string( $v ) ? mb_substr( sanitize_textarea_field( $v ), 0, 500 ) : '';
		return '' === $v ? null : $v;
	}

	private static function next_poll(): int {
		return time() + ( Notices::reliable() ? self::POLL_RELAXED : self::POLL_INTERVAL );
	}

	public static function backoff( int $attempt ): int {
		return (int) min( self::MAX_BACKOFF, 5 * MINUTE_IN_SECONDS * ( 2 ** min( 10, max( 0, $attempt - 1 ) ) ) );
	}

	private static function status( $v ): ?string {
		return in_array( $v, array( 'active', 'pending', 'cancelled' ), true ) ? $v : null;
	}

	/** Nextcloud meldet die Warteliste als „pending“ mit Zusatz: kein Platz, nichts zu bezahlen. */
	private static function waitlisted( string $status, array $d ): int {
		return 'pending' === $status && true === ( $d['waitlisted'] ?? null ) ? 1 : 0;
	}

	private static function payment_state( array $d ): string {
		return in_array( $d['payment_state'] ?? null, self::PAYMENT_STATES, true ) ? $d['payment_state'] : '';
	}

	private static function payment_ref( array $d ): string {
		$v = $d['payment_ref'] ?? null;
		return is_string( $v ) && mb_strlen( $v ) <= 200 ? sanitize_text_field( $v ) : '';
	}

	/** Zahlungshinweise nur bei bestätigter Anmeldung mit offener Zahlung. */
	public static function payment_due( array $row, array $event ): bool {
		return 'active' === $row['status']
			&& Event::price( $row, $event ) > 0
			&& '' !== $row['payment_ref']
			&& ! in_array( $row['payment_state'], array( 'paid', 'waived' ), true );
	}
}
