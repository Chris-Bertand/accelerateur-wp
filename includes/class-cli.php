<?php
defined( 'ABSPATH' ) || exit;

/** Commandes : wp accelerateur audit|purge|nettoyer|extensions */
class AWP_CLI {

	/** Lance l'audit et affiche les points à corriger. */
	public function audit() {
		$a = AWP_Audit::run();
		WP_CLI::log( 'Note : ' . $a['score'] . '/100' );
		foreach ( $a['items'] as $i ) {
			WP_CLI::log( sprintf( '[%s] %s : %s (%s)', $i['status'], $i['cat'], $i['label'], $i['value'] ) );
		}
	}

	/** Vide le cache. */
	public function purge() {
		AWP_Cache::purge_all();
		WP_CLI::success( 'Cache vidé.' );
	}

	/** Nettoie la base. Exemple : wp accelerateur nettoyer revisions */
	public function nettoyer( $args ) {
		$task = $args[0] ?? '';
		if ( ! isset( AWP_Database::tasks()[ $task ] ) ) {
			WP_CLI::error( 'Tâches possibles : ' . implode( ', ', array_keys( AWP_Database::tasks() ) ) );
		}
		$total = 0;
		do {
			$r      = AWP_Database::clean( $task );
			$total += $r['deleted'];
		} while ( $r['left'] > 0 && $r['deleted'] > 0 );
		WP_CLI::success( $total . ' éléments supprimés.' );
	}

	/** Mesure les extensions. Exemple : wp accelerateur extensions https://exemple.fr/ */
	public function extensions( $args ) {
		$r = AWP_Profiler::run( AWP_Util::own_url( $args[0] ?? '' ) );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI\Utils\format_items( 'table', $r['rows'], array( 'name', 'level', 'ms', 'share', 'queries', 'http_ms', 'files', 'gz' ) );
	}
}
