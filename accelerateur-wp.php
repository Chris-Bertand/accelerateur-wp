<?php
/**
 * Plugin Name:       Accélérateur WP – audit et vitesse pour Elementor
 * Description:       Analyse les performances du site et d'Elementor, mesure l'avant/après, et applique des optimisations réversibles : cache, scripts, images WebP, base de données.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       accelerateur-wp
 */

defined( 'ABSPATH' ) || exit;

define( 'AWP_VERSION', '1.0.0' );
define( 'AWP_FILE', __FILE__ );
define( 'AWP_DIR', plugin_dir_path( __FILE__ ) );
define( 'AWP_URL', plugin_dir_url( __FILE__ ) );
define( 'AWP_CACHE_DIR', WP_CONTENT_DIR . '/cache/accelerateur-wp' );

foreach ( array( 'util', 'settings', 'compat', 'cache', 'assets', 'frontend', 'elementor', 'database', 'images', 'unused', 'analyzer', 'vitals', 'profiler', 'audit', 'rest', 'admin' ) as $awp_part ) {
	require_once AWP_DIR . 'includes/class-' . $awp_part . '.php';
}
unset( $awp_part );

register_activation_hook( __FILE__, array( 'AWP_Settings', 'on_activate' ) );
register_deactivation_hook( __FILE__, array( 'AWP_Settings', 'on_deactivate' ) );

AWP_Cache::init();
AWP_Frontend::init();
AWP_Database::init();
AWP_Images::init();
AWP_Vitals::init();
AWP_Rest::init();
AWP_Admin::init();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once AWP_DIR . 'includes/class-cli.php';
	WP_CLI::add_command( 'accelerateur', 'AWP_CLI' );
}
