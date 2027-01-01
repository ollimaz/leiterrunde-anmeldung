<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Verwaltung: Veranstaltungen, lokaler Status, Einstellungen. */
final class Admin {

	const CAP = 'manage_options';

	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'settings' ) );
		add_action( 'admin_post_lranm_toggle', array( __CLASS__, 'toggle' ) );
		add_action( 'admin_post_lranm_flyer', array( __CLASS__, 'flyer' ) );
		add_action( 'admin_post_lranm_test', array( __CLASS__, 'test' ) );
		add_action( 'admin_post_lranm_work', array( DiagnosticsPage::class, 'work' ) );
	}

	public static function menu(): void {
		add_menu_page( __( 'Anmeldungen', 'leiterrunde-anmeldung' ), __( 'Anmeldungen', 'leiterrunde-anmeldung' ), self::CAP, 'lranm', array( __CLASS__, 'overview' ), 'dashicons-clipboard', 56 );
		add_submenu_page( 'lranm', __( 'Übersicht', 'leiterrunde-anmeldung' ), __( 'Übersicht', 'leiterrunde-anmeldung' ), self::CAP, 'lranm', array( __CLASS__, 'overview' ) );
		add_submenu_page( 'lranm', __( 'Kurzlinks', 'leiterrunde-anmeldung' ), __( 'Kurzlinks', 'leiterrunde-anmeldung' ), self::CAP, ShortlinkAdmin::PAGE, array( ShortlinkAdmin::class, 'page' ) );
		add_submenu_page( 'lranm', __( 'Diagnose', 'leiterrunde-anmeldung' ), __( 'Diagnose', 'leiterrunde-anmeldung' ), self::CAP, DiagnosticsPage::PAGE, array( DiagnosticsPage::class, 'page' ) );
		add_submenu_page( 'lranm', __( 'Einstellungen', 'leiterrunde-anmeldung' ), __( 'Einstellungen', 'leiterrunde-anmeldung' ), self::CAP, 'lranm-settings', array( __CLASS__, 'settings_page' ) );
	}

	/* --------------------------------------------------------- Einstellungen */

	public static function settings(): void {
		register_setting( 'lranm', Settings::OPTION, array( 'type' => 'array', 'sanitize_callback' => array( Settings::class, 'sanitize' ), 'show_in_rest' => false ) );
		$sections = array(
			'sync'    => array(
				__( 'Verbindung zu Nextcloud', 'leiterrunde-anmeldung' ),
				array(
					'sync_url'   => array( __( 'Sync-Adresse', 'leiterrunde-anmeldung' ), 'url', __( 'Zum Beispiel https://cloud.example.org/index.php/apps/leiterrunde/api/sync', 'leiterrunde-anmeldung' ) ),
					'secret'     => array( __( 'Shared Secret', 'leiterrunde-anmeldung' ), 'secret', __( 'Dasselbe Secret wie in der Nextcloud-App. Besser in wp-config.php als LR_SHARED_SECRET hinterlegen.', 'leiterrunde-anmeldung' ) ),
				),
			),
			'mail'    => array(
				__( 'E-Mails', 'leiterrunde-anmeldung' ),
				array(
					'sender_name'   => array( __( 'Absendername', 'leiterrunde-anmeldung' ), 'text', __( 'Für die E-Mails der Website. Nextcloud hat für Nachrichten des Teams einen eigenen unter „Einstellungen → Absender“, am besten gleich. Leer: Name der Website.', 'leiterrunde-anmeldung' ) ),
					'sender_email'  => array( __( 'Absenderadresse', 'leiterrunde-anmeldung' ), 'email', __( 'Muss zur Domain der Website passen, sonst landen Mails im Spam. Leer: Standard von WordPress.', 'leiterrunde-anmeldung' ) ),
					'contact_email' => array( __( 'Kontakt für Familien', 'leiterrunde-anmeldung' ), 'email', __( 'Wird im Formular und in E-Mails gezeigt, Antworten gehen hierhin. Leer: Absenderadresse.', 'leiterrunde-anmeldung' ) ),
					'ops_email'     => array( __( 'Störungsmeldungen an', 'leiterrunde-anmeldung' ), 'email', __( 'Leer: Administrator-Adresse der Website.', 'leiterrunde-anmeldung' ) ),
				),
			),
			'sent'    => array(
				__( 'Welche E-Mails Familien bekommen', 'leiterrunde-anmeldung' ),
				array(
					'mail_cancelled' => array( __( 'Storno', 'leiterrunde-anmeldung' ), 'checkbox', __( 'Familie informieren, wenn eine Anmeldung in Nextcloud storniert oder abgelehnt wird.', 'leiterrunde-anmeldung' ) ),
					'mail_paid'      => array( __( 'Zahlung', 'leiterrunde-anmeldung' ), 'checkbox', __( 'Familie informieren, wenn eine Anmeldung in Nextcloud als bezahlt markiert wird.', 'leiterrunde-anmeldung' ) ),
					'mail_changed'   => array( __( 'Änderungen', 'leiterrunde-anmeldung' ), 'checkbox', __( 'Familie informieren, wenn sich Zeitraum, Ort, Ticket oder Beitrag ändern. Die Mail geht 10 bis 45 Minuten später raus, damit ihr Tippfehler noch korrigieren könnt.', 'leiterrunde-anmeldung' ) ),
					'mail_check_days' => array( __( 'Daten prüfen (Tage vorher)', 'leiterrunde-anmeldung' ), 'number', __( 'So viele Tage vor dem Start bitten wir bestätigte Familien, ihre Daten auf der Familienseite zu prüfen. 0 schaltet die E-Mail ab.', 'leiterrunde-anmeldung' ) ),
				),
				__( 'Bestätigung, Warteliste und Ablehnung einer Mitgliedschaft gehen immer raus. Den Text der Bestätigung und den Hinweis am Ende aller E-Mails ändert ihr in Nextcloud.', 'leiterrunde-anmeldung' ),
			),
			'bank'    => array(
				__( 'Bankverbindung für Zahlungshinweise', 'leiterrunde-anmeldung' ),
				array(
					'bank_holder' => array( __( 'Empfänger', 'leiterrunde-anmeldung' ), 'text', '' ),
					'bank_iban'   => array( __( 'IBAN', 'leiterrunde-anmeldung' ), 'text', '' ),
					'bank_bic'    => array( __( 'BIC', 'leiterrunde-anmeldung' ), 'text', '' ),
					'bank_name'   => array( __( 'Bank', 'leiterrunde-anmeldung' ), 'text', '' ),
				),
			),
			'withdraw' => array(
				__( 'Widerruf', 'leiterrunde-anmeldung' ),
				array(
					'withdraw_label'   => array( __( 'Beschriftung des Links', 'leiterrunde-anmeldung' ), 'text', __( 'Steht bei jeder Veranstaltung, auf der Familienseite und in E-Mails. Das Gesetz (§ 356a BGB) nennt „Vertrag widerrufen“. Leer: Link und Seite sind aus.', 'leiterrunde-anmeldung' ) ),
					'withdraw_confirm' => array( __( 'Beschriftung des Knopfs', 'leiterrunde-anmeldung' ), 'text', __( 'Schickt den Widerruf ab. Das Gesetz nennt „Widerruf bestätigen“.', 'leiterrunde-anmeldung' ) ),
				),
			),
			'privacy' => array(
				__( 'Datenschutz', 'leiterrunde-anmeldung' ),
				array(
					'retention_days'  => array( __( 'Aufbewahrung (Tage)', 'leiterrunde-anmeldung' ), 'number', __( 'So lange nach Veranstaltungsende bleiben Name, E-Mail und Status in WordPress. Danach werden sie gelöscht.', 'leiterrunde-anmeldung' ) ),
				),
			),
			'links'   => array(
				__( 'Kurzlinks', 'leiterrunde-anmeldung' ),
				array(
					'link_domain' => array( __( 'Kurzdomain', 'leiterrunde-anmeldung' ), 'text', __( 'Zum Beispiel link.example.org. Die Datei dafür steht danach unter „Kurzlinks“. Leer: Kurzlinks laufen direkt über diese Website unter /link/.', 'leiterrunde-anmeldung' ) ),
				),
			),
			'extra'   => array(
				__( 'Nur bei Bedarf', 'leiterrunde-anmeldung' ),
				array(
					'allowed_ips' => array( __( 'Nur diese Adressen', 'leiterrunde-anmeldung' ), 'textarea', __( 'Zusätzlicher Schutz: Meldungen aus Nextcloud nur von diesen IP-Adressen annehmen, eine Adresse oder ein Netz pro Zeile, IPv4 und IPv6. Die zuletzt gesehene Adresse steht unter „Diagnose“. Leer: keine Einschränkung, es zählt die Signatur.', 'leiterrunde-anmeldung' ) ),
					'trusted_proxies' => array( __( 'Vertrauenswürdige Proxys', 'leiterrunde-anmeldung' ), 'textarea', __( 'Nur ausfüllen, wenn die Website hinter einem Reverse Proxy läuft. Eine IP oder ein Netz pro Zeile, zum Beispiel 10.0.0.0/8.', 'leiterrunde-anmeldung' ) ),
					'allow_http' => array( __( 'Lokale Entwicklung', 'leiterrunde-anmeldung' ), 'checkbox', __( 'HTTP zu lokalen Adressen erlauben. Nie auf der echten Website aktivieren.', 'leiterrunde-anmeldung' ) ),
				),
				__( 'Im Normalfall bleibt hier alles leer.', 'leiterrunde-anmeldung' ),
			),
		);
		if ( ! Settings::get( 'allow_http' ) && ! Settings::is_local_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			unset( $sections['extra'][1]['allow_http'] ); // Auf der echten Website nie nötig.
		}
		$sections['bank'][2] = self::bank_hint();
		foreach ( $sections as $sid => $section ) {
			$text = $section[2] ?? '';
			add_settings_section(
				'lranm_' . $sid,
				$section[0],
				static function () use ( $text ): void {
					echo '' === $text ? '' : '<p>' . esc_html( $text ) . '</p>';
				},
				'lranm-settings'
			);
			foreach ( $section[1] as $key => $f ) {
				add_settings_field( 'lranm_' . $key, $f[0], array( __CLASS__, 'field' ), 'lranm-settings', 'lranm_' . $sid, array( 'key' => $key, 'type' => $f[1], 'help' => $f[2], 'label_for' => 'lranm-' . $key ) );
			}
		}
	}

	/** Das Konto hier ist nur der Ersatz. Wie viele Veranstaltungen brauchen es gerade? */
	private static function bank_hint(): string {
		if ( 'lranm-settings' !== ( $_GET['page'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return '';
		}
		$own  = 0;
		$left = 0;
		foreach ( Db::events() as $e ) {
			if ( 'deleted' !== $e['status'] && ! Event::is_over( $e ) ) {
				Event::options( $e )['bank'] ? ++$own : ++$left;
			}
		}
		/* translators: 1: Anzahl ohne eigenes Konto, 2: Anzahl aller laufenden und kommenden Veranstaltungen */
		return sprintf( __( 'Nur für Veranstaltungen, für die in Nextcloud kein Konto ausgewählt ist. Das sind zurzeit %1$d von %2$d laufenden und kommenden.', 'leiterrunde-anmeldung' ), $left, $own + $left );
	}

	public static function field( array $a ): void {
		$key   = $a['key'];
		$id    = 'lranm-' . $key;
		$name  = Settings::OPTION . '[' . $key . ']';
		$value = Settings::get( $key );
		$const = array( 'sync_url' => 'LR_NC_SYNC_URL', 'secret' => 'LR_SHARED_SECRET' )[ $key ] ?? null;
		if ( $const && defined( $const ) ) {
			/* translators: %s: Name der Konstante */
			echo '<p>' . esc_html( sprintf( __( 'In wp-config.php über %s festgelegt.', 'leiterrunde-anmeldung' ), $const ) ) . '</p>';
			return;
		}
		switch ( $a['type'] ) {
			case 'secret':
				// Den gespeicherten Wert nie ausgeben.
				printf( '<input type="password" class="regular-text" id="%s" name="%s" value="" autocomplete="new-password" placeholder="%s">', esc_attr( $id ), esc_attr( $name ), esc_attr( '' !== $value ? __( 'gespeichert, leer lassen zum Behalten', 'leiterrunde-anmeldung' ) : '' ) );
				if ( '' !== $value ) {
					printf( ' <label><input type="checkbox" name="%s[secret_clear]" value="1"> %s</label>', esc_attr( Settings::OPTION ), esc_html__( 'Secret löschen', 'leiterrunde-anmeldung' ) );
				}
				break;
			case 'checkbox':
				printf( '<input type="checkbox" id="%s" name="%s" value="1"%s>', esc_attr( $id ), esc_attr( $name ), checked( (bool) $value, true, false ) );
				break;
			case 'textarea':
				printf( '<textarea rows="3" class="regular-text code" id="%s" name="%s">%s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( $value ) );
				break;
			default:
				printf( '<input type="%s" class="%s" id="%s" name="%s" value="%s">', esc_attr( $a['type'] ), 'number' === $a['type'] ? 'small-text' : 'regular-text', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
		}
		if ( '' !== $a['help'] ) {
			echo '<p class="description">' . esc_html( $a['help'] ) . '</p>';
		}
	}

	public static function settings_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Einstellungen: Anmeldung', 'leiterrunde-anmeldung' ) . '</h1>';
		settings_errors();
		self::test_result();
		echo '<form method="post" action="options.php">';
		settings_fields( 'lranm' );
		do_settings_sections( 'lranm-settings' );
		submit_button();
		echo '</form><h2>' . esc_html__( 'Verbindung testen', 'leiterrunde-anmeldung' ) . '</h2><p>'
			. esc_html__( 'Fragt Nextcloud nach einer erfundenen Anmeldung. Es werden keine Daten angelegt und keine E-Mails verschickt.', 'leiterrunde-anmeldung' ) . '</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="lranm_test">';
		wp_nonce_field( 'lranm_test' );
		submit_button( __( 'Verbindung testen', 'leiterrunde-anmeldung' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	public static function test_result(): void {
		$test = get_transient( 'lranm_test_' . get_current_user_id() );
		if ( is_array( $test ) ) {
			delete_transient( 'lranm_test_' . get_current_user_id() );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $test[0] ), esc_html( $test[1] ) );
		}
	}

	/** Verbindungsergebnis in Klartext übersetzen. */
	public static function describe_test( array $res ): array {
		if ( 'not_configured' === $res['error'] ) {
			return array( 'error', __( 'Sync-Adresse oder Secret fehlt.', 'leiterrunde-anmeldung' ) );
		}
		if ( 'address not allowed' === $res['error'] ) {
			return array( 'error', __( 'Nextcloud nimmt von der Adresse dieser Website nichts an. Bitte die erlaubten Adressen in der Website-Diagnose von Nextcloud prüfen.', 'leiterrunde-anmeldung' ) );
		}
		if ( 401 === $res['code'] ) {
			return array( 'error', __( 'Nextcloud lehnt die Signatur ab. Bitte das Secret und die Uhrzeit beider Server prüfen.', 'leiterrunde-anmeldung' ) );
		}
		if ( 'unknown action' === $res['error'] ) {
			return array( 'warning', __( 'Verbindung und Secret stimmen, aber diese Nextcloud-App kennt die Statusabfrage noch nicht. Bitte leiterrunde_veranstaltungen aktualisieren, sonst bleiben Anmeldungen vorgemerkt.', 'leiterrunde-anmeldung' ) );
		}
		if ( $res['ok'] || in_array( $res['error'], array( 'unknown event', 'unknown registration' ), true ) ) {
			return array( 'success', __( 'Verbindung und Secret stimmen.', 'leiterrunde-anmeldung' ) );
		}
		/* translators: 1: HTTP-Code, 2: Fehlerkennung */
		return array( 'error', sprintf( __( 'Keine gültige Antwort von Nextcloud (HTTP %1$d, %2$s). Bitte die Adresse prüfen.', 'leiterrunde-anmeldung' ), $res['code'], $res['error'] ) );
	}

	public static function test(): void {
		self::guard( 'lranm_test' );
		$res = Client::call( Registrar::status_payload( array( 'reg_id' => 'wp-verbindungstest', 'event_remote_id' => 'verbindungstest' ) ), false, 1, false );
		set_transient( 'lranm_test_' . get_current_user_id(), self::describe_test( $res ), MINUTE_IN_SECONDS );
		$from = str_contains( (string) wp_get_referer(), 'page=' . DiagnosticsPage::PAGE ) ? DiagnosticsPage::PAGE : 'lranm-settings';
		wp_safe_redirect( admin_url( 'admin.php?page=' . $from ) );
		exit;
	}

	public static function guard( string $nonce ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'leiterrunde-anmeldung' ), 403 );
		}
		check_admin_referer( $nonce );
	}

	public static function toggle(): void {
		$id = sanitize_text_field( wp_unslash( $_POST['event'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		self::guard( 'lranm_toggle_' . $id );
		Db::event_set_hidden( $id, ! empty( $_POST['hidden'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		Page::sync( $id );
		Live::purge();
		wp_safe_redirect( admin_url( 'admin.php?page=lranm' ) );
		exit;
	}

	/** Flyer und Löschungen sofort abholen statt auf den nächsten Lauf zu warten. */
	public static function flyer(): void {
		self::guard( 'lranm_flyer' );
		$found = array();
		foreach ( Db::events() as $event ) {
			$found[] = Flyer::refresh( $event, true );
			if ( in_array( end( $found ), array( 'error', 'unsupported' ), true ) ) {
				break;
			}
		}
		if ( in_array( 'unsupported', $found, true ) ) {
			$msg = array( 'warning', __( 'Diese Nextcloud-App kann noch keine Flyer weitergeben.', 'leiterrunde-anmeldung' ) );
		} elseif ( in_array( 'error', $found, true ) ) {
			$msg = array( 'error', __( 'Der Abgleich hat nicht geklappt. Bitte „Verbindung testen“ in den Einstellungen.', 'leiterrunde-anmeldung' ) );
		} else {
			$msg = array( 'success', __( 'Flyer und gelöschte Veranstaltungen sind auf dem Stand von Nextcloud.', 'leiterrunde-anmeldung' ) );
		}
		set_transient( 'lranm_flyer_' . get_current_user_id(), $msg, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=lranm' ) );
		exit;
	}

	/* ------------------------------------------------------------- Übersicht */

	private static function flyer_label( array $event ): string {
		if ( '' === $event['flyer_sha'] ) {
			return '–';
		}
		$pages = Flyer::pages( $event );
		/* translators: %d: Seitenzahl */
		return $pages ? sprintf( _n( '%d Seite', '%d Seiten', $pages, 'leiterrunde-anmeldung' ), $pages ) : __( 'vorhanden, Seiten zeichnet der Browser', 'leiterrunde-anmeldung' );
	}

	public static function time( $ts ): string {
		return (int) $ts > 0 ? wp_date( 'd.m.Y H:i', (int) $ts ) : '–';
	}

	public static function overview(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Anmeldungen', 'leiterrunde-anmeldung' ) . '</h1>';
		if ( '' === Settings::sync_url() || '' === Settings::secret() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Die Verbindung zu Nextcloud ist noch nicht eingerichtet.', 'leiterrunde-anmeldung' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=lranm-settings' ) ) . '">' . esc_html__( 'Zu den Einstellungen', 'leiterrunde-anmeldung' ) . '</a></p></div>';
		}
		$msg = get_transient( 'lranm_flyer_' . get_current_user_id() );
		if ( is_array( $msg ) ) {
			delete_transient( 'lranm_flyer_' . get_current_user_id() );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $msg[0] ), esc_html( $msg[1] ) );
		}
		foreach ( Terms::PAGES as $page => $p ) {
			/* translators: %s: Teilnahmebedingungen oder Datenschutzerklärung */
			echo '<p>' . esc_html( sprintf( __( '%s aus Nextcloud auf einer Seite zeigen:', 'leiterrunde-anmeldung' ), Terms::title( $page ) ) ) . ' <code>[' . esc_html( $p['shortcode'] ) . ']</code></p>';
		}
		echo '<p>' . esc_html__( 'Kommende Veranstaltungen auf einer Seite zeigen:', 'leiterrunde-anmeldung' ) . ' <code>[leiterrunde_veranstaltungen]</code>. ' . esc_html__( 'Mit vergangenen:', 'leiterrunde-anmeldung' ) . ' <code>[leiterrunde_veranstaltungen vergangene="ja"]</code>. '
			. '<a href="' . esc_url( Page::list_url() ) . '">' . esc_html__( 'Übersicht ansehen', 'leiterrunde-anmeldung' ) . '</a></p>';
		if ( Family::enabled() ) {
			echo '<p>' . esc_html__( 'Familien sehen und ändern ihre Daten hier:', 'leiterrunde-anmeldung' ) . ' <a href="' . esc_url( Family::url() ) . '">' . esc_html( Family::url() ) . '</a></p>';
		}
		if ( '' !== Withdrawal::label() ) {
			echo '<p>' . esc_html__( 'Seite für den Widerruf, zum Beispiel für das Menü im Fuß der Website:', 'leiterrunde-anmeldung' ) . ' <a href="' . esc_url( Withdrawal::url() ) . '">' . esc_html( Withdrawal::url() ) . '</a></p>';
		}
		$proxy = ClientIp::unknown_proxy( $_SERVER, (string) Settings::get( 'trusted_proxies' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' !== $proxy ) {
			/* translators: %s: IP-Adresse */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'Die Website läuft offenbar hinter einem Proxy (%s). Dann sehen alle Familien wie ein einziger Anschluss aus und sperren sich gegenseitig aus. Trage diese Adresse in den Einstellungen unter „Vertrauenswürdige Proxys“ ein.', 'leiterrunde-anmeldung' ), $proxy ) ) . '</p></div>';
		}
		$titles = array();
		echo '<h2>' . esc_html__( 'Veranstaltungen', 'leiterrunde-anmeldung' ) . '</h2>';
		$events = Db::events();
		if ( ! $events ) {
			echo '<p>' . esc_html__( 'Noch nichts empfangen. Veröffentliche eine Veranstaltung in Nextcloud, dann erscheint sie hier.', 'leiterrunde-anmeldung' ) . '</p>';
		} else {
			self::head( array( __( 'Veranstaltung', 'leiterrunde-anmeldung' ), __( 'Zeitraum', 'leiterrunde-anmeldung' ), __( 'Formular', 'leiterrunde-anmeldung' ), __( 'Shortcode', 'leiterrunde-anmeldung' ), __( 'Flyer', 'leiterrunde-anmeldung' ), __( 'Empfangen', 'leiterrunde-anmeldung' ), '' ) );
			$states = array(
				'open'   => __( 'offen', 'leiterrunde-anmeldung' ),
				'soon'   => __( 'startet noch', 'leiterrunde-anmeldung' ),
				'paused' => __( 'pausiert', 'leiterrunde-anmeldung' ),
				'none'   => __( 'ohne Anmeldung', 'leiterrunde-anmeldung' ),
				'closed' => __( 'geschlossen', 'leiterrunde-anmeldung' ),
				'hidden' => __( 'nicht sichtbar', 'leiterrunde-anmeldung' ),
			);
			foreach ( $events as $e ) {
				$titles[ $e['remote_id'] ] = $e['title'];
				$gone  = 'deleted' === $e['status'];
				$state = $gone ? __( 'in Nextcloud gelöscht', 'leiterrunde-anmeldung' ) : $states[ Event::state( $e ) ];
				if ( ! $gone && Event::has_waitlist( $e ) ) {
					$state .= ', ' . __( 'Warteliste', 'leiterrunde-anmeldung' );
				} elseif ( ! $gone && null !== $e['free_places'] ) {
					/* translators: %d: Anzahl freier Plätze */
					$state .= ', ' . sprintf( _n( '%d Platz frei', '%d Plätze frei', (int) $e['free_places'], 'leiterrunde-anmeldung' ), (int) $e['free_places'] );
				}
				$opts = Event::options( $e );
				if ( ! $gone && $opts['tags'] && Event::is_visible( $e ) ) {
					$state .= '. ' . ( Event::is_listed( $e )
						/* translators: %s: Schlagwörter */
						? sprintf( __( 'Schlagwort: %s', 'leiterrunde-anmeldung' ), implode( ', ', $opts['tags'] ) )
						/* translators: %s: Schlagwörter */
						: sprintf( __( 'Nur in Listen mit Schlagwort: %s', 'leiterrunde-anmeldung' ), implode( ', ', $opts['tags'] ) ) );
				}
				$url   = Page::url( $e );
				echo '<tr><td><strong>' . esc_html( $e['title'] ) . '</strong>' . ( '' !== $url ? '<br><a href="' . esc_url( $url ) . '">' . esc_html__( 'Seite ansehen', 'leiterrunde-anmeldung' ) . '</a>' : '' ) . '</td><td>' . esc_html( Event::range_label( $e ) ) . '</td><td>' . esc_html( $state ) . '</td><td><code>[leiterrunde_anmeldung event="' . esc_html( $e['remote_id'] ) . '"]</code></td><td>' . esc_html( self::flyer_label( $e ) ) . '</td><td>' . esc_html( self::time( $e['updated_at'] ) ) . '</td><td>';
				if ( $gone ) {
					echo '</td></tr>';
					continue;
				}
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="lranm_toggle"><input type="hidden" name="event" value="' . esc_attr( $e['remote_id'] ) . '"><input type="hidden" name="hidden" value="' . ( (int) $e['hidden'] ? '' : '1' ) . '">';
				wp_nonce_field( 'lranm_toggle_' . $e['remote_id'] );
				echo '<button class="button button-small">' . esc_html( (int) $e['hidden'] ? __( 'Einblenden', 'leiterrunde-anmeldung' ) : __( 'Ausblenden', 'leiterrunde-anmeldung' ) ) . '</button></form></td></tr>';
			}
			echo '</tbody></table><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:1em"><input type="hidden" name="action" value="lranm_flyer">';
			wp_nonce_field( 'lranm_flyer' );
			echo '<button class="button">' . esc_html__( 'Jetzt mit Nextcloud abgleichen', 'leiterrunde-anmeldung' ) . '</button></form>';
		}

		echo '<h2>' . esc_html__( 'Lokaler Anmeldestatus', 'leiterrunde-anmeldung' ) . '</h2><p>' . esc_html__( 'Die vollständigen Anmeldungen liegen in Nextcloud. Hier steht nur, was für E-Mails und Statusabfrage nötig ist.', 'leiterrunde-anmeldung' ) . '</p>';
		$labels = array(
			'sending'   => __( 'wird übertragen', 'leiterrunde-anmeldung' ),
			'queued'    => __( 'wartet auf Übertragung', 'leiterrunde-anmeldung' ),
			'pending'   => __( 'vorgemerkt', 'leiterrunde-anmeldung' ),
			'active'    => __( 'bestätigt', 'leiterrunde-anmeldung' ),
			'cancelled' => __( 'storniert', 'leiterrunde-anmeldung' ),
			'deleted'   => __( 'in Nextcloud gelöscht', 'leiterrunde-anmeldung' ),
			'failed'    => __( 'fehlgeschlagen, bitte Familie kontaktieren', 'leiterrunde-anmeldung' ),
		);
		$regs = Db::regs_all();
		if ( ! $regs ) {
			echo '<p>' . esc_html__( 'Keine lokalen Einträge.', 'leiterrunde-anmeldung' ) . '</p>';
		} else {
			self::head( array( __( 'Name', 'leiterrunde-anmeldung' ), __( 'E-Mail', 'leiterrunde-anmeldung' ), __( 'Veranstaltung', 'leiterrunde-anmeldung' ), __( 'Status', 'leiterrunde-anmeldung' ), __( 'Bestätigungsmail', 'leiterrunde-anmeldung' ), __( 'Eingang', 'leiterrunde-anmeldung' ), __( 'Referenz', 'leiterrunde-anmeldung' ) ) );
			foreach ( $regs as $r ) {
				echo '<tr><td>' . esc_html( $r['child_name'] ) . '</td><td>' . esc_html( $r['email'] ) . '</td><td>' . esc_html( $titles[ $r['event_remote_id'] ] ?? '–' ) . '</td><td>' . esc_html( 'pending' === $r['status'] && (int) $r['waitlisted'] ? __( 'Warteliste', 'leiterrunde-anmeldung' ) : ( 'cancelled' === $r['status'] && (int) $r['declined'] ? __( 'abgelehnt', 'leiterrunde-anmeldung' ) : ( $labels[ $r['status'] ] ?? $r['status'] ) ) ) . '</td><td>' . esc_html( 'active' !== $r['status'] ? '–' : ( 2 === (int) $r['mail_confirmed'] ? __( 'versendet', 'leiterrunde-anmeldung' ) : __( 'ausstehend', 'leiterrunde-anmeldung' ) ) ) . '</td><td>' . esc_html( self::time( $r['created_at'] ) ) . '</td><td><code>' . esc_html( $r['ref'] ) . '</code></td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '</div>';
	}

	public static function head( array $cols ): void {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $cols as $c ) {
			echo '<th scope="col">' . esc_html( $c ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}
}
