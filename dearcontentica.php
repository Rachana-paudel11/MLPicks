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
}

register_activation_hook( __FILE__, 'dearc_activate' );
