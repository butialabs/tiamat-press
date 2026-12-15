<?php
/**
 * Per page switch in the toolbar, while looking at the page.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Admin;

use Tiamat\Plugin;
use Tiamat\Rewrite\Context;
use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

final class AdminBar {

	public const ACTION = 'tiamat_page_mode';

	/**
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_action( 'admin_bar_menu', [ $this, 'nodes' ], 90 );
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle' ] );
	}

	/**
	 * @param \WP_Admin_Bar $bar Toolbar.
	 */
	public function nodes( $bar ): void {
		if ( is_admin() || ! Options::flag( 'admin_bar' ) || ! $this->plugin->ready() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$comparing = isset( $_GET['tiamat'] );

		$bar->add_node(
			[
				'id'    => 'tiamat',
				/* translators: %s: mode, e.g. "Whole page". */
				'title' => esc_html( sprintf( __( 'Tiamat: %s', 'tiamat' ), Labels::mode( $this->plugin->context()->mode() ) ) ),
				'href'  => current_user_can( 'manage_options' ) ? Menu::url( 'coverage' ) : false,
			]
		);

		$post = is_singular() ? get_queried_object() : null;
		if ( $post instanceof \WP_Post && current_user_can( 'edit_post', $post->ID ) ) {
			$own = Context::own( $post->ID ) ?? '';

			foreach ( [ '' => __( 'Use the site setting', 'tiamat' ) ] + Labels::modes() as $mode => $label ) {
				$bar->add_node(
					[
						'parent' => 'tiamat',
						'id'     => 'tiamat-mode-' . ( '' === $mode ? 'default' : $mode ),
						'title'  => ( $own === $mode ? '&#10003; ' : '' ) . esc_html( $label ),
						'href'   => self::link( $post->ID, (string) $mode ),
					]
				);
			}
		}

		$bar->add_node(
			[
				'parent' => 'tiamat',
				'id'     => 'tiamat-compare',
				'title'  => esc_html( $comparing ? __( 'Show converted images', 'tiamat' ) : __( 'Show original images', 'tiamat' ) ),
				'href'   => $comparing ? remove_query_arg( 'tiamat' ) : add_query_arg( 'tiamat', 'off' ),
			]
		);
	}

	/**
	 * @param int    $post_id Post id.
	 * @param string $mode    Mode, or empty for the default.
	 */
	public static function link( int $post_id, string $mode ): string {
		return wp_nonce_url(
			add_query_arg(
				[
					'action' => self::ACTION,
					'post'   => $post_id,
					'mode'   => $mode,
				],
				admin_url( 'admin-post.php' )
			),
			self::ACTION . $post_id
		);
	}

	public function handle(): void {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;

		check_admin_referer( self::ACTION . $post_id );

		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to change this page.', 'tiamat' ), '', [ 'response' => 403 ] );
		}

		Context::set_own( $post_id, isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : '' );

		$back = wp_get_referer();
		wp_safe_redirect( $back ? remove_query_arg( 'tiamat', $back ) : (string) get_permalink( $post_id ) );
		exit;
	}
}
