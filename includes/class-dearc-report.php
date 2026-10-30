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
		<style>
			.dearc-tooltip-wrap {
				position: relative;
				display: inline-flex;
				align-items: center;
				cursor: help;
				vertical-align: middle;
			}
			.dearc-tooltip-wrap .dashicons {
				color: #8c8f94;
				font-size: 16px;
				width: 16px;
				height: 16px;
				line-height: 1;
				margin-left: 5px;
				transition: color 0.15s ease;
			}
			.dearc-tooltip-wrap:hover .dashicons,
			.dearc-tooltip-wrap:focus .dashicons {
				color: #2271b1;
			}
			.dearc-tooltip-wrap .dearc-tooltip-text {
				visibility: hidden;
				opacity: 0;
				position: absolute;
				z-index: 99999;
				bottom: calc(100% + 8px);
				left: 50%;
				transform: translateX(-50%);
				width: 250px;
				background-color: #1d2327;
				color: #fff;
				text-align: left;
				border-radius: 4px;
				padding: 8px 12px;
				font-size: 12px;
				line-height: 1.4;
				box-shadow: 0 3px 10px rgba(0,0,0,0.25);
				transition: opacity 0.15s ease, visibility 0.15s ease;
				pointer-events: none;
				white-space: normal;
				font-weight: normal;
				text-transform: none;
			}
			.dearc-tooltip-wrap.dearc-tooltip-right .dearc-tooltip-text {
				left: auto;
				right: 0;
				transform: none;
			}
			.dearc-tooltip-wrap.dearc-tooltip-right .dearc-tooltip-text::after {
				left: auto;
				right: 10px;
				margin-left: 0;
			}
			.dearc-tooltip-wrap .dearc-tooltip-text::after {
				content: '';
				position: absolute;
				top: 100%;
				left: 50%;
				margin-left: -5px;
				border-width: 5px;
				border-style: solid;
				border-color: #1d2327 transparent transparent transparent;
			}
			.dearc-tooltip-wrap:hover .dearc-tooltip-text,
			.dearc-tooltip-wrap:focus-within .dearc-tooltip-text {
				visibility: visible;
				opacity: 1;
			}
		</style>
		<h1>
			<?php echo esc_html__( 'DearContentica Click & Suggestion Report', 'dearcontentica' ); ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=dearcontentica' ) ); ?>" class="page-title-action"><?php echo esc_html__( 'Settings', 'dearcontentica' ); ?></a>
		</h1>

		<!-- Summary Metric Cards -->
		<div style="display: flex; gap: 20px; margin: 20px 0 30px 0; flex-wrap: wrap;">
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600; display: flex; align-items: center; justify-content: space-between;">
					<span><?php echo esc_html__( 'Total Clicks', 'dearcontentica' ); ?></span>
					<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Total clicks explanation', 'dearcontentica' ); ?>">
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong><?php echo esc_html__( 'Total Clicks', 'dearcontentica' ); ?></strong><br>
							<?php echo esc_html__( 'Total number of times visitors clicked recommendation cards across your entire site. The subtext shows clicks from the last 30 days.', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
				<div style="font-size: 28px; font-weight: 700; color: #1d2327; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_clicks ) ); ?></div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;">
					<?php
					/* translators: %s: number of clicks */
					printf( esc_html__( 'Last 30 days: %s', 'dearcontentica' ), esc_html( number_format_i18n( $clicks_30d ) ) );
					?>
				</div>
			</div>
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600; display: flex; align-items: center; justify-content: space-between;">
					<span><?php echo esc_html__( 'Total Impressions', 'dearcontentica' ); ?></span>
					<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Total impressions explanation', 'dearcontentica' ); ?>">
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong><?php echo esc_html__( 'Total Impressions', 'dearcontentica' ); ?></strong><br>
							<?php echo esc_html__( 'Total times recommendation cards were loaded and viewed by visitors. The subtext shows impressions from the last 30 days.', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
				<div style="font-size: 28px; font-weight: 700; color: #2271b1; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_impressions ) ); ?></div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;">
					<?php
					/* translators: %s: number of impressions */
					printf( esc_html__( 'Last 30 days: %s', 'dearcontentica' ), esc_html( number_format_i18n( $impressions_30d ) ) );
					?>
				</div>
			</div>
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600; display: flex; align-items: center; justify-content: space-between;">
					<span><?php echo esc_html__( 'Average CTR (30 Days)', 'dearcontentica' ); ?></span>
					<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Average CTR explanation', 'dearcontentica' ); ?>">
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong><?php echo esc_html__( 'Click-Through Rate (CTR)', 'dearcontentica' ); ?></strong><br>
							<?php echo esc_html__( 'Calculated as (Clicks ÷ Impressions) over the last 30 days. Higher CTR indicates strong reader interest. Healthy benchmarks range from 2% to 6%.', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
				<div style="font-size: 28px; font-weight: 700; color: #007017; margin-top: 6px;">
					<?php
					$avg_ctr = dearc_format_ctr( $clicks_30d, $impressions_30d );
					echo esc_html( $avg_ctr['display'] );
					?>
				</div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;"><?php echo esc_html__( 'Across all suggestions', 'dearcontentica' ); ?></div>
			</div>
			<div style="flex: 1; min-width: 200px; background: #fff; border: 1px solid #ccd0d4; padding: 18px 22px; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
				<div style="font-size: 13px; color: #646970; text-transform: uppercase; font-weight: 600; display: flex; align-items: center; justify-content: space-between;">
					<span><?php echo esc_html__( 'Never-Suggested Posts', 'dearcontentica' ); ?></span>
					<span class="dearc-tooltip-wrap dearc-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Never-suggested posts explanation', 'dearcontentica' ); ?>">
						<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
						<span class="dearc-tooltip-text" role="tooltip">
							<strong><?php echo esc_html__( 'Never-Suggested Posts', 'dearcontentica' ); ?></strong><br>
							<?php echo esc_html__( 'Published posts that have never been matched as a suggestion for any other post. Adding shared categories or tags helps them get recommended.', 'dearcontentica' ); ?>
						</span>
					</span>
				</div>
				<div style="font-size: 28px; font-weight: 700; color: #d63638; margin-top: 6px;"><?php echo esc_html( number_format_i18n( $total_unmatched ) ); ?></div>
				<div style="font-size: 12px; color: #646970; margin-top: 4px;"><?php echo esc_html__( 'Published but not matched', 'dearcontentica' ); ?></div>
			</div>
		</div>

		<!-- Section 1: Top 20 Clicked Pairs (Last 30 Days) -->
		<h2>
			<?php echo esc_html__( 'Top 20 Most Clicked Suggestions (Last 30 Days)', 'dearcontentica' ); ?>
			<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Top clicked suggestions explanation', 'dearcontentica' ); ?>">
				<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
				<span class="dearc-tooltip-text" role="tooltip">
					<strong><?php echo esc_html__( 'High-Performing Links', 'dearcontentica' ); ?></strong><br>
					<?php echo esc_html__( 'The most effective suggestion pairs driving readers to stay longer and explore more content on your site.', 'dearcontentica' ); ?>
				</span>
			</span>
		</h2>
		<p class="description"><?php echo esc_html__( 'Highest performing suggestion relationships across your site over the past 30 days.', 'dearcontentica' ); ?></p>

		<?php if ( empty( $top_pairs ) ) : ?>
			<div class="notice notice-info inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'No click events recorded in the last 30 days yet.', 'dearcontentica' ); ?></p></div>
		<?php else : ?>
			<?php $has_top_pair_note = false; ?>
			<table class="widefat striped" style="margin-top: 10px;">
				<thead>
					<tr>
						<th style="width: 50px;"><?php echo esc_html__( 'Rank', 'dearcontentica' ); ?></th>
						<th>
							<?php echo esc_html__( 'Source Post', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Source post explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Source Post', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( 'The article the reader was viewing when the recommendation was shown.', 'dearcontentica' ); ?>
								</span>
							</span>
						</th>
						<th>
							<?php echo esc_html__( 'Suggested Post (Clicked)', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Suggested post explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Suggested Post (Clicked)', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( 'The recommended related post that the reader found interesting and clicked on.', 'dearcontentica' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 130px; text-align: right;">
							<?php echo esc_html__( 'Impressions', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap dearc-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Impressions explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Impressions', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( 'Number of times this specific suggestion pair was loaded and displayed in the last 30 days.', 'dearcontentica' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 110px; text-align: right;">
							<?php echo esc_html__( 'Clicks', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap dearc-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Clicks explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Clicks', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( 'Number of times readers clicked this specific suggestion pair in the last 30 days.', 'dearcontentica' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 110px; text-align: right;">
							<?php echo esc_html__( 'CTR', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap dearc-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Click-through rate explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Click-Through Rate (CTR)', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( 'Percentage of views that generated a click (Clicks ÷ Impressions). Asterisk (*) indicates an estimated cap due to ad-blockers or browser caching.', 'dearcontentica' ); ?>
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
		<h2>
			<?php echo esc_html__( 'Most Shown, Never Clicked (Last 30 Days)', 'dearcontentica' ); ?>
			<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Weak suggestions explanation', 'dearcontentica' ); ?>">
				<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
				<span class="dearc-tooltip-text" role="tooltip">
					<strong><?php echo esc_html__( 'Weak Suggestions', 'dearcontentica' ); ?></strong><br>
					<?php echo esc_html__( 'These recommendations are shown frequently but have 0 clicks. This can indicate that the two topics are not naturally related, or the suggestion headline is unappealing.', 'dearcontentica' ); ?>
				</span>
			</span>
		</h2>
		<p class="description"><?php echo esc_html__( 'Top 10 suggestions with high impressions but zero clicks over the last 30 days. These may represent weak recommendation matches.', 'dearcontentica' ); ?></p>

		<?php if ( empty( $weak_pairs ) ) : ?>
			<div class="notice notice-info inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'No unclicked suggestion impressions recorded in the last 30 days.', 'dearcontentica' ); ?></p></div>
		<?php else : ?>
			<table class="widefat striped" style="margin-top: 10px;">
				<thead>
					<tr>
						<th style="width: 50px;"><?php echo esc_html__( 'Rank', 'dearcontentica' ); ?></th>
						<th>
							<?php echo esc_html__( 'Source Post', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Source post explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Source Post', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( 'The article the reader was viewing when this suggestion was displayed.', 'dearcontentica' ); ?>
								</span>
							</span>
						</th>
						<th>
							<?php echo esc_html__( 'Suggested Post (Never Clicked)', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Suggested post explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Unclicked Suggestion', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( 'The recommended article that readers ignored despite repeated impressions.', 'dearcontentica' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 130px; text-align: right;">
							<?php echo esc_html__( 'Impressions', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap dearc-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Impressions explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Impressions', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( 'Number of times this unclicked suggestion was shown in the last 30 days.', 'dearcontentica' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 110px; text-align: right;">
							<?php echo esc_html__( 'Clicks', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap dearc-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Clicks explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'Clicks', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( 'Zero clicks recorded across all impressions in the last 30 days.', 'dearcontentica' ); ?>
								</span>
							</span>
						</th>
						<th style="width: 110px; text-align: right;">
							<?php echo esc_html__( 'CTR', 'dearcontentica' ); ?>
							<span class="dearc-tooltip-wrap dearc-tooltip-right" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Click-through rate explanation', 'dearcontentica' ); ?>">
								<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
								<span class="dearc-tooltip-text" role="tooltip">
									<strong><?php echo esc_html__( 'CTR', 'dearcontentica' ); ?></strong><br>
									<?php echo esc_html__( '0.0% conversion rate indicates weak contextual relevance or unengaging titles.', 'dearcontentica' ); ?>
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

		<!-- Section 3: Published Posts Never Suggested -->
		<h2>
			<?php echo esc_html__( 'Published Posts Never Suggested', 'dearcontentica' ); ?>
			<span class="dearc-tooltip-wrap" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Orphan posts explanation', 'dearcontentica' ); ?>">
				<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
				<span class="dearc-tooltip-text" role="tooltip">
					<strong><?php echo esc_html__( 'Orphan Posts', 'dearcontentica' ); ?></strong><br>
					<?php echo esc_html__( 'These published posts receive no internal recommendation traffic because no other posts suggest them. Adding relevant tags or categories will connect them to the recommendation network.', 'dearcontentica' ); ?>
				</span>
			</span>
		</h2>
		<p class="description"><?php echo esc_html__( 'Published posts in enabled post types that have not been matched as a suggestion for any other content.', 'dearcontentica' ); ?></p>

		<?php if ( empty( $unmatched_posts ) ) : ?>
			<div class="notice notice-success inline" style="margin: 15px 0;"><p><?php echo esc_html__( 'Great news! All published posts are currently suggested by at least one other post.', 'dearcontentica' ); ?></p></div>
		<?php else : ?>
			<table class="widefat striped" style="margin-top: 10px;">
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
				<div class="tablenav" style="margin-top: 15px;">
					<div class="tablenav-pages">
						<?php
						$pagination_args = array(
							'base'      => add_query_arg( 'paged', '%#%', admin_url( 'admin.php?page=dearcontentica-report' ) ),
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
