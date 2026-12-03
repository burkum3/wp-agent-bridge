<?php
/**
 * Autocomprobación sin WordPress (stubs mínimos) de lo crítico: token, cifrado, rutas FTP y lotes.
 * Uso: php -d extension=sodium -d extension=mbstring tests/selfcheck.php
 */

define( 'ABSPATH', __DIR__ );
define( 'WPAB_DIR', dirname( __DIR__ ) . '/' );
define( 'WPAB_VERSION', 'test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'MB_IN_BYTES', 1048576 );

$GLOBALS['opts'] = array();
class WP_Error {
	public function __construct( public $code = '', public $message = '', public $data = null ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function get_transient( $k ) { return get_option( "_t_$k" ); }
function set_transient( $k, $v ) { return update_option( "_t_$k", $v ); }
function delete_transient( $k ) { unset( $GLOBALS['opts'][ "_t_$k" ] ); }
function user_can( $id, $cap ) { return 7 === $id; }
function wp_salt( $s ) { return "salt-$s"; }
function current_time() { return '2026-12-03 00:00:00'; }
function add_action() {}
function add_filter() {}
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $k ) ); }
function sanitize_title( $t ) { return strtolower( preg_replace( '/\W+/', '-', $t ) ); }
function wp_generate_password() { return 'AbX9'; }
function untrailingslashit( $u ) { return rtrim( $u, '/' ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function rest_url( $p ) { return 'https://hubmdp.local/wp-json/' . $p; }

require WPAB_DIR . 'includes/site/class-wpab-token.php';
require WPAB_DIR . 'includes/hub/class-wpab-sites.php';
require WPAB_DIR . 'includes/hub/class-wpab-ftp.php';
require WPAB_DIR . 'includes/hub/class-wpab-hub.php';

function check( $label, $cond ) {
	echo ( $cond ? 'OK   ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $GLOBALS['failed'] = true; }
}
$code = static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : $r;

// Token.
$token = 'wpab_' . bin2hex( random_bytes( 32 ) );
update_option( WPAB_Token::HASH, hash( 'sha256', $token ) );
update_option( WPAB_Token::USER, 7 );
$run = '/wp-abilities/v1/wpab/site-info/run';
check( 'ruta ajena rechazada', 'wpab_route' === $code( WPAB_Token::check( $token, '/wp/v2/users', true, '1.1.1.1' ) ) );
check( 'ability de otro plugin rechazada', 'wpab_route' === $code( WPAB_Token::check( $token, '/wp-abilities/v1/otro/cosa/run', true, '1.1.1.1' ) ) );
check( 'sin HTTPS rechazado', 'wpab_https' === $code( WPAB_Token::check( $token, $run, false, '1.1.1.1' ) ) );
check( 'token válido → admin 7', 7 === WPAB_Token::check( $token, $run, true, '1.1.1.1' ) );
for ( $i = 0; $i < 5; $i++ ) {
	$last = WPAB_Token::check( 'malo', $run, true, '2.2.2.2' );
}
check( '5 fallos → token no válido', 'wpab_token' === $code( $last ) );
check( 'sexto intento bloqueado aunque el token sea bueno', 'wpab_locked' === $code( WPAB_Token::check( $token, $run, true, '2.2.2.2' ) ) );
check( 'otra IP no bloqueada', 7 === WPAB_Token::check( $token, $run, true, '3.3.3.3' ) );
update_option( WPAB_Token::USER, 8 );
check( 'usuario sin permisos rechazado', 'wpab_user' === $code( WPAB_Token::check( $token, $run, true, '3.3.3.3' ) ) );

// Cifrado.
$enc = WPAB_Sites::encrypt( 'secreto ñ' );
check( 'cifrado ida y vuelta', 'secreto ñ' === WPAB_Sites::decrypt( $enc ) && false === strpos( $enc, 'secreto' ) );
check( 'cifrado manipulado → vacío', '' === WPAB_Sites::decrypt( substr( $enc, 0, -4 ) . 'AAAA' ) );
check( 'vacío → vacío', '' === WPAB_Sites::decrypt( '' ) );

// Rutas FTP.
$ftp  = new ReflectionClass( 'WPAB_Ftp' );
$conn = $ftp->newInstanceWithoutConstructor();
$root = $ftp->getProperty( 'root' );
$root->setValue( $conn, '' );
check( 'raíz vacía → relativa al inicio', 'wp-config.php' === $conn->path( '/wp-config.php' ) && '.' === $conn->path( '' ) );
$root->setValue( $conn, '/public_html' );
check( 'raíz configurada', '/public_html/wp-content' === $conn->path( 'wp-content' ) );

// Lotes: 7 webs inexistentes → 5 procesadas con error, 2 pendientes.
$r = WPAB_Hub::run( array( 'sites' => array( 'a', 'b', 'c', 'd', 'e', 'f', 'g' ), 'ability' => 'wpab/site-info' ) );
check( 'lote de 5, fallos anotados, 2 pendientes', 5 === $r['done'] && 5 === $r['failed'] && array( 'f', 'g' ) === $r['pending'] );
$r = WPAB_Hub::run( array( 'sites' => array( 'a', 'b' ), 'ability' => 'wpab/update' ) );
check( 'update va de una en una', 1 === $r['done'] && array( 'b' ) === $r['pending'] );

// IDs: los botones leen el ID con sanitize_key; debe encontrar la web.
update_option( WPAB_Sites::OPTION, array() );
$id = WPAB_Sites::save( array( 'id' => '', 'name' => 'Prueba', 'url' => 'https://x.local/', 'token' => '', 'ftp' => array( 'protocol' => '', 'host' => '', 'port' => 0, 'user' => '', 'pass' => '', 'root' => '' ) ) );
check( 'ID nuevo en minúsculas y encontrable', $id === sanitize_key( $id ) && null !== WPAB_Sites::get( sanitize_key( $id ) ) );
update_option( WPAB_Sites::OPTION, array( 'vieja-AbX9' => array( 'id' => 'vieja-AbX9', 'name' => 'Vieja' ) ) );
check( 'web guardada con mayúsculas se corrige', 'Vieja' === ( WPAB_Sites::get( sanitize_key( 'vieja-AbX9' ) )['name'] ?? '' ) );

// Configuración de Claude Desktop: conserva lo que había y deja copia.
$dir  = sys_get_temp_dir() . '/wpab-claude-' . getmypid();
@mkdir( $dir );
$path = $dir . '/claude_desktop_config.json';
file_put_contents( $path, '{"mcpServers":{"otro":{"command":"x"}},"preferences":{}}' );
$server = array( 'command' => 'npx', 'env' => array( 'WP_API_URL' => 'https://hubmdp.local/wp-json/wpab/mcp' ) );
check( 'escribe la config de Claude', true === WPAB_Hub::write_claude_config( $path, $server ) );
$saved = json_decode( file_get_contents( $path ), true );
check( 'conserva otros servidores y añade el nuestro', 'x' === $saved['mcpServers']['otro']['command'] && 'npx' === $saved['mcpServers']['wp-agent-bridge']['command'] );
check( 'los {} vacíos siguen siendo {}', false !== strpos( file_get_contents( $path ), '"preferences": {}' ) );
check( 'deja copia .bak', is_file( $path . '.bak' ) );
file_put_contents( $path, '{roto' );
check( 'JSON roto: no lo toca', is_wp_error( WPAB_Hub::write_claude_config( $path, $server ) ) && '{roto' === file_get_contents( $path ) );
check( 'sin Claude instalado: error', is_wp_error( WPAB_Hub::write_claude_config( $dir . '/no-existe/c.json', $server ) ) );
array_map( 'unlink', glob( $dir . '/*' ) );
rmdir( $dir );

echo empty( $GLOBALS['failed'] ) ? "\nTodo OK\n" : "\nHAY FALLOS\n";
exit( empty( $GLOBALS['failed'] ) ? 0 : 1 );
