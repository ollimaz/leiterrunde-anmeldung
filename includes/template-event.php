<?php
/**
 * Vorlage für klassische Themes: eine Veranstaltung oder die Übersicht.
 *
 * Ein Theme kann sie mit single-lranm_event.php und archive-lranm_event.php ersetzen.
 *
 * @package LeiterrundeAnmeldung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
echo '<main class="lranm-page lranm-page--classic">';
if ( is_singular() ) {
	while ( have_posts() ) {
		the_post();
		the_title( '<h1 class="entry-title">', '</h1>' );
		the_content();
	}
} else {
	echo '<h1 class="page-title">' . esc_html__( 'Veranstaltungen', 'leiterrunde-anmeldung' ) . '</h1>';
	echo LeiterrundeAnmeldung\EventList::shortcode( array( 'vergangene' => 'ja' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
}
echo '</main>';
get_footer();
