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

if ( is_multisite() ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Needed for uninstallation cleanup.
	$dearc_blog_ids = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
	foreach ( $dearc_blog_ids as $dearc_blog_id ) {
		switch_to_blog( (int) $dearc_blog_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_related" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_clicks" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_views" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_vectors" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_transitions" );
		wp_unschedule_hook( 'dearc_process_backfill_batch' );
		wp_unschedule_hook( 'dearc_process_vector_backfill_batch' );
		wp_unschedule_hook( 'dearc_compute_related' );
		wp_unschedule_hook( 'dearc_compute_vector' );
		wp_unschedule_hook( 'dearc_nightly_views_rollup' );
		delete_transient( 'dearc_click_ratelimit_bucket' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient cleanup on uninstall.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_dearc_rl_%' OR option_name LIKE '_transient_timeout_dearc_rl_%'" );
		delete_option( 'dearc_backfill_state' );
		delete_option( 'dearc_vector_backfill_state' );
		delete_option( 'dearc_global_idf_cache' );
		delete_option( 'dearc_idf_last_post_count' );
		delete_option( 'dearc_settings' );
		delete_option( 'dearc_db_version' );
		delete_option( 'dearc_discovery_cache_salt' );
		delete_option( 'dearc_ml_model' );
		delete_option( 'dearc_ml_model_meta' );
		wp_unschedule_hook( 'dearc_train_ml_model' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient cleanup on uninstall.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_dearc_rec_%' OR option_name LIKE '_transient_timeout_dearc_rec_%'" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient cleanup on uninstall.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_dearc_mr_%' OR option_name LIKE '_transient_timeout_dearc_mr_%'" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient cleanup on uninstall.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_dearc_vw_%' OR option_name LIKE '_transient_timeout_dearc_vw_%'" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bulk meta cleanup on uninstall.
		$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_dearc_hand_picked' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bulk meta cleanup on uninstall.
		$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_dearc_hide' ) );
		restore_current_blog();
	}
} else {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_related" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_clicks" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_views" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_vectors" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops plugin custom table on uninstall.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dearc_transitions" );
	wp_unschedule_hook( 'dearc_process_backfill_batch' );
	wp_unschedule_hook( 'dearc_process_vector_backfill_batch' );
	wp_unschedule_hook( 'dearc_compute_related' );
	wp_unschedule_hook( 'dearc_compute_vector' );
	wp_unschedule_hook( 'dearc_nightly_views_rollup' );
	delete_transient( 'dearc_click_ratelimit_bucket' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient cleanup on uninstall.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_dearc_rl_%' OR option_name LIKE '_transient_timeout_dearc_rl_%'" );
	delete_option( 'dearc_backfill_state' );
	delete_option( 'dearc_vector_backfill_state' );
	delete_option( 'dearc_global_idf_cache' );
	delete_option( 'dearc_idf_last_post_count' );
	delete_option( 'dearc_settings' );
	delete_option( 'dearc_db_version' );
	delete_option( 'dearc_discovery_cache_salt' );
	delete_option( 'dearc_ml_model' );
	delete_option( 'dearc_ml_model_meta' );
	wp_unschedule_hook( 'dearc_train_ml_model' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient cleanup on uninstall.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_dearc_rec_%' OR option_name LIKE '_transient_timeout_dearc_rec_%'" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient cleanup on uninstall.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_dearc_mr_%' OR option_name LIKE '_transient_timeout_dearc_mr_%'" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient cleanup on uninstall.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_dearc_vw_%' OR option_name LIKE '_transient_timeout_dearc_vw_%'" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bulk meta cleanup on uninstall.
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_dearc_hand_picked' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bulk meta cleanup on uninstall.
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_dearc_hide' ) );
}
