<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Die Bankverbindung steht nur noch in Nextcloud. Bis 3.20 gab es eine in den Einstellungen. Veranstaltungen,
 * die sie beim Update noch brauchen, behalten sie, bis in Nextcloud ein Konto ausgewählt ist oder sie vorbei sind.
 * Danach wird sie gelöscht. Neue Veranstaltungen bekommen sie nie.
 */
final class OldAccount {

	const OPTION = 'lranm_old_account';
	const KEYS   = array( 'holder' => 'bank_holder', 'iban' => 'bank_iban', 'bic' => 'bank_bic', 'bank' => 'bank_name' );

	/** Beim Update: aus den Einstellungen nehmen. Läuft vor admin_init, also ohne Settings::sanitize(). */
	public static function take_over(): void {
		$s = get_option( Settings::OPTION, array() );
		if ( ! is_array( $s ) || ! array_diff_key( $s, Settings::defaults() ) ) {
			return;
		}
		$account = array_map( static fn( string $k ): string => is_scalar( $s[ $k ] ?? null ) ? (string) $s[ $k ] : '', self::KEYS );
		if ( '' !== $account['iban'] ) {
			$events = array_column( array_filter( Db::events(), array( __CLASS__, 'needed' ) ), 'remote_id' );
			if ( $events ) {
				update_option( self::OPTION, array( 'account' => $account, 'events' => $events ), false );
			}
		}
		update_option( Settings::OPTION, array_intersect_key( $s, Settings::defaults() ) );
	}

	/** @return ?array{holder:string,iban:string,bic:string,bank:string} */
	public static function for_event( array $event ): ?array {
		$o = get_option( self::OPTION );
		return is_array( $o ) && in_array( $event['remote_id'] ?? '', $o['events'], true ) ? $o['account'] : null;
	}

	/** Löschen, sobald es keine Veranstaltung mehr braucht. @return array[] Veranstaltungen, die es noch brauchen. */
	public static function prune(): array {
		$o = get_option( self::OPTION );
		if ( ! is_array( $o ) ) {
			return array();
		}
		$left = array_values( array_filter( Db::events(), static fn( $e ) => in_array( $e['remote_id'], $o['events'], true ) && self::needed( $e ) ) );
		if ( ! $left ) {
			delete_option( self::OPTION );
		} elseif ( count( $left ) !== count( $o['events'] ) ) {
			update_option( self::OPTION, array( 'events' => array_column( $left, 'remote_id' ) ) + $o, false );
		}
		return $left;
	}

	public static function notice(): void {
		$left = self::prune();
		if ( ! $left ) {
			return;
		}
		/* translators: %s: Titel der Veranstaltungen */
		echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( 'Die Bankverbindung steht jetzt nur noch in Nextcloud. Bitte wählt dort in der Veranstaltung unter „Einstellungen → Preise und Bankkonto“ noch ein Konto aus für: %s. Bis dahin sehen Familien bei diesen Veranstaltungen weiter das bisherige Konto der Website. Danach wird es hier gelöscht.', 'leiterrunde-anmeldung' ), implode( ', ', array_column( $left, 'title' ) ) ) ) . '</p></div>';
	}

	/** Kostet etwas, läuft noch und hat kein Konto aus Nextcloud. */
	private static function needed( array $event ): bool {
		if ( 'deleted' === $event['status'] || Event::is_over( $event ) || Event::options( $event )['bank'] ) {
			return false;
		}
		return max( array( (float) $event['fee'], ...array_map( 'floatval', array_column( Event::options( $event )['tickets'], 'price' ) ) ) ) > 0;
	}
}
