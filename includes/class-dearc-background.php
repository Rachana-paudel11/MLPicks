<?php
/**
 * Background computation, WP-Cron runners, and lifecycle handlers.
 *
 * @package DearContentica
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! function_exists( 'dearc_get_enabled_post_types' ) ) {
	/**
	 * Returns enabled post types for related content matching.
	 *
	 * @return string[] Array of post type slugs.
	 */
	function dearc_get_enabled_post_types(): array {
		$settings   = function_exists( 'dearc_get_settings' ) ? dearc_get_settings() : array();
		$configured = ! empty( $settings['enabled_post_types'] ) ? $settings['enabled_post_types'] : array( 'post' );
		$post_types = apply_filters( 'dearc_post_types', $configured );
		return is_array( $post_types ) ? array_values( array_unique( array_map( 'sanitize_key', $post_types ) ) ) : array( 'post' );
	}
}

/**
 * Hooked to transition_post_status to schedule background matching or clean up unpublishing.
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Old post status.
 * @param WP_Post $post       Post object.
 * @return void
 */
function dearc_handle_post_status_transition( string $new_status, string $old_status, $post ): void {
	if ( ! ( $post instanceof WP_Post ) ) {
		return;
	}

	$post_id = (int) $post->ID;

	// Skip revisions and autosaves.
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
		return;
	}

	// Verify post type is enabled.
	if ( ! in_array( $post->post_type, dearc_get_enabled_post_types(), true ) ) {
		return;
	}

	if ( 'publish' === $new_status ) {
		// Published or updated: schedule background calculation if not already scheduled.
		if ( ! wp_next_scheduled( 'dearc_compute_related', array( $post_id ) ) ) {
			wp_schedule_single_event( time(), 'dearc_compute_related', array( $post_id ) );
		}
		dearc_invalidate_discovery_cache();
	} elseif ( 'publish' === $old_status && 'publish' !== $new_status ) {
		// Unpublished or moved to draft/trash: clear cron and remove saved relationships.
		wp_clear_scheduled_hook( 'dearc_compute_related', array( $post_id ) );
		dearc_delete_post_related_rows( $post_id );
		dearc_invalidate_discovery_cache();
	}
}
add_action( 'transition_post_status', 'dearc_handle_post_status_transition', 10, 3 );

/**
 * Invalidate article discovery cached transient output.
 *
 * @return void
 */
function dearc_invalidate_discovery_cache(): void {
	$current_salt = (int) get_option( 'dearc_discovery_cache_salt', 1 );
	update_option( 'dearc_discovery_cache_salt', $current_salt + 1, false );
}

/**
 * Cleanup relationships when a post is permanently deleted.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function dearc_handle_post_deleted( int $post_id ): void {
	wp_clear_scheduled_hook( 'dearc_compute_related', array( $post_id ) );
	dearc_delete_post_related_rows( $post_id );
	dearc_invalidate_discovery_cache();
}
add_action( 'deleted_post', 'dearc_handle_post_deleted' );

/**
 * Cleanup relationships when a post is trashed.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function dearc_handle_post_trashed( int $post_id ): void {
	wp_clear_scheduled_hook( 'dearc_compute_related', array( $post_id ) );
	dearc_delete_post_related_rows( $post_id );
	dearc_invalidate_discovery_cache();
}
add_action( 'trash_post', 'dearc_handle_post_trashed' );

/**
 * Delete database rows where the given post is post_id or related_post_id.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function dearc_delete_post_related_rows( int $post_id ): void {
	if ( $post_id <= 0 ) {
		return;
	}

	global $wpdb;
	$table_name = $wpdb->prefix . 'dearc_related';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table operations.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$table_name} WHERE post_id = %d OR related_post_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$post_id,
			$post_id
		)
	);
}

/**
 * WP-Cron handler for calculating and saving related matches for a single post.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function dearc_cron_compute_related( int $post_id ): void {
	if ( $post_id <= 0 ) {
		return;
	}

	$post = get_post( $post_id );
	if ( ! $post || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
		dearc_delete_post_related_rows( $post_id );
		return;
	}

	if ( ! in_array( $post->post_type, dearc_get_enabled_post_types(), true ) ) {
		dearc_delete_post_related_rows( $post_id );
		return;
	}

	dearc_compute_and_save_matches( $post_id );
}
add_action( 'dearc_compute_related', 'dearc_cron_compute_related' );

/**
 * Run matcher for a post and replace its rows in the database.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function dearc_compute_and_save_matches( int $post_id ): void {
	if ( $post_id <= 0 ) {
		return;
	}

	global $wpdb;

	$matcher = new DearC_Matcher();
	$related = $matcher->get_related( $post_id, 10 );

	$table_name = $wpdb->prefix . 'dearc_related';

	// 1. Delete old rows where this post is the source post_id.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table operations.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$table_name} WHERE post_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$post_id
		)
	);

	if ( empty( $related ) ) {
		return;
	}

	// 2. Insert newly computed matches.
	$updated_at = current_time( 'mysql', true );
	foreach ( $related as $related_post_id => $score ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table operations.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name} (post_id, related_post_id, score, updated_at) VALUES (%d, %d, %f, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id,
				(int) $related_post_id,
				(float) $score,
				$updated_at
			)
		);
	}
}

/**
 * Start or resume the batch backfill process.
 *
 * @param bool $force_restart Whether to reset progress and restart from the beginning.
 * @return void
 */
function dearc_start_backfill( bool $force_restart = false ): void {
	$state = get_option( 'dearc_backfill_state', array() );

	if ( ! $force_restart && ! empty( $state['status'] ) && 'running' === $state['status'] ) {
		if ( ! wp_next_scheduled( 'dearc_process_backfill_batch' ) ) {
			wp_schedule_single_event( time(), 'dearc_process_backfill_batch' );
		}
		return;
	}

	$initial_state = array(
		'status'       => 'running',
		'last_post_id' => 0,
		'processed'    => 0,
		'updated_at'   => current_time( 'mysql', true ),
	);
	update_option( 'dearc_backfill_state', $initial_state, false );

	if ( ! wp_next_scheduled( 'dearc_process_backfill_batch' ) ) {
		wp_schedule_single_event( time(), 'dearc_process_backfill_batch' );
	}
}

/**
 * WP-Cron handler for processing a batch of 20 posts during backfill.
 * Resumes from last_post_id until all published posts of enabled post types are processed.
 *
 * @return void
 */
function dearc_cron_process_backfill_batch(): void {
	$state = get_option( 'dearc_backfill_state', array() );
	if ( empty( $state['status'] ) || 'running' !== $state['status'] ) {
		return;
	}

	$last_post_id  = (int) ( $state['last_post_id'] ?? 0 );
	$enabled_types = dearc_get_enabled_post_types();
	if ( empty( $enabled_types ) ) {
		$state['status']     = 'completed';
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( 'dearc_backfill_state', $state, false );
		return;
	}

	global $wpdb;

	$type_placeholders = implode( ',', array_fill( 0, count( $enabled_types ), '%s' ) );
	$query_params      = array_merge( $enabled_types, array( $last_post_id ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IN clause placeholders cannot be prepared.
	$sql = $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts} 
		WHERE post_status = 'publish' 
		AND post_password = '' 
		AND post_type IN ($type_placeholders) 
		AND ID > %d 
		ORDER BY ID ASC 
		LIMIT 20",
		...$query_params
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above.
	$post_ids = $wpdb->get_col( $sql );

	if ( empty( $post_ids ) ) {
		// Completed all published posts.
		$state['status']     = 'completed';
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( 'dearc_backfill_state', $state, false );
		return;
	}

	foreach ( $post_ids as $pid ) {
		$pid = (int) $pid;
		dearc_compute_and_save_matches( $pid );
		$state['last_post_id'] = $pid;
		$state['processed']    = ( (int) ( $state['processed'] ?? 0 ) ) + 1;
	}

	$state['updated_at'] = current_time( 'mysql', true );
	update_option( 'dearc_backfill_state', $state, false );

	if ( count( $post_ids ) < 20 ) {
		// Reached the end.
		$state['status'] = 'completed';
		update_option( 'dearc_backfill_state', $state, false );
	} else {
		// Schedule next batch.
		wp_schedule_single_event( time(), 'dearc_process_backfill_batch' );
	}
}
add_action( 'dearc_process_backfill_batch', 'dearc_cron_process_backfill_batch' );
