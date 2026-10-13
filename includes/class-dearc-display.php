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

	wp_register_script(
		'dearcontentica',
		plugins_url( 'assets/js/dearcontentica.js', dirname( __FILE__ ) ),
		array(),
		'1.1.0',
		true
	);
}
add_action( 'wp_enqueue_scripts', 'dearc_register_display_assets' );

/**
 * Check if a post belongs to any of the excluded category IDs.
 *
 * @param int   $post_id          Post ID.
 * @param int[] $excluded_cat_ids Array of excluded category term IDs.
 * @return bool True if post is in an excluded category.
 */
function dearc_is_post_in_excluded_categories( int $post_id, array $excluded_cat_ids ): bool {
	if ( empty( $excluded_cat_ids ) || $post_id <= 0 ) {
		return false;
	}

	$post_terms = wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) );
	if ( ! empty( $post_terms ) && ! is_wp_error( $post_terms ) ) {
		foreach ( $post_terms as $term_id ) {
			if ( in_array( (int) $term_id, $excluded_cat_ids, true ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Generate and return the escaped HTML for the related content box.
 * Reads ONLY from precomputed rows / hand-picked meta (never executes matcher algorithm).
 *
 * @param int $post_id Source post ID.
 * @return string Escaped HTML markup or empty string.
 */
function dearc_get_related_html( int $post_id ): string {
	if ( $post_id <= 0 ) {
		return '';
	}

	$settings      = dearc_get_settings();
	$limit         = (int) ( $settings['suggestion_count'] ?? 4 );
	$heading       = ! empty( $settings['heading_text'] ) ? $settings['heading_text'] : __( 'Read next', 'dearcontentica' );
	$excluded_pids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
	$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();

	$chosen_ids = array();

	// 1. Hand-picked suggestions first.
	$hand_picked = get_post_meta( $post_id, '_dearc_hand_picked', true );
	if ( is_array( $hand_picked ) && ! empty( $hand_picked ) ) {
		foreach ( $hand_picked as $h_id ) {
			$h_id = (int) $h_id;
			if ( $h_id <= 0 || $h_id === $post_id || in_array( $h_id, $chosen_ids, true ) || in_array( $h_id, $excluded_pids, true ) ) {
				continue;
			}

			$h_post = get_post( $h_id );
			if ( ! $h_post || 'publish' !== $h_post->post_status || ! empty( $h_post->post_password ) ) {
				continue;
			}

			if ( dearc_is_post_in_excluded_categories( $h_id, $excluded_cats ) ) {
				continue;
			}

			$chosen_ids[] = $h_id;
			if ( count( $chosen_ids ) >= $limit ) {
				break;
			}
		}
	}

	// 2. Fill remaining slots with automatic precomputed matches.
	if ( count( $chosen_ids ) < $limit ) {
		global $wpdb;
		$table       = $wpdb->prefix . 'dearc_related';
		$exclude_all = array_unique( array_merge( array( $post_id ), $chosen_ids, $excluded_pids ) );

		$placeholders = implode( ',', array_fill( 0, count( $exclude_all ), '%d' ) );
		$needed       = $limit - count( $chosen_ids );
		// Query extra candidates to account for potential category exclusions.
		$fetch_limit  = max( $needed * 3, 12 );

		$params = array_merge( array( $post_id ), $exclude_all, array( $fetch_limit ) );
		$sql    = $wpdb->prepare(
			"SELECT r.related_post_id 
			FROM {$table} r 
			INNER JOIN {$wpdb->posts} p ON p.ID = r.related_post_id 
			WHERE r.post_id = %d 
			AND p.post_status = 'publish' 
			AND p.post_password = '' 
			AND r.related_post_id NOT IN ($placeholders) 
			ORDER BY r.score DESC 
			LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$params
		);

		$auto_candidates = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( ! empty( $auto_candidates ) ) {
			foreach ( $auto_candidates as $cand_id ) {
				$cand_id = (int) $cand_id;
				if ( in_array( $cand_id, $chosen_ids, true ) || in_array( $cand_id, $excluded_pids, true ) ) {
					continue;
				}

				if ( dearc_is_post_in_excluded_categories( $cand_id, $excluded_cats ) ) {
					continue;
				}

				$chosen_ids[] = $cand_id;
				if ( count( $chosen_ids ) >= $limit ) {
					break;
				}
			}
		}
	}

	// 3. Fallback: if still fewer than limit, top up with recent published posts.
	if ( count( $chosen_ids ) < $limit ) {
		$post_type = get_post_type( $post_id );
		if ( $post_type ) {
			$needed           = $limit - count( $chosen_ids );
			$fallback_exclude = array_unique( array_merge( array( $post_id ), $chosen_ids, $excluded_pids ) );

			$tax_query = array();
			if ( ! empty( $excluded_cats ) ) {
				$tax_query[] = array(
					'taxonomy' => 'category',
					'field'    => 'term_id',
					'terms'    => $excluded_cats,
					'operator' => 'NOT IN',
				);
			}

			$fallback_query = new WP_Query(
				array(
					'post_type'              => $post_type,
					'post_status'            => 'publish',
					'has_password'           => false,
					'post__not_in'           => $fallback_exclude,
					'tax_query'              => $tax_query,
					'posts_per_page'         => $needed,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			if ( ! empty( $fallback_query->posts ) ) {
				foreach ( $fallback_query->posts as $f_id ) {
					$f_id = (int) $f_id;
					if ( ! in_array( $f_id, $chosen_ids, true ) ) {
						$chosen_ids[] = $f_id;
					}
				}
			}
		}
	}

	if ( empty( $chosen_ids ) ) {
		return '';
	}

	// 4. Enqueue stylesheet and script (only when the box is actually rendered).
	wp_enqueue_style( 'dearcontentica' );
	wp_enqueue_script( 'dearcontentica' );

	// 5. Build escaped HTML markup with cache-friendly data attributes.
	$endpoint = rest_url( 'dearcontentica/v1/click' );
	$output   = '<section class="dearc-related-container" data-post-id="' . esc_attr( $post_id ) . '" data-endpoint="' . esc_url( $endpoint ) . '" aria-label="' . esc_attr__( 'Related content', 'dearcontentica' ) . '">';
	$output  .= '<h3 class="dearc-heading">' . esc_html( $heading ) . '</h3>';
	$output  .= '<div class="dearc-grid">';

	foreach ( $chosen_ids as $rel_id ) {
		$rel_id    = (int) $rel_id;
		$title     = get_the_title( $rel_id );
		$permalink = get_permalink( $rel_id );

		$output .= '<article class="dearc-card" data-related-id="' . esc_attr( $rel_id ) . '">';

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
			$output .= '<a href="' . esc_url( $permalink ) . '" class="dearc-thumb-wrap" tabindex="-1" aria-hidden="true" data-related-id="' . esc_attr( $rel_id ) . '">' . $thumb . '</a>';
		}

		$output .= '<h4 class="dearc-card-title">';
		$output .= '<a href="' . esc_url( $permalink ) . '" class="dearc-title-link" data-related-id="' . esc_attr( $rel_id ) . '">' . esc_html( $title ) . '</a>';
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
	$settings = dearc_get_settings();
	if ( empty( $settings['auto_placement'] ) ) {
		return $content;
	}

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
