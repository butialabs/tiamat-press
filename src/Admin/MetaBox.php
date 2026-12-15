<?php
/**
 * Per page switch in the editor. Works in the classic and the block editor.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Admin;

use Tiamat\Integration\Builders;
use Tiamat\Rewrite\Context;

defined( 'ABSPATH' ) || exit;

final class MetaBox {

	private const NONCE = 'tiamat_mode_nonce';

	public function register(): void {
		add_action( 'add_meta_boxes', [ $this, 'add' ] );
		add_action( 'save_post', [ $this, 'save' ] );
	}

	/**
	 * @param string $post_type Post type.
	 */
	public function add( $post_type ): void {
		if ( 'attachment' !== $post_type && is_post_type_viewable( (string) $post_type ) ) {
			add_meta_box( 'tiamat', __( 'Tiamat images', 'tiamat' ), [ $this, 'render' ], (string) $post_type, 'side', 'low' );
		}
	}

	/**
	 * @param \WP_Post $post Post.
	 */
	public function render( $post ): void {
		wp_nonce_field( 'tiamat_mode_' . $post->ID, self::NONCE );

		printf( '<p><label for="tiamat-mode">%s</label></p><p>', esc_html__( 'Convert on this page', 'tiamat' ) );
		Labels::mode_select( 'tiamat_mode', 'tiamat-mode', Context::own( $post->ID ) ?? '', __( 'Use the site setting', 'tiamat' ) );
		echo '</p>';

		$builder = Builders::names()[ Builders::detect( $post->ID ) ] ?? '';

		printf(
			'<p class="description">%s</p>',
			esc_html(
				'' === $builder
					/* translators: %s: mode, e.g. "Whole page". */
					? sprintf( __( 'In use now: %s.', 'tiamat' ), Labels::mode( Context::for_post( $post->ID ) ) )
					/* translators: 1: mode, e.g. "Whole page", 2: page builder name. */
					: sprintf( __( 'In use now: %1$s. Made with %2$s.', 'tiamat' ), Labels::mode( Context::for_post( $post->ID ) ), $builder )
			)
		);
	}

	/**
	 * @param int|string $post_id Post id.
	 */
	public function save( $post_id ): void {
		$post_id = (int) $post_id;

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! isset( $_POST['tiamat_mode'], $_POST[ self::NONCE ] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), 'tiamat_mode_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$mode = sanitize_key( wp_unslash( $_POST['tiamat_mode'] ) );

		if ( ( Context::own( $post_id ) ?? '' ) !== $mode ) {
			Context::set_own( $post_id, $mode );
		}
	}
}
