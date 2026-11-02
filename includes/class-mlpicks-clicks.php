<?php
/**
 * Click tracking table, version migrations, and privacy-friendly REST route.
 *
 * @package MLPicks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! defined( 'MLPICKS_DB_VERSION' ) ) {
	define( 'MLPICKS_DB_VERSION', '1.3.2' );
}

/**
 * Create or upgrade plugin database tables.
 *
 * @return void
 */
function mlpicks_install_tables(): void {
	global $wpdb;

	$table_related     = $wpdb->prefix . 'mlpicks_related';
	$table_clicks      = $wpdb->prefix . 'mlpicks_clicks';
	$table_views       = $wpdb->prefix . 'mlpicks_views';
	$table_vectors     = $wpdb->prefix . 'mlpicks_vectors';
	$table_transitions = $wpdb->prefix . 'mlpicks_transitions';
	$charset_collate   = $wpdb->get_charset_collate();

	// Migrate legacy dearc_* tables to mlpicks_* if upgrading from an older release.
	$legacy_tables = array(
		'dearc_related'     => 'mlpicks_related',
		'dearc_clicks'      => 'mlpicks_clicks',
		'dearc_views'       => 'mlpicks_views',
		'dearc_vectors'     => 'mlpicks_vectors',
		'dearc_transitions' => 'mlpicks_transitions',
	);
	foreach ( $legacy_tables as $old_name => $new_name ) {
		$old_table = $wpdb->prefix . $old_name;
		$new_table = $wpdb->prefix . $new_name;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table ) ) === $old_table &&
			$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_table ) ) !== $new_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( "RENAME TABLE `{$old_table}` TO `{$new_table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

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
	) ENGINE=InnoDB {$charset_collate};
	CREATE TABLE {$table_transitions} (
		from_post_id bigint(20) unsigned NOT NULL,
		to_post_id bigint(20) unsigned NOT NULL,
		weight float NOT NULL DEFAULT 1.0,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (from_post_id, to_post_id),
		KEY to_post_id (to_post_id)
	) ENGINE=InnoDB {$charset_collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );
}

/**
 * Check stored DB version and run table upgrades if outdated.
 *
 * @return void
 */
function mlpicks_check_db_version(): void {
	$installed_version = get_option( 'mlpicks_db_version', '1.0.0' );
	if ( version_compare( (string) $installed_version, MLPICKS_DB_VERSION, '<' ) ) {
		mlpicks_install_tables();

		global $wpdb;

		if ( version_compare( (string) $installed_version, '1.1.1', '<' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Migration: drop MySQL automatic timestamp triggers on updated_at.
			$alter_result = $wpdb->query( "ALTER TABLE {$wpdb->prefix}mlpicks_related MODIFY updated_at datetime NOT NULL" );
			if ( false === $alter_result ) {
				return;
			}
		}

		if ( version_compare( (string) $installed_version, '1.2.0', '<' ) ) {
			// Check if dbDelta added impressions column; if missing, add it via explicit ALTER.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$has_col = $wpdb->get_results( "SHOW COLUMNS FROM {$wpdb->prefix}mlpicks_clicks LIKE 'impressions'" );
			if ( empty( $has_col ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$alter_imp = $wpdb->query( "ALTER TABLE {$wpdb->prefix}mlpicks_clicks ADD COLUMN impressions int(10) unsigned NOT NULL DEFAULT 0 AFTER clicks" );
				if ( false === $alter_imp ) {
					return;
				}
			}
		}

		if ( version_compare( (string) $installed_version, '1.3.1', '<' ) ) {
			if ( function_exists( 'mlpicks_start_vector_backfill' ) ) {
				mlpicks_start_vector_backfill();
			}
		}

		update_option( 'mlpicks_db_version', MLPICKS_DB_VERSION );
	}
}
add_action( 'plugins_loaded', 'mlpicks_check_db_version' );

/**
 * Register REST API route for anonymous click counting.
 *
 * @return void
 */
function mlpicks_register_click_route(): void {
	register_rest_route(
		'mlpicks/v1',
		'/click',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'mlpicks_handle_click_tracking',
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
		'mlpicks/v1',
		'/impression',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'mlpicks_handle_impression_tracking',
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
		'mlpicks/v1',
		'/view',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'mlpicks_handle_view_tracking',
			'permission_callback' => '__return_true',
			'args'                => array(
				'post_id'      => array(
					'required'          => false,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'from_post_id' => array(
					'required'          => false,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
			),
		)
	);

	register_rest_route(
		'mlpicks/v1',
		'/recommendations',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'mlpicks_handle_recommendations_route',
			'permission_callback' => '__return_true',
			'args'                => array(
				'history' => array(
					'required' => false,
				),
				'count'   => array(
					'required'          => false,
					'type'              => 'integer',
					'default'           => 4,
					'sanitize_callback' => 'absint',
				),
				'exclude' => array(
					'required'          => false,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'mlpicks_register_click_route' );

/**
 * Handle recommendations REST API route.
 * Accepts POST requests with JSON payload to protect reading history privacy.
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function mlpicks_handle_recommendations_route( WP_REST_Request $request ): WP_REST_Response {
	$json = $request->get_json_params();

	$count       = 4;
	$exclude     = 0;
	$raw_history = array();

	if ( is_array( $json ) && ! empty( $json ) ) {
		$count       = isset( $json['count'] ) ? absint( $json['count'] ) : 4;
		$exclude     = isset( $json['exclude'] ) ? absint( $json['exclude'] ) : 0;
		$raw_history = isset( $json['history'] ) ? $json['history'] : array();
	} else {
		$raw_count   = $request->get_param( 'count' );
		$count       = $raw_count ? absint( $raw_count ) : 4;
		$exclude     = absint( $request->get_param( 'exclude' ) );
		$raw_history = $request->get_param( 'history' );
	}

	$count = max( 1, min( 12, $count ) );

	// Decode stringified history if necessary.
	if ( is_string( $raw_history ) ) {
		$decoded = json_decode( $raw_history, true );
		if ( is_array( $decoded ) ) {
			$raw_history = $decoded;
		}
	}

	// Strictly validate, sanitize, and cap reading history (max 10, integers, published suggestable only).
	$history = array();
	if ( is_array( $raw_history ) ) {
		foreach ( $raw_history as $item ) {
			$pid  = 0;
			$time = time();

			if ( is_array( $item ) && isset( $item['id'] ) ) {
				$pid  = absint( $item['id'] );
				$time = isset( $item['time'] ) ? absint( $item['time'] ) : ( isset( $item['timestamp'] ) ? absint( $item['timestamp'] ) : time() );
			} elseif ( is_numeric( $item ) ) {
				$pid = absint( $item );
			}

			if ( $pid > 0 && mlpicks_is_suggestable_post( $pid ) ) {
				$history[] = array(
					'id'   => $pid,
					'time' => $time,
				);
				if ( count( $history ) >= 10 ) {
					break;
				}
			}
		}
	}

	$exclude_ids = $exclude > 0 ? array( $exclude ) : array();

	if ( ! class_exists( 'MLPicks_ML' ) ) {
		require_once plugin_dir_path( __FILE__ ) . 'class-mlpicks-ml.php';
	}

	$results = MLPicks_ML::get_recommendations( $history, $count, $exclude_ids );

	return new WP_REST_Response(
		array(
			'success' => true,
			'tier'    => $results['tier'],
			'items'   => $results['posts'],
		),
		200
	);
}

/**
 * Handle incoming click tracking request.
 * Strictly anonymous: does NOT read or store IP, cookies, user IDs, user agents, or referrers.
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function mlpicks_handle_click_tracking( WP_REST_Request $request ): WP_REST_Response {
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
	$rate_key      = 'mlpicks_rl_' . $minute_bucket;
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

	if ( ! $related_post || ! mlpicks_is_suggestable_post( $related_post ) ) {
		return new WP_REST_Response( array( 'error' => 'invalid_related_post' ), 400 );
	}

	// 3. Verify that the pair is actually a current suggestion.
	global $wpdb;
	$table_related = $wpdb->prefix . 'mlpicks_related';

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
		$hand_picked = get_post_meta( $post_id, '_mlpicks_hand_picked', true );
		if ( is_array( $hand_picked ) && in_array( $related_post_id, array_map( 'intval', $hand_picked ), true ) ) {
			$is_valid_suggestion = true;
		}
	}

	if ( ! $is_valid_suggestion ) {
		return new WP_REST_Response( array( 'error' => 'not_a_suggestion' ), 400 );
	}

	// 4. Increment today's counter atomically (only touches clicks).
	$table_clicks = $wpdb->prefix . 'mlpicks_clicks';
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
function mlpicks_handle_impression_tracking( WP_REST_Request $request ): WP_REST_Response {
	// 0. Setting check: if disabled, return 200 without reading or writing to database.
	$settings = mlpicks_get_settings();
	if ( empty( $settings['track_impressions'] ) ) {
		return new WP_REST_Response( array( 'status' => 'disabled' ), 200 );
	}

	// 1. Separate rate limiting: default 1,200 per minute, filterable, independent from click limit.
	$minute_bucket = (int) floor( time() / 60 );
	$rate_key      = 'mlpicks_imp_rl_' . $minute_bucket;
	$current_rate  = (int) get_transient( $rate_key );
	$rate_limit    = (int) apply_filters( 'mlpicks_impression_rate_limit', 1200 );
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
	$table_related = $wpdb->prefix . 'mlpicks_related';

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
			if ( $sid > 0 && mlpicks_is_suggestable_post( $sid ) ) {
				$valid_suggestion_ids[] = $sid;
			}
		}
	}

	// Include hand-picked suggestions.
	$hand_picked = get_post_meta( $post_id, '_mlpicks_hand_picked', true );
	if ( is_array( $hand_picked ) ) {
		foreach ( $hand_picked as $h_id ) {
			$h_id = absint( $h_id );
			if ( $h_id > 0 && mlpicks_is_suggestable_post( $h_id ) && ! in_array( $h_id, $valid_suggestion_ids, true ) ) {
				$valid_suggestion_ids[] = $h_id;
			}
		}
	}

	$valid_ids = array();
	foreach ( $clean_ids as $cid ) {
		if ( in_array( $cid, $valid_suggestion_ids, true ) ) {
			$r_post = get_post( $cid );
			if ( $r_post && mlpicks_is_suggestable_post( $r_post ) ) {
				$valid_ids[] = $cid;
			}
		}
	}

	if ( empty( $valid_ids ) ) {
		return new WP_REST_Response( array( 'recorded' => 0 ), 200 );
	}

	// 4. Multi-row atomic INSERT ... ON DUPLICATE KEY UPDATE impressions = impressions + 1 (never touches clicks).
	$table_clicks = $wpdb->prefix . 'mlpicks_clicks';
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
function mlpicks_handle_view_tracking( WP_REST_Request $request ): WP_REST_Response {
	$post_id      = absint( $request->get_param( 'post_id' ) );
	$from_post_id = absint( $request->get_param( 'from_post_id' ) );

	if ( ! $post_id || ! $from_post_id ) {
		$json = $request->get_json_params();
		if ( empty( $json ) ) {
			$raw_body = $request->get_body();
			if ( ! empty( $raw_body ) ) {
				$json = json_decode( $raw_body, true );
			}
		}
		if ( ! empty( $json ) && is_array( $json ) ) {
			if ( ! $post_id && isset( $json['post_id'] ) ) {
				$post_id = absint( $json['post_id'] );
			}
			if ( ! $from_post_id && isset( $json['from_post_id'] ) ) {
				$from_post_id = absint( $json['from_post_id'] );
			}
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
	if ( ! mlpicks_is_suggestable_post( $post_id ) ) {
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
	$settings       = mlpicks_get_settings();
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
	$sitewide_transient = 'mlpicks_vw_all_' . $minute_bucket;
	$current_sitewide   = (int) get_transient( $sitewide_transient );
	$max_sitewide_views = (int) apply_filters( 'mlpicks_view_sitewide_rate_limit', 600 );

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
	$rate_limit_transient = 'mlpicks_vw_' . $post_id . '_' . $minute_bucket;
	$current_rate         = (int) get_transient( $rate_limit_transient );
	$max_views_per_minute = (int) apply_filters( 'mlpicks_view_rate_limit', 120, $post_id );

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
	$table_views = $wpdb->prefix . 'mlpicks_views';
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

	$transition_recorded = false;
	if ( $from_post_id > 0 && $from_post_id !== $post_id ) {
		$transition_recorded = mlpicks_record_transition( $from_post_id, $post_id, 1.0 );
	}

	$response_data = array(
		'status' => 'logged',
	);
	if ( $transition_recorded ) {
		$response_data['transition'] = 'recorded';
	}

	return new WP_REST_Response( $response_data, 200 );
}

/**
 * Nightly WP-Cron job: atomically rolls rows older than 90 days into an archive row per post (day = 1970-01-01)
 * and deletes the old daily rows, preserving 100% of the "all time" view total with transaction safety.
 *
 * @return bool True on successful roll-up commit, false on failure/rollback.
 */
function mlpicks_run_views_rollup(): bool {
	global $wpdb;
	$table_views = $wpdb->prefix . 'mlpicks_views';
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
add_action( 'mlpicks_nightly_views_rollup', 'mlpicks_run_views_rollup' );

/**
 * Schedule nightly views roll-up cron event if not already scheduled.
 *
 * @return void
 */
function mlpicks_schedule_views_rollup(): void {
	if ( ! wp_next_scheduled( 'mlpicks_nightly_views_rollup' ) ) {
		wp_schedule_event( time(), 'daily', 'mlpicks_nightly_views_rollup' );
	}
}
add_action( 'init', 'mlpicks_schedule_views_rollup' );

/**
 * Enqueue front-end view tracking beacon script on eligible singular post views.
 *
 * @return void
 */
function mlpicks_enqueue_view_beacon(): void {
	if ( ! is_singular( mlpicks_get_enabled_post_types() ) || is_preview() || is_search() || is_404() || is_admin() ) {
		return;
	}

	$post_id = get_queried_object_id();
	if ( ! $post_id || ! mlpicks_is_suggestable_post( $post_id ) ) {
		return;
	}

	$endpoint = rest_url( 'mlpicks/v1/view' );
	$script   = sprintf(
		'(function(){try{var p=%d,u=%s;if(!p||!u)return;var c=true;if(typeof window.mlpicks_has_consent==="function"){c=Boolean(window.mlpicks_has_consent());}else if(typeof window.wp_has_consent==="function"){c=Boolean(window.wp_has_consent("preferences"));}else if(window.Cookiebot&&window.Cookiebot.consent&&!window.Cookiebot.consent.preferences){c=false;}else if(typeof window.cmplz_has_consent==="function"&&!window.cmplz_has_consent("preferences")){c=false;}var prev=0;if(c&&window.localStorage){prev=parseInt(localStorage.getItem("mlpicks_last_post"),10)||0;localStorage.setItem("mlpicks_last_post",p);var h=[];try{h=JSON.parse(localStorage.getItem("mlpicks_history"))||[];}catch(e){}if(!Array.isArray(h)){h=[];}h=h.filter(function(i){return i&&i.id!==p;});h.unshift({id:p,time:Math.floor(Date.now()/1000)});if(h.length>10){h=h.slice(0,10);}localStorage.setItem("mlpicks_history",JSON.stringify(h));}if(window.localStorage){var d=new Date().toISOString().slice(0,10);var k="mlpicks_v_"+p+"_"+d;if(localStorage.getItem(k))return;localStorage.setItem(k,"1");}var payload={post_id:p};if(c&&prev&&prev>0&&prev!==p){payload.from_post_id=prev;}var b=JSON.stringify(payload);if(navigator.sendBeacon&&window.Blob){navigator.sendBeacon(u,new Blob([b],{type:"application/json"}));}else if(window.fetch){fetch(u,{method:"POST",headers:{"Content-Type":"application/json"},body:b,keepalive:true}).catch(function(){});}}catch(e){}})();',
		(int) $post_id,
		wp_json_encode( esc_url_raw( $endpoint ) )
	);

	wp_register_script( 'mlpicks-view-beacon', false, array(), '1.3.2', true );
	wp_enqueue_script( 'mlpicks-view-beacon' );
	wp_add_inline_script( 'mlpicks-view-beacon', $script );
}
add_action( 'wp_enqueue_scripts', 'mlpicks_enqueue_view_beacon' );

/**
 * Record or increment an anonymous transition count between two posts.
 *
 * @param int   $from_post_id Originating source post ID.
 * @param int   $to_post_id   Destination target post ID.
 * @param float $weight       Optional. Transition weight to add (default 1.0).
 * @return bool True if successfully recorded, false on invalid IDs or failure.
 */
function mlpicks_record_transition( int $from_post_id, int $to_post_id, float $weight = 1.0 ): bool {
	if ( $from_post_id <= 0 || $to_post_id <= 0 || $from_post_id === $to_post_id || $weight <= 0.0 ) {
		return false;
	}

	$from_post_id = absint( $from_post_id );
	$to_post_id   = absint( $to_post_id );
	$weight       = (float) $weight;

	if ( ! mlpicks_is_suggestable_post( $from_post_id ) || ! mlpicks_is_suggestable_post( $to_post_id ) ) {
		return false;
	}

	global $wpdb;
	$table_transitions = $wpdb->prefix . 'mlpicks_transitions';
	$now               = current_time( 'mysql', true );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$result = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table_transitions} (from_post_id, to_post_id, weight, updated_at)
			VALUES (%d, %d, %f, %s)
			ON DUPLICATE KEY UPDATE weight = weight + %f, updated_at = %s",
			$from_post_id,
			$to_post_id,
			$weight,
			$now,
			$weight,
			$now
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return false !== $result;
}

/**
 * Retrieve observed transitions and weights originating from a source post.
 *
 * @param int $from_post_id Source post ID.
 * @return array<int, float> Map of to_post_id => weight sorted descending by weight.
 */
function mlpicks_get_post_transitions( int $from_post_id ): array {
	$from_post_id = absint( $from_post_id );
	if ( $from_post_id <= 0 ) {
		return array();
	}

	global $wpdb;
	$table_transitions = $wpdb->prefix . 'mlpicks_transitions';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$results = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT to_post_id, weight FROM {$table_transitions} WHERE from_post_id = %d ORDER BY weight DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$from_post_id
		),
		ARRAY_A
	);

	if ( empty( $results ) ) {
		return array();
	}

	$transitions = array();
	foreach ( $results as $row ) {
		$transitions[ (int) $row['to_post_id'] ] = (float) $row['weight'];
	}

	return $transitions;
}

/**
 * Calculate Laplace-smoothed conditional transition probability P(to | from).
 *
 * @param int   $from_post_id Originating post ID.
 * @param int   $to_post_id   Target post ID.
 * @param float $alpha        Optional. Smoothing pseudo-count (default 0.5).
 * @return float Smoothed transition probability score in [0.0, 1.0].
 */
function mlpicks_get_transition_probability( int $from_post_id, int $to_post_id, float $alpha = 0.5 ): float {
	$transitions = mlpicks_get_post_transitions( $from_post_id );
	if ( empty( $transitions ) ) {
		return 0.0;
	}

	$total_weight = array_sum( $transitions );
	if ( $total_weight <= 0.0 ) {
		return 0.0;
	}

	$weight = isset( $transitions[ $to_post_id ] ) ? (float) $transitions[ $to_post_id ] : 0.0;
	if ( $weight <= 0.0 ) {
		return 0.0;
	}

	return (float) round( $weight / ( $total_weight + max( 0.0, $alpha ) ), 4 );
}

/**
 * Purge transitions originating from or leading to a given post.
 * Called when a post is unpublished, moved to trash, or permanently deleted.
 *
 * @param int $post_id Post ID.
 * @return int Number of deleted transition rows.
 */
function mlpicks_delete_post_transitions( int $post_id ): int {
	$post_id = absint( $post_id );
	if ( $post_id <= 0 ) {
		return 0;
	}

	global $wpdb;
	$table_transitions = $wpdb->prefix . 'mlpicks_transitions';

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$deleted = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$table_transitions} WHERE from_post_id = %d OR to_post_id = %d",
			$post_id,
			$post_id
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return false !== $deleted ? (int) $deleted : 0;
}

/**
 * Select negative sample candidate post IDs for ML training pairs.
 *
 * Adheres strictly to negative sampling rules:
 * 1. Never selects the source post (C != from_post_id).
 * 2. Never selects the positive post (C != positive_post_id).
 * 3. Never selects any post that has an existing observed transition from from_post_id.
 * 4. Never selects any post failing mlpicks_is_suggestable_post().
 * 5. Never selects any post in excluded_categories or excluded_post_ids.
 * 6. Never returns duplicate IDs.
 *
 * @param int   $from_post_id        Source post ID.
 * @param int   $positive_post_id    Observed positive destination post ID.
 * @param int   $sample_count        Desired number of negative samples (default 4).
 * @param int[] $additional_excluded Additional post IDs to exclude.
 * @return int[] Array of eligible negative sample post IDs.
 */
function mlpicks_get_negative_samples( int $from_post_id, int $positive_post_id, int $sample_count = 4, array $additional_excluded = array() ): array {
	$from_post_id     = absint( $from_post_id );
	$positive_post_id = absint( $positive_post_id );
	$sample_count     = max( 1, absint( $sample_count ) );

	global $wpdb;
	$table_transitions = $wpdb->prefix . 'mlpicks_transitions';

	// 1. Gather all post IDs that must be excluded.
	$excluded_ids = array();
	if ( $from_post_id > 0 ) {
		$excluded_ids[] = $from_post_id;
	}
	if ( $positive_post_id > 0 ) {
		$excluded_ids[] = $positive_post_id;
	}

	if ( ! empty( $additional_excluded ) && is_array( $additional_excluded ) ) {
		foreach ( $additional_excluded as $ex_id ) {
			$ex_id = absint( $ex_id );
			if ( $ex_id > 0 ) {
				$excluded_ids[] = $ex_id;
			}
		}
	}

	$settings = mlpicks_get_settings();
	if ( ! empty( $settings['excluded_post_ids'] ) && is_array( $settings['excluded_post_ids'] ) ) {
		foreach ( $settings['excluded_post_ids'] as $ex_id ) {
			$ex_id = absint( $ex_id );
			if ( $ex_id > 0 ) {
				$excluded_ids[] = $ex_id;
			}
		}
	}

	// Exclude all posts that have an observed transition originating from $from_post_id.
	if ( $from_post_id > 0 ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$observed_transitions = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT to_post_id FROM {$table_transitions} WHERE from_post_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$from_post_id
			)
		);
		if ( ! empty( $observed_transitions ) ) {
			foreach ( $observed_transitions as $obs_id ) {
				$obs_id = absint( $obs_id );
				if ( $obs_id > 0 ) {
					$excluded_ids[] = $obs_id;
				}
			}
		}
	}

	$excluded_ids = array_values( array_unique( $excluded_ids ) );

	$excluded_cats = ! empty( $settings['excluded_categories'] ) && is_array( $settings['excluded_categories'] )
		? array_map( 'absint', $settings['excluded_categories'] )
		: array();

	// 2. Fetch candidate IDs from enabled post types.
	$post_types = mlpicks_get_enabled_post_types();
	if ( empty( $post_types ) ) {
		return array();
	}

	$type_placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
	$params            = $post_types;

	$where_sql = "post_status = 'publish' AND post_password = '' AND post_type IN ({$type_placeholders})";

	if ( ! empty( $excluded_ids ) ) {
		$id_placeholders = implode( ', ', array_fill( 0, count( $excluded_ids ), '%d' ) );
		$where_sql      .= " AND ID NOT IN ({$id_placeholders})";
		$params          = array_merge( $params, $excluded_ids );
	}

	// Fetch a candidate pool (up to 200 candidates to stay lightweight in memory).
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	$sql = $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts} WHERE {$where_sql} ORDER BY ID DESC LIMIT 200",
		$params
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$candidate_rows = $wpdb->get_col( $sql );

	if ( empty( $candidate_rows ) ) {
		return array();
	}

	// 3. Filter candidates to ensure strict suggestability and category validity.
	$eligible = array();
	foreach ( $candidate_rows as $candidate_id ) {
		$candidate_id = (int) $candidate_id;

		if ( ! mlpicks_is_suggestable_post( $candidate_id ) ) {
			continue;
		}

		if ( ! empty( $excluded_cats ) ) {
			$cats = wp_get_post_categories( $candidate_id );
			if ( ! empty( array_intersect( $cats, $excluded_cats ) ) ) {
				continue;
			}
		}

		$eligible[] = $candidate_id;
	}

	if ( empty( $eligible ) ) {
		return array();
	}

	// 4. Sample $sample_count items from eligible candidates.
	$eligible = array_values( array_unique( $eligible ) );
	$count    = count( $eligible );

	if ( $count <= $sample_count ) {
		$samples = $eligible;
	} else {
		// Randomly select $sample_count items without replacement.
		$random_keys = array_rand( $eligible, $sample_count );
		if ( ! is_array( $random_keys ) ) {
			$random_keys = array( $random_keys );
		}

		$samples = array();
		foreach ( $random_keys as $key ) {
			$samples[] = $eligible[ $key ];
		}
	}

	return (array) apply_filters( 'mlpicks_negative_samples', $samples, $from_post_id, $positive_post_id, $sample_count );
}
