<?php
/**
 * Registro común de abilities: permisos, activación desde el panel y log.
 *
 * Cada definición: label, description, cap, readonly, destructive (opcional),
 * input (JSON Schema o null) y callback (recibe el input como array).
 *
 * @package WP_Agent_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPAB_Abilities {

	const DISABLED = 'wpab_disabled';

	/**
	 * @param string $category Slug de categoría.
	 * @param string $label    Nombre de la categoría.
	 * @param array  $defs     Definiciones nombre => args.
	 */
	public static function register_all( $category, $label, array $defs ) {
		add_action(
			'wp_abilities_api_categories_init',
			static function () use ( $category, $label ) {
				wp_register_ability_category(
					$category,
					array(
						'label'       => $label,
						'description' => $label,
					)
				);
			}
		);

		add_action(
			'wp_abilities_api_init',
			static function () use ( $category, $defs ) {
				$disabled = (array) get_option( self::DISABLED, array() );
				foreach ( $defs as $name => $def ) {
					if ( in_array( $name, $disabled, true ) ) {
						continue;
					}
					wp_register_ability( $name, self::args( $name, $def, $category ) );
				}
			}
		);
	}

	/**
	 * Construye los args de wp_register_ability().
	 *
	 * @return array
	 */
	private static function args( $name, array $def, $category ) {
		$args = array(
			'label'               => $def['label'],
			'description'         => $def['description'],
			'category'            => $category,
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => static function () use ( $def ) {
				return current_user_can( $def['cap'] );
			},
			'execute_callback'    => static function ( $input = null ) use ( $name, $def ) {
				$result = call_user_func( $def['callback'], is_array( $input ) ? $input : array() );
				WPAB_Log::add( $name, $input, $result );
				return $result;
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => ! empty( $def['readonly'] ),
					// Nunca destructive+idempotent a la vez: el núcleo exigiría DELETE y el hub siempre usa GET/POST.
					'destructive' => ! empty( $def['destructive'] ),
					'idempotent'  => false,
				),
			),
		);
		if ( ! empty( $def['input'] ) ) {
			$args['input_schema'] = $def['input'];
		}
		return $args;
	}

	/**
	 * Checkboxes para activar/desactivar abilities (dentro de un form de options.php).
	 *
	 * @param array $defs Definiciones.
	 */
	public static function render_toggles( array $defs ) {
		$disabled = (array) get_option( self::DISABLED, array() );
		echo '<h2>' . esc_html__( 'Abilities activas', 'wp-agent-bridge' ) . '</h2><form method="post" action="options.php">';
		settings_fields( 'wpab_abilities' );
		// Campo vacío para que desmarcar todas también se guarde.
		echo '<input type="hidden" name="' . esc_attr( self::DISABLED ) . '[]" value="">';
		echo '<table class="form-table">';
		foreach ( $defs as $name => $def ) {
			printf(
				'<tr><th><code>%1$s</code></th><td><label><input type="checkbox" name="%2$s[]" value="%1$s" %3$s> %4$s</label><p class="description">%5$s</p></td></tr>',
				esc_attr( $name ),
				esc_attr( self::DISABLED ),
				checked( in_array( $name, $disabled, true ), true, false ),
				esc_html__( 'Desactivar', 'wp-agent-bridge' ),
				esc_html( $def['label'] . ' — ' . $def['description'] )
			);
		}
		echo '</table>';
		submit_button();
		echo '</form>';
	}

	/** @return string[] */
	public static function sanitize_disabled( $value ) {
		return array_values( array_filter( array_map( 'sanitize_text_field', (array) $value ) ) );
	}
}
