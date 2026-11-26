<?php
/**
 * Post edit screen meta box for hand-picked suggestions.
 *
 * @package MLPicks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Register meta box on post edit screen.
 *
 * @return void
 */
function mlpicks_register_hand_picked_meta_box(): void {
	$post_types = mlpicks_get_enabled_post_types();
	foreach ( $post_types as $pt ) {
		add_meta_box(
			'mlpicks_hand_picked_box',
			__( 'Hand-picked suggestions', 'mlpicks' ),
			'mlpicks_render_hand_picked_meta_box',
			$pt,
			'side',
			'default'
		);
	}
}
add_action( 'add_meta_boxes', 'mlpicks_register_hand_picked_meta_box' );

/**
 * Render the hand-picked suggestions meta box.
 *
 * @param WP_Post $post Current post object.
 * @return void
 */
function mlpicks_render_hand_picked_meta_box( $post ): void {
	if ( ! ( $post instanceof WP_Post ) ) {
		return;
	}

	wp_nonce_field( 'mlpicks_save_hand_picked_action', 'mlpicks_hand_picked_nonce' );

	$saved_ids = get_post_meta( $post->ID, '_mlpicks_hand_picked', true );
	if ( ! is_array( $saved_ids ) ) {
		$saved_ids = array();
	}

	$is_hidden = '1' === (string) get_post_meta( $post->ID, '_mlpicks_hide', true );
	?>
	<div class="mlpicks-meta-hide-box" style="margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px solid #dcdcde;">
		<label style="font-weight: 600; font-size: 13px; display: flex; align-items: center; gap: 6px; cursor: pointer;">
			<input type="checkbox" name="mlpicks_hide" value="1" <?php checked( true, $is_hidden ); ?> />
			<?php echo esc_html__( 'Hide the Read next box on this post', 'mlpicks' ); ?>
		</label>
		<p class="description" style="margin: 4px 0 0 22px;">
			<?php echo esc_html__( 'Suppresses both automatic placement and the [mlpicks] shortcode on this post.', 'mlpicks' ); ?>
		</p>
	</div>
	<?php

	// Fetch up to 100 published posts of the same post type to populate dropdown options.
	$available_posts = get_posts(
		array(
			'post_type'      => $post->post_type,
			'post_status'    => 'publish',
			'has_password'   => false,
			'posts_per_page' => 100,
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes current post being edited.
			'post__not_in'   => array( $post->ID ),
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);

	// Ensure any already-saved IDs are included in options even if not in the top 100.
	$indexed_posts = array();
	foreach ( $available_posts as $p ) {
		$indexed_posts[ $p->ID ] = $p->post_title;
	}
	foreach ( $saved_ids as $sid ) {
		if ( ! isset( $indexed_posts[ $sid ] ) ) {
			$title = get_the_title( $sid );
			if ( $title ) {
				$indexed_posts[ $sid ] = $title;
			}
		}
	}

	echo '<p class="description" style="margin-bottom: 12px;">'
		. esc_html__( 'Select up to 6 published posts to prioritize before automatic suggestions.', 'mlpicks' )
		. '</p>';
	?>
	<div class="mlpicks-meta-shortcode-box" style="margin-bottom: 14px; padding: 10px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px;">
		<label style="font-weight: 600; font-size: 12px; display: block; margin-bottom: 4px;">
			<?php echo esc_html__( 'Shortcode placement', 'mlpicks' ); ?>
		</label>
		<div style="display: flex; align-items: center; gap: 6px;">
			<input type="text" readonly value="[mlpicks]" class="code" style="width: 130px; font-weight: bold; background: #fff; cursor: pointer;" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'mlpicks' ); ?>" />
			<button type="button" class="button button-small" onclick="navigator.clipboard.writeText('[mlpicks]'); var b=this; b.innerText='<?php echo esc_js( __( 'Copied!', 'mlpicks' ) ); ?>'; setTimeout(function(){ b.innerText='<?php echo esc_js( __( 'Copy', 'mlpicks' ) ); ?>'; }, 2000);">
				<?php echo esc_html__( 'Copy', 'mlpicks' ); ?>
			</button>
			<span class="mlpicks-tooltip-wrap" style="position: relative; display: inline-flex; align-items: center; cursor: help;">
				<span class="dashicons dashicons-editor-help" style="color: #2271b1; font-size: 18px; width: 18px; height: 18px; line-height: 1;" tabindex="0" aria-label="<?php esc_attr_e( 'Help information', 'mlpicks' ); ?>"></span>
				<span class="mlpicks-tooltip-text" role="tooltip"><?php echo esc_html__( 'Paste [mlpicks] anywhere inside this post to position the suggestions box exactly where you want it.', 'mlpicks' ); ?></span>
			</span>
		</div>
	</div>
	<?php

	for ( $i = 0; $i < 6; $i++ ) {
		$selected_val = isset( $saved_ids[ $i ] ) ? (int) $saved_ids[ $i ] : 0;
		?>
		<div style="margin-bottom: 8px;">
			<label style="font-weight: 500; font-size: 12px; display: block; margin-bottom: 2px;">
				<?php
				/* translators: %d: slot number 1-6 */
				printf( esc_html__( 'Slot %d:', 'mlpicks' ), absint( $i + 1 ) );
				?>
			</label>
			<select name="mlpicks_hand_picked[]" style="width: 100%; max-width: 100%;">
				<option value="0"><?php echo esc_html__( '&mdash; None &mdash;', 'mlpicks' ); ?></option>
				<?php foreach ( $indexed_posts as $opt_id => $opt_title ) : ?>
					<option value="<?php echo esc_attr( $opt_id ); ?>" <?php selected( $selected_val, $opt_id ); ?>>
						#<?php echo esc_html( $opt_id ); ?> &mdash; <?php echo esc_html( wp_trim_words( $opt_title, 8, '...' ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>
		<?php
	}
}

/**
 * Save hand-picked suggestions on post save.
 *
 * @param int $post_id Post ID being saved.
 * @return void
 */
function mlpicks_save_hand_picked_meta_box( int $post_id ): void {
	if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
		return;
	}

	if ( ! isset( $_POST['mlpicks_hand_picked_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mlpicks_hand_picked_nonce'] ) ), 'mlpicks_save_hand_picked_action' ) ) {
		return;
	}

	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$post_type = get_post_type( $post_id );
	if ( $post_type && ! in_array( $post_type, mlpicks_get_enabled_post_types(), true ) ) {
		return;
	}

	// 1. Save per-post hide setting (_mlpicks_hide).
	if ( ! empty( $_POST['mlpicks_hide'] ) ) {
		update_post_meta( $post_id, '_mlpicks_hide', '1' );
	} else {
		delete_post_meta( $post_id, '_mlpicks_hide' );
	}

	// 2. Save hand-picked suggestions.
	if ( ! isset( $_POST['mlpicks_hand_picked'] ) || ! is_array( $_POST['mlpicks_hand_picked'] ) ) {
		delete_post_meta( $post_id, '_mlpicks_hand_picked' );
		return;
	}

	$submitted_ids = array_map( 'absint', $_POST['mlpicks_hand_picked'] );
	$valid_ids     = array();

	foreach ( $submitted_ids as $id ) {
		if ( $id <= 0 || $id === $post_id ) {
			continue;
		}

		$target_post = get_post( $id );
		if ( ! $target_post || 'publish' !== $target_post->post_status || ! empty( $target_post->post_password ) ) {
			continue;
		}

		$valid_ids[] = $id;
	}

	$valid_ids = array_slice( array_unique( $valid_ids ), 0, 6 );

	if ( ! empty( $valid_ids ) ) {
		update_post_meta( $post_id, '_mlpicks_hand_picked', $valid_ids );
	} else {
		delete_post_meta( $post_id, '_mlpicks_hand_picked' );
	}

	if ( function_exists( 'mlpicks_invalidate_discovery_cache' ) ) {
		mlpicks_invalidate_discovery_cache();
	}
}
add_action( 'save_post', 'mlpicks_save_hand_picked_meta_box' );
