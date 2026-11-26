<?php
/**
 * MLPicks Repeatable ML Benchmark & Evaluation Suite
 *
 * Benchmarks Related, Personalized, and Comparison recommendations on a
 * deterministic 32-post synthetic corpus with chronological transitions
 * (time-based holdout) and measures Top-4 quality, candidate-pool recall,
 * log-loss, and response time (ms).
 *
 * Run:
 *   php tests/benchmark_ml.php
 *
 * @package MLPicks
 */

declare( strict_types=1 );

// ---------------------------------------------------------------------------
// 1. WordPress & DB Stubs
// ---------------------------------------------------------------------------
if ( ! defined( 'ABSPATH' ) )            define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
if ( ! defined( 'WPINC' ) )              define( 'WPINC', 'wp-includes' );
if ( ! defined( 'DAY_IN_SECONDS' ) )     define( 'DAY_IN_SECONDS', 86400 );
if ( ! defined( 'HOUR_IN_SECONDS' ) )    define( 'HOUR_IN_SECONDS', 3600 );
if ( ! defined( 'WEEK_IN_SECONDS' ) )    define( 'WEEK_IN_SECONDS', 604800 );
if ( ! defined( 'MLPICKS_VERSION' ) )    define( 'MLPICKS_VERSION', '2.1.0' );
if ( ! defined( 'MLPICKS_DB_VERSION' ) ) define( 'MLPICKS_DB_VERSION', '1.4' );
if ( ! defined( 'OBJECT' ) )             define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'ARRAY_A' ) )            define( 'ARRAY_A', 'ARRAY_A' );

class WP_Post {
	public int    $ID            = 0;
	public string $post_status   = 'publish';
	public string $post_type     = 'post';
	public string $post_title    = '';
	public string $post_password = '';
	public string $post_content  = '';
	public string $post_excerpt  = '';
	public string $post_date     = '';
	public string $post_date_gmt = '';
	public int    $post_author   = 1;

	public function __construct( array $props = [] ) {
		foreach ( $props as $k => $v ) {
			$this->$k = $v;
		}
	}
}

class WP_Error {}
class WP_Query {
	public array $posts = [];
	public function __construct( array $args = [] ) {
		$args['fields'] = 'ids';
		$this->posts    = get_posts( $args );
	}
}
class WP_REST_Request {}
class WP_REST_Response {
	public function __construct( $data = null, int $status = 200 ) {}
}

$_bench_posts       = [];
$_bench_post_cats   = [];
$_bench_post_tags   = [];
$_bench_post_meta   = [];
$_bench_terms       = [];
$_bench_options     = [
	'default_category'              => 1,
	'mlpicks_settings'              => [
		'enabled_post_types'       => [ 'post' ],
		'excluded_categories'      => [],
		'excluded_post_ids'        => [],
		'exclude_uncategorized'    => false,
		'comparison_meta_keys'     => 'price,rating,score',
		'suggestion_count'         => 4,
	],
	'mlpicks_discovery_cache_salt'  => 1,
	'mlpicks_comp_weights_version'  => '1.0',
];
$_bench_transients  = [];

function get_option( string $k, $default = false ) { global $_bench_options; return $_bench_options[ $k ] ?? $default; }
function update_option( string $k, $v, $autoload = null ): bool { global $_bench_options; $_bench_options[ $k ] = $v; return true; }
function add_option( string $k, $v, $d = '', $a = 'yes' ): bool { global $_bench_options; if ( ! isset( $_bench_options[ $k ] ) ) { $_bench_options[ $k ] = $v; return true; } return false; }
function delete_option( string $k ): bool { global $_bench_options; unset( $_bench_options[ $k ] ); return true; }
function get_transient( string $k ) { global $_bench_transients; return $_bench_transients[ $k ] ?? false; }
function set_transient( string $k, $v, int $e = 0 ): bool { global $_bench_transients; $_bench_transients[ $k ] = $v; return true; }
function delete_transient( string $k ): bool { global $_bench_transients; unset( $_bench_transients[ $k ] ); return true; }
function add_action( string $h, $c, int $p = 10, int $a = 1 ): void {}
function add_filter( string $h, $c, int $p = 10, int $a = 1 ): void {}
function apply_filters( string $h, $v, ...$args ) { return $v; }
function do_action( string $h, ...$args ): void {}
function add_shortcode( string $t, $c ): void {}
function wp_parse_args( $args, array $defaults = [] ): array { return array_merge( $defaults, (array) $args ); }
function absint( $v ): int { return abs( (int) $v ); }
function sanitize_key( string $s ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $s ) ); }
function sanitize_text_field( string $s ): string { return trim( strip_tags( $s ) ); }
function wp_strip_all_tags( string $s ): string { return strip_tags( $s ); }
function strip_shortcodes( string $s ): string { return $s; }
function wp_trim_words( string $t, int $n = 55, string $m = '...' ): string { $w = preg_split( '/\s+/', trim( strip_tags( $t ) ) ); return count( $w ) > $n ? implode( ' ', array_slice( $w, 0, $n ) ) . $m : implode( ' ', $w ); }
function wp_list_pluck( array $list, string $field ): array { return array_column( $list, $field ); }
function wp_json_encode( $d, int $o = 0 ): string { return (string) json_encode( $d, $o ); }
function is_wp_error( $t ): bool { return $t instanceof WP_Error; }
function wp_rand( int $min = 0, int $max = PHP_INT_MAX ): int { return $min; } // deterministic: avoid random exploration noise in benchmark!
function get_current_blog_id(): int { return 1; }
function get_locale(): string { return 'en_US'; }
function __( string $t, string $d = 'default' ): string { return $t; }
function esc_html__( string $t, string $d = 'default' ): string { return $t; }
function esc_html( string $s ): string { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_attr( string $s ): string { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_url( string $s ): string { return $s; }
function plugin_dir_path( string $f ): string { return dirname( $f ) . DIRECTORY_SEPARATOR; }
function wp_next_scheduled( string $h, array $a = [] ) { return false; }
function wp_schedule_single_event( int $t, string $h, array $a = [] ): bool { return true; }
function wp_schedule_event( int $t, string $r, string $h, array $a = [] ): bool { return true; }
function wp_unschedule_hook( string $h ): int { return 0; }
function _prime_post_caches( array $ids, bool $u = false, bool $t = true ): void {}
function wp_count_posts( string $type = 'post' ): object { global $_bench_posts; return (object) [ 'publish' => count( $_bench_posts ) ]; }
function get_object_taxonomies( $type, string $output = 'names' ): array { return [ 'category', 'post_tag' ]; }
function get_post( $id = null ) { global $_bench_posts; return $_bench_posts[ (int) $id ] ?? null; }
function get_post_type( $id = null ): string { return 'post'; }
function get_post_status( $id = null ): string { return 'publish'; }
function get_post_field( string $field, $post, string $context = 'raw' ): string { $p = is_object( $post ) ? $post : get_post( (int) $post ); return (string) ( $p->$field ?? '' ); }
function current_time( string $type = 'mysql', bool $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
function get_the_title( $id = 0 ): string { $p = get_post( $id ); return $p ? $p->post_title : ''; }
function get_the_excerpt( $id = null ): string { $p = get_post( $id ); return $p ? $p->post_excerpt : ''; }
function get_permalink( $id = 0 ): string { return 'http://localhost/?p=' . (int) $id; }
function has_post_thumbnail( $id = 0 ): bool { return ( (int) $id % 2 ) === 0; }
function get_post_thumbnail_id( $id = 0 ): int { return has_post_thumbnail( $id ) ? 9000 + (int) $id : 0; }
function wp_get_attachment_image_url( int $id, $size = 'thumbnail' ): string { return 'http://localhost/img/' . $id . '.jpg'; }
function wp_get_attachment_image_src( int $id, $size = 'thumbnail' ) { return [ 'http://localhost/img/' . $id . '.jpg', 300, 200, true ]; }
function get_post_time( string $d = 'U', bool $gmt = false, $post = null ) { $p = is_object( $post ) ? $post : get_post( (int) $post ); return $p ? strtotime( $p->post_date_gmt ?: $p->post_date ) : time(); }
function get_post_meta( $id, string $key = '', bool $single = false ) { global $_bench_post_meta; return $single ? ( $_bench_post_meta[ (int) $id ][ $key ] ?? '' ) : ( $_bench_post_meta[ (int) $id ] ?? [] ); }
function wp_get_post_categories( int $id, array $args = [] ): array { global $_bench_post_cats; return $_bench_post_cats[ $id ] ?? []; }
function wp_get_post_tags( int $id, array $args = [] ): array { global $_bench_post_tags; return $_bench_post_tags[ $id ] ?? []; }
function wp_get_object_terms( $object_ids, $taxes, array $args = [] ): array {
	global $_bench_post_cats, $_bench_post_tags, $_bench_terms;
	$ids    = is_array( $object_ids ) ? array_map( 'intval', $object_ids ) : [ (int) $object_ids ];
	$fields = $args['fields'] ?? 'all';
	$out    = [];
	foreach ( $ids as $id ) {
		foreach ( array_merge( $_bench_post_cats[ $id ] ?? [], $_bench_post_tags[ $id ] ?? [] ) as $tid ) {
			if ( isset( $_bench_terms[ $tid ] ) ) {
				if ( 'ids' === $fields ) {
					$out[] = $tid;
				} else {
					$obj            = clone $_bench_terms[ $tid ];
					$obj->object_id = $id;
					$out[]          = $obj;
				}
			}
		}
	}
	return $out;
}
function get_the_category( int $id = 0 ): array {
	global $_bench_post_cats, $_bench_terms;
	$out = [];
	foreach ( $_bench_post_cats[ $id ] ?? [] as $tid ) {
		if ( isset( $_bench_terms[ $tid ] ) ) {
			$out[] = $_bench_terms[ $tid ];
		}
	}
	return $out;
}
function get_term_children( int $term_id, string $taxonomy ): array { return []; }
function get_posts( array $args = [] ): array {
	global $_bench_posts, $_bench_post_cats;
	$exclude = array_map( 'intval', $args['post__not_in'] ?? [] );
	$cats    = array_map( 'intval', $args['category__in'] ?? [] );
	$limit   = (int) ( $args['posts_per_page'] ?? 10 );
	$out     = [];
	foreach ( $_bench_posts as $pid => $p ) {
		if ( in_array( $pid, $exclude, true ) ) continue;
		if ( ! empty( $cats ) && empty( array_intersect( $_bench_post_cats[ $pid ] ?? [], $cats ) ) ) continue;
		$out[] = ( 'ids' === ( $args['fields'] ?? 'all' ) ) ? $pid : $p;
		if ( count( $out ) >= $limit ) break;
	}
	return $out;
}

// ---------------------------------------------------------------------------
// 2. In-Memory Synthetic $wpdb
// ---------------------------------------------------------------------------
class BenchWpdb {
	public string $prefix              = 'wp_';
	public string $posts               = 'wp_posts';
	public string $term_relationships  = 'wp_term_relationships';
	public string $term_taxonomy       = 'wp_term_taxonomy';
	public string $last_error          = '';
	public array  $vectors             = [];
	public array  $related             = [];
	public array  $views               = [];
	public array  $transitions         = [];

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		foreach ( $args as $arg ) {
			if ( is_array( $arg ) ) {
				$arg = implode( ',', $arg );
			}
			if ( is_numeric( $arg ) ) {
				$query = preg_replace( '/%[idf]/', (string) $arg, $query, 1 );
			} else {
				$query = preg_replace( '/%[is]/', "'" . addslashes( (string) $arg ) . "'", $query, 1 );
			}
		}
		return $query;
	}

	public function get_results( string $sql, $output = OBJECT ): array {
		global $_bench_posts;
		$as_assoc = ( ARRAY_A === $output );

		// 1. Transitions query for train_model().
		if ( str_contains( $sql, 'wp_mlpicks_transitions' ) && str_contains( $sql, 'from_post_id' ) ) {
			$rows = $this->transitions;
			usort( $rows, fn( $a, $b ) => strcmp( $a['updated_at'], $b['updated_at'] ) );
			return $as_assoc ? $rows : array_map( fn( $r ) => (object) $r, $rows );
		}

		// 2. Transitions query for mlpicks_get_post_transitions().
		if ( str_contains( $sql, 'wp_mlpicks_transitions' ) && preg_match( '/from_post_id\s*=\s*(\d+)/', $sql, $m ) ) {
			$from = (int) $m[1];
			$rows = array_values( array_filter( $this->transitions, fn( $r ) => (int) $r['from_post_id'] === $from ) );
			usort( $rows, fn( $a, $b ) => $b['weight'] <=> $a['weight'] );
			return $as_assoc ? $rows : array_map( fn( $r ) => (object) $r, $rows );
		}

		// 3. Batch vectors query.
		if ( str_contains( $sql, 'wp_mlpicks_vectors' ) && preg_match( '/IN\s*\(([^)]+)\)/', $sql, $m ) ) {
			$ids  = array_map( 'intval', explode( ',', $m[1] ) );
			$rows = [];
			foreach ( $ids as $id ) {
				if ( isset( $this->vectors[ $id ] ) ) {
					$rows[] = (object) [
						'post_id'    => $id,
						'terms_json' => json_encode( $this->vectors[ $id ]['terms'] ),
						'norm'       => $this->vectors[ $id ]['norm'],
					];
				}
			}
			return $rows;
		}

		// 4. Views aggregation query.
		if ( str_contains( $sql, 'wp_mlpicks_views' ) ) {
			$rows = [];
			foreach ( $this->views as $pid => $cnt ) {
				$rows[] = [ 'post_id' => $pid, 'total_views' => $cnt ];
			}
			usort( $rows, fn( $a, $b ) => $b['total_views'] <=> $a['total_views'] );
			return $as_assoc ? $rows : array_map( fn( $r ) => (object) $r, $rows );
		}

		// 5. Matcher lightweight records query.
		if ( str_contains( $sql, 'post_title' ) && preg_match( '/ID\s+IN\s*\(([^)]+)\)/', $sql, $m ) ) {
			$ids  = array_map( 'intval', explode( ',', $m[1] ) );
			$rows = [];
			foreach ( $ids as $id ) {
				if ( isset( $_bench_posts[ $id ] ) ) {
					$p      = $_bench_posts[ $id ];
					$rows[] = (object) [
						'ID'            => $p->ID,
						'post_title'    => $p->post_title,
						'post_excerpt'  => $p->post_excerpt,
						'post_date'     => $p->post_date,
						'post_date_gmt' => $p->post_date_gmt,
						'snippet'       => substr( $p->post_content, 0, 1500 ),
					];
				}
			}
			return $rows;
		}

		return [];
	}

	public function get_row( string $sql, $output = OBJECT ) {
		if ( str_contains( $sql, 'wp_mlpicks_vectors' ) && preg_match( '/post_id\s*=\s*(\d+)/', $sql, $m ) ) {
			$id = (int) $m[1];
			if ( ! isset( $this->vectors[ $id ] ) ) return null;
			$row = [
				'terms_json' => json_encode( $this->vectors[ $id ]['terms'] ),
				'norm'       => $this->vectors[ $id ]['norm'],
			];
			return ARRAY_A === $output ? $row : (object) $row;
		}
		return null;
	}

	public function get_col( string $sql ): array {
		global $_bench_posts, $_bench_post_cats;

		// Related candidates.
		if ( str_contains( $sql, 'wp_mlpicks_related' ) && preg_match( '/post_id\s*=\s*(\d+)/', $sql, $m ) ) {
			$src = (int) $m[1];
			$ex  = [];
			if ( preg_match( '/NOT IN\s*\(([^)]+)\)/', $sql, $em ) ) {
				$ex = array_map( 'intval', explode( ',', $em[1] ) );
			}
			$rows = $this->related[ $src ] ?? [];
			$out  = [];
			foreach ( $rows as $rid => $score ) {
				if ( ! in_array( $rid, $ex, true ) ) {
					$out[] = $rid;
				}
			}
			return array_slice( $out, 0, 50 );
		}

		// Transition candidates.
		if ( str_contains( $sql, 'wp_mlpicks_transitions' ) && preg_match( '/from_post_id\s*=\s*(\d+)/', $sql, $m ) ) {
			$from = (int) $m[1];
			$rows = array_values( array_filter( $this->transitions, fn( $r ) => (int) $r['from_post_id'] === $from ) );
			usort( $rows, fn( $a, $b ) => $b['weight'] <=> $a['weight'] );
			return array_slice( array_map( fn( $r ) => (int) $r['to_post_id'], $rows ), 0, 20 );
		}

		// Negative samples / general published posts.
		if ( str_contains( $sql, 'wp_posts' ) ) {
			$ex = [];
			if ( preg_match( '/NOT IN\s*\(([^)]+)\)/', $sql, $em ) ) {
				$ex = array_map( 'intval', explode( ',', $em[1] ) );
			}
			$cats = [];
			if ( preg_match( '/term_id\s+IN\s*\(([^)]+)\)/', $sql, $cm ) ) {
				$cats = array_map( 'intval', explode( ',', $cm[1] ) );
			}
			$out = [];
			foreach ( $_bench_posts as $pid => $p ) {
				if ( in_array( $pid, $ex, true ) ) continue;
				if ( ! empty( $cats ) && empty( array_intersect( $_bench_post_cats[ $pid ] ?? [], $cats ) ) ) continue;
				$out[] = $pid;
			}
			return array_slice( $out, 0, 30 );
		}

		return [];
	}

	public function get_var( ?string $sql ): ?string { return null; }
}

$wpdb = new BenchWpdb();

function mlpicks_get_post_vector( int $post_id, bool $force_refresh = false ): ?array {
	global $wpdb;
	return $wpdb->vectors[ $post_id ] ?? null;
}

function mlpicks_vector_cosine_similarity( array $vec_a, array $vec_b ): float {
	$norm_a  = (float) ( $vec_a['norm'] ?? 0.0 );
	$norm_b  = (float) ( $vec_b['norm'] ?? 0.0 );
	$terms_a = $vec_a['terms'] ?? [];
	$terms_b = $vec_b['terms'] ?? [];
	if ( $norm_a <= 0.0 || $norm_b <= 0.0 || empty( $terms_a ) || empty( $terms_b ) ) {
		return 0.0;
	}
	$dot = 0.0;
	foreach ( $terms_a as $tok => $wa ) {
		if ( isset( $terms_b[ $tok ] ) ) {
			$dot += (float) $wa * (float) $terms_b[ $tok ];
		}
	}
	return $dot <= 0.0 ? 0.0 : round( min( 1.0, max( 0.0, $dot / ( $norm_a * $norm_b ) ) ), 4 );
}

// Load plugin classes.
$includes = dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR;
require_once $includes . 'class-mlpicks-settings.php';
require_once $includes . 'class-mlpicks-clicks.php';
require_once $includes . 'class-mlpicks-background.php';
require_once $includes . 'class-mlpicks-ml.php';
require_once $includes . 'class-mlpicks-matcher.php';
require_once $includes . 'class-mlpicks-display.php';

// ---------------------------------------------------------------------------
// 3. Build Deterministic 32-Post Corpus (4 Topic Clusters x 8 Posts)
// ---------------------------------------------------------------------------
$clusters = [
	0 => [
		'cat_id'   => 10,
		'cat_name' => 'WordPress Speed',
		'vocab'    => [ 'caching', 'redis', 'opcache', 'pagespeed', 'minify', 'cdn', 'latency', 'ttfb' ],
		'titles'   => [
			'WordPress Object Caching with Redis Guide',
			'Configuring PHP OPcache for WordPress',
			'Reducing Time to First Byte on WordPress',
			'Cloudflare CDN Setup for WordPress Sites',
			'Minifying CSS and JS Without Breaking Layouts',
			'Page Caching Benchmarks on Nginx vs Apache',
			'Database Query Optimization for WooCommerce',
			'Core Web Vitals Tuning Checklist',
		],
	],
	1 => [
		'cat_id'   => 20,
		'cat_name' => 'Machine Learning',
		'vocab'    => [ 'tfidf', 'cosine', 'regression', 'sgd', 'markov', 'vectors', 'ranking', 'features' ],
		'titles'   => [
			'Building TF-IDF Vectors in Pure PHP',
			'Cosine Similarity for Content Matching',
			'Logistic Regression Ranking Basics',
			'Mini-Batch SGD With L2 Regularization',
			'Markov Chains for Clickstream Modeling',
			'Feature Engineering for Post Recommendations',
			'Time-Based Holdout Validation Explained',
			'Evaluating Top-K Ranking With MRR',
		],
	],
	2 => [
		'cat_id'   => 30,
		'cat_name' => 'Product Comparisons',
		'vocab'    => [ 'review', 'benchmark', 'pricing', 'specs', 'battery', 'camera', 'display', 'laptop' ],
		'titles'   => [
			'ProBook X14 Review: Specs and Benchmarks',
			'AirLite 14 Review: Battery and Display',
			'ZenCoder 14 Review: Keyboard and Thermals',
			'DevStation 14 Review: Linux Compatibility',
			'UltraNote 15 Review: Value and Pricing',
			'WorkMate 15 Review: Port Selection',
			'PixelBook 14 Review: Screen Calibration',
			'SwiftTab 13 Review: Portable Performance',
		],
	],
	3 => [
		'cat_id'   => 40,
		'cat_name' => 'Privacy & Security',
		'vocab'    => [ 'gdpr', 'ccpa', 'consent', 'localstorage', 'nonce', 'sanitization', 'allowlist', 'audit' ],
		'titles'   => [
			'GDPR Compliant Analytics Without Cookies',
			'Using LocalStorage Safely in WordPress',
			'WordPress REST API Nonce Best Practices',
			'Meta Key Allowlists to Prevent Data Leaks',
			'SQL Prepared Statements in WordPress Plugins',
			'Escaping Output in Custom Gutenberg Blocks',
			'Privacy Policy Integration for Plugin Authors',
			'Hardening WordPress Cron and Concurrency Locks',
		],
	],
];

$base_now = strtotime( '2026-11-26 12:00:00 UTC' );
$pid      = 100;

foreach ( $clusters as $c_idx => $c ) {
	$_bench_terms[ $c['cat_id'] ] = (object) [
		'term_id'          => $c['cat_id'],
		'term_taxonomy_id' => $c['cat_id'],
		'name'             => $c['cat_name'],
		'taxonomy'         => 'category',
		'parent'           => 0,
		'count'            => 8,
	];

	foreach ( $c['titles'] as $i => $title ) {
		$pid++;
		$age_days = ( $i * 4 ) + 1;
		$date_str = gmdate( 'Y-m-d H:i:s', $base_now - ( $age_days * DAY_IN_SECONDS ) );
		$vocab    = $c['vocab'];
		$body     = implode( ' ', array_merge( $vocab, [ $c['cat_name'], $title, 'guide', 'tutorial' ] ) );

		$_bench_posts[ $pid ] = new WP_Post( [
			'ID'            => $pid,
			'post_status'   => 'publish',
			'post_type'     => 'post',
			'post_title'    => $title,
			'post_content'  => $body . ' Detailed walkthrough covering ' . $vocab[ $i % count( $vocab ) ] . '.',
			'post_excerpt'  => 'Overview of ' . $title,
			'post_date'     => $date_str,
			'post_date_gmt' => $date_str,
		] );
		$_bench_post_cats[ $pid ] = [ $c['cat_id'] ];
		$_bench_post_tags[ $pid ] = [ 100 + $c_idx ];
		$_bench_terms[ 100 + $c_idx ] = (object) [
			'term_id'          => 100 + $c_idx,
			'term_taxonomy_id' => 100 + $c_idx,
			'name'             => 'tag-' . $c_idx,
			'taxonomy'         => 'post_tag',
			'parent'           => 0,
			'count'            => 8,
		];

		// Comparison metadata for cluster 2 (Product Comparisons) and others.
		$_bench_post_meta[ $pid ] = [
			'price'  => (string) ( 899 + ( $i * 50 ) ),
			'rating' => (string) ( 4.1 + ( $i * 0.1 ) ),
		];

		// Deterministic view counts.
		$wpdb->views[ $pid ] = 500 - ( $i * 40 ) + ( $c_idx * 15 );

		// Deterministic unit TF-IDF vector aligned to cluster vocab + post-specific term.
		$terms = [];
		foreach ( $vocab as $v_i => $tok ) {
			$terms[ $tok ] = round( 0.40 - ( 0.02 * $v_i ), 4 );
		}
		$terms[ 'item_' . ( $i % 4 ) ] = 0.25;
		$norm = sqrt( array_sum( array_map( fn( $w ) => $w * $w, $terms ) ) );
		$wpdb->vectors[ $pid ] = [ 'terms' => $terms, 'norm' => round( $norm, 4 ) ];
	}
}

// Precompute intra-cluster related rows (simulating background indexer output).
// Note: intentionally give cluster 0..3 strong intra-cluster scores, with one edge omitted per post
// so we can observe candidate selection vs ranking behavior.
foreach ( $_bench_posts as $src_id => $src_post ) {
	$src_cat = $_bench_post_cats[ $src_id ][0];
	$wpdb->related[ $src_id ] = [];
	foreach ( $_bench_posts as $cand_id => $cand_post ) {
		if ( $cand_id === $src_id ) continue;
		if ( $_bench_post_cats[ $cand_id ][0] === $src_cat ) {
			$wpdb->related[ $src_id ][ $cand_id ] = round( 0.90 - ( abs( $cand_id - $src_id ) * 0.05 ), 4 );
		}
	}
	arsort( $wpdb->related[ $src_id ] );
}

// Build 30 chronological transitions (oldest 80% = 24 train, newest 20% = 6 holdout).
// Include repeated transitions (weight 3..6) on intra-cluster edges so x2 carries real signal.
$transition_rows = [];
$day_offset      = 30;
for ( $c_idx = 0; $c_idx < 4; $c_idx++ ) {
	$base = 101 + ( $c_idx * 8 );
	for ( $step = 0; $step < 6; $step++ ) {
		$from = $base + $step;
		$to   = $base + ( ( $step + 1 ) % 8 );
		$ts   = gmdate( 'Y-m-d H:i:s', $base_now - ( $day_offset * DAY_IN_SECONDS ) );
		$day_offset--;
		$transition_rows[] = [
			'from_post_id' => $from,
			'to_post_id'   => $to,
			'weight'       => (float) ( 2 + ( ( $step + $c_idx ) % 5 ) ),
			'updated_at'   => $ts,
		];
	}
}
// Add 6 newer holdout transitions (recent days 1..6) on distinct intra-cluster pairs.
$holdout_specs = [
	[ 101, 103, 3.0, 6 ],
	[ 109, 111, 4.0, 5 ],
	[ 117, 119, 5.0, 4 ],
	[ 125, 127, 3.0, 3 ],
	[ 102, 104, 4.0, 2 ],
	[ 110, 112, 5.0, 1 ],
];
foreach ( $holdout_specs as [$f, $t, $w, $d] ) {
	$transition_rows[] = [
		'from_post_id' => $f,
		'to_post_id'   => $t,
		'weight'       => $w,
		'updated_at'   => gmdate( 'Y-m-d H:i:s', $base_now - ( $d * DAY_IN_SECONDS ) ),
	];
}
$wpdb->transitions = $transition_rows;

// Helper for MRR@4 and Hit@4.
function eval_top4( array $ranked_ids, array $relevant_set ): array {
	$top4 = array_slice( array_values( $ranked_ids ), 0, 4 );
	$hits = 0;
	$rr   = 0.0;
	foreach ( $top4 as $idx => $id ) {
		if ( in_array( (int) $id, $relevant_set, true ) ) {
			$hits++;
			if ( 0.0 === $rr ) {
				$rr = 1.0 / ( $idx + 1 );
			}
		}
	}
	return [
		'precision4' => $hits / 4.0,
		'hit4'       => $hits > 0 ? 1.0 : 0.0,
		'mrr4'       => $rr,
	];
}

// ---------------------------------------------------------------------------
// 4. Benchmark A: Related Recommendations (MLPicks_Matcher::get_related)
// ---------------------------------------------------------------------------
$matcher   = new MLPicks_Matcher();
$rel_p4    = [];
$rel_mrr4  = [];
$rel_t0    = microtime( true );
$rel_queries = [ 101, 102, 109, 110, 117, 118, 125, 126 ];

foreach ( $rel_queries as $qid ) {
	$q_cat    = $_bench_post_cats[ $qid ][0];
	$relevant = array_values( array_filter( array_keys( $_bench_posts ), fn( $id ) => $id !== $qid && $_bench_post_cats[ $id ][0] === $q_cat ) );
	$scores   = $matcher->get_related( $qid, 4 );
	$m        = eval_top4( array_keys( $scores ), $relevant );
	$rel_p4[]   = $m['precision4'];
	$rel_mrr4[] = $m['mrr4'];
}
$rel_ms = ( ( microtime( true ) - $rel_t0 ) * 1000.0 ) / count( $rel_queries );

// ---------------------------------------------------------------------------
// 5. Benchmark B: Personalized Recommendations (Before vs After Training Fix)
// ---------------------------------------------------------------------------
// Holdout queries: newest 6 transitions (where target is the expected next read).
$pers_queries = [
	[ 'history' => [ [ 'id' => 101, 'time' => $base_now - 60 ] ], 'target' => 103 ],
	[ 'history' => [ [ 'id' => 109, 'time' => $base_now - 60 ] ], 'target' => 111 ],
	[ 'history' => [ [ 'id' => 117, 'time' => $base_now - 60 ] ], 'target' => 119 ],
	[ 'history' => [ [ 'id' => 125, 'time' => $base_now - 60 ] ], 'target' => 127 ],
	[ 'history' => [ [ 'id' => 102, 'time' => $base_now - 60 ] ], 'target' => 104 ],
	[ 'history' => [ [ 'id' => 110, 'time' => $base_now - 60 ] ], 'target' => 112 ],
];

function run_personalized_eval( array $queries, array $weights_override ): array {
	update_option( 'mlpicks_ml_model', $weights_override );
	$hit4_list   = [];
	$mrr4_list   = [];
	$pool_recall = [];
	$t0          = microtime( true );

	foreach ( $queries as $q ) {
		$h_ids = array_column( $q['history'], 'id' );
		$pool  = MLPicks_ML::get_candidate_pool( $q['history'], $h_ids, 100 );
		$pool_recall[] = in_array( $q['target'], $pool, true ) ? 1.0 : 0.0;

		$res        = MLPicks_ML::get_recommendations( $q['history'], 4, $h_ids );
		$ranked_ids = array_map( fn( $p ) => (int) $p['id'], $res['posts'] ?? [] );
		$m          = eval_top4( $ranked_ids, [ $q['target'] ] );
		$hit4_list[] = $m['hit4'];
		$mrr4_list[] = $m['mrr4'];
	}
	$elapsed_ms = ( ( microtime( true ) - $t0 ) * 1000.0 ) / count( $queries );
	$n          = count( $queries );
	return [
		'hit4'        => array_sum( $hit4_list ) / $n,
		'mrr4'        => array_sum( $mrr4_list ) / $n,
		'pool_recall' => array_sum( $pool_recall ) / $n,
		'avg_ms'      => $elapsed_ms,
	];
}

// "Before": default weights (and simulate pre-fix state where active == default).
$default_weights = MLPicks_ML::DEFAULT_WEIGHTS;
$before_pers     = run_personalized_eval( $pers_queries, $default_weights );

// Run fixed train_model() (serving-aligned x2 + time-based holdout + default vs active vs candidate gate).
mlpicks_clear_transitions_cache();
$train_summary = MLPicks_ML::train_model( 10, 0.08, 0.005, 16 );
$after_pers    = run_personalized_eval( $pers_queries, $train_summary['weights'] );

// Test promotion gate: if we set active_weights to an already strong vector, a weak/non-improving
// candidate should NOT overwrite active_weights.
$strong_active = [ 'w0' => -1.0, 'w1' => 3.5, 'w2' => 3.5, 'w3' => 0.5, 'w4' => 1.5, 'w5' => 0.5 ];
update_option( 'mlpicks_ml_model', $strong_active );
$gate_check = MLPicks_ML::train_model( 1, 0.001, 0.5, 16 ); // high regularization, 1 tiny step -> worse than strong_active

// ---------------------------------------------------------------------------
// 6. Benchmark C: Comparison Recommendations (MLPicks_ML::get_comparison_candidates)
// ---------------------------------------------------------------------------
$comp_queries = [ 117, 118, 119, 120 ]; // Product Comparisons cluster (IDs 117..124)
$comp_p4      = [];
$comp_mrr4    = [];
$comp_t0      = microtime( true );

foreach ( $comp_queries as $cid ) {
	$relevant = array_values( array_filter( range( 117, 124 ), fn( $id ) => $id !== $cid ) );
	$cands    = MLPicks_ML::get_comparison_candidates( $cid, 4, [ 'meta_key' => 'price' ] );
	$m        = eval_top4( $cands, $relevant );
	$comp_p4[]   = $m['precision4'];
	$comp_mrr4[] = $m['mrr4'];
}
$comp_ms = ( ( microtime( true ) - $comp_t0 ) * 1000.0 ) / count( $comp_queries );

// ---------------------------------------------------------------------------
// 7. Print Report & Assertions
// ---------------------------------------------------------------------------
echo "=== MLPicks Repeatable ML Benchmark ===\n\n";

echo "[Related] (8 queries, Top-4)\n";
echo sprintf( "  Precision@4: %.4f | MRR@4: %.4f | Avg Latency: %.3f ms/query\n\n",
	array_sum( $rel_p4 ) / count( $rel_p4 ),
	array_sum( $rel_mrr4 ) / count( $rel_mrr4 ),
	$rel_ms
);

echo "[Personalized] (6 time-based holdout queries, Top-4)\n";
echo sprintf( "  Before (Default): Hit@4=%.4f | MRR@4=%.4f | PoolRecall=%.4f | Avg Latency=%.3f ms/query\n",
	$before_pers['hit4'], $before_pers['mrr4'], $before_pers['pool_recall'], $before_pers['avg_ms']
);
echo sprintf( "  After  (Trained): Hit@4=%.4f | MRR@4=%.4f | PoolRecall=%.4f | Avg Latency=%.3f ms/query\n",
	$after_pers['hit4'], $after_pers['mrr4'], $after_pers['pool_recall'], $after_pers['avg_ms']
);
echo sprintf( "  Holdout Log-Loss: default=%.4f | active=%.4f | candidate=%.4f | promoted=%s\n",
	$train_summary['default_val_loss'] ?? 0.0,
	$train_summary['active_val_loss'] ?? 0.0,
	$train_summary['val_loss'] ?? 0.0,
	! empty( $train_summary['promoted'] ) ? 'true' : 'false'
);
echo sprintf( "  Active Weights:   %s\n", json_encode( $train_summary['weights'] ) );
echo sprintf( "  Gate Test (strong active vs degraded candidate): promoted=%s (kept active=%s)\n\n",
	! empty( $gate_check['promoted'] ) ? 'true' : 'false',
	$gate_check['weights'] === $strong_active ? 'true' : 'false'
);

echo "[Comparison] (4 queries, Top-4, meta_key=price)\n";
echo sprintf( "  Precision@4: %.4f | MRR@4: %.4f | Avg Latency: %.3f ms/query\n\n",
	array_sum( $comp_p4 ) / count( $comp_p4 ),
	array_sum( $comp_mrr4 ) / count( $comp_mrr4 ),
	$comp_ms
);

$pool_gap = $after_pers['pool_recall'] - $after_pers['hit4'];
$pool_miss = 1.0 - $after_pers['pool_recall'];
$decision = ( $pool_miss > $pool_gap ) ? 'CANDIDATE SELECTION' : 'RANKING';
echo "[Bottleneck Decision]\n";
echo sprintf( "  PoolRecall=%.4f (miss=%.4f) vs RankGap(PoolRecall-Hit@4)=%.4f -> Next change belongs in: %s\n",
	$after_pers['pool_recall'], $pool_miss, $pool_gap, $decision
);

// Sanity assertions for repeatable regression checks.
$ok = true;
if ( empty( $train_summary['success'] ) ) { echo "[FAIL] train_model did not succeed\n"; $ok = false; }
if ( ! isset( $train_summary['default_val_loss'], $train_summary['active_val_loss'], $train_summary['val_loss'] ) ) {
	echo "[FAIL] train_model missing default/active/candidate holdout loss\n";
	$ok = false;
}
if ( ! empty( $gate_check['promoted'] ) || $gate_check['weights'] !== $strong_active ) {
	echo "[FAIL] promotion gate failed to keep active weights when candidate did not improve\n";
	$ok = false;
}
if ( $after_pers['hit4'] < $before_pers['hit4'] || $after_pers['mrr4'] < $before_pers['mrr4'] ) {
	echo "[FAIL] active/promoted model degraded top-4 quality\n";
	$ok = false;
}

echo $ok ? "\n[PASS] All benchmark invariants verified.\n" : "\n[FAIL] Benchmark invariant failed.\n";
exit( $ok ? 0 : 1 );
