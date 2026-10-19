<?php
/**
 * Click tracking table, version migrations, and privacy-friendly REST route.
 *
 * @package DearContentica
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! defined( 'DEARC_DB_VERSION' ) ) {
	define( 'DEARC_DB_VERSION', '1.1.1' );
}

/**
 * Create or upgrade plugin database tables.
 *
 * @return void
 */
function dearc_install_tables(): void {
	global $wpdb;

	$table_related   = $wpdb->prefix . 'dearc_related';
	$table_clicks    = $wpdb->prefix . 'dearc_clicks';
	$charset_collate = $wpdb->get_charset_collate();

	// dbDelta requires exact formatting:
	// - Each field on its own line.
	// - Two spaces after PRIMARY KEY.
	// - SQL keywords in uppercase.
	$sql = "CREATE TABLE {$table_related} (
		post_id bigint(20) unsigned NOT NULL,
		related_post_id bigint(20) unsigned NOT NULL,
		score float NOT NULL DEFAULT 0,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (post_id, related_post_id),
		KEY related_post_id (related_post_id)
	) {$charset_collate};
	CREATE TABLE {$table_clicks} (
		post_id bigint(20) unsigned NOT NULL,
		related_post_id bigint(20) unsigned NOT NULL,
		day date NOT NULL,
		clicks int(11) unsigned NOT NULL DEFAULT 1,
		PRIMARY KEY  (post_id, related_post_id, day),
		KEY day (day)
	) {$charset_collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );
}

/**
 * Check stored DB version and run table upgrades if outdated.
 *
 * @return void
 */
function dearc_check_db_version(): void {
	$installed_version = get_option( 'dearc_db_version', '1.0.0' );
	if ( version_compare( (string) $installed_version, DEARC_DB_VERSION, '<' ) ) {
		dearc_install_tables();

		if ( version_compare( (string) $installed_version, '1.1.1', '<' ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Migration: drop MySQL automatic timestamp triggers on updated_at.
			$alter_result = $wpdb->query( "ALTER TABLE {$wpdb->prefix}dearc_related MODIFY updated_at datetime NOT NULL" );
			if ( false === $alter_result ) {
				return;
			}
		}

		update_option( 'dearc_db_version', DEARC_DB_VERSION );
	}
}
add_action( 'plugins_loaded', 'dearc_check_db_version' );

/**
 * Register REST API route for anonymous click counting.
 *
 * @return void
 */
function dearc_register_click_route(): void {
	register_rest_route(
		'dearcontentica/v1',
		'/click',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'dearc_handle_click_tracking',
			'permission_callback' => '__return_true',
			'args'                => array(
				'post_id'         => array(
					'required'          => true,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'related_post_id' => array(
					'required'          => true,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'dearc_register_click_route' );

/**
 * Handle incoming click tracking request.
 * Strictly anonymous: does NOT read or store IP, cookies, user IDs, user agents, or referrers.
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function dearc_handle_click_tracking( WP_REST_Request $request ): WP_REST_Response {
	$post_id         = absint( $request->get_param( 'post_id' ) );
	$related_post_id = absint( $request->get_param( 'related_post_id' ) );

	if ( $post_id <= 0 || $related_post_id <= 0 || $post_id === $related_post_id ) {
		return new WP_REST_Response( array( 'error' => 'invalid_ids' ), 400 );
	}

	// 1. Simple site-wide rate limiting: anonymous 1-minute bucket counter.
	$minute_bucket = (int) floor( time() / 60 );
	$rate_key      = 'dearc_rl_' . $minute_bucket;
	$current_rate  = (int) get_transient( $rate_key );
	if ( $current_rate > 1000 ) {
		return new WP_REST_Response( array( 'error' => 'rate_limited' ), 429 );
	}
	set_transient( $rate_key, $current_rate + 1, 60 );

	// 2. Validate that both IDs are real published posts.
	$source_post  = get_post( $post_id );
	$related_post = get_post( $related_post_id );

	if ( ! $source_post || 'publish' !== $source_post->post_status || ! empty( $source_post->post_password ) ) {
		return new WP_REST_Response( array( 'error' => 'invalid_source_post' ), 400 );
	}

	if ( ! $related_post || 'publish' !== $related_post->post_status || ! empty( $related_post->post_password ) ) {
		return new WP_REST_Response( array( 'error' => 'invalid_related_post' ), 400 );
	}

	// 3. Verify that the pair is actually a current suggestion.
	global $wpdb;
	$table_related = $wpdb->prefix . 'dearc_related';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Querying custom table.
	$is_valid_suggestion = (bool) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT 1 FROM {$table_related} WHERE post_id = %d AND related_post_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$post_id,
			$related_post_id
		)
	);

	if ( ! $is_valid_suggestion ) {
		// Check hand-picked overrides.
		$hand_picked = get_post_meta( $post_id, '_dearc_hand_picked', true );
		if ( is_array( $hand_picked ) && in_array( $related_post_id, array_map( 'intval', $hand_picked ), true ) ) {
			$is_valid_suggestion = true;
		}
	}

	if ( ! $is_valid_suggestion ) {
		// Check fallback: if the post has no saved rows, published posts of same type are valid suggestions.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Querying custom table.
		$has_saved = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$table_related} WHERE post_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id
			)
		);
		if ( ! $has_saved && $source_post->post_type === $related_post->post_type ) {
			$is_valid_suggestion = true;
		}
	}

	if ( ! $is_valid_suggestion ) {
		return new WP_REST_Response( array( 'error' => 'not_a_suggestion' ), 400 );
	}

	// 4. Increment today's counter atomically.
	$table_clicks = $wpdb->prefix . 'dearc_clicks';
	$today        = current_time( 'Y-m-d', true );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table_clicks} (post_id, related_post_id, day, clicks) 
			VALUES (%d, %d, %s, 1) 
			ON DUPLICATE KEY UPDATE clicks = clicks + 1",
			$post_id,
			$related_post_id,
			$today
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return new WP_REST_Response( array( 'success' => true ), 200 );
}
