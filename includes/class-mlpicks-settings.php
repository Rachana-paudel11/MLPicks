<?php
/**
 * Settings administration page and Settings API handling.
 *
 * @package MLPicks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Retrieve plugin settings with sensible defaults.
 *
 * @return array<string, mixed> Settings array.
 */
function mlpicks_get_settings(): array {
	$defaults = array(
		'suggestion_count'     => 4,
		'enabled_post_types'   => array( 'post' ),
		'auto_placement'       => 1,
		'fallback_mode'        => 'hide',
		'display_layout'       => 'grid',
		'show_date'            => 0,
		'show_category'        => 0,
		'show_reading_time'    => 0,
		'enable_inline'        => 0,
		'inline_paragraph'     => 3,
		'inline_heading'       => __( 'Read next:', 'mlpicks' ),
		'fallback_first_image' => 1,
		'track_impressions'    => 1,
		'ignore_editor_views'  => 1,
		'heading_text'          => __( 'Read next', 'mlpicks' ),
		'excluded_categories'   => array(),
		'exclude_uncategorized' => 0,
		'excluded_post_ids'     => array(),
	);

	$settings = get_option( 'mlpicks_settings', null );
	if ( null === $settings ) {
		$legacy = get_option( 'mlpicks_settings', null );
		if ( is_array( $legacy ) ) {
			$settings = $legacy;
			update_option( 'mlpicks_settings', $settings );
		} else {
			$settings = array();
		}
	}

	$merged = wp_parse_args( $settings, $defaults );

	// Ensure correct types.
	$merged['suggestion_count']     = max( 1, min( 12, (int) $merged['suggestion_count'] ) );
	$merged['enabled_post_types']   = is_array( $merged['enabled_post_types'] ) ? array_values( array_unique( $merged['enabled_post_types'] ) ) : array( 'post' );
	$merged['auto_placement']       = ! empty( $merged['auto_placement'] ) ? 1 : 0;
	$merged['fallback_mode']        = ( isset( $merged['fallback_mode'] ) && 'latest' === $merged['fallback_mode'] ) ? 'latest' : 'hide';
	$merged['display_layout']       = ( isset( $merged['display_layout'] ) && 'list' === $merged['display_layout'] ) ? 'list' : 'grid';
	$merged['show_date']            = ! empty( $merged['show_date'] ) ? 1 : 0;
	$merged['show_category']        = ! empty( $merged['show_category'] ) ? 1 : 0;
	$merged['show_reading_time']    = ! empty( $merged['show_reading_time'] ) ? 1 : 0;
	$merged['enable_inline']        = ! empty( $merged['enable_inline'] ) ? 1 : 0;
	$merged['inline_paragraph']     = max( 1, min( 20, (int) ( $merged['inline_paragraph'] ?? 3 ) ) );
	$merged['inline_heading']       = ! empty( $merged['inline_heading'] ) ? (string) $merged['inline_heading'] : __( 'Read next:', 'mlpicks' );
	$merged['fallback_first_image'] = ! empty( $merged['fallback_first_image'] ) ? 1 : 0;
	$merged['track_impressions']    = ! empty( $merged['track_impressions'] ) ? 1 : 0;
	$merged['ignore_editor_views']  = ! empty( $merged['ignore_editor_views'] ) ? 1 : 0;
	$merged['heading_text']         = ! empty( $merged['heading_text'] ) ? (string) $merged['heading_text'] : __( 'Read next', 'mlpicks' );
	$merged['excluded_categories']  = is_array( $merged['excluded_categories'] ) ? array_map( 'absint', $merged['excluded_categories'] ) : array();
	$merged['exclude_uncategorized'] = ! empty( $merged['exclude_uncategorized'] ) ? 1 : 0;
	$merged['excluded_post_ids']    = is_array( $merged['excluded_post_ids'] ) ? array_map( 'absint', $merged['excluded_post_ids'] ) : array();

	return $merged;
}

/**
 * Retrieve enabled post types from settings.
 *
 * @return string[] Array of enabled post type names.
 */
function mlpicks_get_enabled_post_types(): array {
	$settings   = mlpicks_get_settings();
	$configured = ! empty( $settings['enabled_post_types'] ) ? $settings['enabled_post_types'] : array( 'post' );
	$post_types = apply_filters( 'mlpicks_post_types', $configured );
	return is_array( $post_types ) ? array_values( array_unique( array_map( 'sanitize_key', $post_types ) ) ) : array( 'post' );
}

/**
 * Check if a post belongs exclusively to the default "Uncategorized" category (or has no assigned categories).
 *
 * @param int|WP_Post $post Post ID or WP_Post instance.
 * @return bool True if the post is effectively uncategorized.
 */
function mlpicks_is_post_uncategorized( $post ): bool {
	if ( $post instanceof WP_Post ) {
		$post_id   = (int) $post->ID;
		$post_type = (string) $post->post_type;
	} else {
		$post_id   = (int) $post;
		$post_type = (string) get_post_type( $post_id );
	}

	if ( $post_id <= 0 ) {
		return false;
	}

	// If the post type does not support the 'category' taxonomy, it is not subject to default category checks.
	if ( '' === $post_type || ! is_object_in_taxonomy( $post_type, 'category' ) ) {
		return false;
	}

	$post_cats = wp_get_post_categories( $post_id );
	if ( empty( $post_cats ) ) {
		return true;
	}

	$default_cat = (int) get_option( 'default_category', 0 );
	if ( $default_cat <= 0 ) {
		return false;
	}

	foreach ( $post_cats as $cat_id ) {
		if ( (int) $cat_id !== $default_cat ) {
			return false; // Found a legitimate assigned category.
		}
	}

	return true;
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
function mlpicks_is_suggestable_post( $post ): bool {
	if ( is_int( $post ) || is_numeric( $post ) ) {
		$post = get_post( (int) $post );
	}

	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}

	if ( 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
		return false;
	}

	$enabled_types = mlpicks_get_enabled_post_types();
	if ( ! in_array( $post->post_type, $enabled_types, true ) ) {
		return false;
	}

	$settings          = mlpicks_get_settings();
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

	// Exclude posts belonging exclusively to default Uncategorized category if enabled.
	if ( ! empty( $settings['exclude_uncategorized'] ) && mlpicks_is_post_uncategorized( $post ) ) {
		return false;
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
 * Validate whether a custom field meta_key is permitted for comparison display and feature extraction.
 *
 * Enforces an administrator-controlled allowlist to prevent arbitrary internal/private post meta disclosure.
 *
 * @param string $meta_key Custom field key to test.
 * @return bool True if permitted, false otherwise.
 */
function mlpicks_is_allowed_comparison_meta_key( string $meta_key ): bool {
	$meta_key = sanitize_key( trim( $meta_key ) );
	if ( '' === $meta_key ) {
		return false;
	}

	$default_allowed = array(
		'price',
		'_price',
		'regular_price',
		'_regular_price',
		'sale_price',
		'_sale_price',
		'rating',
		'_rating',
		'score',
		'brand',
		'model',
		'sku',
		'_sku',
	);

	/**
	 * Filter allowed comparison custom field meta keys.
	 *
	 * @param string[] $default_allowed Array of allowed meta keys.
	 */
	$allowed = (array) apply_filters( 'mlpicks_allowed_comparison_meta_keys', $default_allowed );
	$allowed = array_map( 'sanitize_key', $allowed );

	return in_array( $meta_key, $allowed, true );
}

/**
 * Register MLPicks settings and fields via Settings API.
 *
 * @return void
 */
function mlpicks_register_settings(): void {
	register_setting(
		'mlpicks_settings_group',
		'mlpicks_settings',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'mlpicks_sanitize_settings',
			'default'           => array(
				'suggestion_count'     => 4,
				'enabled_post_types'   => array( 'post' ),
				'auto_placement'       => 1,
				'fallback_mode'        => 'hide',
				'display_layout'       => 'grid',
				'show_date'            => 0,
				'fallback_first_image' => 1,
				'track_impressions'    => 1,
				'heading_text'          => __( 'Read next', 'mlpicks' ),
				'excluded_categories'   => array(),
				'exclude_uncategorized' => 0,
				'excluded_post_ids'     => array(),
			),
		)
	);

	// Tab 1: Display & Placement section.
	add_settings_section(
		'mlpicks_display_section',
		'',
		'__return_null',
		'mlpicks_display'
	);

	add_settings_field(
		'mlpicks_heading_text',
		__( 'Heading text', 'mlpicks' ),
		'mlpicks_render_heading_text_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_suggestion_count',
		__( 'Number of suggestions', 'mlpicks' ),
		'mlpicks_render_suggestion_count_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_display_layout',
		__( 'Display layout', 'mlpicks' ),
		'mlpicks_render_display_layout_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_show_date',
		__( 'Show publish date', 'mlpicks' ),
		'mlpicks_render_show_date_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_show_category',
		__( 'Show category badge', 'mlpicks' ),
		'mlpicks_render_show_category_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_show_reading_time',
		__( 'Show reading time', 'mlpicks' ),
		'mlpicks_render_show_reading_time_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_enable_inline',
		__( 'Mid-article inline box', 'mlpicks' ),
		'mlpicks_render_enable_inline_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_inline_paragraph',
		__( 'Inline injection position', 'mlpicks' ),
		'mlpicks_render_inline_paragraph_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_inline_heading',
		__( 'Inline heading text', 'mlpicks' ),
		'mlpicks_render_inline_heading_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_fallback_first_image',
		__( 'Fallback image', 'mlpicks' ),
		'mlpicks_render_fallback_first_image_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_fallback_mode',
		__( 'If not enough related posts', 'mlpicks' ),
		'mlpicks_render_fallback_mode_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_auto_placement',
		__( 'Automatic placement', 'mlpicks' ),
		'mlpicks_render_auto_placement_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	add_settings_field(
		'mlpicks_enabled_post_types',
		__( 'Enabled post types', 'mlpicks' ),
		'mlpicks_render_post_types_field',
		'mlpicks_display',
		'mlpicks_display_section'
	);

	// Tab 2: Exclusions & Privacy section.
	add_settings_section(
		'mlpicks_exclusions_section',
		'',
		'__return_null',
		'mlpicks_exclusions'
	);

	add_settings_field(
		'mlpicks_excluded_categories',
		__( 'Categories to exclude', 'mlpicks' ),
		'mlpicks_render_excluded_categories_field',
		'mlpicks_exclusions',
		'mlpicks_exclusions_section'
	);

	add_settings_field(
		'mlpicks_exclude_uncategorized',
		__( 'Uncategorized posts', 'mlpicks' ),
		'mlpicks_render_exclude_uncategorized_field',
		'mlpicks_exclusions',
		'mlpicks_exclusions_section'
	);

	add_settings_field(
		'mlpicks_excluded_post_ids',
		__( 'Post IDs to exclude', 'mlpicks' ),
		'mlpicks_render_excluded_post_ids_field',
		'mlpicks_exclusions',
		'mlpicks_exclusions_section'
	);

	add_settings_field(
		'mlpicks_track_impressions',
		__( 'Track impressions', 'mlpicks' ),
		'mlpicks_render_track_impressions_field',
		'mlpicks_exclusions',
		'mlpicks_exclusions_section'
	);

	add_settings_field(
		'mlpicks_ignore_editor_views',
		__( 'Ignore editor views', 'mlpicks' ),
		'mlpicks_render_ignore_editor_views_field',
		'mlpicks_exclusions',
		'mlpicks_exclusions_section'
	);

	// Fallback empty section on 'mlpicks' for backwards compatibility.
	add_settings_section(
		'mlpicks_main_section',
		'',
		'__return_null',
		'mlpicks'
	);
}
add_action( 'admin_init', 'mlpicks_register_settings' );

/**
 * Sanitize all submitted settings.
 *
 * @param mixed $input Raw form input.
 * @return array<string, mixed> Sanitized options.
 */
function mlpicks_sanitize_settings( $input ): array {
	$sanitized = array();

	// 1. Suggestion count (1 to 12).
	$count                         = isset( $input['suggestion_count'] ) ? absint( $input['suggestion_count'] ) : 4;
	$sanitized['suggestion_count'] = max( 1, min( 12, $count ) );

	// 2. Enabled post types.
	$all_post_types  = get_post_types( array( 'public' => true ), 'names' );
	$submitted_types = isset( $input['enabled_post_types'] ) && is_array( $input['enabled_post_types'] ) ? $input['enabled_post_types'] : array();
	$valid_types     = array();
	foreach ( $submitted_types as $type ) {
		$clean_type = sanitize_key( $type );
		if ( isset( $all_post_types[ $clean_type ] ) ) {
			$valid_types[] = $clean_type;
		}
	}
	if ( empty( $valid_types ) ) {
		$valid_types = array( 'post' );
		add_settings_error(
			'mlpicks_settings',
			'mlpicks_empty_post_types',
			__( 'At least one public post type must be enabled. Restored default "post" type.', 'mlpicks' ),
			'warning'
		);
	}
	$sanitized['enabled_post_types'] = array_values( array_unique( $valid_types ) );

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

	// Show category badge and reading time.
	$sanitized['show_category']     = ! empty( $input['show_category'] ) ? 1 : 0;
	$sanitized['show_reading_time'] = ! empty( $input['show_reading_time'] ) ? 1 : 0;

	// Mid-article inline recommendation settings.
	$sanitized['enable_inline']    = ! empty( $input['enable_inline'] ) ? 1 : 0;
	$sanitized['inline_paragraph'] = isset( $input['inline_paragraph'] ) ? max( 1, min( 20, absint( $input['inline_paragraph'] ) ) ) : 3;
	$inline_hd                     = isset( $input['inline_heading'] ) ? sanitize_text_field( wp_unslash( $input['inline_heading'] ) ) : '';
	$sanitized['inline_heading']   = '' !== $inline_hd ? $inline_hd : __( 'Read next:', 'mlpicks' );

	// 7. Fallback to first image in post content.
	$sanitized['fallback_first_image'] = ! empty( $input['fallback_first_image'] ) ? 1 : 0;

	// 8. Track impressions & editor views.
	$sanitized['track_impressions']   = ! empty( $input['track_impressions'] ) ? 1 : 0;
	$sanitized['ignore_editor_views'] = ! empty( $input['ignore_editor_views'] ) ? 1 : 0;

	// 8. Heading text.
	$heading                   = isset( $input['heading_text'] ) ? sanitize_text_field( wp_unslash( $input['heading_text'] ) ) : '';
	$sanitized['heading_text'] = '' !== $heading ? $heading : __( 'Read next', 'mlpicks' );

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

	// Exclude default Uncategorized category toggle.
	$sanitized['exclude_uncategorized'] = ! empty( $input['exclude_uncategorized'] ) ? 1 : 0;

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
 * Menu position 65 places MLPicks after Plugins.
 *
 * @return void
 */
function mlpicks_register_admin_menus(): void {
	add_menu_page(
		__( 'MLPicks', 'mlpicks' ),
		__( 'MLPicks', 'mlpicks' ),
		'manage_options',
		'mlpicks',
		'mlpicks_render_settings_page',
		'dashicons-randomize',
		65
	);

	add_submenu_page(
		'mlpicks',
		__( 'MLPicks Settings', 'mlpicks' ),
		__( 'Settings', 'mlpicks' ),
		'manage_options',
		'mlpicks',
		'mlpicks_render_settings_page'
	);

	add_submenu_page(
		'mlpicks',
		__( 'MLPicks Report', 'mlpicks' ),
		__( 'Report', 'mlpicks' ),
		'manage_options',
		'mlpicks-report',
		'mlpicks_render_report_page'
	);
}
add_action( 'admin_menu', 'mlpicks_register_admin_menus' );

/**
 * Redirect old admin URLs (under Options and Tools) to the new top-level MLPicks pages.
 *
 * Preserves specific sanitized query args (such as paged or tab) and issues a 302 redirect.
 *
 * @return void
 */
function mlpicks_redirect_old_admin_pages(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	global $pagenow;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

	if ( ( 'options-general.php' === $pagenow || 'admin.php' === $pagenow ) && ( 'mlpicks' === $page || 'dearcontentica' === $page ) ) {
		$target_url = admin_url( 'admin.php?page=mlpicks' );
		if ( 'options-general.php' === $pagenow || 'dearcontentica' === $page ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['tab'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$target_url = add_query_arg( 'tab', sanitize_key( wp_unslash( $_GET['tab'] ) ), $target_url );
			}
			wp_safe_redirect( $target_url, 302 );
			exit;
		}
	}

	if ( ( 'tools.php' === $pagenow || 'admin.php' === $pagenow ) && ( 'mlpicks-report' === $page || 'dearcontentica-report' === $page ) ) {
		if ( 'tools.php' === $pagenow || 'dearcontentica-report' === $page ) {
			$target_url = admin_url( 'admin.php?page=mlpicks-report' );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['paged'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$target_url = add_query_arg( 'paged', absint( $_GET['paged'] ), $target_url );
			}
			wp_safe_redirect( $target_url, 302 );
			exit;
		}
	}
}
add_action( 'admin_init', 'mlpicks_redirect_old_admin_pages' );

/**
 * Detect active conflicting related posts plugins.
 *
 * @return string[] Array of detected plugin names.
 */
function mlpicks_get_conflicting_related_plugins(): array {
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

	return apply_filters( 'mlpicks_conflicting_plugins', $conflicts );
}

/**
 * Render the settings page.
 *
 * @return void
 */
function mlpicks_render_settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Unauthorized access.', 'mlpicks' ), 403 );
	}

	$settings          = mlpicks_get_settings();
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
	<div class="wrap mlpicks-settings-wrap">
		<div class="mlpicks-header-bar">
			<div class="mlpicks-header-left">
				<h1>
					<?php echo esc_html__( 'MLPicks Settings', 'mlpicks' ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=mlpicks-report' ) ); ?>" class="button button-secondary mlpicks-header-report-btn">
						<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>
						<span><?php echo esc_html__( 'View Click Report', 'mlpicks' ); ?></span>
					</a>
				</h1>
			</div>
			<div class="mlpicks-header-right">
				<button type="submit" form="mlpicks-settings-form" class="button button-primary button-large mlpicks-top-save-btn">
					<?php esc_html_e( 'Save Changes', 'mlpicks' ); ?>
				</button>
			</div>
		</div>
		<?php settings_errors(); ?>
		<?php
		$conflicting_plugins = mlpicks_get_conflicting_related_plugins();
		if ( ! empty( $conflicting_plugins ) ) :
			?>
			<div class="notice notice-warning">
				<p>
					<?php
					printf(
						/* translators: %s: comma-separated list of active conflicting plugins */
						esc_html__( 'Another related-posts plugin is active (%s). Showing two boxes can confuse readers and slow pages.', 'mlpicks' ),
						esc_html( implode( ', ', $conflicting_plugins ) )
					);
					?>
				</p>
			</div>
		<?php endif; ?>

		<form action="options.php" method="post" id="mlpicks-settings-form">
			<?php settings_fields( 'mlpicks_settings_group' ); ?>

			<div class="mlpicks-tabs-header-row">
				<nav class="nav-tab-wrapper mlpicks-tab-nav" aria-label="<?php esc_attr_e( 'Settings Tabs', 'mlpicks' ); ?>">
					<a href="#display" class="nav-tab nav-tab-active" data-tab="mlpicks-tab-display">
						<span class="dashicons dashicons-admin-appearance"></span>
						<?php echo esc_html__( 'Display & Placement', 'mlpicks' ); ?>
					</a>
					<a href="#shortcodes" class="nav-tab" data-tab="mlpicks-tab-shortcodes">
						<span class="dashicons dashicons-shortcode"></span>
						<?php echo esc_html__( 'Shortcode', 'mlpicks' ); ?>
					</a>
					<a href="#exclusions" class="nav-tab" data-tab="mlpicks-tab-exclusions">
						<span class="dashicons dashicons-shield"></span>
						<?php echo esc_html__( 'Exclusions & Privacy', 'mlpicks' ); ?>
					</a>
				</nav>
			</div>

			<!-- Tab 1: Display & Placement -->
			<div id="mlpicks-tab-display" class="mlpicks-tab-panel is-active">
				<p class="mlpicks-tab-intro">
					<?php echo esc_html__( 'Configure the recommendation box appearance, suggestion limits, fallback behavior, and eligible post types.', 'mlpicks' ); ?>
				</p>
				<?php do_settings_sections( 'mlpicks_display' ); ?>
				<?php do_settings_sections( 'mlpicks' ); ?>
			</div>

			<!-- Tab 2: Shortcode -->
			<div id="mlpicks-tab-shortcodes" class="mlpicks-tab-panel" style="display: none;">
				<p class="mlpicks-tab-intro">
					<?php echo esc_html__( 'Use these shortcodes to manually place recommendations anywhere inside post content, page templates, or widget blocks.', 'mlpicks' ); ?>
				</p>
				<?php mlpicks_render_shortcode_field(); ?>
			</div>

			<!-- Tab 3: Exclusions & Privacy -->
			<div id="mlpicks-tab-exclusions" class="mlpicks-tab-panel" style="display: none;">
				<p class="mlpicks-tab-intro">
					<?php echo esc_html__( 'Define which content should never be suggested and configure privacy-safe impression and view tracking.', 'mlpicks' ); ?>
				</p>
				<?php if ( $total_published > 0 && $excluded_coverage > ( $total_published / 2 ) ) : ?>
					<div class="notice notice-warning inline" style="margin: 0 0 16px;">
						<p>
							<?php
							printf(
								/* translators: 1: number of excluded posts, 2: total published posts, 3: percentage */
								esc_html__( 'Warning: The selected excluded categories cover %1$d of %2$d (%3$d%%) published posts. This may severely limit suggestion quality and candidate availability.', 'mlpicks' ),
								(int) $excluded_coverage,
								(int) $total_published,
								(int) round( ( $excluded_coverage / $total_published ) * 100 )
							);
							?>
						</p>
					</div>
				<?php endif; ?>
				<?php do_settings_sections( 'mlpicks_exclusions' ); ?>
			</div>

			<div class="mlpicks-submit-wrap" style="margin-top: 20px;">
				<?php submit_button(); ?>
			</div>
		</form>
	</div>
	<?php
}

/**
 * Field renderers.
 */
function mlpicks_render_suggestion_count_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<input type="number" name="mlpicks_settings[suggestion_count]" id="mlpicks_suggestion_count" min="1" max="12" value="<?php echo esc_attr( $settings['suggestion_count'] ); ?>" class="small-text" />
	<p class="description"><?php echo esc_html__( 'Maximum number of related posts to display (1 to 12, default: 4). The box will never show more than this count.', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Renders the post types setting field.
 *
 * @return void
 */
function mlpicks_render_post_types_field(): void {
	$settings        = mlpicks_get_settings();
	$available_types = get_post_types( array( 'public' => true ), 'objects' );
	unset( $available_types['attachment'] );

	foreach ( $available_types as $pt => $obj ) {
		?>
		<label style="display: block; margin-bottom: 4px;">
			<input type="checkbox" name="mlpicks_settings[enabled_post_types][]" value="<?php echo esc_attr( $pt ); ?>" <?php checked( in_array( $pt, $settings['enabled_post_types'], true ) ); ?> />
			<?php echo esc_html( $obj->labels->name ?? $pt ); ?> (<code><?php echo esc_html( $pt ); ?></code>)
		</label>
		<?php
	}
	?>
	<p class="description"><?php echo esc_html__( 'Post types eligible for related content matching and auto-placement. If all types are deselected, "Posts" will automatically remain active as the required fallback.', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Renders the auto placement setting field.
 *
 * @return void
 */
function mlpicks_render_auto_placement_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<label>
		<input type="checkbox" name="mlpicks_settings[auto_placement]" value="1" <?php checked( 1, $settings['auto_placement'] ); ?> />
		<?php echo esc_html__( 'Automatically append the Read next box at the end of post content.', 'mlpicks' ); ?>
	</label>
	<?php
}

/**
 * Renders the shortcode placement and reference guide with click-to-copy buttons and attribute tables.
 *
 * @return void
 */
function mlpicks_render_shortcode_field(): void {
	?>
	<div class="mlpicks-shortcodes-panel">
		<!-- Quick Guidance Banner with Tooltips -->
		<div class="mlpicks-sc-card" style="background: #f6f7f7; border: 1px solid #dcdcde; border-left: 4px solid #2271b1; padding: 16px 20px; margin-bottom: 20px; border-radius: 6px;">
			<div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
				<div>
					<strong style="color: #1d2327; font-size: 14.5px;"><?php echo esc_html__( 'Quick Choice Guide: Which shortcode should I use?', 'mlpicks' ); ?></strong>
					<div style="font-size: 13px; color: #50575e; margin-top: 4px;">
						<?php echo esc_html__( 'Hover over the badges below to see how each one chooses articles:', 'mlpicks' ); ?>
					</div>
				</div>
				<div style="display: flex; gap: 8px; flex-wrap: wrap;">
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" tabindex="0" role="button">
						<code>[mlpicks]</code>
						<span class="dashicons dashicons-info" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip" style="width: 280px;">
							<strong>[mlpicks]</strong><br>
							<?php echo esc_html__( 'Matches this article: Shows stories on the same topic as the page being read. Best placed at the bottom of blog posts.', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" tabindex="0" role="button">
						<code>[mlpicks_recommendations]</code>
						<span class="dashicons dashicons-info" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip" style="width: 280px;">
							<strong>[mlpicks_recommendations]</strong><br>
							<?php echo esc_html__( 'Matches reader\'s taste: Shows stories based on what this person has been reading on your site.', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 1. Related Articles -->
		<div class="mlpicks-sc-card">
			<div class="mlpicks-sc-header">
				<h4 class="mlpicks-sc-title"><?php echo esc_html__( 'Related Articles', 'mlpicks' ); ?></h4>
				<span class="mlpicks-sc-pill mlpicks-tooltip-wrap" tabindex="0" role="button">
					<span class="dashicons dashicons-media-document" aria-hidden="true"></span>
					<?php echo esc_html__( 'Based on This Post', 'mlpicks' ); ?>
					<span class="mlpicks-tooltip-text" role="tooltip" style="width: 260px;">
						<strong><?php echo esc_html__( 'Based on This Post', 'mlpicks' ); ?></strong><br>
						<?php echo esc_html__( 'Shows stories that match the topic and category of the current article. (For example, a tech post shows other tech posts).', 'mlpicks' ); ?>
					</span>
				</span>
			</div>
			<div class="mlpicks-sc-snippets">
				<div class="mlpicks-sc-row">
					<input type="text" value="[mlpicks]" id="mlpicks-shortcode-code" class="regular-text mlpicks-sc-input" data-default="[mlpicks]" spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
				<div class="mlpicks-sc-row">
					<input type="text" value='[mlpicks_related_articles count="4" heading="Related stories"]' class="regular-text mlpicks-sc-input" data-default='[mlpicks_related_articles count="4" heading="Related stories"]' spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks_related_articles count=&quot;4&quot; heading=&quot;Related stories&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
			</div>
			<div class="mlpicks-sc-attrs-bar">
				<span class="mlpicks-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'mlpicks' ); ?></strong>
					<span class="mlpicks-sc-attrs-hint"><?php echo esc_html__( '(Click any attribute to insert or customize)', 'mlpicks' ); ?></span>
				</span>
				<div class="mlpicks-sc-attrs-chips">
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="count" data-default-val="4" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'mlpicks' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of suggestions to display (1 to 12). Overrides the global setting.', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="heading" data-default-val="Related stories" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'mlpicks' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom heading text above the recommendation cards.', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="fallback" data-default-val="latest" data-options="latest,hide" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'fallback attribute info', 'mlpicks' ); ?>">
						<code>fallback</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>fallback</strong><br>
							<?php echo esc_html__( 'Fallback behavior if not enough matches found: "hide" (default) or "latest".', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="layout" data-default-val="grid" data-options="grid,list" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'layout attribute info', 'mlpicks' ); ?>">
						<code>layout</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>layout</strong><br>
							<?php echo esc_html__( 'Display style: "grid" (default) or "list" (compact news row with right thumbnail).', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="show_date" data-default-val="yes" data-options="yes,no" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'show_date attribute info', 'mlpicks' ); ?>">
						<code>show_date</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>show_date</strong><br>
							<?php echo esc_html__( 'Display publication date: "yes" or "no" (default "no").', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 2. Recent Articles -->
		<div class="mlpicks-sc-card">
			<div class="mlpicks-sc-header">
				<h4 class="mlpicks-sc-title"><?php echo esc_html__( 'Recent Articles', 'mlpicks' ); ?></h4>
				<span class="mlpicks-sc-pill mlpicks-tooltip-wrap" tabindex="0" role="button">
					<span class="dashicons dashicons-clock" aria-hidden="true"></span>
					<?php echo esc_html__( 'Newest First', 'mlpicks' ); ?>
					<span class="mlpicks-tooltip-text" role="tooltip" style="width: 250px;">
						<strong><?php echo esc_html__( 'Newest First', 'mlpicks' ); ?></strong><br>
						<?php echo esc_html__( 'Shows the most recently published articles on your site.', 'mlpicks' ); ?>
					</span>
				</span>
			</div>
			<div class="mlpicks-sc-snippets">
				<div class="mlpicks-sc-row">
					<input type="text" value='[mlpicks_recent_articles count="4"]' class="regular-text mlpicks-sc-input" data-default='[mlpicks_recent_articles count="4"]' spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks_recent_articles count=&quot;4&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
			</div>
			<div class="mlpicks-sc-attrs-bar">
				<span class="mlpicks-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'mlpicks' ); ?></strong>
					<span class="mlpicks-sc-attrs-hint"><?php echo esc_html__( '(Click any attribute to insert or customize)', 'mlpicks' ); ?></span>
				</span>
				<div class="mlpicks-sc-attrs-chips">
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="count" data-default-val="4" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'mlpicks' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of articles to display (1 to 12, default 4).', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="category" data-default-val="news" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'category attribute info', 'mlpicks' ); ?>">
						<code>category</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>category</strong><br>
							<?php echo esc_html__( 'Optional comma-separated category slugs or term IDs to filter by.', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="post_type" data-default-val="post" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'post_type attribute info', 'mlpicks' ); ?>">
						<code>post_type</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>post_type</strong><br>
							<?php echo esc_html__( 'Optional post type slug (e.g. "post").', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="heading" data-default-val="Recent articles" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'mlpicks' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom heading text (default: "Recent articles").', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="layout" data-default-val="grid" data-options="grid,list" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'layout attribute info', 'mlpicks' ); ?>">
						<code>layout</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>layout</strong><br>
							<?php echo esc_html__( 'Display style: "grid" (default) or "list" (compact news row).', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="show_date" data-default-val="yes" data-options="yes,no" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'show_date attribute info', 'mlpicks' ); ?>">
						<code>show_date</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>show_date</strong><br>
							<?php echo esc_html__( 'Display publication date: "yes" or "no" (default "no").', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="exclude_current" data-default-val="yes" data-options="yes,no" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'exclude_current attribute info', 'mlpicks' ); ?>">
						<code>exclude_current</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>exclude_current</strong><br>
							<?php echo esc_html__( 'Exclude the current post on singular views ("yes" or "no", default "yes").', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 3. Most Read & Trending -->
		<div class="mlpicks-sc-card">
			<div class="mlpicks-sc-header">
				<h4 class="mlpicks-sc-title"><?php echo esc_html__( 'Most Read & Trending', 'mlpicks' ); ?></h4>
				<span class="mlpicks-sc-pill mlpicks-tooltip-wrap" tabindex="0" role="button">
					<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>
					<?php echo esc_html__( 'Most Popular', 'mlpicks' ); ?>
					<span class="mlpicks-tooltip-text" role="tooltip" style="width: 250px;">
						<strong><?php echo esc_html__( 'Most Popular', 'mlpicks' ); ?></strong><br>
						<?php echo esc_html__( 'Shows articles with the highest view counts over the last 2 days (trending), week, or month.', 'mlpicks' ); ?>
					</span>
				</span>
			</div>
			<div class="mlpicks-sc-snippets">
				<div class="mlpicks-sc-row">
					<input type="text" value='[mlpicks_most_read period="2" count="4" heading="Trending stories"]' class="regular-text mlpicks-sc-input" data-default='[mlpicks_most_read period="2" count="4" heading="Trending stories"]' spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks_most_read period=&quot;2&quot; count=&quot;4&quot; heading=&quot;Trending stories&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
				<div class="mlpicks-sc-row">
					<input type="text" value='[mlpicks_most_read period="30" count="4"]' class="regular-text mlpicks-sc-input" data-default='[mlpicks_most_read period="30" count="4"]' spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks_most_read period=&quot;30&quot; count=&quot;4&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
			</div>
			<div class="mlpicks-sc-attrs-bar">
				<span class="mlpicks-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'mlpicks' ); ?></strong>
					<span class="mlpicks-sc-attrs-hint"><?php echo esc_html__( '(Click any attribute to insert or customize)', 'mlpicks' ); ?></span>
				</span>
				<div class="mlpicks-sc-attrs-chips">
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="period" data-default-val="30" data-options="2,7,30,90,all" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'period attribute info', 'mlpicks' ); ?>">
						<code>period</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>period</strong><br>
							<?php echo esc_html__( 'Choose 1 to 90 days (default: 30), or "all" for lifetime totals.', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="count" data-default-val="4" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'mlpicks' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of articles to display (1 to 12, default 4).', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="category" data-default-val="news" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'category attribute info', 'mlpicks' ); ?>">
						<code>category</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>category</strong><br>
							<?php echo esc_html__( 'Optional comma-separated category slugs or term IDs to filter by.', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="heading" data-default-val="Trending stories" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'mlpicks' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom heading text (default: "Most read").', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="layout" data-default-val="grid" data-options="grid,list" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'layout attribute info', 'mlpicks' ); ?>">
						<code>layout</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>layout</strong><br>
							<?php echo esc_html__( 'Display style: "grid" (default) or "list" (compact news row).', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="show_date" data-default-val="yes" data-options="yes,no" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'show_date attribute info', 'mlpicks' ); ?>">
						<code>show_date</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>show_date</strong><br>
							<?php echo esc_html__( 'Display publication date: "yes" or "no" (default "no").', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="exclude_current" data-default-val="yes" data-options="yes,no" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'exclude_current attribute info', 'mlpicks' ); ?>">
						<code>exclude_current</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>exclude_current</strong><br>
							<?php echo esc_html__( 'Exclude the current post on singular views ("yes" or "no", default "yes").', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 4. Personalized Recommendations -->
		<div class="mlpicks-sc-card">
			<div class="mlpicks-sc-header">
				<h4 class="mlpicks-sc-title"><?php echo esc_html__( 'Personalized Recommendations', 'mlpicks' ); ?></h4>
				<span class="mlpicks-sc-pill mlpicks-tooltip-wrap" tabindex="0" role="button">
					<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
					<?php echo esc_html__( 'Tailored to the Reader', 'mlpicks' ); ?>
					<span class="mlpicks-tooltip-text" role="tooltip" style="width: 270px;">
						<strong><?php echo esc_html__( 'Tailored to the Reader', 'mlpicks' ); ?></strong><br>
						<?php echo esc_html__( 'Learns what each visitor likes to read and suggests articles matching their interests across your site.', 'mlpicks' ); ?>
					</span>
				</span>
			</div>
			<div class="mlpicks-sc-snippets">
				<div class="mlpicks-sc-row">
					<input type="text" value="[mlpicks_recommendations]" class="regular-text mlpicks-sc-input" data-default="[mlpicks_recommendations]" spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks_recommendations]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
				<div class="mlpicks-sc-row">
					<input type="text" value='[mlpicks_recommendations count="4" heading="Recommended for you"]' class="regular-text mlpicks-sc-input" data-default='[mlpicks_recommendations count="4" heading="Recommended for you"]' spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks_recommendations count=&quot;4&quot; heading=&quot;Recommended for you&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
			</div>
			<div class="mlpicks-sc-attrs-bar">
				<span class="mlpicks-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'mlpicks' ); ?></strong>
					<span class="mlpicks-sc-attrs-hint"><?php echo esc_html__( '(Click any attribute to insert or customize)', 'mlpicks' ); ?></span>
				</span>
				<div class="mlpicks-sc-attrs-chips">
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="count" data-default-val="4" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'mlpicks' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of recommendations to display (1 to 12, default 4).', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="layout" data-default-val="grid" data-options="grid,list" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'layout attribute info', 'mlpicks' ); ?>">
						<code>layout</code>
						<span class="mlpicks-tooltip-text" role="tooltip"><?php esc_html_e( 'Choose grid or list. Omit to use the display setting.', 'mlpicks' ); ?></span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="heading" data-default-val="Recommended for you" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'mlpicks' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom heading text (default: "Recommended for you").', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="exclude_current" data-default-val="yes" data-options="yes,no" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'exclude_current attribute info', 'mlpicks' ); ?>">
						<code>exclude_current</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>exclude_current</strong><br>
							<?php echo esc_html__( 'Exclude the current post on singular views ("yes" or "no", default "yes").', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 5. Related Comparison (VS Cards) -->
		<div class="mlpicks-sc-card">
			<div class="mlpicks-sc-header">
				<h4 class="mlpicks-sc-title"><?php echo esc_html__( 'Related Comparison (VS Cards)', 'mlpicks' ); ?></h4>
				<span class="mlpicks-sc-pill mlpicks-tooltip-wrap" tabindex="0" role="button">
					<span class="dashicons dashicons-forms" aria-hidden="true"></span>
					<?php echo esc_html__( 'Side-by-Side VS', 'mlpicks' ); ?>
					<span class="mlpicks-tooltip-text" role="tooltip" style="width: 270px;">
						<strong><?php echo esc_html__( 'Side-by-Side VS', 'mlpicks' ); ?></strong><br>
						<?php echo esc_html__( 'Displays the current article side-by-side with related competitors in an attractive VS card, with optional prices and specs.', 'mlpicks' ); ?>
					</span>
				</span>
			</div>
			<div class="mlpicks-sc-snippets">
				<div class="mlpicks-sc-row">
					<input type="text" value="[mlpicks_comparison]" class="regular-text mlpicks-sc-input" data-default="[mlpicks_comparison]" spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks_comparison]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
				<div class="mlpicks-sc-row">
					<input type="text" value='[mlpicks_comparison count="2" heading="Related Comparison"]' class="regular-text mlpicks-sc-input" data-default='[mlpicks_comparison count="2" heading="Related Comparison"]' spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks_comparison count=&quot;2&quot; heading=&quot;Related Comparison&quot;]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
			</div>
			<div class="mlpicks-sc-attrs-bar">
				<span class="mlpicks-sc-attrs-label">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Supported attributes:', 'mlpicks' ); ?></strong>
					<span class="mlpicks-sc-attrs-hint"><?php echo esc_html__( '(Click any attribute to insert or customize)', 'mlpicks' ); ?></span>
				</span>
				<div class="mlpicks-sc-attrs-chips">
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="count" data-default-val="2" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'count attribute info', 'mlpicks' ); ?>">
						<code>count</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>count</strong><br>
							<?php echo esc_html__( 'Number of comparison pairs to display (1 to 6, default 2).', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="heading" data-default-val="Related Comparison" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'mlpicks' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom section title (default: "Related Comparison").', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="compare_to" data-default-val="12,45" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'compare_to attribute info', 'mlpicks' ); ?>">
						<code>compare_to</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>compare_to</strong><br>
							<?php echo esc_html__( 'Optional comma-separated post IDs to compare against specific items. If omitted, uses top related matches.', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="layout" data-default-val="side-by-side" data-options="side-by-side,stacked" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'layout attribute info', 'mlpicks' ); ?>">
						<code>layout</code>
						<span class="mlpicks-tooltip-text" role="tooltip"><?php esc_html_e( 'Choose side-by-side or stacked.', 'mlpicks' ); ?></span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="meta_key" data-default-val="price" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'meta_key attribute info', 'mlpicks' ); ?>">
						<code>meta_key</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>meta_key</strong><br>
							<?php echo esc_html__( 'Optional custom field key to display as price or spec (e.g. "_price", "price").', 'mlpicks' ); ?>
						</span>
					</span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="show_date" data-default-val="yes" data-options="yes,no" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'show_date attribute info', 'mlpicks' ); ?>">
						<code>show_date</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>show_date</strong><br>
							<?php echo esc_html__( 'Display publish date if no price meta exists: "yes" or "no".', 'mlpicks' ); ?>
							<?php echo esc_html__( 'Display publish date: "yes" or "no".', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>

		<!-- 6. Mid-Article Inline Callout -->
		<div class="mlpicks-sc-card">
			<div class="mlpicks-sc-header">
				<h4 class="mlpicks-sc-title"><?php echo esc_html__( 'Mid-Article Inline Callout', 'mlpicks' ); ?></h4>
				<span class="mlpicks-sc-pill mlpicks-tooltip-wrap" tabindex="0" role="button">
					<span class="dashicons dashicons-align-center" aria-hidden="true"></span>
					<?php echo esc_html__( 'Inline recommendation', 'mlpicks' ); ?>
					<span class="mlpicks-tooltip-text" role="tooltip" style="width: 260px;">
						<?php echo esc_html__( 'Place one recommended article at this exact spot. This shortcode works with automatic placement turned off.', 'mlpicks' ); ?>
					</span>
				</span>
			</div>
			<div class="mlpicks-sc-snippets">
				<div class="mlpicks-sc-row">
					<input type="text" value="[mlpicks_inline]" id="mlpicks-shortcode-inline" class="regular-text mlpicks-sc-input" data-default="[mlpicks_inline]" spellcheck="false" title="<?php esc_attr_e( 'Click or edit shortcode', 'mlpicks' ); ?>" />
					<button type="button" class="button button-secondary mlpicks-copy-btn" onclick="mlpicksCopyShortcode(this, '[mlpicks_inline]');">
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php echo esc_html__( 'Copy Shortcode', 'mlpicks' ); ?>
					</button>
				</div>
				<div class="mlpicks-attr-tags">
					<span class="mlpicks-attr-label"><?php echo esc_html__( 'Click attribute to add:', 'mlpicks' ); ?></span>
					<span class="mlpicks-attr-chip mlpicks-tooltip-wrap" data-attribute="heading" data-default-val="Read next:" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'heading attribute info', 'mlpicks' ); ?>">
						<code>heading</code>
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong>heading</strong><br>
							<?php echo esc_html__( 'Custom inline prefix (default: "Read next:").', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Renders the display layout setting field.
 *
 * @return void
 */
function mlpicks_render_display_layout_field(): void {
	$settings = mlpicks_get_settings();
	$layout   = $settings['display_layout'] ?? 'grid';
	?>
	<fieldset>
		<legend class="screen-reader-text"><span><?php echo esc_html__( 'Display layout', 'mlpicks' ); ?></span></legend>
		<label style="display: block; margin-bottom: 8px;">
			<input type="radio" name="mlpicks_settings[display_layout]" value="grid" <?php checked( 'grid', $layout ); ?> />
			<strong><?php echo esc_html__( 'Grid cards (Recommended)', 'mlpicks' ); ?></strong>
			<span class="description" style="display: block; margin-left: 24px;"><?php echo esc_html__( 'Classic card grid with featured images on top and article title below.', 'mlpicks' ); ?></span>
		</label>
		<label style="display: block;">
			<input type="radio" name="mlpicks_settings[display_layout]" value="list" <?php checked( 'list', $layout ); ?> />
			<strong><?php echo esc_html__( 'Horizontal list (News feed style)', 'mlpicks' ); ?></strong>
			<span class="description" style="display: block; margin-left: 24px;"><?php echo esc_html__( 'Compact horizontal rows with title and date on the left and thumbnail on the right, matching modern news portals.', 'mlpicks' ); ?></span>
		</label>
	</fieldset>
	<?php
}

/**
 * Renders the show publish date setting field.
 *
 * @return void
 */
function mlpicks_render_show_date_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<label for="mlpicks_show_date">
		<input type="checkbox" name="mlpicks_settings[show_date]" id="mlpicks_show_date" value="1" <?php checked( 1, $settings['show_date'] ); ?> />
		<?php echo esc_html__( 'Display article publication date below the title.', 'mlpicks' ); ?>
	</label>
	<?php
}

/**
 * Renders the show category badge setting field.
 *
 * @return void
 */
function mlpicks_render_show_category_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<label for="mlpicks_show_category">
		<input type="checkbox" name="mlpicks_settings[show_category]" id="mlpicks_show_category" value="1" <?php checked( 1, $settings['show_category'] ); ?> />
		<?php echo esc_html__( 'Display the primary category badge/pill on card thumbnails.', 'mlpicks' ); ?>
	</label>
	<?php
}

/**
 * Renders the show estimated reading time setting field.
 *
 * @return void
 */
function mlpicks_render_show_reading_time_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<label for="mlpicks_show_reading_time">
		<input type="checkbox" name="mlpicks_settings[show_reading_time]" id="mlpicks_show_reading_time" value="1" <?php checked( 1, $settings['show_reading_time'] ); ?> />
		<?php echo esc_html__( 'Display estimated reading time (e.g. "3 min read") in article metadata.', 'mlpicks' ); ?>
	</label>
	<?php
}

/**
 * Renders the enable inline mid-article recommendations field.
 *
 * @return void
 */
function mlpicks_render_enable_inline_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<label for="mlpicks_enable_inline">
		<input type="checkbox" name="mlpicks_settings[enable_inline]" id="mlpicks_enable_inline" value="1" <?php checked( 1, $settings['enable_inline'] ); ?> />
		<?php echo esc_html__( 'Automatically inject a sleek recommendation callout box inside long articles to maximize CTR.', 'mlpicks' ); ?>
	</label>
	<?php
}

/**
 * Renders the inline injection position field.
 *
 * @return void
 */
function mlpicks_render_inline_paragraph_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<input type="number" name="mlpicks_settings[inline_paragraph]" id="mlpicks_inline_paragraph" value="<?php echo esc_attr( $settings['inline_paragraph'] ); ?>" min="1" max="20" class="small-text" />
	<p class="description"><?php echo esc_html__( 'With automatic placement enabled, insert after this many top-level paragraphs (default: 3). The article must have another top-level paragraph after the callout.', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Renders the inline heading text field.
 *
 * @return void
 */
function mlpicks_render_inline_heading_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<input type="text" name="mlpicks_settings[inline_heading]" id="mlpicks_inline_heading" value="<?php echo esc_attr( $settings['inline_heading'] ); ?>" class="regular-text" />
	<p class="description"><?php echo esc_html__( 'Label displayed inside the mid-article inline box (default: "Read next:").', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Renders the fallback first content image setting field.
 *
 * @return void
 */
function mlpicks_render_fallback_first_image_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<label for="mlpicks_fallback_first_image">
		<input type="checkbox" name="mlpicks_settings[fallback_first_image]" id="mlpicks_fallback_first_image" value="1" <?php checked( 1, $settings['fallback_first_image'] ); ?> />
		<?php echo esc_html__( 'Automatically use the first image from article content if no featured image is set.', 'mlpicks' ); ?>
	</label>
	<?php
}

/**
 * Renders the fallback mode setting field.
 *
 * @return void
 */
function mlpicks_render_fallback_mode_field(): void {
	$settings = mlpicks_get_settings();
	$mode     = $settings['fallback_mode'] ?? 'hide';
	?>
	<fieldset>
		<legend class="screen-reader-text"><span><?php echo esc_html__( 'If not enough related posts', 'mlpicks' ); ?></span></legend>
		<label style="display: block; margin-bottom: 8px;">
			<input type="radio" name="mlpicks_settings[fallback_mode]" value="hide" <?php checked( 'hide', $mode ); ?> />
			<strong><?php echo esc_html__( 'Show only real matches (Recommended)', 'mlpicks' ); ?></strong>
			<span class="description" style="display: block; margin-left: 24px;"><?php echo esc_html__( 'Shows whatever close matches exist, and hides the box if none are found. Never shows unrelated posts.', 'mlpicks' ); ?></span>
		</label>
		<label style="display: block;">
			<input type="radio" name="mlpicks_settings[fallback_mode]" value="latest" <?php checked( 'latest', $mode ); ?> />
			<strong><?php echo esc_html__( 'Fill empty spots with latest posts', 'mlpicks' ); ?></strong>
			<span class="description" style="display: block; margin-left: 24px;"><?php echo esc_html__( 'Shows close matches first, then tops up remaining cards with newest posts under a "Latest posts" heading. Filler posts do not record analytics.', 'mlpicks' ); ?></span>
		</label>
	</fieldset>
	<?php
}

/**
 * Renders the heading text setting field.
 *
 * @return void
 */
function mlpicks_render_heading_text_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<input type="text" name="mlpicks_settings[heading_text]" id="mlpicks_heading_text" value="<?php echo esc_attr( $settings['heading_text'] ); ?>" class="regular-text" />
	<p class="description"><?php echo esc_html__( 'Heading displayed above the cards (default: "Read next").', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Renders the excluded categories setting field.
 *
 * @return void
 */
function mlpicks_render_excluded_categories_field(): void {
	$settings   = mlpicks_get_settings();
	$categories = get_categories( array( 'hide_empty' => false ) );

	if ( empty( $categories ) ) {
		echo '<p>' . esc_html__( 'No categories found.', 'mlpicks' ) . '</p>';
		return;
	}

	echo '<div class="mlpicks-cat-checklist">';
	foreach ( $categories as $cat ) {
		?>
		<label class="mlpicks-cat-row">
			<input type="checkbox" name="mlpicks_settings[excluded_categories][]" value="<?php echo esc_attr( $cat->term_id ); ?>" <?php checked( in_array( (int) $cat->term_id, $settings['excluded_categories'], true ) ); ?> />
			<span><?php echo esc_html( $cat->name ); ?></span>
		</label>
		<?php
	}
	echo '</div>';
	?>
	<p class="description"><?php echo esc_html__( 'Posts in these categories will not appear as suggestions or fallbacks.', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Renders the exclude uncategorized setting field.
 *
 * @return void
 */
function mlpicks_render_exclude_uncategorized_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<label for="mlpicks_exclude_uncategorized">
		<input type="checkbox" name="mlpicks_settings[exclude_uncategorized]" id="mlpicks_exclude_uncategorized" value="1" <?php checked( 1, $settings['exclude_uncategorized'] ); ?> />
		<?php esc_html_e( 'Exclude articles that only belong to the default "Uncategorized" category', 'mlpicks' ); ?>
	</label>
	<p class="description"><?php echo esc_html__( 'When enabled, articles with no specific category assigned will never be recommended to visitors or used as fallback cards.', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Renders the excluded post IDs setting field.
 *
 * @return void
 */
function mlpicks_render_excluded_post_ids_field(): void {
	$settings = mlpicks_get_settings();
	$val      = ! empty( $settings['excluded_post_ids'] ) ? implode( ', ', $settings['excluded_post_ids'] ) : '';
	?>
	<input type="text" name="mlpicks_settings[excluded_post_ids]" id="mlpicks_excluded_post_ids" value="<?php echo esc_attr( $val ); ?>" class="regular-text" placeholder="e.g. 12, 45, 88" />
	<p class="description"><?php echo esc_html__( 'Comma-separated post IDs to exclude from suggestions and fallback.', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Renders the track impressions setting field.
 *
 * @return void
 */
function mlpicks_render_track_impressions_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<label>
		<input type="checkbox" name="mlpicks_settings[track_impressions]" id="mlpicks_track_impressions" value="1" <?php checked( 1, $settings['track_impressions'] ); ?> />
		<?php echo esc_html__( 'Record anonymous daily suggestion views when the suggestions box enters the viewport.', 'mlpicks' ); ?>
	</label>
	<p class="description"><?php echo esc_html__( 'Collects zero personal data. Disable to turn off impression beacons and queries completely.', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Renders the ignore editor views setting field.
 *
 * @return void
 */
function mlpicks_render_ignore_editor_views_field(): void {
	$settings = mlpicks_get_settings();
	?>
	<label>
		<input type="checkbox" name="mlpicks_settings[ignore_editor_views]" id="mlpicks_ignore_editor_views" value="1" <?php checked( 1, $settings['ignore_editor_views'] ); ?> />
		<?php echo esc_html__( 'Do not count views from logged-in users who can edit posts.', 'mlpicks' ); ?>
	</label>
	<p class="description"><?php echo esc_html__( 'Prevents authors and editors from inflating view counts while drafting and previewing.', 'mlpicks' ); ?></p>
	<?php
}

/**
 * Enqueue styles and scripts for MLPicks admin pages and post editor.
 *
 * @param string $hook_suffix The current admin page hook suffix.
 * @return void
 */
function mlpicks_admin_enqueue_scripts( string $hook_suffix ): void {
	$screen = get_current_screen();

	$is_mlpicks_settings = ( 'toplevel_page_mlpicks' === $hook_suffix || 'toplevel_page_dearcontentica' === $hook_suffix );
	$is_mlpicks_report   = ( 'mlpicks_page_mlpicks-report' === $hook_suffix || 'dearcontentica_page_mlpicks-report' === $hook_suffix || 'dearcontentica_page_dearcontentica-report' === $hook_suffix );
	$is_mlpicks_admin    = ( $is_mlpicks_settings || $is_mlpicks_report );

	$is_post_edit         = in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true );
	$is_enabled_post_type = false;
	if ( $is_post_edit && $screen && function_exists( 'mlpicks_get_enabled_post_types' ) ) {
		if ( in_array( $screen->post_type, mlpicks_get_enabled_post_types(), true ) ) {
			$is_enabled_post_type = true;
		}
	}

	if ( ! $is_mlpicks_admin && ! $is_enabled_post_type ) {
		return;
	}

	$plugin_dir_url = plugin_dir_url( __DIR__ );
	$version        = defined( 'MLPICKS_VERSION' ) ? MLPICKS_VERSION : '1.0.0';

	wp_enqueue_style(
		'mlpicks-admin',
		$plugin_dir_url . 'assets/css/mlpicks-admin.css',
		array( 'dashicons' ),
		$version
	);

	if ( $is_mlpicks_settings ) {
		wp_enqueue_script(
			'mlpicks-admin',
			$plugin_dir_url . 'assets/js/mlpicks-admin.js',
			array( 'wp-i18n' ),
			$version,
			true
		);
	}
}
add_action( 'admin_enqueue_scripts', 'mlpicks_admin_enqueue_scripts' );
