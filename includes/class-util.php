<?php
defined( 'ABSPATH' ) || exit;

/** Petites fonctions partagées : chemins, URL, fichiers, requêtes vers le site lui-même. */
class AWP_Util {

	/** Convertit l'URL d'un fichier du site en chemin sur le disque, ou '' si le fichier n'est pas local. */
	public static function url_to_path( $url ) {
		$url = html_entity_decode( (string) $url, ENT_QUOTES );
		$url = preg_replace( '/[?#].*$/', '', $url );
		if ( '' === $url || 0 === strpos( $url, 'data:' ) ) {
			return '';
		}
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( '/' === $url[0] ) {
			$url = self::origin() . $url;
		}
		$plain = preg_replace( '#^https?://#i', '//', $url );
		$pairs = array(
			array( content_url(), WP_CONTENT_DIR ),
			array( plugins_url(), WP_PLUGIN_DIR ),
			array( includes_url(), ABSPATH . WPINC . '/' ),
			array( site_url( '/' ), ABSPATH ),
		);
		foreach ( $pairs as $pair ) {
			$base = trailingslashit( preg_replace( '#^https?://#i', '//', $pair[0] ) );
			if ( 0 === strpos( $plain, $base ) ) {
				$root = realpath( $pair[1] );
				$file = realpath( trailingslashit( $pair[1] ) . rawurldecode( substr( $plain, strlen( $base ) ) ) );
				// Un chemin contenant « .. » ne doit jamais sortir du dossier autorisé.
				if ( $root && $file && 0 === strpos( $file, trailingslashit( $root ) ) && is_file( $file ) ) {
					return $file;
				}
			}
		}
		return '';
	}

	/** Schéma, hôte et port du site, sans chemin. */
	public static function origin() {
		$p = wp_parse_url( home_url() );
		return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/** Valide que l'URL appartient au site (évite de faire interroger un tiers par le serveur). */
	public static function own_url( $url ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $url ) {
			return home_url( '/' );
		}
		if ( '/' === $url[0] && '/' !== substr( $url, 1, 1 ) ) {
			$url = self::origin() . $url;
		}
		$a = wp_parse_url( $url );
		$b = wp_parse_url( home_url() );
		if ( empty( $a['host'] ) || ! in_array( $a['scheme'] ?? '', array( 'http', 'https' ), true ) || strtolower( $a['host'] ) !== strtolower( $b['host'] ) || ( $a['port'] ?? null ) !== ( $b['port'] ?? null ) ) {
			return new WP_Error( 'awp_url', 'Cette adresse n\'appartient pas à votre site.', array( 'status' => 400 ) );
		}
		return $url;
	}

	/** Écrit un fichier de façon atomique : personne ne lit jamais un fichier à moitié écrit. */
	public static function write( $path, $content ) {
		$dir = dirname( $path );
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$tmp = $path . '.' . uniqid( '', true ) . '.tmp';
		if ( false === @file_put_contents( $tmp, $content ) ) {
			return false;
		}
		@chmod( $tmp, file_exists( $path ) ? ( fileperms( $path ) & 0777 ) : 0644 );
		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return false;
		}
		if ( '.php' === substr( $path, -4 ) && function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true );
		}
		return true;
	}

	/** Vide un dossier de cache. Refuse tout dossier hors du cache de l'extension. */
	public static function empty_dir( $dir, $older_than = 0 ) {
		if ( 0 !== strpos( $dir, AWP_CACHE_DIR ) || ! is_dir( $dir ) ) {
			return 0;
		}
		$count = 0;
		foreach ( (array) scandir( $dir ) as $name ) {
			$path = $dir . '/' . $name;
			if ( '.' === $name || '..' === $name || 'index.php' === $name || ! is_file( $path ) ) {
				continue;
			}
			if ( ! $older_than || filemtime( $path ) < time() - $older_than ) {
				$count += @unlink( $path ) ? 1 : 0;
			}
		}
		return $count;
	}

	/** Découpe un champ multiligne en liste. */
	public static function lines( $text ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $text ) ), 'strlen' ) );
	}

	public static function matches_any( $haystack, array $needles ) {
		foreach ( $needles as $needle ) {
			if ( '' !== $needle && false !== stripos( $haystack, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Charge une page du site comme le ferait un visiteur non connecté.
	 * Renvoie le temps de réponse du serveur, les en-têtes et le contenu.
	 */
	public static function fetch( $url, $gzip = true ) {
		for ( $hop = 0; ; $hop++ ) {
			$out  = self::fetch_once( $url, $gzip );
			$next = $out['headers']['location'] ?? '';
			// Suit les redirections internes (barre finale, www), jamais vers un autre site.
			if ( $hop >= 3 || ! $next || $out['status'] < 301 || $out['status'] > 308 ) {
				return $out;
			}
			$next = self::own_url( $next );
			if ( is_wp_error( $next ) ) {
				$out['error'] = 'La page redirige vers un autre site';
				return $out;
			}
			$url = $next;
		}
	}

	/** Poids lisible, en unités françaises quelle que soit la langue du site. */
	public static function size( $bytes ) {
		return $bytes >= MB_IN_BYTES ? number_format( $bytes / MB_IN_BYTES, 1, ',', ' ' ) . ' Mo' : number_format( ceil( $bytes / KB_IN_BYTES ), 0, ',', ' ' ) . ' Ko';
	}

	private static function fetch_once( $url, $gzip ) {
		$out = array( 'ok' => false, 'error' => '', 'status' => 0, 'ttfb' => 0, 'headers' => array(), 'body' => '', 'transfer' => 0, 'http' => '' );
		$verify = (bool) apply_filters( 'https_local_ssl_verify', false );
		$ua     = 'Mozilla/5.0 (AccelerateurWP; analyse)';
		if ( function_exists( 'curl_init' ) ) {
			$ch = curl_init( $url );
			curl_setopt_array( $ch, array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_TIMEOUT        => 30,
				CURLOPT_CONNECTTIMEOUT => 8,
				CURLOPT_USERAGENT      => $ua,
				CURLOPT_SSL_VERIFYPEER => $verify,
				CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
				CURLOPT_HTTPHEADER     => $gzip ? array( 'Accept: text/html,*/*', 'Accept-Encoding: gzip' ) : array( 'Accept: text/html,*/*' ),
				CURLOPT_HTTP_VERSION   => defined( 'CURL_HTTP_VERSION_2TLS' ) ? CURL_HTTP_VERSION_2TLS : CURL_HTTP_VERSION_1_1,
				CURLOPT_HEADERFUNCTION => function ( $c, $line ) use ( &$out ) {
					$parts = explode( ':', $line, 2 );
					if ( 2 === count( $parts ) ) {
						$out['headers'][ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
					}
					return strlen( $line );
				},
			) );
			$body = curl_exec( $ch );
			if ( false === $body ) {
				$out['error'] = curl_error( $ch );
				return $out;
			}
			$info            = curl_getinfo( $ch );
			$out['status']   = (int) $info['http_code'];
			// On retire la connexion : elle dépend du réseau interne, pas de WordPress.
			$out['ttfb']     = (int) round( 1000 * max( 0, $info['starttransfer_time'] - $info['pretransfer_time'] ) );
			$out['transfer'] = strlen( $body );
			$out['http']     = isset( $info['http_version'] ) ? ( array( 1 => '1.0', 2 => '1.1', 3 => '2', 4 => '3', 30 => '3' )[ $info['http_version'] ] ?? '' ) : '';
			if ( 'gzip' === strtolower( $out['headers']['content-encoding'] ?? '' ) ) {
				$plain = @gzdecode( $body );
				$body  = false === $plain ? '' : $plain;
			}
			$out['body'] = $body;
		} else {
			$start = microtime( true );
			$res   = wp_remote_get( $url, array( 'timeout' => 30, 'redirection' => 0, 'sslverify' => $verify, 'user-agent' => $ua ) );
			if ( is_wp_error( $res ) ) {
				$out['error'] = $res->get_error_message();
				return $out;
			}
			$out['ttfb']    = (int) round( 1000 * ( microtime( true ) - $start ) );
			$out['status']  = (int) wp_remote_retrieve_response_code( $res );
			$raw            = wp_remote_retrieve_headers( $res );
			$out['headers'] = array_map( function ( $v ) {
				return is_array( $v ) ? implode( ', ', $v ) : (string) $v;
			}, array_change_key_case( is_object( $raw ) ? $raw->getAll() : (array) $raw ) );
			$out['body']    = wp_remote_retrieve_body( $res );
			$out['transfer'] = strlen( $out['body'] );
		}
		$out['ok'] = $out['status'] >= 200 && $out['status'] < 300;
		if ( ! $out['ok'] ) {
			$out['error'] = 'La page a répondu avec le code ' . $out['status'];
		}
		return $out;
	}
}
