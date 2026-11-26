<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package MLPicks
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit; // Exit if accessed directly.
}

global $wpdb;

/**
 * Clean up all plugin-owned database tables, options, transients, crons, and post meta for one blog.
 *
 * @return void
 */
function mlpicks_uninstall_blog(): void {
	global $wpdb;

	// 1. Drop plugin custom database tables.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mlpicks_related" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mlpicks_clicks" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mlpicks_views" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mlpicks_vectors" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mlpicks_transitions" );

	// 2. Clear all scheduled WP-Cron hooks.
	wp_unschedule_hook( 'mlpicks_process_backfill_batch' );
	wp_unschedule_hook( 'mlpicks_process_vector_backfill_batch' );
	wp_unschedule_hook( 'mlpicks_compute_related' );
	wp_unschedule_hook( 'mlpicks_compute_vector' );
	wp_unschedule_hook( 'mlpicks_nightly_views_rollup' );
	wp_unschedule_hook( 'mlpicks_train_ml_model' );
	wp_unschedule_hook( 'mlpicks_cron_train_model' );
	wp_unschedule_hook( 'mlpicks_refresh_reciprocal_matches' );
	wp_unschedule_hook( 'mlpicks_refresh_global_idf_cron' );

	// 3. Delete exact plugin-owned options.
	delete_option( 'mlpicks_settings' );
	delete_option( 'mlpicks_db_version' );
	delete_option( 'mlpicks_discovery_cache_salt' );
	delete_option( 'mlpicks_backfill_state' );
	delete_option( 'mlpicks_vector_backfill_state' );
	delete_option( 'mlpicks_global_idf_cache' );
	delete_option( 'mlpicks_idf_generation' );
	delete_option( 'mlpicks_idf_last_post_count' );
	delete_option( 'mlpicks_ml_model' );
	delete_option( 'mlpicks_ml_model_meta' );
	delete_option( 'mlpicks_comp_weights' );
	delete_option( 'mlpicks_comp_weights_version' );

	// 4. Delete plugin transients using properly escaped LIKE wildcards (prevents wildcards matching arbitrary options).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_mlpicks\_%' OR option_name LIKE '\_transient\_timeout\_mlpicks\_%'" );

	// 5. Delete per-post editorial metadata.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_mlpicks_hand_picked' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_mlpicks_hide' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove saved recommendation dismissals.
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_mlpicks_dismissed_recommendations' ) );
}

if ( is_multisite() ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$mlpicks_blog_ids = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
	if ( ! empty( $mlpicks_blog_ids ) ) {
		foreach ( $mlpicks_blog_ids as $mlpicks_blog_id ) {
			switch_to_blog( (int) $mlpicks_blog_id );
			mlpicks_uninstall_blog();
			restore_current_blog();
		}
	}
} else {
	mlpicks_uninstall_blog();
}
