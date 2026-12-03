<?php
/**
 * Registro de acciones: fecha, ability, parámetros y resultado.
 *
 * @package WP_Agent_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPAB_Log {

	const OPTION = 'wpab_log';
	const MAX    = 500;

	/**
	 * Añade una entrada (la más reciente primero).
	 *
	 * @param string $ability Nombre de la ability.
	 * @param mixed  $params  Entrada recibida.
	 * @param mixed  $result  Resultado o WP_Error.
	 */
	public static function add( $ability, $params, $result ) {
		$log = get_option( self::OPTION, array() );
		array_unshift(
			$log,
			array(
				'time'    => current_time( 'mysql' ),
				'user'    => get_current_user_id(),
				'ability' => $ability,
				'params'  => self::short( $params ),
				'ok'      => ! is_wp_error( $result ),
				'result'  => is_wp_error( $result ) ? $result->get_error_message() : self::short( $result ),
			)
		);
		update_option( self::OPTION, array_slice( $log, 0, self::MAX ), false );
	}

	/** @return array */
	public static function all() {
		return get_option( self::OPTION, array() );
	}

	/**
	 * JSON recortado: el log no debe guardar ficheros enteros ni contraseñas.
	 *
	 * @param mixed $value Valor.
	 * @return string
	 */
	private static function short( $value ) {
		if ( is_array( $value ) ) {
			foreach ( array( 'content', 'token', 'password' ) as $secret ) {
				if ( isset( $value[ $secret ] ) ) {
					$value[ $secret ] = '[' . strlen( (string) $value[ $secret ] ) . ' bytes]';
				}
			}
		}
		$json = (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return strlen( $json ) > 500 ? substr( $json, 0, 500 ) . '…' : $json;
	}

	/** Tabla HTML con las últimas entradas. */
	public static function render( $limit = 50 ) {
		echo '<h2>' . esc_html__( 'Registro', 'wp-agent-bridge' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>Fecha</th><th>Ability</th><th>Parámetros</th><th>Resultado</th></tr></thead><tbody>';
		$rows = array_slice( self::all(), 0, $limit );
		if ( ! $rows ) {
			echo '<tr><td colspan="4">' . esc_html__( 'Sin acciones todavía.', 'wp-agent-bridge' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			printf(
				'<tr><td>%s</td><td><code>%s</code></td><td><code>%s</code></td><td>%s %s</td></tr>',
				esc_html( $row['time'] ),
				esc_html( $row['ability'] ),
				esc_html( $row['params'] ),
				$row['ok'] ? '✅' : '❌',
				esc_html( $row['result'] )
			);
		}
		echo '</tbody></table>';
	}
}
