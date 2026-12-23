<?php
defined( 'ABSPATH' ) || exit;

/** Classe les extensions selon le temps, la mémoire, les requêtes et le poids qu'elles ajoutent. */
class AWP_Profiler {

	const RESULT = 'awp_last_profile';

	private static function probe_file() {
		return WPMU_PLUGIN_DIR . '/0-accelerateur-wp-mesure.php';
	}

	private static function install_probe() {
		$code = "<?php\n// Fichier temporaire d'Accélérateur WP, retiré à la fin de chaque mesure.\n"
			. "defined( 'ABSPATH' ) || exit;\n"
			. 'if ( isset( $_GET[\'awp_profile\'] ) && is_readable( ' . var_export( AWP_DIR . 'includes/profiler-runtime.php', true ) . " ) ) {\n\trequire_once " . var_export( AWP_DIR . 'includes/profiler-runtime.php', true ) . ";\n}\n";
		if ( ! AWP_Util::write( self::probe_file(), $code ) ) {
			return new WP_Error( 'awp_mu', 'La mesure a besoin d\'écrire dans le dossier wp-content/mu-plugins. Demandez à votre hébergeur de l\'autoriser.', array( 'status' => 500 ) );
		}
		return true;
	}

	public static function remove_probe() {
		if ( is_file( self::probe_file() ) ) {
			@unlink( self::probe_file() );
		}
		delete_option( 'awp_probe' );
		delete_option( 'awp_probe_result' );
	}

	private static function request( $url, $run, array $extra = array() ) {
		$token = wp_generate_password( 32, false );
		update_option( 'awp_probe', array( 'token' => $token, 'run' => $run, 'expires' => time() + 90 ) + $extra, false );
		return array( $token, AWP_Util::fetch( add_query_arg( 'awp_profile', $token, $url ) ) );
	}

	/** Lit le résultat directement en base : il a été écrit par une autre requête. */
	private static function read_result( $token ) {
		global $wpdb;
		for ( $i = 0; $i < 15; $i++ ) {
			$raw = maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'awp_probe_result'" ) );
			if ( is_array( $raw ) && $raw['token'] === $token ) {
				return $raw;
			}
			usleep( 100000 );
		}
		return null;
	}

	public static function names() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$out = array();
		foreach ( get_plugins() as $file => $info ) {
			$out[ 'plugin:' . strtok( $file, '/' ) ] = array( 'name' => $info['Name'], 'file' => $file, 'active' => is_plugin_active( $file ) );
		}
		return $out;
	}

	private static function label( $owner, array $names ) {
		if ( 'core' === $owner ) {
			return 'WordPress';
		}
		if ( isset( $names[ $owner ] ) ) {
			return $names[ $owner ]['name'];
		}
		list( $kind, $slug ) = array_pad( explode( ':', $owner, 2 ), 2, '' );
		if ( 'theme' === $kind ) {
			$theme = wp_get_theme( $slug );
			return 'Thème ' . ( $theme->exists() ? $theme->get( 'Name' ) : $slug );
		}
		return $slug . ( 'mu' === $kind ? ' (extension imposée par l\'hébergeur ou le site)' : '' );
	}

	public static function run( $url ) {
		$ready = self::install_probe();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 );
		}
		$runs  = array();
		$error = '';
		try {
			// La première visite prépare les fichiers et n'est pas comptée.
			for ( $i = 0; $i < 4; $i++ ) {
				list( $token, $res ) = self::request( $url, $i );
				if ( ! $res['ok'] ) {
					$error = $res['error'];
					break;
				}
				$raw = self::read_result( $token );
				if ( $raw && $i ) {
					$runs[] = $raw;
				}
			}
			$detail = null;
			if ( $runs && AWP_Elementor::active() ) {
				list( $token ) = self::request( $url, 9, array( 'widgets' => 1 ) );
				$detail        = self::read_result( $token );
			}
		} finally {
			self::remove_probe();
		}
		if ( ! $runs ) {
			return new WP_Error( 'awp_profile', 'La mesure n\'a rien donné' . ( $error ? ' : ' . $error : '. Un cache de l\'hébergeur intercepte peut-être la page.' ), array( 'status' => 502 ) );
		}
		usort( $runs, function ( $a, $b ) {
			return $a['total'] <=> $b['total'];
		} );
		$mid   = $runs[ (int) floor( ( count( $runs ) - 1 ) / 2 ) ];
		$names = self::names();
		$page  = AWP_Analyzer::analyze( $url );
		$front = is_wp_error( $page ) ? array() : $page['owners'];
		$rows  = array();
		$blank = array( 'ms' => 0, 'queries' => 0, 'sql_ms' => 0, 'http' => 0, 'http_ms' => 0, 'mem' => 0 );
		foreach ( array_unique( array_merge( array_keys( $mid['owners'] ), array_keys( $front ) ) ) as $owner ) {
			if ( 'plugin:accelerateur-wp' === $owner || 'autre' === $owner || false !== strpos( $owner, 'accelerateur-wp-mesure' ) ) {
				continue;
			}
			$d = ( $mid['owners'][ $owner ] ?? array() ) + $blank;
			$f = $front[ $owner ] ?? array( 'files' => 0, 'gz' => 0 );
			$r = array(
				'owner'   => $owner,
				'name'    => self::label( $owner, $names ),
				'file'    => $names[ $owner ]['file'] ?? '',
				'ms'      => round( $d['ms'], 1 ),
				'share'   => round( 100 * $d['ms'] / max( 1, $mid['total'] ) ),
				'queries' => $d['queries'],
				'sql_ms'  => round( $d['sql_ms'], 1 ),
				'http'    => $d['http'],
				'http_ms' => round( $d['http_ms'], 1 ),
				'mem'     => $d['mem'],
				'files'   => $f['files'],
				'gz'      => $f['gz'],
			);
			$r['level']  = self::level( $r );
			$r['advice'] = self::advice( $r );
			$rows[]      = $r;
		}
		$rank = array( 'eleve' => 0, 'moyen' => 1, 'faible' => 2 );
		usort( $rows, function ( $a, $b ) use ( $rank ) {
			return array( $rank[ $a['level'] ], -$a['ms'], -$a['gz'] ) <=> array( $rank[ $b['level'] ], -$b['ms'], -$b['gz'] );
		} );
		$widgets = $detail ? $detail['widgets'] : $mid['widgets'];
		foreach ( $widgets as &$w ) {
			$w['plugin'] = self::label( $w['owner'], $names );
			$w['ms']     = round( $w['ms'], 1 );
		}
		unset( $w );
		usort( $widgets, function ( $a, $b ) {
			return $b['ms'] <=> $a['ms'];
		} );
		$out = array( 'url' => $url, 'time' => time(), 'total' => round( $mid['total'] ), 'memory' => $mid['memory'], 'queries' => $mid['queries'], 'rows' => $rows, 'widgets' => array_slice( $widgets, 0, 15 ), 'cached' => (bool) AWP_Settings::get( 'page_cache' ) );
		update_option( self::RESULT, $out, false );
		return $out;
	}

	private static function level( array $r ) {
		if ( 'core' === $r['owner'] ) {
			return $r['ms'] >= 200 ? 'moyen' : 'faible';
		}
		if ( ( $r['share'] >= 20 && $r['ms'] >= 50 ) || $r['http_ms'] >= 100 || $r['gz'] >= 150 * KB_IN_BYTES ) {
			return 'eleve';
		}
		if ( ( $r['share'] >= 8 && $r['ms'] >= 15 ) || $r['queries'] >= 30 || $r['gz'] >= 50 * KB_IN_BYTES ) {
			return 'moyen';
		}
		return 'faible';
	}

	private static function advice( array $r ) {
		if ( 'core' === $r['owner'] ) {
			return 'Travail normal de WordPress. Le cache de pages l\'évite aux visiteurs.';
		}
		$tips = array();
		if ( $r['http_ms'] >= 100 ) {
			$tips[] = 'Attend la réponse d\'un service externe pendant la construction de la page.';
		}
		if ( $r['queries'] >= 30 && $r['sql_ms'] >= 20 ) {
			$tips[] = 'Passe du temps à interroger la base de données.';
		} elseif ( $r['share'] >= 20 && $r['ms'] >= 50 && $r['http_ms'] < 100 ) {
			$tips[] = 'Occupe le serveur ' . round( $r['ms'] ) . ' ms à chaque page construite.';
		}
		if ( $r['gz'] >= 50 * KB_IN_BYTES ) {
			$tips[] = 'Charge beaucoup de CSS et de JavaScript chez le visiteur. L\'onglet Page permet de retirer les fichiers inutiles.';
		}
		if ( 'faible' !== $r['level'] && ! $tips ) {
			$tips[] = $r['queries'] >= 30 ? 'Envoie beaucoup de requêtes à la base, rapides pour l\'instant.' : 'Prend une part notable du temps de calcul du serveur.';
		}
		return implode( ' ', $tips );
	}

	/** Compare la page avec et sans une extension. Les visiteurs ne voient aucune différence. */
	public static function without( $url, $plugin ) {
		$names = wp_list_pluck( self::names(), 'active', 'file' );
		if ( empty( $names[ $plugin ] ) || plugin_basename( AWP_FILE ) === $plugin ) {
			return new WP_Error( 'awp_plugin', 'Cette extension n\'est pas active.', array( 'status' => 400 ) );
		}
		$ready = self::install_probe();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 );
		}
		$with = array();
		$off  = array();
		$a    = null;
		$b    = null;
		try {
			for ( $i = 0; $i < 4; $i++ ) {
				list( , $a ) = self::request( $url, $i, array( 'plain' => 1 ) );
				list( , $b ) = self::request( $url, $i, array( 'without' => $plugin ) );
				if ( ! $a['ok'] || ! $b['ok'] ) {
					break;
				}
				if ( $i ) {
					$with[] = $a['ttfb'];
					$off[]  = $b['ttfb'];
				}
			}
		} finally {
			self::remove_probe();
		}
		if ( ! $a['ok'] ) {
			return new WP_Error( 'awp_fetch', $a['error'], array( 'status' => 502 ) );
		}
		if ( ! $b['ok'] ) {
			return array( 'works' => false );
		}
		sort( $with );
		sort( $off );
		$ca = AWP_Analyzer::count_assets( $a['body'] );
		$cb = AWP_Analyzer::count_assets( $b['body'] );
		return array( 'works' => true, 'with' => $with[1], 'without' => $off[1], 'files_with' => $ca['files'], 'files_without' => $cb['files'], 'gz_with' => $ca['gz'], 'gz_without' => $cb['gz'] );
	}
}
