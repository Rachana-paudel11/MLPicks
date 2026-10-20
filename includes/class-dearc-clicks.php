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
	define( 'DEARC_DB_VERSION', '1.2.0' );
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
		clicks int(10) unsigned NOT NULL DEFAULT 0,
		impressions int(10) unsigned NOT NULL DEFAULT 0,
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

		global $wpdb;

		if ( version_compare( (string) $installed_version, '1.1.1', '<' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Migration: drop MySQL automatic timestamp triggers on updated_at.
			$alter_result = $wpdb->query( "ALTER TABLE {$wpdb->prefix}dearc_related MODIFY updated_at datetime NOT NULL" );
			if ( false === $alter_result ) {
				return;
			}
		}

		if ( version_compare( (string) $installed_version, '1.2.0', '<' ) ) {
			// Check if dbDelta added impressions column; if missing, add it via explicit ALTER.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$has_col = $wpdb->get_results( "SHOW COLUMNS FROM {$wpdb->prefix}dearc_clicks LIKE 'impressions'" );
			if ( empty( $has_col ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$alter_imp = $wpdb->query( "ALTER TABLE {$wpdb->prefix}dearc_clicks ADD COLUMN impressions int(10) unsigned NOT NULL DEFAULT 0 AFTER clicks" );
				if ( false === $alter_imp ) {
					return;
				}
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
					'required'          => false,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'related_post_id' => array(
					'required'          => false,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
			),
		)
	);

	register_rest_route(
		'dearcontentica/v1',
		'/impression',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'dearc_handle_impression_tracking',
			'permission_callback' => '__return_true',
			'args'                => array(
				'post_id'     => array(
					'required'          => false,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'related_ids' => array(
					'required' => false,
					'type'     => 'array',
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

	if ( ! $post_id || ! $related_post_id ) {
		$json = $request->get_json_params();
		if ( ! empty( $json ) && is_array( $json ) ) {
			if ( ! $post_id && isset( $json['post_id'] ) ) {
				$post_id = absint( $json['post_id'] );
			}
			if ( ! $related_post_id && isset( $json['related_post_id'] ) ) {
				$related_post_id = absint( $json['related_post_id'] );
			}
		}
	}

	if ( ! $post_id || ! $related_post_id ) {
		$body = $request->get_body();
		if ( ! empty( $body ) ) {
			$decoded = json_decode( $body, true );
			if ( is_array( $decoded ) ) {
				if ( ! $post_id && isset( $decoded['post_id'] ) ) {
					$post_id = absint( $decoded['post_id'] );
				}
				if ( ! $related_post_id && isset( $decoded['related_post_id'] ) ) {
					$related_post_id = absint( $decoded['related_post_id'] );
				}
			}
		}
	}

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

	if ( ! $related_post || ! dearc_is_suggestable_post( $related_post ) ) {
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
		if ( ! dearc_self_or_parent_has_same_type( $has_saved, $source_post, $related_post ) ) {
			return new WP_REST_Response( array( 'error' => 'not_a_suggestion' ), 400 );
		}
	}

	// 4. Increment today's counter atomically (only touches clicks).
	$table_clicks = $wpdb->prefix . 'dearc_clicks';
	$today        = current_time( 'Y-m-d', true );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table_clicks} (post_id, related_post_id, day, clicks, impressions) 
			VALUES (%d, %d, %s, 1, 0) 
			ON DUPLICATE KEY UPDATE clicks = clicks + 1",
			$post_id,
			$related_post_id,
			$today
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return new WP_REST_Response( array( 'success' => true ), 200 );
}

/**
 * Helper to check fallback validity for click tracking.
 *
 * @param bool    $has_saved    Whether source post has saved rows.
 * @param WP_Post $source_post  Source post object.
 * @param WP_Post $related_post Related post object.
 * @return bool True if valid fallback suggestion.
 */
function dearc_self_or_parent_has_same_type( bool $has_saved, WP_Post $source_post, WP_Post $related_post ): bool {
	if ( ! $has_saved && $source_post->post_type === $related_post->post_type && dearc_is_suggestable_post( $related_post ) ) {
		return true;
	}
	return false;
}

/**
 * Handle incoming impression tracking request.
 * Strictly anonymous: does NOT read or store IP, cookies, user IDs, user agents, or referrers.
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function dearc_handle_impression_tracking( WP_REST_Request $request ): WP_REST_Response {
	// 0. Setting check: if disabled, return 200 without reading or writing to database.
	$settings = dearc_get_settings();
	if ( empty( $settings['track_impressions'] ) ) {
		return new WP_REST_Response( array( 'status' => 'disabled' ), 200 );
	}

	// 1. Separate rate limiting: default 1,200 per minute, filterable, independent from click limit.
	$minute_bucket = (int) floor( time() / 60 );
	$rate_key      = 'dearc_imp_rl_' . $minute_bucket;
	$current_rate  = (int) get_transient( $rate_key );
	$rate_limit    = (int) apply_filters( 'dearc_impression_rate_limit', 1200 );
	if ( $current_rate >= $rate_limit ) {
		return new WP_REST_Response( array( 'error' => 'rate_limited' ), 429 );
	}
	set_transient( $rate_key, $current_rate + 1, 60 );

	// Parse parameters (supports both JSON body and parameters).
	$post_id     = absint( $request->get_param( 'post_id' ) );
	$related_ids = $request->get_param( 'related_ids' );

	if ( ! $post_id || ! is_array( $related_ids ) ) {
		$json = $request->get_json_params();
		if ( ! empty( $json ) && is_array( $json ) ) {
			if ( ! $post_id && isset( $json['post_id'] ) ) {
				$post_id = absint( $json['post_id'] );
			}
			if ( ( ! is_array( $related_ids ) || empty( $related_ids ) ) && isset( $json['related_ids'] ) && is_array( $json['related_ids'] ) ) {
				$related_ids = $json['related_ids'];
			}
		}
	}

	if ( ! $post_id || ! is_array( $related_ids ) ) {
		$body = $request->get_body();
		if ( ! empty( $body ) ) {
			$decoded = json_decode( $body, true );
			if ( is_array( $decoded ) ) {
				if ( ! $post_id && isset( $decoded['post_id'] ) ) {
					$post_id = absint( $decoded['post_id'] );
				}
				if ( ( ! is_array( $related_ids ) || empty( $related_ids ) ) && isset( $decoded['related_ids'] ) && is_array( $decoded['related_ids'] ) ) {
					$related_ids = $decoded['related_ids'];
				}
			}
		}
	}

	if ( $post_id <= 0 ) {
		return new WP_REST_Response( array( 'error' => 'invalid_source_post' ), 400 );
	}

	// 2. Validate that source post is published and not password-protected.
	$source_post = get_post( $post_id );
	if ( ! $source_post || 'publish' !== $source_post->post_status || ! empty( $source_post->post_password ) ) {
		return new WP_REST_Response( array( 'error' => 'invalid_source_post' ), 400 );
	}

	if ( empty( $related_ids ) || ! is_array( $related_ids ) ) {
		return new WP_REST_Response( array( 'recorded' => 0 ), 200 );
	}

	// Sanitize and cap at 12 IDs.
	$clean_ids = array();
	foreach ( $related_ids as $rid ) {
		$rid = absint( $rid );
		if ( $rid > 0 && $rid !== $post_id && ! in_array( $rid, $clean_ids, true ) ) {
			$clean_ids[] = $rid;
		}
	}

	if ( empty( $clean_ids ) ) {
		return new WP_REST_Response( array( 'recorded' => 0 ), 200 );
	}

	if ( count( $clean_ids ) > 12 ) {
		$clean_ids = array_slice( $clean_ids, 0, 12 );
	}

	// 3. Verify that every related_id is a CURRENT saved suggestion for it (silently ignore invalid IDs).
	global $wpdb;
	$table_related = $wpdb->prefix . 'dearc_related';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table lookup.
	$saved_ids            = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT related_post_id FROM {$table_related} WHERE post_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$post_id
		)
	);
	$valid_suggestion_ids = array();
	if ( is_array( $saved_ids ) ) {
		foreach ( $saved_ids as $sid ) {
			$sid = absint( $sid );
			if ( $sid > 0 && dearc_is_suggestable_post( $sid ) ) {
				$valid_suggestion_ids[] = $sid;
			}
		}
	}

	// Include hand-picked suggestions.
	$hand_picked = get_post_meta( $post_id, '_dearc_hand_picked', true );
	if ( is_array( $hand_picked ) ) {
		foreach ( $hand_picked as $h_id ) {
			$h_id = absint( $h_id );
			if ( $h_id > 0 && dearc_is_suggestable_post( $h_id ) && ! in_array( $h_id, $valid_suggestion_ids, true ) ) {
				$valid_suggestion_ids[] = $h_id;
			}
		}
	}

	// Include recent fallback posts if saved + hand-picked suggestions are fewer than 12.
	if ( count( $valid_suggestion_ids ) < 12 ) {
		$needed_fallback  = 12 - count( $valid_suggestion_ids );
		$fallback_exclude = array_unique( array_merge( array( $post_id ), $valid_suggestion_ids ) );
		$settings         = function_exists( 'dearc_get_settings' ) ? dearc_get_settings() : array();
		$excluded_cats    = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();

		$fb_args = array(
			'post_type'              => $source_post->post_type,
			'post_status'            => 'publish',
			'has_password'           => false,
			'post__not_in'           => $fallback_exclude,
			'posts_per_page'         => $needed_fallback,
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		if ( ! empty( $excluded_cats ) ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Excluded categories in impression fallback alignment.
			$fb_args['tax_query'] = array(
				array(
					'taxonomy' => 'category',
					'field'    => 'term_id',
					'terms'    => $excluded_cats,
					'operator' => 'NOT IN',
				),
			);
		}

		$fb_query = new WP_Query( $fb_args );
		if ( ! empty( $fb_query->posts ) ) {
			foreach ( $fb_query->posts as $fbid ) {
				$fbid = absint( $fbid );
				if ( $fbid > 0 && dearc_is_suggestable_post( $fbid ) && ! in_array( $fbid, $valid_suggestion_ids, true ) ) {
					$valid_suggestion_ids[] = $fbid;
				}
			}
		}
	}

	$valid_ids = array();
	foreach ( $clean_ids as $cid ) {
		if ( in_array( $cid, $valid_suggestion_ids, true ) ) {
			$r_post = get_post( $cid );
			if ( $r_post && dearc_is_suggestable_post( $r_post ) ) {
				$valid_ids[] = $cid;
			}
		}
	}

	if ( empty( $valid_ids ) ) {
		return new WP_REST_Response( array( 'recorded' => 0 ), 200 );
	}

	// 4. Multi-row atomic INSERT ... ON DUPLICATE KEY UPDATE impressions = impressions + 1 (never touches clicks).
	$table_clicks = $wpdb->prefix . 'dearc_clicks';
	$today        = current_time( 'Y-m-d', true );

	$placeholders = array();
	$values       = array();

	foreach ( $valid_ids as $rel_id ) {
		$placeholders[] = '(%d, %d, %s, 0, 1)';
		$values[]       = $post_id;
		$values[]       = $rel_id;
		$values[]       = $today;
	}

	$query_placeholders = implode( ', ', $placeholders );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	$sql = $wpdb->prepare(
		"INSERT INTO {$table_clicks} (post_id, related_post_id, day, clicks, impressions) 
		VALUES {$query_placeholders} 
		ON DUPLICATE KEY UPDATE impressions = impressions + 1",
		$values
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( $sql );

	return new WP_REST_Response( array( 'recorded' => count( $valid_ids ) ), 200 );
}
