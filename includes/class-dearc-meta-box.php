<?php
/**
 * Post edit screen meta box for hand-picked suggestions.
 *
 * @package DearContentica
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Register meta box on post edit screen.
 *
 * @return void
 */
function dearc_register_hand_picked_meta_box(): void {
	$post_types = dearc_get_enabled_post_types();
	foreach ( $post_types as $pt ) {
		add_meta_box(
			'dearc_hand_picked_box',
			__( 'Hand-picked suggestions', 'dearcontentica' ),
			'dearc_render_hand_picked_meta_box',
			$pt,
			'side',
			'default'
		);
	}
}
// Meta box registration removed: DearContentica runs 100% automatically without editor clutter.
// add_action( 'add_meta_boxes', 'dearc_register_hand_picked_meta_box' );

/**
 * Render the hand-picked suggestions meta box.
 *
 * @param WP_Post $post Current post object.
 * @return void
 */
function dearc_render_hand_picked_meta_box( $post ): void {
	if ( ! ( $post instanceof WP_Post ) ) {
		return;
	}

	wp_nonce_field( 'dearc_save_hand_picked_action', 'dearc_hand_picked_nonce' );

	$saved_ids = get_post_meta( $post->ID, '_dearc_hand_picked', true );
	if ( ! is_array( $saved_ids ) ) {
		$saved_ids = array();
	}

	$is_hidden = '1' === (string) get_post_meta( $post->ID, '_dearc_hide', true );
	?>
	<div class="dearc-meta-hide-box" style="margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px solid #dcdcde;">
		<label style="font-weight: 600; font-size: 13px; display: flex; align-items: center; gap: 6px; cursor: pointer;">
			<input type="checkbox" name="dearc_hide" value="1" <?php checked( true, $is_hidden ); ?> />
			<?php echo esc_html__( 'Hide the Read next box on this post', 'dearcontentica' ); ?>
		</label>
		<p class="description" style="margin: 4px 0 0 22px;">
			<?php echo esc_html__( 'Suppresses both automatic placement and the [dearcontentica] shortcode on this post.', 'dearcontentica' ); ?>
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
		. esc_html__( 'Select up to 6 published posts to prioritize before automatic suggestions.', 'dearcontentica' )
		. '</p>';
	?>
	<div class="dearc-meta-shortcode-box" style="margin-bottom: 14px; padding: 10px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px;">
		<label style="font-weight: 600; font-size: 12px; display: block; margin-bottom: 4px;">
			<?php echo esc_html__( 'Shortcode placement', 'dearcontentica' ); ?>
		</label>
		<div style="display: flex; align-items: center; gap: 6px;">
			<input type="text" readonly value="[dearcontentica]" class="code" style="width: 130px; font-weight: bold; background: #fff; cursor: pointer;" onclick="this.select();" title="<?php esc_attr_e( 'Click to select', 'dearcontentica' ); ?>" />
			<button type="button" class="button button-small" onclick="navigator.clipboard.writeText('[dearcontentica]'); var b=this; b.innerText='<?php echo esc_js( __( 'Copied!', 'dearcontentica' ) ); ?>'; setTimeout(function(){ b.innerText='<?php echo esc_js( __( 'Copy', 'dearcontentica' ) ); ?>'; }, 2000);">
				<?php echo esc_html__( 'Copy', 'dearcontentica' ); ?>
			</button>
			<span class="dearc-tooltip-wrap" style="position: relative; display: inline-flex; align-items: center; cursor: help;">
				<span class="dashicons dashicons-editor-help" style="color: #2271b1; font-size: 18px; width: 18px; height: 18px; line-height: 1;" tabindex="0" aria-label="<?php esc_attr_e( 'Help information', 'dearcontentica' ); ?>"></span>
				<span class="dearc-tooltip-text" role="tooltip"><?php echo esc_html__( 'Paste [dearcontentica] anywhere inside this post to position the suggestions box exactly where you want it.', 'dearcontentica' ); ?></span>
			</span>
		</div>
	</div>
	<style>
		.dearc-meta-shortcode-box .dearc-tooltip-wrap .dearc-tooltip-text {
			visibility: hidden;
			opacity: 0;
			position: absolute;
			z-index: 99999;
			bottom: calc(100% + 6px);
			right: 0;
			width: 210px;
			background-color: #1d2327;
			color: #fff;
			text-align: left;
			border-radius: 4px;
			padding: 8px 10px;
			font-size: 11px;
			line-height: 1.4;
			box-shadow: 0 3px 10px rgba(0,0,0,0.25);
			transition: opacity 0.15s ease, visibility 0.15s ease;
			pointer-events: none;
			white-space: normal;
			font-weight: normal;
		}
		.dearc-meta-shortcode-box .dearc-tooltip-wrap .dearc-tooltip-text::after {
			content: '';
			position: absolute;
			top: 100%;
			right: 8px;
			border-width: 5px;
			border-style: solid;
			border-color: #1d2327 transparent transparent transparent;
		}
		.dearc-meta-shortcode-box .dearc-tooltip-wrap:hover .dearc-tooltip-text,
		.dearc-meta-shortcode-box .dearc-tooltip-wrap:focus-within .dearc-tooltip-text {
			visibility: visible;
			opacity: 1;
		}
	</style>
	<?php

	for ( $i = 0; $i < 6; $i++ ) {
		$selected_val = isset( $saved_ids[ $i ] ) ? (int) $saved_ids[ $i ] : 0;
		?>
		<div style="margin-bottom: 8px;">
			<label style="font-weight: 500; font-size: 12px; display: block; margin-bottom: 2px;">
				<?php
				/* translators: %d: slot number 1-6 */
				printf( esc_html__( 'Slot %d:', 'dearcontentica' ), absint( $i + 1 ) );
				?>
			</label>
			<select name="dearc_hand_picked[]" style="width: 100%; max-width: 100%;">
				<option value="0"><?php echo esc_html__( '&mdash; None &mdash;', 'dearcontentica' ); ?></option>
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
function dearc_save_hand_picked_meta_box( int $post_id ): void {
	if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
		return;
	}

	if ( ! isset( $_POST['dearc_hand_picked_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dearc_hand_picked_nonce'] ) ), 'dearc_save_hand_picked_action' ) ) {
		return;
	}

	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	// 1. Save per-post hide setting (_dearc_hide).
	if ( ! empty( $_POST['dearc_hide'] ) ) {
		update_post_meta( $post_id, '_dearc_hide', '1' );
	} else {
		delete_post_meta( $post_id, '_dearc_hide' );
	}

	// 2. Save hand-picked suggestions.
	if ( ! isset( $_POST['dearc_hand_picked'] ) || ! is_array( $_POST['dearc_hand_picked'] ) ) {
		delete_post_meta( $post_id, '_dearc_hand_picked' );
		return;
	}

	$submitted_ids = array_map( 'absint', $_POST['dearc_hand_picked'] );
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
		update_post_meta( $post_id, '_dearc_hand_picked', $valid_ids );
	} else {
		delete_post_meta( $post_id, '_dearc_hand_picked' );
	}
}
add_action( 'save_post', 'dearc_save_hand_picked_meta_box' );
