<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Benachrichtigungen von Nextcloud statt häufiger Nachfragen.
 *
 * Nextcloud hält jede Änderung in einer Warteschlange, bis diese Website den Empfang bestätigt,
 * und meldet sich auch ohne Änderung einmal am Tag. Empfangenes bleibt hier vorgemerkt, bis es
 * abgeholt ist. Solange Meldungen ankommen, fragt die Website nur noch stündlich nach. Bleiben sie
 * aus, etwa weil eine Firewall sie abweist oder die App älter ist, fragt sie so oft wie früher.
 */
final class Notices {

	const OPTION  = 'lranm_notices';
	const TRUST   = 26 * HOUR_IN_SECONDS; // Etwas mehr als die tägliche Meldung.
	const RELAXED = 55 * MINUTE_IN_SECONDS; // Etwas kürzer als jeder vierte Cron-Lauf.

	const LOG_MAX = 20;

	/** @return array{heard:int,checked:int,pending:string,events:int[],log:array} */
	private static function state(): array {
		$s = get_option( self::OPTION, array() );
		return array_merge( array( 'heard' => 0, 'checked' => 0, 'pending' => '', 'events' => array(), 'log' => array(), 'source' => array() ), is_array( $s ) ? $s : array() );
	}

	private static function save( array $change ): void {
		update_option( self::OPTION, $change + self::state(), false );
	}

	/** Meldung vormerken. Die Antwort darauf ist die Empfangsbestätigung. */
	public static function receive( array $p ): void {
		$deleted = 0;
		foreach ( array_slice( is_array( $p['deleted_registrations'] ?? null ) ? $p['deleted_registrations'] : array(), 0, 500 ) as $id ) {
			if ( is_string( $id ) && Db::reg( $id ) ) {
				Db::reg_set_deleted( $id );
				++$deleted;
			}
		}
		$events = array_filter( is_array( $p['events'] ?? null ) ? $p['events'] : array(), 'is_int' );
		$log    = array( 'at' => time(), 'events' => count( $events ), 'deleted' => $deleted, 'ack' => true === ( $p['ack'] ?? null ) );
		$change = array(
			'log'     => array_slice( array_merge( array( $log ), self::state()['log'] ), 0, self::LOG_MAX ),
			'pending' => Diagnostics::random( 12 ),
			'events'  => array_slice( array_values( array_unique( array_merge( self::state()['events'], $events ) ) ), 0, 500 ),
		);
		if ( true === ( $p['ack'] ?? null ) ) { // App ab 0.0.54 wiederholt, was nicht ankam.
			$change['heard'] = time();
		}
		self::save( $change );
		Changes::schedule();
	}

	/** Prüft die Adresse eines signierten Aufrufs und merkt sie für die Diagnose. */
	public static function source( string $ip ): bool {
		$ok  = ClientIp::allowed( $ip, (string) Settings::get( 'allowed_ips' ) );
		$key = $ok ? 'accepted' : 'rejected';
		$s   = self::state()['source'];
		if ( ( $s[ $key ]['ip'] ?? '' ) !== $ip || $s[ $key ]['at'] < time() - HOUR_IN_SECONDS ) { // Nicht bei jedem Aufruf schreiben.
			self::save( array( 'source' => array( $key => array( 'ip' => $ip, 'at' => time() ) ) + $s ) );
		}
		return $ok;
	}

	public static function heard(): int {
		return self::state()['heard'];
	}

	public static function reliable(): bool {
		return self::heard() > time() - self::TRUST;
	}

	/** Für die Diagnose: letzte Meldungen, Vorgemerktes und letzte volle Nachfrage. */
	public static function summary(): array {
		return self::state();
	}

	public static function pending(): bool {
		return '' !== self::state()['pending'];
	}

	/** Ist die regelmäßige Nachfrage für alles wieder dran? */
	public static function due(): bool {
		return ! self::reliable() || self::state()['checked'] <= time() - self::RELAXED;
	}

	public static function checked(): void {
		self::save( array( 'checked' => time() ) );
	}

	/** Vorgemerktes abholen. Klappt das nicht, holt es der nächste Cron-Lauf. */
	public static function work(): void {
		$s       = self::state();
		$changed = Changes::fetch();
		if ( null === $changed || '' === $s['pending'] ) {
			return;
		}
		foreach ( $s['events'] as $nc_id ) {
			$changed[] = Db::event_by_nc_id( (int) $nc_id )['remote_id'] ?? null;
		}
		foreach ( array_unique( array_filter( $changed ) ) as $remote_id ) {
			$event = Db::event( $remote_id );
			if ( $event && 'error' === Flyer::refresh( $event, true ) ) {
				return;
			}
		}
		if ( self::state()['pending'] === $s['pending'] ) { // Sonst kam inzwischen eine neue Meldung.
			self::save( array( 'pending' => '', 'events' => array() ) );
		}
	}
}
