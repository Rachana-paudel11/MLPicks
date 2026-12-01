<?php
/**
 * Machine Learning Engine: Feature Extraction, Logistic Regression, SGD Training, and Profile Centroid.
 *
 * Why Machine Learning is used in MLPicks:
 * 1. 100% Self-Hosted & Zero Cloud Dependency:
 *    Traditional related posts rely on static category/tag matching or manual curation, which fails
 *    to reflect actual reader interest. Offloading to external cloud AI/SaaS APIs introduces recurring
 *    subscription costs, external latency, and potential API service outages. MLPicks implements a
 *    self-contained, pure-PHP machine learning pipeline running directly on the local WordPress server.
 *
 * 2. Privacy-First Personalization (GDPR / ePrivacy by Design):
 *    Personalized recommendations are derived from reader browsing history stored client-side in the
 *    browser's localStorage and evaluated against TF-IDF content centroid vectors. No cookies, tracking
 *    tokens, or Personally Identifiable Information (PII) are stored on the server or transmitted externally.
 *
 * 3. Multi-Signal Adaptive Scoring:
 *    Instead of relying on a single heuristic, a trained Logistic Regression model mathematically balances
 *    5 distinct signals:
 *    - Content & profile cosine similarity in TF-IDF vector space
 *    - Markov first-order transition probabilities (empirical reader journeys between posts)
 *    - 30-day view velocity and popularity
 *    - Taxonomy and category affinity
 *    - Publication freshness decay
 *
 * 4. Continuous On-Server Learning (SGD):
 *    The engine learns continuously from real reader interactions (clicks, impressions, dwell time)
 *    using Mini-batch Stochastic Gradient Descent (SGD) with L2 regularization, automatically tuning
 *    feature weights to match audience behavior over time.
 *
 * 5. Zero Frontend Performance Impact:
 *    Model training, weight updates, and heavy matrix operations execute asynchronously via WordPress
 *    cron jobs (wp_schedule_single_event), ensuring sub-millisecond inference and preserving optimal
 *    Core Web Vitals.
 *
 * @package MLPicks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class MLPicks_ML
 *
 * Core Machine Learning engine implementing client-side centroid profile calculation,
 * 5-feature Logistic Regression candidate ranking, Markov transition probabilities,
 * and background Mini-batch Stochastic Gradient Descent (SGD) model optimization.
 */
class MLPicks_ML {

	/**
	 * Default initial model weights.
	 * w0: bias, w1: content similarity, w2: transition probability, w3: popularity, w4: taxonomy affinity, w5: freshness.
	 *
	 * @var array<string, float>
	 */
	const DEFAULT_WEIGHTS = array(
		'w0' => -1.0,
		'w1' => 2.0,
		'w2' => 1.5,
		'w3' => 1.0,
		'w4' => 1.2,
		'w5' => 0.8,
	);

	/**
	 * Default initial comparison model weights.
	 * w0: bias, w1: title blueprint symmetry, w2: mutual reciprocity, w3: content/heading parity, w4: leaf-taxonomy proximity, w5: meta equivalence.
	 *
	 * @var array<string, float>
	 */
	const DEFAULT_COMPARISON_WEIGHTS = array(
		'w0' => -0.5,
		'w1' => 2.5,
		'w2' => 2.0,
		'w3' => 1.5,
		'w4' => 2.2,
		'w5' => 1.0,
	);

	/**
	 * Sigmoid activation function with numerical overflow clamping.
	 *
	 * @param float $z Linear combination input.
	 * @return float Sigmoid output in (0.0, 1.0).
	 */
	public static function sigmoid( float $z ): float {
		// Clamp to [-15.0, 15.0] to prevent overflow in exp().
		if ( $z > 15.0 ) {
			return 1.0;
		}
		if ( $z < -15.0 ) {
			return 0.0;
		}
		return (float) ( 1.0 / ( 1.0 + exp( -$z ) ) );
	}

	/**
	 * Compute exponential time decay factor with half-life (default 7 days).
	 *
	 * @param int   $timestamp      Event unix timestamp.
	 * @param int   $now            Optional. Reference unix timestamp. Default 0 (current time).
	 * @param float $half_life_days Optional. Half life in days. Default 7.0.
	 * @return float Decay weight in (0.0, 1.0].
	 */
	public static function compute_time_decay( int $timestamp, int $now = 0, float $half_life_days = 7.0 ): float {
		if ( $now <= 0 ) {
			$now = time();
		}
		if ( $timestamp <= 0 ) {
			$timestamp = $now;
		}

		$diff_seconds = max( 0, $now - $timestamp );
		$half_life_s  = max( 1.0, $half_life_days * 86400.0 );
		$lambda       = log( 2.0 ) / $half_life_s;

		return (float) exp( -$lambda * $diff_seconds );
	}

	/**
	 * Compute visitor centroid profile vector with 7-day half-life decay.
	 *
	 * @param array<int, array{id: int, time?: int}> $history Array of reading history items.
	 * @param int                                    $now     Optional reference timestamp.
	 * @return array{terms: array<string, float>, norm: float} Normalized centroid vector.
	 */
	public static function compute_visitor_centroid( array $history, int $now = 0 ): array {
		if ( empty( $history ) ) {
			return array(
				'terms' => array(),
				'norm'  => 0.0,
			);
		}

		if ( $now <= 0 ) {
			$now = time();
		}

		$accum_terms = array();
		$total_decay = 0.0;

		foreach ( $history as $item ) {
			$post_id   = absint( $item['id'] ?? 0 );
			$timestamp = absint( $item['time'] ?? $now );
			if ( $post_id <= 0 ) {
				continue;
			}

			$vec = mlpicks_get_post_vector( $post_id );
			if ( empty( $vec ) || empty( $vec['terms'] ) ) {
				continue;
			}

			$decay        = self::compute_time_decay( $timestamp, $now, 7.0 );
			$total_decay += $decay;

			foreach ( $vec['terms'] as $token => $weight ) {
				$accum_terms[ $token ] = ( $accum_terms[ $token ] ?? 0.0 ) + ( (float) $weight * $decay );
			}
		}

		if ( empty( $accum_terms ) || $total_decay <= 0.0 ) {
			return array(
				'terms' => array(),
				'norm'  => 0.0,
			);
		}

		// Calculate Euclidean norm of accumulated centroid.
		$sum_sq = 0.0;
		foreach ( $accum_terms as $token => $w ) {
			$sum_sq += ( (float) $w ) * ( (float) $w );
		}
		$norm = (float) round( sqrt( $sum_sq ), 4 );

		return array(
			'terms' => $accum_terms,
			'norm'  => $norm,
		);
	}

	/**
	 * Extract normalized features (x1, x2, x3 in [0.0, 1.0]) for a candidate post.
	 *
	 * @param int                                    $candidate_id Candidate post ID.
	 * @param array<int, array{id: int, time?: int}> $history      Visitor reading history.
	 * @param array<string, mixed>|null              $centroid     Optional precomputed centroid.
	 * @param array<int, int>|null                   $views_cache   Optional cached 30-day views.
	 * @param int[]|null                             $history_terms Optional precomputed visitor history taxonomy term IDs.
	 * @param array<int, array>|null                 $vector_cache  Optional precomputed vector cache.
	 * @return array{x1: float, x2: float, x3: float, x4: float, x5: float} Extracted features.
	 */
	public static function extract_features( int $candidate_id, array $history = array(), ?array $centroid = null, ?array $views_cache = null, ?array $history_terms = null, ?array $vector_cache = null ): array {
		$candidate_id = absint( $candidate_id );
		if ( $candidate_id <= 0 ) {
			return array(
				'x1' => 0.0,
				'x2' => 0.0,
				'x3' => 0.0,
				'x4' => 0.0,
				'x5' => 0.0,
			);
		}

		// 1. Feature x1: Content similarity to centroid profile.
		$x1 = 0.0;
		if ( null === $centroid ) {
			$centroid = self::compute_visitor_centroid( $history );
		}

		if ( ! empty( $centroid['norm'] ) && $centroid['norm'] > 0.0 ) {
			$cand_vec = ( is_array( $vector_cache ) && isset( $vector_cache[ $candidate_id ] ) )
				? $vector_cache[ $candidate_id ]
				: mlpicks_get_post_vector( $candidate_id );
			if ( ! empty( $cand_vec ) ) {
				$x1 = (float) mlpicks_vector_cosine_similarity( $cand_vec, $centroid );
			}
		}

		// 2. Feature x2: Multi-step recency-weighted Markov transition probability (up to 3 most recent history posts).
		$x2 = 0.0;
		if ( ! empty( $history ) ) {
			$step_weights = array( 1.0, 0.5, 0.25 );
			$weighted_sum = 0.0;
			$weight_norm  = 0.0;
			$max_steps    = min( 3, count( $history ) );
			for ( $step = 0; $step < $max_steps; $step++ ) {
				$h_pid = absint( $history[ $step ]['id'] ?? 0 );
				if ( $h_pid <= 0 || $h_pid === $candidate_id ) {
					continue;
				}
				$sw            = $step_weights[ $step ];
				$weighted_sum += $sw * (float) mlpicks_get_transition_probability( $h_pid, $candidate_id );
				$weight_norm  += $sw;
			}
			if ( $weight_norm > 0.0 ) {
				$x2 = $weighted_sum / $weight_norm;
			}
		}

		// 3. Feature x3: Popularity score (log-normalized 30-day view count).
		$x3 = self::get_post_popularity_score( $candidate_id, $views_cache );

		// 4. Feature x4: Taxonomy affinity with visitor reading history.
		$x4 = 0.0;
		if ( ! empty( $history ) ) {
			if ( null === $history_terms ) {
				$history_terms = self::get_history_terms( $history );
			}

			if ( ! empty( $history_terms ) ) {
				$cand_terms = wp_get_post_categories( $candidate_id );
				$cand_tags  = wp_get_post_tags( $candidate_id, array( 'fields' => 'ids' ) );
				if ( ! empty( $cand_tags ) && ! is_wp_error( $cand_tags ) ) {
					$cand_terms = array_merge( $cand_terms, $cand_tags );
				}
				$cand_terms = array_unique( $cand_terms );

				if ( ! empty( $cand_terms ) ) {
					$shared_count = count( array_intersect( $cand_terms, $history_terms ) );
					$total_union  = count( array_unique( array_merge( $cand_terms, $history_terms ) ) );
					if ( $total_union > 0 ) {
						$x4 = (float) ( $shared_count / $total_union );
					}
				}
			}
		}

		// 5. Feature x5: Continuous freshness decay (30-day half-life).
		$cand_date   = get_post_time( 'U', true, $candidate_id );
		$age_seconds = max( 0, time() - (int) $cand_date );
		$age_days    = $age_seconds / DAY_IN_SECONDS;
		// Exponential half-life decay with 30-day half-life: lambda = ln(2)/30 ≈ 0.0231.
		$x5 = (float) exp( -0.023105 * $age_days );

		return array(
			'x1' => round( min( 1.0, max( 0.0, $x1 ) ), 4 ),
			'x2' => round( min( 1.0, max( 0.0, $x2 ) ), 4 ),
			'x3' => round( min( 1.0, max( 0.0, $x3 ) ), 4 ),
			'x4' => round( min( 1.0, max( 0.0, $x4 ) ), 4 ),
			'x5' => round( min( 1.0, max( 0.0, $x5 ) ), 4 ),
		);
	}

	/**
	 * Compute log-normalized 30-day view score in [0.0, 1.0].
	 *
	 * @param int                  $post_id     Post ID.
	 * @param array<int, int>|null $views_cache Optional views map.
	 * @return float Popularity score in [0.0, 1.0].
	 */
	public static function get_post_popularity_score( int $post_id, ?array $views_cache = null ): float {
		global $wpdb;
		$table_views = $wpdb->prefix . 'mlpicks_views';
		$cutoff      = gmdate( 'Y-m-d', strtotime( '-30 days' ) );

		if ( null === $views_cache ) {
			static $runtime_views = null;
			static $max_views     = 1;

			if ( null === $runtime_views ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT post_id, SUM(views) AS total_views 
						FROM %i 
						WHERE day >= %s 
						GROUP BY post_id',
						$table_views,
						$cutoff
					),
					ARRAY_A
				);

				$runtime_views = array();
				$max_v         = 1;
				if ( ! empty( $rows ) ) {
					foreach ( $rows as $r ) {
						$pid                   = (int) $r['post_id'];
						$cnt                   = (int) $r['total_views'];
						$runtime_views[ $pid ] = $cnt;
						if ( $cnt > $max_v ) {
							$max_v = $cnt;
						}
					}
				}
				$max_views = $max_v;
			}

			$cand_views = $runtime_views[ $post_id ] ?? 0;
			$denom      = log( 1.0 + (float) $max_views );
			if ( $denom <= 0.0 ) {
				return 0.0;
			}
			return (float) round( log( 1.0 + (float) $cand_views ) / $denom, 4 );
		}

		$cand_views = $views_cache[ $post_id ] ?? 0;
		$max_views  = ! empty( $views_cache ) ? max( $views_cache ) : 1;
		$denom      = log( 1.0 + max( 1.0, (float) $max_views ) );
		return (float) round( log( 1.0 + (float) $cand_views ) / $denom, 4 );
	}

	/**
	 * Retrieve saved model weights or default fallbacks.
	 *
	 * @return array<string, float> Model weights.
	 */
	public static function get_model_weights(): array {
		$saved = get_option( 'mlpicks_ml_model', null );
		if ( is_array( $saved ) && isset( $saved['w0'], $saved['w1'], $saved['w2'], $saved['w3'] ) ) {
			return array(
				'w0' => (float) $saved['w0'],
				'w1' => (float) $saved['w1'],
				'w2' => (float) $saved['w2'],
				'w3' => (float) $saved['w3'],
				'w4' => (float) ( $saved['w4'] ?? self::DEFAULT_WEIGHTS['w4'] ),
				'w5' => (float) ( $saved['w5'] ?? self::DEFAULT_WEIGHTS['w5'] ),
			);
		}
		return self::DEFAULT_WEIGHTS;
	}

	/**
	 * Save model weights and training metadata.
	 *
	 * @param array<string, float> $weights Weights array.
	 * @param array<string, mixed> $meta    Training metadata.
	 * @return bool True if saved.
	 */
	public static function save_model_weights( array $weights, array $meta = array() ): bool {
		$sanitized = array(
			'w0' => (float) ( $weights['w0'] ?? self::DEFAULT_WEIGHTS['w0'] ),
			'w1' => (float) ( $weights['w1'] ?? self::DEFAULT_WEIGHTS['w1'] ),
			'w2' => (float) ( $weights['w2'] ?? self::DEFAULT_WEIGHTS['w2'] ),
			'w3' => (float) ( $weights['w3'] ?? self::DEFAULT_WEIGHTS['w3'] ),
			'w4' => (float) ( $weights['w4'] ?? self::DEFAULT_WEIGHTS['w4'] ),
			'w5' => (float) ( $weights['w5'] ?? self::DEFAULT_WEIGHTS['w5'] ),
		);

		update_option( 'mlpicks_ml_model', $sanitized, false );

		$meta_data = array_merge(
			array(
				'updated_at' => current_time( 'mysql', true ),
			),
			$meta
		);
		update_option( 'mlpicks_ml_model_meta', $meta_data, false );

		return true;
	}

	/**
	 * Retrieve saved comparison model weights or default fallbacks.
	 *
	 * @return array<string, float> Model weights.
	 */
	public static function get_comparison_model_weights(): array {
		$saved = get_option( 'mlpicks_ml_comparison_model', null );
		if ( is_array( $saved ) && isset( $saved['w0'], $saved['w1'], $saved['w2'], $saved['w3'], $saved['w4'], $saved['w5'] ) ) {
			return array(
				'w0' => (float) $saved['w0'],
				'w1' => (float) $saved['w1'],
				'w2' => (float) $saved['w2'],
				'w3' => (float) $saved['w3'],
				'w4' => (float) $saved['w4'],
				'w5' => (float) $saved['w5'],
			);
		}
		return self::DEFAULT_COMPARISON_WEIGHTS;
	}

	/**
	 * Save comparison model weights and training metadata.
	 *
	 * @param array<string, float> $weights Weights array.
	 * @param array<string, mixed> $meta    Training metadata.
	 * @return bool True if saved.
	 */
	public static function save_comparison_model_weights( array $weights, array $meta = array() ): bool {
		$sanitized = array(
			'w0' => (float) ( $weights['w0'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w0'] ),
			'w1' => (float) ( $weights['w1'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w1'] ),
			'w2' => (float) ( $weights['w2'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w2'] ),
			'w3' => (float) ( $weights['w3'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w3'] ),
			'w4' => (float) ( $weights['w4'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w4'] ),
			'w5' => (float) ( $weights['w5'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w5'] ),
		);

		update_option( 'mlpicks_ml_comparison_model', $sanitized, false );

		$meta_data = array_merge(
			array(
				'updated_at' => current_time( 'mysql', true ),
			),
			$meta
		);
		update_option( 'mlpicks_ml_comparison_model_meta', $meta_data, false );

		return true;
	}

	/**
	 * Predict scoring probability using Logistic Regression.
	 *
	 * @param array<string, float>      $features Feature map (x1, x2, x3, x4, x5).
	 * @param array<string, float>|null $weights  Optional model weights.
	 * @return float Predicted probability score in [0.0, 1.0].
	 */
	public static function predict_score( array $features, ?array $weights = null ): float {
		if ( null === $weights ) {
			$weights = self::get_model_weights();
		}

		$w0 = (float) ( $weights['w0'] ?? self::DEFAULT_WEIGHTS['w0'] );
		$w1 = (float) ( $weights['w1'] ?? self::DEFAULT_WEIGHTS['w1'] );
		$w2 = (float) ( $weights['w2'] ?? self::DEFAULT_WEIGHTS['w2'] );
		$w3 = (float) ( $weights['w3'] ?? self::DEFAULT_WEIGHTS['w3'] );
		$w4 = (float) ( $weights['w4'] ?? self::DEFAULT_WEIGHTS['w4'] );
		$w5 = (float) ( $weights['w5'] ?? self::DEFAULT_WEIGHTS['w5'] );

		$x1 = (float) ( $features['x1'] ?? 0.0 );
		$x2 = (float) ( $features['x2'] ?? 0.0 );
		$x3 = (float) ( $features['x3'] ?? 0.0 );
		$x4 = (float) ( $features['x4'] ?? 0.0 );
		$x5 = (float) ( $features['x5'] ?? 0.0 );

		$z = $w0 + ( $w1 * $x1 ) + ( $w2 * $x2 ) + ( $w3 * $x3 ) + ( $w4 * $x4 ) + ( $w5 * $x5 );
		return (float) round( self::sigmoid( $z ), 4 );
	}

	/**
	 * Predict comparability scoring probability using Logistic Regression.
	 *
	 * @param array<string, float>      $features Feature map (c1, c2, c3, c4, c5).
	 * @param array<string, float>|null $weights  Optional model weights.
	 * @return float Predicted probability score in [0.0, 1.0].
	 */
	public static function predict_comparison_score( array $features, ?array $weights = null ): float {
		if ( null === $weights ) {
			$weights = self::get_comparison_model_weights();
		}

		$w0 = (float) ( $weights['w0'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w0'] );
		$w1 = (float) ( $weights['w1'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w1'] );
		$w2 = (float) ( $weights['w2'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w2'] );
		$w3 = (float) ( $weights['w3'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w3'] );
		$w4 = (float) ( $weights['w4'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w4'] );
		$w5 = (float) ( $weights['w5'] ?? self::DEFAULT_COMPARISON_WEIGHTS['w5'] );

		$c1 = (float) ( $features['c1'] ?? 0.0 );
		$c2 = (float) ( $features['c2'] ?? 0.0 );
		$c3 = (float) ( $features['c3'] ?? 0.0 );
		$c4 = (float) ( $features['c4'] ?? 0.0 );
		$c5 = (float) ( $features['c5'] ?? 0.0 );

		$z = $w0 + ( $w1 * $c1 ) + ( $w2 * $c2 ) + ( $w3 * $c3 ) + ( $w4 * $c4 ) + ( $w5 * $c5 );
		return (float) round( self::sigmoid( $z ), 4 );
	}

	/**
	 * Train Logistic Regression model using Mini-batch SGD on transition pairs.
	 *
	 * @param int   $epochs        Number of training epochs (default 5).
	 * @param float $learning_rate Gradient descent step size (default 0.05).
	 * @param float $lambda        L2 regularization penalty (default 0.01).
	 * @param int   $batch_size    Batch size (default 50).
	 * @return array{success: bool, final_loss: float, samples_count: int, weights: array<string, float>} Training summary.
	 */
	public static function train_model( int $epochs = 5, float $learning_rate = 0.05, float $lambda = 0.01, int $batch_size = 50 ): array {
		global $wpdb;
		$table_transitions = $wpdb->prefix . 'mlpicks_transitions';

		// 1. Fetch observed positive transition pairs ordered chronologically for time-based holdout.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$transitions = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT from_post_id, to_post_id, weight, updated_at
				FROM %i
				ORDER BY updated_at ASC, weight DESC
				LIMIT 500',
				$table_transitions
			),
			ARRAY_A
		);

		// Guard minimum data threshold: need at least 20 transitions to train reliably.
		if ( empty( $transitions ) || count( $transitions ) < 20 ) {
			return array(
				'success'       => false,
				'reason'        => 'insufficient_data',
				'final_loss'    => 0.0,
				'samples_count' => is_array( $transitions ) ? count( $transitions ) : 0,
				'weights'       => self::get_model_weights(),
			);
		}

		// Filter to suggestable pairs and sort chronologically ascending for a strict time-based holdout.
		$valid_transitions = array();
		foreach ( $transitions as $tr ) {
			$from_id = (int) ( $tr['from_post_id'] ?? 0 );
			$to_id   = (int) ( $tr['to_post_id'] ?? 0 );
			if ( $from_id <= 0 || $to_id <= 0 ) {
				continue;
			}
			if ( ! mlpicks_is_suggestable_post( $from_id ) || ! mlpicks_is_suggestable_post( $to_id ) ) {
				continue;
			}
			$tr['_ts']           = ! empty( $tr['updated_at'] ) ? (int) strtotime( (string) $tr['updated_at'] ) : 0;
			$valid_transitions[] = $tr;
		}

		if ( count( $valid_transitions ) < 20 ) {
			return array(
				'success'       => false,
				'reason'        => 'insufficient_valid_samples',
				'final_loss'    => 0.0,
				'samples_count' => count( $valid_transitions ),
				'weights'       => self::get_model_weights(),
			);
		}

		usort(
			$valid_transitions,
			static function ( array $a, array $b ): int {
				if ( $a['_ts'] !== $b['_ts'] ) {
					return $a['_ts'] <=> $b['_ts'];
				}
				if ( (int) $a['from_post_id'] !== (int) $b['from_post_id'] ) {
					return (int) $a['from_post_id'] <=> (int) $b['from_post_id'];
				}
				return (int) $a['to_post_id'] <=> (int) $b['to_post_id'];
			}
		);

		// Time-based holdout: oldest 80% for training, newest 20% for unbiased temporal evaluation.
		$n_pairs      = count( $valid_transitions );
		$holdout_cnt  = max( 4, (int) floor( 0.20 * $n_pairs ) );
		$train_cnt    = $n_pairs - $holdout_cnt;
		$train_pairs  = array_slice( $valid_transitions, 0, $train_cnt );
		$holdout_pairs = array_slice( $valid_transitions, $train_cnt );

		// Build historical transition map strictly from the training period (never includes holdout edges).
		$hist_transition_map = array();
		foreach ( $train_pairs as $tr ) {
			$f_id = (int) $tr['from_post_id'];
			$t_id = (int) $tr['to_post_id'];
			$w    = max( 0.0, (float) $tr['weight'] );
			if ( ! isset( $hist_transition_map[ $f_id ] ) ) {
				$hist_transition_map[ $f_id ] = array();
			}
			$hist_transition_map[ $f_id ][ $t_id ] = ( $hist_transition_map[ $f_id ][ $t_id ] ?? 0.0 ) + $w;
		}

		// Helper to compute serving-aligned damped Laplace transition probability from a transition map.
		$compute_x2 = static function ( array $from_map, int $target_id, float $subtract_weight = 0.0 ): float {
			if ( empty( $from_map ) ) {
				return 0.0;
			}
			$tot_w  = array_sum( $from_map );
			$edge_w = (float) ( $from_map[ $target_id ] ?? 0.0 );
			$adj_e  = max( 0.0, $edge_w - $subtract_weight );
			$adj_t  = max( 0.0, $tot_w - $subtract_weight );
			if ( $adj_e <= 0.0 || $adj_t <= 0.0 ) {
				return 0.0;
			}
			return (float) round( $adj_e / ( $adj_t + 0.5 ), 4 );
		};

		// 2. Build train and time-based holdout datasets without target leakage or serving mismatch.
		$train_data      = array();
		$train_bpr_pairs = array();
		$val_data        = array();
		$holdout_groups  = array();

		foreach ( $train_pairs as $tr ) {
			$from_id  = (int) $tr['from_post_id'];
			$to_id    = (int) $tr['to_post_id'];
			$from_map = $hist_transition_map[ $from_id ] ?? array();

			// Positive example: leave-one-out interaction adjustment (subtract 1.0 unit interaction, not full aggregated edge weight)
			// so repeated transitions preserve non-zero serving-aligned x2 signal without leaking the held-out click.
			$pos_features       = self::extract_features( $to_id, array( array( 'id' => $from_id ) ) );
			$pos_features['x2'] = $compute_x2( $from_map, $to_id, 1.0 );
			$train_data[]       = array(
				'features' => $pos_features,
				'y'        => 1.0,
			);

			// Combine same-pool hard negatives (from related matches) with general negatives for pairwise BPR ranking.
			$pool_negs    = self::get_candidate_pool( array( array( 'id' => $from_id ) ), array( $from_id, $to_id ), 6 );
			$rand_negs    = mlpicks_get_negative_samples( $from_id, $to_id, 3 );
			$negative_ids = array_slice( array_values( array_unique( array_merge( $pool_negs, $rand_negs ) ) ), 0, 5 );

			foreach ( $negative_ids as $neg_id ) {
				$neg_features       = self::extract_features( $neg_id, array( array( 'id' => $from_id ) ) );
				$neg_features['x2'] = $compute_x2( $from_map, (int) $neg_id, 0.0 );
				$train_data[]       = array(
					'features' => $neg_features,
					'y'        => 0.0,
				);
				$train_bpr_pairs[]  = array(
					'pos' => $pos_features,
					'neg' => $neg_features,
				);
			}
		}

		foreach ( $holdout_pairs as $tr ) {
			$from_id  = (int) $tr['from_post_id'];
			$to_id    = (int) $tr['to_post_id'];
			$from_map = $hist_transition_map[ $from_id ] ?? array();

			// Holdout evaluation uses ONLY pre-holdout historical transitions for x2 (matches serving without leakage).
			$pos_features       = self::extract_features( $to_id, array( array( 'id' => $from_id ) ) );
			$pos_features['x2'] = $compute_x2( $from_map, $to_id, 0.0 );

			$pos_sample = array(
				'features' => $pos_features,
				'y'        => 1.0,
			);
			$val_data[] = $pos_sample;

			$group        = array( $pos_sample );
			$negative_ids = mlpicks_get_negative_samples( $from_id, $to_id, 7 );
			foreach ( $negative_ids as $neg_id ) {
				$neg_features       = self::extract_features( $neg_id, array( array( 'id' => $from_id ) ) );
				$neg_features['x2'] = $compute_x2( $from_map, (int) $neg_id, 0.0 );
				$neg_sample         = array(
					'features' => $neg_features,
					'y'        => 0.0,
				);
				$val_data[]         = $neg_sample;
				$group[]            = $neg_sample;
			}
			$holdout_groups[] = $group;
		}

		$n_samples  = count( $train_data ) + count( $val_data );
		$train_size = count( $train_data );
		if ( $train_size < 16 || empty( $val_data ) ) {
			return array(
				'success'       => false,
				'reason'        => 'insufficient_valid_samples',
				'final_loss'    => 0.0,
				'samples_count' => $n_samples,
				'weights'       => self::get_model_weights(),
			);
		}

		// Evaluate log-loss and serving-pool top-4 ranking quality on the time-based holdout for any weight vector.
		$pool_eval_pairs = array_slice( $holdout_pairs, 0, 20 );
		$precomputed_pools = array();
		foreach ( $pool_eval_pairs as $idx => $tr ) {
			$f_id = (int) $tr['from_post_id'];
			$t_id = (int) $tr['to_post_id'];
			$h    = array( array( 'id' => $f_id, 'time' => time() ) );
			$pool = self::get_candidate_pool( $h, array( $f_id ), 100 );
			if ( empty( $pool ) ) {
				continue;
			}
			$centroid      = self::compute_visitor_centroid( $h );
			$history_terms = self::get_history_terms( $h );
			$vector_cache  = self::batch_get_post_vectors( $pool );
			$from_map      = $hist_transition_map[ $f_id ] ?? array();
			$cand_feats    = array();
			foreach ( $pool as $cid ) {
				$feat       = self::extract_features( (int) $cid, $h, $centroid, null, $history_terms, $vector_cache );
				$feat['x2'] = $compute_x2( $from_map, (int) $cid, 0.0 );
				$cand_feats[ (int) $cid ] = $feat;
			}
			$precomputed_pools[] = array(
				'target'     => $t_id,
				'cand_feats' => $cand_feats,
			);
		}

		$eval_holdout = static function ( array $w ) use ( $val_data, $holdout_groups, $precomputed_pools ): array {
			$loss = 0.0;
			foreach ( $val_data as $sample ) {
				$pred      = self::predict_score( $sample['features'], $w );
				$p_clamped = min( 0.9999, max( 0.0001, $pred ) );
				$y         = (float) $sample['y'];
				$loss     -= ( $y * log( $p_clamped ) ) + ( ( 1.0 - $y ) * log( 1.0 - $p_clamped ) );
			}
			$loss = $loss / count( $val_data );

			$mrr4_sum = 0.0;
			$hit4_sum = 0.0;
			if ( ! empty( $precomputed_pools ) ) {
				foreach ( $precomputed_pools as $pq ) {
					$scores = array();
					foreach ( $pq['cand_feats'] as $cid => $feat ) {
						$scores[ $cid ] = self::predict_score( $feat, $w );
					}
					arsort( $scores, SORT_NUMERIC );
					$top4 = array_slice( array_keys( $scores ), 0, 4 );
					foreach ( $top4 as $rank => $cid ) {
						if ( (int) $cid === (int) $pq['target'] ) {
							$hit4_sum += 1.0;
							$mrr4_sum += 1.0 / ( $rank + 1 );
							break;
						}
					}
				}
				$g_cnt = count( $precomputed_pools );
			} else {
				foreach ( $holdout_groups as $group ) {
					$scored = array();
					foreach ( $group as $idx => $sample ) {
						$scored[] = array(
							'score' => self::predict_score( $sample['features'], $w ),
							'y'     => (float) $sample['y'],
							'idx'   => $idx,
						);
					}
					usort(
						$scored,
						static function ( array $a, array $b ): int {
							if ( $a['score'] !== $b['score'] ) {
								return $b['score'] <=> $a['score'];
							}
							return $a['idx'] <=> $b['idx'];
						}
					);
					$top4 = array_slice( $scored, 0, 4 );
					foreach ( $top4 as $rank => $entry ) {
						if ( $entry['y'] > 0.5 ) {
							$hit4_sum += 1.0;
							$mrr4_sum += 1.0 / ( $rank + 1 );
							break;
						}
					}
				}
				$g_cnt = max( 1, count( $holdout_groups ) );
			}
			return array(
				'loss' => $loss,
				'hit4' => $hit4_sum / $g_cnt,
				'mrr4' => $mrr4_sum / $g_cnt,
			);
		};

		$default_weights = self::DEFAULT_WEIGHTS;
		$active_weights  = self::get_model_weights();
		$default_eval    = $eval_holdout( $default_weights );
		$active_eval     = $eval_holdout( $active_weights );
		$baseline_val_loss = min( $default_eval['loss'], $active_eval['loss'] );

		// 3. Initialize candidate weights from active model.
		$weights = $active_weights;
		$w0      = $weights['w0'];
		$w1      = $weights['w1'];
		$w2      = $weights['w2'];
		$w3      = $weights['w3'];
		$w4      = $weights['w4'];
		$w5      = $weights['w5'];

		$final_loss = 0.0;

		// 4. Hybrid Mini-batch SGD: Pairwise BPR ranking loss on (pos, neg) pairs + light pointwise bias calibration.
		for ( $epoch = 0; $epoch < $epochs; $epoch++ ) {
			shuffle( $train_bpr_pairs );
			shuffle( $train_data );

			$epoch_loss = 0.0;
			$bpr_batches = array_chunk( $train_bpr_pairs, max( 1, $batch_size ) );

			foreach ( $bpr_batches as $batch ) {
				$grad_w1 = 0.0;
				$grad_w2 = 0.0;
				$grad_w3 = 0.0;
				$grad_w4 = 0.0;
				$grad_w5 = 0.0;
				$b_size  = count( $batch );

				foreach ( $batch as $pair ) {
					$pf = $pair['pos'];
					$nf = $pair['neg'];

					$dx1 = (float) $pf['x1'] - (float) $nf['x1'];
					$dx2 = (float) $pf['x2'] - (float) $nf['x2'];
					$dx3 = (float) $pf['x3'] - (float) $nf['x3'];
					$dx4 = (float) ( $pf['x4'] ?? 0.0 ) - (float) ( $nf['x4'] ?? 0.0 );
					$dx5 = (float) ( $pf['x5'] ?? 0.0 ) - (float) ( $nf['x5'] ?? 0.0 );

					$margin = ( $w1 * $dx1 ) + ( $w2 * $dx2 ) + ( $w3 * $dx3 ) + ( $w4 * $dx4 ) + ( $w5 * $dx5 );
					$prob   = self::sigmoid( $margin );
					$err    = $prob - 1.0; // gradient of -ln(sigmoid(margin)) w.r.t. margin

					$grad_w1 += $err * $dx1;
					$grad_w2 += $err * $dx2;
					$grad_w3 += $err * $dx3;
					$grad_w4 += $err * $dx4;
					$grad_w5 += $err * $dx5;

					$p_clamped   = min( 0.9999, max( 0.0001, $prob ) );
					$epoch_loss -= log( $p_clamped );
				}

				$w1 = max( 0.0, $w1 - $learning_rate * ( ( $grad_w1 / $b_size ) + ( $lambda * $w1 ) ) );
				$w2 = max( 0.0, $w2 - $learning_rate * ( ( $grad_w2 / $b_size ) + ( $lambda * $w2 ) ) );
				$w3 = max( 0.0, $w3 - $learning_rate * ( ( $grad_w3 / $b_size ) + ( $lambda * $w3 ) ) );
				$w4 = max( 0.0, $w4 - $learning_rate * ( ( $grad_w4 / $b_size ) + ( $lambda * $w4 ) ) );
				$w5 = max( 0.0, $w5 - $learning_rate * ( ( $grad_w5 / $b_size ) + ( $lambda * $w5 ) ) );
			}

			// Lightly calibrate bias w0 using pointwise predictions while keeping ranking weights intact.
			$pt_batches = array_chunk( $train_data, max( 1, $batch_size ) );
			foreach ( $pt_batches as $pt_batch ) {
				$grad_w0 = 0.0;
				$pt_size = count( $pt_batch );
				foreach ( $pt_batch as $sample ) {
					$pred     = self::predict_score(
						$sample['features'],
						array(
							'w0' => $w0,
							'w1' => $w1,
							'w2' => $w2,
							'w3' => $w3,
							'w4' => $w4,
							'w5' => $w5,
						)
					);
					$grad_w0 += ( $pred - (float) $sample['y'] );
				}
				$w0 -= ( 0.5 * $learning_rate ) * ( $grad_w0 / $pt_size );
			}

			$l2_penalty = 0.5 * $lambda * ( ( $w1 * $w1 ) + ( $w2 * $w2 ) + ( $w3 * $w3 ) + ( $w4 * $w4 ) + ( $w5 * $w5 ) );
			$final_loss = ( $epoch_loss / max( 1, count( $train_bpr_pairs ) ) ) + $l2_penalty;
		}

		$updated_weights = array(
			'w0' => round( $w0, 4 ),
			'w1' => round( $w1, 4 ),
			'w2' => round( $w2, 4 ),
			'w3' => round( $w3, 4 ),
			'w4' => round( $w4, 4 ),
			'w5' => round( $w5, 4 ),
		);

		// Compute time-based holdout metrics for candidate weights and compare against both default and active models.
		$candidate_eval = $eval_holdout( $updated_weights );
		$val_loss       = $candidate_eval['loss'];

		// Keep active weights unless candidate shows measurable improvement over BOTH default and active models
		// without degrading top-4 ranking quality.
		$best_baseline_loss = min( $default_eval['loss'], $active_eval['loss'] );
		$best_baseline_hit4 = max( $default_eval['hit4'], $active_eval['hit4'] );
		$best_baseline_mrr4 = max( $default_eval['mrr4'], $active_eval['mrr4'] );
		$promoted           = ( $val_loss < ( $best_baseline_loss - 0.0001 ) )
			&& ( $candidate_eval['hit4'] >= ( $best_baseline_hit4 - 1e-6 ) )
			&& ( $candidate_eval['mrr4'] >= ( $best_baseline_mrr4 - 1e-6 ) );

		if ( $promoted ) {
			self::save_model_weights(
				$updated_weights,
				array(
					'final_loss'        => round( $final_loss, 4 ),
					'val_loss'          => round( $val_loss, 4 ),
					'default_val_loss'  => round( $default_eval['loss'], 4 ),
					'active_val_loss'   => round( $active_eval['loss'], 4 ),
					'baseline_val_loss' => round( $best_baseline_loss, 4 ),
					'candidate_mrr4'    => round( $candidate_eval['mrr4'], 4 ),
					'active_mrr4'       => round( $active_eval['mrr4'], 4 ),
					'default_mrr4'      => round( $default_eval['mrr4'], 4 ),
					'samples_count'     => $n_samples,
					'holdout_count'     => count( $holdout_groups ),
					'epochs'            => $epochs,
					'promoted'          => true,
				)
			);
		}

		return array(
			'success'           => true,
			'promoted'          => $promoted,
			'final_loss'        => round( $final_loss, 4 ),
			'val_loss'          => round( $val_loss, 4 ),
			'default_val_loss'  => round( $default_eval['loss'], 4 ),
			'active_val_loss'   => round( $active_eval['loss'], 4 ),
			'baseline_val_loss' => round( $best_baseline_loss, 4 ),
			'default_hit4'      => round( $default_eval['hit4'], 4 ),
			'active_hit4'       => round( $active_eval['hit4'], 4 ),
			'candidate_hit4'    => round( $candidate_eval['hit4'], 4 ),
			'default_mrr4'      => round( $default_eval['mrr4'], 4 ),
			'active_mrr4'       => round( $active_eval['mrr4'], 4 ),
			'candidate_mrr4'    => round( $candidate_eval['mrr4'], 4 ),
			'samples_count'     => $n_samples,
			'holdout_count'     => count( $holdout_groups ),
			'weights'           => $promoted ? $updated_weights : $active_weights,
		);
	}

	/**
	 * Compute personalized recommendations based on visitor history tier.
	 *
	 * @param array<int, array{id: int, time?: int}> $history     Visitor reading history.
	 * @param int                                    $count       Desired suggestion count (1 to 12).
	 * @param int[]                                  $exclude_ids Additional post IDs to exclude.
	 * @return array{tier: string, posts: array<int, array<string, mixed>>} Recommended items.
	 */
	public static function get_recommendations( array $history = array(), int $count = 4, array $exclude_ids = array() ): array {
		$count = max( 1, min( 12, absint( $count ) ) );

		// Clean history and gather exclude list.
		$clean_history = array();
		$history_ids   = array();
		if ( ! empty( $history ) && is_array( $history ) ) {
			foreach ( $history as $h ) {
				$hid = absint( $h['id'] ?? 0 );
				if ( $hid > 0 ) {
					$clean_history[] = array(
						'id'   => $hid,
						'time' => absint( $h['time'] ?? time() ),
					);
					$history_ids[]   = $hid;
				}
			}
		}

		$all_excluded = array_values( array_unique( array_merge( $exclude_ids, $history_ids ) ) );
		$tier_name    = 'tier_0_cold_start';

		// Tier 0: Zero history (fresh visitor or no consent) -> category-first most-read or published posts.
		if ( empty( $clean_history ) ) {
			$post_ids = self::get_cold_start_post_ids( $count, $exclude_ids );
			$items    = array();
			foreach ( $post_ids as $pid ) {
				$item = self::build_card_data( $pid, 0.5 );
				if ( $item ) {
					$items[] = $item;
				}
			}
			return array(
				'tier'  => 'tier_0_cold_start',
				'posts' => $items,
			);
		}

		$tier_name = count( $clean_history ) === 1 ? 'tier_1_single_history' : 'tier_2_centroid_profile';

		// Gather Candidate Pool (up to 100 posts to guarantee < 25ms response).
		$candidates = self::get_candidate_pool( $clean_history, $all_excluded, 100 );
		if ( empty( $candidates ) ) {
			// Fallback to cold-start pool if candidate pool is empty.
			$post_ids = self::get_cold_start_post_ids( $count, $exclude_ids );
			$items    = array();
			foreach ( $post_ids as $pid ) {
				$item = self::build_card_data( $pid, 0.5 );
				if ( $item ) {
					$items[] = $item;
				}
			}
			return array(
				'tier'  => $tier_name,
				'posts' => $items,
			);
		}

		// Compute centroid once for all candidates.
		$centroid = self::compute_visitor_centroid( $clean_history );
		$weights  = self::get_model_weights();

		// Prime post cache and taxonomy term cache for all candidates in 1 single query.
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $candidates, false, true );
		}

		// Precompute reader history terms once (loop-invariant hoisting).
		$history_terms = self::get_history_terms( $clean_history );

		// Batch load vectors for all candidates in 1 single query.
		$vector_cache = self::batch_get_post_vectors( $candidates );

		$scored = array();
		foreach ( $candidates as $cid ) {
			$features       = self::extract_features( $cid, $clean_history, $centroid, null, $history_terms, $vector_cache );
			$score          = self::predict_score( $features, $weights );
			$scored[ $cid ] = $score;
		}

		arsort( $scored, SORT_NUMERIC );
		$sorted_ids = array_keys( $scored );

		// MMR (Maximal Marginal Relevance) diversity re-ranking over the top 24 candidates using cached vectors.
		$mmr_lambda = (float) apply_filters( 'mlpicks_mmr_lambda', 0.85 );
		$mmr_lambda = min( 1.0, max( 0.5, $mmr_lambda ) );
		$mmr_pool   = array_slice( $sorted_ids, 0, min( 24, count( $sorted_ids ) ) );
		$top_ids    = array();

		if ( ! empty( $mmr_pool ) ) {
			$top_ids[] = array_shift( $mmr_pool );
			while ( count( $top_ids ) < $count && ! empty( $mmr_pool ) ) {
				$best_idx = 0;
				$best_mmr = -INF;
				foreach ( $mmr_pool as $idx => $cid ) {
					$rel     = (float) $scored[ $cid ];
					$max_sim = 0.0;
					$c_vec   = $vector_cache[ $cid ] ?? null;
					if ( ! empty( $c_vec ) ) {
						foreach ( $top_ids as $sel_id ) {
							$s_vec = $vector_cache[ $sel_id ] ?? null;
							if ( ! empty( $s_vec ) ) {
								$sim = (float) mlpicks_vector_cosine_similarity( $c_vec, $s_vec );
								if ( $sim > $max_sim ) {
									$max_sim = $sim;
								}
							}
						}
					}
					$mmr_val = ( $mmr_lambda * $rel ) - ( ( 1.0 - $mmr_lambda ) * $max_sim );
					if ( $mmr_val > $best_mmr ) {
						$best_mmr = $mmr_val;
						$best_idx = $idx;
					}
				}
				$top_ids[] = $mmr_pool[ $best_idx ];
				array_splice( $mmr_pool, $best_idx, 1 );
			}
		}

		// Epsilon-Greedy Exploration (10% exploration chance on the last slot for cold-start / discovery).
		if ( $count >= 3 && count( $sorted_ids ) > $count && wp_rand( 1, 100 ) <= 10 ) {
			// Find an unexplored/fresh candidate from the pool that isn't already in top_ids.
			$pool_candidates = array_slice( $sorted_ids, $count, 20 );
			if ( ! empty( $pool_candidates ) ) {
				$explore_idx           = wp_rand( 0, count( $pool_candidates ) - 1 );
				$top_ids[ $count - 1 ] = $pool_candidates[ $explore_idx ];
			}
		}

		$items = array();
		foreach ( $top_ids as $pid ) {
			$item = self::build_card_data( $pid, $scored[ $pid ] );
			if ( $item ) {
				$items[] = $item;
			}
		}

		return array(
			'tier'  => $tier_name,
			'posts' => $items,
		);
	}

	/**
	 * Precompute unique taxonomy term IDs (categories + tags) from visitor history.
	 *
	 * @param array $history Visitor history items.
	 * @return int[] Unique term IDs.
	 */
	public static function get_history_terms( array $history ): array {
		if ( empty( $history ) ) {
			return array();
		}
		$history_post_ids = array_slice( array_map( 'absint', wp_list_pluck( $history, 'id' ) ), 0, 5 );
		$terms = array();
		foreach ( $history_post_ids as $h_id ) {
			if ( $h_id > 0 ) {
				$h_cats = wp_get_post_categories( $h_id );
				if ( ! empty( $h_cats ) ) {
					$terms = array_merge( $terms, $h_cats );
				}
				$h_tags = wp_get_post_tags( $h_id, array( 'fields' => 'ids' ) );
				if ( ! empty( $h_tags ) && ! is_wp_error( $h_tags ) ) {
					$terms = array_merge( $terms, $h_tags );
				}
			}
		}
		return array_values( array_unique( array_map( 'intval', $terms ) ) );
	}

	/**
	 * Batch load content vectors for multiple posts in a single database query.
	 *
	 * @param int[] $post_ids Array of post IDs.
	 * @return array<int, array{terms: array<string, float>, norm: float}> Post vectors mapped by post ID.
	 */
	public static function batch_get_post_vectors( array $post_ids ): array {
		if ( empty( $post_ids ) ) {
			return array();
		}
		global $wpdb;
		$table     = $wpdb->prefix . 'mlpicks_vectors';
		$clean_ids = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
		if ( empty( $clean_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $clean_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders cannot be dynamically prepared.
		$sql = $wpdb->prepare(
			"SELECT post_id, terms_json, norm FROM {$table} WHERE post_id IN ({$placeholders})",
			...$clean_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows    = $wpdb->get_results( $sql );
		$vectors = array();
		if ( ! empty( $rows ) ) {
			foreach ( $rows as $row ) {
				$terms = json_decode( (string) $row->terms_json, true );
				$vectors[ (int) $row->post_id ] = array(
					'terms' => is_array( $terms ) ? $terms : array(),
					'norm'  => (float) $row->norm,
				);
			}
		}
		return $vectors;
	}

	/**
	 * Retrieve cold-start fallback post IDs prioritizing the current post's category.
	 *
	 * @param int   $count       Desired suggestion count.
	 * @param int[] $exclude_ids Post IDs to exclude.
	 * @return int[] Post IDs.
	 */
	public static function get_cold_start_post_ids( int $count, array $exclude_ids = array() ): array {
		$current_pid  = ! empty( $exclude_ids ) ? (int) $exclude_ids[0] : 0;
		$current_cats = $current_pid > 0 ? wp_get_post_categories( $current_pid ) : array();

		$picked = array();

		// 1. Most-read posts in the same category as the current post.
		if ( ! empty( $current_cats ) ) {
			$cat_read = MLPicks_Display::get_most_read_post_ids( 30, $count, $current_cats, $exclude_ids );
			$picked   = array_merge( $picked, $cat_read );
		}

		// 2. Published posts in the same category (preserves topical relevance on sites with few recorded views).
		if ( count( $picked ) < $count && ! empty( $current_cats ) ) {
			$needed        = $count - count( $picked );
			$settings      = mlpicks_get_settings();
			$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();
			$valid_cats    = array_diff( $current_cats, $excluded_cats );
			if ( ! empty( $valid_cats ) ) {
				$recent = get_posts(
					array(
						'post_type'        => mlpicks_get_enabled_post_types(),
						'post_status'      => 'publish',
						'posts_per_page'   => $needed,
						'category__in'     => $valid_cats,
						// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Exclude current post and already-picked candidate IDs.
						'exclude'          => array_merge( $exclude_ids, $picked ),
						'orderby'          => 'date',
						'order'            => 'DESC',
						'suppress_filters' => false,
					)
				);
				foreach ( $recent as $rp ) {
					if ( mlpicks_is_suggestable_post( $rp->ID ) ) {
						$picked[] = (int) $rp->ID;
					}
				}
			}
		}

		// 3. Fallback to site-wide most-read only if category has no other posts.
		if ( empty( $picked ) ) {
			$default_cat = (int) get_option( 'default_category' );
			$site_read   = MLPicks_Display::get_most_read_post_ids( 30, $count, array(), $exclude_ids );
			$picked      = array_merge( $picked, $site_read );
		}

		return array_slice( array_values( array_unique( $picked ) ), 0, $count );
	}

	/**
	 * Retrieve candidate post IDs for ML scoring.
	 *
	 * @param array<int, array{id: int, time?: int}> $history      Visitor history.
	 * @param int[]                                  $excluded_ids Excluded IDs.
	 * @param int                                    $limit        Maximum candidates.
	 * @return int[] Candidate post IDs.
	 */
	public static function get_candidate_pool( array $history, array $excluded_ids, int $limit = 100 ): array {
		global $wpdb;
		$table_related = $wpdb->prefix . 'mlpicks_related';
		$table_trans   = $wpdb->prefix . 'mlpicks_transitions';

		$candidate_ids = array();

		// Normalize visitor history once: unique IDs, valid positive integers, clamp future timestamps, sort descending.
		$now           = time();
		$clean_history = array();
		$seen_hids     = array();
		foreach ( $history as $h_item ) {
			if ( ! is_array( $h_item ) || empty( $h_item['id'] ) ) {
				continue;
			}
			$hid = absint( $h_item['id'] );
			if ( $hid <= 0 || isset( $seen_hids[ $hid ] ) ) {
				continue;
			}
			$seen_hids[ $hid ] = true;
			$htime             = isset( $h_item['time'] ) ? min( $now, (int) $h_item['time'] ) : $now;
			$clean_history[]   = array(
				'id'   => $hid,
				'time' => $htime,
			);
		}
		usort(
			$clean_history,
			static function ( $a, $b ) {
				return $b['time'] <=> $a['time'];
			}
		);
		$history_ids = wp_list_pluck( $clean_history, 'id' );

		// 1. Related matches from precomputed related table for history posts (ordered by match score descending).
		if ( ! empty( $history_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $history_ids ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$sql = $wpdb->prepare(
				"SELECT related_post_id FROM {$table_related} WHERE post_id IN ({$placeholders}) ORDER BY score DESC LIMIT 50",
				...$history_ids
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rel = $wpdb->get_col( $sql );
			if ( ! empty( $rel ) ) {
				$candidate_ids = array_merge( $candidate_ids, array_map( 'intval', $rel ) );
			}
		}

		// 2. Add observed transitions from most recent post (ordered by transition weight descending).
		if ( ! empty( $history_ids ) ) {
			$last_id = (int) $history_ids[0];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$trans = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT to_post_id FROM %i WHERE from_post_id = %d ORDER BY weight DESC LIMIT 20',
					$table_trans,
					$last_id
				)
			);
			if ( ! empty( $trans ) ) {
				$candidate_ids = array_merge( $candidate_ids, array_map( 'intval', $trans ) );
			}
		}

		// Exclude explicit exclusions and history posts so previously read articles are not re-suggested.
		$excluded_set = array_flip( array_map( 'intval', array_merge( $excluded_ids, $history_ids ) ) );
		$filtered     = array();

		foreach ( $candidate_ids as $cid ) {
			$cid = (int) $cid;
			if ( isset( $excluded_set[ $cid ] ) ) {
				continue;
			}
			if ( ! mlpicks_is_suggestable_post( $cid ) ) {
				continue;
			}
			$filtered[]           = $cid;
			$excluded_set[ $cid ] = true;
			if ( count( $filtered ) >= $limit ) {
				break;
			}
		}

		// 3. Top up after filtering if candidate pool is still smaller than needed.
		if ( count( $filtered ) < $limit ) {
			$needed    = $limit - count( $filtered );
			$cold_pool = self::get_cold_start_post_ids( $needed, array_keys( $excluded_set ) );
			if ( ! empty( $cold_pool ) ) {
				foreach ( $cold_pool as $c_id ) {
					$c_id = (int) $c_id;
					if ( ! isset( $excluded_set[ $c_id ] ) && mlpicks_is_suggestable_post( $c_id ) ) {
						$filtered[]           = $c_id;
						$excluded_set[ $c_id ] = true;
						if ( count( $filtered ) >= $limit ) {
							break;
						}
					}
				}
			}
		}

		return array_values( array_unique( $filtered ) );
	}

	/**
	 * Build card payload data for API and rendering.
	 *
	 * @param int   $post_id Post ID.
	 * @param float $score   ML score.
	 * @return array<string, mixed>|null Card data array.
	 */
	public static function build_card_data( int $post_id, float $score = 0.0 ): ?array {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return null;
		}

		$title     = get_the_title( $post_id );
		$permalink = get_permalink( $post_id );
		$thumb_url = '';
		if ( class_exists( 'MLPicks_Display' ) && method_exists( 'MLPicks_Display', 'get_post_thumbnail_url' ) ) {
			$thumb_url = MLPicks_Display::get_post_thumbnail_url( $post_id, 'medium' );
		} elseif ( has_post_thumbnail( $post_id ) ) {
			$img = wp_get_attachment_image_src( get_post_thumbnail_id( $post_id ), 'medium' );
			if ( ! empty( $img[0] ) ) {
				$thumb_url = $img[0];
			}
		}

		$excerpt     = '';
		$raw_content = get_post_field( 'post_content', $post_id );
		$clean_text  = wp_strip_all_tags( strip_shortcodes( (string) $raw_content ) );
		if ( '' !== $clean_text ) {
			$excerpt = wp_trim_words( $clean_text, 14, '...' );
		}

		return array(
			'id'        => $post_id,
			'title'     => $title,
			'url'       => $permalink,
			'thumb_url' => $thumb_url,
			'excerpt'   => $excerpt,
			'score'     => round( $score, 4 ),
		);
	}

	/**
	 * Determine leaf category IDs for a post (categories that have no child within the post's assigned categories).
	 *
	 * @param int $post_id Post ID.
	 * @return int[] Array of leaf category IDs.
	 */
	public static function get_post_leaf_categories( int $post_id ): array {
		$cats = wp_get_post_categories( $post_id );
		if ( empty( $cats ) ) {
			return array();
		}
		if ( 1 === count( $cats ) ) {
			return array_map( 'intval', $cats );
		}

		$parent_ids = array();
		foreach ( $cats as $cat_id ) {
			$cat_obj = get_category( $cat_id );
			if ( $cat_obj && $cat_obj->parent > 0 && in_array( (int) $cat_obj->parent, $cats, true ) ) {
				$parent_ids[] = (int) $cat_obj->parent;
			}
		}

		$leaf_ids = array_diff( $cats, array_unique( $parent_ids ) );
		return array_values( array_map( 'intval', $leaf_ids ) );
	}

	/**
	 * Extract comparison feature vector (c1, c2, c3, c4, c5 in [0.0, 1.0]) for a candidate competitor.
	 *
	 * Features include c1: Title Blueprint & Entity Symmetry, c2: Mutual Reciprocity, c3: Heading Parity, c4: Leaf Taxonomy, c5: Meta Equivalence.
	 *
	 * @param int    $source_id    Source post ID.
	 * @param int    $candidate_id Candidate post ID.
	 * @param string $meta_key     Optional custom meta key for spec comparison.
	 * @return array{c1: float, c2: float, c3: float, c4: float, c5: float} Normalized features.
	 */
	public static function extract_comparison_features( int $source_id, int $candidate_id, string $meta_key = '' ): array {
		$s_post = get_post( $source_id );
		$c_post = get_post( $candidate_id );
		if ( ! $s_post || ! $c_post ) {
			return array(
				'c1' => 0.0,
				'c2' => 0.0,
				'c3' => 0.0,
				'c4' => 0.0,
				'c5' => 0.0,
			);
		}

		$stop_words = array(
			'the',
			'a',
			'an',
			'and',
			'or',
			'in',
			'on',
			'at',
			'to',
			'for',
			'of',
			'with',
			'by',
			'from',
			'is',
			'are',
			'was',
			'were',
			'about',
			'as',
			'into',
			'like',
			'through',
			'after',
			'over',
			'between',
			'out',
			'against',
			'during',
		);

		// 1. Feature c1: Title Blueprint & Entity Symmetry.
		$clean_s  = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower( wp_strip_all_tags( (string) $s_post->post_title ), 'UTF-8' ) );
		$clean_c  = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower( wp_strip_all_tags( (string) $c_post->post_title ), 'UTF-8' ) );
		$words_s  = array_values( array_filter( explode( ' ', (string) $clean_s ) ) );
		$words_c  = array_values( array_filter( explode( ' ', (string) $clean_c ) ) );
		$tokens_s = array_diff( $words_s, $stop_words );
		$tokens_c = array_diff( $words_c, $stop_words );

		$union         = count( array_unique( array_merge( $tokens_s, $tokens_c ) ) );
		$inter         = count( array_intersect( $tokens_s, $tokens_c ) );
		$token_jaccard = $union > 0 ? ( (float) $inter / (float) $union ) : 0.0;

		$wc_s     = count( $words_s );
		$wc_c     = count( $words_c );
		$wc_ratio = ( $wc_s > 0 && $wc_c > 0 ) ? ( (float) min( $wc_s, $wc_c ) / (float) max( $wc_s, $wc_c ) ) : 0.0;

		$has_guide_s   = preg_match( '/\b(how to|guide|tips|tutorial|why|top\s*\d+|best|roundup|ways\s*to)\b/i', $s_post->post_title );
		$has_guide_c   = preg_match( '/\b(how to|guide|tips|tutorial|why|top\s*\d+|best|roundup|ways\s*to)\b/i', $c_post->post_title );
		$guide_penalty = ( (bool) $has_guide_s !== (bool) $has_guide_c ) ? 0.35 : 1.0;

		$has_num_s   = preg_match( '/\d+/', $s_post->post_title );
		$has_num_c   = preg_match( '/\d+/', $c_post->post_title );
		$model_bonus = ( (bool) $has_num_s && (bool) $has_num_c ) ? 0.2 : 0.0;

		$c1 = ( ( 0.5 * $token_jaccard ) + ( 0.3 * $wc_ratio ) + ( 0.2 * $model_bonus ) ) * $guide_penalty;

		// 2. Feature c2: Mutual Reciprocity Score (A <-> B).
		global $wpdb;
		$table_rel = $wpdb->prefix . 'mlpicks_related';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$score_ab = (float) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT score FROM %i WHERE post_id = %d AND related_post_id = %d',
				$table_rel,
				$source_id,
				$candidate_id
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$score_ba = (float) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT score FROM %i WHERE post_id = %d AND related_post_id = %d',
				$table_rel,
				$candidate_id,
				$source_id
			)
		);

		if ( $score_ab > 0.0 && $score_ba > 0.0 ) {
			$c2 = (float) sqrt( min( 1.0, $score_ab ) * min( 1.0, $score_ba ) );
		} elseif ( $score_ab > 0.0 ) {
			$c2 = (float) ( 0.4 * min( 1.0, $score_ab ) );
		} else {
			$v_s = mlpicks_get_post_vector( $source_id );
			$v_c = mlpicks_get_post_vector( $candidate_id );
			$c2  = ( ! empty( $v_s ) && ! empty( $v_c ) ) ? (float) ( 0.5 * mlpicks_vector_cosine_similarity( $v_s, $v_c ) ) : 0.0;
		}

		// 3. Feature c3: Document & Heading Structure Parity.
		$len_s   = max( 1, mb_strlen( wp_strip_all_tags( (string) $s_post->post_content ) ) );
		$len_c   = max( 1, mb_strlen( wp_strip_all_tags( (string) $c_post->post_content ) ) );
		$l_ratio = (float) min( $len_s, $len_c ) / (float) max( $len_s, $len_c );

		preg_match_all( '/<h[23][^>]*>(.*?)<\/h[23]>/is', (string) $s_post->post_content, $m_s );
		preg_match_all( '/<h[23][^>]*>(.*?)<\/h[23]>/is', (string) $c_post->post_content, $m_c );
		$h_text_s = implode( ' ', ! empty( $m_s[1] ) && is_array( $m_s[1] ) ? $m_s[1] : array() );
		$h_text_c = implode( ' ', ! empty( $m_c[1] ) && is_array( $m_c[1] ) ? $m_c[1] : array() );

		if ( '' !== $h_text_s && '' !== $h_text_c ) {
			$clean_hs   = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower( wp_strip_all_tags( $h_text_s ), 'UTF-8' ) );
			$clean_hc   = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower( wp_strip_all_tags( $h_text_c ), 'UTF-8' ) );
			$h_tokens_s = array_unique( array_diff( array_filter( explode( ' ', (string) $clean_hs ) ), $stop_words ) );
			$h_tokens_c = array_unique( array_diff( array_filter( explode( ' ', (string) $clean_hc ) ), $stop_words ) );
			$h_union    = count( array_unique( array_merge( $h_tokens_s, $h_tokens_c ) ) );
			$h_inter    = count( array_intersect( $h_tokens_s, $h_tokens_c ) );
			$h_sim      = $h_union > 0 ? ( (float) $h_inter / (float) $h_union ) : 0.5;
		} elseif ( '' === $h_text_s && '' === $h_text_c ) {
			$h_sim = 0.8;
		} else {
			$h_sim = 0.2;
		}
		$c3 = (float) ( ( 0.4 * $l_ratio ) + ( 0.6 * $h_sim ) );

		// 4. Feature c4: Leaf-Level Taxonomy & Narrow Tag Proximity.
		$leaf_s    = self::get_post_leaf_categories( $source_id );
		$leaf_c    = self::get_post_leaf_categories( $candidate_id );
		$leaf_diff = array_intersect( $leaf_s, $leaf_c );
		if ( ! empty( $leaf_diff ) ) {
			$cat_score = 1.0;
		} else {
			$cats_s    = wp_get_post_categories( $source_id );
			$cats_c    = wp_get_post_categories( $candidate_id );
			$cat_score = ! empty( array_intersect( $cats_s, $cats_c ) ) ? 0.35 : 0.0;
		}

		$tags_s    = wp_get_post_tags( $source_id, array( 'fields' => 'ids' ) );
		$tags_c    = wp_get_post_tags( $candidate_id, array( 'fields' => 'ids' ) );
		$tags_s    = ! is_wp_error( $tags_s ) && is_array( $tags_s ) ? $tags_s : array();
		$tags_c    = ! is_wp_error( $tags_c ) && is_array( $tags_c ) ? $tags_c : array();
		$tag_union = count( array_unique( array_merge( $tags_s, $tags_c ) ) );
		$tag_inter = count( array_intersect( $tags_s, $tags_c ) );
		$tag_score = $tag_union > 0 ? ( (float) $tag_inter / (float) $tag_union ) : 0.0;

		$c4 = (float) ( ( 0.65 * $cat_score ) + ( 0.35 * $tag_score ) );

		// 5. Feature c5: Metadata & Attribute Equivalence (enforces administrator allowlist).
		$allowed_meta_key = ( '' !== $meta_key && function_exists( 'mlpicks_is_allowed_comparison_meta_key' ) && mlpicks_is_allowed_comparison_meta_key( $meta_key ) ) ? $meta_key : '';
		if ( '' !== $allowed_meta_key ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Specific attribute lookup for 1-on-1 comparison.
			$meta_s = get_post_meta( $source_id, $allowed_meta_key, true );
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Specific attribute lookup for 1-on-1 comparison.
			$meta_c = get_post_meta( $candidate_id, $allowed_meta_key, true );
			if ( '' !== $meta_s && '' !== $meta_c ) {
				if ( is_numeric( $meta_s ) && is_numeric( $meta_c ) ) {
					$v_s = (float) $meta_s;
					$v_c = (float) $meta_c;
					$max = max( abs( $v_s ), abs( $v_c ), 1.0 );
					$c5  = (float) max( 0.0, 1.0 - ( abs( $v_s - $v_c ) / $max ) );
				} else {
					$c5 = ( mb_strtolower( trim( (string) $meta_s ) ) === mb_strtolower( trim( (string) $meta_c ) ) ) ? 1.0 : 0.6;
				}
			} else {
				$c5 = 0.0;
			}
		} else {
			$c5 = 0.0;
			if ( has_post_thumbnail( $source_id ) && has_post_thumbnail( $candidate_id ) ) {
				$c5 += 0.5;
			}
			if ( get_post_type( $source_id ) === get_post_type( $candidate_id ) ) {
				$c5 += 0.5;
			}
		}

		return array(
			'c1' => round( min( 1.0, max( 0.0, $c1 ) ), 4 ),
			'c2' => round( min( 1.0, max( 0.0, $c2 ) ), 4 ),
			'c3' => round( min( 1.0, max( 0.0, $c3 ) ), 4 ),
			'c4' => round( min( 1.0, max( 0.0, $c4 ) ), 4 ),
			'c5' => round( min( 1.0, max( 0.0, $c5 ) ), 4 ),
		);
	}

	/**
	 * Retrieve top comparable competitor post IDs for a source post using ML scoring.
	 *
	 * @param int                  $source_id Source post ID.
	 * @param int                  $count     Number of comparison candidates needed.
	 * @param array<string, mixed> $args      Optional parameters (exclude_ids, excluded_cats, meta_key).
	 * @return int[] Array of competitor post IDs ordered by comparability score descending.
	 */
	public static function get_comparison_candidates( int $source_id, int $count = 2, array $args = array() ): array {
		$source_id = absint( $source_id );
		if ( $source_id <= 0 || $count <= 0 ) {
			return array();
		}

		$raw_meta_key  = sanitize_key( (string) ( $args['meta_key'] ?? '' ) );
		$meta_key      = ( '' !== $raw_meta_key && function_exists( 'mlpicks_is_allowed_comparison_meta_key' ) && mlpicks_is_allowed_comparison_meta_key( $raw_meta_key ) )
			? $raw_meta_key
			: '';
		$exclude_ids   = ! empty( $args['exclude_ids'] ) && is_array( $args['exclude_ids'] ) ? array_map( 'intval', $args['exclude_ids'] ) : array();
		$excluded_cats = ! empty( $args['excluded_cats'] ) && is_array( $args['excluded_cats'] ) ? array_map( 'intval', $args['excluded_cats'] ) : array();

		$cache_salt    = (int) get_option( 'mlpicks_discovery_cache_salt', 1 );
		$weights_ver   = (string) get_option( 'mlpicks_comp_weights_version', '1.0' );
		$transient_key = 'mlpicks_cmp_' . $source_id . '_' . $count . '_' . md5( $meta_key . '_' . implode( ',', $exclude_ids ) . '_' . implode( ',', $excluded_cats ) . '_' . $weights_ver . '_' . $cache_salt );

		$cached = get_transient( $transient_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$table_rel   = $wpdb->prefix . 'mlpicks_related';
		$exclude_all = array_unique( array_merge( array( $source_id ), $exclude_ids ) );

		// 1. Gather candidate pool from precomputed related matches.
		$candidates = array();
		if ( ! empty( $exclude_all ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $exclude_all ), '%d' ) );
			$params       = array_merge( array( $source_id ), $exclude_all, array( 25 ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$sql = $wpdb->prepare(
				"SELECT related_post_id FROM {$table_rel} 
				WHERE post_id = %d AND related_post_id NOT IN ({$placeholders}) 
				ORDER BY score DESC LIMIT %d",
				...$params
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rel_cands = $wpdb->get_col( $sql );
			if ( ! empty( $rel_cands ) ) {
				$candidates = array_merge( $candidates, array_map( 'intval', $rel_cands ) );
			}
		}

		// 2. Also gather candidates sharing leaf categories.
		$leaf_cats = self::get_post_leaf_categories( $source_id );
		if ( ! empty( $leaf_cats ) ) {
			$cat_placeholders = implode( ',', array_fill( 0, count( $leaf_cats ), '%d' ) );
			$ex_placeholders  = implode( ',', array_fill( 0, count( $exclude_all ), '%d' ) );
			$cat_params       = array_merge( $leaf_cats, $exclude_all, array( 20 ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$cat_sql = $wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p 
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID 
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id 
				WHERE tt.taxonomy = 'category' AND tt.term_id IN ({$cat_placeholders}) 
				AND p.post_status = 'publish' AND p.post_password = '' 
				AND p.ID NOT IN ({$ex_placeholders}) 
				ORDER BY p.post_date DESC LIMIT %d",
				...$cat_params
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$cat_cands = $wpdb->get_col( $cat_sql );
			if ( ! empty( $cat_cands ) ) {
				$candidates = array_merge( $candidates, array_map( 'intval', $cat_cands ) );
			}
		}

		$candidates = array_values( array_unique( $candidates ) );
		if ( empty( $candidates ) ) {
			return array();
		}

		// 3. Filter candidates for suggestability and excluded categories.
		$valid_cands = array();
		foreach ( $candidates as $cid ) {
			$cid = (int) $cid;
			if ( in_array( $cid, $exclude_all, true ) ) {
				continue;
			}
			if ( ! mlpicks_is_suggestable_post( $cid ) ) {
				continue;
			}
			if ( ! empty( $excluded_cats ) && class_exists( 'MLPicks_Display' ) && MLPicks_Display::is_post_in_excluded_categories( $cid, $excluded_cats ) ) {
				continue;
			}
			$valid_cands[] = $cid;
		}

		if ( empty( $valid_cands ) ) {
			return array();
		}

		// 4. Score each candidate using Logistic Regression on comparison features.
		$min_comp_score = (float) apply_filters( 'mlpicks_min_comparison_score', 0.975, $source_id );
		$min_entity_sym = (float) apply_filters( 'mlpicks_min_comparison_title_symmetry', 0.30, $source_id );

		$scored = array();
		foreach ( $valid_cands as $cand_id ) {
			$features = self::extract_comparison_features( $source_id, $cand_id, $meta_key );
			$score    = self::predict_comparison_score( $features );

			// Filter out roundups and poor entity matches.
			if ( $score >= $min_comp_score && ( $features['c1'] ?? 0.0 ) >= $min_entity_sym ) {
				$scored[ $cand_id ] = $score;
			}
		}

		// Sort descending by score.
		arsort( $scored, SORT_NUMERIC );
		$top_ids = array_slice( array_keys( $scored ), 0, $count );

		// Cache for 12 hours.
		set_transient( $transient_key, $top_ids, 12 * HOUR_IN_SECONDS );

		return $top_ids;
	}
}
