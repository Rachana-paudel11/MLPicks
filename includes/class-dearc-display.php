<?php
/**
 * Frontend display handler for DearContentica related content.
 *
 * @package DearContentica
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class DearC_Display
 *
 * Handles frontend rendering, shortcodes, and auto-placement.
 */
class DearC_Display {

	/**
	 * Registry of post IDs where the related content box has already rendered.
	 *
	 * @var array<int, bool>
	 */
	private static $rendered_posts = array();

	/**
	 * Check if the box has already rendered for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool True if already rendered.
	 */
	public static function is_rendered( int $post_id ): bool {
		return ! empty( self::$rendered_posts[ $post_id ] );
	}

	/**
	 * Mark a post ID as rendered.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function mark_rendered( int $post_id ): void {
		self::$rendered_posts[ $post_id ] = true;
	}

	/**
	 * Reset the rendered registry (useful for testing).
	 *
	 * @return void
	 */
	public static function reset_rendered(): void {
		self::$rendered_posts = array();
	}
}

/**
 * Register DearContentica stylesheet.
 *
 * @return void
 */
function dearc_register_display_assets(): void {
	wp_register_style(
		'dearcontentica',
		plugins_url( 'assets/css/dearcontentica.css', dirname( __FILE__ ) ),
		array(),
		'1.0.0'
	);
}
add_action( 'wp_enqueue_scripts', 'dearc_register_display_assets' );

/**
 * Generate and return the escaped HTML for the related content box.
 * Reads ONLY from the precomputed database table (never executes matching algorithm).
 *
 * @param int $post_id Source post ID.
 * @return string Escaped HTML markup or empty string.
 */
function dearc_get_related_html( int $post_id ): string {
	if ( $post_id <= 0 ) {
		return '';
	}

	global $wpdb;
	$table = $wpdb->prefix . 'dearc_related';

	// 1. Read exclusively from the saved table (up to 4 posts, ordered by score descending).
	$sql = $wpdb->prepare(
		"SELECT r.related_post_id 
		FROM {$table} r 
		INNER JOIN {$wpdb->posts} p ON p.ID = r.related_post_id 
		WHERE r.post_id = %d 
		AND p.post_status = 'publish' 
		AND p.post_password = '' 
		ORDER BY r.score DESC 
		LIMIT 4", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$post_id
	);

	$related_ids = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

	// 2. Fallback: if no saved rows exist, get most recent published posts of the same type.
	if ( empty( $related_ids ) ) {
		$post_type = get_post_type( $post_id );
		if ( ! $post_type ) {
			return '';
		}

		$fallback_query = new WP_Query(
			array(
				'post_type'              => $post_type,
				'post_status'            => 'publish',
				'has_password'           => false,
				'post__not_in'           => array( $post_id ),
				'posts_per_page'         => 4,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		if ( ! empty( $fallback_query->posts ) ) {
			$related_ids = array_map( 'intval', $fallback_query->posts );
		}
	}

	if ( empty( $related_ids ) ) {
		return '';
	}

	// 3. Enqueue stylesheet (only loaded when the box is actually rendered).
	wp_enqueue_style( 'dearcontentica' );

	// 4. Build escaped HTML markup.
	$output  = '<section class="dearc-related-container" aria-label="' . esc_attr__( 'Related content', 'dearcontentica' ) . '">';
	$output .= '<h3 class="dearc-heading">' . esc_html__( 'Read next', 'dearcontentica' ) . '</h3>';
	$output .= '<div class="dearc-grid">';

	foreach ( $related_ids as $rel_id ) {
		$rel_id    = (int) $rel_id;
		$title     = get_the_title( $rel_id );
		$permalink = get_permalink( $rel_id );

		$output .= '<article class="dearc-card">';

		if ( has_post_thumbnail( $rel_id ) ) {
			$thumb = get_the_post_thumbnail(
				$rel_id,
				'medium',
				array(
					'class'   => 'dearc-thumb',
					'alt'     => esc_attr( $title ),
					'loading' => 'lazy',
				)
			);
			$output .= '<a href="' . esc_url( $permalink ) . '" class="dearc-thumb-wrap" tabindex="-1" aria-hidden="true">' . $thumb . '</a>';
		}

		$output .= '<h4 class="dearc-card-title">';
		$output .= '<a href="' . esc_url( $permalink ) . '" class="dearc-title-link">' . esc_html( $title ) . '</a>';
		$output .= '</h4>';
		$output .= '</article>';
	}

	$output .= '</div>';
	$output .= '</section>';

	return $output;
}

/**
 * Shortcode [dearcontentica] to render the Read Next box.
 *
 * @param array $atts Shortcode attributes.
 * @return string Rendered box HTML or empty string.
 */
function dearc_shortcode( $atts = array() ): string {
	$post_id = get_the_ID();
	if ( ! $post_id ) {
		return '';
	}

	DearC_Display::mark_rendered( (int) $post_id );
	return dearc_get_related_html( (int) $post_id );
}
add_shortcode( 'dearcontentica', 'dearc_shortcode' );

/**
 * Auto-placement: append the box to post content on singular views of enabled types.
 *
 * @param string $content Post content.
 * @return string Modified post content.
 */
function dearc_auto_place_related( string $content ): string {
	// Only singular views of enabled post types.
	if ( ! is_singular( dearc_get_enabled_post_types() ) ) {
		return $content;
	}

	// Only inside the main loop and main query.
	if ( ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}

	$post_id = get_the_ID();
	if ( ! $post_id || $post_id !== get_queried_object_id() ) {
		return $content;
	}

	// Render only once per page/post.
	if ( DearC_Display::is_rendered( (int) $post_id ) ) {
		return $content;
	}

	// If post content already manually includes [dearcontentica], do not duplicate.
	if ( has_shortcode( $content, 'dearcontentica' ) ) {
		return $content;
	}

	DearC_Display::mark_rendered( (int) $post_id );
	return $content . dearc_get_related_html( (int) $post_id );
}
add_filter( 'the_content', 'dearc_auto_place_related', 20 );
