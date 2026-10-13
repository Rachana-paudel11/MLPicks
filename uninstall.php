<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package DearContentica
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit; // Exit if accessed directly.
}

global $wpdb;

$dearc_table_name = $wpdb->prefix . 'dearc_related';

if ( is_multisite() ) {
	$dearc_blog_ids = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
	foreach ( $dearc_blog_ids as $dearc_blog_id ) {
		switch_to_blog( (int) $dearc_blog_id );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_related" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_clicks" );
		wp_clear_scheduled_hook( 'dearc_process_backfill_batch' );
		delete_option( 'dearc_backfill_state' );
		delete_option( 'dearc_settings' );
		delete_option( 'dearc_db_version' );
		$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_dearc_hand_picked' ) );
		restore_current_blog();
	}
} else {
	$wpdb->query( "DROP TABLE IF EXISTS {$dearc_table_name}" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_clicks" );
	wp_clear_scheduled_hook( 'dearc_process_backfill_batch' );
	delete_option( 'dearc_backfill_state' );
	delete_option( 'dearc_settings' );
	delete_option( 'dearc_db_version' );
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_dearc_hand_picked' ) );
}


