<?php
/**
 * Lecture et écriture du cache de pages.
 * Chargé par wp-content/advanced-cache.php avant WordPress : aucune fonction WordPress
 * n'est disponible au premier passage.
 */
defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'awp_cache_key' ) ) {

	/** Nom de fichier d'une adresse. Le hachage évite tout caractère dangereux dans le chemin. */
	function awp_cache_key( $scheme, $host, $path, $mobile ) {
		return sha1( $scheme . '://' . strtolower( $host ) . $path ) . ( $mobile ? '-m' : '' );
	}

	/** Motif pour lequel cette requête ne passe pas par le cache, ou '' si elle est éligible. */
	function awp_cache_skip_reason( array $config ) {
		if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) ) {
			return 'methode';
		}
		foreach ( array( 'DOING_CRON', 'DOING_AJAX', 'WP_CLI', 'XMLRPC_REQUEST', 'REST_REQUEST', 'WP_ADMIN', 'WP_INSTALLING' ) as $constant ) {
			if ( defined( $constant ) && constant( $constant ) ) {
				return 'interne';
			}
		}
		if ( strtolower( $_SERVER['HTTP_HOST'] ?? '' ) !== $config['host'] || ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			return 'hote';
		}
		$uri  = $_SERVER['REQUEST_URI'] ?? '/';
		$path = (string) strtok( $uri, '?' );
		if ( preg_match( '#/(wp-admin|wp-json|wp-login\.php|wp-cron\.php|xmlrpc\.php)|\.(php|xml|txt|xsl|json)$#i', $path ) ) {
			return 'chemin';
		}
		foreach ( $config['exclude'] as $part ) {
			if ( '' !== $part && false !== stripos( $path, $part ) ) {
				return 'exclue';
			}
		}
		foreach ( array_keys( $_GET ) as $param ) {
			if ( ! preg_match( '/^(utm_[a-z_]+|gclid|gbraid|wbraid|gad_source|gad_campaignid|fbclid|msclkid|ttclid|li_fat_id|mc_cid|mc_eid|_ga|_gl)$/', (string) $param ) ) {
				return 'parametre';
			}
		}
		foreach ( array_keys( $_COOKIE ) as $cookie ) {
			if ( preg_match( '/^(wordpress_logged_in_|wordpress_sec_|wp-postpass_|comment_author_|woocommerce_items_in_cart|woocommerce_cart_hash|wp_woocommerce_session_|edd_items_in_cart)/', (string) $cookie ) ) {
				return 'cookie';
			}
		}
		return '';
	}

	/** Reçoit la page terminée et l'enregistre si elle est publique et réutilisable. */
	function awp_cache_store( $html, $phase = 0 ) {
		$c = $GLOBALS['awp_cache'];
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) || strlen( $html ) < 255 || false === stripos( substr( $html, -2000 ), '</html>' ) ) {
			return $html;
		}
		if ( 200 !== http_response_code() || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || ! function_exists( 'is_user_logged_in' ) || ! did_action( 'template_redirect' ) ) {
			return $html;
		}
		if ( is_user_logged_in() || is_404() || is_search() || is_feed() || is_preview() || post_password_required() || is_customize_preview() ) {
			return $html;
		}
		$keep = array();
		foreach ( headers_list() as $header ) {
			$name = strtolower( (string) strtok( $header, ':' ) );
			if ( 'set-cookie' === $name ) {
				return $html;
			}
			if ( 'cache-control' === $name && preg_match( '/no-cache|no-store|private/i', $header ) ) {
				return $html;
			}
			if ( 'content-type' === $name && false === stripos( $header, 'text/html' ) ) {
				return $html;
			}
			if ( ! in_array( $name, array( 'content-length', 'date', 'x-powered-by', 'cache-control', 'expires', 'pragma', 'etag', 'last-modified', 'content-encoding', 'x-awp-cache', 'vary' ), true ) ) {
				$keep[] = $header;
			}
		}
		if ( ! apply_filters( 'awp_cache_page', true ) ) {
			return $html;
		}
		$file  = $c['file'];
		$write = function ( $path, $data ) {
			$tmp = $path . '.' . uniqid( '', true ) . '.tmp';
			return false !== @file_put_contents( $tmp, $data ) && @rename( $tmp, $path );
		};
		// Une page commencée avant un vidage du cache est peut-être déjà périmée.
		$stamp = dirname( $file ) . '/index.php';
		clearstatcache( true, $stamp );
		if ( @filemtime( $stamp ) !== $c['stamp'] ) {
			return $html;
		}
		$write( $file . '.json', json_encode( $keep ) );
		if ( function_exists( 'gzencode' ) ) {
			$write( $file . '.html.gz', gzencode( $html, 6 ) );
		}
		$write( $file . '.html', $html );
		return $html;
	}

	function awp_cache_run( array $config ) {
		$reason = awp_cache_skip_reason( $config );
		if ( '' !== $reason ) {
			if ( 'interne' !== $reason && ! headers_sent() ) {
				header( 'X-AWP-Cache: BYPASS' );
			}
			return;
		}
		$https  = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( $_SERVER['HTTPS'] ) ) || 'https' === strtolower( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' );
		$mobile = $config['mobile'] && preg_match( '/Mobile|Android|iPhone|iPod|BlackBerry|Opera Mini/i', $_SERVER['HTTP_USER_AGENT'] ?? '' );
		$path   = (string) strtok( $_SERVER['REQUEST_URI'] ?? '/', '?' );
		$file   = $config['dir'] . '/' . awp_cache_key( $https ? 'https' : 'http', $_SERVER['HTTP_HOST'], $path, $mobile );
		$page   = $file . '.html';
		$time   = @filemtime( $page );

		if ( $time && $time > time() - $config['ttl'] ) {
			$etag = '"' . md5( $file . $time ) . '"';
			$gzip = false !== stripos( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip' ) && is_readable( $page . '.gz' ) && ! ini_get( 'zlib.output_compression' );
			foreach ( (array) json_decode( (string) @file_get_contents( $file . '.json' ), true ) as $header ) {
				header( $header, false );
			}
			header( 'X-AWP-Cache: HIT' );
			header( 'Cache-Control: max-age=0, must-revalidate' );
			header( 'Vary: Accept-Encoding, Cookie' );
			header( 'ETag: ' . $etag );
			if ( false !== strpos( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '', trim( $etag, '"' ) ) ) {
				http_response_code( 304 );
				exit;
			}
			if ( $gzip ) {
				header( 'Content-Encoding: gzip' );
				$page .= '.gz';
			}
			$body = @file_get_contents( $page );
			if ( false !== $body && '' !== $body ) {
				header( 'Content-Length: ' . strlen( $body ) );
				if ( 'HEAD' !== $_SERVER['REQUEST_METHOD'] ) {
					echo $body;
				}
				exit;
			}
			header_remove( 'Content-Encoding' );
			header_remove( 'ETag' );
		}

		if ( 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		header( 'X-AWP-Cache: MISS' );
		$GLOBALS['awp_cache'] = array( 'file' => $file, 'stamp' => @filemtime( $config['dir'] . '/index.php' ) );
		ob_start( 'awp_cache_store' );
	}
}
