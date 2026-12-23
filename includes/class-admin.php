<?php
defined( 'ABSPATH' ) || exit;

/** Menu et écran d'administration. */
class AWP_Admin {

	public static function init() {
		add_action( 'admin_menu', function () {
			$hook = add_menu_page( 'Accélérateur WP', 'Accélérateur', 'manage_options', 'accelerateur-wp', array( __CLASS__, 'page' ), 'dashicons-performance', 81 );
			add_action( 'admin_enqueue_scripts', function ( $current ) use ( $hook ) {
				if ( $current !== $hook ) {
					return;
				}
				wp_enqueue_style( 'awp-admin', AWP_URL . 'assets/admin.css', array(), AWP_VERSION );
				wp_enqueue_script( 'awp-admin', AWP_URL . 'assets/admin.js', array( 'wp-api-fetch' ), AWP_VERSION, true );
				wp_add_inline_script( 'awp-admin', 'window.awpConfig=' . wp_json_encode( array( 'home' => home_url( '/' ) ) ) . ';', 'before' );
			} );
		} );
		add_action( 'admin_bar_menu', function ( $bar ) {
			if ( current_user_can( 'manage_options' ) && AWP_Settings::get( 'page_cache' ) ) {
				$bar->add_node( array( 'id' => 'awp-purge', 'title' => 'Vider le cache', 'href' => wp_nonce_url( admin_url( 'admin-post.php?action=awp_purge' ), 'awp_purge' ) ) );
			}
		}, 90 );
		add_action( 'admin_post_awp_purge', function () {
			check_admin_referer( 'awp_purge' );
			if ( current_user_can( 'manage_options' ) ) {
				AWP_Cache::purge_all();
			}
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
			exit;
		} );
		add_filter( 'plugin_action_links_' . plugin_basename( AWP_FILE ), function ( $links ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=accelerateur-wp' ) ) . '">Ouvrir</a>' );
			return $links;
		} );
		add_action( 'admin_notices', function () {
			if ( ! current_user_can( 'manage_options' ) || ! AWP_Settings::get( 'page_cache' ) ) {
				return;
			}
			if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE || false === strpos( AWP_Compat::dropin(), AWP_Cache::MARK ) ) {
				echo '<div class="notice notice-warning"><p>Accélérateur WP : le cache de pages ne fonctionne plus, une autre extension a sans doute modifié sa configuration. Désactivez puis réactivez « Cache de pages » dans ses réglages.</p></div>';
			}
		} );
	}

	public static function page() {
		echo '<div class="wrap awp-wrap"><h1 class="screen-reader-text">Accélérateur WP</h1><div id="awp-app"><p>Chargement…</p></div><noscript>Cet écran a besoin de JavaScript.</noscript></div>';
	}
}
