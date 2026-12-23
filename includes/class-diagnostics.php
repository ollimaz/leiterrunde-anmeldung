<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Geschwärztes Betriebsprotokoll und Hinweis-Mails an das Team. */
final class Diagnostics {

	const OPTION       = 'lranm_diag';
	const COUNTS       = 'lranm_fail_counts';
	const MAX_ENTRIES  = 50;
	const NOTIFY_AFTER = 3;
	const NOTIFY_PAUSE = 6 * HOUR_IN_SECONDS;

	/** Nicht erratbare Referenz ohne Zählerstand. */
	public static function reference(): string {
		return 'LR-' . self::random( 10 );
	}

	/** Zufallszeichen ohne leicht verwechselbare (0/O, 1/I). */
	public static function random( int $length ): string {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$out      = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $alphabet[ random_int( 0, 31 ) ];
		}
		return $out;
	}

	public static function entries(): array {
		$e = get_option( self::OPTION, array() );
		return is_array( $e ) ? $e : array();
	}

	public static function success( string $type ): void {
		$counts = get_option( self::COUNTS, array() );
		if ( ! empty( $counts[ $type ]['n'] ) ) {
			$counts[ $type ]['n'] = 0;
			update_option( self::COUNTS, $counts, false );
		}
	}

	/**
	 * @param string $type sync | mail | contract | lost.
	 */
	public static function failure( string $type, string $action, $code, string $message, string $ref ): void {
		$entry = Redactor::context(
			array(
				'time'    => time(),
				'type'    => $type,
				'action'  => $action,
				'code'    => $code,
				'message' => $message,
				'ref'     => $ref,
			)
		);
		$log   = self::entries();
		array_unshift( $log, $entry );
		update_option( self::OPTION, array_slice( $log, 0, self::MAX_ENTRIES ), false );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[leiterrunde-anmeldung] ' . wp_json_encode( $entry ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}

		$counts            = get_option( self::COUNTS, array() );
		$counts            = is_array( $counts ) ? $counts : array();
		$c                 = array_merge( array( 'n' => 0, 'mailed' => 0 ), (array) ( $counts[ $type ] ?? array() ) );
		$c['n']            = (int) $c['n'] + 1;
		// „lost“ = eine Anmeldung kam endgültig nicht an. Das Team muss sofort nachfassen.
		$due               = 'lost' === $type || ( $c['n'] >= self::NOTIFY_AFTER && time() - (int) $c['mailed'] > self::NOTIFY_PAUSE );
		$c['mailed']       = $due ? time() : $c['mailed'];
		$counts[ $type ]   = $c;
		update_option( self::COUNTS, $counts, false );
		if ( $due ) {
			Mailer::send_ops( $entry, $c['n'] );
		}
	}
}
