<?php
defined( 'ABSPATH' ) || exit;

/** Cache de pages, préparation à l'avance, règles .htaccess et Cloudflare. */
class AWP_Cache {

	const MARK = 'Accelerateur WP advanced-cache';

	private static $purged = false;

	public static function pages_dir() {
		return AWP_CACHE_DIR . '/pages';
	}

	public static function init() {
		add_action( 'awp_preload', array( __CLASS__, 'preload_step' ) );

		// Contenus.
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'on_post' ), 10, 1 );
		add_action( 'delete_post', array( __CLASS__, 'on_post' ), 10, 1 );
		add_action( 'transition_comment_status', function ( $new, $old, $comment ) {
			if ( 'approved' === $new || 'approved' === $old ) {
				self::purge_url( get_permalink( $comment->comment_post_ID ) );
			}
		}, 10, 3 );
		add_action( 'comment_post', function ( $id, $approved, $data ) {
			if ( 1 === (int) $approved ) {
				self::purge_url( get_permalink( $data['comment_post_ID'] ) );
			}
		}, 10, 3 );
		foreach ( array( 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock' ) as $hook ) {
			add_action( $hook, function ( $product ) {
				$id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
				self::purge_url( get_permalink( $id ) );
			} );
		}

		// Apparence et réglages : tout le site peut changer.
		foreach ( array( 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'elementor/core/files/clear_cache', 'elementor/editor/after_save', 'created_term', 'edited_term', 'delete_term', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'update_option_sidebars_widgets', 'update_option_permalink_structure', 'update_option_blogname', 'update_option_blogdescription', 'update_option_page_on_front', 'update_option_show_on_front', 'update_option_page_for_posts' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'purge_all' ), 99, 0 );
		}
		add_action( 'updated_option', function ( $name ) {
			if ( 0 === strpos( $name, 'widget_' ) || 0 === strpos( $name, 'theme_mods_' ) ) {
				self::purge_all();
			}
		} );
	}

	public static function on_status( $new, $old, $post ) {
		if ( $new !== $old && ( 'publish' === $new || 'publish' === $old ) ) {
			self::on_post( $post->ID );
		}
	}

	public static function on_post( $id ) {
		$post = get_post( $id );
		if ( ! $post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		$layout = array( 'elementor_library', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'nav_menu_item' );
		if ( in_array( $post->post_type, $layout, true ) || is_post_type_viewable( $post->post_type ) ) {
			// Une publication peut apparaître dans n'importe quelle grille Elementor : on vide tout.
			self::purge_all();
		}
	}

	/* ----- Activation ----- */

	public static function enable( array $settings ) {
		if ( is_multisite() ) {
			return new WP_Error( 'awp_ms', 'Le cache de pages n\'est pas pris en charge sur un réseau de sites WordPress.' );
		}
		$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
		$found  = AWP_Compat::dropin();
		if ( '' !== trim( $found ) && false === strpos( $found, self::MARK ) ) {
			// Un reste de WP-Optimize désactivé peut être remplacé, tout autre fichier inconnu est respecté.
			if ( false === stripos( $found, 'wp-optimize' ) || AWP_Compat::wp_optimize() ) {
				return new WP_Error( 'awp_dropin', 'Un autre outil de cache a installé le fichier wp-content/advanced-cache.php. Désactivez son cache de pages avant d\'activer celui-ci.' );
			}
		}
		$dir = self::pages_dir();
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			return new WP_Error( 'awp_dir', 'Le dossier wp-content/cache n\'est pas accessible en écriture. Demandez à votre hébergeur de l\'autoriser.' );
		}
		foreach ( array( AWP_CACHE_DIR, $dir ) as $folder ) {
			if ( ! file_exists( $folder . '/index.php' ) ) {
				AWP_Util::write( $folder . '/index.php', "<?php\n// Silence.\n" );
			}
		}

		$p      = wp_parse_url( home_url() );
		$config = array(
			'host'    => strtolower( $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) ),
			'dir'     => $dir,
			'ttl'     => (int) $settings['cache_ttl'] * HOUR_IN_SECONDS,
			'mobile'  => (bool) $settings['cache_mobile'],
			'exclude' => array_merge( AWP_Util::lines( $settings['cache_exclude'] ), self::shop_paths() ),
		);
		$config_file = AWP_CACHE_DIR . '/config.php';
		$code        = "<?php\n// " . self::MARK . "\ndefined( 'ABSPATH' ) || exit;\n"
			. '$awp_config  = ' . var_export( $config_file, true ) . ";\n"
			. '$awp_runtime = ' . var_export( AWP_DIR . 'includes/cache-runtime.php', true ) . ";\n"
			. "if ( is_readable( \$awp_config ) && is_readable( \$awp_runtime ) ) {\n\trequire_once \$awp_runtime;\n\t\$awp_config = include \$awp_config;\n\tif ( is_array( \$awp_config ) ) {\n\t\tawp_cache_run( \$awp_config );\n\t}\n}\n";
		if ( ! AWP_Util::write( $config_file, "<?php\ndefined( 'ABSPATH' ) || exit;\nreturn " . var_export( $config, true ) . ";\n" ) || ! AWP_Util::write( $dropin, $code ) ) {
			return new WP_Error( 'awp_write', 'Impossible d\'écrire dans wp-content. Demandez à votre hébergeur d\'autoriser l\'écriture.' );
		}
		return self::set_wp_cache( true );
	}

	public static function disable() {
		$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( false !== strpos( AWP_Compat::dropin(), self::MARK ) ) {
			@unlink( $dropin );
			self::set_wp_cache( false );
		}
		AWP_Util::empty_dir( self::pages_dir() );
		wp_clear_scheduled_hook( 'awp_preload' );
	}

	/** Pages de boutique personnalisées par visiteur. */
	private static function shop_paths() {
		$out = array();
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
				$id = wc_get_page_id( $page );
				if ( $id > 0 ) {
					$out[] = untrailingslashit( (string) wp_parse_url( get_permalink( $id ), PHP_URL_PATH ) );
				}
			}
		}
		return array_filter( $out );
	}

	public static function config_path() {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( ABSPATH );
		return file_exists( $up . '/wp-config.php' ) && ! file_exists( $up . '/wp-settings.php' ) ? $up . '/wp-config.php' : '';
	}

	/** Ajoute ou retire notre ligne WP_CACHE dans wp-config.php, après vérification de la syntaxe. */
	public static function set_wp_cache( $on ) {
		$file   = self::config_path();
		$manual = new WP_Error( 'awp_config', 'Le fichier wp-config.php ne peut pas être modifié automatiquement. Ajoutez cette ligne juste après « <?php » puis recommencez : define( \'WP_CACHE\', true );' );
		if ( $on && defined( 'WP_CACHE' ) && WP_CACHE && ( ! $file || ! is_readable( $file ) ) ) {
			return true;
		}
		if ( ! $file || ! is_readable( $file ) ) {
			return $on ? $manual : true;
		}
		$source = file_get_contents( $file );
		$line   = "define( 'WP_CACHE', true ); // Accelerateur WP";
		$clean  = preg_replace( '/^[ \t]*define\( \'WP_CACHE\', true \); \/\/ Accelerateur WP\R?/m', '', $source );
		if ( $on ) {
			$pattern = '/^([ \t]*)define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*([^)]+?)\s*\)\s*;/mi';
			if ( preg_match( $pattern, $clean, $m ) ) {
				if ( 'true' === strtolower( trim( $m[2] ) ) ) {
					return true;
				}
				$clean = preg_replace( $pattern, '$1// define WP_CACHE remplacé par Accelerateur WP', $clean, 1 );
			}
			$clean = preg_replace( '/^(\xEF\xBB\xBF)?<\?php\b[^\r\n]*\R/', '$0' . $line . "\n", $clean, 1, $n );
			if ( ! $n ) {
				return $manual;
			}
		}
		if ( $clean === $source ) {
			return true;
		}
		try {
			token_get_all( $clean, TOKEN_PARSE );
		} catch ( \Throwable $e ) {
			return $on ? $manual : true;
		}
		if ( ! wp_is_writable( $file ) || ! AWP_Util::write( $file, $clean ) ) {
			return $on ? $manual : true;
		}
		return true;
	}

	/* ----- .htaccess ----- */

	public static function set_htaccess( $on ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$file = get_home_path() . '.htaccess';
		if ( ! $on ) {
			if ( file_exists( $file ) && false !== strpos( (string) file_get_contents( $file ), 'BEGIN Accelerateur WP' ) ) {
				insert_with_markers( $file, 'Accelerateur WP', array() );
			}
			return true;
		}
		$server = strtolower( $_SERVER['SERVER_SOFTWARE'] ?? '' );
		if ( '' !== $server && false === strpos( $server, 'apache' ) && false === strpos( $server, 'litespeed' ) ) {
			return new WP_Error( 'awp_server', 'Votre serveur n\'utilise pas le fichier .htaccess. La compression et le cache navigateur se règlent chez votre hébergeur.' );
		}
		$before = file_exists( $file ) ? (string) file_get_contents( $file ) : null;
		$rules  = array(
			'<IfModule mod_mime.c>',
			'AddType image/webp .webp',
			'AddType font/woff2 .woff2',
			'</IfModule>',
			'<IfModule mod_deflate.c>',
			'AddOutputFilterByType DEFLATE text/html text/css text/plain text/xml application/javascript text/javascript application/json application/xml image/svg+xml font/ttf font/otf',
			'</IfModule>',
			'<IfModule mod_expires.c>',
			'ExpiresActive On',
		);
		foreach ( array( 'text/css', 'application/javascript', 'text/javascript', 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/svg+xml', 'image/x-icon', 'font/woff2', 'font/woff', 'application/font-woff', 'video/mp4' ) as $mime ) {
			$rules[] = 'ExpiresByType ' . $mime . ' "access plus 1 year"';
		}
		$rules[] = '</IfModule>';

		if ( ! insert_with_markers( $file, 'Accelerateur WP', $rules ) ) {
			return new WP_Error( 'awp_ht', 'Le fichier .htaccess n\'est pas accessible en écriture.' );
		}
		$test = AWP_Util::fetch( add_query_arg( 'awp_test', wp_rand(), home_url( '/' ) ) );
		if ( $test['status'] >= 500 ) {
			if ( null === $before ) {
				@unlink( $file );
			} else {
				AWP_Util::write( $file, $before );
			}
			return new WP_Error( 'awp_ht500', 'Votre serveur refuse ces règles. Le fichier .htaccess d\'origine a été rétabli.' );
		}
		return true;
	}

	/* ----- Vidage ----- */

	public static function purge_all() {
		if ( self::$purged ) {
			return;
		}
		self::$purged = true;
		// Le vidage se fait en fin de requête, quand toutes les données sont enregistrées.
		if ( did_action( 'shutdown' ) ) {
			self::purge_now();
		} else {
			add_action( 'shutdown', array( __CLASS__, 'purge_now' ), 1 );
		}
	}

	public static function purge_now() {
		self::$purged = false;
		$dir = self::pages_dir();
		if ( is_dir( $dir ) ) {
			// La date de ce fichier signale le vidage aux pages en cours de fabrication.
			@touch( $dir . '/index.php' );
			clearstatcache( true, $dir . '/index.php' );
			AWP_Util::empty_dir( $dir );
		}
		$s = AWP_Settings::all();
		if ( $s['cf_zone'] && $s['cf_token'] ) {
			wp_remote_post( 'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( $s['cf_zone'] ) . '/purge_cache', array(
				'timeout'  => 5,
				'blocking' => false,
				'headers'  => array( 'Authorization' => 'Bearer ' . $s['cf_token'], 'Content-Type' => 'application/json' ),
				'body'     => '{"purge_everything":true}',
			) );
		}
		if ( $s['page_cache'] && $s['cache_preload'] ) {
			update_option( 'awp_preload_queue', array( 'offset' => 0 ), false );
			wp_clear_scheduled_hook( 'awp_preload' );
			wp_schedule_single_event( time() + 20, 'awp_preload' );
		}
	}

	public static function purge_url( $url ) {
		if ( ! $url || ! is_dir( self::pages_dir() ) ) {
			return;
		}
		require_once AWP_DIR . 'includes/cache-runtime.php';
		$p    = wp_parse_url( $url );
		$host = $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		foreach ( array( 'http', 'https' ) as $scheme ) {
			foreach ( array( false, true ) as $mobile ) {
				foreach ( array( '.html', '.html.gz', '.json' ) as $ext ) {
					$file = self::pages_dir() . '/' . awp_cache_key( $scheme, $host, $p['path'] ?? '/', $mobile ) . $ext;
					if ( file_exists( $file ) ) {
						@unlink( $file );
					}
				}
			}
		}
	}

	/* ----- Préparation à l'avance ----- */

	public static function preload_step() {
		$queue = get_option( 'awp_preload_queue' );
		if ( ! is_array( $queue ) || ! AWP_Settings::get( 'page_cache' ) ) {
			return;
		}
		$offset = (int) $queue['offset'];
		$types  = array_values( array_diff( get_post_types( array( 'public' => true, 'publicly_queryable' => true ) ), array( 'attachment', 'elementor_library', 'e-landing-page' ) ) );
		$types[] = 'page';
		$ids    = get_posts( array( 'post_type' => array_unique( $types ), 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 10, 'offset' => $offset, 'orderby' => array( 'menu_order' => 'ASC', 'ID' => 'DESC' ), 'fields' => 'ids', 'no_found_rows' => true ) );
		$urls   = array_map( 'get_permalink', $ids );
		if ( 0 === $offset ) {
			array_unshift( $urls, home_url( '/' ) );
		}
		$start = time();
		foreach ( array_unique( $urls ) as $url ) {
			AWP_Util::fetch( $url );
			if ( time() - $start > 20 ) {
				break;
			}
		}
		if ( count( $ids ) === 10 && $offset < 500 ) {
			update_option( 'awp_preload_queue', array( 'offset' => $offset + 10 ), false );
			wp_schedule_single_event( time() + 30, 'awp_preload' );
		} else {
			delete_option( 'awp_preload_queue' );
		}
	}

	public static function stats() {
		$files = is_dir( self::pages_dir() ) ? (array) glob( self::pages_dir() . '/*.html' ) : array();
		return array( 'pages' => count( $files ), 'size' => array_sum( array_map( 'filesize', $files ) ) );
	}
}
