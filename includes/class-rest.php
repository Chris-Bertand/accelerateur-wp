<?php
defined( 'ABSPATH' ) || exit;

/** Points d'entrée utilisés par l'écran d'administration. Réservés aux administrateurs. */
class AWP_Rest {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	private static function route( $path, $callback, $method = 'POST' ) {
		register_rest_route( 'awp/v1', $path, array(
			'methods'             => $method,
			'callback'            => $callback,
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
		) );
	}

	private static function url( $r ) {
		return AWP_Util::own_url( $r['url'] );
	}

	private static function settings_payload( array $errors = array() ) {
		$schema = AWP_Settings::schema();
		$values = AWP_Settings::all();
		$values['cf_token'] = $values['cf_token'] ? '••••••••' : '';
		foreach ( $schema as &$def ) {
			if ( 'multi' === $def['type'] ) {
				$def['options'] = call_user_func( $def['options'] );
			}
		}
		return array( 'schema' => $schema, 'values' => $values, 'errors' => array_values( $errors ), 'cache' => AWP_Cache::stats(), 'journal' => array_map( function ( $j ) {
			return array( 'id' => $j['id'], 'time' => $j['time'], 'label' => $j['label'] );
		}, array_reverse( (array) get_option( AWP_Settings::JOURNAL, array() ) ) ), 'wpo' => AWP_Compat::wp_optimize(), 'unload' => array_values( (array) get_option( AWP_Frontend::UNLOAD, array() ) ) );
	}

	public static function routes() {
		register_rest_route( 'awp/v1', '/vitals', array( 'methods' => 'POST', 'callback' => array( 'AWP_Vitals', 'collect' ), 'permission_callback' => '__return_true' ) );

		self::route( '/state', function () {
			return self::settings_payload() + array( 'audit' => get_option( 'awp_last_audit', null ), 'history' => AWP_Vitals::history(), 'profile' => get_option( AWP_Profiler::RESULT, null ), 'plugins' => AWP_Profiler::names() );
		}, 'GET' );
		self::route( '/audit', function () {
			return AWP_Audit::run();
		} );
		self::route( '/analyze', function ( $r ) {
			$url = self::url( $r );
			return is_wp_error( $url ) ? $url : AWP_Analyzer::analyze( $url );
		} );
		self::route( '/compare', function ( $r ) {
			$url = self::url( $r );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			$out = AWP_Analyzer::compare( $url );
			if ( ! is_wp_error( $out ) ) {
				AWP_Vitals::save( 'comparaison', $url, $out['after'] + array( 'before' => $out['before'] ) );
			}
			return $out;
		} );
		self::route( '/profile', function ( $r ) {
			$url = self::url( $r );
			return is_wp_error( $url ) ? $url : AWP_Profiler::run( $url );
		} );
		self::route( '/without', function ( $r ) {
			$url = self::url( $r );
			return is_wp_error( $url ) ? $url : AWP_Profiler::without( $url, (string) $r['plugin'] );
		} );
		self::route( '/settings', function ( $r ) {
			$values = (array) $r['values'];
			if ( isset( $values['cf_token'] ) && false !== strpos( (string) $values['cf_token'], '•' ) ) {
				unset( $values['cf_token'] );
			}
			return self::settings_payload( AWP_Settings::update( $values ) );
		} );
		self::route( '/preset', function ( $r ) {
			$level = in_array( $r['level'], array( 'prudent', 'avance', 'aucun' ), true ) ? $r['level'] : 'prudent';
			if ( $r['replace'] ) {
				$errors = AWP_Compat::replace_wp_optimize( $level );
				if ( is_wp_error( $errors ) ) {
					return $errors;
				}
			} else {
				$errors = AWP_Settings::update( AWP_Settings::preset( $level ) );
			}
			if ( 'aucun' !== $level && AWP_Elementor::active() ) {
				foreach ( AWP_Elementor::status() as $key => $s ) {
					if ( $s['safe'] && ! $s['ok'] ) {
						AWP_Elementor::fix( $key );
					}
				}
			}
			return self::settings_payload( $errors );
		} );
		self::route( '/elementor-fix', function ( $r ) {
			AWP_Elementor::fix( (string) $r['key'] );
			return self::settings_payload();
		} );
		self::route( '/undo', function ( $r ) {
			AWP_Settings::undo( (string) $r['id'] );
			return self::settings_payload();
		} );
		self::route( '/purge', function () {
			AWP_Elementor::clear_cache();
			AWP_Cache::purge_all();
			return array( 'ok' => true );
		} );
		self::route( '/elementor', function () {
			return array( 'active' => AWP_Elementor::active(), 'version' => AWP_Elementor::active() ? ELEMENTOR_VERSION : '', 'settings' => AWP_Elementor::status(), 'pages' => AWP_Elementor::pages() );
		}, 'GET' );
		self::route( '/database', function () {
			return AWP_Database::overview();
		}, 'GET' );
		self::route( '/clean', function ( $r ) {
			$task = (string) $r['task'];
			if ( ! isset( AWP_Database::tasks()[ $task ] ) ) {
				return new WP_Error( 'awp_task', 'Tâche inconnue.', array( 'status' => 400 ) );
			}
			return AWP_Database::clean( $task );
		} );
		self::route( '/table', function ( $r ) {
			$done = AWP_Database::table_action( (string) $r['name'], (string) $r['action'] );
			return is_wp_error( $done ) ? $done : AWP_Database::overview();
		} );
		self::route( '/autoload', function ( $r ) {
			$done = AWP_Database::set_autoload( (string) $r['name'], rest_sanitize_boolean( $r['on'] ) );
			return is_wp_error( $done ) ? $done : AWP_Database::overview();
		} );
		self::route( '/images', function () {
			return AWP_Images::overview() + array( 'unused' => AWP_Unused::report() );
		}, 'GET' );
		self::route( '/webp', function ( $r ) {
			if ( $r['reset'] ) {
				AWP_Images::reset( 'all' === $r['reset'] );
				return array( 'ok' => true );
			}
			return AWP_Images::batch();
		} );
		self::route( '/unused', function ( $r ) {
			$ids = array_slice( wp_parse_id_list( $r['ids'] ?? array() ), 0, 200 );
			switch ( $r['do'] ) {
				case 'quarantine':
					AWP_Unused::quarantine( $ids );
					break;
				case 'restore':
					AWP_Unused::restore( $ids );
					break;
				case 'delete':
					AWP_Unused::delete( $ids );
					break;
				default:
					return AWP_Unused::step( 'start' === $r['do'] );
			}
			return AWP_Unused::report();
		} );
		self::route( '/unload', function ( $r ) {
			$rule = array( 'type' => 'css' === $r['type'] ? 'css' : 'js', 'handle' => sanitize_text_field( (string) $r['handle'] ), 'scope' => 'all' === $r['scope'] ? 'all' : 'page', 'page' => (int) $r['page'] );
			$list = array_filter( (array) get_option( AWP_Frontend::UNLOAD, array() ), function ( $x ) use ( $rule ) {
				return $x != $rule; // phpcs:ignore
			} );
			if ( ! $r['remove'] && $rule['handle'] && ( 'all' === $rule['scope'] || $rule['page'] ) ) {
				$list[] = $rule;
			}
			update_option( AWP_Frontend::UNLOAD, array_values( $list ) );
			AWP_Cache::purge_all();
			return self::settings_payload();
		} );
		self::route( '/visitors', function () {
			return AWP_Vitals::report();
		}, 'GET' );
		self::route( '/history', function ( $r ) {
			$url    = self::url( $r );
			$values = array();
			foreach ( array( 'score', 'lcp', 'tbt', 'cls', 'fcp', 'si' ) as $key ) {
				if ( isset( $r['values'][ $key ] ) && is_numeric( $r['values'][ $key ] ) ) {
					$values[ $key ] = (float) $r['values'][ $key ];
				}
			}
			if ( is_wp_error( $url ) || ! $values ) {
				return new WP_Error( 'awp_values', 'Mesure invalide.', array( 'status' => 400 ) );
			}
			$values['device'] = 'desktop' === $r['device'] ? 'ordinateur' : 'mobile';
			$values['off']    = (bool) $r['off'];
			AWP_Vitals::save( 'google', $url, $values );
			return AWP_Vitals::history();
		} );
	}
}
