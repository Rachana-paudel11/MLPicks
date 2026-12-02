<?php
/**
 * Frontend display handler for MLPicks related content.
 *
 * @package MLPicks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class MLPicks_Display
 *
 * Handles frontend rendering, shortcodes, and auto-placement.
 */
class MLPicks_Display {

	/**
	 * Registry of post IDs where the related content box has already rendered.
	 *
	 * @var array<int, bool>
	 */
	private static $rendered_posts = array();

	/**
	 * Registry of post IDs where the inline box has already rendered.
	 *
	 * @var array<int, bool>
	 */
	private static $rendered_inline_posts = array();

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
		add_action( 'init', array( __CLASS__, 'register_display_assets' ) );
		add_action( 'init', array( __CLASS__, 'register_gutenberg_block' ) );

		// Primary MLPicks shortcodes.
		add_shortcode( 'mlpicks', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'mlpicks_related_articles', array( __CLASS__, 'related_articles_shortcode' ) );
		add_shortcode( 'mlpicks_recent_articles', array( __CLASS__, 'recent_articles_shortcode' ) );
		add_shortcode( 'mlpicks_most_read', array( __CLASS__, 'most_read_shortcode' ) );
		add_shortcode( 'mlpicks_recommendations', array( __CLASS__, 'recommendations_shortcode' ) );
		add_shortcode( 'mlpicks_comparison', array( __CLASS__, 'comparison_shortcode' ) );
		add_shortcode( 'mlpicks_inline', array( __CLASS__, 'inline_shortcode' ) );

		// Legacy aliases for backwards compatibility.
		add_shortcode( 'dearcontentica', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'dearcontentica_related_articles', array( __CLASS__, 'related_articles_shortcode' ) );
		add_shortcode( 'dearcontentica_recent_articles', array( __CLASS__, 'recent_articles_shortcode' ) );
		add_shortcode( 'dearcontentica_most_read', array( __CLASS__, 'most_read_shortcode' ) );
		add_shortcode( 'dearcontentica_recommendations', array( __CLASS__, 'recommendations_shortcode' ) );
		add_shortcode( 'dearcontentica_comparison', array( __CLASS__, 'comparison_shortcode' ) );
		add_shortcode( 'dearcontentica_inline', array( __CLASS__, 'inline_shortcode' ) );
		add_filter( 'the_content', array( __CLASS__, 'auto_place_related' ), 20 );
	}

	/**
	 * Reset rendered registries (primarily for automated testing).
	 *
	 * @return void
	 */
	public static function reset_rendered(): void {
		self::$rendered_posts                = array();
		self::$rendered_inline_posts         = array();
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
	 * Register MLPicks stylesheet and scripts.
	 *
	 * @return void
	 */
	public static function register_display_assets(): void {
		$css_path    = dirname( __DIR__ ) . '/assets/css/mlpicks.css';
		$js_path     = dirname( __DIR__ ) . '/assets/js/mlpicks.js';
		$rec_js_path = dirname( __DIR__ ) . '/assets/js/mlpicks-recommendations.js';
		$css_ver     = file_exists( $css_path ) ? (string) filemtime( $css_path ) : '1.3.2';
		$js_ver      = file_exists( $js_path ) ? (string) filemtime( $js_path ) : '1.3.2';
		$rec_js_ver  = file_exists( $rec_js_path ) ? (string) filemtime( $rec_js_path ) : '1.3.2';

		wp_register_style(
			'mlpicks',
			plugins_url( 'assets/css/mlpicks.css', dirname( __DIR__ ) . '/mlpicks.php' ),
			array(),
			$css_ver
		);

		wp_register_script(
			'mlpicks',
			plugins_url( 'assets/js/mlpicks.js', dirname( __DIR__ ) . '/mlpicks.php' ),
			array(),
			$js_ver,
			true
		);

		wp_register_script(
			'mlpicks-recommendations',
			plugins_url( 'assets/js/mlpicks-recommendations.js', dirname( __DIR__ ) . '/mlpicks.php' ),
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
		if ( '1' === (string) get_post_meta( $post_id, '_mlpicks_hide', true ) ) {
			return '';
		}

		self::$is_rendering = true;

		$settings = mlpicks_get_settings();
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
			$heading = ! empty( $settings['heading_text'] ) ? $settings['heading_text'] : __( 'Read next', 'mlpicks' );
		}

		$selection  = self::get_related_selection( $post_id, $limit, $fallback_mode );
		$real_ids   = array_keys( array_diff( $selection, array( 'latest' ) ) );
		$filler_ids = array_keys( array_intersect( $selection, array( 'latest' ) ) );

		// If no real suggestions and no filler cards exist, output nothing.
		if ( empty( $real_ids ) && empty( $filler_ids ) ) {
			self::$is_rendering = false;
			return '';
		}

		// 4. Enqueue stylesheet and script (only when the box is actually rendered).
		wp_enqueue_style( 'mlpicks' );
		wp_enqueue_script( 'mlpicks' );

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
		$endpoint        = rest_url( 'mlpicks/v1/click' );
		$impression_attr = '';
		$ignore_editors  = ! isset( $settings['ignore_editor_views'] ) || ! empty( $settings['ignore_editor_views'] );
		$is_editor       = $ignore_editors && current_user_can( 'edit_posts' );

		if ( ! empty( $settings['track_impressions'] ) && ! $is_editor ) {
			$impression_attr = ' data-impression-endpoint="' . esc_url( rest_url( 'mlpicks/v1/impression' ) ) . '"';
		}

		$layout = self::resolve_layout( (string) ( $args['layout'] ?? '' ), $settings );

		$show_date = false;
		if ( isset( $args['show_date'] ) && '' !== $args['show_date'] ) {
			$raw_date  = strtolower( trim( (string) $args['show_date'] ) );
			$show_date = in_array( $raw_date, array( 'yes', 'true', '1' ), true );
		} else {
			$show_date = ! empty( $settings['show_date'] );
		}

		$show_category = false;
		if ( isset( $args['show_category'] ) && '' !== $args['show_category'] ) {
			$raw_cat       = strtolower( trim( (string) $args['show_category'] ) );
			$show_category = in_array( $raw_cat, array( 'yes', 'true', '1' ), true );
		} else {
			$show_category = ! empty( $settings['show_category'] );
		}

		$show_reading_time = false;
		if ( isset( $args['show_reading_time'] ) && '' !== $args['show_reading_time'] ) {
			$raw_rt            = strtolower( trim( (string) $args['show_reading_time'] ) );
			$show_reading_time = in_array( $raw_rt, array( 'yes', 'true', '1' ), true );
		} else {
			$show_reading_time = ! empty( $settings['show_reading_time'] );
		}

		$layout_class = 'list' === $layout ? ' mlpicks-layout-list' : ' mlpicks-layout-grid';
		$output       = '<section class="mlpicks-related-container' . esc_attr( $layout_class ) . '" data-post-id="' . esc_attr( $post_id ) . '" data-endpoint="' . esc_url( $endpoint ) . '"' . $impression_attr . ' aria-label="' . esc_attr__( 'Related content', 'mlpicks' ) . '">';

		// Group 1: Real close matches under main heading.
		if ( ! empty( $real_ids ) ) {
			$heading_id = 'mlpicks-heading-' . $post_id;
			$output    .= '<h3 id="' . esc_attr( $heading_id ) . '" class="mlpicks-heading">' . esc_html( $heading ) . '</h3>';
			$output    .= self::render_cards_grid(
				$real_ids,
				array(
					'heading_id'   => $heading_id,
					'layout'       => $layout,
					'card_options' => array(
						'track_related'     => true,
						'show_date'         => $show_date,
						'show_category'     => $show_category,
						'show_reading_time' => $show_reading_time,
					),
				)
			);
		}

		// Group 2: Filler newest posts under separate heading (no tracking attributes).
		if ( ! empty( $filler_ids ) ) {
			$fallback_heading_id = 'mlpicks-heading-fallback-' . $post_id;
			$output             .= '<h3 id="' . esc_attr( $fallback_heading_id ) . '" class="mlpicks-heading mlpicks-heading-fallback">' . esc_html__( 'Latest posts', 'mlpicks' ) . '</h3>';
			$output             .= self::render_cards_grid(
				$filler_ids,
				array(
					'heading_id'   => $fallback_heading_id,
					'layout'       => $layout,
					'card_options' => array(
						'extra_card_class'  => 'mlpicks-card-fallback',
						'track_related'     => false,
						'show_date'         => $show_date,
						'show_category'     => $show_category,
						'show_reading_time' => $show_reading_time,
					),
				)
			);
		}

		$output .= '</section>';

		self::$is_rendering = false;
		return $output;
	}

	/**
	 * Retrieve thumbnail image URL for a post, with fallback to first content image.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $size    Optional. WordPress image size. Default 'medium'.
	 * @return string Image URL or empty string.
	 */
	public static function get_post_thumbnail_url( int $post_id, string $size = 'medium' ): string {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return '';
		}

		if ( has_post_thumbnail( $post_id ) ) {
			$img = wp_get_attachment_image_src( get_post_thumbnail_id( $post_id ), $size );
			if ( ! empty( $img[0] ) ) {
				return (string) $img[0];
			}
		}

		$settings = mlpicks_get_settings();
		if ( empty( $settings['fallback_first_image'] ) ) {
			return '';
		}

		$post = get_post( $post_id );
		if ( ! $post || empty( $post->post_content ) ) {
			return '';
		}

		// 1. Check for Gutenberg image block ID.
		if ( preg_match( '/<!--\s+wp:image\s+{[^}]*"id":\s*(\d+)/i', $post->post_content, $matches ) ) {
			$att_id = absint( $matches[1] );
			if ( $att_id > 0 && wp_attachment_is_image( $att_id ) ) {
				$img = wp_get_attachment_image_src( $att_id, $size );
				if ( ! empty( $img[0] ) ) {
					return (string) $img[0];
				}
			}
		}

		// 2. Fallback to standard <img> src in post content.
		if ( preg_match_all( '/<img[^>]+src=[\'"]([^\'"]+)[\'"]/i', $post->post_content, $matches ) ) {
			foreach ( $matches[1] as $raw_src ) {
				$src = esc_url_raw( $raw_src );
				if ( self::is_valid_content_image_url( $src ) ) {
					return $src;
				}
			}
		}

		return '';
	}

	/**
	 * Check if an image URL is a valid content image (not an icon, tracking pixel, emoji, or avatar).
	 *
	 * @param string $url Image URL.
	 * @return bool True if valid content image.
	 */
	protected static function is_valid_content_image_url( string $url ): bool {
		if ( '' === $url ) {
			return false;
		}

		// Skip data URIs.
		if ( 0 === strpos( $url, 'data:' ) ) {
			return false;
		}

		$lower_url = strtolower( $url );

		// Skip tracking pixels, avatars, emojis, smilies, and icons.
		$blocked_patterns = array(
			'1x1',
			'pixel',
			'beacon',
			'tracking',
			'gravatar.com',
			'avatar',
			'smilies',
			'core/emoji',
			'.svg',
			'transparent.gif',
			'blank.gif',
		);

		foreach ( $blocked_patterns as $pattern ) {
			if ( false !== strpos( $lower_url, $pattern ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Retrieve thumbnail HTML markup for a post card, with fallback to first content image.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $thumb_class Optional. CSS class for the thumbnail element. Default 'mlpicks-thumb'.
	 * @param string $size        Optional. WordPress image size. Default 'medium'.
	 * @return string Rendered <img> tag or empty string.
	 */
	public static function get_post_card_thumbnail( int $post_id, string $thumb_class = 'mlpicks-thumb', string $size = 'medium' ): string {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return '';
		}

		if ( has_post_thumbnail( $post_id ) ) {
			return (string) get_the_post_thumbnail(
				$post_id,
				$size,
				array(
					'class'   => $thumb_class,
					'alt'     => '',
					'loading' => 'lazy',
				)
			);
		}

		$settings = mlpicks_get_settings();
		if ( empty( $settings['fallback_first_image'] ) ) {
			return '';
		}

		$post = get_post( $post_id );
		if ( ! $post || empty( $post->post_content ) ) {
			return '';
		}

		// 1. Check for Gutenberg image block ID.
		if ( preg_match( '/<!--\s+wp:image\s+{[^}]*"id":\s*(\d+)/i', $post->post_content, $matches ) ) {
			$att_id = absint( $matches[1] );
			if ( $att_id > 0 && wp_attachment_is_image( $att_id ) ) {
				$img = wp_get_attachment_image(
					$att_id,
					$size,
					false,
					array(
						'class'   => $thumb_class,
						'alt'     => '',
						'loading' => 'lazy',
					)
				);
				if ( ! empty( $img ) ) {
					return (string) $img;
				}
			}
		}

		// 2. Fallback to standard <img> src in post content.
		if ( preg_match_all( '/<img[^>]+src=[\'"]([^\'"]+)[\'"]/i', $post->post_content, $matches ) ) {
			foreach ( $matches[1] as $raw_src ) {
				$src = esc_url( $raw_src );
				if ( self::is_valid_content_image_url( $src ) ) {
					return '<img src="' . $src . '" class="' . esc_attr( $thumb_class ) . '" alt="" loading="lazy" />';
				}
			}
		}

		return '';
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
		if ( ! mlpicks_is_suggestable_post( $post_id ) ) {
			return '';
		}

		$title     = get_the_title( $post_id );
		$permalink = get_permalink( $post_id );

		$classes = array( 'mlpicks-card' );
		if ( ! empty( $options['extra_card_class'] ) ) {
			$classes[] = sanitize_html_class( $options['extra_card_class'] );
		}

		$layout_opt = isset( $options['layout'] ) && 'list' === $options['layout'] ? 'list' : 'grid';

		$cat_pill_html = '';
		if ( ! empty( $options['show_category'] ) ) {
			$categories = get_the_category( $post_id );
			if ( ! empty( $categories[0] ) ) {
				$cat_pill_html = '<span class="mlpicks-cat-pill">' . esc_html( $categories[0]->name ) . '</span>';
			}
		}

		$thumb_html         = '';
		$inline_cat_pill    = '';
		$thumb              = self::get_post_card_thumbnail( $post_id, 'mlpicks-thumb', 'medium' );
		if ( '' !== $thumb ) {
			$classes[] = 'mlpicks-card-has-thumb';
			if ( 'list' === $layout_opt && '' !== $cat_pill_html ) {
				// In horizontal list layout, keep the small thumbnail unobstructed and place the badge in the text body.
				$inline_cat_pill = '<span class="mlpicks-cat-pill mlpicks-cat-pill-inline">' . esc_html( $categories[0]->name ) . '</span>';
				$thumb_html      = '<span class="mlpicks-thumb-wrap">' . $thumb . '</span>';
			} else {
				$thumb_html = '<span class="mlpicks-thumb-wrap">' . $thumb . $cat_pill_html . '</span>';
			}
		} else {
			$classes[] = 'mlpicks-card-no-thumb';
			if ( '' !== $cat_pill_html ) {
				$inline_cat_pill = '<span class="mlpicks-cat-pill mlpicks-cat-pill-inline">' . esc_html( $categories[0]->name ) . '</span>';
			}
		}

		$excerpt_html = '';
		if ( '' === $thumb ) {
			$raw_content = get_post_field( 'post_content', $post_id );
			$clean_text  = wp_strip_all_tags( strip_shortcodes( (string) $raw_content ) );
			$excerpt     = wp_trim_words( $clean_text, 14, '...' );
			if ( '' !== $excerpt ) {
				$excerpt_html = '<span class="mlpicks-card-excerpt">' . esc_html( $excerpt ) . '</span>';
			}
		}

		$date_html  = '';
		$meta_parts = array();
		if ( ! empty( $options['show_date'] ) ) {
			$meta_parts[] = esc_html( get_the_date( '', $post_id ) );
		}
		if ( ! empty( $options['show_reading_time'] ) ) {
			$raw_c      = get_post_field( 'post_content', $post_id );
			$clean_text = wp_strip_all_tags( strip_shortcodes( (string) $raw_c ) );
			$words      = str_word_count( $clean_text );
			$minutes    = max( 1, (int) ceil( $words / 200 ) );
			/* translators: %d: estimated reading time in minutes */
			$meta_parts[] = esc_html( sprintf( _n( '%d min read', '%d min read', $minutes, 'mlpicks' ), $minutes ) );
		}
		if ( ! empty( $meta_parts ) ) {
			$date_html = '<span class="mlpicks-card-date">- ' . implode( ' &bull; ', $meta_parts ) . '</span>';
		}

		$li_attrs = 'class="' . esc_attr( implode( ' ', $classes ) ) . '"';
		$a_attrs  = 'class="mlpicks-card-link"';

		if ( ! empty( $options['track_related'] ) ) {
			$li_attrs .= ' data-related-id="' . esc_attr( $post_id ) . '"';
			$a_attrs  .= ' data-related-id="' . esc_attr( $post_id ) . '"';
		}

		$output  = '<li ' . $li_attrs . '>';
		$output .= '<a href="' . esc_url( $permalink ) . '" ' . $a_attrs . '>';
		$output .= $thumb_html;
		$output .= '<span class="mlpicks-card-body">';
		if ( '' !== $inline_cat_pill ) {
			$output .= $inline_cat_pill;
		}
		$output .= '<span class="mlpicks-card-title">' . esc_html( $title ) . '</span>';
		if ( '' !== $excerpt_html ) {
			$output .= $excerpt_html;
		}
		if ( '' !== $date_html ) {
			$output .= $date_html;
		}
		$output .= '</span>';
		$output .= '</a>';
		$output .= '</li>';

		return $output;
	}

	/**
	 * Render a grid or list of cards.
	 *
	 * @param int[]                $post_ids Array of post IDs.
	 * @param array<string, mixed> $args {
	 *     Optional. Grid arguments.
	 *
	 *     @type string               $heading_id   ID of heading for aria-labelledby.
	 *     @type string               $layout       Display layout ("grid" or "list").
	 *     @type array<string, mixed> $card_options Options passed to render_card_item().
	 * }
	 * @return string Rendered <ul> grid markup.
	 */
	public static function render_cards_grid( array $post_ids, array $args = array() ): string {
		if ( empty( $post_ids ) ) {
			return '';
		}

		$heading_id             = ! empty( $args['heading_id'] ) ? (string) $args['heading_id'] : '';
		$card_options           = ! empty( $args['card_options'] ) && is_array( $args['card_options'] ) ? $args['card_options'] : array();
		$layout                 = ! empty( $args['layout'] ) && 'list' === $args['layout'] ? 'list' : 'grid';
		$card_options['layout'] = $layout;

		$list_class = 'list' === $layout ? 'mlpicks-grid mlpicks-list' : 'mlpicks-grid';
		$aria_attr  = $heading_id ? ' aria-labelledby="' . esc_attr( $heading_id ) . '"' : '';
		$output     = '<ul class="' . esc_attr( $list_class ) . '"' . $aria_attr . '>';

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
		$parsed_atts = self::normalize_shortcode_atts( $atts );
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
			'count'             => 4,
			'category'          => '',
			'post_type'         => '',
			'exclude_current'   => 'yes',
			'heading'           => __( 'Recent articles', 'mlpicks' ),
			'layout'            => '',
			'show_date'         => '',
			'show_category'     => '',
			'show_reading_time' => '',
		);

		$parsed = shortcode_atts( $defaults, $atts, 'mlpicks_recent_articles' );

		// 1. Sanitize attributes.
		$count           = max( 1, min( 12, absint( $parsed['count'] ) ) );
		$heading         = sanitize_text_field( $parsed['heading'] );
		$raw_exclude     = strtolower( trim( (string) $parsed['exclude_current'] ) );
		$exclude_current = in_array( $raw_exclude, array( 'yes', 'true', '1' ), true );

		// Sanitize post types.
		$enabled_types = mlpicks_get_enabled_post_types();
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

		$settings = mlpicks_get_settings();
		$layout   = self::resolve_layout( (string) ( $parsed['layout'] ?? '' ), $settings );

		$show_date = false;
		if ( isset( $parsed['show_date'] ) && '' !== $parsed['show_date'] ) {
			$show_date = in_array( strtolower( trim( (string) $parsed['show_date'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_date = ! empty( $settings['show_date'] );
		}

		$show_category = false;
		if ( isset( $parsed['show_category'] ) && '' !== $parsed['show_category'] ) {
			$show_category = in_array( strtolower( trim( (string) $parsed['show_category'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_category = ! empty( $settings['show_category'] );
		}

		$show_reading_time = false;
		if ( isset( $parsed['show_reading_time'] ) && '' !== $parsed['show_reading_time'] ) {
			$show_reading_time = in_array( strtolower( trim( (string) $parsed['show_reading_time'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_reading_time = ! empty( $settings['show_reading_time'] );
		}

		// 2. Enforce one-box rule and build full presentation cache key.
		$sanitized_sig = (string) wp_json_encode(
			array(
				'count'             => $count,
				'heading'           => $heading,
				'exclude_current'   => $exclude_current,
				'post_types'        => $post_types,
				'cat_slugs'         => $cat_slugs,
				'cat_ids'           => $cat_ids,
				'layout'            => $layout,
				'show_date'         => $show_date,
				'show_category'     => $show_category,
				'show_reading_time' => $show_reading_time,
				'locale'            => get_locale(),
			)
		);
		$dedup_key     = 'recent_' . $current_post_id . '_' . md5( $sanitized_sig );
		if ( isset( self::$rendered_discovery_shortcodes[ $dedup_key ] ) ) {
			return '';
		}

		// 3. Transient caching (10-minute lifetime).
		$cache_salt    = (int) get_option( 'mlpicks_discovery_cache_salt', 1 );
		$transient_key = 'mlpicks_rec_' . md5( $sanitized_sig . '_' . $current_post_id . '_' . $cache_salt );
		$cached_html   = get_transient( $transient_key );
		if ( false !== $cached_html && is_string( $cached_html ) ) {
			self::$rendered_discovery_shortcodes[ $dedup_key ] = true;
			if ( '' !== $cached_html ) {
				wp_enqueue_style( 'mlpicks' );
			}
			return $cached_html;
		}

		self::$is_rendering = true;

		// 4. Build query.
		$settings      = mlpicks_get_settings();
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
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes already-rendered and excluded posts.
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
				if ( ! mlpicks_is_suggestable_post( $cand_id ) ) {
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
		wp_enqueue_style( 'mlpicks' );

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
		$heading_id = 'mlpicks-recent-heading-' . ( $current_post_id > 0 ? $current_post_id : 'global' ) . '-' . substr( md5( $sanitized_sig ), 0, 6 );

		$settings = mlpicks_get_settings();
		$layout   = self::resolve_layout( (string) ( $parsed['layout'] ?? '' ), $settings );

		$show_date = false;
		if ( isset( $parsed['show_date'] ) && '' !== $parsed['show_date'] ) {
			$show_date = in_array( strtolower( trim( (string) $parsed['show_date'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_date = ! empty( $settings['show_date'] );
		}

		$show_category = false;
		if ( isset( $parsed['show_category'] ) && '' !== $parsed['show_category'] ) {
			$show_category = in_array( strtolower( trim( (string) $parsed['show_category'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_category = ! empty( $settings['show_category'] );
		}

		$show_reading_time = false;
		if ( isset( $parsed['show_reading_time'] ) && '' !== $parsed['show_reading_time'] ) {
			$show_reading_time = in_array( strtolower( trim( (string) $parsed['show_reading_time'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_reading_time = ! empty( $settings['show_reading_time'] );
		}

		$layout_class = 'list' === $layout ? ' mlpicks-layout-list' : ' mlpicks-layout-grid';
		$output       = '<section class="mlpicks-related-container mlpicks-discovery-container' . esc_attr( $layout_class ) . '" data-discovery-type="recent" aria-label="' . esc_attr( $heading ) . '">';
		$output      .= '<h3 id="' . esc_attr( $heading_id ) . '" class="mlpicks-heading">' . esc_html( $heading ) . '</h3>';
		$output      .= self::render_cards_grid(
			$qualifying_ids,
			array(
				'heading_id'   => $heading_id,
				'layout'       => $layout,
				'card_options' => array(
					'extra_card_class'  => 'mlpicks-card-recent',
					'track_related'     => false,
					'show_date'         => $show_date,
					'show_category'     => $show_category,
					'show_reading_time' => $show_reading_time,
				),
			)
		);
		$output      .= '</section>';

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
	 * - period: string|int (1–90 days or all; default 30).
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
				'count'             => 4,
				'period'            => '30',
				'category'          => '',
				'heading'           => __( 'Most read', 'mlpicks' ),
				'exclude_current'   => 'yes',
				'layout'            => '',
				'show_date'         => '',
				'show_category'     => '',
				'show_reading_time' => '',
			),
			self::normalize_shortcode_atts( $atts ),
			'mlpicks_most_read'
		);

		return self::render_most_read( $sanitized_atts );
	}

	/**
	 * Render most-read articles grid based on {prefix}mlpicks_views table.
	 *
	 * @param array<string, mixed> $args Display arguments.
	 * @return string Rendered HTML or empty string.
	 */
	public static function render_most_read( array $args = array() ): string {
		// 1. Re-entrancy guard.
		if ( self::$is_rendering ) {
			return '';
		}

		// 2. Sanitize arguments.
		$count           = isset( $args['count'] ) ? max( 1, min( 12, (int) $args['count'] ) ) : 4;
		$period_raw      = isset( $args['period'] ) ? sanitize_key( (string) $args['period'] ) : '30';
		$period          = 'all' === $period_raw ? 'all' : ( is_numeric( $period_raw ) ? max( 1, min( 90, (int) $period_raw ) ) : 30 );
		$heading         = ! empty( $args['heading'] ) ? sanitize_text_field( (string) $args['heading'] ) : __( 'Most read', 'mlpicks' );
		$category        = ! empty( $args['category'] ) ? sanitize_text_field( (string) $args['category'] ) : '';
		$exclude_current = ! isset( $args['exclude_current'] ) || in_array( strtolower( (string) $args['exclude_current'] ), array( 'yes', '1', 'true' ), true );

		$settings = mlpicks_get_settings();
		$layout   = self::resolve_layout( (string) ( $args['layout'] ?? '' ), $settings );

		$show_date = false;
		if ( isset( $args['show_date'] ) && '' !== $args['show_date'] ) {
			$show_date = in_array( strtolower( trim( (string) $args['show_date'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_date = ! empty( $settings['show_date'] );
		}

		$show_category = false;
		if ( isset( $args['show_category'] ) && '' !== $args['show_category'] ) {
			$show_category = in_array( strtolower( trim( (string) $args['show_category'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_category = ! empty( $settings['show_category'] );
		}

		$show_reading_time = false;
		if ( isset( $args['show_reading_time'] ) && '' !== $args['show_reading_time'] ) {
			$show_reading_time = in_array( strtolower( trim( (string) $args['show_reading_time'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_reading_time = ! empty( $settings['show_reading_time'] );
		}

		$current_post_id = ( is_singular() && in_the_loop() ) ? (int) get_the_ID() : (int) get_queried_object_id();

		// 3. One-box rule per shortcode invocation signature on the page.
		$sanitized_sig = (string) wp_json_encode(
			array(
				'count'             => $count,
				'period'            => $period,
				'category'          => $category,
				'heading'           => $heading,
				'exclude_current'   => $exclude_current ? $current_post_id : 0,
				'layout'            => $layout,
				'show_date'         => $show_date,
				'show_category'     => $show_category,
				'show_reading_time' => $show_reading_time,
				'locale'            => get_locale(),
			)
		);
		$dedup_key     = 'mr_' . ( $current_post_id > 0 ? $current_post_id : 'global' ) . '_' . md5( $sanitized_sig );

		if ( ! empty( self::$rendered_discovery_shortcodes[ $dedup_key ] ) ) {
			return '';
		}

		// 4. Check transient cache (10-minute lifetime, invalidated via mlpicks_discovery_cache_salt).
		$salt          = (int) get_option( 'mlpicks_discovery_cache_salt', 1 );
		$transient_key = 'mlpicks_mr_' . md5( $sanitized_sig . '_' . $salt );
		$cached        = get_transient( $transient_key );

		if ( false !== $cached ) {
			self::$rendered_discovery_shortcodes[ $dedup_key ] = true;
			if ( '' !== $cached ) {
				wp_enqueue_style( 'mlpicks' );
			}
			return (string) $cached;
		}

		self::$is_rendering = true;

		// 5. Query candidate posts from mlpicks_views.
		global $wpdb;
		$table_views = $wpdb->prefix . 'mlpicks_views';

		// Verify table exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_views ) ) !== $table_views ) {
			self::$is_rendering = false;
			return '';
		}

		if ( 'all' === $period ) {
			// All-time: sum all historical days including 1970-01-01 archive row.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT post_id, SUM(views) AS total_views
					FROM %i
					GROUP BY post_id
					ORDER BY total_views DESC
					LIMIT 50',
					$table_views
				),
				ARRAY_A
			);
		} else {
			$days   = (int) $period;
			$cutoff = gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );

			// Specific period (e.g. 2 for trending, 7, 30): exclude archive row (1970-01-01).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT post_id, SUM(views) AS total_views
					FROM %i
					WHERE day >= %s AND day != %s
					GROUP BY post_id
					ORDER BY total_views DESC
					LIMIT 50',
					$table_views,
					$cutoff,
					'1970-01-01'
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
		$settings          = mlpicks_get_settings();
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

			if ( ! mlpicks_is_suggestable_post( $cand_id ) ) {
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
		wp_enqueue_style( 'mlpicks' );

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
		$heading_id = 'mlpicks-most-read-heading-' . ( $current_post_id > 0 ? $current_post_id : 'global' ) . '-' . substr( md5( $sanitized_sig ), 0, 6 );

		$settings = mlpicks_get_settings();
		$layout   = self::resolve_layout( (string) ( $args['layout'] ?? '' ), $settings );

		$show_date = false;
		if ( isset( $args['show_date'] ) && '' !== $args['show_date'] ) {
			$show_date = in_array( strtolower( trim( (string) $args['show_date'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_date = ! empty( $settings['show_date'] );
		}

		$show_category = false;
		if ( isset( $args['show_category'] ) && '' !== $args['show_category'] ) {
			$show_category = in_array( strtolower( trim( (string) $args['show_category'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_category = ! empty( $settings['show_category'] );
		}

		$show_reading_time = false;
		if ( isset( $args['show_reading_time'] ) && '' !== $args['show_reading_time'] ) {
			$show_reading_time = in_array( strtolower( trim( (string) $args['show_reading_time'] ) ), array( 'yes', 'true', '1' ), true );
		} else {
			$show_reading_time = ! empty( $settings['show_reading_time'] );
		}

		$layout_class = 'list' === $layout ? ' mlpicks-layout-list' : ' mlpicks-layout-grid';
		$output       = '<section class="mlpicks-related-container mlpicks-discovery-container' . esc_attr( $layout_class ) . '" data-discovery-type="most_read" aria-label="' . esc_attr( $heading ) . '">';
		$output      .= '<h3 id="' . esc_attr( $heading_id ) . '" class="mlpicks-heading">' . esc_html( $heading ) . '</h3>';
		$output      .= self::render_cards_grid(
			$qualifying_ids,
			array(
				'heading_id'   => $heading_id,
				'layout'       => $layout,
				'card_options' => array(
					'extra_card_class'  => 'mlpicks-card-most-read',
					'track_related'     => false,
					'show_date'         => $show_date,
					'show_category'     => $show_category,
					'show_reading_time' => $show_reading_time,
				),
			)
		);
		$output      .= '</section>';

		self::$is_rendering                                = false;
		self::$rendered_discovery_shortcodes[ $dedup_key ] = true;

		set_transient( $transient_key, $output, 600 );

		return $output;
	}

	/**
	 * Normalize layout attribute (`horizontal`/`list` -> `list`, `vertical`/`grid` -> `grid`),
	 * falling back to the global Display & Placement setting only when no explicit attribute is given.
	 *
	 * @param string               $raw_layout Raw shortcode or block layout attribute.
	 * @param array<string, mixed> $settings   Plugin settings array.
	 * @return string Normalized layout ('grid' or 'list').
	 */
	private static function resolve_layout( string $raw_layout, array $settings ): string {
		$map = array(
			'list'       => 'list',
			'horizontal' => 'list',
			'row'        => 'list',
			'news'       => 'list',
			'grid'       => 'grid',
			'vertical'   => 'grid',
			'card'       => 'grid',
			'cards'      => 'grid',
		);

		$clean = sanitize_key( $raw_layout );
		if ( '' !== $clean && isset( $map[ $clean ] ) ) {
			return $map[ $clean ];
		}

		$default = sanitize_key( (string) ( $settings['display_layout'] ?? 'grid' ) );
		return $map[ $default ] ?? 'grid';
	}

	/**
	 * Normalize shortcode attributes, recovering keys/values from curly or entity-encoded quotes
	 * and supporting common aliases like `title` for `heading`.
	 *
	 * @param array<string|int, mixed>|string $atts Raw shortcode attributes.
	 * @return array<string, mixed> Normalized associative attributes.
	 */
	private static function normalize_shortcode_atts( $atts ): array {
		if ( ! is_array( $atts ) || empty( $atts ) ) {
			return array();
		}

		$normalized   = array();
		$numeric_bits = array();

		foreach ( $atts as $key => $value ) {
			if ( is_int( $key ) ) {
				$numeric_bits[] = (string) $value;
			} else {
				$clean_val = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$clean_val = trim( $clean_val, " \t\n\r\0\x0B\"'\u{201C}\u{201D}\u{2018}\u{2019}" );
				$normalized[ strtolower( trim( (string) $key ) ) ] = $clean_val;
			}
		}

		if ( ! empty( $numeric_bits ) ) {
			$joined = html_entity_decode( implode( ' ', $numeric_bits ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$joined = str_replace( array( "\u{201C}", "\u{201D}", "\u{2033}" ), '"', $joined );
			$joined = str_replace( array( "\u{2018}", "\u{2019}", "\u{2032}" ), "'", $joined );
			if ( preg_match_all( '/([a-zA-Z0-9_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s]+))/', $joined, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $m ) {
					$k = strtolower( $m[1] );
					$v = $m[2] !== '' ? $m[2] : ( isset( $m[3] ) && $m[3] !== '' ? $m[3] : ( $m[4] ?? '' ) );
					if ( ! isset( $normalized[ $k ] ) || '' === $normalized[ $k ] ) {
						$normalized[ $k ] = trim( $v );
					}
				}
			}
		}

		if ( empty( $normalized['heading'] ) && ! empty( $normalized['title'] ) ) {
			$normalized['heading'] = $normalized['title'];
		}

		return $normalized;
	}

	/**
	 * Shortcode [mlpicks] to render the Read Next box.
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
		if ( '1' === (string) get_post_meta( $post_id, '_mlpicks_hide', true ) ) {
			return '';
		}

		// Strictly one box per post per page.
		if ( self::is_rendered( $post_id ) ) {
			return '';
		}

		$sanitized_atts = shortcode_atts(
			array(
				'count'     => '',
				'heading'   => '',
				'fallback'  => '',
				'layout'    => '',
				'show_date' => '',
				'show_category' => '',
				'show_reading_time' => '',
			),
			self::normalize_shortcode_atts( $atts ),
			'mlpicks'
		);

		$html = self::get_related_html( $post_id, $sanitized_atts );
		if ( '' !== $html && ! doing_action( 'wp_head' ) ) {
			self::mark_rendered( $post_id );
		}
		return $html;
	}

	/**
	 * Shortcode [dearcontentica_related_articles] alias of [mlpicks].
	 *
	 * Attributes:
	 * - count: int (1-12).
	 * - heading: string.
	 * - fallback: string ("hide" or "latest").
	 * - layout: string ("grid" or "list").
	 * - show_date: string ("yes" or "no").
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
		if ( '1' === (string) get_post_meta( $post_id, '_mlpicks_hide', true ) ) {
			return '';
		}

		// Strictly one box per post per page (shares same registry with [mlpicks]).
		if ( self::is_rendered( $post_id ) ) {
			return '';
		}

		$sanitized_atts = shortcode_atts(
			array(
				'count'     => '',
				'heading'   => '',
				'fallback'  => '',
				'layout'    => '',
				'show_date' => '',
				'show_category' => '',
				'show_reading_time' => '',
			),
			self::normalize_shortcode_atts( $atts ),
			'mlpicks_related_articles'
		);

		$html = self::get_related_html( $post_id, $sanitized_atts );
		if ( '' !== $html && ! doing_action( 'wp_head' ) ) {
			self::mark_rendered( $post_id );
		}
		return $html;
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

		$settings = mlpicks_get_settings();
		if ( empty( $settings['auto_placement'] ) && empty( $settings['enable_inline'] ) ) {
			return $content;
		}

		// Only singular views of enabled post types.
		if ( ! is_singular( mlpicks_get_enabled_post_types() ) ) {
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
		if ( '1' === (string) get_post_meta( $post_id, '_mlpicks_hide', true ) ) {
			return $content;
		}

		$raw_content = (string) get_post_field( 'post_content', $post_id );

		// Detect a manual footer independently of the inline callout.
		$has_explicit_related = (
			self::is_rendered( $post_id )
			|| has_shortcode( $raw_content, 'mlpicks' )
			|| has_shortcode( $raw_content, 'mlpicks_related_articles' )
			|| has_shortcode( $raw_content, 'dearcontentica' )
			|| has_shortcode( $raw_content, 'dearcontentica_related_articles' )
		);

		// Keep an explicitly placed inline callout at the editor's chosen position.
		$has_explicit_inline = (
			has_shortcode( $raw_content, 'mlpicks_inline' )
			|| has_shortcode( $raw_content, 'dearcontentica_inline' )
			|| ! empty( self::$rendered_inline_posts[ $post_id ] )
		);

		if ( ! empty( $settings['enable_inline'] ) && ! $has_explicit_inline ) {
			$target_p = max( 1, min( 20, (int) ( $settings['inline_paragraph'] ?? 3 ) ) );
			$offset   = self::get_inline_insertion_offset( $content, $target_p );
			if ( null !== $offset ) {
				$inline_box = self::get_inline_related_html( $post_id, array( 'heading' => $settings['inline_heading'] ?? '' ) );
				if ( '' !== $inline_box ) {
					$content = substr_replace( $content, "\n" . $inline_box . "\n", $offset, 0 );
				}
			}
		}

		if ( ! empty( $settings['auto_placement'] ) && ! $has_explicit_related ) {
			$html = self::get_related_html( $post_id );
			if ( '' !== $html ) {
				self::mark_rendered( $post_id );
				$content .= $html;
			}
		}
		return $content;
	}

	/**
	 * Find the end of a top-level paragraph with another top-level paragraph after it.
	 */
	private static function get_inline_insertion_offset( string $content, int $target ): ?int {
		$open_tags = array();
		$void_tags = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );
		$text_tags = array( 'script', 'style', 'textarea', 'title' );
		$offset    = 0;
		$count     = 0;
		$insertion = null;

		foreach ( wp_html_split( $content ) as $token ) {
			$offset += strlen( $token );
			if ( ! preg_match( '/^<(\/?)([a-z][a-z0-9:-]*)(?=[\s\/>])/i', $token, $tag ) ) {
				continue;
			}
			$name = strtolower( $tag[2] );
			$parent = end( $open_tags );
			if ( in_array( $parent, $text_tags, true ) && ( '/' !== $tag[1] || $parent !== $name ) ) {
				continue;
			}
			if ( '/' === $tag[1] ) {
				if ( $parent !== $name ) {
					continue;
				}
				array_pop( $open_tags );
				if ( 'p' === $name && empty( $open_tags ) ) {
					++$count;
					if ( $count > $target ) {
						return $insertion;
					}
					if ( $count === $target ) {
						$insertion = $offset;
					}
				}
			} elseif ( ! in_array( $name, $void_tags, true ) && '/>' !== substr( $token, -2 ) ) {
				$open_tags[] = $name;
			}
		}
		return null;
	}

	/**
	 * Retrieve qualifying most-read post IDs for a given time window.
	 *
	 * @param int   $period       Window in days (7, 30, 90, 0 for all-time).
	 * @param int   $limit        Maximum post IDs to return.
	 * @param int[] $category_ids Optional category filter IDs.
	 * @param int[] $exclude_ids  Optional post IDs to exclude.
	 * @return int[] Array of qualifying post IDs.
	 */
	public static function get_most_read_post_ids( int $period = 30, int $limit = 4, array $category_ids = array(), array $exclude_ids = array() ): array {
		global $wpdb;
		$table_views = $wpdb->prefix . 'mlpicks_views';
		$limit       = max( 1, min( 50, $limit ) );

		// Align supported periods: 7, 30, 90, 0 (all-time).
		if ( ! in_array( $period, array( 7, 30, 90, 0 ), true ) ) {
			if ( $period > 0 && $period <= 7 ) {
				$period = 7;
			} elseif ( $period > 7 && $period <= 30 ) {
				$period = 30;
			} elseif ( $period > 30 && $period <= 90 ) {
				$period = 90;
			} else {
				$period = 0;
			}
		}

		$settings          = mlpicks_get_settings();
		$excluded_cats     = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();
		$excluded_post_ids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
		$all_excluded_pids = array_values( array_unique( array_merge( $excluded_post_ids, $exclude_ids ) ) );

		$where_clauses = array(
			"p.post_status = 'publish'",
			"p.post_password = ''",
			"TRIM(REPLACE(p.post_title, '\xc2\xa0', '')) != ''",
		);
		$join_clauses  = array(
			"INNER JOIN {$wpdb->posts} p ON p.ID = v.post_id",
		);
		$query_params  = array();

		if ( 0 !== $period ) {
			$cutoff          = gmdate( 'Y-m-d', strtotime( "-{$period} days" ) );
			$where_clauses[] = 'v.day >= %s';
			$query_params[]  = $cutoff;
		}

		if ( ! empty( $all_excluded_pids ) ) {
			$ex_placeholders = implode( ',', array_fill( 0, count( $all_excluded_pids ), '%d' ) );
			$where_clauses[] = "v.post_id NOT IN ({$ex_placeholders})";
			$query_params    = array_merge( $query_params, $all_excluded_pids );
		}

		if ( ! empty( $category_ids ) ) {
			$cat_placeholders = implode( ',', array_fill( 0, count( $category_ids ), '%d' ) );
			$join_clauses[]   = "INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = v.post_id";
			$join_clauses[]   = "INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'category'";
			$where_clauses[]  = "tt.term_id IN ({$cat_placeholders})";
			$query_params     = array_merge( $query_params, $category_ids );
		}

		$where_sql = implode( ' AND ', $where_clauses );
		$join_sql  = implode( ' ', $join_clauses );
		$fetch_qty = max( $limit * 2, 20 );

		$query_params[] = $fetch_qty;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT v.post_id, SUM(v.views) AS total_views
			FROM {$table_views} v
			{$join_sql}
			WHERE {$where_sql}
			GROUP BY v.post_id
			ORDER BY total_views DESC, v.post_id DESC
			LIMIT %d",
			...$query_params
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		if ( empty( $rows ) ) {
			return array();
		}

		$qualifying_ids = array();
		foreach ( $rows as $row ) {
			$cand_id = (int) $row['post_id'];
			if ( ! mlpicks_is_suggestable_post( $cand_id ) ) {
				continue;
			}
			if ( ! empty( $excluded_cats ) && self::is_post_in_excluded_categories( $cand_id, $excluded_cats ) ) {
				continue;
			}

			$qualifying_ids[] = $cand_id;
			if ( count( $qualifying_ids ) >= $limit ) {
				break;
			}
		}

		return $qualifying_ids;
	}

	/**
	 * Shortcode callback for [mlpicks_recommendations].
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return string Rendered HTML markup.
	 */
	public static function recommendations_shortcode( $atts = array() ): string {
		return self::render_recommendations( self::normalize_shortcode_atts( $atts ) );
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
			'heading'         => __( 'Recommended for you', 'mlpicks' ),
			'exclude_current' => 'yes',
			'layout'          => '',
		);

		$parsed = shortcode_atts( $defaults, $args, 'mlpicks_recommendations' );

		$settings = mlpicks_get_settings();
		$layout   = self::resolve_layout( (string) ( $parsed['layout'] ?? '' ), $settings );
		$layout_class = 'list' === $layout ? ' mlpicks-layout-list' : ' mlpicks-layout-grid';

		$count           = max( 1, min( 12, absint( $parsed['count'] ) ) );
		$heading         = sanitize_text_field( $parsed['heading'] );
		$raw_exclude     = strtolower( trim( (string) $parsed['exclude_current'] ) );
		$exclude_current = in_array( $raw_exclude, array( 'yes', 'true', '1' ), true );
		$exclude_id      = ( $exclude_current && $current_post_id > 0 ) ? $current_post_id : 0;

		$sanitized_sig = (string) wp_json_encode( array( $count, $heading, $exclude_id ) );
		$sanitized_sig = (string) wp_json_encode( array( $count, $heading, $exclude_id, $layout ) );
		$dedup_key     = 'recommendations_' . $current_post_id . '_' . md5( $sanitized_sig );
		if ( isset( self::$rendered_discovery_shortcodes[ $dedup_key ] ) ) {
			return '';
		}
		self::$rendered_discovery_shortcodes[ $dedup_key ] = true;

		wp_enqueue_style( 'mlpicks' );
		wp_enqueue_script( 'mlpicks-recommendations' );

		$endpoint   = rest_url( 'mlpicks/v1/recommendations' );
		$heading_id = 'mlpicks-rec-heading-' . ( $current_post_id > 0 ? $current_post_id : 'global' ) . '-' . substr( md5( $sanitized_sig ), 0, 6 );

		$list_class  = 'list' === $layout ? 'mlpicks-list mlpicks-recommendations-list mlpicks-recommendations-items' : 'mlpicks-grid mlpicks-recommendations-grid mlpicks-recommendations-items';
		$output      = '<section class="mlpicks-related-container mlpicks-discovery-container mlpicks-recommendations-container' . esc_attr( $layout_class ) . '" data-discovery-type="personalized" data-endpoint="' . esc_url( $endpoint ) . '" data-count="' . (int) $count . '" data-exclude="' . (int) $exclude_id . '" aria-label="' . esc_attr( $heading ) . '">';
		$output     .= '<h3 id="' . esc_attr( $heading_id ) . '" class="mlpicks-heading">' . esc_html( $heading ) . '</h3>';
		$output     .= '<ul class="' . esc_attr( $list_class ) . '" aria-labelledby="' . esc_attr( $heading_id ) . '">';

		// Zero-CLS skeleton placeholder cards with identical dimensions and styles.
		for ( $i = 0; $i < $count; $i++ ) {
			$output .= '<li class="mlpicks-card mlpicks-card-placeholder" aria-hidden="true">';
			$output .= '<div class="mlpicks-card-link">';
			$output .= '<span class="mlpicks-thumb-wrap mlpicks-skeleton-thumb"></span>';
			$output .= '<span class="mlpicks-card-title mlpicks-skeleton-title"></span>';
			$output .= '</div>';
			$output .= '</li>';
		}

		$output .= '</ul>';
		$output .= '</section>';

		return $output;
	}

	/**
	 * Shortcode callback for [dearcontentica_comparison].
	 *
	 * Attributes:
	 * - count: int (1-6, default 2).
	 * - heading: string (default: "Related Comparison").
	 * - compare_to: string (optional comma-separated post IDs).
	 * - meta_key: string (optional custom field name, e.g. "price", "_price").
	 * - show_date: string ("yes" or "no", default: "no").
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string Rendered HTML markup or empty string.
	 */
	public static function comparison_shortcode( $atts = array() ): string {
		$parsed_atts = is_array( $atts ) ? $atts : array();
		return self::render_comparison( $parsed_atts );
	}

	/**
	 * Render comparison cards comparing the current post with matched competitors.
	 *
	 * @param array<string, mixed> $atts Display attributes.
	 * @return string Rendered HTML markup or empty string.
	 */
	public static function render_comparison( array $atts = array() ): string {
		if ( self::$is_rendering ) {
			return '';
		}

		$current_post_id = get_the_ID();
		if ( ! $current_post_id && is_singular() ) {
			$current_post_id = get_queried_object_id();
		}
		$current_post_id = (int) $current_post_id;
		if ( $current_post_id <= 0 ) {
			return '';
		}

		$current_post = get_post( $current_post_id );
		if ( ! $current_post || 'publish' !== $current_post->post_status || ! empty( $current_post->post_password ) ) {
			return '';
		}

		$defaults = array(
			'count'      => 2,
			'heading'    => __( 'Related Comparison', 'mlpicks' ),
			'compare_to' => '',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Shortcode attribute definition, not a database query.
			'meta_key'   => '',
			'show_date'  => 'no',
			'layout'     => 'side-by-side',
		);

		$parsed = shortcode_atts( $defaults, $atts, 'mlpicks_comparison' );

		$count        = max( 1, min( 6, absint( $parsed['count'] ) ) );
		$heading      = sanitize_text_field( $parsed['heading'] );
		$raw_meta_key = sanitize_key( trim( (string) $parsed['meta_key'] ) );
		$meta_key     = ( '' !== $raw_meta_key && function_exists( 'mlpicks_is_allowed_comparison_meta_key' ) && mlpicks_is_allowed_comparison_meta_key( $raw_meta_key ) )
			? $raw_meta_key
			: '';
		$show_date    = in_array( strtolower( trim( (string) $parsed['show_date'] ) ), array( 'yes', 'true', '1' ), true );
		$layout       = ( ! empty( $parsed['layout'] ) && 'stacked' === sanitize_key( (string) $parsed['layout'] ) ) ? 'stacked' : 'side-by-side';

		$settings      = mlpicks_get_settings();
		$excluded_pids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
		$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();

		$competitor_ids = array();

		// 1. If explicit post IDs are supplied in compare_to="...".
		if ( ! empty( $parsed['compare_to'] ) ) {
			$raw_ids = explode( ',', (string) $parsed['compare_to'] );
			foreach ( $raw_ids as $cid ) {
				$cid = absint( trim( $cid ) );
				if ( $cid > 0 && $cid !== $current_post_id && ! in_array( $cid, $competitor_ids, true ) ) {
					if ( mlpicks_is_suggestable_post( $cid ) && ! in_array( $cid, $excluded_pids, true ) && ! self::is_post_in_excluded_categories( $cid, $excluded_cats ) ) {
						$competitor_ids[] = $cid;
						if ( count( $competitor_ids ) >= $count ) {
							break;
						}
					}
				}
			}
		}

		// 2. Otherwise find top related competitors using hand-picked + precomputed matches.
		if ( count( $competitor_ids ) < $count ) {
			// Hand-picked first.
			$hand_picked = get_post_meta( $current_post_id, '_mlpicks_hand_picked', true );
			if ( is_array( $hand_picked ) && ! empty( $hand_picked ) ) {
				foreach ( $hand_picked as $h_id ) {
					$h_id = (int) $h_id;
					if ( $h_id > 0 && $h_id !== $current_post_id && ! in_array( $h_id, $competitor_ids, true ) && ! in_array( $h_id, $excluded_pids, true ) ) {
						if ( mlpicks_is_suggestable_post( $h_id ) && ! self::is_post_in_excluded_categories( $h_id, $excluded_cats ) ) {
							$competitor_ids[] = $h_id;
							if ( count( $competitor_ids ) >= $count ) {
								break;
							}
						}
					}
				}
			}

			// 2. Automated ML determination of top comparable competitors.
			if ( count( $competitor_ids ) < $count && class_exists( 'MLPicks_ML' ) && method_exists( 'MLPicks_ML', 'get_comparison_candidates' ) ) {
				$needed      = $count - count( $competitor_ids );
				$exclude_all = array_unique( array_merge( array( $current_post_id ), $competitor_ids, $excluded_pids ) );
				$ml_comps    = MLPicks_ML::get_comparison_candidates(
					$current_post_id,
					$needed,
					array(
						'exclude_ids'   => $exclude_all,
						'excluded_cats' => $excluded_cats,
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Shortcode attribute for comparison.
						'meta_key'      => $meta_key,
					)
				);
				if ( ! empty( $ml_comps ) ) {
					foreach ( $ml_comps as $cand_id ) {
						$cand_id = (int) $cand_id;
						if ( ! in_array( $cand_id, $competitor_ids, true ) && mlpicks_is_suggestable_post( $cand_id ) && ! self::is_post_in_excluded_categories( $cand_id, $excluded_cats ) ) {
							$competitor_ids[] = $cand_id;
							if ( count( $competitor_ids ) >= $count ) {
								break;
							}
						}
					}
				}
			}

			// Precomputed matches from DB (fallback only if NO competitor found at all).
			if ( empty( $competitor_ids ) ) {
				global $wpdb;
				$table        = $wpdb->prefix . 'mlpicks_related';
				$exclude_all  = array_unique( array_merge( array( $current_post_id ), $competitor_ids, $excluded_pids ) );
				$placeholders = implode( ',', array_fill( 0, count( $exclude_all ), '%d' ) );
				$needed       = $count - count( $competitor_ids );
				$fetch_limit  = max( $needed * 3, 6 );

				$params = array_merge( array( $current_post_id ), $exclude_all, array( $fetch_limit ) );
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders constructed dynamically.
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic parameter array unpacked.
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

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query prepared above.
				$auto_candidates = $wpdb->get_col( $sql );
				if ( ! empty( $auto_candidates ) ) {
					foreach ( $auto_candidates as $cand_id ) {
						$cand_id = (int) $cand_id;
						if ( ! in_array( $cand_id, $competitor_ids, true ) && mlpicks_is_suggestable_post( $cand_id ) && ! self::is_post_in_excluded_categories( $cand_id, $excluded_cats ) ) {
							$competitor_ids[] = $cand_id;
							if ( count( $competitor_ids ) >= $count ) {
								break;
							}
						}
					}
				}
			}

			// 3. Fallback top-up: find relevant posts sharing category with current post (only if NO competitor found at all).
			if ( empty( $competitor_ids ) ) {
				$needed      = $count - count( $competitor_ids );
				$exclude_all = array_unique( array_merge( array( $current_post_id ), $competitor_ids, $excluded_pids ) );
				$source_cats = wp_get_post_categories( $current_post_id );
				$fallback_q  = array(
					'post_type'      => mlpicks_get_enabled_post_types(),
					'post_status'    => 'publish',
					'posts_per_page' => $needed * 2,
					// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes current post and already-chosen competitors.
					'post__not_in'   => $exclude_all,
					'orderby'        => 'date',
					'order'          => 'DESC',
				);
				if ( ! empty( $source_cats ) ) {
					$fallback_q['category__in'] = $source_cats;
				}
				if ( ! empty( $excluded_cats ) ) {
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Fallback tax query for excluded categories.
					$fallback_q['tax_query'] = array(
						array(
							'taxonomy' => 'category',
							'field'    => 'term_id',
							'terms'    => $excluded_cats,
							'operator' => 'NOT IN',
						),
					);
				}
				$fb_posts = get_posts( $fallback_q );
				foreach ( $fb_posts as $fb_post ) {
					$fb_id = (int) $fb_post->ID;
					if ( ! in_array( $fb_id, $competitor_ids, true ) && mlpicks_is_suggestable_post( $fb_id ) ) {
						$competitor_ids[] = $fb_id;
						if ( count( $competitor_ids ) >= $count ) {
							break;
						}
					}
				}
			}
		}

		if ( empty( $competitor_ids ) ) {
			return '';
		}

		// Enqueue display assets.
		wp_enqueue_style( 'mlpicks' );
		wp_enqueue_script( 'mlpicks' );

		// Prime caches.
		$all_ids = array_merge( array( $current_post_id ), $competitor_ids );
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $all_ids, false, true );
		}
		if ( function_exists( 'update_post_thumbnail_cache' ) ) {
			$dummy_query                    = new stdClass();
			$dummy_query->posts             = $all_ids;
			$dummy_query->thumbnails_cached = false;
			update_post_thumbnail_cache( $dummy_query );
		}

		$endpoint        = rest_url( 'mlpicks/v1/click' );
		$impression_attr = '';
		$ignore_editors  = ! isset( $settings['ignore_editor_views'] ) || ! empty( $settings['ignore_editor_views'] );
		$is_editor       = $ignore_editors && current_user_can( 'edit_posts' );

		if ( ! empty( $settings['track_impressions'] ) && ! $is_editor ) {
			$impression_attr = ' data-impression-endpoint="' . esc_url( rest_url( 'mlpicks/v1/impression' ) ) . '"';
		}

		$heading_id = 'mlpicks-comp-heading-' . $current_post_id . '-' . substr( md5( (string) wp_json_encode( $competitor_ids ) ), 0, 6 );

		$layout_class = 'stacked' === $layout ? ' mlpicks-comparison-stacked' : ' mlpicks-comparison-side-by-side';
		$output       = '<section class="mlpicks-related-container mlpicks-comparison-container' . esc_attr( $layout_class ) . '" data-post-id="' . esc_attr( $current_post_id ) . '" data-endpoint="' . esc_url( $endpoint ) . '"' . $impression_attr . ' aria-label="' . esc_attr( $heading ) . '">';
		$output      .= '<h3 id="' . esc_attr( $heading_id ) . '" class="mlpicks-heading">' . esc_html( $heading ) . '</h3>';
		$output      .= '<div class="mlpicks-comparison-cards">';

		foreach ( $competitor_ids as $comp_id ) {
			$output .= '<div class="mlpicks-comparison-card">';

			// Current item (Left).
			$output .= self::render_comparison_side( $current_post_id, false, $meta_key, $show_date );

			// VS Divider (Center).
			$output .= '<div class="mlpicks-comparison-vs" aria-hidden="true"><span>' . esc_html__( 'vs', 'mlpicks' ) . '</span></div>';

			// Competitor item (Right, with click tracking data attribute).
			$output .= self::render_comparison_side( $comp_id, true, $meta_key, $show_date );

			$output .= '</div>';
		}

		$output .= '</div>';
		$output .= '</section>';

		return $output;
	}

	/**
	 * Render one side of a comparison card.
	 *
	 * @param int    $post_id       Post ID.
	 * @param bool   $track_related Whether to attach data-related-id.
	 * @param string $meta_key      Optional custom field key for meta (e.g. price).
	 * @param bool   $show_date     Whether to show publishing date if no meta key.
	 * @return string Escaped HTML markup.
	 */
	public static function render_comparison_side( int $post_id, bool $track_related = false, string $meta_key = '', bool $show_date = false ): string {
		$title     = get_the_title( $post_id );
		$permalink = get_permalink( $post_id );

		$track_attr = $track_related ? ' data-related-id="' . esc_attr( $post_id ) . '"' : '';

		$output = '<a href="' . esc_url( $permalink ) . '" class="mlpicks-card-link mlpicks-comparison-side"' . $track_attr . '>';

		// Thumbnail.
		$thumb = self::get_post_card_thumbnail( $post_id, 'mlpicks-comparison-thumb', 'medium' );
		if ( '' !== $thumb ) {
			$output .= '<span class="mlpicks-comparison-thumb-wrap">' . $thumb . '</span>';
		} else {
			$output .= '<span class="mlpicks-comparison-thumb-wrap mlpicks-comparison-placeholder-wrap"><span class="mlpicks-comparison-placeholder-icon" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg></span></span>';
		}

		// Title.
		$output .= '<span class="mlpicks-comparison-title">' . esc_html( $title ) . '</span>';

		// Meta line (price / custom field / date).
		$meta_val = '';
		if ( '' !== $meta_key && function_exists( 'mlpicks_is_allowed_comparison_meta_key' ) && mlpicks_is_allowed_comparison_meta_key( $meta_key ) ) {
			$raw_meta = get_post_meta( $post_id, $meta_key, true );
			if ( '' !== $raw_meta && is_scalar( $raw_meta ) ) {
				$meta_val = (string) $raw_meta;
			}
		}

		// If no specific meta key was found or provided, check common price keys or show date.
		if ( '' === $meta_val && '' === $meta_key ) {
			$woo_price = get_post_meta( $post_id, '_price', true );
			if ( '' !== $woo_price && is_numeric( $woo_price ) && function_exists( 'wc_price' ) ) {
				$meta_val = wp_strip_all_tags( wc_price( $woo_price ) );
			} elseif ( '' !== $woo_price && is_scalar( $woo_price ) ) {
				$meta_val = (string) $woo_price;
			} elseif ( $show_date ) {
				$meta_val = get_the_date( '', $post_id );
			}
		}

		if ( '' !== $meta_val ) {
			$output .= '<span class="mlpicks-comparison-meta">' . esc_html( $meta_val ) . '</span>';
		}

		$output .= '</a>';
		return $output;
	}

	/**
	 * Retrieve mid-article inline recommendation box markup.
	 *
	 * @param int                  $post_id Source post ID.
	 * @param array<string, mixed> $args    Optional display arguments.
	 * @return string Inline recommendation HTML or empty string.
	 */
	public static function get_inline_related_html( int $post_id, array $args = array() ): string {
		$selection = self::get_inline_selection( $post_id );
		if ( empty( $selection ) ) {
			return '';
		}

		$target_id = $selection['id'];
		$settings  = mlpicks_get_settings();
		$heading   = ! empty( $args['heading'] ) ? sanitize_text_field( (string) $args['heading'] ) : ( $settings['inline_heading'] ?? __( 'Read next:', 'mlpicks' ) );

		return self::render_inline_card( $post_id, $target_id, $heading, $settings );
	}

	/**
	 * Return the source post's dismissed target IDs.
	 *
	 * @return int[]
	 */
	public static function get_dismissed_recommendations( int $post_id ): array {
		$ids = get_post_meta( $post_id, '_mlpicks_dismissed_recommendations', true );
		return is_array( $ids ) ? array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ) : array();
	}

	/**
	 * Return ordered footer target IDs mapped to their selection reasons.
	 *
	 * @return array<int, string>
	 */
	public static function get_related_selection( int $post_id, int $limit, string $fallback_mode ): array {
		if ( $post_id <= 0 || '1' === (string) get_post_meta( $post_id, '_mlpicks_hide', true ) ) {
			return array();
		}

		$settings = mlpicks_get_settings();
		$excluded_pids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
		$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();

		$excluded_pids = array_merge( $excluded_pids, self::get_dismissed_recommendations( $post_id ) );
		$real_ids = array();
		$selection = array();

		// 1. Hand-picked suggestions first.
		$hand_picked = get_post_meta( $post_id, '_mlpicks_hand_picked', true );
		if ( is_array( $hand_picked ) && ! empty( $hand_picked ) ) {
			foreach ( $hand_picked as $h_id ) {
				$h_id = (int) $h_id;
				if ( $h_id <= 0 || $h_id === $post_id || in_array( $h_id, $real_ids, true ) || in_array( $h_id, $excluded_pids, true ) ) {
					continue;
				}

				$h_post = get_post( $h_id );
				if ( ! $h_post || ! mlpicks_is_suggestable_post( $h_post ) ) {
					continue;
				}

				if ( self::is_post_in_excluded_categories( $h_id, $excluded_cats ) ) {
					continue;
				}

				$real_ids[] = $h_id;
				$selection[ $h_id ] = 'hand_picked';
				if ( count( $real_ids ) >= $limit ) {
					break;
				}
			}
		}

		// 2. Fill remaining slots with automatic precomputed matches (only if source post has valid title/content).
		if ( count( $real_ids ) < $limit && ( ! function_exists( 'mlpicks_is_suggestable_post' ) || mlpicks_is_suggestable_post( $post_id ) ) ) {
			global $wpdb;
			$table       = $wpdb->prefix . 'mlpicks_related';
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

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is prepared above.
			$auto_candidates = $wpdb->get_col( $sql );
			if ( ! empty( $auto_candidates ) ) {
				foreach ( $auto_candidates as $cand_id ) {
					$cand_id = (int) $cand_id;
					if ( in_array( $cand_id, $real_ids, true ) || in_array( $cand_id, $excluded_pids, true ) ) {
						continue;
					}

					if ( ! mlpicks_is_suggestable_post( $cand_id ) ) {
						continue;
					}

					if ( self::is_post_in_excluded_categories( $cand_id, $excluded_cats ) ) {
						continue;
					}

					$real_ids[] = $cand_id;
					$selection[ $cand_id ] = 'related';
					if ( count( $real_ids ) >= $limit ) {
						break;
					}
				}
			}
		}

		// 3. Fallback: if 'latest' fallback mode is enabled and no real matches were found, show newest published posts.
		$filler_ids = array();
		if ( 'latest' === $fallback_mode && empty( $real_ids ) ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$needed           = $limit;
				$fallback_exclude = array_unique( array_merge( array( $post_id ), $real_ids, $excluded_pids ) );

				$args = array(
					'post_type'              => $post->post_type,
					'post_status'            => 'publish',
					'posts_per_page'         => max( 12, $needed * 2 ),
					// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes current post and already-selected IDs.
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
						if ( in_array( $f_id, $excluded_pids, true ) || ! mlpicks_is_suggestable_post( $f_id ) ) {
							continue;
						}
						if ( ! in_array( $f_id, $real_ids, true ) && ! in_array( $f_id, $filler_ids, true ) ) {
							$filler_ids[] = $f_id;
							$selection[ $f_id ] = 'latest';
						}
						if ( count( $filler_ids ) >= $needed ) {
							break;
						}
					}
				}
			}
		}

		return $selection;
	}

	/**
	 * Return the article and selection reason used by the inline renderer.
	 *
	 * @return array{id: int, reason: string}|array{}
	 */
	public static function get_inline_selection( int $post_id ): array {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return array();
		}

		// Obey per-post hide setting.
		if ( '1' === (string) get_post_meta( $post_id, '_mlpicks_hide', true ) ) {
			return array();
		}

		// Verify source post is suggestable.
		if ( ! mlpicks_is_suggestable_post( $post_id ) ) {
			return array();
		}

		$settings      = mlpicks_get_settings();
		$excluded_pids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
		$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();

		$excluded_pids = array_merge( $excluded_pids, self::get_dismissed_recommendations( $post_id ) );

		// 1. Hand-picked suggestion takes highest priority.
		$hand_picked = get_post_meta( $post_id, '_mlpicks_hand_picked', true );
		if ( is_array( $hand_picked ) && ! empty( $hand_picked ) ) {
			foreach ( $hand_picked as $h_id ) {
				$h_id = (int) $h_id;
				if ( $h_id > 0 && $h_id !== $post_id && ! in_array( $h_id, $excluded_pids, true ) && mlpicks_is_suggestable_post( $h_id ) && ! self::is_post_in_excluded_categories( $h_id, $excluded_cats ) ) {
					return array( 'id' => $h_id, 'reason' => 'hand_picked' );
				}
			}
		}

		// 2. Persisted precomputed related matches from database (no synchronous TF-IDF matching on request).
		global $wpdb;
		$table_related = $wpdb->prefix . 'mlpicks_related';
		$exclude_all   = array_unique( array_merge( array( $post_id ), $excluded_pids ) );
		$placeholders  = implode( ',', array_fill( 0, count( $exclude_all ), '%d' ) );
		$params        = array_merge( array( $post_id ), $exclude_all, array( 10 ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = $wpdb->prepare(
			"SELECT r.related_post_id FROM {$table_related} r
			INNER JOIN {$wpdb->posts} p ON p.ID = r.related_post_id
			WHERE r.post_id = %d
			AND p.post_status = 'publish'
			AND p.post_password = ''
			AND r.related_post_id NOT IN ({$placeholders})
			ORDER BY r.score DESC LIMIT %d",
			...$params
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$cands = $wpdb->get_col( $sql );
		if ( ! empty( $cands ) ) {
			foreach ( $cands as $cand_id ) {
				$cid = (int) $cand_id;
				if ( $cid > 0 && $cid !== $post_id && mlpicks_is_suggestable_post( $cid ) && ! self::is_post_in_excluded_categories( $cid, $excluded_cats ) ) {
					return array( 'id' => $cid, 'reason' => 'related' );
				}
			}
		}

		// 3. Fallback: if 'latest' fallback mode is enabled, bounded query for latest published posts checking eligibility.
		$fallback_mode = $settings['fallback_mode'] ?? 'hide';
		if ( 'latest' === $fallback_mode ) {
			$exclude_all  = array_unique( array_merge( array( $post_id ), $excluded_pids ) );
			$latest_posts = get_posts(
				array(
					'post_type'      => get_post_type( $post_id ) ?: 'post',
					'post_status'    => 'publish',
					'posts_per_page' => 10,
					'post__not_in'   => $exclude_all,
					'has_password'   => false,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			if ( ! empty( $latest_posts ) ) {
				foreach ( $latest_posts as $l_id ) {
					$l_id = (int) $l_id;
					if ( $l_id > 0 && $l_id !== $post_id && mlpicks_is_suggestable_post( $l_id ) && ! self::is_post_in_excluded_categories( $l_id, $excluded_cats ) ) {
						return array( 'id' => $l_id, 'reason' => 'latest' );
					}
				}
			}
		}

		return array();
	}

	private static function render_inline_card( int $post_id, int $target_id, string $heading, array $settings ): string {
		wp_enqueue_style( 'mlpicks' );
		wp_enqueue_script( 'mlpicks' );

		self::$rendered_inline_posts[ $post_id ] = true;

		$endpoint        = rest_url( 'mlpicks/v1/click' );
		$impression_attr = '';
		$ignore_editors  = ! isset( $settings['ignore_editor_views'] ) || ! empty( $settings['ignore_editor_views'] );
		$is_editor       = $ignore_editors && current_user_can( 'edit_posts' );

		if ( ! empty( $settings['track_impressions'] ) && ! $is_editor ) {
			$impression_attr = ' data-impression-endpoint="' . esc_url( rest_url( 'mlpicks/v1/impression' ) ) . '"';
		}

		$title     = get_the_title( $target_id );
		$permalink = get_permalink( $target_id );
		$thumb     = self::get_post_card_thumbnail( $target_id, 'mlpicks-inline-thumb', 'thumbnail' );

		$thumb_html = '';
		if ( '' !== $thumb ) {
			$thumb_html = '<span class="mlpicks-inline-thumb-wrap">' . $thumb . '</span>';
		}

		$meta_parts = array();
		if ( ! empty( $settings['show_category'] ) ) {
			$categories = get_the_category( $target_id );
			if ( ! empty( $categories[0]->name ) ) {
				$meta_parts[] = esc_html( $categories[0]->name );
			}
		}
		if ( ! empty( $settings['show_reading_time'] ) ) {
			$raw_c      = get_post_field( 'post_content', $target_id );
			$clean_text = wp_strip_all_tags( strip_shortcodes( (string) $raw_c ) );
			$words      = str_word_count( $clean_text );
			$minutes    = max( 1, (int) ceil( $words / 200 ) );
			/* translators: %d: estimated reading time in minutes */
			$meta_parts[] = esc_html( sprintf( _n( '%d min read', '%d min read', $minutes, 'mlpicks' ), $minutes ) );
		}

		$output  = '<aside class="mlpicks-related-container mlpicks-inline-box" data-post-id="' . esc_attr( $post_id ) . '" data-endpoint="' . esc_url( $endpoint ) . '"' . $impression_attr . ' aria-label="' . esc_attr__( 'Related article', 'mlpicks' ) . '">';
		$output .= '<a href="' . esc_url( $permalink ) . '" class="mlpicks-card mlpicks-inline-link" data-related-id="' . esc_attr( $target_id ) . '">';
		$output .= $thumb_html;
		$output .= '<span class="mlpicks-inline-text">';
		$output .= '<span class="mlpicks-inline-badge">' . esc_html( $heading ) . '</span> ';
		$output .= '<span class="mlpicks-inline-title">' . esc_html( $title ) . '</span>';
		if ( ! empty( $meta_parts ) ) {
			$output .= '<span class="mlpicks-inline-meta">' . implode( ' &middot; ', $meta_parts ) . '</span>';
		}
		$output .= '</span>';
		$output .= '<span class="mlpicks-inline-arrow" aria-hidden="true">&rarr;</span>';
		$output .= '</a>';
		$output .= '</aside>';

		return $output;
	}

	/**
	 * Shortcode callback for [mlpicks_inline].
	 *
	 * Attributes:
	 * - heading: string (default from settings: "Read next:").
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return string Rendered HTML.
	 */
	public static function inline_shortcode( array $atts = array() ): string {
		$post_id = (int) get_the_ID();
		if ( $post_id <= 0 && is_singular() ) {
			$post_id = (int) get_queried_object_id();
		}
		if ( $post_id <= 0 ) {
			return '';
		}

		// Obey per-post hide setting.
		if ( '1' === (string) get_post_meta( $post_id, '_mlpicks_hide', true ) ) {
			return '';
		}

		// Strictly one inline box per post per page.
		if ( ! empty( self::$rendered_inline_posts[ $post_id ] ) ) {
			return '';
		}

		$sanitized = shortcode_atts(
			array(
				'heading' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'mlpicks_inline'
		);

		return self::get_inline_related_html( $post_id, $sanitized );
	}

	/**
	 * Register native Gutenberg block for MLPicks.
	 *
	 * @return void
	 */
	public static function register_gutenberg_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$js_file = dirname( __DIR__ ) . '/assets/js/mlpicks-block.js';
		$ver     = file_exists( $js_file ) ? (string) filemtime( $js_file ) : MLPICKS_VERSION;

		wp_register_script(
			'mlpicks-block-editor',
			plugins_url( 'assets/js/mlpicks-block.js', dirname( __DIR__ ) . '/mlpicks.php' ),
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n' ),
			$ver,
			true
		);

		register_block_type(
			'mlpicks/recommendations',
			array(
				'api_version'     => 2,
				'editor_script'   => 'mlpicks-block-editor',
				'style'           => 'mlpicks',
				'render_callback' => array( __CLASS__, 'render_block' ),
				'attributes'      => array(
					'type'              => array(
						'type'    => 'string',
						'default' => 'related',
					),
					'count'             => array(
						'type'    => 'number',
						'default' => 4,
					),
					'layout'            => array(
						'type'    => 'string',
						'default' => 'grid',
					),
					'heading'           => array(
						'type'    => 'string',
						'default' => '',
					),
					'show_date'         => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'show_category'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'show_reading_time' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Server-side render callback for the Gutenberg block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string Rendered HTML markup.
	 */
	public static function render_block( array $attributes ): string {
		$type = ! empty( $attributes['type'] ) ? sanitize_key( $attributes['type'] ) : 'related';
		$args = array(
			'count'             => ! empty( $attributes['count'] ) ? absint( $attributes['count'] ) : 4,
			'layout'            => ! empty( $attributes['layout'] ) ? sanitize_key( $attributes['layout'] ) : 'grid',
			'heading'           => ! empty( $attributes['heading'] ) ? sanitize_text_field( $attributes['heading'] ) : '',
			'show_date'         => ! empty( $attributes['show_date'] ) ? 'yes' : 'no',
			'show_category'     => ! empty( $attributes['show_category'] ) ? 'yes' : 'no',
			'show_reading_time' => ! empty( $attributes['show_reading_time'] ) ? 'yes' : 'no',
		);

		$post_id = (int) get_the_ID();
		if ( $post_id <= 0 && is_singular() ) {
			$post_id = (int) get_queried_object_id();
		}

		switch ( $type ) {
			case 'recent':
				return self::render_recent_articles( $args );
			case 'most_read':
				return self::render_most_read( $args );
			case 'recommendations':
				return self::render_recommendations( $args );
			case 'inline':
				return self::inline_shortcode( $args );
			case 'related':
			default:
				$html = self::get_related_html( $post_id, $args );
				if ( '' !== $html ) {
					self::mark_rendered( $post_id );
				}
				return $html;
		}
	}
}


MLPicks_Display::init();
