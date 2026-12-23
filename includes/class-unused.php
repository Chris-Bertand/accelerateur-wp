<?php
defined( 'ABSPATH' ) || exit;

/**
 * Recherche des images inutilisées.
 *
 * Toutes les tables du site sont parcourues, y compris celles des autres extensions.
 * Au moindre doute l'image est considérée comme utilisée. Rien n'est supprimé directement :
 * les fichiers vont d'abord dans un dossier de quarantaine, d'où ils peuvent revenir.
 */
class AWP_Unused {

	const STATE = 'awp_unused_scan';
	const QUAR  = 'awp_quarantine';

	private static function columns() {
		global $wpdb;
		$out = array();
		foreach ( AWP_Database::tables() as $t ) {
			$name = $t['name'];
			if ( false !== strpos( $name, 'actionscheduler' ) || $name === $wpdb->prefix . 'awp_vitals' || in_array( $name, array( $wpdb->users, $wpdb->comments ), true ) ) {
				continue;
			}
			$cols = array();
			$keys = array();
			foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `$name`", ARRAY_A ) as $c ) {
				if ( preg_match( '/char|text|json|blob/i', $c['Type'] ) ) {
					$cols[] = $c['Field'];
				}
				if ( 'PRI' === $c['Key'] ) {
					$keys[] = $c['Field'];
				}
			}
			if ( $cols ) {
				$out[] = array( 'table' => $name, 'cols' => $cols, 'keys' => $keys );
			}
		}
		return $out;
	}

	/** Avance l'analyse pendant quelques secondes. */
	public static function step( $restart = false, $seconds = 8 ) {
		global $wpdb;
		$state = $restart ? null : get_option( self::STATE );
		if ( ! is_array( $state ) || ! empty( $state['finished'] ) ) {
			$state = array( 'plan' => self::columns(), 'i' => 0, 'offset' => 0, 'ids' => array(), 'files' => array(), 'finished' => 0 );
		}
		$end  = microtime( true ) + $seconds;
		$size = 200;
		while ( isset( $state['plan'][ $state['i'] ] ) && microtime( true ) < $end ) {
			$t     = $state['plan'][ $state['i'] ];
			$cols  = '`' . implode( '`,`', $t['cols'] ) . '`';
			$where = '';
			if ( $t['table'] === $wpdb->posts ) {
				$where = "WHERE post_type NOT IN ('attachment','revision')";
			} elseif ( $t['table'] === $wpdb->postmeta ) {
				$where = "WHERE meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_awp_webp') AND post_id NOT IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' )";
			} elseif ( $t['table'] === $wpdb->options ) {
				$where = "WHERE option_name NOT LIKE 'awp\\_%'";
			}
			$order = $t['keys'] ? 'ORDER BY `' . implode( '`,`', $t['keys'] ) . '`' : '';
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT $cols FROM `{$t['table']}` $where $order LIMIT %d, %d", $state['offset'], $size ), ARRAY_N );
			if ( $wpdb->last_error ) {
				return new WP_Error( 'awp_scan', 'La lecture de la table ' . $t['table'] . ' a échoué. L\'analyse est interrompue par prudence.', array( 'status' => 500 ) );
			}
			$meta = in_array( $t['table'], array( $wpdb->postmeta, $wpdb->termmeta, $wpdb->usermeta, $wpdb->options ), true );
			foreach ( $rows as $row ) {
				self::collect( implode( "\n", array_map( 'strval', $row ) ), $meta, $state );
			}
			$state['offset'] += $size;
			if ( count( $rows ) < $size ) {
				$state['i']++;
				$state['offset'] = 0;
			}
		}
		if ( ! isset( $state['plan'][ $state['i'] ] ) ) {
			$state = array( 'finished' => time(), 'result' => self::compute( $state ) );
		}
		update_option( self::STATE, $state, false );
		return self::report();
	}

	private static function collect( $text, $meta, array &$state ) {
		$text = str_replace( '\\/', '/', $text );
		if ( preg_match_all( '~[^\s"\'/<>()=,;|]+\.(?:jpe?g|png|gif|webp|avif|svg|bmp|ico|tiff?|heic)~iu', $text, $m ) || preg_match_all( '~[^\s"\'/<>()=,;|]+\.(?:jpe?g|png|gif|webp|avif|svg|bmp|ico|tiff?|heic)~i', $text, $m ) ) {
			foreach ( $m[0] as $file ) {
				$state['files'][ strtolower( rawurldecode( $file ) ) ] = 1;
			}
		}
		if ( preg_match_all( '~(?:wp-image-|attachment[_-]|"(?:id|ID|mediaId|image_id|imageId)"\s*:\s*"?|attachment_id=)(\d+)~', $text, $m ) ) {
			foreach ( $m[1] as $id ) {
				$state['ids'][ (int) $id ] = 1;
			}
		}
		if ( preg_match_all( '~ids?=\\\\?["\']([\d,\s]+)~', $text, $m ) ) {
			foreach ( $m[1] as $list ) {
				foreach ( wp_parse_id_list( $list ) as $id ) {
					$state['ids'][ $id ] = 1;
				}
			}
		}
		if ( $meta && preg_match_all( '~(?:^|\n|i:|"|,|:|\[)(\d{1,10})(?=$|\n|;|"|,|\]|\})~', $text, $m ) ) {
			foreach ( $m[1] as $id ) {
				$state['ids'][ (int) $id ] = 1;
			}
		}
	}

	private static function compute( array $state ) {
		global $wpdb;
		$out  = array();
		$quar = (array) get_option( self::QUAR, array() );
		foreach ( $wpdb->get_results( "SELECT ID, post_title, post_date FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'" ) as $a ) {
			$id = (int) $a->ID;
			if ( isset( $state['ids'][ $id ] ) || isset( $quar[ $id ] ) ) {
				continue;
			}
			$main = get_attached_file( $id );
			if ( ! $main || ! is_file( $main ) ) {
				continue;
			}
			$meta  = wp_get_attachment_metadata( $id );
			$names = array( wp_basename( $main ) );
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $s ) {
				$names[] = $s['file'] ?? '';
			}
			$names[] = $meta['original_image'] ?? '';
			$used    = false;
			foreach ( array_filter( $names ) as $name ) {
				$name = strtolower( $name );
				if ( isset( $state['files'][ $name ] ) || isset( $state['files'][ $name . '.webp' ] ) ) {
					$used = true;
					break;
				}
			}
			if ( ! $used ) {
				$size = 0;
				foreach ( self::all_files( $id ) as $f ) {
					$size += filesize( $f );
				}
				$out[ $id ] = $size;
			}
		}
		arsort( $out );
		return $out;
	}

	/** Tous les fichiers d'une image, versions WebP comprises. */
	private static function all_files( $id ) {
		$main = get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		$list = array( $main );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $s ) {
			if ( ! empty( $s['file'] ) ) {
				$list[] = dirname( $main ) . '/' . wp_basename( $s['file'] );
			}
		}
		if ( ! empty( $meta['original_image'] ) ) {
			$list[] = dirname( $main ) . '/' . wp_basename( $meta['original_image'] );
		}
		foreach ( $list as $f ) {
			$list[] = $f . '.webp';
		}
		return array_values( array_unique( array_filter( $list, 'is_file' ) ) );
	}

	public static function report() {
		$state = get_option( self::STATE );
		$out   = array( 'finished' => 0, 'progress' => 0, 'items' => array(), 'count' => 0, 'size' => 0, 'quarantine' => array() );
		if ( is_array( $state ) ) {
			$out['finished'] = (int) $state['finished'];
			$out['progress'] = $state['finished'] ? 100 : (int) round( 100 * $state['i'] / max( 1, count( $state['plan'] ) ) );
			$result          = (array) ( $state['result'] ?? array() );
			$out['count']    = count( $result );
			$out['size']     = array_sum( $result );
			foreach ( array_slice( $result, 0, 60, true ) as $id => $size ) {
				$out['items'][] = self::row( $id, $size );
			}
		}
		foreach ( (array) get_option( self::QUAR, array() ) as $id => $q ) {
			$out['quarantine'][] = array( 'id' => (int) $id, 'title' => get_the_title( $id ), 'size' => (int) $q['size'], 'time' => (int) $q['time'] );
		}
		return $out;
	}

	private static function row( $id, $size ) {
		return array( 'id' => (int) $id, 'title' => get_the_title( $id ), 'size' => (int) $size, 'date' => get_the_date( '', $id ), 'thumb' => (string) wp_get_attachment_image_url( $id, 'thumbnail' ), 'edit' => get_edit_post_link( $id, 'raw' ) );
	}

	private static function quarantine_dir() {
		return wp_upload_dir()['basedir'] . '/accelerateur-quarantaine';
	}

	public static function quarantine( array $ids ) {
		$state = get_option( self::STATE );
		$found = is_array( $state ) ? (array) ( $state['result'] ?? array() ) : array();
		$quar  = (array) get_option( self::QUAR, array() );
		$base  = trailingslashit( wp_normalize_path( wp_upload_dir()['basedir'] ) );
		$n     = 0;
		foreach ( array_map( 'intval', $ids ) as $id ) {
			// Seules les images signalées par la dernière analyse peuvent être déplacées.
			if ( ! isset( $found[ $id ] ) || isset( $quar[ $id ] ) ) {
				continue;
			}
			$moved = array();
			foreach ( self::all_files( $id ) as $file ) {
				$rel = str_replace( $base, '', wp_normalize_path( $file ) );
				$to  = self::quarantine_dir() . '/' . $rel;
				if ( $rel !== wp_normalize_path( $file ) && wp_mkdir_p( dirname( $to ) ) && @rename( $file, $to ) ) {
					$moved[] = $rel;
				}
			}
			if ( $moved ) {
				$quar[ $id ] = array( 'files' => $moved, 'size' => $found[ $id ], 'time' => time() );
				unset( $found[ $id ] );
				$n++;
			}
			update_option( self::QUAR, $quar, false );
		}
		$state['result'] = $found;
		update_option( self::STATE, $state, false );
		AWP_Cache::purge_all();
		return $n;
	}

	public static function restore( array $ids ) {
		$quar = (array) get_option( self::QUAR, array() );
		$base = wp_upload_dir()['basedir'];
		$n    = 0;
		foreach ( array_map( 'intval', $ids ) as $id ) {
			if ( ! isset( $quar[ $id ] ) ) {
				continue;
			}
			$left = array();
			foreach ( $quar[ $id ]['files'] as $rel ) {
				$from = self::quarantine_dir() . '/' . $rel;
				if ( is_file( $from ) && ( ! wp_mkdir_p( dirname( $base . '/' . $rel ) ) || ! @rename( $from, $base . '/' . $rel ) ) ) {
					$left[] = $rel;
				}
			}
			if ( $left ) {
				$quar[ $id ]['files'] = $left;
			} else {
				unset( $quar[ $id ] );
				$n++;
			}
		}
		update_option( self::QUAR, $quar, false );
		AWP_Cache::purge_all();
		return $n;
	}

	/** Suppression définitive, uniquement depuis la quarantaine. */
	public static function delete( array $ids ) {
		$quar = (array) get_option( self::QUAR, array() );
		$ids  = array_filter( array_map( 'intval', $ids ), function ( $id ) use ( $quar ) {
			return isset( $quar[ $id ] );
		} );
		self::restore( $ids );
		$left = (array) get_option( self::QUAR, array() );
		$n    = 0;
		foreach ( $ids as $id ) {
			if ( ! isset( $left[ $id ] ) ) {
				$n += wp_delete_attachment( $id, true ) ? 1 : 0;
			}
		}
		return $n;
	}
}
