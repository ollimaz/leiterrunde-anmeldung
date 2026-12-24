<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Strikte Prüfung der Browser-Eingaben. Nur bekannte Felder kommen weiter. */
final class Input {

	const MAX_BODY = 65536;
	const MAX_DATA = 16384;

	const LIMITS = array(
		'first_name'      => 127,
		'last_name'       => 127,
		'name'            => 255,
		'email'           => 191,
		'phone'           => 100,
		'mobile'          => 100,
		'street'          => 255,
		'house_number'    => 30,
		'zip'             => 20,
		'city'            => 255,
		'emergency_name'  => 255,
		'emergency_phone' => 100,
	);

	public static function is_date( $v ): bool {
		if ( ! is_string( $v ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/** Skalaren Text säubern. null bei falschem Typ, ungültigem UTF-8 oder Überlänge. */
	public static function text( $v, int $max ): ?string {
		if ( null === $v ) {
			return '';
		}
		if ( ! is_string( $v ) && ! is_int( $v ) && ! is_float( $v ) ) {
			return null;
		}
		$v = (string) $v;
		if ( strlen( $v ) > 4 * $max + 64 || ! mb_check_encoding( $v, 'UTF-8' ) ) {
			return null;
		}
		$v = trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\s]+/u', ' ', $v ) );
		return mb_strlen( $v ) > $max ? null : $v;
	}

	public static function has_link( string $v ): bool {
		return 1 === preg_match( '/[:\/\\\\@<>{}]|[\p{L}\d]\.[a-z]{2,}/u', $v );
	}

	/** @return array{0:array,1:array} [Werte, Fehler] */
	public static function child( array $in ): array {
		$err = array();
		$out = array();
		foreach ( array( 'first_name', 'last_name' ) as $k ) {
			$v = self::text( $in[ 'child_' . $k ] ?? null, self::LIMITS[ $k ] );
			if ( null === $v || '' === $v || ! preg_match( '/\p{L}/u', $v ) ) {
				$err[ 'child_' . $k ] = __( 'Bitte ausfüllen.', 'leiterrunde-anmeldung' );
			} elseif ( self::has_link( $v ) ) {
				// Der Name steht in E-Mails. Links darin wären ein Spam-Versandweg.
				$err[ 'child_' . $k ] = __( 'Bitte nur den Namen eingeben.', 'leiterrunde-anmeldung' );
			}
			$out[ $k ] = (string) $v;
		}
		$b = $in['child_birthdate'] ?? null;
		if ( ! self::is_date( $b ) || $b > Event::today() || $b < '1900-01-01' ) {
			$err['child_birthdate'] = __( 'Bitte ein gültiges Geburtsdatum angeben.', 'leiterrunde-anmeldung' );
			$b                      = '';
		}
		$out['birthdate'] = $b;
		return array( $out, $err );
	}

	/** Leerzeichen, Bindestriche und Kleinschreibung verzeihen. null = unplausibel. */
	public static function code( $v ): ?string {
		if ( ! is_string( $v ) || strlen( $v ) > 64 ) {
			return null;
		}
		$v = strtoupper( (string) preg_replace( '/[\s\p{Pd}\p{Zs}\p{Cf}]+/u', '', $v ) );
		return preg_match( '/^[A-Z0-9]{8}$/D', $v ) ? $v : null;
	}

	/**
	 * Mitgliedschaft und frei wählbare Ticketart einer Person.
	 *
	 * @return array{0:array,1:array} [array{member,number,group,choice}, Fehler]
	 */
	public static function person( array $in, array $event ): array {
		$err    = array();
		$out    = array( 'member' => 'no', 'number' => '', 'group' => '', 'choice' => '' );
		$o      = Event::options( $event );
		$choice = is_string( $in['ticket'] ?? null ) ? $in['ticket'] : '';
		if ( isset( Ticket::free_choice( $event )[ $choice ] ) ) {
			$out['choice'] = $choice;
		}
		$member = is_string( $in['member'] ?? null ) ? $in['member'] : 'no';
		if ( ! Event::asks_member( $event ) || ! in_array( $member, array_filter( array( $o['own_list'] ? 'own' : '', $o['groups'] ? 'partner' : '' ) ), true ) ) {
			return array( $out, $err );
		}
		$out['member'] = $member;
		$number        = self::text( $in['member_number'] ?? null, 50 );
		if ( null === $number || ! preg_match( '/[\p{L}\d]/u', $number ) ) {
			$err['member_number'] = __( 'Bitte die Mitgliedsnummer eingeben.', 'leiterrunde-anmeldung' );
		}
		$out['number'] = (string) $number;
		if ( 'partner' === $member ) {
			$group = is_string( $in['membership_group'] ?? null ) ? trim( $in['membership_group'] ) : '';
			if ( 1 === count( $o['groups'] ) ) {
				$group = $o['groups'][0];
			}
			if ( ! in_array( $group, $o['groups'], true ) ) {
				$err['membership_group'] = __( 'Bitte einen Verein auswählen.', 'leiterrunde-anmeldung' );
			} else {
				$out['group'] = $group;
			}
		}
		return array( $out, $err );
	}

	/**
	 * Zusatzfelder des Events prüfen.
	 *
	 * @param array $fields Die Felder dieses Bildschirms.
	 * @return array{0:array,1:array} [Werte, Fehler]
	 */
	public static function fields( array $in, array $fields ): array {
		$err  = array();
		$raw  = is_array( $in['fields'] ?? null ) ? $in['fields'] : array();
		$data = array();
		foreach ( $fields as $f ) {
			$v = self::field( $f, $raw[ $f['key'] ] ?? null );
			if ( null === $v ) {
				$err[ 'fields_' . $f['key'] ] = __( 'Bitte diese Angabe prüfen.', 'leiterrunde-anmeldung' );
			} elseif ( '' === $v && $f['required'] ) {
				$err[ 'fields_' . $f['key'] ] = __( 'Bitte ausfüllen.', 'leiterrunde-anmeldung' );
			} elseif ( '' !== $v ) {
				$data[ $f['key'] ] = $v;
			}
		}
		return array( $data, $err );
	}

	public static function data_too_long( array $data ): bool {
		return strlen( (string) wp_json_encode( (object) $data ) ) > self::MAX_DATA;
	}

	/**
	 * Angaben zur sorgeberechtigten Person.
	 *
	 * @param string[] $keys     Felder dieses Bildschirms.
	 * @param string[] $required Pflichtfelder davon.
	 * @return array{0:array,1:array} [Werte, Fehler]
	 */
	public static function guardian( array $in, array $keys, array $required ): array {
		$err = array();
		$out = array();
		foreach ( $keys as $k ) {
			$v = self::text( $in[ 'guardian_' . $k ] ?? null, self::LIMITS[ $k ] );
			if ( null === $v ) {
				$err[ 'guardian_' . $k ] = __( 'Diese Angabe ist zu lang oder ungültig.', 'leiterrunde-anmeldung' );
			} elseif ( '' === $v && in_array( $k, $required, true ) ) {
				$err[ 'guardian_' . $k ] = __( 'Bitte ausfüllen.', 'leiterrunde-anmeldung' );
			} elseif ( '' !== $v && 'email' === $k && ! is_email( $v ) ) {
				$err['guardian_email'] = __( 'Bitte eine gültige E-Mail-Adresse angeben.', 'leiterrunde-anmeldung' );
			} elseif ( '' !== $v && 'mobile' === $k && ! self::is_phone( $v ) ) {
				$err[ 'guardian_' . $k ] = __( 'Bitte eine gültige Telefonnummer angeben.', 'leiterrunde-anmeldung' );
			}
			$out[ $k ] = (string) $v;
		}
		return array( $out, $err );
	}

	/**
	 * Notfallkontakte. Leere Zeilen entfallen, halb ausgefüllte sind ein Fehler.
	 *
	 * Zeilen mit ref sind in Nextcloud gespeichert und im Formular nicht änderbar.
	 *
	 * @param array<int,array{name:string,phone:string,ref?:string}> $rows Zeilen des Bildschirms.
	 * @param bool $required Mindestens ein Kontakt.
	 * @param int  $drop     Diese Zeile fällt weg.
	 * @return array{0:array<int,array{name:string,phone:string,ref?:string}>,1:array} [Kontakte, Fehler]
	 */
	public static function contacts( array $in, array $rows, bool $required, int $drop = -1 ): array {
		$required = $required && ! array_column( $rows, 'ref' );
		$err = array();
		$out = array();
		foreach ( $rows as $i => $stored ) {
			if ( $i === $drop ) {
				continue;
			}
			if ( isset( $stored['ref'] ) ) {
				$out[] = $stored;
				continue;
			}
			$row = array();
			$bad = array();
			foreach ( array( 'name', 'phone' ) as $k ) {
				$v = self::text( $in[ "emergency_{$k}_{$i}" ] ?? null, self::LIMITS[ 'emergency_' . $k ] );
				if ( null === $v ) {
					$bad[ $k ] = __( 'Diese Angabe ist zu lang oder ungültig.', 'leiterrunde-anmeldung' );
				} elseif ( '' !== $v && 'phone' === $k && ! self::is_phone( $v ) ) {
					$bad[ $k ] = __( 'Bitte eine gültige Telefonnummer angeben.', 'leiterrunde-anmeldung' );
				}
				$row[ $k ] = (string) $v;
			}
			if ( ! $bad && '' === $row['name'] . $row['phone'] && ( ! $required || $i > 0 ) ) {
				continue;
			}
			foreach ( $row as $k => $v ) {
				if ( '' === $v ) {
					$bad += array( $k => __( 'Bitte ausfüllen.', 'leiterrunde-anmeldung' ) );
				}
			}
			foreach ( $bad as $k => $text ) {
				$err[ "emergency_{$k}_{$i}" ] = $text;
			}
			$out[] = $row;
		}
		return array( $out, $err );
	}

	private static function is_phone( string $v ): bool {
		return 1 === preg_match( '/^\+?[0-9 ()\/.\-]+$/D', $v ) && strlen( (string) preg_replace( '/\D/', '', $v ) ) >= 5;
	}

	private static function field( array $f, $raw ): ?string {
		if ( 'checkbox' === $f['type'] ) {
			return in_array( $raw, array( true, 1, '1', 'on' ), true ) ? '1' : '';
		}
		$v = self::text( $raw, 'textarea' === $f['type'] ? 4000 : 1000 );
		if ( null === $v || '' === $v ) {
			return $v;
		}
		switch ( $f['type'] ) {
			case 'select':
				return in_array( $v, $f['options'], true ) ? $v : null;
			case 'number':
				$v = str_replace( ',', '.', $v );
				return is_numeric( $v ) ? $v : null;
			case 'date':
				return self::is_date( $v ) ? $v : null;
			case 'email':
				return is_email( $v ) ? $v : null;
			case 'tel':
				return self::is_phone( $v ) ? $v : null;
		}
		return $v;
	}
}
