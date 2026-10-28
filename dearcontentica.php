<?php
/**
 * Plugin Name:       DearContentica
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
 * @param int                  $post_id Source post ID.
 * @param array<string, mixed> $args    Optional. Display overrides ('count', 'heading', 'fallback').
 * @return string Escaped HTML markup.
 */
function dearc_get_related_html( int $post_id, array $args = array() ): string {
	return DearC_Display::get_related_html( $post_id, $args );
}

/**
 * Public template alias function to get related articles HTML.
 *
 * @param int                  $post_id Source post ID.
 * @param array<string, mixed> $args    Optional. Display overrides ('count', 'heading', 'fallback').
 * @return string Escaped HTML markup.
 */
function dearc_get_related_articles_html( int $post_id, array $args = array() ): string {
	return DearC_Display::get_related_html( $post_id, $args );
}

/**
 * Public template function to get recent articles HTML.
 *
 * @param array<string, mixed> $args Display arguments.
 * @return string Escaped HTML markup or empty string.
 */
function dearc_get_recent_articles_html( array $args = array() ): string {
	return DearC_Display::render_recent_articles( $args );
}

/**
 * Public template function to get most-read articles HTML.
 *
 * @param array<string, mixed> $args Display arguments.
 * @return string Escaped HTML markup or empty string.
 */
function dearc_get_most_read_html( array $args = array() ): string {
	return DearC_Display::render_most_read( $args );
}

/**
 * Add settings action link on Plugins screen.
 *
 * @param array<string, string> $links Existing action links.
 * @return array<string, string> Modified action links.
 */
function dearc_add_plugin_action_links( array $links ): array {
	$settings_url  = admin_url( 'admin.php?page=dearcontentica' );
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( $settings_url ),
		esc_html__( 'Settings', 'dearcontentica' )
	);
	array_unshift( $links, $settings_link );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'dearc_add_plugin_action_links' );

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
