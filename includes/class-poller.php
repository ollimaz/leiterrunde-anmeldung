<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Cron alle 15 Minuten: offene Übermittlungen, Statusabfrage, Mails, Flyer, Löschung. */
final class Poller {

	const HOOK   = 'lranm_cron';
	const BUDGET = 45; // Sekunden je Lauf.
	const PAST   = 5; // Vergangene Veranstaltungen je Lauf.

	public static function schedules( $schedules ) {
		$schedules['lranm_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Alle 15 Minuten (Leiterrunde Anmeldung)', 'leiterrunde-anmeldung' ),
		);
		return $schedules;
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'lranm_15min', self::HOOK );
		}
	}

	public static function run(): void {
		$start = time();
		// Zuerst löschen, damit nach Ende der Frist nicht mehr abgefragt wird.
		Db::purge( $start, Settings::retention_seconds() );
		OldAccount::prune();
		foreach ( Db::regs_due( $start, 200 ) as $row ) {
			if ( time() - $start > self::BUDGET ) {
				break;
			}
			// Zeile reservieren, falls zwei Cron-Läufe gleichzeitig arbeiten.
			if ( ! Db::reg_claim( $row['reg_id'], 'next_run_at', (int) $row['next_run_at'], time() + 5 * MINUTE_IN_SECONDS ) ) {
				continue;
			}
			if ( 'pending' === $row['status'] ) {
				Registrar::poll( $row );
				continue;
			}
			$res = Registrar::send( $row['reg_id'], 1 );
			if ( ! $res['ok'] && ! $res['transient'] && 'payload_unreadable' !== $res['error'] ) {
				Db::reg_update( $row['reg_id'], array( 'status' => 'failed', 'payload_enc' => null ) );
				Diagnostics::failure( 'lost', 'registration', $res['code'], $res['error'], $row['ref'] );
			}
		}
		$full = Notices::due();
		if ( $full || Notices::pending() ) {
			Notices::work();
		}
		Withdrawal::dispatch_due( $start + self::BUDGET );
		Mailer::dispatch_due( $start + self::BUDGET );
		if ( ! $full ) {
			return; // Nextcloud meldet Änderungen selbst, die Nachfrage reicht einmal je Stunde.
		}
		Notices::checked();
		// Zuletzt, damit Flyer und Löschungen nie Anmeldungen oder Mails aufhalten.
		$events = Db::events();
		$past   = array_values( array_filter( $events, static fn( $e ) => Event::is_visible( $e ) && Event::is_over( $e ) ) );
		$groups = max( 1, (int) ceil( count( $past ) / self::PAST ) );
		$ask    = array(); // Vergangene ändern sich selten: reihum einige je Lauf.
		foreach ( $past as $i => $event ) {
			if ( intdiv( $start, Notices::reliable() ? HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS ) % $groups === $i % $groups ) {
				$ask[] = $event['remote_id'];
			}
		}
		foreach ( $events as $event ) {
			if ( time() - $start > self::BUDGET ) {
				break;
			}
			if ( in_array( Flyer::refresh( $event, in_array( $event['remote_id'], $ask, true ) ), array( 'error', 'unsupported' ), true ) ) {
				break; // Nextcloud antwortet nicht oder kennt den Abruf nicht: nächster Lauf.
			}
		}
	}
}
