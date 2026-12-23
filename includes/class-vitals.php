<?php
defined( 'ABSPATH' ) || exit;

/** Vitesse ressentie par les vrais visiteurs, et historique des mesures. */
class AWP_Vitals {

	const HISTORY = 'awp_history';

	/** métrique => [pas d'un intervalle, nombre d'intervalles, seuil bon, seuil mauvais] */
	private static function metrics() {
		return array(
			'LCP'  => array( 100, 120, 2500, 4000 ),
			'INP'  => array( 20, 100, 200, 500 ),
			'CLS'  => array( 0.01, 100, 0.1, 0.25 ),
			'TTFB' => array( 50, 120, 800, 1800 ),
		);
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'awp_vitals';
	}

	public static function install() {
		if ( '1' === get_option( 'awp_vitals_db' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( 'CREATE TABLE ' . self::table() . " (
			day date NOT NULL,
			path varchar(150) NOT NULL,
			device char(1) NOT NULL,
			metric varchar(4) NOT NULL,
			bucket smallint(5) unsigned NOT NULL,
			n int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (day,path,device,metric,bucket)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'awp_vitals_db', '1' );
	}

	public static function init() {
		if ( ! is_admin() && AWP_Settings::get( 'rum' ) ) {
			add_action( 'wp_footer', array( __CLASS__, 'script' ), 99 );
		}
	}

	public static function script() {
		if ( is_user_logged_in() || AWP_Frontend::is_editor() || AWP_Frontend::is_off() || is_404() ) {
			return;
		}
		$conf = array( 'u' => rest_url( 'awp/v1/vitals' ), 's' => (int) AWP_Settings::get( 'rum_sample' ) );
		echo '<script data-awp-no-delay>window.awpRum=' . wp_json_encode( $conf ) . ';' . trim( (string) file_get_contents( AWP_DIR . 'assets/rum.js' ) ) . "</script>\n"; // phpcs:ignore
	}

	/** Reçoit une mesure anonyme. Les valeurs sont regroupées par intervalle, jamais gardées une à une. */
	public static function collect( WP_REST_Request $request ) {
		global $wpdb;
		$empty = new WP_REST_Response( null, 204 );
		$body  = $request->get_body();
		if ( ! AWP_Settings::get( 'rum' ) || strlen( $body ) > 1000 ) {
			return $empty;
		}
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! is_string( $data['p'] ?? null ) || ! preg_match( '#^/[^\s<>"\']{0,149}$#', $data['p'] ) ) {
			return $empty;
		}
		$day   = wp_date( 'Y-m-d' );
		$table = self::table();
		$known = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $table WHERE day = %s AND path = %s LIMIT 1", $day, $data['p'] ) );
		if ( ! $known && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT path) FROM $table WHERE day = %s", $day ) ) >= 200 ) {
			return $empty; // Borne la taille de la table, même en cas d'envois abusifs.
		}
		foreach ( self::metrics() as $name => $def ) {
			$value = $data['m'][ $name ] ?? null;
			if ( ! is_numeric( $value ) || $value < 0 ) {
				continue;
			}
			$bucket = (int) min( $def[1], floor( $value / $def[0] ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO $table (day,path,device,metric,bucket,n) VALUES (%s,%s,%s,%s,%d,1) ON DUPLICATE KEY UPDATE n = n + 1", $day, $data['p'], empty( $data['d'] ) ? 'd' : 'm', $name, $bucket ) );
		}
		return $empty;
	}

	public static function prune() {
		if ( '1' === get_option( 'awp_vitals_db' ) ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE day < %s', wp_date( 'Y-m-d', time() - 90 * DAY_IN_SECONDS ) ) );
		}
	}

	/** Valeur que 75 % des visites ne dépassent pas : c'est celle que Google retient. */
	private static function p75( array $buckets, $step ) {
		ksort( $buckets );
		$goal = array_sum( $buckets ) * 0.75;
		$run  = 0;
		foreach ( $buckets as $b => $n ) {
			$run += $n;
			if ( $run >= $goal ) {
				return round( ( $b + 1 ) * $step, 3 );
			}
		}
		return null;
	}

	private static function rate( $metric, $value ) {
		$d = self::metrics()[ $metric ];
		return null === $value ? '' : ( $value <= $d[2] ? 'good' : ( $value <= $d[3] ? 'warn' : 'bad' ) );
	}

	public static function report( $days = 28 ) {
		global $wpdb;
		$out = array( 'enabled' => (bool) AWP_Settings::get( 'rum' ), 'all' => array(), 'pages' => array(), 'daily' => array(), 'days' => $days );
		if ( '1' !== get_option( 'awp_vitals_db' ) ) {
			return $out;
		}
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT day, path, device, metric, bucket, n FROM ' . self::table() . ' WHERE day >= %s', wp_date( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ) );
		$all   = array();
		$pages = array();
		$daily = array();
		foreach ( $rows as $r ) {
			$b = (int) $r->bucket;
			$n = (int) $r->n;
			$all[ $r->device ][ $r->metric ][ $b ]  = ( $all[ $r->device ][ $r->metric ][ $b ] ?? 0 ) + $n;
			$pages[ $r->path ][ $r->metric ][ $b ]  = ( $pages[ $r->path ][ $r->metric ][ $b ] ?? 0 ) + $n;
			$daily[ $r->day ][ $r->metric ][ $b ]   = ( $daily[ $r->day ][ $r->metric ][ $b ] ?? 0 ) + $n;
		}
		$sum = function ( array $set ) {
			$o = array();
			foreach ( self::metrics() as $m => $def ) {
				$v       = isset( $set[ $m ] ) ? self::p75( $set[ $m ], $def[0] ) : null;
				$o[ $m ] = array( 'value' => $v, 'rate' => self::rate( $m, $v ), 'n' => array_sum( $set[ $m ] ?? array() ) );
			}
			return $o;
		};
		foreach ( $all as $device => $set ) {
			$out['all'][ $device ] = $sum( $set );
		}
		foreach ( $pages as $path => $set ) {
			$out['pages'][] = array( 'path' => $path ) + $sum( $set );
		}
		usort( $out['pages'], function ( $a, $b ) {
			return $b['LCP']['n'] - $a['LCP']['n'];
		} );
		$out['pages'] = array_slice( $out['pages'], 0, 30 );
		ksort( $daily );
		foreach ( $daily as $day => $set ) {
			$out['daily'][] = array( 'day' => $day ) + $sum( $set );
		}
		return $out;
	}

	/* ----- Historique des mesures lancées par l'utilisateur ----- */

	public static function save( $kind, $url, array $values ) {
		$list   = (array) get_option( self::HISTORY, array() );
		$list[] = array( 'time' => time(), 'kind' => $kind, 'url' => $url, 'values' => $values );
		update_option( self::HISTORY, array_slice( $list, -100 ), false );
	}

	public static function history() {
		return array_reverse( (array) get_option( self::HISTORY, array() ) );
	}
}
