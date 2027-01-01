<?php
namespace LeiterrundeAnmeldung;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Einstellungen. Konstanten in wp-config.php haben Vorrang. */
final class Settings {

	const OPTION   = 'lranm_settings';
	const FEATURES = 'lranm_nc_features';

	public static function defaults(): array {
		return array(
			'sync_url'        => '',
			'secret'          => '',
			'allow_http'      => 0,
			'allowed_ips'     => '',
			'sender_name'     => '',
			'sender_email'    => '',
			'contact_email'   => '',
			'ops_email'       => '',
			'trusted_proxies' => '',
			'retention_days'  => 30,
			'mail_cancelled'  => 1,
			'mail_paid'       => 1,
			'mail_changed'    => 1,
			'mail_check_days' => 7,
			'withdraw_label'  => 'Vertrag widerrufen',
			'withdraw_confirm' => 'Widerruf bestätigen',
			'bank_holder'     => '',
			'bank_iban'       => '',
			'bank_bic'        => '',
			'bank_name'       => '',
			'link_domain'     => '',
		);
	}

	public static function all(): array {
		$s = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $s ) ? array_intersect_key( $s, self::defaults() ) : array() );
	}

	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	public static function secret(): string {
		if ( defined( 'LR_SHARED_SECRET' ) ) {
			return (string) constant( 'LR_SHARED_SECRET' );
		}
		return (string) Crypto::decrypt( (string) self::get( 'secret' ) );
	}

	/** Geprüfte Sync-URL oder leerer String. */
	public static function sync_url(): string {
		$url = trim( defined( 'LR_NC_SYNC_URL' ) ? (string) constant( 'LR_NC_SYNC_URL' ) : (string) self::get( 'sync_url' ) );
		return self::url_allowed( $url, (bool) self::get( 'allow_http' ) ) ? $url : '';
	}

	/**
	 * HTTPS ist Pflicht. HTTP nur mit ausdrücklicher Entwicklungs-Einstellung
	 * und nur zu lokalen Hosts.
	 */
	public static function url_allowed( string $url, bool $allow_http ): bool {
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( $p['scheme'] ?? '' );
		if ( 'https' === $scheme ) {
			return true;
		}
		return 'http' === $scheme && $allow_http && self::is_local_host( $p['host'] );
	}

	public static function is_local_host( string $host ): bool {
		$host = strtolower( trim( $host, '[]' ) );
		if ( 'localhost' === $host || preg_match( '/(\.localhost|\.local|\.test|\.internal)$/', $host ) ) {
			return true;
		}
		return false !== filter_var( $host, FILTER_VALIDATE_IP )
			&& false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	public static function contact_email(): string {
		$mail = (string) self::get( 'contact_email' );
		return '' !== $mail ? $mail : (string) self::get( 'sender_email' );
	}

	public static function ops_email(): string {
		$mail = (string) self::get( 'ops_email' );
		return '' !== $mail ? $mail : (string) get_option( 'admin_email' );
	}

	public static function retention_seconds(): int {
		return max( 1, (int) self::get( 'retention_days' ) ) * DAY_IN_SECONDS;
	}

	/** Was die Nextcloud-App zusätzlich kann. Sie meldet es bei jedem Push und jedem Abgleich. */
	public static function set_nc_features( $features ): void {
		$features = array_values( array_filter( is_array( $features ) ? $features : array(), static fn( $f ) => is_string( $f ) && preg_match( '/^[a-z_]{1,40}$/D', $f ) ) );
		if ( get_option( self::FEATURES, array() ) !== $features ) {
			update_option( self::FEATURES, $features );
		}
	}

	public static function nc_can( string $feature ): bool {
		return in_array( $feature, (array) get_option( self::FEATURES, array() ), true );
	}

	/** Sanitize-Callback der Settings API. */
	public static function sanitize( $input ): array {
		$old   = self::all();
		$input = is_array( $input ) ? $input : array();
		$text  = static fn( string $k ): string => sanitize_text_field( is_scalar( $input[ $k ] ?? null ) ? (string) $input[ $k ] : '' );
		$mail  = static fn( string $k ): string => (string) sanitize_email( $text( $k ) );
		$new   = array(
			'allow_http'     => empty( $input['allow_http'] ) ? 0 : 1,
			'mail_cancelled' => empty( $input['mail_cancelled'] ) ? 0 : 1,
			'mail_paid'      => empty( $input['mail_paid'] ) ? 0 : 1,
			'mail_changed'   => empty( $input['mail_changed'] ) ? 0 : 1,
			'mail_check_days' => min( 60, max( 0, (int) $text( 'mail_check_days' ) ) ),
			'withdraw_label' => $text( 'withdraw_label' ),
			'withdraw_confirm' => $text( 'withdraw_confirm' ),
			'sender_name'    => $text( 'sender_name' ),
			'sender_email'   => $mail( 'sender_email' ),
			'contact_email'  => $mail( 'contact_email' ),
			'ops_email'      => $mail( 'ops_email' ),
			'retention_days' => min( 730, max( 1, (int) $text( 'retention_days' ) ) ),
			'bank_holder'    => $text( 'bank_holder' ),
			'bank_name'      => $text( 'bank_name' ),
			'bank_iban'      => preg_replace( '/[^A-Z0-9]/', '', strtoupper( $text( 'bank_iban' ) ) ),
			'bank_bic'       => preg_replace( '/[^A-Z0-9]/', '', strtoupper( $text( 'bank_bic' ) ) ),
		);

		// Ein Tippfehler darf eine gültige Angabe nicht still löschen.
		foreach ( array( 'sender_email' => __( 'Absenderadresse', 'leiterrunde-anmeldung' ), 'contact_email' => __( 'Kontakt für Familien', 'leiterrunde-anmeldung' ), 'ops_email' => __( 'Störungsmeldungen an', 'leiterrunde-anmeldung' ) ) as $k => $label ) {
			if ( '' !== $text( $k ) && ! is_email( $text( $k ) ) ) {
				/* translators: %s: Name des Feldes */
				self::error( $k, sprintf( __( '„%s“ ist keine gültige E-Mail-Adresse. Der alte Wert bleibt.', 'leiterrunde-anmeldung' ), $label ) );
				$new[ $k ] = $old[ $k ];
			}
		}
		if ( '' !== $new['bank_iban'] && ! self::valid_iban( $new['bank_iban'] ) ) {
			self::error( 'bank_iban', __( 'Die IBAN stimmt nicht, bitte auf Zahlendreher prüfen. Der alte Wert bleibt.', 'leiterrunde-anmeldung' ) );
			$new['bank_iban'] = $old['bank_iban'];
		}

		$url = esc_url_raw( trim( $text( 'sync_url' ) ), array( 'http', 'https' ) );
		if ( '' !== $url && ! self::url_allowed( $url, (bool) $new['allow_http'] ) ) {
			self::error( 'sync_url', __( 'Die Sync-Adresse muss mit https:// beginnen. HTTP ist nur mit der Entwicklungs-Einstellung und nur für lokale Adressen erlaubt.', 'leiterrunde-anmeldung' ) );
			$url = $old['sync_url'];
		}
		$new['sync_url'] = $url;

		$domain = rtrim( $text( 'link_domain' ), '/' );
		if ( '' !== $domain ) {
			$domain = preg_match( '~^https?://~i', $domain ) ? strtolower( $domain ) : 'https://' . strtolower( $domain );
			$home   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( ! preg_match( '~^https?://([a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9-]+)*(:\d{1,5})?)$~D', $domain ) || wp_parse_url( $domain, PHP_URL_HOST ) === $home ) {
				self::error( 'link_domain', __( 'Die Kurzdomain muss eine eigene Domain ohne Pfad sein, zum Beispiel link.example.org.', 'leiterrunde-anmeldung' ) );
				$domain = $old['link_domain'];
			}
		}
		$new['link_domain'] = $domain;

		$proxies = array();
		$raw     = is_scalar( $input['trusted_proxies'] ?? null ) ? (string) $input['trusted_proxies'] : '';
		foreach ( preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) as $entry ) {
			if ( ClientIp::valid_range( $entry ) ) {
				$proxies[] = $entry;
			} else {
				self::error( 'proxy', __( 'Ein Eintrag bei „Vertrauenswürdige Proxys“ ist keine gültige IP-Adresse und wurde entfernt.', 'leiterrunde-anmeldung' ) );
			}
		}
		$new['trusted_proxies'] = implode( "\n", $proxies );

		$raw     = is_scalar( $input['allowed_ips'] ?? null ) ? (string) $input['allowed_ips'] : '';
		$entries = preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		if ( array_filter( $entries, static fn( $e ) => ! ClientIp::valid_range( $e ) ) ) {
			// Nicht einfach weglassen: Eine leere Liste hebt die Einschränkung auf.
			self::error( 'allowed_ips', __( 'Ein Eintrag bei „Nur diese Adressen“ ist keine gültige IP-Adresse. Die Liste ist unverändert.', 'leiterrunde-anmeldung' ) );
			$new['allowed_ips'] = $old['allowed_ips'];
		} else {
			$new['allowed_ips'] = implode( "\n", $entries );
		}

		// Leeres Feld = unverändert. WordPress ruft diesen Callback beim ersten
		// Speichern zweimal auf, daher bereits verschlüsselte Werte durchreichen.
		$secret = is_scalar( $input['secret'] ?? null ) ? trim( (string) $input['secret'] ) : '';
		if ( ! empty( $input['secret_clear'] ) ) {
			$new['secret'] = '';
		} elseif ( '' === $secret ) {
			$new['secret'] = $old['secret'];
		} elseif ( null !== Crypto::decrypt( $secret ) ) {
			$new['secret'] = $secret;
		} else {
			$new['secret'] = Crypto::encrypt( $secret );
		}
		return $new;
	}

	/** Prüfziffer nach ISO 7064, damit Überweisungen nicht ins Leere gehen. */
	private static function valid_iban( string $iban ): bool {
		if ( ! preg_match( '/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/D', $iban ) || ( str_starts_with( $iban, 'DE' ) && 22 !== strlen( $iban ) ) ) {
			return false;
		}
		$rest = 0;
		foreach ( str_split( substr( $iban, 4 ) . substr( $iban, 0, 4 ) ) as $c ) {
			foreach ( str_split( (string) ( ctype_alpha( $c ) ? ord( $c ) - 55 : $c ) ) as $d ) {
				$rest = ( $rest * 10 + (int) $d ) % 97;
			}
		}
		return 1 === $rest;
	}

	private static function error( string $code, string $message ): void {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION, 'lranm_' . $code, $message );
		}
	}
}
