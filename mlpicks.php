<?php
/**
 * Plugin Name:       MLPicks
 * Description:       Related content manager for WordPress.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Rachana Paudel
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mlpicks
 * Domain Path:       /languages
 *
 * @package           MLPicks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
if ( ! defined( 'MLPICKS_VERSION' ) ) {
	define( 'MLPICKS_VERSION', '1.0.0' );
}

// Load classes and background processing.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-mlpicks-settings.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-mlpicks-clicks.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-mlpicks-matcher.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-mlpicks-background.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-mlpicks-display.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-mlpicks-meta-box.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-mlpicks-report.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-mlpicks-ml.php';

/**
 * Public template function to get related posts HTML.
 *
 * @param int                  $post_id Source post ID.
 * @param array<string, mixed> $args    Optional. Display overrides ('count', 'heading', 'fallback').
 * @return string Escaped HTML markup.
 */
function mlpicks_get_related_html( int $post_id, array $args = array() ): string {
	return MLPicks_Display::get_related_html( $post_id, $args );
}

/**
 * Public template alias function to get related articles HTML.
 *
 * @param int                  $post_id Source post ID.
 * @param array<string, mixed> $args    Optional. Display overrides ('count', 'heading', 'fallback').
 * @return string Escaped HTML markup.
 */
function mlpicks_get_related_articles_html( int $post_id, array $args = array() ): string {
	return MLPicks_Display::get_related_html( $post_id, $args );
}

/**
 * Public template function to get recent articles HTML.
 *
 * @param array<string, mixed> $args Display arguments.
 * @return string Escaped HTML markup or empty string.
 */
function mlpicks_get_recent_articles_html( array $args = array() ): string {
	return MLPicks_Display::render_recent_articles( $args );
}

/**
 * Public template function to get most-read articles HTML.
 *
 * @param array<string, mixed> $args Display arguments.
 * @return string Escaped HTML markup or empty string.
 */
function mlpicks_get_most_read_html( array $args = array() ): string {
	return MLPicks_Display::render_most_read( $args );
}

/**
 * Public template function to get personalized recommendations HTML.
 *
 * @param array<string, mixed> $args Display arguments.
 * @return string Escaped HTML markup.
 */
function mlpicks_get_recommendations_html( array $args = array() ): string {
	return MLPicks_Display::render_recommendations( $args );
}

/**
 * Load a post's content vector from the database.
 *
 * @param int  $post_id       Post ID.
 * @param bool $force_refresh Optional. Whether to bypass runtime cache. Default false.
 * @return array{terms: array<string, float>, norm: float}|null Vector array or null if not found.
 */
function mlpicks_get_post_vector( int $post_id, bool $force_refresh = false ): ?array {
	if ( $post_id <= 0 ) {
		return null;
	}

	static $runtime_cache = array();

	if ( $force_refresh && array_key_exists( $post_id, $runtime_cache ) ) {
		unset( $runtime_cache[ $post_id ] );
	}

	if ( ! $force_refresh && array_key_exists( $post_id, $runtime_cache ) ) {
		return $runtime_cache[ $post_id ];
	}

	global $wpdb;
	$table = $wpdb->prefix . 'mlpicks_vectors';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$row = $wpdb->get_row(
		$wpdb->prepare(
			'SELECT terms_json, norm FROM %i WHERE post_id = %d',
			$table,
			$post_id
		)
	);

	if ( ! $row ) {
		$runtime_cache[ $post_id ] = null;
		return null;
	}

	$terms = json_decode( (string) $row->terms_json, true );
	if ( ! is_array( $terms ) ) {
		$terms = array();
	}

	$vector = array(
		'terms' => $terms,
		'norm'  => (float) $row->norm,
	);

	$runtime_cache[ $post_id ] = $vector;
	return $vector;
}

/**
 * Calculate cosine similarity between two content vectors.
 *
 * @param array<string, mixed> $vec_a First vector with keys 'terms' (array<string, float>) and 'norm' (float).
 * @param array<string, mixed> $vec_b Second vector with keys 'terms' (array<string, float>) and 'norm' (float).
 * @return float Cosine similarity score in [0.0, 1.0], rounded to 4 decimals.
 */
function mlpicks_vector_cosine_similarity( array $vec_a, array $vec_b ): float {
	$norm_a  = (float) ( $vec_a['norm'] ?? 0.0 );
	$norm_b  = (float) ( $vec_b['norm'] ?? 0.0 );
	$terms_a = isset( $vec_a['terms'] ) && is_array( $vec_a['terms'] ) ? $vec_a['terms'] : array();
	$terms_b = isset( $vec_b['terms'] ) && is_array( $vec_b['terms'] ) ? $vec_b['terms'] : array();

	if ( $norm_a <= 0.0 || $norm_b <= 0.0 || empty( $terms_a ) || empty( $terms_b ) ) {
		return 0.0;
	}

	// Iterate over the smaller array for speed.
	$dot = 0.0;
	if ( count( $terms_a ) > count( $terms_b ) ) {
		foreach ( $terms_b as $token => $wb ) {
			if ( isset( $terms_a[ $token ] ) ) {
				$dot += (float) $wb * (float) $terms_a[ $token ];
			}
		}
	} else {
		foreach ( $terms_a as $token => $wa ) {
			if ( isset( $terms_b[ $token ] ) ) {
				$dot += (float) $wa * (float) $terms_b[ $token ];
			}
		}
	}

	if ( $dot <= 0.0 ) {
		return 0.0;
	}

	$sim = $dot / ( $norm_a * $norm_b );
	return round( min( 1.0, max( 0.0, (float) $sim ) ), 4 );
}

/**
 * Add settings action link on Plugins screen.
 *
 * @param array<string, string> $links Existing action links.
 * @return array<string, string> Modified action links.
 */
function mlpicks_add_plugin_action_links( array $links ): array {
	$settings_url  = admin_url( 'admin.php?page=mlpicks' );
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( $settings_url ),
		esc_html__( 'Settings', 'mlpicks' )
	);
	array_unshift( $links, $settings_link );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'mlpicks_add_plugin_action_links' );

/**
 * Verify required database tables exist in the current blog schema.
 *
 * @return bool True if all 5 tables exist.
 */
function mlpicks_verify_schema(): bool {
	global $wpdb;
	$tables = array(
		$wpdb->prefix . 'mlpicks_clicks',
		$wpdb->prefix . 'mlpicks_related',
		$wpdb->prefix . 'mlpicks_transitions',
		$wpdb->prefix . 'mlpicks_views',
		$wpdb->prefix . 'mlpicks_vectors',
	);
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $found !== $table ) {
			return false;
		}
	}
	return true;
}

/**
 * Activate plugin for a single blog.
 *
 * @return void
 */
function mlpicks_activate_single_blog(): void {
	mlpicks_install_tables();

	if ( mlpicks_verify_schema() ) {
		update_option( 'mlpicks_db_version', MLPICKS_DB_VERSION );
	}

	// Queue one-time backfill of existing published posts.
	mlpicks_start_backfill();
	if ( function_exists( 'mlpicks_start_vector_backfill' ) ) {
		mlpicks_start_vector_backfill();
	}
}

/**
 * Creates or updates the plugin database tables on activation.
 * Supports network-wide multisite activation.
 *
 * @param bool $network_wide Whether activated across the entire multisite network.
 * @return void
 */
function mlpicks_activate( bool $network_wide = false ): void {
	if ( is_multisite() && $network_wide ) {
		$blog_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			mlpicks_activate_single_blog();
			restore_current_blog();
		}
	} else {
		mlpicks_activate_single_blog();
	}
}
register_activation_hook( __FILE__, 'mlpicks_activate' );

/**
 * Initialize new multisite blogs when plugin is network-activated.
 *
 * @param WP_Site|int $site New site instance or blog ID.
 * @return void
 */
function mlpicks_on_new_blog( $site ): void {
	if ( ! is_multisite() ) {
		return;
	}
	$blog_id = is_object( $site ) && isset( $site->id ) ? (int) $site->id : (int) $site;
	if ( $blog_id <= 0 ) {
		return;
	}

	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( is_plugin_active_for_network( plugin_basename( __FILE__ ) ) ) {
		switch_to_blog( $blog_id );
		mlpicks_activate_single_blog();
		restore_current_blog();
	}
}
add_action( 'wp_initialize_site', 'mlpicks_on_new_blog' );

/**
 * Deactivate plugin for a single blog: unschedule all background crons and clear concurrency locks.
 *
 * @return void
 */
function mlpicks_deactivate_single_blog(): void {
	$cron_hooks = array(
		'mlpicks_process_backfill_batch',
		'mlpicks_process_vector_backfill_batch',
		'mlpicks_compute_related',
		'mlpicks_compute_vector',
		'mlpicks_nightly_views_rollup',
		'mlpicks_cron_train_model',
		'mlpicks_refresh_reciprocal_matches',
		'mlpicks_refresh_global_idf_cron',
		'mlpicks_train_ml_model',
		'mlpicks_cron_index_new_posts',
		'mlpicks_cron_cleanup',
		'mlpicks_views_rollup_cron',
		'mlpicks_cron_vector_backfill',
		'mlpicks_cron_related_backfill',
	);

	foreach ( $cron_hooks as $hook ) {
		$timestamp = wp_next_scheduled( $hook );
		while ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, $hook );
			$timestamp = wp_next_scheduled( $hook );
		}
	}

	delete_transient( 'mlpicks_backfill_lock' );
	delete_transient( 'mlpicks_vector_backfill_lock' );
	delete_transient( 'mlpicks_views_rollup_lock' );
	delete_transient( 'mlpicks_cron_train_lock' );
}

/**
 * Plugin deactivation hook. Cleans up scheduled cron jobs while safely preserving all data and settings.
 *
 * @param bool $network_wide Whether deactivated across the entire multisite network.
 * @return void
 */
function mlpicks_deactivate( bool $network_wide = false ): void {
	if ( is_multisite() && $network_wide ) {
		$blog_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			mlpicks_deactivate_single_blog();
			restore_current_blog();
		}
	} else {
		mlpicks_deactivate_single_blog();
	}
}
register_deactivation_hook( __FILE__, 'mlpicks_deactivate' );

/**
 * Backwards-compatible template function aliases.
 */
if ( ! function_exists( 'dearc_get_related_html' ) ) {
	/**
	 * Legacy template function alias.
	 *
	 * @param int                  $post_id Source post ID.
	 * @param array<string, mixed> $args    Optional. Display overrides.
	 * @return string Escaped HTML markup.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Backward compatibility alias for legacy theme integration.
	function dearc_get_related_html( int $post_id, array $args = array() ): string {
		return mlpicks_get_related_html( $post_id, $args );
	}
}

if ( ! function_exists( 'dearc_get_related_articles_html' ) ) {
	/**
	 * Legacy template function alias.
	 *
	 * @param int                  $post_id Source post ID.
	 * @param array<string, mixed> $args    Optional. Display overrides.
	 * @return string Escaped HTML markup.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Backward compatibility alias for legacy theme integration.
	function dearc_get_related_articles_html( int $post_id, array $args = array() ): string {
		return mlpicks_get_related_html( $post_id, $args );
	}
}

if ( ! function_exists( 'dearc_get_recent_articles_html' ) ) {
	/**
	 * Legacy template function alias.
	 *
	 * @param array<string, mixed> $args Display arguments.
	 * @return string Escaped HTML markup or empty string.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Backward compatibility alias for legacy theme integration.
	function dearc_get_recent_articles_html( array $args = array() ): string {
		return mlpicks_get_recent_articles_html( $args );
	}
}

if ( ! function_exists( 'dearc_get_most_read_html' ) ) {
	/**
	 * Legacy template function alias.
	 *
	 * @param array<string, mixed> $args Display arguments.
	 * @return string Escaped HTML markup or empty string.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Backward compatibility alias for legacy theme integration.
	function dearc_get_most_read_html( array $args = array() ): string {
		return mlpicks_get_most_read_html( $args );
	}
}

if ( ! function_exists( 'dearc_get_recommendations_html' ) ) {
	/**
	 * Legacy template function alias.
	 *
	 * @param array<string, mixed> $args Display arguments.
	 * @return string Escaped HTML markup.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Backward compatibility alias for legacy theme integration.
	function dearc_get_recommendations_html( array $args = array() ): string {
		return mlpicks_get_recommendations_html( $args );
	}
}
