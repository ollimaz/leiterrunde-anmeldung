<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Eigener Inhaltstyp: eine Seite je Veranstaltung unter
 * /veranstaltung/{jahr}/{name}/ und die Übersicht unter /veranstaltungen/.
 *
 * Nextcloud bleibt führend. Der Beitrag hält nur Adresse, Status und eigenen
 * Zusatztext; Titel, Datum und Beschreibung kommen bei jedem Aufruf aus der
 * Tabelle der Veranstaltungen.
 *
 * phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
 */
final class Page {

	const TYPE      = 'lranm_event';
	const BASE      = 'veranstaltung';
	const LIST_BASE = 'veranstaltungen';
	const YEAR      = 'lranm_year';
	const RULES     = 'lranm_rules_version';

	/** Veranstaltung, deren Beitrag gerade gespeichert wird. */
	private static ?array $syncing = null;

	public static function register(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'       => array(
					'name'          => __( 'Veranstaltungen', 'leiterrunde-anmeldung' ),
					'singular_name' => __( 'Veranstaltung', 'leiterrunde-anmeldung' ),
					'menu_name'     => __( 'Seiten der Veranstaltungen', 'leiterrunde-anmeldung' ),
					'all_items'     => __( 'Veranstaltungsseiten', 'leiterrunde-anmeldung' ),
					'edit_item'     => __( 'Veranstaltungsseite ergänzen', 'leiterrunde-anmeldung' ),
					'view_item'     => __( 'Seite ansehen', 'leiterrunde-anmeldung' ),
				),
				'public'       => true,
				'has_archive'  => true,
				'rewrite'      => false, // Eigene Regeln unten, mit Jahr.
				'query_var'    => false,
				'show_in_menu' => 'lranm',
				'show_in_rest' => true,
				'supports'     => array( 'editor', 'thumbnail' ),
				'map_meta_cap' => true,
				// Anlegen und Löschen übernimmt der Abgleich mit Nextcloud.
				'capabilities' => array_fill_keys( array( 'create_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts' ), 'do_not_allow' ),
			)
		);
		add_rewrite_rule( '^' . self::BASE . '/([0-9]{4})/([^/]+)/?$', 'index.php?post_type=' . self::TYPE . '&' . self::YEAR . '=$matches[1]&name=$matches[2]', 'top' );
		add_rewrite_rule( '^' . self::LIST_BASE . '/?$', 'index.php?post_type=' . self::TYPE, 'top' );

		if ( function_exists( 'register_block_template' ) ) {
			self::register_template( 'single-' . self::TYPE, __( 'Veranstaltung', 'leiterrunde-anmeldung' ), '<!-- wp:post-title {"level":1,"align":"wide"} /--><!-- wp:post-content {"align":"wide","layout":{"type":"constrained"}} /-->' );
			self::register_template( 'archive-' . self::TYPE, __( 'Alle Veranstaltungen', 'leiterrunde-anmeldung' ), '<!-- wp:heading {"level":1,"align":"wide"} --><h1 class="wp-block-heading alignwide">' . esc_html__( 'Veranstaltungen', 'leiterrunde-anmeldung' ) . '</h1><!-- /wp:heading --><!-- wp:leiterrunde-anmeldung/veranstaltungen {"past":true,"align":"wide"} /-->' );
		}
	}

	private static function register_template( string $slug, string $title, string $main ): void {
		$name = 'leiterrunde-anmeldung//' . $slug;
		if ( \WP_Block_Templates_Registry::get_instance()->is_registered( $name ) ) {
			return;
		}
		register_block_template(
			$name,
			array(
				'title'   => $title,
				'content' => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
					. '<!-- wp:group {"tagName":"main","className":"lranm-page","layout":{"type":"constrained"}} --><main class="wp-block-group lranm-page">' . $main . '</main><!-- /wp:group -->'
					. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
			)
		);
	}

	public static function boot(): void {
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( self::YEAR ) ) );
		add_filter( 'request', array( __CLASS__, 'resolve' ) );
		add_action( 'template_redirect', array( __CLASS__, 'canonical' ), 4 );
		add_action( 'wp_loaded', array( __CLASS__, 'ensure_rules' ) );
		add_filter( 'post_type_link', array( __CLASS__, 'link' ), 10, 2 );
		add_filter( 'post_type_archive_link', static fn( $url, $type ) => self::TYPE === $type ? self::list_url() : $url, 10, 2 );
		add_filter( 'wp_unique_post_slug', array( __CLASS__, 'unique_slug' ), 10, 6 );
		add_action( 'pre_get_posts', array( __CLASS__, 'skip_unlisted' ) );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
		add_filter( 'the_content', array( __CLASS__, 'content' ), 20 );
		add_filter( 'template_include', array( __CLASS__, 'classic_template' ) );
		add_filter( 'write_your_story', static fn( $text, $post ) => self::TYPE === $post->post_type ? __( 'Eigener Zusatztext für diese Seite. Titel, Datum, Beschreibung und Flyer kommen aus Nextcloud.', 'leiterrunde-anmeldung' ) : $text, 10, 2 );
	}

	/* ------------------------------------------------------------- Abgleich */

	/** Beitrag zur Veranstaltung anlegen oder angleichen. */
	public static function sync( string $remote_id ): void {
		$event = Db::event( $remote_id );
		if ( ! $event ) {
			return;
		}
		$post   = (int) $event['post_id'] ? get_post( (int) $event['post_id'] ) : null;
		$post   = $post && self::TYPE === $post->post_type ? $post : null;
		$status = Event::is_visible( $event ) ? 'publish' : 'draft';
		if ( ! $post && 'draft' === $status ) {
			return;
		}
		$data = array(
			'post_title'   => $event['title'],
			'post_excerpt' => wp_trim_words( (string) $event['description'], 40 ),
			'post_status'  => $status,
		);
		if ( $post && $data === array_intersect_key( $post->to_array(), $data ) ) {
			return;
		}
		self::$syncing = $event;
		if ( $post ) {
			// Die Adresse bleibt, auch wenn sich der Titel ändert: Links sollen halten.
			wp_update_post( wp_slash( array( 'ID' => $post->ID ) + $data ) );
		} else {
			$id = wp_insert_post( wp_slash( $data + array( 'post_type' => self::TYPE, 'post_name' => self::slug( $event ), 'comment_status' => 'closed', 'ping_status' => 'closed' ) ) );
			if ( $id ) {
				Db::event_set_post( $remote_id, $id );
			}
		}
		self::$syncing = null;
	}

	public static function sync_all(): void {
		foreach ( Db::events() as $event ) {
			self::sync( $event['remote_id'] );
		}
	}

	/** Das Jahr steht schon in der Adresse: „Zeltlager 2027“ wird zu „zeltlager“. */
	private static function slug( array $event ): string {
		$title = (string) preg_replace( '/[\s\-–(]*\b' . self::year( $event ) . '\b\)?\s*$/u', '', $event['title'] );
		$slug  = sanitize_title( strtr( $title, array( 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss' ) ) );
		return '' !== $slug ? $slug : 'termin';
	}

	private static function year( array $event ): string {
		return substr( $event['start_date'], 0, 4 );
	}

	/** Gleiche Namen sind erlaubt, solange das Jahr verschieden ist. */
	public static function unique_slug( $slug, $post_id, $status, $type, $parent, $original ) {
		if ( self::TYPE !== $type ) {
			return $slug;
		}
		$event = self::$syncing ?? Db::event_by_post( (int) $post_id );
		if ( ! $event ) {
			return $slug;
		}
		$try = $original;
		for ( $n = 2; array_diff( self::find( $try, self::year( $event ) ), array( (int) $post_id ) ); $n++ ) {
			$try = $original . '-' . $n;
		}
		return $try;
	}

	/** @return int[] Beiträge mit diesem Namen, auf Wunsch nur aus einem Jahr. */
	private static function find( string $slug, string $year = '' ): array {
		global $wpdb;
		$sql = "SELECT p.ID FROM {$wpdb->posts} p JOIN " . Db::table( 'events' ) . ' e ON e.post_id = p.ID WHERE p.post_type = %s AND p.post_name = %s AND e.start_date LIKE %s AND e.status <> \'deleted\' ORDER BY p.ID';
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, self::TYPE, $slug, $wpdb->esc_like( $year ) . '%' ) ) );
	}

	/* ------------------------------------------------------------- Adressen */

	private static function pretty(): bool {
		return '' !== (string) get_option( 'permalink_structure' );
	}

	public static function link( $url, $post ) {
		if ( self::TYPE !== $post->post_type || '' === $post->post_name || ! self::pretty() ) {
			return $url;
		}
		$event = Db::event_by_post( $post->ID );
		return $event ? home_url( user_trailingslashit( self::BASE . '/' . self::year( $event ) . '/' . $post->post_name ) ) : $url;
	}

	/** Adresse der Veranstaltungsseite oder leer, wenn sie nicht öffentlich ist. */
	public static function url( array $event ): string {
		$id = (int) ( $event['post_id'] ?? 0 );
		return $id && 'publish' === get_post_status( $id ) ? (string) get_permalink( $id ) : '';
	}

	public static function list_url(): string {
		return self::pretty() ? home_url( user_trailingslashit( self::LIST_BASE ) ) : home_url( '/?post_type=' . self::TYPE );
	}

	/** Zeigt der Aufruf schon die Übersicht (Archiv oder eigene Seite)? */
	public static function is_list(): bool {
		return is_post_type_archive( self::TYPE ) || is_page( self::LIST_BASE );
	}

	/**
	 * Gespeicherte Adressregeln ohne unsere Adressen neu aufbauen. Nach einem
	 * Update per ZIP oder wenn ein anderes Plugin sie zurücksetzt, fehlen sie
	 * sonst, bis jemand die Permalinks von Hand speichert.
	 */
	public static function ensure_rules(): void {
		$rules = get_option( 'rewrite_rules' );
		if ( ! self::pretty() || ! is_array( $rules ) || ! $rules ) {
			return; // Leer: WordPress baut sie selbst auf.
		}
		$ours = array( '^' . self::BASE . '/([0-9]{4})/([^/]+)/?$', '^' . self::LIST_BASE . '/?$', Shortlink::RULE );
		// Nach jedem Update einmal, weil auch veraltete Regeln anderer im Weg stehen können.
		$new = get_option( self::RULES ) !== LRANM_VERSION;
		if ( ! $new && ( ! array_diff( $ours, array_keys( $rules ) ) || get_transient( 'lranm_rules_tried' ) ) ) {
			return;
		}
		update_option( self::RULES, LRANM_VERSION );
		// Entfernt ein Filter die Regeln absichtlich, nicht bei jedem Aufruf neu versuchen.
		set_transient( 'lranm_rules_tried', 1, 10 * MINUTE_IN_SECONDS );
		flush_rewrite_rules( false );
	}

	/** Eigene Seite unter /veranstaltungen/; sie hat Vorrang vor der Übersicht. Als Startseite würde WordPress nur auf / umleiten. */
	private static function own_list_page(): bool {
		$page = get_page_by_path( self::LIST_BASE );
		return $page && 'publish' === $page->post_status && ! ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $page->ID );
	}

	public static function resolve( $vars ) {
		if ( self::TYPE !== ( $vars['post_type'] ?? '' ) || is_admin() ) {
			return $vars;
		}
		if ( ! isset( $vars['name'] ) ) {
			return ! isset( $vars['p'] ) && self::pretty() && ! isset( $_GET['post_type'] ) && self::own_list_page() ? array( 'pagename' => self::LIST_BASE ) : $vars; // phpcs:ignore WordPress.Security.NonceVerification
		}
		$slug = sanitize_title( rawurldecode( (string) $vars['name'] ) );
		$ids  = self::find( $slug, (string) ( $vars[ self::YEAR ] ?? '' ) );
		if ( ! $ids ) {
			// Termin in ein anderes Jahr verschoben: canonical() leitet weiter.
			$ids = self::find( $slug );
			$ids = 1 === count( $ids ) ? $ids : array();
		}
		if ( $ids ) {
			unset( $vars['name'] );
			$vars['p'] = $ids[0];
		}
		return $vars;
	}

	public static function canonical(): void {
		$year = (string) get_query_var( self::YEAR );
		if ( '' === $year || ! is_singular( self::TYPE ) ) {
			return;
		}
		$event = Db::event_by_post( get_queried_object_id() );
		if ( $event && self::year( $event ) !== $year ) {
			wp_safe_redirect( get_permalink( get_queried_object_id() ), 301 );
			exit;
		}
	}

	/** Nur mit Schlagwort gezeigte Veranstaltungen: nicht in Suche, Sitemap, REST-Listen und fremden Listen. */
	public static function skip_unlisted( \WP_Query $q ): void {
		$types = (array) $q->get( 'post_type' );
		if ( is_admin() || $q->is_singular() || ! ( array_intersect( array( self::TYPE, 'any' ), $types ) || ( $q->is_search() && ! array_filter( $types ) ) ) ) {
			return;
		}
		$ids = array();
		foreach ( Db::events() as $e ) {
			if ( (int) $e['post_id'] && ! Event::is_listed( $e ) ) {
				$ids[] = (int) $e['post_id'];
			}
		}
		if ( $ids ) {
			$q->set( 'post__not_in', array_merge( (array) $q->get( 'post__not_in' ), $ids ) );
		}
	}

	public static function robots( $robots ) {
		$event = is_singular( self::TYPE ) ? Db::event_by_post( get_queried_object_id() ) : null;
		return $event && ! Event::is_listed( $event ) ? array( 'noindex' => true ) + (array) $robots : $robots;
	}

	/* -------------------------------------------------------------- Anzeige */

	/** Klassische Themes: Vorlage des Themes, sonst die des Plugins. */
	public static function classic_template( $template ) {
		$name = is_singular( self::TYPE ) ? 'single-' : ( is_post_type_archive( self::TYPE ) ? 'archive-' : '' );
		if ( '' === $name || wp_is_block_theme() || '' !== locate_template( $name . self::TYPE . '.php' ) ) {
			return $template;
		}
		return LRANM_DIR . 'includes/template-event.php';
	}

	public static function content( $content ) {
		if ( ! is_singular( self::TYPE ) || ! in_the_loop() || ! is_main_query() || get_the_ID() !== get_queried_object_id() ) {
			return $content;
		}
		$event = Db::event_by_post( get_the_ID() );
		return $event ? self::html( $event, (string) $content ) : $content;
	}

	public static function html( array $event, string $extra = '' ): string {
		wp_enqueue_style( 'lranm-events' );
		wp_enqueue_script( 'lranm-theme' );
		$over  = Event::is_over( $event );
		$state = Event::state( $event );
		$none  = 'none' === $state;

		// Oben nur das Wichtigste, der Rest steht ruhig neben dem Flyer.
		$top = self::fact( __( 'Wann', 'leiterrunde-anmeldung' ), esc_html( Event::long_label( $event ) ) );
		if ( '' !== $event['location'] ) {
			$address = Map::address( $event );
			$top    .= self::fact( __( 'Wo', 'leiterrunde-anmeldung' ), esc_html( $event['location'] ) . ( '' !== $address ? '<span class="lranm-place-address">' . esc_html( $address ) . '</span>' : '' ) );
		}

		$more = '';
		if ( '' !== Event::age_label( $event ) ) {
			$more .= self::fact( __( 'Alter', 'leiterrunde-anmeldung' ), esc_html( Event::age_label( $event ) ) );
		}
		if ( ! $over && '' !== $event['reg_deadline'] && ! in_array( $state, array( 'closed', 'none' ), true ) ) {
			$more .= self::fact( __( 'Anmelden bis', 'leiterrunde-anmeldung' ), esc_html( Event::day_label( $event['reg_deadline'] ) ) );
		}
		if ( ! $over && 'closed' !== $state ) {
			$more .= self::prices( $event, $none );
		}
		// Nach der Veranstaltung braucht niemand mehr die Namen.
		$team = $over ? array() : Event::options( $event )['team'];
		foreach ( array( 'leaders' => __( 'Leitung', 'leiterrunde-anmeldung' ), 'others' => __( 'Team', 'leiterrunde-anmeldung' ) ) as $k => $label ) {
			if ( ! empty( $team[ $k ] ) ) {
				$more .= self::fact( $label, esc_html( implode( ', ', $team[ $k ] ) ) );
			}
		}
		$more  = ( '' !== $more ? '<dl class="lranm-more-facts">' . $more . '</dl>' : '' ) . Map::event( $event );
		$flyer = Flyer::html( $event );
		$about = ( '' !== trim( (string) $event['description'] ) ? wpautop( esc_html( $event['description'] ) ) : '' ) . $extra;
		$plain = '' === $flyer && '' === trim( $about );

		// Reihenfolge wie auf dem Handy; auf breiten Seiten steht die Anmeldung mit den Einzelheiten rechts.
		$html  = '<div class="lranm-event alignwide"><dl class="lranm-facts">' . $top . '</dl><div class="lranm-columns' . ( $plain ? ' is-plain' : '' ) . '">' . $flyer;
		$html .= '<div class="lranm-signup">' . ( $over || $none
			? '<p class="lranm-over">' . esc_html( $over ? __( 'Diese Veranstaltung ist vorbei.', 'leiterrunde-anmeldung' ) : Controller::closed_text( $event ) ) . '</p>'
			: '<div id="anmeldung">' . Form::shortcode( array( 'event' => $event['remote_id'], 'compact' => true ) ) . '</div>' )
			. self::own( $event, $over, $none ) . '</div>';
		$html .= ( '' !== trim( $about ) ? '<div class="lranm-about">' . $about . '</div>' : '' )
			. ( '' !== $more ? '<div class="lranm-details">' . $more . '</div>' : '' ) . '</div>';
		return $html . '<p class="lranm-all"><a href="' . esc_url( self::list_url() ) . '">' . esc_html__( 'Alle Veranstaltungen', 'leiterrunde-anmeldung' ) . '</a></p></div>';
	}

	/** Links für schon angemeldete Familien, direkt unter der Anmeldung. */
	private static function own( array $event, bool $over, bool $none ): string {
		if ( $over || ( $none && ! Db::regs_by_event( $event['remote_id'] ) ) ) {
			return ''; // Wer sich vorher angemeldet hat, braucht die Links weiter.
		}
		$links = array();
		if ( Family::enabled() ) {
			$links[] = '<a href="' . esc_url( Family::url() ) . '">' . esc_html__( 'Eure Daten ansehen und ändern', 'leiterrunde-anmeldung' ) . '</a>';
		}
		if ( '' !== Withdrawal::label() ) {
			$links[] = Withdrawal::link( $event['remote_id'] );
		}
		return $links ? '<div class="lranm-own"><p>' . esc_html__( 'Schon angemeldet?', 'leiterrunde-anmeldung' ) . '</p><ul><li>' . implode( '</li><li>', $links ) . '</li></ul></div>' : '';
	}

	private static function fact( string $label, string $html ): string {
		return '<div><dt>' . esc_html( $label ) . '</dt><dd>' . $html . '</dd></div>';
	}

	/** Preise als gewöhnliche Angabe. Ohne Anmeldung zählt nur der Beitrag selbst. */
	private static function prices( array $event, bool $single ): string {
		$tickets = Ticket::all( $event );
		if ( $single || 1 === count( $tickets ) ) {
			return (float) $event['fee'] > 0 ? self::fact( __( 'Teilnahmebeitrag', 'leiterrunde-anmeldung' ), esc_html( Ticket::money( (float) $event['fee'] ) ) ) : '';
		}
		$rows = '';
		foreach ( $tickets as $id => $t ) {
			$rows .= '<li><span>' . esc_html( $t['label'] ) . ' ' . Ticket::saving_html( $event, $id ) . '</span> <span>' . Ticket::price_html( $event, $id ) . '</span></li>';
		}
		return self::fact( __( 'Teilnahmebeitrag', 'leiterrunde-anmeldung' ), '<ul class="lranm-costs">' . $rows . '</ul>' );
	}
}
