<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hält Listen und Seiten der Veranstaltungen aktuell.
 *
 * Nextcloud meldet Änderungen selbst. Kommen keine Meldungen an (Notices), gleicht als Rückfall jeder Besuch höchstens einmal je
 * Minute im Hintergrund ab, statt auf den Cron zu warten. Seiten-Caches werden umgangen und
 * nach Änderungen geleert.
 */
final class Live {

	const HOOK     = 'lranm_live';
	const INTERVAL = 60;
	const BUDGET   = 20; // Sekunden je Abgleich.

	private static bool $visited = false;

	/** Seiten mit unseren Inhalten nicht zwischenspeichern. Läuft vor der Ausgabe. */
	public static function page(): void {
		if ( is_singular( Page::TYPE ) || is_post_type_archive( Page::TYPE ) ) {
			self::visit();
		}
	}

	/** Beim Anzeigen von Veranstaltungen aufrufen. */
	public static function visit(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
		if ( self::$visited ) {
			return;
		}
		self::$visited = true;
		if ( self::due() ) {
			add_action( 'shutdown', array( __CLASS__, 'background' ), PHP_INT_MAX );
		}
	}

	/** true höchstens einmal je Minute. */
	public static function due(): bool {
		$key = 'lranm_live' . Db::$suffix;
		if ( ! Settings::sync_url() || get_transient( $key ) || ! Notices::due() ) {
			return false;
		}
		set_transient( $key, 1, self::INTERVAL );
		return true;
	}

	/** Nach der Antwort an den Browser abgleichen, damit niemand darauf wartet. */
	public static function background(): void {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} else {
			wp_schedule_single_event( time(), self::HOOK );
			spawn_cron();
			return;
		}
		self::run();
	}

	public static function run(): void {
		$start = time();
		foreach ( Db::events() as $event ) {
			if ( time() - $start > self::BUDGET || in_array( Flyer::refresh( $event, true ), array( 'error', 'unsupported' ), true ) ) {
				break;
			}
		}
	}

	/** In Nextcloud gelöscht: Seite, Liste und Flyer sofort entfernen. */
	public static function remove( array $event ): void {
		Flyer::remove( $event );
		Db::event_set_deleted( $event['remote_id'] );
		Page::sync( $event['remote_id'] );
		self::purge();
	}

	/** Verbreitete Seiten-Caches leeren; die Liste kann auf jeder Seite stehen. */
	public static function purge(): void {
		foreach ( array( 'rocket_clean_domain', 'w3tc_flush_all', 'wp_cache_clear_cache', 'wpfc_clear_all_cache', 'wpo_cache_flush', 'sg_cachepress_purge_cache' ) as $f ) {
			if ( function_exists( $f ) ) {
				$f();
			}
		}
		foreach ( array( 'litespeed_purge_all', 'cache_enabler_clear_complete_cache', 'breeze_clear_all_cache', 'wphb_clear_page_cache', 'rt_nginx_helper_purge_all', 'lranm_purge' ) as $hook ) {
			do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		}
	}
}
