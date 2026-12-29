<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kurzlinks unter /link/{name}. Sie führen zu einer festen Adresse oder immer zur
 * laufenden oder nächsten Veranstaltung mit einem Schlagwort oder aus einer Vorlage.
 *
 * Jedes Schlagwort und jede Vorlage aus Nextcloud hat von selbst einen Kurzlink;
 * ein Eintrag mit demselben Namen hat Vorrang. Gezählt wird nur je Tag und
 * Veranstaltung: keine IP-Adressen, keine Cookies.
 *
 * phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
 */
final class Shortlink {

	const BASE  = 'link';
	const VAR   = 'lranm_link';
	const RULE  = '^' . self::BASE . '/([^/]+)/?$';
	const NAME  = '/^[a-z0-9_-]{1,100}$/D';
	const EVENT = 'event';
	const URL   = 'url';

	/** Vorschau-Abrufe und Suchmaschinen zählen nicht. „CUBOT“ ist ein Handy. */
	const BOTS = '/(?<!cu)bot|crawl|spider|slurp|preview|facebookexternalhit|facebookcatalog|whatsapp|curl|wget|python|okhttp|go-http|java\/|headless|monitor|lighthouse/i';

	public static function boot(): void {
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( self::VAR ) ) );
		add_action( 'parse_request', array( __CLASS__, 'handle' ) );
	}

	public static function register(): void {
		add_rewrite_rule( self::RULE, 'index.php?' . self::VAR . '=$matches[1]', 'top' );
	}

	/* ---------------------------------------------------------------- Namen */

	/** „Große Minis“ und „grosse_minis“ werden zu „grosse-minis“. */
	public static function slug( string $text ): string {
		$text = strtr( $text, array( 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss', '_' => '-' ) );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( $text ) ) ), '-' );
	}

	/** Name aus einer Eingabe oder Adresse; leer, wenn er nicht geht. Groß- und Kleinschreibung ist egal. */
	public static function name( $v ): string {
		$v = is_string( $v ) ? strtolower( trim( $v ) ) : '';
		return preg_match( self::NAME, $v ) ? $v : '';
	}

	/** Öffentliche Adresse: über die Kurzdomain, sonst direkt über die Website. */
	public static function url( string $code ): string {
		$domain = (string) Settings::get( 'link_domain' );
		return '' !== $domain ? $domain . '/' . $code : self::site_url( $code );
	}

	public static function site_url( string $code ): string {
		return '' !== (string) get_option( 'permalink_structure' ) ? home_url( '/' . self::BASE . '/' . $code ) : home_url( '/?' . self::VAR . '=' . $code );
	}

	/** Geprüftes Ziel oder leer. Kurzlinks auf Kurzlinks könnten im Kreis führen. */
	public static function target_url( $v ): string {
		$url  = is_string( $v ) && preg_match( '~^\s*https?://~i', $v ) ? esc_url_raw( trim( $v ), array( 'http', 'https' ) ) : '';
		$p    = '' !== $url ? wp_parse_url( $url ) : null;
		$host = is_array( $p ) ? strtolower( $p['host'] ?? '' ) : '';
		if ( '' === $host || strlen( $url ) > 2000 ) {
			return '';
		}
		$home = wp_parse_url( home_url( '/' . self::BASE . '/' ) );
		parse_str( $p['query'] ?? '', $query );
		$own = strtolower( (string) $home['host'] ) === $host
			&& ( str_starts_with( strtolower( $p['path'] ?? '' ), $home['path'] ) || isset( $query[ self::VAR ] ) );
		return $own || strtolower( (string) wp_parse_url( (string) Settings::get( 'link_domain' ), PHP_URL_HOST ) ) === $host ? '' : $url;
	}

	/* ------------------------------------------------------- Veranstaltungen */

	/** Vorlage der Veranstaltung als Namen: „ferienfreizeit_kids“ gilt auch als „ferienfreizeit“. @return string[] */
	private static function types( array $event ): array {
		$type = (string) $event['event_type'];
		if ( '' === $type || 'custom' === $type ) {
			return array();
		}
		return array_values( array_unique( array_filter( array( self::slug( $type ), self::slug( (string) preg_replace( '/_(kids|youth)$/', '', $type ) ) ) ) ) );
	}

	/** @return string[] */
	private static function tags( array $event ): array {
		return array_values( array_filter( array_map( array( __CLASS__, 'slug' ), Event::options( $event )['tags'] ) ) );
	}

	/** Alle Namen, für die es je eine Veranstaltung gab. Auch gelöschte zählen, damit gedruckte Links nicht ins Leere führen. @return string[] */
	public static function topics(): array {
		$all = array();
		foreach ( Db::events() as $e ) {
			array_push( $all, ...self::types( $e ), ...self::tags( $e ) );
		}
		$all = array_values( array_unique( $all ) );
		sort( $all );
		return $all;
	}

	/**
	 * Laufende oder nächste Veranstaltung mit öffentlicher Seite. Steht sie „nur mit
	 * Schlagwort“ auf der Website, führt auch nur ihr Schlagwort hin, nicht die Vorlage.
	 */
	public static function event( string $topic ): ?array {
		$topic = self::slug( $topic );
		foreach ( Db::events() as $e ) { // Nach Beginn sortiert.
			if ( Event::is_visible( $e ) && ! Event::is_over( $e ) && '' !== Page::url( $e )
				&& ( in_array( $topic, self::tags( $e ), true ) || ( Event::is_listed( $e ) && in_array( $topic, self::types( $e ), true ) ) ) ) {
				return $e;
			}
		}
		return null;
	}

	/* ---------------------------------------------------------- Weiterleiten */

	/** @return array{url:string,event:?array}|null null: Diesen Kurzlink gibt es nicht. */
	public static function resolve( string $code ): ?array {
		$code = self::name( $code );
		if ( '' === $code ) {
			return null;
		}
		$link = self::get( $code );
		if ( $link && self::URL === $link['kind'] ) {
			return array( 'url' => $link['target'], 'event' => null );
		}
		if ( ! $link && ! in_array( self::slug( $code ), self::topics(), true ) ) {
			return null;
		}
		$event = self::event( $link ? $link['target'] : $code );
		return array( 'url' => $event ? Page::url( $event ) : Page::list_url(), 'event' => $event );
	}

	public static function handle( \WP $wp ): void {
		$code = $wp->query_vars[ self::VAR ] ?? null;
		if ( ! is_string( $code ) || is_admin() ) {
			return;
		}
		$code = self::name( rawurldecode( $code ) );
		$to   = self::resolve( $code );
		if ( ! $to ) {
			$wp->query_vars = array( 'error' => '404' );
			return;
		}
		if ( self::is_visit( $_SERVER ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::count( $code, $to['event'] ? (int) $to['event']['id'] : 0 );
		}
		Live::visit(); // Nicht zwischenspeichern: Das Ziel wechselt mit der nächsten Veranstaltung.
		header( 'X-Robots-Tag: noindex' );
		wp_redirect( $to['url'], 302, 'Leiterrunde Anmeldung' ); // phpcs:ignore WordPress.Security.SafeRedirect -- Ziel hat ein Admin eingetragen.
		exit;
	}

	/** Echter Aufruf durch einen Menschen, soweit erkennbar. */
	public static function is_visit( array $server ): bool {
		$agent = (string) ( $server['HTTP_USER_AGENT'] ?? '' );
		return 'GET' === ( $server['REQUEST_METHOD'] ?? '' ) && '' !== $agent && ! preg_match( self::BOTS, $agent )
			&& ! str_contains( strtolower( ( $server['HTTP_SEC_PURPOSE'] ?? '' ) . ( $server['HTTP_PURPOSE'] ?? '' ) ), 'prefetch' );
	}

	/* ------------------------------------------------------------ Speicherung */

	public static function install( string $collate ): void {
		dbDelta(
			'CREATE TABLE ' . Db::table( 'links' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code varchar(100) NOT NULL,
			kind varchar(10) NOT NULL DEFAULT 'url',
			target text NOT NULL,
			clicks_before bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code)
			) {$collate};"
		);
		dbDelta(
			'CREATE TABLE ' . Db::table( 'link_clicks' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code varchar(100) NOT NULL,
			day varchar(10) NOT NULL,
			event_id bigint(20) unsigned NOT NULL DEFAULT 0,
			clicks bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY code_day (code,day,event_id)
			) {$collate};"
		);
	}

	public static function get( string $code ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'links' ) . ' WHERE code = %s', $code ), ARRAY_A );
	}

	/** @return array<string,array> */
	public static function all(): array {
		global $wpdb;
		return array_column( (array) $wpdb->get_results( 'SELECT * FROM ' . Db::table( 'links' ) . ' ORDER BY code', ARRAY_A ), null, 'code' );
	}

	/** Anlegen oder ändern. Name und Ziel müssen geprüft sein. */
	public static function save( string $code, string $kind, string $target, int $before = 0 ): bool {
		global $wpdb;
		$row = array( 'kind' => $kind, 'target' => $target );
		if ( self::get( $code ) ) {
			return false !== $wpdb->update( Db::table( 'links' ), $row, array( 'code' => $code ) );
		}
		return (bool) $wpdb->insert( Db::table( 'links' ), $row + array( 'code' => $code, 'clicks_before' => $before, 'created_at' => time() ) );
	}

	public static function delete( string $code ): void {
		global $wpdb;
		$wpdb->delete( Db::table( 'links' ), array( 'code' => $code ) );
		$wpdb->delete( Db::table( 'link_clicks' ), array( 'code' => $code ) );
	}

	public static function count( string $code, int $event_id, ?string $day = null ): void {
		global $wpdb;
		$t   = Db::table( 'link_clicks' );
		$key = array( $code, $day ?? Event::today(), $event_id );
		$add = $wpdb->prepare( "UPDATE {$t} SET clicks = clicks + 1 WHERE code = %s AND day = %s AND event_id = %d", $key );
		if ( $wpdb->query( $add ) ) {
			return;
		}
		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->insert( $t, array( 'code' => $key[0], 'day' => $key[1], 'event_id' => $key[2], 'clicks' => 1 ) );
		$wpdb->suppress_errors( $suppress );
		if ( ! $ok ) {
			$wpdb->query( $add ); // Ein paralleler Aufruf hat die Zeile gerade angelegt.
		}
	}

	/** @return array<string,array{total:int,recent:int}> Klicks je Kurzlink, insgesamt und seit $since. */
	public static function totals( string $since ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT code, SUM(clicks) AS total, SUM(CASE WHEN day >= %s THEN clicks ELSE 0 END) AS recent FROM ' . Db::table( 'link_clicks' ) . ' GROUP BY code', $since ), ARRAY_A ) as $r ) {
			$out[ $r['code'] ] = array( 'total' => (int) $r['total'], 'recent' => (int) $r['recent'] );
		}
		return $out;
	}

	/** @return array{days:array<string,int>,events:array<int,int>} */
	public static function stats( string $code ): array {
		global $wpdb;
		$out = array( 'days' => array(), 'events' => array() );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT day, event_id, clicks FROM ' . Db::table( 'link_clicks' ) . ' WHERE code = %s ORDER BY day', $code ), ARRAY_A ) as $r ) {
			$out['days'][ $r['day'] ]                = ( $out['days'][ $r['day'] ] ?? 0 ) + (int) $r['clicks'];
			$out['events'][ (int) $r['event_id'] ] = ( $out['events'][ (int) $r['event_id'] ] ?? 0 ) + (int) $r['clicks'];
		}
		return $out;
	}

	/* ---------------------------------------------------------------- Import */

	/**
	 * Kurzlinks aus YOURLS: die JSON-Ausgabe der API (action=stats) oder Zeilen
	 * „name adresse klicks“, getrennt durch Leerzeichen, Tab, Komma oder Semikolon.
	 *
	 * @return array<int,array{0:string,1:string,2:int}> Name, Ziel und bisherige Klicks, noch ungeprüft.
	 */
	public static function parse( string $text ): array {
		$out  = array();
		$json = json_decode( trim( $text ), true );
		if ( is_array( $json ) ) {
			foreach ( is_array( $json['links'] ?? null ) ? $json['links'] : array() as $l ) {
				if ( is_array( $l ) && is_string( $l['shorturl'] ?? null ) && is_string( $l['url'] ?? null ) ) {
					$out[] = array( basename( (string) wp_parse_url( $l['shorturl'], PHP_URL_PATH ) ), $l['url'], max( 0, (int) ( $l['clicks'] ?? 0 ) ) );
				}
			}
			return $out;
		}
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			if ( preg_match( '~^["\s]*([^\s,;"]+)["\s,;]+(https?://[^\s;"]+?)(?:["\s,;]+(\d+))?["\s,;]*$~i', $line, $m ) ) {
				$out[] = array( $m[1], $m[2], (int) ( $m[3] ?? 0 ) );
			} elseif ( '' !== trim( $line ) ) {
				$out[] = array( trim( $line ), '', 0 );
			}
		}
		return $out;
	}

	/**
	 * @param bool $follow Heißt ein Kurzlink wie ein Schlagwort oder eine Vorlage, folgt er künftig den Veranstaltungen.
	 * @return array{added:int,follow:string[],exists:string[],bad:string[]}
	 */
	public static function import( string $text, bool $follow ): array {
		$res    = array( 'added' => 0, 'follow' => array(), 'exists' => array(), 'bad' => array() );
		$topics = $follow ? self::topics() : array();
		foreach ( self::parse( $text ) as list( $raw, $url, $clicks ) ) {
			$code   = self::name( $raw );
			$target = self::target_url( $url );
			$topic  = in_array( self::slug( $code ), $topics, true );
			if ( '' === $code || ( '' === $target && ! $topic ) ) {
				$res['bad'][] = mb_substr( $raw, 0, 60 );
			} elseif ( self::get( $code ) ) {
				$res['exists'][] = $code;
			} elseif ( self::save( $code, $topic ? self::EVENT : self::URL, $topic ? self::slug( $code ) : $target, $clicks ) ) {
				++$res['added'];
				if ( $topic ) {
					$res['follow'][] = $code;
				}
			} else {
				$res['bad'][] = $code;
			}
		}
		return $res;
	}

	/* -------------------------------------------------------- Statische Datei */

	/** Inhalt der .htaccess für die Kurzdomain. */
	public static function htaccess(): string {
		$name = '^([A-Za-z0-9_-]+)/?$';
		$to   = '' !== (string) get_option( 'permalink_structure' ) ? home_url( '/' . self::BASE . '/$1' ) : home_url( '/?' . self::VAR . '=$1' );
		return "# Kurzlinks: Verwaltung und Statistik in WordPress unter Anmeldungen > Kurzlinks\n"
			. "RewriteEngine On\n"
			. "RewriteRule {$name} {$to} [R=302,L]\n"
			. '# Alles andere zur Website, nur Prüfdateien für das Zertifikat bleiben' . "\n"
			. 'RewriteRule !^\.well-known/ ' . home_url( '/' ) . " [R=302,L]\n";
	}
}
