<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Diagnose: Meldungen aus Nextcloud, was in beide Richtungen wartet, und aufgezeichnete Fehler. Ohne Namen, Adressen und Secret. */
final class DiagnosticsPage {

	const PAGE = 'lranm-diagnose';

	/** Fälliges sofort erledigen statt auf den nächsten Lauf zu warten. */
	public static function work(): void {
		Admin::guard( 'lranm_work' );
		Poller::run();
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&fertig=1' ) );
		exit;
	}

	public static function page(): void {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Diagnose', 'leiterrunde-anmeldung' ) . '</h1>';
		if ( isset( $_GET['fertig'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Fälliges ist abgearbeitet. Was nicht geklappt hat, steht unten.', 'leiterrunde-anmeldung' ) . '</p></div>';
		}
		OldAccount::notice();
		Admin::test_result();
		$titles = array();
		$by_nc  = array();
		foreach ( Db::events() as $e ) {
			$titles[ $e['remote_id'] ]  = $e['title'];
			$by_nc[ (int) $e['nc_id'] ] = $e['title'];
		}
		self::connection();
		self::queue( $titles, $by_nc );
		self::received();
		self::errors();
		echo '</div>';
	}

	private static function connection(): void {
		$s    = Notices::summary();
		$url  = Settings::sync_url();
		$next = wp_next_scheduled( Poller::HOOK );
		if ( '' === $url || '' === Settings::secret() ) {
			$state = array( 'warning', __( 'Die Verbindung zu Nextcloud ist noch nicht eingerichtet.', 'leiterrunde-anmeldung' ) );
		} elseif ( Notices::reliable() ) {
			$state = array( 'success', __( 'Die Meldungen aus Nextcloud kommen an. Die Website fragt nur noch stündlich zur Sicherheit nach.', 'leiterrunde-anmeldung' ) );
		} elseif ( $s['heard'] ) {
			$state = array( 'warning', __( 'Seit mehr als 26 Stunden kam keine Meldung aus Nextcloud. Die Website fragt deshalb wieder alle 15 Minuten nach. Bitte die Website-Diagnose in Nextcloud ansehen.', 'leiterrunde-anmeldung' ) );
		} else {
			$state = array( 'info', __( 'Noch keine Meldung mit Empfangsbestätigung. Die Website fragt alle 15 Minuten nach. Die Meldungen brauchen die App Veranstaltungen ab 0.0.54.', 'leiterrunde-anmeldung' ) );
		}
		printf( '<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr( $state[0] ), esc_html( $state[1] ) );
		$rows = array(
			__( 'Letzte Meldung aus Nextcloud', 'leiterrunde-anmeldung' )      => Admin::time( $s['heard'] ),
			__( 'Letzte vollständige Nachfrage', 'leiterrunde-anmeldung' )     => Admin::time( $s['checked'] ),
			__( 'Nächster Lauf', 'leiterrunde-anmeldung' )                     => $next ? Admin::time( $next ) : __( 'nicht geplant', 'leiterrunde-anmeldung' ),
			__( 'Sicherheit', 'leiterrunde-anmeldung' )                        => '' === $url ? '–' : ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME )
				? __( 'verschlüsselt (HTTPS), jede Nachricht signiert', 'leiterrunde-anmeldung' )
				: __( 'jede Nachricht signiert, aber nicht verschlüsselt, nur zum Testen', 'leiterrunde-anmeldung' ) ),
		);
		$list = (string) Settings::get( 'allowed_ips' );
		$from = static fn( string $key ): string => isset( $s['source'][ $key ] ) ? $s['source'][ $key ]['ip'] . ' (' . Admin::time( $s['source'][ $key ]['at'] ) . ')' : '–';
		$rows[ __( 'Nextcloud ruft an von', 'leiterrunde-anmeldung' ) ] = $from( 'accepted' );
		$rows[ __( 'Nur diese Adressen', 'leiterrunde-anmeldung' ) ]    = '' === $list ? __( 'keine Einschränkung', 'leiterrunde-anmeldung' ) : str_replace( "\n", ', ', $list );
		if ( isset( $s['source']['rejected'] ) ) {
			$rows[ __( 'Zuletzt wegen der Adresse abgewiesen', 'leiterrunde-anmeldung' ) ] = $from( 'rejected' );
		}
		echo '<table class="widefat striped" style="max-width:50em"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$form = static function ( string $action, string $label ): void {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:1em .5em 0 0"><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
			wp_nonce_field( $action );
			echo '<button class="button">' . esc_html( $label ) . '</button></form>';
		};
		$form( 'lranm_work', __( 'Fälliges jetzt abarbeiten', 'leiterrunde-anmeldung' ) );
		$form( 'lranm_test', __( 'Verbindung testen', 'leiterrunde-anmeldung' ) );
	}

	/** Was noch wartet, als Zeilen: Richtung, Inhalt, Veranstaltung, seit, nächster Versuch. */
	public static function waiting( array $titles, array $by_nc ): array {
		$in   = __( 'von Nextcloud', 'leiterrunde-anmeldung' );
		$out  = __( 'an Nextcloud', 'leiterrunde-anmeldung' );
		$rows = array();
		$s    = Notices::summary();
		if ( '' !== $s['pending'] ) {
			$since = $s['log'][0]['at'] ?? 0;
			foreach ( $s['events'] ? $s['events'] : array( 0 ) as $id ) {
				$rows[] = array( $in, __( 'Gemeldete Änderung, noch nicht abgeholt', 'leiterrunde-anmeldung' ), $by_nc[ $id ] ?? '–', $since, 0 );
			}
		}
		foreach ( Db::regs_waiting() as $r ) {
			/* translators: %s: Referenz der Anmeldung */
			$rows[] = array( $out, sprintf( __( 'Anmeldung %s', 'leiterrunde-anmeldung' ), $r['ref'] ), $titles[ $r['event_remote_id'] ] ?? '–', $r['created_at'], $r['next_run_at'] );
		}
		foreach ( Db::notices_open() as $n ) {
			$rows[] = array( __( 'E-Mail', 'leiterrunde-anmeldung' ), __( 'Widerruf oder Abmeldung', 'leiterrunde-anmeldung' ), '–', $n['created_at'], $n['next_at'] );
		}
		return $rows;
	}

	private static function queue( array $titles, array $by_nc ): void {
		echo '<h2>' . esc_html__( 'Warteschlange', 'leiterrunde-anmeldung' ) . '</h2>';
		$rows = self::waiting( $titles, $by_nc );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nichts wartet. Alles ist angekommen.', 'leiterrunde-anmeldung' ) . '</p>';
			return;
		}
		Admin::head( array( __( 'Richtung', 'leiterrunde-anmeldung' ), __( 'Inhalt', 'leiterrunde-anmeldung' ), __( 'Veranstaltung', 'leiterrunde-anmeldung' ), __( 'Seit', 'leiterrunde-anmeldung' ), __( 'Nächster Versuch', 'leiterrunde-anmeldung' ) ) );
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( $r[0] ) . '</td><td>' . esc_html( $r[1] ) . '</td><td>' . esc_html( $r[2] ) . '</td><td>' . esc_html( Admin::time( $r[3] ) ) . '</td><td>' . esc_html( (int) $r[4] > time() ? Admin::time( $r[4] ) : __( 'beim nächsten Lauf', 'leiterrunde-anmeldung' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function received(): void {
		echo '<h2>' . esc_html__( 'Letzte Meldungen aus Nextcloud', 'leiterrunde-anmeldung' ) . '</h2>';
		$log = Notices::summary()['log'];
		if ( ! $log ) {
			echo '<p>' . esc_html__( 'Noch keine empfangen.', 'leiterrunde-anmeldung' ) . '</p>';
			return;
		}
		Admin::head( array( __( 'Zeit', 'leiterrunde-anmeldung' ), __( 'Inhalt', 'leiterrunde-anmeldung' ), __( 'Empfang bestätigt', 'leiterrunde-anmeldung' ) ) );
		foreach ( $log as $l ) {
			$what = array();
			if ( $l['events'] ) {
				/* translators: %d: Anzahl */
				$what[] = sprintf( _n( 'Änderungen bei %d Veranstaltung', 'Änderungen bei %d Veranstaltungen', $l['events'], 'leiterrunde-anmeldung' ), $l['events'] );
			}
			if ( $l['deleted'] ) {
				/* translators: %d: Anzahl */
				$what[] = sprintf( _n( '%d gelöschte Anmeldung', '%d gelöschte Anmeldungen', $l['deleted'], 'leiterrunde-anmeldung' ), $l['deleted'] );
			}
			echo '<tr><td>' . esc_html( Admin::time( $l['at'] ) ) . '</td><td>' . esc_html( $what ? implode( ', ', $what ) : __( 'Lebenszeichen oder allgemeiner Hinweis', 'leiterrunde-anmeldung' ) ) . '</td><td>' . esc_html( $l['ack'] ? __( 'ja', 'leiterrunde-anmeldung' ) : __( 'nicht verlangt (ältere App)', 'leiterrunde-anmeldung' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function errors(): void {
		echo '<h2>' . esc_html__( 'Aufgezeichnete Fehler', 'leiterrunde-anmeldung' ) . '</h2>';
		$diag = Diagnostics::entries();
		if ( ! $diag ) {
			echo '<p>' . esc_html__( 'Keine Fehler aufgezeichnet.', 'leiterrunde-anmeldung' ) . '</p>';
			return;
		}
		Admin::head( array( __( 'Zeit', 'leiterrunde-anmeldung' ), __( 'Bereich', 'leiterrunde-anmeldung' ), __( 'Aktion', 'leiterrunde-anmeldung' ), __( 'HTTP', 'leiterrunde-anmeldung' ), __( 'Fehler', 'leiterrunde-anmeldung' ), __( 'Referenz', 'leiterrunde-anmeldung' ) ) );
		foreach ( $diag as $d ) {
			echo '<tr><td>' . esc_html( Admin::time( $d['time'] ) ) . '</td><td>' . esc_html( $d['type'] ) . '</td><td>' . esc_html( $d['action'] ) . '</td><td>' . esc_html( (string) $d['code'] ) . '</td><td>' . esc_html( $d['message'] ) . '</td><td><code>' . esc_html( $d['ref'] ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
	}
}
