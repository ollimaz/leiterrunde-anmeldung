<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Cron alle 15 Minuten: offene Übermittlungen, Statusabfrage, Mails, Flyer, Löschung. */
final class Poller {

	const HOOK   = 'lranm_cron';
	const BUDGET = 45; // Sekunden je Lauf.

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
		foreach ( Db::regs_mail_due( time(), 50 ) as $row ) {
			if ( time() - $start > self::BUDGET ) {
				break;
			}
			Mailer::dispatch( $row['reg_id'] );
		}
		// Zuletzt, damit Flyer nie Anmeldungen oder Mails aufhalten.
		foreach ( Db::events() as $event ) {
			if ( time() - $start > self::BUDGET ) {
				break;
			}
			if ( in_array( Flyer::refresh( $event ), array( 'error', 'unsupported' ), true ) ) {
				break; // Nextcloud antwortet nicht oder kennt den Abruf nicht: nächster Lauf.
			}
		}
	}
}
