<?php
defined( 'ABSPATH' ) || exit;

/** Nettoyage par petits lots, tables, options chargées à chaque page, tâches planifiées. */
class AWP_Database {

	public static function init() {
		add_filter( 'cron_schedules', function ( $list ) {
			$list['weekly'] = $list['weekly'] ?? array( 'interval' => WEEK_IN_SECONDS, 'display' => 'Chaque semaine' );
			return $list;
		} );
		add_action( 'awp_clean', array( __CLASS__, 'run_scheduled' ) );
		add_action( 'awp_daily', function () {
			AWP_Util::empty_dir( AWP_CACHE_DIR . '/min', 30 * DAY_IN_SECONDS );
			AWP_Util::empty_dir( AWP_CACHE_DIR . '/pages', WEEK_IN_SECONDS );
			AWP_Vitals::prune();
			AWP_Profiler::remove_probe();
		} );
	}

	public static function reschedule() {
		$freq = AWP_Settings::get( 'auto_clean' );
		$now  = wp_get_schedule( 'awp_clean' );
		if ( 'never' === $freq ) {
			wp_clear_scheduled_hook( 'awp_clean' );
		} elseif ( $now !== $freq ) {
			wp_clear_scheduled_hook( 'awp_clean' );
			wp_schedule_event( strtotime( 'tomorrow 03:30' ), $freq, 'awp_clean' );
		}
		if ( ! wp_next_scheduled( 'awp_daily' ) ) {
			wp_schedule_event( strtotime( 'tomorrow 04:00' ), 'daily', 'awp_daily' );
		}
	}

	public static function task_labels() {
		return wp_list_pluck( self::tasks(), 'label' );
	}

	public static function tasks() {
		return array(
			'revisions'    => array( 'label' => 'Anciennes révisions', 'help' => 'Garde les plus récentes de chaque page, selon la limite choisie.' ),
			'auto_drafts'  => array( 'label' => 'Brouillons automatiques', 'help' => 'Créés par WordPress il y a plus de 7 jours et jamais enregistrés.' ),
			'trash_posts'  => array( 'label' => 'Contenus dans la corbeille', 'help' => 'Pages, articles et modèles déjà mis à la corbeille.' ),
			'spam'         => array( 'label' => 'Commentaires indésirables', 'help' => 'Commentaires marqués comme spam ou mis à la corbeille.' ),
			'transients'   => array( 'label' => 'Données temporaires expirées', 'help' => 'Déjà périmées, sans effet sur le site.' ),
			'orphan_meta'  => array( 'label' => 'Données orphelines', 'help' => 'Informations liées à des contenus ou commentaires qui n\'existent plus.' ),
			'oembed'       => array( 'label' => 'Aperçus de contenus intégrés', 'help' => 'WordPress les recrée au besoin.' ),
			'scheduler'    => array( 'label' => 'Historique des tâches terminées', 'help' => 'Journal de WooCommerce et d\'autres extensions, de plus de 30 jours.' ),
		);
	}

	private static function has_table( $table ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/** Révisions au-delà de la limite, sans fonction SQL récente pour rester compatible. */
	private static function old_revisions( $limit ) {
		global $wpdb;
		$keep = (int) AWP_Settings::get( 'keep_revisions' );
		$out  = array();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_parent, COUNT(*) n FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_name NOT LIKE %s GROUP BY post_parent HAVING n > %d", '%autosave%', $keep ) );
		foreach ( $rows as $row ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_name NOT LIKE %s AND post_parent = %d ORDER BY post_date DESC, ID DESC LIMIT %d, 10000", '%autosave%', $row->post_parent, $keep ) );
			$out = array_merge( $out, $ids );
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return array_slice( $out, 0, $limit );
	}

	public static function count( $task ) {
		global $wpdb;
		switch ( $task ) {
			case 'revisions':
				return count( self::old_revisions( 100000 ) );
			case 'auto_drafts':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_modified < %s", self::days_ago( 7 ) ) );
			case 'trash_posts':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'" );
			case 'spam':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved IN ('spam','trash')" );
			case 'transients':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s ) AND option_value < %d", $wpdb->esc_like( '_transient_timeout_' ) . '%', $wpdb->esc_like( '_site_transient_timeout_' ) . '%', time() ) );
			case 'orphan_meta':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.ID IS NULL" )
					+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->commentmeta} m LEFT JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_ID IS NULL" );
			case 'oembed':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_oembed_' ) . '%' ) );
			case 'scheduler':
				if ( ! self::has_table( $wpdb->prefix . 'actionscheduler_actions' ) ) {
					return 0;
				}
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE status IN ('complete','canceled') AND scheduled_date_gmt < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		}
		return 0;
	}

	private static function days_ago( $days ) {
		return wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	/** Traite un lot pendant quelques secondes. Renvoie le nombre supprimé et ce qu'il reste. */
	public static function clean( $task, $seconds = 8 ) {
		global $wpdb;
		$end     = microtime( true ) + $seconds;
		$deleted = 0;
		do {
			$step = 0;
			switch ( $task ) {
				case 'revisions':
					foreach ( self::old_revisions( 50 ) as $id ) {
						$step += wp_delete_post_revision( (int) $id ) ? 1 : 0;
					}
					break;
				case 'auto_drafts':
				case 'trash_posts':
					$ids = 'auto_drafts' === $task
						? $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_modified < %s LIMIT 25", self::days_ago( 7 ) ) )
						: $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash' LIMIT 25" );
					foreach ( $ids as $id ) {
						$step += wp_delete_post( (int) $id, true ) ? 1 : 0;
					}
					break;
				case 'spam':
					foreach ( $wpdb->get_col( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved IN ('spam','trash') LIMIT 50" ) as $id ) {
						$step += wp_delete_comment( (int) $id, true ) ? 1 : 0;
					}
					break;
				case 'transients':
					$deleted += self::count( 'transients' );
					delete_expired_transients( true );
					break;
				case 'orphan_meta':
					$step += (int) $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ( SELECT meta_id FROM ( SELECT m.meta_id FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.ID IS NULL LIMIT 1000 ) t )" );
					$step += (int) $wpdb->query( "DELETE FROM {$wpdb->commentmeta} WHERE meta_id IN ( SELECT meta_id FROM ( SELECT m.meta_id FROM {$wpdb->commentmeta} m LEFT JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_ID IS NULL LIMIT 1000 ) t )" );
					break;
				case 'oembed':
					$step += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT 1000", $wpdb->esc_like( '_oembed_' ) . '%' ) );
					break;
				case 'scheduler':
					if ( self::has_table( $wpdb->prefix . 'actionscheduler_actions' ) ) {
						$ids = $wpdb->get_col( $wpdb->prepare( "SELECT action_id FROM {$wpdb->prefix}actionscheduler_actions WHERE status IN ('complete','canceled') AND scheduled_date_gmt < %s LIMIT 500", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
						if ( $ids ) {
							$in = implode( ',', array_map( 'intval', $ids ) );
							if ( self::has_table( $wpdb->prefix . 'actionscheduler_logs' ) ) {
								$wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_logs WHERE action_id IN ($in)" );
							}
							$step += (int) $wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id IN ($in)" );
						}
					}
					break;
			}
			$deleted += $step;
		} while ( $step > 0 && microtime( true ) < $end );
		if ( $deleted && in_array( $task, array( 'oembed', 'orphan_meta' ), true ) ) {
			wp_cache_flush();
		}
		// « step » nul : plus rien ne se supprime, même s'il reste des éléments protégés.
		return array( 'deleted' => $deleted, 'left' => $step > 0 ? self::count( $task ) : 0 );
	}

	public static function run_scheduled() {
		foreach ( (array) AWP_Settings::get( 'auto_tasks' ) as $task ) {
			self::clean( $task, 20 );
		}
		update_option( 'awp_last_clean', time(), false );
	}

	/* ----- Tables ----- */

	public static function tables() {
		global $wpdb;
		$core = array_merge( $wpdb->tables( 'all' ), array() );
		$out  = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A ) as $t ) {
			if ( empty( $t['Engine'] ) ) {
				continue; // Vue ou table illisible.
			}
			$out[] = array(
				'name'   => $t['Name'],
				'rows'   => (int) $t['Rows'],
				'size'   => (int) $t['Data_length'] + (int) $t['Index_length'],
				'free'   => (int) $t['Data_free'],
				'engine' => $t['Engine'],
				'core'   => in_array( $t['Name'], $core, true ),
			);
		}
		usort( $out, function ( $a, $b ) {
			return $b['size'] - $a['size'];
		} );
		return $out;
	}

	public static function table_action( $name, $action ) {
		global $wpdb;
		if ( ! in_array( $name, wp_list_pluck( self::tables(), 'name' ), true ) ) {
			return new WP_Error( 'awp_table', 'Table inconnue.', array( 'status' => 400 ) );
		}
		$sql = 'innodb' === $action ? "ALTER TABLE `$name` ENGINE=InnoDB" : "OPTIMIZE TABLE `$name`";
		$res = 'innodb' === $action ? $wpdb->query( $sql ) : $wpdb->get_results( $sql );
		if ( false === $res || $wpdb->last_error ) {
			return new WP_Error( 'awp_table', 'La base de données a refusé l\'opération : ' . $wpdb->last_error, array( 'status' => 500 ) );
		}
		return true;
	}

	/* ----- Options chargées à chaque page ----- */

	private static function protected_option( $name ) {
		global $wpdb;
		$fixed = array( 'siteurl', 'home', 'blogname', 'active_plugins', 'template', 'stylesheet', 'cron', 'rewrite_rules', 'permalink_structure', 'sidebars_widgets', 'WPLANG', $wpdb->prefix . 'user_roles', 'blog_charset', 'timezone_string', 'elementor_active_kit' );
		return in_array( $name, $fixed, true ) || 0 === strpos( $name, 'awp_' ) || 0 === strpos( $name, 'theme_mods_' ) || 0 === strpos( $name, 'widget_' );
	}

	private static function autoload_in() {
		return "'" . implode( "','", array_map( 'esc_sql', wp_autoload_values_to_autoload() ) ) . "'";
	}

	public static function autoload_total() {
		global $wpdb;
		$row = $wpdb->get_row( "SELECT COUNT(*) n, SUM(LENGTH(option_value)) s FROM {$wpdb->options} WHERE autoload IN (" . self::autoload_in() . ')' );
		return array( 'count' => (int) $row->n, 'size' => (int) $row->s );
	}

	public static function autoload_list() {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT option_name name, LENGTH(option_value) size FROM {$wpdb->options} WHERE autoload IN (" . self::autoload_in() . ') ORDER BY size DESC LIMIT 25', ARRAY_A );
		$off  = (array) get_option( 'awp_autoload_off', array() );
		foreach ( $rows as &$row ) {
			$row['size']      = (int) $row['size'];
			$row['on']        = true;
			$row['protected'] = self::protected_option( $row['name'] );
		}
		unset( $row );
		foreach ( $off as $name => $size ) {
			$rows[] = array( 'name' => (string) $name, 'size' => (int) $size, 'on' => false, 'protected' => false );
		}
		return $rows;
	}

	/** Ne supprime rien : l'option reste lue normalement quand une extension la demande. */
	public static function set_autoload( $name, $on ) {
		global $wpdb;
		$size = $wpdb->get_var( $wpdb->prepare( "SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null === $size || ( ! $on && self::protected_option( $name ) ) ) {
			return new WP_Error( 'awp_option', 'Cette option ne peut pas être modifiée.', array( 'status' => 400 ) );
		}
		wp_set_option_autoload( $name, (bool) $on );
		$off = (array) get_option( 'awp_autoload_off', array() );
		unset( $off[ $name ] );
		if ( ! $on ) {
			$off[ $name ] = (int) $size;
		}
		update_option( 'awp_autoload_off', $off, false );
		return true;
	}

	public static function overview() {
		$tasks = array();
		foreach ( self::tasks() as $key => $def ) {
			$tasks[] = array( 'key' => $key, 'count' => self::count( $key ) ) + $def;
		}
		$tables = self::tables();
		return array(
			'tasks'    => $tasks,
			'tables'   => $tables,
			'size'     => array_sum( wp_list_pluck( $tables, 'size' ) ),
			'autoload' => self::autoload_total(),
			'options'  => self::autoload_list(),
			'last'     => (int) get_option( 'awp_last_clean' ),
			'next'     => (int) wp_next_scheduled( 'awp_clean' ),
		);
	}
}
