<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Baut die Anmelde-Payload und verarbeitet die Antwort von Nextcloud. */
final class Registrar {

	const POLL_INTERVAL  = 14 * MINUTE_IN_SECONDS; // Etwas kürzer als der 15-Minuten-Cron.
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
	 * @param array       $clean  guardian, data, consent, ticket, member, number, group (alles geprüft).
	 * @param string|null $lookup Nur aus family_verify.
	 * @param string      $booking Verbindet gemeinsam angemeldete Geschwister; der Browser kennt sie nicht.
	 */
	public static function build_payload( string $reg_id, string $event_id, array $child, array $clean, ?string $lookup, string $booking ): array {
		$g        = $clean['guardian'];
		$guardian = array();
		foreach ( array( 'name', 'email', 'phone', 'mobile', 'street', 'house_number', 'zip', 'city', 'emergency_name', 'emergency_phone' ) as $k ) {
			$guardian[ $k ] = (string) ( $g[ $k ] ?? '' );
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
	public static function reserve( array $payload, array $child, ?int $lookup_expires, string $ref, float $price ): bool {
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
				'next_run_at'        => time() + self::POLL_INTERVAL,
			) + self::ticket_update( $d, $row, $event )
		);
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
		if ( null === $status ) {
			$n = (int) $row['attempts'] + 1;
			Db::reg_update( $row['reg_id'], array( 'attempts' => $n, 'next_run_at' => time() + self::backoff( $n ) ) );
			return;
		}
		$update = array(
			'status'        => $status,
			'waitlisted'    => self::waitlisted( $status, $res['data'] ),
			'payment_state' => self::payment_state( $res['data'] ),
			'attempts'      => 0,
			'next_run_at'   => time() + self::POLL_INTERVAL,
		);
		if ( 'active' === $status ) {
			$update['payment_ref'] = self::payment_ref( $res['data'] );
		}
		Db::event_set_places( $row['event_remote_id'], $res['data'] );
		if ( $status !== $row['status'] || $update['waitlisted'] !== (int) $row['waitlisted'] ) {
			$update['mail_attempts'] = 0;
			$update['mail_next_at']  = 0;
		}
		if ( isset( $res['data']['ticket'] ) ) {
			$update += self::ticket_update( $res['data'], $row, Db::event( $row['event_remote_id'] ) );
		}
		Db::reg_update( $row['reg_id'], $update );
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
