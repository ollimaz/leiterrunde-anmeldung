<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ticketarten eines Events. Der Preis hier dient nur der Anzeige vor dem
 * Absenden; verbindlich ist, was Nextcloud in der Antwort nennt.
 */
final class Ticket {

	const REGULAR = 'regular';
	const SIBLING = 'sibling';
	const MEMBER  = 'member';

	/** Alle Ticketarten: id => [label, price]. „regular“ gibt es immer. */
	public static function all( array $event ): array {
		$out = array( self::REGULAR => array( 'label' => __( 'Regulär', 'leiterrunde-anmeldung' ), 'price' => (float) $event['fee'] ) );
		foreach ( Event::options( $event )['tickets'] as $t ) {
			$defaults = array(
				self::SIBLING => __( 'Weiteres Geschwisterkind', 'leiterrunde-anmeldung' ),
				self::MEMBER  => __( 'Mitglied', 'leiterrunde-anmeldung' ),
			);
			$out[ $t['id'] ] = array( 'label' => '' !== $t['label'] ? $t['label'] : ( $defaults[ $t['id'] ] ?? $t['id'] ), 'price' => (float) $t['price'] );
		}
		return $out;
	}

	/** Ticketarten, die jede und jeder frei wählen darf. */
	public static function free_choice( array $event ): array {
		return array_diff_key( self::all( $event ), array_flip( array( self::REGULAR, self::SIBLING, self::MEMBER ) ) );
	}

	public static function label( array $event, string $id ): string {
		$all = self::all( $event );
		return ( $all[ $id ] ?? $all[ self::REGULAR ] )['label'];
	}

	/**
	 * Günstigstes Ticket, das dieser Person zusteht.
	 *
	 * @param bool $further Ein Geschwisterkind ist schon angemeldet oder steht vorher in der Liste.
	 */
	public static function pick( array $event, array $person, bool $further ): string {
		$all = self::all( $event );
		if ( '' !== $person['choice'] && isset( self::free_choice( $event )[ $person['choice'] ] ) ) {
			return $person['choice'];
		}
		$best = self::REGULAR;
		$may  = array( self::SIBLING => $further, self::MEMBER => 'no' !== $person['member'] );
		foreach ( array_keys( array_filter( $may ) ) as $id ) {
			if ( isset( $all[ $id ] ) && $all[ $id ]['price'] < $all[ $best ]['price'] ) {
				$best = $id;
			}
		}
		return $best;
	}

	public static function money( float $price ): string {
		return $price > 0 ? number_format( $price, 2, ',', '.' ) . ' €' : __( 'kostenlos', 'leiterrunde-anmeldung' );
	}
}
