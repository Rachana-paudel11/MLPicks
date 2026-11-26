<?php
/**
 * Background computation, WP-Cron runners, and lifecycle handlers.
 *
 * @package MLPicks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! function_exists( 'mlpicks_get_enabled_post_types' ) ) {
	/**
	 * Returns enabled post types for related content matching.
	 *
	 * @return string[] Array of post type slugs.
	 */
	function mlpicks_get_enabled_post_types(): array {
		$settings   = function_exists( 'mlpicks_get_settings' ) ? mlpicks_get_settings() : array();
		$configured = ! empty( $settings['enabled_post_types'] ) ? $settings['enabled_post_types'] : array( 'post' );
		$post_types = apply_filters( 'mlpicks_post_types', $configured );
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
function mlpicks_handle_post_status_transition( string $new_status, string $old_status, $post ): void {
	if ( ! ( $post instanceof WP_Post ) ) {
		return;
	}

	$post_id = (int) $post->ID;

	// Skip revisions and autosaves.
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
		return;
	}

	// Verify post type is enabled.
	if ( ! in_array( $post->post_type, mlpicks_get_enabled_post_types(), true ) ) {
		return;
	}

	if ( 'publish' === $new_status ) {
		// Published or updated: schedule background calculation if not already scheduled.
		if ( ! wp_next_scheduled( 'mlpicks_compute_related', array( $post_id ) ) ) {
			wp_schedule_single_event( time(), 'mlpicks_compute_related', array( $post_id ) );
		}
		if ( ! wp_next_scheduled( 'mlpicks_compute_vector', array( $post_id ) ) ) {
			wp_schedule_single_event( time(), 'mlpicks_compute_vector', array( $post_id ) );
		}
		if ( ! wp_next_scheduled( 'mlpicks_refresh_reciprocal_matches', array( $post_id ) ) ) {
			wp_schedule_single_event( time(), 'mlpicks_refresh_reciprocal_matches', array( $post_id ) );
		}
		mlpicks_invalidate_discovery_cache();
	} elseif ( 'publish' === $old_status && 'publish' !== $new_status ) {
		// Unpublished or moved to draft/trash: clear cron and remove saved relationships, vector, and transitions.
		wp_clear_scheduled_hook( 'mlpicks_compute_related', array( $post_id ) );
		wp_clear_scheduled_hook( 'mlpicks_compute_vector', array( $post_id ) );
		mlpicks_delete_post_related_rows( $post_id );
		if ( function_exists( 'mlpicks_delete_post_vector' ) ) {
			mlpicks_delete_post_vector( $post_id );
		}
		if ( function_exists( 'mlpicks_delete_post_transitions' ) ) {
			mlpicks_delete_post_transitions( $post_id );
		}
		mlpicks_invalidate_discovery_cache();
	}
}
add_action( 'transition_post_status', 'mlpicks_handle_post_status_transition', 10, 3 );

/**
 * Invalidate article discovery cached transient output.
 *
 * @return void
 */
function mlpicks_invalidate_discovery_cache(): void {
	$current_salt = (int) get_option( 'mlpicks_discovery_cache_salt', 1 );
	update_option( 'mlpicks_discovery_cache_salt', $current_salt + 1, false );
}
add_action( 'update_option_mlpicks_settings', 'mlpicks_invalidate_discovery_cache', 10, 0 );

/**
 * Cleanup relationships when a post is permanently deleted.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function mlpicks_handle_post_deleted( int $post_id ): void {
	wp_clear_scheduled_hook( 'mlpicks_compute_related', array( $post_id ) );
	wp_clear_scheduled_hook( 'mlpicks_compute_vector', array( $post_id ) );
	mlpicks_delete_post_related_rows( $post_id );
	if ( function_exists( 'mlpicks_delete_post_vector' ) ) {
		mlpicks_delete_post_vector( $post_id );
	}
	if ( function_exists( 'mlpicks_delete_post_transitions' ) ) {
		mlpicks_delete_post_transitions( $post_id );
	}
	mlpicks_invalidate_discovery_cache();
}
add_action( 'deleted_post', 'mlpicks_handle_post_deleted' );

/**
 * Cleanup relationships when a post is trashed.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function mlpicks_handle_post_trashed( int $post_id ): void {
	wp_clear_scheduled_hook( 'mlpicks_compute_related', array( $post_id ) );
	wp_clear_scheduled_hook( 'mlpicks_compute_vector', array( $post_id ) );
	mlpicks_delete_post_related_rows( $post_id );
	if ( function_exists( 'mlpicks_delete_post_vector' ) ) {
		mlpicks_delete_post_vector( $post_id );
	}
	mlpicks_invalidate_discovery_cache();
}
add_action( 'trash_post', 'mlpicks_handle_post_trashed' );

/**
 * Delete database rows where the given post is post_id or related_post_id.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function mlpicks_delete_post_related_rows( int $post_id ): void {
	if ( $post_id <= 0 ) {
		return;
	}

	global $wpdb;
	$table_name = $wpdb->prefix . 'mlpicks_related';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$wpdb->query(
		$wpdb->prepare(
			'DELETE FROM %i WHERE post_id = %d OR related_post_id = %d',
			$table_name,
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
function mlpicks_cron_compute_related( int $post_id ): void {
	if ( $post_id <= 0 ) {
		return;
	}

	$post = get_post( $post_id );
	if ( ! $post || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
		mlpicks_delete_post_related_rows( $post_id );
		return;
	}

	if ( ! in_array( $post->post_type, mlpicks_get_enabled_post_types(), true ) ) {
		mlpicks_delete_post_related_rows( $post_id );
		return;
	}

	mlpicks_compute_and_save_matches( $post_id );
}
add_action( 'mlpicks_compute_related', 'mlpicks_cron_compute_related' );

/**
 * WP-Cron handler for refreshing candidate older articles when a new article is published.
 * Ensures a newly published article can appear on related older articles without manual resaves.
 *
 * @param int $post_id Post ID of the newly published article.
 * @return void
 */
function mlpicks_cron_refresh_reciprocal_matches( int $post_id ): void {
	if ( $post_id <= 0 ) {
		return;
	}
	$categories = wp_get_post_categories( $post_id );
	if ( empty( $categories ) ) {
		return;
	}
	$related_sources = get_posts(
		array(
			'post_type'      => get_post_type( $post_id ) ?: 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 5,
			'post__not_in'   => array( $post_id ),
			'category__in'   => $categories,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		)
	);
	if ( ! empty( $related_sources ) ) {
		foreach ( $related_sources as $src_id ) {
			$src_id = (int) $src_id;
			if ( $src_id > 0 && ! wp_next_scheduled( 'mlpicks_compute_related', array( $src_id ) ) ) {
				wp_schedule_single_event( time(), 'mlpicks_compute_related', array( $src_id ) );
			}
		}
	}
}
add_action( 'mlpicks_refresh_reciprocal_matches', 'mlpicks_cron_refresh_reciprocal_matches' );

/**
 * Run matcher for a post and replace its rows in the database.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function mlpicks_compute_and_save_matches( int $post_id ): void {
	if ( $post_id <= 0 ) {
		return;
	}

	global $wpdb;

	// Store enough eligible rows (up to 16) to fully support user configurations up to 12 suggestions plus runtime exclusion buffer.
	$matcher = new MLPicks_Matcher();
	$related = $matcher->get_related( $post_id, 16 );

	$table_name = $wpdb->prefix . 'mlpicks_related';

	$wpdb->query( 'START TRANSACTION' );

	// 1. Delete old rows where this post is the source post_id.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$delete_result = $wpdb->query(
		$wpdb->prepare(
			'DELETE FROM %i WHERE post_id = %d',
			$table_name,
			$post_id
		)
	);

	if ( false === $delete_result || ! empty( $wpdb->last_error ) ) {
		$wpdb->query( 'ROLLBACK' );
		return;
	}

	if ( ! empty( $related ) ) {
		// 2. Insert newly computed matches.
		$updated_at = current_time( 'mysql', true );
		$insert_err = false;
		foreach ( $related as $related_post_id => $score ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$res = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (post_id, related_post_id, score, updated_at) VALUES (%d, %d, %f, %s)',
					$table_name,
					$post_id,
					(int) $related_post_id,
					(float) $score,
					$updated_at
				)
			);
			if ( false === $res || ! empty( $wpdb->last_error ) ) {
				$insert_err = true;
				break;
			}
		}

		if ( $insert_err ) {
			$wpdb->query( 'ROLLBACK' );
			return;
		}
	}

	$wpdb->query( 'COMMIT' );
}

/**
 * Start or resume the batch backfill process.
 *
 * @param bool $force_restart Whether to reset progress and restart from the beginning.
 * @return void
 */
function mlpicks_start_backfill( bool $force_restart = false ): void {
	$state = get_option( 'mlpicks_backfill_state', array() );

	if ( ! $force_restart && ! empty( $state['status'] ) && 'running' === $state['status'] ) {
		if ( ! wp_next_scheduled( 'mlpicks_process_backfill_batch' ) ) {
			wp_schedule_single_event( time(), 'mlpicks_process_backfill_batch' );
		}
		return;
	}

	$initial_state = array(
		'status'       => 'running',
		'last_post_id' => 0,
		'processed'    => 0,
		'updated_at'   => current_time( 'mysql', true ),
	);
	update_option( 'mlpicks_backfill_state', $initial_state, false );

	if ( ! wp_next_scheduled( 'mlpicks_process_backfill_batch' ) ) {
		wp_schedule_single_event( time(), 'mlpicks_process_backfill_batch' );
	}
}

/**
 * WP-Cron handler for processing a batch of 20 posts during backfill.
 * Resumes from last_post_id until all published posts of enabled post types are processed.
 *
 * @return void
 */
function mlpicks_cron_process_backfill_batch(): void {
	$state = get_option( 'mlpicks_backfill_state', array() );
	if ( empty( $state['status'] ) || 'running' !== $state['status'] ) {
		return;
	}

	// Concurrency lock to guard against overlapping workers.
	if ( get_transient( 'mlpicks_backfill_lock' ) ) {
		return;
	}
	set_transient( 'mlpicks_backfill_lock', 1, 120 );

	$last_post_id  = (int) ( $state['last_post_id'] ?? 0 );
	$enabled_types = mlpicks_get_enabled_post_types();
	if ( empty( $enabled_types ) ) {
		$state['status']     = 'completed';
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( 'mlpicks_backfill_state', $state, false );
		delete_transient( 'mlpicks_backfill_lock' );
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

	if ( ! empty( $wpdb->last_error ) ) {
		delete_transient( 'mlpicks_backfill_lock' );
		$retries = (int) ( $state['retries'] ?? 0 );
		if ( $retries < 3 ) {
			$state['retries']    = $retries + 1;
			$state['updated_at'] = current_time( 'mysql', true );
			update_option( 'mlpicks_backfill_state', $state, false );
			wp_schedule_single_event( time() + 60, 'mlpicks_process_backfill_batch' );
		} else {
			$state['status']     = 'failed';
			$state['error']      = 'Database query failure during backfill.';
			$state['updated_at'] = current_time( 'mysql', true );
			update_option( 'mlpicks_backfill_state', $state, false );
		}
		return;
	}

	if ( empty( $post_ids ) ) {
		// Completed all published posts.
		$state['status']     = 'completed';
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( 'mlpicks_backfill_state', $state, false );
		delete_transient( 'mlpicks_backfill_lock' );
		return;
	}

	foreach ( $post_ids as $pid ) {
		$pid = (int) $pid;
		// Revalidate item eligibility while queued.
		if ( mlpicks_is_suggestable_post( $pid ) ) {
			mlpicks_compute_and_save_matches( $pid );
		}
		$state['last_post_id'] = $pid;
		$state['processed']    = ( (int) ( $state['processed'] ?? 0 ) ) + 1;
	}

	$state['updated_at'] = current_time( 'mysql', true );
	update_option( 'mlpicks_backfill_state', $state, false );
	delete_transient( 'mlpicks_backfill_lock' );

	if ( count( $post_ids ) < 20 ) {
		// Reached the end.
		$state['status'] = 'completed';
		update_option( 'mlpicks_backfill_state', $state, false );
	} else {
		// Schedule next batch.
		wp_schedule_single_event( time(), 'mlpicks_process_backfill_batch' );
	}
}
add_action( 'mlpicks_process_backfill_batch', 'mlpicks_cron_process_backfill_batch' );

/**
 * WP-Cron handler for calculating content vector for a single post.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function mlpicks_cron_compute_vector( int $post_id ): void {
	if ( $post_id <= 0 ) {
		return;
	}

	if ( function_exists( 'mlpicks_compute_and_save_vector' ) ) {
		mlpicks_compute_and_save_vector( $post_id );
	}
}
add_action( 'mlpicks_compute_vector', 'mlpicks_cron_compute_vector' );

/**
 * WP-Cron handler for background ML model training.
 *
 * @return array<string, mixed> Training summary.
 */
function mlpicks_cron_train_ml_model(): array {
	if ( get_transient( 'mlpicks_training_lock' ) ) {
		return array( 'status' => 'locked' );
	}
	set_transient( 'mlpicks_training_lock', 1, 300 );

	if ( ! class_exists( 'MLPicks_ML' ) ) {
		require_once plugin_dir_path( __FILE__ ) . 'class-mlpicks-ml.php';
	}
	$result = MLPicks_ML::train_model();
	delete_transient( 'mlpicks_training_lock' );
	return $result;
}
add_action( 'mlpicks_train_ml_model', 'mlpicks_cron_train_ml_model' );
add_action( 'mlpicks_cron_train_model', 'mlpicks_cron_train_ml_model' );

/**
 * Schedule recurring training cron if not already scheduled.
 *
 * @return void
 */
function mlpicks_schedule_training_cron(): void {
	if ( ! wp_next_scheduled( 'mlpicks_cron_train_model' ) ) {
		wp_schedule_event( time(), 'daily', 'mlpicks_cron_train_model' );
	}
}
add_action( 'init', 'mlpicks_schedule_training_cron' );

/**
 * Start or resume the batch vector backfill process.
 *
 * @param bool $force_restart Whether to reset progress and restart from the beginning.
 * @return void
 */
function mlpicks_start_vector_backfill( bool $force_restart = false ): void {
	$state = get_option( 'mlpicks_vector_backfill_state', array() );

	if ( ! $force_restart && ! empty( $state['status'] ) && 'running' === $state['status'] ) {
		if ( ! wp_next_scheduled( 'mlpicks_process_vector_backfill_batch' ) ) {
			wp_schedule_single_event( time(), 'mlpicks_process_vector_backfill_batch' );
		}
		return;
	}

	if ( function_exists( 'mlpicks_refresh_global_idf' ) ) {
		mlpicks_refresh_global_idf();
	}

	$initial_state = array(
		'status'       => 'running',
		'last_post_id' => 0,
		'processed'    => 0,
		'updated_at'   => current_time( 'mysql', true ),
	);
	update_option( 'mlpicks_vector_backfill_state', $initial_state, false );

	if ( ! wp_next_scheduled( 'mlpicks_process_vector_backfill_batch' ) ) {
		wp_schedule_single_event( time(), 'mlpicks_process_vector_backfill_batch' );
	}
}

/**
 * WP-Cron handler for processing a batch of 20 posts during vector backfill.
 * Resumes from last_post_id until all published posts of enabled post types are processed.
 *
 * @return void
 */
function mlpicks_cron_process_vector_backfill_batch(): void {
	$state = get_option( 'mlpicks_vector_backfill_state', array() );
	if ( empty( $state['status'] ) || 'running' !== $state['status'] ) {
		return;
	}

	// Concurrency lock to guard against overlapping workers.
	if ( get_transient( 'mlpicks_vector_backfill_lock' ) ) {
		return;
	}
	set_transient( 'mlpicks_vector_backfill_lock', 1, 120 );

	$last_post_id  = (int) ( $state['last_post_id'] ?? 0 );
	$enabled_types = function_exists( 'mlpicks_get_enabled_post_types' ) ? mlpicks_get_enabled_post_types() : array( 'post' );
	if ( empty( $enabled_types ) ) {
		$state['status']     = 'completed';
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( 'mlpicks_vector_backfill_state', $state, false );
		delete_transient( 'mlpicks_vector_backfill_lock' );
		return;
	}

	global $wpdb;

	$type_placeholders = implode( ',', array_fill( 0, count( $enabled_types ), '%s' ) );
	$query_params      = array_merge( $enabled_types, array( $last_post_id ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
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

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$post_ids = $wpdb->get_col( $sql );

	if ( ! empty( $wpdb->last_error ) ) {
		delete_transient( 'mlpicks_vector_backfill_lock' );
		$retries = (int) ( $state['retries'] ?? 0 );
		if ( $retries < 3 ) {
			$state['retries']    = $retries + 1;
			$state['updated_at'] = current_time( 'mysql', true );
			update_option( 'mlpicks_vector_backfill_state', $state, false );
			wp_schedule_single_event( time() + 60, 'mlpicks_process_vector_backfill_batch' );
		} else {
			$state['status']     = 'failed';
			$state['error']      = 'Database query failure during vector backfill.';
			$state['updated_at'] = current_time( 'mysql', true );
			update_option( 'mlpicks_vector_backfill_state', $state, false );
		}
		return;
	}

	if ( empty( $post_ids ) ) {
		$state['status']     = 'completed';
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( 'mlpicks_vector_backfill_state', $state, false );
		delete_transient( 'mlpicks_vector_backfill_lock' );
		return;
	}

	foreach ( $post_ids as $pid ) {
		$pid = (int) $pid;
		if ( mlpicks_is_suggestable_post( $pid ) && function_exists( 'mlpicks_compute_and_save_vector' ) ) {
			mlpicks_compute_and_save_vector( $pid );
		}
		$state['last_post_id'] = $pid;
		$state['processed']    = ( (int) ( $state['processed'] ?? 0 ) ) + 1;
	}

	$state['updated_at'] = current_time( 'mysql', true );
	update_option( 'mlpicks_vector_backfill_state', $state, false );
	delete_transient( 'mlpicks_vector_backfill_lock' );

	if ( count( $post_ids ) < 20 ) {
		$state['status'] = 'completed';
		update_option( 'mlpicks_vector_backfill_state', $state, false );
	} else {
		wp_schedule_single_event( time(), 'mlpicks_process_vector_backfill_batch' );
	}
}
add_action( 'mlpicks_process_vector_backfill_batch', 'mlpicks_cron_process_vector_backfill_batch' );

/**
 * Retrieve cached global IDF dictionary or return fallback without blocking foreground requests.
 *
 * @return array{total_docs: int, df: array<string, int>, updated_at: string, generation: int} Global IDF dataset.
 */
function mlpicks_get_global_idf(): array {
	$cached = get_option( 'mlpicks_global_idf_cache', null );
	if ( is_array( $cached ) && ! empty( $cached['total_docs'] ) && isset( $cached['df'] ) ) {
		return $cached;
	}

	// Do NOT scan whole corpus synchronously on public request; schedule background recalculation.
	if ( ! wp_next_scheduled( 'mlpicks_refresh_global_idf_cron' ) ) {
		wp_schedule_single_event( time(), 'mlpicks_refresh_global_idf_cron' );
	}

	return array(
		'total_docs' => 1,
		'df'         => array(),
		'updated_at' => current_time( 'mysql', true ),
		'generation' => 0,
	);
}

/**
 * Recalculate global document frequency (DF) across published eligible posts in background.
 *
 * @return array{total_docs: int, df: array<string, int>, updated_at: string, generation: int} Global IDF dataset.
 */
function mlpicks_refresh_global_idf(): array {
	global $wpdb;
	$enabled_types = function_exists( 'mlpicks_get_enabled_post_types' ) ? mlpicks_get_enabled_post_types() : array( 'post' );
	if ( empty( $enabled_types ) ) {
		$enabled_types = array( 'post' );
	}

	$type_placeholders = implode( ',', array_fill( 0, count( $enabled_types ), '%s' ) );
	$max_corpus_limit  = (int) apply_filters( 'mlpicks_idf_max_posts', 2000 );
	$query_params      = array_merge( $enabled_types, array( $max_corpus_limit ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$sql = $wpdb->prepare(
		"SELECT ID, post_title, post_excerpt, LEFT(post_content, 1500) AS post_content 
		FROM {$wpdb->posts} 
		WHERE post_status = 'publish' 
		AND post_password = '' 
		AND post_type IN ($type_placeholders) 
		ORDER BY ID DESC 
		LIMIT %d",
		...$query_params
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$posts = $wpdb->get_results( $sql );

	$total_docs = is_array( $posts ) ? count( $posts ) : 0;
	if ( $total_docs < 1 ) {
		$total_docs = 1;
	}

	$matcher = new MLPicks_Matcher();
	$df      = array();

	if ( is_array( $posts ) ) {
		foreach ( $posts as $p ) {
			$tokens = $matcher->tokenize_post( $p );
			$unique = array_unique( $tokens );
			foreach ( $unique as $tok ) {
				$df[ $tok ] = ( $df[ $tok ] ?? 0 ) + 1;
			}
		}
	}

	$generation = (int) get_option( 'mlpicks_idf_generation', 0 ) + 1;
	$idf_data   = array(
		'total_docs' => $total_docs,
		'df'         => $df,
		'updated_at' => current_time( 'mysql', true ),
		'generation' => $generation,
	);

	update_option( 'mlpicks_global_idf_cache', $idf_data, false );
	update_option( 'mlpicks_idf_generation', $generation, false );
	update_option( 'mlpicks_idf_last_post_count', $total_docs, false );
	return $idf_data;
}
add_action( 'mlpicks_refresh_global_idf_cron', 'mlpicks_refresh_global_idf' );

/**
 * Check whether global IDF cache has become stale due to corpus growth or shrinkage (>= 25% drift).
 * If drift >= 25%, schedule a background backfill with force_restart = true to refresh IDF and re-index vectors.
 *
 * @return bool True if stale and backfill scheduled, false otherwise.
 */
function mlpicks_check_and_trigger_idf_refresh(): bool {
	global $wpdb;
	$enabled_types = function_exists( 'mlpicks_get_enabled_post_types' ) ? mlpicks_get_enabled_post_types() : array( 'post' );
	if ( empty( $enabled_types ) ) {
		$enabled_types = array( 'post' );
	}
	$type_placeholders = implode( ',', array_fill( 0, count( $enabled_types ), '%s' ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsFound, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	$sql = $wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->posts} 
		WHERE post_status = 'publish' 
		AND post_password = '' 
		AND post_type IN ($type_placeholders)",
		...$enabled_types
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsFound, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$current_count = (int) $wpdb->get_var( $sql );
	$last_count    = (int) get_option( 'mlpicks_idf_last_post_count', 0 );

	if ( $last_count <= 0 ) {
		update_option( 'mlpicks_idf_last_post_count', $current_count, false );
		return false;
	}

	$drift = abs( $current_count - $last_count ) / (float) max( 1, $last_count );
	if ( $drift >= 0.25 ) {
		// Drift exceeds 25%. Update baseline count and trigger resumable background backfill with force_restart = true.
		update_option( 'mlpicks_idf_last_post_count', $current_count, false );
		mlpicks_start_vector_backfill( true );
		return true;
	}

	return false;
}

/**
 * Hook post status transitions to monitor corpus growth and trigger IDF refresh if drift >= 25%.
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Old post status.
 * @param WP_Post $post       Post object.
 * @return void
 */
function mlpicks_on_post_status_transition_check_idf( string $new_status, string $old_status, WP_Post $post ): void {
	if ( 'publish' === $new_status || 'publish' === $old_status ) {
		$enabled_types = function_exists( 'mlpicks_get_enabled_post_types' ) ? mlpicks_get_enabled_post_types() : array( 'post' );
		if ( in_array( $post->post_type, $enabled_types, true ) ) {
			mlpicks_check_and_trigger_idf_refresh();
		}
	}
}
add_action( 'transition_post_status', 'mlpicks_on_post_status_transition_check_idf', 20, 3 );

/**
 * Compute and store a compact TF-IDF vector for a single post.
 *
 * @param int $post_id Post ID.
 * @return bool True if vector was saved, false if deleted or skipped.
 */
function mlpicks_compute_and_save_vector( int $post_id ): bool {
	if ( $post_id <= 0 ) {
		return false;
	}

	$post = get_post( $post_id );
	if ( ! $post || ! function_exists( 'mlpicks_is_suggestable_post' ) || ! mlpicks_is_suggestable_post( $post ) ) {
		mlpicks_delete_post_vector( $post_id );
		return false;
	}

	// Check excluded categories and excluded post IDs from settings.
	$settings      = function_exists( 'mlpicks_get_settings' ) ? mlpicks_get_settings() : array();
	$excluded_pids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
	$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();

	if ( in_array( $post_id, $excluded_pids, true ) ) {
		mlpicks_delete_post_vector( $post_id );
		return false;
	}

	if ( ! empty( $excluded_cats ) && has_category( $excluded_cats, $post_id ) ) {
		mlpicks_delete_post_vector( $post_id );
		return false;
	}

	$matcher = new MLPicks_Matcher();
	$record  = (object) array(
		'post_title'   => $post->post_title,
		'post_excerpt' => $post->post_excerpt,
		'post_content' => $post->post_content,
	);

	$tokens = $matcher->tokenize_post( $record );

	// Append eligible taxonomy term names (excluding default category and ignored terms).
	$default_cat   = (int) get_option( 'default_category', 0 );
	$ignored_terms = $default_cat > 0 ? array( $default_cat ) : array();
	/**
	 * Filter taxonomy terms to ignore when building article vectors.
	 *
	 * @param int[] $ignored_terms Array of term IDs to ignore.
	 * @param int   $post_id       Source post ID.
	 */
	$ignored_terms = (array) apply_filters( 'mlpicks_matcher_ignored_terms', $ignored_terms, $post_id );
	$ignored_set   = array_flip( array_map( 'intval', $ignored_terms ) );

	$taxonomies = get_object_taxonomies( $post->post_type, 'names' );
	$terms      = wp_get_object_terms( $post_id, $taxonomies, array( 'fields' => 'all' ) );
	if ( is_array( $terms ) ) {
		foreach ( $terms as $term ) {
			if ( isset( $ignored_set[ (int) $term->term_id ] ) ) {
				continue;
			}
			$term_tokens = $matcher->tokenize_post(
				(object) array(
					'post_title'   => $term->name,
					'post_excerpt' => '',
					'post_content' => '',
				)
			);
			if ( ! empty( $term_tokens ) ) {
				$tokens = array_merge( $tokens, $term_tokens );
			}
		}
	}

	// Filter out default category token name (e.g. 'uncategorized').
	if ( $default_cat > 0 ) {
		$def_term = get_term( $default_cat );
		if ( $def_term && ! is_wp_error( $def_term ) ) {
			$def_tokens = $matcher->tokenize_post(
				(object) array(
					'post_title'   => $def_term->name,
					'post_excerpt' => '',
					'post_content' => '',
				)
			);
			if ( ! empty( $def_tokens ) ) {
				$def_set = array_flip( $def_tokens );
				$tokens  = array_values(
					array_filter(
						$tokens,
						static function ( $t ) use ( $def_set ) {
							return ! isset( $def_set[ $t ] );
						}
					)
				);
			}
		}
	}

	if ( empty( $tokens ) ) {
		mlpicks_delete_post_vector( $post_id );
		return false;
	}

	$tf = array_count_values( $tokens );

	$idf_dict   = mlpicks_get_global_idf();
	$total_docs = max( 1, (int) ( $idf_dict['total_docs'] ?? 1 ) );
	$df_map     = $idf_dict['df'] ?? array();

	$weights          = array();
	$max_df_threshold = $total_docs >= 5 ? max( 2, (int) floor( 0.40 * (float) $total_docs ) ) : PHP_INT_MAX;

	foreach ( $tf as $token => $count ) {
		$doc_freq = isset( $df_map[ $token ] ) ? (int) $df_map[ $token ] : 1;

		// Discard high-frequency non-discriminative terms appearing in more than 40% of the corpus.
		if ( $doc_freq > $max_df_threshold ) {
			continue;
		}

		$idf = log( 1.0 + ( (float) $total_docs / (float) $doc_freq ) );
		$w   = (float) $count * $idf;
		if ( $w > 0.0 ) {
			$weights[ $token ] = round( $w, 4 );
		}
	}

	if ( empty( $weights ) ) {
		mlpicks_delete_post_vector( $post_id );
		return false;
	}

	arsort( $weights, SORT_NUMERIC );
	$top_50 = array_slice( $weights, 0, 50, true );

	$sum_sq = 0.0;
	foreach ( $top_50 as $w ) {
		$sum_sq += ( (float) $w ) * ( (float) $w );
	}
	$norm = round( sqrt( $sum_sq ), 4 );

	$terms_json = wp_json_encode( $top_50, JSON_UNESCAPED_UNICODE );
	$updated_at = current_time( 'mysql', true );

	global $wpdb;
	$table = $wpdb->prefix . 'mlpicks_vectors';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->replace(
		$table,
		array(
			'post_id'    => $post_id,
			'terms_json' => $terms_json,
			'norm'       => $norm,
			'updated_at' => $updated_at,
		),
		array( '%d', '%s', '%f', '%s' )
	);

	if ( function_exists( 'mlpicks_get_post_vector' ) ) {
		mlpicks_get_post_vector( $post_id, true );
	}

	return true;
}

/**
 * Delete a post's content vector from the database.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function mlpicks_delete_post_vector( int $post_id ): void {
	if ( $post_id <= 0 ) {
		return;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'mlpicks_vectors';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );

	if ( function_exists( 'mlpicks_get_post_vector' ) ) {
		mlpicks_get_post_vector( $post_id, true );
	}
}
