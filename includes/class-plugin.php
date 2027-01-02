<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	public static function boot(): void {
		add_filter( 'cron_schedules', array( Poller::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( Poller::HOOK, array( Poller::class, 'run' ) );
		add_action( Flyer::HOOK, array( Flyer::class, 'run' ) );
		add_action( Changes::HOOK, array( Changes::class, 'run' ) );
		add_action( Live::HOOK, array( Live::class, 'run' ) );
		add_action( 'template_redirect', array( Live::class, 'page' ), 6 );
		add_action( 'init', array( __CLASS__, 'init' ) );
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_filter( 'rest_authentication_errors', array( Rest::class, 'without_login' ), PHP_INT_MAX );
		add_action( 'template_redirect', array( Merge::class, 'maybe_render' ), 1 );
		add_action( 'template_redirect', array( Family::class, 'maybe_render' ), 1 );
		add_action( 'template_redirect', array( Withdrawal::class, 'maybe_render' ), 1 );
		add_action( 'template_redirect', array( Form::class, 'handle_post' ), 5 );
		add_filter( 'wp_privacy_personal_data_exporters', array( Privacy::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( Privacy::class, 'erasers' ) );
		Page::boot();
		Shortlink::boot();
		if ( is_admin() ) {
			Admin::boot();
			ShortlinkAdmin::boot();
		}
	}

	public static function init(): void {
		load_plugin_textdomain( 'leiterrunde-anmeldung', false, dirname( plugin_basename( LRANM_FILE ) ) . '/languages' );
		Form::register();
		EventList::register();
		Map::register();
		Meetups::register();
		Terms::register();
		Page::register();
		Shortlink::register();
		if ( get_option( Db::OPTION ) !== Db::VERSION ) {
			self::install();
		}
		Poller::ensure_scheduled();
	}

	private static function install(): void {
		Db::install();
		if ( version_compare( (string) get_option( Db::OPTION, '0' ), '3.5.0', '<' ) ) {
			Db::settle_mails();
		}
		if ( version_compare( (string) get_option( Db::OPTION, '0' ), '3.20.1', '<' ) ) {
			Db::settle_checks();
		}
		OldAccount::take_over();
		Changes::install();
		// Cron der abgelösten Version 1.x; ihre Tabellen bleiben unangetastet.
		wp_clear_scheduled_hook( 'lra_sync_retry' );
		Page::sync_all();
		flush_rewrite_rules( false ); // Neue Adressen /veranstaltung/, /veranstaltungen/ und /link/.
		update_option( Db::OPTION, Db::VERSION );
	}

	public static function activate(): void {
		Page::register();
		Shortlink::register();
		self::install();
		Poller::ensure_scheduled();
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( Poller::HOOK );
		wp_unschedule_hook( Flyer::HOOK );
		wp_unschedule_hook( Live::HOOK );
		wp_unschedule_hook( Changes::HOOK );
		unregister_post_type( Page::TYPE );
		delete_option( 'rewrite_rules' ); // WordPress baut die Regeln ohne unsere neu auf.
	}
}
