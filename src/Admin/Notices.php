<?php
/**
 * Admin notices.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Admin;

use Tiamat\Integration\Conflicts;
use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

final class Notices {

	private const TRANSIENT = 'tiamat_notice_';

	public function register(): void {
		add_action( 'admin_notices', [ $this, 'render' ] );
	}

	/**
	 * Keeps a message for the next screen.
	 *
	 * @param string $type    "success" or "error".
	 * @param string $message Message.
	 */
	public static function flash( string $type, string $message ): void {
		set_transient( self::TRANSIENT . get_current_user_id(), [ $type, $message ], MINUTE_IN_SECONDS );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen  = get_current_screen();
		$is_ours = $screen && 'settings_page_' . Menu::SLUG === $screen->id;

		if ( $is_ours ) {
			$flash = get_transient( self::TRANSIENT . get_current_user_id() );
			if ( is_array( $flash ) ) {
				delete_transient( self::TRANSIENT . get_current_user_id() );
				self::notice( (string) $flash[0], (string) $flash[1] );
			}

			$conflicts = Conflicts::active();
			if ( $conflicts ) {
				self::notice(
					'warning',
					sprintf(
						/* translators: %s: list of plugin names. */
						__( 'These plugins also change image URLs: %s. Keep only one of them active.', 'tiamat' ),
						implode( ', ', $conflicts )
					)
				);
			}
			return;
		}

		// Keys changed in the environment stop the conversion until a new test.
		if ( $screen && in_array( $screen->id, [ 'dashboard', 'plugins' ], true ) && Options::configured() && ! Options::verified() ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Tiamat is configured but the connection was not tested, so the site is showing its original images.', 'tiamat' ),
				esc_url( Menu::url( 'connection' ) ),
				esc_html__( 'Test it', 'tiamat' )
			);
		}
	}

	/**
	 * @param string $type    Type.
	 * @param string $message Message.
	 */
	private static function notice( string $type, string $message ): void {
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}
}
