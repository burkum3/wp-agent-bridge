<?php
/**
 * Modo HUB: webs dadas de alta, secretos cifrados y llamadas a la Abilities API remota.
 *
 * @package WP_Agent_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPAB_Sites {

	const OPTION = 'wpab_sites';

	/** @return array id => web */
	public static function all() {
		$sites = (array) get_option( self::OPTION, array() );
		// La 0.1.0 creaba IDs con mayúsculas y los botones los leen con sanitize_key (minúsculas): se corrigen una vez.
		if ( array_keys( $sites ) !== array_map( 'strtolower', array_keys( $sites ) ) ) {
			$fixed = array();
			foreach ( $sites as $site ) {
				$site['id']           = strtolower( $site['id'] );
				$fixed[ $site['id'] ] = $site;
			}
			update_option( self::OPTION, $fixed, false );
			$sites = $fixed;
		}
		return $sites;
	}

	/** @return array|null */
	public static function get( $id ) {
		return self::all()[ $id ] ?? null;
	}

	/**
	 * Guarda una web. Los secretos vacíos conservan el valor anterior.
	 *
	 * @param array $in Datos ya saneados: id, name, url, token, ftp[protocol, host, port, user, pass, root].
	 * @return string ID.
	 */
	public static function save( array $in ) {
		$sites = self::all();
		$id    = $in['id'] ? $in['id'] : sanitize_key( sanitize_title( $in['name'] ) . '-' . wp_generate_password( 4, false ) ); // sanitize_key: minúsculas, igual que al leerlo de los botones.
		$old   = $sites[ $id ] ?? array();

		$sites[ $id ] = array(
			'id'     => $id,
			'name'   => $in['name'],
			'url'    => untrailingslashit( $in['url'] ),
			'token'  => '' !== $in['token'] ? self::encrypt( $in['token'] ) : ( $old['token'] ?? '' ),
			'ftp'    => array(
				'protocol' => $in['ftp']['protocol'],
				'host'     => $in['ftp']['host'],
				'port'     => $in['ftp']['port'],
				'user'     => $in['ftp']['user'],
				'pass'     => '' !== $in['ftp']['pass'] ? self::encrypt( $in['ftp']['pass'] ) : ( $old['ftp']['pass'] ?? '' ),
				'root'     => $in['ftp']['root'],
			),
			'status' => $old['status'] ?? null,
		);
		update_option( self::OPTION, $sites, false );
		return $id;
	}

	public static function delete( $id ) {
		$sites = self::all();
		unset( $sites[ $id ] );
		update_option( self::OPTION, $sites, false );
	}

	public static function set_status( $id, $ok, $message ) {
		$sites = self::all();
		if ( isset( $sites[ $id ] ) ) {
			$sites[ $id ]['status'] = array(
				'time'    => current_time( 'mysql' ),
				'ok'      => (bool) $ok,
				'message' => $message,
			);
			update_option( self::OPTION, $sites, false );
		}
	}

	/** Clave derivada de los salts de wp-config. */
	private static function key() {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function encrypt( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** @return string Texto plano, o '' si no hay valor o los salts cambiaron. */
	public static function decrypt( $stored ) {
		$raw = base64_decode( (string) $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( ! $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		return false === $plain ? '' : $plain;
	}

	/**
	 * Ejecuta una ability wpab/* en una web remota mediante la API REST del núcleo.
	 *
	 * @param array  $site    Web.
	 * @param string $ability Nombre, p. ej. wpab/site-info.
	 * @param array  $input   Entrada.
	 * @return array|WP_Error
	 */
	public static function call( array $site, $ability, array $input = array() ) {
		$defs = WPAB_Site_Abilities::defs();
		if ( ! isset( $defs[ $ability ] ) ) {
			return new WP_Error( 'wpab_ability', 'Ability desconocida. Usa una de: ' . implode( ', ', array_keys( $defs ) ) );
		}
		$token = self::decrypt( $site['token'] ?? '' );
		if ( '' === $token ) {
			return new WP_Error( 'wpab_no_token', 'Esta web no tiene token (o hay que volver a guardarlo).' );
		}

		// ?rest_route= funciona aunque la web no tenga enlaces permanentes.
		$url  = add_query_arg( 'rest_route', '/wp-abilities/v1/abilities/' . $ability . '/run', trailingslashit( $site['url'] ) );
		$args = array(
			'timeout'   => in_array( $ability, array( 'wpab/update', 'wpab/install-plugin' ), true ) ? 300 : 60,
			'headers'   => array(
				'X-WPAB-Token' => $token,
				'Accept'       => 'application/json',
			),
			// shortcut: sin verificar SSL solo para webs *.local/*.test (certificados de Local); quitar si molesta.
			'sslverify' => ! preg_match( '/\.(local|test)$/', (string) wp_parse_url( $site['url'], PHP_URL_HOST ) ),
		);

		// El núcleo exige GET para abilities de solo lectura (input en la query) y POST para el resto (input en JSON).
		if ( ! empty( $defs[ $ability ]['readonly'] ) ) {
			$args['method'] = 'GET';
			if ( $input ) {
				$url = add_query_arg( array( 'input' => $input ), $url );
			}
		} else {
			$args['method']                  = 'POST';
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $input ? array( 'input' => $input ) : new stdClass() );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code ) {
			$message = is_array( $body ) && isset( $body['message'] ) ? $body['message'] : 'Respuesta inesperada';
			return new WP_Error( is_array( $body ) && isset( $body['code'] ) ? $body['code'] : 'wpab_http', "HTTP $code: $message" );
		}
		return is_array( $body ) ? $body : array( 'result' => $body );
	}
}
