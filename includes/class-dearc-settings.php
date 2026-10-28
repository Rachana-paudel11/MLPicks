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
		'suggestion_count'    => 4,
		'enabled_post_types'  => array( 'post' ),
		'auto_placement'      => 1,
		'fallback_mode'       => 'hide',
		'track_impressions'   => 1,
		'ignore_editor_views' => 1,
		'heading_text'        => __( 'Read next', 'dearcontentica' ),
		'excluded_categories' => array(),
		'excluded_post_ids'   => array(),
	);

	$settings = get_option( 'dearc_settings', array() );
	if ( ! is_array( $settings ) ) {
		$settings = array();
	}

	$merged = wp_parse_args( $settings, $defaults );

	// Ensure correct types.
	$merged['suggestion_count']    = max( 1, min( 12, (int) $merged['suggestion_count'] ) );
	$merged['enabled_post_types']  = is_array( $merged['enabled_post_types'] ) ? array_values( array_unique( $merged['enabled_post_types'] ) ) : array( 'post' );
	$merged['auto_placement']      = ! empty( $merged['auto_placement'] ) ? 1 : 0;
	$merged['fallback_mode']       = ( isset( $merged['fallback_mode'] ) && 'latest' === $merged['fallback_mode'] ) ? 'latest' : 'hide';
	$merged['track_impressions']   = ! empty( $merged['track_impressions'] ) ? 1 : 0;
	$merged['ignore_editor_views'] = ! empty( $merged['ignore_editor_views'] ) ? 1 : 0;
	$merged['heading_text']        = ! empty( $merged['heading_text'] ) ? (string) $merged['heading_text'] : __( 'Read next', 'dearcontentica' );
	$merged['excluded_categories'] = is_array( $merged['excluded_categories'] ) ? array_map( 'absint', $merged['excluded_categories'] ) : array();
	$merged['excluded_post_ids']   = is_array( $merged['excluded_post_ids'] ) ? array_map( 'absint', $merged['excluded_post_ids'] ) : array();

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

	$title = (string) $post->post_title;
	// Decode HTML entities (e.g. &nbsp;).
	$decoded = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	// Strip all Unicode spaces (including NBSP \u00A0), controls, and zero-width spaces.
	$stripped = preg_replace( '/[\p{Z}\p{C}\s]+/u', '', $decoded );

	return '' !== (string) $stripped;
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
				'suggestion_count'    => 4,
				'enabled_post_types'  => array( 'post' ),
				'auto_placement'      => 1,
				'fallback_mode'       => 'hide',
				'track_impressions'   => 1,
				'heading_text'        => __( 'Read next', 'dearcontentica' ),
				'excluded_categories' => array(),
				'excluded_post_ids'   => array(),
			),
		)
	);

	add_settings_section(
		'dearc_main_section',
		'',
		'__return_null',
		'dearcontentica'
	);

	add_settings_field(
		'dearc_suggestion_count',
		__( 'Number of suggestions', 'dearcontentica' ),
		'dearc_render_suggestion_count_field',
		'dearcontentica',
		'dearc_main_section'
	);

	add_settings_field(
		'dearc_enabled_post_types',
		__( 'Enabled post types', 'dearcontentica' ),
		'dearc_render_post_types_field',
		'dearcontentica',
		'dearc_main_section'
	);

	add_settings_field(
		'dearc_auto_placement',
		__( 'Automatic placement', 'dearcontentica' ),
		'dearc_render_auto_placement_field',
		'dearcontentica',
		'dearc_main_section'
	);

	add_settings_field(
		'dearc_shortcode_display',
		__( 'Shortcode placement', 'dearcontentica' ),
		'dearc_render_shortcode_field',
		'dearcontentica',
		'dearc_main_section'
	);

	add_settings_field(
		'dearc_fallback_mode',
		__( 'If not enough related posts', 'dearcontentica' ),
		'dearc_render_fallback_mode_field',
		'dearcontentica',
		'dearc_main_section'
	);

	add_settings_field(
		'dearc_track_impressions',
		__( 'Track impressions', 'dearcontentica' ),
		'dearc_render_track_impressions_field',
		'dearcontentica',
		'dearc_main_section'
	);

	add_settings_field(
		'dearc_ignore_editor_views',
		__( 'Ignore editor views', 'dearcontentica' ),
		'dearc_render_ignore_editor_views_field',
		'dearcontentica',
		'dearc_main_section'
	);

	add_settings_field(
		'dearc_heading_text',
		__( 'Heading text', 'dearcontentica' ),
		'dearc_render_heading_text_field',
		'dearcontentica',
		'dearc_main_section'
	);

	add_settings_field(
		'dearc_excluded_categories',
		__( 'Categories to exclude', 'dearcontentica' ),
		'dearc_render_excluded_categories_field',
		'dearcontentica',
		'dearc_main_section'
	);

	add_settings_field(
		'dearc_excluded_post_ids',
		__( 'Post IDs to exclude', 'dearcontentica' ),
		'dearc_render_excluded_post_ids_field',
		'dearcontentica',
		'dearc_main_section'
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

	// 5. Track impressions & editor views.
	$sanitized['track_impressions']   = ! empty( $input['track_impressions'] ) ? 1 : 0;
	$sanitized['ignore_editor_views'] = ! empty( $input['ignore_editor_views'] ) ? 1 : 0;

	// 6. Heading text.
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
 * Menu position 63 places DearContentica between Appearance (60) and Plugins (65).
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
		63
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
	</style>
	<div class="wrap">
		<h1>
			<?php echo esc_html__( 'DearContentica Settings', 'dearcontentica' ); ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=dearcontentica-report' ) ); ?>" class="page-title-action"><?php echo esc_html__( 'View Click Report', 'dearcontentica' ); ?></a>
		</h1>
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
		<?php if ( $total_published > 0 && $excluded_coverage > ( $total_published / 2 ) ) : ?>
			<div class="notice notice-warning">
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
		<form action="options.php" method="post">
			<?php
			settings_fields( 'dearc_settings_group' );
			do_settings_sections( 'dearcontentica' );
			submit_button();
			?>
		</form>
	</div>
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
 * Renders the shortcode placement field with copy button and explanatory tooltip.
 *
 * @return void
 */
function dearc_render_shortcode_field(): void {
	?>
	<div class="dearc-shortcode-wrap" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
		<input type="text" readonly value="[dearcontentica]" id="dearc-shortcode-code" class="regular-text" style="width: auto; max-width: 170px; font-family: monospace; font-weight: 600; background: #f0f0f1; cursor: pointer;" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
		<button type="button" class="button button-secondary dearc-copy-btn" onclick="navigator.clipboard.writeText('[dearcontentica]'); var b=this; b.innerText='<?php echo esc_js( __( 'Copied!', 'dearcontentica' ) ); ?>'; setTimeout(function(){ b.innerText='<?php echo esc_js( __( 'Copy Shortcode', 'dearcontentica' ) ); ?>'; }, 2000);">
			<span class="dashicons dashicons-admin-page" style="vertical-align: text-top; font-size: 16px; width: 16px; height: 16px; margin-right: 4px;"></span><?php echo esc_html__( 'Copy Shortcode', 'dearcontentica' ); ?>
		</button>
		<span class="dearc-tooltip-wrap">
			<span class="dashicons dashicons-editor-help" tabindex="0" aria-label="<?php esc_attr_e( 'Help information', 'dearcontentica' ); ?>"></span>
			<span class="dearc-tooltip-text" role="tooltip"><?php echo esc_html__( 'Paste [dearcontentica] anywhere inside a post or block template to place the suggestions box at that exact position instead of automatically at the bottom.', 'dearcontentica' ); ?></span>
		</span>
	</div>
	<p class="description">
		<?php echo esc_html__( 'Place this shortcode in any post (using the Shortcode block or classic editor) for manual placement.', 'dearcontentica' ); ?>
	</p>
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

	echo '<div style="max-height: 180px; overflow-y: auto; border: 1px solid #ccd0d4; padding: 8px; max-width: 380px; border-radius: 4px; background: #fff;">';
	foreach ( $categories as $cat ) {
		?>
		<label style="display: block; margin-bottom: 4px;">
			<input type="checkbox" name="dearc_settings[excluded_categories][]" value="<?php echo esc_attr( $cat->term_id ); ?>" <?php checked( in_array( (int) $cat->term_id, $settings['excluded_categories'], true ) ); ?> />
			<?php echo esc_html( $cat->name ); ?>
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

