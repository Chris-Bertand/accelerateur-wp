<?php
defined( 'ABSPATH' ) || exit;

/** Allège les fichiers CSS/JS locaux et retrouve les versions WebP des images. */
class AWP_Assets {

	private static $webp = array();

	/** URL de la version WebP d'une image locale, ou l'URL d'origine. */
	public static function webp( $url ) {
		if ( ! preg_match( '/\.(jpe?g|png)(\?[^#]*)?$/i', $url ) ) {
			return $url;
		}
		if ( ! isset( self::$webp[ $url ] ) ) {
			$path = AWP_Util::url_to_path( $url );
			self::$webp[ $url ] = $path && file_exists( $path . '.webp' ) ? preg_replace( '/\?.*$/', '', $url ) . '.webp' : $url;
		}
		return self::$webp[ $url ];
	}

	/** Adresse d'origine d'un fichier allégé. */
	public static function original( $url ) {
		if ( preg_match( '#/cache/accelerateur-wp/min/([0-9a-f]{40})\.(?:css|js)#', $url, $m ) ) {
			$src = AWP_CACHE_DIR . '/min/' . $m[1] . '.src';
			return is_readable( $src ) ? (string) file_get_contents( $src ) : $url;
		}
		return $url;
	}

	/** Remplace les images dans un bloc CSS. */
	public static function webp_css( $css ) {
		$out = preg_replace_callback( '/url\(\s*(["\']?)([^"\')]+\.(?:jpe?g|png)(?:\?[^"\')]*)?)\1\s*\)/i', function ( $m ) {
			return 'url(' . $m[1] . self::webp( $m[2] ) . $m[1] . ')';
		}, $css );
		return null === $out ? $css : $out;
	}

	/** Rend absolues les adresses relatives d'une feuille de style avant de la déplacer. */
	private static function absolute( $css, $css_url ) {
		$base = preg_replace( '/[?#].*$/', '', $css_url );
		$base = preg_replace( '#^https?://[^/]+#i', '', preg_replace( '#^//[^/]+#', '', $base ) );
		$base = substr( $base, 0, strrpos( $base, '/' ) + 1 );
		$fix  = function ( $url ) use ( $base ) {
			if ( '' === $url || preg_match( '~^(?:[a-z][a-z0-9+.-]*:|//|/|#)~i', $url ) ) {
				return $url;
			}
			$tail = '';
			if ( preg_match( '/^([^?#]*)([?#].*)$/', $url, $m ) ) {
				list( , $url, $tail ) = $m;
			}
			$parts = array();
			foreach ( explode( '/', $base . $url ) as $part ) {
				if ( '..' === $part ) {
					array_pop( $parts );
				} elseif ( '.' !== $part && '' !== $part ) {
					$parts[] = $part;
				}
			}
			return '/' . implode( '/', $parts ) . $tail;
		};
		$css = preg_replace_callback( '/url\(\s*(["\']?)(.*?)\1\s*\)/i', function ( $m ) use ( $fix ) {
			return 'url(' . $m[1] . $fix( $m[2] ) . $m[1] . ')';
		}, $css );
		return preg_replace_callback( '/@import\s+(["\'])([^"\']+)\1/i', function ( $m ) use ( $fix ) {
			return '@import ' . $m[1] . $fix( $m[2] ) . $m[1];
		}, (string) $css );
	}

	/** Contenu d'un petit fichier CSS local, prêt à être placé dans la page, ou '' s'il doit rester à part. */
	public static function inline( $url, $max ) {
		$path = AWP_Util::url_to_path( $url );
		if ( ! $path || '.css' !== strtolower( substr( $path, -4 ) ) || filesize( $path ) > $max ) {
			return '';
		}
		$css = self::absolute( (string) file_get_contents( $path ), $url );
		return false !== stripos( $css, '</style' ) || false !== stripos( $css, '@charset' ) ? '' : trim( $css );
	}

	/**
	 * URL du fichier allégé, ou l'URL d'origine quand il n'y a rien à gagner.
	 * $type vaut « css » ou « js ».
	 */
	public static function optimize( $url, $type, array $s ) {
		$minify = $s[ 'minify_' . $type ];
		if ( ( ! $minify && ! ( 'css' === $type && $s['webp_serve'] ) ) || AWP_Util::matches_any( $url, AWP_Util::lines( $s['minify_exclude'] ) ) ) {
			return $url;
		}
		$path = AWP_Util::url_to_path( $url );
		if ( ! $path || strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) !== $type || filesize( $path ) > 1500000 ) {
			return $url;
		}
		$minify = $minify && ! preg_match( '/[.-]min\.(css|js)$/', $path );
		if ( ! $minify && 'js' === $type ) {
			return $url;
		}
		$dir    = AWP_CACHE_DIR . '/min';
		$webp   = 'css' === $type && $s['webp_serve'] ? 'w' . (int) get_option( 'awp_webp_version', 0 ) : '';
		$name   = sha1( $path . filemtime( $path ) . filesize( $path ) . (int) $minify . $webp . AWP_VERSION );
		$target = $dir . '/' . $name . '.' . $type;
		if ( file_exists( $dir . '/' . $name . '.skip' ) ) {
			return $url;
		}
		if ( ! file_exists( $target ) ) {
			$source = (string) file_get_contents( $path );
			$result = '';
			try {
				$result = 'css' === $type ? self::absolute( $source, $url ) : $source;
				if ( 'css' === $type && $s['webp_serve'] ) {
					$result = self::webp_css( $result );
				}
				$changed = 'css' === $type && $result !== self::absolute( $source, $url );
				if ( $minify ) {
					require_once AWP_DIR . 'lib/minify/load.php';
					$tool = 'css' === $type ? new \AWP_Vendor\Minify\CSS() : new \AWP_Vendor\Minify\JS();
					if ( 'css' === $type ) {
						$tool->setMaxImportSize( 0 );
					}
					$tool->add( $result );
					$result = $tool->minify();
				}
			} catch ( \Throwable $e ) {
				$result = '';
			}
			// Moins de 3 % de gain : le fichier d'origine, déjà en cache chez les visiteurs, est préférable.
			if ( '' === trim( $result ) || ( empty( $changed ) && strlen( $result ) > strlen( $source ) * 0.97 ) ) {
				AWP_Util::write( $dir . '/' . $name . '.skip', '' );
				return $url;
			}
			// L'adresse d'origine sert à savoir, dans les rapports, à quelle extension revient ce fichier.
			if ( ! AWP_Util::write( $dir . '/' . $name . '.src', $url ) || ! AWP_Util::write( $target, $result ) ) {
				return $url;
			}
		} elseif ( filemtime( $target ) < time() - DAY_IN_SECONDS ) {
			// Encore utilisé : le ménage mensuel doit le garder.
			@touch( $target );
			@touch( $dir . '/' . $name . '.src' );
		}
		return content_url( 'cache/accelerateur-wp/min/' . $name . '.' . $type );
	}
}
