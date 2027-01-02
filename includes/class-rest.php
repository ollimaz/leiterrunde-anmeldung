<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** REST-Endpunkte: signierter Event-Push und öffentliche Formular-Schritte. */
final class Rest {

	const NS             = 'leiterrunde-anmeldung/v1';
	const MAX_EVENT_BODY = 262144;

	public static function register(): void {
		register_rest_route(
			self::NS,
			'/event',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'event' ),
				'permission_callback' => array( __CLASS__, 'signed' ),
			)
		);
		$steps = array(
			'begin'         => 'begin',
			'lookup'        => 'lookup',
			'family-verify' => 'verify',
			'person'        => 'person',
			'fields'        => 'fields',
			'guardian'      => 'guardian',
			'add'           => 'add',
			'move'          => 'move',
			'register'      => 'register',
		);
		// Aktueller Stand der Startansicht, damit Pause und Start auch auf gecachten Seiten sofort wirken.
		register_rest_route(
			self::NS,
			'/public/view',
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $r ) {
					Live::visit();
					$id    = $r->get_param( 'event' );
					$event = is_string( $id ) ? Db::event( $id ) : null;
					return self::response( array( 'state' => Event::view_state( $event ), 'html' => Form::entry( (string) ( $event['remote_id'] ?? '-' ), (bool) $r->get_param( 'compact' ) ) ), 200 );
				},
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/public/past',
			array(
				'methods'             => 'GET',
				'callback'            => static fn( \WP_REST_Request $r ) => new \WP_REST_Response( EventList::past_page( $r['page'], $r['schlagwort'] ) ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'page'       => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 10000, 'default' => 1 ),
					'schlagwort' => array( 'type' => 'string', 'maxLength' => 1000, 'default' => '' ),
				),
			)
		);
		foreach ( $steps as $path => $method ) {
			register_rest_route(
				self::NS,
				'/public/' . $path,
				array(
					'methods'             => 'POST',
					'callback'            => static fn( \WP_REST_Request $r ) => self::step( $method, $r ),
					'permission_callback' => array( __CLASS__, 'browser' ),
				)
			);
		}
		register_rest_route(
			self::NS,
			'/public/merge-confirm',
			array(
				'methods'             => 'POST',
				'callback'            => static function () {
					$res = Controller::merge_confirm();
					return self::response( array( 'ok' => $res['ok'] ), $res['http'] );
				},
				'permission_callback' => array( __CLASS__, 'browser' ),
			)
		);
	}

	private static function response( array $data, int $status ): \WP_REST_Response {
		$r = new \WP_REST_Response( $data, $status );
		$r->header( 'Cache-Control', 'no-store, private' );
		return $r;
	}

	/* --------------------------------------------------------- Event-Push */

	public static function signed( \WP_REST_Request $request ) {
		$body = $request->get_body();
		if ( strlen( $body ) <= self::MAX_EVENT_BODY
			&& lr_verify_body( $body, $request->get_header( 'x_lr_timestamp' ), $request->get_header( 'x_lr_signature' ), Settings::secret() ) ) {
			// Erst nach der Signatur, damit Fremde hier nichts auslösen und nichts erfahren.
			return Notices::source( ClientIp::resolve( $_SERVER, (string) Settings::get( 'trusted_proxies' ) ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				? true
				: new \WP_Error( 'address_not_allowed', 'address not allowed', array( 'status' => 403 ) );
		}
		return new \WP_Error( 'unauthorized', 'unauthorized', array( 'status' => 401 ) );
	}

	public static function event( \WP_REST_Request $request ): \WP_REST_Response {
		$p = json_decode( $request->get_body(), true, 16 );
		if ( ! is_array( $p ) ) {
			return self::response( array( 'error' => 'invalid JSON' ), 400 );
		}
		if ( true === ( $p['deleted'] ?? null ) ) {
			return self::deleted( $p['id'] ?? null );
		}
		if ( true === ( $p['registrations_changed'] ?? null ) ) {
			Notices::receive( $p );
			return self::response( array( 'ok' => true, 'ack' => true ), 200 );
		}
		if ( isset( $p['terms_page'] ) ) {
			try {
				$answer = array( 'ok' => true, 'terms_url' => Terms::receive( $p['terms_page'] ), 'mail_footer' => true );
				if ( isset( $p['privacy_page'] ) ) { // App ab 0.0.51.
					$answer['privacy_url'] = Terms::receive( $p['privacy_page'], Terms::PRIVACY );
				}
				if ( isset( $p['mail_footer'] ) ) {
					Mailer::receive_footer( $p['mail_footer'] );
				}
				return self::response( $answer, 200 );
			} catch ( \InvalidArgumentException $e ) {
				return self::response( array( 'error' => 'invalid field: ' . $e->getMessage() ), 422 );
			}
		}
		if ( array_key_exists( 'meetups', $p ) ) { // App ab 0.0.60.
			try {
				Meetups::receive( $p['meetups'] );
				return self::response( array( 'ok' => true, 'meetups' => true ), 200 );
			} catch ( \InvalidArgumentException $e ) {
				return self::response( array( 'error' => 'invalid field: ' . $e->getMessage() ), 422 );
			}
		}
		try {
			$event = Event::from_push( $p );
		} catch ( \InvalidArgumentException $e ) {
			// Der Aufrufer ist per Signatur geprüft; der Feldname hilft bei der Suche.
			return self::response( array( 'error' => 'invalid field: ' . $e->getMessage() ), 422 );
		}
		$before    = Db::event_by_nc_id( $event['nc_id'] );
		$remote_id = Db::event_upsert( $event );
		if ( null === $remote_id ) {
			return self::response( array( 'error' => 'storage error' ), 500 );
		}
		if ( $before ) {
			Changes::event( $before, $event );
		}
		Settings::set_nc_features( $p['features'] ?? null );
		Page::sync( $remote_id );
		Flyer::schedule( $remote_id );
		Live::purge();
		return self::response( array( 'ok' => true, 'remote_id' => $remote_id, 'features' => array( 'confirmation_mail', 'bank_account', 'manual_registrations', 'event_visibility', 'photo_upload', 'photo_view', 'consents', 'event_team', 'event_place' ) ), 200 );
	}

	/** Nextcloud meldet eine Löschung. Unbekannte Veranstaltungen sind kein Fehler: Sie sind schon weg. */
	private static function deleted( $nc_id ): \WP_REST_Response {
		if ( ! is_int( $nc_id ) || $nc_id < 1 ) {
			return self::response( array( 'error' => 'invalid field: id' ), 422 );
		}
		$event = Db::event_by_nc_id( $nc_id );
		if ( $event ) {
			Live::remove( $event );
		}
		return self::response( array( 'ok' => true ), 200 );
	}

	/* -------------------------------------------------- Öffentliche Schritte */

	/**
	 * Manche Websites sperren die REST-API für alle, die nicht angemeldet sind. Nextcloud und
	 * Familien melden sich aber nie bei WordPress an. Deshalb gilt so eine Sperre nicht für die
	 * Adressen dieses Plugins; sie prüfen selbst: Nextcloud per Signatur, Formulare per browser().
	 * Andere Adressen und andere Fehler (etwa 403 einer Firewall) bleiben unberührt.
	 *
	 * @param mixed $result Ergebnis der übrigen Prüfungen.
	 * @return mixed
	 */
	public static function without_login( $result ) {
		if ( ! is_wp_error( $result ) || is_user_logged_in() ) {
			return $result;
		}
		$data  = $result->get_error_data();
		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
		if ( 401 !== (int) ( is_array( $data ) ? $data['status'] ?? 0 : 0 ) || ! is_string( $route ) || ! str_starts_with( $route, '/' . self::NS . '/' ) ) {
			return $result;
		}
		return null;
	}

	public static function browser( \WP_REST_Request $request ) {
		if ( Controller::same_origin() && strlen( $request->get_body() ) <= Input::MAX_BODY && $request->is_json_content_type() ) {
			return true;
		}
		return new \WP_Error( 'bad_request', __( 'Ungültige Anfrage.', 'leiterrunde-anmeldung' ), array( 'status' => 400 ) );
	}

	private static function step( string $method, \WP_REST_Request $request ): \WP_REST_Response {
		$in  = $request->get_json_params();
		$in  = is_array( $in ) ? $in : array();
		$res = Controller::$method( $in );
		$out = array(
			'ok'      => $res['ok'],
			'step'    => $res['step'],
			'message' => $res['message'],
			'errors'  => (object) $res['errors'],
		);
		if ( $res['ok'] ) {
			$out['html'] = Form::step_html( $res );
		}
		return self::response( $out, $res['http'] );
	}
}
