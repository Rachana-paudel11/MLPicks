<?php
/**
 * Settings administration page and Settings API handling.
 *
 * @package DearContentica
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Retrieve plugin settings with sensible defaults.
 *
 * @return array<string, mixed> Settings array.
 */
function dearc_get_settings(): array {
	$defaults = array(
		'suggestion_count'     => 4,
		'enabled_post_types'   => array( 'post' ),
		'auto_placement'       => 1,
		'fallback_mode'        => 'hide',
		'display_layout'       => 'grid',
		'show_date'            => 0,
		'fallback_first_image' => 1,
		'track_impressions'    => 1,
		'ignore_editor_views'  => 1,
		'heading_text'         => __( 'Read next', 'dearcontentica' ),
		'excluded_categories'  => array(),
		'excluded_post_ids'    => array(),
	);

	$settings = get_option( 'dearc_settings', array() );
	if ( ! is_array( $settings ) ) {
		$settings = array();
	}

	$merged = wp_parse_args( $settings, $defaults );

	// Ensure correct types.
	$merged['suggestion_count']     = max( 1, min( 12, (int) $merged['suggestion_count'] ) );
	$merged['enabled_post_types']   = is_array( $merged['enabled_post_types'] ) ? array_values( array_unique( $merged['enabled_post_types'] ) ) : array( 'post' );
	$merged['auto_placement']       = ! empty( $merged['auto_placement'] ) ? 1 : 0;
	$merged['fallback_mode']        = ( isset( $merged['fallback_mode'] ) && 'latest' === $merged['fallback_mode'] ) ? 'latest' : 'hide';
	$merged['display_layout']       = ( isset( $merged['display_layout'] ) && 'list' === $merged['display_layout'] ) ? 'list' : 'grid';
	$merged['show_date']            = ! empty( $merged['show_date'] ) ? 1 : 0;
	$merged['fallback_first_image'] = ! empty( $merged['fallback_first_image'] ) ? 1 : 0;
	$merged['track_impressions']    = ! empty( $merged['track_impressions'] ) ? 1 : 0;
	$merged['ignore_editor_views']  = ! empty( $merged['ignore_editor_views'] ) ? 1 : 0;
	$merged['heading_text']         = ! empty( $merged['heading_text'] ) ? (string) $merged['heading_text'] : __( 'Read next', 'dearcontentica' );
	$merged['excluded_categories']  = is_array( $merged['excluded_categories'] ) ? array_map( 'absint', $merged['excluded_categories'] ) : array();
	$merged['excluded_post_ids']    = is_array( $merged['excluded_post_ids'] ) ? array_map( 'absint', $merged['excluded_post_ids'] ) : array();

	return $merged;
}

/**
 * Retrieve enabled post types from settings.
 *
 * @return string[] Array of enabled post type names.
 */
function dearc_get_enabled_post_types(): array {
	$settings   = dearc_get_settings();
	$configured = ! empty( $settings['enabled_post_types'] ) ? $settings['enabled_post_types'] : array( 'post' );
	$post_types = apply_filters( 'dearc_post_types', $configured );
	return is_array( $post_types ) ? array_values( array_unique( array_map( 'sanitize_key', $post_types ) ) ) : array( 'post' );
}

/**
 * Check if a post is eligible to be suggested as related content.
 *
 * Eligible posts must be:
 * - A valid WP_Post instance (or valid post ID representing one).
 * - Status 'publish'.
 * - Not password-protected.
 * - An enabled post type.
 * - Non-empty title after trimming whitespace (including non-breaking spaces and zero-width characters).
 *
 * @param WP_Post|int $post Post object or post ID.
 * @return bool True if the post is suggestable.
 */
function dearc_is_suggestable_post( $post ): bool {
	if ( is_int( $post ) || is_numeric( $post ) ) {
		$post = get_post( (int) $post );
	}

	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}

	if ( 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
		return false;
	}

	$enabled_types = dearc_get_enabled_post_types();
	if ( ! in_array( $post->post_type, $enabled_types, true ) ) {
		return false;
	}

	$settings          = dearc_get_settings();
	$excluded_post_ids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
	if ( in_array( (int) $post->ID, $excluded_post_ids, true ) ) {
		return false;
	}

	$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();
	if ( ! empty( $excluded_cats ) ) {
		$post_cats = wp_get_post_categories( (int) $post->ID );
		if ( ! empty( array_intersect( $post_cats, $excluded_cats ) ) ) {
			return false;
		}
	}

	$title = (string) $post->post_title;
	// Decode HTML entities (e.g. &nbsp;).
	$decoded = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	// Strip all Unicode spaces (including NBSP \u00A0), controls, and zero-width spaces.
	$stripped = preg_replace( '/[\p{Z}\p{C}\s]+/u', '', $decoded );
	if ( '' === (string) $stripped ) {
		return false;
	}

	// Must have readable text content or an excerpt (reject empty posts and pure media embed shortcodes).
	$plain_content = trim( strip_shortcodes( wp_strip_all_tags( (string) $post->post_content ) ) );
	$plain_excerpt = trim( strip_shortcodes( wp_strip_all_tags( (string) $post->post_excerpt ) ) );
	return '' !== $plain_content || '' !== $plain_excerpt;
}

/**
 * Register DearContentica settings and fields via Settings API.
 *
 * @return void
 */
function dearc_register_settings(): void {
	register_setting(
		'dearc_settings_group',
		'dearc_settings',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'dearc_sanitize_settings',
			'default'           => array(
				'suggestion_count'     => 4,
				'enabled_post_types'   => array( 'post' ),
				'auto_placement'       => 1,
				'fallback_mode'        => 'hide',
				'display_layout'       => 'grid',
				'show_date'            => 0,
				'fallback_first_image' => 1,
				'track_impressions'    => 1,
				'heading_text'         => __( 'Read next', 'dearcontentica' ),
				'excluded_categories'  => array(),
				'excluded_post_ids'    => array(),
			),
		)
	);

	// Tab 1: Display & Placement section.
	add_settings_section(
		'dearc_display_section',
		'',
		'__return_null',
		'dearcontentica_display'
	);

	add_settings_field(
		'dearc_heading_text',
		__( 'Heading text', 'dearcontentica' ),
		'dearc_render_heading_text_field',
		'dearcontentica_display',
		'dearc_display_section'
	);

	add_settings_field(
		'dearc_suggestion_count',
		__( 'Number of suggestions', 'dearcontentica' ),
		'dearc_render_suggestion_count_field',
		'dearcontentica_display',
		'dearc_display_section'
	);

	add_settings_field(
		'dearc_display_layout',
		__( 'Display layout', 'dearcontentica' ),
		'dearc_render_display_layout_field',
		'dearcontentica_display',
		'dearc_display_section'
	);

	add_settings_field(
		'dearc_show_date',
		__( 'Show publish date', 'dearcontentica' ),
		'dearc_render_show_date_field',
		'dearcontentica_display',
		'dearc_display_section'
	);

	add_settings_field(
		'dearc_fallback_first_image',
		__( 'Fallback image', 'dearcontentica' ),
		'dearc_render_fallback_first_image_field',
		'dearcontentica_display',
		'dearc_display_section'
	);

	add_settings_field(
		'dearc_fallback_mode',
		__( 'If not enough related posts', 'dearcontentica' ),
		'dearc_render_fallback_mode_field',
		'dearcontentica_display',
		'dearc_display_section'
	);

	add_settings_field(
		'dearc_auto_placement',
		__( 'Automatic placement', 'dearcontentica' ),
		'dearc_render_auto_placement_field',
		'dearcontentica_display',
		'dearc_display_section'
	);

	add_settings_field(
		'dearc_enabled_post_types',
		__( 'Enabled post types', 'dearcontentica' ),
		'dearc_render_post_types_field',
		'dearcontentica_display',
		'dearc_display_section'
	);

	// Tab 2: Exclusions & Privacy section.
	add_settings_section(
		'dearc_exclusions_section',
		'',
		'__return_null',
		'dearcontentica_exclusions'
	);

	add_settings_field(
		'dearc_excluded_categories',
		__( 'Categories to exclude', 'dearcontentica' ),
		'dearc_render_excluded_categories_field',
		'dearcontentica_exclusions',
		'dearc_exclusions_section'
	);

	add_settings_field(
		'dearc_excluded_post_ids',
		__( 'Post IDs to exclude', 'dearcontentica' ),
		'dearc_render_excluded_post_ids_field',
		'dearcontentica_exclusions',
		'dearc_exclusions_section'
	);

	add_settings_field(
		'dearc_track_impressions',
		__( 'Track impressions', 'dearcontentica' ),
		'dearc_render_track_impressions_field',
		'dearcontentica_exclusions',
		'dearc_exclusions_section'
	);

	add_settings_field(
		'dearc_ignore_editor_views',
		__( 'Ignore editor views', 'dearcontentica' ),
		'dearc_render_ignore_editor_views_field',
		'dearcontentica_exclusions',
		'dearc_exclusions_section'
	);

	// Fallback empty section on 'dearcontentica' for backwards compatibility.
	add_settings_section(
		'dearc_main_section',
		'',
		'__return_null',
		'dearcontentica'
	);
}
add_action( 'admin_init', 'dearc_register_settings' );

/**
 * Sanitize all submitted settings.
 *
 * @param mixed $input Raw form input.
 * @return array<string, mixed> Sanitized options.
 */
function dearc_sanitize_settings( $input ): array {
	$sanitized = array();

	// 1. Suggestion count (1 to 12).
	$count                         = isset( $input['suggestion_count'] ) ? absint( $input['suggestion_count'] ) : 4;
	$sanitized['suggestion_count'] = max( 1, min( 12, $count ) );

	// 2. Enabled post types.
	$all_post_types  = get_post_types( array( 'public' => true ), 'names' );
	$submitted_types = isset( $input['enabled_post_types'] ) && is_array( $input['enabled_post_types'] ) ? $input['enabled_post_types'] : array( 'post' );
	$valid_types     = array();
	foreach ( $submitted_types as $type ) {
		$clean_type = sanitize_key( $type );
		if ( isset( $all_post_types[ $clean_type ] ) ) {
			$valid_types[] = $clean_type;
		}
	}
	$sanitized['enabled_post_types'] = ! empty( $valid_types ) ? array_values( array_unique( $valid_types ) ) : array( 'post' );

	// 3. Auto placement.
	$sanitized['auto_placement'] = ! empty( $input['auto_placement'] ) ? 1 : 0;

	// 4. Fallback mode ('hide' or 'latest').
	$fallback_mode              = isset( $input['fallback_mode'] ) ? sanitize_key( $input['fallback_mode'] ) : 'hide';
	$sanitized['fallback_mode'] = in_array( $fallback_mode, array( 'hide', 'latest' ), true ) ? $fallback_mode : 'hide';

	// 5. Display layout ('grid' or 'list').
	$display_layout              = isset( $input['display_layout'] ) ? sanitize_key( $input['display_layout'] ) : 'grid';
	$sanitized['display_layout'] = in_array( $display_layout, array( 'grid', 'list' ), true ) ? $display_layout : 'grid';

	// 6. Show publish date toggle.
	$sanitized['show_date'] = ! empty( $input['show_date'] ) ? 1 : 0;

	// 7. Fallback to first image in post content.
	$sanitized['fallback_first_image'] = ! empty( $input['fallback_first_image'] ) ? 1 : 0;

	// 8. Track impressions & editor views.
	$sanitized['track_impressions']   = ! empty( $input['track_impressions'] ) ? 1 : 0;
	$sanitized['ignore_editor_views'] = ! empty( $input['ignore_editor_views'] ) ? 1 : 0;

	// 8. Heading text.
	$heading                   = isset( $input['heading_text'] ) ? sanitize_text_field( wp_unslash( $input['heading_text'] ) ) : '';
	$sanitized['heading_text'] = '' !== $heading ? $heading : __( 'Read next', 'dearcontentica' );

	// 7. Excluded categories.
	$cat_ids = array();
	if ( ! empty( $input['excluded_categories'] ) && is_array( $input['excluded_categories'] ) ) {
		foreach ( $input['excluded_categories'] as $cat_id ) {
			$cid = absint( $cat_id );
			if ( $cid > 0 && term_exists( $cid, 'category' ) ) {
				$cat_ids[] = $cid;
			}
		}
	}
	$sanitized['excluded_categories'] = array_values( array_unique( $cat_ids ) );

	// 6. Excluded post IDs (from comma/space separated input or array).
	$post_ids = array();
	if ( isset( $input['excluded_post_ids'] ) ) {
		if ( is_array( $input['excluded_post_ids'] ) ) {
			$raw_ids = $input['excluded_post_ids'];
		} else {
			$raw_ids = preg_split( '/[\s,]+/', (string) $input['excluded_post_ids'], -1, PREG_SPLIT_NO_EMPTY );
		}
		if ( is_array( $raw_ids ) ) {
			foreach ( $raw_ids as $pid ) {
				$pid_int = absint( $pid );
				if ( $pid_int > 0 ) {
					$post_ids[] = $pid_int;
				}
			}
		}
	}
	$sanitized['excluded_post_ids'] = array_values( array_unique( $post_ids ) );

	return $sanitized;
}

/**
 * Register top-level admin menu and submenus.
 *
 * Menu position 5.1 places DearContentica immediately after Posts (5).
 *
 * @return void
 */
function dearc_register_admin_menus(): void {
	add_menu_page(
		__( 'DearContentica', 'dearcontentica' ),
		__( 'DearContentica', 'dearcontentica' ),
		'manage_options',
		'dearcontentica',
		'dearc_render_settings_page',
		'dashicons-randomize',
		5.1
	);

	add_submenu_page(
		'dearcontentica',
		__( 'DearContentica Settings', 'dearcontentica' ),
		__( 'Settings', 'dearcontentica' ),
		'manage_options',
		'dearcontentica',
		'dearc_render_settings_page'
	);

	add_submenu_page(
		'dearcontentica',
		__( 'DearContentica Report', 'dearcontentica' ),
		__( 'Report', 'dearcontentica' ),
		'manage_options',
		'dearcontentica-report',
		'dearc_render_report_page'
	);
}
add_action( 'admin_menu', 'dearc_register_admin_menus' );

/**
 * Redirect old admin URLs (under Options and Tools) to the new top-level DearContentica pages.
 *
 * Preserves other query args (such as paged or tab) and issues a 302 redirect.
 *
 * @return void
 */
function dearc_redirect_old_admin_pages(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	global $pagenow;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

	if ( 'options-general.php' === $pagenow && 'dearcontentica' === $page ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$params = $_GET;
		unset( $params['page'] );
		$redirect_url = add_query_arg( $params, admin_url( 'admin.php?page=dearcontentica' ) );
		wp_safe_redirect( $redirect_url, 302 );
		exit;
	}

	if ( 'tools.php' === $pagenow && 'dearcontentica-report' === $page ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$params = $_GET;
		unset( $params['page'] );
		$redirect_url = add_query_arg( $params, admin_url( 'admin.php?page=dearcontentica-report' ) );
		wp_safe_redirect( $redirect_url, 302 );
		exit;
	}
}
add_action( 'admin_init', 'dearc_redirect_old_admin_pages' );

/**
 * Detect active conflicting related posts plugins.
 *
 * @return string[] Array of detected plugin names.
 */
function dearc_get_conflicting_related_plugins(): array {
	$conflicts      = array();
	$active_plugins = (array) get_option( 'active_plugins', array() );

	// 1. AIT AI Related Posts.
	if ( class_exists( 'AIT_AI_Related_Posts' ) || in_array( 'ait-ai-related-posts/ait-ai-related-posts.php', $active_plugins, true ) ) {
		$conflicts[] = 'AIT AI Related Posts';
	}

	// 2. Yet Another Related Posts Plugin (YARPP).
	if ( defined( 'YARPP_VERSION' ) || class_exists( 'YARPP' ) || in_array( 'yet-another-related-posts-plugin/yarpp.php', $active_plugins, true ) ) {
		$conflicts[] = 'Yet Another Related Posts Plugin (YARPP)';
	}

	// 3. Contextual Related Posts.
	if ( defined( 'CRP_VERSION' ) || function_exists( 'ald_crp' ) || in_array( 'contextual-related-posts/contextual-related-posts.php', $active_plugins, true ) ) {
		$conflicts[] = 'Contextual Related Posts';
	}

	// 4. Jetpack Related Posts.
	if ( class_exists( 'Jetpack_RelatedPosts' ) || ( class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && Jetpack::is_module_active( 'related-posts' ) ) ) {
		$conflicts[] = 'Jetpack Related Posts';
	}

	return apply_filters( 'dearc_conflicting_plugins', $conflicts );
}

/**
 * Render the settings page.
 *
 * @return void
 */
function dearc_render_settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Unauthorized access.', 'dearcontentica' ), 403 );
	}

	$settings          = dearc_get_settings();
	$excluded_cats     = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();
	$enabled_types     = ! empty( $settings['enabled_post_types'] ) ? $settings['enabled_post_types'] : array( 'post' );
	$total_published   = 0;
	$excluded_coverage = 0;

	if ( ! empty( $excluded_cats ) ) {
		foreach ( $enabled_types as $pt ) {
			$counts           = wp_count_posts( $pt );
			$total_published += (int) ( $counts->publish ?? 0 );
		}

		if ( $total_published > 0 ) {
			$tax_query_args    = array(
				'post_type'              => $enabled_types,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => 'category',
						'field'    => 'term_id',
						'terms'    => $excluded_cats,
						'operator' => 'IN',
					),
				),
			);
			$cov_query         = new WP_Query( $tax_query_args );
			$excluded_coverage = (int) $cov_query->found_posts;
		}
	}
	?>
	<style>
		.dearc-tooltip-wrap {
			position: relative;
			display: inline-flex;
			align-items: center;
			cursor: help;
		}
		.dearc-tooltip-wrap .dashicons {
			color: #2271b1;
			font-size: 20px;
			width: 20px;
			height: 20px;
			line-height: 1;
		}
		.dearc-tooltip-wrap .dearc-tooltip-text {
			visibility: hidden;
			opacity: 0;
			position: absolute;
			z-index: 99999;
			bottom: calc(100% + 8px);
			left: 50%;
			transform: translateX(-50%);
			width: 260px;
			background-color: #1d2327;
			color: #fff;
			text-align: left;
			border-radius: 4px;
			padding: 8px 12px;
			font-size: 12px;
			line-height: 1.4;
			box-shadow: 0 3px 10px rgba(0,0,0,0.25);
			transition: opacity 0.15s ease, visibility 0.15s ease;
			pointer-events: none;
			white-space: normal;
			font-weight: normal;
		}
		.dearc-tooltip-wrap .dearc-tooltip-text::after {
			content: '';
			position: absolute;
			top: 100%;
			left: 50%;
			margin-left: -5px;
			border-width: 5px;
			border-style: solid;
			border-color: #1d2327 transparent transparent transparent;
		}
		.dearc-tooltip-wrap:hover .dearc-tooltip-text,
		.dearc-tooltip-wrap:focus-within .dearc-tooltip-text {
			visibility: visible;
			opacity: 1;
		}
		.dearc-settings-wrap {
			max-width: 100%;
			margin-right: 20px;
			box-sizing: border-box;
		}
		.dearc-header-bar {
			display: flex;
			align-items: center;
			justify-content: space-between;
			flex-wrap: wrap;
			gap: 16px;
			margin: 20px 0 16px;
		}
		.dearc-header-left h1 {
			margin: 0;
			display: inline-flex;
			align-items: center;
			gap: 14px;
			font-size: 24px;
			font-weight: 600;
			line-height: 1.3;
			color: #1d2327;
		}
		.dearc-header-report-btn {
			display: inline-flex !important;
			align-items: center !important;
			gap: 6px !important;
			height: 32px !important;
			line-height: 30px !important;
			padding: 0 12px !important;
			font-size: 13px !important;
			font-weight: 500 !important;
			color: #2271b1 !important;
			border-color: #2271b1 !important;
			background: #ffffff !important;
			border-radius: 4px !important;
			transition: all 0.15s ease-in-out !important;
			text-decoration: none !important;
		}
		.dearc-header-report-btn:hover,
		.dearc-header-report-btn:focus {
			background: #f0f6fc !important;
			color: #135e96 !important;
			border-color: #135e96 !important;
		}
		.dearc-header-report-btn .dashicons {
			font-size: 16px;
			width: 16px;
			height: 16px;
			line-height: 1;
			display: inline-flex;
			align-items: center;
			justify-content: center;
		}
		.dearc-header-right {
			display: inline-flex;
			align-items: center;
			gap: 10px;
		}
		.dearc-top-save-btn {
			font-size: 13.5px !important;
			height: 36px !important;
			line-height: 34px !important;
			padding: 0 20px !important;
			display: inline-flex !important;
			align-items: center !important;
			font-weight: 600 !important;
			border-radius: 4px !important;
			cursor: pointer;
			box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08) !important;
		}
		.dearc-tabs-header-row {
			display: flex;
			align-items: center;
			justify-content: space-between;
			flex-wrap: wrap;
			gap: 12px;
			margin: 20px 0 0;
			border-bottom: 2px solid #dcdcde;
			background: transparent;
			padding: 0;
		}
		.dearc-tab-nav {
			display: flex !important;
			gap: 8px !important;
			margin: 0 !important;
			padding: 0 !important;
			border: none !important;
			background: transparent !important;
		}
		.dearc-tab-nav .nav-tab {
			display: inline-flex !important;
			align-items: center !important;
			gap: 8px !important;
			padding: 12px 18px !important;
			font-size: 14px !important;
			font-weight: 500 !important;
			color: #646970 !important;
			text-decoration: none !important;
			background: transparent !important;
			border: none !important;
			border-bottom: 3px solid transparent !important;
			border-radius: 0 !important;
			margin: 0 0 -2px 0 !important;
			transition: color 0.15s ease, border-color 0.15s ease, background-color 0.15s ease !important;
			box-shadow: none !important;
			outline: none !important;
		}
		.dearc-tab-nav .nav-tab .dashicons {
			font-size: 18px;
			width: 18px;
			height: 18px;
			line-height: 1;
			color: #8c8f94;
			display: inline-flex;
			align-items: center;
			justify-content: center;
			transition: color 0.15s ease;
		}
		.dearc-tab-nav .nav-tab:hover {
			color: #1d2327 !important;
			border-bottom-color: #c3c4c7 !important;
			background: rgba(0, 0, 0, 0.02) !important;
		}
		.dearc-tab-nav .nav-tab:hover .dashicons {
			color: #1d2327;
		}
		.dearc-tab-nav .nav-tab.nav-tab-active,
		.dearc-tab-nav .nav-tab.nav-tab-active:hover,
		.dearc-tab-nav .nav-tab.nav-tab-active:focus {
			color: #2271b1 !important;
			font-weight: 600 !important;
			border-bottom: 3px solid #2271b1 !important;
			background: transparent !important;
		}
		.dearc-tab-nav .nav-tab.nav-tab-active .dashicons,
		.dearc-tab-nav .nav-tab.nav-tab-active:hover .dashicons {
			color: #2271b1 !important;
		}
		.dearc-tab-panel {
			background: #ffffff;
			border: 1px solid #c3c4c7;
			border-radius: 6px;
			padding: 28px 32px;
			margin-top: 18px;
			box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
			box-sizing: border-box;
			width: 100%;
		}
		.dearc-tab-intro {
			margin: 0 0 22px;
			padding-bottom: 16px;
			border-bottom: 1px solid #f0f0f1;
			color: #50575e;
			font-size: 14.5px;
			line-height: 1.55;
		}
		.dearc-tab-panel .form-table {
			margin-top: 0;
			width: 100%;
			border-collapse: collapse;
		}
		.dearc-tab-panel .form-table th {
			width: 240px;
			padding: 18px 20px 18px 0;
			font-size: 14px;
			font-weight: 600;
			color: #1d2327;
			vertical-align: top;
			line-height: 1.4;
		}
		.dearc-tab-panel .form-table td {
			padding: 16px 0;
			font-size: 14px;
			vertical-align: top;
		}
		.dearc-tab-panel .description {
			font-size: 13.5px;
			line-height: 1.5;
			color: #646970;
			margin-top: 6px;
		}
		.dearc-tab-panel .form-table tr {
			border-bottom: 1px solid #f0f0f1;
		}
		.dearc-tab-panel .form-table tr:last-child {
			border-bottom: none;
		}
		.dearc-cat-checklist {
			max-height: 200px;
			max-width: 440px;
			overflow-y: auto;
			border: 1px solid #c3c4c7;
			border-radius: 6px;
			background: #ffffff;
			padding: 6px;
			box-sizing: border-box;
			box-shadow: inset 0 1px 2px rgba(0, 0, 0, 0.04);
		}
		.dearc-cat-checklist::-webkit-scrollbar {
			width: 6px;
		}
		.dearc-cat-checklist::-webkit-scrollbar-track {
			background: #f0f0f1;
			border-radius: 3px;
		}
		.dearc-cat-checklist::-webkit-scrollbar-thumb {
			background: #c3c4c7;
			border-radius: 3px;
		}
		.dearc-cat-checklist::-webkit-scrollbar-thumb:hover {
			background: #a7aaad;
		}
		.dearc-cat-row {
			display: flex;
			align-items: center;
			gap: 10px;
			padding: 6px 10px;
			border-radius: 4px;
			font-size: 13.5px;
			color: #1d2327;
			cursor: pointer;
			transition: background 0.12s ease;
			margin-bottom: 2px;
			user-select: none;
		}
		.dearc-cat-row:last-child {
			margin-bottom: 0;
		}
		.dearc-cat-row:hover {
			background: #f0f6fc;
		}
		.dearc-cat-row input[type="checkbox"] {
			margin: 0;
			cursor: pointer;
		}
		.dearc-shortcodes-panel {
			max-width: 100%;
			width: 100%;
			margin-top: 4px;
		}
		.dearc-sc-card {
			background: #ffffff;
			border: 1px solid #c3c4c7;
			border-radius: 6px;
			padding: 22px 26px;
			margin-bottom: 20px;
			box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
			transition: box-shadow 0.15s ease, border-color 0.15s ease;
			box-sizing: border-box;
			width: 100%;
		}
		.dearc-sc-card:hover {
			box-shadow: 0 2px 6px rgba(0, 0, 0, 0.06);
		}
		.dearc-sc-card:last-child {
			margin-bottom: 0;
		}
		.dearc-sc-header {
			display: flex;
			align-items: center;
			justify-content: space-between;
			flex-wrap: wrap;
			gap: 12px;
			margin-bottom: 16px;
		}
		.dearc-sc-title {
			margin: 0;
			font-size: 16.5px;
			font-weight: 700;
			color: #1d2327;
			line-height: 1.3;
		}
		.dearc-sc-pill {
			display: inline-flex;
			align-items: center;
			gap: 6px;
			padding: 4px 12px;
			border-radius: 14px;
			border: 1px solid;
			font-size: 13px;
			font-weight: 600;
			cursor: help;
		}
		.dearc-sc-pill .dashicons {
			font-size: 15px;
			width: 15px;
			height: 15px;
			line-height: 1;
		}
		.dearc-sc-snippets {
			display: flex;
			flex-direction: column;
			gap: 12px;
			margin-bottom: 6px;
			width: 100%;
		}
		.dearc-sc-row {
			display: flex;
			align-items: center;
			gap: 12px;
			width: 100%;
		}
		.dearc-sc-input {
			flex: 1 1 auto;
			width: 100%;
			max-width: none;
			font-family: monospace;
			font-size: 14.5px;
			padding: 9px 14px;
			height: auto;
			background: #fdfdfd !important;
			cursor: pointer;
			border: 1px solid #8c8f94;
			border-radius: 4px;
			box-shadow: inset 0 1px 2px rgba(0,0,0,0.04);
			transition: border-color 0.15s ease, box-shadow 0.15s ease;
		}
		.dearc-sc-input:focus {
			border-color: #2271b1 !important;
			box-shadow: 0 0 0 1px #2271b1 !important;
			background: #fff !important;
			outline: none;
		}
		.dearc-copy-btn {
			font-size: 14px !important;
			height: 40px !important;
			line-height: 1 !important;
			padding: 0 16px !important;
			white-space: nowrap;
			display: inline-flex !important;
			align-items: center !important;
			justify-content: center !important;
			gap: 6px !important;
			font-weight: 600 !important;
			flex-shrink: 0;
			cursor: pointer;
		}
		.dearc-copy-btn .dashicons {
			font-size: 17px;
			width: 17px;
			height: 17px;
			line-height: 1;
			display: inline-flex;
			align-items: center;
			justify-content: center;
			margin: 0 !important;
			vertical-align: middle !important;
		}
		.dearc-sc-attrs-bar {
			display: flex;
			align-items: center;
			gap: 10px;
			flex-wrap: wrap;
			margin-top: 16px;
			padding-top: 14px;
			border-top: 1px dashed #dcdcde;
			font-size: 13px;
		}
		.dearc-sc-attrs-label {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			color: #50575e;
			font-size: 13px;
			font-weight: 600;
		}
		.dearc-sc-attrs-label .dashicons {
			font-size: 16px;
			width: 16px;
			height: 16px;
			line-height: 1;
			color: #646970;
		}
		.dearc-sc-attrs-chips {
			display: inline-flex;
			align-items: center;
			gap: 8px;
			flex-wrap: wrap;
		}
		.dearc-attr-chip {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			background: #f0f0f1;
			border: 1px solid #dcdcde;
			border-radius: 14px;
			padding: 4px 11px;
			font-size: 13px;
			color: #1d2327;
			cursor: help;
			transition: all 0.15s ease;
			outline: none;
		}
		.dearc-attr-chip code {
			background: transparent;
			padding: 0;
			font-size: 13px;
			font-weight: 600;
			color: #2271b1;
		}
		.dearc-attr-chip .dashicons {
			font-size: 15px;
			width: 15px;
			height: 15px;
			line-height: 1;
			color: #787c82;
		}
		.dearc-attr-chip .dearc-tooltip-text {
			width: 270px;
			font-size: 13px;
			line-height: 1.45;
			font-weight: normal;
		}
		.dearc-attr-chip .dearc-tooltip-text strong {
			color: #72aee6;
			font-family: monospace;
			font-size: 13px;
		}
	</style>
	<div class="wrap dearc-settings-wrap">
		<div class="dearc-header-bar">
			<div class="dearc-header-left">
				<h1>
					<?php echo esc_html__( 'DearContentica Settings', 'dearcontentica' ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=dearcontentica-report' ) ); ?>" class="button button-secondary dearc-header-report-btn">
						<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>
						<span><?php echo esc_html__( 'View Click Report', 'dearcontentica' ); ?></span>
					</a>
				</h1>
			</div>
			<div class="dearc-header-right">
				<button type="submit" form="dearc-settings-form" class="button button-primary button-large dearc-top-save-btn">
					<?php esc_html_e( 'Save Changes', 'dearcontentica' ); ?>
				</button>
			</div>
		</div>
		<?php settings_errors(); ?>
		<?php
		$conflicting_plugins = dearc_get_conflicting_related_plugins();
		if ( ! empty( $conflicting_plugins ) ) :
			?>
			<div class="notice notice-warning">
				<p>
					<?php
					printf(
						/* translators: %s: comma-separated list of active conflicting plugins */
						esc_html__( 'Another related-posts plugin is active (%s). Showing two boxes can confuse readers and slow pages.', 'dearcontentica' ),
						esc_html( implode( ', ', $conflicting_plugins ) )
					);
					?>
				</p>
			</div>
		<?php endif; ?>

		<form action="options.php" method="post" id="dearc-settings-form">
			<?php settings_fields( 'dearc_settings_group' ); ?>

			<div class="dearc-tabs-header-row">
				<nav class="nav-tab-wrapper dearc-tab-nav" aria-label="<?php esc_attr_e( 'Settings Tabs', 'dearcontentica' ); ?>">
					<a href="#display" class="nav-tab nav-tab-active" data-tab="dearc-tab-display">
						<span class="dashicons dashicons-admin-appearance"></span>
						<?php echo esc_html__( 'Display & Placement', 'dearcontentica' ); ?>
					</a>
					<a href="#exclusions" class="nav-tab" data-tab="dearc-tab-exclusions">
						<span class="dashicons dashicons-shield"></span>
						<?php echo esc_html__( 'Exclusions & Privacy', 'dearcontentica' ); ?>
					</a>
					<a href="#shortcodes" class="nav-tab" data-tab="dearc-tab-shortcodes">
						<span class="dashicons dashicons-shortcode"></span>
						<?php echo esc_html__( 'Shortcodes Guide', 'dearcontentica' ); ?>
					</a>
				</nav>
			</div>

			<!-- Tab 1: Display & Placement -->
			<div id="dearc-tab-display" class="dearc-tab-panel is-active">
				<p class="dearc-tab-intro">
					<?php echo esc_html__( 'Configure the recommendation box appearance, suggestion limits, fallback behavior, and eligible post types.', 'dearcontentica' ); ?>
				</p>
				<?php do_settings_sections( 'dearcontentica_display' ); ?>
				<?php do_settings_sections( 'dearcontentica' ); ?>
			</div>

			<!-- Tab 2: Exclusions & Privacy -->
			<div id="dearc-tab-exclusions" class="dearc-tab-panel" style="display: none;">
				<p class="dearc-tab-intro">
					<?php echo esc_html__( 'Define which content should never be suggested and configure privacy-safe impression and view tracking.', 'dearcontentica' ); ?>
				</p>
				<?php if ( $total_published > 0 && $excluded_coverage > ( $total_published / 2 ) ) : ?>
					<div class="notice notice-warning inline" style="margin: 0 0 16px;">
						<p>
							<?php
							printf(
								/* translators: 1: number of excluded posts, 2: total published posts, 3: percentage */
								esc_html__( 'Warning: The selected excluded categories cover %1$d of %2$d (%3$d%%) published posts. This may severely limit suggestion quality and candidate availability.', 'dearcontentica' ),
								(int) $excluded_coverage,
								(int) $total_published,
								(int) round( ( $excluded_coverage / $total_published ) * 100 )
							);
							?>
						</p>
					</div>
				<?php endif; ?>
				<?php do_settings_sections( 'dearcontentica_exclusions' ); ?>
			</div>

			<!-- Tab 3: Shortcodes Guide -->
			<div id="dearc-tab-shortcodes" class="dearc-tab-panel" style="display: none;">
				<p class="dearc-tab-intro">
					<?php echo esc_html__( 'Use these shortcodes to manually place recommendations anywhere inside post content, page templates, or widget blocks.', 'dearcontentica' ); ?>
				</p>
				<?php dearc_render_shortcode_field(); ?>
			</div>

			<div class="dearc-submit-wrap" style="margin-top: 20px;">
				<?php submit_button(); ?>
			</div>
		</form>
	</div>
	<script>
		document.addEventListener( 'DOMContentLoaded', function() {
			var tabs = document.querySelectorAll( '.dearc-tab-nav .nav-tab' );
			var panels = document.querySelectorAll( '.dearc-tab-panel' );
			var submitWrap = document.querySelector( '.dearc-submit-wrap' );

			function switchTab( targetId ) {
				if ( ! targetId ) return;
				var activeTab = document.querySelector( '.dearc-tab-nav .nav-tab[data-tab="' + targetId + '"]' );
				var activePanel = document.getElementById( targetId );
				if ( ! activeTab || ! activePanel ) return;

				tabs.forEach( function( t ) { t.classList.remove( 'nav-tab-active' ); } );
				panels.forEach( function( p ) { p.style.display = 'none'; p.classList.remove( 'is-active' ); } );

				activeTab.classList.add( 'nav-tab-active' );
				activePanel.style.display = 'block';
				activePanel.classList.add( 'is-active' );

				if ( submitWrap ) {
					submitWrap.style.display = 'block';
				}

				try {
					localStorage.setItem( 'dearc_active_tab', targetId );
				} catch( e ) {}
			}

			tabs.forEach( function( tab ) {
				tab.addEventListener( 'click', function( e ) {
					e.preventDefault();
					var targetId = this.getAttribute( 'data-tab' );
					switchTab( targetId );
					if ( history.replaceState ) {
						history.replaceState( null, null, '#' + targetId.replace( 'dearc-tab-', '' ) );
					}
				} );
			} );

			var hash = window.location.hash ? 'dearc-tab-' + window.location.hash.replace( '#', '' ) : null;
			var saved = null;
			try {
				saved = localStorage.getItem( 'dearc_active_tab' );
			} catch( e ) {}

			var initial = hash || saved || 'dearc-tab-display';
			if ( document.getElementById( initial ) ) {
				switchTab( initial );
			} else {
				switchTab( 'dearc-tab-display' );
			}
		} );
	</script>
	<?php
}

/**
 * Field renderers.
 */
function dearc_render_suggestion_count_field(): void {
	$settings = dearc_get_settings();
	?>
	<input type="number" name="dearc_settings[suggestion_count]" id="dearc_suggestion_count" min="1" max="12" value="<?php echo esc_attr( $settings['suggestion_count'] ); ?>" class="small-text" />
	<p class="description"><?php echo esc_html__( 'Maximum number of related posts to display (1 to 12, default: 4). The box will never show more than this count.', 'dearcontentica' ); ?></p>
	<?php
}

/**
 * Renders the post types setting field.
 *
 * @return void
 */
function dearc_render_post_types_field(): void {
	$settings        = dearc_get_settings();
	$available_types = get_post_types( array( 'public' => true ), 'objects' );
	unset( $available_types['attachment'] );

	foreach ( $available_types as $pt => $obj ) {
		?>
		<label style="display: block; margin-bottom: 4px;">
			<input type="checkbox" name="dearc_settings[enabled_post_types][]" value="<?php echo esc_attr( $pt ); ?>" <?php checked( in_array( $pt, $settings['enabled_post_types'], true ) ); ?> />
			<?php echo esc_html( $obj->labels->name ?? $pt ); ?> (<code><?php echo esc_html( $pt ); ?></code>)
		</label>
		<?php
	}
	?>
	<p class="description"><?php echo esc_html__( 'Post types eligible for related content matching and auto-placement.', 'dearcontentica' ); ?></p>
	<?php
}

/**
 * Renders the auto placement setting field.
 *
 * @return void
 */
function dearc_render_auto_placement_field(): void {
	$settings = dearc_get_settings();
	?>
	<label>
		<input type="checkbox" name="dearc_settings[auto_placement]" value="1" <?php checked( 1, $settings['auto_placement'] ); ?> />
		<?php echo esc_html__( 'Automatically append the Read next box at the end of post content.', 'dearcontentica' ); ?>
	</label>
	<?php
}

/**
 * Renders the shortcode placement and reference guide with click-to-copy buttons and attribute tables.
 *
 * @return void
 */
function dearc_render_shortcode_field(): void {
	?>
	<div class="dearc-shortcodes-panel">
		<!-- Quick Guidance Banner with Tooltips -->
		<div class="dearc-sc-card" style="background: #f6f9fc; border: 1px solid #c5d9ed; border-left: 4px solid #2271b1; padding: 18px 22px; margin-bottom: 22px; border-radius: 6px;">
			<div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
				<div>
					<strong style="color: #1d2327; font-size: 15px;"><?php echo esc_html__( 'Quick Choice Guide: Which shortcode should I use?', 'dearcontentica' ); ?></strong>
					<div style="font-size: 13.5px; color: #50575e; margin-top: 4px;">
						<?php echo esc_html__( 'Hover over the badges below to see how each one chooses articles:', 'dearcontentica' ); ?>
					</div>
				</div>
				<div style="display: flex; gap: 8px; flex-wrap: wrap;">
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" style="background: #e7f5ea; border-color: #b7e1cd; color: #007017; font-weight: 600;">
						<code style="color: #007017; font-weight: 600;">[dearcontentica]</code>
						<span class="dashicons dashicons-info" aria-hidden="true" style="color: #007017;"></span>
						<span class="dearc-tooltip-text" role="tooltip" style="width: 280px;">
							<strong>[dearcontentica]</strong><br>
							<?php echo esc_html__( 'Matches this article: Shows stories on the same topic as the page being read. Best placed at the bottom of blog posts.', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" style="background: #eef5fa; border-color: #c5d9ed; color: #135e96; font-weight: 600;">
						<code style="color: #135e96; font-weight: 600;">[dearcontentica_recommendations]</code>
						<span class="dashicons dashicons-info" aria-hidden="true" style="color: #135e96;"></span>
						<span class="dearc-tooltip-text" role="tooltip" style="width: 280px;">
							<strong>[dearcontentica_recommendations]</strong><br>
							<?php echo esc_html__( 'Matches reader\'s taste: Shows stories based on what this person has been reading on your site.', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 1. Related Articles -->
		<div class="dearc-sc-card" style="border-left: 4px solid #00a32a;">
			<div class="dearc-sc-header">
				<h4 class="dearc-sc-title"><?php echo esc_html__( 'Related Articles', 'dearcontentica' ); ?></h4>
				<span class="dearc-sc-pill dearc-tooltip-wrap" tabindex="0" role="button" style="background: #e7f5ea; color: #007017; border-color: #b7e1cd;">
					<span class="dashicons dashicons-media-document" aria-hidden="true"></span>
					<?php echo esc_html__( 'Based on This Post', 'dearcontentica' ); ?>
					<span class="dearc-tooltip-text" role="tooltip" style="width: 260px;">
						<strong><?php echo esc_html__( 'Based on This Post', 'dearcontentica' ); ?></strong><br>
						<?php echo esc_html__( 'Shows stories that match the topic and category of the current article. (For example, a tech post shows other tech posts).', 'dearcontentica' ); ?>
					</span>
				</span>
			</div>
			<div class="dearc-sc-snippets">
				<div class="dearc-sc-row">
					<input type="text" readonly value="[dearcontentica]" id="dearc-shortcode-code" class="regular-text dearc-sc-input" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
					<button type="button" class="button button-secondary dearc-copy-btn" onclick="dearcCopyShortcode(this, '[dearcontentica]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
					</button>
				</div>
				<div class="dearc-sc-row">
					<input type="text" readonly value='[dearcontentica_related_articles count="4" heading="Related stories"]' class="regular-text dearc-sc-input" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
					<button type="button" class="button button-secondary dearc-copy-btn" onclick="dearcCopyShortcode(this, '[dearcontentica_related_articles count=&quot;4&quot; heading=&quot;Related stories&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
					</button>
				</div>
			</div>
			<div class="dearc-sc-attrs-bar">
				<span class="dearc-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'dearcontentica' ); ?></strong>
				</span>
				<div class="dearc-sc-attrs-chips">
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'dearcontentica' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of suggestions to display (1 to 12). Overrides the global setting.', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'dearcontentica' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom heading text above the recommendation cards.', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'fallback attribute info', 'dearcontentica' ); ?>">
						<code>fallback</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>fallback</strong><br>
							<?php echo esc_html__( 'Fallback behavior if not enough matches found: "hide" (default) or "latest".', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'layout attribute info', 'dearcontentica' ); ?>">
						<code>layout</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>layout</strong><br>
							<?php echo esc_html__( 'Display style: "grid" (default) or "list" (compact news row with right thumbnail).', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'show_date attribute info', 'dearcontentica' ); ?>">
						<code>show_date</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>show_date</strong><br>
							<?php echo esc_html__( 'Display publication date: "yes" or "no" (default "no").', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 2. Recent Articles -->
		<div class="dearc-sc-card" style="border-left: 4px solid #72aee6;">
			<div class="dearc-sc-header">
				<h4 class="dearc-sc-title"><?php echo esc_html__( 'Recent Articles', 'dearcontentica' ); ?></h4>
				<span class="dearc-sc-pill dearc-tooltip-wrap" tabindex="0" role="button" style="background: #f0f0f1; color: #50575e; border-color: #dcdcde;">
					<span class="dashicons dashicons-clock" aria-hidden="true"></span>
					<?php echo esc_html__( 'Newest First', 'dearcontentica' ); ?>
					<span class="dearc-tooltip-text" role="tooltip" style="width: 250px;">
						<strong><?php echo esc_html__( 'Newest First', 'dearcontentica' ); ?></strong><br>
						<?php echo esc_html__( 'Shows the most recently published articles on your site.', 'dearcontentica' ); ?>
					</span>
				</span>
			</div>
			<div class="dearc-sc-snippets">
				<div class="dearc-sc-row">
					<input type="text" readonly value='[dearcontentica_recent_articles count="4"]' class="regular-text dearc-sc-input" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
					<button type="button" class="button button-secondary dearc-copy-btn" onclick="dearcCopyShortcode(this, '[dearcontentica_recent_articles count=&quot;4&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
					</button>
				</div>
			</div>
			<div class="dearc-sc-attrs-bar">
				<span class="dearc-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'dearcontentica' ); ?></strong>
				</span>
				<div class="dearc-sc-attrs-chips">
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'dearcontentica' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of articles to display (1 to 12, default 4).', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'category attribute info', 'dearcontentica' ); ?>">
						<code>category</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>category</strong><br>
							<?php echo esc_html__( 'Optional comma-separated category slugs or term IDs to filter by.', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'dearcontentica' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom heading text (default: "Recent articles").', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'exclude_current attribute info', 'dearcontentica' ); ?>">
						<code>exclude_current</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>exclude_current</strong><br>
							<?php echo esc_html__( 'Exclude the current post on singular views ("yes" or "no", default "yes").', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 3. Most Read & Trending -->
		<div class="dearc-sc-card" style="border-left: 4px solid #dba617;">
			<div class="dearc-sc-header">
				<h4 class="dearc-sc-title"><?php echo esc_html__( 'Most Read & Trending', 'dearcontentica' ); ?></h4>
				<span class="dearc-sc-pill dearc-tooltip-wrap" tabindex="0" role="button" style="background: #fdf3e7; color: #995c00; border-color: #f6d8ae;">
					<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>
					<?php echo esc_html__( 'Most Popular', 'dearcontentica' ); ?>
					<span class="dearc-tooltip-text" role="tooltip" style="width: 250px;">
						<strong><?php echo esc_html__( 'Most Popular', 'dearcontentica' ); ?></strong><br>
						<?php echo esc_html__( 'Shows articles with the highest view counts over the last 2 days (trending), week, or month.', 'dearcontentica' ); ?>
					</span>
				</span>
			</div>
			<div class="dearc-sc-snippets">
				<div class="dearc-sc-row">
					<input type="text" readonly value='[dearcontentica_most_read period="2" count="4" heading="Trending stories"]' class="regular-text dearc-sc-input" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
					<button type="button" class="button button-secondary dearc-copy-btn" onclick="dearcCopyShortcode(this, '[dearcontentica_most_read period=&quot;2&quot; count=&quot;4&quot; heading=&quot;Trending stories&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
					</button>
				</div>
				<div class="dearc-sc-row">
					<input type="text" readonly value='[dearcontentica_most_read period="30" count="4"]' class="regular-text dearc-sc-input" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
					<button type="button" class="button button-secondary dearc-copy-btn" onclick="dearcCopyShortcode(this, '[dearcontentica_most_read period=&quot;30&quot; count=&quot;4&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
					</button>
				</div>
			</div>
			<div class="dearc-sc-attrs-bar">
				<span class="dearc-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'dearcontentica' ); ?></strong>
				</span>
				<div class="dearc-sc-attrs-chips">
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'period attribute info', 'dearcontentica' ); ?>">
						<code>period</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>period</strong><br>
							<?php echo esc_html__( 'Time window: "2" (trending 48h), "7" (week), "30" (month, default), "all" (all-time), or whole days (1 to 365).', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'dearcontentica' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of articles to display (1 to 12, default 4).', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'category attribute info', 'dearcontentica' ); ?>">
						<code>category</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>category</strong><br>
							<?php echo esc_html__( 'Optional comma-separated category slugs or term IDs to filter by.', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'dearcontentica' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom heading text (default: "Most read").', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'exclude_current attribute info', 'dearcontentica' ); ?>">
						<code>exclude_current</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>exclude_current</strong><br>
							<?php echo esc_html__( 'Exclude the current post on singular views ("yes" or "no", default "yes").', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 4. Personalized Recommendations -->
		<div class="dearc-sc-card" style="border-left: 4px solid #135e96;">
			<div class="dearc-sc-header">
				<h4 class="dearc-sc-title"><?php echo esc_html__( 'Personalized Recommendations', 'dearcontentica' ); ?></h4>
				<span class="dearc-sc-pill dearc-tooltip-wrap" tabindex="0" role="button" style="background: #eef5fa; color: #135e96; border-color: #c5d9ed;">
					<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
					<?php echo esc_html__( 'Tailored to the Reader', 'dearcontentica' ); ?>
					<span class="dearc-tooltip-text" role="tooltip" style="width: 270px;">
						<strong><?php echo esc_html__( 'Tailored to the Reader', 'dearcontentica' ); ?></strong><br>
						<?php echo esc_html__( 'Learns what each visitor likes to read and suggests articles matching their interests across your site.', 'dearcontentica' ); ?>
					</span>
				</span>
			</div>
			<div class="dearc-sc-snippets">
				<div class="dearc-sc-row">
					<input type="text" readonly value="[dearcontentica_recommendations]" class="regular-text dearc-sc-input" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
					<button type="button" class="button button-secondary dearc-copy-btn" onclick="dearcCopyShortcode(this, '[dearcontentica_recommendations]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
					</button>
				</div>
				<div class="dearc-sc-row">
					<input type="text" readonly value='[dearcontentica_recommendations count="4" heading="Recommended for you"]' class="regular-text dearc-sc-input" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
					<button type="button" class="button button-secondary dearc-copy-btn" onclick="dearcCopyShortcode(this, '[dearcontentica_recommendations count=&quot;4&quot; heading=&quot;Recommended for you&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
					</button>
				</div>
			</div>
			<div class="dearc-sc-attrs-bar">
				<span class="dearc-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'dearcontentica' ); ?></strong>
				</span>
				<div class="dearc-sc-attrs-chips">
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'dearcontentica' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of recommendations to display (1 to 12, default 4).', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'dearcontentica' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom heading text (default: "Recommended for you").', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'exclude_current attribute info', 'dearcontentica' ); ?>">
						<code>exclude_current</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>exclude_current</strong><br>
							<?php echo esc_html__( 'Exclude the current post on singular views ("yes" or "no", default "yes").', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 5. Related Comparison (VS Cards) -->
		<div class="dearc-sc-card" style="border-left: 4px solid #d97706;">
			<div class="dearc-sc-header">
				<h4 class="dearc-sc-title"><?php echo esc_html__( 'Related Comparison (VS Cards)', 'dearcontentica' ); ?></h4>
				<span class="dearc-sc-pill dearc-tooltip-wrap" tabindex="0" role="button" style="background: #fef3c7; color: #92400e; border-color: #fde68a;">
					<span class="dashicons dashicons-forms" aria-hidden="true"></span>
					<?php echo esc_html__( 'Side-by-Side VS', 'dearcontentica' ); ?>
					<span class="dearc-tooltip-text" role="tooltip" style="width: 270px;">
						<strong><?php echo esc_html__( 'Side-by-Side VS', 'dearcontentica' ); ?></strong><br>
						<?php echo esc_html__( 'Displays the current article side-by-side with related competitors in an attractive VS card, with optional prices and specs.', 'dearcontentica' ); ?>
					</span>
				</span>
			</div>
			<div class="dearc-sc-snippets">
				<div class="dearc-sc-row">
					<input type="text" readonly value="[dearcontentica_comparison]" class="regular-text dearc-sc-input" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
					<button type="button" class="button button-secondary dearc-copy-btn" onclick="dearcCopyShortcode(this, '[dearcontentica_comparison]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
					</button>
				</div>
				<div class="dearc-sc-row">
					<input type="text" readonly value='[dearcontentica_comparison count="2" heading="Related Comparison"]' class="regular-text dearc-sc-input" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
					<button type="button" class="button button-secondary dearc-copy-btn" onclick="dearcCopyShortcode(this, '[dearcontentica_comparison count=&quot;2&quot; heading=&quot;Related Comparison&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
					</button>
				</div>
			</div>
			<div class="dearc-sc-attrs-bar">
				<span class="dearc-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'dearcontentica' ); ?></strong>
				</span>
				<div class="dearc-sc-attrs-chips">
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'dearcontentica' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of comparison pairs to display (1 to 6, default 2).', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'dearcontentica' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom section title (default: "Related Comparison").', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'compare_to attribute info', 'dearcontentica' ); ?>">
						<code>compare_to</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>compare_to</strong><br>
							<?php echo esc_html__( 'Optional comma-separated post IDs to compare against specific items. If omitted, uses top related matches.', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'meta_key attribute info', 'dearcontentica' ); ?>">
						<code>meta_key</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>meta_key</strong><br>
							<?php echo esc_html__( 'Optional custom field key to display as price or spec (e.g. "_price", "price").', 'dearcontentica' ); ?>
						</span>
					</span>
					<span class="dearc-attr-chip dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'show_date attribute info', 'dearcontentica' ); ?>">
						<code>show_date</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong>show_date</strong><br>
							<?php echo esc_html__( 'Display publish date if no price meta exists: "yes" or "no".', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>
	</div>
	<script>
		function dearcCopyShortcode(btn, text) {
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text);
			} else {
				var ta = document.createElement('textarea');
				ta.value = text;
				ta.style.position = 'fixed';
				ta.style.opacity = '0';
				document.body.appendChild(ta);
				ta.select();
				document.execCommand('copy');
				document.body.removeChild(ta);
			}
			var orig = btn.innerHTML;
			btn.innerHTML = '<span class="dashicons dashicons-yes-alt" style="vertical-align: text-top; font-size: 16px; width: 16px; height: 16px; margin-right: 4px;"></span>' + <?php echo wp_json_encode( __( 'Copied!', 'dearcontentica' ) ); ?>;
			setTimeout(function() { btn.innerHTML = orig; }, 2000);
		}
	</script>
	<?php
}

/**
 * Renders the display layout setting field.
 *
 * @return void
 */
function dearc_render_display_layout_field(): void {
	$settings = dearc_get_settings();
	$layout   = $settings['display_layout'] ?? 'grid';
	?>
	<fieldset>
		<legend class="screen-reader-text"><span><?php echo esc_html__( 'Display layout', 'dearcontentica' ); ?></span></legend>
		<label style="display: block; margin-bottom: 8px;">
			<input type="radio" name="dearc_settings[display_layout]" value="grid" <?php checked( 'grid', $layout ); ?> />
			<strong><?php echo esc_html__( 'Grid cards (Recommended)', 'dearcontentica' ); ?></strong>
			<span class="description" style="display: block; margin-left: 24px;"><?php echo esc_html__( 'Classic card grid with featured images on top and article title below.', 'dearcontentica' ); ?></span>
		</label>
		<label style="display: block;">
			<input type="radio" name="dearc_settings[display_layout]" value="list" <?php checked( 'list', $layout ); ?> />
			<strong><?php echo esc_html__( 'Horizontal list (News feed style)', 'dearcontentica' ); ?></strong>
			<span class="description" style="display: block; margin-left: 24px;"><?php echo esc_html__( 'Compact horizontal rows with title and date on the left and thumbnail on the right, matching modern news portals.', 'dearcontentica' ); ?></span>
		</label>
	</fieldset>
	<?php
}

/**
 * Renders the show publish date setting field.
 *
 * @return void
 */
function dearc_render_show_date_field(): void {
	$settings = dearc_get_settings();
	?>
	<label for="dearc_show_date">
		<input type="checkbox" name="dearc_settings[show_date]" id="dearc_show_date" value="1" <?php checked( 1, $settings['show_date'] ); ?> />
		<?php echo esc_html__( 'Display article publication date below the title.', 'dearcontentica' ); ?>
	</label>
	<?php
}

/**
 * Renders the fallback first content image setting field.
 *
 * @return void
 */
function dearc_render_fallback_first_image_field(): void {
	$settings = dearc_get_settings();
	?>
	<label for="dearc_fallback_first_image">
		<input type="checkbox" name="dearc_settings[fallback_first_image]" id="dearc_fallback_first_image" value="1" <?php checked( 1, $settings['fallback_first_image'] ); ?> />
		<?php echo esc_html__( 'Automatically use the first image from article content if no featured image is set.', 'dearcontentica' ); ?>
	</label>
	<?php
}

/**
 * Renders the fallback mode setting field.
 *
 * @return void
 */
function dearc_render_fallback_mode_field(): void {
	$settings = dearc_get_settings();
	$mode     = $settings['fallback_mode'] ?? 'hide';
	?>
	<fieldset>
		<legend class="screen-reader-text"><span><?php echo esc_html__( 'If not enough related posts', 'dearcontentica' ); ?></span></legend>
		<label style="display: block; margin-bottom: 8px;">
			<input type="radio" name="dearc_settings[fallback_mode]" value="hide" <?php checked( 'hide', $mode ); ?> />
			<strong><?php echo esc_html__( 'Show only real matches (Recommended)', 'dearcontentica' ); ?></strong>
			<span class="description" style="display: block; margin-left: 24px;"><?php echo esc_html__( 'Shows whatever close matches exist, and hides the box if none are found. Never shows unrelated posts.', 'dearcontentica' ); ?></span>
		</label>
		<label style="display: block;">
			<input type="radio" name="dearc_settings[fallback_mode]" value="latest" <?php checked( 'latest', $mode ); ?> />
			<strong><?php echo esc_html__( 'Fill empty spots with latest posts', 'dearcontentica' ); ?></strong>
			<span class="description" style="display: block; margin-left: 24px;"><?php echo esc_html__( 'Shows close matches first, then tops up remaining cards with newest posts under a "Latest posts" heading. Filler posts do not record analytics.', 'dearcontentica' ); ?></span>
		</label>
	</fieldset>
	<?php
}

/**
 * Renders the heading text setting field.
 *
 * @return void
 */
function dearc_render_heading_text_field(): void {
	$settings = dearc_get_settings();
	?>
	<input type="text" name="dearc_settings[heading_text]" id="dearc_heading_text" value="<?php echo esc_attr( $settings['heading_text'] ); ?>" class="regular-text" />
	<p class="description"><?php echo esc_html__( 'Heading displayed above the cards (default: "Read next").', 'dearcontentica' ); ?></p>
	<?php
}

/**
 * Renders the excluded categories setting field.
 *
 * @return void
 */
function dearc_render_excluded_categories_field(): void {
	$settings   = dearc_get_settings();
	$categories = get_categories( array( 'hide_empty' => false ) );

	if ( empty( $categories ) ) {
		echo '<p>' . esc_html__( 'No categories found.', 'dearcontentica' ) . '</p>';
		return;
	}

	echo '<div class="dearc-cat-checklist">';
	foreach ( $categories as $cat ) {
		?>
		<label class="dearc-cat-row">
			<input type="checkbox" name="dearc_settings[excluded_categories][]" value="<?php echo esc_attr( $cat->term_id ); ?>" <?php checked( in_array( (int) $cat->term_id, $settings['excluded_categories'], true ) ); ?> />
			<span><?php echo esc_html( $cat->name ); ?></span>
		</label>
		<?php
	}
	echo '</div>';
	?>
	<p class="description"><?php echo esc_html__( 'Posts in these categories will not appear as suggestions or fallbacks.', 'dearcontentica' ); ?></p>
	<?php
}

/**
 * Renders the excluded post IDs setting field.
 *
 * @return void
 */
function dearc_render_excluded_post_ids_field(): void {
	$settings = dearc_get_settings();
	$val      = ! empty( $settings['excluded_post_ids'] ) ? implode( ', ', $settings['excluded_post_ids'] ) : '';
	?>
	<input type="text" name="dearc_settings[excluded_post_ids]" id="dearc_excluded_post_ids" value="<?php echo esc_attr( $val ); ?>" class="regular-text" placeholder="e.g. 12, 45, 88" />
	<p class="description"><?php echo esc_html__( 'Comma-separated post IDs to exclude from suggestions and fallback.', 'dearcontentica' ); ?></p>
	<?php
}

/**
 * Renders the track impressions setting field.
 *
 * @return void
 */
function dearc_render_track_impressions_field(): void {
	$settings = dearc_get_settings();
	?>
	<label>
		<input type="checkbox" name="dearc_settings[track_impressions]" id="dearc_track_impressions" value="1" <?php checked( 1, $settings['track_impressions'] ); ?> />
		<?php echo esc_html__( 'Record anonymous daily suggestion views when the suggestions box enters the viewport.', 'dearcontentica' ); ?>
	</label>
	<p class="description"><?php echo esc_html__( 'Collects zero personal data. Disable to turn off impression beacons and queries completely.', 'dearcontentica' ); ?></p>
	<?php
}

/**
 * Renders the ignore editor views setting field.
 *
 * @return void
 */
function dearc_render_ignore_editor_views_field(): void {
	$settings = dearc_get_settings();
	?>
	<label>
		<input type="checkbox" name="dearc_settings[ignore_editor_views]" id="dearc_ignore_editor_views" value="1" <?php checked( 1, $settings['ignore_editor_views'] ); ?> />
		<?php echo esc_html__( 'Do not count views from logged-in users who can edit posts.', 'dearcontentica' ); ?>
	</label>
	<p class="description"><?php echo esc_html__( 'Prevents authors and editors from inflating view counts while drafting and previewing.', 'dearcontentica' ); ?></p>
	<?php
}

