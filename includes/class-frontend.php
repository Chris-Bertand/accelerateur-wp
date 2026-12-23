<?php
defined( 'ABSPATH' ) || exit;

/** Tout ce qui modifie les pages vues par les visiteurs. */
class AWP_Frontend {

	const UNLOAD = 'awp_unload';

	public static function init() {
		$s = AWP_Settings::all();

		if ( $s['heartbeat'] ) {
			add_filter( 'heartbeat_settings', function ( $settings ) {
				if ( ! self::is_editor() ) {
					$settings['interval'] = 60;
				}
				return $settings;
			} );
		}
		if ( $s['limit_revisions'] ) {
			add_filter( 'wp_revisions_to_keep', function ( $n ) use ( $s ) {
				return $n < 0 ? $s['keep_revisions'] : min( $n, $s['keep_revisions'] );
			}, 20 );
		}
		if ( 'default' !== $s['speculation'] ) {
			add_filter( 'wp_speculation_rules_configuration', function ( $config ) use ( $s ) {
				return is_array( $config ) ? array( 'mode' => $s['speculation'], 'eagerness' => 'moderate' ) : $config;
			} );
			add_filter( 'wp_speculation_rules_href_exclude_paths', function ( $paths ) {
				return array_merge( $paths, array( '/*logout*', '/*cart*', '/*panier*', '/*checkout*', '/*commande*' ) );
			} );
		}

		if ( is_admin() || wp_doing_cron() || wp_doing_ajax() ) {
			return;
		}
		add_action( 'wp', array( __CLASS__, 'start' ), 0 );
	}

	/** Éditeur Elementor, aperçus et outil de personnalisation : ne rien toucher. */
	public static function is_editor() {
		foreach ( array( 'elementor-preview', 'elementor_library', 'elementor-app', 'preview', 'preview_id', 'customize_changeset_uuid', 'fl_builder', 'et_fb', 'bricks' ) as $param ) {
			if ( isset( $_GET[ $param ] ) ) {
				return true;
			}
		}
		return ( isset( $_GET['action'] ) && 'elementor' === $_GET['action'] ) || is_customize_preview();
	}

	/** « ?awp_off=1 » affiche la page sans optimisation : utile pour comparer et pour dépanner. */
	public static function is_off() {
		return isset( $_GET['awp_off'] );
	}

	public static function start() {
		if ( self::is_editor() || is_feed() || is_robots() || is_embed() || self::is_off() ) {
			return;
		}
		$s = AWP_Settings::all();

		if ( $s['no_emojis'] ) {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
			add_filter( 'emoji_svg_url', '__return_false' );
		}
		if ( $s['no_embeds'] ) {
			remove_action( 'wp_head', 'wp_oembed_add_host_js' );
			add_action( 'wp_footer', function () {
				wp_dequeue_script( 'wp-embed' );
			} );
		}
		if ( $s['heartbeat'] ) {
			add_action( 'wp_enqueue_scripts', function () {
				if ( ! is_user_logged_in() ) {
					wp_dequeue_script( 'heartbeat' );
				}
			}, 999 );
		}
		if ( $s['no_dashicons'] && ! is_user_logged_in() ) {
			add_action( 'wp_print_styles', function () {
				wp_dequeue_style( 'dashicons' );
			}, 1 );
		}
		if ( $s['no_jquery_migrate'] ) {
			$scripts = wp_scripts();
			if ( isset( $scripts->registered['jquery'] ) ) {
				$scripts->registered['jquery']->deps = array_values( array_diff( $scripts->registered['jquery']->deps, array( 'jquery-migrate' ) ) );
			}
		}
		if ( $s['defer_js'] ) {
			$apply = function () use ( $s ) {
				$skip = AWP_Util::lines( $s['defer_exclude'] );
				foreach ( wp_scripts()->registered as $handle => $script ) {
					if ( $script->src && ! in_array( $handle, $skip, true ) && empty( $script->extra['strategy'] ) ) {
						wp_script_add_data( $handle, 'strategy', 'defer' );
					}
				}
			};
			add_action( 'wp_print_scripts', $apply, 1 );
			add_action( 'wp_print_footer_scripts', $apply, 1 );
		}
		if ( get_option( self::UNLOAD ) ) {
			foreach ( array( 'wp_print_styles', 'wp_print_scripts', 'wp_print_footer_scripts' ) as $hook ) {
				add_action( $hook, array( __CLASS__, 'unload' ), 1 );
			}
		}
		$urls = array_slice( AWP_Util::lines( $s['preload_urls'] ), 0, 10 );
		if ( $urls ) {
			add_action( 'wp_head', function () use ( $urls ) {
				foreach ( $urls as $url ) {
					$font = preg_match( '/\.(woff2?|ttf|otf)(\?|$)/i', $url );
					$as   = $font ? 'font' : ( preg_match( '/\.css(\?|$)/i', $url ) ? 'style' : ( preg_match( '/\.js(\?|$)/i', $url ) ? 'script' : 'image' ) );
					printf( '<link rel="preload" href="%s" as="%s"%s>' . "\n", esc_url( $url ), esc_attr( $as ), $font ? ' crossorigin' : ' ' );
				}
			}, 1 );
		}

		foreach ( array( 'minify_css', 'inline_css', 'minify_js', 'minify_html', 'delay_js', 'fonts_swap', 'webp_serve', 'lazy_images', 'img_dimensions', 'lazy_iframes', 'youtube_facade' ) as $key ) {
			if ( $s[ $key ] ) {
				add_action( 'template_redirect', function () {
					ob_start( array( __CLASS__, 'process' ) );
				}, 0 );
				break;
			}
		}
	}

	/** Retire les fichiers que l'utilisateur a choisi de ne plus charger. */
	public static function unload() {
		$id = (int) get_queried_object_id();
		foreach ( (array) get_option( self::UNLOAD, array() ) as $rule ) {
			if ( 'all' === $rule['scope'] || ( 'page' === $rule['scope'] && (int) $rule['page'] === $id && is_singular() ) ) {
				if ( 'css' === $rule['type'] ) {
					wp_dequeue_style( $rule['handle'] );
				} else {
					wp_dequeue_script( $rule['handle'] );
				}
			}
		}
	}

	/** Transforme la page terminée. À la moindre anomalie, la page d'origine est renvoyée. */
	public static function process( $html, $phase = 0 ) {
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) || strlen( $html ) < 255 || false === stripos( $html, '</html>' ) ) {
			return $html;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'text/html' ) ) {
				return $html;
			}
		}
		try {
			$out = self::transform( $html );
			return is_string( $out ) && strlen( $out ) > strlen( $html ) / 3 && false !== stripos( $out, '</html>' ) ? $out : $html;
		} catch ( \Throwable $e ) {
			return $html;
		}
	}

	private static function transform( $html ) {
		$s    = AWP_Settings::all();
		$need = array();

		if ( $s['youtube_facade'] ) {
			$html = self::replace( '#<iframe\b[^>]*\bsrc=["\'](?:https?:)?//(?:www\.)?youtube(?:-nocookie)?\.com/embed/([\w-]{11})[^"\']*["\'][^>]*>\s*</iframe>#i', function ( $m ) use ( &$need ) {
				$need['youtube'] = true;
				return sprintf( '<button type="button" class="awp-yt" data-id="%1$s" aria-label="Lire la vidéo" style="display:block;position:relative;width:100%%;aspect-ratio:16/9;border:0;padding:0;cursor:pointer;background:#000 url(https://i.ytimg.com/vi/%1$s/hqdefault.jpg) center/cover no-repeat"><span aria-hidden="true" style="position:absolute;left:50%%;top:50%%;width:68px;height:48px;margin:-24px 0 0 -34px;border-radius:12px;background:#d00000"><span style="position:absolute;left:27px;top:14px;border:solid transparent;border-width:10px 0 10px 17px;border-left-color:#fff"></span></span></button>', esc_attr( $m[1] ) );
			}, $html );
		}

		if ( $s['delay_js'] ) {
			$patterns = AWP_Util::lines( $s['delay_patterns'] );
			$html     = self::replace( '#<script\b([^>]*)>(.*?)</script>#is', function ( $m ) use ( $patterns, &$need ) {
				if ( preg_match( '/\btype\s*=\s*["\']?([^"\'\s>]+)/i', $m[1], $t ) && ! in_array( strtolower( $t[1] ), array( 'text/javascript', 'application/javascript', 'module' ), true ) ) {
					return $m[0]; // Données, modèles, ou scripts en attente d'un bandeau de cookies.
				}
				if ( false !== stripos( $m[1], 'data-awp-no-delay' ) || ! AWP_Util::matches_any( $m[1] . $m[2], $patterns ) ) {
					return $m[0];
				}
				$need['delay'] = true;
				$module        = isset( $t[1] ) && 'module' === strtolower( $t[1] ) ? ' data-awp-module' : '';
				$attrs         = preg_replace( array( '/\btype\s*=\s*(["\']).*?\1/i', '/(^|\s)src\s*=/i' ), array( '', '$1data-awp-src=' ), $m[1] );
				return '<script type="awp/delay"' . $module . $attrs . '>' . $m[2] . '</script>';
			}, $html );
		}

		$html = self::tags( $html, $s );

		if ( $s['inline_css'] ) {
			$html = self::inline_css( $html, $s );
		}
		if ( $s['webp_serve'] ) {
			$html = self::replace( '#(<style\b[^>]*>)(.*?)(</style>)#is', function ( $m ) {
				return $m[1] . AWP_Assets::webp_css( $m[2] ) . $m[3];
			}, $html );
		}
		if ( $s['minify_html'] ) {
			$html = self::minify_html( $html );
		}
		if ( $need ) {
			$pos  = strripos( $html, '</body>' );
			$tag  = '<script>' . trim( (string) file_get_contents( AWP_DIR . 'assets/front.js' ) ) . '</script>';
			$html = false === $pos ? $html . $tag : substr_replace( $html, $tag, $pos, 0 );
		}
		return $html;
	}

	/** Remplace les petites feuilles de style par leur contenu, en gardant leur ordre. */
	private static function inline_css( $html, array $s ) {
		$room = 100 * KB_IN_BYTES;
		$skip = AWP_Util::lines( $s['minify_exclude'] );
		return self::replace( '#<link\b[^>]*>#i', function ( $m ) use ( &$room, $skip ) {
			$p = new WP_HTML_Tag_Processor( $m[0] );
			$p->next_tag();
			$href  = $p->get_attribute( 'href' );
			$media = $p->get_attribute( 'media' );
			if ( ! is_string( $href ) || 'stylesheet' !== strtolower( trim( (string) $p->get_attribute( 'rel' ) ) ) || $p->get_attribute( 'onload' ) || null !== $p->get_attribute( 'integrity' ) || null !== $p->get_attribute( 'disabled' ) || AWP_Util::matches_any( $href, $skip ) ) {
				return $m[0];
			}
			$css = AWP_Assets::inline( $href, min( $room, 15 * KB_IN_BYTES ) );
			if ( '' === $css ) {
				return $m[0];
			}
			$room -= strlen( $css );
			return sprintf( '<style id="%s" data-awp-inline="%s"%s>%s</style>', esc_attr( (string) $p->get_attribute( 'id' ) ), esc_url( $href ), is_string( $media ) && 'all' !== $media ? ' media="' . esc_attr( $media ) . '"' : '', $css );
		}, $html );
	}

	private static function replace( $pattern, $callback, $html ) {
		$out = preg_replace_callback( $pattern, $callback, $html );
		return null === $out ? $html : $out;
	}

	private static function tags( $html, array $s ) {
		$p      = new WP_HTML_Tag_Processor( $html );
		$images = 0;
		while ( $p->next_tag() ) {
			$tag = $p->get_tag();
			if ( $s['webp_serve'] ) {
				$style = $p->get_attribute( 'style' );
				if ( is_string( $style ) && false !== stripos( $style, 'url(' ) ) {
					$new = AWP_Assets::webp_css( $style );
					if ( $new !== $style ) {
						$p->set_attribute( 'style', $new );
					}
				}
			}
			if ( 'IMG' === $tag || 'SOURCE' === $tag ) {
				if ( $s['webp_serve'] ) {
					self::webp_attributes( $p );
				}
				if ( 'IMG' === $tag ) {
					self::image( $p, $s, $images++ );
				}
			} elseif ( 'IFRAME' === $tag ) {
				if ( $s['lazy_iframes'] && null === $p->get_attribute( 'loading' ) ) {
					$p->set_attribute( 'loading', 'lazy' );
				}
			} elseif ( 'LINK' === $tag ) {
				self::stylesheet( $p, $s );
			} elseif ( 'SCRIPT' === $tag && $s['minify_js'] ) {
				$src = $p->get_attribute( 'src' );
				if ( is_string( $src ) && null === $p->get_attribute( 'integrity' ) && 'module' !== $p->get_attribute( 'type' ) ) {
					$new = AWP_Assets::optimize( $src, 'js', $s );
					if ( $new !== $src ) {
						$p->set_attribute( 'src', $new );
					}
				}
			}
		}
		return $p->get_updated_html();
	}

	private static function webp_attributes( $p ) {
		foreach ( array( 'src', 'data-src', 'data-lazy-src' ) as $name ) {
			$value = $p->get_attribute( $name );
			if ( is_string( $value ) && AWP_Assets::webp( $value ) !== $value ) {
				$p->set_attribute( $name, AWP_Assets::webp( $value ) );
				if ( 'SOURCE' === $p->get_tag() ) {
					$p->set_attribute( 'type', 'image/webp' );
				}
			}
		}
		foreach ( array( 'srcset', 'data-srcset' ) as $name ) {
			$value = $p->get_attribute( $name );
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			$all = true;
			$set = array();
			foreach ( preg_split( '/,\s+/', trim( $value ) ) as $item ) {
				$bits = preg_split( '/\s+/', trim( $item ), 2 );
				$new  = AWP_Assets::webp( $bits[0] );
				$all  = $all && $new !== $bits[0];
				$set[] = $new . ( isset( $bits[1] ) ? ' ' . $bits[1] : '' );
			}
			// Une balise <source> annonce un seul format : on ne la modifie que si tout est disponible.
			if ( 'SOURCE' !== $p->get_tag() || $all ) {
				$new = implode( ', ', $set );
				if ( $new !== $value ) {
					$p->set_attribute( $name, $new );
					if ( 'SOURCE' === $p->get_tag() && null !== $p->get_attribute( 'type' ) ) {
						$p->set_attribute( 'type', 'image/webp' );
					}
				}
			}
		}
	}

	private static function image( $p, array $s, $index ) {
		$src   = (string) $p->get_attribute( 'src' );
		$class = (string) $p->get_attribute( 'class' );
		if ( $s['img_dimensions'] && null === $p->get_attribute( 'width' ) && null === $p->get_attribute( 'height' ) ) {
			$path = AWP_Util::url_to_path( $src );
			$size = $path && ! preg_match( '/\.svg$/i', $path ) ? @getimagesize( $path ) : false;
			if ( $size && $size[0] > 1 && $size[1] > 1 ) {
				$p->set_attribute( 'width', (string) $size[0] );
				$p->set_attribute( 'height', (string) $size[1] );
			}
		}
		if ( $s['lazy_images'] && $index >= $s['lazy_skip'] && null === $p->get_attribute( 'loading' ) && 'high' !== $p->get_attribute( 'fetchpriority' ) && ! preg_match( '/\b(skip-lazy|no-lazy|lazyload)\b/', $class ) && 0 !== strpos( $src, 'data:' ) ) {
			$p->set_attribute( 'loading', 'lazy' );
			if ( null === $p->get_attribute( 'decoding' ) ) {
				$p->set_attribute( 'decoding', 'async' );
			}
		}
	}

	private static function stylesheet( $p, array $s ) {
		$href = $p->get_attribute( 'href' );
		if ( ! is_string( $href ) || false === stripos( (string) $p->get_attribute( 'rel' ), 'stylesheet' ) || null !== $p->get_attribute( 'integrity' ) ) {
			return;
		}
		if ( $s['fonts_swap'] && false !== strpos( $href, 'fonts.googleapis.com/css' ) ) {
			if ( preg_match( '/([?&]display=)(auto|block)\b/', $href ) ) {
				$p->set_attribute( 'href', preg_replace( '/([?&]display=)(auto|block)\b/', '$1swap', $href ) );
			} elseif ( false === strpos( $href, 'display=' ) ) {
				$p->set_attribute( 'href', $href . ( false === strpos( $href, '?' ) ? '?' : '&' ) . 'display=swap' );
			}
			return;
		}
		$new = AWP_Assets::optimize( $href, 'css', $s );
		if ( $new !== $href ) {
			$p->set_attribute( 'href', $new );
		}
	}

	private static function minify_html( $html ) {
		$keep = array();
		$safe = preg_replace_callback( '#<(script|style|pre|textarea|svg)\b.*?</\1>|<!--\[if.*?<!\[endif\]-->#is', function ( $m ) use ( &$keep ) {
			$keep[] = $m[0];
			return '<awp-keep-' . ( count( $keep ) - 1 ) . '>';
		}, $html );
		if ( null === $safe ) {
			return $html;
		}
		$safe = preg_replace( '/<!--(?!\[if|<!|\s*\/?(?:noindex|nextpage|esi)).*?-->/s', '', $safe );
		$safe = null === $safe ? null : preg_replace( '/\s*\n\s*/', "\n", $safe );
		if ( null === $safe ) {
			return $html;
		}
		return preg_replace_callback( '/<awp-keep-(\d+)>/', function ( $m ) use ( $keep ) {
			return $keep[ (int) $m[1] ];
		}, $safe );
	}
}
