<?php
/**
 * Plugin Name:       DearContentica
 * Plugin URI:        https://example.com/dearcontentica
 * Description:       Related content manager for WordPress.
 * Version:           1.2.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            DearContentica Team
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dearcontentica
 * Domain Path:       /languages
 *
 * @package           DearContentica
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Load classes and background processing.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-settings.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-clicks.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-matcher.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-background.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-display.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-meta-box.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dearc-report.php';

/**
 * Public template function to get related posts HTML.
 *
 * @param int $post_id Post ID.
 * @return string Escaped HTML markup.
 */
function dearc_get_related_html( int $post_id ): string {
	return DearC_Display::get_related_html( $post_id );
}

/**
 * Creates or updates the plugin database tables on activation.
 *
 * @return void
 */
function dearc_activate() {
	dearc_install_tables();
	update_option( 'dearc_db_version', DEARC_DB_VERSION );

	// Queue one-time backfill of existing published posts.
	dearc_start_backfill();
}

register_activation_hook( __FILE__, 'dearc_activate' );
