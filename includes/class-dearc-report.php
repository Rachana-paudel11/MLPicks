<?php
/**
 * Admin click analytics report page and privacy policy disclosure.
 *
 * @package DearContentica
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Register DearContentica report page under Tools menu.
 *
 * @return void
 */
function dearc_register_report_menu(): void {
	add_management_page(
		__( 'DearContentica Report', 'dearcontentica' ),
		__( 'DearContentica Report', 'dearcontentica' ),
		'manage_options',
		'dearcontentica-report',
		'dearc_render_report_page'
	);
}
add_action( 'admin_menu', 'dearc_register_report_menu' );

/**
 * Register privacy policy text for site owners to disclose in their privacy policy.
 *
 * @return void
 */
function dearc_add_privacy_policy_content(): void {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$content = sprintf(
		'<p>%s</p><p>%s</p>',
		__( 'DearContentica records anonymous, aggregated daily click and impression counts when visitors view or navigate between related content suggestions. This data is stored entirely on your local WordPress database and is used solely to measure recommendation performance and click-through rates.', 'dearcontentica' ),
		__( 'DearContentica does NOT collect, store, or transmit any personal data. It does not log IP addresses, user accounts, cookies, browser user agents, or HTTP referrers.', 'dearcontentica' )
	);

	wp_add_privacy_policy_content( 'DearContentica', wp_kses_post( wpautop( $content, false ) ) );
}
add_action( 'admin_init', 'dearc_add_privacy_policy_content' );

/**
 * Render the DearContentica admin analytics report page.
 *
 * @return void
 */
function dearc_render_report_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Unauthorized access.', 'dearcontentica' ), 403 );
	}

	global $wpdb;

	$table_clicks  = $wpdb->prefix . 'dearc_clicks';
	$table_related = $wpdb->prefix . 'dearc_related';
	$cutoff_30d    = gmdate( 'Y-m-d', strtotime( '-30 days' ) );

	// 1. Overall Click Metrics.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	$total_clicks = (int) $wpdb->get_var( "SELECT COALESCE(SUM(clicks), 0) FROM {$table_clicks}" );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	$sql_30d_clicks = $wpdb->prepare(
		"SELECT COALESCE(SUM(clicks), 0) FROM {$table_clicks} WHERE day >= %s",
		$cutoff_30d
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql_30d_clicks is prepared above.
	$clicks_30d = (int) $wpdb->get_var( $sql_30d_clicks );

	// 2. Top 20 Clicked Pairs for Last 30 Days.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	$sql_top_pairs = $wpdb->prepare(
		"SELECT post_id, related_post_id, SUM(clicks) AS pair_clicks 
		FROM {$table_clicks} 
		WHERE day >= %s 
		GROUP BY post_id, related_post_id 
		ORDER BY pair_clicks DESC 
		LIMIT 20",
		$cutoff_30d
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql_top_pairs is prepared above.
	$top_pairs = $wpdb->get_results( $sql_top_pairs );

	// 3. Paginated list of published posts that have never been suggested.
	$enabled_types = dearc_get_enabled_post_types();
	$paged         = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$per_page      = 20;
	$offset        = ( $paged - 1 ) * $per_page;

	$type_placeholders = implode( ',', array_fill( 0, count( $enabled_types ), '%s' ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name and IN clause cannot be prepared with %s.
	// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic IN placeholders.
	// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $enabled_types unpacked dynamically.
	$sql_count_unmatched = $wpdb->prepare(
		"SELECT COUNT(DISTINCT p.ID) 
		FROM {$wpdb->posts} p 
		LEFT JOIN {$table_related} r ON r.related_post_id = p.ID 
		WHERE p.post_status = 'publish' 
		AND p.post_password = '' 
		AND p.post_type IN ($type_placeholders) 
		AND r.related_post_id IS NULL",
		...$enabled_types
	);
	// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql_count_unmatched is prepared above.
	$total_unmatched = (int) $wpdb->get_var( $sql_count_unmatched );

	$unmatched_params = array_merge( $enabled_types, array( $per_page, $offset ) );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name and IN clause cannot be prepared with %s.
	// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic IN placeholders.
	// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $unmatched_params unpacked dynamically.
	$sql_unmatched_posts = $wpdb->prepare(
		"SELECT p.ID, p.post_title, p.post_date, p.post_type 
		FROM {$wpdb->posts} p 
		LEFT JOIN {$table_related} r ON r.related_post_id = p.ID 
		WHERE p.post_status = 'publish' 
		AND p.post_password = '' 
		AND p.post_type IN ($type_placeholders) 
		AND r.related_post_id IS NULL 
		GROUP BY p.ID 
		ORDER BY p.post_date DESC 
		LIMIT %d OFFSET %d",
		...$unmatched_params
	);
	// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql_unmatched_posts is prepared above.
	$unmatched_posts = $wpdb->get_results( $sql_unmatched_posts );
	$total_pages     = (int) ceil( $total_unmatched / $per_page );
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( 'DearContentica Click & Suggestion Report', 'dearcontentica' ); ?></h1>

		<!-- Summary Metric Cards -->
		<div style="display: flex; gap: 20px; margin: 20px 0 30px 0; max-width: 900px;">
			<div style="flex: 1; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600;"><?php echo esc_html__( 'Total Clicks (All-Time)', 'dearcontentica' ); ?></div>
				<div style="font-size: 28px; font-weight: 700; color: #1d2327; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_clicks ) ); ?></div>
			</div>
			<div style="flex: 1; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600;"><?php echo esc_html__( 'Clicks (Last 30 Days)', 'dearcontentica' ); ?></div>
				<div style="font-size: 28px; font-weight: 700; color: #2271b1; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $clicks_30d ) ); ?></div>
			</div>
			<div style="flex: 1; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600;"><?php echo esc_html__( 'Never-Suggested Posts', 'dearcontentica' ); ?></div>
				<div style="font-size: 28px; font-weight: 700; color: #d63638; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_unmatched ) ); ?></div>
			</div>
		</div>

		<!-- Section 1: Top 20 Clicked Pairs (Last 30 Days) -->
		<h2><?php echo esc_html__( 'Top 20 Most Clicked Suggestions (Last 30 Days)', 'dearcontentica' ); ?></h2>
		<p class="description"><?php echo esc_html__( 'Highest performing suggestion relationships across your site over the past 30 days.', 'dearcontentica' ); ?></p>

		<?php if ( empty( $top_pairs ) ) : ?>
			<div class="notice notice-info inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'No click events recorded in the last 30 days yet.', 'dearcontentica' ); ?></p></div>
		<?php else : ?>
			<table class="widefat striped" style="max-width: 1000px; margin-top: 10px;">
				<thead>
					<tr>
						<th style="width: 60px;"><?php echo esc_html__( 'Rank', 'dearcontentica' ); ?></th>
						<th><?php echo esc_html__( 'Source Post', 'dearcontentica' ); ?></th>
						<th><?php echo esc_html__( 'Suggested Post (Clicked)', 'dearcontentica' ); ?></th>
						<th style="width: 140px; text-align: right;"><?php echo esc_html__( 'Clicks', 'dearcontentica' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					$rank = 1;
					foreach ( $top_pairs as $pair ) :
						$src_title = get_the_title( $pair->post_id );
						$rel_title = get_the_title( $pair->related_post_id );
						$src_link  = get_edit_post_link( $pair->post_id );
						$rel_link  = get_edit_post_link( $pair->related_post_id );
						?>
						<tr>
							<td><strong>#<?php echo absint( $rank++ ); ?></strong></td>
							<td>
								<?php if ( $src_link ) : ?>
									<a href="<?php echo esc_url( $src_link ); ?>"><strong><?php echo esc_html( $src_title ? $src_title : '#' . $pair->post_id ); ?></strong></a>
								<?php else : ?>
									<?php echo esc_html( $src_title ? $src_title : '#' . $pair->post_id ); ?>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $rel_link ) : ?>
									<a href="<?php echo esc_url( $rel_link ); ?>"><?php echo esc_html( $rel_title ? $rel_title : '#' . $pair->related_post_id ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $rel_title ? $rel_title : '#' . $pair->related_post_id ); ?>
								<?php endif; ?>
							</td>
							<td style="text-align: right; font-weight: 600; font-family: monospace; font-size: 14px;">
								<?php echo esc_html( number_format_i18n( (int) $pair->pair_clicks ) ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<hr style="margin: 40px 0 30px 0;" />

		<!-- Section 2: Never-Suggested Published Posts -->
		<h2><?php echo esc_html__( 'Published Posts Never Suggested', 'dearcontentica' ); ?></h2>
		<p class="description"><?php echo esc_html__( 'Published posts in enabled post types that have not been matched as a suggestion for any other content.', 'dearcontentica' ); ?></p>

		<?php if ( empty( $unmatched_posts ) ) : ?>
			<div class="notice notice-success inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'Great news! All published posts are currently suggested by at least one other post.', 'dearcontentica' ); ?></p></div>
		<?php else : ?>
			<table class="widefat striped" style="max-width: 1000px; margin-top: 10px;">
				<thead>
					<tr>
						<th style="width: 80px;"><?php echo esc_html__( 'ID', 'dearcontentica' ); ?></th>
						<th><?php echo esc_html__( 'Title', 'dearcontentica' ); ?></th>
						<th style="width: 120px;"><?php echo esc_html__( 'Type', 'dearcontentica' ); ?></th>
						<th style="width: 160px;"><?php echo esc_html__( 'Published Date', 'dearcontentica' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $unmatched_posts as $unmatched ) : ?>
						<tr>
							<td>#<?php echo absint( $unmatched->ID ); ?></td>
							<td>
								<a href="<?php echo esc_url( get_edit_post_link( $unmatched->ID ) ); ?>">
									<strong><?php echo esc_html( $unmatched->post_title ? $unmatched->post_title : __( '(no title)', 'dearcontentica' ) ); ?></strong>
								</a>
							</td>
							<td><code><?php echo esc_html( $unmatched->post_type ); ?></code></td>
							<td><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $unmatched->post_date ) ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<!-- Pagination -->
			<?php if ( $total_pages > 1 ) : ?>
				<div class="tablenav" style="max-width: 1000px; margin-top: 15px;">
					<div class="tablenav-pages">
						<?php
						$pagination_args = array(
							'base'      => add_query_arg( 'paged', '%#%' ),
							'format'    => '',
							'prev_text' => '&laquo;',
							'next_text' => '&raquo;',
							'total'     => $total_pages,
							'current'   => $paged,
						);
						echo wp_kses_post( paginate_links( $pagination_args ) );
						?>
					</div>
				</div>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
}
