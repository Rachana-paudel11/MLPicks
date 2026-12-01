<?php
/**
 * Related content matcher class.
 *
 * @package MLPicks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class MLPicks_Matcher
 *
 * Computes related content for posts using shared taxonomy terms,
 * Unicode/CJK text similarity, and age freshness decay.
 */
class MLPicks_Matcher {

	/**
	 * Find related posts for a given post ID.
	 *
	 * @param int $post_id Source post ID.
	 * @param int $limit   Maximum number of related post IDs to return.
	 * @return array<int, float> Associative array of [ related_post_id => score ].
	 */
	public function get_related( int $post_id, int $limit = 10 ): array {
		if ( $post_id <= 0 || $limit <= 0 ) {
			return array();
		}

		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			return array();
		}

		if ( function_exists( 'mlpicks_is_suggestable_post' ) && ! mlpicks_is_suggestable_post( $post ) ) {
			return array();
		}

		$post_type = get_post_type( $post_id );
		if ( ! $post_type ) {
			return array();
		}

		/**
		 * Filter candidate post types to match against.
		 *
		 * @param array  $post_types Array of post types.
		 * @param int    $post_id    Source post ID.
		 */
		$candidate_post_types = apply_filters( 'mlpicks_matcher_candidate_post_types', array( $post_type ), $post_id );

		// 1. Collect candidate post IDs.
		$candidate_ids = $this->get_candidate_ids( $post_id, $candidate_post_types );
		if ( empty( $candidate_ids ) ) {
			return array();
		}

		// 2. Fetch lightweight post records (title, excerpt, first 1500 chars of content, date).
		$post_records = $this->fetch_lightweight_records( array_merge( array( $post_id ), $candidate_ids ) );
		if ( ! isset( $post_records[ $post_id ] ) ) {
			return array();
		}

		$source_record = $post_records[ $post_id ];

		// 3. Collect terms for source post and candidates.
		$default_cat   = (int) get_option( 'default_category', 0 );
		$ignored_terms = $default_cat > 0 ? array( $default_cat ) : array();

		/**
		 * Filter taxonomy terms to ignore when scoring taxonomy overlap.
		 *
		 * @param int[] $ignored_terms Array of term IDs to ignore.
		 * @param int   $post_id       Source post ID.
		 */
		$ignored_terms     = (array) apply_filters( 'mlpicks_matcher_ignored_terms', $ignored_terms, $post_id );
		$ignored_terms_set = array_flip( array_map( 'intval', $ignored_terms ) );

		$taxonomies   = get_object_taxonomies( $post_type, 'names' );
		$source_terms = wp_get_object_terms( $post_id, $taxonomies, array( 'fields' => 'all' ) );
		$source_terms = is_array( $source_terms ) ? $source_terms : array();

		$post_type_counts = wp_count_posts( $post_type );
		$total_published  = isset( $post_type_counts->publish ) ? (int) $post_type_counts->publish : 0;
		if ( $total_published < 1 ) {
			$total_published = 1;
		}

		$source_term_rarities = array();
		foreach ( $source_terms as $st ) {
			$tid = (int) $st->term_id;
			if ( isset( $ignored_terms_set[ $tid ] ) ) {
				continue;
			}
			$count = max( 1, (int) $st->count );
			// Rarity formula: max(0.0, ln( (N_total - count + 0.5) / (count + 0.5) )).
			$rarity                       = max( 0.0, log( ( (float) $total_published - (float) $count + 0.5 ) / ( (float) $count + 0.5 ) ) );
			$source_term_rarities[ $tid ] = $rarity;
		}

		$candidate_term_sets = $this->fetch_candidate_term_sets( $candidate_ids, $taxonomies );

		// 4. Tokenize texts with Unicode and CJK bigram support, then filter corpus stopwords.
		$candidate_tokens = array();
		foreach ( $candidate_ids as $cid ) {
			if ( isset( $post_records[ $cid ] ) ) {
				$candidate_tokens[ $cid ] = $this->tokenize_post( $post_records[ $cid ] );
			}
		}
		$source_tokens = $this->tokenize_post( $source_record );
		$all_tokenized   = $this->filter_corpus_stopwords( $candidate_tokens, $source_tokens );
		$source_filtered = $all_tokenized['__source__'] ?? $source_tokens;
		unset( $all_tokenized['__source__'] );
		$all_tokenized[ $post_id ] = $source_filtered;

		// 5. Document frequency (DF) across candidate pool plus source post.
		$corpus_size = count( $all_tokenized );
		$doc_freq    = array();
		foreach ( $all_tokenized as $tokens ) {
			$unique_tokens = array_unique( $tokens );
			foreach ( $unique_tokens as $token ) {
				$doc_freq[ $token ] = ( $doc_freq[ $token ] ?? 0 ) + 1;
			}
		}

		// Smoothed IDF: ln(1 + N / df).
		$idf = array();
		foreach ( $doc_freq as $token => $freq ) {
			$idf[ $token ] = log( 1.0 + ( (float) $corpus_size / (float) $freq ) );
		}

		// Precompute TF-IDF vectors and Euclidean magnitudes.
		$tfidf_vectors = array();
		$magnitudes    = array();
		foreach ( $all_tokenized as $doc_id => $tokens ) {
			if ( empty( $tokens ) ) {
				$tfidf_vectors[ $doc_id ] = array();
				$magnitudes[ $doc_id ]    = 0.0;
				continue;
			}

			$counts = array_count_values( $tokens );
			$vec    = array();
			$sum_sq = 0.0;
			foreach ( $counts as $token => $tf ) {
				// BM25 sublinear term frequency saturation: (2.2 * tf) / (tf + 1.2).
				$sat_tf        = (float) ( ( 2.2 * (float) $tf ) / ( (float) $tf + 1.2 ) );
				$w             = $sat_tf * ( $idf[ $token ] ?? 0.0 );
				$vec[ $token ] = $w;
				$sum_sq       += $w * $w;
			}
			$tfidf_vectors[ $doc_id ] = $vec;
			$magnitudes[ $doc_id ]    = sqrt( $sum_sq );
		}

		$source_vec = $tfidf_vectors[ $post_id ] ?? array();
		$source_mag = $magnitudes[ $post_id ] ?? 0.0;

		// 6. Calculate weighted scores.
		/**
		 * Filter weights and thresholds for scoring components.
		 */
		$text_weight      = (float) apply_filters( 'mlpicks_matcher_text_weight', 2.0, $post_id );
		$freshness_weight = (float) apply_filters( 'mlpicks_matcher_freshness_weight', 0.15, $post_id );
		$freshness_weight = min( 0.15, max( 0.0, $freshness_weight ) );

		/**
		 * Filter the maximum score contribution from shared taxonomy terms.
		 *
		 * @param float $taxonomy_cap Maximum taxonomy score contribution. Default 2.0.
		 * @param int   $post_id      Source post ID.
		 */
		$taxonomy_cap = (float) apply_filters( 'mlpicks_matcher_taxonomy_cap', 2.0, $post_id );

		/**
		 * Filter the minimum relevance threshold (taxonomy + text score before freshness).
		 *
		 * Candidates with relevance strictly below this threshold are dropped.
		 *
		 * @param float $min_relevance Minimum relevance score. Default 0.05.
		 * @param int   $post_id       Source post ID.
		 */
		$min_relevance = (float) apply_filters( 'mlpicks_matcher_min_relevance', 0.05, $post_id );

		/**
		 * Filter whether to allow suggestions with duplicate titles.
		 *
		 * @param bool $allow   Whether to allow duplicate titles. Default false.
		 * @param int  $post_id Source post ID.
		 */
		$allow_duplicate_titles = (bool) apply_filters( 'mlpicks_matcher_allow_duplicate_titles', false, $post_id );
		$source_norm_title      = trim( mb_strtolower( (string) ( $source_record->post_title ?? '' ), 'UTF-8' ) );

		$scores = array();

		foreach ( $candidate_ids as $cid ) {
			if ( ! isset( $post_records[ $cid ] ) ) {
				continue;
			}

			if ( ! mlpicks_is_suggestable_post( (int) $cid ) ) {
				continue;
			}

			// Skip candidate if normalized title equals source post title.
			$cand_title      = (string) ( $post_records[ $cid ]->post_title ?? '' );
			$cand_norm_title = trim( mb_strtolower( $cand_title, 'UTF-8' ) );
			if ( ! $allow_duplicate_titles && '' !== $source_norm_title && $cand_norm_title === $source_norm_title ) {
				continue;
			}

			// (A) Shared taxonomy terms weighted by rarity.
			$raw_tax_score = 0.0;
			if ( ! empty( $candidate_term_sets[ $cid ] ) && ! empty( $source_term_rarities ) ) {
				foreach ( $candidate_term_sets[ $cid ] as $tid => $dummy ) {
					if ( isset( $source_term_rarities[ $tid ] ) ) {
						$raw_tax_score += $source_term_rarities[ $tid ];
					}
				}
			}
			$term_score = min( $taxonomy_cap, $raw_tax_score );

			// (B) Text similarity: TF-IDF cosine.
			$cand_vec = $tfidf_vectors[ $cid ] ?? array();
			$cand_mag = $magnitudes[ $cid ] ?? 0.0;

			$text_sim = 0.0;
			if ( $source_mag > 0.0 && $cand_mag > 0.0 && ! empty( $source_vec ) && ! empty( $cand_vec ) ) {
				$dot_product = 0.0;
				foreach ( $source_vec as $token => $w ) {
					if ( isset( $cand_vec[ $token ] ) ) {
						$dot_product += $w * $cand_vec[ $token ];
					}
				}
				if ( $dot_product > 0.0 ) {
					$text_sim = (float) ( $dot_product / ( $source_mag * $cand_mag ) );
				}
			}
			$text_score = $text_sim * $text_weight;

			$relevance = $term_score + $text_score;

			// Drop candidates whose relevance is below minimum threshold.
			// When there is zero shared taxonomy overlap, require stronger text similarity (>= 0.08 cosine)
			// so unrelated posts sharing a few generic words are not marked as related.
			if ( $relevance < $min_relevance || ( $term_score <= 0.0 && $text_sim < 0.08 ) ) {
				continue;
			}

			// (C) Freshness bonus: tie-breaker only (max 0.15), applied only when relevance > 0.
			$cand_time       = strtotime( $post_records[ $cid ]->post_date_gmt );
			$age_seconds     = max( 0, time() - (int) $cand_time );
			$age_days        = $age_seconds / DAY_IN_SECONDS;
			$freshness_score = $freshness_weight / ( 1.0 + ( $age_days / 180.0 ) );

			// Total score.
			$total_score    = round( $relevance + $freshness_score, 4 );
			$scores[ $cid ] = $total_score;
		}

		// Sort descending by score.
		arsort( $scores, SORT_NUMERIC );

		if ( $allow_duplicate_titles ) {
			return array_slice( $scores, 0, $limit, true );
		}

		// Keep only the single best-scoring post per normalized title.
		$final_scores = array();
		$seen_titles  = array();
		foreach ( $scores as $cid => $score ) {
			$cand_norm_title = trim( mb_strtolower( (string) ( $post_records[ $cid ]->post_title ?? '' ), 'UTF-8' ) );
			if ( '' !== $cand_norm_title && isset( $seen_titles[ $cand_norm_title ] ) ) {
				continue;
			}
			if ( '' !== $cand_norm_title ) {
				$seen_titles[ $cand_norm_title ] = true;
			}
			$final_scores[ $cid ] = $score;
			if ( count( $final_scores ) >= $limit ) {
				break;
			}
		}

		return $final_scores;
	}

	/**
	 * Retrieve up to 200 candidate IDs.
	 *
	 * Finds posts sharing at least one term, topping up to 20 with recent posts if needed.
	 *
	 * @param int      $post_id              Source post ID.
	 * @param string[] $candidate_post_types Target post types.
	 * @return int[] Candidate post IDs.
	 */
	protected function get_candidate_ids( int $post_id, array $candidate_post_types ): array {
		$candidate_ids = array();
		$post_type     = get_post_type( $post_id );
		$taxonomies    = get_object_taxonomies( $post_type, 'names' );
		$source_terms  = wp_get_object_terms( $post_id, $taxonomies, array( 'fields' => 'all' ) );

		// Load exclusions from settings.
		$settings      = function_exists( 'mlpicks_get_settings' ) ? mlpicks_get_settings() : array();
		$excluded_pids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
		$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();

		$exclude_post_ids = array_unique( array_merge( array( $post_id ), $excluded_pids ) );

		$cat_exclusion_clause = array();
		if ( ! empty( $excluded_cats ) ) {
			$cat_exclusion_clause = array(
				'taxonomy' => 'category',
				'field'    => 'term_id',
				'terms'    => $excluded_cats,
				'operator' => 'NOT IN',
			);
		}

		$default_cat   = (int) get_option( 'default_category', 0 );
		$ignored_terms = $default_cat > 0 ? array( $default_cat ) : array();
		/**
		 * Filter taxonomy terms to ignore when querying candidate taxonomy overlap.
		 *
		 * @param int[] $ignored_terms Array of term IDs to ignore.
		 * @param int   $post_id       Source post ID.
		 */
		$ignored_terms     = (array) apply_filters( 'mlpicks_matcher_ignored_terms', $ignored_terms, $post_id );
		$ignored_terms_set = array_flip( array_map( 'intval', $ignored_terms ) );

		$term_query_clause = array();
		if ( ! empty( $source_terms ) && ! is_wp_error( $source_terms ) ) {
			$grouped_terms = array();
			foreach ( $source_terms as $term ) {
				$tid = (int) $term->term_id;
				if ( isset( $ignored_terms_set[ $tid ] ) ) {
					continue;
				}
				$grouped_terms[ $term->taxonomy ][] = $tid;
			}

			if ( ! empty( $grouped_terms ) ) {
				$term_query_clause = array( 'relation' => 'OR' );
				foreach ( $grouped_terms as $taxonomy => $term_ids ) {
					$term_query_clause[] = array(
						'taxonomy' => $taxonomy,
						'field'    => 'term_id',
						'terms'    => $term_ids,
					);
				}
			}
		}

		$primary_tax_query = array();
		if ( ! empty( $term_query_clause ) && ! empty( $cat_exclusion_clause ) ) {
			$primary_tax_query = array(
				'relation' => 'AND',
				$term_query_clause,
				$cat_exclusion_clause,
			);
		} elseif ( ! empty( $term_query_clause ) ) {
			$primary_tax_query = $term_query_clause;
		} elseif ( ! empty( $cat_exclusion_clause ) ) {
			$primary_tax_query = array( $cat_exclusion_clause );
		}

		// Query up to 200 posts sharing at least one term.
		if ( ! empty( $primary_tax_query ) ) {
			$args = array(
				'post_type'              => $candidate_post_types,
				'post_status'            => 'publish',
				'has_password'           => false,
				// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes source post from candidate pool.
				'post__not_in'           => $exclude_post_ids,
				// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Up to 200 candidates per Task 2 design.
				'posts_per_page'         => 200,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Required to match posts sharing taxonomy terms.
				'tax_query'              => $primary_tax_query,
			);

			$query = new WP_Query( $args );
			if ( ! empty( $query->posts ) ) {
				$candidate_ids = array_map( 'intval', $query->posts );
			}
		}

		// If fewer than 200 candidates, top up with the most recent posts of the same type.
		if ( count( $candidate_ids ) < 200 ) {
			$needed            = 200 - count( $candidate_ids );
			$topup_exclude_ids = array_unique( array_merge( $exclude_post_ids, $candidate_ids ) );
			$topup_tax_query   = ! empty( $cat_exclusion_clause ) ? array( $cat_exclusion_clause ) : array();

			$topup_args = array(
				'post_type'              => $candidate_post_types,
				'post_status'            => 'publish',
				'has_password'           => false,
				// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes source post and chosen candidates.
				'post__not_in'           => $topup_exclude_ids,
				'posts_per_page'         => $needed,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			);

			if ( ! empty( $topup_tax_query ) ) {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Excluded categories filter in candidate top-up.
				$topup_args['tax_query'] = $topup_tax_query;
			}

			$topup_query = new WP_Query( $topup_args );
			if ( ! empty( $topup_query->posts ) ) {
				$candidate_ids = array_merge( $candidate_ids, array_map( 'intval', $topup_query->posts ) );
			}
		}

		$unique_candidate_ids = array_unique( $candidate_ids );
		$suggestable_ids      = array();
		foreach ( $unique_candidate_ids as $cid ) {
			if ( mlpicks_is_suggestable_post( (int) $cid ) ) {
				$suggestable_ids[] = (int) $cid;
			}
		}

		return array_slice( $suggestable_ids, 0, 200 );
	}

	/**
	 * Fetch lightweight post data directly without instantiating full WP_Post objects.
	 *
	 * @param int[] $post_ids Post IDs to retrieve.
	 * @return array<int, object> Array of post row objects indexed by ID.
	 */
	protected function fetch_lightweight_records( array $post_ids ): array {
		if ( empty( $post_ids ) ) {
			return array();
		}

		global $wpdb;

		$post_ids     = array_map( 'absint', array_unique( $post_ids ) );
		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

		// Select only title, excerpt, first 1500 chars of content, and date.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IN clause placeholders cannot be prepared.
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is dynamically generated %d list.
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $post_ids unpacked dynamically.
		$sql = $wpdb->prepare(
			"SELECT ID, post_title, post_excerpt, LEFT(post_content, 1500) AS post_content, post_date_gmt 
			FROM {$wpdb->posts} 
			WHERE ID IN ($placeholders)",
			...$post_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above.
		$results = $wpdb->get_results( $sql );
		if ( empty( $results ) ) {
			return array();
		}

		$records = array();
		foreach ( $results as $row ) {
			$records[ (int) $row->ID ] = $row;
		}

		return $records;
	}

	/**
	 * Fetch term sets for all candidate IDs in bulk.
	 *
	 * @param int[]    $candidate_ids Candidate IDs.
	 * @param string[] $taxonomies    Taxonomies to check.
	 * @return array<int, array<int, bool>> Map of candidate_id => [ term_id => true ].
	 */
	protected function fetch_candidate_term_sets( array $candidate_ids, array $taxonomies ): array {
		if ( empty( $candidate_ids ) || empty( $taxonomies ) ) {
			return array();
		}

		$terms = wp_get_object_terms(
			$candidate_ids,
			$taxonomies,
			array( 'fields' => 'all_with_object_id' )
		);

		$term_sets = array();
		if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$object_id                           = (int) $term->object_id;
				$term_id                             = (int) $term->term_id;
				$term_sets[ $object_id ][ $term_id ] = true;
			}
		}

		return $term_sets;
	}

	/**
	 * Extract and normalize tokens from a text string with CJK bigram support.
	 *
	 * @param string $text Raw text string.
	 * @return string[] Array of normalized tokens.
	 */
	protected function extract_normalized_tokens( string $text ): array {
		if ( '' === trim( $text ) ) {
			return array();
		}

		$text = mb_strtolower( $text, 'UTF-8' );

		// Split on non-letter and non-number unicode characters.
		$raw_tokens = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( empty( $raw_tokens ) ) {
			return array();
		}

		static $stopwords = array(
			'the' => true, 'and' => true, 'for' => true, 'with' => true, 'that' => true,
			'this' => true, 'from' => true, 'are' => true, 'was' => true, 'were' => true,
			'been' => true, 'being' => true, 'have' => true, 'has' => true, 'had' => true,
			'will' => true, 'would' => true, 'could' => true, 'should' => true, 'can' => true,
			'not' => true, 'but' => true, 'our' => true, 'your' => true, 'you' => true,
			'his' => true, 'her' => true, 'him' => true, 'she' => true, 'they' => true,
			'them' => true, 'their' => true, 'its' => true, 'one' => true, 'two' => true,
			'all' => true, 'any' => true, 'some' => true, 'more' => true, 'most' => true,
			'just' => true, 'like' => true, 'into' => true, 'over' => true, 'also' => true,
			'only' => true, 'even' => true, 'very' => true, 'than' => true, 'then' => true,
			'there' => true, 'here' => true, 'these' => true, 'those' => true, 'what' => true,
			'when' => true, 'where' => true, 'which' => true, 'who' => true, 'why' => true,
			'how' => true, 'about' => true, 'after' => true, 'before' => true, 'because' => true,
			'way' => true, 'such' => true, 'may' => true, 'might' => true, 'must' => true,
		);

		$tokens = array();
		foreach ( $raw_tokens as $token ) {
			// Check if token contains CJK characters (Han, Hiragana, Katakana, Hangul).
			if ( preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $token ) ) {
				$len = mb_strlen( $token, 'UTF-8' );
				if ( 1 === $len ) {
					$tokens[] = $token;
				} else {
					for ( $i = 0; $i < $len - 1; $i++ ) {
						$tokens[] = mb_substr( $token, $i, 2, 'UTF-8' );
					}
				}
			} elseif ( mb_strlen( $token, 'UTF-8' ) >= 3 && ! isset( $stopwords[ $token ] ) ) {
				// Non-CJK: ignore tokens with length < 3 and common stopwords.
				$tokens[] = $token;
			}
		}

		return $tokens;
	}

	/**
	 * Tokenize a post row into an array of words/bigrams with structural zone weighting.
	 *
	 * Unicode-safe: lowercase with mb_strtolower, CJK bigrams, drops short non-CJK tokens.
	 * Zone weighting: Title (3x), Headings h2/h3 (2x), Excerpt (2x), Body (1x).
	 *
	 * @param object $record Post database record.
	 * @return string[] Array of weighted tokens.
	 */
	public function tokenize_post( object $record ): array {
		$title_text   = (string) ( $record->post_title ?? '' );
		$excerpt_text = (string) ( $record->post_excerpt ?? '' );
		$raw_content  = (string) ( $record->post_content ?? '' );

		// Strip shortcodes so shortcode tags, attributes, and values are never indexed as content.
		if ( function_exists( 'strip_shortcodes' ) ) {
			$raw_content = strip_shortcodes( $raw_content );
		}

		// Extract headings (h2, h3) before stripping tags.
		$heading_text = '';
		if ( preg_match_all( '/<h[23][^>]*>(.*?)<\/h[23]>/i', $raw_content, $h_matches ) ) {
			$heading_text = implode( ' ', $h_matches[1] );
		}

		$body_text = wp_strip_all_tags( $raw_content );

		$title_tokens   = $this->extract_normalized_tokens( $title_text );
		$heading_tokens = $this->extract_normalized_tokens( $heading_text );
		$excerpt_tokens = $this->extract_normalized_tokens( $excerpt_text );
		$body_tokens    = $this->extract_normalized_tokens( $body_text );

		// Add 2-word phrase bigrams from titles and headings (e.g., "plastic_pollution", "sea_turtle")
		// to improve topical precision on multi-word concepts without inflating body vocabulary.
		$phrase_bigrams = array();
		foreach ( array( $title_tokens, $heading_tokens ) as $zone_tokens ) {
			$z_count = count( $zone_tokens );
			for ( $i = 0; $i < $z_count - 1; $i++ ) {
				if ( preg_match( '/^[a-z0-9]{3,}$/', $zone_tokens[ $i ] ) && preg_match( '/^[a-z0-9]{3,}$/', $zone_tokens[ $i + 1 ] ) ) {
					$phrase_bigrams[] = $zone_tokens[ $i ] . '_' . $zone_tokens[ $i + 1 ];
				}
			}
		}

		$tokens = array();

		// Structural weighting: Title (3x) + phrase bigrams (2x).
		if ( ! empty( $title_tokens ) ) {
			$tokens = array_merge( $tokens, $title_tokens, $title_tokens, $title_tokens );
		}
		if ( ! empty( $phrase_bigrams ) ) {
			$tokens = array_merge( $tokens, $phrase_bigrams, $phrase_bigrams );
		}

		// Headings (2x).
		if ( ! empty( $heading_tokens ) ) {
			$tokens = array_merge( $tokens, $heading_tokens, $heading_tokens );
		}

		// Excerpt (2x).
		if ( ! empty( $excerpt_tokens ) ) {
			$tokens = array_merge( $tokens, $excerpt_tokens, $excerpt_tokens );
		}

		// Body text (1x).
		if ( ! empty( $body_tokens ) ) {
			$tokens = array_merge( $tokens, $body_tokens );
		}

		return $tokens;
	}

	/**
	 * Discard tokens that appear in more than 40% of the candidate corpus.
	 *
	 * @param array<int, string[]> $candidate_token_map Candidate ID => tokens.
	 * @param string[]             $source_tokens       Source post tokens.
	 * @return array<string|int, string[]> Filtered tokens including '__source__'.
	 */
	protected function filter_corpus_stopwords( array $candidate_token_map, array $source_tokens ): array {
		$candidate_count = count( $candidate_token_map );
		if ( $candidate_count < 3 ) {
			$candidate_token_map['__source__'] = $source_tokens;
			return $candidate_token_map;
		}

		// Count document frequency (DF) for each token across candidate posts.
		$doc_frequency = array();
		foreach ( $candidate_token_map as $tokens ) {
			$unique_tokens = array_unique( $tokens );
			foreach ( $unique_tokens as $token ) {
				$doc_frequency[ $token ] = ( $doc_frequency[ $token ] ?? 0 ) + 1;
			}
		}

		// Max allowed occurrence: 40% of candidate count.
		$threshold = max( 2, (int) floor( 0.40 * $candidate_count ) );

		$is_stopword = array();
		foreach ( $doc_frequency as $token => $freq ) {
			if ( $freq > $threshold ) {
				$is_stopword[ $token ] = true;
			}
		}

		// Filter candidates.
		$filtered = array();
		foreach ( $candidate_token_map as $cid => $tokens ) {
			$filtered[ $cid ] = array_values(
				array_filter(
					$tokens,
					static function ( $t ) use ( $is_stopword ) {
						return ! isset( $is_stopword[ $t ] );
					}
				)
			);
		}

		// Filter source tokens against the same stopword list.
		$filtered['__source__'] = array_values(
			array_filter(
				$source_tokens,
				static function ( $t ) use ( $is_stopword ) {
					return ! isset( $is_stopword[ $t ] );
				}
			)
		);

		return $filtered;
	}

	/**
	 * Compute normalized text similarity between two token sets.
	 *
	 * Uses cosine similarity over term frequencies (bounded 0.0 to 1.0).
	 *
	 * @param string[] $tokens_a First token list.
	 * @param string[] $tokens_b Second token list.
	 * @return float Similarity score in [0.0, 1.0].
	 */
	protected function calculate_text_similarity( array $tokens_a, array $tokens_b ): float {
		if ( empty( $tokens_a ) || empty( $tokens_b ) ) {
			return 0.0;
		}

		$counts_a = array_count_values( $tokens_a );
		$counts_b = array_count_values( $tokens_b );

		$dot_product = 0;
		foreach ( $counts_a as $token => $count_a ) {
			if ( isset( $counts_b[ $token ] ) ) {
				$dot_product += $count_a * $counts_b[ $token ];
			}
		}

		if ( 0 === $dot_product ) {
			return 0.0;
		}

		$norm_a = 0;
		foreach ( $counts_a as $count ) {
			$norm_a += $count * $count;
		}

		$norm_b = 0;
		foreach ( $counts_b as $count ) {
			$norm_b += $count * $count;
		}

		$magnitude = sqrt( $norm_a ) * sqrt( $norm_b );
		if ( $magnitude <= 0.0 ) {
			return 0.0;
		}

		return (float) ( $dot_product / $magnitude );
	}
}
