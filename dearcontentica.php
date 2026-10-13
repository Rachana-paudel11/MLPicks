<?php
/**
 * Plugin Name:       DearContentica
 * Plugin URI:        https://example.com/dearcontentica
 * Description:       Related content manager for WordPress.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            DearContentica Team
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dearcontentica
 *
 * @package           DearContentica
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Load classes and background processing.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-settings.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-matcher.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-background.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-display.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-meta-box.php';

/**
 * Creates or updates the plugin database table on activation.
 *
 * @return void
 */
function dearc_activate() {
	global $wpdb;

	$table_name      = $wpdb->prefix . 'dearc_related';
	$charset_collate = $wpdb->get_charset_collate();

	// dbDelta requires specific formatting:
	// - Each field on its own line.
	// - Two spaces after PRIMARY KEY.
	// - SQL keywords in uppercase.
	$sql = "CREATE TABLE {$table_name} (
		post_id bigint(20) unsigned NOT NULL,
		related_post_id bigint(20) unsigned NOT NULL,
		score float NOT NULL DEFAULT 0,
		updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
		PRIMARY KEY  (post_id, related_post_id),
		KEY related_post_id (related_post_id)
	) {$charset_collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );

	// Queue one-time backfill of existing published posts.
	dearc_start_backfill();
}

register_activation_hook( __FILE__, 'dearc_activate' );

/**
 * Print top related matches for a given post ID (admin only).
 *
 * @param int $post_id Post ID.
 * @param int $limit   Number of matches to display. Default 5.
 * @return void
 */
function dearc_debug_matches( int $post_id, int $limit = 5 ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$matcher = new DearC_Matcher();
	$results = $matcher->get_related( $post_id, $limit );
	$source  = get_post( $post_id );

	echo '<div style="font-family: -apple-system, BlinkMacSystemFont, sans-serif; padding: 24px; background: #fff; max-width: 800px; margin: 40px auto; border: 1px solid #ccd0d4; border-radius: 6px; box-shadow: 0 1px 3px rgba(0,0,0,0.1);">';
	echo '<h2 style="margin-top:0;">DearContentica Matcher Debug</h2>';
	echo '<p><strong>Source Post:</strong> #' . absint( $post_id ) . ' &mdash; ' . esc_html( $source ? $source->post_title : 'Not Found' ) . '</p>';

	if ( empty( $results ) ) {
		echo '<p>No matches found.</p>';
	} else {
		echo '<table style="width: 100%; border-collapse: collapse; text-align: left; margin-top: 15px;">';
		echo '<thead><tr style="border-bottom: 2px solid #ddd; background: #f9f9f9;">';
		echo '<th style="padding: 10px;">Rank</th>';
		echo '<th style="padding: 10px;">Related ID</th>';
		echo '<th style="padding: 10px;">Title</th>';
		echo '<th style="padding: 10px;">Score</th>';
		echo '</tr></thead><tbody>';

		$rank = 1;
		foreach ( $results as $related_id => $score ) {
			$title = get_the_title( $related_id );
			echo '<tr style="border-bottom: 1px solid #eee;">';
			echo '<td style="padding: 10px;">' . absint( $rank++ ) . '</td>';
			echo '<td style="padding: 10px;">#' . absint( $related_id ) . '</td>';
			echo '<td style="padding: 10px;">' . esc_html( $title ) . '</td>';
			echo '<td style="padding: 10px; font-family: monospace;">' . esc_html( number_format( $score, 4 ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
	echo '<p style="margin-top: 24px;"><a href="' . esc_url( admin_url() ) . '">&larr; Back to WP Admin</a></p>';
	echo '</div>';
}

/**
 * Handle admin-only debug request for testing related matches via URL.
 * URL format: /wp-admin/?dearc_debug_post=123&_wpnonce=...
 *
 * @return void
 */
function dearc_handle_admin_debug() {
	if ( ! isset( $_GET['dearc_debug_post'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Unauthorized access.', 'dearcontentica' ), 403 );
	}

	check_admin_referer( 'dearc_debug_action' );

	$post_id = absint( $_GET['dearc_debug_post'] );
	dearc_debug_matches( $post_id, 5 );
	exit;
}
add_action( 'admin_init', 'dearc_handle_admin_debug' );

