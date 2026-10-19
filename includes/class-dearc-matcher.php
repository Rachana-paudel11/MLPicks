<?php
/**
 * Related content matcher class.
 *
 * @package DearContentica
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class DearC_Matcher
 *
 * Computes related content for posts using shared taxonomy terms,
 * Unicode/CJK text similarity, and age freshness decay.
 */
class DearC_Matcher {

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
		$candidate_post_types = apply_filters( 'dearc_matcher_candidate_post_types', array( $post_type ), $post_id );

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
		$taxonomies          = get_object_taxonomies( $post_type, 'names' );
		$source_terms        = wp_get_object_terms( $post_id, $taxonomies, array( 'fields' => 'ids' ) );
		$source_term_set     = array_flip( is_array( $source_terms ) ? array_map( 'intval', $source_terms ) : array() );
		$candidate_term_sets = $this->fetch_candidate_term_sets( $candidate_ids, $taxonomies );

		// 4. Tokenize texts with Unicode and CJK bigram support.
		$tokenized_docs = array();
		foreach ( $candidate_ids as $cid ) {
			if ( isset( $post_records[ $cid ] ) ) {
				$tokenized_docs[ $cid ] = $this->tokenize_post( $post_records[ $cid ] );
			}
		}

		$source_tokens = $this->tokenize_post( $source_record );

		// 5. Corpus-level stopword filtering (> 40% candidate occurrence).
		$filtered_candidate_tokens = $this->filter_corpus_stopwords( $tokenized_docs, $source_tokens );
		$filtered_source_tokens    = $filtered_candidate_tokens['__source__'] ?? array();
		unset( $filtered_candidate_tokens['__source__'] );

		// 6. Calculate weighted scores.
		/**
		 * Filter weights for scoring components.
		 */
		$term_weight      = (float) apply_filters( 'dearc_matcher_term_weight', 3.0, $post_id );
		$text_weight      = (float) apply_filters( 'dearc_matcher_text_weight', 2.0, $post_id );
		$freshness_weight = (float) apply_filters( 'dearc_matcher_freshness_weight', 0.15, $post_id );
		$freshness_weight = min( 0.15, max( 0.0, $freshness_weight ) );

		/**
		 * Filter whether to allow suggestions with duplicate titles.
		 *
		 * @param bool $allow   Whether to allow duplicate titles. Default false.
		 * @param int  $post_id Source post ID.
		 */
		$allow_duplicate_titles = (bool) apply_filters( 'dearc_matcher_allow_duplicate_titles', false, $post_id );
		$source_norm_title      = trim( mb_strtolower( (string) ( $source_record->post_title ?? '' ), 'UTF-8' ) );

		$scores = array();

		foreach ( $candidate_ids as $cid ) {
			if ( ! isset( $post_records[ $cid ] ) ) {
				continue;
			}

			// Skip candidate if normalized title equals source post title.
			$cand_title      = (string) ( $post_records[ $cid ]->post_title ?? '' );
			$cand_norm_title = trim( mb_strtolower( $cand_title, 'UTF-8' ) );
			if ( ! $allow_duplicate_titles && '' !== $source_norm_title && $cand_norm_title === $source_norm_title ) {
				continue;
			}

			// (A) Shared taxonomy terms.
			$shared_terms = 0;
			if ( ! empty( $candidate_term_sets[ $cid ] ) && ! empty( $source_term_set ) ) {
				foreach ( $candidate_term_sets[ $cid ] as $tid => $dummy ) {
					if ( isset( $source_term_set[ $tid ] ) ) {
						++$shared_terms;
					}
				}
			}
			$term_score = $shared_terms * $term_weight;

			// (B) Text similarity.
			$cand_tokens = $filtered_candidate_tokens[ $cid ] ?? array();
			$text_sim    = $this->calculate_text_similarity( $filtered_source_tokens, $cand_tokens );
			$text_score  = $text_sim * $text_weight;

			$base_score = $term_score + $text_score;

			// Drop candidates with zero taxonomy overlap AND zero text overlap.
			if ( $base_score <= 0.0 ) {
				continue;
			}

			// (C) Freshness bonus: tie-breaker only (max 0.15), applied only when base_score > 0.
			$cand_time       = strtotime( $post_records[ $cid ]->post_date_gmt );
			$age_seconds     = max( 0, time() - (int) $cand_time );
			$age_days        = $age_seconds / DAY_IN_SECONDS;
			$freshness_score = $freshness_weight / ( 1.0 + ( $age_days / 180.0 ) );

			// Total score.
			$total_score    = round( $base_score + $freshness_score, 4 );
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
		$settings      = function_exists( 'dearc_get_settings' ) ? dearc_get_settings() : array();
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

		$term_query_clause = array();
		if ( ! empty( $source_terms ) && ! is_wp_error( $source_terms ) ) {
			$grouped_terms = array();
			foreach ( $source_terms as $term ) {
				$grouped_terms[ $term->taxonomy ][] = (int) $term->term_id;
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

		return array_slice( array_unique( $candidate_ids ), 0, 200 );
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
	 * Tokenize a post row into an array of words/bigrams.
	 *
	 * Unicode-safe: lowercase with mb_strtolower, CJK bigrams, drops short non-CJK tokens.
	 *
	 * @param object $record Post database record.
	 * @return string[] Array of tokens.
	 */
	public function tokenize_post( object $record ): array {
		$raw_content = (string) ( $record->post_content ?? '' );
		$clean_text  = (string) ( $record->post_title ?? '' ) . ' '
			. (string) ( $record->post_excerpt ?? '' ) . ' '
			. wp_strip_all_tags( $raw_content );

		$text = mb_strtolower( $clean_text, 'UTF-8' );

		// Split on non-letter and non-number unicode characters.
		$raw_tokens = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( empty( $raw_tokens ) ) {
			return array();
		}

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
			} elseif ( mb_strlen( $token, 'UTF-8' ) >= 3 ) {
				// Non-CJK: ignore tokens with length < 3.
				$tokens[] = $token;
			}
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
