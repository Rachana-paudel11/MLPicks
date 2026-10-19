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
 * Compute formatted CTR string and note indicator.
 *
 * @param int $clicks      Click count.
 * @param int $impressions Impression count.
 * @return array<string, mixed> Display text and note flag.
 */
function dearc_format_ctr( int $clicks, int $impressions ): array {
	if ( $impressions <= 0 ) {
		return array(
			'display' => __( 'n/a', 'dearcontentica' ),
			'note'    => false,
		);
	}

	if ( $clicks > $impressions ) {
		return array(
			'display' => '100%*',
			'note'    => true,
		);
	}

	$ctr = round( ( $clicks / $impressions ) * 100, 1 );
	return array(
		'display' => number_format_i18n( $ctr, 1 ) . '%',
		'note'    => false,
	);
}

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

	// 1. Overall Metrics: All-Time and 30-Day Window.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$total_clicks = (int) $wpdb->get_var( "SELECT COALESCE(SUM(clicks), 0) FROM {$table_clicks}" );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$total_impressions = (int) $wpdb->get_var( "SELECT COALESCE(SUM(impressions), 0) FROM {$table_clicks}" );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	$sql_30d_clicks      = $wpdb->prepare(
		"SELECT COALESCE(SUM(clicks), 0) FROM {$table_clicks} WHERE day >= %s",
		$cutoff_30d
	);
	$sql_30d_impressions = $wpdb->prepare(
		"SELECT COALESCE(SUM(impressions), 0) FROM {$table_clicks} WHERE day >= %s",
		$cutoff_30d
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$clicks_30d = (int) $wpdb->get_var( $sql_30d_clicks );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$impressions_30d = (int) $wpdb->get_var( $sql_30d_impressions );

	// 2. Top 20 Clicked Pairs for Last 30 Days (Clicks, Impressions, and CTR).
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	$sql_top_pairs = $wpdb->prepare(
		"SELECT post_id, related_post_id, SUM(clicks) AS pair_clicks, SUM(impressions) AS pair_impressions 
		FROM {$table_clicks} 
		WHERE day >= %s 
		GROUP BY post_id, related_post_id 
		ORDER BY pair_clicks DESC, pair_impressions DESC 
		LIMIT 20",
		$cutoff_30d
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$top_pairs = $wpdb->get_results( $sql_top_pairs );

	// 3. Top 10 Most Shown, Never Clicked (Weak Suggestions) for Last 30 Days.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name cannot be prepared with %s.
	$sql_weak_pairs = $wpdb->prepare(
		"SELECT post_id, related_post_id, SUM(impressions) AS pair_impressions, SUM(clicks) AS pair_clicks 
		FROM {$table_clicks} 
		WHERE day >= %s 
		GROUP BY post_id, related_post_id 
		HAVING pair_clicks = 0 AND pair_impressions > 0 
		ORDER BY pair_impressions DESC 
		LIMIT 10",
		$cutoff_30d
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$weak_pairs = $wpdb->get_results( $sql_weak_pairs );

	// 4. Paginated list of published posts that have never been suggested.
	$enabled_types = dearc_get_enabled_post_types();
	$paged         = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$per_page      = 20;
	$offset        = ( $paged - 1 ) * $per_page;

	$type_placeholders = implode( ',', array_fill( 0, count( $enabled_types ), '%s' ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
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
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$total_unmatched = (int) $wpdb->get_var( $sql_count_unmatched );

	$unmatched_params = array_merge( $enabled_types, array( $per_page, $offset ) );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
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
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$unmatched_posts = $wpdb->get_results( $sql_unmatched_posts );
	$total_pages     = (int) ceil( $total_unmatched / $per_page );
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( 'DearContentica Click & Suggestion Report', 'dearcontentica' ); ?></h1>

		<!-- Summary Metric Cards -->
		<div style="display: flex; gap: 20px; margin: 20px 0 30px 0; max-width: 1000px; flex-wrap: wrap;">
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600;"><?php echo esc_html__( 'Total Clicks', 'dearcontentica' ); ?></div>
				<div style="font-size: 28px; font-weight: 700; color: #1d2327; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_clicks ) ); ?></div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;">
					<?php
					/* translators: %s: number of clicks */
					printf( esc_html__( 'Last 30 days: %s', 'dearcontentica' ), esc_html( number_format_i18n( $clicks_30d ) ) );
					?>
				</div>
			</div>
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600;"><?php echo esc_html__( 'Total Impressions', 'dearcontentica' ); ?></div>
				<div style="font-size: 28px; font-weight: 700; color: #2271b1; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_impressions ) ); ?></div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;">
					<?php
					/* translators: %s: number of impressions */
					printf( esc_html__( 'Last 30 days: %s', 'dearcontentica' ), esc_html( number_format_i18n( $impressions_30d ) ) );
					?>
				</div>
			</div>
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600;"><?php echo esc_html__( 'Average CTR (30 Days)', 'dearcontentica' ); ?></div>
				<div style="font-size: 28px; font-weight: 700; color: #007017; margin-top: 6px;">
					<?php
					$avg_ctr = dearc_format_ctr( $clicks_30d, $impressions_30d );
					echo esc_html( $avg_ctr['display'] );
					?>
				</div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;"><?php echo esc_html__( 'Across all suggestions', 'dearcontentica' ); ?></div>
			</div>
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600;"><?php echo esc_html__( 'Never-Suggested Posts', 'dearcontentica' ); ?></div>
				<div style="font-size: 28px; font-weight: 700; color: #d63638; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_unmatched ) ); ?></div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;"><?php echo esc_html__( 'Published but not matched', 'dearcontentica' ); ?></div>
			</div>
		</div>

		<!-- Section 1: Top 20 Clicked Pairs (Last 30 Days) -->
		<h2><?php echo esc_html__( 'Top 20 Most Clicked Suggestions (Last 30 Days)', 'dearcontentica' ); ?></h2>
		<p class="description"><?php echo esc_html__( 'Highest performing suggestion relationships across your site over the past 30 days.', 'dearcontentica' ); ?></p>

		<?php if ( empty( $top_pairs ) ) : ?>
			<div class="notice notice-info inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'No click events recorded in the last 30 days yet.', 'dearcontentica' ); ?></p></div>
		<?php else : ?>
			<?php $has_top_pair_note = false; ?>
			<table class="widefat striped" style="max-width: 1000px; margin-top: 10px;">
				<thead>
					<tr>
						<th style="width: 50px;"><?php echo esc_html__( 'Rank', 'dearcontentica' ); ?></th>
						<th><?php echo esc_html__( 'Source Post', 'dearcontentica' ); ?></th>
						<th><?php echo esc_html__( 'Suggested Post (Clicked)', 'dearcontentica' ); ?></th>
						<th style="width: 120px; text-align: right;"><?php echo esc_html__( 'Impressions', 'dearcontentica' ); ?></th>
						<th style="width: 100px; text-align: right;"><?php echo esc_html__( 'Clicks', 'dearcontentica' ); ?></th>
						<th style="width: 100px; text-align: right;"><?php echo esc_html__( 'CTR', 'dearcontentica' ); ?></th>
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
						$ctr_data  = dearc_format_ctr( (int) $pair->pair_clicks, (int) $pair->pair_impressions );
						if ( $ctr_data['note'] ) {
							$has_top_pair_note = true;
						}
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
							<td style="text-align: right; font-family: monospace; font-size: 13px;">
								<?php echo esc_html( number_format_i18n( (int) $pair->pair_impressions ) ); ?>
							</td>
							<td style="text-align: right; font-weight: 600; font-family: monospace; font-size: 13px;">
								<?php echo esc_html( number_format_i18n( (int) $pair->pair_clicks ) ); ?>
							</td>
							<td style="text-align: right; font-weight: 600; font-family: monospace; font-size: 13px;">
								<?php echo esc_html( $ctr_data['display'] ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $has_top_pair_note ) : ?>
				<p class="description" style="margin-top: 8px;">
					<em>* <?php echo esc_html__( 'Note: CTR is capped at 100% (or shown as n/a) where clicks exceed impressions due to page caching, ad-blockers, or clicks recorded prior to impression tracking.', 'dearcontentica' ); ?></em>
				</p>
			<?php endif; ?>
		<?php endif; ?>

		<hr style="margin: 40px 0 30px 0;" />

		<!-- Section 2: Most Shown, Never Clicked (Weak Suggestions) -->
		<h2><?php echo esc_html__( 'Most Shown, Never Clicked (Last 30 Days)', 'dearcontentica' ); ?></h2>
		<p class="description"><?php echo esc_html__( 'Top 10 suggestions with high impressions but zero clicks over the last 30 days. These may represent weak recommendation matches.', 'dearcontentica' ); ?></p>

		<?php if ( empty( $weak_pairs ) ) : ?>
			<div class="notice notice-info inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'No unclicked suggestion impressions recorded in the last 30 days.', 'dearcontentica' ); ?></p></div>
		<?php else : ?>
			<table class="widefat striped" style="max-width: 1000px; margin-top: 10px;">
				<thead>
					<tr>
						<th style="width: 50px;"><?php echo esc_html__( 'Rank', 'dearcontentica' ); ?></th>
						<th><?php echo esc_html__( 'Source Post', 'dearcontentica' ); ?></th>
						<th><?php echo esc_html__( 'Suggested Post (Never Clicked)', 'dearcontentica' ); ?></th>
						<th style="width: 120px; text-align: right;"><?php echo esc_html__( 'Impressions', 'dearcontentica' ); ?></th>
						<th style="width: 100px; text-align: right;"><?php echo esc_html__( 'Clicks', 'dearcontentica' ); ?></th>
						<th style="width: 100px; text-align: right;"><?php echo esc_html__( 'CTR', 'dearcontentica' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					$weak_rank = 1;
					foreach ( $weak_pairs as $w_pair ) :
						$w_src_title = get_the_title( $w_pair->post_id );
						$w_rel_title = get_the_title( $w_pair->related_post_id );
						$w_src_link  = get_edit_post_link( $w_pair->post_id );
						$w_rel_link  = get_edit_post_link( $w_pair->related_post_id );
						?>
						<tr>
							<td><strong>#<?php echo absint( $weak_rank++ ); ?></strong></td>
							<td>
								<?php if ( $w_src_link ) : ?>
									<a href="<?php echo esc_url( $w_src_link ); ?>"><strong><?php echo esc_html( $w_src_title ? $w_src_title : '#' . $w_pair->post_id ); ?></strong></a>
								<?php else : ?>
									<?php echo esc_html( $w_src_title ? $w_src_title : '#' . $w_pair->post_id ); ?>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $w_rel_link ) : ?>
									<a href="<?php echo esc_url( $w_rel_link ); ?>"><?php echo esc_html( $w_rel_title ? $w_rel_title : '#' . $w_pair->related_post_id ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $w_rel_title ? $w_rel_title : '#' . $w_pair->related_post_id ); ?>
								<?php endif; ?>
							</td>
							<td style="text-align: right; font-family: monospace; font-size: 13px;">
								<?php echo esc_html( number_format_i18n( (int) $w_pair->pair_impressions ) ); ?>
							</td>
							<td style="text-align: right; font-weight: 600; font-family: monospace; font-size: 13px; color: #646970;">
								0
							</td>
							<td style="text-align: right; font-weight: 600; font-family: monospace; font-size: 13px; color: #646970;">
								0.0%
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<hr style="margin: 40px 0 30px 0;" />

		<!-- Section 3: Published Posts Never Suggested -->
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
