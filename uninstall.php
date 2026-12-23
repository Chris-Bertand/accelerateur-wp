<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Les images en quarantaine reviennent à leur place avant de perdre leur trace.
$awp_uploads = wp_upload_dir()['basedir'];
foreach ( (array) get_option( 'awp_quarantine', array() ) as $awp_entry ) {
	foreach ( (array) ( $awp_entry['files'] ?? array() ) as $awp_rel ) {
		$awp_from = $awp_uploads . '/accelerateur-quarantaine/' . $awp_rel;
		if ( is_file( $awp_from ) ) {
			wp_mkdir_p( dirname( $awp_uploads . '/' . $awp_rel ) );
			@rename( $awp_from, $awp_uploads . '/' . $awp_rel );
		}
	}
}

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}awp_vitals" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'awp\\_%'" );
delete_post_meta_by_key( '_awp_webp' );
wp_cache_flush();
