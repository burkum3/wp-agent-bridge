<?php
/**
 * Modo HUB: abilities para Claude, panel de webs y servidor MCP propio.
 *
 * @package WP_Agent_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPAB_Hub {

	/** Webs por llamada en lotes normales; las acciones lentas van de una en una. */
	const BATCH      = 5;
	const SLOW       = array( 'wpab/update', 'wpab/install-plugin' );
	const MCP_SERVER = 'wpab-hub';

	public static function init() {
		WPAB_Abilities::register_all( 'wpab-hub', 'WP Agent Bridge: hub', self::defs() );
		add_action( 'mcp_adapter_init', array( __CLASS__, 'mcp_server' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice_mcp' ) );
		add_action( 'wpab_panel', array( __CLASS__, 'panel' ) );
		add_action( 'admin_post_wpab_site_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_wpab_site_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_wpab_site_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_wpab_claude_config', array( __CLASS__, 'handle_claude_config' ) );
	}

	public static function defs() {
		$site  = array(
			'type'        => 'string',
			'description' => 'ID de la web (ver wpab/hub-list-sites).',
		);
		$path  = array(
			'type'        => 'string',
			'description' => 'Ruta relativa a la raíz FTP configurada.',
		);
		$guide = '';
		foreach ( WPAB_Site_Abilities::defs() as $name => $def ) {
			$guide .= "\n- $name: {$def['description']}" . ( empty( $def['input'] ) ? '' : ' Input: ' . wp_json_encode( $def['input']['properties'] ) );
		}
		$ftp = static fn( array $props, array $required ) => array(
			'type'       => 'object',
			'properties' => array( 'site' => $site ) + $props,
			'required'   => array_merge( array( 'site' ), $required ),
		);

		return array(
			'wpab/hub-list-sites'  => array(
				'label'       => 'Listar webs',
				'description' => 'Lista las webs dadas de alta en el hub: id, nombre, URL, si tienen WordPress (token) y/o FTP, y su último estado.',
				'cap'         => 'manage_options',
				'readonly'    => true,
				'callback'    => array( __CLASS__, 'list_sites' ),
			),
			'wpab/hub-site-status' => array(
				'label'       => 'Estado de una web',
				'description' => 'Conecta con una web y devuelve su información (WordPress, PHP, tema, constructor, salud).',
				'cap'         => 'manage_options',
				'readonly'    => true,
				'input'       => array(
					'type'       => 'object',
					'properties' => array( 'site' => $site ),
					'required'   => array( 'site' ),
				),
				'callback'    => array( __CLASS__, 'site_status' ),
			),
			'wpab/hub-run'         => array(
				'label'       => 'Ejecutar en webs',
				'description' => 'Ejecuta una ability en una o varias webs WordPress. Procesa hasta ' . self::BATCH . ' webs por llamada (1 si es update o install-plugin); si "pending" no está vacío, vuelve a llamar con esas webs. Si una web falla, las demás siguen. Abilities disponibles:' . $guide,
				'cap'         => 'manage_options',
				'destructive' => true,
				'input'       => array(
					'type'       => 'object',
					'properties' => array(
						'sites'   => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'IDs de web, o ["all"] para todas las que tienen token.',
						),
						'ability' => array( 'type' => 'string', 'enum' => array_keys( WPAB_Site_Abilities::defs() ) ),
						'input'   => array( 'type' => 'object' ),
					),
					'required'   => array( 'sites', 'ability' ),
				),
				'callback'    => array( __CLASS__, 'run' ),
			),
			'wpab/ftp-list'        => array(
				'label'       => 'FTP: listar carpeta',
				'description' => 'Lista archivos y carpetas por FTP/FTPS/SFTP. Sirve también para webs que no son WordPress.',
				'cap'         => 'manage_options',
				'readonly'    => true,
				'input'       => $ftp( array( 'path' => $path ), array() ),
				'callback'    => static fn( $in ) => self::ftp( 'list', $in ),
			),
			'wpab/ftp-read'        => array(
				'label'       => 'FTP: leer archivo',
				'description' => 'Lee un archivo (máx. 2 MB). Si es binario se devuelve en base64.',
				'cap'         => 'manage_options',
				'readonly'    => true,
				'input'       => $ftp( array( 'path' => $path ), array( 'path' ) ),
				'callback'    => static fn( $in ) => self::ftp( 'read', $in ),
			),
			'wpab/ftp-write'       => array(
				'label'       => 'FTP: escribir archivo',
				'description' => 'Crea o sobrescribe un archivo. "content" es texto, o base64 si "base64" es true.',
				'cap'         => 'manage_options',
				'destructive' => true,
				'input'       => $ftp(
					array(
						'path'    => $path,
						'content' => array( 'type' => 'string' ),
						'base64'  => array( 'type' => 'boolean', 'default' => false ),
					),
					array( 'path', 'content' )
				),
				'callback'    => static fn( $in ) => self::ftp( 'write', $in ),
			),
			'wpab/ftp-delete'      => array(
				'label'       => 'FTP: borrar',
				'description' => 'Borra un archivo o una carpeta vacía.',
				'cap'         => 'manage_options',
				'destructive' => true,
				'input'       => $ftp( array( 'path' => $path ), array( 'path' ) ),
				'callback'    => static fn( $in ) => self::ftp( 'delete', $in ),
			),
			'wpab/ftp-rename'      => array(
				'label'       => 'FTP: renombrar o mover',
				'description' => 'Renombra o mueve un archivo o carpeta.',
				'cap'         => 'manage_options',
				'destructive' => true,
				'input'       => $ftp(
					array(
						'path' => $path,
						'to'   => $path,
					),
					array( 'path', 'to' )
				),
				'callback'    => static fn( $in ) => self::ftp( 'rename', $in ),
			),
			'wpab/ftp-mkdir'       => array(
				'label'       => 'FTP: crear carpeta',
				'description' => 'Crea una carpeta.',
				'cap'         => 'manage_options',
				'input'       => $ftp( array( 'path' => $path ), array( 'path' ) ),
				'callback'    => static fn( $in ) => self::ftp( 'mkdir', $in ),
			),
		);
	}

	/* ---------- Abilities ---------- */

	public static function list_sites() {
		$out = array();
		foreach ( WPAB_Sites::all() as $site ) {
			$out[] = array(
				'id'        => $site['id'],
				'name'      => $site['name'],
				'url'       => $site['url'],
				'wordpress' => '' !== $site['token'],
				'ftp'       => $site['ftp']['protocol'] ? $site['ftp']['protocol'] : false,
				'status'    => $site['status'],
			);
		}
		return array( 'sites' => $out );
	}

	public static function site_status( array $in ) {
		$site = WPAB_Sites::get( $in['site'] );
		if ( ! $site ) {
			return new WP_Error( 'wpab_site', 'No existe la web ' . $in['site'] );
		}
		$result = WPAB_Sites::call( $site, 'wpab/site-info' );
		WPAB_Sites::set_status( $site['id'], ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : 'OK' );
		return $result;
	}

	public static function run( array $in ) {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		$ids = $in['sites'];
		if ( array( 'all' ) === $ids ) {
			$ids = array_keys( array_filter( WPAB_Sites::all(), static fn( $s ) => '' !== $s['token'] ) );
		}
		$size    = in_array( $in['ability'], self::SLOW, true ) ? 1 : self::BATCH;
		$now     = array_slice( $ids, 0, $size );
		$results = array();
		foreach ( $now as $id ) {
			$site = WPAB_Sites::get( $id );
			// Cualquier error de una web se anota y el lote sigue.
			$result = $site ? WPAB_Sites::call( $site, $in['ability'], (array) ( $in['input'] ?? array() ) ) : new WP_Error( 'wpab_site', 'No existe la web' );
			if ( $site && 'wpab/site-info' === $in['ability'] ) {
				WPAB_Sites::set_status( $id, ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : 'OK' );
			}
			$results[ $id ] = is_wp_error( $result )
				? array( 'ok' => false, 'error' => $result->get_error_message() )
				: array( 'ok' => true, 'result' => $result );
		}
		return array(
			'ability' => $in['ability'],
			'done'    => count( $results ),
			'failed'  => count( array_filter( $results, static fn( $r ) => ! $r['ok'] ) ),
			'results' => $results,
			'pending' => array_values( array_slice( $ids, $size ) ),
		);
	}

	/**
	 * Todas las abilities FTP pasan por aquí.
	 *
	 * @param string $op Operación: list, read, write, delete, rename o mkdir.
	 * @param array  $in Entrada.
	 * @return array|WP_Error
	 */
	public static function ftp( $op, array $in ) {
		$site = WPAB_Sites::get( $in['site'] );
		if ( ! $site ) {
			return new WP_Error( 'wpab_site', 'No existe la web ' . $in['site'] );
		}
		$conn = WPAB_Ftp::connect( $site );
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}
		$path = $in['path'] ?? '';
		switch ( $op ) {
			case 'list':
				return $conn->listing( $path );
			case 'read':
				return $conn->read( $path );
			case 'write':
				$data = ! empty( $in['base64'] ) ? base64_decode( $in['content'], true ) : $in['content']; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				return false === $data ? new WP_Error( 'wpab_base64', 'El contenido no es base64 válido.' ) : $conn->write( $path, $data );
			case 'delete':
				return $conn->delete( $path );
			case 'rename':
				return $conn->rename( $path, $in['to'] );
			case 'mkdir':
				return $conn->mkdir( $path );
		}
		return new WP_Error( 'wpab_ftp_op', 'Operación FTP desconocida.' );
	}

	/* ---------- MCP ---------- */

	public static function mcp_server( $adapter ) {
		$disabled = (array) get_option( WPAB_Abilities::DISABLED, array() );
		$adapter->create_server(
			self::MCP_SERVER,
			'wpab',
			'mcp',
			'WP Agent Bridge Hub',
			'Mantenimiento de webs WordPress y acceso FTP desde el hub.',
			WPAB_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			null,
			array_values( array_diff( array_keys( self::defs() ), $disabled ) )
		);
	}

	public static function notice_mcp() {
		if ( current_user_can( 'activate_plugins' ) && ! class_exists( '\WP\MCP\Core\McpAdapter' ) ) {
			echo '<div class="notice notice-error"><p><strong>WP Agent Bridge (hub):</strong> instala y activa el plugin <em>MCP Adapter</em> para que Claude pueda conectarse.</p></div>';
		}
	}

	/* ---------- Panel ---------- */

	public static function panel() {
		$sites = WPAB_Sites::all();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo elige qué web precargar en el formulario.
		$edit = isset( $_GET['edit'] ) ? WPAB_Sites::get( sanitize_key( wp_unslash( $_GET['edit'] ) ) ) : null;

		echo '<h2>Webs</h2><table class="widefat striped"><thead><tr><th>Nombre</th><th>URL</th><th>WordPress</th><th>FTP</th><th>Último estado</th><th></th></tr></thead><tbody>';
		if ( ! $sites ) {
			echo '<tr><td colspan="6">Aún no hay webs.</td></tr>';
		}
		foreach ( $sites as $site ) {
			$status = $site['status'];
			printf(
				'<tr><td><strong>%s</strong><br><code>%s</code></td><td><a href="%s" target="_blank" rel="noopener">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td>',
				esc_html( $site['name'] ),
				esc_html( $site['id'] ),
				esc_url( $site['url'] ),
				esc_html( $site['url'] ),
				'' !== $site['token'] ? '🔑' : '—',
				esc_html( $site['ftp']['protocol'] ? strtoupper( $site['ftp']['protocol'] ) : '—' ),
				$status ? esc_html( ( $status['ok'] ? '✅ ' : '❌ ' ) . $status['time'] . ' · ' . $status['message'] ) : '—'
			);
			self::post_button( 'wpab_site_test', $site['id'], 'Probar conexión' );
			printf( ' <a class="button" href="%s">Editar</a> ', esc_url( WPAB_Settings::url( array( 'edit' => $site['id'] ) ) ) );
			self::post_button( 'wpab_site_delete', $site['id'], 'Borrar', '¿Borrar ' . $site['name'] . ' del hub?' );
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		$v   = static fn( $key, $default = '' ) => esc_attr( $edit ? ( $edit[ $key ] ?? $default ) : $default );
		$f   = static fn( $key, $default = '' ) => esc_attr( $edit ? ( $edit['ftp'][ $key ] ?? $default ) : $default );
		$pro = $edit ? $edit['ftp']['protocol'] : '';
		echo '<h2>' . ( $edit ? 'Editar web' : 'Añadir web' ) . '</h2>';
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'wpab_site_save' );
		echo '<input type="hidden" name="action" value="wpab_site_save"><input type="hidden" name="id" value="' . $v( 'id' ) . '"><table class="form-table">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $v escapa.
		$secret_hint = $edit ? '<p class="description">Déjalo vacío para conservar el actual.</p>' : '';
		$rows        = array(
			'Nombre'           => '<input name="name" class="regular-text" required value="' . $v( 'name' ) . '">',
			'URL'              => '<input name="url" type="url" class="regular-text" required placeholder="https://cliente.com" value="' . $v( 'url' ) . '">',
			'Token'            => '<input name="token" type="password" class="regular-text" autocomplete="off"><p class="description">Opcional: solo para webs WordPress con el plugin en modo SITIO.</p>' . $secret_hint,
			'FTP: protocolo'   => '<select name="ftp_protocol"><option value="">Sin FTP</option>'
				. '<option value="ftp" ' . selected( $pro, 'ftp', false ) . '>FTP</option>'
				. '<option value="ftps" ' . selected( $pro, 'ftps', false ) . '>FTPS (explícito)</option>'
				. '<option value="sftp" ' . selected( $pro, 'sftp', false ) . '>SFTP</option></select>',
			'FTP: servidor'    => '<input name="ftp_host" class="regular-text" value="' . $f( 'host' ) . '">',
			'FTP: puerto'      => '<input name="ftp_port" type="number" class="small-text" value="' . $f( 'port' ) . '"><p class="description">Vacío = 21 (FTP/FTPS) o 22 (SFTP).</p>',
			'FTP: usuario'     => '<input name="ftp_user" class="regular-text" autocomplete="off" value="' . $f( 'user' ) . '">',
			'FTP: contraseña'  => '<input name="ftp_pass" type="password" class="regular-text" autocomplete="off">' . $secret_hint,
			'FTP: ruta raíz'   => '<input name="ftp_root" class="regular-text" placeholder="/public_html" value="' . $f( 'root' ) . '"><p class="description">Vacío = carpeta de inicio del usuario.</p>',
		);
		foreach ( $rows as $label => $field ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td>' . $field . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- campos construidos arriba con valores escapados.
		}
		echo '</table>';
		submit_button( $edit ? 'Guardar cambios' : 'Añadir web' );
		echo '</form>';

		self::claude_box();
		WPAB_Abilities::render_toggles( self::defs() );
		echo '<p>Servidor MCP: <code>' . esc_html( rest_url( 'wpab/mcp' ) ) . '</code> · ID <code>' . esc_html( self::MCP_SERVER ) . '</code></p>';
	}

	/** Caja «Conectar Claude Desktop»: un botón que deja Claude Desktop configurado. */
	private static function claude_box() {
		$key  = 'wpab_claude_json_' . get_current_user_id();
		$json = get_transient( $key );
		delete_transient( $key );
		echo '<h2>Conectar Claude Desktop</h2>';
		if ( $json ) {
			// Solo si no se pudo escribir el archivo: plan B para copiar a mano.
			printf( '<div class="notice notice-warning inline"><p>No pude escribir la configuración de Claude Desktop yo solo. Copia esto en <code>%s</code>:</p>', esc_html( self::claude_config_path() ) );
			printf( '<textarea class="large-text code" rows="16" readonly onclick="this.select()">%s</textarea></div>', esc_textarea( $json ) );
		}
		$connected = self::claude_connected();
		echo '<p>' . ( $connected ? '✅ Claude Desktop ya está conectado a este hub.' : 'Cierra Claude Desktop, pulsa el botón y vuelve a abrirlo. Nada más.' ) . '</p>';
		self::post_button( 'wpab_claude_config', 'claude', $connected ? 'Volver a conectar Claude Desktop' : 'Conectar Claude Desktop' );
	}

	/** Ruta de claude_desktop_config.json en este ordenador (el hub corre en tu equipo con Local). */
	public static function claude_config_path() {
		$home = getenv( 'USERPROFILE' ) ? getenv( 'USERPROFILE' ) : getenv( 'HOME' );
		if ( 'Darwin' === PHP_OS_FAMILY ) {
			return $home ? $home . '/Library/Application Support/Claude/claude_desktop_config.json' : '';
		}
		$local   = getenv( 'LOCALAPPDATA' ) ? getenv( 'LOCALAPPDATA' ) : $home . '\AppData\Local';
		$roaming = getenv( 'APPDATA' ) ? getenv( 'APPDATA' ) : $home . '\AppData\Roaming';
		// Claude Desktop de la Microsoft Store usa Local\Claude-Data\claude_<id>\; el instalador clásico, Roaming\Claude\.
		$candidates = array_merge(
			(array) glob( $local . '\Claude-Data\claude_*\claude_desktop_config.json' ),
			array( $roaming . '\Claude\claude_desktop_config.json' )
		);
		foreach ( $candidates as $file ) {
			if ( is_file( $file ) ) {
				return $file;
			}
		}
		$dirs = (array) glob( $local . '\Claude-Data\claude_*', GLOB_ONLYDIR );
		return $dirs ? $dirs[0] . '\claude_desktop_config.json' : $roaming . '\Claude\claude_desktop_config.json';
	}

	private static function claude_connected() {
		$path   = self::claude_config_path();
		$config = $path && is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return rest_url( 'wpab/mcp' ) === ( $config['mcpServers']['wp-agent-bridge']['env']['WP_API_URL'] ?? '' );
	}

	/**
	 * Añade o sustituye el servidor "wp-agent-bridge" sin tocar el resto. Deja copia en .bak.
	 *
	 * @param string $path   Ruta del archivo.
	 * @param array  $server Bloque del servidor.
	 * @return true|WP_Error
	 */
	public static function write_claude_config( $path, array $server ) {
		if ( ! $path || ! is_dir( dirname( $path ) ) ) {
			return new WP_Error( 'wpab_claude_missing', 'No encuentro Claude Desktop en este ordenador.' );
		}
		$config = new stdClass();
		if ( is_file( $path ) ) {
			// Objetos (no arrays) para que los {} vacíos del archivo sigan siendo {} al guardar.
			$config = json_decode( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! $config instanceof stdClass ) {
				return new WP_Error( 'wpab_claude_json', 'El archivo de Claude Desktop no es JSON válido; no lo toco.' );
			}
			copy( $path, $path . '.bak' );
		}
		if ( ! isset( $config->mcpServers ) || ! $config->mcpServers instanceof stdClass ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$config->mcpServers = new stdClass(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		$config->mcpServers->{'wp-agent-bridge'} = $server; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$json = wp_json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return $json && file_put_contents( $path, $json ) ? true : new WP_Error( 'wpab_claude_write', 'No se pudo escribir ' . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	public static function handle_claude_config() {
		WPAB_Settings::check( 'wpab_claude_config_claude' );
		$user = wp_get_current_user();
		$name = 'Claude Desktop (WP Agent Bridge)';
		// Una sola contraseña activa: borra las anteriores con el mismo nombre.
		foreach ( WP_Application_Passwords::get_user_application_passwords( $user->ID ) as $item ) {
			if ( $name === $item['name'] ) {
				WP_Application_Passwords::delete_application_password( $user->ID, $item['uuid'] );
			}
		}
		$created = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => $name ) );
		if ( is_wp_error( $created ) ) {
			WPAB_Settings::back( 'No se pudo crear la contraseña de aplicación: ' . $created->get_error_message() );
		}
		$server = array(
			'command' => 'npx',
			'args'    => array( '-y', '@automattic/mcp-wordpress-remote@latest' ),
			'env'     => array(
				'WP_API_URL'                   => rest_url( 'wpab/mcp' ),
				'WP_API_USERNAME'              => $user->user_login,
				'WP_API_PASSWORD'              => $created[0],
				'OAUTH_ENABLED'                => 'false',
				'WP_API_TIMEOUT_MS'            => '600000',
				// Node no confía en el certificado de Local; solo afecta a la conexión con este hub.
				'NODE_TLS_REJECT_UNAUTHORIZED' => '0',
			),
		);
		$written = self::write_claude_config( self::claude_config_path(), $server );
		if ( true === $written ) {
			WPAB_Settings::back( 'Listo. Abre Claude Desktop (si estaba abierto, ciérralo del todo, también desde la bandeja, y vuelve a abrirlo).' );
		}
		set_transient( 'wpab_claude_json_' . $user->ID, wp_json_encode( array( 'mcpServers' => array( 'wp-agent-bridge' => $server ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 2 * MINUTE_IN_SECONDS );
		WPAB_Settings::back( $written->get_error_message() );
	}

	private static function post_button( $action, $id, $label, $confirm = '' ) {
		printf( '<form method="post" action="%s" style="display:inline">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( $action . '_' . $id );
		printf(
			'<input type="hidden" name="action" value="%s"><input type="hidden" name="id" value="%s"><button class="button" %s>%s</button></form>',
			esc_attr( $action ),
			esc_attr( $id ),
			$confirm ? 'onclick="return confirm(\'' . esc_js( $confirm ) . '\')"' : '',
			esc_html( $label )
		);
	}

	private static function posted_id() {
		return isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- se verifica en cada handler.
	}

	public static function handle_save() {
		WPAB_Settings::check( 'wpab_site_save' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verificado arriba.
		$text = static fn( $key ) => isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		// Los secretos no se sanean como texto (pueden tener cualquier carácter); solo se quitan las barras de WP.
		$raw      = static fn( $key ) => isset( $_POST[ $key ] ) ? trim( (string) wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$protocol = in_array( $text( 'ftp_protocol' ), array( 'ftp', 'ftps', 'sftp' ), true ) ? $text( 'ftp_protocol' ) : '';
		$url      = esc_url_raw( $text( 'url' ), array( 'https', 'http' ) );
		// phpcs:enable
		if ( ! $url || '' === $text( 'name' ) ) {
			WPAB_Settings::back( 'Faltan el nombre o una URL válida.' );
		}
		WPAB_Sites::save(
			array(
				'id'    => self::posted_id(),
				'name'  => $text( 'name' ),
				'url'   => $url,
				'token' => $raw( 'token' ),
				'ftp'   => array(
					'protocol' => $protocol,
					'host'     => $text( 'ftp_host' ),
					'port'     => absint( $text( 'ftp_port' ) ),
					'user'     => $text( 'ftp_user' ),
					'pass'     => $raw( 'ftp_pass' ),
					'root'     => $text( 'ftp_root' ),
				),
			)
		);
		WPAB_Settings::back( 'Web guardada.' );
	}

	public static function handle_delete() {
		$id = self::posted_id();
		WPAB_Settings::check( 'wpab_site_delete_' . $id );
		WPAB_Sites::delete( $id );
		WPAB_Settings::back( 'Web borrada del hub.' );
	}

	public static function handle_test() {
		$id = self::posted_id();
		WPAB_Settings::check( 'wpab_site_test_' . $id );
		$site = WPAB_Sites::get( $id );
		if ( ! $site ) {
			WPAB_Settings::back( 'No existe esa web.' );
		}
		$parts = array();
		$ok    = true;
		if ( '' !== $site['token'] ) {
			$info    = WPAB_Sites::call( $site, 'wpab/site-info' );
			$ok      = ! is_wp_error( $info );
			$parts[] = $ok ? 'WordPress ' . $info['wordpress'] . ' / PHP ' . $info['php'] : 'WP: ' . $info->get_error_message();
		}
		if ( $site['ftp']['protocol'] ) {
			$conn    = WPAB_Ftp::connect( $site );
			$list    = is_wp_error( $conn ) ? $conn : $conn->listing( '' );
			$ok      = $ok && ! is_wp_error( $list );
			$parts[] = is_wp_error( $list ) ? 'FTP: ' . $list->get_error_message() : 'FTP OK';
		}
		$message = $parts ? implode( ' · ', $parts ) : 'No hay token ni FTP que probar.';
		WPAB_Sites::set_status( $id, $ok && $parts, $message );
		WPAB_Settings::back( $message );
	}
}
