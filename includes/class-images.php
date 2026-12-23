<?php
defined( 'ABSPATH' ) || exit;

/** Conversion WebP. Les originaux ne sont jamais modifiés. */
class AWP_Images {

	const META = '_awp_webp';

	public static function init() {
		add_filter( 'wp_generate_attachment_metadata', function ( $meta, $id ) {
			if ( AWP_Settings::get( 'webp_auto' ) ) {
				self::convert( $id, is_array( $meta ) ? $meta : null );
			}
			return $meta;
		}, 50, 2 );
		add_action( 'delete_attachment', function ( $id ) {
			foreach ( self::files( $id ) as $file ) {
				if ( file_exists( $file . '.webp' ) ) {
					@unlink( $file . '.webp' );
				}
			}
		} );
	}

	public static function supported() {
		return wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
	}

	/** Fichier principal et toutes ses tailles, originaux JPEG et PNG uniquement. */
	public static function files( $id, $meta = null ) {
		$main = get_attached_file( $id );
		if ( ! $main ) {
			return array();
		}
		$meta = $meta ?? wp_get_attachment_metadata( $id );
		$out  = array( $main );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$out[] = dirname( $main ) . '/' . wp_basename( $size['file'] );
			}
		}
		if ( ! empty( $meta['original_image'] ) ) {
			$out[] = dirname( $main ) . '/' . wp_basename( $meta['original_image'] );
		}
		return array_values( array_unique( array_filter( $out, function ( $f ) {
			return preg_match( '/\.(jpe?g|png)$/i', $f ) && is_file( $f );
		} ) ) );
	}

	/** Convertit un fichier. Renvoie les octets gagnés, 0 si le WebP n'apporte rien. */
	public static function convert_file( $file ) {
		$target = $file . '.webp';
		if ( file_exists( $target ) && filemtime( $target ) >= filemtime( $file ) ) {
			return max( 0, filesize( $file ) - filesize( $target ) );
		}
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}
		$editor->set_quality( (int) AWP_Settings::get( 'webp_quality' ) );
		$saved = $editor->save( $target, 'image/webp' );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( $saved['path'] !== $target ) {
			@rename( $saved['path'], $target );
		}
		clearstatcache( true, $target );
		$gain = filesize( $file ) - (int) @filesize( $target );
		if ( $gain <= 0 || ! filesize( $target ) ) {
			@unlink( $target );
			return 0;
		}
		return $gain;
	}

	public static function convert( $id, $meta = null ) {
		$saved = 0;
		$error = '';
		if ( 'image/' === substr( (string) get_post_mime_type( $id ), 0, 6 ) ) {
			foreach ( self::files( $id, $meta ) as $file ) {
				$res = self::convert_file( $file );
				if ( is_wp_error( $res ) ) {
					$error = $res->get_error_message();
				} else {
					$saved += $res;
				}
			}
		}
		update_post_meta( $id, self::META, array( 'saved' => $saved, 'error' => $error, 'time' => time() ) );
		return array( 'saved' => $saved, 'error' => $error );
	}

	private static function pending( $limit ) {
		return get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => array( 'image/jpeg', 'image/png' ), 'posts_per_page' => $limit, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'DESC', 'no_found_rows' => true, 'meta_query' => array( array( 'key' => self::META, 'compare' => 'NOT EXISTS' ) ) ) );
	}

	/** Miniatures créées par Elementor hors de la médiathèque. */
	private static function thumbs() {
		$dir = wp_upload_dir()['basedir'] . '/elementor/thumbs/';
		return array_filter( (array) glob( $dir . '*.{jpg,jpeg,png,JPG,JPEG,PNG}', defined( 'GLOB_BRACE' ) ? GLOB_BRACE : 0 ), function ( $f ) {
			return ! file_exists( $f . '.webp' );
		} );
	}

	public static function batch( $seconds = 12 ) {
		if ( ! self::supported() ) {
			return new WP_Error( 'awp_webp', 'Votre serveur ne sait pas créer d\'images WebP. Demandez à votre hébergeur d\'activer le WebP dans GD ou Imagick.', array( 'status' => 400 ) );
		}
		$end  = microtime( true ) + $seconds;
		$done = 0;
		$fail = 0;
		foreach ( self::pending( 50 ) as $id ) {
			// Marquée avant la conversion : une image qui fait planter PHP ne bloque pas la suite.
			update_post_meta( $id, self::META, array( 'saved' => 0, 'error' => 'Conversion interrompue : image sans doute trop grande pour la mémoire du serveur.', 'time' => time() ) );
			$r = self::convert( $id );
			$done++;
			$fail += $r['error'] ? 1 : 0;
			if ( microtime( true ) > $end ) {
				break;
			}
		}
		if ( ! $done ) {
			$skipped = (array) get_transient( 'awp_thumb_skip' );
			foreach ( self::thumbs() as $file ) {
				if ( in_array( $file, $skipped, true ) ) {
					continue;
				}
				$skipped[] = $file;
				self::convert_file( $file );
				$done++;
				if ( microtime( true ) > $end ) {
					break;
				}
			}
			set_transient( 'awp_thumb_skip', $skipped, DAY_IN_SECONDS );
		}
		$left = count( self::pending( -1 ) );
		if ( $done ) {
			update_option( 'awp_webp_version', time() );
		}
		if ( ! $done || ! $left ) {
			AWP_Cache::purge_all();
		}
		return array( 'done' => $done, 'failed' => $fail, 'left' => $left, 'finished' => 0 === $done );
	}

	/** Oublie les échecs pour pouvoir les retenter, ou tout si la qualité a changé. */
	public static function reset( $all ) {
		global $wpdb;
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META ) ) as $row ) {
			$value = maybe_unserialize( $row->meta_value );
			if ( $all || ! empty( $value['error'] ) ) {
				if ( $all ) {
					foreach ( self::files( $row->post_id ) as $file ) {
						if ( file_exists( $file . '.webp' ) ) {
							@unlink( $file . '.webp' );
						}
					}
				}
				delete_post_meta( $row->post_id, self::META );
			}
		}
		update_option( 'awp_webp_version', time() );
		AWP_Cache::purge_all();
	}

	public static function overview() {
		global $wpdb;
		$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg','image/png')" );
		$saved  = 0;
		$errors = array();
		$count  = 0;
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META ) ) as $row ) {
			$value  = maybe_unserialize( $row->meta_value );
			$saved += (int) ( $value['saved'] ?? 0 );
			$count++;
			if ( ! empty( $value['error'] ) ) {
				$errors[] = array( 'title' => get_the_title( $row->post_id ), 'edit' => get_edit_post_link( $row->post_id, 'raw' ), 'error' => $value['error'] );
			}
		}
		return array( 'supported' => self::supported(), 'total' => $total, 'converted' => min( $total, $count ), 'saved' => $saved, 'errors' => array_slice( $errors, 0, 20 ), 'heavy' => self::heavy() );
	}

	/** Images dont le fichier principal dépasse 300 Ko. */
	private static function heavy() {
		$out = array();
		foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image', 'posts_per_page' => 1500, 'no_found_rows' => true ) ) as $post ) {
			$meta = wp_get_attachment_metadata( $post->ID );
			$file = get_attached_file( $post->ID );
			$size = (int) ( $meta['filesize'] ?? ( $file && is_file( $file ) ? filesize( $file ) : 0 ) );
			if ( $size > 300 * KB_IN_BYTES ) {
				$webp  = $file && is_file( $file . '.webp' ) ? filesize( $file . '.webp' ) : 0;
				$out[] = array( 'id' => $post->ID, 'title' => $post->post_title, 'size' => $size, 'webp' => $webp, 'width' => (int) ( $meta['width'] ?? 0 ), 'height' => (int) ( $meta['height'] ?? 0 ), 'edit' => get_edit_post_link( $post->ID, 'raw' ) );
			}
		}
		usort( $out, function ( $a, $b ) {
			return $b['size'] - $a['size'];
		} );
		return array_slice( $out, 0, 30 );
	}
}
