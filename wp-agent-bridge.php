<?php
/**
 * Plugin Name: WP Agent Bridge
 * Plugin URI: https://github.com/burkum3/wp-agent-bridge
 * Description: Conecta Claude Desktop (MCP) con las webs en mantenimiento. Modo SITIO en cada web, modo HUB en el WordPress local.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 8.0
 * Author: MDP Marketing Digital Pymes
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-agent-bridge
 */

defined( 'ABSPATH' ) || exit;

define( 'WPAB_VERSION', '0.1.0' );
define( 'WPAB_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPAB_FILE', __FILE__ );

// Actualizaciones desde las releases públicas de GitHub (solo el asset wp-agent-bridge.zip es un paquete válido).
require WPAB_DIR . 'lib/plugin-update-checker/plugin-update-checker.php';
$wpab_updater = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker( 'https://github.com/burkum3/wp-agent-bridge/', __FILE__, 'wp-agent-bridge' );
$wpab_updater->getVcsApi()->enableReleaseAssets( '/wp-agent-bridge\.zip($|[?&#])/i', YahnisElsts\PluginUpdateChecker\v5p7\Vcs\Api::REQUIRE_RELEASE_ASSETS );

require WPAB_DIR . 'includes/class-wpab-log.php';
require WPAB_DIR . 'includes/class-wpab-abilities.php';
require WPAB_DIR . 'includes/class-wpab-settings.php';
require WPAB_DIR . 'includes/site/class-wpab-site-abilities.php'; // El hub también usa sus definiciones (método HTTP de cada ability).

if ( 'hub' === get_option( 'wpab_mode', 'site' ) ) {
	require WPAB_DIR . 'includes/hub/class-wpab-sites.php';
	require WPAB_DIR . 'includes/hub/class-wpab-ftp.php';
	require WPAB_DIR . 'includes/hub/class-wpab-hub.php';
	WPAB_Hub::init();
} else {
	require WPAB_DIR . 'includes/site/class-wpab-token.php';
	WPAB_Token::init();
	WPAB_Site_Abilities::init();
}

WPAB_Settings::init();
