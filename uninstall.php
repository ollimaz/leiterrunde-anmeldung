<?php
/**
 * Deinstallation: alle lokalen Daten dieses Plugins entfernen.
 *
 * Tabellen und Optionen der alten Version 1.x (Prefix lra_) bleiben unberührt.
 *
 * @package LeiterrundeAnmeldung
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'lranm_event'" ) as $lranm_post ) { // phpcs:ignore WordPress.DB
	wp_delete_post( (int) $lranm_post, true );
}
foreach ( array( 'events', 'registrations', 'limits', 'notices', 'links', 'link_clicks' ) as $lranm_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}lranm_{$lranm_table}" ); // phpcs:ignore WordPress.DB
}
foreach ( array( 'lranm_settings', 'lranm_db_version', 'lranm_diag', 'lranm_fail_counts', 'lranm_nc_features', 'lranm_changes_cursor', 'lranm_notices', 'lranm_rules_version', 'lranm_terms', 'lranm_privacy', 'lranm_mail_footer', 'lranm_old_account', 'lranm_meetups' ) as $lranm_option ) {
	delete_option( $lranm_option );
}
wp_clear_scheduled_hook( 'lranm_cron' );
wp_unschedule_hook( 'lranm_flyer' );
wp_unschedule_hook( 'lranm_live' );
wp_unschedule_hook( 'lranm_changes' );

$lranm_dir = wp_upload_dir( null, false )['basedir'] . '/lranm-flyer';
foreach ( (array) glob( $lranm_dir . '/*' ) as $lranm_file ) {
	wp_delete_file( $lranm_file );
}
if ( is_dir( $lranm_dir ) ) {
	rmdir( $lranm_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}
