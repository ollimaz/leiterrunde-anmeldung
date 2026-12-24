<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gleitendes Zeitfenster. Eigene Tabelle statt Transients, weil Transients
 * nicht atomar zählen und parallele Anfragen das Limit umgehen könnten.
 * Gespeichert werden nur Hashes.
 *
 * phpcs:disable WordPress.DB
 */
final class RateLimiter {

	/**
	 * Treffer verbuchen. false = Limit erreicht (Treffer zählt dann nicht).
	 *
	 * @param array<int,array{0:string,1:int,2:int}> $rules [Schlüssel, Maximum, Fenster in Sekunden].
	 */
	public static function hit( array $rules, ?int $now = null ): bool {
		global $wpdb;
		$now = $now ?? time();
		$t   = Db::table( 'limits' );
		$ids = array();
		$ok  = true;
		foreach ( $rules as $rule ) {
			list( $key, $max, $window ) = $rule;
			$bucket = Crypto::hash( 'limit', $key );
			// Erst eintragen, dann zählen: Parallele Anfragen sehen sich gegenseitig.
			if ( ! $wpdb->insert( $t, array( 'bucket' => $bucket, 'hit_at' => $now ) ) ) {
				$ok = false; // Im Zweifel ablehnen.
				break;
			}
			$ids[] = (int) $wpdb->insert_id;
			$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE bucket = %s AND hit_at > %d", $bucket, $now - $window ) );
			if ( $count > $max ) {
				$ok = false;
				break;
			}
		}
		if ( ! $ok ) {
			foreach ( $ids as $id ) {
				$wpdb->delete( $t, array( 'id' => $id ) );
			}
		}
		return $ok;
	}

	/** Den jüngsten Treffer je Schlüssel zurücknehmen, wenn der Versuch an uns gescheitert ist und nicht an der Person. */
	public static function undo( string ...$keys ): void {
		global $wpdb;
		$t = Db::table( 'limits' );
		foreach ( $keys as $key ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE bucket = %s ORDER BY id DESC LIMIT 1", Crypto::hash( 'limit', $key ) ) );
			$wpdb->delete( $t, array( 'id' => $id ) );
		}
	}
}
