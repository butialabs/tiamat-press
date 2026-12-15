<?php
/**
 * Decides how much of the current request is converted.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Rewrite;

use Tiamat\Integration\Builders;
use Tiamat\Support\Options;
use Tiamat\Support\Rules;

defined( 'ABSPATH' ) || exit;

final class Context {

	public const META = '_tiamat_mode';

	private ?string $mode = null;

	private bool $rest_edit = false;

	private int $paused = 0;

	public function register(): void {
		add_filter( 'rest_request_before_callbacks', [ $this, 'watch_rest' ], 10, 3 );
	}

	/**
	 * The editors ask for context=edit, and what they get is saved.
	 *
	 * @param mixed            $response Passed through.
	 * @param mixed            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 */
	public function watch_rest( mixed $response, mixed $handler, \WP_REST_Request $request ): mixed {
		$this->rest_edit = $this->rest_edit || 'edit' === $request->get_param( 'context' ) || 'GET' !== $request->get_method();

		return $response;
	}

	public function filters(): bool {
		return 0 === $this->paused && Options::MODE_OFF !== $this->mode();
	}

	/**
	 * Makes the image filters return originals until resume(), for output that will be stored.
	 * The final HTML pass is not affected.
	 */
	public function pause(): void {
		++$this->paused;
	}

	public function resume(): void {
		$this->paused = max( 0, $this->paused - 1 );
	}

	public function html(): bool {
		return Options::MODE_FULL === $this->mode();
	}

	public function mode(): string {
		if ( null !== $this->mode ) {
			return $this->mode;
		}

		$mode = $this->resolve();

		// Before the main query runs there is no page to look at, so the answer may still change.
		if ( did_action( 'wp' ) ) {
			$this->mode = $mode;
		}

		return $mode;
	}

	/**
	 * Mode of a post, ignoring path rules and who is looking.
	 *
	 * @param int $post_id Post id.
	 */
	public static function for_post( int $post_id ): string {
		return self::own( $post_id ) ?? self::for_builder( $post_id ) ?? self::site();
	}

	/**
	 * Mode chosen on the post itself.
	 *
	 * @param int $post_id Post id.
	 */
	public static function own( int $post_id ): ?string {
		$mode = (string) get_post_meta( $post_id, self::META, true );

		return in_array( $mode, Options::MODES, true ) ? $mode : null;
	}

	/**
	 * @param int    $post_id Post id.
	 * @param string $mode    Mode, or an empty string for the default.
	 */
	public static function set_own( int $post_id, string $mode ): void {
		if ( in_array( $mode, Options::MODES, true ) ) {
			update_post_meta( $post_id, self::META, $mode );
		} else {
			delete_post_meta( $post_id, self::META );
			$mode = '';
		}

		// Page caches listen to this one.
		clean_post_cache( $post_id );
		if ( function_exists( 'classicflare_purge_post' ) ) {
			classicflare_purge_post( $post_id );
		}

		/**
		 * Fires after the mode of a post changes, for page caches to clear it.
		 *
		 * @param int    $post_id Post id.
		 * @param string $mode    New mode, or empty for the default.
		 */
		do_action( 'tiamat_mode_changed', $post_id, $mode );
	}

	private function resolve(): string {
		if ( $this->is_off_limits() ) {
			return Options::MODE_OFF;
		}

		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return self::site();
		}

		$post_id = $this->post_id();
		$mode    = ( $post_id ? self::own( $post_id ) : null )
			?? Rules::mode_for( (string) Options::get( 'rules', '' ), self::request_path() )
			?? ( $post_id ? self::for_builder( $post_id ) : null )
			?? self::site();

		if ( did_action( 'wp' ) && is_feed() ) {
			$mode = Options::flag( 'scope.feeds' ) ? $mode : Options::MODE_OFF;
		}

		/**
		 * Filters the mode of the current page.
		 *
		 * @param string $mode    "full", "filters" or "off".
		 * @param int    $post_id Post being shown, or 0.
		 */
		$mode = (string) apply_filters( 'tiamat_mode', $mode, $post_id );

		return in_array( $mode, Options::MODES, true ) ? $mode : Options::MODE_OFF;
	}

	/**
	 * Places where an original URL must never be replaced: whatever they show may be saved.
	 */
	private function is_off_limits(): bool {
		if ( Options::disabled_by_constant() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}

		$editor = function_exists( 'wp_get_current_user' ) && did_action( 'plugins_loaded' ) && current_user_can( 'edit_posts' );

		if ( wp_doing_ajax() ) {
			return $editor || str_starts_with( (string) wp_get_raw_referer(), admin_url() );
		}

		if ( is_admin() ) {
			return true;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return $this->rest_edit || ! Options::flag( 'scope.rest' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a view switch for editors.
		if ( $editor && isset( $_GET['tiamat'] ) && 'off' === $_GET['tiamat'] ) {
			return true;
		}

		return is_customize_preview() || ( did_action( 'wp' ) && is_preview() ) || Builders::is_editing();
	}

	private static function site(): string {
		$mode = (string) Options::get( 'mode' );

		return in_array( $mode, Options::MODES, true ) ? $mode : Options::MODE_OFF;
	}

	/**
	 * @param int $post_id Post id.
	 */
	private static function for_builder( int $post_id ): ?string {
		$modes = array_intersect( (array) Options::get( 'builders', [] ), Options::MODES );

		return $modes ? ( $modes[ Builders::detect( $post_id ) ] ?? null ) : null;
	}

	/**
	 * Post behind the page, including the posts page and the shop page.
	 */
	private function post_id(): int {
		if ( ! did_action( 'wp' ) ) {
			return 0;
		}

		if ( function_exists( 'is_shop' ) && function_exists( 'wc_get_page_id' ) && is_shop() ) {
			return max( 0, (int) wc_get_page_id( 'shop' ) );
		}

		return get_queried_object() instanceof \WP_Post ? (int) get_queried_object_id() : 0;
	}

	private static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$path = rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		$home = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );

		return '' !== $home && str_starts_with( $path, $home . '/' ) ? substr( $path, strlen( $home ) ) : $path;
	}
}
