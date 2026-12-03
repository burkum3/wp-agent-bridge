<?php
/**
 * Modo SITIO: token del hub. Solo autentica las rutas REST wpab/* de la Abilities API.
 *
 * @package WP_Agent_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPAB_Token {

	const HASH      = 'wpab_token_hash';
	const USER      = 'wpab_user_id';
	const HEADER    = 'HTTP_X_WPAB_TOKEN';
	const MAX_FAILS = 5;
	const LOCK      = 15 * MINUTE_IN_SECONDS;
	const ROUTE     = '#^/wp-abilities/v1/abilities/wpab/[a-z0-9-]+(/run)?$#';

	public static function init() {
		// Prioridad 90: antes de rest_cookie_check_errors (100).
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'authenticate' ), 90 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_wpab_token_generate', array( __CLASS__, 'generate' ) );
		add_action( 'admin_post_wpab_token_revoke', array( __CLASS__, 'revoke' ) );
		add_action( 'wpab_panel', array( __CLASS__, 'panel' ) );
	}

	public static function register() {
		register_setting( 'wpab_site', self::USER, array( 'sanitize_callback' => 'absint' ) );
	}

	/**
	 * @param WP_Error|null|true $result Resultado de autenticaciones previas.
	 * @return WP_Error|null|true
	 */
	public static function authenticate( $result ) {
		$token = isset( $_SERVER[ self::HEADER ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ self::HEADER ] ) ) : '';
		if ( ! empty( $result ) || '' === $token ) {
			return $result;
		}
		$check = self::check( $token, self::route(), self::secure(), self::ip() );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		wp_set_current_user( $check );
		return true;
	}

	/**
	 * Valida token, ruta, HTTPS e intentos. Devuelve el ID del administrador o un WP_Error.
	 *
	 * @return int|WP_Error
	 */
	public static function check( $token, $route, $secure, $ip ) {
		if ( ! preg_match( self::ROUTE, $route ) ) {
			return new WP_Error( 'wpab_route', 'El token solo sirve para las abilities wpab/*.', array( 'status' => 403 ) );
		}
		if ( ! $secure ) {
			return new WP_Error( 'wpab_https', 'El token solo se acepta por HTTPS.', array( 'status' => 403 ) );
		}
		$key   = 'wpab_fails_' . md5( $ip );
		$fails = (int) get_transient( $key );
		if ( $fails >= self::MAX_FAILS ) {
			return new WP_Error( 'wpab_locked', 'Demasiados intentos fallidos. Espera 15 minutos.', array( 'status' => 429 ) );
		}
		$hash = (string) get_option( self::HASH, '' );
		if ( '' === $hash || ! hash_equals( $hash, hash( 'sha256', $token ) ) ) {
			set_transient( $key, $fails + 1, self::LOCK );
			return new WP_Error( 'wpab_token', 'Token no válido.', array( 'status' => 401 ) );
		}
		delete_transient( $key );
		$user_id = (int) get_option( self::USER, 0 );
		if ( ! $user_id || ! user_can( $user_id, 'manage_options' ) ) {
			return new WP_Error( 'wpab_user', 'Elige un administrador en Ajustes → WP Agent Bridge.', array( 'status' => 500 ) );
		}
		return $user_id;
	}

	/** Ruta REST actual, sirva por /wp-json/ o por ?rest_route=. */
	private static function route() {
		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
		return '/' . trim( (string) $route, '/' );
	}

	private static function secure() {
		return is_ssl() || ( defined( 'WPAB_ALLOW_HTTP' ) && WPAB_ALLOW_HTTP && 'local' === wp_get_environment_type() );
	}

	private static function ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	public static function generate() {
		WPAB_Settings::check( 'wpab_token_generate' );
		$token = 'wpab_' . bin2hex( random_bytes( 32 ) );
		update_option( self::HASH, hash( 'sha256', $token ), false );
		// Se guarda 2 minutos solo para mostrarlo una vez; panel() lo borra al pintarlo.
		set_transient( 'wpab_new_token_' . get_current_user_id(), $token, 2 * MINUTE_IN_SECONDS );
		WPAB_Settings::back();
	}

	public static function revoke() {
		WPAB_Settings::check( 'wpab_token_revoke' );
		delete_option( self::HASH );
		WPAB_Settings::back( 'Token revocado. El hub ya no puede conectarse.' );
	}

	public static function panel() {
		$key = 'wpab_new_token_' . get_current_user_id();
		$new = get_transient( $key );
		delete_transient( $key );

		echo '<h2>' . esc_html__( 'Conexión con el hub', 'wp-agent-bridge' ) . '</h2>';
		if ( ! is_ssl() ) {
			echo '<div class="notice notice-warning inline"><p>Esta web no está en HTTPS: el token no funcionará.</p></div>';
		}
		if ( $new ) {
			printf(
				'<div class="notice notice-success inline"><p><strong>Copia el token ahora, no se volverá a mostrar:</strong></p><p><input type="text" class="large-text code" readonly value="%s" onclick="this.select()"></p></div>',
				esc_attr( $new )
			);
		}
		$has = (bool) get_option( self::HASH );
		echo '<p>' . ( $has ? '🔑 Hay un token activo.' : 'No hay token. Genera uno y pégalo en el hub.' ) . '</p><p>';
		self::button( 'wpab_token_generate', $has ? 'Regenerar token' : 'Generar token', $has ? 'El token anterior dejará de funcionar. ¿Seguir?' : '' );
		if ( $has ) {
			self::button( 'wpab_token_revoke', 'Revocar token', '¿Revocar el token?' );
		}
		echo '</p>';

		echo '<form method="post" action="options.php">';
		settings_fields( 'wpab_site' );
		echo '<table class="form-table"><tr><th>' . esc_html__( 'Actuar como', 'wp-agent-bridge' ) . '</th><td>';
		wp_dropdown_users(
			array(
				'role'             => 'administrator',
				'name'             => self::USER,
				'selected'         => (int) get_option( self::USER, 0 ),
				'show_option_none' => '— Elegir administrador —',
			)
		);
		echo '<p class="description">Las acciones del hub se ejecutan con los permisos de este administrador (no se crean usuarios).</p></td></tr></table>';
		submit_button();
		echo '</form>';

		WPAB_Abilities::render_toggles( WPAB_Site_Abilities::defs() );
	}

	private static function button( $action, $label, $confirm ) {
		printf( '<form method="post" action="%s" style="display:inline-block;margin-right:8px">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( $action );
		printf(
			'<input type="hidden" name="action" value="%s"><button class="button" %s>%s</button></form>',
			esc_attr( $action ),
			$confirm ? 'onclick="return confirm(\'' . esc_js( $confirm ) . '\')"' : '',
			esc_html( $label )
		);
	}
}
