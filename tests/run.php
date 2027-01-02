<?php
/**
 * Automatische Tests. Start aus dem WordPress-Ordner:
 *
 *   wp eval-file wp-content/plugins/leiterrunde-anmeldung/tests/run.php
 *
 * Läuft mit echtem WordPress, aber ohne Netzwerk und ohne E-Mail-Versand.
 * Eigene Testtabellen (lranm_t_*) werden am Ende gelöscht; Einstellungen und
 * echte Anmeldungen werden nicht verändert.
 *
 * @package LeiterrundeAnmeldung
 */

use LeiterrundeAnmeldung\{Admin, Changes, ClientIp, EventList, Family, Mailer, Page, Client, Controller, Crypto, Db, Diagnostics, Event, Flow, Flyer, Form, Input, Live, Map, Meetups, Merge, Notices, OldAccount, Poller, Redactor, RateLimiter, Registrar, Settings, Shortlink, ShortlinkAdmin, Ticket, Withdrawal};

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

final class Lranm_Tests {

	public static array $opts    = array();
	public static array $http    = array();
	public static array $mails   = array();
	public static array $scheduled = array();
	public static $responder     = null;
	public static bool $mail_ok  = true;
	private static int $passed   = 0;
	private static array $failed = array();

	public static string $secret = 'test-secret-0123456789';

	public static function ok( bool $cond, string $label ): void {
		if ( $cond ) {
			++self::$passed;
			return;
		}
		self::$failed[] = $label;
		echo "  FEHLER: $label\n";
	}

	public static function same( $expected, $actual, string $label ): void {
		self::ok( $expected === $actual, $label . ( $expected === $actual ? '' : ' (erwartet ' . wp_json_encode( $expected ) . ', erhalten ' . wp_json_encode( $actual ) . ')' ) );
	}

	/* ------------------------------------------------------------ Umgebung */

	public static function setup(): void {
		Db::$suffix = 't_';
		if ( defined( 'LR_SHARED_SECRET' ) ) {
			self::$secret = (string) constant( 'LR_SHARED_SECRET' ); // Konstante hat Vorrang.
		}
		// Optionen nur im Speicher halten.
		foreach ( array( Settings::OPTION, Settings::FEATURES, Changes::OPTION, Notices::OPTION, Diagnostics::OPTION, Diagnostics::COUNTS, Meetups::OPTION ) as $o ) {
			add_filter( "pre_option_$o", static fn() => self::$opts[ $o ] ?? array() );
			add_filter( "pre_update_option_$o", static function ( $v, $old ) use ( $o ) {
				self::$opts[ $o ] = $v;
				return $old; // Kein Schreibzugriff auf die Datenbank.
			}, 10, 2 );
		}
		add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
			if ( str_contains( $url, 'wp-cron.php' ) ) {
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
			}
			$body         = json_decode( $args['body'], true );
			self::$http[] = array( 'url' => $url, 'args' => $args, 'body' => $body );
			$r            = self::$responder ? ( self::$responder )( $body, $args ) : array( 500, array() );
			return $r instanceof WP_Error ? $r : array( 'headers' => array(), 'body' => is_string( $r[1] ) ? $r[1] : wp_json_encode( $r[1] ), 'response' => array( 'code' => $r[0], 'message' => '' ), 'cookies' => array(), 'filename' => null );
		}, 99, 3 );
		add_filter( 'pre_wp_mail', static function ( $pre, $atts ) {
			if ( self::$mail_ok ) {
				self::$mails[] = $atts;
			}
			return self::$mail_ok;
		}, 99, 2 );
		add_filter( 'lranm_retry_delay_us', '__return_zero' );
		// Keine Testtermine im echten Cron hinterlassen.
		add_filter( 'pre_schedule_event', static function ( $pre, $event ) {
			if ( Flyer::HOOK !== $event->hook && Changes::HOOK !== $event->hook ) {
				return $pre;
			}
			self::$scheduled[] = $event->args[0] ?? $event->hook;
			return true;
		}, 10, 2 );
	}

	/** Seiten der Testveranstaltungen; echte Seiten bleiben. */
	private static function delete_pages(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		foreach ( (array) $wpdb->get_col( 'SELECT post_id FROM ' . Db::table( 'events' ) . ' WHERE post_id > 0' ) as $id ) {
			wp_delete_post( (int) $id, true );
		}
		$wpdb->suppress_errors( $suppress );
	}

	public static function reset(): void {
		global $wpdb;
		self::delete_pages();
		foreach ( array( 'events', 'registrations', 'limits', 'notices', 'links', 'link_clicks' ) as $t ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Db::table( $t ) );
		}
		Db::install();
		self::$opts = array(
			Settings::OPTION => array(
				'allow_http'   => defined( 'LR_NC_SYNC_URL' ) ? 1 : 0, // Konstante darf eine lokale Adresse sein.
				'sync_url'     => 'https://cloud.example.org/index.php/apps/leiterrunde/api/sync',
				'secret'       => Crypto::encrypt( self::$secret ),
				'sender_email' => 'team@example.org',
				'ops_email'    => 'ops@example.org',
			),
		);
		self::$http      = array();
		self::$mails     = array();
		self::$scheduled = array();
		self::$responder = null;
		self::$mail_ok   = true;
		$_COOKIE         = array();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		unset( $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_SEC_FETCH_SITE'] );
	}

	public static function teardown(): void {
		global $wpdb;
		self::delete_pages();
		foreach ( array( 'events', 'registrations', 'limits', 'notices', 'links', 'link_clicks' ) as $t ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Db::table( $t ) );
		}
		self::clear_flyers();
		if ( is_dir( Flyer::dir() ) ) {
			rmdir( Flyer::dir() );
		}
	}

	private static function clear_flyers(): void {
		array_map( 'wp_delete_file', (array) glob( Flyer::dir() . '/*' ) );
	}

	/* -------------------------------------------------------------- Helfer */

	public static function event_payload( array $over = array() ): array {
		return array_merge(
			array(
				'id'           => 3,
				'title'        => 'Zeltlager',
				'description'  => 'Eine Woche am See',
				'start_date'   => gmdate( 'Y-m-d', time() + 90 * DAY_IN_SECONDS ),
				'end_date'     => gmdate( 'Y-m-d', time() + 95 * DAY_IN_SECONDS ),
				'location'     => 'Musterstadt',
				'fee'          => 25.0,
				'capacity'     => 30,
				'reg_deadline' => gmdate( 'Y-m-d', time() + 60 * DAY_IN_SECONDS ),
				'reg_fields'   => array(
					array( 'key' => 'swim', 'label' => 'Schwimmabzeichen', 'type' => 'select', 'required' => true, 'options' => array( 'Bronze', 'Silber' ) ),
					array( 'key' => 'comments', 'label' => 'Bemerkungen', 'type' => 'text', 'required' => false ),
				),
				'event_type'   => 'zeltlager',
				'audience'     => 'kids',
				'presale'      => array( 'enabled' => true, 'until' => gmdate( 'Y-m-d', time() + 20 * DAY_IN_SECONDS ), 'verification_valid_days' => 30 ),
			),
			$over
		);
	}

	public static function push( $payload, array $headers = array() ): WP_REST_Response {
		$raw = is_string( $payload ) ? $payload : wp_json_encode( $payload );
		$ts  = (string) time();
		$h   = $headers + array( 'X-LR-Timestamp' => $ts, 'X-LR-Signature' => lr_sign_body( $raw, $ts, self::$secret ), 'Content-Type' => 'application/json' );
		$req = new WP_REST_Request( 'POST', '/leiterrunde-anmeldung/v1/event' );
		foreach ( $h as $k => $v ) {
			$req->set_header( $k, $v );
		}
		$req->set_body( $raw );
		return rest_do_request( $req );
	}

	public static function browser( string $path, $body, string $type = 'application/json' ): WP_REST_Response {
		$req = new WP_REST_Request( 'POST', '/leiterrunde-anmeldung/v1/public/' . $path );
		$req->set_header( 'Content-Type', $type );
		$req->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );
		return rest_do_request( $req );
	}

	public static function make_event( array $over = array() ): string {
		return self::push( self::event_payload( $over ) )->get_data()['remote_id'];
	}

	public static function old_token( int $age = 60 ): string {
		$t = (string) ( time() - $age );
		return $t . '.' . substr( Crypto::hash( 'fill', $t ), 0, 24 );
	}

	public static function start_input( string $event, array $over = array() ): array {
		return array_merge( array( 'event' => $event, 'lranm_t' => self::old_token(), 'child_first_name' => 'Emma', 'child_last_name' => 'Mustermann', 'child_birthdate' => '2014-03-02' ), $over );
	}

	public static function details_input( array $over = array() ): array {
		return array_merge(
			array(
				'guardian_name' => 'Max Mustermann', 'guardian_email' => 'max@example.org', 'guardian_mobile' => '+49 170 1234567', 'guardian_phone' => '',
				'guardian_street' => 'Musterstr.', 'guardian_house_number' => '12', 'guardian_zip' => '12345', 'guardian_city' => 'Musterstadt',
				'emergency_name_0' => 'Marta Mustermann', 'emergency_phone_0' => '0170 7654321',
				'fields' => array( 'swim' => 'Bronze' ),
			),
			$over
		);
	}

	/** Zeitstempel des Schritts zurückdatieren (Mindest-Ausfüllzeit). */
	public static function age_flow( int $seconds = 60 ): void {
		$f = Flow::load();
		if ( $f ) {
			$f->data['step_at'] = time() - $seconds;
			$f->save();
		}
	}

	/** Simulierte Nextcloud. */
	public static function nc( array $map ): void {
		self::$responder = static function ( $body ) use ( $map ) {
			$r = $map[ $body['action'] ] ?? array( 400, array( 'error' => 'unknown action' ) );
			return $r instanceof Closure ? $r( $body ) : $r;
		};
	}

	public static function created( array $over = array() ): array {
		return array( 200, array_merge( array( 'ok' => true, 'registration_id' => 88, 'status' => 'pending', 'presale_access' => false, 'payment_ref' => null, 'child_id' => 5, 'guardian_id' => 2, 'email_match' => false, 'merge_token' => null ), $over ) );
	}

	public static function status( string $status, array $over = array() ): array {
		return array( 200, array_merge( array( 'ok' => true, 'registration_id' => 88, 'status' => $status, 'payment_state' => 'open', 'payment_ref' => 'active' === $status ? 'EVT3-REGwp-1' : null, 'presale_access' => false ), $over ) );
	}

	/** Kompletter Durchlauf ohne Familientreffer. */
	public static function register_unknown( string $event, array $response, array $details = array(), array $start = array() ): WP_REST_Response {
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'registration' => $response ) );
		self::browser( 'lookup', self::start_input( $event, $start ) );
		return self::finish( $details );
	}

	/** Alle Bildschirme bis zur Übersicht ausfüllen. Bricht beim ersten Fehler ab. */
	public static function fill( array $details = array() ): ?WP_REST_Response {
		$in  = self::details_input( $details );
		$res = null;
		for ( $n = 0; $n < 30; $n++ ) {
			$step = explode( ':', Flow::load()->data['step'] ?? '' )[0];
			$path = array( 'person' => 'person', 'fields' => 'fields', 'contact' => 'guardian', 'address' => 'guardian', 'emergency' => 'guardian' )[ $step ] ?? null;
			if ( null === $path ) {
				break;
			}
			$res = self::browser( $path, $in );
			if ( 200 !== $res->get_status() ) {
				return $res;
			}
		}
		return $res;
	}

	public static function finish( array $details = array() ): WP_REST_Response {
		$res = self::fill( $details );
		if ( $res && 200 !== $res->get_status() ) {
			return $res;
		}
		self::age_flow();
		return self::browser( 'register', self::details_input( $details ) );
	}

	public static function add_child( string $name, array $details = array() ): ?WP_REST_Response {
		self::browser( 'add', array() );
		self::browser( 'add', array( 'child_first_name' => $name, 'child_last_name' => 'Mustermann', 'child_birthdate' => '2016-05-01' ) );
		return self::fill( $details );
	}

	/** Event mit Geschwister- und Mitgliederpreis. */
	public static function ticket_event( array $over = array() ): string {
		return self::make_event( $over + array(
			'presale'    => null,
			'tickets'    => array( array( 'id' => 'sibling', 'label' => '', 'price' => 20.0 ), array( 'id' => 'member', 'label' => '', 'price' => 15 ) ),
			'membership' => array( 'own_list' => true, 'groups' => array( 'Verein Nord', 'Verein Süd' ) ),
		) );
	}

	public static function only_reg(): ?array {
		return Db::regs_all()[0] ?? null;
	}

	public static function make_due(): void {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Db::table( 'registrations' ) . ' SET next_run_at = 0, mail_next_at = 0' );
	}

	public static function sent( string $needle ): array {
		return array_values( array_filter( self::$mails, static fn( $m ) => false !== strpos( $m['subject'], $needle ) ) );
	}

	public static function calls( string $action ): array {
		return array_values( array_filter( self::$http, static fn( $h ) => $action === $h['body']['action'] ) );
	}

	public static function run(): void {
		self::setup();
		foreach ( get_class_methods( self::class ) as $m ) {
			if ( 0 === strpos( $m, 'test_' ) ) {
				echo $m, "\n";
				self::reset();
				try {
					self::$m();
				} catch ( Throwable $e ) {
					self::ok( false, $m . ' brach ab: ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
				}
			}
		}
		self::teardown();
		echo "\n", self::$passed, ' Prüfungen bestanden, ', count( self::$failed ), " fehlgeschlagen.\n";
		if ( self::$failed ) {
			WP_CLI::halt( 1 );
		}
	}

	/* ===================================================== 1 + 2: Signatur */

	public static function test_01_hmac_vector_and_skew(): void {
		// Unabhängig mit `openssl dgst -sha256 -hmac` berechnet.
		$body = '{"action":"family_lookup","x":"ä/"}';
		$sig  = '01a14f99c928123e507e2f50579805bc968f2be42059dc3b1c6263794f4d5320';
		self::same( $sig, lr_sign_body( $body, '1714507200', 'geheim' ), 'Fester Testvektor' );
		self::ok( lr_verify_body( $body, '1714507200', $sig, 'geheim', 1714507200 + 300 ), '300 s Abweichung erlaubt' );
		self::ok( ! lr_verify_body( $body, '1714507200', $sig, 'geheim', 1714507200 + 301 ), '301 s zu alt' );
		self::ok( ! lr_verify_body( $body, '1714507200', $sig, 'geheim', 1714507200 - 301 ), '301 s in der Zukunft' );
		foreach ( array( null, '', 'abc', '1714507200abc', '-1', "1714507200\n" ) as $bad ) {
			self::ok( ! lr_verify_body( $body, $bad, lr_sign_body( $body, (string) $bad, 'geheim' ), 'geheim', 1714507200 ), 'Zeitstempel abgelehnt: ' . wp_json_encode( $bad ) );
		}
		self::ok( ! lr_verify_body( $body, '1714507200', lr_sign_body( $body, '1714507200', '' ), '', 1714507200 ), 'Leeres Secret nie gültig' );
	}

	public static function test_02_raw_body(): void {
		$raw = wp_json_encode( self::event_payload() );
		$ts  = (string) time();
		$sig = lr_sign_body( $raw, $ts, self::$secret );
		self::same( 401, self::push( substr_replace( $raw, 'X', 20, 1 ), array( 'X-LR-Timestamp' => $ts, 'X-LR-Signature' => $sig ) )->get_status(), 'Ein geändertes Byte' );
		self::same( 401, self::push( str_replace( '":', '": ', $raw ), array( 'X-LR-Timestamp' => $ts, 'X-LR-Signature' => $sig ) )->get_status(), 'Gleiche Daten, anders formatiert' );
		$res = self::push( $raw, array( 'X-LR-Timestamp' => (string) ( time() - 400 ), 'X-LR-Signature' => lr_sign_body( $raw, (string) ( time() - 400 ), self::$secret ) ) );
		self::same( 401, $res->get_status(), 'Alter Zeitstempel' );
		self::same( 'unauthorized', $res->get_data()['message'], 'Neutrale Fehlermeldung' );
		self::same( array(), Db::events(), 'Nichts gespeichert' );
		self::same( 200, self::push( $raw, array( 'X-LR-Timestamp' => $ts, 'X-LR-Signature' => $sig ) )->get_status(), 'Original gültig' );
	}

	public static function test_02b_outbound_signature_covers_sent_bytes(): void {
		self::nc( array( 'x' => array( 200, array( 'ok' => true ) ) ) );
		Client::call( array( 'action' => 'x', 'v' => 'ä/ö' ), false );
		$a = self::$http[0]['args'];
		self::ok( lr_verify_body( $a['body'], $a['headers']['X-LR-Timestamp'], $a['headers']['X-LR-Signature'], self::$secret ), 'Signatur passt zum gesendeten Body' );
		self::same( 15, $a['timeout'], 'Timeout 15 s' );
		self::same( true, $a['sslverify'], 'TLS-Prüfung an' );
		self::same( 0, $a['redirection'], 'Keine Weiterleitungen' );
	}

	/* ====================================================== 3: Event-Push */

	public static function test_03_event_push(): void {
		$a = self::push( self::event_payload() );
		self::same( 200, $a->get_status(), 'Push angenommen' );
		$id = $a->get_data()['remote_id'];
		self::ok( is_string( $id ) && strlen( $id ) <= 100, 'remote_id ist ein String' );
		Db::event_set_hidden( $id, true );
		$b = self::push( self::event_payload( array( 'title' => 'Neuer Titel' ) ) );
		self::same( $id, $b->get_data()['remote_id'], 'remote_id bleibt stabil' );
		self::same( 1, count( Db::events() ), 'Kein doppeltes Event' );
		self::same( 'Neuer Titel', Db::event( $id )['title'], 'Titel aktualisiert' );
		self::same( 1, (int) Db::event( $id )['hidden'], 'Ausblenden bleibt erhalten' );
		self::ok( $id !== self::make_event( array( 'id' => 4 ) ), 'Anderes Event, andere remote_id' );
		$presale = array( 'enabled' => true, 'until' => '2027-01-01', 'verification_valid_days' => 30 );
		$c       = self::make_event( array( 'id' => 5, 'presale' => $presale ) );
		self::same( $presale, json_decode( Db::event( $c )['presale'], true ), 'presale unverändert' );
		self::same( 200, self::push( array( 'id' => 6, 'title' => 'Minimal', 'description' => null, 'start_date' => '2027-05-01', 'end_date' => null, 'location' => null, 'fee' => null, 'capacity' => null, 'reg_deadline' => null, 'reg_fields' => array(), 'event_type' => null, 'audience' => null ) )->get_status(), 'null-Werte und fehlendes presale (heutiger Nextcloud-Stand)' );
	}

	public static function test_03b_event_push_rejects_bad_schema(): void {
		$f   = array( 'key' => 'a', 'label' => 'A', 'type' => 'text' );
		$bad = array(
			'id als Text'        => array( 'id' => '3' ),
			'leerer Titel'       => array( 'title' => '<b></b>' ),
			'Datum'              => array( 'start_date' => '2027-02-30' ),
			'Feldtyp'            => array( 'reg_fields' => array( array( 'type' => 'file' ) + $f ) ),
			'Feldschlüssel'      => array( 'reg_fields' => array( array( 'key' => 'a"><script>' ) + $f ) ),
			'doppelter Schlüssel' => array( 'reg_fields' => array( $f, $f ) ),
			'zu viele Felder'    => array( 'reg_fields' => array_fill( 0, 51, $f ) ),
			'Select ohne Wahl'   => array( 'reg_fields' => array( array( 'type' => 'select' ) + $f ) ),
			'presale-Typ'        => array( 'presale' => array( 'enabled' => 'ja' ) ),
			'Gebühr'             => array( 'fee' => -5 ),
		);
		foreach ( $bad as $label => $over ) {
			self::same( 422, self::push( self::event_payload( $over ) )->get_status(), "Abgelehnt: $label" );
		}
		$id   = self::make_event( array( 'title' => 'Lager <script>alert(1)</script>', 'description' => '<img src=x onerror=alert(1)>', 'reg_fields' => array( array( 'label' => 'A <script>x</script> "quoted"' ) + $f ) ) );
		$html = Form::shortcode( array( 'event' => $id ) );
		self::ok( false === strpos( $html, '<script' ) && false === strpos( $html, '<img' ), 'Kein HTML aus dem Push' );
	}

	public static function test_03c_visibility(): void {
		$id = self::make_event();
		self::ok( false !== strpos( Form::shortcode( array( 'event' => $id ) ), 'Jetzt anmelden' ), 'Offenes Event zeigt Knopf' );
		self::ok( false !== strpos( self::browser( 'begin', array( 'event' => $id ) )->get_data()['html'], 'child_first_name' ), 'Danach die Frage nach dem Kind' );
		self::ok( false === strpos( Form::shortcode( array( 'event' => $id ) ), '"3"' ), 'Nextcloud-ID nicht im HTML' );
		Db::event_set_hidden( $id, true );
		self::ok( false === strpos( Form::shortcode( array( 'event' => $id ) ), 'Zeltlager' ), 'Ausgeblendetes Event unsichtbar' );
		$draft = self::make_event( array( 'id' => 9, 'title' => 'Geheim', 'status' => 'draft' ) );
		self::ok( false === strpos( Form::shortcode( array( 'event' => $draft ) ) . Form::shortcode(), 'Geheim' ), 'Entwurf unsichtbar' );
		$incomplete = self::make_event( array( 'id' => 10, 'title' => 'Ohne Datum', 'start_date' => null ) );
		self::ok( false === strpos( Form::shortcode( array( 'event' => $incomplete ) ), 'Ohne Datum' ), 'Unvollständiges Event unsichtbar' );
		$closed = self::make_event( array( 'id' => 11, 'reg_deadline' => gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) ) );
		self::ok( false === strpos( Form::shortcode( array( 'event' => $closed ) ), 'Jetzt anmelden' ), 'Nach Anmeldeschluss kein Formular' );
		self::same( 409, self::browser( 'lookup', self::start_input( $closed ) )->get_status(), 'Suche nach Anmeldeschluss abgelehnt' );
	}

	/* ========================================================== 4: Suche */

	public static function test_04_lookup(): void {
		$e = self::make_event();
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ) ) );
		$r = self::browser( 'lookup', self::start_input( $e ) );
		self::same( 'fields:0', $r->get_data()['step'], 'found:false führt zur Anmeldung' );
		self::same( array( 'action' => 'family_lookup', 'lookup' => array( 'first_name' => 'Emma', 'last_name' => 'Mustermann', 'birthdate' => '2014-03-02' ) ), self::$http[0]['body'], 'Suchanfrage exakt wie vereinbart' );

		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => 'ambiguous' ) ) ) );
		$r = self::browser( 'lookup', self::start_input( $e ) );
		self::same( 'ambiguous', $r->get_data()['step'], 'ambiguous führt zum Team' );
		self::ok( false !== strpos( $r->get_data()['html'], 'Team' ) && false === strpos( $r->get_data()['html'], 'guardian_name' ), 'Kein Anmeldeformular bei ambiguous' );

		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => true, 'masked_email' => 'm***@e***.org', 'masked_phone' => '**67', 'challenge_token' => 'CHALLENGE-abc', 'expires_at' => time() + 1800 ) ) ) );
		$r    = self::browser( 'lookup', self::start_input( $e ) );
		$json = wp_json_encode( $r->get_data() );
		self::same( 'code', $r->get_data()['step'], 'Treffer führt zur Code-Eingabe' );
		self::ok( false !== strpos( $json, 'm***@e***.org' ), 'Maskierte Adresse sichtbar' );
		self::ok( false === strpos( $json, 'CHALLENGE' ), 'challenge_token nicht im Browser' );
		self::same( 'CHALLENGE-abc', Flow::load()->data['challenge_token'], 'challenge_token serverseitig' );

		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => true, 'masked_email' => 'echt@example.org', 'challenge_token' => 'c', 'expires_at' => 1 ) ) ) );
		self::ok( false === strpos( wp_json_encode( self::browser( 'lookup', self::start_input( $e ) )->get_data() ), 'echt@' ), 'Unmaskierte Adresse wird nie angezeigt' );
	}

	public static function test_04b_lookup_errors(): void {
		$e = self::make_event();
		self::nc( array( 'family_lookup' => array( 503, array( 'error' => 'verification email could not be sent' ) ) ) );
		$r = self::browser( 'lookup', self::start_input( $e ) );
		self::same( 503, $r->get_status(), 'Mailfehler 503' );
		self::ok( false !== strpos( $r->get_data()['message'], 'Bestätigungscode' ), 'Hinweis auf Code-Versand' );
		self::same( 1, count( self::$http ), 'Suche wird nach 503 nicht wiederholt (sonst zweite Code-Mail)' );

		self::$responder = static fn() => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		self::$http      = array();
		$r               = self::browser( 'lookup', self::start_input( $e ) );
		self::same( 1, count( self::$http ), 'Kein Wiederholen nach Timeout' );
		self::ok( 1 === preg_match( '/LR-[A-Z2-9]{10}/', $r->get_data()['message'] ), 'Referenz für das Team' );
		self::ok( false === strpos( wp_json_encode( $r->get_data() ), 'cURL' ), 'Keine technischen Details' );

		self::$responder = static fn() => new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		self::$http      = array();
		self::browser( 'lookup', self::start_input( $e ) );
		self::same( 2, count( self::$http ), 'Ohne Verbindung wird wiederholt' );
	}

	public static function test_04c_old_nextcloud_is_never_verified(): void {
		$e = self::make_event();
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => true, 'masked_email' => 'm***@e***.org', 'lookup_token' => 'SOFORT', 'expires_at' => time() + 7200 ) ), 'registration' => array( 200, array( 'ok' => true, 'registration_id' => 1 ) ) ) );
		self::same( 'fields:0', self::browser( 'lookup', self::start_input( $e ) )->get_data()['step'], 'Weiter ohne Verifizierung' );
		self::finish();
		self::ok( ! isset( self::calls( 'registration' )[0]['body']['registration']['lookup_token'] ), 'Token ohne Code-Prüfung wird nicht verwendet' );
		self::same( 'pending', self::only_reg()['status'], 'Fehlender Status gilt als vorgemerkt' );
	}

	/* =========================================================== 5: Code */

	private static function to_code_step( string $event ): void {
		$verify = static fn( $b ) => 'ABCD2345' === $b['verify']['code']
			? array( 200, array( 'ok' => true, 'verified' => true, 'lookup_token' => 'LOOKUP-xyz', 'expires_at' => time() + 7200, 'presale_access' => true, 'presale_expires_at' => time() + 7200 ) )
			: array( 403, array( 'error' => 'invalid or expired verification code' ) );
		self::nc(
			array(
				'family_lookup' => static fn() => array( 200, array( 'ok' => true, 'found' => true, 'masked_email' => 'm***@e***.org', 'challenge_token' => 'CH-' . wp_generate_password( 8, false ), 'expires_at' => time() + 1800 ) ),
				'family_verify' => $verify,
				'registration'  => self::created( array( 'status' => 'active', 'payment_ref' => 'EVT3-REGwp-1' ) ),
			)
		);
		self::browser( 'lookup', self::start_input( $event ) );
	}

	public static function test_05_verify(): void {
		$e = self::make_event();
		self::to_code_step( $e );
		$bad = self::browser( 'family-verify', array( 'code' => 'WRNG2345' ) );
		self::same( 403, $bad->get_status(), 'Falscher Code' );
		self::ok( false === stripos( wp_json_encode( $bad->get_data() ), 'vorverkauf' ) && false === stripos( wp_json_encode( $bad->get_data() ), 'presale' ), 'Kein Hinweis auf Vorverkauf vor der Prüfung' );
		self::ok( ! isset( Flow::load()->data['lookup_token'] ), 'Kein Token nach falschem Code' );
		$ok = self::browser( 'family-verify', array( 'code' => " abcd\u{2013}2345 " ) );
		self::same( 'fields:0', $ok->get_data()['step'], 'Richtiger Code, tolerante Eingabe' );
		$v = end( self::$http )['body']['verify'];
		self::same( array( 'challenge_token', 'code', 'event_id' ), array_keys( $v ), 'Verify-Payload' );
		self::same( $e, $v['event_id'], 'event_id ist die remote_id' );
		$json = wp_json_encode( $ok->get_data(), JSON_UNESCAPED_UNICODE );
		self::ok( false === strpos( $json, 'LOOKUP' ), 'lookup_token nicht im Browser' );
		self::same( 'LOOKUP-xyz', Flow::load()->data['lookup_token'], 'lookup_token serverseitig' );
	}

	public static function test_05b_code_step_does_not_disclose_presale(): void {
		$e = self::make_event();
		self::to_code_step( $e );
		self::ok( false === stripos( Form::step_html( array( 'step' => 'code', 'flow' => Flow::load() ) ), 'vorverkauf' ), 'Code-Schritt ohne Vorverkaufsangabe' );
		self::same( 'fields:0', self::browser( 'family-verify', array( 'skip' => '1' ) )->get_data()['step'], 'Ohne Code weiter' );
		self::finish();
		self::ok( ! isset( self::calls( 'registration' )[0]['body']['registration']['lookup_token'] ), 'Ohne Code kein lookup_token' );
	}

	public static function test_05c_tokens_encrypted_at_rest(): void {
		$e = self::make_event();
		self::to_code_step( $e );
		$raw = (string) get_transient( 'lranm_f_' . substr( Crypto::hash( 'flow', $_COOKIE[ Flow::COOKIE ] ), 0, 40 ) );
		self::ok( 0 === strpos( $raw, Crypto::PREFIX ) && false === strpos( $raw, 'CH-' ) && false === strpos( $raw, 'Emma' ), 'Flow-Zustand verschlüsselt' );
	}

	/* ===================================================== 6: Anmelde-Payload */

	public static function test_06_payload(): void {
		$e = self::make_event();
		self::register_unknown( $e, self::created(), array( 'status' => 'active', 'payment_state' => 'paid', 'payment_ref' => 'X', 'lookup_token' => 'GEKLAUT', 'id' => 'wp-1', 'event_id' => 'evt-x', 'child' => array( 'first_name' => 'Böse' ), 'guardian_role' => 'admin', 'fields' => array( 'swim' => 'Bronze', 'extra' => 'x' ) ) );
		$r = self::calls( 'registration' )[0]['body']['registration'];
		self::same( array( 'id', 'event_id', 'name', 'email', 'phone', 'data', 'child', 'guardian', 'consent', 'ticket', 'booking_id', 'accepted_at' ), array_keys( $r ), 'Nur erlaubte Felder' );
		self::ok( 1 === preg_match( '/^wp-[a-z2-9]{12}$/', $r['id'] ), 'Eigene Anmelde-ID' );
		self::same( $e, $r['event_id'], 'event_id vom Server' );
		self::same( array( 'first_name' => 'Emma', 'last_name' => 'Mustermann', 'birthdate' => '2014-03-02' ), $r['child'], 'child aus Schritt A' );
		self::same( array( 'name', 'email', 'phone', 'mobile', 'street', 'house_number', 'zip', 'city', 'emergency_name', 'emergency_phone' ), array_keys( $r['guardian'] ), 'guardian-Felder' );
		self::same( array( 'swim' => 'Bronze' ), $r['data'], 'Nur bekannte Zusatzfelder' );
		self::same( false, $r['consent'], 'Einwilligung standardmäßig aus' );
	}

	public static function test_06a_membership(): void {
		$groups = array( 'own_list' => false, 'groups' => array( 'Stamm Ameise', 'Stamm Biber' ) );
		$e      = self::make_event( array( 'membership' => $groups ) );
		$ev     = Db::event( $e );
		$claim  = array( 'member' => 'partner', 'membership_group' => 'Stamm Biber', 'member_number' => 'M 17' );
		$r      = self::register_unknown( $e, self::created( array( 'membership_claim' => 'pending', 'awaiting_membership' => true, 'ticket' => 'regular', 'price' => 25.0 ) ), $claim );
		$reg    = self::calls( 'registration' )[0]['body']['registration'];
		self::same( array( 'M 17', 'Stamm Biber' ), array( $reg['member_number'], $reg['membership_group'] ), 'Nummer und Partnerverein gehen an Nextcloud' );
		self::same( 0, count( self::calls( 'member_check' ) ), 'Partnernummern kann Nextcloud nicht sofort prüfen' );
		self::same( 'pending', self::only_reg()['status'], 'Angabe allein bestätigt nichts' );
		self::ok( false !== strpos( $r->get_data()['html'], 'Mitgliedschaft wird geprüft' ), 'Hinweis auf der Seite' );
		self::ok( false !== strpos( self::sent( 'eingegangen' )[0]['message'], 'prüft gerade die Mitgliedschaft' ), 'Hinweis in der Mail' );

		self::same( array(), Input::person( array(), $ev )[1], 'Ohne Angabe: kein Mitglied' );
		self::ok( isset( Input::person( array( 'member_number' => '' ) + $claim, $ev )[1]['member_number'] ), 'Nummer ist Pflicht' );
		foreach ( array( 'Stamm Fuchs', 'stamm biber', '', array( 'Stamm Biber' ) ) as $bad ) {
			self::ok( isset( Input::person( array( 'membership_group' => $bad ) + $claim, $ev )[1]['membership_group'] ), 'Unbekannter Verein abgelehnt: ' . wp_json_encode( $bad ) );
		}
		self::same( 'no', Input::person( array( 'member' => 'own' ) + $claim, $ev )[0]['member'], 'Eigene Liste nur, wenn es eine gibt' );
		self::same( 'no', Input::person( array( 'member' => 'verified' ) + $claim, $ev )[0]['member'], 'Browser kann sich nicht selbst bestätigen' );
		$plain = Db::event( self::make_event( array( 'id' => 4, 'presale' => null, 'membership' => $groups ) ) );
		self::ok( ! Event::asks_member( $plain ), 'Ohne Vorverkauf und Mitgliederpreis keine Frage' );

		$_COOKIE = array();
		self::register_unknown( $e, self::created( array( 'membership_claim' => 'invalid_group' ) ), array( 'guardian_email' => 'lea@example.org' ) + $claim, array( 'child_first_name' => 'Lea' ) );
		self::same( 0, (int) self::only_reg()['member_pending'], 'Unbekannte Gruppe wird nicht als „in Prüfung“ gezeigt' );
		self::same( 'contract', Diagnostics::entries()[0]['type'] ?? '', 'Abweichende Gruppenliste steht in der Diagnose' );
	}

	public static function test_06g_member_number(): void {
		$e     = self::ticket_event();
		$valid = static fn( $b ) => array( 200, array( 'ok' => true, 'valid' => '4711' === $b['member']['number'] && 'Emma' === $b['member']['first_name'] ) );
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'member_check' => $valid, 'registration' => self::created( array( 'status' => 'active', 'ticket' => 'member', 'price' => 15.0, 'payment_ref' => 'EVT3-REGx' ) ) ) );
		self::same( 'person', self::browser( 'lookup', self::start_input( $e ) )->get_data()['step'], 'Frage nach der Mitgliedschaft' );
		$bad = self::browser( 'person', array( 'member' => 'own', 'member_number' => '1' ) );
		self::same( 422, $bad->get_status(), 'Falsche Nummer' );
		self::ok( isset( ( (array) $bad->get_data()['errors'] )['member_number'] ), 'Fehler am Feld' );
		self::same( array( 'action' => 'member_check', 'member' => array( 'number' => '1', 'first_name' => 'Emma', 'last_name' => 'Mustermann', 'birthdate' => '2014-03-02' ) ), self::calls( 'member_check' )[0]['body'], 'Prüfanfrage' );
		$r = self::fill( array( 'member' => 'own', 'member_number' => ' 4711 ' ) );
		self::ok( str_contains( $r->get_data()['html'], '25,00 €</del> 15,00 €' ), 'Mitgliederpreis in der Übersicht neben dem regulären' );
		self::age_flow();
		$r   = self::browser( 'register', array() );
		$reg = self::calls( 'registration' )[0]['body']['registration'];
		self::same( array( 'member', '4711' ), array( $reg['ticket'], $reg['member_number'] ), 'Ticket und Nummer gehen an Nextcloud' );
		self::ok( ! isset( $reg['membership_group'] ), 'Ohne Verein bei eigener Nummer' );
		self::same( 15.0, (float) self::only_reg()['price'], 'Preis aus der Antwort' );
		self::ok( false !== strpos( $r->get_data()['html'], '15,00 €' ), 'Preis auf der Abschlussseite' );

		// Eine Nummer mit vielen Namen durchprobieren: auch mit wechselnder IP gebremst.
		$codes = array();
		for ( $i = 0; $i < 11; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = "198.51.100.$i";
			$_COOKIE                = array();
			self::browser( 'lookup', self::start_input( $e, array( 'child_first_name' => 'Kind' . chr( 65 + $i ) ) ) );
			$codes[] = self::browser( 'person', array( 'member' => 'own', 'member_number' => '99' ) )->get_status();
		}
		self::same( array_merge( array_fill( 0, 10, 422 ), array( 429 ) ), $codes, 'Zehn Versuche je Nummer und Tag' );
		self::nc( array( 'member_check' => array( 500, array() ) ) );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.200';
		self::same( 502, self::browser( 'person', array( 'member' => 'own', 'member_number' => '5' ) )->get_status(), 'Ohne Antwort keine Zusage' );
	}

	public static function test_06h_tickets(): void {
		$e  = Db::event( self::ticket_event() );
		$no = array( 'choice' => '', 'member' => 'no' );
		self::same( 'regular', Ticket::pick( $e, $no, false ), 'Erstes Kind regulär' );
		self::same( 'sibling', Ticket::pick( $e, $no, true ), 'Weiteres Kind' );
		self::same( 'member', Ticket::pick( $e, array( 'member' => 'own' ) + $no, true ), 'Günstigstes zählt' );
		$plain = Db::event( self::make_event( array( 'id' => 4 ) ) );
		self::same( 'regular', Ticket::pick( $plain, array( 'member' => 'own' ) + $no, true ), 'Nur regulärer Preis' );
		self::same( array(), Event::options( $plain )['tickets'], 'Ältere App ohne Ticketarten' );
		$extra = Db::event( self::ticket_event( array( 'id' => 5, 'tickets' => array( array( 'id' => 't0a1b2c3d', 'label' => 'Tagesgast', 'price' => 5 ) ), 'membership' => null ) ) );
		self::same( 't0a1b2c3d', Input::person( array( 'ticket' => 't0a1b2c3d' ), $extra )[0]['choice'], 'Freies Ticket wählbar' );
		self::same( '', Input::person( array( 'ticket' => 'member' ), $e )[0]['choice'], 'Mitgliederticket nicht frei wählbar' );
		foreach ( array(
			'Preis als Text'  => array( 'tickets' => array( array( 'id' => 'sibling', 'price' => '5' ) ) ),
			'negativ'         => array( 'tickets' => array( array( 'id' => 'sibling', 'price' => -1 ) ) ),
			'Kennung'         => array( 'tickets' => array( array( 'id' => 'a"b', 'price' => 1 ) ) ),
			'Start als Text'  => array( 'registration' => array( 'starts_at' => 'morgen' ) ),
			'Pause als Text'  => array( 'registration' => array( 'paused' => 'ja' ) ),
			'Verein kein Text' => array( 'membership' => array( 'groups' => array( 5 ) ) ),
		) as $label => $over ) {
			self::same( 422, self::push( self::event_payload( $over ) )->get_status(), "Abgelehnt: $label" );
		}
	}

	public static function test_06i_siblings_one_booking(): void {
		$e   = self::ticket_event();
		$ids = 0;
		self::nc( array(
			'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ),
			'registration'  => static function ( $b ) use ( &$ids ) {
				$r = $b['registration'];
				return self::created( array( 'status' => 'active', 'ticket' => $r['ticket'], 'price' => 'sibling' === $r['ticket'] ? 20.0 : 25.0, 'payment_ref' => 'EVT3-REG' . ( ++$ids ) ) );
			},
		) );
		self::browser( 'lookup', self::start_input( $e ) );
		self::fill();
		$r = self::add_child( 'Emma', array() );
		self::same( 'summary', $r->get_data()['step'], 'Anderes Geburtsdatum ist eine andere Person' );
		self::browser( 'move', array( 'to' => 'remove', 'n' => 1 ) );
		self::browser( 'move', array( 'to' => 'remove', 'n' => 0 ) );
		self::same( 1, count( Flow::load()->data['persons'] ), 'Entfernen, aber nie die erste Person' );
		self::browser( 'add', array() );
		self::same( 422, self::browser( 'add', array( 'child_first_name' => 'emma', 'child_last_name' => 'Mustermann', 'child_birthdate' => '2014-03-02' ) )->get_status(), 'Gleiche Person nicht doppelt' );
		self::browser( 'move', array( 'to' => 'back' ) );
		$html = self::add_child( 'Tom' )->get_data()['html'];
		self::ok( false !== strpos( $html, '45,00 €' ), 'Summe in der Übersicht' );
		self::ok( false === strpos( $html, Flow::load()->data['booking'] ), 'Buchungskennung nicht im Browser' );
		self::same( 0, count( self::calls( 'registration' ) ), 'Vor dem Abschicken geht nichts raus' );
		self::age_flow();
		$html = self::browser( 'register', array( 'consent' => '1' ) )->get_data()['html'];
		$c    = array_column( array_column( self::calls( 'registration' ), 'body' ), 'registration' );
		self::same( array( 'regular', 'sibling' ), array_column( $c, 'ticket' ), 'Tickets in Reihenfolge' );
		self::same( $c[0]['booking_id'], $c[1]['booking_id'], 'Gemeinsame Buchung' );
		self::ok( $c[0]['id'] !== $c[1]['id'], 'Eigene Anmelde-IDs' );
		self::same( $c[0]['guardian'], $c[1]['guardian'], 'Gleiche Kontaktdaten' );
		self::ok( false !== strpos( $html, 'EVT3-REG1' ) && false !== strpos( $html, 'EVT3-REG2' ), 'Beide Verwendungszwecke' );
		$m = self::sent( 'bestätigt' );
		self::same( 1, count( $m ), 'Eine gemeinsame Mail' );
		foreach ( array( 'Emma Mustermann und Tom Mustermann', '25,00 €', '20,00 €', 'EVT3-REG1', 'EVT3-REG2', 'Zusammen: 45,00 €' ) as $x ) {
			self::ok( false !== strpos( $m[0]['message'], $x ), "Mail enthält $x" );
		}
		self::same( array( 'event', 'step', 'reg_ids', 'refused', 'already' ), array_keys( Flow::load()->data ), 'Personendaten nach dem Absenden gelöscht' );
	}

	public static function test_06j_siblings_queue_and_refusal(): void {
		$e = self::ticket_event();
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'registration' => array( 500, array() ) ) );
		self::browser( 'lookup', self::start_input( $e ) );
		self::fill();
		self::add_child( 'Tom' );
		self::finish();
		self::same( array( 'queued', 'queued' ), array_column( Db::regs_all(), 'status' ), 'Beide warten' );
		self::same( 2, count( self::calls( 'registration' ) ), 'Zweites Kind wird nach einem Ausfall nicht erst versucht' );
		self::nc( array( 'registration' => self::created( array( 'status' => 'active', 'payment_ref' => 'EVT3-REGq' ) ) ) );
		self::$http = array();
		self::make_due();
		Poller::run();
		self::make_due();
		Poller::run();
		self::same( array( 'Emma', 'Tom' ), array_map( static fn( $c ) => $c['body']['registration']['child']['first_name'], self::calls( 'registration' ) ), 'Reihenfolge bleibt beim Nachliefern' );
		self::same( array( 'active', 'active' ), array_column( Db::regs_all(), 'status' ), 'Beide nachgeliefert' );

		$_COOKIE = array();
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'registration' => static fn( $b ) => 'Pia' === $b['registration']['child']['first_name'] ? array( 422, array( 'error' => 'x' ) ) : self::created() ) );
		self::browser( 'lookup', self::start_input( $e, array( 'child_first_name' => 'Ole' ) ) );
		self::fill();
		self::add_child( 'Pia' );
		$html = self::finish()->get_data()['html'];
		self::ok( false !== strpos( $html, 'Nicht geklappt hat es für: Pia' ) && false !== strpos( $html, 'Ole Mustermann' ), 'Abgelehntes Geschwisterkind wird genannt' );
		self::same( 3, count( Db::regs_all() ), 'Abgelehnte Anmeldung nicht gespeichert' );
	}

	public static function test_06j2_new_sibling_of_a_registered_child(): void {
		$e  = self::ticket_event();
		$no = array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'registration' => static fn( $b ) => self::created( array( 'status' => 'active', 'ticket' => $b['registration']['ticket'], 'payment_ref' => 'EVT3-REGn' ) ) );
		self::nc( $no );
		self::browser( 'lookup', self::start_input( $e ) );
		self::fill();
		self::finish();
		$old = Db::regs_all()[0];

		$_COOKIE = array();
		self::$http = array();
		self::nc( $no );
		self::browser( 'lookup', self::start_input( $e ) );
		self::fill();
		self::add_child( 'Tom' );
		$r    = self::finish();
		$html = $r->get_data()['html'];
		$c    = array_column( array_column( self::calls( 'registration' ), 'body' ), 'registration' );
		self::same( array( 'Tom' ), array_column( array_column( $c, 'child' ), 'first_name' ), 'Nur das neue Kind wird angemeldet' );
		self::same( array( 'sibling', $old['booking_id'] ), array( $c[0]['ticket'] ?? '', $c[0]['booking_id'] ?? '' ), 'Geschwisterpreis über die vorhandene Buchung' );
		self::ok( false !== strpos( $html, 'gilt für: Tom Mustermann. Schon vorher angemeldet: Emma.' ), 'Abschlussseite nennt beide' );
		self::same( 2, count( Db::regs_all() ), 'Vorhandene Anmeldung bleibt' );
		self::same( $old, Db::reg( $old['reg_id'] ), 'und unverändert' );

		$_COOKIE = array();
		self::$http = array();
		self::nc( $no );
		self::browser( 'lookup', self::start_input( $e ) );
		self::fill();
		self::add_child( 'Tom' );
		$r = self::finish();
		self::same( 409, $r->get_status(), 'Alle schon angemeldet' );
		self::ok( false !== strpos( $r->get_data()['html'] . $r->get_data()['message'], 'Emma, Tom' ), 'Beide genannt' );
		self::same( 0, count( self::calls( 'registration' ) ), 'Nichts gesendet' );

		// Nextcloud lehnt das einzige neue Kind ab: Korrektur möglich, vorhandene Anmeldungen bleiben.
		$_COOKIE = array();
		self::nc( array( 'registration' => array( 422, array( 'error' => 'x' ) ) ) + $no );
		self::browser( 'lookup', self::start_input( $e ) );
		self::fill();
		self::add_child( 'Pia' );
		self::same( 422, self::finish()->get_status(), 'Ablehnung wird gemeldet' );
		self::same( 2, count( Db::regs_all() ), 'Nur die vorhandenen bleiben' );
	}

	public static function test_06k_start_and_pause(): void {
		$at = time() + 3600;
		$e  = self::make_event( array( 'registration' => array( 'starts_at' => $at, 'paused' => false ) ) );
		self::same( 'soon', Event::state( Db::event( $e ) ), 'Vor dem Start' );
		self::same( 'open', Event::state( Db::event( $e ), $at ), 'Genau zum Start offen' );
		$html = Form::shortcode( array( 'event' => $e ) );
		self::ok( false !== strpos( $html, wp_date( 'H:i', $at ) . ' Uhr' ) && false === strpos( $html, 'Jetzt anmelden' ), 'Startzeit statt Knopf' );
		self::same( 409, self::browser( 'begin', array( 'event' => $e ) )->get_status(), 'Vorher nicht möglich' );
		self::same( 409, self::browser( 'lookup', self::start_input( $e ) )->get_status(), 'Auch nicht direkt' );
		$view = static function ( string $id ): array {
			$q = new WP_REST_Request( 'GET', '/leiterrunde-anmeldung/v1/public/view' );
			$q->set_param( 'event', $id );
			return rest_do_request( $q )->get_data();
		};
		self::make_event( array( 'registration' => array( 'starts_at' => null, 'paused' => false ) ) );
		self::same( 'open', $view( $e )['state'], 'Ansicht meldet offen' );
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'registration' => self::created() ) );
		self::browser( 'lookup', self::start_input( $e ) );
		self::fill();
		self::make_event( array( 'registration' => array( 'starts_at' => null, 'paused' => true ) ) );
		self::same( 'paused', $view( $e )['state'], 'Ansicht meldet Pause' );
		self::ok( false !== strpos( $view( $e )['html'], 'gerade pausiert' ), 'Hinweis auf der Seite' );
		$r = self::finish();
		self::same( 409, $r->get_status(), 'Pause stoppt auch laufende Vorgänge' );
		self::same( null, self::only_reg(), 'Nichts gespeichert' );
		self::make_event();
		self::same( 'done', self::browser( 'register', array() )->get_data()['step'], 'Nach der Pause geht es ohne neues Ausfüllen weiter' );
		Db::event_set_hidden( $e, true );
		self::same( 'hidden', $view( $e )['state'], 'Ausgeblendet' );
		self::ok( false === strpos( $view( $e )['html'], 'Zeltlager' ), 'Ansicht verrät nichts Ausgeblendetes' );
	}

	public static function test_06l_back_and_edit(): void {
		$e = self::ticket_event();
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ) ) );
		self::browser( 'lookup', self::start_input( $e ) );
		self::same( 'fields:0', self::browser( 'person', array() )->get_data()['step'], 'Weiter' );
		self::same( 400, self::browser( 'register', array() )->get_status() >= 400 ? 400 : 0, 'Absenden erst nach der Übersicht' );
		self::same( 400, self::browser( 'guardian', self::details_input() )->get_status() >= 400 ? 400 : 0, 'Kein Schritt überspringbar' );
		self::same( 'person', self::browser( 'move', array( 'to' => 'back' ) )->get_data()['step'], 'Zurück' );
		self::fill();
		self::same( 'summary', Flow::load()->data['step'], 'Übersicht' );
		$html = self::browser( 'move', array( 'to' => 'contact' ) )->get_data()['html'];
		self::ok( false !== strpos( $html, 'value="Max Mustermann"' ), 'Angaben sind vorbelegt' );
		self::same( 'summary', self::browser( 'move', array( 'to' => 'back' ) )->get_data()['step'], 'Zurück zur Übersicht' );
		self::browser( 'move', array( 'to' => 'edit', 'n' => 0 ) );
		self::browser( 'person', array() );
		self::same( 'summary', self::browser( 'fields', array( 'fields' => array( 'swim' => 'Silber' ) ) )->get_data()['step'], 'Nach dem Ändern direkt zur Übersicht' );
		self::same( 'Silber', Flow::load()->data['persons'][0]['data']['swim'], 'Änderung gespeichert' );
		$many = array();
		for ( $i = 0; $i < 9; $i++ ) {
			$many[] = array( 'key' => "t$i", 'label' => "T$i", 'type' => 'text' );
		}
		self::same( 3, count( Controller::field_pages( Db::event( self::make_event( array( 'id' => 8, 'reg_fields' => $many ) ) ) ) ), 'Höchstens vier Fragen je Bildschirm' );
	}

	public static function test_06b_empty_data_is_object_and_lookup_token_after_verify(): void {
		$e = self::make_event( array( 'reg_fields' => array() ) );
		self::to_code_step( $e );
		self::browser( 'family-verify', array( 'code' => 'ABCD2345' ) );
		self::browser( 'guardian', array( 'guardian_name' => 'Max', 'guardian_email' => 'max@example.org' ) );
		self::age_flow();
		$r = self::browser( 'register', array( 'consent' => '1' ) );
		self::same( 'done', $r->get_data()['step'], 'Verifizierte Familie darf Adresse leer lassen' );
		$call = self::calls( 'registration' )[0];
		self::ok( false !== strpos( $call['args']['body'], '"data":{}' ), 'data ist ein JSON-Objekt' );
		self::same( 'LOOKUP-xyz', $call['body']['registration']['lookup_token'], 'lookup_token nach Code-Prüfung' );
		self::same( true, $call['body']['registration']['consent'], 'Einwilligung gesetzt' );
	}

	public static function test_06c_validation(): void {
		$e = self::make_event();
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ) ) );
		foreach ( array( array( 'child_first_name' => '' ), array( 'child_first_name' => array( 'x' ) ), array( 'child_birthdate' => '2014-13-01' ), array( 'child_birthdate' => '2999-01-01' ), array( 'child_last_name' => str_repeat( 'a', 200 ) ), array( 'child_first_name' => 'Gewinn https://spam.example' ), array( 'child_first_name' => 'spam.example' ) ) as $bad ) {
			self::same( 422, self::browser( 'lookup', self::start_input( $e, $bad ) )->get_status(), 'Suche abgelehnt: ' . key( $bad ) );
		}
		self::same( array(), self::$http, 'Ungültiges geht nicht an Nextcloud' );
		self::browser( 'lookup', self::start_input( $e ) );
		self::age_flow();
		$bad = array( 'fields' => array( 'swim' => 'Gold' ), 'guardian_email' => 'kaputt', 'guardian_mobile' => 'abc', 'guardian_house_number' => str_repeat( '1', 31 ), 'guardian_zip' => array( 1 ) );
		foreach ( $bad as $k => $v ) {
			$r = self::fill( array( $k => $v ) );
			self::same( 422, $r->get_status(), "Anmeldung abgelehnt: $k" );
			self::ok( isset( ( (array) $r->get_data()['errors'] )[ 'fields' === $k ? 'fields_swim' : $k ] ), "Fehler am Feld: $k" );
		}
		self::same( 0, count( self::calls( 'registration' ) ), 'Keine ungültige Anmeldung gesendet' );
		$many = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$many[] = array( 'key' => "t$i", 'label' => "T$i", 'type' => 'textarea' );
		}
		$ev = Db::event( self::make_event( array( 'id' => 20, 'reg_fields' => $many ) ) );
		self::browser( 'lookup', self::start_input( $ev['remote_id'] ) );
		$r = self::fill( array( 'fields' => array_fill_keys( array( 't0', 't1', 't2', 't3', 't4' ), str_repeat( 'x', 4000 ) ) ) );
		self::ok( isset( ( (array) $r->get_data()['errors'] )['form'] ), 'data über 16 KiB abgelehnt' );
		self::same( 400, self::browser( 'lookup', str_repeat( ' ', 70000 ) . '{}' )->get_status(), 'Zu große Anfrage' );
		self::same( 400, self::browser( 'lookup', 'a=b', 'application/x-www-form-urlencoded' )->get_status(), 'Nur JSON' );
	}

	public static function test_06d_idempotent_retry_and_queue(): void {
		$e = self::make_event();
		self::register_unknown( $e, array( 500, array( 'error' => 'internal error' ) ) );
		$calls = self::calls( 'registration' );
		self::same( 2, count( $calls ), 'Ein sofortiger Wiederholungsversuch' );
		self::same( $calls[0]['args']['body'], $calls[1]['args']['body'], 'Wiederholung mit derselben ID und denselben Daten' );
		$row = self::only_reg();
		self::same( 'queued', $row['status'], 'Bleibt in der Warteschlange' );
		self::ok( 0 === strpos( $row['payload_enc'], Crypto::PREFIX ), 'Payload nur verschlüsselt' );
		self::same( array(), self::$mails, 'Keine Mail ohne Antwort' );
		self::same( 'done', self::browser( 'register', self::details_input() )->get_data()['step'], 'Erneutes Absenden zeigt nur den Stand' );
		self::same( 2, count( self::calls( 'registration' ) ), 'Kein zusätzlicher Versand' );
		self::nc( array( 'registration' => self::created() ) );
		self::make_due();
		Poller::run();
		$row2 = self::only_reg();
		self::same( 'pending', $row2['status'], 'Cron liefert nach' );
		self::same( $calls[0]['body']['registration']['id'], self::calls( 'registration' )[2]['body']['registration']['id'], 'Cron nutzt dieselbe ID' );
		self::same( null, $row2['payload_enc'], 'Payload nach Erfolg gelöscht' );
		self::same( 1, count( self::sent( 'eingegangen' ) ), 'Eingangsmail nach Nachlieferung' );
	}

	public static function test_06e_rejection_allows_correction(): void {
		$e = self::make_event();
		$r = self::register_unknown( $e, array( 422, array( 'error' => 'guardian.name required SELECT * FROM geheim' ) ) );
		self::same( 422, $r->get_status(), 'Abgelehnt' );
		self::ok( false === strpos( wp_json_encode( $r->get_data() ), 'geheim' ), 'Fehlertext aus Nextcloud nicht sichtbar' );
		self::same( null, self::only_reg(), 'Kein lokaler Rest' );
		self::nc( array( 'registration' => self::created() ) );
		self::same( 'done', self::browser( 'register', self::details_input() )->get_data()['step'], 'Korrektur möglich' );
		$c = self::calls( 'registration' );
		self::same( $c[0]['body']['registration']['id'], $c[1]['body']['registration']['id'], 'Gleiche Anmelde-ID' );
	}

	public static function test_06f_duplicate_submission(): void {
		$e = self::make_event();
		self::register_unknown( $e, self::created() );
		self::same( 409, self::register_unknown( $e, self::created() )->get_status(), 'Zweite gleiche Anmeldung abgelehnt' );
		self::same( 1, count( Db::regs_all() ), 'Nur ein Eintrag' );
		self::same( 'done', self::register_unknown( $e, self::created(), array(), array( 'child_first_name' => 'Ben' ) )->get_data()['step'], 'Geschwisterkind erlaubt' );
	}

	/* ============================================ 7: Keine Zahlung bei pending */

	public static function test_07_pending_has_no_payment(): void {
		$e = self::make_event();
		$r = self::register_unknown( $e, self::created( array( 'payment_ref' => 'EVT3-REGgeheim' ) ) );
		$h = $r->get_data()['html'];
		self::ok( false === strpos( $h, 'EVT3' ) && false === strpos( $h, 'IBAN' ) && false === strpos( $h, 'DE02' ), 'Keine Zahlungsdaten auf der Seite' );
		self::ok( false !== strpos( $h, 'noch nicht bestätigt' ), 'Platz nicht bestätigt' );
		self::same( 1, count( self::$mails ), 'Genau eine Mail' );
		$m = self::$mails[0];
		self::same( 'max@example.org', $m['to'], 'An die eingegebene Adresse' );
		foreach ( array( 'IBAN', 'EVT3', 'Verwendungszweck', '25,00', 'DE02' ) as $x ) {
			self::ok( false === strpos( $m['message'], $x ), "Mail ohne $x" );
		}
		self::ok( false !== strpos( $m['message'], Event::date_label( gmdate( 'Y-m-d', time() + 20 * DAY_IN_SECONDS ) ) ), 'Nennt Ende des Vorverkaufs' );
		self::ok( false !== strpos( $m['message'], 'keine Werbung' ), 'Hinweis auf Servicenachricht' );
	}

	public static function test_07b_active_has_payment(): void {
		$e = self::make_event( array( 'presale' => null, 'bank_account' => array( 'holder' => 'Kolpingjugend', 'iban' => 'DE02120300000000202051', 'bic' => '', 'bank' => '' ) ) );
		$h = self::register_unknown( $e, self::created( array( 'status' => 'active', 'payment_ref' => 'EVT3-REGwp-7' ) ) )->get_data()['html'];
		self::ok( false !== strpos( $h, 'EVT3-REGwp-7' ), 'Verwendungszweck auf der Seite' );
		$m = self::sent( 'bestätigt' );
		self::same( 1, count( $m ), 'Bestätigungsmail' );
		self::ok( false !== strpos( $m[0]['message'], 'EVT3-REGwp-7' ) && false !== strpos( $m[0]['message'], 'DE02 1203' ) && false !== strpos( $m[0]['message'], '25,00' ), 'Zahlungshinweise in der Mail' );
		self::same( 0, count( self::sent( 'eingegangen' ) ), 'Keine Eingangsmail zusätzlich' );
		self::ok( false === strpos( $m[0]['message'], '{' ), 'Alle Platzhalter ersetzt' );
	}

	public static function test_07c_waitlist(): void {
		$e    = self::make_event( array( 'presale' => null ) );
		$full = array( 'free' => 0, 'waitlist' => true );
		self::ok( false === strpos( Form::entry( $e ), 'Warteliste' ), 'Vorher kein Hinweis' );

		// Der letzte Platz ging gerade weg: Nextcloud entscheidet, nicht das Formular.
		$h = self::register_unknown( $e, self::created( array( 'waitlisted' => true, 'places' => $full, 'payment_ref' => 'EVT3-REGgeheim' ) ) )->get_data()['html'];
		self::ok( false !== strpos( $h, 'Ihr steht auf der Warteliste' ) && false !== strpos( $h, 'noch kein Platz' ), 'Ergebnis nennt die Warteliste' );
		self::ok( false === strpos( $h, 'EVT3' ) && false === strpos( $h, 'IBAN' ), 'Keine Zahlungsdaten' );
		self::same( 1, count( self::$mails ), 'Eine Mail' );
		$m = self::sent( 'Warteliste' )[0]['message'];
		self::ok( false !== strpos( $m, 'nichts zu bezahlen' ) && false === strpos( $m, 'IBAN' ) && false === strpos( $m, '25,00' ) && false === strpos( $m, '{' ), 'Mail zur Warteliste ohne Zahlung' );

		self::same( array( 'open', 'waitlist' ), array( Event::state( Db::event( $e ) ), Event::view_state( Db::event( $e ) ) ), 'Anmeldung bleibt offen' );
		self::ok( false !== strpos( Form::entry( $e ), 'Alle Plätze sind vergeben' ) && false !== strpos( Form::entry( $e ), 'Auf die Warteliste' ), 'Hinweis vor der Anmeldung' );
		self::ok( false !== strpos( EventList::shortcode(), 'Warteliste offen' ), 'Hinweis in der Liste' );

		self::nc( array( 'registration_status' => self::status( 'pending', array( 'waitlisted' => true, 'places' => $full ) ) ) );
		self::make_due();
		Poller::run();
		self::same( 1, count( self::$mails ), 'Keine zweite Mail beim Warten' );
		self::nc( array( 'registration_status' => self::status( 'active', array( 'waitlisted' => false, 'places' => $full ) ) ) );
		self::make_due();
		Poller::run();
		self::make_due();
		Poller::run();
		$m = self::sent( 'bestätigt' );
		self::ok( 1 === count( $m ) && false !== strpos( $m[0]['message'], 'Platz frei geworden' ) && false !== strpos( $m[0]['message'], 'EVT3-REGwp-1' ) && false === strpos( $m[0]['message'], '{' ), 'Nachgerückt: Bestätigung mit Zahlung' );
		self::same( 0, (int) self::only_reg()['waitlisted'], 'Nicht mehr auf der Warteliste' );
	}

	public static function test_07d_waitlist_steps(): void {
		$e = self::make_event( array( 'presale' => null ) );
		Db::event_set_places( $e, array( 'places' => array( 'free' => 1, 'waitlist' => false ) ) );
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ) ) );
		self::browser( 'lookup', self::start_input( $e ) );
		self::ok( false === strpos( self::fill()->get_data()['html'], 'Warteliste' ), 'Ein Kind, ein Platz: kein Hinweis' );
		self::ok( false !== strpos( self::add_child( 'Tom' )->get_data()['html'], 'nur noch 1 Platz frei' ), 'Zwei Kinder, ein Platz' );
		$n = 0;
		self::nc( array( 'registration' => static function () use ( &$n ) {
			return ++$n > 1
				? self::created( array( 'waitlisted' => true, 'places' => array( 'free' => 0, 'waitlist' => true ) ) )
				: self::created( array( 'status' => 'active', 'payment_ref' => 'EVT3-REGwp-1', 'waitlisted' => false, 'places' => array( 'free' => 0, 'waitlist' => true ) ) );
		} ) );
		self::age_flow();
		$h = self::browser( 'register', self::details_input() )->get_data()['html'];
		self::ok( false !== strpos( $h, 'Bestätigt' ) && false !== strpos( $h, 'noch kein Platz' ) && false === strpos( $h, 'Ihr steht auf' ), 'Jedes Kind mit eigenem Stand' );
		self::same( array( 1, 1, 2 ), array( count( self::sent( 'bestätigt' ) ), count( self::sent( 'Warteliste' ) ), count( self::$mails ) ), 'Je Stand eine Mail' );
		self::ok( false === strpos( self::sent( 'bestätigt' )[0]['message'], 'frei geworden' ), 'Bestätigung ohne Hinweis aufs Nachrücken' );

		self::browser( 'lookup', self::start_input( $e, array( 'child_first_name' => 'Lea' ) ) );
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ) ) );
		self::browser( 'lookup', self::start_input( $e, array( 'child_first_name' => 'Lea' ) ) );
		self::ok( false !== strpos( self::fill()->get_data()['html'], 'Auf die Warteliste setzen' ), 'Voll: Knopf nennt die Warteliste' );

		foreach ( array( array(), array( 'places' => 'x' ), array( 'places' => array( 'free' => -1, 'waitlist' => false ) ), array( 'places' => array( 'free' => 3 ) ) ) as $bad ) {
			Db::event_set_places( $e, $bad );
			self::ok( Event::has_waitlist( Db::event( $e ) ), 'Ungültige oder fehlende Angaben ändern nichts' );
		}
		Db::event_set_places( $e, array( 'places' => array( 'free' => null, 'waitlist' => false ) ) );
		self::ok( null === Db::event( $e )['free_places'] && ! Event::has_waitlist( Db::event( $e ) ), 'Ohne Begrenzung' );
	}

	/* ================================================== 8: Statusabfrage */

	public static function test_08_poll_exactly_once(): void {
		$e = self::make_event();
		self::register_unknown( $e, self::created() );
		$id = self::only_reg()['reg_id'];
		self::nc( array( 'registration_status' => self::status( 'pending' ) ) );
		self::make_due();
		Poller::run();
		self::same( array( 'action' => 'registration_status', 'registration' => array( 'id' => $id, 'event_id' => $e ) ), self::calls( 'registration_status' )[0]['body'], 'Statusanfrage exakt wie vereinbart' );
		self::same( 0, count( self::sent( 'bestätigt' ) ), 'Noch keine Bestätigung' );
		self::nc( array( 'registration_status' => self::status( 'active' ) ) );
		for ( $i = 0; $i < 3; $i++ ) {
			self::make_due();
			Poller::run();
		}
		self::same( 1, count( self::sent( 'bestätigt' ) ), 'Genau eine Bestätigung' );
		self::same( 1, count( self::sent( 'eingegangen' ) ), 'Genau eine Eingangsmail' );
		self::ok( false !== strpos( self::sent( 'bestätigt' )[0]['message'], 'EVT3-REGwp-1' ), 'Mit Zahlungsreferenz' );
		self::same( 'EVT3-REGwp-1', self::only_reg()['payment_ref'], 'Referenz gespeichert' );
		self::same( 2, count( self::calls( 'registration_status' ) ), 'Nach Bestätigung keine weiteren Abfragen' );
	}

	public static function test_08b_mail_failure_is_retried(): void {
		$e = self::make_event();
		self::register_unknown( $e, self::created() );
		self::$mail_ok = false;
		self::nc( array( 'registration_status' => self::status( 'active' ) ) );
		self::make_due();
		Poller::run();
		self::same( 0, (int) self::only_reg()['mail_confirmed'], 'Nicht als versendet markiert' );
		self::$mail_ok = true;
		self::make_due();
		Poller::run();
		self::make_due();
		Poller::run();
		self::same( 1, count( self::sent( 'bestätigt' ) ), 'Nach Mailfehler genau einmal nachgeholt' );
	}

	public static function test_08c_cancel_backoff_and_claims(): void {
		$e = self::make_event();
		self::register_unknown( $e, self::created() );
		$id = self::only_reg()['reg_id'];
		self::nc( array( 'registration_status' => array( 500, array() ) ) );
		$waits = array();
		for ( $i = 0; $i < 3; $i++ ) {
			self::make_due();
			Poller::run();
			$waits[] = (int) self::only_reg()['next_run_at'] - time();
		}
		self::ok( $waits[0] < $waits[1] && $waits[1] < $waits[2] && 'pending' === self::only_reg()['status'], 'Wartezeit wächst, bleibt vorgemerkt' );
		self::same( Registrar::MAX_BACKOFF, Registrar::backoff( 50 ), 'Wartezeit gedeckelt' );
		self::nc( array( 'registration_status' => self::status( 'cancelled' ) ) );
		self::make_due();
		Poller::run();
		$n = count( self::calls( 'registration_status' ) );
		self::make_due();
		Poller::run();
		self::same( $n, count( self::calls( 'registration_status' ) ), 'Nach Storno keine Abfragen' );
		self::same( 1, count( self::sent( 'storniert' ) ), 'Genau eine Storno-Mail' );
		self::ok( Db::reg_claim( $id, 'mail_confirmed', 0, 1 ) && ! Db::reg_claim( $id, 'mail_confirmed', 0, 1 ), 'Nur ein Prozess darf senden' );
	}

	public static function test_08d_retention(): void {
		$e = self::make_event();
		self::register_unknown( $e, self::created() );
		$end = Event::ends_at( Db::event( $e ) );
		self::same( 0, Db::purge( $end + 29 * DAY_IN_SECONDS, 30 * DAY_IN_SECONDS ), 'Innerhalb der Frist behalten' );
		self::same( 1, Db::purge( $end + 31 * DAY_IN_SECONDS, 30 * DAY_IN_SECONDS ), 'Nach der Frist gelöscht' );
		self::same( null, self::only_reg(), 'Keine lokalen Daten mehr' );
	}

	/* ==================================================== 9: Rate-Limits */

	public static function test_09_rate_limits(): void {
		$e = self::make_event();
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ) ) );
		$codes = array();
		$kid   = static fn( int $i ) => self::start_input( $e, array( 'child_first_name' => 'Kind' . chr( 65 + $i ) ) );
		for ( $i = 0; $i < 21; $i++ ) {
			$codes[] = self::browser( 'lookup', $kid( $i ) )->get_status();
		}
		self::same( array_merge( array_fill( 0, 20, 200 ), array( 429 ) ), $codes, 'Suche: 20 je 10 Minuten' );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';
		self::same( 429, self::browser( 'lookup', self::start_input( $e ) )->get_status(), 'Gefälschter X-Forwarded-For hilft nicht' );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.6';
		self::same( 200, self::browser( 'lookup', self::start_input( $e ) )->get_status(), 'Andere IP nicht betroffen' );
		global $wpdb;
		self::ok( false === strpos( wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Db::table( 'limits' ) ) ), '203.0.113' ), 'Keine IP im Klartext' );
		$now = time();
		for ( $i = 0; $i < 20; $i++ ) {
			RateLimiter::hit( array( array( 'tag', 20, DAY_IN_SECONDS ) ), $now );
		}
		self::ok( ! RateLimiter::hit( array( array( 'tag', 20, DAY_IN_SECONDS ) ), $now + 3600 ), 'Tageslimit' );
		self::ok( RateLimiter::hit( array( array( 'tag', 20, DAY_IN_SECONDS ) ), $now + DAY_IN_SECONDS + 1 ), 'Fenster läuft ab' );
	}

	public static function test_09a_child_limit_and_outages(): void {
		$e  = self::make_event();
		$go = static function ( int $n, int $ip ) use ( $e ): array {
			$_SERVER['REMOTE_ADDR'] = "198.51.100.$ip";
			$out                    = array();
			for ( $i = 0; $i < $n; $i++ ) {
				$out[] = self::browser( 'lookup', self::start_input( $e ) )->get_status();
			}
			return $out;
		};
		// Nextcloud zeigt seine Update-Seite (200, aber kein JSON) oder ist aus: zählt nicht.
		self::nc( array( 'family_lookup' => array( 200, array() ) ) );
		self::same( array_fill( 0, 30, 502 ), $go( 30, 1 ), 'Störungen sperren niemanden aus' );
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ) ) );
		self::same( array_fill( 0, 6, 200 ), $go( 6, 1 ), 'Danach geht es normal weiter' );
		self::same( array( 429 ), $go( 1, 2 ), 'Sechs Suchen je Kind und Stunde, auch von anderer Adresse' );

		self::to_code_step( $e = self::make_event() );
		self::nc( array( 'family_verify' => array( 503, array() ) ) );
		for ( $i = 0; $i < 7; $i++ ) {
			$last = self::browser( 'family-verify', array( 'code' => 'ABCD2345' ) )->get_status();
		}
		self::same( 429 === $last ? 'gesperrt' : 'frei', 'frei', 'Störung bei der Code-Prüfung zählt nicht' );
	}

	public static function test_09b_challenge_limit_across_ips(): void {
		$e = self::make_event();
		self::to_code_step( $e );
		for ( $i = 1; $i <= 5; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = "203.0.113.$i";
			self::same( 403, self::browser( 'family-verify', array( 'code' => 'WRNG2345' ) )->get_status(), "Versuch $i" );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
		self::same( 429, self::browser( 'family-verify', array( 'code' => 'ABCD2345' ) )->get_status(), 'Sechster Versuch gesperrt, auch von neuer IP' );
		self::same( 5, count( self::calls( 'family_verify' ) ), 'Gesperrter Versuch geht nicht an Nextcloud' );
	}

	public static function test_09c_client_ip(): void {
		$x = array( 'REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7' );
		self::same( array( '10.0.0.2', '', '' ), array( ClientIp::unknown_proxy( $x, '' ), ClientIp::unknown_proxy( $x, '10.0.0.0/8' ), ClientIp::unknown_proxy( array( 'REMOTE_ADDR' => '198.51.100.7' ), '' ) ), 'Nicht eingetragener Proxy fällt auf' );
		$s = array( 'REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.7, 10.0.0.9' );
		self::same( '10.0.0.2', ClientIp::resolve( $s, '' ), 'Ohne Einstellung zählt REMOTE_ADDR' );
		self::same( '198.51.100.7', ClientIp::resolve( $s, '10.0.0.0/8' ), 'Hinter Proxy: letzter fremder Eintrag' );
		self::same( '9.9.9.9', ClientIp::resolve( array( 'REMOTE_ADDR' => '9.9.9.9' ) + $s, '10.0.0.0/8' ), 'Direkter Zugriff am Proxy vorbei' );
		self::ok( ! ClientIp::valid_range( '0.0.0.0/0' ) && ! ClientIp::valid_range( 'abc' ), 'Unsinnige Netze abgelehnt' );
	}

	public static function test_09d_abuse_controls(): void {
		$e = self::make_event();
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ) ) );
		self::same( 400, self::browser( 'lookup', self::start_input( $e, array( 'lranm_hp_url' => 'x' ) ) )->get_status(), 'Honeypot' );
		self::same( 422, self::browser( 'lookup', self::start_input( $e, array( 'lranm_t' => self::old_token( 0 ) ) ) )->get_status(), 'Zu schnell ausgefüllt' );
		self::same( 422, self::browser( 'lookup', self::start_input( $e, array( 'lranm_t' => '1.fake' ) ) )->get_status(), 'Gefälschter Zeitwert' );
		$_SERVER['HTTP_ORIGIN'] = 'https://boese.example';
		self::same( 400, self::browser( 'lookup', self::start_input( $e ) )->get_status(), 'Fremde Herkunft' );
		$_SERVER['HTTP_ORIGIN'] = untrailingslashit( home_url() );
		self::same( 200, self::browser( 'lookup', self::start_input( $e ) )->get_status(), 'Eigene Herkunft' );
		self::fill();
		self::same( 422, self::browser( 'register', array() )->get_status(), 'Zu schnell abgeschickt' );
	}

	/* ====================================================== 10: Schwärzung */

	public static function test_10_redaction(): void {
		$token = '1714507200.5.2.' . str_repeat( 'ab12', 16 );
		$out   = Redactor::text( "Fehler für max@example.org Tel +49 170 1234567 geb. 2014-03-02 Token $token Code ABCD2345" );
		foreach ( array( 'max@', '1234567', '2014', 'ab12', 'ABCD2345', '1714507200' ) as $x ) {
			self::ok( false === strpos( $out, $x ), "Geschwärzt: $x" );
		}
		$ctx = wp_json_encode( Redactor::context( array( 'action' => 'registration', 'child_name' => 'Emma Mustermann', 'street' => 'Musterstr.', 'lookup_token' => 'x', 'guardian' => array( 'name' => 'Max' ) ) ) );
		self::ok( false === strpos( $ctx, 'Emma' ) && false === strpos( $ctx, 'Muster' ) && false === strpos( $ctx, 'Max' ), 'Unbekannte Felder immer geschwärzt' );
	}

	public static function test_10b_diagnostics_and_ops_mail_have_no_pii(): void {
		$e = self::make_event();
		self::nc( array( 'family_lookup' => static fn( $b ) => array( 500, array( 'error' => 'Emma Mustermann max@example.org CH-TOKEN' ) ) ) );
		for ( $i = 0; $i < 4; $i++ ) {
			self::browser( 'lookup', self::start_input( $e ) );
		}
		self::same( 4, count( Diagnostics::entries() ), 'Fehler aufgezeichnet' );
		self::same( 1, count( self::$mails ), 'Eine Störungsmail nach dem dritten Fehler' );
		self::same( 'ops@example.org', self::$mails[0]['to'], 'An die Betriebsadresse' );
		$all = wp_json_encode( Diagnostics::entries() ) . self::$mails[0]['message'];
		foreach ( array( 'Emma', 'Mustermann', 'max@', 'CH-TOKEN', self::$secret ) as $x ) {
			self::ok( false === strpos( $all, $x ), "Diagnose ohne $x" );
		}
	}

	/* ================================================== Zusammenführung */

	public static function test_11_merge(): void {
		$token = ( time() + 14 * DAY_IN_SECONDS ) . '.5.7.2.' . str_repeat( 'ab', 32 );
		$e     = self::make_event();
		$r     = self::register_unknown( $e, self::created( array( 'email_match' => true, 'merge_token' => $token ) ) );
		self::ok( false === strpos( wp_json_encode( $r->get_data() ), $token ), 'Token nicht in der Antwort' );
		$m = self::sent( 'zusammenführen' );
		self::same( 1, count( $m ), 'Merge-Mail' );
		self::same( 'max@example.org', $m[0]['to'], 'An die eingegebene Adresse' );
		self::ok( false !== strpos( $m[0]['message'], Merge::link( $token ) ), 'Link enthalten' );
		self::same( null, self::only_reg()['merge_enc'], 'Token nach Versand gelöscht' );
		$_COOKIE = array();
		self::browser( 'lookup', self::start_input( $e, array( 'child_first_name' => 'Ole' ) ) );
		self::fill();
		self::add_child( 'Pia' );
		self::finish();
		self::same( 2, count( self::sent( 'zusammenführen' ) ), 'Geschwister: nur eine weitere Merge-Mail' );
		self::same( 0, count( self::calls( 'guardian_verify' ) ), 'Nichts ohne Bestätigung' );

		self::same( 400, self::browser( 'merge-confirm', array( 'merge_token' => $token ) )->get_status(), 'Token im Body wird ignoriert' );
		Flow::start( array( 'merge_token' => $token ), Flow::MERGE_COOKIE );
		self::nc( array( 'guardian_verify' => array( 200, array( 'ok' => true, 'verified' => true, 'guardian_id' => 2, 'child_id' => 5 ) ) ) );
		$r = self::browser( 'merge-confirm', array() );
		self::same( array( 'ok' => true ), $r->get_data(), 'Nur Erfolg, keine Familiendaten' );
		self::same( array( 'action' => 'guardian_verify', 'verify' => array( 'merge_token' => $token ) ), end( self::$http )['body'], 'Merge-Payload' );
		self::same( 400, self::browser( 'merge-confirm', array() )->get_status(), 'Nur einmal verwendbar' );
		self::ok( Merge::looks_expired( '1500000000.1.2.3.x' ) && ! Merge::plausible( 'a b' ), 'Formprüfung' );
	}

	/* ==================================================== Einstellungen */

	public static function test_12_settings(): void {
		self::ok( Settings::url_allowed( 'https://cloud.example.org/x', false ), 'HTTPS erlaubt' );
		self::ok( ! Settings::url_allowed( 'http://cloud.example.org/x', true ), 'HTTP zu fremdem Host nie' );
		self::ok( ! Settings::url_allowed( 'http://localhost/x', false ) && Settings::url_allowed( 'http://localhost/x', true ), 'HTTP lokal nur mit Schalter' );
		$s = Settings::sanitize( array( 'secret' => 'neu', 'sync_url' => 'http://cloud.example.org/x' ) );
		self::same( 'neu', Crypto::decrypt( $s['secret'] ), 'Secret verschlüsselt' );
		self::same( 'neu', Crypto::decrypt( Settings::sanitize( $s )['secret'] ), 'Doppelter Aufruf verschlüsselt nicht doppelt' );
		self::same( 'https://cloud.example.org/index.php/apps/leiterrunde/api/sync', $s['sync_url'], 'Unsichere URL verworfen' );
		self::same( Crypto::decrypt( Settings::get( 'secret' ) ), Crypto::decrypt( Settings::sanitize( array() )['secret'] ), 'Leeres Feld behält Secret' );
		if ( ! defined( 'LR_SHARED_SECRET' ) ) {
			ob_start();
			Admin::field( array( 'key' => 'secret', 'type' => 'secret', 'help' => '' ) );
			$html = ob_get_clean();
			self::ok( false === strpos( $html, self::$secret ) && false === strpos( $html, Crypto::PREFIX ), 'Secret nicht im Admin-HTML' );
		}
		update_option( Settings::OPTION, array( 'sender_email' => 'team@example.org' ) + Settings::all() );
		self::same( 'team@example.org', Settings::sanitize( array( 'sender_email' => 'team@example' ) )['sender_email'], 'Tippfehler löscht nichts' );
		self::same( '', Settings::sanitize( array( 'sender_email' => '' ) )['sender_email'], 'Leeren geht' );
		self::same( 'warning', Admin::describe_test( array( 'ok' => false, 'code' => 400, 'error' => 'unknown action' ) )[0], 'Alte Nextcloud-App wird erkannt' );
		self::same( 'error', Admin::describe_test( array( 'ok' => false, 'code' => 401, 'error' => 'invalid signature' ) )[0], 'Falsches Secret wird erkannt' );
	}

	/* ============================================================= Flyer */

	private static function flyer_files(): array {
		return array_values( array_diff( array_map( 'basename', (array) glob( Flyer::dir() . '/*.pdf' ) ), array( 'index.php' ) ) );
	}

	private static function flyer_reply( string $pdf, array $over = array() ): Closure {
		return static function ( $b ) use ( $pdf, $over ) {
			$sha = hash( 'sha256', $pdf );
			$f   = array( 'sha256' => $sha, 'size' => strlen( $pdf ) );
			if ( $b['flyer']['known_sha256'] !== $sha ) {
				$f['data'] = base64_encode( $pdf );
			}
			return array( 200, array( 'ok' => true, 'flyer' => array_merge( $f, $over ) ) );
		};
	}

	public static function test_13_flyer(): void {
		self::clear_flyers();
		$one = "%PDF-1.4\nEins";
		$two = "%PDF-1.4\nZwei";
		$e   = self::make_event();
		self::same( array( $e ), self::$scheduled, 'Abholung nach dem Push geplant' );
		self::same( '', Flyer::html( Db::event( $e ) ), 'Ohne Flyer keine Ausgabe' );

		self::nc( array() );
		self::same( 'unsupported', Flyer::refresh( Db::event( $e ) ), 'Ältere App erkannt' );
		self::same( 0, count( Diagnostics::entries() ), 'Ältere App ist keine Störung' );

		self::nc( array( 'event_flyer' => self::flyer_reply( $one ) ) );
		Flyer::run( $e );
		self::same( array( 'action' => 'event_flyer', 'flyer' => array( 'event_id' => $e, 'known_sha256' => '' ) ), end( self::$http )['body'], 'Abruf' );
		self::same( 1, count( self::flyer_files() ), 'Flyer gespeichert' );
		$html = Flyer::html( Db::event( $e ) );
		self::ok( false !== strpos( $html, self::flyer_files()[0] ) && false !== strpos( $html, 'Flyer: Zeltlager' ), 'Flyer wird angezeigt' );
		self::ok( false !== strpos( Form::shortcode( array( 'event' => $e ) ), 'lranm-flyer' ), 'Flyer steht auf der Seite' );
		self::ok( false !== strpos( $html, 'data-lranm-pdf=' ), 'Browser kann weitere Seiten zeichnen' );
		$jpg = Flyer::dir() . '/' . pathinfo( self::flyer_files()[0], PATHINFO_FILENAME ) . '.jpg';
		imagejpeg( imagecreatetruecolor( 20, 30 ), $jpg );
		$html = Flyer::html( Db::event( $e ) );
		self::ok( false !== strpos( $html, '<img ' ) && false !== strpos( $html, 'data-lranm-pdf=' ), 'Erste Seite vom Server, weitere im Browser' );
		$base = substr( $jpg, 0, -4 );
		copy( $jpg, $base . '-2.jpg' );
		file_put_contents( $base . '.pages', '2' );
		$html = Flyer::html( Db::event( $e ) );
		self::ok( 2 === substr_count( $html, '<img ' ) && false !== strpos( $html, '#page=2' ) && false === strpos( $html, 'data-lranm-pdf' ), 'Alle Seiten vom Server, ohne Skript' );
		array_map( 'wp_delete_file', array( $jpg, $base . '-2.jpg', $base . '.pages' ) );
		self::same( 'unchanged', Flyer::refresh( Db::event( $e ) ), 'Unveränderter Flyer wird nicht neu geladen' );
		self::push( self::event_payload( array( 'title' => 'Neuer Titel' ) ) );
		self::same( hash( 'sha256', $one ), Db::event( $e )['flyer_sha'], 'Push lässt den Flyer stehen' );

		foreach ( array(
			'falsche Prüfsumme' => self::flyer_reply( $two, array( 'sha256' => str_repeat( 'a', 64 ) ) ),
			'keine PDF'         => self::flyer_reply( '<script>alert(1)</script>' ),
			'kein Base64'       => self::flyer_reply( $two, array( 'data' => '***' ) ),
			'Pfad als Prüfsumme' => self::flyer_reply( $two, array( 'sha256' => '../../x' ) ),
			'Netzfehler'        => new WP_Error( 'http', 'cURL error 7: x' ),
		) as $label => $reply ) {
			self::nc( array( 'event_flyer' => $reply ) );
			self::same( 'error', Flyer::refresh( Db::event( $e ) ), "Abgelehnt: $label" );
			self::same( hash( 'sha256', $one ), Db::event( $e )['flyer_sha'], "Alter Flyer bleibt: $label" );
		}

		self::nc( array( 'event_flyer' => self::flyer_reply( $two ) ) );
		Poller::run();
		self::same( hash( 'sha256', $two ), Db::event( $e )['flyer_sha'], 'Cron holt den neuen Flyer' );
		self::same( 1, count( self::flyer_files() ), 'Alte Datei gelöscht' );

		self::nc( array( 'event_flyer' => array( 200, array( 'ok' => true, 'flyer' => null ) ) ) );
		self::same( 'none', Flyer::refresh( Db::event( $e ) ), 'Zurückgezogen' );
		self::same( array(), self::flyer_files(), 'Datei gelöscht' );
		self::same( '', Flyer::html( Db::event( $e ) ), 'Keine Anzeige mehr' );

		self::nc( array( 'event_flyer' => self::flyer_reply( $one ) ) );
		Flyer::refresh( Db::event( $e ) );
		Db::event_set_hidden( $e, true );
		$n = count( self::$http );
		self::same( 'none', Flyer::refresh( Db::event( $e ) ), 'Ausgeblendet' );
		self::same( array(), self::flyer_files(), 'Ausgeblendete Veranstaltung hat keine öffentliche Datei' );
		self::same( $n, count( self::$http ), 'Kein Abruf für ausgeblendete Veranstaltungen' );
	}

	/* ============================================================= Seiten */

	private static function event_on( int $id, string $title, string $from, ?string $to = null, array $over = array() ): array {
		return Db::event( self::make_event( $over + array( 'id' => $id, 'title' => $title, 'start_date' => $from, 'end_date' => $to, 'reg_deadline' => null ) ) );
	}

	private static function resolve( string $year, string $name ): int {
		return (int) ( Page::resolve( array( 'post_type' => Page::TYPE, Page::YEAR => $year, 'name' => $name ) )['p'] ?? 0 );
	}

	public static function test_14_pages(): void {
		add_filter( 'pre_option_permalink_structure', $pretty = static fn() => '/%postname%/' );
		$a = self::event_on( 1, 'Frühlingsfest 2031', '2031-04-05' );
		$b = self::event_on( 2, 'Frühlingsfest 2032', '2032-04-05' );
		$c = self::event_on( 3, 'Frühlingsfest', '2031-05-05' );
		self::same( home_url( '/veranstaltung/2031/fruehlingsfest' ), untrailingslashit( Page::url( $a ) ), 'Adresse mit Jahr, ohne doppeltes Jahr' );
		self::same( home_url( '/veranstaltung/2032/fruehlingsfest' ), untrailingslashit( Page::url( $b ) ), 'Gleicher Name in anderem Jahr' );
		self::same( home_url( '/veranstaltung/2031/fruehlingsfest-2' ), untrailingslashit( Page::url( $c ) ), 'Gleicher Name im selben Jahr' );
		self::same( array( (int) $a['post_id'], (int) $b['post_id'], (int) $c['post_id'] ), array( self::resolve( '2031', 'fruehlingsfest' ), self::resolve( '2032', 'fruehlingsfest' ), self::resolve( '2031', 'fruehlingsfest-2' ) ), 'Adressen führen zur richtigen Seite' );
		self::same( 0, self::resolve( '2030', 'fruehlingsfest' ), 'Falsches Jahr bei mehreren Treffern: nicht gefunden' );

		wp_update_post( array( 'ID' => (int) $a['post_id'], 'post_content' => 'Eigener Text' ) );
		$a2 = self::event_on( 1, 'Neuer Name', '2033-04-05' );
		self::same( $a['post_id'], $a2['post_id'], 'Aktualisierung behält die Seite' );
		self::same( 'Neuer Name', get_post( (int) $a['post_id'] )->post_title, 'Titel folgt Nextcloud' );
		self::same( 'Eigener Text', get_post( (int) $a['post_id'] )->post_content, 'Eigener Text bleibt' );
		self::same( home_url( '/veranstaltung/2033/fruehlingsfest' ), untrailingslashit( Page::url( $a2 ) ), 'Name in der Adresse bleibt, Jahr folgt dem Datum' );
		self::same( (int) $c['post_id'], self::resolve( '2030', 'fruehlingsfest-2' ), 'Verschobener Termin: alte Adresse findet die Seite' );

		Db::event_set_hidden( $b['remote_id'], true );
		Page::sync( $b['remote_id'] );
		self::same( 'draft', get_post_status( (int) $b['post_id'] ), 'Ausgeblendet: Seite nicht öffentlich' );
		self::same( '', Page::url( Db::event( $b['remote_id'] ) ), 'Ausgeblendet: keine Adresse' );
		$draft = self::event_on( 4, 'Entwurf', '2031-01-01', null, array( 'status' => 'draft' ) );
		self::same( 0, (int) $draft['post_id'], 'Entwurf bekommt keine Seite' );
		self::ok( ! user_can( 1, 'delete_post', (int) $a['post_id'] ), 'Seiten lassen sich nicht aus Versehen löschen' );
		remove_filter( 'pre_option_permalink_structure', $pretty );
	}

	public static function test_15_lists(): void {
		$soon = self::event_on( 1, 'Bald <b>da</b> & mehr', gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ) );
		self::event_on( 2, 'Läuft', gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ), Event::today() );
		self::event_on( 3, 'Später', gmdate( 'Y-m-d', time() + 50 * DAY_IN_SECONDS ) );
		for ( $i = 0; $i < 30; $i++ ) {
			self::event_on( 100 + $i, "Alt $i.", ( 2010 + intdiv( $i, 5 ) ) . '-0' . ( 1 + $i % 5 ) . '-10' );
		}
		self::event_on( 200, 'Geheim', gmdate( 'Y-m-d', time() + 9 * DAY_IN_SECONDS ), null, array( 'status' => 'draft' ) );
		$html = EventList::shortcode();
		self::ok( strpos( $html, 'Läuft</a>' ) < strpos( $html, 'Bald' ) && strpos( $html, 'Bald' ) < strpos( $html, 'Später' ), 'Kommende nach Datum, letzter Tag zählt mit' );
		self::ok( false === strpos( $html, 'Alt ' ) && false === strpos( $html, 'Geheim' ), 'Ohne vergangene und Entwürfe' );
		self::ok( false === strpos( $html, '<b>da' ), 'Kein HTML aus dem Titel' );
		self::ok( false !== strpos( $html, esc_url( Page::url( $soon ) ) ) && false !== strpos( $html, esc_url( Page::list_url() ) ), 'Links zur Seite und zur Übersicht' );
		$two = EventList::shortcode( array( 'anzahl' => '2' ) );
		self::ok( false !== strpos( $two, 'Bald' ) && false === strpos( $two, 'Später' ), 'Anzahl begrenzt' );

		$all = EventList::shortcode( array( 'vergangene' => 'ja' ) );
		self::ok( strpos( $all, 'Alt 29.' ) < strpos( $all, 'Alt 28.' ) && false !== strpos( $all, 'data-lranm-page="2"' ), 'Neueste zuerst, mit Link zu älteren' );
		$seen  = array();
		$years = array();
		$page  = 1;
		do {
			$q = new WP_REST_Request( 'GET', '/leiterrunde-anmeldung/v1/public/past' );
			$q->set_param( 'page', $page );
			$d = rest_do_request( $q )->get_data();
			preg_match_all( '/Alt (\d+)\./', $d['html'], $m );
			preg_match_all( '/<h3>(\d{4})</', $d['html'], $y );
			$seen  = array_merge( $seen, $m[1] );
			$years = array_merge( $years, $y[1] );
			$page  = $d['more'];
		} while ( $page && count( $seen ) < 99 );
		self::same( array_map( 'strval', range( 29, 0 ) ), $seen, 'Nachladen liefert jede genau einmal' );
		self::same( array( '2015', '2014', '2013', '2012', '2011', '2010' ), $years, 'Jede Jahreszahl genau einmal' );
		$q->set_param( 'page', 'x' );
		self::same( 400, rest_do_request( $q )->get_status(), 'Ungültige Seite abgelehnt' );
	}

	public static function test_15b_presale_in_list(): void {
		$start = gmdate( 'Y-m-d', time() + 50 * DAY_IN_SECONDS );
		$list  = static function ( string $until ) use ( $start ): string {
			self::event_on( 1, 'Zeltlager', $start, null, array( 'reg_deadline' => null, 'presale' => array( 'enabled' => true, 'until' => $until, 'verification_valid_days' => 30 ) ) );
			return EventList::shortcode();
		};
		$text = static fn( string $until ): string => 'Vorverkauf für Mitglieder bis ' . str_replace( ' ', "\u{00A0}", Event::short_day( $until ) );
		$day  = static fn( int $offset ): string => ( new DateTimeImmutable( Event::today() ) )->modify( "$offset days" )->format( 'Y-m-d' );
		self::same( '5. Januar', Event::short_day( '2031-01-05' ), 'Tag und Monat, deutsch' );
		$html = $list( $day( 10 ) );
		self::ok( str_contains( $html, $text( $day( 10 ) ) ) && ! str_contains( $html, 'Anmeldung offen' ), 'Vorverkauf mit Enddatum' );
		self::ok( str_contains( $list( $day( 0 ) ), $text( $day( 0 ) ) ), 'Letzter Tag zählt zum Vorverkauf' );
		$html = $list( $day( -1 ) );
		self::ok( str_contains( $html, 'Anmeldung offen' ) && ! str_contains( $html, 'Vorverkauf' ), 'Am Tag danach: Anmeldung offen' );
		$e = self::event_on( 1, 'Zeltlager', $start, null, array( 'reg_deadline' => null ) );
		Db::event_set_places( $e['remote_id'], array( 'places' => array( 'free' => 0, 'waitlist' => true ) ) );
		$html = EventList::shortcode();
		self::ok( str_contains( $html, 'Warteliste offen' ) && ! str_contains( $html, 'Vorverkauf' ), 'Ausgebucht: Warteliste statt Vorverkauf' );
	}

	public static function test_16_dates_and_page_content(): void {
		$d = static fn( $a, $b ) => array( 'start_date' => $a, 'end_date' => $b );
		self::same( array( '1.–5.', 'Juli 2031' ), Event::date_parts( $d( '2031-07-01', '2031-07-05' ) ), 'Im selben Monat' );
		self::same( array( '28.7.–3.8.', '2031' ), Event::date_parts( $d( '2031-07-28', '2031-08-03' ) ), 'Über den Monatswechsel' );
		self::same( array( '26.12.–6.1.', '2026/27' ), Event::date_parts( $d( '2026-12-26', '2027-01-06' ) ), 'Über den Jahreswechsel' );
		self::same( array( '3.', 'März' ), Event::date_parts( $d( '2031-03-03', '' ), false ), 'Ein Tag, deutsch' );
		self::same( '26. Dezember 2026 bis 6. Januar 2027', Event::long_label( $d( '2026-12-26', '2027-01-06' ) ), 'Ausgeschrieben' );
		self::same( 'Samstag, 5. April 2031', Event::long_label( $d( '2031-04-05', '' ) ), 'Mit Wochentag' );

		$html = Page::html( Db::event( self::make_event() ), '<p>Extra</p>' );
		self::ok( false !== strpos( $html, 'Jetzt anmelden' ) && false !== strpos( $html, 'Eine Woche am See' ) && false !== strpos( $html, '<p>Extra</p>' ), 'Anmeldung, Beschreibung und eigener Text' );
		self::same( 1, substr_count( $html, 'Eine Woche am See' ), 'Beschreibung nur einmal' );
		$fee = static fn( array $tickets ) => array( 'fee' => 165.0, 'tickets' => $tickets );
		$day = gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS );
		$one = Page::html( self::event_on( 51, 'Ein Preis', $day, null, $fee( array() ) ) );
		self::ok( 1 === substr_count( $one, '165,00' ) && str_contains( $one, '<dt>Teilnahmebeitrag</dt>' ), 'Ein Preis, einmal bei den Einzelheiten' );
		$two = Page::html( self::event_on( 52, 'Zwei Preise', $day, null, $fee( array( array( 'id' => 'member', 'label' => 'Mitglied <i>x</i>', 'price' => 140.0 ) ) ) ) );
		self::ok( 1 === substr_count( $two, '<del' ) && 2 === substr_count( $two, '165,00' ) && 1 === substr_count( $two, '140,00' ) && str_contains( $two, '25 € günstiger' ) && ! str_contains( $two, '<i>x' ) && ! str_contains( $two, 'lranm-prices' ), 'Mehrere Preise, nicht im Anmeldekasten' );
		self::ok( strpos( $two, 'Jetzt anmelden' ) < strpos( $two, 'Eine Woche am See' ) && strpos( $two, 'Eine Woche am See' ) < strpos( $two, '140,00' ), 'Reihenfolge: Anmeldung, Text, Einzelheiten' );
		self::ok( strpos( $two, 'Jetzt anmelden' ) < strpos( $two, 'Schon angemeldet?' ) && strpos( $two, 'Schon angemeldet?' ) < strpos( $two, 'Eine Woche am See' ), 'Schon angemeldet: direkt bei der Anmeldung' );
		$list = Page::html( self::event_on( 53, 'Ohne Ermäßigung', $day, null, $fee( array( array( 'id' => 't0a1b2c3d', 'label' => 'Tagesgast', 'price' => 40.0 ), array( 'id' => 'member', 'label' => '', 'price' => 165.0 ), array( 'id' => 'sibling', 'label' => '', 'price' => 180.0 ) ) ) ) );
		self::ok( str_contains( $list, '40,00 €' ) && str_contains( $list, '180,00 €' ) && ! str_contains( $list, '<del' ) && ! str_contains( $list, 'günstiger' ), 'Keine Ersparnis bei Tagesgast, gleichem oder höherem Preis' );
		$free = self::event_on( 54, 'Kostenlos für Mitglieder', $day, null, $fee( array( array( 'id' => 'member', 'label' => '', 'price' => 0.0 ), array( 'id' => 'sibling', 'label' => '', 'price' => 144.5 ) ) ) );
		self::ok( str_contains( Ticket::price_html( $free, 'member' ), '165,00 €</del> kostenlos' ) && str_contains( Ticket::saving_html( $free, 'member' ), '165 € günstiger' ) && str_contains( Ticket::saving_html( $free, 'sibling' ), '20,50 € günstiger' ), 'Kostenlos und Centbeträge' );
		$old = Page::html( self::event_on( 50, 'Vorbei', '2020-01-01' ) );
		self::ok( false !== strpos( $old, 'ist vorbei' ) && false === strpos( $old, 'Jetzt anmelden' ) && false === strpos( $old, 'data-lranm-api' ), 'Vergangene ohne Formular' );
	}

	public static function test_17_rest_lock(): void {
		$wp    = $GLOBALS['wp'];
		$vars  = $wp->query_vars;
		$user  = get_current_user_id();
		$check = static function ( $route, $error ) use ( $wp ) {
			$wp->query_vars['rest_route'] = $route;
			return \LeiterrundeAnmeldung\Rest::without_login( $error );
		};
		$lock  = new WP_Error( 'rest_not_logged_in', 'x', array( 'status' => 401 ) );
		wp_set_current_user( 0 );
		self::same( null, $check( '/leiterrunde-anmeldung/v1/event', $lock ), 'Sperre gilt nicht für den Abgleich' );
		self::same( null, $check( '/leiterrunde-anmeldung/v1/public/past', $lock ), 'Sperre gilt nicht für das Formular' );
		foreach ( array( '/wp/v2/users', '/', '', '/batch/v1', '/leiterrunde-anmeldung/v10/x', '/wp/v2/leiterrunde-anmeldung/v1/event', null, array( '/leiterrunde-anmeldung/v1/' ) ) as $route ) {
			self::same( $lock, $check( $route, $lock ), 'Bleibt gesperrt: ' . wp_json_encode( $route ) );
		}
		$ban = new WP_Error( 'banned', 'x', array( 'status' => 403 ) );
		self::same( $ban, $check( '/leiterrunde-anmeldung/v1/event', $ban ), '403 bleibt' );
		$plain = new WP_Error( 'x' );
		self::same( $plain, $check( '/leiterrunde-anmeldung/v1/event', $plain ), 'Fehler ohne Status bleibt' );
		self::same( true, $check( '/leiterrunde-anmeldung/v1/event', true ), 'Ohne Fehler unverändert' );
		wp_set_current_user( $user );
		$wp->query_vars = $vars;
	}

	private static function age_events(): void {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Db::table( 'events' ) . ' SET updated_at = updated_at - 3600' );
	}

	public static function test_18_deleted_in_nextcloud(): void {
		self::clear_flyers();
		$gone = array( 'event_flyer' => array( 404, array( 'error' => 'unknown event' ) ) );
		$a    = self::event_on( 1, 'Sommerfest', gmdate( 'Y-m-d', time() + 20 * DAY_IN_SECONDS ) );
		$e    = $a['remote_id'];
		self::nc( $gone );
		self::same( 'none', Flyer::refresh( Db::event( $e ) ), 'Kurz nach dem Push noch nicht als gelöscht werten' );
		self::same( 'publish', get_post_status( (int) $a['post_id'] ), 'Seite bleibt vorerst' );

		self::nc( array( 'event_flyer' => self::flyer_reply( "%PDF-1.4\nEins" ) ) );
		Flyer::refresh( Db::event( $e ) );
		self::age_events();
		foreach ( array( array( 404, array( 'error' => 'not found' ) ), array( 500, array() ), array( 401, array( 'error' => 'unauthorized' ) ), new WP_Error( 'http', 'cURL error 7: x' ) ) as $n => $reply ) {
			self::nc( array( 'event_flyer' => $reply ) );
			Flyer::refresh( Db::event( $e ) );
			self::same( 'publish', get_post_status( (int) $a['post_id'] ), "Störung $n nimmt nichts offline" );
		}
		self::push( self::event_payload( array( 'id' => 1, 'title' => 'Sommerfest', 'start_date' => $a['start_date'], 'end_date' => null, 'reg_deadline' => null ) ) );
		self::nc( $gone );
		Poller::run(); // Schon bestätigt: auch kurz nach einem Push sofort.
		$x = Db::event( $e );
		self::same( 'deleted', $x['status'], 'Löschung erkannt' );
		self::same( 'draft', get_post_status( (int) $a['post_id'] ), 'Seite nicht mehr öffentlich' );
		self::same( array(), self::flyer_files(), 'Flyer-Datei gelöscht' );
		self::ok( false === strpos( EventList::shortcode(), 'Sommerfest' ), 'Nicht mehr in der Liste' );
		self::ok( ! Event::is_open( $x ) && false === strpos( Form::shortcode( array( 'event' => $e ) ), 'Jetzt anmelden' ), 'Keine Anmeldung mehr' );
		$n = count( self::$http );
		Flyer::refresh( $x, true );
		self::same( $n, count( self::$http ), 'Gelöschte nicht weiter abfragen' );

		$b = self::event_on( 2, 'Sommerfest', $a['start_date'] );
		self::same( get_post( (int) $a['post_id'] )->post_name, get_post( (int) $b['post_id'] )->post_name, 'Neu angelegt bekommt dieselbe Adresse' );

		$a = self::event_on( 1, 'Sommerfest', $a['start_date'] );
		self::same( 'publish', get_post_status( (int) $a['post_id'] ), 'Erneut veröffentlicht: wieder da' );
		self::ok( get_post( (int) $a['post_id'] )->post_name !== get_post( (int) $b['post_id'] )->post_name, 'Adressen bleiben eindeutig' );
	}

	public static function test_19_deleted_past(): void {
		for ( $i = 1; $i <= 12; $i++ ) {
			self::event_on( $i, "Alt $i", '2020-01-' . sprintf( '%02d', $i ) );
		}
		self::age_events();
		self::nc( array( 'event_flyer' => array( 200, array( 'ok' => true, 'flyer' => null ) ) ) );
		Poller::run();
		$n = count( self::$http );
		self::ok( $n >= 4 && $n <= 5, "Je Lauf nur einige Vergangene ($n)" );
		self::nc( array( 'event_flyer' => array( 404, array( 'error' => 'unknown event' ) ) ) );
		foreach ( Db::events() as $event ) {
			self::same( 'unchanged', Flyer::refresh( $event ), 'Ohne Auftrag keine Abfrage' );
			self::same( 'deleted', Flyer::refresh( $event, true ), 'Vergangene gelöscht' );
		}
		self::ok( false === strpos( EventList::shortcode( array( 'vergangene' => 'ja' ) ), 'Alt ' ), 'Übersicht leer' );
	}

	public static function test_19b_deletion_push(): void {
		self::clear_flyers();
		$purged = 0;
		add_action( 'lranm_purge', $count = static function () use ( &$purged ) {
			++$purged;
		} );
		$a = self::event_on( 7, 'Herbstfest', gmdate( 'Y-m-d', time() + 20 * DAY_IN_SECONDS ) );
		$b = self::event_on( 8, 'Winterfest', $a['start_date'] );
		self::nc( array( 'event_flyer' => self::flyer_reply( "%PDF-1.4\nEins" ) ) );
		Flyer::refresh( $a );
		$gone = array( 'id' => 7, 'deleted' => true );
		self::same( 401, self::push( $gone, array( 'X-LR-Signature' => str_repeat( '0', 64 ) ) )->get_status(), 'Löschung ohne gültige Signatur' );
		self::same( 'published', Db::event( $a['remote_id'] )['status'], 'Nichts passiert' );
		foreach ( array( array( 'deleted' => true ), array( 'id' => '7', 'deleted' => true ), array( 'id' => 7, 'deleted' => 'true' ) ) as $bad ) {
			self::same( 422, self::push( $bad )->get_status(), 'Ungültige Löschung' );
		}
		$purged = 0;
		$n      = count( self::$http );
		$res    = self::push( $gone );
		self::same( array( 200, array( 'ok' => true ) ), array( $res->get_status(), $res->get_data() ), 'Löschung angenommen' );
		self::same( 'deleted', Db::event( $a['remote_id'] )['status'], 'Sofort gelöscht' );
		self::same( 'draft', get_post_status( (int) $a['post_id'] ), 'Seite offline' );
		self::same( array(), self::flyer_files(), 'Flyer weg' );
		self::same( $n, count( self::$http ), 'Ohne Rückfrage' );
		self::same( 1, $purged, 'Caches geleert' );
		$html = EventList::shortcode();
		self::ok( false === strpos( $html, 'Herbstfest' ) && false !== strpos( $html, 'Winterfest' ), 'Nur die gelöschte fehlt' );
		self::same( 200, self::push( $gone )->get_status(), 'Wiederholung schadet nicht' );
		self::same( 200, self::push( array( 'id' => 999, 'deleted' => true ) )->get_status(), 'Unbekannte ist kein Fehler' );
		self::same( 2, count( Db::events() ), 'Nichts angelegt' );
		remove_action( 'lranm_purge', $count );
	}

	public static function test_19c_check_on_visit(): void {
		self::clear_flyers();
		delete_transient( 'lranm_live' . Db::$suffix );
		self::same( array( true, false ), array( Live::due(), Live::due() ), 'Höchstens einmal je Minute' );
		delete_transient( 'lranm_live' . Db::$suffix );
		$a = self::event_on( 1, 'Bald', gmdate( 'Y-m-d', time() + 20 * DAY_IN_SECONDS ) );
		$b = self::event_on( 2, 'Vorbei', '2020-01-01' );
		self::nc( array( 'event_flyer' => array( 200, array( 'ok' => true, 'flyer' => null ) ) ) );
		Live::run();
		self::same( array( '1', '1' ), array_column( Db::events(), 'confirmed' ), 'Beide bestätigt' );
		self::nc( array( 'event_flyer' => array( 500, array() ) ) );
		$n = count( self::$http );
		Live::run();
		self::same( $n + 1, count( self::$http ), 'Bei Störung nicht weiterfragen' );
		self::same( 'publish', get_post_status( (int) $a['post_id'] ), 'Störung nimmt nichts offline' );
		self::nc( array( 'event_flyer' => array( 404, array( 'error' => 'unknown event' ) ) ) );
		Live::run();
		self::same( array( 'deleted', 'deleted' ), array_column( Db::events(), 'status' ), 'Kommende und vergangene sofort weg' );
	}

	public static function test_20_flyer_pages(): void {
		if ( ! class_exists( 'Imagick' ) || ! Imagick::queryFormats( 'PDF' ) ) {
			return; // Ohne Imagick zeichnet der Browser.
		}
		self::clear_flyers();
		$pdf = new Imagick();
		foreach ( array( 'red', 'green', 'blue' ) as $color ) {
			$pdf->newImage( 200, 300, $color );
			$pdf->setImageFormat( 'pdf' );
		}
		$raw = $pdf->getImagesBlob();
		$e   = self::make_event();
		self::nc( array( 'event_flyer' => self::flyer_reply( $raw ) ) );
		Flyer::refresh( Db::event( $e ) );
		try {
			( new Imagick() )->readImageBlob( $raw );
		} catch ( ImagickException $x ) {
			// Imagick nennt PDF auch dann, wenn Ghostscript fehlt oder gesperrt ist.
			self::same( 0, Flyer::pages( Db::event( $e ) ), 'Umwandeln nicht möglich' );
			self::ok( false !== strpos( Flyer::html( Db::event( $e ) ), 'data-lranm-pdf' ), 'Dann zeichnet der Browser' );
			return;
		}
		self::same( 3, Flyer::pages( Db::event( $e ) ), 'Drei Seiten' );
		self::same( 3, substr_count( Flyer::html( Db::event( $e ) ), '<img ' ), 'Drei Bilder' );

		// Stand einer älteren Version: nur die erste Seite.
		foreach ( array_merge( glob( Flyer::dir() . '/*.pages' ), glob( Flyer::dir() . '/*-[23].jpg' ) ) as $f ) {
			wp_delete_file( $f );
		}
		self::$scheduled = array();
		$html = Flyer::html( Db::event( $e ) );
		self::ok( 1 === substr_count( $html, '<img ' ) && false !== strpos( $html, 'data-lranm-pdf' ), 'Bis dahin zeichnet der Browser' );
		self::same( array( $e ), self::$scheduled, 'Nachholen geplant' );
		self::nc( array( 'event_flyer' => new WP_Error( 'http', 'x' ) ) );
		Flyer::run( $e );
		self::same( 3, Flyer::pages( Db::event( $e ) ), 'Nachgeholt, auch ohne Verbindung zu Nextcloud' );

		$pdf->newImage( 200, 300, 'white' );
		$pdf->setImageFormat( 'pdf' );
		self::nc( array( 'event_flyer' => self::flyer_reply( $pdf->getImagesBlob() ) ) );
		Flyer::refresh( Db::event( $e ) );
		self::same( 4, Flyer::pages( Db::event( $e ) ), 'Neuer Flyer' );
		self::same( 4, count( glob( Flyer::dir() . '/*.jpg' ) ), 'Alte Seiten gelöscht' );
		Db::event_set_hidden( $e, true );
		Flyer::refresh( Db::event( $e ) );
		self::same( array(), array_diff( array_map( 'basename', glob( Flyer::dir() . '/*' ) ), array( 'index.php' ) ), 'Ausgeblendet: alle Dateien weg' );
	}

	public static function test_22_emergency_contacts(): void {
		unset( self::$opts[ Settings::FEATURES ] );
		$e     = self::make_event();
		$steps = static function () use ( $e ) {
			self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'registration' => self::created() ) );
			self::browser( 'lookup', self::start_input( $e ) );
			$in = self::details_input();
			self::browser( 'fields', $in );
			self::browser( 'guardian', $in );
			return self::browser( 'guardian', $in )->get_data()['html'];
		};
		$html = $steps();
		self::ok( str_contains( $html, 'value="Max Mustermann"' ) && str_contains( $html, 'value="+49 170 1234567"' ), 'Sorgeberechtigte Person ist als Notfallkontakt vorbelegt' );
		self::ok( ! str_contains( $html, 'name="more"' ), 'Ohne passende App nur ein Kontakt, weitere gingen verloren' );

		Settings::set_nc_features( array( 'emergency_contacts', 'böse !', 7 ) );
		self::same( array( 'emergency_contacts' ), get_option( Settings::FEATURES ), 'Nur gültige Kennungen' );
		self::ok( str_contains( $steps(), 'name="more"' ), 'Mit passender App weitere Kontakte' );
		$own = array( 'emergency_name_0' => 'Max Mustermann', 'emergency_phone_0' => '+49 170 1234567' );
		$res = self::browser( 'guardian', $own + array( 'more' => '1' ) )->get_data();
		self::same( 'emergency', $res['step'], '„Weitere Person“ bleibt auf dem Bildschirm' );
		self::ok( str_contains( $res['html'], 'emergency_name_1' ), 'Neue Zeile' );
		$bad = self::browser( 'guardian', $own + array( 'emergency_name_1' => 'Oma', 'emergency_phone_1' => '' ) );
		self::same( array( 422, array( 'emergency_phone_1' ) ), array( $bad->get_status(), array_keys( (array) $bad->get_data()['errors'] ) ), 'Halb ausgefüllte Zeile' );
		$res = self::browser( 'guardian', $own + array( 'emergency_name_1' => 'Oma', 'emergency_phone_1' => '02361 999' ) )->get_data();
		self::same( 'summary', $res['step'], 'Weiter zur Übersicht' );
		self::ok( str_contains( $res['html'], 'Max Mustermann, Oma' ), 'Übersicht nennt die Notfallkontakte' );

		// Ändern führt direkt zurück zur Übersicht und übernimmt die neue Nummer.
		self::same( 'contact', self::browser( 'move', array( 'to' => 'contact' ) )->get_data()['step'], 'Kontakt ändern' );
		self::same( 'summary', self::browser( 'guardian', self::details_input( array( 'guardian_mobile' => '0151 55555' ) ) )->get_data()['step'], 'Danach nicht noch einmal Adresse und Notfallkontakt' );
		self::same( 'emergency', self::browser( 'move', array( 'to' => 'emergency' ) )->get_data()['step'], 'Notfallkontakt einzeln ändern' );
		self::same( 'summary', self::browser( 'move', array( 'to' => 'back' ) )->get_data()['step'], 'Zurück zur Übersicht' );
		self::age_flow();
		self::browser( 'register', array() );
		$g = self::calls( 'registration' )[0]['body']['registration']['guardian'];
		self::same( array( array( 'name' => 'Max Mustermann', 'phone' => '0151 55555' ), array( 'name' => 'Oma', 'phone' => '02361 999' ) ), $g['emergency_contacts'], 'Alle Kontakte gehen an Nextcloud' );
		self::same( array( 'Max Mustermann', '0151 55555' ), array( $g['emergency_name'], $g['emergency_phone'] ), 'Der erste auch im bisherigen Feld' );
		unset( self::$opts[ Settings::FEATURES ] );
	}

	public static function test_22b_known_contacts(): void {
		unset( self::$opts[ Settings::FEATURES ] );
		$e    = self::make_event();
		$oma  = str_repeat( 'a', 32 );
		$opa  = str_repeat( 'b', 32 );
		$list = array( array( 'ref' => $oma, 'name' => 'Oma Inge', 'masked_phone' => '**99' ), array( 'ref' => $opa, 'name' => 'Opa <b>', 'masked_phone' => '0170 1234567' ), array( 'ref' => 'kaputt', 'name' => 'X' ) );
		$go   = static function ( array $list ) use ( $e ): array {
			self::to_code_step( $e );
			$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand( 1, 250 );
			$verify                 = array( 200, array( 'ok' => true, 'verified' => true, 'lookup_token' => 'LOOKUP-xyz', 'expires_at' => time() + 7200, 'emergency_contacts' => $list ) );
			self::nc( array( 'family_verify' => $verify, 'registration' => self::created( array( 'status' => 'active', 'payment_ref' => 'EVT3-REGwp-1' ) ) ) );
			self::browser( 'family-verify', array( 'code' => 'ABCD2345' ) );
			self::browser( 'fields', self::details_input() );
			return (array) self::browser( 'guardian', array( 'guardian_name' => 'Max Mustermann', 'guardian_email' => 'max@example.org' ) )->get_data();
		};
		$res = $go( $list );
		self::same( 'emergency', $res['step'], 'Bekannte Familien prüfen ihre Notfallkontakte' );
		self::ok( str_contains( $res['html'], 'Oma Inge' ) && str_contains( $res['html'], '**99' ), 'Name und letzte Ziffern' );
		self::ok( ! str_contains( $res['html'], '1234567' ) && ! str_contains( $res['html'], $oma ) && ! str_contains( $res['html'], 'Opa <b>' ), 'Weder ganze Nummer noch Kennung im Browser' );
		self::same( 2, substr_count( $res['html'], 'name="drop"' ), 'Beide lassen sich entfernen' );

		$one = self::browser( 'guardian', array( 'drop' => '0' ) )->get_data();
		self::ok( 'emergency' === $one['step'] && ! str_contains( $one['html'], 'Oma Inge' ), 'Entfernt' );
		self::same( 422, self::browser( 'guardian', array( 'drop' => '0' ) )->get_status(), 'Der letzte bleibt' );
		$add = self::browser( 'guardian', array( 'more' => '1' ) )->get_data();
		self::ok( str_contains( $add['html'], 'emergency_name_1' ), 'Neue Zeile neben dem gespeicherten Kontakt' );
		$sum = self::browser( 'guardian', array( 'emergency_name_0' => 'Böse', 'emergency_phone_0' => '0110 110110', 'emergency_name_1' => 'Tante Eva', 'emergency_phone_1' => '0170 222222' ) )->get_data();
		self::same( 'summary', $sum['step'], 'Weiter zur Übersicht' );
		self::ok( str_contains( $sum['html'], 'Tante Eva' ) && ! str_contains( $sum['html'], 'Böse' ), 'Gespeicherte Zeile ist nicht überschreibbar' );
		self::age_flow();
		self::browser( 'register', array() );
		$g = self::calls( 'registration' )[0]['body']['registration']['guardian'];
		self::same( array( array( 'ref' => $opa ), array( 'name' => 'Tante Eva', 'phone' => '0170 222222' ) ), $g['emergency_contacts'], 'Kennung statt Nummer an Nextcloud' );
		self::same( array( array( $oma ), 'Tante Eva' ), array( $g['emergency_contacts_removed'], $g['emergency_name'] ), 'Entfernter Kontakt' );

		// Noch nichts gespeichert: eine Person ist Pflicht.
		$_COOKIE = array();
		$res     = $go( array() );
		self::ok( 'emergency' === $res['step'] && str_contains( $res['html'], 'value="Max Mustermann"' ), 'Ohne Kontakt ist die anmeldende Person vorgeschlagen' );
		self::same( 422, self::browser( 'guardian', array() )->get_status(), 'Eine Person ist Pflicht' );
		unset( self::$opts[ Settings::FEATURES ] );
	}

	/** Änderungen aus Nextcloud abholen und fällige Mails senden. */
	private static function changes( array ...$rows ): void {
		global $wpdb;
		$rows = array_map( static fn( $r ) => $r + array( 'changed_at' => time(), 'status' => 'active', 'waitlisted' => false, 'ticket' => 'regular', 'price' => 25.0, 'awaiting_membership' => false, 'payment_state' => 'open', 'payment_ref' => 'EVT3-REG' ), $rows );
		self::nc( array( 'registration_changes' => array( 200, array( 'ok' => true, 'registrations' => $rows, 'more' => false, 'since' => time(), 'after_id' => 0 ) ), 'registration_status' => self::status( 'pending' ) ) );
		$wpdb->query( 'UPDATE ' . Db::table( 'registrations' ) . ' SET mail_next_at = 0' );
		Changes::run();
	}

	private static function later(): void {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Db::table( 'registrations' ) . ' SET change_due_at = 0' );
		self::changes();
	}

	public static function test_23_changes_and_mails(): void {
		$e  = self::ticket_event();
		self::register_unknown( $e, self::created( array( 'status' => 'active', 'payment_ref' => 'EVT3-REG', 'ticket' => 'regular', 'price' => 25.0 ) ) );
		$id = self::only_reg()['reg_id'];
		$r  = array( 'id' => $id, 'event_id' => $e );
		self::same( 1, count( self::sent( 'bestätigt' ) ), 'Bestätigung gleich nach der Anmeldung' );

		self::changes( array( 'status' => 'cancelled' ) + $r );
		self::same( 0, count( self::calls( 'registration_changes' ) ), 'Ältere App: keine Abfrage' );
		Settings::set_nc_features( array( 'registration_changes' ) );
		self::$opts[ Changes::OPTION ] = array( 'from' => time() - 60 );
		self::changes( array( 'status' => 'cancelled', 'changed_at' => time() - 3600 ) + $r );
		self::same( array( 'cancelled', 0 ), array( self::only_reg()['status'], count( self::sent( 'storniert' ) ) ), 'Alte Änderung: Stand ja, Mail nein' );
		self::same( array( 'since' => 0, 'after_id' => 0, 'manual' => true ), self::calls( 'registration_changes' )[0]['body']['changes'], 'Erste Abfrage von vorn' );
		self::ok( self::$opts[ Changes::OPTION ]['since'] > 0, 'Stand gemerkt' );

		self::changes( $r );
		self::same( 1, count( self::sent( 'bestätigt' ) ), 'Reaktiviert: wartet auf Geschwister' );
		self::changes( $r );
		self::same( 2, count( self::sent( 'bestätigt' ) ), 'Reaktiviert: neue Bestätigung' );
		self::changes( $r );
		self::same( 2, count( self::sent( 'bestätigt' ) ), 'Dieselbe Änderung meldet sich nur einmal' );
		self::changes( array( 'status' => 'cancelled' ) + $r );
		self::changes( array( 'status' => 'cancelled' ) + $r );
		self::same( 1, count( self::sent( 'storniert' ) ), 'Storno nach Bestätigung: genau eine Mail' );
		self::changes( $r );
		self::changes( $r );

		self::changes( array( 'payment_state' => 'paid' ) + $r );
		self::changes( array( 'payment_state' => 'paid' ) + $r );
		self::same( 1, count( self::sent( 'Zahlung erhalten' ) ), 'Bezahlt: genau eine Mail' );
		self::later();
		self::same( 0, count( self::sent( 'Änderung' ) ), 'Bezahlt ist keine zusätzliche Änderung' );
		self::changes( $r );
		self::changes( array( 'payment_state' => 'waived' ) + $r );
		self::same( 0, count( self::sent( 'Änderung' ) ), 'Änderungen warten etwas' );
		self::later();
		self::ok( str_contains( self::sent( 'Änderung' )[0]['message'], 'erlassen' ), 'Erlassen' );
		self::changes( $r );
		self::later();
		self::$mails = array();

		self::changes( array( 'ticket' => 'sibling', 'price' => 20.0 ) + $r );
		self::later();
		$text = self::sent( 'Änderung' )[0]['message'] ?? '';
		self::ok( str_contains( $text, 'Ticket: Weiteres Geschwisterkind (bisher Regulär)' ) && str_contains( $text, 'Teilnahmebeitrag: 20,00 € (bisher 25,00 €)' ), 'Ticket und Preis mit bisherigem Wert' );
		self::ok( ! str_contains( $text, '{' ), 'Keine Platzhalter übrig' );
		self::changes( $r );
		self::changes( array( 'ticket' => 'sibling', 'price' => 20.0 ) + $r );
		self::later();
		self::same( 1, count( self::sent( 'Änderung' ) ), 'Hin und zurück ist keine Änderung' );

		// Zeitraum und Ort.
		$over = array( 'presale' => null, 'location' => 'Neustadt', 'tickets' => array( array( 'id' => 'sibling', 'label' => '', 'price' => 20.0 ) ), 'features' => array( 'registration_changes' ) );
		self::push( self::event_payload( $over ) );
		self::push( self::event_payload( array( 'title' => 'Zeltlager am See' ) + $over ) );
		$same = array( 'ticket' => 'sibling', 'price' => 20.0 ) + $r;
		self::changes( $same );
		self::same( 1, count( self::sent( 'Änderung' ) ), 'Auch hier erst nach der Wartezeit' );
		self::later();
		$mails = self::sent( 'Änderung' );
		self::ok( 2 === count( $mails ) && str_contains( $mails[1]['message'], 'Ort: Neustadt (bisher Musterstadt)' ) && ! str_contains( $mails[1]['message'], 'Zeitraum: ' . Event::range_label( Db::event( $e ) ) . ' (' ), 'Neuer Ort, einmal gemeldet' );

		self::$opts[ Settings::OPTION ] += array( 'mail_cancelled' => 0, 'mail_changed' => 0, 'mail_paid' => 0 );
		self::$mails = array();
		self::changes( array( 'payment_state' => 'paid', 'price' => 10.0 ) + $same );
		self::later();
		self::changes( array( 'status' => 'cancelled' ) + $same );
		self::same( array(), self::$mails, 'Abschaltbar' );
		self::changes( array( 'id' => $id, 'event_id' => 'evt-fremd' ) );
		self::same( 'cancelled', self::only_reg()['status'], 'Falsche Veranstaltung wird ignoriert' );
	}

	public static function test_23e_reasons_of_the_team(): void {
		$e = self::ticket_event();
		Settings::set_nc_features( array( 'registration_changes' ) );
		self::$opts[ Changes::OPTION ] = array( 'from' => time() - 60 );
		$row  = static fn( string $id, string $name, array $o = array() ) => $o + array( 'id' => $id, 'event_id' => $e, 'status' => 'pending', 'cancel_reason' => null, 'membership_rejection' => null, 'manual' => array( 'name' => $name, 'email' => 'familie@example.org', 'booking_id' => str_repeat( 'ab', 16 ) ) );
		$mia  = static fn( array $o = array() ) => $row( 'nc-abcdefghjk23', 'Mia Muster', $o );
		$tom  = static fn( array $o = array() ) => $row( 'nc-abcdefghjk24', 'Tom Muster', $o );
		$no   = static fn( ?string $reason, int $at = 1000 ) => array( 'ticket' => 'regular', 'price' => 25.0, 'membership_rejection' => array( 'at' => $at, 'reason' => $reason ) );
		$was  = array( 'ticket' => 'member', 'price' => 15.0, 'awaiting_membership' => true );
		self::changes( $mia( $was ), $tom( $was ) );
		self::$mails = array();

		self::changes( $mia( $no( "Nummer <b>unbekannt</b>.\nBitte {kind} prüfen." ) ), $tom( $no( null ) ) );
		self::same( array(), self::$mails, 'Ablehnung wartet kurz' );
		self::changes( $mia( $was ), $tom( $was ) );
		self::changes( $mia( $was ), $tom( $was ) );
		self::same( 0, count( self::sent( 'Mitgliedschaft' ) ), 'Zurückgenommen: keine Mail' );
		self::later();
		self::$mails = array();

		$both = array( $mia( $no( "Nummer <b>unbekannt</b>.\nBitte {kind} prüfen.", 2000 ) ), $tom( $no( null, 2000 ) ) );
		self::changes( ...$both );
		self::changes( ...$both );
		$mails = self::sent( 'Mitgliedschaft nicht bestätigt' );
		$text  = $mails[0]['message'] ?? '';
		self::same( 1, count( $mails ), 'Geschwister in einer Mail' );
		self::ok( str_contains( $text, "Mitgliedschaft von Mia Muster und Tom Muster nicht" ) && str_contains( $text, "Grund bei Mia Muster: Nummer unbekannt.\nBitte {kind} prüfen.\n" ), 'Grund als reiner Text, Platzhalter darin bleiben Text' );
		self::ok( str_contains( $text, 'Mia Muster: 25,00 €' ) && ! str_contains( $text, 'Verwendungszweck' ), 'Neuer Beitrag, noch nichts zu bezahlen' );
		self::changes( ...$both );
		self::later();
		self::same( array( 1, 0 ), array( count( self::sent( 'Mitgliedschaft' ) ), count( self::sent( 'Änderung' ) ) ), 'Nur einmal, und keine zweite Mail zum Preis' );

		self::$mails = array();
		self::changes( $mia( array( 'status' => 'active' ) + $no( 'Neu', 3000 ) ) );
		self::changes( $mia( array( 'status' => 'active' ) + $no( 'Neu', 3000 ) ) );
		self::same( array( 'Mitgliedschaft nicht bestätigt: Zeltlager', 'Anmeldung bestätigt: Zeltlager' ), array_column( self::$mails, 'subject' ), 'Abgelehnt und gleich bestätigt: erst der Grund, dann die Bestätigung' );
		self::ok( str_contains( self::$mails[0]['message'], "\n\nGrund: Neu\n\n" ), 'Ein Kind: Grund ohne Namen' );

		self::changes( $mia( array( 'status' => 'cancelled', 'cancel_reason' => 'Doppelt angemeldet.' ) + $no( 'Neu', 3000 ) ) );
		$text = self::sent( 'storniert' )[0]['message'] ?? '';
		self::ok( str_contains( $text, "wurde storniert.\n\nGrund: Doppelt angemeldet.\n\nVeranstaltung:" ), 'Grund der Stornierung' );
		self::changes( $tom( array( 'status' => 'cancelled' ) + $no( null, 4000 ) ) );
		self::changes( $tom( array( 'status' => 'cancelled' ) + $no( null, 4000 ) ) );
		$text = self::sent( 'storniert' )[1]['message'] ?? 'Grund';
		self::ok( ! str_contains( $text, 'Grund' ) && ! str_contains( $text, '{' ), 'Ohne Grund keine leere Zeile' );
		self::same( 1, count( self::sent( 'Mitgliedschaft' ) ), 'Storniert: nichts mehr zur Mitgliedschaft' );

		// Abgelehnt, auch ohne Mitgliedschaft: eigene Mail, getrennt von einer Stornierung in derselben Buchung.
		self::changes( $mia(), $tom( array( 'status' => 'pending', 'waitlisted' => true ) ) );
		self::later();
		self::$mails = array();
		$off = array( $mia( array( 'status' => 'cancelled', 'declined' => true, 'cancel_reason' => 'Leider zu jung.' ) ), $tom( array( 'status' => 'cancelled', 'declined' => false ) ) );
		self::changes( ...$off );
		self::changes( ...$off );
		$text = self::sent( 'Anmeldung abgelehnt: Zeltlager' )[0]['message'] ?? '';
		self::same( array( 1, 1, 2 ), array( count( self::sent( 'abgelehnt' ) ), count( self::sent( 'storniert' ) ), count( self::$mails ) ), 'Abgelehnt und storniert: zwei Mails' );
		self::ok( str_contains( $text, 'können wir Mia Muster keinen Platz geben' ) && str_contains( $text, "\n\nGrund: Leider zu jung.\n\n" ) && ! str_contains( $text, 'Tom' ) && ! str_contains( $text, 'storniert' ), 'Ablehnung mit Grund' );
		self::changes( $mia( array( 'status' => 'active' ) ) );
		self::same( '0', (string) Db::reg( 'nc-abcdefghjk23' )['declined'], 'Doch bestätigt: nicht mehr abgelehnt' );
	}

	public static function test_23d_registrations_entered_by_the_team(): void {
		$e = self::ticket_event();
		Settings::set_nc_features( array( 'registration_changes' ) );
		self::$opts[ Changes::OPTION ] = array( 'from' => time() - 60 );
		$booking = str_repeat( 'ab', 16 );
		$row     = static fn( string $id, string $name, array $o = array() ) => $o + array( 'id' => $id, 'event_id' => $e, 'payment_ref' => 'EVT3-REG' . $id, 'manual' => array( 'name' => $name, 'email' => 'familie@example.org', 'booking_id' => $booking ) );
		$mia     = $row( 'nc-abcdefghjk23', 'Mia Muster' );
		$tom     = $row( 'nc-abcdefghjk24', 'Tom Muster', array( 'ticket' => 'sibling', 'price' => 20.0 ) );

		foreach ( array( array( 'id' => 'wp-abcdefghjk23' ), array( 'event_id' => 'evt-fremd' ), array( 'status' => 'cancelled' ), array( 'changed_at' => time() - 3600 ), array( 'manual' => array( 'name' => 'Mia', 'email' => 'keine' ) ), array( 'manual' => 'x' ) ) as $wrong ) {
			self::changes( $wrong + $mia );
		}
		self::same( array( 0, array() ), array( count( Db::regs_all() ), self::$mails ), 'Unpassendes wird nicht übernommen' );

		self::changes( $mia, $tom );
		$mails = self::sent( 'bestätigt' );
		self::same( array( 2, 1 ), array( count( Db::regs_all() ), count( $mails ) ), 'Geschwister gleich in einer Bestätigung' );
		self::ok( 'familie@example.org' === $mails[0]['to'] && str_contains( $mails[0]['message'], 'Mia Muster und Tom Muster' ) && str_contains( $mails[0]['message'], 'EVT3-REGnc-abcdefghjk24' ), 'Empfänger, Namen und Verwendungszweck' );
		self::changes( $mia, $tom );
		self::same( array( 2, 1 ), array( count( Db::regs_all() ), count( self::$mails ) ), 'Nur einmal' );
		self::changes( array( 'status' => 'cancelled' ) + $mia );
		self::same( 1, count( self::sent( 'storniert' ) ), 'Danach wie jede andere Anmeldung' );
		self::changes( $row( 'nc-abcdefghjk25', 'Lea Muster', array( 'status' => 'pending', 'waitlisted' => true ) ) );
		self::same( 1, count( self::sent( 'Warteliste' ) ), 'Warteliste' );
	}

	public static function test_23c_update_sends_no_old_mails(): void {
		$e = self::make_event();
		self::register_unknown( $e, self::created( array( 'status' => 'active', 'payment_ref' => 'EVT3-REG' ) ) );
		$id = self::only_reg()['reg_id'];
		foreach ( array( 'active', 'cancelled' ) as $status ) {
			Db::reg_update( $id, array( 'status' => $status, 'payment_state' => 'paid', 'mail_paid' => 0, 'mail_cancelled' => 0, 'mail_next_at' => 0 ) );
			self::$mails = array();
			Db::settle_mails();
			Poller::run();
			self::same( array(), self::$mails, 'Nach dem Update keine Mail zu altem Stand: ' . $status );
		}
	}

	public static function test_23b_hint(): void {
		self::$scheduled = array();
		self::same( 200, self::push( array( 'registrations_changed' => true ) )->get_status(), 'Hinweis angenommen' );
		self::same( array( Changes::HOOK ), self::$scheduled, 'Abholen geplant' );
		self::same( array(), Db::events(), 'Keine Veranstaltung angelegt' );
	}

	public static function test_23d_notices_replace_polling(): void {
		delete_transient( 'lranm_live' . Db::$suffix );
		$a = self::event_on( 1, 'Bald', gmdate( 'Y-m-d', time() + 20 * DAY_IN_SECONDS ) );
		$b = self::event_on( 2, 'Später', gmdate( 'Y-m-d', time() + 40 * DAY_IN_SECONDS ) );
		Settings::set_nc_features( array( 'registration_changes' ) );
		$changes = static fn( array $rows = array() ) => array( 200, array( 'ok' => true, 'registrations' => $rows, 'more' => false, 'since' => time(), 'after_id' => 0 ) );
		$flyer   = array( 200, array( 'ok' => true, 'flyer' => null, 'features' => array( 'registration_changes' ), 'places' => array( 'free' => 7, 'waitlist' => false ) ) );
		$asked   = static function ( callable $fn ): array {
			self::$http = array();
			$fn();
			return array_map( static fn( $h ) => $h['body']['action'] . ( isset( $h['body']['flyer'] ) ? ':' . $h['body']['flyer']['event_id'] : '' ), self::$http );
		};
		$all     = array( 'registration_changes', 'event_flyer:' . $a['remote_id'], 'event_flyer:' . $b['remote_id'] );
		self::nc( array( 'registration_changes' => $changes(), 'event_flyer' => $flyer ) );

		// Ältere App: Hinweis ohne Bestätigung, weiter wie früher.
		self::push( array( 'registrations_changed' => true ) );
		self::same( array( false, true ), array( Notices::reliable(), Live::due() ), 'Ohne verlässliche Meldungen häufig nachfragen' );
		self::same( $all, $asked( array( Poller::class, 'run' ) ), 'Jeder Lauf fragt nach allem' );
		self::same( $all, $asked( array( Poller::class, 'run' ) ), 'Auch der nächste' );

		// Meldung mit Bestätigung: nur das Betroffene abholen, auch wenn es beim ersten Mal nicht klappt.
		Db::reg_insert( array( 'reg_id' => 'weg', 'event_remote_id' => $a['remote_id'], 'child_name' => 'Lea', 'email' => 'a@example.org', 'status' => 'active', 'dedupe_hash' => 'x', 'ref' => 'LR-1', 'booking_id' => 'b', 'ticket' => '', 'mail_confirmed' => 2 ) );
		$res = self::push( array( 'registrations_changed' => true, 'ack' => true, 'events' => array( 2 ), 'deleted_registrations' => array( 'weg', 'unbekannt' ) ) );
		self::same( array( 200, true ), array( $res->get_status(), $res->get_data()['ack'] ), 'Empfang bestätigt' );
		self::same( 'deleted', Db::reg( 'weg' )['status'], 'Gelöschte Anmeldung sofort bekannt' );
		self::same( array( true, true ), array( Notices::reliable(), Notices::pending() ), 'Vorgemerkt' );
		self::nc( array( 'registration_changes' => array( 500, array() ), 'event_flyer' => $flyer ) );
		Poller::run();
		self::ok( Notices::pending(), 'Nach einem Fehler weiter vorgemerkt' );
		self::nc( array( 'registration_changes' => $changes(), 'event_flyer' => array( 500, array() ) ) );
		Changes::run();
		self::ok( Notices::pending(), 'Auch wenn nur die Veranstaltung fehlt' );
		self::nc( array( 'registration_changes' => $changes( array( array( 'id' => 'x', 'event_id' => $a['remote_id'] ) ) ), 'event_flyer' => $flyer ) );
		self::same( array( 'registration_changes', 'event_flyer:' . $a['remote_id'], 'event_flyer:' . $b['remote_id'] ), $asked( array( Changes::class, 'run' ) ), 'Geänderte und gemeldete Veranstaltungen' );
		self::same( array( false, '7' ), array( Notices::pending(), Db::event( $b['remote_id'] )['free_places'] ), 'Erledigt, freie Plätze aktuell' );

		// Danach Ruhe, bis die stündliche Nachfrage dran ist.
		Notices::checked();
		delete_transient( 'lranm_live' . Db::$suffix );
		self::same( array(), $asked( array( Poller::class, 'run' ) ), 'Keine Nachfrage im nächsten Lauf' );
		self::same( array(), $asked( array( Changes::class, 'run' ) ), 'Auch nicht für fällige Mails' );
		self::ok( ! Live::due(), 'Besuche fragen nicht nach' );
		self::$opts[ Notices::OPTION ]['checked'] = time() - HOUR_IN_SECONDS;
		self::ok( Live::due(), 'Läuft der Cron nicht, fragt wieder ein Besuch' );
		self::same( $all, $asked( array( Poller::class, 'run' ) ), 'Stündlich alles' );

		// Meldungen bleiben aus.
		self::$opts[ Notices::OPTION ]['heard'] = time() - 27 * HOUR_IN_SECONDS;
		self::same( $all, $asked( array( Poller::class, 'run' ) ), 'Ohne Meldung wieder wie früher' );
		delete_transient( 'lranm_live' . Db::$suffix );
	}

	public static function test_29_later_sibling(): void {
		$e = self::ticket_event();
		self::ok( ! str_contains( Form::shortcode( array( 'event' => $e ) ), 'Du siehst ihn nach' ), 'Hinweis erst in der Übersicht' );
		Settings::set_nc_features( array( 'registration_changes', 'sibling_price' ) );
		// Nextcloud antwortet mit einem anderen Ticket als angefragt.
		$html = self::register_unknown( $e, self::created( array( 'status' => 'active', 'payment_ref' => 'EVT3-REG1', 'ticket' => 'sibling', 'price' => 20.0 ) ) )->get_data()['html'];
		self::same( 'regular', self::calls( 'registration' )[0]['body']['registration']['ticket'], 'Regulär angefragt' );
		self::ok( str_contains( $html, 'Weiteres Geschwisterkind' ) && str_contains( $html, '20,00' ) && ! str_contains( $html, '25,00' ), 'Abschlussseite mit Geschwisterpreis' );
		self::ok( str_contains( self::sent( 'bestätigt' )[0]['message'], '20,00' ), 'Mail mit Geschwisterpreis' );

		// Getrennt angemeldet, nacheinander vom Team bestätigt: eine Mail.
		$first = self::only_reg();
		$ids   = array();
		foreach ( array( 'Tom', 'Lea' ) as $n ) {
			$ids[] = 'later-' . $n;
			Db::reg_insert( array( 'reg_id' => 'later-' . $n, 'child_name' => $n . ' Mustermann', 'booking_id' => 'eigene-' . $n, 'status' => 'pending', 'dedupe_hash' => md5( $n ), 'mail_pending' => 2 )
				+ array_intersect_key( $first, array_flip( array( 'event_remote_id', 'email', 'ref', 'ticket', 'price' ) ) ) );
		}
		self::$mails = array();
		self::$opts[ Changes::OPTION ] = array( 'from' => time() - 60 );
		self::changes( array( 'id' => $ids[0], 'event_id' => $e ) );
		self::same( array(), self::$mails, 'Erste Bestätigung wartet' );
		Db::reg_update( $ids[0], array( 'mail_next_at' => time() + 60 ) );
		$row = array( 'id' => $ids[1], 'event_id' => $e, 'changed_at' => time(), 'status' => 'active', 'waitlisted' => false, 'ticket' => 'sibling', 'price' => 20.0, 'awaiting_membership' => false, 'payment_state' => 'open', 'payment_ref' => 'EVT3-REG2' );
		self::nc( array( 'registration_changes' => array( 200, array( 'ok' => true, 'registrations' => array( $row ), 'more' => false, 'since' => time(), 'after_id' => 0 ) ) ) );
		Changes::run();
		self::same( array(), self::$mails, 'Zweite auch' );
		Db::reg_update( $ids[0], array( 'mail_next_at' => 0 ) );
		Mailer::dispatch_due( time() + 5 );
		Db::reg_update( $ids[1], array( 'mail_next_at' => 0 ) );
		Mailer::dispatch_due( time() + 5 );
		self::same( 1, count( self::$mails ), 'Eine gemeinsame Mail, keine zweite' );
		self::ok( str_contains( self::$mails[0]['message'], 'Tom Mustermann und Lea Mustermann' ), 'Beide Namen' );
	}

	public static function test_24_manual_confirmation(): void {
		$e    = self::make_event( array( 'presale' => null, 'registration' => array( 'starts_at' => null, 'paused' => false, 'confirmation' => 'manual' ) ) );
		self::ok( Event::is_manual( Db::event( $e ) ), 'Einstellung übernommen' );
		self::ok( str_contains( Form::entry( $e ), 'Das Team bestätigt jede Anmeldung' ), 'Hinweis vor der Anmeldung' );
		$html = self::register_unknown( $e, self::created() )->get_data()['html'];
		self::ok( str_contains( $html, 'Das Team prüft sie' ) && ! str_contains( $html, 'Vorgemerkt' ), 'Text am Ende' );
		self::ok( str_contains( self::sent( 'eingegangen' )[0]['message'], 'Das Team schaut sich jede Anmeldung an' ), 'Eingangsmail erklärt es' );
		Settings::set_nc_features( array( 'registration_changes' ) );
		self::changes( array( 'id' => self::only_reg()['reg_id'], 'event_id' => $e ) );
		self::same( 0, count( self::sent( 'bestätigt' ) ), 'Wartet auf Geschwister' );
		$wait = (int) self::only_reg()['mail_next_at'] - time();
		self::ok( $wait > 590 && $wait <= 600, 'Zehn Minuten' );
		self::later();
		self::later();
		self::same( 1, count( self::sent( 'bestätigt' ) ), 'Vom Team bestätigt: Mail' );
		self::ok( str_contains( self::sent( 'bestätigt' )[0]['message'], 'Verwendungszweck: EVT3-REG' ), 'Jetzt mit Zahlungsangaben' );
		self::same( 422, self::push( self::event_payload( array( 'registration' => array( 'confirmation' => 'x' ) ) ) )->get_status(), 'Unbekannter Wert' );
		self::ok( ! Event::is_manual( Db::event( self::make_event() ) ), 'Ohne Angabe automatisch' );
	}

	/* ---------------------------------------------------------- Familienseite */

	private static function family( array $reg = array(), array $over = array() ): array {
		$reg += array( 'ref' => str_repeat( 'a', 32 ), 'id' => '', 'title' => 'Zeltlager', 'start_date' => '2099-07-24', 'end_date' => '2099-07-31', 'location' => 'Musterstadt', 'status' => 'active', 'waitlisted' => false, 'can_cancel' => true, 'cancel_until' => '2099-01-07', 'price' => 25.0, 'payment_state' => 'open', 'payment_ref' => 'EVT3-REG' );
		return $over + array(
			'ref' => 'fam1', 'version' => 'v1', 'name' => 'Max <b>Muster', 'email' => 'max@example.org', 'mobile' => '0170 1', 'phone' => '', 'street' => 'Weg', 'house_number' => '1', 'zip' => '12345', 'city' => 'Stadt',
			'emergency_contacts' => array( array( 'ref' => 'c1', 'name' => 'Oma', 'masked_phone' => '**67' ), array( 'ref' => 'c2', 'name' => 'Opa', 'masked_phone' => '**68' ) ),
			'children' => array( array( 'first_name' => 'Emma', 'last_name' => 'Muster', 'birthdate' => '2016-03-02', 'registrations' => array( $reg ) ) ),
		);
	}

	/** Nächster Seitenaufruf: Das Cookie steht erst dann in der Anfrage. */
	private static function family_nc( array $over = array(), array $reg = array() ): void {
		$f = self::family( $reg );
		self::nc( $over + array(
			'profile_code'   => array( 200, array( 'ok' => true, 'challenge_token' => 'ch.tok', 'expires_at' => time() + 900 ) ),
			'profile_open'   => array( 200, array( 'ok' => true, 'session_token' => 'se.tok', 'expires_at' => time() + 3600 ) ),
			'profile_show'   => array( 200, array( 'ok' => true, 'families' => array( $f ) ) ),
			'profile_update' => array( 200, array( 'ok' => true, 'families' => array( $f ) ) ),
		) );
	}

	private static function family_open(): string {
		Settings::set_nc_features( array( 'family_profile', 'registration_changes' ) );
		add_filter( 'lranm_family_pad_us', '__return_zero' );
		Family::post( array( Family::ACTION => 'code', 'guardian_email' => 'Max@example.org' ) );
		$res = Family::post( array( Family::ACTION => 'verify', 'code' => 'abcd-2345' ) );
		self::ok( isset( $res['to'] ), 'Zugang mit Code' );
		return Flow::load( Flow::FAMILY_COOKIE )->data['csrf'] ?? '';
	}

	public static function test_25_family_access(): void {
		self::same( 503, Family::get( array() )['http'], 'Ältere App: Seite nicht verfügbar' );
		self::family_nc();
		Settings::set_nc_features( array( 'family_profile' ) );
		self::ok( str_contains( Family::get( array() )['html'], 'guardian_email' ), 'Zuerst die Adresse' );
		self::same( 422, Family::post( array( Family::ACTION => 'code', 'guardian_email' => 'x' ) )['http'], 'Ungültige Adresse' );
		$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
		self::same( 400, Family::post( array( Family::ACTION => 'code', 'guardian_email' => 'max@example.org' ) )['http'], 'Fremde Seite' );
		unset( $_SERVER['HTTP_SEC_FETCH_SITE'] );
		self::same( array(), self::calls( 'profile_code' ), 'Bis hier nichts gesendet' );

		$csrf = self::family_open();
		self::same( 'max@example.org', self::calls( 'profile_code' )[0]['body']['profile']['email'], 'Adresse klein geschrieben' );
		$flow = Flow::load( Flow::FAMILY_COOKIE );
		self::ok( ! isset( $flow->data['challenge'], $flow->data['email'] ), 'Adresse und Challenge vergessen' );
		$html = Family::get( array() )['html'];
		self::ok( str_contains( $html, 'Max &lt;b&gt;Muster' ) && ! str_contains( $html, '<b>' ), 'Namen maskiert' );
		self::ok( str_contains( $html, 'Emma Muster' ) && str_contains( $html, 'endet auf 67' ) && str_contains( $html, 'EVT3-REG' ), 'Daten sichtbar' );
		self::ok( strpos( $html, 'Noch offen' ) < strpos( $html, 'Emma Muster</h2>' ) && strpos( $html, 'Emma Muster</h2>' ) < strpos( $html, 'Kontakt und Adresse' ), 'Offenes und Kinder zuerst' );
		self::ok( ! str_contains( $html, 'se.tok' ) && ! str_contains( $html, 'ch.tok' ), 'Kein Token auf der Seite' );

		self::same( 403, Family::post( array( Family::ACTION => 'save', 'csrf' => 'falsch', 'part' => 'contact' ) )['http'], 'Falsches CSRF-Token' );
		self::same( array(), self::calls( 'profile_update' ), 'Nichts geändert' );
		self::ok( str_contains( Family::get( array() )['html'], 'guardian_email' ), 'Danach ist der Zugang zu' );

		$csrf = self::family_open();
		Family::post( array( Family::ACTION => 'close', 'csrf' => $csrf ) );
		self::ok( str_contains( Family::get( array() )['html'], 'guardian_email' ), 'Beendet' );
		self::family_open();
		self::family_nc( array( 'profile_show' => array( 403, array( 'ok' => false, 'error' => 'invalid or expired profile session' ) ) ) );
		self::same( 403, Family::get( array() )['http'], 'In Nextcloud abgelaufen' );
		self::same( null, Flow::load( Flow::FAMILY_COOKIE ), 'Lokal auch' );
	}

	public static function test_25c_family_photos(): void {
		$link = 'https://cloud.example.org/s/AbC123';
		foreach ( array(
			array( array( 'photo_upload' => $link ), true, 'Link sichtbar' ),
			array( array( 'photo_upload' => $link, 'start_date' => '2020-07-24', 'end_date' => '2020-07-31' ), true, 'Auch nach der Veranstaltung' ),
			array( array( 'photo_upload' => $link, 'status' => 'pending' ), false, 'Erst nach der Bestätigung' ),
			array( array(), false, 'Ausgeschaltet oder ältere App' ),
			array( array( 'photo_upload' => 'javascript:alert(1)' ), false, 'Nur Webadressen' ),
			array( array( 'photo_upload' => array( 'x' ) ), false, 'Falscher Typ' ),
			array( array( 'photo_view' => $link, 'photo_upload' => null ), false, 'Nur ansehen' ),
		) as $case ) {
			self::family_nc( array(), $case[0] );
			self::family_open();
			$html = Family::get( array() )['html'];
			self::same( $case[1], str_contains( $html, 'href="' . $link . '"' ) && str_contains( $html, 'Fotos hochladen' ), $case[2] );
			self::ok( ! str_contains( $html, 'javascript:' ), 'Kein Skript im Link' );
			self::same( isset( $case[0]['photo_view'] ), str_contains( $html, 'Fotos ansehen' ), 'Ansehen: ' . $case[2] );
		}
	}

	public static function test_25b_family_limits(): void {
		Settings::set_nc_features( array( 'family_profile' ) );
		add_filter( 'lranm_family_pad_us', '__return_zero' );
		self::family_nc( array( 'profile_open' => array( 403, array( 'ok' => false, 'error' => 'invalid or expired verification code' ) ) ) );
		$code = static fn() => Family::post( array( Family::ACTION => 'code', 'guardian_email' => 'max@example.org' ) );
		$code();
		for ( $i = 0; $i < 5; $i++ ) {
			self::same( 403, Family::post( array( Family::ACTION => 'verify', 'code' => 'ABCD2345' ) )['http'], 'Falscher Code' );
		}
		self::same( 429, Family::post( array( Family::ACTION => 'verify', 'code' => 'ABCD2345' ) )['http'], 'Höchstens fünf Versuche je Code' );
		self::same( 5, count( self::calls( 'profile_open' ) ), 'Sechster Versuch erreicht Nextcloud nicht' );
		$code();
		$code();
		$code();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
		self::same( 429, $code()['http'], 'Höchstens vier Codes je Adresse und Stunde, auch von anderswo' );
		self::same( 4, count( self::calls( 'profile_code' ) ), 'Fünfter Code nicht angefordert' );
	}

	public static function test_25c_family_edit(): void {
		self::family_nc();
		$csrf = self::family_open();
		$save = array( Family::ACTION => 'save', 'csrf' => $csrf, 'familie' => 0, 'version' => 'v1' );
		$sent = static fn() => array_column( array_column( array_column( self::calls( 'profile_update' ), 'body' ), 'profile' ), 'change' );
		$home = array( 'part' => 'data', 'guardian_mobile' => '0170 1', 'guardian_phone' => '', 'guardian_street' => 'Weg', 'guardian_house_number' => '1', 'guardian_zip' => '12345', 'guardian_city' => 'Stadt' );
		self::same( 422, Family::post( $save + array( 'guardian_mobile' => 'abc' ) + $home )['http'], 'Telefonnummer geprüft' );
		self::same( 422, Family::post( $save + array( 'guardian_city' => '' ) + $home )['http'], 'Adresse geprüft' );
		Family::post( $save + $home );
		self::same( array(), $sent(), 'Nichts geändert, nichts gesendet' );
		Family::post( $save + array( 'guardian_mobile' => '0171 7654321', 'guardian_name' => 'Neu', 'guardian_email' => 'neu@example.org' ) + $home );
		self::same( array( array( 'family' => 'fam1', 'version' => 'v1', 'contact' => array( 'mobile' => '0171 7654321', 'phone' => '' ) ) ), $sent(), 'Nur die Nummer, Name und E-Mail gehen nie mit' );
		self::ok( str_contains( Family::get( array() )['html'], 'Gespeichert' ), 'Bestätigung' );
		Family::post( $save + array( 'part' => 'add', 'emergency_name_0' => 'Tante', 'emergency_phone_0' => '02361 123456' ) );
		self::same( array( 'name' => 'Tante', 'phone' => '02361 123456' ), $sent()[1]['add_emergency_contact'], 'Notfallkontakt' );
		Family::post( $save + array( 'part' => 'remove', 'n' => 1 ) );
		self::same( 'c2', $sent()[2]['remove_emergency_contact'], 'Entfernt' );
		Family::post( array( 'version' => 'alt', 'part' => 'data' ) + $save );
		self::same( 3, count( $sent() ), 'Veralteter Stand überschreibt nichts' );
		self::ok( str_contains( Family::get( array() )['html'], 'in der Zwischenzeit' ), 'Hinweis dazu' );
		self::same( array(), self::$mails, 'Ändern schickt keine E-Mail' );

		// Nummer und Adresse zusammen: zwei Änderungen, die zweite auf dem neuen Stand.
		$answer = static fn( int $second ) => static function ( $b ) use ( $second ) {
			$change = $b['profile']['change'];
			return isset( $change['address'] ) && 200 !== $second ? array( $second, array( 'ok' => false ) ) : array( 200, array( 'ok' => true, 'families' => array( self::family( array(), array( 'version' => 'v2' ) ) ) ) );
		};
		$both = $save + array( 'guardian_mobile' => '0171 7654321', 'guardian_street' => 'Allee' ) + $home;
		self::$http = array();
		self::family_nc( array( 'profile_update' => $answer( 200 ) ) );
		Family::post( $both );
		self::same( array( 'v1', 'v2' ), array_column( $sent(), 'version' ), 'Adresse auf dem neuen Stand' );
		self::same( 'Allee', $sent()[1]['address']['street'] ?? '', 'Adresse gesendet' );
		self::ok( str_contains( Family::get( array() )['html'], 'Gespeichert' ), 'Beides gespeichert' );
		self::family_nc( array( 'profile_update' => $answer( 500 ) ) );
		Family::post( $both );
		self::ok( str_contains( Family::get( array() )['html'], 'die Adresse noch nicht' ), 'Sagt, was fehlt' );
	}

	public static function test_25d_family_cancel(): void {
		$e = self::ticket_event();
		self::register_unknown( $e, self::created( array( 'status' => 'active', 'payment_ref' => 'EVT3-REG', 'ticket' => 'regular', 'price' => 25.0 ) ) );
		$id   = self::only_reg()['reg_id'];
		$ref  = str_repeat( 'a', 32 );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		self::family_nc( array(), array( 'id' => $id, 'payment_state' => 'paid' ) );
		$csrf = self::family_open();
		$save = array( Family::ACTION => 'save', 'csrf' => $csrf, 'part' => 'cancel', 'familie' => 0, 'version' => 'v1', 'anmeldung' => $ref );
		self::ok( str_contains( Family::get( array( 'aendern' => 'cancel', 'anmeldung' => $ref ) )['html'], 'sofort storniert' ), 'Erst nachfragen' );
		self::same( array(), self::calls( 'profile_update' ), 'Ansehen storniert nicht' );
		Family::post( $save + array( 'weg' => 'ask' ) );
		self::same( array(), self::calls( 'profile_update' ), 'Anderer Weg als angezeigt: nichts' );
		self::$mails = array();
		Family::post( $save + array( 'weg' => 'self' ) );
		self::same( $ref, self::calls( 'profile_update' )[0]['body']['profile']['change']['cancel_registration'] ?? '', 'Storniert' );
		self::same( 'cancelled', self::only_reg()['status'], 'Auch hier storniert' );
		self::same( array( 'max@example.org', 'team@example.org' ), array_column( self::$mails, 'to' ), 'Familie und Team informiert' );
		self::ok( preg_match( '/Eingegangen: \d\d\.\d\d\.\d{4} um \d\d:\d\d:\d\d Uhr/', self::$mails[0]['message'] ) && str_contains( self::$mails[1]['message'], 'Rückzahlung' ), 'Mit Zeitpunkt, Team weiß von der Zahlung' );
		self::changes( array( 'id' => $id, 'event_id' => $e, 'status' => 'cancelled' ) );
		self::same( 2, count( self::$mails ), 'Keine zweite Storno-Mail' );

		self::family_nc( array(), array( 'can_cancel' => false ) );
		self::$http = array();
		self::ok( str_contains( Family::get( array() )['html'], 'Abmeldung anfragen' ), 'Nach 14 Tagen nur anfragen' );
		Family::post( $save + array( 'weg' => 'self' ) );
		Family::post( $save + array( 'weg' => 'ask' ) );
		self::same( array(), self::calls( 'profile_update' ), 'Anfrage storniert nichts' );
		self::same( 1, count( self::sent( 'Abmeldung angefragt' ) ), 'Team bekommt die Anfrage' );
	}

	public static function test_26_withdrawal(): void {
		$e = self::ticket_event();
		self::register_unknown( $e, self::created( array( 'status' => 'active' ) ) );
		$r           = self::only_reg();
		self::$mails = array();
		self::$http  = array();
		$in          = array( 'w_name' => 'Max Muster', 'w_email' => $r['email'], 'w_event' => $e, 'w_child' => $r['child_name'] );
		self::ok( str_contains( Withdrawal::get( array() )['html'], 'Widerruf bestätigen' ), 'Knopf wie im Gesetz' );
		self::same( 422, Withdrawal::post( array( 'w_name' => 'Kauf auf spam.example' ) + $in )['http'], 'Keine Links in E-Mails' );
		self::same( array(), self::$mails, 'Noch keine E-Mail' );

		$known   = Withdrawal::post( $in );
		self::same( 'active', self::only_reg()['status'], 'Storniert nicht selbst' );
		self::ok( str_contains( self::sent( 'Widerruf: ' )[0]['message'], 'Dazu passt die Anmeldung' ), 'Hinweis für das Team' );
		self::ok( str_contains( self::sent( 'Widerruf erhalten' )[0]['message'], 'Eingegangen: ' ), 'Empfangsbestätigung mit Zeitpunkt' );
		$unknown = Withdrawal::post( array( 'w_email' => 'fremd@example.org' ) + $in );
		$plain   = static fn( $v ) => preg_replace( array( '/\d\d:\d\d:\d\d/', '/fremd@example\.org/' ), array( '', $r['email'] ), $v['html'] );
		self::same( $plain( $known ), $plain( $unknown ), 'Seite verrät nicht, ob es die Anmeldung gibt' );
		self::ok( str_contains( self::sent( 'Widerruf: ' )[1]['message'], 'keine passende Anmeldung' ), 'Team wird gewarnt' );
		self::same( array(), self::$http, 'Nextcloud wird nicht gefragt' );
		self::same( array(), Db::notices_due( PHP_INT_MAX ), 'Danach nichts mehr gespeichert' );

		// Mailserver gestört: Der Widerruf bleibt, bis er beim Team ist.
		self::$mails   = array();
		self::$mail_ok = false;
		self::same( 200, Withdrawal::post( $in )['http'], 'Trotzdem angenommen' );
		$row = Db::notices_due( PHP_INT_MAX )[0];
		self::ok( ! str_contains( $row['payload_enc'], 'Max' ), 'Verschlüsselt gespeichert' );
		self::$mail_ok = true;
		Db::notice_update( (int) $row['id'], array( 'next_at' => 0 ) );
		Withdrawal::dispatch_due( time() + 5 );
		Withdrawal::dispatch_due( time() + 5 );
		self::same( 2, count( self::$mails ), 'Beide E-Mails nachgeholt, je einmal' );
		self::same( array(), Db::notices_due( PHP_INT_MAX ), 'Und gelöscht' );
		Withdrawal::post( $in );
		Withdrawal::post( $in );
		Withdrawal::post( $in );
		self::same( 429, Withdrawal::post( $in )['http'], 'Postfach lässt sich nicht fluten' );

		self::ok( str_contains( Page::html( Db::event( $e ) ), 'Vertrag widerrufen' ), 'Link bei der Veranstaltung' );
		self::$opts[ Settings::OPTION ]['withdraw_label'] = 'Anmeldung widerrufen';
		self::same( 'Anmeldung widerrufen', Withdrawal::get( array() )['title'], 'Beschriftung einstellbar' );
		self::$opts[ Settings::OPTION ]['withdraw_label'] = '';
		self::ok( ! str_contains( Page::html( Db::event( $e ) ), 'widerrufen' ), 'Abschaltbar' );
	}

	public static function test_27_check_mail(): void {
		$start = wp_date( 'Y-m-d', time() + 5 * DAY_IN_SECONDS );
		$e     = self::ticket_event( array( 'start_date' => $start, 'end_date' => $start, 'reg_deadline' => null, 'presale' => null ) );
		self::register_unknown( $e, self::created( array( 'status' => 'active' ) ) );
		$id = self::only_reg()['reg_id'];
		$go = static function ( array $row ) use ( $id ): int {
			Db::reg_update( $id, $row + array( 'mail_check' => 0, 'mail_next_at' => 0 ) );
			self::$mails = array();
			Mailer::dispatch_due( time() + 5 );
			Mailer::dispatch_due( time() + 5 );
			return count( self::sent( 'Stimmen eure Daten noch' ) );
		};
		$old = array( 'created_at' => time() - 20 * DAY_IN_SECONDS );
		self::same( 0, $go( $old ), 'Ältere App ohne Familienseite: keine E-Mail' );
		Settings::set_nc_features( array( 'family_profile' ) );
		self::same( 1, $go( $old ), 'Genau eine E-Mail' );
		$text = self::$mails[0]['message'];
		self::ok( str_contains( $text, Family::link( $id ) ) && ! str_contains( $text, '{' ), 'Mit Link, ohne Platzhalter' );
		self::same( 0, $go( array( 'created_at' => time() ) ), 'Gerade erst angemeldet: keine' );
		self::same( 0, $go( $old + array( 'status' => 'cancelled', 'mail_cancelled' => 2 ) ), 'Storniert: keine' );
		self::$opts[ Settings::OPTION ]['mail_check_days'] = 0;
		self::same( 0, $go( $old + array( 'status' => 'active' ) ), 'Abschaltbar' );

		$link = explode( Family::LINK . '=', Family::link( $id ) )[1];
		$html = Family::get( array( Family::LINK => $link ) )['html'];
		self::ok( str_contains( $html, '***' ) && ! str_contains( $html, self::only_reg()['email'] ), 'Link zeigt nur die verdeckte Adresse' );
		self::same( array(), self::calls( 'profile_code' ), 'Öffnen schickt noch keinen Code' );
		self::family_nc();
		add_filter( 'lranm_family_pad_us', '__return_zero' );
		Family::post( array( Family::ACTION => 'code', 'guardian_email' => 'andere@example.org' ) );
		self::ok( str_contains( Family::get( array( Family::LINK => $link ) )['html'], '***' ), 'Link gilt auch, wenn noch ein alter Code offen ist' );
		self::$opts[ Settings::OPTION ]['mail_check_days'] = 7;
		self::ok( str_contains( Family::get( array( Family::LINK => $link . '0' ) )['html'], 'guardian_email' ), 'Veränderter Link: Adresse eingeben' );
	}

	public static function test_27b_check_mail_once(): void {
		$start = wp_date( 'Y-m-d', time() + 5 * DAY_IN_SECONDS );
		$setup = static function ( int $children = 1 ) use ( $start ): array {
			self::reset();
			$e = self::ticket_event( array( 'start_date' => $start, 'end_date' => $start, 'reg_deadline' => null, 'presale' => null ) );
			Settings::set_nc_features( array( 'family_profile' ) );
			foreach ( array_slice( array( 'Emma', 'Tom' ), 0, $children ) as $name ) {
				$_COOKIE = array();
				self::register_unknown( $e, self::created( array( 'status' => 'active' ) ), array(), array( 'child_first_name' => $name ) );
			}
			foreach ( Db::regs_all() as $r ) {
				Db::reg_update( $r['reg_id'], array( 'created_at' => time() - 20 * DAY_IN_SECONDS, 'mail_confirmed' => 2, 'mail_next_at' => 0 ) );
			}
			self::$mails = array();
			self::$http  = array();
			self::$opts[ Diagnostics::OPTION ] = array();
			self::$opts[ Diagnostics::COUNTS ] = array();
			return array_column( Db::regs_by_event( $e ), 'reg_id' );
		};
		$run = static function ( int $times = 3 ): int {
			for ( $i = 0; $i < $times; $i++ ) {
				self::make_due();
				Mailer::dispatch_due( time() + 5 );
			}
			return count( self::sent( 'Stimmen eure Daten noch' ) );
		};
		$gone = array( 404, array( 'error' => 'unknown registration' ) );

		list( $id ) = $setup();
		self::nc( array( 'registration_status' => $gone ) );
		self::same( 0, $run(), 'In Nextcloud gelöscht: keine E-Mail' );
		self::same( 'deleted', Db::reg( $id )['status'], 'Als gelöscht vermerkt' );
		self::same( 1, count( self::calls( 'registration_status' ) ), 'Danach keine Abfrage mehr' );
		self::same( array(), Diagnostics::entries(), 'Gelöscht ist keine Störung' );

		list( $id ) = $setup();
		self::nc( array( 'registration_status' => self::status( 'cancelled' ) ) );
		self::same( 0, $run(), 'In Nextcloud storniert: keine E-Mail' );
		self::same( 1, count( self::sent( 'storniert' ) ), 'Dafür einmal die Stornierung' );

		list( $id ) = $setup();
		self::nc( array( 'registration_status' => array( 500, array() ) ) );
		self::same( 0, $run( 1 ), 'Nextcloud antwortet nicht: warten' );
		self::same( 0, (int) Db::reg( $id )['mail_check'], 'Noch offen' );
		self::nc( array( 'registration_status' => self::status( 'active' ) ) );
		self::same( 1, $run(), 'Danach genau eine' );

		// Der Versand meldet einen Fehler, obwohl die E-Mail vielleicht hinausging.
		list( $id ) = $setup();
		self::nc( array( 'registration_status' => self::status( 'active' ) ) );
		$tries = 0;
		$count = static function ( $pre, $atts ) use ( &$tries ) {
			$tries += str_contains( $atts['subject'], 'Stimmen eure Daten noch' ) ? 1 : 0;
			do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'SMTP Error: data not accepted for max@example.org' ) );
			return $pre;
		};
		add_filter( 'pre_wp_mail', $count, 1, 2 );
		self::$mail_ok = false;
		$run( 4 );
		remove_filter( 'pre_wp_mail', $count, 1 );
		self::$mail_ok = true;
		self::same( 1, $tries, 'Nach einem Fehler kein zweiter Versuch' );
		self::same( 0, $run(), 'Auch später nicht' );
		$log = Diagnostics::entries()[0]['message'];
		self::ok( str_contains( $log, 'data not accepted' ) && ! str_contains( $log, 'max@' ), 'Grund in der Diagnose, ohne Adresse' );

		// Geschwister, von denen eines noch auf eine andere E-Mail wartet.
		$ids = $setup( 2 );
		self::same( 2, count( $ids ), 'Zwei Anmeldungen' );
		Db::reg_update( $ids[1], array( 'mail_next_at' => time() + 3600 ) );
		Mailer::dispatch_due( time() + 5 );
		self::same( 1, $run(), 'Eine E-Mail für beide Geschwister' );
		$text = self::sent( 'Stimmen eure Daten noch' )[0]['message'];
		self::ok( str_contains( $text, 'Emma' ) && str_contains( $text, 'Tom' ), 'Mit beiden Namen' );

		$ids = $setup( 2 );
		self::nc( array( 'registration_status' => static fn( $b ) => $ids[0] === $b['registration']['id'] ? $gone : self::status( 'active' ) ) );
		self::same( 1, $run(), 'Ein Kind gelöscht: eine E-Mail' );
		self::ok( ! str_contains( self::sent( 'Stimmen eure Daten noch' )[0]['message'], 'Emma' ), 'Ohne das gelöschte Kind' );

		// Änderung der Veranstaltung und Abfrage vorgemerkter Anmeldungen.
		list( $id ) = $setup();
		Db::reg_update( $id, array( 'mail_check' => 2, 'change_from' => wp_json_encode( array( 'location' => 'Altstadt' ) ), 'change_due_at' => 1 ) );
		self::nc( array( 'registration_status' => $gone ) );
		$run();
		self::same( array(), self::$mails, 'Gelöscht: auch keine Änderungsmail' );
		list( $id ) = $setup();
		Db::reg_update( $id, array( 'status' => 'pending', 'mail_pending' => 2 ) );
		self::nc( array( 'registration_status' => $gone ) );
		self::make_due();
		Poller::run();
		self::same( 'deleted', Db::reg( $id )['status'], 'Vorgemerkte und gelöschte: nicht weiter abfragen' );

		// Update von einer Version, die nach Fehlern wiederholt hat.
		list( $id ) = $setup();
		Db::reg_update( $id, array( 'mail_attempts' => 3 ) );
		Db::settle_checks();
		self::nc( array( 'registration_status' => self::status( 'active' ) ) );
		self::same( 0, $run(), 'Schon versucht: nach dem Update keine weitere' );
	}

	/** Das Konto steht nur noch in Nextcloud. Laufende Veranstaltungen verlieren beim Update nichts. */
	public static function test_27b_old_account(): void {
		$real = get_option( OldAccount::OPTION );
		delete_option( OldAccount::OPTION );
		$own  = array( 'holder' => 'Lagerkasse', 'iban' => 'DE89370400440532013000', 'bic' => '', 'bank' => '' );
		$day  = static fn( int $d ) => gmdate( 'Y-m-d', time() + $d * DAY_IN_SECONDS );
		$make = static fn( int $id, array $over = array() ) => Db::event( self::make_event( $over + array( 'id' => $id, 'title' => "V$id", 'presale' => null ) ) );
		$a    = $make( 901 );
		$b    = $make( 902, array( 'bank_account' => $own ) );
		$free = $make( 903, array( 'fee' => 0, 'tickets' => array() ) );
		$over = $make( 904, array( 'start_date' => $day( -9 ), 'end_date' => $day( -8 ), 'reg_deadline' => $day( -20 ) ) );
		$old  = Settings::all();
		update_option( Settings::OPTION, $old + array( 'cancel_mail' => 1, 'bank_holder' => 'Alt', 'bank_iban' => 'DE02120300000000202051', 'bank_bic' => '', 'bank_name' => '' ) );
		OldAccount::take_over();
		self::same( $old, get_option( Settings::OPTION ), 'Felder weg, alles andere unverändert' );
		self::same( array( $a['remote_id'] ), get_option( OldAccount::OPTION )['events'], 'Nur wer es braucht' );
		self::same( array( 'Empfänger' => 'Alt', 'IBAN' => 'DE02 1203 0000 0000 2020 51' ), Mailer::bank_lines( $a ), 'Laufende behält das Konto' );
		self::same( 'DE89 3704 0044 0532 0130 00', Mailer::bank_lines( $b )['IBAN'], 'Konto aus Nextcloud gilt' );
		self::same( array( array(), array(), array() ), array_map( array( Mailer::class, 'bank_lines' ), array( $free, $over, $make( 905 ) ) ), 'Andere und neue bekommen es nie' );
		OldAccount::take_over();
		self::ok( null !== OldAccount::for_event( $a ), 'Zweiter Lauf ändert nichts' );
		ob_start();
		OldAccount::notice();
		$html = ob_get_clean();
		self::ok( str_contains( $html, 'V901' ) && ! str_contains( $html, 'V905' ) && ! str_contains( $html, '1203' ), 'Hinweis nennt die Veranstaltung, nicht das Konto' );
		$a = $make( 901, array( 'bank_account' => $own ) );
		OldAccount::prune();
		self::ok( ! get_option( OldAccount::OPTION ), 'Danach gelöscht' );
		ob_start();
		OldAccount::notice();
		self::same( '', ob_get_clean(), 'Kein Hinweis mehr' );
		$real && update_option( OldAccount::OPTION, $real, false );
	}

	public static function test_28_own_confirmation(): void {
		$own = array( 'subject' => 'Willkommen: Zeltlager', 'body' => "Hallo,\n\n{kind} ist dabei!\n\nVersicherung: 100 % über <Musterversicherung>\nKarte: https://example.org/a%20b\n\n{zahlung}\n\nBis bald" );
		$e   = self::ticket_event( array( 'confirmation_mail' => $own ) );
		self::register_unknown( $e, self::created( array( 'status' => 'pending' ) ) );
		self::same( 1, count( self::sent( 'Anmeldung eingegangen' ) ), 'Eingang wie bisher' );
		self::$mails = array();
		Db::reg_update( self::only_reg()['reg_id'], array( 'status' => 'active', 'mail_next_at' => 0 ) );
		Mailer::dispatch_due( time() + 5 );
		Mailer::dispatch_due( time() + 5 );
		self::same( 1, count( self::$mails ), 'Genau eine Bestätigung, keine zweite' );
		$text = self::$mails[0]['message'];
		self::same( 'Willkommen: Zeltlager', self::$mails[0]['subject'], 'Betreff des Teams' );
		self::ok( str_contains( $text, self::only_reg()['child_name'] . ' ist dabei!' ) && str_contains( $text, 'Teilnahmebeitrag' ), 'Name und Zahlung eingesetzt' );
		self::ok( str_contains( $text, '100 % über <Musterversicherung>' ) && str_contains( $text, 'a%20b' ), 'Text und Link unverändert' );
		self::ok( str_contains( $text, Withdrawal::url( $e ) ) && str_contains( $text, 'automatische Nachricht' ), 'Widerruf und Hinweis angehängt' );
		self::ok( ! str_contains( $text, '{' ) && ! str_contains( $text, "\n\n\n" ), 'Keine Platzhalter, keine Lücken' );
		self::ok( 1 === substr_count( $text, 'Teilnahmebeitrag:' ), 'Zahlung nur einmal' );
		// Eigene Bankverbindung: Beitrag und Verwendungszweck ja, Konto nein.
		self::ticket_event( array( 'confirmation_mail' => array( 'subject' => 'S', 'body' => "IBAN: EIGENE\n{überweisung}" ) ) );
		self::$mails = array();
		Db::reg_update( self::only_reg()['reg_id'], array( 'payment_ref' => 'EVT1-REG1', 'mail_confirmed' => 0, 'mail_next_at' => 0 ) );
		Mailer::dispatch_due( time() + 5 );
		$text = self::$mails[0]['message'];
		self::ok( 1 === substr_count( $text, 'Teilnahmebeitrag:' ) && str_contains( $text, 'Verwendungszweck: ' ), 'Beitrag und Verwendungszweck' );
		self::ok( 1 === substr_count( $text, 'IBAN' ), 'Nur die Bankverbindung des Teams' );
		// Konto der Veranstaltung auch in der normalen Bestätigung.
		$e = self::ticket_event( array( 'bank_account' => array( 'holder' => 'Lagerkasse', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => '', 'bank' => '' ) ) );
		self::$mails = array();
		Db::reg_update( self::only_reg()['reg_id'], array( 'mail_confirmed' => 0, 'mail_next_at' => 0 ) );
		Mailer::dispatch_due( time() + 5 );
		$text = self::$mails[0]['message'];
		self::ok( str_contains( $text, "Empfänger: Lagerkasse\nIBAN: DE89 3704 0044 0532 0130 00" ) && ! str_contains( $text, 'DE02' ) && ! str_contains( $text, 'BIC' ), 'Konto der Veranstaltung' );
		foreach ( array( 'x', array(), array( 'iban' => 'DE1' ), array( 'iban' => 5 ) ) as $bad ) {
			$error = '';
			try {
				Event::from_push( array( 'id' => 77, 'title' => 'Zeltlager', 'start_date' => '2027-07-24', 'reg_fields' => array(), 'bank_account' => $bad ) );
			} catch ( InvalidArgumentException $x ) {
				$error = $x->getMessage();
			}
			self::same( 'bank_account', $error, 'Ungültiges Konto abgelehnt' );
		}
		foreach ( array( 'x', array( 'subject' => 'a' ), array( 'subject' => 'a', 'body' => ' ' ), array( 'subject' => 'a', 'body' => "\xff" ) ) as $bad ) {
			$error = '';
			try {
				Event::from_push( array( 'id' => 77, 'title' => 'Zeltlager', 'start_date' => '2027-07-24', 'reg_fields' => array(), 'confirmation_mail' => $bad ) );
			} catch ( InvalidArgumentException $x ) {
				$error = $x->getMessage();
			}
			self::same( 'confirmation_mail', $error, 'Ungültiger Text abgelehnt' );
		}
	}

	public static function test_30_website(): void {
		$day  = gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS );
		$web  = static fn( string $show, array $tags = array() ) => array( 'status' => 'list' === $show ? 'published' : 'draft', 'website' => array( 'visibility' => $show, 'tags' => $tags ) );
		$all  = self::event_on( 1, 'Offen', $day, null, $web( 'list', array( 'Minis' ) ) );
		$tag  = self::event_on( 2, 'Versteckt', $day, null, $web( 'tag', array( 'Große  Minis', 'MINIS' ) ) );
		$off  = self::event_on( 3, 'Intern', $day, null, $web( 'off', array( 'minis' ) ) );
		$old  = self::event_on( 4, 'Altes', '2020-01-01', null, $web( 'tag', array( 'minis' ) ) );
		$has  = static fn( string $html ) => array_values( array_filter( array( 'Offen', 'Versteckt', 'Intern', 'Altes' ), static fn( $t ) => str_contains( $html, $t . '</a>' ) ) );
		self::same( array( 'published', 'open', 'open', 'hidden' ), array( $tag['status'], Event::state( $all ), Event::state( $tag ), Event::state( $off ) ), 'Stand je Sichtbarkeit' );
		self::same( array( 'Offen' ), $has( EventList::shortcode( array( 'vergangene' => 'ja' ) ) ), 'Allgemeine Liste' );
		self::same( array( 'Offen', 'Versteckt' ), $has( EventList::shortcode( array( 'schlagwort' => ' minis ' ) ) ), 'Liste mit Schlagwort' );
		self::same( array( 'Versteckt' ), $has( EventList::shortcode( array( 'tag' => 'x, große minis' ) ) ), 'Eines von mehreren Schlagwörtern' );
		self::same( array(), $has( EventList::shortcode( array( 'schlagwort' => 'mini' ) ) ), 'Nur ganze Schlagwörter' );
		$past = EventList::shortcode( array( 'schlagwort' => 'minis', 'vergangene' => 'ja' ) );
		self::ok( str_contains( $past, 'Altes</a>' ) && str_contains( $past, 'schlagwort=minis' ), 'Vergangene mit Schlagwort' );
		self::ok( ! str_contains( EventList::shortcode( array( 'schlagwort' => 'minis' ) ), 'Alle Veranstaltungen' ), 'Kein Link zur Übersicht mit Schlagwort' );
		$load = static function ( array $params ) {
			$q = new WP_REST_Request( 'GET', '/leiterrunde-anmeldung/v1/public/past' );
			$q->set_query_params( $params );
			return rest_do_request( $q )->get_data()['html'] ?? null;
		};
		self::ok( ! str_contains( $load( array() ), 'Altes' ) && str_contains( $load( array( 'schlagwort' => 'minis' ) ), 'Altes' ), 'Nachladen achtet auf das Schlagwort' );

		self::same( array( true, true, '' ), array( '' !== Page::url( $all ), '' !== Page::url( $tag ), Page::url( $off ) ), 'Seite nur für gezeigte' );
		$find = static fn( array $args ) => array_intersect( array( (int) $all['post_id'], (int) $tag['post_id'] ), array_map( 'intval', ( new WP_Query( $args + array( 'fields' => 'ids', 'posts_per_page' => -1 ) ) )->posts ) );
		self::same( array( (int) $all['post_id'] ), $find( array( 'post_type' => Page::TYPE ) ), 'Nicht in Listen und Sitemap' );
		self::same( array(), $find( array( 's' => 'Versteckt' ) ), 'Nicht in der Suche' );
		self::same( array( 1 => (int) $tag['post_id'] ), $find( array( 'post_type' => Page::TYPE, 'p' => (int) $tag['post_id'] ) ), 'Seite selbst erreichbar' );
		self::ok( ! str_contains( Form::entry( '' ), 'Versteckt' ), 'Nicht in der Auswahl des Formulars' );
		self::ok( str_contains( Form::entry( $tag['remote_id'] ), 'Jetzt anmelden' ), 'Anmeldung auf der eigenen Seite' );
		self::ok( ! str_contains( Withdrawal::get( array() )['html'] ?? wp_json_encode( Withdrawal::get( array() ) ), 'Versteckt' ), 'Nicht im allgemeinen Widerruf' );
		self::ok( str_contains( wp_json_encode( Withdrawal::get( array( Withdrawal::EVENT => $tag['remote_id'] ) ) ), 'Versteckt' ), 'Widerruf von der eigenen Seite aus' );

		self::register_unknown( $tag['remote_id'], self::created( array( 'status' => 'active' ) ) );
		$now = self::event_on( 2, 'Versteckt', $day, null, $web( 'off' ) );
		self::same( array( '', 'published' ), array( Page::url( $now ), $now['status'] ), 'Nachträglich ausgeblendet, Mails laufen weiter' );
		self::same( 409, self::browser( 'begin', array( 'event' => $now['remote_id'] ) )->get_status(), 'Ausgeblendet: keine Anmeldung' );
		$now = self::event_on( 2, 'Versteckt', $day, null, $web( 'list' ) );
		self::same( $tag['post_id'], $now['post_id'], 'Wieder gezeigt: dieselbe Seite' );
		self::ok( '' !== Page::url( $now ), 'Wieder erreichbar' );
		self::same( 'hidden', Event::state( self::event_on( 9, 'Alt', $day, null, array( 'status' => 'draft' ) ) ), 'Entwurf einer älteren App' );

		foreach ( array( 'x', array( 'visibility' => 'x' ), array( 'tags' => 'x' ), array( 'tags' => array( 5 ) ) ) as $bad ) {
			self::same( 422, self::push( self::event_payload( array( 'website' => $bad ) ) )->get_status(), 'Ungültige Angabe zur Website abgelehnt' );
		}
	}

	public static function test_team_names(): void {
		$day  = gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS );
		$team = static fn( array $leaders, array $others = array() ) => array( 'team' => array( 'leaders' => $leaders, 'others' => $others ) );
		$page = Page::html( self::event_on( 1, 'Lager', $day, null, $team( array( 'Anna Muster', 'Ben <b>Beispiel</b>' ), array( 'Cem Test' ) ) ) );
		self::ok( str_contains( $page, '<dt>Leitung</dt><dd>Anna Muster, Ben Beispiel</dd>' ) && str_contains( $page, '<dt>Team</dt><dd>Cem Test</dd>' ), 'Leitung und Team auf der Seite' );
		$page = Page::html( self::event_on( 1, 'Lager', $day, null, $team( array( 'Anna Muster' ) ) ) );
		self::ok( str_contains( $page, '<dd>Anna Muster</dd>' ) && ! str_contains( $page, 'Cem Test' ) && ! str_contains( $page, '<dt>Team</dt>' ), 'Ohne Auswahl nur die Leitung' );
		foreach ( array( $team( array() ), array() ) as $none ) {
			self::ok( ! str_contains( Page::html( self::event_on( 1, 'Lager', $day, null, $none ) ), '<dt>Leitung</dt>' ), 'Keine Namen, auch von einer älteren App' );
		}
		self::ok( ! str_contains( Page::html( self::event_on( 2, 'Altes', '2020-01-01', null, $team( array( 'Anna Muster' ) ) ) ), 'Anna' ), 'Nach der Veranstaltung keine Namen' );
		foreach ( array( 'x', array( 'leaders' => 'x' ), array( 'others' => array( 5 ) ), array( 'leaders' => array( array( 'name' => 'x' ) ) ) ) as $bad ) {
			self::same( 422, self::push( self::event_payload( array( 'team' => $bad ) ) )->get_status(), 'Ungültige Namen abgelehnt' );
		}
		self::ok( in_array( 'event_team', self::push( self::event_payload() )->get_data()['features'], true ), 'Plugin nennt die Funktion' );
	}

	public static function test_map(): void {
		$day   = gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS );
		$place = array( 'location' => 'Jugendhof "Nord"', 'place' => array( 'address' => 'Weg 1, 57368 Ort <b>x</b>', 'lat' => 51.5, 'lon' => 8 ) );
		$e     = self::event_on( 1, 'Lager', $day, null, $place );
		$page  = Page::html( $e );
		self::ok( str_contains( $page, '<span class="lranm-place-address">Weg 1, 57368 Ort x</span>' ) && str_contains( $page, '#map=16/51.5/8' ), 'Adresse und Karte auf der Seite' );
		preg_match( '/data-lranm-places="([^"]*)"/', $page, $m );
		self::same( 'Jugendhof "Nord"', json_decode( html_entity_decode( $m[1] ?? '', ENT_QUOTES ), true )[0]['name'] ?? null, 'Ort für die Karte, sicher im Attribut' );
		self::ok( ! str_contains( $page, 'tile.openstreetmap.org' ) && ! preg_match( '/<(img|iframe|script|link)[^>]+openstreetmap/', $page ), 'Vor dem Klick lädt nichts von OpenStreetMap' );

		$map = Map::shortcode();
		self::ok( str_contains( $map, 'Lager</a>' ) && 1 === substr_count( $map, 'data-lranm-places' ), 'Karte für die Startseite' );
		self::same( '', Map::shortcode( array( 'schlagwort' => 'gibtsnicht' ) ), 'Ohne passende Veranstaltung leer' );

		self::event_on( 1, 'Lager', $day, null, array( 'place' => array( 'address' => 'Weg 1', 'lat' => null, 'lon' => null ) ) );
		self::ok( ! str_contains( Page::html( Db::event( $e['remote_id'] ) ), 'data-lranm-places' ), 'Nur Adresse: keine Karte' );
		self::ok( ! str_contains( Page::html( self::event_on( 1, 'Lager', $day ) ), 'lranm-place' ), 'Ältere App: wie bisher' );
		foreach ( array( 'x', array( 'address' => 5 ), array( 'lat' => 51 ), array( 'lat' => 91, 'lon' => 8 ), array( 'lat' => '51', 'lon' => '8' ) ) as $bad ) {
			self::same( 422, self::push( self::event_payload( array( 'place' => $bad ) ) )->get_status(), 'Ungültiger Ort abgelehnt' );
		}
		self::ok( in_array( 'event_place', self::push( self::event_payload() )->get_data()['features'], true ), 'Plugin nennt die Funktion' );
	}

	public static function test_meetups(): void {
		$in    = static fn( int $n ) => gmdate( 'Y-m-d', strtotime( Event::today() ) + $n * DAY_IN_SECONDS );
		$group = array(
			'id' => 4, 'title' => 'Gruppenstunde <b>Minis</b>', 'description' => "Spiele\n\n<script>x</script>", 'freq' => 'weekly', 'start_date' => '2027-01-07', 'start_time' => '17:00', 'end_time' => '18:30',
			'dates' => array( $in( -7 ), $in( 0 ), $in( 7 ), $in( 21 ), $in( 28 ) ), 'breaks' => array( array( 'from' => $in( 14 ), 'to' => $in( 14 ), 'note' => 'Ferien' ), array( 'from' => $in( 90 ), 'to' => $in( 95 ), 'note' => 'Später' ) ),
			'location' => 'Pfarrheim', 'place' => array( 'address' => 'Weg 1', 'lat' => 51.5, 'lon' => 8 ), 'age_min' => 8, 'age_max' => 12, 'contact' => 'Anna Muster',
		);
		self::same( '', Meetups::shortcode(), 'Ohne Treffs leer' );
		$res = self::push( array( 'meetups' => array( $group, array( 'id' => 5, 'title' => 'Zu Ende', 'dates' => array( $in( -7 ) ) ) + $group ) ) );
		self::same( array( 200, true ), array( $res->get_status(), $res->get_data()['meetups'] ?? null ), 'Treffs angenommen' );
		$html = Meetups::shortcode();
		self::ok( str_contains( $html, 'Gruppenstunde &lt;b&gt;Minis&lt;/b&gt;' ) && ! str_contains( $html, '<script>' ), 'Text sicher ausgegeben' );
		self::ok( str_contains( $html, 'Jeden Donnerstag, 17:00 bis 18:30 Uhr' ) && str_contains( $html, 'Pfarrheim, Weg 1' ) && str_contains( $html, '#map=16/51.5/8' ), 'Rhythmus, Ort und Karte' );
		self::ok( str_contains( $html, '8 bis 12 Jahre · Fragen an Anna Muster' ), 'Alter und Kontakt' );
		self::ok( 3 === substr_count( $html, '<time' ) && ! str_contains( $html, $in( -7 ) ) && str_contains( $html, 'datetime="' . $in( 0 ) ), 'Die nächsten drei Termine ab heute' );
		self::ok( str_contains( $html, '(Ferien)' ) && ! str_contains( $html, 'Später' ), 'Nur die nahe Pause' );
		self::ok( ! str_contains( $html, 'Zu Ende' ), 'Beendete Treffs fallen weg' );
		self::same( 1, substr_count( Meetups::shortcode( array( 'termine' => '1' ) ), '<time' ), 'Zahl der Termine' );
		$text = static fn( string $freq, string $day ) => Meetups::rhythm( array( 'freq' => $freq, 'start_date' => $day ) );
		self::same( array( 'Jeden letzten Dienstag im Monat', 'Jeden 2. Dienstag im Monat', 'Alle zwei Wochen am Montag', 'Am 15. jedes Monats', 'Jedes Jahr am 6. Januar' ),
			array( $text( 'monthly_last', '2027-01-26' ), $text( 'monthly_pos', '2027-01-12' ), $text( 'biweekly', '2027-01-04' ), $text( 'monthly_day', '2027-01-15' ), $text( 'yearly', '2027-01-06' ) ), 'Rhythmus in Worten' );
		foreach ( array( 'x', array( 'x' ), array( array( 'dates' => array( '2027-02-30' ) ) + $group ), array( array( 'start_time' => '25:00' ) + $group ), array( array( 'place' => array( 'lat' => 91, 'lon' => 8 ) ) + $group ), array( array( 'age_min' => '8' ) + $group ), array( array( 'title' => null ) + $group ) ) as $bad ) {
			self::same( 422, self::push( array( 'meetups' => $bad ) )->get_status(), 'Ungültige Treffs abgelehnt' );
		}
		self::same( $html, Meetups::shortcode(), 'Danach steht die alte Liste noch da' );
		self::push( array( 'meetups' => array() ) );
		self::same( '', Meetups::shortcode(), 'Leere Liste entfernt alle' );
	}

	public static function test_31_no_registration(): void {
		$day = gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS );
		$reg = static fn( bool $on ) => array( 'fee' => 12.5, 'registration' => array( 'starts_at' => null, 'paused' => ! $on, 'enabled' => $on, 'confirmation' => 'manual' ) );
		$e   = self::event_on( 1, 'Gottesdienst', $day, null, $reg( false ) );
		self::same( 'none', Event::state( $e ), 'Ohne Anmeldung' );
		$list = EventList::shortcode();
		self::ok( str_contains( $list, 'Gottesdienst</a>' ) && ! str_contains( $list, 'lranm-state' ), 'In der Liste ohne Hinweis zur Anmeldung' );
		$page = Page::html( $e );
		self::ok( str_contains( $page, 'keine Anmeldung über die Website' ) && ! str_contains( $page, 'data-lranm-api' ) && ! str_contains( $page, 'Schon angemeldet' ), 'Seite ohne Formular' );
		self::ok( str_contains( $page, '12,50' ), 'Preis steht bei den Eckdaten' );
		self::ok( ! str_contains( Form::entry( $e['remote_id'] ), 'Das Team bestätigt' ), 'Formular-Shortcode ohne Hinweise zum Ablauf' );
		self::ok( ! str_contains( Form::entry( '' ), 'Gottesdienst' ), 'Nicht in der Auswahl' );
		self::same( 409, self::browser( 'begin', array( 'event' => $e['remote_id'] ) )->get_status(), 'Anmeldung abgelehnt' );
		$e = self::event_on( 1, 'Gottesdienst', $day, null, $reg( true ) );
		self::same( 'open', Event::state( $e ), 'Wieder eingeschaltet' );
		self::browser( 'lookup', self::start_input( $e['remote_id'] ) );
		self::register_unknown( $e['remote_id'], self::created() );
		self::ok( null !== self::only_reg(), 'Anmeldung geht' );
		self::ok( str_contains( Page::html( self::event_on( 1, 'Gottesdienst', $day, null, $reg( false ) ) ), 'Schon angemeldet' ), 'Angemeldete behalten ihre Links' );
		self::same( 422, self::push( self::event_payload( array( 'registration' => array( 'enabled' => 'ja' ) ) ) )->get_status(), 'Kein Wahrheitswert abgelehnt' );
	}

	/* ========================================================== Kurzlinks */

	public static function test_23e_diagnostics_page(): void {
		wp_set_current_user( 1 );
		$e    = self::make_event();
		$html = static function (): string {
			ob_start();
			\LeiterrundeAnmeldung\DiagnosticsPage::page();
			return (string) ob_get_clean();
		};
		self::ok( str_contains( $html(), 'Nichts wartet' ) && str_contains( $html(), 'Noch keine Meldung mit Empfangsbestätigung' ), 'Leere Warteschlange' );
		Db::reg_insert( array( 'reg_id' => 'wp-geheim', 'event_remote_id' => $e, 'child_name' => 'Lea Muster', 'email' => 'lea@example.org', 'status' => 'queued', 'dedupe_hash' => 'x', 'ref' => 'LR-ABC', 'booking_id' => 'b', 'ticket' => '', 'next_run_at' => time() + 600 ) );
		self::push( array( 'registrations_changed' => true, 'ack' => true, 'events' => array( 3, 99 ), 'deleted_registrations' => array() ) );
		$page = $html();
		self::ok( str_contains( $page, 'LR-ABC' ) && str_contains( $page, 'Gemeldete Änderung' ) && str_contains( $page, 'Änderungen bei 2 Veranstaltungen' ) && str_contains( $page, 'kommen an' ), 'Beide Richtungen und letzte Meldung' );
		self::ok( ! preg_match( '/Lea|lea@|wp-geheim/', $page ) && ! str_contains( $page, self::$secret ), 'Ohne Namen, Adresse, Kennung und Secret' );
		for ( $i = 0; $i < 25; $i++ ) {
			self::push( array( 'registrations_changed' => true ) );
		}
		self::same( array( 20, false ), array( count( Notices::summary()['log'] ), Notices::summary()['log'][0]['ack'] ), 'Nur die letzten 20' );
		wp_set_current_user( 0 );
		self::same( '', $html(), 'Nur für Administratoren' );
	}

	public static function test_23f_fixed_addresses(): void {
		$hint = array( 'registrations_changed' => true, 'ack' => true );
		$set  = static function ( string $list ): void {
			update_option( Settings::OPTION, array( 'allowed_ips' => $list ) + Settings::all() );
		};
		self::same( 200, self::push( $hint )->get_status(), 'Ohne Liste keine Einschränkung' );
		self::same( '203.0.113.5', Notices::summary()['source']['accepted']['ip'], 'Adresse gemerkt' );
		$set( "198.51.100.0/24\n2001:db8::/64" );
		$res = self::push( $hint );
		self::same( array( 403, 'address_not_allowed' ), array( $res->get_status(), $res->get_data()['code'] ), 'Fremde Adresse abgewiesen' );
		self::same( '203.0.113.5', Notices::summary()['source']['rejected']['ip'], 'In der Diagnose zu sehen' );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.99';
		self::same( 401, self::push( $hint, array( 'X-LR-Signature' => str_repeat( '0', 64 ) ) )->get_status(), 'Ohne Signatur kein Hinweis auf die Liste' );
		self::same( '203.0.113.5', Notices::summary()['source']['rejected']['ip'], 'und nichts gespeichert' );
		foreach ( array( '198.51.100.7', '2001:db8::5' ) as $ip ) {
			$_SERVER['REMOTE_ADDR'] = $ip;
			self::same( 200, self::push( $hint )->get_status(), 'Erlaubt: ' . $ip );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		self::same( "198.51.100.0/24\n2001:db8::/64", Settings::sanitize( array( 'allowed_ips' => '203.0.113.5, quatsch' ) )['allowed_ips'], 'Ein Tippfehler hebt die Einschränkung nicht auf' );
		self::same( '203.0.113.5', Settings::sanitize( array( 'allowed_ips' => ' 203.0.113.5 ' ) )['allowed_ips'], 'Gespeichert' );
		$set( '' );
		// Weist Nextcloud die Website ab, bleiben Anmeldungen liegen und gehen später raus.
		self::nc( array( 'registration_status' => array( 401, array( 'error' => 'address not allowed' ) ) ) );
		$res = Client::call( array( 'action' => 'registration_status', 'registration' => array() ), true, 1, false );
		self::same( array( true, 'address not allowed' ), array( $res['transient'], $res['error'] ), 'Später erneut versuchen' );
		self::ok( str_contains( Admin::describe_test( $res )[1], 'Adresse dieser Website' ), 'Verbindungstest nennt den Grund' );
	}

	public static function test_31_shortlinks(): void {
		add_filter( 'pre_option_permalink_structure', $pretty = static fn() => '/%postname%/' );
		$day  = static fn( int $n ) => gmdate( 'Y-m-d', time() + $n * DAY_IN_SECONDS );
		$tag  = static fn( string $type, array $tags = array(), string $show = 'list' ) => array( 'event_type' => $type, 'website' => array( 'visibility' => $show, 'tags' => $tags ) );
		$url  = static fn( string $code ) => Shortlink::resolve( $code )['url'] ?? null;
		$old  = self::event_on( 1, 'Alte Aktion', '2020-01-01', null, $tag( 'monatsaktion' ) );
		self::same( Page::list_url(), $url( 'monatsaktion' ), 'Nichts geplant: Liste' );
		$b = self::event_on( 2, 'Übernächste', $day( 60 ), null, $tag( 'monatsaktion' ) );
		self::same( Page::url( $b ), $url( 'monatsaktion' ), 'Folgt der Vorlage ohne Eintrag' );
		$a = self::event_on( 3, 'Nächste', $day( 30 ), null, $tag( 'monatsaktion', array( 'Große Minis' ) ) );
		self::same( Page::url( $a ), $url( 'MonatsAktion' ), 'Die nächste zuerst, Schreibweise egal' );
		self::same( Page::url( $a ), $url( 'grosse-minis' ), 'Folgt dem Schlagwort' );
		$run = self::event_on( 4, 'Läuft', $day( -2 ), $day( 0 ), $tag( 'ferienfreizeit_kids' ) );
		self::same( Page::url( $run ), $url( 'ferienfreizeit' ), 'Laufende zählt, ohne Zielgruppe' );
		self::same( Page::url( $run ), $url( 'ferienfreizeit-kids' ), 'Mit Zielgruppe' );
		$in = self::event_on( 5, 'Intern', $day( 1 ), null, $tag( 'monatsaktion', array( 'leiter' ), 'tag' ) );
		self::same( Page::url( $a ), $url( 'monatsaktion' ), 'Vorlage führt nicht zu versteckten Veranstaltungen' );
		self::same( Page::url( $in ), $url( 'leiter' ), 'Ihr Schlagwort schon' );
		self::event_on( 6, 'Aus', $day( 1 ), null, $tag( 'monatsaktion', array( 'leiter', 'weg' ), 'off' ) );
		self::same( Page::list_url(), $url( 'weg' ), 'Nicht gezeigte nie' );
		Db::event_set_deleted( $in['remote_id'] );
		self::same( Page::list_url(), $url( 'leiter' ), 'Nach dem Löschen: Liste statt Fehler' );
		self::same( null, $url( 'gibtsnicht' ), 'Unbekannt' );
		self::same( null, $url( 'custom' ), 'Leere Vorlage hat keinen Link' );
		self::same( null, $url( '../x' ), 'Ungültiger Name' );

		self::same( '', ShortlinkAdmin::store( 'Insta', 'url', '', 'https://instagram.com/x?a=1&b=2' ), 'Feste Adresse' );
		self::same( 'https://instagram.com/x?a=1&b=2', $url( 'insta' ), 'Führt dorthin' );
		self::ok( '' !== ShortlinkAdmin::store( 'insta', 'url', '', 'https://example.org' ), 'Doppelter Name abgelehnt' );
		self::same( '', ShortlinkAdmin::store( 'insta', 'event', 'Monatsaktion', '', 'insta' ), 'Umgestellt' );
		self::same( Page::url( $a ), $url( 'insta' ), 'Folgt jetzt der Vorlage' );
		self::same( '', ShortlinkAdmin::store( 'monatsaktion', 'url', '', 'https://example.org/' ), 'Automatischen überschreiben' );
		self::same( 'https://example.org/', $url( 'monatsaktion' ), 'Eintrag hat Vorrang' );
		self::ok( '' !== ShortlinkAdmin::store( 'käse', 'url', '', 'https://example.org' ), 'Umlaut im Namen' );
		self::ok( '' !== ShortlinkAdmin::store( 'x', 'event', ' ', '' ), 'Ohne Schlagwort' );
		foreach ( array( '', 'javascript:alert(1)', 'example', home_url( '/link/insta' ), home_url( '/?lranm_link=insta' ) ) as $bad ) {
			self::ok( '' !== ShortlinkAdmin::store( 'x', 'url', '', $bad ), 'Ziel abgelehnt: ' . $bad );
		}
		self::same( Page::url( $a ), Shortlink::target_url( Page::url( $a ) ), 'Eigene Seiten sind erlaubt' );

		// Klicks
		Shortlink::count( 'insta', (int) $a['id'] );
		Shortlink::count( 'insta', (int) $a['id'] );
		Shortlink::count( 'insta', (int) $b['id'] );
		Shortlink::count( 'insta', 0, '2026-01-02' );
		self::same( array( 'total' => 4, 'recent' => 3 ), Shortlink::totals( $day( -29 ) )['insta'], 'Summen' );
		$stats = Shortlink::stats( 'insta' );
		self::same( 3, $stats['days'][ Event::today() ], 'Klicks heute' );
		self::same( 2, $stats['events'][ (int) $a['id'] ], 'Klicks je Veranstaltung' );
		$visit = static fn( string $agent, array $more = array() ) => Shortlink::is_visit( $more + array( 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => $agent ) );
		self::ok( $visit( 'Mozilla/5.0 (Linux; Android 14; CUBOT X70) Chrome/120' ) && $visit( 'Mozilla/5.0 (iPhone) Instagram 300' ), 'Menschen zählen' );
		self::ok( ! $visit( '' ) && ! $visit( 'WhatsApp/2.23' ) && ! $visit( 'Mozilla/5.0 (compatible; Googlebot/2.1)' ) && ! $visit( 'Mozilla/5.0', array( 'REQUEST_METHOD' => 'HEAD' ) ) && ! $visit( 'Mozilla/5.0', array( 'HTTP_SEC_PURPOSE' => 'prefetch;prerender' ) ), 'Vorschau und Suchmaschinen nicht' );
		Shortlink::delete( 'insta' );
		self::ok( null === $url( 'insta' ) && ! Shortlink::stats( 'insta' )['days'], 'Gelöscht samt Statistik' );

		// Automatische Kurzlinks löschen, wiederherstellen, umbenennen
		Shortlink::count( 'grosse-minis', (int) $a['id'] );
		Shortlink::delete( 'grosse-minis' );
		self::ok( null === $url( 'grosse-minis' ) && ! Shortlink::exists( 'grosse-minis' ), 'Automatischer gelöscht' );
		self::event_on( 9, 'Neue', $day( 70 ), null, $tag( 'custom', array( 'Große Minis' ) ) );
		self::same( null, $url( 'grosse-minis' ), 'Bleibt gelöscht, wenn die nächste Veranstaltung kommt' );
		Shortlink::restore( 'grosse-minis' );
		self::ok( Page::url( $a ) === $url( 'grosse-minis' ) && ! Shortlink::stats( 'grosse-minis' )['days'], 'Wiederhergestellt ohne alte Klicks' );
		Shortlink::delete( 'grosse-minis' );
		self::same( '', ShortlinkAdmin::store( 'grosse-minis', 'url', '', 'https://example.org/neu' ), 'Gelöschter Name ist wieder frei' );
		self::same( 'https://example.org/neu', $url( 'grosse-minis' ), 'Neu angelegt' );
		Shortlink::count( 'ferienfreizeit-kids', (int) $run['id'] );
		self::ok( '' !== ShortlinkAdmin::store( 'ferienfreizeit', 'event', 'ferienfreizeit-kids', '', 'ferienfreizeit-kids' ), 'Nicht auf einen automatischen umbenennen' );
		self::same( '', ShortlinkAdmin::store( 'kids', 'event', 'ferienfreizeit-kids', '', 'ferienfreizeit-kids' ), 'Umbenannt' );
		self::ok( Page::url( $run ) === $url( 'kids' ) && null === $url( 'ferienfreizeit-kids' ), 'Neuer Name geht, alter nicht' );
		self::same( 1, array_sum( Shortlink::stats( 'kids' )['days'] ), 'Klicks ziehen um' );

		// Kurzdomain
		self::same( home_url( '/link/abc' ), Shortlink::url( 'abc' ), 'Ohne Kurzdomain' );
		self::same( 'https://link.example.org', Settings::sanitize( array( 'link_domain' => 'Link.example.org/' ) )['link_domain'], 'Domain bereinigt' );
		foreach ( array( 'link.example.org/pfad', 'x y', home_url(), 'https://a"b.de' ) as $bad ) {
			self::same( '', Settings::sanitize( array( 'link_domain' => $bad ) )['link_domain'], 'Domain abgelehnt: ' . $bad );
		}
		self::$opts[ Settings::OPTION ]['link_domain'] = 'https://link.example.org';
		self::same( 'https://link.example.org/abc', Shortlink::url( 'abc' ), 'Mit Kurzdomain' );
		self::same( '', Shortlink::target_url( 'https://link.example.org/abc' ), 'Kurzdomain als Ziel wäre ein Kreis' );
		self::ok( str_contains( Shortlink::htaccess(), 'RewriteRule ^([A-Za-z0-9_-]+)/?$ ' . home_url( '/link/$1' ) . ' [R=302,L]' ), 'Statische Datei' );
		remove_filter( 'pre_option_permalink_structure', $pretty );
	}

	/** Push von einer App ab 0.0.48. */
	private static function consents( array $over = array() ): array {
		return $over + array(
			'version' => str_repeat( 'a', 32 ),
			'terms'   => array( 'label' => 'Ich akzeptiere die [Teilnahmebedingungen].', 'url' => '', 'text' => "Regel <1>\n\nRegel 2" ),
			'privacy' => array( 'label' => 'Ich habe die [Datenschutzhinweise] gelesen.', 'url' => 'https://example.org/datenschutz' ),
			'health'  => array( 'label' => 'Ich willige ein.', 'fields' => array( 'allergies' ) ),
			'photos'  => array( 'label' => 'Fotos von %s?', 'hint' => 'Freiwillig', 'options' => array( array( 'id' => 'public', 'label' => 'Ja' ), array( 'id' => 'internal', 'label' => 'Nur intern' ), array( 'id' => 'no', 'label' => 'Nein' ) ) ),
		);
	}

	public static function test_29_consents(): void {
		$fields = array(
			array( 'key' => 'allergies', 'label' => 'Allergien', 'type' => 'text', 'required' => false ),
			array( 'key' => 'photo_consent', 'label' => 'Fotoerlaubnis', 'type' => 'select', 'required' => true, 'options' => array( 'Ja', 'Nein' ) ),
		);
		$keys = static fn( string $id ) => array_column( Event::reg_fields( Db::event( $id ) ), 'key' );
		$e    = self::make_event( array( 'reg_fields' => $fields, 'presale' => null ) );
		self::same( array( 'allergies', 'photo_consent' ), $keys( $e ), 'Ältere App: Fotofrage bleibt ein Feld' );
		$e = self::make_event( array( 'reg_fields' => $fields, 'presale' => null, 'consents' => self::consents() ) );
		self::same( array( 'allergies' ), $keys( $e ), 'Neue App: nicht doppelt fragen' );

		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'registration' => self::created() ) );
		self::browser( 'lookup', self::start_input( $e ) );
		self::fill( array( 'fields' => array() ) );
		$html = self::add_child( 'Tom', array( 'fields' => array( 'allergies' => 'Nüsse' ) ) )->get_data()['html'];
		foreach ( array( 'Fotos von Emma?', 'Fotos von Tom?', 'name="photos_1"', 'Regel &lt;1&gt;', '<a href="https://example.org/datenschutz" target="_blank" rel="noopener">Datenschutzhinweise</a>', 'name="agree_health"', '<a href="#lranm-terms" data-lranm-dialog="lranm-terms" aria-haspopup="dialog">Teilnahmebedingungen</a>', 'id="lranm-terms"' ) as $part ) {
			self::ok( str_contains( $html, $part ), 'Übersicht zeigt: ' . $part );
		}
		self::ok( ! str_contains( $html, 'checked' ), 'Nichts ist vorausgewählt' );
		self::ok( ! str_contains( $html, '[' ), 'Keine Klammern im Text' );

		self::age_flow();
		$version = array( 'consent_version' => str_repeat( 'a', 32 ) );
		$r       = self::browser( 'register', $version );
		self::same( 422, $r->get_status(), 'Ohne Antworten geht es nicht weiter' );
		self::same( array( 'photos_1', 'photos_0', 'agree_terms', 'agree_health', 'agree_privacy' ), array_keys( (array) $r->get_data()['errors'] ), 'Alle fehlenden Antworten' );
		$all = $version + array( 'photos_0' => 'public', 'photos_1' => 'no', 'agree_terms' => '1', 'agree_privacy' => '1', 'agree_health' => '1' );
		self::same( array( 'photos_0' ), array_keys( (array) self::browser( 'register', array( 'photos_0' => 'egal' ) + $all )->get_data()['errors'] ), 'Unbekannte Antwort' );
		self::same( 0, count( self::calls( 'registration' ) ), 'Bis dahin nichts gesendet' );

		// Das Team ändert den Text, während jemand die Seite offen hat.
		self::make_event( array( 'reg_fields' => $fields, 'presale' => null, 'consents' => self::consents( array( 'version' => str_repeat( 'b', 32 ) ) ) ) );
		$r = self::browser( 'register', $all )->get_data();
		self::same( 'summary', $r['step'], 'Neuer Text: Übersicht noch einmal' );
		self::ok( str_contains( $r['html'], 'haben sich gerade geändert' ) && str_contains( $r['html'], str_repeat( 'b', 32 ) ), 'Hinweis und neue Fassung' );
		self::age_flow();
		self::same( 'done', self::browser( 'register', array( 'consent_version' => str_repeat( 'b', 32 ) ) + $all )->get_data()['step'], 'Mit allen Antworten abgeschickt' );
		$c = array_map( static fn( $h ) => $h['body']['registration']['consents'], self::calls( 'registration' ) );
		self::ok( abs( time() - $c[0]['at'] ) < 5, 'Zeitpunkt' );
		unset( $c[0]['at'], $c[1]['at'] );
		$same = array( 'version' => str_repeat( 'b', 32 ), 'terms' => true, 'privacy' => true );
		self::same( array( 'photos' => 'public' ) + $same + array( 'privacy_url' => 'https://example.org/datenschutz' ), $c[0], 'Emma: Fotos ja, keine Gesundheitsangaben' );
		self::same( array( 'photos' => 'no', 'version' => str_repeat( 'b', 32 ), 'terms' => true, 'health' => true, 'privacy' => true, 'privacy_url' => 'https://example.org/datenschutz' ), $c[1], 'Tom: Fotos nein, Einwilligung zur Gesundheit' );
	}

	public static function test_29b_consents_optional_and_invalid(): void {
		$c = self::consents( array( 'terms' => null, 'privacy' => array( 'label' => 'Ich habe die [Datenschutzhinweise] gelesen.', 'url' => '' ) ) );
		$p = array( array( 'data' => array( 'allergies' => '' ) ) );
		add_filter( 'privacy_policy_url', '__return_empty_string', 99 );
		self::same( array(), array_keys( LeiterrundeAnmeldung\Consents::boxes( LeiterrundeAnmeldung\Consents::parse( $c ), $p ) ), 'Ältere App ohne Datenschutzseite: kein Häkchen' );
		$new = LeiterrundeAnmeldung\Consents::parse( self::consents( array( 'terms' => null, 'privacy' => array( 'label' => 'Ich stimme zu, dass ihr unsere Angaben speichert. Mehr dazu steht in den [Datenschutzhinweisen].', 'url' => '' ) ) ) );
		self::same( array( 'privacy' => array( 'label' => 'Ich stimme zu, dass ihr unsere Angaben speichert.', 'url' => '', 'text' => '' ) ), LeiterrundeAnmeldung\Consents::boxes( $new, $p ), 'Ohne Datenschutzseite: Zustimmung ohne Verweis' );
		list( $answers, $errors ) = LeiterrundeAnmeldung\Consents::check( $new, $p, array( 'photos_0' => 'internal' ) );
		self::same( array( 'agree_privacy' ), array_keys( $errors ), 'Zustimmung ist auch ohne Seite Pflicht' );
		list( $answers, $errors ) = LeiterrundeAnmeldung\Consents::check( $new, $p, array( 'photos_0' => 'internal', 'agree_privacy' => '1' ) );
		self::ok( ! $errors && true === $answers[0]['privacy'] && ! isset( $answers[0]['privacy_url'] ), 'Zustimmung ohne Adresse' );
		remove_filter( 'privacy_policy_url', '__return_empty_string', 99 );
		add_filter( 'privacy_policy_url', $url = static fn() => 'https://example.org/wp' );
		self::same( 'https://example.org/wp', LeiterrundeAnmeldung\Consents::boxes( LeiterrundeAnmeldung\Consents::parse( $c ), $p )['privacy']['url'], 'Datenschutzseite von WordPress' );
		remove_filter( 'privacy_policy_url', $url );
		foreach ( array( 'x', array( 'version' => '1' ) + $c, array( 'photos' => array() ) + $c, array( 'privacy' => array( 'label' => 'x', 'url' => 'javascript:alert(1)' ) ) + $c, array( 'health' => array( 'label' => 'x', 'fields' => array( '<b>' ) ) ) + $c ) as $n => $bad ) {
			self::same( 422, self::push( self::event_payload( array( 'consents' => $bad ) ) )->get_status(), 'Ungültig ' . $n );
		}
	}

	public static function test_29c_documents_in_first_mail(): void {
		$text  = "## Fotos (1)\n\nRegel „eins“ für alle.\n- Punkt\n\n" . str_repeat( "Ein längerer Absatz mit Umlauten: äöüß. ", 400 );
		$over  = array( 'terms' => array( 'label' => 'Ich akzeptiere die [Teilnahmebedingungen].', 'text' => $text ) );
		$files = array();
		$read  = static function ( $pre, $atts ) use ( &$files ) {
			$files[] = array_map( 'file_get_contents', $atts['attachments'] );
			return $pre;
		};
		add_filter( 'pre_wp_mail', $read, 100, 2 );
		add_filter( 'pre_option_' . Mailer::FOOTER, '__return_empty_string' ); // Eigener Text der Website.
		foreach ( array( 'pending' => 'eingegangen', 'waitlist' => 'Warteliste', 'confirmed' => 'bestätigt', 'own' => 'EIGEN' ) as $case => $subject ) {
			self::reset();
			$files = array();
			$e     = self::make_event( array( 'reg_fields' => array(), 'presale' => null, 'consents' => self::consents( $over ) ) + ( 'own' === $case ? array( 'confirmation_mail' => array( 'subject' => 'EIGEN', 'body' => 'Hallo {kind}' ) ) : array() ) );
			$new   = 'pending' === $case ? array() : ( 'waitlist' === $case ? array( 'waitlisted' => true ) : array( 'status' => 'active', 'payment_ref' => 'REF-1' ) );
			self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'registration' => self::created( $new ), 'registration_status' => self::status( 'active' ) ) );
			self::browser( 'lookup', self::start_input( $e ) );
			self::fill();
			self::age_flow();
			$r = self::browser( 'register', array( 'consent_version' => str_repeat( 'a', 32 ), 'photos_0' => 'internal', 'agree_terms' => '1', 'agree_privacy' => '1' ) );
			self::same( 'done', $r->get_data()['step'], $case . ': angemeldet' );
			$m = self::sent( $subject )[0] ?? array( 'message' => '', 'attachments' => array() );
			self::ok( str_contains( $m['message'], 'findet ihr im Anhang' ) && str_contains( $m['message'], 'Datenschutzhinweise: https://example.org/datenschutz' ) && ! str_contains( $m['message'], '{' ), $case . ': Hinweis und Link' );
			self::ok( str_contains( $m['message'], 'nur für die angeschriebene Familie bestimmt' ) && ! str_contains( $m['message'], 'intern' ), $case . ': Vertraulich, ohne Auswahl' );
			self::same( array( 'Teilnahmebedingungen.pdf' ), array_keys( $m['attachments'] ), $case . ': ein Anhang' );
			self::ok( str_starts_with( $files[0]['Teilnahmebedingungen.pdf'] ?? '', '%PDF-1.4' ), $case . ': PDF' );
			self::ok( ! array_filter( $m['attachments'], 'file_exists' ), $case . ': temporäre Datei gelöscht' );
			self::same( null, self::only_reg()['documents'], $case . ': Text danach nicht mehr gespeichert' );
			if ( 'pending' === $case ) {
				Db::reg_update( self::only_reg()['reg_id'], array( 'status' => 'active', 'mail_next_at' => 0 ) );
				Mailer::dispatch( self::only_reg()['reg_id'] );
				$m = self::sent( 'bestätigt' )[0];
				self::ok( array() === $m['attachments'] && ! str_contains( $m['message'], 'Anhang' ), 'Zweite Mail ohne Anhang' );
			}
		}
		remove_filter( 'pre_wp_mail', $read, 100 );
		remove_filter( 'pre_option_' . Mailer::FOOTER, '__return_empty_string' );
		self::same( null, LeiterrundeAnmeldung\Pdf::make( 'x', 'Zeichen: 漢' ), 'Fremde Zeichen: kein PDF, sondern Text' );
	}

	public static function test_29d_mail_footer(): void {
		$text = array( 'terms_page' => array( 'text' => '', 'changed_at' => 1 ) );
		$old  = array( get_option( 'lranm_terms' ), get_option( Mailer::FOOTER ) );
		self::same( true, self::push( $text + array( 'mail_footer' => "Eigener\nHinweis" ) )->get_data()['mail_footer'], 'Angenommen' );
		Mailer::notice( 'a@example.org', 'Familie', 'Text', true );
		Mailer::notice( 'a@example.org', 'Team', 'Text', false );
		self::ok( str_ends_with( self::sent( 'Familie' )[0]['message'], "--\nEigener\nHinweis\n" ), 'Eigener Text für Familien' );
		self::ok( ! str_contains( self::sent( 'Team' )[0]['message'], 'Hinweis' ), 'Nicht ans Team' );
		self::same( 422, self::push( $text + array( 'mail_footer' => array() ) )->get_status(), 'Ungültig' );
		self::push( $text + array( 'mail_footer' => '' ) );
		Mailer::notice( 'a@example.org', 'Leer', 'Text', true );
		self::ok( str_contains( self::sent( 'Leer' )[0]['message'], 'angeschriebene Familie' ), 'Leer: vorgeschlagener Text' );
		foreach ( array( 'lranm_terms', Mailer::FOOTER ) as $i => $o ) {
			false === $old[ $i ] ? delete_option( $o ) : update_option( $o, $old[ $i ], false );
		}
	}

	public static function test_29e_privacy_text(): void {
		$old = get_option( 'lranm_privacy' );
		$url = LeiterrundeAnmeldung\Terms::url( 'privacy' ); // Seite der echten Website.
		$c   = self::consents( array( 'privacy_text' => "## Wer?\nWir: a@example.org, https://example.org/x?a=1&b=2", 'privacy' => array( 'label' => 'Mehr in den [Datenschutzhinweisen].', 'url' => '' ) ) );
		$e   = self::make_event( array( 'reg_fields' => array(), 'presale' => null, 'consents' => $c ) );
		self::nc( array( 'family_lookup' => array( 200, array( 'ok' => true, 'found' => false ) ), 'registration' => self::created() ) );
		self::browser( 'lookup', self::start_input( $e ) );
		$html = self::fill()->get_data()['html'];
		foreach ( array( '<a href="#lranm-privacy" data-lranm-dialog="lranm-privacy" aria-haspopup="dialog">Datenschutzhinweisen</a>', 'id="lranm-privacy" data-lranm-title="Datenschutzerklärung"', 'id="lranm-terms" data-lranm-title="Teilnahmebedingungen"', '<h5>Wer?</h5>', 'href="mailto:a@example.org"', 'target="_blank" href="https://example.org/x?a=1&#038;b=2"' ) as $part ) {
			self::ok( str_contains( $html, $part ), 'Übersicht zeigt: ' . $part );
		}
		$p = LeiterrundeAnmeldung\Consents::parse( $c );
		list( $answers ) = LeiterrundeAnmeldung\Consents::check( $p, array( array( 'data' => array() ) ), array( 'photos_0' => 'internal', 'agree_terms' => '1', 'agree_privacy' => '1' ) );
		self::ok( true === $answers[0]['privacy'] && ! isset( $answers[0]['privacy_url'] ), 'Text statt Adresse' );

		$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'DS', 'post_content' => '[leiterrunde_datenschutz]' ) );
		$push = array( 'terms_page' => array( 'text' => '', 'changed_at' => 0 ), 'privacy_page' => array( 'text' => "## Wer?\nWir", 'changed_at' => 1798000000 ) );
		$real = get_option( 'lranm_terms' );
		$link = $url ?: get_permalink( $page );
		self::same( $link, self::push( $push )->get_data()['privacy_url'], 'Nextcloud erfährt die Seite' );
		self::ok( str_contains( do_shortcode( '[leiterrunde_datenschutz]' ), '<h2>Wer?</h2><p>Wir</p><p><small>Stand: ' ), 'Seite zeigt den Text' );
		self::same( $link, LeiterrundeAnmeldung\Consents::documents( $p )['privacy_url'], 'E-Mail verlinkt die Seite' );
		self::same( 422, self::push( array( 'privacy_page' => 'x' ) + $push )->get_status(), 'Ungültig' );
		wp_delete_post( $page, true );
		$old ? update_option( 'lranm_privacy', $old, false ) : delete_option( 'lranm_privacy' );
		$real ? update_option( 'lranm_terms', $real, false ) : delete_option( 'lranm_terms' );
	}

	public static function test_30_terms_page(): void {
		$real = get_option( 'lranm_terms' );
		$site = LeiterrundeAnmeldung\Terms::url(); // Hat die Website schon so eine Seite, bleibt sie die erste.
		$push = static fn( $t ) => self::push( array( 'terms_page' => $t ) );
		foreach ( array( 'x', array( 'text' => 1, 'changed_at' => 1 ), array( 'text' => 'x' ) ) as $n => $bad ) {
			self::same( 422, $push( $bad )->get_status(), 'Ungültig ' . $n );
		}
		$text = "Vorwort <script>\nZeile 2\n\n## I) Anmeldung\n- eins\n- zwei\nEnde";
		$r    = $push( array( 'text' => $text, 'changed_at' => 1798000000 ) );
		self::same( array( 'ok' => true, 'terms_url' => $site, 'mail_footer' => true ), $r->get_data(), 'Noch keine Seite' );
		$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'TB', 'post_content' => '[leiterrunde_teilnahmebedingungen]' ) );
		self::same( $site, LeiterrundeAnmeldung\Terms::url(), 'Entwurf zählt nicht' );
		wp_update_post( array( 'ID' => $page, 'post_status' => 'publish' ) );
		self::same( $site ?: get_permalink( $page ), $push( array( 'text' => $text, 'changed_at' => 1798000000 ) )->get_data()['terms_url'], 'Seite mit Shortcode' );
		$html = do_shortcode( '[leiterrunde_teilnahmebedingungen]' );
		self::ok( str_contains( $html, '<p>Vorwort &lt;script&gt;<br>Zeile 2</p><h2>I) Anmeldung</h2><ul><li>eins</li><li>zwei</li></ul><p>Ende</p>' ), 'Text als HTML' );
		self::ok( str_contains( $html, 'Stand: ' ), 'Datum' );
		wp_update_post( array( 'ID' => $page, 'post_content' => '<!-- wp:leiterrunde-anmeldung/teilnahmebedingungen /-->' ) );
		self::same( $site ?: get_permalink( $page ), LeiterrundeAnmeldung\Terms::url(), 'Seite mit Block' );
		$push( array( 'text' => '', 'changed_at' => 0 ) );
		self::same( '', do_shortcode( '[leiterrunde_teilnahmebedingungen]' ), 'Ohne Text nichts für Besucher' );
		wp_delete_post( $page, true );
		$real ? update_option( 'lranm_terms', $real, false ) : delete_option( 'lranm_terms' );
	}

	public static function test_21_age(): void {
		$push = array( 'id' => 77, 'title' => 'Zeltlager', 'start_date' => '2027-07-24', 'reg_fields' => array() );
		$row  = static fn( $age ) => Event::from_push( null === $age ? $push : $push + array( 'age' => $age ) );
		self::same( '', Event::age_label( $row( null ) ), 'Ältere App ohne Alter' );
		self::same( '', Event::age_label( $row( array( 'min' => null, 'max' => null ) ) ), 'Alter egal' );
		self::same( 'ab 6 Jahren', Event::age_label( $row( array( 'min' => 6, 'max' => null ) ) ), 'Nur Mindestalter' );
		self::same( 'bis 12 Jahre', Event::age_label( $row( array( 'min' => null, 'max' => 12 ) ) ), 'Nur Höchstalter' );
		$e = $row( array( 'min' => 6, 'max' => 12 ) );
		self::same( '6 bis 12 Jahre', Event::age_label( $e ), 'Bereich' );
		foreach ( array( array( '2021-07-25', 5 ), array( '2021-07-24', null ), array( '2014-07-25', null ), array( '2014-07-24', 13 ), array( '', null ), array( '2028-01-01', null ) ) as $c ) {
			self::same( $c[1], Event::age_mismatch( $e, $c[0] ), 'Alter am ersten Tag: ' . $c[0] );
		}
		self::same( null, Event::age_mismatch( $row( null ), '2020-01-01' ), 'Ohne Bereich kein Hinweis' );
		foreach ( array( 'x', array( 'min' => '6' ), array( 'min' => -1 ), array( 'max' => 121 ) ) as $bad ) {
			$error = '';
			try {
				$row( $bad );
			} catch ( InvalidArgumentException $x ) {
				$error = $x->getMessage();
			}
			self::same( 'age', $error, 'Ungültiges Alter abgelehnt' );
		}
	}
}

Lranm_Tests::run();
