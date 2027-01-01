<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holt Änderungen an Anmeldungen aus Nextcloud und merkt sie für die Mails vor.
 *
 * Nextcloud gibt nach einer Änderung einen Hinweis; ohne ihn findet sie der Cron.
 */
final class Changes {

	const HOOK       = 'lranm_changes';
	const OPTION     = 'lranm_changes_cursor';
	const PAGES      = 20; // Seiten zu 200 Anmeldungen je Lauf.
	const GATHER     = 5; // Sekunden warten, damit Geschwister in dieselbe Mail kommen.
	const REG_DELAY  = 10 * MINUTE_IN_SECONDS;
	const EVENT_DELAY = 30 * MINUTE_IN_SECONDS;
	const EVENT_KEYS = array( 'start_date', 'end_date', 'location' );

	/** Beim Einrichten merken, ab wann Änderungen gemeldet werden. */
	public static function install(): void {
		add_option( self::OPTION, array( 'from' => time() ), '', false );
	}

	/** Hinweis von Nextcloud: gleich im Hintergrund abholen. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
		spawn_cron();
	}

	public static function run(): void {
		if ( wp_doing_cron() ) {
			sleep( self::GATHER );
		}
		if ( Notices::pending() || ! Notices::reliable() ) {
			Notices::work();
		}
		Mailer::dispatch_due( time() + 45 );
	}

	/** @return string[]|null Veranstaltungen mit Änderungen; null, wenn Nextcloud nicht (vollständig) geantwortet hat. */
	public static function fetch(): ?array {
		$events = array();
		if ( ! Settings::nc_can( 'registration_changes' ) ) {
			return $events;
		}
		$c = get_option( self::OPTION );
		$c = ( is_array( $c ) ? $c : array() ) + array( 'since' => 0, 'after_id' => 0, 'from' => time() );
		if ( 0 === $c['since'] ) {
			$c['from'] = max( $c['from'], time() - DAY_IN_SECONDS );
		}
		for ( $i = 0; $i < self::PAGES; $i++ ) {
			$res = Client::call( array( 'action' => 'registration_changes', 'changes' => array( 'since' => $c['since'], 'after_id' => $c['after_id'], 'manual' => true ) ), true, 1 );
			$d   = $res['data'];
			if ( ! $res['ok'] || ! is_array( $d['registrations'] ?? null ) || ! is_int( $d['since'] ?? null ) || ! is_int( $d['after_id'] ?? null ) || ! is_bool( $d['more'] ?? null ) ) {
				return null;
			}
			foreach ( $d['registrations'] as $change ) {
				self::apply( $change, $c['from'] );
				if ( is_string( $change['event_id'] ?? null ) ) {
					$events[ $change['event_id'] ] = $change['event_id'];
				}
			}
			$c = array( 'since' => $d['since'], 'after_id' => $d['after_id'] ) + $c;
			update_option( self::OPTION, $c, false );
			if ( ! $d['more'] ) {
				return array_values( $events );
			}
		}
		return null; // Rest beim nächsten Mal.
	}

	/** @param int $from Für frühere Änderungen, von vor der Einrichtung, kommt keine Mail mehr. */
	private static function apply( $change, int $from ): void {
		$row    = is_array( $change ) && is_string( $change['id'] ?? null ) ? Db::reg( $change['id'] ) : null;
		$silent = (int) ( $change['changed_at'] ?? 0 ) < $from;
		if ( ! $row && ! $silent && is_array( $change ) && isset( $change['manual'] ) ) {
			Registrar::import( $change );
			return;
		}
		// Noch nicht übertragene Anmeldungen bekommen ihren Stand mit der Antwort darauf,
		// vorgemerkte mit altem Stand wie bisher über die Statusabfrage.
		if ( ! $row || $row['event_remote_id'] !== ( $change['event_id'] ?? null )
			|| ! in_array( $row['status'], $silent ? array( 'active', 'cancelled' ) : array( 'active', 'cancelled', 'pending' ), true ) ) {
			return;
		}
		$update = Registrar::remote_update( $row, $change );
		if ( null === $update ) {
			return;
		}
		if ( $silent ) {
			$update = array_merge( $update, array( 'mail_confirmed' => 2, 'mail_cancelled' => 2, 'mail_paid' => 2, 'mail_rejected' => 2, 'change_from' => null ) );
		}
		// Unveränderte Zeilen kommen regelmäßig noch einmal.
		foreach ( $update as $k => $v ) {
			if ( (string) $v !== (string) $row[ $k ] ) {
				Db::reg_update( $row['reg_id'], $update );
				if ( ( $update['mail_next_at'] ?? 0 ) > time() ) {
					wp_schedule_single_event( $update['mail_next_at'] + 5, self::HOOK, array( 'mail' ) );
				}
				return;
			}
		}
	}

	/* ------------------------------------------------------ Was ist anders? */

	/** Bisherige Werte vormerken. Der erste Stand gewinnt: Er steht in der letzten Mail. */
	public static function remember( array $row, array $old, int $delay ): array {
		$from = self::from( $row ) + $old;
		return array(
			'change_from'   => wp_json_encode( $from ),
			'change_due_at' => max( (int) $row['change_due_at'], time() + $delay ),
		);
	}

	private static function from( array $row ): array {
		$from = json_decode( (string) $row['change_from'], true );
		return is_array( $from ) ? $from : array();
	}

	/** Nach einem neuen Status steht der Preis in dessen Mail; offen bleiben nur Änderungen der Veranstaltung. */
	public static function keep_event( array $row ): ?string {
		$from = array_intersect_key( self::from( $row ), array_flip( self::EVENT_KEYS ) );
		return $from ? wp_json_encode( $from ) : null;
	}

	/** Zeitraum oder Ort geändert: für alle Angemeldeten vormerken. */
	public static function event( array $before, array $after ): void {
		$old = array();
		foreach ( self::EVENT_KEYS as $k ) {
			if ( (string) $before[ $k ] !== (string) $after[ $k ] ) {
				$old[ $k ] = (string) $before[ $k ];
			}
		}
		if ( ! $old || Event::is_over( $after ) ) {
			return;
		}
		foreach ( Db::regs_by_event( $before['remote_id'] ) as $row ) {
			if ( in_array( $row['status'], array( 'active', 'pending', 'queued', 'sending' ), true ) ) {
				Db::reg_update( $row['reg_id'], self::remember( $row, $old, self::EVENT_DELAY ) );
			}
		}
	}

	/** Zeilen für die Mail; leer, wenn alles wieder wie vorher ist. */
	public static function event_lines( array $row, array $event ): array {
		$from  = self::from( $row );
		$old   = array_merge( $event, array_intersect_key( $from, array_flip( self::EVENT_KEYS ) ) );
		$lines = array();
		if ( Event::range_label( $old ) !== Event::range_label( $event ) ) {
			$lines[] = self::line( __( 'Zeitraum', 'leiterrunde-anmeldung' ), Event::range_label( $event ), Event::range_label( $old ) );
		}
		if ( $old['location'] !== $event['location'] ) {
			$lines[] = self::line( __( 'Ort', 'leiterrunde-anmeldung' ), $event['location'], $old['location'] );
		}
		return $lines;
	}

	/** Änderungen an dieser einen Anmeldung. */
	public static function reg_lines( array $row, array $event ): array {
		$from  = self::from( $row );
		$lines = array();
		if ( isset( $from['ticket'] ) && Ticket::label( $event, $from['ticket'] ) !== Ticket::label( $event, $row['ticket'] ) ) {
			$lines[] = self::line( __( 'Ticket', 'leiterrunde-anmeldung' ), Ticket::label( $event, $row['ticket'] ), Ticket::label( $event, $from['ticket'] ) );
		}
		if ( isset( $from['price'] ) && round( (float) $from['price'], 2 ) !== round( Event::price( $row, $event ), 2 ) ) {
			$lines[] = self::line( __( 'Teilnahmebeitrag', 'leiterrunde-anmeldung' ), Ticket::money( Event::price( $row, $event ) ), Ticket::money( (float) $from['price'] ) );
		}
		if ( isset( $from['payment_state'] ) && $from['payment_state'] !== $row['payment_state'] ) {
			if ( 'waived' === $row['payment_state'] ) {
				$lines[] = __( 'Zahlung: Der Teilnahmebeitrag ist erlassen, du musst nichts bezahlen.', 'leiterrunde-anmeldung' );
			} elseif ( 'open' === $row['payment_state'] ) {
				$lines[] = __( 'Zahlung: Der Teilnahmebeitrag ist wieder offen.', 'leiterrunde-anmeldung' );
			}
		}
		return $lines;
	}

	private static function line( string $label, string $new, string $old ): string {
		$clean = static fn( string $v ): string => '' === trim( $v ) ? __( 'noch offen', 'leiterrunde-anmeldung' ) : trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', $v ) );
		/* translators: 1: Bezeichnung, 2: neuer Wert, 3: bisheriger Wert */
		return sprintf( __( '%1$s: %2$s (bisher %3$s)', 'leiterrunde-anmeldung' ), $label, $clean( $new ), $clean( $old ) );
	}
}
