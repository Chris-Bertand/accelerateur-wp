<?php
defined( 'ABSPATH' ) || exit;

/** Repère les autres extensions de cache et d'optimisation, dont WP-Optimize. */
class AWP_Compat {

	/** fichier principal => [nom, fait du cache de pages, modifie CSS/JS] */
	private static function known() {
		return array(
			'wp-optimize/wp-optimize.php'                     => array( 'WP-Optimize', 'wpo_cache', 'wpo_minify' ),
			'wp-optimize-premium/wp-optimize.php'             => array( 'WP-Optimize Premium', 'wpo_cache', 'wpo_minify' ),
			'wp-rocket/wp-rocket.php'                         => array( 'WP Rocket', true, true ),
			'litespeed-cache/litespeed-cache.php'             => array( 'LiteSpeed Cache', true, true ),
			'w3-total-cache/w3-total-cache.php'               => array( 'W3 Total Cache', true, true ),
			'wp-super-cache/wp-cache.php'                     => array( 'WP Super Cache', true, false ),
			'wp-fastest-cache/wpFastestCache.php'             => array( 'WP Fastest Cache', true, true ),
			'cache-enabler/cache-enabler.php'                 => array( 'Cache Enabler', true, false ),
			'sg-cachepress/sg-cachepress.php'                 => array( 'Speed Optimizer', true, true ),
			'breeze/breeze.php'                               => array( 'Breeze', true, true ),
			'hummingbird-performance/wp-hummingbird.php'      => array( 'Hummingbird', true, true ),
			'flying-press/flying-press.php'                   => array( 'FlyingPress', true, true ),
			'nitropack/main.php'                              => array( 'NitroPack', true, true ),
			'autoptimize/autoptimize.php'                     => array( 'Autoptimize', false, true ),
			'fast-velocity-minify/fvm.php'                    => array( 'Fast Velocity Minify', false, true ),
			'swift-performance-lite/performance.php'          => array( 'Swift Performance', true, true ),
		);
	}

	private static function flag( $what ) {
		if ( true === $what || false === $what ) {
			return $what;
		}
		if ( 'wpo_cache' === $what ) {
			return defined( 'WP_CACHE' ) && WP_CACHE && false !== stripos( self::dropin(), 'wp-optimize' );
		}
		$config = get_option( 'wpo_minify_config', array() );
		return is_array( $config ) && ! empty( $config['enabled'] );
	}

	public static function dropin() {
		$file = WP_CONTENT_DIR . '/advanced-cache.php';
		return is_readable( $file ) ? (string) file_get_contents( $file ) : '';
	}

	public static function active() {
		$out = array();
		$all = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$all = array_merge( $all, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( self::known() as $file => $row ) {
			if ( in_array( $file, $all, true ) ) {
				$out[ $file ] = array( 'name' => $row[0], 'cache' => self::flag( $row[1] ), 'minify' => self::flag( $row[2] ) );
			}
		}
		return $out;
	}

	public static function conflicts() {
		$out = array( 'cache' => array(), 'minify' => array() );
		foreach ( self::active() as $row ) {
			foreach ( array( 'cache', 'minify' ) as $kind ) {
				if ( $row[ $kind ] ) {
					$out[ $kind ][] = $row['name'];
				}
			}
		}
		return $out;
	}

	public static function wp_optimize() {
		foreach ( self::active() as $file => $row ) {
			if ( 0 === strpos( $file, 'wp-optimize' ) ) {
				return array( 'file' => $file ) + $row;
			}
		}
		return null;
	}

	/** Désactive WP-Optimize (sans le supprimer) puis applique le profil choisi. */
	public static function replace_wp_optimize( $level ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$wpo = self::wp_optimize();
		if ( $wpo ) {
			if ( is_multisite() && is_plugin_active_for_network( $wpo['file'] ) ) {
				return new WP_Error( 'awp_ms', 'WP-Optimize est activé pour tout le réseau de sites. Désactivez-le d\'abord depuis l\'administration du réseau.', array( 'status' => 409 ) );
			}
			deactivate_plugins( $wpo['file'] );
			if ( self::wp_optimize() ) {
				return new WP_Error( 'awp_wpo', 'WP-Optimize n\'a pas pu être désactivé. Faites-le depuis la page Extensions, puis recommencez.', array( 'status' => 409 ) );
			}
		}
		return AWP_Settings::update( AWP_Settings::preset( $level ) );
	}
}
