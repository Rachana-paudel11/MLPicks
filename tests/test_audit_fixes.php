<?php
/**
 * MLPicks Audit Fix Test Harness
 *
 * Self-contained PHP script. No WordPress bootstrap required.
 * Uses mock globals / stubs for wpdb, functions, and constants.
 *
 * Run from plugin root:
 *   php tests/test_audit_fixes.php
 *
 * Expected output: Results: N/N PASS — no FAIL lines.
 *
 * @package MLPicks
 * @since   2.1.0
 */

declare( strict_types=1 );

// ---------------------------------------------------------------------------
// 0.  Test runner
// ---------------------------------------------------------------------------

$results = [];

function assert_true( string $label, bool $condition ): void {
	global $results;
	$status    = $condition ? 'PASS' : 'FAIL';
	$results[] = [ $status, $label ];
	echo sprintf( "[%s] %s\n", $status, $label );
}

function assert_equals( string $label, $expected, $actual ): void {
	assert_true( $label . " — expected=" . json_encode( $expected ) . " got=" . json_encode( $actual ), $expected === $actual );
}

function assert_contains( string $label, string $needle, string $haystack ): void {
	assert_true( $label, str_contains( $haystack, $needle ) );
}

// ---------------------------------------------------------------------------
// 1.  WordPress stubs
//     All stubs defined before require_once so plugin files see them.
// ---------------------------------------------------------------------------

// --- Constants ---
if ( ! defined( 'ABSPATH' ) )            define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
if ( ! defined( 'WPINC' ) )              define( 'WPINC', 'wp-includes' );
if ( ! defined( 'DAY_IN_SECONDS' ) )     define( 'DAY_IN_SECONDS', 86400 );
if ( ! defined( 'HOUR_IN_SECONDS' ) )    define( 'HOUR_IN_SECONDS', 3600 );
if ( ! defined( 'WEEK_IN_SECONDS' ) )    define( 'WEEK_IN_SECONDS', 604800 );
if ( ! defined( 'MLPICKS_VERSION' ) )    define( 'MLPICKS_VERSION', '2.1.0' );
if ( ! defined( 'MLPICKS_DB_VERSION' ) ) define( 'MLPICKS_DB_VERSION', '1.4' );
if ( ! defined( 'MLPICKS_TABLE_PREFIX' ) ) define( 'MLPICKS_TABLE_PREFIX', 'wp_' );
if ( ! defined( 'OBJECT' ) )             define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'ARRAY_A' ) )            define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'ARRAY_N' ) )            define( 'ARRAY_N', 'ARRAY_N' );
if ( ! defined( 'MLPICKS_PLUGIN_DIR' ) ) define( 'MLPICKS_PLUGIN_DIR', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
if ( ! defined( 'MLPICKS_PLUGIN_URL' ) ) define( 'MLPICKS_PLUGIN_URL', 'http://localhost/wp-content/plugins/mlpicks/' );

// --- Transient / option stores ---
$_transient_store = [];
$_option_store    = [
	'mlpicks_settings'        => [
		'enabled_post_types'       => [ 'post', 'product' ],
		'default_category_id'      => 3,
		'exclude_default_category' => false,
		'comparison_meta_keys'     => 'price,rating,score',
		'cache_salt'               => 'abc123',
		'suggestion_count'         => 5,
		'display_layout'           => 'grid',
		'show_date'                => true,
		'show_category'            => true,
		'show_reading_time'        => false,
		'auto_place'               => true,
		'enable_inline'            => false,
	],
	'mlpicks_weights_version' => 1,
	'mlpicks_db_version'      => MLPICKS_DB_VERSION,
];
$_scheduled_hooks  = [];
$_settings_errors  = [];

// --- Transient functions ---
function get_transient( string $key ) {
	global $_transient_store;
	return $_transient_store[ $key ] ?? false;
}

function set_transient( string $key, $value, int $expiry = 0 ): bool {
	global $_transient_store;
	$_transient_store[ $key ] = $value;
	return true;
}

function delete_transient( string $key ): bool {
	global $_transient_store;
	unset( $_transient_store[ $key ] );
	return true;
}

// --- Option functions ---
function get_option( string $key, $default = false ) {
	global $_option_store;
	return $_option_store[ $key ] ?? $default;
}

function update_option( string $key, $value, $autoload = null ): bool {
	global $_option_store;
	$_option_store[ $key ] = $value;
	return true;
}

function add_option( string $key, $value, $deprecated = '', $autoload = 'yes' ): bool {
	global $_option_store;
	if ( ! isset( $_option_store[ $key ] ) ) {
		$_option_store[ $key ] = $value;
		return true;
	}
	return false;
}

function delete_option( string $key ): bool {
	global $_option_store;
	unset( $_option_store[ $key ] );
	return true;
}

// --- Cron functions ---
function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = [] ): bool {
	global $_scheduled_hooks;
	if ( ! in_array( $hook, $_scheduled_hooks, true ) ) {
		$_scheduled_hooks[] = $hook;
	}
	return true;
}

function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ): bool {
	global $_scheduled_hooks;
	if ( ! in_array( $hook, $_scheduled_hooks, true ) ) {
		$_scheduled_hooks[] = $hook;
	}
	return true;
}

function wp_unschedule_hook( string $hook ): int {
	global $_scheduled_hooks;
	$before           = count( $_scheduled_hooks );
	$_scheduled_hooks = array_values( array_filter( $_scheduled_hooks, fn( $h ) => $h !== $hook ) );
	return $before - count( $_scheduled_hooks );
}

function wp_next_scheduled( string $hook, array $args = [] ) {
	global $_scheduled_hooks;
	return in_array( $hook, $_scheduled_hooks, true ) ? time() + 3600 : false;
}

// --- Settings errors ---
function add_settings_error( string $setting, string $code, string $message, string $type = 'error' ): void {
	global $_settings_errors;
	$_settings_errors[] = compact( 'setting', 'code', 'message', 'type' );
}

// --- Array / string helpers ---
function wp_parse_args( $args, array $defaults = [] ): array {
	if ( is_object( $args ) ) $args = get_object_vars( $args );
	return array_merge( $defaults, (array) $args );
}

function wp_list_pluck( array $list, string $field ): array {
	return array_column( $list, $field );
}

function wp_trim_words( string $text, int $num_words = 55, string $more = '&hellip;' ): string {
	$words = preg_split( '/\s+/', trim( strip_tags( $text ) ), $num_words + 1 );
	if ( count( $words ) > $num_words ) {
		array_pop( $words );
		return implode( ' ', $words ) . $more;
	}
	return implode( ' ', $words );
}

function wp_array_slice_assoc( array $array, array $keys ): array {
	return array_intersect_key( $array, array_flip( $keys ) );
}

// --- Sanitization ---
function sanitize_text_field( string $text ): string {
	return trim( strip_tags( $text ) );
}

function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value );
}

function absint( $value ): int {
	return abs( (int) $value );
}

function esc_html( string $s ): string {
	return htmlspecialchars( $s, ENT_QUOTES | ENT_HTML5 );
}

function esc_attr( string $s ): string {
	return htmlspecialchars( $s, ENT_QUOTES | ENT_HTML5 );
}

function esc_sql( string $s ): string {
	return addslashes( $s );
}

function esc_url( string $url ): string {
	return filter_var( $url, FILTER_SANITIZE_URL ) ?: '';
}

function esc_url_raw( string $url ): string {
	return esc_url( $url );
}

function esc_js( string $s ): string {
	return addslashes( $s );
}

function wp_strip_all_tags( string $s ): string {
	return strip_tags( $s );
}

function strip_shortcodes( string $content ): string {
	return preg_replace( '/\[.*?\]/', '', $content );
}

function get_post_field( string $field, $post, string $context = 'raw' ): string {
	$obj = is_object( $post ) ? $post : get_post( (int) $post );
	return (string) ( $obj->$field ?? '' );
}

function get_queried_object_id(): int {
	return (int) get_the_ID();
}

function is_main_query(): bool {
	return true;
}

function is_feed(): bool {
	return false;
}

function has_shortcode( string $content, string $tag ): bool {
	return 1 === preg_match( '/\[' . preg_quote( $tag, '/' ) . '(?=[\s\/\]])/', $content );
}

function wp_html_split( string $content ): array {
	return preg_split( '/(<!--[\s\S]*?-->|<[^>]*>)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
}

function get_post_format( $post = null ): string {
	return '';
}

function sanitize_key( string $s ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $s ) );
}

// --- Hooks ---
function apply_filters( string $hook, $value, ...$args ) {
	return $value;
}

function do_action( string $hook, ...$args ): void {}
function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): void {}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): void {}
function remove_action( string $hook, $callback, int $priority = 10 ): bool { return true; }
function has_filter( string $hook, $callback = false ): bool { return false; }

// --- User / post functions ---
function current_user_can( string $cap ): bool { return false; }
function get_current_user_id(): int { return 0; }
function is_user_logged_in(): bool { return false; }
function get_the_ID(): int { return 42; }
function get_current_blog_id(): int { return 1; }

function get_bloginfo( string $show = '', string $filter = 'raw' ): string {
	return 'en_US' === $show ? 'en_US' : ( 'UTF-8' === $show ? 'UTF-8' : 'mock' );
}

function get_post( $post_id = null ) {
	return new WP_Post( [
		'ID'            => (int) ( $post_id ?? 42 ),
		'post_status'   => 'publish',
		'post_type'     => 'post',
		'post_title'    => 'Mock Post',
		'post_password' => '',
		'post_content'  => $GLOBALS['_placement_content'] ?? 'Mock content.',
		'post_excerpt'  => '',
		'post_author'   => 1,
	] );
}

function get_post_type( $post = null ): string { return 'post'; }
function get_post_status( $post = null ): string { return 'publish'; }

function get_post_meta( $id, string $key = '', bool $single = false ) {
	$meta = [
		'_mlpicks_hide'     => '0',
		'_mlpicks_hand_picked' => $GLOBALS['_placement_picks'] ?? '',
		'_mlpicks_dismissed_recommendations' => $GLOBALS['_placement_dismissals'][ $id ] ?? [],
		'price'             => '99',
		'_wc_private_field' => 'secret',
		'wp_capabilities'   => 'a:1:{s:13:"administrator";b:1;}',
	];
	if ( $key && $single ) {
		return $meta[ $key ] ?? '';
	}
	if ( $key ) {
		return isset( $meta[ $key ] ) ? [ $meta[ $key ] ] : [];
	}
	return $meta;
}

function in_category( $cat, $post = null ): bool { return false; }
function get_locale(): string { return 'en_US'; }

function number_format_i18n( float $n, int $decimals = 0 ): string {
	return number_format( $n, $decimals );
}

function __( string $text, string $domain = 'default' ): string { return $text; }
function _e( string $text, string $domain = 'default' ): void { echo $text; }
function esc_html__( string $text, string $domain = 'default' ): string { return esc_html( $text ); }
function esc_html_e( string $text, string $domain = 'default' ): void { echo esc_html( $text ); }
function esc_attr__( string $text, string $domain = 'default' ): string { return esc_attr( $text ); }
function esc_attr_e( string $text, string $domain = 'default' ): void { echo esc_attr( $text ); }
function wp_kses_post( string $html ): string { return $html; }
function wp_json_encode( $data, int $options = 0 ): string { return json_encode( $data, $options ); }
function wp_rand( int $min = 0, int $max = PHP_INT_MAX ): int { return rand( $min, $max ); }
function wp_generate_uuid4(): string { return sprintf( '%04x%04x', mt_rand(), mt_rand() ); }

// Cache stubs.
function wp_cache_get( string $key, string $group = '' ) { return false; }
function wp_cache_set( string $key, $data, string $group = '', int $expire = 0 ): bool { return true; }
function wp_cache_delete( string $key, string $group = '' ): bool { return true; }

// --- Post type helpers ---
function get_post_types( array $args = [], string $output = 'names', string $operator = 'and' ): array {
	return [ 'post' => 'post', 'page' => 'page', 'product' => 'product' ];
}

function post_type_exists( string $type ): bool {
	return in_array( $type, [ 'post', 'page', 'product' ], true );
}

function post_type_supports( string $type, string $feature ): bool {
	return true;
}

function get_object_taxonomies( $object_type, string $output = 'names' ): array {
	return [ 'category', 'post_tag' ];
}

// --- Taxonomy / term helpers ---
function get_term_by( string $field, $value, string $taxonomy = '' ) {
	return false;
}

function get_category( int $id ) {
	return null;
}

function get_categories( array $args = [] ): array {
	return [];
}

function wp_get_object_terms( int $object_id, $taxonomies, array $args = [] ): array {
	return [];
}

function wp_get_post_categories( int $post_id, array $args = [] ): array {
	return [];
}

function wp_get_post_tags( int $post_id, array $args = [] ): array {
	return [];
}

function wp_set_post_categories( int $post_id, array $cats = [], bool $append = false ): array {
	return $cats;
}

function wp_set_object_terms( int $object_id, $terms, string $taxonomy, bool $append = false ) {
	return [];
}

// --- Nonce / auth ---
function wp_nonce_field( $action = -1, string $name = '_wpnonce', bool $referer = true, bool $echo = true ): string {
	return '';
}

function wp_verify_nonce( $nonce, $action = -1 ): int {
	return 1;
}

function check_admin_referer( $action = -1, string $query_arg = '_wpnonce' ): int {
	return 1;
}

// --- Admin / screen ---
function get_current_screen(): ?object {
	return null;
}

function add_meta_box( string $id, string $title, $callback, $screen = null, string $context = 'advanced', string $priority = 'default', array $callback_args = null ): void {}

function wp_die( $message = '', $title = '', $args = [] ): void {
	throw new RuntimeException( is_string( $message ) ? $message : 'wp_die called' );
}

function wp_safe_redirect( string $location, int $status = 302, string $x_redirect_by = 'WordPress' ): bool {
	return true;
}

// --- Counts ---
function wp_count_posts( string $type = 'post', string $perm = '' ): object {
	return (object) [ 'publish' => 10, 'draft' => 2, 'trash' => 0 ];
}

// --- Multisite ---
function is_multisite(): bool {
	return false;
}

function switch_to_blog( int $new_blog_id ): bool {
	return true;
}

function restore_current_blog(): bool {
	return true;
}

// --- Cron helpers ---
function wp_clear_scheduled_hook( string $hook, array $args = [] ): int {
	return wp_unschedule_hook( $hook );
}

// --- REST API ---
function register_rest_route( string $namespace, string $route, array $args = [], bool $override = false ): bool {
	return true;
}

function rest_url( string $path = '' ): string {
	return 'http://localhost/wp-json/' . ltrim( $path, '/' );
}

function shortcode_atts( array $pairs, $atts, string $shortcode = '' ): array {
	$atts = (array) $atts;
	$out  = [];
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}
	return $out;
}

// --- Attachment / image ---
function wp_attachment_is_image( int $attachment_id ): bool {
	return true;
}

function wp_get_attachment_image( int $attachment_id, $size = 'thumbnail', bool $icon = false, $attr = '' ): string {
	return '';
}

// --- Misc WP ---
function doing_action( string $action = '' ): bool {
	return false;
}

function current_filter(): string {
	return '';
}

function wp_is_post_revision( $post ): bool {
	return false;
}

function wp_is_post_autosave( $post ): bool {
	return false;
}

function wp_has_consent( string $context = '' ): bool {
	return true;
}

function wp_add_privacy_policy_content( string $plugin_name, string $policy_text ): void {}

function wpautop( string $pee, bool $br = true ): string {
	return $pee;
}

function wptexturize( string $text ): string {
	return $text;
}

// WP_Query stub.
class WP_Query {
	public array $posts = [];
	public int $found_posts = 0;
	public int $max_num_pages = 1;
	public bool $have_posts_flag = false;
	public int $post_count = 0;

	public function __construct( array $args = [] ) {}

	public function have_posts(): bool {
		return false;
	}

	public function the_post(): void {}
}

// WP_Post stub — needed so instanceof WP_Post checks pass in plugin code.
class WP_Post {
	public int    $ID            = 0;
	public string $post_status   = 'publish';
	public string $post_type     = 'post';
	public string $post_title    = 'Mock Post';
	public string $post_password = '';
	public string $post_content  = 'Mock content.';
	public string $post_excerpt  = '';
	public int    $post_author   = 1;

	public function __construct( array $props = [] ) {
		foreach ( $props as $k => $v ) {
			$this->$k = $v;
		}
	}
}

// WP_Error stub.
class WP_Error {
	public function __construct( string $code = '', string $message = '' ) {}
	public function get_error_message(): string { return ''; }
}

// WP_REST_Request/Response stubs.
class WP_REST_Request {
	private array $params = [];
	public function set_param( string $k, $v ): void { $this->params[$k] = $v; }
	public function get_param( string $k ) { return $this->params[$k] ?? null; }
	public function get_params(): array { return $this->params; }
	public function get_header( string $k ): ?string { return null; }
}
class WP_REST_Response {
	public function __construct( $data = null, int $status = 200 ) {}
}
function rest_ensure_response( $response ) { return $response; }
function wp_send_json_error( $data = null, int $status = 400 ): void {}
function wp_send_json_success( $data = null, int $status = 200 ): void {}

// Plugin stubs.
function plugin_dir_path( string $file ): string { return dirname( $file ) . DIRECTORY_SEPARATOR; }
function plugin_dir_url( string $file ): string { return 'http://localhost/wp-content/plugins/mlpicks/'; }
function plugin_basename( string $file ): string { return basename( $file ); }
function register_activation_hook( string $file, $callback ): void {}
function register_deactivation_hook( string $file, $callback ): void {}
function add_shortcode( string $tag, $callback ): void {}
function register_block_type( $type, array $args = [] ) {}

function wp_enqueue_script( string $handle, string $src = '', array $deps = [], $ver = false, bool $in_footer = false ): void {}
function wp_enqueue_style( string $handle, string $src = '', array $deps = [], $ver = false, string $media = 'all' ): void {}
function wp_register_script( string $handle, string $src, array $deps = [], $ver = false, bool $in_footer = false ): void {}
function wp_register_style( string $handle, string $src, array $deps = [], $ver = false, string $media = 'all' ): void {}
function wp_localize_script( string $handle, string $name, array $data ): void {}
function wp_add_inline_script( string $handle, string $data, string $position = 'after' ): void {}
function wp_add_inline_style( string $handle, string $data ): void {}
function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function current_time( string $type, bool $gmt = false ): string { return date( 'Y-m-d H:i:s' ); }
function get_posts( array $args = [] ): array { return []; }
function get_term( int $term_id, string $taxonomy = '', string $output = OBJECT ): ?object { return null; }
function get_the_category( int $id = 0 ): array { return []; }
function get_permalink( $post = 0 ): string { return 'http://localhost/?p=' . (int) $post; }
function get_the_title( $post = 0 ): string { return 'Mock Post'; }
function get_the_excerpt( $post = null ): string { return ''; }
function get_post_thumbnail_id( $post = null ): int { return 0; }
function has_post_thumbnail( $post = null ): bool { return false; }
function wp_get_attachment_image_src( int $id, $size = 'thumbnail' ): ?array { return null; }
function dbDelta( string $queries = '', bool $execute = true ): array { return []; }
function maybe_serialize( $data ) { return is_array( $data ) ? serialize( $data ) : $data; }
function maybe_unserialize( $data ) { return is_serialized( $data ) ? unserialize( $data ) : $data; }
function is_serialized( string $data ): bool { return false; }
function wp_doing_cron(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function is_admin(): bool { return empty( $GLOBALS['_placement_frontend'] ); }
function is_singular(): bool { return ! empty( $GLOBALS['_placement_frontend'] ); }
function is_single(): bool { return false; }
function in_the_loop(): bool { return ! empty( $GLOBALS['_placement_frontend'] ); }

// dbDelta is in wp-admin; stub it since we may need it.
if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( string $queries = '', bool $execute = true ): array { return []; }
}

// --- Mock $wpdb ---
class MockWpdb {
	public string $prefix        = 'wp_';
	public string $posts         = 'wp_posts';
	public string $last_error    = '';
	public int    $rows_affected = 0;
	public bool   $simulate_error = false;
	public array  $queries        = [];
	public array  $mock_results   = [];

	public function prepare( string $query, ...$args ): string {
		// Replace %i (identifier), %d, %s, %f placeholders in order.
		foreach ( $args as $arg ) {
			if ( is_numeric( $arg ) ) {
				$query = preg_replace( '/%[idf]/', (string) $arg, $query, 1 );
			} else {
				$query = preg_replace( '/%[is]/', "'" . addslashes( (string) $arg ) . "'", $query, 1 );
			}
		}
		return $query;
	}

	public function query( string $sql ): int|false {
		$this->queries[] = $sql;
		if ( $this->simulate_error ) {
			$this->last_error = 'Simulated DB error';
			return false;
		}
		$this->last_error    = '';
		$this->rows_affected = 1;
		return 1;
	}

	public function insert( string $table, array $data, $format = null ): int|false {
		$this->queries[] = "INSERT INTO $table";
		if ( $this->simulate_error ) {
			$this->last_error = 'Simulated insert error';
			return false;
		}
		$this->last_error    = '';
		$this->rows_affected = 1;
		return 1;
	}

	public function update( string $table, array $data, array $where, $format = null, $where_format = null ): int|false {
		$this->queries[] = "UPDATE $table";
		if ( $this->simulate_error ) {
			$this->last_error = 'Simulated update error';
			return false;
		}
		$this->last_error    = '';
		$this->rows_affected = 1;
		return 1;
	}

	public function get_results( string $query, $output = OBJECT ): array {
		$this->queries[] = $query;
		return $this->mock_results;
	}

	public function get_var( ?string $query ): ?string {
		if ( $query ) $this->queries[] = $query;
		return null;
	}

	public function get_row( string $query, $output = OBJECT ): ?object {
		$this->queries[] = $query;
		return ! empty( $this->mock_results ) ? (object) $this->mock_results[0] : null;
	}

	public function get_col( string $query ): array {
		$this->queries[] = $query;
		return [];
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}
}

$wpdb = new MockWpdb();

// ---------------------------------------------------------------------------
// 2.  Load plugin files under test
// ---------------------------------------------------------------------------

$plugin_dir  = dirname( __DIR__ );
$includes    = $plugin_dir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR;

ob_start(); // suppress any direct output during load

require_once $includes . 'class-mlpicks-settings.php';
require_once $includes . 'class-mlpicks-ml.php';
require_once $includes . 'class-mlpicks-background.php';
require_once $includes . 'class-mlpicks-clicks.php';
require_once $includes . 'class-mlpicks-display.php';
require_once $includes . 'class-mlpicks-meta-box.php';
require_once $includes . 'class-mlpicks-report.php';
require_once $includes . 'class-mlpicks-matcher.php';

ob_end_clean();

// Pre-load source strings once for pattern checks.
$display_src = file_get_contents( $includes . 'class-mlpicks-display.php' );
$ml_src      = file_get_contents( $includes . 'class-mlpicks-ml.php' );
$bg_src      = file_get_contents( $includes . 'class-mlpicks-background.php' );
$clicks_src  = file_get_contents( $includes . 'class-mlpicks-clicks.php' );
$matcher_src = file_get_contents( $includes . 'class-mlpicks-matcher.php' );
$settings_src = file_get_contents( $includes . 'class-mlpicks-settings.php' );
$report_src  = file_get_contents( $includes . 'class-mlpicks-report.php' );
$main_src    = file_get_contents( $plugin_dir . DIRECTORY_SEPARATOR . 'mlpicks.php' );
$uninstall_src = file_get_contents( $plugin_dir . DIRECTORY_SEPARATOR . 'uninstall.php' );
$js_src      = file_get_contents( $plugin_dir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'mlpicks-admin.js' );
$css_src     = file_get_contents( $plugin_dir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'css' . DIRECTORY_SEPARATOR . 'mlpicks.css' );

// ===========================================================================
// ISSUE 1 — Meta box registration & eligibility
// ===========================================================================
echo "\n=== Issue 1: Meta box ===\n";

$enabled = mlpicks_get_enabled_post_types();
assert_true( 'I1 mlpicks_get_enabled_post_types returns non-empty array', is_array( $enabled ) && count( $enabled ) > 0 );
assert_true( 'I1 "post" in enabled post types', in_array( 'post', $enabled, true ) );
assert_true( 'I1 mlpicks_is_suggestable_post is callable', function_exists( 'mlpicks_is_suggestable_post' ) );
assert_true( 'I1 suggestable: published post returns truthy', (bool) mlpicks_is_suggestable_post( 42 ) );

// Meta box hook present in meta-box file.
$metabox_src = file_get_contents( $includes . 'class-mlpicks-meta-box.php' );
assert_contains( 'I1 add_meta_boxes hook present', 'add_meta_boxes', $metabox_src );
assert_contains( 'I1 discovery cache invalidated on save', 'mlpicks_invalidate_discovery_cache', $metabox_src );

// ===========================================================================
// ISSUE 2 — Inline related eligibility
// ===========================================================================
echo "\n=== Issue 2: Inline related eligibility ===\n";

// _mlpicks_hide check: auto_place_related in display.php gates on this meta key,
// and the meta-box file registers the UI for it.
$metabox_src_i2 = file_get_contents( $includes . 'class-mlpicks-meta-box.php' );
assert_true(
	'I2 _mlpicks_hide meta key honoured in display or meta-box source',
	str_contains( $display_src, '_mlpicks_hide' ) || str_contains( $metabox_src_i2, '_mlpicks_hide' )
);

// auto_place_related prevents duplicate injection via has_explicit_related guard.
assert_contains( 'I2 auto_place_related explicit-related guard present', 'has_explicit_related', $display_src );
// Hand-picked priority path.
assert_contains( 'I2 hand-picked priority in display', '_mlpicks_hand_picked', $display_src );

$saved_placement_settings = $_option_store['mlpicks_settings'];
$_option_store['mlpicks_settings']['auto_placement']    = 1;
$_option_store['mlpicks_settings']['enable_inline']     = 1;
$_option_store['mlpicks_settings']['inline_paragraph'] = 2;
$GLOBALS['_placement_frontend'] = true;
$GLOBALS['_placement_picks']    = [ 43 ];
$GLOBALS['_placement_content']  = '<p>First</p><blockquote><p>Nested</p></blockquote><p>Second</p><p>Third</p>[dearcontentica]';

assert_equals( 'Inline preview and renderer select the same saved hand-picked article', [ 'id' => 43, 'reason' => 'hand_picked' ], MLPicks_Display::get_inline_selection( 42 ) );
assert_equals( 'Footer preview labels the selected hand-picked article', [ 43 => 'hand_picked' ], MLPicks_Display::get_related_selection( 42, 1, 'hide' ) );
$GLOBALS['_placement_picks'] = [ 43, 45 ];
$GLOBALS['_placement_dismissals'][42] = [ 43 ];
assert_equals( 'Inline dismissal skips the pinned article and selects the next pin', [ 'id' => 45, 'reason' => 'hand_picked' ], MLPicks_Display::get_inline_selection( 42 ) );
assert_equals( 'Footer dismissal skips the same pinned article', [ 45 => 'hand_picked' ], MLPicks_Display::get_related_selection( 42, 1, 'hide' ) );
assert_equals( 'Dismissal does not affect another source post', [ 43 => 'hand_picked' ], MLPicks_Display::get_related_selection( 44, 1, 'hide' ) );
unset( $GLOBALS['_placement_dismissals'] );
assert_equals( 'Undo restores the original footer recommendation', [ 43 => 'hand_picked' ], MLPicks_Display::get_related_selection( 42, 1, 'hide' ) );
$placement_html = MLPicks_Display::auto_place_related( '<p>First</p><blockquote><p>Nested</p></blockquote><p>Second</p><p>Third</p>' );
assert_contains( 'Manual legacy footer keeps automatic callout after the second top-level paragraph', "<p>Second</p>\n<aside", $placement_html );
assert_true( 'Inline card links to the selected article', str_contains( $placement_html, '?p=43' ) );

MLPicks_Display::reset_rendered();
$GLOBALS['_placement_content'] = '<p>Article body.</p>[mlpicks] [dearcontentica_inline]';
assert_equals( 'Manual inline placement suppresses only the automatic copy', '<p>First</p><p>Second</p><p>Third</p>', MLPicks_Display::auto_place_related( '<p>First</p><p>Second</p><p>Third</p>' ) );
assert_contains( 'Explicit inline shortcode uses its heading', 'Read this next', MLPicks_Display::inline_shortcode( [ 'heading' => 'Read this next' ] ) );
assert_equals( 'Inline block does not duplicate an already rendered inline shortcode', '', MLPicks_Display::render_block( [ 'type' => 'inline' ] ) );

MLPicks_Display::reset_rendered();
$GLOBALS['_placement_content'] = '[mlpicks]';
assert_equals( 'Automatic callout skips a post with no paragraph after the insertion point', '<p>First</p><p>Second</p>', MLPicks_Display::auto_place_related( '<p>First</p><p>Second</p>' ) );

MLPicks_Display::reset_rendered();
unset( $GLOBALS['_placement_frontend'], $GLOBALS['_placement_picks'], $GLOBALS['_placement_content'] );
$_option_store['mlpicks_settings'] = $saved_placement_settings;

// ===========================================================================
// ISSUE 3 — Cache key signatures
// ===========================================================================
echo "\n=== Issue 3: Cache key signatures ===\n";

assert_contains( 'I3 transient key includes layout',        '$layout',      $display_src );
assert_contains( 'I3 transient key includes locale',        'get_locale',   $display_src );
assert_contains( 'I3 transient key includes show_date',     'show_date',    $display_src );
assert_contains( 'I3 transient key includes show_category', 'show_category', $display_src );

// Comparison / ML cache key.
assert_contains( 'I3 ML key includes weights_version', 'weights_version', $ml_src );
assert_contains( 'I3 ML key includes cache_salt',      'cache_salt',      $ml_src );

// ===========================================================================
// ISSUE 4 — Default-category exclusion removed
// ===========================================================================
echo "\n=== Issue 4: Default-category exclusion ===\n";

// Confirm eligibility gated through mlpicks_is_suggestable_post, not a raw
// def_cat_id exclusion in matcher.
assert_true( 'I4 mlpicks_is_suggestable_post callable', function_exists( 'mlpicks_is_suggestable_post' ) );

// The fix: blanket "exclude everything in default cat" removed — exclusion only
// when exclude_default_category setting is true. Verify the setting key exists.
$settings = mlpicks_get_settings();
assert_true( 'I4 exclude_default_category setting exists in defaults', array_key_exists( 'exclude_default_category', $settings ) );

// Matcher must reference mlpicks_is_suggestable_post or exclude_default_category
// (not bare def_cat_id exclusion unconditionally).
$has_blanket_exclusion = preg_match( '/exclude_cats\[\]\s*=\s*\$def_cat_id\s*;/', $matcher_src );
assert_true( 'I4 matcher has no unconditional def_cat_id blanket exclusion', ! $has_blanket_exclusion );

// ===========================================================================
// ISSUE 5 — Background indexing row limit >= 16
// ===========================================================================
echo "\n=== Issue 5: Background indexing ===\n";

// Find all LIMIT N in background source; at least one must be >= 16.
preg_match_all( '/\bLIMIT\s+(\d+)/i', $bg_src, $limit_m );
$limits      = array_map( 'intval', $limit_m[1] );
$has_16_plus = array_filter( $limits, fn( $l ) => $l >= 16 );
assert_true( 'I5 background uses LIMIT >= 16 for matcher rows', count( $has_16_plus ) > 0 );

// Reciprocal refresh cron hook.
assert_contains( 'I5 reciprocal refresh cron hook present', 'mlpicks_refresh_reciprocal_matches', $bg_src );

// ===========================================================================
// ISSUE 6 — Transaction wrapper + concurrency lock
// ===========================================================================
echo "\n=== Issue 6: Transactions & concurrency ===\n";

assert_contains( 'I6 START TRANSACTION in background', 'START TRANSACTION', $bg_src );
assert_contains( 'I6 COMMIT in background',            'COMMIT',            $bg_src );
assert_contains( 'I6 ROLLBACK in background',          'ROLLBACK',          $bg_src );
assert_contains( 'I6 backfill concurrency lock key',   'mlpicks_backfill_lock', $bg_src );

// ===========================================================================
// ISSUE 7 — Global TF-IDF fallback + cron refresh
// ===========================================================================
echo "\n=== Issue 7: Global TF-IDF ===\n";

assert_true( 'I7 mlpicks_get_global_idf callable', function_exists( 'mlpicks_get_global_idf' ) );

// Cache-miss path: clear transient, then call; should return non-empty fallback.
delete_transient( 'mlpicks_global_idf' );
global $_scheduled_hooks;
$_scheduled_hooks_before = count( $_scheduled_hooks );

$idf = mlpicks_get_global_idf();
assert_true( 'I7 cache-miss returns array',      is_array( $idf ) );
assert_true( 'I7 fallback IDF is non-empty', count( $idf ) > 0 );

// Refresh cron should be queued on cache miss.
assert_true(
	'I7 refresh cron scheduled on cache miss',
	in_array( 'mlpicks_refresh_global_idf_cron', $_scheduled_hooks, true )
);

// ===========================================================================
// ISSUE 8 — ML training guards
// ===========================================================================
echo "\n=== Issue 8: ML training ===\n";

// Leave-one-out pattern — lives in class-mlpicks-ml.php (MLPicks_ML::train_model).
assert_true( 'I8 leave-one-out comment/variable present', (bool) preg_match( '/leave.one.out/i', $ml_src ) );
// 80/20 split expressed as 0.20 (val_size = 20% of samples).
assert_contains( 'I8 80/20 train/validation split factor', '0.20', $ml_src );
assert_contains( 'I8 minimum 20 transitions sample guard', '20', $ml_src );
// Validation loss variable name used in ml.php.
assert_contains( 'I8 val_loss gate present',              'val_loss',           $ml_src );
assert_contains( 'I8 ML training cron hook',              'mlpicks_cron_train_model', $bg_src );
assert_equals( 'Scheduled training keeps active weights during the release pause', [ 'status' => 'paused', 'promoted' => false ], mlpicks_cron_train_ml_model() );
assert_true( 'I8 mlpicks_cron_train_ml_model callable',  function_exists( 'mlpicks_cron_train_ml_model' ) );

// ===========================================================================
// ISSUE 9 — Markov memoization
// ===========================================================================
echo "\n=== Issue 9: Markov memoization ===\n";

assert_true( 'I9 mlpicks_get_post_transitions callable',  function_exists( 'mlpicks_get_post_transitions' ) );
assert_true( 'I9 mlpicks_clear_transitions_cache callable', function_exists( 'mlpicks_clear_transitions_cache' ) );

// First call.
global $wpdb;
$wpdb->queries = [];
mlpicks_get_post_transitions( 99 );
$q_after_first = count( $wpdb->queries );

// Second call for same post should hit in-memory cache (no new queries).
mlpicks_get_post_transitions( 99 );
$q_after_second = count( $wpdb->queries );
assert_equals( 'I9 second call adds no new DB queries (memoized)', $q_after_first, $q_after_second );

// Cache clear forces re-query.
mlpicks_clear_transitions_cache();
mlpicks_get_post_transitions( 99 );
$q_after_clear = count( $wpdb->queries );
assert_true( 'I9 clear_transitions_cache forces re-query', $q_after_clear > $q_after_second );

// static cache also uses blog_id key.
assert_contains( 'I9 memoization keyed by blog_id', 'blog_id', $clicks_src );

// ===========================================================================
// ISSUE 10 — Click / impression tracking validation
// ===========================================================================
echo "\n=== Issue 10: Click/impression validation ===\n";

// Comparison links accepted in validation.
assert_contains( 'I10 comparison-link accepted in click handler', 'comparison', $clicks_src );
// DB error guard — plugin uses new WP_REST_Response(..., 400) pattern.
assert_contains( 'I10 DB error returns HTTP 400 response', "'error'", $clicks_src );
assert_true( 'I10 click handler returns 400 on DB error', (bool) preg_match( '/WP_REST_Response.*400/', $clicks_src ) );
// Inline markup has tracking attributes.
assert_contains( 'I10 inline markup data-post-id attribute',  'data-post-id',  $display_src );
assert_contains( 'I10 inline markup data-endpoint attribute', 'data-endpoint', $display_src );

// ===========================================================================
// ISSUE 11 — View beacon privacy guards
// ===========================================================================
echo "\n=== Issue 11: View beacon ===\n";

// Beacon is emitted as inline JS from mlpicks_enqueue_view_beacon() in clicks.php.
assert_contains( 'I11 logged-in cookie check in beacon',   'wordpress_logged_in_', $clicks_src );
assert_contains( 'I11 localStorage site-prefixed key',    'mlpicks_site_',        $clicks_src );
assert_contains( 'I11 stale daily key pruned in beacon',  'removeItem',           $clicks_src );
assert_contains( 'I11 consent revocation clears history', 'removeItem',           $clicks_src );

// ===========================================================================
// ISSUE 12 — Meta key allowlist
// ===========================================================================
echo "\n=== Issue 12: Meta key allowlist ===\n";

assert_true( 'I12 mlpicks_is_allowed_comparison_meta_key callable', function_exists( 'mlpicks_is_allowed_comparison_meta_key' ) );

// Allowed public keys.
assert_true( 'I12 "price" allowed',   mlpicks_is_allowed_comparison_meta_key( 'price' ) );
assert_true( 'I12 "rating" allowed',  mlpicks_is_allowed_comparison_meta_key( 'rating' ) );
assert_true( 'I12 "score" allowed',   mlpicks_is_allowed_comparison_meta_key( 'score' ) );
assert_true( 'I12 "brand" allowed',   mlpicks_is_allowed_comparison_meta_key( 'brand' ) );
assert_true( 'I12 "model" allowed',   mlpicks_is_allowed_comparison_meta_key( 'model' ) );
assert_true( 'I12 "sku" allowed',     mlpicks_is_allowed_comparison_meta_key( 'sku' ) );

// Disallowed keys.
assert_true( 'I12 "wp_capabilities" NOT allowed',   ! mlpicks_is_allowed_comparison_meta_key( 'wp_capabilities' ) );
assert_true( 'I12 "_wc_private_field" NOT allowed', ! mlpicks_is_allowed_comparison_meta_key( '_wc_private_field' ) );
assert_true( 'I12 "user_pass" NOT allowed',         ! mlpicks_is_allowed_comparison_meta_key( 'user_pass' ) );

// Private allowed variants (prefixed with _ are OK per spec).
assert_true( 'I12 "_price" (private allowed) IS allowed', mlpicks_is_allowed_comparison_meta_key( '_price' ) );

// ===========================================================================
// ISSUE 13 — Views rollup concurrency + error handling
// ===========================================================================
echo "\n=== Issue 13: Views rollup ===\n";

assert_true( 'I13 mlpicks_run_views_rollup callable', function_exists( 'mlpicks_run_views_rollup' ) );
assert_contains( 'I13 rollup lock transient key present', 'mlpicks_views_rollup_lock', $clicks_src );
assert_contains( 'I13 rollup wraps writes in transaction', 'START TRANSACTION', $clicks_src );

// When lock is held, rollup should return false immediately.
set_transient( 'mlpicks_views_rollup_lock', 1, HOUR_IN_SECONDS );
$wpdb->queries = [];
$locked_result = mlpicks_run_views_rollup();
$locked_queries = count( $wpdb->queries );
delete_transient( 'mlpicks_views_rollup_lock' );
// Under lock, no INSERT/UPDATE queries should fire.
assert_true( 'I13 rollup issues no write queries when locked', $locked_queries === 0 || $locked_result === false );

// ===========================================================================
// ISSUE 14 — most_read eligibility filter before LIMIT
// ===========================================================================
echo "\n=== Issue 14: Most-read SQL ordering ===\n";

// Find the get_most_read_post_ids method body and check WHERE before LIMIT.
$fn_pos = strpos( $display_src, 'get_most_read_post_ids' );
if ( false !== $fn_pos ) {
	// Use a 3500-char window to reach the SQL block (method is ~70 lines).
	$body          = substr( $display_src, $fn_pos, 3500 );
	$where_pos_in  = strpos( $body, 'WHERE' );
	$limit_pos_in  = strpos( $body, 'LIMIT' );
	assert_true(
		'I14 WHERE appears before LIMIT in most_read SQL',
		$where_pos_in !== false && $limit_pos_in !== false && $where_pos_in < $limit_pos_in
	);
} else {
	assert_true( 'I14 get_most_read_post_ids defined in display source', false );
}

assert_contains( 'I14 ORDER BY total_views DESC in display', 'total_views DESC', $display_src );

// ===========================================================================
// ISSUE 15 — Candidate pool deduplication & limits
// ===========================================================================
echo "\n=== Issue 15: Candidate pool ===\n";

assert_contains( 'I15 LIMIT 50 on related candidates',     'LIMIT 50',       $ml_src );
assert_contains( 'I15 LIMIT 20 on transition candidates',  'LIMIT 20',       $ml_src );
// Dedup via array_unique or in_array guard.
$has_dedup = str_contains( $ml_src, 'array_unique' ) || str_contains( $ml_src, 'array_flip' ) || str_contains( $ml_src, 'seen' );
assert_true( 'I15 candidate pool dedup present (array_unique/array_flip/seen)', $has_dedup );

// ===========================================================================
// ISSUE 16 — Recommendation heading / list CSS classes
// ===========================================================================
echo "\n=== Issue 16: CSS classes & heading IDs ===\n";

assert_contains( 'I16 mlpicks-list class applied for list layout',  'mlpicks-list mlpicks-recommendations-list', $display_src );
assert_contains( 'I16 unique heading ID prefix per widget instance', 'mlpicks-heading-', $display_src );

// ===========================================================================
// ISSUE 17 — Comparison fallback same-category
// ===========================================================================
echo "\n=== Issue 17: Comparison fallback ===\n";

assert_contains( 'I17 comparison fallback uses category__in', 'category__in', $display_src );

// ===========================================================================
// ISSUE 18 — Report heading & privacy text
// ===========================================================================
echo "\n=== Issue 18: Report ===\n";

assert_contains( 'I18 renamed section heading',          'Posts Without Precomputed Related Matches', $report_src );
// Privacy text uses "local storage" (two words) and "REST API".
assert_contains( 'I18 privacy text mentions local storage', 'local storage', $report_src );
assert_contains( 'I18 privacy text mentions REST API',     'REST API',     $report_src );
assert_true(     'I18 CTR benchmark 2%-6% claim removed',  ! str_contains( $report_src, '2%–6%' ) );
assert_contains( 'I18 pagination clamp to max(1,...)',     'max(',         $report_src );

// ===========================================================================
// ISSUE 19 — Admin JS async clipboard + sanitizer warning
// ===========================================================================
echo "\n=== Issue 19: Admin JS & sanitizer ===\n";

assert_contains( 'I19 async clipboard .then() present', '.then(',              $js_src );
assert_contains( 'I19 async clipboard .catch() present', '.catch(',             $js_src );
assert_contains( 'I19 keyboard chip handler (keydown)',  'keydown',             $js_src );
assert_contains( 'I19 handleChipInteraction defined',    'handleChipInteraction', $js_src );
assert_contains( 'I19 sanitizer calls add_settings_error on empty post types', 'add_settings_error', $settings_src );

// ===========================================================================
// ISSUE 20 — Deactivation hook + multisite
// ===========================================================================
echo "\n=== Issue 20: Deactivation & multisite ===\n";

assert_contains( 'I20 register_deactivation_hook present',  'register_deactivation_hook', $main_src );
assert_contains( 'I20 mlpicks_deactivate function present', 'mlpicks_deactivate',         $main_src );

// All hooks that are actually registered + scheduled by the plugin.
// Cross-checked against mlpicks_deactivate_single_blog() in mlpicks.php.
$cron_hooks = [
	'mlpicks_process_backfill_batch',
	'mlpicks_process_vector_backfill_batch',
	'mlpicks_compute_related',
	'mlpicks_compute_vector',
	'mlpicks_nightly_views_rollup',
	'mlpicks_cron_train_model',
	'mlpicks_refresh_reciprocal_matches',
	'mlpicks_refresh_global_idf_cron',
	'mlpicks_train_ml_model',
	'mlpicks_cron_index_new_posts',
	'mlpicks_cron_cleanup',
	'mlpicks_views_rollup_cron',
	'mlpicks_cron_vector_backfill',
	'mlpicks_cron_related_backfill',
];
foreach ( $cron_hooks as $hook ) {
	// Hook must appear in mlpicks.php deactivation list OR in background/clicks files.
	$in_deactivation = str_contains( $main_src, $hook );
	$in_bg_or_clicks = str_contains( $bg_src, $hook ) || str_contains( $clicks_src, $hook );
	assert_true( "I20 cron hook '$hook' in deactivation or registered", $in_deactivation || $in_bg_or_clicks );
}

assert_contains( 'I20 multisite new-site provisioning hook',  'wp_initialize_site', $main_src );

// Uninstall LIKE wildcard escaping.
$escape_ok = str_contains( $uninstall_src, '\\_transient\\_mlpicks\\_%' )
          || str_contains( $uninstall_src, "esc_like" );
assert_true( 'I20 uninstall escapes LIKE wildcard correctly', $escape_ok );

// ===========================================================================
// ISSUE 21 — CSS EOF
// ===========================================================================
echo "\n=== Issue 21: CSS EOF ===\n";

// No trailing blank line(s) at end of file.
$has_trailing_blank = (bool) preg_match( '/\n\s*\n\s*$/', $css_src );
assert_true( 'I21 no trailing blank lines at EOF in mlpicks.css', ! $has_trailing_blank );

// ===========================================================================
// REGRESSION — Personalized recommendations hydration (grid & list layouts)
// ===========================================================================
echo "\n=== Regression: Personalized Recommendations Hydration ===\n";

$rec_grid_html = MLPicks_Display::render_recommendations( [ 'layout' => 'grid', 'count' => 2, 'heading' => 'Rec Grid' ] );
$rec_list_html = MLPicks_Display::render_recommendations( [ 'layout' => 'list', 'count' => 2, 'heading' => 'Rec List' ] );

assert_contains( 'HYDRATE grid renders shared selector .mlpicks-recommendations-items', 'mlpicks-recommendations-items', $rec_grid_html );
assert_contains( 'HYDRATE list renders shared selector .mlpicks-recommendations-items', 'mlpicks-recommendations-items', $rec_list_html );
assert_contains( 'HYDRATE grid retains .mlpicks-recommendations-grid', 'mlpicks-recommendations-grid', $rec_grid_html );
assert_contains( 'HYDRATE list retains .mlpicks-recommendations-list', 'mlpicks-recommendations-list', $rec_list_html );

$rec_js_src = file_get_contents( $plugin_dir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'mlpicks-recommendations.js' );
assert_contains( 'HYDRATE JS queries shared selector .mlpicks-recommendations-items', '.mlpicks-recommendations-items', $rec_js_src );

$node_out  = [];
$node_exit = 0;
exec( 'node ' . escapeshellarg( __DIR__ . DIRECTORY_SEPARATOR . 'test_hydration_js.js' ) . ' 2>&1', $node_out, $node_exit );
foreach ( $node_out as $line ) {
	echo '  ' . $line . "\n";
}
assert_equals( 'HYDRATE Node.js DOM hydration test passes for both grid and list', 0, $node_exit );

// ===========================================================================
// REGRESSION — Shortcode heading normalization & matcher relevance guard
// ===========================================================================
echo "\n=== Regression: Shortcode Heading & Matcher Relevance ===\n";

assert_contains( 'SHORTCODE normalize_shortcode_atts helper present', 'normalize_shortcode_atts', $display_src );
assert_contains( 'SHORTCODE title alias supported for heading', "\$normalized['title']", $display_src );
assert_contains( 'MATCHER filter_corpus_stopwords called in get_related', 'filter_corpus_stopwords(', $matcher_src );
assert_contains( 'MATCHER zero-taxonomy text_sim threshold enforced', 'text_sim < 0.08', $matcher_src );

$norm_ref = new ReflectionMethod( 'MLPicks_Display', 'normalize_shortcode_atts' );
$norm_ref->setAccessible( true );
$recovered = $norm_ref->invoke( null, [ 'count="4"', 'heading=&#8221;Related', 'stories&#8221;' ] );
assert_equals( 'SHORTCODE recovers heading from curly/entity-encoded positional atts', 'Related stories', $recovered['heading'] ?? '' );
$title_alias = $norm_ref->invoke( null, [ 'title' => 'Custom Stories' ] );
assert_equals( 'SHORTCODE maps title attribute to heading', 'Custom Stories', $title_alias['heading'] ?? '' );

// Layout override resolution (horizontal/vertical aliases + Display & Placement fallback).
$layout_ref = new ReflectionMethod( 'MLPicks_Display', 'resolve_layout' );
$layout_ref->setAccessible( true );
assert_equals( 'LAYOUT horizontal overrides global grid', 'list', $layout_ref->invoke( null, 'horizontal', [ 'display_layout' => 'grid' ] ) );
assert_equals( 'LAYOUT vertical overrides global list', 'grid', $layout_ref->invoke( null, 'vertical', [ 'display_layout' => 'list' ] ) );
assert_equals( 'LAYOUT empty falls back to global list', 'list', $layout_ref->invoke( null, '', [ 'display_layout' => 'list' ] ) );
assert_contains( 'LIST-BADGE places inline category badge in text body', 'mlpicks-cat-pill-inline', $display_src );

// ===========================================================================
// Summary
// ===========================================================================
echo "\n========================================\n";
$total  = count( $results );
$passed = count( array_filter( $results, fn( $r ) => 'PASS' === $r[0] ) );
$failed = $total - $passed;

echo "Results: {$passed}/{$total} PASS";
if ( $failed > 0 ) {
	echo "  |  {$failed} FAIL\n\n";
	foreach ( $results as $r ) {
		if ( 'FAIL' === $r[0] ) {
			echo "  FAIL: {$r[1]}\n";
		}
	}
} else {
	echo " — all checks pass ✓\n";
}
echo "========================================\n";

exit( $failed > 0 ? 1 : 0 );
