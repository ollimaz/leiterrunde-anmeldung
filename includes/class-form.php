<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shortcode [leiterrunde_anmeldung] und Block. Alle Schritte werden in PHP
 * gerendert; das Skript tauscht nur den Inhalt aus. Ohne JavaScript werden
 * dieselben Formulare normal abgeschickt.
 */
final class Form {

	const SHORTCODE = 'leiterrunde_anmeldung';

	/** Ergebnis eines Formular-Posts ohne JavaScript. */
	private static ?array $posted = null;
	private static array $values  = array();
	private static array $errors  = array();

	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		wp_register_style( 'lranm-form', LRANM_URL . 'assets/form.css', array(), LRANM_VERSION );
		wp_register_script( 'lranm-theme', LRANM_URL . 'assets/theme.js', array(), LRANM_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_register_script( 'lranm-form', LRANM_URL . 'assets/form.js', array(), LRANM_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_register_script( 'lranm-flyer', LRANM_URL . 'assets/flyer.js', array(), LRANM_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_register_script( 'lranm-block', LRANM_URL . 'assets/block.js', array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor' ), LRANM_VERSION, true );
		register_block_type(
			'leiterrunde-anmeldung/formular',
			array(
				'api_version'     => 3,
				'title'           => __( 'Leiterrunde Anmeldung', 'leiterrunde-anmeldung' ),
				'category'        => 'widgets',
				'icon'            => 'clipboard',
				'attributes'      => array( 'event' => array( 'type' => 'string', 'default' => '' ) ),
				'editor_script'   => 'lranm-block',
				'render_callback' => array( __CLASS__, 'shortcode' ),
			)
		);
	}

	/** Formular-Post ohne JavaScript, vor jeder Ausgabe (Cookies). */
	public static function handle_post(): void {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$action = $_POST['lranm_action'] ?? null;
		if ( ! is_string( $action ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		// Statt Nonce: Herkunftsprüfung und SameSite-Cookie. Nonces würden auf
		// gecachten Seiten ablaufen.
		if ( ! Controller::same_origin() || (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ) > Input::MAX_BODY ) {
			self::$posted = array( 'ok' => false, 'step' => 'start', 'message' => __( 'Ungültige Anfrage.', 'leiterrunde-anmeldung' ), 'errors' => array(), 'flow' => null );
			return;
		}
		$in = wp_unslash( $_POST );
		if ( 'restart' === $action ) {
			$flow = Flow::load();
			if ( $flow ) {
				$flow->destroy();
			}
			return;
		}
		$methods = array( 'begin' => 'begin', 'lookup' => 'lookup', 'family-verify' => 'verify', 'person' => 'person', 'fields' => 'fields', 'guardian' => 'guardian', 'add' => 'add', 'move' => 'move', 'register' => 'register' );
		if ( ! isset( $methods[ $action ] ) ) {
			return;
		}
		self::$posted = Controller::{$methods[ $action ]}( $in );
		if ( ! self::$posted['ok'] ) {
			self::$values = $in;
			self::$errors = self::$posted['errors'];
		}
		// phpcs:enable
	}

	/* --------------------------------------------------------- Einstiegspunkt */

	public static function shortcode( $atts = array() ): string {
		$atts  = shortcode_atts( array( 'event' => '', 'compact' => false ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		$short = true === $atts['compact']; // Auf der Veranstaltungsseite stehen Titel und Beschreibung schon daneben.
		$fixed = trim( (string) $atts['event'] );
		wp_enqueue_style( 'lranm-form' );
		wp_enqueue_script( 'lranm-form' );
		wp_enqueue_script( 'lranm-theme' );

		if ( null !== self::$posted ) {
			$posted_id  = self::$posted['flow']->data['event'] ?? self::$posted['event']['remote_id'] ?? self::$values['event'] ?? '';
			$flow_event = is_string( $posted_id ) ? $posted_id : '';
			if ( '' === $fixed || $fixed === $flow_event || '' === $flow_event ) {
				$event = Db::event( '' !== $fixed ? $fixed : $flow_event );
				if ( ! self::$posted['ok'] && in_array( self::$posted['step'], array( 'start', 'intro' ), true ) ) {
					$html = 'start' === self::$posted['step'] && Event::is_open( $event ) ? self::step_html( array( 'step' => 'start', 'event' => $event ) ) : self::entry( (string) ( $event['remote_id'] ?? '-' ), $short );
					return self::wrap( self::message( self::$posted['message'] ) . $html, null, $short );
				}
				return self::wrap( self::message( self::$posted['message'] ) . self::step_html( self::$posted ), null, $short );
			}
		}
		if ( '' === $fixed ) {
			$pick  = $_GET['lranm_event'] ?? ''; // phpcs:ignore WordPress.Security
			$fixed = is_string( $pick ) ? wp_unslash( $pick ) : '';
		}
		$list = '' === $fixed ? self::listed() : array();
		if ( 1 === count( $list ) ) {
			$fixed = $list[0]['remote_id'];
		}
		// Nur die Startansicht eines festen Events hält sich selbst aktuell.
		return self::wrap( self::message( '' ) . self::entry( $fixed, $short ), '' !== $fixed ? Db::event( $fixed ) : null, $short );
	}

	private static function wrap( string $html, ?array $live = null, bool $short = false ): string {
		return '<div class="lranm' . ( $short ? ' lranm--compact' : '' ) . '" data-lranm-api="' . esc_url( rest_url( Rest::NS . '/public/' ) ) . '" data-lranm-error="'
			. esc_attr__( 'Keine Verbindung. Bitte prüfe deine Internetverbindung und sende noch einmal ab.', 'leiterrunde-anmeldung' ) . '"'
			. ( $live ? ' data-lranm-event="' . esc_attr( $live['remote_id'] ) . '" data-lranm-state="' . esc_attr( Event::view_state( $live ) ) . '"' . ( $short ? ' data-lranm-compact' : '' ) : '' ) . '>' . $html . '</div>';
	}

	private static function message( string $text ): string {
		return '<div class="lranm-message" role="alert"' . ( '' === $text ? ' hidden' : '' ) . '>' . esc_html( $text ) . '</div>';
	}

	private static function listed(): array {
		return array_values( array_filter( Db::events(), static fn( $e ) => Event::is_listed( $e ) && in_array( Event::state( $e ), array( 'open', 'soon', 'paused' ), true ) ) );
	}

	/** Startansicht: ein Event oder die Auswahl. */
	public static function entry( string $remote_id, bool $short = false ): string {
		if ( '' !== $remote_id ) {
			$event = Db::event( $remote_id );
			return self::step( Event::is_visible( $event ) ? self::intro( $event, $short ) : '<p>' . esc_html__( 'Diese Veranstaltung ist nicht verfügbar.', 'leiterrunde-anmeldung' ) . '</p>' );
		}
		$list = self::listed();
		if ( ! $list ) {
			return self::step( '<p>' . esc_html__( 'Zurzeit ist keine Anmeldung geöffnet.', 'leiterrunde-anmeldung' ) . '</p>' );
		}
		$html = '<h2 class="lranm-title">' . esc_html__( 'Wofür möchtest du anmelden?', 'leiterrunde-anmeldung' ) . '</h2><ul class="lranm-events">';
		foreach ( $list as $e ) {
			$html .= '<li><a href="' . esc_url( Page::url( $e ) ?: add_query_arg( 'lranm_event', rawurlencode( $e['remote_id'] ) ) ) . '"><strong>' . esc_html( $e['title'] ) . '</strong><span>' . esc_html( Event::range_label( $e ) . ( '' !== $e['location'] ? ' · ' . $e['location'] : '' ) ) . '</span></a></li>';
		}
		return self::step( $html . '</ul>' );
	}

	private static function step( string $html ): string {
		return '<div class="lranm-step">' . $html . '</div>';
	}

	/** Ansicht zu einem Controller-Ergebnis (auch für REST). */
	public static function step_html( array $res ): string {
		$flow = $res['flow'] ?? null;
		if ( 'ambiguous' === $res['step'] ) {
			return self::step( self::ambiguous() );
		}
		$event = $flow ? Db::event( $flow->data['event'] ) : ( $res['event'] ?? null );
		if ( ! $event ) {
			return self::step( '<p>' . esc_html__( 'Diese Veranstaltung ist nicht verfügbar.', 'leiterrunde-anmeldung' ) . '</p>' );
		}
		list( $name, $page ) = explode( ':', $res['step'] ) + array( 1 => 0 );
		switch ( $name ) {
			case 'code':
				$body = self::code( $flow );
				break;
			case 'person':
				$body = self::person( $event, $flow );
				break;
			case 'fields':
				$body = self::fields( $event, $flow, (int) $page );
				break;
			case 'contact':
			case 'address':
			case 'emergency':
				$body = self::guardian( $name, $flow );
				break;
			case 'add':
				$body = self::add( $flow, $res['child'] ?? array() );
				break;
			case 'summary':
				$body = self::summary( $event, $flow );
				break;
			case 'done':
				$body = self::done( $event, $flow );
				break;
			default:
				$body = self::start( $event, $res['child'] ?? array() );
		}
		$head = '<p class="lranm-kicker">' . esc_html( $event['title'] ) . '</p>';
		return self::step( $head . self::progress( $event, $flow, $res['step'] ) . self::age_note( $event, $flow, $res['step'] ) . $body );
	}

	/**
	 * Hinweis, wenn das Alter nicht passt: auf dem ersten Bildschirm zur Person
	 * und noch einmal in der Übersicht. Anmelden bleibt möglich.
	 */
	private static function age_note( array $event, ?Flow $flow, string $step ): string {
		if ( ! $flow || empty( $flow->data['persons'] ) ) {
			return '';
		}
		$persons = $flow->data['persons'];
		if ( 'summary' !== $step ) {
			if ( ( Controller::path( $event, $flow->data )[0] ?? '' ) !== $step ) {
				return '';
			}
			$persons = array( $persons[ $flow->data['at'] ] );
		}
		$lines = array();
		foreach ( $persons as $p ) {
			$age = Event::age_mismatch( $event, $p['child']['birthdate'] );
			if ( null !== $age ) {
				/* translators: 1: Vorname, 2: Datum, 3: Alter */
				$lines[] = sprintf( _n( '%1$s ist am %2$s %3$d Jahr alt.', '%1$s ist am %2$s %3$d Jahre alt.', $age, 'leiterrunde-anmeldung' ), $p['child']['first_name'], Event::date_label( $event['start_date'] ), $age );
			}
		}
		if ( ! $lines ) {
			return '';
		}
		/* translators: %s: Altersbereich, z. B. „6 bis 12 Jahre“ */
		$lines[] = sprintf( __( 'Die Veranstaltung ist für dieses Alter gedacht: %s.', 'leiterrunde-anmeldung' ), Event::age_label( $event ) );
		return '<div class="lranm-note lranm-note--warn" role="alert"><strong>' . esc_html__( 'Passt das Alter?', 'leiterrunde-anmeldung' ) . '</strong> ' . esc_html( implode( ' ', $lines ) ) . ' '
			. esc_html__( 'Du kannst trotzdem anmelden. Das Team sieht diesen Hinweis auch.', 'leiterrunde-anmeldung' ) . '</div>';
	}

	/** Fortschritt als Balken; Vorlesegeräte bekommen „Schritt 2 von 6“. */
	private static function progress( array $event, ?Flow $flow, string $step ): string {
		if ( 'done' === $step ) {
			return '';
		}
		// Vor der Familiensuche steht die Zahl der Schritte noch nicht fest: mit der ersten Person rechnen.
		$data = $flow && 'code' !== $step ? $flow->data : array( 'at' => 0, 'persons' => array( array( 'member' => 'no' ) ) );
		$path = array_merge( array( 'start' ), Controller::path( $event, array( 'at' => 0 ) + $data ), array( 'summary' ) );
		$at   = in_array( $step, array( 'add', 'summary' ), true ) || ( $flow && ! empty( $flow->data['reviewed'] ) ) ? count( $path ) - 1 : (int) array_search( $step, $path, true );
		/* translators: 1: aktueller Schritt, 2: Anzahl Schritte */
		$text = sprintf( __( 'Schritt %1$d von %2$d', 'leiterrunde-anmeldung' ), $at + 1, count( $path ) );
		return '<div class="lranm-progress"><span class="lranm-sr">' . esc_html( $text ) . '</span><i style="width:' . (int) round( 100 * ( $at + 1 ) / count( $path ) ) . '%"></i></div>';
	}

	/* ----------------------------------------------------------- Startansicht */

	private static function intro( array $e, bool $short ): string {
		$state = Event::state( $e );
		$meta  = array( Event::range_label( $e ) );
		if ( '' !== $e['location'] ) {
			$meta[] = $e['location'];
		}
		if ( '' !== Event::age_label( $e ) ) {
			$meta[] = Event::age_label( $e );
		}
		$html = $short ? '' : '<h2 class="lranm-title">' . esc_html( $e['title'] ) . '</h2><p class="lranm-meta">' . esc_html( implode( ' · ', $meta ) ) . '</p>';
		$html .= '<div class="lranm-cta">';
		if ( 'open' === $state ) {
			$full  = Event::has_waitlist( $e );
			$html .= ( $full ? '<p class="lranm-soon"><strong>' . esc_html__( 'Alle Plätze sind vergeben', 'leiterrunde-anmeldung' ) . '</strong><span>' . esc_html__( 'Du kannst dich auf die Warteliste setzen lassen. Wird ein Platz frei, bekommst du eine E-Mail.', 'leiterrunde-anmeldung' ) . '</span></p>' : '' )
				. self::open_form( 'begin' ) . '<input type="hidden" name="event" value="' . esc_attr( $e['remote_id'] ) . '">' . self::submit( $full ? __( 'Auf die Warteliste', 'leiterrunde-anmeldung' ) : __( 'Jetzt anmelden', 'leiterrunde-anmeldung' ) ) . '</form>';
			if ( ! $short && '' !== $e['reg_deadline'] ) {
				/* translators: %s: Datum */
				$html .= '<p class="lranm-hint">' . esc_html( sprintf( __( 'Anmeldeschluss: %s', 'leiterrunde-anmeldung' ), Event::date_label( $e['reg_deadline'] ) ) ) . '</p>';
			}
		} elseif ( 'soon' === $state ) {
			$at = Event::options( $e )['starts_at'];
			/* translators: 1: Datum, 2: Uhrzeit */
			$when  = sprintf( __( '%1$s um %2$s Uhr', 'leiterrunde-anmeldung' ), Event::german_date( 'l, j. F', $at ), wp_date( 'H:i', $at ) );
			$html .= '<p class="lranm-soon"><span>' . esc_html__( 'Die Anmeldung startet am', 'leiterrunde-anmeldung' ) . '</span><strong>' . esc_html( $when ) . '</strong><span data-lranm-opens="' . (int) $at . '"></span></p>';
		} else {
			$html .= '<p class="lranm-soon"><strong>' . esc_html( Controller::closed_text( $e ) ) . '</strong></p>';
		}
		$html .= '</div>';

		$tickets = Ticket::all( $e );
		// Auf der Veranstaltungsseite stehen die Preise bei den Einzelheiten.
		if ( ! $short && 'closed' !== $state && ( count( $tickets ) > 1 || $tickets[ Ticket::REGULAR ]['price'] > 0 ) ) {
			$html .= '<ul class="lranm-prices">';
			foreach ( $tickets as $id => $t ) {
				$html .= '<li><span>' . esc_html( 1 === count( $tickets ) ? __( 'Teilnahmebeitrag', 'leiterrunde-anmeldung' ) : $t['label'] ) . ' ' . Ticket::saving_html( $e, $id ) . '</span><strong>' . Ticket::price_html( $e, $id ) . '</strong></li>';
			}
			$html .= '</ul>';
		}
		$until = Event::presale_until( $e );
		if ( Event::is_manual( $e ) && ! in_array( $state, array( 'closed', 'none' ), true ) ) {
			$html .= '<p class="lranm-note">' . esc_html__( 'Das Team bestätigt jede Anmeldung. Du bekommst dann eine E-Mail.', 'leiterrunde-anmeldung' ) . '</p>';
		}
		if ( $until && ! in_array( $state, array( 'closed', 'none' ), true ) ) {
			/* translators: %s: Datum */
			$html .= '<p class="lranm-note">' . esc_html( sprintf( __( 'Bis %s sind Mitglieder zuerst dran. Alle anderen merken wir vor.', 'leiterrunde-anmeldung' ), Event::date_label( $until ) ) ) . '</p>';
		}
		if ( $short ) {
			return $html;
		}
		if ( '' !== trim( (string) $e['description'] ) ) {
			$html .= '<div class="lranm-description">' . wpautop( esc_html( $e['description'] ) ) . '</div>';
		}
		return $html . Flyer::html( $e );
	}

	/* --------------------------------------------------------------- Schritte */

	private static function open_form( string $action ): string {
		return '<form method="post" data-lranm-step="' . esc_attr( $action ) . '"><input type="hidden" name="lranm_action" value="' . esc_attr( $action ) . '">'
			. '<div class="lranm-hp" aria-hidden="true"><label>' . esc_html__( 'Dieses Feld bitte leer lassen', 'leiterrunde-anmeldung' ) . '<input type="text" name="lranm_hp_url" tabindex="-1" autocomplete="off"></label></div>';
	}

	private static function question( string $title, string $text = '' ): string {
		return '<h3 tabindex="-1">' . esc_html( $title ) . '</h3>' . ( '' !== $text ? '<p class="lranm-lead">' . esc_html( $text ) . '</p>' : '' );
	}

	/** Werte und Fehler für field() auf der Familienseite. */
	public static function fill_with( array $values, array $errors ): void {
		self::$values = $values;
		self::$errors = $errors;
	}

	/** Gespeicherte Angaben als Vorbelegung; ein fehlgeschlagener Post hat Vorrang. */
	private static function prefill( array $values ): void {
		if ( ! self::$errors ) {
			self::$values = $values;
		}
	}

	private static function child_fields( array $child ): string {
		$values = array();
		foreach ( $child as $k => $v ) {
			$values[ 'child_' . $k ] = $v;
		}
		self::prefill( $values );
		return '<div class="lranm-grid">'
			. self::field( 'child_first_name', __( 'Vorname', 'leiterrunde-anmeldung' ), array( 'max' => 127, 'nofill' => true ) )
			. self::field( 'child_last_name', __( 'Nachname', 'leiterrunde-anmeldung' ), array( 'max' => 127, 'nofill' => true ) )
			. self::field( 'child_birthdate', __( 'Geburtsdatum', 'leiterrunde-anmeldung' ), array( 'type' => 'date', 'max_date' => Event::today() ) )
			. '</div>';
	}

	private static function start( array $e, array $child ): string {
		return self::question( 'youth' === $e['audience'] ? __( 'Wen möchtest du anmelden?', 'leiterrunde-anmeldung' ) : __( 'Welches Kind möchtest du anmelden?', 'leiterrunde-anmeldung' ), __( 'Geschwister kannst du am Ende hinzufügen.', 'leiterrunde-anmeldung' ) )
			. self::open_form( 'lookup' )
			. '<input type="hidden" name="event" value="' . esc_attr( $e['remote_id'] ) . '">'
			. '<input type="hidden" name="lranm_t" value="' . esc_attr( Controller::time_token() ) . '">'
			. self::child_fields( $child ) . self::submit( __( 'Weiter', 'leiterrunde-anmeldung' ) ) . '</form>';
	}

	private static function add( Flow $flow, array $child ): string {
		return self::question( __( 'Wen möchtest du noch anmelden?', 'leiterrunde-anmeldung' ) )
			. self::open_form( 'add' )
			. self::child_fields( $child ? $child : array( 'last_name' => $flow->data['persons'][0]['child']['last_name'] ) )
			. self::submit( __( 'Weiter', 'leiterrunde-anmeldung' ) ) . '</form>' . self::back();
	}

	private static function ambiguous(): string {
		$mail = Settings::contact_email();
		$html = self::question( __( 'Bitte melde dich beim Team', 'leiterrunde-anmeldung' ), __( 'Wir können diese Angaben nicht eindeutig zuordnen. Das Team hilft dir direkt weiter.', 'leiterrunde-anmeldung' ) );
		if ( is_email( $mail ) ) {
			$html .= '<p><a href="mailto:' . esc_attr( antispambot( $mail ) ) . '">' . esc_html( antispambot( $mail ) ) . '</a></p>';
		}
		return $html . self::restart( __( 'Zurück', 'leiterrunde-anmeldung' ) );
	}

	private static function code( Flow $flow ): string {
		$mask = (string) ( $flow->data['masked_email'] ?? '' );
		$text = '' !== $mask
			/* translators: %s: maskierte E-Mail-Adresse */
			? sprintf( __( 'Wir haben dir einen Code an %s geschickt. Er gilt 30 Minuten.', 'leiterrunde-anmeldung' ), $mask )
			: __( 'Wir haben dir einen Code an die hinterlegte E-Mail-Adresse geschickt. Er gilt 30 Minuten.', 'leiterrunde-anmeldung' );
		return self::question( __( 'Wir kennen uns schon!', 'leiterrunde-anmeldung' ), $text )
			. self::open_form( 'family-verify' )
			. self::field( 'code', __( 'Code (8 Zeichen)', 'leiterrunde-anmeldung' ), array( 'max' => 20, 'class' => 'lranm-code', 'autocomplete' => 'one-time-code', 'nofill' => true, 'hint' => __( 'Nichts da? Schau auch im Spam-Ordner nach.', 'leiterrunde-anmeldung' ) ) )
			. self::submit( __( 'Weiter', 'leiterrunde-anmeldung' ) ) . '</form>'
			. '<div class="lranm-secondary"><form method="post" data-lranm-step="family-verify"><input type="hidden" name="lranm_action" value="family-verify"><input type="hidden" name="skip" value="1"><button type="submit" class="lranm-link">'
			. esc_html__( 'Ohne Code weiter', 'leiterrunde-anmeldung' ) . '</button></form>'
			. self::restart( __( 'Andere Person anmelden', 'leiterrunde-anmeldung' ) ) . '</div>';
	}

	private static function person( array $e, Flow $flow ): string {
		$p     = $flow->data['persons'][ $flow->data['at'] ];
		$name  = $p['child']['first_name'];
		$o     = Event::options( $e );
		$all   = Ticket::all( $e );
		$money = static fn( string $id ): string => $all[ Ticket::REGULAR ]['price'] > 0 || $all[ $id ]['price'] > 0 ? Ticket::price_html( $e, $id ) : '';
		self::prefill( array( 'member' => $p['member'], 'member_number' => $p['number'], 'membership_group' => $p['group'], 'ticket' => $p['choice'] ) );

		$html = '';
		if ( 'verified' !== $p['member'] && Event::asks_member( $e ) ) {
			/* translators: %s: Vorname */
			$html .= self::question( sprintf( __( 'Ist %s Mitglied?', 'leiterrunde-anmeldung' ), $name ), Event::presale_until( $e ) ? __( 'Mitglieder sind im Vorverkauf zuerst dran.', 'leiterrunde-anmeldung' ) : '' )
				. self::open_form( 'person' ) . '<div class="lranm-choices" role="radiogroup" aria-label="' . esc_attr__( 'Mitgliedschaft', 'leiterrunde-anmeldung' ) . '">';
			$hint  = isset( $all[ Ticket::MEMBER ] ) ? $money( Ticket::MEMBER ) : '';
			$html .= self::choice( 'member', 'no', __( 'Nein', 'leiterrunde-anmeldung' ), '', true );
			if ( $o['own_list'] ) {
				$html .= self::choice( 'member', 'own', __( 'Ja, bei uns', 'leiterrunde-anmeldung' ), $hint );
			}
			if ( $o['groups'] ) {
				$html .= self::choice( 'member', 'partner', __( 'Ja, in einem Partnerverein', 'leiterrunde-anmeldung' ), $hint );
			}
			$html .= '</div><div class="lranm-member"><div class="lranm-grid">';
			if ( count( $o['groups'] ) > 1 ) {
				$html .= '<div class="lranm-partner">' . self::field( 'membership_group', __( 'Verein', 'leiterrunde-anmeldung' ), array( 'type' => 'select', 'options' => $o['groups'], 'required' => false, 'quiet' => true, 'nofill' => true ) ) . '</div>';
			}
			$html .= self::field( 'member_number', __( 'Mitgliedsnummer', 'leiterrunde-anmeldung' ), array( 'max' => 50, 'required' => false, 'quiet' => true, 'nofill' => true ) ) . '</div>';
			if ( $o['groups'] ) {
				$html .= '<p class="lranm-hint lranm-partner">' . esc_html( self::partner_note( $e ) ) . '</p>';
			}
			$html .= '</div>';
		} else {
			/* translators: %s: Vorname */
			$html .= self::question( sprintf( __( 'Welches Ticket braucht %s?', 'leiterrunde-anmeldung' ), $name ) ) . self::open_form( 'person' );
		}
		$free = Ticket::free_choice( $e );
		if ( $free ) {
			$html .= '<fieldset><legend>' . esc_html__( 'Ticket', 'leiterrunde-anmeldung' ) . '</legend><div class="lranm-choices">'
				. self::choice( 'ticket', '', __( 'Normale Teilnahme', 'leiterrunde-anmeldung' ), $money( Ticket::REGULAR ), true );
			foreach ( $free as $id => $t ) {
				$html .= self::choice( 'ticket', $id, $t['label'], $money( $id ) );
			}
			$html .= '</div></fieldset>';
		}
		return $html . self::submit( __( 'Weiter', 'leiterrunde-anmeldung' ) ) . '</form>' . self::back();
	}

	private static function partner_note( array $e ): string {
		return isset( Ticket::all( $e )[ Ticket::MEMBER ] )
			? __( 'Das Team prüft die Nummer. Wird sie nicht bestätigt, gilt der normale Preis.', 'leiterrunde-anmeldung' )
			: __( 'Das Team prüft die Nummer.', 'leiterrunde-anmeldung' );
	}

	private static function fields( array $e, Flow $flow, int $page ): string {
		$p = $flow->data['persons'][ $flow->data['at'] ];
		self::prefill( array( 'fields' => $p['data'] ) );
		/* translators: %s: Vorname */
		$html = self::question( 0 === $page ? sprintf( __( 'Was sollten wir über %s wissen?', 'leiterrunde-anmeldung' ), $p['child']['first_name'] ) : __( 'Noch ein paar Fragen', 'leiterrunde-anmeldung' ) )
			. self::open_form( 'fields' ) . '<div class="lranm-grid">';
		foreach ( Controller::field_pages( $e )[ $page ] ?? array() as $f ) {
			$html .= self::field( 'fields[' . $f['key'] . ']', $f['label'], array( 'type' => $f['type'], 'required' => $f['required'], 'options' => $f['options'] ?? array(), 'max' => 'textarea' === $f['type'] ? 4000 : 1000, 'nofill' => true ) );
		}
		return $html . '</div>' . self::submit( __( 'Weiter', 'leiterrunde-anmeldung' ) ) . '</form>' . self::back();
	}

	private static function guardian( string $step, Flow $flow ): string {
		$values = array();
		foreach ( $flow->data['guardian'] as $k => $v ) {
			$values[ 'guardian_' . $k ] = $v;
		}
		foreach ( Controller::contact_rows( $flow->data ) as $i => $c ) {
			$values += isset( $c['ref'] ) ? array() : array( "emergency_name_{$i}" => $c['name'], "emergency_phone_{$i}" => $c['phone'] );
		}
		self::prefill( $values );
		$known = isset( $flow->data['lookup_token'] );
		$opt   = array( 'required' => ! $known );
		$rows  = Controller::contact_rows( $flow->data );
		$more  = Controller::can_add_contact( $flow->data )
			? '<p class="lranm-secondary"><button type="submit" name="more" value="1" class="lranm-link">' . esc_html__( 'Weitere Person hinzufügen', 'leiterrunde-anmeldung' ) . '</button></p>' : '';
		$parts = array(
			'contact'   => self::field( 'guardian_name', __( 'Dein Vor- und Nachname', 'leiterrunde-anmeldung' ), array( 'max' => 255, 'autocomplete' => 'name', 'class' => 'lranm-wide' ) )
				. self::field( 'guardian_email', __( 'E-Mail', 'leiterrunde-anmeldung' ), array( 'type' => 'email', 'max' => 191, 'autocomplete' => 'email' ) )
				. ( $known ? '' : self::field( 'guardian_mobile', __( 'Telefon', 'leiterrunde-anmeldung' ), array( 'type' => 'tel', 'max' => 100, 'autocomplete' => 'tel' ) ) ),
			'address'   => self::field( 'guardian_street', __( 'Straße', 'leiterrunde-anmeldung' ), $opt + array( 'max' => 255, 'autocomplete' => 'address-line1' ) )
				. self::field( 'guardian_house_number', __( 'Hausnummer', 'leiterrunde-anmeldung' ), $opt + array( 'max' => 30, 'nofill' => true ) )
				. self::field( 'guardian_zip', __( 'Postleitzahl', 'leiterrunde-anmeldung' ), $opt + array( 'max' => 20, 'autocomplete' => 'postal-code' ) )
				. self::field( 'guardian_city', __( 'Ort', 'leiterrunde-anmeldung' ), $opt + array( 'max' => 255, 'autocomplete' => 'address-level2' ) ),
			'emergency' => self::contact_fields( $rows, 'emergency' === $step ),
		);
		$titles = array(
			'contact'   => __( 'Wie erreichen wir dich?', 'leiterrunde-anmeldung' ),
			'address'   => __( 'Wo wohnt ihr?', 'leiterrunde-anmeldung' ),
			'emergency' => __( 'Wen rufen wir im Notfall an?', 'leiterrunde-anmeldung' ),
		);
		$lead = 'emergency' !== $step ? '' : ( array_column( $rows, 'ref' )
			? __( 'Diese Personen kennen wir schon. Bitte prüfe, ob sie noch stimmen. Hat sich eine Nummer geändert, trage die Person neu ein und entferne den alten Eintrag.', 'leiterrunde-anmeldung' )
			: ( ! empty( $flow->data['known_contacts'] ) || ( $known && empty( $flow->data['guardian']['mobile'] ) ) ? __( 'Bitte trage mindestens eine Person ein, die wir im Notfall erreichen.', 'leiterrunde-anmeldung' ) : ( '' !== $more || count( $rows ) > 1
			? __( 'Dich haben wir schon eingetragen. Du kannst das ändern und weitere Personen hinzufügen.', 'leiterrunde-anmeldung' )
			: __( 'Dich haben wir schon eingetragen. Du kannst auch jemand anderen angeben.', 'leiterrunde-anmeldung' ) ) ) );
		$html = self::question( $titles[ $step ], $lead ) . self::open_form( 'guardian' ) . self::default_submit() . '<div class="lranm-grid">' . $parts[ $step ] . '</div>';
		if ( $known && 'contact' === $step ) {
			$own     = ! isset( $flow->data['known_contacts'] ); // Ältere App: Notfallkontakt steckt hier mit drin.
			$changed = ( $own && ! empty( $flow->data['contact_rows'] ) ) || array_filter( array_diff_key( $flow->data['guardian'], array( 'name' => 1, 'email' => 1 ) ) ) || array_diff_key( self::$errors, array( 'guardian_name' => 1, 'guardian_email' => 1 ) );
			$html   .= '<details class="lranm-more"' . ( $changed ? ' open' : '' ) . '><summary>' . esc_html( $own ? __( 'Telefon, Adresse oder Notfallkontakt geändert?', 'leiterrunde-anmeldung' ) : __( 'Telefon oder Adresse geändert?', 'leiterrunde-anmeldung' ) ) . '</summary><div class="lranm-grid">'
				. self::field( 'guardian_mobile', __( 'Telefon', 'leiterrunde-anmeldung' ), array( 'type' => 'tel', 'max' => 100, 'required' => false, 'autocomplete' => 'tel', 'class' => 'lranm-wide' ) )
				. $parts['address'] . ( $own ? $parts['emergency'] . '</div>' . $more : '</div>' ) . '</details>';
		} elseif ( 'emergency' === $step ) {
			$html .= $more;
		}
		return $html . self::submit( __( 'Weiter', 'leiterrunde-anmeldung' ) ) . '</form>' . self::back();
	}

	/**
	 * Je Notfallkontakt Name und Telefon, gespeicherte nur als Text mit verdeckter
	 * Nummer. Zusätzliche Zeilen dürfen leer bleiben.
	 */
	private static function contact_fields( array $rows, bool $required ): string {
		$html = '';
		$many = count( $rows ) > 1;
		foreach ( $rows as $i => $row ) {
			$name = '' !== $row['name'] ? $row['name'] : __( 'Ohne Namen', 'leiterrunde-anmeldung' );
			$drop = ! $many ? '' : '<button type="submit" name="drop" value="' . (int) $i . '" class="lranm-link" formnovalidate>' . esc_html__( 'Entfernen', 'leiterrunde-anmeldung' )
				/* translators: %d: laufende Nummer */
				. '<span class="lranm-sr"> ' . esc_html( isset( $row['ref'] ) ? $name : sprintf( __( 'Notfallkontakt %d', 'leiterrunde-anmeldung' ), $i + 1 ) ) . '</span></button>';
			if ( isset( $row['ref'] ) ) {
				/* translators: %s: verdeckte Nummer, zum Beispiel **67 */
				$html .= '<div class="lranm-contact lranm-wide"><div><strong>' . esc_html( $name ) . '</strong><span>' . esc_html( sprintf( __( 'Telefon %s', 'leiterrunde-anmeldung' ), $row['phone'] ) ) . '</span></div>' . $drop . '</div>';
				continue;
			}
			/* translators: %d: laufende Nummer */
			$nr    = $required && 1 === count( $rows ) ? '' : ( 1 === count( $rows ) ? __( 'Notfallkontakt', 'leiterrunde-anmeldung' ) : sprintf( __( 'Notfallkontakt %d', 'leiterrunde-anmeldung' ), $i + 1 ) ) . ': ';
			$opt   = array( 'required' => $required && 0 === $i, 'quiet' => $i > 0, 'nofill' => true );
			$html .= self::field( "emergency_name_{$i}", $nr . __( 'Name', 'leiterrunde-anmeldung' ), $opt + array( 'max' => 255 ) )
				. self::field( "emergency_phone_{$i}", $nr . __( 'Telefon', 'leiterrunde-anmeldung' ), $opt + array( 'type' => 'tel', 'max' => 100 ) )
				. ( $drop ? '<div class="lranm-wide lranm-drop">' . $drop . '</div>' : '' );
		}
		return $html;
	}

	/** Die Eingabetaste löst den ersten Knopf eines Formulars aus. Das soll „Weiter“ sein. */
	private static function default_submit(): string {
		return '<button type="submit" class="lranm-sr" tabindex="-1" aria-hidden="true"></button>';
	}

	private static function summary( array $e, Flow $flow ): string {
		$tickets = Controller::tickets( $e, $flow->data );
		$paid    = array_sum( array_column( $tickets, 'price' ) ) > 0 || (float) $e['fee'] > 0;
		$editable = Controller::path( $e, array( 'at' => 1, 'persons' => array( 1 => array( 'member' => 'no' ) ) ) );
		$html    = self::question( __( 'Passt alles?', 'leiterrunde-anmeldung' ) ) . '<ul class="lranm-list">';
		foreach ( $flow->data['persons'] as $i => $p ) {
			$note = array( Event::date_label( $p['child']['birthdate'] ) );
			if ( count( Ticket::all( $e ) ) > 1 ) {
				$note[] = $tickets[ $i ]['label'];
			}
			if ( 'partner' === $p['member'] ) {
				$note[] = __( 'Mitgliedschaft wird geprüft', 'leiterrunde-anmeldung' );
			}
			$html .= '<li><div><strong>' . esc_html( Registrar::child_name( $p['child'] ) ) . '</strong><span>' . esc_html( implode( ' · ', $note ) ) . '</span></div>'
				. ( $paid ? '<b>' . Ticket::price_html( $e, $tickets[ $i ]['id'] ) . '</b>' : '' ) . '<div class="lranm-row-actions">'
				. ( $editable ? self::move( 'edit', __( 'Ändern', 'leiterrunde-anmeldung' ), $i, $p['child']['first_name'] ) : '' )
				. ( $i > 0 ? self::move( 'remove', __( 'Entfernen', 'leiterrunde-anmeldung' ), $i, $p['child']['first_name'] ) : '' ) . '</div></li>';
		}
		if ( $paid && count( $tickets ) > 1 ) {
			$html .= '<li class="lranm-total"><div><strong>' . esc_html__( 'Zusammen', 'leiterrunde-anmeldung' ) . '</strong></div><b>' . esc_html( Ticket::money( array_sum( array_column( $tickets, 'price' ) ) ) ) . '</b></li>';
		}
		$html .= '</ul>';
		if ( isset( Ticket::all( $e )[ Ticket::SIBLING ] ) && Settings::nc_can( 'sibling_price' ) && empty( $flow->data['sibling'] ) ) {
			// Immer derselbe Satz: Er darf nicht verraten, ob schon ein Kind angemeldet ist.
			$html .= '<p class="lranm-hint">' . esc_html__( 'Ist schon ein Geschwisterkind angemeldet? Mit derselben E-Mail-Adresse, demselben Nachnamen und derselben Adresse gilt der Geschwisterpreis automatisch. Du siehst ihn nach dem Abschicken.', 'leiterrunde-anmeldung' ) . '</p>';
		}
		if ( count( $flow->data['persons'] ) < Controller::MAX_PERSONS ) {
			$sibling = Ticket::all( $e )[ Ticket::SIBLING ] ?? null;
			$html   .= '<form method="post" data-lranm-step="add"><input type="hidden" name="lranm_action" value="add"><button type="submit" class="lranm-add">' . esc_html__( 'Geschwisterkind hinzufügen', 'leiterrunde-anmeldung' )
				. ( $sibling ? ' <span>' . Ticket::price_html( $e, Ticket::SIBLING ) . '</span>' : '' ) . '</button></form>';
		}
		$g     = $flow->data['guardian'];
		$html .= '<ul class="lranm-list">' . self::summary_row( $g['name'], $g['email'], 'contact', __( 'Kontakt', 'leiterrunde-anmeldung' ) );
		if ( ! isset( $flow->data['lookup_token'] ) ) {
			$html .= self::summary_row( $g['street'] . ' ' . $g['house_number'], $g['zip'] . ' ' . $g['city'], 'address', __( 'Adresse', 'leiterrunde-anmeldung' ) );
		}
		if ( ! isset( $flow->data['lookup_token'] ) || isset( $flow->data['known_contacts'] ) ) {
			$html .= self::summary_row( __( 'Im Notfall', 'leiterrunde-anmeldung' ), implode( ', ', array_column( $flow->data['contacts'] ?? array(), 'name' ) ), 'emergency', __( 'Notfallkontakt', 'leiterrunde-anmeldung' ) );
		}
		$html .= '</ul>';

		$until = Event::presale_until( $e );
		$wait  = array_filter( $flow->data['persons'], static fn( $p ) => 'no' === $p['member'] );
		$full  = Event::has_waitlist( $e );
		if ( ! $full && $until && $wait && empty( $flow->data['presale_access'] ) ) {
			/* translators: %s: Datum */
			$html .= '<p class="lranm-note">' . esc_html( sprintf( __( 'Bis %s läuft der Vorverkauf für Mitglieder. So lange merken wir euch vor.', 'leiterrunde-anmeldung' ), Event::date_label( $until ) ) ) . '</p>';
		}
		if ( ! $full && Event::is_manual( $e ) ) {
			$html .= '<p class="lranm-note">' . esc_html__( 'Das Team prüft deine Anmeldung und bestätigt sie per E-Mail. Zu bezahlen ist erst danach etwas.', 'leiterrunde-anmeldung' ) . '</p>';
		}
		if ( $full ) {
			$html .= '<p class="lranm-note">' . esc_html__( 'Alle Plätze sind vergeben. Mit dem Abschicken kommt ihr auf die Warteliste. Zu bezahlen ist erst etwas, wenn ihr einen Platz bekommt.', 'leiterrunde-anmeldung' ) . '</p>';
		} elseif ( null !== $e['free_places'] && (int) $e['free_places'] < count( $flow->data['persons'] ) ) {
			/* translators: %d: Anzahl freier Plätze */
			$html .= '<p class="lranm-note">' . esc_html( sprintf( _n( 'Es ist nur noch %d Platz frei. Wer keinen Platz mehr bekommt, kommt auf die Warteliste.', 'Es sind nur noch %d Plätze frei. Wer keinen Platz mehr bekommt, kommt auf die Warteliste.', (int) $e['free_places'], 'leiterrunde-anmeldung' ), (int) $e['free_places'] ) ) . '</p>';
		}
		$consents = Event::consents( $e );
		$privacy = $consents ? '' : get_privacy_policy_url(); // Sonst steht der Link schon darüber.
		$checked = ! empty( self::$values['consent'] ) ? ' checked' : '';
		return $html . self::open_form( 'register' ) . ( $consents ? self::consents( $consents, $flow ) : '' )
			. '<label class="lranm-check"><input type="checkbox" name="consent" value="1"' . $checked . '> <span>' . esc_html__( 'Merkt euch unsere Daten für die nächste Anmeldung', 'leiterrunde-anmeldung' )
			. '<small>' . esc_html__( 'Freiwillig und jederzeit widerrufbar. Sonst löschen wir sie nach der Veranstaltung.', 'leiterrunde-anmeldung' )
			. ( $privacy ? ' <a href="' . esc_url( $privacy ) . '" target="_blank" rel="noopener">' . esc_html__( 'Datenschutzerklärung', 'leiterrunde-anmeldung' ) . '</a>' : '' ) . '</small></span></label>'
			. self::submit( $full ? __( 'Auf die Warteliste setzen', 'leiterrunde-anmeldung' ) : __( 'Anmeldung abschicken', 'leiterrunde-anmeldung' ) ) . '</form>';
	}

	/** Abschnitt „Einverständnis“. Die Texte kommen aus Nextcloud. */
	private static function consents( array $c, Flow $flow ): string {
		$html = '<section class="lranm-consents"><h4>' . esc_html__( 'Einverständnis', 'leiterrunde-anmeldung' ) . '</h4>'
			. ( empty( $flow->data['new_texts'] ) ? '' : '<p class="lranm-note lranm-note--warn" role="alert">' . esc_html__( 'Diese Texte haben sich gerade geändert. Bitte prüfe sie noch einmal und schicke die Anmeldung dann ab.', 'leiterrunde-anmeldung' ) . '</p>' )
			. '<input type="hidden" name="consent_version" value="' . esc_attr( $c['version'] ) . '">';
		foreach ( $flow->data['persons'] as $i => $p ) {
			$name  = 'photos_' . (int) $i;
			$id    = 'lranm-' . $name;
			$error = (string) ( self::$errors[ $name ] ?? '' );
			$value = self::$values[ $name ] ?? '';
			$html .= '<fieldset aria-describedby="' . $id . '-e lranm-photos-hint"><legend>' . esc_html( str_replace( '%s', $p['child']['first_name'], $c['photos']['label'] ) ) . '</legend><div class="lranm-options">';
			foreach ( $c['photos']['options'] as $n => $o ) {
				$html .= '<label><input type="radio" name="' . $name . '" value="' . esc_attr( $o['id'] ) . '" required' . ( 0 === $n ? ' id="' . $id . '"' : '' )
					. ( '' !== $error ? ' aria-invalid="true"' : '' ) . checked( $value === $o['id'], true, false ) . '> <span>' . esc_html( $o['label'] ) . '</span></label>';
			}
			$html .= '</div><span class="lranm-error" id="' . $id . '-e" data-lranm-for="' . $name . '">' . esc_html( $error ) . '</span></fieldset>';
		}
		$html .= '<p class="lranm-hint" id="lranm-photos-hint">' . nl2br( esc_html( $c['photos']['hint'] ) ) . '</p>';
		foreach ( Consents::boxes( $c, $flow->data['persons'] ) as $key => $box ) {
			$name  = 'agree_' . $key;
			$id    = 'lranm-' . $name;
			$error = (string) ( self::$errors[ $name ] ?? '' );
			// Wörter in eckigen Klammern werden zum Link: zu einer Adresse oder zum Text darunter, den form.js als Dialog zeigt.
			$link  = '' !== $box['url'] ? '<a href="' . esc_url( $box['url'] ) . '" target="_blank" rel="noopener">' : ( '' !== $box['text'] ? '<a href="#lranm-' . $key . '" data-lranm-dialog="lranm-' . $key . '" aria-haspopup="dialog">' : '' );
			$text  = preg_replace_callback(
				'/\[([^\[\]]+)\]/u',
				static fn( $m ) => '' === $link ? $m[1] : $link . $m[1] . '</a>',
				esc_html( $box['label'] )
			);
			$html .= '<div class="lranm-field"><label class="lranm-check"><input type="checkbox" value="1" id="' . $id . '" name="' . $name . '" required aria-describedby="' . $id . '-e"'
				. ( '' !== $error ? ' aria-invalid="true"' : '' ) . checked( ! empty( self::$values[ $name ] ), true, false ) . '> <span>' . $text . '</span></label>'
				. ( '' !== $box['text'] ? '<details class="lranm-terms" id="lranm-' . $key . '" data-lranm-title="' . esc_attr( Terms::title( $key ) ) . '"><summary>'
					/* translators: %s: Teilnahmebedingungen oder Datenschutzerklärung */
					. esc_html( sprintf( __( '%s lesen', 'leiterrunde-anmeldung' ), Terms::title( $key ) ) ) . '</summary><div tabindex="0">' . Terms::html( $box['text'], 'h5' ) . '</div></details>' : '' )
				. '<span class="lranm-error" id="' . $id . '-e" data-lranm-for="' . $name . '">' . esc_html( $error ) . '</span></div>';
		}
		return $html . '</section>';
	}

	private static function summary_row( string $title, string $text, string $to, string $about ): string {
		return '<li><div><strong>' . esc_html( $title ) . '</strong><span>' . esc_html( $text ) . '</span></div><div class="lranm-row-actions">' . self::move( $to, __( 'Ändern', 'leiterrunde-anmeldung' ), 0, $about ) . '</div></li>';
	}

	private static function done( array $e, Flow $flow ): string {
		$rows   = array_values( array_filter( array_map( array( Db::class, 'reg' ), $flow->data['reg_ids'] ) ) );
		$status = array_unique( array_column( $rows, 'status' ) );
		$again  = self::restart( __( 'Weitere Anmeldung', 'leiterrunde-anmeldung' ) );
		if ( ! $rows ) {
			return self::question( __( 'Bitte wende dich an das Team', 'leiterrunde-anmeldung' ), __( 'Zu dieser Anmeldung können wir hier keinen Status anzeigen.', 'leiterrunde-anmeldung' ) ) . $again;
		}
		$html = '';
		if ( ! empty( $flow->data['refused'] ) ) {
			/* translators: %s: Vornamen */
			$html .= '<p class="lranm-message">' . esc_html( sprintf( __( 'Nicht geklappt hat es für: %s. Bitte wende dich dafür an das Team.', 'leiterrunde-anmeldung' ), implode( ', ', $flow->data['refused'] ) ) ) . '</p>';
		}
		if ( ! empty( $flow->data['already'] ) ) {
			/* translators: 1: Vornamen der neu Angemeldeten, 2: Vornamen der schon Angemeldeten */
			$html .= '<p class="lranm-hint">' . esc_html( sprintf( __( 'Diese Anmeldung gilt für: %1$s. Schon vorher angemeldet: %2$s. Daran haben wir nichts geändert.', 'leiterrunde-anmeldung' ), implode( ', ', array_column( $rows, 'child_name' ) ), implode( ', ', $flow->data['already'] ) ) ) . '</p>';
		}
		if ( array_intersect( $status, array( 'queued', 'sending' ) ) ) {
			$html .= self::question( __( 'Wir haben deine Angaben', 'leiterrunde-anmeldung' ), __( 'Die Übertragung dauert gerade etwas länger und läuft von selbst weiter. Bitte melde dich nicht noch einmal an.', 'leiterrunde-anmeldung' ) )
				/* translators: %s: Referenz */
				. '<p class="lranm-hint">' . esc_html( sprintf( __( 'Bis morgen keine E-Mail? Dann melde dich mit dieser Referenz beim Team: %s', 'leiterrunde-anmeldung' ), $rows[0]['ref'] ) ) . '</p>';
			return $html . $again;
		}
		if ( array( 'active' ) === array_values( $status ) ) {
			$html .= '<div class="lranm-tick" aria-hidden="true"></div>' . self::question( __( 'Geschafft, ihr seid dabei!', 'leiterrunde-anmeldung' ), __( 'Alles Weitere kommt per E-Mail.', 'leiterrunde-anmeldung' ) );
		} elseif ( count( $rows ) === count( array_filter( array_column( $rows, 'waitlisted' ) ) ) ) {
			$html .= self::question( __( 'Ihr steht auf der Warteliste', 'leiterrunde-anmeldung' ), __( 'Alle Plätze sind vergeben. Wird einer frei, bekommst du eine E-Mail. Bis dahin ist nichts zu bezahlen.', 'leiterrunde-anmeldung' ) );
		} else {
			$html .= self::question( __( 'Anmeldung ist eingegangen', 'leiterrunde-anmeldung' ), Event::is_manual( $e ) ? __( 'Das Team prüft sie und bestätigt sie per E-Mail. Bis dahin ist nichts zu bezahlen.', 'leiterrunde-anmeldung' ) : __( 'Du bekommst eine E-Mail, sobald sich etwas ändert.', 'leiterrunde-anmeldung' ) );
		}
		$html .= '<ul class="lranm-list">';
		foreach ( $rows as $r ) {
			$ok    = 'active' === $r['status'];
			$text  = $ok ? __( 'Bestätigt', 'leiterrunde-anmeldung' ) : ( 'cancelled' === $r['status'] ? ( (int) $r['declined'] ? __( 'Abgelehnt', 'leiterrunde-anmeldung' ) : __( 'Storniert', 'leiterrunde-anmeldung' ) ) : ( (int) $r['waitlisted'] ? __( 'Auf der Warteliste, noch kein Platz', 'leiterrunde-anmeldung' ) : ( (int) $r['member_pending'] ? __( 'Mitgliedschaft wird geprüft, noch nicht bestätigt', 'leiterrunde-anmeldung' ) : ( Event::is_manual( $e ) ? __( 'Eingegangen, noch nicht bestätigt', 'leiterrunde-anmeldung' ) : __( 'Vorgemerkt, noch nicht bestätigt', 'leiterrunde-anmeldung' ) ) ) ) );
			if ( $ok && ! in_array( $r['ticket'], array( '', Ticket::REGULAR ), true ) ) {
				$text .= ' · ' . Ticket::label( $e, $r['ticket'] ); // Nextcloud kann den Preis noch gesenkt haben.
			}
			$html .= '<li class="' . ( $ok ? 'is-ok' : 'is-wait' ) . '"><div><strong>' . esc_html( $r['child_name'] ) . '</strong><span>' . esc_html( $text ) . '</span>';
			if ( Registrar::payment_due( $r, $e ) ) {
				/* translators: %s: Zahlungsreferenz */
				$html .= '<span>' . esc_html( sprintf( __( 'Verwendungszweck: %s', 'leiterrunde-anmeldung' ), $r['payment_ref'] ) ) . '</span>';
			}
			$html .= '</div>' . ( $ok && Event::price( $r, $e ) > 0 ? '<b>' . esc_html( Ticket::money( Event::price( $r, $e ) ) ) . '</b>' : '' ) . '</li>';
		}
		$html .= '</ul>';
		$due   = array_filter( $rows, static fn( $r ) => Registrar::payment_due( $r, $e ) );
		$bank  = $due ? Mailer::bank_lines( $e ) : array();
		if ( $bank ) {
			$html .= '<h4>' . esc_html( count( $due ) > 1 ? __( 'Bitte für jede Person einzeln überweisen', 'leiterrunde-anmeldung' ) : __( 'Teilnahmebeitrag überweisen', 'leiterrunde-anmeldung' ) ) . '</h4><dl class="lranm-pay">';
			foreach ( $bank as $k => $v ) {
				$html .= '<div><dt>' . esc_html( $k ) . '</dt><dd>' . esc_html( $v ) . '</dd></div>';
			}
			$html .= '</dl>';
		}
		return $html . $again;
	}

	/** Auch für die Eingangsmail. */
	public static function member_note(): string {
		return __( 'Das Team prüft gerade die Mitgliedschaft. Wird sie nicht bestätigt, gilt der normale Preis.', 'leiterrunde-anmeldung' );
	}

	/* --------------------------------------------------------------- Bausteine */

	private static function restart( string $label ): string {
		return '<form method="post" data-lranm-restart><input type="hidden" name="lranm_action" value="restart"><button type="submit" class="lranm-link">' . esc_html( $label ) . '</button></form>';
	}

	private static function back(): string {
		return '<form method="post" data-lranm-step="move" class="lranm-back"><input type="hidden" name="lranm_action" value="move"><input type="hidden" name="to" value="back"><button type="submit" class="lranm-link">' . esc_html__( 'Zurück', 'leiterrunde-anmeldung' ) . '</button></form>';
	}

	/** Kleiner Knopf in der Übersicht. $about ergänzt den Text für Vorlesegeräte. */
	private static function move( string $to, string $label, int $n, string $about ): string {
		return '<form method="post" data-lranm-step="move"><input type="hidden" name="lranm_action" value="move"><input type="hidden" name="to" value="' . esc_attr( $to ) . '"><input type="hidden" name="n" value="' . $n . '"><button type="submit" class="lranm-link">'
			. esc_html( $label ) . '<span class="lranm-sr"> (' . esc_html( $about ) . ')</span></button></form>';
	}

	/** Antwortkarte. */
	/** @param string $hint Fertiges HTML, zum Beispiel aus Ticket::price_html(). */
	private static function choice( string $name, string $value, string $label, string $hint = '', bool $fallback = false ): string {
		$current = is_scalar( self::$values[ $name ] ?? null ) ? (string) self::$values[ $name ] : '';
		$checked = $current === $value || ( $fallback && '' === $current );
		return '<label class="lranm-choice"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( $checked, true, false ) . '><span>' . esc_html( $label ) . '</span>'
			. ( '' !== $hint ? '<b>' . $hint . '</b>' : '' ) . '</label>';
	}

	public static function submit( string $label ): string {
		return '<p class="lranm-actions"><button type="submit" class="lranm-button">' . esc_html( $label ) . '</button></p>';
	}

	public static function field( string $name, string $label, array $o ): string {
		$o    += array( 'type' => 'text', 'required' => true, 'max' => 255, 'options' => array(), 'labels' => array(), 'hint' => '', 'class' => '', 'autocomplete' => '', 'nofill' => false, 'max_date' => '', 'quiet' => false );
		$key   = str_replace( array( '[', ']' ), array( '_', '' ), $name );
		$id    = 'lranm-' . $key;
		$error = (string) ( self::$errors[ $key ] ?? '' );
		$value = 0 === strpos( $name, 'fields[' ) ? ( self::$values['fields'][ substr( $name, 7, -1 ) ] ?? '' ) : ( self::$values[ $name ] ?? '' );
		$value = is_scalar( $value ) ? (string) $value : '';
		$attr  = ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" aria-describedby="' . esc_attr( $id ) . '-e' . ( '' !== $o['hint'] ? ' ' . esc_attr( $id ) . '-h' : '' ) . '"'
			. ( $o['required'] ? ' required' : '' ) . ( '' !== $error ? ' aria-invalid="true"' : '' )
			. ( '' !== $o['autocomplete'] ? ' autocomplete="' . esc_attr( $o['autocomplete'] ) . '"' : ( $o['nofill'] ? ' autocomplete="off"' : '' ) );
		$err   = '<span class="lranm-error" id="' . esc_attr( $id ) . '-e" data-lranm-for="' . esc_attr( $key ) . '">' . esc_html( $error ) . '</span>';
		$text  = esc_html( $label ) . ( $o['required'] || $o['quiet'] ? '' : ' <span class="lranm-optional">' . esc_html__( '(freiwillig)', 'leiterrunde-anmeldung' ) . '</span>' );

		if ( 'checkbox' === $o['type'] ) {
			return '<div class="lranm-field lranm-wide"><label class="lranm-check"><input type="checkbox" value="1"' . $attr . ( '' !== $value ? ' checked' : '' ) . '> <span>' . $text . '</span></label>' . $err . '</div>';
		}
		if ( 'textarea' === $o['type'] ) {
			$input = '<textarea rows="4" maxlength="' . (int) $o['max'] . '"' . $attr . '>' . esc_textarea( $value ) . '</textarea>';
		} elseif ( 'select' === $o['type'] ) {
			$input = '<select' . $attr . '><option value="">' . esc_html( $o['empty'] ?? __( 'Bitte wählen', 'leiterrunde-anmeldung' ) ) . '</option>';
			foreach ( $o['options'] as $opt ) {
				$input .= '<option value="' . esc_attr( $opt ) . '"' . selected( $value, (string) $opt, false ) . '>' . esc_html( $o['labels'][ $opt ] ?? $opt ) . '</option>';
			}
			$input .= '</select>';
		} else {
			$type  = in_array( $o['type'], array( 'email', 'tel', 'date', 'number' ), true ) ? $o['type'] : 'text';
			$input = '<input type="' . $type . '" value="' . esc_attr( $value ) . '"' . $attr
				. ( in_array( $type, array( 'text', 'email', 'tel' ), true ) ? ' maxlength="' . (int) $o['max'] . '"' : '' )
				. ( 'number' === $type ? ' step="any"' : '' )
				. ( 'date' === $type && '' !== $o['max_date'] ? ' min="1900-01-01" max="' . esc_attr( $o['max_date'] ) . '"' : '' ) . '>';
		}
		return '<div class="lranm-field ' . esc_attr( $o['class'] ) . ( 'textarea' === $o['type'] ? ' lranm-wide' : '' ) . '"><label for="' . esc_attr( $id ) . '">' . $text . '</label>' . $input
			. ( '' !== $o['hint'] ? '<span class="lranm-hint" id="' . esc_attr( $id ) . '-h">' . esc_html( $o['hint'] ) . '</span>' : '' ) . $err . '</div>';
	}
}
