<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lebenszyklus-Mails (Klartext). Der Bestätigungscode kommt immer von Nextcloud.
 *
 * Versandstatus je Mailart: 0 = offen, 1 = in Arbeit, 2 = versendet.
 */
final class Mailer {

	const MAX_ATTEMPTS = 8;
	const LEASE        = HOUR_IN_SECONDS;
	/** So lange wartet die Bestätigung auf Geschwister, wenn sie erst nach der Anmeldung kommt. */
	const GATHER       = 10 * MINUTE_IN_SECONDS;
	/** Die erste dieser Mails bringt Teilnahmebedingungen und Datenschutzhinweise mit. */
	const FIRST        = array( 'pending', 'waitlist', 'confirmed' );

	/** Hinweis am Ende aller E-Mails an Familien, vom Team in Nextcloud geändert. */
	const FOOTER       = 'lranm_mail_footer';

	/** Warum die letzte E-Mail nicht hinausging, für die Diagnose. */
	private static string $error = '';
	/** Nextcloud antwortet nicht oder der Versand klappt nicht: Prüf-Mails erst im nächsten Lauf weiter. */
	private static bool $pause = false;

	/** @throws \InvalidArgumentException Bei ungültigen Daten. */
	public static function receive_footer( $v ): void {
		if ( ! is_string( $v ) || strlen( $v ) > 10000 || ! mb_check_encoding( $v, 'UTF-8' ) ) {
			throw new \InvalidArgumentException( 'mail_footer' );
		}
		update_option( self::FOOTER, trim( (string) preg_replace( '/[^\P{Cc}\n\t]/u', '', $v ) ), false );
	}

	private static function footer(): string {
		$own = (string) get_option( self::FOOTER, '' );
		return '' !== $own ? $own : __( 'Diese E-Mail ist nur für die angeschriebene Familie bestimmt und enthält persönliche Daten. Falls du sie irrtümlich bekommen hast, sag uns bitte kurz Bescheid und lösche sie.', 'leiterrunde-anmeldung' );
	}

	/** Alle fälligen Mails einer Anmeldung senden. */
	public static function dispatch( string $reg_id ): void {
		foreach ( array( 'rejected', 'pending', 'waitlist', 'confirmed', 'cancelled', 'paid', 'changed', 'check', 'merge' ) as $type ) {
			$row = Db::reg( $reg_id );
			if ( $row && self::wanted( $type, $row ) && (int) $row['mail_next_at'] <= time() ) {
				'check' === $type ? self::send_check( $row ) : self::send_once( $type, $row );
			}
		}
	}

	/** Fällige Mails senden, neue Anmeldungen und Änderungen gleichermaßen. */
	public static function dispatch_due( int $until ): void {
		self::$pause = false;
		foreach ( Db::regs_mail_due( time(), 50 ) as $row ) {
			if ( time() > $until ) {
				break;
			}
			self::dispatch( $row['reg_id'] );
		}
		foreach ( Family::enabled() ? Db::events() : array() as $event ) {
			$from = Event::check_from( $event );
			foreach ( null === $from ? array() : Db::regs_check_due( $event['remote_id'], $from, time(), 50 ) as $row ) {
				if ( time() > $until || self::$pause ) {
					return;
				}
				self::dispatch( $row['reg_id'] );
			}
		}
	}

	private static function wanted( string $type, array $row ): bool {
		if ( 2 === (int) $row[ 'mail_' . $type ] || 'deleted' === $row['status'] ) {
			return false;
		}
		switch ( $type ) {
			case 'pending':
				return 'pending' === $row['status'] && ! (int) $row['waitlisted'];
			case 'waitlist':
				return 'pending' === $row['status'] && (int) $row['waitlisted'];
			case 'confirmed':
				return 'active' === $row['status'];
			case 'cancelled':
				return 'cancelled' === $row['status'];
			case 'rejected':
				return (int) $row['reject_at'] > 0 && in_array( $row['status'], array( 'active', 'pending' ), true );
			case 'paid':
				return 'active' === $row['status'] && 'paid' === $row['payment_state'];
			case 'changed':
				return in_array( $row['status'], array( 'active', 'pending' ), true ) && null !== $row['change_from'] && (int) $row['change_due_at'] <= time();
			case 'check':
				// Wer sich erst danach angemeldet hat, hat die Daten gerade erst eingegeben.
				$event = 'active' === $row['status'] && Family::enabled() ? Db::event( $row['event_remote_id'] ) : null;
				$from  = $event ? Event::check_from( $event ) : null;
				return null !== $from && (int) $row['created_at'] <= $from;
			default:
				return null !== $row['merge_enc'];
		}
	}

	/** Stand aus Nextcloud holen. null, wenn es die Anmeldung dort nicht mehr gibt oder Nextcloud nicht antwortet. */
	private static function current( array $row, bool $apply = true ): ?array {
		if ( self::$pause ) {
			return null;
		}
		$fresh       = Registrar::refresh( $row, $apply );
		self::$pause = null === $fresh;
		return $fresh && 'deleted' !== $fresh['status'] ? $fresh : null;
	}

	/**
	 * „Stimmen eure Daten noch?“: höchstens eine je Familie und Veranstaltung, und nur, wenn Nextcloud
	 * die Anmeldung gerade als bestätigt kennt.
	 *
	 * Ein Fehler beim Versand heißt nicht sicher, dass nichts ankam. Deshalb gilt sie schon vor dem
	 * Versand als verschickt und wird nie wiederholt: Lieber fehlt eine Erinnerung, als dass sie mehrmals kommt.
	 */
	private static function send_check( array $row ): void {
		$family = array_filter( Db::regs_by_event( $row['event_remote_id'] ), static fn( $r ) => mb_strtolower( $r['email'] ) === mb_strtolower( $row['email'] ) );
		if ( array_filter( $family, static fn( $r ) => 0 !== (int) $r['mail_check'] ) ) {
			Db::reg_claim( $row['reg_id'], 'mail_check', 0, 2 );
			return;
		}
		$rows = array();
		foreach ( $family as $r ) {
			$r = self::wanted( 'check', $r ) ? self::current( $r ) : null;
			if ( self::$pause ) {
				return;
			}
			if ( $r && self::wanted( 'check', $r ) ) {
				$rows[ $r['reg_id'] ] = $r;
			}
		}
		// Wer die erste Zeile bekommt, verschickt; ein zweiter Lauf zur selben Zeit geht leer aus.
		if ( ! $rows || ! Db::reg_claim( (string) array_key_first( $rows ), 'mail_check', 0, 2 ) ) {
			return;
		}
		foreach ( $rows as $id => $r ) {
			Db::reg_claim( (string) $id, 'mail_check', 0, 2 );
		}
		$event = Db::event( $row['event_remote_id'] );
		if ( $event && self::send( 'check', array_values( $rows ), $event ) ) {
			Diagnostics::success( 'mail' );
			return;
		}
		self::$pause = true;
		Diagnostics::failure( 'mail', 'mail_check', 0, self::failed(), $row['ref'] );
	}

	private static function failed(): string {
		return 'wp_mail_failed' . ( '' !== self::$error ? ': ' . self::$error : '' );
	}

	private static function send_once( string $type, array $row ): void {
		$column = 'mail_' . $type;
		$id     = $row['reg_id'];
		if ( in_array( $type, array( 'cancelled', 'paid' ), true ) && ! Settings::get( $column ) ) {
			Db::reg_claim( $id, $column, (int) $row[ $column ], 2 );
			return;
		}
		$event = Db::event( $row['event_remote_id'] );
		if ( 'rejected' === $type && ( ! $event || Event::is_over( $event ) ) ) {
			Db::reg_claim( $id, $column, (int) $row[ $column ], 2 );
			return;
		}
		if ( 'changed' === $type && ( ! Settings::get( $column ) || ! $event || Event::is_over( $event ) || ! ( Changes::event_lines( $row, $event ) || Changes::reg_lines( $row, $event ) ) ) ) {
			// Abgeschaltet, vorbei oder inzwischen wieder wie vorher.
			Db::reg_update( $id, array( $column => 0, 'change_from' => null ) );
			return;
		}
		if ( 'changed' === $type ) {
			// Alles andere haben die Änderungen aus Nextcloud schon gebracht, nur Löschungen stehen dort nicht.
			$row = self::current( $row, false );
			if ( ! $row || ! self::wanted( $type, $row ) ) {
				return;
			}
		}
		// Abgelaufene Reservierung eines abgebrochenen Prozesses freigeben.
		if ( 1 === (int) $row[ $column ] && ! Db::reg_claim( $id, $column, 1, 0 ) ) {
			return;
		}
		if ( ! Db::reg_claim( $id, $column, 0, 1 ) ) {
			return;
		}
		Db::reg_update( $id, array( 'mail_next_at' => time() + self::LEASE ) );
		// Geschwister derselben Buchung mit gleichem Stand kommen in dieselbe Mail.
		$rows = array( $row );
		$others = 'merge' === $type ? array() : Db::regs_by_booking( $row['booking_id'] );
		if ( 'confirmed' === $type ) {
			// Eine Mail je Familie, auch bei getrennt angemeldeten Geschwistern.
			$others = array_filter( Db::regs_by_event( $row['event_remote_id'] ), static fn( $r ) => mb_strtolower( $r['email'] ) === mb_strtolower( $row['email'] ) );
		}
		foreach ( $others as $other ) {
			if ( $other['reg_id'] !== $id && self::wanted( $type, $other ) && 0 === (int) $other[ $column ]
				// Abgelehnt und storniert sind zwei verschiedene Mails.
				&& ( 'cancelled' !== $type || (int) $other['declined'] === (int) $row['declined'] )
				// Eine wartende Bestätigung kommt gleich mit, eine nach einem Fehler erst wieder zu ihrer Zeit.
				&& ( (int) $other['mail_next_at'] <= time() || ( 'confirmed' === $type && 0 === (int) $other['mail_attempts'] ) )
				&& Db::reg_claim( $other['reg_id'], $column, 0, 1 ) ) {
				Db::reg_update( $other['reg_id'], array( 'mail_next_at' => time() + self::LEASE ) );
				$rows[] = $other;
			}
		}
		usort( $rows, static fn( $a, $b ) => (int) $a['id'] <=> (int) $b['id'] );

		$sent = $event && self::send( $type, $rows, $event );
		if ( $sent ) {
			$update = array( $column => 2, 'mail_attempts' => 0, 'mail_next_at' => 0 );
			if ( 'merge' === $type ) {
				$update['merge_enc'] = null;
			} elseif ( 'changed' === $type ) {
				$update = array( $column => 0, 'change_from' => null ) + $update;
			}
			if ( in_array( $type, self::FIRST, true ) ) {
				$update['documents'] = null;
			}
			foreach ( $rows as $r ) {
				// Dass schon bezahlt ist, steht dann in der Bestätigung.
				Db::reg_update( $r['reg_id'], $update + ( 'confirmed' === $type && 'paid' === $r['payment_state'] ? array( 'mail_paid' => 2 ) : array() ) );
			}
			Diagnostics::success( 'mail' );
			return;
		}
		$give = false;
		foreach ( $rows as $r ) {
			$n    = (int) $r['mail_attempts'] + 1;
			$last = $n >= self::MAX_ATTEMPTS;
			$give = $give || $last;
			$back = array( $column => $last ? 2 : 0, 'mail_attempts' => $last ? 0 : $n, 'mail_next_at' => $last ? 0 : time() + Registrar::backoff( $n ) );
			if ( $last && 'merge' === $type ) {
				$back['merge_enc'] = null;
			} elseif ( $last && 'changed' === $type ) {
				$back = array( $column => 0, 'change_from' => null ) + $back;
			}
			Db::reg_update( $r['reg_id'], $back );
		}
		Diagnostics::failure( $give ? 'lost' : 'mail', 'mail_' . $type, 0, $give ? 'gave_up' : self::failed(), $row['ref'] );
	}

	private static function send( string $type, array $rows, array $event ): bool {
		$row  = $rows[0];
		$vars = self::vars( $rows, $event );
		if ( 'merge' === $type ) {
			$token = Crypto::decrypt( (string) $row['merge_enc'] );
			if ( null === $token ) {
				return false;
			}
			$vars['{link}'] = Merge::link( $token );
		}
		$files = array();
		if ( in_array( $type, self::FIRST, true ) ) {
			list( $vars['{bedingungen}'], $files ) = self::documents( $rows );
		}
		if ( 'cancelled' === $type && (int) $row['declined'] ) {
			$type = 'declined';
		}
		$tpl = self::template( $type );
		$own = 'confirmed' === $type ? Event::options( $event )['mail'] : null;
		if ( $own ) {
			$tpl  = array( 'subject' => $own['subject'], 'body' => self::complete( $own['body'] ) );
			$vars = array_map( 'trim', $vars ); // Abstände bestimmt hier der Text des Teams.
		}
		/**
		 * Vorlage anpassen.
		 *
		 * @param array  $tpl  subject und body mit Platzhaltern.
		 * @param string $type pending | waitlist | confirmed | cancelled | declined | rejected | paid | changed | check | merge.
		 */
		$tpl = (array) apply_filters( 'lranm_mail_template', $tpl, $type );
		$body = strtr( (string) $tpl['body'], $vars );
		// Leere Angaben, zum Beispiel ohne Beitrag, sollen keine Lücke lassen.
		return self::mail( $row['email'], strtr( (string) $tpl['subject'], $vars ), $own ? (string) preg_replace( "/\n{3,}/", "\n\n", $body ) : $body, $files );
	}

	/**
	 * Teilnahmebedingungen in der Fassung, der die Familie zugestimmt hat, und der Link zu den Datenschutzhinweisen.
	 *
	 * @return array{0:string,1:array<string,string>} Absatz für die Mail, Anhänge als Dateiname => Inhalt.
	 */
	private static function documents( array $rows ): array {
		$name  = __( 'Teilnahmebedingungen', 'leiterrunde-anmeldung' );
		$texts = array();
		$lines = array();
		foreach ( $rows as $r ) {
			$d = json_decode( (string) $r['documents'], true );
			if ( ! is_array( $d ) ) {
				continue; // Von Hand eingetragen, ältere App oder schon verschickt.
			}
			if ( '' !== $d['terms_url'] ) {
				$lines[ $name . ': ' . $d['terms_url'] ] = 1;
			} elseif ( '' !== $d['terms_text'] ) {
				$texts[ $d['terms_text'] ] = 1;
			}
			if ( '' !== $d['privacy_url'] ) {
				$lines[ __( 'Datenschutzhinweise', 'leiterrunde-anmeldung' ) . ': ' . $d['privacy_url'] ] = 1;
			}
		}
		$files = array();
		foreach ( array_keys( $texts ) as $i => $text ) {
			$file = $name . ( $i ? '-' . ( $i + 1 ) : '' );
			$pdf  = Pdf::make( $name, (string) $text );
			// Ohne passende Schriftzeichen lieber einfacher Text als ein veränderter.
			$files[ $file . ( null === $pdf ? '.txt' : '.pdf' ) ] = $pdf ?? "\xEF\xBB\xBF" . $text;
		}
		if ( $files ) {
			$lines = array( __( 'Die Teilnahmebedingungen, denen ihr zugestimmt habt, findet ihr im Anhang.', 'leiterrunde-anmeldung' ) => 1 ) + $lines;
		}
		return array( $lines ? implode( "\n", array_keys( $lines ) ) . "\n\n" : '', $files );
	}

	/** Was Familien immer brauchen, kommt ans Ende, wenn es im Text des Teams fehlt. */
	private static function complete( string $body ): string {
		foreach ( array( '{zahlung}', '{bedingungen}', '{familie}', '{widerruf}' ) as $name ) {
			// Mit {überweisung} nennt das Team die Bankverbindung selbst.
			if ( ! str_contains( $body, $name ) && ( '{zahlung}' !== $name || ! str_contains( $body, '{überweisung}' ) ) ) {
				$body .= "\n\n" . $name;
			}
		}
		return $body . "\n\n--\n{hinweis}\n";
	}

	/** Alle Werte einzeilig und ohne Steuerzeichen; Blöcke sind selbst gebaut. */
	private static function vars( array $rows, array $event ): array {
		$line  = static fn( $v ): string => trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', (string) $v ) );
		$until = Event::presale_until( $event );
		$block = __( 'Veranstaltung: ', 'leiterrunde-anmeldung' ) . $line( $event['title'] )
			. "\n" . __( 'Zeitraum: ', 'leiterrunde-anmeldung' ) . Event::range_label( $event );
		if ( '' !== $event['location'] ) {
			$block .= "\n" . __( 'Ort: ', 'leiterrunde-anmeldung' ) . $line( $event['location'] );
		}
		$contact = Settings::contact_email();
		return array(
			'{kind}'          => $line( self::names( $rows ) ),
			'{veranstaltung}' => $line( $event['title'] ),
			'{details}'       => $block,
			'{freigabe}'      => ( Event::is_manual( $event )
				? __( 'Das Team schaut sich jede Anmeldung an und bestätigt sie dann.', 'leiterrunde-anmeldung' )
				: ( $until
				/* translators: %s: Datum */
				? sprintf( __( 'Bis einschließlich %s läuft der Vorverkauf für Mitglieder. Danach wird die Anmeldung automatisch geprüft.', 'leiterrunde-anmeldung' ), Event::date_label( $until ) )
				: __( 'Sobald die Anmeldung freigegeben ist, melden wir uns automatisch.', 'leiterrunde-anmeldung' ) ) )
				. ( array_filter( array_column( $rows, 'member_pending' ) ) ? "\n\n" . Form::member_note() : '' ),
			// Nur wer schon eine Mail zur Warteliste hat, weiß davon.
			'{nachgerueckt}'  => $rows && ! array_filter( $rows, static fn( $r ) => 2 !== (int) $r['mail_waitlist'] ) ? __( 'gute Nachricht: Es ist ein Platz frei geworden.', 'leiterrunde-anmeldung' ) . "\n\n" : '',
			'{mitglied}'      => array_filter( array_column( $rows, 'member_pending' ) ) ? Form::member_note() . "\n\n" : '',
			'{zahlung}'       => self::payment_text( $rows, $event ),
			'{überweisung}'   => self::payment_text( $rows, $event, false ),
			'{grund}'         => self::reason_text( $rows ),
			'{beitrag}'       => self::price_text( $rows, $event ),
			'{aenderungen}'   => self::changes_text( $rows, $event ),
			'{pruefen}'       => $rows ? Family::link( $rows[0]['reg_id'] ) : Family::url(),
			'{familie}'       => $rows && Family::enabled() ? __( 'Eure Daten und Anmeldungen ansehen oder ändern:', 'leiterrunde-anmeldung' ) . "\n" . Family::link( $rows[0]['reg_id'] ) . "\n\n" : '',
			'{widerruf}'      => '' !== Withdrawal::label() ? Withdrawal::label() . ":\n" . Withdrawal::url( $event['remote_id'] ) . "\n\n" : '',
			'{kontakt}'       => '' !== $contact
				/* translators: %s: E-Mail-Adresse */
				? sprintf( __( 'Fragen? Schreib uns an %s.', 'leiterrunde-anmeldung' ), $contact )
				: __( 'Fragen? Wende dich an das Leitungsteam.', 'leiterrunde-anmeldung' ),
			'{hinweis}'       => __( 'Dies ist eine automatische Nachricht zu einer Anmeldung und keine Werbung. Eine Abmeldung ist deshalb nicht vorgesehen.', 'leiterrunde-anmeldung' ) . "\n\n" . self::footer(),
			'{absender}'      => self::from_name(),
		);
	}

	/** Grund des Teams für eine Stornierung oder abgelehnte Mitgliedschaft; bei verschiedenen Gründen je Kind. */
	private static function reason_text( array $rows ): string {
		$by = array();
		foreach ( $rows as $r ) {
			$by[ (string) ( 'cancelled' === $r['status'] ? $r['cancel_reason'] : $r['reject_reason'] ) ][] = $r;
		}
		$lines = array();
		foreach ( $by as $reason => $for ) {
			if ( '' !== (string) $reason ) {
				/* translators: %s: Name des Kindes */
				$lines[] = ( count( $by ) > 1 ? sprintf( __( 'Grund bei %s: ', 'leiterrunde-anmeldung' ), trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', self::names( $for ) ) ) ) : __( 'Grund: ', 'leiterrunde-anmeldung' ) ) . $reason;
			}
		}
		return $lines ? implode( "\n\n", $lines ) . "\n\n" : '';
	}

	/** Was die Anmeldung kosten wird, auch wenn noch nichts zu bezahlen ist. */
	private static function price_text( array $rows, array $event ): string {
		$lines = array();
		foreach ( $rows as $r ) {
			$price = Event::price( $r, $event );
			if ( $price > 0 ) {
				$label   = in_array( $r['ticket'], array( '', Ticket::REGULAR ), true ) ? '' : ' (' . Ticket::label( $event, $r['ticket'] ) . ')';
				$lines[] = ( count( $rows ) > 1 ? trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', $r['child_name'] ) ) . ': ' : __( 'Teilnahmebeitrag: ', 'leiterrunde-anmeldung' ) ) . Ticket::money( $price ) . $label;
			}
		}
		return $lines ? __( 'Es gilt jetzt:', 'leiterrunde-anmeldung' ) . "\n" . implode( "\n", $lines ) . "\n\n" : '';
	}

	private static function changes_text( array $rows, array $event ): string {
		$general = array();
		$single  = array();
		foreach ( $rows as $r ) {
			$general += array_fill_keys( Changes::event_lines( $r, $event ), true );
			$lines    = Changes::reg_lines( $r, $event );
			if ( $lines ) {
				$single[] = ( count( $rows ) > 1 ? self::names( array( $r ) ) . "\n" : '' ) . implode( "\n", $lines );
			}
		}
		return implode( "\n\n", array_filter( array_merge( array( implode( "\n", array_keys( $general ) ) ), $single ) ) );
	}

	/** „Mia und Tom“, „Mia, Tom und Lea“. */
	public static function names( array $rows ): string {
		$names = array_column( $rows, 'child_name' );
		$last  = array_pop( $names );
		return $names ? implode( ', ', $names ) . ' ' . __( 'und', 'leiterrunde-anmeldung' ) . ' ' . $last : (string) $last;
	}

	private static function payment_text( array $rows, array $event, bool $with_bank = true ): string {
		$open = array_values( array_filter( $rows, static fn( $r ) => 'active' === $r['status'] && Event::price( $r, $event ) > 0 && ! in_array( $r['payment_state'], array( 'paid', 'waived' ), true ) ) );
		if ( ! $open ) {
			$all_paid = $rows && ! array_filter( $rows, static fn( $r ) => 'active' !== $r['status'] || 'paid' !== $r['payment_state'] );
			return $all_paid ? __( 'Der Teilnahmebeitrag ist schon bezahlt.', 'leiterrunde-anmeldung' ) . "\n\n" : '';
		}
		$many  = count( $open ) > 1;
		$bank  = array();
		$items = array();
		foreach ( $open as $r ) {
			/* translators: %s: Betrag */
			$text = sprintf( __( 'Teilnahmebeitrag: %s', 'leiterrunde-anmeldung' ), Ticket::money( Event::price( $r, $event ) ) );
			if ( ! in_array( $r['ticket'], array( '', Ticket::REGULAR ), true ) ) {
				$text .= ' (' . Ticket::label( $event, $r['ticket'] ) . ')';
			}
			if ( Registrar::payment_due( $r, $event ) ) {
				$bank  = $with_bank ? self::bank_lines( $event ) : array();
				$text .= "\n" . __( 'Verwendungszweck: ', 'leiterrunde-anmeldung' ) . $r['payment_ref'];
			} else {
				$text .= "\n" . __( 'Wie du bezahlen kannst, teilt dir das Team noch mit.', 'leiterrunde-anmeldung' );
			}
			$items[] = ( $many ? trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', $r['child_name'] ) ) . "\n" : '' ) . $text;
		}
		$text = implode( "\n\n", $items );
		if ( $many ) {
			/* translators: %s: Betrag */
			$text .= "\n\n" . sprintf( __( 'Zusammen: %s', 'leiterrunde-anmeldung' ), Ticket::money( array_sum( array_map( static fn( $r ) => Event::price( $r, $event ), $open ) ) ) );
		}
		$lines = array();
		foreach ( $bank as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		if ( $with_bank && array_filter( $open, static fn( $r ) => Registrar::payment_due( $r, $event ) ) ) {
			$lines[] = $many
				? __( 'Bitte überweise für jede Person einzeln und gib den Verwendungszweck genau so an, damit wir die Zahlungen zuordnen können.', 'leiterrunde-anmeldung' )
				: __( 'Bitte gib den Verwendungszweck genau so an, damit wir die Zahlung zuordnen können.', 'leiterrunde-anmeldung' );
		}
		return $text . ( $lines ? "\n\n" . implode( "\n", $lines ) : '' ) . "\n\n";
	}

	/** @return array<string,string> */
	public static function bank_lines( array $event ): array {
		$own = Event::options( $event )['bank'];
		$s   = $own ? array( 'bank_holder' => $own['holder'], 'bank_iban' => $own['iban'], 'bank_bic' => $own['bic'], 'bank_name' => $own['bank'] ) : Settings::all();
		if ( '' === $s['bank_iban'] ) {
			return array();
		}
		return array_filter(
			array(
				__( 'Empfänger', 'leiterrunde-anmeldung' ) => $s['bank_holder'],
				__( 'IBAN', 'leiterrunde-anmeldung' )      => trim( chunk_split( $s['bank_iban'], 4, ' ' ) ),
				__( 'BIC', 'leiterrunde-anmeldung' )       => $s['bank_bic'],
				__( 'Bank', 'leiterrunde-anmeldung' )      => $s['bank_name'],
			),
			static fn( $v ) => '' !== $v
		);
	}

	private static function template( string $type ): array {
		$hello = __( 'Hallo,', 'leiterrunde-anmeldung' ) . "\n\n";
		$end   = "{kontakt}\n\n" . __( 'Viele Grüße', 'leiterrunde-anmeldung' ) . "\n{absender}\n\n--\n{hinweis}\n";
		switch ( $type ) {
			case 'pending':
				return array(
					'subject' => __( 'Anmeldung eingegangen: {veranstaltung}', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( 'wir haben die Anmeldung für {kind} erhalten. Der Platz ist noch nicht bestätigt.', 'leiterrunde-anmeldung' ) . "\n\n"
						. "{details}\n\n{freigabe}\n\n"
						. __( 'Du bekommst dann eine weitere E-Mail. Bis dahin musst du nichts tun.', 'leiterrunde-anmeldung' ) . "\n\n{bedingungen}{familie}{widerruf}" . $end,
				);
			case 'waitlist':
				return array(
					'subject' => __( 'Warteliste: {veranstaltung}', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( 'wir haben die Anmeldung für {kind} erhalten. Alle Plätze sind vergeben, deshalb steht die Anmeldung auf der Warteliste.', 'leiterrunde-anmeldung' ) . "\n\n"
						. "{details}\n\n{mitglied}"
						. __( 'Wird ein Platz frei, bekommst du eine weitere E-Mail. Bis dahin ist nichts zu bezahlen und du musst nichts tun.', 'leiterrunde-anmeldung' ) . "\n\n{bedingungen}{familie}{widerruf}" . $end,
				);
			case 'confirmed':
				return array(
					'subject' => __( 'Anmeldung bestätigt: {veranstaltung}', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( '{nachgerueckt}die Anmeldung für {kind} ist bestätigt.', 'leiterrunde-anmeldung' ) . "\n\n"
						. "{details}\n\n{zahlung}{bedingungen}{familie}{widerruf}" . $end,
				);
			case 'paid':
				return array(
					'subject' => __( 'Zahlung erhalten: {veranstaltung}', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( 'der Teilnahmebeitrag für {kind} ist bei uns angekommen. Vielen Dank!', 'leiterrunde-anmeldung' ) . "\n\n{details}\n\n" . $end,
				);
			case 'changed':
				return array(
					'subject' => __( 'Änderung: {veranstaltung}', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( 'bei der Anmeldung für {kind} hat sich etwas geändert.', 'leiterrunde-anmeldung' ) . "\n\n{aenderungen}\n\n"
						. __( 'Das ist jetzt der aktuelle Stand:', 'leiterrunde-anmeldung' ) . "\n\n{details}\n\n{zahlung}{familie}" . $end,
				);
			case 'check':
				return array(
					'subject' => __( 'Stimmen eure Daten noch? {veranstaltung}', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( 'bald geht es los! Angemeldet: {kind}.', 'leiterrunde-anmeldung' ) . "\n\n{details}\n\n"
						. __( 'Bitte schau kurz nach, ob eure Telefonnummern, die Adresse und die Notfallkontakte noch stimmen. So erreichen wir euch, wenn unterwegs etwas ist.', 'leiterrunde-anmeldung' ) . "\n\n"
						. __( 'Daten prüfen:', 'leiterrunde-anmeldung' ) . "\n{pruefen}\n\n"
						. __( 'Dort lässt du dir mit einem Klick einen Code an diese E-Mail-Adresse schicken. Ohne den Code sieht niemand eure Daten.', 'leiterrunde-anmeldung' ) . "\n\n"
						. __( 'Hat sich etwas an der Gesundheit oder an Allergien geändert, oder kann jemand nicht mitkommen? Dann schreib uns bitte.', 'leiterrunde-anmeldung' ) . "\n\n" . $end,
				);
			case 'cancelled':
				return array(
					'subject' => __( 'Anmeldung storniert: {veranstaltung}', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( 'die Anmeldung für {kind} wurde storniert.', 'leiterrunde-anmeldung' ) . "\n\n{grund}{details}\n\n" . $end,
				);
			case 'declined':
				return array(
					'subject' => __( 'Anmeldung abgelehnt: {veranstaltung}', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( 'leider können wir {kind} keinen Platz geben. Die Anmeldung ist abgelehnt, und es ist nichts zu bezahlen.', 'leiterrunde-anmeldung' ) . "\n\n{grund}{details}\n\n" . $end,
				);
			case 'rejected':
				return array(
					'subject' => __( 'Mitgliedschaft nicht bestätigt: {veranstaltung}', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( 'wir konnten die Mitgliedschaft von {kind} nicht bestätigen.', 'leiterrunde-anmeldung' ) . "\n\n{grund}"
						. __( 'Die Anmeldung bleibt bestehen, aber ohne die Vorteile für Mitglieder.', 'leiterrunde-anmeldung' ) . "\n\n{beitrag}{details}\n\n"
						. __( 'Sobald der Platz bestätigt ist, bekommst du dafür eine eigene E-Mail. Erst dann ist etwas zu bezahlen.', 'leiterrunde-anmeldung' ) . "\n\n"
						. __( 'Das stimmt nicht, oder die Mitgliedsnummer war falsch? Dann melde dich bitte bei uns.', 'leiterrunde-anmeldung' ) . "\n\n{familie}" . $end,
				);
			default:
				return array(
					'subject' => __( 'Bitte bestätigen: Familiendaten zusammenführen', 'leiterrunde-anmeldung' ),
					'body'    => $hello
						. __( 'mit dieser E-Mail-Adresse wurde gerade eine Anmeldung abgeschickt. Zu der Adresse gibt es bei uns schon einen Eintrag. Wenn die Anmeldung von dir ist, kannst du beide Einträge hier zusammenführen:', 'leiterrunde-anmeldung' )
						. "\n\n{link}\n\n"
						. __( 'Der Link gilt höchstens 14 Tage. Bitte leite ihn nicht weiter.', 'leiterrunde-anmeldung' ) . "\n\n"
						. __( 'Du hast dich nicht angemeldet? Dann ignoriere diese E-Mail. Es ändert sich nichts.', 'leiterrunde-anmeldung' ) . "\n\n" . $end,
				);
		}
	}

	/** Nur Betriebsdaten: keine Tokens, Namen oder Adressen. */
	public static function send_ops( array $entry, int $count ): void {
		$lost = 'lost' === $entry['type'];
		$body = ( $lost
			? __( 'Ein Vorgang konnte endgültig nicht zugestellt werden. Bitte in WordPress unter „Anmeldungen“ über die Referenz nachsehen und die Familie kontaktieren.', 'leiterrunde-anmeldung' )
			: __( 'Bei der Anmeldung treten wiederholt Fehler auf. WordPress versucht es automatisch weiter.', 'leiterrunde-anmeldung' ) ) . "\n\n"
			. __( 'Bereich: ', 'leiterrunde-anmeldung' ) . $entry['type'] . "\n"
			. __( 'Aktion: ', 'leiterrunde-anmeldung' ) . $entry['action'] . "\n"
			. __( 'HTTP-Code: ', 'leiterrunde-anmeldung' ) . $entry['code'] . "\n"
			. __( 'Fehler: ', 'leiterrunde-anmeldung' ) . $entry['message'] . "\n"
			. __( 'Referenz: ', 'leiterrunde-anmeldung' ) . $entry['ref'] . "\n"
			. __( 'Fehler in Folge: ', 'leiterrunde-anmeldung' ) . $count . "\n\n"
			. admin_url( 'admin.php?page=lranm' ) . "\n";
		self::mail( Settings::ops_email(), $lost ? __( 'Anmeldung: Vorgang fehlgeschlagen', 'leiterrunde-anmeldung' ) : __( 'Anmeldung: wiederholte Störung', 'leiterrunde-anmeldung' ), $body );
	}

	private static function from_name(): string {
		$name = (string) Settings::get( 'sender_name' );
		$name = '' !== $name ? $name : wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		return trim( (string) preg_replace( '/[\p{Cc}<>"]+/u', ' ', $name ) );
	}

	/** Bestätigung zu Widerruf oder Abmeldung, an Familie oder Team. */
	public static function notice( string $to, string $subject, string $body, bool $family ): bool {
		$line = trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', $subject ) );
		return self::mail( $to, $line, $body . "\n\n" . __( 'Viele Grüße', 'leiterrunde-anmeldung' ) . "\n" . self::from_name() . "\n" . ( $family ? "\n--\n" . self::footer() . "\n" : '' ) );
	}

	/** @param array<string,string> $files Anhänge als Dateiname => Inhalt. */
	private static function mail( string $to, string $subject, string $body, array $files = array() ): bool {
		self::$error = '';
		if ( ! is_email( $to ) ) {
			self::$error = 'invalid address';
			return false;
		}
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		$from    = (string) Settings::get( 'sender_email' );
		if ( is_email( $from ) ) {
			$headers[] = 'From: ' . self::from_name() . ' <' . $from . '>';
		}
		if ( is_email( Settings::contact_email() ) ) {
			$headers[] = 'Reply-To: ' . Settings::contact_email();
		}
		// wp_mail() nimmt nur Dateien. Sie liegen nur während des Versands im Ordner für temporäre Dateien.
		$paths = array();
		$fail  = static function ( $e ): void {
			self::$error = is_wp_error( $e ) ? trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', wp_strip_all_tags( $e->get_error_message() ) ) ) : '';
		};
		add_action( 'wp_mail_failed', $fail );
		try {
			foreach ( $files as $name => $content ) {
				$path           = get_temp_dir() . 'lranm-' . wp_generate_uuid4() . '.' . pathinfo( $name, PATHINFO_EXTENSION );
				$paths[ $name ] = $path;
				if ( strlen( $content ) !== @file_put_contents( $path, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
					return false; // Später noch einmal, statt einen fehlenden Anhang zu versprechen.
				}
			}
			return (bool) wp_mail( $to, $subject, $body, $headers, $paths );
		} finally {
			remove_action( 'wp_mail_failed', $fail );
			array_map( 'wp_delete_file', $paths );
		}
	}
}
