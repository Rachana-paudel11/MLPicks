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
add_action( 'add_meta_boxes', 'dearc_register_hand_picked_meta_box' );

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
