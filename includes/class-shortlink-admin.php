<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Verwaltung der Kurzlinks: Liste, Bearbeiten, Statistik, Übernahme aus YOURLS. */
final class ShortlinkAdmin {

	const PAGE = 'lranm-links';
	const DAYS = 30;

	public static function boot(): void {
		foreach ( array( 'save', 'delete', 'import' ) as $action ) {
			add_action( 'admin_post_lranm_link_' . $action, array( __CLASS__, $action ) );
		}
	}

	private static function page_url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) );
	}

	/* --------------------------------------------------------------- Aktionen */

	private static function post( string $key ): string {
		$v = $_POST[ $key ] ?? ''; // phpcs:ignore WordPress.Security -- Nonce prüft guard(), Werte prüft der Aufrufer.
		return is_string( $v ) ? trim( wp_unslash( $v ) ) : '';
	}

	private static function guard( string $nonce ): void {
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'leiterrunde-anmeldung' ), 403 );
		}
		check_admin_referer( $nonce );
	}

	private static function back( string $type, string $text, array $args = array() ): void {
		set_transient( 'lranm_link_' . get_current_user_id(), array( $type, $text ), MINUTE_IN_SECONDS );
		wp_safe_redirect( self::page_url( $args ) );
		exit;
	}

	/** Eingaben prüfen und speichern. @return string Fehlertext oder leer. */
	public static function store( string $code, string $kind, string $topic, string $url, bool $new ): string {
		if ( '' === Shortlink::name( $code ) ) {
			return __( 'Der Name darf nur Buchstaben ohne Umlaute, Ziffern, Binde- und Unterstriche enthalten.', 'leiterrunde-anmeldung' );
		}
		$code = Shortlink::name( $code );
		if ( $new && Shortlink::get( $code ) ) {
			return __( 'Diesen Kurzlink gibt es schon. Bitte in der Liste bearbeiten.', 'leiterrunde-anmeldung' );
		}
		if ( Shortlink::EVENT === $kind ) {
			$target = Shortlink::slug( $topic );
			if ( '' === $target || mb_strlen( $target ) > 100 ) {
				return __( 'Bitte ein Schlagwort oder eine Vorlage angeben.', 'leiterrunde-anmeldung' );
			}
		} else {
			$kind   = Shortlink::URL;
			$target = Shortlink::target_url( $url );
			if ( '' === $target ) {
				return __( 'Bitte eine vollständige Adresse mit https:// angeben, die nicht selbst ein Kurzlink ist.', 'leiterrunde-anmeldung' );
			}
		}
		return Shortlink::save( $code, $kind, $target ) ? '' : __( 'Speichern hat nicht geklappt.', 'leiterrunde-anmeldung' );
	}

	public static function save(): void {
		self::guard( 'lranm_link_save' );
		$new   = '' === self::post( 'edit' );
		$code  = $new ? self::post( 'code' ) : self::post( 'edit' );
		$error = self::store( $code, self::post( 'kind' ), self::post( 'topic' ), self::post( 'url' ), $new );
		if ( '' !== $error ) {
			self::back( 'error', $error, $new ? array() : array( 'edit' => $code ) );
		}
		/* translators: %s: Adresse des Kurzlinks */
		self::back( 'success', sprintf( __( 'Gespeichert: %s', 'leiterrunde-anmeldung' ), Shortlink::url( Shortlink::name( $code ) ) ) );
	}

	public static function delete(): void {
		$code = Shortlink::name( self::post( 'code' ) );
		self::guard( 'lranm_link_delete_' . $code );
		Shortlink::delete( $code );
		/* translators: %s: Name des Kurzlinks */
		self::back( 'success', sprintf( __( 'Kurzlink „%s“ gelöscht.', 'leiterrunde-anmeldung' ), $code ) );
	}

	public static function import(): void {
		self::guard( 'lranm_link_import' );
		$res = Shortlink::import( self::post( 'data' ), '' !== self::post( 'follow' ) );
		/* translators: %d: Anzahl */
		$text = array( sprintf( _n( '%d Kurzlink übernommen.', '%d Kurzlinks übernommen.', $res['added'], 'leiterrunde-anmeldung' ), $res['added'] ) );
		foreach ( array(
			/* translators: %s: Namen von Kurzlinks */
			'follow' => __( 'Führen ab jetzt zur nächsten Veranstaltung: %s.', 'leiterrunde-anmeldung' ),
			/* translators: %s: Namen von Kurzlinks */
			'exists' => __( 'Gab es schon, unverändert: %s.', 'leiterrunde-anmeldung' ),
			/* translators: %s: Namen von Kurzlinks */
			'bad'    => __( 'Nicht übernommen, Name oder Adresse geht nicht: %s.', 'leiterrunde-anmeldung' ),
		) as $key => $label ) {
			if ( $res[ $key ] ) {
				$more   = count( $res[ $key ] ) - 30;
				$text[] = sprintf( $label, implode( ', ', array_slice( $res[ $key ], 0, 30 ) ) . ( $more > 0 ? " (+$more)" : '' ) );
			}
		}
		self::back( $res['bad'] || ! $res['added'] ? 'warning' : 'success', implode( ' ', $text ) );
	}

	/* ---------------------------------------------------------------- Ansicht */

	public static function page(): void {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		echo '<style>.lranm-links .widefat td{vertical-align:middle}.lranm-links td.num,.lranm-links th.num{text-align:right;font-variant-numeric:tabular-nums}.lranm-links td form{display:inline}.lranm-links td:last-child{white-space:nowrap}'
			. '.lranm-bars{display:flex;align-items:flex-end;height:160px;max-width:760px;border-bottom:1px solid #c3c4c7;margin-top:36px}'
			. '.lranm-bars span{flex:1;height:100%;display:flex;align-items:flex-end;justify-content:center;position:relative;outline-offset:-1px}'
			. '.lranm-bars i{display:block;width:calc(100% - 2px);max-width:24px;background:#2271b1;border-radius:4px 4px 0 0}'
			. '.lranm-bars span:hover i,.lranm-bars span:focus i{background:#135e96}'
			. '.lranm-bars span::after{content:attr(data-day);display:none;position:absolute;bottom:100%;left:50%;transform:translateX(-50%);background:#1d2327;color:#fff;padding:2px 8px;border-radius:3px;white-space:nowrap;z-index:1}'
			. '.lranm-bars span:hover::after,.lranm-bars span:focus::after{display:block}'
			. '.lranm-axis{display:flex;justify-content:space-between;max-width:760px;color:#50575e}</style><div class="wrap lranm-links">';
		$stats = Shortlink::name( wp_unslash( $_GET['stats'] ?? '' ) ); // phpcs:ignore WordPress.Security
		if ( '' !== $stats ) {
			self::stats( $stats );
		} else {
			self::overview();
		}
		echo '</div>';
	}

	private static function describe( ?array $link, string $code ): string {
		if ( $link && Shortlink::URL === $link['kind'] ) {
			return '<a href="' . esc_url( $link['target'] ) . '">' . esc_html( $link['target'] ) . '</a>';
		}
		$topic = $link ? $link['target'] : $code;
		$event = Shortlink::event( $topic );
		return ( $event
			? '<a href="' . esc_url( Page::url( $event ) ) . '">' . esc_html( $event['title'] ) . '</a>, ' . esc_html( Event::range_label( $event ) )
			: esc_html__( 'Gerade nichts geplant, führt zur Liste aller Veranstaltungen', 'leiterrunde-anmeldung' ) )
			/* translators: %s: Schlagwort oder Vorlage */
			. '<br><span class="description">' . esc_html( sprintf( __( 'Folgt „%s“', 'leiterrunde-anmeldung' ), $topic ) . ( $link ? '' : ', ' . __( 'automatisch', 'leiterrunde-anmeldung' ) ) ) . '</span>';
	}

	private static function overview(): void {
		echo '<h1>' . esc_html__( 'Kurzlinks', 'leiterrunde-anmeldung' ) . '</h1>';
		$msg = get_transient( 'lranm_link_' . get_current_user_id() );
		if ( is_array( $msg ) ) {
			delete_transient( 'lranm_link_' . get_current_user_id() );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $msg[0] ), esc_html( $msg[1] ) );
		}
		echo '<p>' . esc_html__( 'Jedes Schlagwort und jede Vorlage aus Nextcloud hat von selbst einen Kurzlink. Er führt immer zur laufenden oder nächsten Veranstaltung.', 'leiterrunde-anmeldung' ) . '</p>';

		$links  = Shortlink::all();
		$topics = Shortlink::topics();
		$rows   = $links + array_fill_keys( $topics, null );
		ksort( $rows, SORT_STRING );
		$totals = Shortlink::totals( self::day( self::DAYS - 1 ) );
		if ( $rows ) {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Kurzlink', 'leiterrunde-anmeldung' ) . '</th><th scope="col">' . esc_html__( 'Führt gerade zu', 'leiterrunde-anmeldung' ) . '</th><th scope="col" class="num">' . esc_html__( 'Klicks, 30 Tage', 'leiterrunde-anmeldung' ) . '</th><th scope="col" class="num">' . esc_html__( 'Klicks gesamt', 'leiterrunde-anmeldung' ) . '</th><th scope="col"></th></tr></thead><tbody>';
			foreach ( $rows as $code => $link ) {
				$code = (string) $code; // PHP macht aus „2027“ als Schlüssel eine Zahl.
				$n    = $totals[ $code ] ?? array( 'total' => 0, 'recent' => 0 );
				echo '<tr><td><a href="' . esc_url( Shortlink::site_url( $code ) ) . '"><strong>' . esc_html( preg_replace( '~^https?://~', '', Shortlink::url( $code ) ) ) . '</strong></a></td><td>' . self::describe( $link, $code ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput
					. '<td class="num">' . esc_html( number_format_i18n( $n['recent'] ) ) . '</td><td class="num">' . esc_html( number_format_i18n( $n['total'] + (int) ( $link['clicks_before'] ?? 0 ) ) ) . '</td><td>'
					. '<a class="button button-small" href="' . esc_url( self::page_url( array( 'stats' => $code ) ) ) . '">' . esc_html__( 'Statistik', 'leiterrunde-anmeldung' ) . '</a> '
					. '<a class="button button-small" href="' . esc_url( self::page_url( array( 'edit' => $code ) ) . '#bearbeiten' ) . '">' . esc_html__( 'Bearbeiten', 'leiterrunde-anmeldung' ) . '</a>';
				if ( $link ) {
					echo ' <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(this.dataset.ask)" data-ask="' . esc_attr__( 'Kurzlink und seine Statistik löschen?', 'leiterrunde-anmeldung' ) . '"><input type="hidden" name="action" value="lranm_link_delete"><input type="hidden" name="code" value="' . esc_attr( $code ) . '">';
					wp_nonce_field( 'lranm_link_delete_' . $code, '_wpnonce', false );
					echo '<button class="button button-small button-link-delete">' . esc_html__( 'Löschen', 'leiterrunde-anmeldung' ) . '</button></form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p class="description">' . esc_html__( 'Gezählt wird nur, wie oft ein Link je Tag geöffnet wurde, ohne IP-Adressen und Cookies. Erkannte Suchmaschinen und Vorschau-Abrufe zählen nicht.', 'leiterrunde-anmeldung' ) . '</p>';

		$edit = Shortlink::name( wp_unslash( $_GET['edit'] ?? '' ) ); // phpcs:ignore WordPress.Security
		self::form( $edit, $links[ $edit ] ?? null, $topics );
		self::import_form();
		self::domain();
	}

	private static function form( string $edit, ?array $link, array $topics ): void {
		$kind = $link['kind'] ?? Shortlink::EVENT;
		$to   = $link['target'] ?? $edit;
		/* translators: %s: Name des Kurzlinks */
		echo '<h2 id="bearbeiten">' . esc_html( '' !== $edit ? sprintf( __( '„%s“ bearbeiten', 'leiterrunde-anmeldung' ), $edit ) : __( 'Neuer Kurzlink', 'leiterrunde-anmeldung' ) ) . '</h2>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="lranm_link_save"><input type="hidden" name="edit" value="' . esc_attr( $edit ) . '">';
		wp_nonce_field( 'lranm_link_save' );
		echo '<table class="form-table" role="presentation">';
		if ( '' === $edit ) {
			echo '<tr><th scope="row"><label for="lranm-code">' . esc_html__( 'Name', 'leiterrunde-anmeldung' ) . '</label></th><td><code>' . esc_html( Shortlink::url( '' ) ) . '</code> <input type="text" id="lranm-code" name="code" class="regular-text" required pattern="[A-Za-z0-9_\-]+" maxlength="100"></td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'Führt zu', 'leiterrunde-anmeldung' ) . '</th><td><fieldset>'
			. '<p><label><input type="radio" name="kind" value="event"' . checked( $kind, Shortlink::EVENT, false ) . '> ' . esc_html__( 'Nächste Veranstaltung mit Schlagwort oder Vorlage', 'leiterrunde-anmeldung' ) . '</label><br>'
			. '<input type="text" name="topic" list="lranm-topics" class="regular-text" aria-label="' . esc_attr__( 'Schlagwort oder Vorlage', 'leiterrunde-anmeldung' ) . '" value="' . esc_attr( Shortlink::EVENT === $kind ? $to : '' ) . '"><datalist id="lranm-topics">';
		foreach ( $topics as $t ) {
			echo '<option value="' . esc_attr( $t ) . '">';
		}
		echo '</datalist></p><p><label><input type="radio" name="kind" value="url"' . checked( $kind, Shortlink::URL, false ) . '> ' . esc_html__( 'Feste Adresse', 'leiterrunde-anmeldung' ) . '</label><br>'
			. '<input type="url" name="url" class="regular-text" placeholder="https://" aria-label="' . esc_attr__( 'Feste Adresse', 'leiterrunde-anmeldung' ) . '" value="' . esc_attr( Shortlink::URL === $kind ? $to : '' ) . '"></p></fieldset></td></tr></table>';
		submit_button( __( 'Speichern', 'leiterrunde-anmeldung' ), 'primary', 'submit', false );
		if ( '' !== $edit ) {
			echo ' <a class="button" href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Abbrechen', 'leiterrunde-anmeldung' ) . '</a>';
		}
		echo '</form>';
	}

	private static function domain(): void {
		$domain = (string) Settings::get( 'link_domain' );
		echo '<h2>' . esc_html__( 'Eigene Kurzdomain', 'leiterrunde-anmeldung' ) . '</h2>';
		if ( '' === $domain ) {
			echo '<p>' . esc_html__( 'Trage deine Kurzdomain in den Einstellungen ein, dann steht hier die Datei dafür.', 'leiterrunde-anmeldung' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=lranm-settings#lranm-link_domain' ) ) . '">' . esc_html__( 'Zu den Einstellungen', 'leiterrunde-anmeldung' ) . '</a></p>';
			return;
		}
		/* translators: %s: Kurzdomain */
		echo '<p>' . esc_html( sprintf( __( 'Im Ordner von %s reicht eine einzige Datei namens .htaccess mit diesem Inhalt (für Apache oder LiteSpeed). Übernimm vorher deine Links aus YOURLS, danach ist es nicht mehr erreichbar. Die Datei bleibt immer gleich.', 'leiterrunde-anmeldung' ), $domain ) ) . '</p>'
			. '<textarea class="large-text code" rows="6" readonly onfocus="this.select()" aria-label=".htaccess">' . esc_textarea( Shortlink::htaccess() ) . '</textarea>';
	}

	private static function import_form(): void {
		$domain = (string) Settings::get( 'link_domain' );
		echo '<h2>' . esc_html__( 'Aus YOURLS übernehmen', 'leiterrunde-anmeldung' ) . '</h2><p>'
			. esc_html__( 'Öffne diese Adresse mit deiner Signatur (in YOURLS unter „Tools“) und füge den ganzen Text hier ein. Namen, Ziele und bisherige Klickzahlen kommen mit.', 'leiterrunde-anmeldung' )
			. '<br><code>' . esc_html( ( '' !== $domain ? $domain : 'https://link.example.org' ) . '/yourls-api.php?action=stats&filter=last&limit=5000&format=json&signature=…' ) . '</code></p><p>'
			. esc_html__( 'Es gehen auch einfache Zeilen: Name, Adresse, Klicks.', 'leiterrunde-anmeldung' ) . '</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="lranm_link_import">';
		wp_nonce_field( 'lranm_link_import', '_wpnonce', false );
		echo '<textarea name="data" class="large-text code" rows="6" required aria-label="' . esc_attr__( 'Daten aus YOURLS', 'leiterrunde-anmeldung' ) . '"></textarea>'
			. '<p><label><input type="checkbox" name="follow" value="1" checked> ' . esc_html__( 'Heißt ein Kurzlink wie ein Schlagwort oder eine Vorlage, führt er künftig zur nächsten Veranstaltung', 'leiterrunde-anmeldung' ) . '</label></p>';
		submit_button( __( 'Übernehmen', 'leiterrunde-anmeldung' ), 'secondary', 'lranm-import', false );
		echo '</form>';
	}

	/* --------------------------------------------------------------- Statistik */

	private static function day( int $ago ): string {
		return ( new \DateTimeImmutable( Event::today() ) )->modify( "-{$ago} days" )->format( 'Y-m-d' );
	}

	private static function stats( string $code ): void {
		$link   = Shortlink::get( $code );
		$data   = Shortlink::stats( $code );
		$before = (int) ( $link['clicks_before'] ?? 0 );
		$days   = array();
		for ( $i = self::DAYS - 1; $i >= 0; $i-- ) {
			$days[ self::day( $i ) ] = $data['days'][ self::day( $i ) ] ?? 0;
		}
		$total = array_sum( $data['days'] ) + $before;
		echo '<h1>' . esc_html( preg_replace( '~^https?://~', '', Shortlink::url( $code ) ) ) . '</h1><p><a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Alle Kurzlinks', 'leiterrunde-anmeldung' ) . '</a></p>'
			/* translators: 1: Klicks in 30 Tagen, 2: Klicks insgesamt */
			. '<p>' . wp_kses( sprintf( __( '<strong>%1$s</strong> Klicks in den letzten 30 Tagen, <strong>%2$s</strong> insgesamt', 'leiterrunde-anmeldung' ), number_format_i18n( array_sum( $days ) ), number_format_i18n( $total ) ), array( 'strong' => array() ) )
			/* translators: %s: Klicks aus YOURLS */
			. ( $before ? ', ' . esc_html( sprintf( __( 'davon %s aus YOURLS', 'leiterrunde-anmeldung' ), number_format_i18n( $before ) ) ) : '' ) . '.</p>';

		echo '<h2>' . esc_html__( 'Klicks je Tag', 'leiterrunde-anmeldung' ) . '</h2>';
		$max = max( $days );
		if ( $max ) {
			echo '<div class="lranm-bars">';
			foreach ( $days as $day => $n ) {
				/* translators: 1: Datum, 2: Anzahl Klicks */
				$label = sprintf( _n( '%1$s: %2$d Klick', '%1$s: %2$d Klicks', $n, 'leiterrunde-anmeldung' ), Event::short_day( $day ), $n );
				echo '<span tabindex="0" role="img" aria-label="' . esc_attr( $label ) . '" data-day="' . esc_attr( $label ) . '">' . ( $n ? '<i style="height:' . esc_attr( (string) max( 2, round( $n / $max * 100, 1 ) ) ) . '%"></i>' : '' ) . '</span>';
			}
			echo '</div><div class="lranm-axis"><span>' . esc_html( Event::short_day( (string) array_key_first( $days ) ) ) . '</span><span>'
				/* translators: %s: höchste Zahl an einem Tag */
				. esc_html( sprintf( __( 'Höchster Tag: %s', 'leiterrunde-anmeldung' ), number_format_i18n( $max ) ) ) . '</span><span>' . esc_html__( 'Heute', 'leiterrunde-anmeldung' ) . '</span></div>';
		} else {
			echo '<p>' . esc_html__( 'In den letzten 30 Tagen hat niemand diesen Link geöffnet.', 'leiterrunde-anmeldung' ) . '</p>';
		}

		$months = array();
		foreach ( $data['days'] as $day => $n ) {
			$months[ substr( $day, 0, 7 ) ] = ( $months[ substr( $day, 0, 7 ) ] ?? 0 ) + $n;
		}
		krsort( $months );
		$rows = array();
		foreach ( $months as $month => $n ) {
			$rows[] = array( Event::german_date( 'F Y', ( new \DateTimeImmutable( $month . '-15 12:00', wp_timezone() ) )->getTimestamp() ), $n );
		}
		self::table( __( 'Klicks je Monat', 'leiterrunde-anmeldung' ), __( 'Monat', 'leiterrunde-anmeldung' ), $rows );

		$events = array_column( Db::events(), null, 'id' );
		$rows   = array();
		arsort( $data['events'] );
		foreach ( $data['events'] as $id => $n ) {
			$e      = $events[ $id ] ?? null;
			$rows[] = array( $e ? $e['title'] . ', ' . Event::range_label( $e ) : __( 'Andere Ziele oder Liste aller Veranstaltungen', 'leiterrunde-anmeldung' ), $n );
		}
		if ( array_filter( array_keys( $data['events'] ) ) ) {
			self::table( __( 'Klicks je Veranstaltung', 'leiterrunde-anmeldung' ), __( 'Veranstaltung', 'leiterrunde-anmeldung' ), $rows );
		}
	}

	private static function table( string $title, string $first, array $rows ): void {
		if ( ! $rows ) {
			return;
		}
		echo '<h2>' . esc_html( $title ) . '</h2><table class="widefat striped" style="max-width:760px"><thead><tr><th scope="col">' . esc_html( $first ) . '</th><th scope="col" class="num">' . esc_html__( 'Klicks', 'leiterrunde-anmeldung' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( $r[0] ) . '</td><td class="num">' . esc_html( number_format_i18n( $r[1] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
