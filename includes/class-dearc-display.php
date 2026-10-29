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
	 * Registry of rendered discovery shortcodes per request to enforce one-box rules.
	 *
	 * @var array<string, bool>
	 */
	private static $rendered_discovery_shortcodes = array();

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
		add_shortcode( 'dearcontentica_related_articles', array( __CLASS__, 'related_articles_shortcode' ) );
		add_shortcode( 'dearcontentica_recent_articles', array( __CLASS__, 'recent_articles_shortcode' ) );
		add_shortcode( 'dearcontentica_most_read', array( __CLASS__, 'most_read_shortcode' ) );
		add_shortcode( 'dearcontentica_recommendations', array( __CLASS__, 'recommendations_shortcode' ) );
		add_filter( 'the_content', array( __CLASS__, 'auto_place_related' ), 20 );
	}

	/**
	 * Reset rendered registries (primarily for automated testing).
	 *
	 * @return void
	 */
	public static function reset_rendered(): void {
		self::$rendered_posts                = array();
		self::$rendered_discovery_shortcodes = array();
		self::$is_rendering                  = false;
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
	 * Register DearContentica stylesheet and scripts.
	 *
	 * @return void
	 */
	public static function register_display_assets(): void {
		$css_path    = dirname( __DIR__ ) . '/assets/css/dearcontentica.css';
		$js_path     = dirname( __DIR__ ) . '/assets/js/dearcontentica.js';
		$rec_js_path = dirname( __DIR__ ) . '/assets/js/dearcontentica-recommendations.js';
		$css_ver     = file_exists( $css_path ) ? (string) filemtime( $css_path ) : '1.3.2';
		$js_ver      = file_exists( $js_path ) ? (string) filemtime( $js_path ) : '1.3.2';
		$rec_js_ver  = file_exists( $rec_js_path ) ? (string) filemtime( $rec_js_path ) : '1.3.2';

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

		wp_register_script(
			'dearcontentica-recommendations',
			plugins_url( 'assets/js/dearcontentica-recommendations.js', dirname( __DIR__ ) . '/dearcontentica.php' ),
			array(),
			$rec_js_ver,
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
	 * @param int                  $post_id Source post ID.
	 * @param array<string, mixed> $args    Optional. Display overrides ('count', 'heading', 'fallback').
	 * @return string Escaped HTML markup or empty string.
	 */
	public static function get_related_html( int $post_id, array $args = array() ): string {
		if ( $post_id <= 0 || self::$is_rendering ) {
			return '';
		}

		// Obey per-post hide setting.
		if ( '1' === (string) get_post_meta( $post_id, '_dearc_hide', true ) ) {
			return '';
		}

		self::$is_rendering = true;

		$settings = dearc_get_settings();
		$limit    = (int) ( $settings['suggestion_count'] ?? 4 );
		if ( ! empty( $args['count'] ) ) {
			$limit = max( 1, min( 12, (int) $args['count'] ) );
		}

		$fallback_mode = $settings['fallback_mode'] ?? 'hide';
		if ( ! empty( $args['fallback'] ) ) {
			$fb = sanitize_key( (string) $args['fallback'] );
			if ( in_array( $fb, array( 'hide', 'latest' ), true ) ) {
				$fallback_mode = $fb;
			}
		} elseif ( ! empty( $args['fallback_mode'] ) ) {
			$fb = sanitize_key( (string) $args['fallback_mode'] );
			if ( in_array( $fb, array( 'hide', 'latest' ), true ) ) {
				$fallback_mode = $fb;
			}
		}

		if ( ! empty( $args['heading'] ) ) {
			$heading = sanitize_text_field( (string) $args['heading'] );
		} else {
			$heading = ! empty( $settings['heading_text'] ) ? $settings['heading_text'] : __( 'Read next', 'dearcontentica' );
		}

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
					'posts_per_page'         => max( 12, $needed * 2 ),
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
						if ( count( $filler_ids ) >= $needed ) {
							break;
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
			$output    .= self::render_cards_grid(
				$real_ids,
				array(
					'heading_id'   => $heading_id,
					'card_options' => array( 'track_related' => true ),
				)
			);
		}

		// Group 2: Filler newest posts under separate heading (no tracking attributes).
		if ( ! empty( $filler_ids ) ) {
			$fallback_heading_id = 'dearc-heading-fallback-' . $post_id;
			$output             .= '<h3 id="' . esc_attr( $fallback_heading_id ) . '" class="dearc-heading dearc-heading-fallback">' . esc_html__( 'Latest posts', 'dearcontentica' ) . '</h3>';
			$output             .= self::render_cards_grid(
				$filler_ids,
				array(
					'heading_id'   => $fallback_heading_id,
					'card_options' => array(
						'extra_card_class' => 'dearc-card-fallback',
						'track_related'    => false,
					),
				)
			);
		}

		$output .= '</section>';

		self::$is_rendering = false;
		return $output;
	}

	/**
	 * Render a single recommendation card item.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $options {
	 *     Optional. Array of display options.
	 *
	 *     @type bool   $track_related    Whether to include data-related-id for click/impression tracking.
	 *     @type string $extra_card_class Additional CSS class for the <li> element.
	 * }
	 * @return string Rendered <li> card markup.
	 */
	public static function render_card_item( int $post_id, array $options = array() ): string {
		$post_id = (int) $post_id;
		if ( ! dearc_is_suggestable_post( $post_id ) ) {
			return '';
		}

		$title     = get_the_title( $post_id );
		$permalink = get_permalink( $post_id );

		$classes = array( 'dearc-card' );
		if ( ! empty( $options['extra_card_class'] ) ) {
			$classes[] = sanitize_html_class( $options['extra_card_class'] );
		}

		$li_attrs = 'class="' . esc_attr( implode( ' ', $classes ) ) . '"';
		$a_attrs  = 'class="dearc-card-link"';

		if ( ! empty( $options['track_related'] ) ) {
			$li_attrs .= ' data-related-id="' . esc_attr( $post_id ) . '"';
			$a_attrs  .= ' data-related-id="' . esc_attr( $post_id ) . '"';
		}

		$output  = '<li ' . $li_attrs . '>';
		$output .= '<a href="' . esc_url( $permalink ) . '" ' . $a_attrs . '>';

		if ( has_post_thumbnail( $post_id ) ) {
			$thumb   = get_the_post_thumbnail(
				$post_id,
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

		return $output;
	}

	/**
	 * Render a grid list of cards.
	 *
	 * @param int[]                $post_ids Array of post IDs.
	 * @param array<string, mixed> $args {
	 *     Optional. Grid arguments.
	 *
	 *     @type string               $heading_id   ID of heading for aria-labelledby.
	 *     @type array<string, mixed> $card_options Options passed to render_card_item().
	 * }
	 * @return string Rendered <ul> grid markup.
	 */
	public static function render_cards_grid( array $post_ids, array $args = array() ): string {
		if ( empty( $post_ids ) ) {
			return '';
		}

		$heading_id   = ! empty( $args['heading_id'] ) ? (string) $args['heading_id'] : '';
		$card_options = ! empty( $args['card_options'] ) && is_array( $args['card_options'] ) ? $args['card_options'] : array();

		$aria_attr = $heading_id ? ' aria-labelledby="' . esc_attr( $heading_id ) . '"' : '';
		$output    = '<ul class="dearc-grid"' . $aria_attr . '>';

		foreach ( $post_ids as $pid ) {
			$output .= self::render_card_item( (int) $pid, $card_options );
		}

		$output .= '</ul>';

		return $output;
	}

	/**
	 * Shortcode [dearcontentica_recent_articles] to render recent articles.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string Rendered recent articles HTML or empty string.
	 */
	public static function recent_articles_shortcode( $atts = array() ): string {
		$parsed_atts = is_array( $atts ) ? $atts : array();
		return self::render_recent_articles( $parsed_atts );
	}

	/**
	 * Render recent articles box.
	 *
	 * @param array<string, mixed> $atts Display attributes.
	 * @return string Rendered box HTML or empty string.
	 */
	public static function render_recent_articles( array $atts = array() ): string {
		if ( self::$is_rendering ) {
			return '';
		}

		$current_post_id = get_the_ID();
		$current_post_id = $current_post_id ? (int) $current_post_id : 0;

		$defaults = array(
			'count'           => 4,
			'category'        => '',
			'post_type'       => '',
			'exclude_current' => 'yes',
			'heading'         => __( 'Recent articles', 'dearcontentica' ),
		);

		$parsed = shortcode_atts( $defaults, $atts, 'dearcontentica_recent_articles' );

		// 1. Sanitize attributes.
		$count           = max( 1, min( 12, absint( $parsed['count'] ) ) );
		$heading         = sanitize_text_field( $parsed['heading'] );
		$raw_exclude     = strtolower( trim( (string) $parsed['exclude_current'] ) );
		$exclude_current = in_array( $raw_exclude, array( 'yes', 'true', '1' ), true );

		// Sanitize post types.
		$enabled_types = dearc_get_enabled_post_types();
		if ( ! empty( $parsed['post_type'] ) ) {
			$raw_types  = is_array( $parsed['post_type'] ) ? $parsed['post_type'] : explode( ',', (string) $parsed['post_type'] );
			$post_types = array_values( array_intersect( array_map( 'sanitize_key', array_map( 'trim', $raw_types ) ), get_post_types( array( 'public' => true ) ) ) );
			if ( empty( $post_types ) ) {
				$post_types = $enabled_types;
			}
		} else {
			$post_types = $enabled_types;
		}

		// Sanitize category tokens.
		$raw_cat   = trim( (string) $parsed['category'] );
		$cat_slugs = array();
		$cat_ids   = array();
		if ( '' !== $raw_cat ) {
			$cat_tokens = array_map( 'trim', explode( ',', $raw_cat ) );
			foreach ( $cat_tokens as $token ) {
				if ( is_numeric( $token ) ) {
					$cat_ids[] = absint( $token );
				} elseif ( ! empty( $token ) ) {
					$cat_slugs[] = sanitize_title( $token );
				}
			}
		}

		// 2. Enforce one-box rule for identical recent shortcodes on the same post.
		$sanitized_sig = (string) wp_json_encode( array( $count, $heading, $exclude_current, $post_types, $cat_slugs, $cat_ids ) );
		$dedup_key     = 'recent_' . $current_post_id . '_' . md5( $sanitized_sig );
		if ( isset( self::$rendered_discovery_shortcodes[ $dedup_key ] ) ) {
			return '';
		}

		// 3. Transient caching (10-minute lifetime).
		$cache_salt    = (int) get_option( 'dearc_discovery_cache_salt', 1 );
		$transient_key = 'dearc_rec_' . md5( $sanitized_sig . '_' . $current_post_id . '_' . $cache_salt );
		$cached_html   = get_transient( $transient_key );
		if ( false !== $cached_html && is_string( $cached_html ) ) {
			self::$rendered_discovery_shortcodes[ $dedup_key ] = true;
			if ( '' !== $cached_html ) {
				wp_enqueue_style( 'dearcontentica' );
			}
			return $cached_html;
		}

		self::$is_rendering = true;

		// 4. Build query.
		$settings      = dearc_get_settings();
		$excluded_pids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'absint', $settings['excluded_post_ids'] ) : array();
		$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'absint', $settings['excluded_categories'] ) : array();

		$post__not_in = $excluded_pids;
		if ( $exclude_current && $current_post_id > 0 ) {
			$post__not_in[] = $current_post_id;
		}
		$post__not_in = array_values( array_unique( $post__not_in ) );

		$tax_query = array();
		if ( ! empty( $cat_ids ) || ! empty( $cat_slugs ) ) {
			if ( ! empty( $cat_ids ) ) {
				$tax_query[] = array(
					'taxonomy' => 'category',
					'field'    => 'term_id',
					'terms'    => $cat_ids,
				);
			}
			if ( ! empty( $cat_slugs ) ) {
				$tax_query[] = array(
					'taxonomy' => 'category',
					'field'    => 'slug',
					'terms'    => $cat_slugs,
				);
			}
		}

		if ( ! empty( $excluded_cats ) ) {
			$tax_query[] = array(
				'taxonomy' => 'category',
				'field'    => 'term_id',
				'terms'    => $excluded_cats,
				'operator' => 'NOT IN',
			);
		}

		if ( count( $tax_query ) > 1 ) {
			$tax_query['relation'] = 'AND';
		}

		$query_args = array(
			'post_type'              => $post_types,
			'post_status'            => 'publish',
			'posts_per_page'         => min( 30, $count + 10 ),
			'has_password'           => false,
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		if ( ! empty( $post__not_in ) ) {
			$query_args['post__not_in'] = $post__not_in;
		}

		if ( ! empty( $tax_query ) ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			$query_args['tax_query'] = $tax_query;
		}

		$q = new WP_Query( $query_args );

		$qualifying_ids = array();
		if ( ! empty( $q->posts ) ) {
			foreach ( $q->posts as $cand_id ) {
				$cand_id = (int) $cand_id;
				if ( ! dearc_is_suggestable_post( $cand_id ) ) {
					continue;
				}
				$qualifying_ids[] = $cand_id;
				if ( count( $qualifying_ids ) >= $count ) {
					break;
				}
			}
		}

		if ( empty( $qualifying_ids ) ) {
			self::$is_rendering                                = false;
			self::$rendered_discovery_shortcodes[ $dedup_key ] = true;
			set_transient( $transient_key, '', 600 );
			return '';
		}

		// 5. Enqueue stylesheet only (discovery cards have no tracking beacon, so JS is not required).
		wp_enqueue_style( 'dearcontentica' );

		// 6. Prime post and thumbnail caches.
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $qualifying_ids, false, true );
		}
		if ( function_exists( 'update_post_thumbnail_cache' ) ) {
			$dummy_query                    = new stdClass();
			$dummy_query->posts             = $qualifying_ids;
			$dummy_query->thumbnails_cached = false;
			update_post_thumbnail_cache( $dummy_query );
		}

		// 7. Render markup.
		$heading_id = 'dearc-recent-heading-' . ( $current_post_id > 0 ? $current_post_id : 'global' ) . '-' . substr( md5( $sanitized_sig ), 0, 6 );

		$output  = '<section class="dearc-related-container dearc-discovery-container" data-discovery-type="recent" aria-label="' . esc_attr( $heading ) . '">';
		$output .= '<h3 id="' . esc_attr( $heading_id ) . '" class="dearc-heading">' . esc_html( $heading ) . '</h3>';
		$output .= self::render_cards_grid(
			$qualifying_ids,
			array(
				'heading_id'   => $heading_id,
				'card_options' => array(
					'extra_card_class' => 'dearc-card-recent',
					'track_related'    => false,
				),
			)
		);
		$output .= '</section>';

		self::$is_rendering                                = false;
		self::$rendered_discovery_shortcodes[ $dedup_key ] = true;

		set_transient( $transient_key, $output, 600 );

		return $output;
	}

	/**
	 * Shortcode callback for [dearcontentica_most_read].
	 *
	 * Attributes:
	 * - count: int (1-12, default 4).
	 * - period: string|int (2, 7, 30, all, or any integer days 1-365; '2' is trending; default 30).
	 * - category: string (comma-separated slugs or term IDs).
	 * - heading: string (default: "Most read").
	 * - exclude_current: string ("yes" or "no", default "yes").
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return string Rendered HTML or empty string.
	 */
	public static function most_read_shortcode( $atts = array() ): string {
		$sanitized_atts = shortcode_atts(
			array(
				'count'           => 4,
				'period'          => '30',
				'category'        => '',
				'heading'         => __( 'Most read', 'dearcontentica' ),
				'exclude_current' => 'yes',
			),
			$atts,
			'dearcontentica_most_read'
		);

		return self::render_most_read( $sanitized_atts );
	}

	/**
	 * Render most-read articles grid based on {prefix}dearc_views table.
	 *
	 * @param array<string, mixed> $args Display arguments.
	 * @return string Rendered HTML or empty string.
	 */
	public static function render_most_read( array $args = array() ): string {
		// 1. Re-entrancy guard.
		if ( self::$is_rendering ) {
			return '';
		}

		self::$is_rendering = true;

		// 2. Sanitize arguments.
		$count           = isset( $args['count'] ) ? max( 1, min( 12, (int) $args['count'] ) ) : 4;
		$period_raw      = isset( $args['period'] ) ? sanitize_key( (string) $args['period'] ) : '30';
		$period          = ( 'all' === $period_raw || is_numeric( $period_raw ) ) ? $period_raw : '30';
		$heading         = ! empty( $args['heading'] ) ? sanitize_text_field( (string) $args['heading'] ) : __( 'Most read', 'dearcontentica' );
		$category        = ! empty( $args['category'] ) ? sanitize_text_field( (string) $args['category'] ) : '';
		$exclude_current = ! isset( $args['exclude_current'] ) || in_array( strtolower( (string) $args['exclude_current'] ), array( 'yes', '1', 'true' ), true );

		$current_post_id = ( is_singular() && in_the_loop() ) ? (int) get_the_ID() : (int) get_queried_object_id();

		// 3. One-box rule per shortcode invocation signature on the page.
		$sanitized_sig = sprintf( 'mr_%d_%s_%s_%s_%d', $count, $period, $category, $heading, $exclude_current ? $current_post_id : 0 );
		$dedup_key     = 'mr_' . ( $current_post_id > 0 ? $current_post_id : 'global' ) . '_' . md5( $sanitized_sig );

		if ( ! empty( self::$rendered_discovery_shortcodes[ $dedup_key ] ) ) {
			self::$is_rendering = false;
			return '';
		}

		// 4. Check transient cache (10-minute lifetime, invalidated via dearc_discovery_cache_salt).
		$salt          = (int) get_option( 'dearc_discovery_cache_salt', 1 );
		$transient_key = 'dearc_mr_' . md5( $sanitized_sig . '_' . $salt );
		$cached        = get_transient( $transient_key );

		if ( false !== $cached ) {
			self::$is_rendering                                = false;
			self::$rendered_discovery_shortcodes[ $dedup_key ] = true;
			if ( '' !== $cached ) {
				wp_enqueue_style( 'dearcontentica' );
			}
			return (string) $cached;
		}

		// 5. Query candidate posts from dearc_views.
		global $wpdb;
		$table_views = $wpdb->prefix . 'dearc_views';

		// Verify table exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_views ) ) !== $table_views ) {
			self::$is_rendering = false;
			return '';
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
		if ( 'all' === $period ) {
			// All-time: sum all historical days including 1970-01-01 archive row.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				"SELECT post_id, SUM(views) AS total_views
				FROM {$table_views}
				GROUP BY post_id
				ORDER BY total_views DESC
				LIMIT 50",
				ARRAY_A
			);
		} else {
			$days   = max( 1, min( 365, (int) $period ) );
			$cutoff = gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );

			// Specific period (e.g. 2 for trending, 7, 30): exclude archive row (1970-01-01).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, SUM(views) AS total_views
					FROM {$table_views}
					WHERE day >= %s AND day != '1970-01-01'
					GROUP BY post_id
					ORDER BY total_views DESC
					LIMIT 50",
					$cutoff
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $rows ) ) {
			self::$is_rendering                                = false;
			self::$rendered_discovery_shortcodes[ $dedup_key ] = true;
			set_transient( $transient_key, '', 600 );
			return '';
		}

		// 6. Filter candidate posts.
		$settings          = dearc_get_settings();
		$excluded_cats     = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();
		$excluded_post_ids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();

		// Parse category attribute if provided.
		$category_filter_ids = array();
		if ( '' !== $category ) {
			$cat_tokens = array_map( 'trim', explode( ',', $category ) );
			foreach ( $cat_tokens as $token ) {
				if ( is_numeric( $token ) ) {
					$category_filter_ids[] = (int) $token;
				} else {
					$term = get_category_by_slug( $token );
					if ( $term && ! is_wp_error( $term ) ) {
						$category_filter_ids[] = (int) $term->term_id;
					}
				}
			}
		}

		$qualifying_ids = array();
		foreach ( $rows as $row ) {
			$cand_id = (int) $row['post_id'];

			if ( $exclude_current && $current_post_id > 0 && $cand_id === $current_post_id ) {
				continue;
			}

			if ( in_array( $cand_id, $excluded_post_ids, true ) ) {
				continue;
			}

			if ( ! dearc_is_suggestable_post( $cand_id ) ) {
				continue;
			}

			if ( ! empty( $excluded_cats ) || ! empty( $category_filter_ids ) ) {
				$post_cats = wp_get_post_categories( $cand_id );
				if ( ! empty( $excluded_cats ) && ! empty( array_intersect( $post_cats, $excluded_cats ) ) ) {
					continue;
				}
				if ( ! empty( $category_filter_ids ) && empty( array_intersect( $post_cats, $category_filter_ids ) ) ) {
					continue;
				}
			}

			$qualifying_ids[] = $cand_id;
			if ( count( $qualifying_ids ) >= $count ) {
				break;
			}
		}

		if ( empty( $qualifying_ids ) ) {
			self::$is_rendering                                = false;
			self::$rendered_discovery_shortcodes[ $dedup_key ] = true;
			set_transient( $transient_key, '', 600 );
			return '';
		}

		// 7. Enqueue stylesheet.
		wp_enqueue_style( 'dearcontentica' );

		// 8. Prime post and thumbnail caches.
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $qualifying_ids, false, true );
		}
		if ( function_exists( 'update_post_thumbnail_cache' ) ) {
			$dummy_query                    = new stdClass();
			$dummy_query->posts             = $qualifying_ids;
			$dummy_query->thumbnails_cached = false;
			update_post_thumbnail_cache( $dummy_query );
		}

		// 9. Render markup.
		$heading_id = 'dearc-most-read-heading-' . ( $current_post_id > 0 ? $current_post_id : 'global' ) . '-' . substr( md5( $sanitized_sig ), 0, 6 );

		$output  = '<section class="dearc-related-container dearc-discovery-container" data-discovery-type="most_read" aria-label="' . esc_attr( $heading ) . '">';
		$output .= '<h3 id="' . esc_attr( $heading_id ) . '" class="dearc-heading">' . esc_html( $heading ) . '</h3>';
		$output .= self::render_cards_grid(
			$qualifying_ids,
			array(
				'heading_id'   => $heading_id,
				'card_options' => array(
					'extra_card_class' => 'dearc-card-most-read',
					'track_related'    => false,
				),
			)
		);
		$output .= '</section>';

		self::$is_rendering                                = false;
		self::$rendered_discovery_shortcodes[ $dedup_key ] = true;

		set_transient( $transient_key, $output, 600 );

		return $output;
	}

	/**
	 * Shortcode [dearcontentica] to render the Read Next box.
	 *
	 * Attributes:
	 * - count: int (1-12).
	 * - heading: string.
	 * - fallback: string ("hide" or "latest").
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string Rendered box HTML or empty string.
	 */
	public static function shortcode( $atts = array() ): string {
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

		$sanitized_atts = shortcode_atts(
			array(
				'count'    => '',
				'heading'  => '',
				'fallback' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'dearcontentica'
		);

		self::mark_rendered( $post_id );
		return self::get_related_html( $post_id, $sanitized_atts );
	}

	/**
	 * Shortcode [dearcontentica_related_articles] alias of [dearcontentica].
	 *
	 * Attributes:
	 * - count: int (1-12).
	 * - heading: string.
	 * - fallback: string ("hide" or "latest").
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string Rendered box HTML or empty string.
	 */
	public static function related_articles_shortcode( $atts = array() ): string {
		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return '';
		}

		$post_id = (int) $post_id;

		// Obey per-post hide setting.
		if ( '1' === (string) get_post_meta( $post_id, '_dearc_hide', true ) ) {
			return '';
		}

		// Strictly one box per post per page (shares same registry with [dearcontentica]).
		if ( self::is_rendered( $post_id ) ) {
			return '';
		}

		$sanitized_atts = shortcode_atts(
			array(
				'count'    => '',
				'heading'  => '',
				'fallback' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'dearcontentica_related_articles'
		);

		self::mark_rendered( $post_id );
		return self::get_related_html( $post_id, $sanitized_atts );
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

		// If post content already manually includes any DearContentica shortcode, do not duplicate.
		if (
			has_shortcode( $content, 'dearcontentica' )
			|| has_shortcode( $content, 'dearcontentica_related_articles' )
			|| has_shortcode( $content, 'dearcontentica_recommendations' )
			|| has_shortcode( $content, 'dearcontentica_most_read' )
			|| has_shortcode( $content, 'dearcontentica_recent_articles' )
		) {
			return $content;
		}

		self::mark_rendered( $post_id );
		return $content . self::get_related_html( $post_id );
	}

	/**
	 * Retrieve qualifying most-read post IDs for a given time window.
	 *
	 * @param int   $period       Window in days (2 for trending, 7, 30, 0 for all-time).
	 * @param int   $limit        Maximum post IDs to return.
	 * @param int[] $category_ids Optional category filter IDs.
	 * @param int[] $exclude_ids  Optional post IDs to exclude.
	 * @return int[] Array of qualifying post IDs.
	 */
	public static function get_most_read_post_ids( int $period = 30, int $limit = 4, array $category_ids = array(), array $exclude_ids = array() ): array {
		global $wpdb;
		$table_views = $wpdb->prefix . 'dearc_views';
		$limit       = max( 1, min( 50, $limit ) );

		if ( 0 === $period ) {
			// All-time query.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				"SELECT post_id, SUM(views) AS total_views 
				FROM {$table_views} 
				GROUP BY post_id 
				ORDER BY total_views DESC 
				LIMIT 50",
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		} else {
			$cutoff = gmdate( 'Y-m-d', strtotime( "-{$period} days" ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, SUM(views) AS total_views 
					FROM {$table_views} 
					WHERE day >= %s 
					GROUP BY post_id 
					ORDER BY total_views DESC 
					LIMIT 50",
					$cutoff
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		if ( empty( $rows ) ) {
			return array();
		}

		$settings          = dearc_get_settings();
		$excluded_cats     = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();
		$excluded_post_ids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
		$all_excluded_pids = array_flip( array_merge( $excluded_post_ids, $exclude_ids ) );

		$qualifying_ids = array();
		foreach ( $rows as $row ) {
			$cand_id = (int) $row['post_id'];
			if ( isset( $all_excluded_pids[ $cand_id ] ) ) {
				continue;
			}
			if ( ! dearc_is_suggestable_post( $cand_id ) ) {
				continue;
			}
			if ( ! empty( $excluded_cats ) || ! empty( $category_ids ) ) {
				$post_cats = wp_get_post_categories( $cand_id );
				if ( ! empty( $excluded_cats ) && ! empty( array_intersect( $post_cats, $excluded_cats ) ) ) {
					continue;
				}
				if ( ! empty( $category_ids ) && empty( array_intersect( $post_cats, $category_ids ) ) ) {
					continue;
				}
			}

			$qualifying_ids[] = $cand_id;
			if ( count( $qualifying_ids ) >= $limit ) {
				break;
			}
		}

		return $qualifying_ids;
	}

	/**
	 * Shortcode callback for [dearcontentica_recommendations].
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return string Rendered HTML markup.
	 */
	public static function recommendations_shortcode( array $atts = array() ): string {
		return self::render_recommendations( $atts );
	}

	/**
	 * Render personalized recommendations box with zero CLS skeleton cards.
	 *
	 * @param array<string, mixed> $args Display arguments ('count', 'heading', 'exclude_current').
	 * @return string Rendered HTML markup.
	 */
	public static function render_recommendations( array $args = array() ): string {
		$current_post_id = (int) get_the_ID();
		if ( $current_post_id <= 0 && is_singular() ) {
			$current_post_id = (int) get_queried_object_id();
		}

		$defaults = array(
			'count'           => 4,
			'heading'         => __( 'Recommended for you', 'dearcontentica' ),
			'exclude_current' => 'yes',
		);

		$parsed = shortcode_atts( $defaults, $args, 'dearcontentica_recommendations' );

		$count           = max( 1, min( 12, absint( $parsed['count'] ) ) );
		$heading         = sanitize_text_field( $parsed['heading'] );
		$raw_exclude     = strtolower( trim( (string) $parsed['exclude_current'] ) );
		$exclude_current = in_array( $raw_exclude, array( 'yes', 'true', '1' ), true );
		$exclude_id      = ( $exclude_current && $current_post_id > 0 ) ? $current_post_id : 0;

		$sanitized_sig = (string) wp_json_encode( array( $count, $heading, $exclude_id ) );
		$dedup_key     = 'recommendations_' . $current_post_id . '_' . md5( $sanitized_sig );
		if ( isset( self::$rendered_discovery_shortcodes[ $dedup_key ] ) ) {
			return '';
		}
		self::$rendered_discovery_shortcodes[ $dedup_key ] = true;

		wp_enqueue_style( 'dearcontentica' );
		wp_enqueue_script( 'dearcontentica-recommendations' );

		$endpoint   = rest_url( 'dearcontentica/v1/recommendations' );
		$heading_id = 'dearc-rec-heading-' . ( $current_post_id > 0 ? $current_post_id : 'global' ) . '-' . substr( md5( $sanitized_sig ), 0, 6 );

		$output  = '<section class="dearc-related-container dearc-discovery-container dearc-recommendations-container" data-discovery-type="personalized" data-endpoint="' . esc_url( $endpoint ) . '" data-count="' . (int) $count . '" data-exclude="' . (int) $exclude_id . '" aria-label="' . esc_attr( $heading ) . '">';
		$output .= '<h3 id="' . esc_attr( $heading_id ) . '" class="dearc-heading">' . esc_html( $heading ) . '</h3>';
		$output .= '<ul class="dearc-grid dearc-recommendations-grid" aria-labelledby="' . esc_attr( $heading_id ) . '">';

		// Zero-CLS skeleton placeholder cards with identical dimensions and styles.
		for ( $i = 0; $i < $count; $i++ ) {
			$output .= '<li class="dearc-card dearc-card-placeholder" aria-hidden="true">';
			$output .= '<div class="dearc-card-link">';
			$output .= '<span class="dearc-thumb-wrap dearc-skeleton-thumb"></span>';
			$output .= '<span class="dearc-card-title dearc-skeleton-title"></span>';
			$output .= '</div>';
			$output .= '</li>';
		}

		$output .= '</ul>';
		$output .= '</section>';

		return $output;
	}
}


DearC_Display::init();
