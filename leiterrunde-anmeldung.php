<?php
/**
 * Plugin Name:       Leiterrunde Anmeldung
 * Description:       Öffentliche Anmeldung zu Veranstaltungen aus den Nextcloud-Apps „leiterrunde“ und „leiterrunde_veranstaltungen“. Nextcloud ist führend; WordPress zeigt Formulare, versendet E-Mails und leitet signierte Anfragen weiter.
 * Version:           3.12.2
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Author:            Kolpingjugend Christ-König
 * License:           GPL-2.0-or-later
 * Text Domain:       leiterrunde-anmeldung
 * Domain Path:       /languages
 *
 * @package LeiterrundeAnmeldung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Version 1.x (Prefix LRA_) nutzt dieselbe REST-Route. Nie parallel laufen.
if ( defined( 'LRA_VERSION' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Leiterrunde Anmeldung 2.x ist inaktiv, weil noch die alte Version 1.x aktiv ist. Bitte zuerst die alte Version deaktivieren.', 'leiterrunde-anmeldung' ) . '</p></div>';
		}
	);
	return;
}

define( 'LRANM_VERSION', '3.12.2' );
define( 'LRANM_FILE', __FILE__ );
define( 'LRANM_DIR', plugin_dir_path( __FILE__ ) );
define( 'LRANM_URL', plugin_dir_url( __FILE__ ) );

require_once LRANM_DIR . 'includes/hmac.php';

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'LeiterrundeAnmeldung\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$name = strtolower( preg_replace( '/(?<!^)[A-Z]/', '-$0', substr( $class, strlen( $prefix ) ) ) );
		$file = LRANM_DIR . 'includes/class-' . $name . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( LeiterrundeAnmeldung\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( LeiterrundeAnmeldung\Plugin::class, 'deactivate' ) );
LeiterrundeAnmeldung\Plugin::boot();
