<?php
defined( 'ABSPATH' ) || exit;

/** Analyse une page du site : serveur, HTML, CSS, JavaScript, images, services externes. */
class AWP_Analyzer {

	private static function attr( $tag, $name ) {
		if ( preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m ) ) {
			return html_entity_decode( end( $m ), ENT_QUOTES );
		}
		return preg_match( '/\s' . preg_quote( $name, '/' ) . '(?=[\s>\/])/i', $tag ) ? '' : null;
	}

	/** Extension, thème ou WordPress à l'origine d'un fichier. */
	public static function owner_of_url( $url ) {
		$url = AWP_Assets::original( $url );
		if ( preg_match( '#/plugins/([^/]+)/#', $url, $m ) && AWP_Util::url_to_path( $url ) ) {
			return 'plugin:' . $m[1];
		}
		if ( preg_match( '#/themes/([^/]+)/#', $url, $m ) && AWP_Util::url_to_path( $url ) ) {
			return 'theme:' . $m[1];
		}
		if ( false !== strpos( $url, '/uploads/elementor/' ) ) {
			return 'plugin:elementor';
		}
		return AWP_Util::url_to_path( $url ) && preg_match( '#/wp-(includes|admin)/#', $url ) ? 'core' : 'autre';
	}

	/** Feuilles de style et scripts d'une page, avec leur poids. */
	private static function assets( $html ) {
		$head_end = stripos( $html, '</head>' );
		$html     = preg_replace( '#<noscript\b.*?</noscript>|<!--.*?-->#is', '', $html ) ?? $html;
		$head     = stripos( $html, '</head>' );
		$head     = false === $head ? (int) $head_end : $head;
		$out      = array();
		preg_match_all( '#<(link|script|style)\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE );
		foreach ( $m[0] as $i => $hit ) {
			$tag  = $hit[0];
			$name = strtolower( $m[1][ $i ][0] );
			$type = 'script' === $name ? 'js' : 'css';
			if ( 'link' === $name && ! preg_match( '/\bstylesheet\b/i', (string) self::attr( $tag, 'rel' ) ) ) {
				continue;
			}
			$delayed = 'js' === $type ? self::attr( $tag, 'data-awp-src' ) : null;
			$url     = $delayed ?? self::attr( $tag, 'style' === $name ? 'data-awp-inline' : ( 'css' === $type ? 'href' : 'src' ) );
			if ( ! $url ) {
				continue;
			}
			$kind  = (string) self::attr( $tag, 'type' );
			$media = strtolower( (string) self::attr( $tag, 'media' ) );
			$block = 'css' === $type
				? 'print' !== $media && 'style' !== $name
				: $hit[1] < $head && null === self::attr( $tag, 'async' ) && null === self::attr( $tag, 'defer' ) && 'module' !== $kind && null === $delayed;
			$path  = AWP_Util::url_to_path( $url );
			$body  = $path ? (string) file_get_contents( $path ) : '';
			$host  = wp_parse_url( 0 === strpos( $url, '//' ) ? 'https:' . $url : $url, PHP_URL_HOST );
			$out[] = array(
				'type'     => $type,
				'url'      => $url,
				'file'     => wp_basename( (string) preg_replace( '/[?#].*$/', '', AWP_Assets::original( $url ) ) ),
				'handle'   => preg_replace( '/-(css|js)$/', '', (string) self::attr( $tag, 'id' ) ),
				'owner'    => self::owner_of_url( $url ),
				'external' => $host && strtolower( $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ? $host : '',
				'size'     => strlen( $body ),
				'gz'       => $body && function_exists( 'gzencode' ) ? strlen( gzencode( $body, 6 ) ) : 0,
				'blocking' => $block,
				'delayed'  => null !== $delayed,
				'inlined'  => 'style' === $name,
			);
		}
		return $out;
	}

	public static function count_assets( $html ) {
		$list = self::assets( $html );
		return array( 'files' => count( $list ), 'gz' => array_sum( wp_list_pluck( $list, 'gz' ) ) );
	}

	private static function dom( $html ) {
		$count = 0;
		$max   = 0;
		if ( class_exists( 'DOMDocument' ) ) {
			$prev = libxml_use_internal_errors( true );
			$doc  = new DOMDocument();
			$ok   = $doc->loadHTML( $html, LIBXML_NONET | LIBXML_COMPACT );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
			if ( $ok && $doc->documentElement ) {
				$todo = array( array( $doc->documentElement, 1 ) );
				while ( $todo ) {
					list( $node, $depth ) = array_pop( $todo );
					$count++;
					$max = max( $max, $depth );
					for ( $c = $node->firstChild; $c; $c = $c->nextSibling ) {
						if ( XML_ELEMENT_NODE === $c->nodeType ) {
							$todo[] = array( $c, $depth + 1 );
						}
					}
				}
				return array( $count, $max );
			}
		}
		return array( (int) preg_match_all( '/<[a-z][^>]*>/i', $html ), 0 );
	}

	private static function images( $html ) {
		$html = preg_replace( '#<noscript\b.*?</noscript>#is', '', $html ) ?? $html;
		preg_match_all( '/<img\b[^>]*>/i', $html, $m );
		$r = array( 'count' => count( $m[0] ), 'weight' => 0, 'no_size' => 0, 'not_lazy' => 0, 'old_format' => 0, 'list' => array(), 'first_lazy' => false );
		foreach ( $m[0] as $i => $tag ) {
			$src  = (string) self::attr( $tag, 'src' );
			$path = AWP_Util::url_to_path( $src );
			$size = $path ? filesize( $path ) : 0;
			$lazy = 'lazy' === self::attr( $tag, 'loading' );
			$old  = (bool) preg_match( '/\.(jpe?g|png)(\?|$)/i', $src );
			$dim  = null !== self::attr( $tag, 'width' ) && null !== self::attr( $tag, 'height' );
			$r['weight']     += $size;
			$r['no_size']    += $dim || preg_match( '/^data:/', $src ) ? 0 : 1;
			$r['not_lazy']   += ! $lazy && $i > 3 ? 1 : 0;
			$r['old_format'] += $old && $size > 20 * KB_IN_BYTES ? 1 : 0;
			if ( 0 === $i && $lazy ) {
				$r['first_lazy'] = true;
			}
			if ( $size > 100 * KB_IN_BYTES ) {
				$r['list'][] = array( 'file' => wp_basename( $path ), 'url' => $src, 'size' => $size );
			}
		}
		usort( $r['list'], function ( $a, $b ) {
			return $b['size'] - $a['size'];
		} );
		$r['list'] = array_slice( $r['list'], 0, 10 );
		return $r;
	}

	/**
	 * Analyse complète. $off vaut true pour mesurer la page sans les optimisations de l'extension.
	 */
	public static function analyze( $url, $off = false ) {
		$url = AWP_Util::own_url( $url );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$target = $off ? add_query_arg( 'awp_off', '1', $url ) : $url;
		$first  = AWP_Util::fetch( $target ); // Remplit les caches éventuels.
		if ( ! $first['ok'] ) {
			return new WP_Error( 'awp_fetch', 'Page impossible à analyser. ' . $first['error'] . '.' . ( 401 === $first['status'] ? ' Le site est protégé par un mot de passe.' : '' ), array( 'status' => 502 ) );
		}
		$times = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$res     = AWP_Util::fetch( $target );
			$times[] = $res['ttfb'];
		}
		sort( $times );
		if ( ! $res['ok'] ) {
			$res = $first;
		}

		$assets = self::assets( $res['body'] );
		$owners = array();
		foreach ( $assets as $a ) {
			$o = $a['owner'];
			$owners[ $o ]           = $owners[ $o ] ?? array( 'files' => 0, 'gz' => 0 );
			$owners[ $o ]['files']++;
			$owners[ $o ]['gz']   += $a['gz'];
		}
		list( $dom, $depth ) = self::dom( $res['body'] );
		$h       = $res['headers'];
		$sum     = function ( $type, $key ) use ( $assets ) {
			return array_sum( wp_list_pluck( wp_list_filter( $assets, array( 'type' => $type ) ), $key ) );
		};
		$hosts   = array_values( array_unique( array_filter( wp_list_pluck( $assets, 'external' ) ) ) );
		preg_match_all( '#(?:family=|/s/)([A-Za-z0-9+]+)#', implode( ' ', wp_list_pluck( array_filter( $assets, function ( $a ) {
			return false !== strpos( $a['url'], 'fonts.googleapis.com' );
		} ), 'url' ) ), $fonts );
		$hit = preg_match( '/\bhit\b/i', implode( ' ', array_intersect_key( $h, array_flip( array( 'x-awp-cache', 'x-cache', 'x-litespeed-cache', 'x-cache-status', 'cf-cache-status', 'x-proxy-cache', 'x-varnish-cache', 'x-nginx-cache', 'x-fastcgi-cache', 'x-sg-cache', 'x-wp-cf-super-cache-cache' ) ) ) ) );
		$post_id = url_to_postid( $url );
		if ( ! $post_id && untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
			$post_id = (int) get_option( 'page_on_front' );
		}
		$page = array(
			'url'        => $url,
			'post_id'    => $post_id,
			'time'       => time(),
			'off'        => (bool) $off,
			'ttfb'       => $times[1],
			'first'      => $first['ttfb'],
			'cache_hit'  => (bool) $hit || false !== stripos( substr( $res['body'], -400 ), 'cached by' ),
			'http'       => $res['http'],
			'compressed' => (string) ( $h['content-encoding'] ?? '' ),
			'cookies'    => isset( $h['set-cookie'] ),
			'html'       => strlen( $res['body'] ),
			'html_gz'    => $res['transfer'],
			'dom'        => $dom,
			'depth'      => $depth,
			'css'        => array( 'count' => count( wp_list_filter( $assets, array( 'type' => 'css', 'inlined' => false ) ) ), 'gz' => $sum( 'css', 'gz' ), 'blocking' => count( wp_list_filter( $assets, array( 'type' => 'css', 'blocking' => true ) ) ) ),
			'js'         => array( 'count' => count( wp_list_filter( $assets, array( 'type' => 'js' ) ) ), 'gz' => $sum( 'js', 'gz' ), 'blocking' => count( wp_list_filter( $assets, array( 'type' => 'js', 'blocking' => true ) ) ), 'delayed' => count( wp_list_filter( $assets, array( 'type' => 'js', 'delayed' => true ) ) ) ),
			'images'     => self::images( $res['body'] ),
			'iframes'    => (int) preg_match_all( '/<iframe\b(?![^>]*\sloading=["\']?lazy)[^>]*>/i', $res['body'] ),
			'hosts'      => $hosts,
			'fonts'      => array_values( array_unique( array_map( function ( $f ) {
				return str_replace( '+', ' ', $f );
			}, $fonts[1] ) ) ),
			'assets'     => $assets,
			'owners'     => $owners,
		);
		$page['weight'] = $page['html_gz'] + $page['css']['gz'] + $page['js']['gz'] + $page['images']['weight']
			- array_sum( wp_list_pluck( wp_list_filter( $assets, array( 'inlined' => true ) ), 'gz' ) ); // Déjà comptés dans le HTML.
		return $page;
	}

	/** Mesures essentielles à garder pour l'historique. */
	public static function summary( array $p ) {
		return array( 'ttfb' => $p['ttfb'], 'requests' => $p['css']['count'] + $p['js']['count'] - $p['js']['delayed'] + $p['images']['count'], 'blocking' => $p['css']['blocking'] + $p['js']['blocking'], 'css' => $p['css']['gz'], 'js' => $p['js']['gz'], 'images' => $p['images']['weight'], 'weight' => $p['weight'], 'dom' => $p['dom'] );
	}

	/** Même page, avec et sans les optimisations. */
	public static function compare( $url ) {
		$off = self::analyze( $url, true );
		if ( is_wp_error( $off ) ) {
			return $off;
		}
		$on = self::analyze( $url );
		if ( is_wp_error( $on ) ) {
			return $on;
		}
		return array( 'url' => $on['url'], 'before' => self::summary( $off ), 'after' => self::summary( $on ) );
	}
}
