<?php
/**
 * Modo SITIO: abilities de mantenimiento. Nada ejecuta PHP arbitrario ni edita archivos.
 *
 * @package WP_Agent_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPAB_Site_Abilities {

	public static function init() {
		WPAB_Abilities::register_all( 'wpab-mantenimiento', 'WP Agent Bridge: mantenimiento', self::defs() );
	}

	/** @return array Definiciones (también las lee el hub para saber si usar GET o POST). */
	public static function defs() {
		$id = array( 'type' => 'integer', 'minimum' => 1 );
		return array(
			'wpab/site-info'      => array(
				'label'       => 'Información del sitio',
				'description' => 'Versión de WordPress y PHP, tema, constructor detectado (Elementor, etc.) y resumen de salud del sitio.',
				'cap'         => 'manage_options',
				'readonly'    => true,
				'callback'    => array( __CLASS__, 'site_info' ),
			),
			'wpab/list-content'   => array(
				'label'       => 'Listar páginas o entradas',
				'description' => 'Lista páginas o entradas con id, título, estado, fecha y si usan Elementor.',
				'cap'         => 'edit_pages',
				'readonly'    => true,
				'input'       => array(
					'type'       => 'object',
					'properties' => array(
						'type'     => array( 'type' => 'string', 'enum' => array( 'page', 'post' ), 'default' => 'page' ),
						'search'   => array( 'type' => 'string' ),
						'page'     => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
						'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50 ),
					),
				),
				'callback'    => array( __CLASS__, 'list_content' ),
			),
			'wpab/get-content'    => array(
				'label'       => 'Leer contenido',
				'description' => 'Devuelve título, estado y contenido (post_content) de una página o entrada.',
				'cap'         => 'edit_pages',
				'readonly'    => true,
				'input'       => array(
					'type'       => 'object',
					'properties' => array( 'id' => $id ),
					'required'   => array( 'id' ),
				),
				'callback'    => array( __CLASS__, 'get_content' ),
			),
			'wpab/list-updates'   => array(
				'label'       => 'Plugins, temas y núcleo',
				'description' => 'Lista plugins y temas instalados (activos o no) con su actualización pendiente, y si hay versión nueva de WordPress.',
				'cap'         => 'update_plugins',
				'readonly'    => true,
				'callback'    => array( __CLASS__, 'list_updates' ),
			),
			'wpab/install-plugin' => array(
				'label'       => 'Instalar plugin',
				'description' => 'Instala un plugin de wordpress.org por su slug y opcionalmente lo activa.',
				'cap'         => 'install_plugins',
				'input'       => array(
					'type'       => 'object',
					'properties' => array(
						'slug'     => array( 'type' => 'string', 'pattern' => '^[a-z0-9-]+$' ),
						'activate' => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'slug' ),
				),
				'callback'    => array( __CLASS__, 'install_plugin' ),
			),
			'wpab/toggle-plugin'  => array(
				'label'       => 'Activar o desactivar plugin',
				'description' => 'Activa o desactiva un plugin instalado. "plugin" es el archivo, p. ej. "akismet/akismet.php" (ver wpab/list-updates).',
				'cap'         => 'activate_plugins',
				'destructive' => true,
				'input'       => array(
					'type'       => 'object',
					'properties' => array(
						'plugin' => array( 'type' => 'string' ),
						'active' => array( 'type' => 'boolean' ),
					),
					'required'   => array( 'plugin', 'active' ),
				),
				'callback'    => array( __CLASS__, 'toggle_plugin' ),
			),
			'wpab/update'         => array(
				'label'       => 'Actualizar',
				'description' => 'Actualiza plugins, temas o el núcleo con el Upgrader de WordPress. "items": archivos de plugin o slugs de tema; vacío = todos los que tengan actualización.',
				'cap'         => 'update_plugins',
				'destructive' => true,
				'input'       => array(
					'type'       => 'object',
					'properties' => array(
						'type'  => array( 'type' => 'string', 'enum' => array( 'plugin', 'theme', 'core' ) ),
						'items' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'default' => array() ),
					),
					'required'   => array( 'type' ),
				),
				'callback'    => array( __CLASS__, 'update' ),
			),
		);
	}

	public static function site_info() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$theme  = wp_get_theme();
		$health = get_transient( 'health-check-site-status-result' ); // Lo guarda la pantalla Salud del sitio.
		return array(
			'name'      => get_bloginfo( 'name' ),
			'url'       => home_url(),
			'wordpress' => get_bloginfo( 'version' ),
			'php'       => PHP_VERSION,
			'theme'     => array(
				'name'    => $theme->get( 'Name' ),
				'version' => $theme->get( 'Version' ),
				'parent'  => $theme->parent() ? $theme->parent()->get( 'Name' ) : null,
			),
			'builders'  => self::builders(),
			'health'    => $health ? json_decode( $health, true ) : null,
			'debug'     => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'plugin'    => WPAB_VERSION,
		);
	}

	/** @return string[] Constructores detectados. */
	private static function builders() {
		$found = array();
		$map   = array(
			'Elementor'     => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
			'Elementor Pro' => defined( 'ELEMENTOR_PRO_VERSION' ) ? ELEMENTOR_PRO_VERSION : null,
			'Divi'          => defined( 'ET_BUILDER_VERSION' ) ? ET_BUILDER_VERSION : null,
			'WPBakery'      => defined( 'WPB_VC_VERSION' ) ? WPB_VC_VERSION : null,
			'Beaver'        => defined( 'FL_BUILDER_VERSION' ) ? FL_BUILDER_VERSION : null,
			'Bricks'        => defined( 'BRICKS_VERSION' ) ? BRICKS_VERSION : null,
		);
		foreach ( $map as $name => $version ) {
			if ( $version ) {
				$found[ $name ] = $version;
			}
		}
		return $found;
	}

	public static function list_content( array $in ) {
		$query = new WP_Query(
			array(
				'post_type'      => $in['type'] ?? 'page',
				'post_status'    => 'any',
				's'              => $in['search'] ?? '',
				'paged'          => $in['page'] ?? 1,
				'posts_per_page' => $in['per_page'] ?? 50,
				'orderby'        => 'modified',
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = array(
				'id'        => $post->ID,
				'title'     => $post->post_title,
				'status'    => $post->post_status,
				'modified'  => $post->post_modified,
				'link'      => get_permalink( $post ),
				'elementor' => 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ),
			);
		}
		return array(
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
			'items' => $items,
		);
	}

	public static function get_content( array $in ) {
		$post = get_post( $in['id'] );
		if ( ! $post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
			return new WP_Error( 'wpab_not_found', 'No existe esa página o entrada.' );
		}
		return array(
			'id'        => $post->ID,
			'type'      => $post->post_type,
			'title'     => $post->post_title,
			'status'    => $post->post_status,
			'modified'  => $post->post_modified,
			'link'      => get_permalink( $post ),
			'elementor' => 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ),
			'content'   => $post->post_content,
		);
	}

	private static function load_admin() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	}

	public static function list_updates() {
		self::load_admin();
		wp_update_plugins();
		wp_update_themes();
		wp_version_check();
		$plugin_updates = get_site_transient( 'update_plugins' )->response ?? array();
		$theme_updates  = get_site_transient( 'update_themes' )->response ?? array();

		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			$plugins[] = array(
				'plugin'  => $file,
				'name'    => $data['Name'],
				'version' => $data['Version'],
				'active'  => is_plugin_active( $file ),
				'update'  => isset( $plugin_updates[ $file ] ) ? $plugin_updates[ $file ]->new_version : null,
			);
		}
		$themes = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$themes[] = array(
				'theme'   => $slug,
				'name'    => $theme->get( 'Name' ),
				'version' => $theme->get( 'Version' ),
				'active'  => get_stylesheet() === $slug,
				'update'  => $theme_updates[ $slug ]['new_version'] ?? null,
			);
		}
		$core = get_core_updates();
		return array(
			'core'    => array(
				'version' => get_bloginfo( 'version' ),
				'update'  => ( $core && 'upgrade' === $core[0]->response ) ? $core[0]->current : null,
			),
			'plugins' => $plugins,
			'themes'  => $themes,
		);
	}

	public static function install_plugin( array $in ) {
		self::load_admin();
		$api = plugins_api( 'plugin_information', array( 'slug' => $in['slug'], 'fields' => array( 'sections' => false ) ) );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $api->download_link );
		if ( true !== $result ) {
			return self::upgrader_error( $result, $skin );
		}
		$file = $upgrader->plugin_info();
		if ( ! empty( $in['activate'] ) ) {
			$active = activate_plugin( $file );
			if ( is_wp_error( $active ) ) {
				return $active;
			}
		}
		return array(
			'installed' => $file,
			'version'   => $api->version,
			'active'    => ! empty( $in['activate'] ),
		);
	}

	public static function toggle_plugin( array $in ) {
		self::load_admin();
		$file = $in['plugin'];
		if ( ! isset( get_plugins()[ $file ] ) ) {
			return new WP_Error( 'wpab_not_found', 'Ese plugin no está instalado.' );
		}
		if ( plugin_basename( WPAB_FILE ) === $file ) {
			return new WP_Error( 'wpab_self', 'No se puede desactivar WP Agent Bridge desde el hub.' );
		}
		if ( $in['active'] ) {
			$result = activate_plugin( $file );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		} else {
			deactivate_plugins( $file );
		}
		return array(
			'plugin' => $file,
			'active' => is_plugin_active( $file ),
		);
	}

	public static function update( array $in ) {
		self::load_admin();
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 );
		}
		$skin = new WP_Ajax_Upgrader_Skin();

		if ( 'core' === $in['type'] ) {
			wp_version_check();
			$updates = get_core_updates();
			if ( ! $updates || 'upgrade' !== $updates[0]->response ) {
				return array( 'core' => 'Ya está en la última versión.' );
			}
			$result = ( new Core_Upgrader( $skin ) )->upgrade( $updates[0] );
			return is_wp_error( $result ) || ! $result ? self::upgrader_error( $result, $skin ) : array( 'core' => $result );
		}

		if ( 'plugin' === $in['type'] ) {
			wp_update_plugins();
			$pending  = array_keys( get_site_transient( 'update_plugins' )->response ?? array() );
			$upgrader = new Plugin_Upgrader( $skin );
		} else {
			wp_update_themes();
			$pending  = array_keys( get_site_transient( 'update_themes' )->response ?? array() );
			$upgrader = new Theme_Upgrader( $skin );
		}
		$items = empty( $in['items'] ) ? $pending : array_values( array_intersect( $in['items'], $pending ) );
		if ( ! $items ) {
			return array( 'updated' => array(), 'message' => 'No hay actualizaciones pendientes para eso.' );
		}
		$results = $upgrader->bulk_upgrade( $items );
		$out     = array();
		foreach ( (array) $results as $item => $result ) {
			$out[ $item ] = is_wp_error( $result ) ? $result->get_error_message() : ( $result ? 'ok' : 'error' );
		}
		wp_clean_plugins_cache();
		return array(
			'updated'  => $out,
			'messages' => $skin->get_error_messages(),
		);
	}

	/**
	 * Convierte el resultado de un Upgrader en WP_Error legible.
	 *
	 * @return WP_Error
	 */
	private static function upgrader_error( $result, WP_Ajax_Upgrader_Skin $skin ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return $skin->get_errors();
		}
		return new WP_Error( 'wpab_upgrader', 'No se pudo completar. ¿Hay acceso directo al sistema de archivos (FS_METHOD)?' );
	}
}
