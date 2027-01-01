<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Eigene Tabellen (siehe README, „Speicherung“). Zeitstempel sind Unix-Zeit.
 *
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
 */
final class Db {

	const VERSION = '3.21.0';
	const OPTION  = 'lranm_db_version';

	/** Zusatz für isolierte Testtabellen. */
	public static string $suffix = '';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'lranm_' . self::$suffix . $name;
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$e = self::table( 'events' );
		dbDelta(
			"CREATE TABLE {$e} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			nc_id bigint(20) unsigned NOT NULL,
			remote_id varchar(64) NOT NULL,
			title varchar(255) NOT NULL,
			description longtext NULL,
			start_date varchar(10) NOT NULL DEFAULT '',
			end_date varchar(10) NOT NULL DEFAULT '',
			location varchar(255) NOT NULL DEFAULT '',
			fee decimal(12,2) NULL,
			capacity int(10) unsigned NULL,
			reg_deadline varchar(10) NOT NULL DEFAULT '',
			reg_fields longtext NULL,
			event_type varchar(100) NOT NULL DEFAULT '',
			audience varchar(20) NOT NULL DEFAULT '',
			presale text NULL,
			options longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'published',
			hidden tinyint(1) NOT NULL DEFAULT 0,
			confirmed tinyint(1) NOT NULL DEFAULT 0,
			free_places int(10) unsigned NULL,
			waitlist tinyint(1) NOT NULL DEFAULT 0,
			flyer_sha varchar(64) NOT NULL DEFAULT '',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY nc_id (nc_id),
			UNIQUE KEY remote_id (remote_id),
			KEY post_id (post_id)
			) {$c};"
		);
		$r = self::table( 'registrations' );
		dbDelta(
			"CREATE TABLE {$r} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reg_id varchar(64) NOT NULL,
			event_remote_id varchar(64) NOT NULL,
			nc_registration_id bigint(20) unsigned NULL,
			child_name varchar(255) NOT NULL DEFAULT '',
			email varchar(191) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'sending',
			payment_state varchar(20) NOT NULL DEFAULT '',
			payment_ref varchar(200) NOT NULL DEFAULT '',
			ref varchar(20) NOT NULL DEFAULT '',
			dedupe_hash varchar(64) NOT NULL DEFAULT '',
			member_pending tinyint(1) NOT NULL DEFAULT 0,
			waitlisted tinyint(1) NOT NULL DEFAULT 0,
			booking_id varchar(64) NOT NULL DEFAULT '',
			ticket varchar(32) NOT NULL DEFAULT '',
			price decimal(12,2) NULL,
			payload_enc longtext NULL,
			merge_enc text NULL,
			documents longtext NULL,
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			next_run_at bigint(20) unsigned NOT NULL DEFAULT 0,
			mail_pending tinyint(1) NOT NULL DEFAULT 0,
			mail_waitlist tinyint(1) NOT NULL DEFAULT 0,
			mail_confirmed tinyint(1) NOT NULL DEFAULT 0,
			mail_merge tinyint(1) NOT NULL DEFAULT 0,
			mail_cancelled tinyint(1) NOT NULL DEFAULT 0,
			mail_paid tinyint(1) NOT NULL DEFAULT 0,
			mail_changed tinyint(1) NOT NULL DEFAULT 0,
			mail_check tinyint(1) NOT NULL DEFAULT 0,
			mail_rejected tinyint(1) NOT NULL DEFAULT 0,
			cancel_reason text NULL,
			declined tinyint(1) NOT NULL DEFAULT 0,
			reject_at bigint(20) unsigned NOT NULL DEFAULT 0,
			reject_reason text NULL,
			change_from text NULL,
			change_due_at bigint(20) unsigned NOT NULL DEFAULT 0,
			mail_attempts int(10) unsigned NOT NULL DEFAULT 0,
			mail_next_at bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY reg_id (reg_id),
			KEY due (status,next_run_at),
			KEY dedupe_hash (dedupe_hash),
			KEY email (email),
			KEY booking_id (booking_id),
			KEY event_remote_id (event_remote_id)
			) {$c};"
		);
		$n = self::table( 'notices' );
		dbDelta(
			"CREATE TABLE {$n} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			payload_enc longtext NOT NULL,
			sent_family tinyint(1) NOT NULL DEFAULT 0,
			sent_team tinyint(1) NOT NULL DEFAULT 0,
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			next_at bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY next_at (next_at)
			) {$c};"
		);
		$l = self::table( 'limits' );
		dbDelta(
			"CREATE TABLE {$l} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			bucket varchar(64) NOT NULL,
			hit_at bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (id),
			KEY bucket (bucket,hit_at)
			) {$c};"
		);
		Shortlink::install( $c );
	}

	/* ------------------------------------------------- Widerrufe und Abmeldungen */

	public static function notice_insert( string $payload, int $next_at ): int {
		global $wpdb;
		return $wpdb->insert( self::table( 'notices' ), array( 'payload_enc' => $payload, 'next_at' => $next_at, 'created_at' => time() ) ) ? (int) $wpdb->insert_id : 0;
	}

	public static function notice( int $id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'notices' ) . ' WHERE id = %d', $id ), ARRAY_A );
	}

	public static function notices_due( int $now ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'notices' ) . ' WHERE next_at <= %d ORDER BY id LIMIT 50', $now ), ARRAY_A );
	}

	public static function notices_open(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT created_at, attempts, next_at FROM ' . self::table( 'notices' ) . ' ORDER BY id LIMIT 200', ARRAY_A );
	}

	public static function notice_claim( int $id, int $from, int $to ): bool {
		global $wpdb;
		return 1 === $wpdb->update( self::table( 'notices' ), array( 'next_at' => $to ), array( 'id' => $id, 'next_at' => $from ) );
	}

	public static function notice_update( int $id, array $row ): void {
		global $wpdb;
		$wpdb->update( self::table( 'notices' ), $row, array( 'id' => $id ) );
	}

	public static function notice_delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::table( 'notices' ), array( 'id' => $id ) );
	}

	/** Beim Update: Was vor den neuen Mails schon bezahlt oder storniert war, löst keine mehr aus. */
	public static function settle_mails(): void {
		global $wpdb;
		$r = self::table( 'registrations' );
		$wpdb->query( "UPDATE {$r} SET mail_paid = 2 WHERE payment_state = 'paid'" );
		$wpdb->query( "UPDATE {$r} SET mail_cancelled = 2 WHERE status = 'cancelled'" );
	}

	/** Beim Update: Bis 3.20.0 wurde die Prüf-Mail nach einem Fehler wiederholt. Wer sie vielleicht schon hat, bekommt keine mehr. */
	public static function settle_checks(): void {
		global $wpdb;
		$r = self::table( 'registrations' );
		$wpdb->query( "UPDATE {$r} SET mail_check = 2 WHERE mail_check = 1 OR (status = 'active' AND mail_check = 0 AND mail_confirmed = 2 AND mail_attempts > 0)" );
	}

	/* ---------------------------------------------------------------- Events */

	/** Idempotent: gleiche Nextcloud-ID aktualisiert, remote_id bleibt stabil. */
	public static function event_upsert( array $event ): ?string {
		global $wpdb;
		$t        = self::table( 'events' );
		$existing = self::event_by_nc_id( (int) $event['nc_id'] );
		$row      = array_merge( $event, array( 'updated_at' => time() ) );
		if ( ! $existing ) {
			$suppress = $wpdb->suppress_errors( true );
			$ok       = $wpdb->insert( $t, array_merge( $row, array( 'remote_id' => 'evt-' . wp_generate_uuid4(), 'created_at' => time() ) ) );
			$wpdb->suppress_errors( $suppress );
			$existing = self::event_by_nc_id( (int) $event['nc_id'] );
			if ( $ok || ! $existing ) {
				return $existing['remote_id'] ?? null;
			}
			// Ein paralleler Push war schneller: normal aktualisieren.
		}
		$ok = $wpdb->update( $t, $row, array( 'id' => (int) $existing['id'] ) );
		return false === $ok ? null : (string) $existing['remote_id'];
	}

	public static function event_by_nc_id( int $nc_id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'events' ) . ' WHERE nc_id = %d', $nc_id ), ARRAY_A );
	}

	public static function event( string $remote_id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'events' ) . ' WHERE remote_id = %s', $remote_id ), ARRAY_A );
	}

	public static function event_by_post( int $post_id ): ?array {
		global $wpdb;
		return $post_id > 0 ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'events' ) . ' WHERE post_id = %d', $post_id ), ARRAY_A ) : null;
	}

	public static function event_set_post( string $remote_id, int $post_id ): void {
		global $wpdb;
		$wpdb->update( self::table( 'events' ), array( 'post_id' => $post_id ), array( 'remote_id' => $remote_id ) );
	}

	public static function events(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . self::table( 'events' ) . ' ORDER BY start_date, id', ARRAY_A );
	}

	public static function event_set_hidden( string $remote_id, bool $hidden ): void {
		global $wpdb;
		$wpdb->update( self::table( 'events' ), array( 'hidden' => $hidden ? 1 : 0 ), array( 'remote_id' => $remote_id ) );
	}

	/** In Nextcloud gelöscht: nicht mehr zeigen, Anmeldungen bleiben. Ein neuer Push hebt das auf. */
	public static function event_set_deleted( string $remote_id ): void {
		global $wpdb;
		$wpdb->update( self::table( 'events' ), array( 'status' => 'deleted' ), array( 'remote_id' => $remote_id ) );
	}

	/** Nextcloud kennt die remote_id. Ab dann heißt „unknown event“ sicher: gelöscht. */
	public static function event_set_confirmed( string $remote_id ): void {
		global $wpdb;
		$wpdb->update( self::table( 'events' ), array( 'confirmed' => 1 ), array( 'remote_id' => $remote_id ) );
	}

	/**
	 * Freie Plätze laut Nextcloud merken. Ältere Apps senden nichts, dann bleibt es bei „unbekannt“.
	 *
	 * @param array $d Antwort mit places: free (null ohne Begrenzung) und waitlist.
	 */
	public static function event_set_places( string $remote_id, array $d ): void {
		global $wpdb;
		$p    = $d['places'] ?? null;
		$free = is_array( $p ) ? ( $p['free'] ?? null ) : false;
		if ( ( null !== $free && ( ! is_int( $free ) || $free < 0 ) ) || ! is_bool( $p['waitlist'] ?? null ) ) {
			return;
		}
		$wpdb->update( self::table( 'events' ), array( 'free_places' => $free, 'waitlist' => $p['waitlist'] ? 1 : 0 ), array( 'remote_id' => $remote_id ) );
	}

	/** Prüfsumme des angezeigten Flyers, leer ohne Flyer. */
	public static function event_set_flyer( string $remote_id, string $sha ): void {
		global $wpdb;
		$wpdb->update( self::table( 'events' ), array( 'flyer_sha' => $sha ), array( 'remote_id' => $remote_id ) );
	}

	/* --------------------------------------------------------- Anmeldungen */

	/** false, wenn die reg_id schon existiert (Schutz vor Doppelklick). */
	public static function reg_insert( array $row ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->insert( self::table( 'registrations' ), array_merge( $row, array( 'created_at' => time(), 'updated_at' => time() ) ) );
		$wpdb->suppress_errors( $suppress );
		return (bool) $ok;
	}

	public static function reg( string $reg_id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'registrations' ) . ' WHERE reg_id = %s', $reg_id ), ARRAY_A );
	}

	public static function reg_update( string $reg_id, array $row ): void {
		global $wpdb;
		$wpdb->update( self::table( 'registrations' ), array_merge( $row, array( 'updated_at' => time() ) ), array( 'reg_id' => $reg_id ) );
	}

	/** Gemeinsam abgeschickte Anmeldungen in ihrer Reihenfolge. */
	public static function regs_by_booking( string $booking_id ): array {
		global $wpdb;
		return '' === $booking_id ? array() : (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'registrations' ) . ' WHERE booking_id = %s ORDER BY id', $booking_id ), ARRAY_A );
	}

	/** Atomarer Zustandswechsel: true nur für genau einen Prozess. */
	public static function reg_claim( string $reg_id, string $column, int $from, int $to ): bool {
		global $wpdb;
		if ( ! in_array( $column, array( 'next_run_at', 'mail_pending', 'mail_waitlist', 'mail_confirmed', 'mail_merge', 'mail_cancelled', 'mail_paid', 'mail_changed', 'mail_check', 'mail_rejected' ), true ) ) {
			return false;
		}
		$t = self::table( 'registrations' );
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET {$column} = %d, updated_at = %d WHERE reg_id = %s AND {$column} = %d", $to, time(), $reg_id, $from ) );
	}

	/** In Nextcloud gelöscht: keine Mails und Abfragen mehr. Der Eintrag bleibt bis zum Ende der Löschfrist sichtbar. */
	public static function reg_set_deleted( string $reg_id ): void {
		self::reg_update( $reg_id, array( 'status' => 'deleted', 'payload_enc' => null, 'merge_enc' => null, 'documents' => null, 'change_from' => null, 'mail_attempts' => 0, 'mail_next_at' => 0 ) );
	}

	public static function reg_delete( string $reg_id ): void {
		global $wpdb;
		$wpdb->delete( self::table( 'registrations' ), array( 'reg_id' => $reg_id ) );
	}

	public static function reg_recent_duplicate( string $hash, int $since ): ?array {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table( 'registrations' ) . " WHERE dedupe_hash = %s AND created_at >= %d AND status NOT IN ('cancelled','failed','deleted') ORDER BY id DESC LIMIT 1", $hash, $since ),
			ARRAY_A
		);
	}

	public static function regs_due( int $now, int $limit ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . self::table( 'registrations' ) . " WHERE status IN ('pending','queued','sending') AND next_run_at <= %d ORDER BY next_run_at, id LIMIT %d", $now, $limit ),
			ARRAY_A
		);
	}

	/** Was noch nicht in Nextcloud angekommen ist, ohne Namen und Adressen. */
	public static function regs_waiting(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT ref, event_remote_id, created_at, next_run_at FROM ' . self::table( 'registrations' ) . " WHERE status IN ('queued','sending') ORDER BY id LIMIT 200", ARRAY_A );
	}

	public static function regs_mail_due( int $now, int $limit ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table( 'registrations' ) . " WHERE mail_next_at <= %d AND (
					(status = 'pending' AND waitlisted = 0 AND mail_pending < 2) OR (status = 'pending' AND waitlisted = 1 AND mail_waitlist < 2) OR (status = 'active' AND mail_confirmed < 2)
					OR (status = 'cancelled' AND mail_cancelled < 2) OR (merge_enc IS NOT NULL AND mail_merge < 2)
					OR (status = 'active' AND payment_state = 'paid' AND mail_paid < 2)
					OR (status IN ('active','pending') AND reject_at > 0 AND mail_rejected < 2)
					OR (status IN ('active','pending') AND change_from IS NOT NULL AND change_due_at <= %d)
				) ORDER BY id LIMIT %d",
				$now,
				$now,
				$limit
			),
			ARRAY_A
		);
	}

	/** Bestätigte Anmeldungen, die vor $before eingingen und noch nicht zum Prüfen aufgefordert wurden. */
	public static function regs_check_due( string $remote_id, int $before, int $now, int $limit ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . self::table( 'registrations' ) . " WHERE event_remote_id = %s AND status = 'active' AND mail_check = 0 AND created_at <= %d AND mail_next_at <= %d ORDER BY id LIMIT %d", $remote_id, $before, $now, $limit ),
			ARRAY_A
		);
	}

	public static function regs_all( int $limit = 200 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'registrations' ) . ' ORDER BY id DESC LIMIT %d', $limit ), ARRAY_A );
	}

	public static function regs_by_event( string $remote_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'registrations' ) . ' WHERE event_remote_id = %s ORDER BY id', $remote_id ), ARRAY_A );
	}

	public static function regs_by_email( string $email ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'registrations' ) . ' WHERE email = %s', $email ), ARRAY_A );
	}

	/** Lokale Anmeldedaten nach Veranstaltungsende plus Aufbewahrungsfrist löschen. */
	public static function purge( int $now, int $retention ): int {
		global $wpdb;
		$n = 0;
		$r = self::table( 'registrations' );
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT event_remote_id FROM {$r}" ) as $remote_id ) {
			$event = self::event( (string) $remote_id );
			$until = $event ? Event::ends_at( $event ) : null;
			if ( null === $until ) {
				$n += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$r} WHERE event_remote_id = %s AND created_at < %d", $remote_id, $now - YEAR_IN_SECONDS ) );
			} elseif ( $until + $retention < $now ) {
				$n += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$r} WHERE event_remote_id = %s", $remote_id ) );
			}
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'limits' ) . ' WHERE hit_at < %d', $now - 2 * DAY_IN_SECONDS ) );
		return $n;
	}
}
