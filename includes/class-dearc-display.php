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
	 * Re-entrancy guard to prevent recursive execution during rendering.
	 *
	 * @var bool
	 */
	private static $is_rendering = false;

	/**
	 * Hook display callbacks and shortcodes.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_display_assets' ) );
		add_shortcode( 'dearcontentica', array( __CLASS__, 'shortcode' ) );
		add_filter( 'the_content', array( __CLASS__, 'auto_place_related' ), 20 );
	}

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
	 * Reset the rendered registry and rendering lock (useful for testing).
	 *
	 * @return void
	 */
	public static function reset_rendered(): void {
		self::$rendered_posts = array();
		self::$is_rendering   = false;
	}

	/**
	 * Register DearContentica stylesheet and scripts.
	 *
	 * @return void
	 */
	public static function register_display_assets(): void {
		$css_path = dirname( __DIR__ ) . '/assets/css/dearcontentica.css';
		$js_path  = dirname( __DIR__ ) . '/assets/js/dearcontentica.js';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : '1.2.0';
		$js_ver   = file_exists( $js_path ) ? (string) filemtime( $js_path ) : '1.2.0';

		wp_register_style(
			'dearcontentica',
			plugins_url( 'assets/css/dearcontentica.css', dirname( __DIR__ ) . '/dearcontentica.php' ),
			array(),
			$css_ver
		);

		wp_register_script(
			'dearcontentica',
			plugins_url( 'assets/js/dearcontentica.js', dirname( __DIR__ ) . '/dearcontentica.php' ),
			array(),
			$js_ver,
			true
		);
	}

	/**
	 * Check if a post belongs to any of the excluded category IDs.
	 *
	 * @param int   $post_id          Post ID.
	 * @param int[] $excluded_cat_ids Array of excluded category term IDs.
	 * @return bool True if post is in an excluded category.
	 */
	public static function is_post_in_excluded_categories( int $post_id, array $excluded_cat_ids ): bool {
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
	public static function get_related_html( int $post_id ): string {
		if ( $post_id <= 0 || self::$is_rendering ) {
			return '';
		}

		// Obey per-post hide setting.
		if ( '1' === (string) get_post_meta( $post_id, '_dearc_hide', true ) ) {
			return '';
		}

		self::$is_rendering = true;

		$settings      = dearc_get_settings();
		$limit         = (int) ( $settings['suggestion_count'] ?? 4 );
		$fallback_mode = $settings['fallback_mode'] ?? 'hide';
		$heading       = ! empty( $settings['heading_text'] ) ? $settings['heading_text'] : __( 'Read next', 'dearcontentica' );
		$excluded_pids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
		$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();

		$real_ids = array();

		// 1. Hand-picked suggestions first.
		$hand_picked = get_post_meta( $post_id, '_dearc_hand_picked', true );
		if ( is_array( $hand_picked ) && ! empty( $hand_picked ) ) {
			foreach ( $hand_picked as $h_id ) {
				$h_id = (int) $h_id;
				if ( $h_id <= 0 || $h_id === $post_id || in_array( $h_id, $real_ids, true ) || in_array( $h_id, $excluded_pids, true ) ) {
					continue;
				}

				$h_post = get_post( $h_id );
				if ( ! $h_post || ! dearc_is_suggestable_post( $h_post ) ) {
					continue;
				}

				if ( self::is_post_in_excluded_categories( $h_id, $excluded_cats ) ) {
					continue;
				}

				$real_ids[] = $h_id;
				if ( count( $real_ids ) >= $limit ) {
					break;
				}
			}
		}

		// 2. Fill remaining slots with automatic precomputed matches.
		if ( count( $real_ids ) < $limit ) {
			global $wpdb;
			$table       = $wpdb->prefix . 'dearc_related';
			$exclude_all = array_unique( array_merge( array( $post_id ), $real_ids, $excluded_pids ) );

			$placeholders = implode( ',', array_fill( 0, count( $exclude_all ), '%d' ) );
			$needed       = $limit - count( $real_ids );
			// Query extra candidates to account for potential category exclusions.
			$fetch_limit = max( $needed * 3, 12 );

			$params = array_merge( array( $post_id ), $exclude_all, array( $fetch_limit ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table prefix and placeholders cannot be prepared via placeholders.
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $params are unpacked dynamically.
			$sql = $wpdb->prepare(
				"SELECT r.related_post_id 
				FROM {$table} r 
				INNER JOIN {$wpdb->posts} p ON p.ID = r.related_post_id 
				WHERE r.post_id = %d 
				AND p.post_status = 'publish' 
				AND p.post_password = '' 
				AND TRIM(REPLACE(p.post_title, '\xc2\xa0', '')) != ''
				AND r.related_post_id NOT IN ($placeholders) 
				ORDER BY r.score DESC 
				LIMIT %d",
				...$params
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above.
			$auto_candidates = $wpdb->get_col( $sql );
			if ( ! empty( $auto_candidates ) ) {
				foreach ( $auto_candidates as $cand_id ) {
					$cand_id = (int) $cand_id;
					if ( in_array( $cand_id, $real_ids, true ) || in_array( $cand_id, $excluded_pids, true ) ) {
						continue;
					}

					if ( ! dearc_is_suggestable_post( $cand_id ) ) {
						continue;
					}

					if ( self::is_post_in_excluded_categories( $cand_id, $excluded_cats ) ) {
						continue;
					}

					$real_ids[] = $cand_id;
					if ( count( $real_ids ) >= $limit ) {
						break;
					}
				}
			}
		}

		// 3. Fallback: if 'latest' fallback mode is enabled and still fewer than limit, top up with newest published posts.
		$filler_ids = array();
		if ( 'latest' === $fallback_mode && count( $real_ids ) < $limit ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$needed           = $limit - count( $real_ids );
				$fallback_exclude = array_unique( array_merge( array( $post_id ), $real_ids, $excluded_pids ) );

				$args = array(
					'post_type'              => $post->post_type,
					'post_status'            => 'publish',
					'posts_per_page'         => $needed,
					'post__not_in'           => $fallback_exclude,
					'has_password'           => false,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				);

				if ( ! empty( $excluded_cats ) ) {
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Excluded categories filter in fallback.
					$args['tax_query'] = array(
						array(
							'taxonomy' => 'category',
							'field'    => 'term_id',
							'terms'    => $excluded_cats,
							'operator' => 'NOT IN',
						),
					);
				}

				$fallback_query = new WP_Query( $args );

				if ( ! empty( $fallback_query->posts ) ) {
					foreach ( $fallback_query->posts as $f_id ) {
						$f_id = (int) $f_id;
						if ( ! dearc_is_suggestable_post( $f_id ) ) {
							continue;
						}
						if ( ! in_array( $f_id, $real_ids, true ) && ! in_array( $f_id, $filler_ids, true ) ) {
							$filler_ids[] = $f_id;
						}
					}
				}
			}
		}

		// If no real suggestions and no filler cards exist, output nothing.
		if ( empty( $real_ids ) && empty( $filler_ids ) ) {
			self::$is_rendering = false;
			return '';
		}

		// 4. Enqueue stylesheet and script (only when the box is actually rendered).
		wp_enqueue_style( 'dearcontentica' );
		wp_enqueue_script( 'dearcontentica' );

		// 5. Prime post and thumbnail caches to avoid extra queries during rendering.
		$all_rendered_ids = array_merge( $real_ids, $filler_ids );
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $all_rendered_ids, false, true );
		}
		if ( function_exists( 'update_post_thumbnail_cache' ) ) {
			$dummy_query                    = new stdClass();
			$dummy_query->posts             = $all_rendered_ids;
			$dummy_query->thumbnails_cached = false;
			update_post_thumbnail_cache( $dummy_query );
		}

		// 6. Build escaped HTML markup with cache-friendly data attributes.
		$endpoint        = rest_url( 'dearcontentica/v1/click' );
		$impression_attr = '';
		if ( ! empty( $settings['track_impressions'] ) ) {
			$impression_attr = ' data-impression-endpoint="' . esc_url( rest_url( 'dearcontentica/v1/impression' ) ) . '"';
		}

		$output = '<section class="dearc-related-container" data-post-id="' . esc_attr( $post_id ) . '" data-endpoint="' . esc_url( $endpoint ) . '"' . $impression_attr . ' aria-label="' . esc_attr__( 'Related content', 'dearcontentica' ) . '">';

		// Group 1: Real close matches under main heading.
		if ( ! empty( $real_ids ) ) {
			$heading_id = 'dearc-heading-' . $post_id;
			$output    .= '<h3 id="' . esc_attr( $heading_id ) . '" class="dearc-heading">' . esc_html( $heading ) . '</h3>';
			$output    .= '<ul class="dearc-grid" aria-labelledby="' . esc_attr( $heading_id ) . '">';

			foreach ( $real_ids as $rel_id ) {
				$rel_id = (int) $rel_id;
				if ( ! dearc_is_suggestable_post( $rel_id ) ) {
					continue;
				}
				$title     = get_the_title( $rel_id );
				$permalink = get_permalink( $rel_id );

				$output .= '<li class="dearc-card" data-related-id="' . esc_attr( $rel_id ) . '">';
				$output .= '<a href="' . esc_url( $permalink ) . '" class="dearc-card-link" data-related-id="' . esc_attr( $rel_id ) . '">';

				if ( has_post_thumbnail( $rel_id ) ) {
					$thumb   = get_the_post_thumbnail(
						$rel_id,
						'medium',
						array(
							'class'   => 'dearc-thumb',
							'alt'     => '',
							'loading' => 'lazy',
						)
					);
					$output .= '<span class="dearc-thumb-wrap">' . $thumb . '</span>';
				}

				$output .= '<span class="dearc-card-title">' . esc_html( $title ) . '</span>';
				$output .= '</a>';
				$output .= '</li>';
			}

			$output .= '</ul>';
		}

		// Group 2: Filler newest posts under separate heading (no tracking attributes).
		if ( ! empty( $filler_ids ) ) {
			$fallback_heading_id = 'dearc-heading-fallback-' . $post_id;
			$output             .= '<h3 id="' . esc_attr( $fallback_heading_id ) . '" class="dearc-heading dearc-heading-fallback">' . esc_html__( 'Latest posts', 'dearcontentica' ) . '</h3>';
			$output             .= '<ul class="dearc-grid" aria-labelledby="' . esc_attr( $fallback_heading_id ) . '">';

			foreach ( $filler_ids as $f_id ) {
				$f_id = (int) $f_id;
				if ( ! dearc_is_suggestable_post( $f_id ) ) {
					continue;
				}
				$title     = get_the_title( $f_id );
				$permalink = get_permalink( $f_id );

				$output .= '<li class="dearc-card dearc-card-fallback">';
				$output .= '<a href="' . esc_url( $permalink ) . '" class="dearc-card-link">';

				if ( has_post_thumbnail( $f_id ) ) {
					$thumb   = get_the_post_thumbnail(
						$f_id,
						'medium',
						array(
							'class'   => 'dearc-thumb',
							'alt'     => '',
							'loading' => 'lazy',
						)
					);
					$output .= '<span class="dearc-thumb-wrap">' . $thumb . '</span>';
				}

				$output .= '<span class="dearc-card-title">' . esc_html( $title ) . '</span>';
				$output .= '</a>';
				$output .= '</li>';
			}

			$output .= '</ul>';
		}

		$output .= '</section>';

		self::$is_rendering = false;
		return $output;
	}

	/**
	 * Shortcode [dearcontentica] to render the Read Next box.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Rendered box HTML or empty string.
	 */
	public static function shortcode( $atts = array() ): string {
		unset( $atts );
		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return '';
		}

		$post_id = (int) $post_id;

		// Obey per-post hide setting.
		if ( '1' === (string) get_post_meta( $post_id, '_dearc_hide', true ) ) {
			return '';
		}

		// Strictly one box per post per page.
		if ( self::is_rendered( $post_id ) ) {
			return '';
		}

		self::mark_rendered( $post_id );
		return self::get_related_html( $post_id );
	}

	/**
	 * Auto-placement: append the box to post content on singular views of enabled types.
	 *
	 * @param string $content Post content.
	 * @return string Modified post content.
	 */
	public static function auto_place_related( string $content ): string {
		// Never in admin, feeds, or REST requests.
		if ( is_admin() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $content;
		}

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
		if ( ! $post_id || get_queried_object_id() !== $post_id ) {
			return $content;
		}

		$post_id = (int) $post_id;

		// Obey per-post hide setting.
		if ( '1' === (string) get_post_meta( $post_id, '_dearc_hide', true ) ) {
			return $content;
		}

		// Render only once per page/post.
		if ( self::is_rendered( $post_id ) ) {
			return $content;
		}

		// If post content already manually includes [dearcontentica], do not duplicate.
		if ( has_shortcode( $content, 'dearcontentica' ) ) {
			return $content;
		}

		self::mark_rendered( $post_id );
		return $content . self::get_related_html( $post_id );
	}
}

DearC_Display::init();
