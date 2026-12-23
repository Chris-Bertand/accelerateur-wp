<?php
/**
 * Sonde de mesure par extension.
 *
 * Chargée par une petite extension « indispensable » présente seulement pendant une mesure,
 * et active uniquement pour la requête qui porte le jeton à usage limité.
 */
defined( 'ABSPATH' ) || exit;

final class AWP_Probe {

	private static $on      = false;
	private static $config  = array();
	private static $stack   = array( 'core' );
	private static $mark    = 0.0;
	private static $data    = array();
	private static $wrapped = array();
	private static $widgets = array();
	private static $open    = array();
	private static $http    = array();
	private static $mem     = 0;
	private static $write   = false;

	public static function boot() {
		$config = get_option( 'awp_probe' );
		$token  = isset( $_GET['awp_profile'] ) && is_string( $_GET['awp_profile'] ) ? $_GET['awp_profile'] : '';
		if ( ! is_array( $config ) || empty( $config['token'] ) || $config['expires'] < time() || ! hash_equals( $config['token'], $token ) ) {
			return;
		}
		self::$on     = true;
		self::$config = $config;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! empty( $config['without'] ) ) {
			self::without( $config['without'] );
			return; // Pour la comparaison, seul le temps de réponse compte : pas d'instrumentation.
		}
		if ( ! empty( $config['plain'] ) ) {
			return;
		}
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		if ( ! empty( $config['widgets'] ) ) {
			// Passe dédiée aux widgets : tous sont recalculés, sans le cache d'Elementor.
			add_filter( 'pre_option_elementor_element_cache_ttl', function () {
				return 'disable';
			} );
		}
		self::$mark = microtime( true );
		self::$mem  = memory_get_usage();

		add_action( 'muplugins_loaded', function () {
			self::tick();
			self::$stack = array( '__load' );
			self::$mem   = memory_get_usage();
		}, PHP_INT_MAX );
		add_action( 'plugin_loaded', array( __CLASS__, 'plugin_loaded' ), PHP_INT_MAX );
		add_action( 'plugins_loaded', function () {
			self::tick();
			self::move( '__load', 'core' );
			self::$stack = array( 'core' );
			self::wrap();
		}, PHP_INT_MIN );
		foreach ( array( 'setup_theme', 'after_setup_theme', 'init', 'wp_loaded', 'wp', 'template_redirect', 'wp_enqueue_scripts', 'wp_head', 'wp_footer' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'wrap' ), PHP_INT_MIN, 0 );
		}
		add_filter( 'log_query_custom_data', array( __CLASS__, 'query' ), 10, 3 );
		add_filter( 'pre_http_request', array( __CLASS__, 'http_start' ), PHP_INT_MAX, 3 );
		add_action( 'http_api_debug', array( __CLASS__, 'http_end' ), PHP_INT_MIN, 5 );
		add_action( 'elementor/frontend/widget/before_render', array( __CLASS__, 'widget_start' ), PHP_INT_MIN );
		add_action( 'elementor/frontend/widget/after_render', array( __CLASS__, 'widget_end' ), PHP_INT_MAX );
		add_action( 'shutdown', array( __CLASS__, 'finish' ), PHP_INT_MAX );
	}

	/** Simule l'absence d'une extension pour cette seule requête, sans rien écrire en base. */
	private static function without( $plugin ) {
		add_filter( 'option_active_plugins', function ( $list ) use ( $plugin ) {
			return array_values( array_diff( (array) $list, array( $plugin ) ) );
		}, PHP_INT_MAX );
		add_filter( 'query', function ( $sql ) {
			return preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE|RENAME)\b/i', $sql ) ? 'SELECT 1' : $sql;
		}, PHP_INT_MAX );
		add_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );
		wp_suspend_cache_addition( true );
	}

	private static function row( $owner ) {
		if ( ! isset( self::$data[ $owner ] ) ) {
			self::$data[ $owner ] = array( 'ms' => 0.0, 'queries' => 0, 'sql_ms' => 0.0, 'http' => 0, 'http_ms' => 0.0, 'mem' => 0 );
		}
	}

	/** Attribue le temps écoulé au propriétaire en cours. */
	private static function tick() {
		$now   = microtime( true );
		$owner = end( self::$stack );
		self::row( $owner );
		self::$data[ $owner ]['ms'] += 1000 * ( $now - self::$mark );
		self::$mark = $now;
	}

	private static function push( $owner ) {
		self::tick();
		self::$stack[] = $owner;
	}

	private static function pop() {
		self::tick();
		if ( count( self::$stack ) > 1 ) {
			array_pop( self::$stack );
		}
	}

	private static function move( $from, $to ) {
		if ( isset( self::$data[ $from ] ) ) {
			self::row( $to );
			foreach ( self::$data[ $from ] as $k => $v ) {
				self::$data[ $to ][ $k ] += $v;
			}
			unset( self::$data[ $from ] );
		}
	}

	public static function plugin_loaded( $file ) {
		self::tick();
		$owner = self::owner_of_file( $file );
		self::move( '__load', $owner );
		self::row( $owner );
		self::$data[ $owner ]['mem'] += max( 0, memory_get_usage() - self::$mem );
		self::$mem  = memory_get_usage();
		self::$mark = microtime( true );
	}

	public static function owner_of_file( $file ) {
		if ( ! $file ) {
			return 'core';
		}
		$file = wp_normalize_path( $file );
		$mu   = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
		if ( 0 === strpos( $file, $mu ) ) {
			return 'mu:' . strtok( substr( $file, strlen( $mu ) ), '/' );
		}
		$base = plugin_basename( $file );
		if ( $base !== ltrim( $file, '/' ) && $base !== trim( $file, '/' ) ) {
			return 'plugin:' . strtok( $base, '/' );
		}
		$themes = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . 'themes/';
		if ( 0 === strpos( $file, $themes ) ) {
			return 'theme:' . strtok( substr( $file, strlen( $themes ) ), '/' );
		}
		return 'core';
	}

	private static function reflect( $callback ) {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) ) {
				if ( ! method_exists( $callback[0], $callback[1] ) ) {
					return null; // Méthode magique : on n'y touche pas.
				}
				return new ReflectionMethod( $callback[0], $callback[1] );
			}
			if ( is_object( $callback ) && ! $callback instanceof Closure ) {
				return new ReflectionMethod( $callback, '__invoke' );
			}
			return is_callable( $callback ) ? new ReflectionFunction( $callback ) : null;
		} catch ( ReflectionException $e ) {
			return null;
		}
	}

	/** Entoure les fonctions des extensions et du thème d'un chronomètre. */
	public static function wrap() {
		global $wp_filter;
		foreach ( $wp_filter as $hook ) {
			if ( ! $hook instanceof WP_Hook ) {
				continue;
			}
			foreach ( $hook->callbacks as $priority => $list ) {
				foreach ( $list as $key => $item ) {
					$fn = $item['function'];
					if ( $fn instanceof Closure && isset( self::$wrapped[ spl_object_id( $fn ) ] ) ) {
						continue;
					}
					$ref = self::reflect( $fn );
					if ( ! $ref || ! $ref->getFileName() || __FILE__ === $ref->getFileName() ) {
						continue;
					}
					$owner = self::owner_of_file( $ref->getFileName() );
					if ( 'core' === $owner ) {
						continue;
					}
					foreach ( $ref->getParameters() as $param ) {
						if ( $param->isPassedByReference() ) {
							continue 2; // Une fonction qui modifie ses arguments ne peut pas être entourée.
						}
					}
					$timer = static function ( ...$args ) use ( $fn, $owner ) {
						AWP_Probe::enter( $owner );
						try {
							return $fn instanceof Closure || is_object( $fn ) ? $fn( ...$args ) : call_user_func_array( $fn, $args );
						} finally {
							AWP_Probe::leave();
						}
					};
					self::$wrapped[ spl_object_id( $timer ) ]              = $timer;
					$hook->callbacks[ $priority ][ $key ]['function'] = $timer;
				}
			}
		}
	}

	public static function enter( $owner ) {
		self::push( $owner );
	}

	public static function leave() {
		self::pop();
	}

	public static function query( $data, $sql, $time ) {
		$owner = end( self::$stack );
		self::row( $owner );
		self::$data[ $owner ]['queries']++;
		self::$data[ $owner ]['sql_ms'] += 1000 * $time;
		return $data;
	}

	public static function http_start( $pre, $args, $url ) {
		if ( false === $pre ) {
			self::$http[ $url ] = microtime( true );
		}
		return $pre;
	}

	public static function http_end( $response, $context, $class, $args, $url ) {
		if ( isset( self::$http[ $url ] ) ) {
			$owner = end( self::$stack );
			self::row( $owner );
			self::$data[ $owner ]['http']++;
			self::$data[ $owner ]['http_ms'] += 1000 * ( microtime( true ) - self::$http[ $url ] );
			unset( self::$http[ $url ] );
		}
	}

	public static function widget_start( $widget ) {
		$ref   = new ReflectionClass( $widget );
		$owner = self::owner_of_file( $ref->getFileName() );
		self::push( $owner );
		self::$open[] = array( spl_object_id( $widget ), microtime( true ), count( self::$stack ), $owner );
	}

	public static function widget_end( $widget ) {
		while ( $entry = array_pop( self::$open ) ) {
			while ( count( self::$stack ) >= $entry[2] ) {
				$before = count( self::$stack );
				self::pop();
				if ( count( self::$stack ) === $before ) {
					break;
				}
			}
			if ( spl_object_id( $widget ) === $entry[0] ) {
				$name = $widget->get_name();
				if ( ! isset( self::$widgets[ $name ] ) ) {
					self::$widgets[ $name ] = array( 'name' => $name, 'title' => $widget->get_title(), 'owner' => $entry[3], 'count' => 0, 'ms' => 0.0 );
				}
				self::$widgets[ $name ]['count']++;
				self::$widgets[ $name ]['ms'] += 1000 * ( microtime( true ) - $entry[1] );
				break;
			}
		}
	}

	public static function finish() {
		self::tick();
		global $wpdb;
		$total = 1000 * ( microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] );
		update_option( 'awp_probe_result', array(
			'token'   => self::$config['token'],
			'run'     => self::$config['run'],
			'total'   => $total,
			'memory'  => memory_get_peak_usage(),
			'queries' => (int) $wpdb->num_queries,
			'owners'  => self::$data,
			'widgets' => array_values( self::$widgets ),
		), false );
	}
}

AWP_Probe::boot();
