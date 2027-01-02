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

	/**
	 * Was Mitglieder oder Geschwister gegenüber dem regulären Preis sparen, sonst 0.
	 * Frei wählbare Tickets sind ein anderes Angebot und keine Ermäßigung.
	 */
	public static function saving( array $event, string $id ): float {
		$all = self::all( $event );
		if ( ! isset( $all[ $id ] ) || ! in_array( $id, array( self::SIBLING, self::MEMBER ), true ) ) {
			return 0.0;
		}
		return max( 0.0, round( $all[ self::REGULAR ]['price'] - $all[ $id ]['price'], 2 ) );
	}

	/** Preis als HTML: bei einer Ermäßigung steht der reguläre Preis durchgestrichen davor. */
	public static function price_html( array $event, string $id ): string {
		$all = self::all( $event );
		$new = esc_html( self::money( $all[ $id ]['price'] ) );
		return self::saving( $event, $id ) > 0
			? '<del class="lranm-was"><span class="lranm-sr">' . esc_html__( 'statt', 'leiterrunde-anmeldung' ) . ' </span>' . esc_html( self::money( $all[ self::REGULAR ]['price'] ) ) . '</del> ' . $new
			: $new;
	}

	/** „20 € günstiger“ als HTML oder leer. */
	public static function saving_html( array $event, string $id ): string {
		$saving = self::saving( $event, $id );
		if ( $saving <= 0 ) {
			return '';
		}
		$amount = str_replace( ',00 ', ' ', self::money( $saving ) );
		/* translators: %s: Betrag, zum Beispiel „20 €“ */
		return '<small class="lranm-saving">' . esc_html( sprintf( __( '%s günstiger', 'leiterrunde-anmeldung' ), $amount ) ) . '</small>';
	}

	public static function money( float $price ): string {
		return $price > 0 ? number_format( $price, 2, ',', '.' ) . ' €' : __( 'kostenlos', 'leiterrunde-anmeldung' );
	}
}
