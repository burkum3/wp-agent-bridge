<?php
/**
 * Página Ajustes → WP Agent Bridge. Cada modo pinta su panel en el hook wpab_panel.
 *
 * @package WP_Agent_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPAB_Settings {

	const PAGE = 'wpab';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	public static function menu() {
		add_options_page( 'WP Agent Bridge', 'WP Agent Bridge', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function register() {
		register_setting(
			'wpab_mode',
			'wpab_mode',
			array(
				'type'              => 'string',
				'default'           => 'site',
				'sanitize_callback' => static fn( $v ) => 'hub' === $v ? 'hub' : 'site',
			)
		);
		register_setting( 'wpab_abilities', WPAB_Abilities::DISABLED, array( 'sanitize_callback' => array( 'WPAB_Abilities', 'sanitize_disabled' ) ) );
	}

	/** URL de la página del plugin. */
	public static function url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'options-general.php?page=' . self::PAGE ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$mode = get_option( 'wpab_mode', 'site' );
		echo '<div class="wrap"><h1>WP Agent Bridge</h1>';
		settings_errors();
		self::notice();
		echo '<form method="post" action="options.php">';
		settings_fields( 'wpab_mode' );
		echo '<table class="form-table"><tr><th>' . esc_html__( 'Modo', 'wp-agent-bridge' ) . '</th><td><select name="wpab_mode">';
		printf( '<option value="site" %s>%s</option>', selected( $mode, 'site', false ), esc_html__( 'SITIO (web remota)', 'wp-agent-bridge' ) );
		printf( '<option value="hub" %s>%s</option>', selected( $mode, 'hub', false ), esc_html__( 'HUB (WordPress local)', 'wp-agent-bridge' ) );
		echo '</select> ';
		submit_button( __( 'Cambiar modo', 'wp-agent-bridge' ), 'secondary', 'submit', false );
		echo '</td></tr></table></form><hr>';

		do_action( 'wpab_panel' );

		WPAB_Log::render();
		echo '</div>';
	}

	/**
	 * Comprueba nonce y permisos de las acciones admin-post y redirige con un aviso.
	 *
	 * @param string $action Acción.
	 */
	public static function check( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sin permisos.', 'wp-agent-bridge' ), 403 );
		}
		check_admin_referer( $action );
	}

	public static function back( $message = '' ) {
		wp_safe_redirect( self::url( $message ? array( 'wpab_msg' => rawurlencode( $message ) ) : array() ) );
		exit;
	}

	/** Muestra el aviso que dejó back(). */
	public static function notice() {
		if ( isset( $_GET['wpab_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo muestra texto.
			printf( '<div class="notice notice-info"><p>%s</p></div>', esc_html( sanitize_text_field( wp_unslash( $_GET['wpab_msg'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}
}
