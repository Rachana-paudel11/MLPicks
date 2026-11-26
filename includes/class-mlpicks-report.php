<?php
/**
 * Admin click analytics report page and privacy policy disclosure.
 *
 * @package MLPicks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}



/**
 * Register privacy policy text for site owners to disclose in their privacy policy.
 *
 * @return void
 */
function mlpicks_add_privacy_policy_content(): void {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$content = sprintf(
		'<p>%s</p><p>%s</p><p>%s</p>',
		__( 'MLPicks records anonymous, aggregated daily click, impression, and reading path transition counts when visitors view or navigate between related content suggestions. This data is stored entirely on your local WordPress database and is used solely to measure recommendation performance and click-through rates.', 'mlpicks' ),
		__( 'For personalized recommendations, the visitor\'s browser temporarily stores a recent reading history (post IDs and timestamps) in local storage on their device. When requesting tailored recommendations, these post IDs and timestamps are sent anonymously to the site\'s local REST API to rank relevant content. No personal data, user accounts, cookies, IP addresses, or HTTP referrers are logged or transmitted offsite.', 'mlpicks' ),
		__( 'Anonymous, first-order post-to-post navigation transitions are recorded in aggregate to help train the local recommendation model. Readers can clear their reading history at any time by resetting site storage.', 'mlpicks' )
	);

	wp_add_privacy_policy_content( 'MLPicks', wp_kses_post( wpautop( $content, false ) ) );
}
add_action( 'admin_init', 'mlpicks_add_privacy_policy_content' );

/**
 * Compute formatted CTR string and note indicator.
 *
 * @param int $clicks      Click count.
 * @param int $impressions Impression count.
 * @return array<string, mixed> Display text and note flag.
 */
function mlpicks_format_ctr( int $clicks, int $impressions ): array {
	if ( $impressions <= 0 ) {
		return array(
			'display' => __( 'n/a', 'mlpicks' ),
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
 * Render the MLPicks admin analytics report page.
 *
 * @return void
 */
function mlpicks_render_report_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Unauthorized access.', 'mlpicks' ), 403 );
	}

	global $wpdb;

	$table_clicks  = $wpdb->prefix . 'mlpicks_clicks';
	$table_related = $wpdb->prefix . 'mlpicks_related';
	$cutoff_30d    = gmdate( 'Y-m-d', strtotime( '-30 days' ) );

	// 1. Overall Metrics: All-Time and 30-Day Window.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$total_clicks = (int) $wpdb->get_var(
		$wpdb->prepare( 'SELECT COALESCE(SUM(clicks), 0) FROM %i', $table_clicks )
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$total_impressions = (int) $wpdb->get_var(
		$wpdb->prepare( 'SELECT COALESCE(SUM(impressions), 0) FROM %i', $table_clicks )
	);

	$sql_30d_clicks      = $wpdb->prepare(
		'SELECT COALESCE(SUM(clicks), 0) FROM %i WHERE day >= %s',
		$table_clicks,
		$cutoff_30d
	);
	$sql_30d_impressions = $wpdb->prepare(
		'SELECT COALESCE(SUM(impressions), 0) FROM %i WHERE day >= %s',
		$table_clicks,
		$cutoff_30d
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$clicks_30d = (int) $wpdb->get_var( $sql_30d_clicks );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$impressions_30d = (int) $wpdb->get_var( $sql_30d_impressions );

	// 2. Top 20 Clicked Pairs for Last 30 Days (Clicks, Impressions, and CTR).
	$sql_top_pairs = $wpdb->prepare(
		'SELECT post_id, related_post_id, SUM(clicks) AS pair_clicks, SUM(impressions) AS pair_impressions
		FROM %i
		WHERE day >= %s
		GROUP BY post_id, related_post_id
		ORDER BY pair_clicks DESC, pair_impressions DESC
		LIMIT 20',
		$table_clicks,
		$cutoff_30d
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$top_pairs = $wpdb->get_results( $sql_top_pairs );

	// 3. Top 10 Most Shown, Never Clicked (Weak Suggestions) for Last 30 Days.
	$sql_weak_pairs = $wpdb->prepare(
		'SELECT post_id, related_post_id, SUM(impressions) AS pair_impressions, SUM(clicks) AS pair_clicks
		FROM %i
		WHERE day >= %s
		GROUP BY post_id, related_post_id
		HAVING pair_clicks = 0 AND pair_impressions > 0
		ORDER BY pair_impressions DESC
		LIMIT 10',
		$table_clicks,
		$cutoff_30d
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$weak_pairs = $wpdb->get_results( $sql_weak_pairs );

	// 4. Paginated list of published posts that have no inbound precomputed related matches.
	$enabled_types = mlpicks_get_enabled_post_types();
	$settings      = mlpicks_get_settings();
	$excluded_cats = ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : array();
	$excluded_pids = ! empty( $settings['excluded_post_ids'] ) ? array_map( 'intval', $settings['excluded_post_ids'] ) : array();
	$paged         = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$per_page      = 20;
	$offset        = ( $paged - 1 ) * $per_page;

	$type_placeholders = implode( ',', array_fill( 0, count( $enabled_types ), '%s' ) );

	$extra_where  = " AND TRIM(REPLACE(p.post_title, '\xc2\xa0', '')) != '' ";
	$extra_where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm_hide WHERE pm_hide.post_id = p.ID AND pm_hide.meta_key = '_mlpicks_hide' AND pm_hide.meta_value = '1') ";

	if ( ! empty( $excluded_pids ) ) {
		$pid_placeholders = implode( ',', array_fill( 0, count( $excluded_pids ), '%d' ) );
		$extra_where     .= " AND p.ID NOT IN ($pid_placeholders) ";
	}

	if ( ! empty( $excluded_cats ) ) {
		$cat_placeholders = implode( ',', array_fill( 0, count( $excluded_cats ), '%d' ) );
		$extra_where     .= " AND p.ID NOT IN (SELECT tr.object_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'category' AND tt.term_id IN ($cat_placeholders)) ";
	}

	$where_params = $enabled_types;
	if ( ! empty( $excluded_pids ) ) {
		$where_params = array_merge( $where_params, $excluded_pids );
	}
	if ( ! empty( $excluded_cats ) ) {
		$where_params = array_merge( $where_params, $excluded_cats );
	}

	$count_params = array_merge( array( $table_related ), $where_params );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $count_params unpacked dynamically.
	$sql_count_unmatched = $wpdb->prepare(
		"SELECT COUNT(DISTINCT p.ID)
		FROM {$wpdb->posts} p
		LEFT JOIN %i r ON r.related_post_id = p.ID
		WHERE p.post_status = 'publish'
		AND p.post_password = ''
		AND p.post_type IN ($type_placeholders)
		{$extra_where}
		AND r.related_post_id IS NULL",
		...$count_params
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$total_unmatched = (int) $wpdb->get_var( $sql_count_unmatched );

	$unmatched_params = array_merge( array( $table_related ), $where_params, array( $per_page, $offset ) );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $unmatched_params unpacked dynamically.
	$sql_unmatched_posts = $wpdb->prepare(
		"SELECT p.ID, p.post_title, p.post_date, p.post_type
		FROM {$wpdb->posts} p
		LEFT JOIN %i r ON r.related_post_id = p.ID
		WHERE p.post_status = 'publish'
		AND p.post_password = ''
		AND p.post_type IN ($type_placeholders)
		{$extra_where}
		AND r.related_post_id IS NULL
		GROUP BY p.ID
		ORDER BY p.post_date DESC, p.ID DESC
		LIMIT %d OFFSET %d",
		...$unmatched_params
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$unmatched_posts = $wpdb->get_results( $sql_unmatched_posts );
	$total_pages     = (int) ceil( $total_unmatched / $per_page );
	?>
	<div class="wrap">
		<h1>
			<?php echo esc_html__( 'MLPicks Click & Suggestion Report', 'mlpicks' ); ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=mlpicks' ) ); ?>" class="page-title-action"><?php echo esc_html__( 'Settings', 'mlpicks' ); ?></a>
		</h1>

		<!-- Summary Metric Cards -->
		<div style="display: flex; gap: 20px; margin: 20px 0 30px 0; flex-wrap: wrap;">
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600; display: flex; align-items: center; justify-content: space-between;">
					<span><?php echo esc_html__( 'Total Clicks', 'mlpicks' ); ?></span>
					<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Total clicks explanation', 'mlpicks' ); ?>">
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong><?php echo esc_html__( 'Total Clicks', 'mlpicks' ); ?></strong><br>
							<?php echo esc_html__( 'Total number of times visitors clicked recommendation cards across your entire site. The subtext shows clicks from the last 30 days.', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
				<div style="font-size: 28px; font-weight: 700; color: #1d2327; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_clicks ) ); ?></div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;">
					<?php
					/* translators: %s: number of clicks */
					printf( esc_html__( 'Last 30 days: %s', 'mlpicks' ), esc_html( number_format_i18n( $clicks_30d ) ) );
					?>
				</div>
			</div>
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600; display: flex; align-items: center; justify-content: space-between;">
					<span><?php echo esc_html__( 'Total Impressions', 'mlpicks' ); ?></span>
					<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Total impressions explanation', 'mlpicks' ); ?>">
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong><?php echo esc_html__( 'Total Impressions', 'mlpicks' ); ?></strong><br>
							<?php echo esc_html__( 'Total times recommendation cards were loaded and viewed by visitors. The subtext shows impressions from the last 30 days.', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
				<div style="font-size: 28px; font-weight: 700; color: #2271b1; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_impressions ) ); ?></div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;">
					<?php
					/* translators: %s: number of impressions */
					printf( esc_html__( 'Last 30 days: %s', 'mlpicks' ), esc_html( number_format_i18n( $impressions_30d ) ) );
					?>
				</div>
			</div>
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600; display: flex; align-items: center; justify-content: space-between;">
					<span><?php echo esc_html__( 'Average CTR (30 Days)', 'mlpicks' ); ?></span>
					<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Average CTR explanation', 'mlpicks' ); ?>">
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong><?php echo esc_html__( 'Click-Through Rate (CTR)', 'mlpicks' ); ?></strong><br>
							<?php echo esc_html__( 'Calculated as (Clicks ÷ Impressions) over the last 30 days. Higher CTR indicates strong reader interest in recommendation cards.', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
				<div style="font-size: 28px; font-weight: 700; color: #007017; margin-top: 6px;">
					<?php
					$avg_ctr = mlpicks_format_ctr( $clicks_30d, $impressions_30d );
					echo esc_html( $avg_ctr['display'] );
					?>
				</div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;"><?php echo esc_html__( 'Across all suggestions', 'mlpicks' ); ?></div>
			</div>
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600; display: flex; align-items: center; justify-content: space-between;">
					<span><?php echo esc_html__( 'Posts Without Precomputed Related Matches', 'mlpicks' ); ?></span>
					<span class="mlpicks-tooltip-wrap mlpicks-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Posts without precomputed matches explanation', 'mlpicks' ); ?>">
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="mlpicks-tooltip-text" role="tooltip">
							<strong><?php echo esc_html__( 'Posts Without Precomputed Related Matches', 'mlpicks' ); ?></strong><br>
							<?php echo esc_html__( 'Eligible published posts that currently have no inbound precomputed related match in the recommendations table. Adding shared categories or tags, or running backfill, helps connect them.', 'mlpicks' ); ?>
						</span>
					</span>
				</div>
				<div style="font-size: 28px; font-weight: 700; color: #d63638; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_unmatched ) ); ?></div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;"><?php echo esc_html__( 'Eligible but not matched', 'mlpicks' ); ?></div>
			</div>
		</div>

		<!-- Section 1: Top 20 Clicked Pairs (Last 30 Days) -->
		<h2>
			<?php echo esc_html__( 'Top 20 Most Clicked Suggestions (Last 30 Days)', 'mlpicks' ); ?>
			<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Top clicked suggestions explanation', 'mlpicks' ); ?>">
				<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
				<span class="mlpicks-tooltip-text" role="tooltip">
					<strong><?php echo esc_html__( 'High-Performing Links', 'mlpicks' ); ?></strong><br>
					<?php echo esc_html__( 'The most effective suggestion pairs driving readers to stay longer and explore more content on your site.', 'mlpicks' ); ?>
				</span>
			</span>
		</h2>
		<p class="description"><?php echo esc_html__( 'Highest performing suggestion relationships across your site over the past 30 days.', 'mlpicks' ); ?></p>

		<?php if ( empty( $top_pairs ) ) : ?>
			<div class="notice notice-info inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'No click events recorded in the last 30 days yet.', 'mlpicks' ); ?></p></div>
		<?php else : ?>
			<?php $has_top_pair_note = false; ?>
			<table class="widefat striped" style="margin-top: 10px;">
				<thead>
					<tr>
						<th style="width: 50px;"><?php echo esc_html__( 'Rank', 'mlpicks' ); ?></th>
						<th>
							<?php echo esc_html__( 'Source Post', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Source post explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Source Post', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( 'The article the reader was viewing when the recommendation was shown.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
						<th>
							<?php echo esc_html__( 'Suggested Post (Clicked)', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Suggested post explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Suggested Post (Clicked)', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( 'The recommended related post that the reader found interesting and clicked on.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 130px; text-align: right;">
							<?php echo esc_html__( 'Impressions', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap mlpicks-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Impressions explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Impressions', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( 'Number of times this specific suggestion pair was loaded and displayed in the last 30 days.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 110px; text-align: right;">
							<?php echo esc_html__( 'Clicks', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap mlpicks-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Clicks explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Clicks', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( 'Number of times readers clicked this specific suggestion pair in the last 30 days.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 110px; text-align: right;">
							<?php echo esc_html__( 'CTR', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap mlpicks-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Click-through rate explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Click-Through Rate (CTR)', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( 'Percentage of views that generated a click (Clicks ÷ Impressions). Asterisk (*) indicates an estimated cap due to ad-blockers or browser caching.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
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
						$ctr_data  = mlpicks_format_ctr( (int) $pair->pair_clicks, (int) $pair->pair_impressions );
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
					<em>* <?php echo esc_html__( 'Note: CTR is capped at 100% (or shown as n/a) where clicks exceed impressions due to page caching, ad-blockers, or clicks recorded prior to impression tracking.', 'mlpicks' ); ?></em>
				</p>
			<?php endif; ?>
		<?php endif; ?>

		<hr style="margin: 40px 0 30px 0;" />

		<!-- Section 2: Most Shown, Never Clicked (Weak Suggestions) -->
		<h2>
			<?php echo esc_html__( 'Most Shown, Never Clicked (Last 30 Days)', 'mlpicks' ); ?>
			<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Weak suggestions explanation', 'mlpicks' ); ?>">
				<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
				<span class="mlpicks-tooltip-text" role="tooltip">
					<strong><?php echo esc_html__( 'Weak Suggestions', 'mlpicks' ); ?></strong><br>
					<?php echo esc_html__( 'These recommendations are shown frequently but have 0 clicks. This can indicate that the two topics are not naturally related, or the suggestion headline is unappealing.', 'mlpicks' ); ?>
				</span>
			</span>
		</h2>
		<p class="description"><?php echo esc_html__( 'Top 10 suggestions with high impressions but zero clicks over the last 30 days. These may represent weak recommendation matches.', 'mlpicks' ); ?></p>

		<?php if ( empty( $weak_pairs ) ) : ?>
			<div class="notice notice-info inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'No unclicked suggestion impressions recorded in the last 30 days.', 'mlpicks' ); ?></p></div>
		<?php else : ?>
			<table class="widefat striped" style="margin-top: 10px;">
				<thead>
					<tr>
						<th style="width: 50px;"><?php echo esc_html__( 'Rank', 'mlpicks' ); ?></th>
						<th>
							<?php echo esc_html__( 'Source Post', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Source post explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Source Post', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( 'The article the reader was viewing when this suggestion was displayed.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
						<th>
							<?php echo esc_html__( 'Suggested Post (Never Clicked)', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Suggested post explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Unclicked Suggestion', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( 'The recommended article that readers ignored despite repeated impressions.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 130px; text-align: right;">
							<?php echo esc_html__( 'Impressions', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap mlpicks-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Impressions explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Impressions', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( 'Number of times this unclicked suggestion was shown in the last 30 days.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 110px; text-align: right;">
							<?php echo esc_html__( 'Clicks', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap mlpicks-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Clicks explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Clicks', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( 'Zero clicks recorded across all impressions in the last 30 days.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 110px; text-align: right;">
							<?php echo esc_html__( 'CTR', 'mlpicks' ); ?>
							<span class="mlpicks-tooltip-wrap mlpicks-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Click-through rate explanation', 'mlpicks' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="mlpicks-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'CTR', 'mlpicks' ); ?></strong><br>
									<?php echo esc_html__( '0.0% conversion rate indicates weak contextual relevance or unengaging titles.', 'mlpicks' ); ?>
								</span>
							</span>
						</th>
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

		<!-- Section 3: Posts Without Precomputed Related Matches -->
		<h2>
			<?php echo esc_html__( 'Posts Without Precomputed Related Matches', 'mlpicks' ); ?>
			<span class="mlpicks-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Posts without precomputed matches explanation', 'mlpicks' ); ?>">
				<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
				<span class="mlpicks-tooltip-text" role="tooltip">
					<strong><?php echo esc_html__( 'Posts Without Matches', 'mlpicks' ); ?></strong><br>
					<?php echo esc_html__( 'Eligible published posts in enabled post types that currently have no inbound precomputed related match in the recommendations table. Adding shared categories or tags, or running backfill, helps connect them.', 'mlpicks' ); ?>
				</span>
			</span>
		</h2>
		<p class="description"><?php echo esc_html__( 'Published posts in enabled post types that currently have no inbound precomputed related match in the recommendations table.', 'mlpicks' ); ?></p>

		<?php if ( empty( $unmatched_posts ) ) : ?>
			<div class="notice notice-success inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'Great news! All published posts are currently suggested by at least one other post.', 'mlpicks' ); ?></p></div>
		<?php else : ?>
			<table class="widefat striped" style="margin-top: 10px;">
				<thead>
					<tr>
						<th style="width: 80px;"><?php echo esc_html__( 'ID', 'mlpicks' ); ?></th>
						<th><?php echo esc_html__( 'Title', 'mlpicks' ); ?></th>
						<th style="width: 120px;"><?php echo esc_html__( 'Type', 'mlpicks' ); ?></th>
						<th style="width: 160px;"><?php echo esc_html__( 'Published Date', 'mlpicks' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $unmatched_posts as $unmatched ) : ?>
						<tr>
							<td>#<?php echo absint( $unmatched->ID ); ?></td>
							<td>
								<a href="<?php echo esc_url( get_edit_post_link( $unmatched->ID ) ); ?>">
									<strong><?php echo esc_html( $unmatched->post_title ? $unmatched->post_title : __( '(no title)', 'mlpicks' ) ); ?></strong>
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
				<div class="tablenav" style="margin-top: 15px;">
					<div class="tablenav-pages">
						<?php
						$pagination_args = array(
							'base'      => add_query_arg( 'paged', '%#%', admin_url( 'admin.php?page=mlpicks-report' ) ),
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
