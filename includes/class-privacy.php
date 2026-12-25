<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Anbindung an die Datenschutz-Werkzeuge von WordPress (nur lokale Daten). */
final class Privacy {

	public static function exporters( $list ) {
		$list['leiterrunde-anmeldung'] = array(
			'exporter_friendly_name' => __( 'Leiterrunde Anmeldung', 'leiterrunde-anmeldung' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $list;
	}

	public static function erasers( $list ) {
		$list['leiterrunde-anmeldung'] = array(
			'eraser_friendly_name' => __( 'Leiterrunde Anmeldung', 'leiterrunde-anmeldung' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $list;
	}

	public static function export( $email ): array {
		$items = array();
		foreach ( Db::regs_by_email( (string) $email ) as $r ) {
			$event   = Db::event( $r['event_remote_id'] );
			$items[] = array(
				'group_id'    => 'lranm',
				'group_label' => __( 'Anmeldungen', 'leiterrunde-anmeldung' ),
				'item_id'     => $r['reg_id'],
				'data'        => array(
					array( 'name' => __( 'Veranstaltung', 'leiterrunde-anmeldung' ), 'value' => $event['title'] ?? '' ),
					array( 'name' => __( 'Name', 'leiterrunde-anmeldung' ), 'value' => $r['child_name'] ),
					array( 'name' => __( 'E-Mail', 'leiterrunde-anmeldung' ), 'value' => $r['email'] ),
					array( 'name' => __( 'Status', 'leiterrunde-anmeldung' ), 'value' => $r['status'] ),
					array( 'name' => __( 'Ticket', 'leiterrunde-anmeldung' ), 'value' => $event ? Ticket::label( $event, (string) $r['ticket'] ) . ', ' . Ticket::money( Event::price( $r, $event ) ) : (string) $r['ticket'] ),
					array( 'name' => __( 'Zahlungsreferenz', 'leiterrunde-anmeldung' ), 'value' => $r['payment_ref'] ),
					array( 'name' => __( 'Grund der Stornierung oder Ablehnung', 'leiterrunde-anmeldung' ), 'value' => (string) $r['cancel_reason'] ),
					array( 'name' => __( 'Grund der abgelehnten Mitgliedschaft', 'leiterrunde-anmeldung' ), 'value' => (string) $r['reject_reason'] ),
				),
			);
		}
		return array( 'data' => $items, 'done' => true );
	}

	public static function erase( $email ): array {
		$rows = Db::regs_by_email( (string) $email );
		foreach ( $rows as $r ) {
			Db::reg_delete( $r['reg_id'] );
		}
		return array(
			'items_removed'  => count( $rows ) > 0,
			'items_retained' => false,
			'messages'       => $rows ? array( __( 'Lokale Anmeldedaten gelöscht. Die eigentlichen Anmeldungen liegen in Nextcloud und müssen dort gelöscht werden.', 'leiterrunde-anmeldung' ) ) : array(),
			'done'           => true,
		);
	}
}
