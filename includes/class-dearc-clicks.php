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
	define( 'DEARC_DB_VERSION', '1.3.1' );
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
	$table_views     = $wpdb->prefix . 'dearc_views';
	$table_vectors   = $wpdb->prefix . 'dearc_vectors';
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
	) {$charset_collate};
	CREATE TABLE {$table_views} (
		post_id bigint(20) unsigned NOT NULL,
		day date NOT NULL,
		views int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (post_id, day),
		KEY day (day)
	) {$charset_collate};
	CREATE TABLE {$table_vectors} (
		post_id bigint(20) unsigned NOT NULL,
		terms_json text NOT NULL,
		norm float NOT NULL DEFAULT 0,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (post_id)
	) ENGINE=InnoDB {$charset_collate};";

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

		if ( version_compare( (string) $installed_version, '1.3.1', '<' ) ) {
			if ( function_exists( 'dearc_start_vector_backfill' ) ) {
				dearc_start_vector_backfill();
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

	register_rest_route(
		'dearcontentica/v1',
		'/view',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'dearc_handle_view_tracking',
			'permission_callback' => '__return_true',
			'args'                => array(
				'post_id' => array(
					'required'          => false,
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
		return new WP_REST_Response( array( 'error' => 'not_a_suggestion' ), 400 );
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

/**
 * Handle incoming post view tracking request.
 * Strictly anonymous: does NOT read or store IP, cookies, user IDs, user agents, or referrers.
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function dearc_handle_view_tracking( WP_REST_Request $request ): WP_REST_Response {
	$post_id = absint( $request->get_param( 'post_id' ) );
	if ( ! $post_id ) {
		$json = $request->get_json_params();
		if ( empty( $json ) ) {
			$raw_body = $request->get_body();
			if ( ! empty( $raw_body ) ) {
				$json = json_decode( $raw_body, true );
			}
		}
		if ( ! empty( $json ) && is_array( $json ) && isset( $json['post_id'] ) ) {
			$post_id = absint( $json['post_id'] );
		}
	}

	if ( ! $post_id ) {
		return new WP_REST_Response(
			array(
				'code'    => 'invalid_post_id',
				'message' => 'Post ID is required.',
			),
			400
		);
	}

	// Must be an eligible, suggestable post (published, public, enabled type, non-empty title).
	if ( ! dearc_is_suggestable_post( $post_id ) ) {
		return new WP_REST_Response(
			array(
				'code'    => 'ineligible_post',
				'message' => 'Post is not eligible for view tracking.',
			),
			400
		);
	}

	// In-memory bot check on user agent. User agent is NEVER stored or logged.
	$user_agent = $request->get_header( 'user-agent' );
	if ( empty( $user_agent ) && isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$user_agent = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) );
	}
	$user_agent = (string) $user_agent;
	if ( '' !== $user_agent ) {
		$bot_regex = '/(bot|crawl|spider|slurp|facebookexternalhit|whatsapp|preview|curl|wget|python|urllib|guzzle|headless)/i';
		if ( preg_match( $bot_regex, $user_agent ) ) {
			return new WP_REST_Response(
				array(
					'status' => 'ignored',
					'reason' => 'bot',
				),
				200
			);
		}
	}

	// Check if configured to ignore logged-in editors.
	$settings       = dearc_get_settings();
	$ignore_editors = ! isset( $settings['ignore_editor_views'] ) || ! empty( $settings['ignore_editor_views'] );
	if ( $ignore_editors && current_user_can( 'edit_posts' ) ) {
		return new WP_REST_Response(
			array(
				'status' => 'ignored',
				'reason' => 'editor',
			),
			200
		);
	}

	$minute_bucket = (int) ( time() / 60 );

	// 1. Site-wide minute bucket rate limit to throttle distributed floods across many posts.
	$sitewide_transient = 'dearc_vw_all_' . $minute_bucket;
	$current_sitewide   = (int) get_transient( $sitewide_transient );
	$max_sitewide_views = (int) apply_filters( 'dearc_view_sitewide_rate_limit', 600 );

	if ( $max_sitewide_views > 0 && $current_sitewide >= $max_sitewide_views ) {
		return new WP_REST_Response(
			array(
				'code'    => 'rate_limited',
				'message' => 'Too many requests.',
			),
			429
		);
	}

	// 2. Filterable per-post minute bucket rate limit to throttle single-post floods.
	$rate_limit_transient = 'dearc_vw_' . $post_id . '_' . $minute_bucket;
	$current_rate         = (int) get_transient( $rate_limit_transient );
	$max_views_per_minute = (int) apply_filters( 'dearc_view_rate_limit', 120, $post_id );

	if ( $max_views_per_minute > 0 && $current_rate >= $max_views_per_minute ) {
		return new WP_REST_Response(
			array(
				'code'    => 'rate_limited',
				'message' => 'Too many requests.',
			),
			429
		);
	}
	set_transient( $sitewide_transient, $current_sitewide + 1, 120 );
	set_transient( $rate_limit_transient, $current_rate + 1, 120 );

	// Record view atomically. Zero PII: only post_id, current date, and incremented view count.
	global $wpdb;
	$table_views = $wpdb->prefix . 'dearc_views';
	$today       = current_time( 'Y-m-d', true );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table_views} (post_id, day, views) VALUES (%d, %s, 1) ON DUPLICATE KEY UPDATE views = views + 1",
			$post_id,
			$today
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return new WP_REST_Response(
		array(
			'status' => 'logged',
		),
		200
	);
}

/**
 * Nightly WP-Cron job: atomically rolls rows older than 90 days into an archive row per post (day = 1970-01-01)
 * and deletes the old daily rows, preserving 100% of the "all time" view total with transaction safety.
 *
 * @return bool True on successful roll-up commit, false on failure/rollback.
 */
function dearc_run_views_rollup(): bool {
	global $wpdb;
	$table_views = $wpdb->prefix . 'dearc_views';
	$cutoff_date = gmdate( 'Y-m-d', strtotime( '-90 days' ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( 'START TRANSACTION' );

	// 1. Roll older rows into 1970-01-01 archive row per post using one cutoff date value.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$insert_res = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table_views} (post_id, day, views)
			SELECT post_id, '1970-01-01', SUM(views)
			FROM {$table_views}
			WHERE day < %s AND day != '1970-01-01'
			GROUP BY post_id
			ON DUPLICATE KEY UPDATE views = views + VALUES(views)",
			$cutoff_date
		)
	);

	// 2. Delete the summarized rows older than 90 days (strictly keeping 1970-01-01).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$delete_res = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$table_views} WHERE day < %s AND day != '1970-01-01'",
			$cutoff_date
		)
	);

	if ( false === $insert_res || false === $delete_res ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'ROLLBACK' );
		return false;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( 'COMMIT' );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return true;
}
add_action( 'dearc_nightly_views_rollup', 'dearc_run_views_rollup' );

/**
 * Schedule nightly views roll-up cron event if not already scheduled.
 *
 * @return void
 */
function dearc_schedule_views_rollup(): void {
	if ( ! wp_next_scheduled( 'dearc_nightly_views_rollup' ) ) {
		wp_schedule_event( time(), 'daily', 'dearc_nightly_views_rollup' );
	}
}
add_action( 'init', 'dearc_schedule_views_rollup' );

/**
 * Enqueue front-end view tracking beacon script on eligible singular post views.
 *
 * @return void
 */
function dearc_enqueue_view_beacon(): void {
	if ( ! is_singular( dearc_get_enabled_post_types() ) || is_preview() || is_search() || is_404() || is_admin() ) {
		return;
	}

	$post_id = get_queried_object_id();
	if ( ! $post_id || ! dearc_is_suggestable_post( $post_id ) ) {
		return;
	}

	$endpoint = rest_url( 'dearcontentica/v1/view' );
	$script   = sprintf(
		'(function(){try{var p=%d,u=%s;if(!p||!u||!window.localStorage)return;var d=new Date().toISOString().slice(0,10);var k="dearc_v_"+p+"_"+d;if(localStorage.getItem(k))return;localStorage.setItem(k,"1");var b=JSON.stringify({post_id:p});if(navigator.sendBeacon&&window.Blob){navigator.sendBeacon(u,new Blob([b],{type:"application/json"}));}else if(window.fetch){fetch(u,{method:"POST",headers:{"Content-Type":"application/json"},body:b,keepalive:true}).catch(function(){});}}catch(e){}})();',
		(int) $post_id,
		wp_json_encode( esc_url_raw( $endpoint ) )
	);

	wp_register_script( 'dearc-view-beacon', false, array(), '1.3.0', true );
	wp_enqueue_script( 'dearc-view-beacon' );
	wp_add_inline_script( 'dearc-view-beacon', $script );
}
add_action( 'wp_enqueue_scripts', 'dearc_enqueue_view_beacon' );
