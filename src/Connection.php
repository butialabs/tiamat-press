<?php
/**
 * Connection test against a real image.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat;

use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

final class Connection {

	/**
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private Plugin $plugin ) {}

	/**
	 * Asks Tiamat about the newest image, then for a small version of it. The result is stored:
	 * pages are converted only after a success.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public function test(): array {
		$result = $this->run();

		Options::set_verified( $result['ok'] );

		return $result;
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	private function run(): array {
		if ( ! Options::configured() ) {
			return self::fail( __( 'Fill in the address, the key and the salt first.', 'tiamat' ) );
		}

		$id   = $this->sample();
		$path = $id ? $this->plugin->sizes()->path( $id ) : null;

		if ( ! $id || null === $path ) {
			return self::fail( __( 'The media library has no image to test with. Upload a JPEG or PNG and test again.', 'tiamat' ) );
		}

		$info = $this->request( $this->plugin->builder()->info_url( $path ) );
		if ( '' !== $info ) {
			return self::fail( $info );
		}

		// The smallest size a srcset would ask for, so size restrictions show up here.
		$image = $this->request( $this->plugin->builder()->url( $path, [ 'rs:fill:37:23' ] ), true );
		if ( '' !== $image ) {
			return self::fail( $image );
		}

		return [
			'ok'      => true,
			/* translators: %s: path of the image used in the test. */
			'message' => sprintf( __( 'Connected. Tiamat read and resized %s.', 'tiamat' ), $path ),
		];
	}

	/**
	 * Error message, or an empty string on success.
	 *
	 * @param string $url      URL.
	 * @param bool   $is_image Whether the answer should be an image.
	 */
	private function request( string $url, bool $is_image = false ): string {
		$response = wp_remote_get(
			$url,
			[
				'timeout'     => 20,
				'redirection' => 0,
			]
		);

		if ( is_wp_error( $response ) ) {
			/* translators: %s: network error. */
			return sprintf( __( 'Could not reach Tiamat: %s', 'tiamat' ), $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$type = (string) wp_remote_retrieve_header( $response, 'content-type' );

		if ( 200 === $code && str_starts_with( $type, $is_image ? 'image/' : 'application/json' ) ) {
			return '';
		}

		$detail = sanitize_text_field( substr( (string) wp_remote_retrieve_body( $response ), 0, 200 ) );

		return match ( $code ) {
			200     => __( 'Something answered at this address, but it is not Tiamat. Check the address and the path prefix.', 'tiamat' ),
			400     => sprintf(
				/* translators: %s: answer from the server. */
				__( 'Tiamat refused the options (%s). This plugin asks for many sizes, so the site in tiamat.yaml cannot use only_presets or allowed_sizes.', 'tiamat' ),
				$detail
			),
			403     => __( 'Tiamat refused the signature. Check the key and the salt.', 'tiamat' ),
			404     => __( 'Tiamat did not find the image. Check that the address is in "hosts" in tiamat.yaml and that the source folder matches the one chosen here.', 'tiamat' ),
			502     => __( 'Tiamat is not allowed to read the source: it is on a private network or redirects to another host. See allow_private_networks in tiamat.yaml.', 'tiamat' ),
			default => sprintf(
				/* translators: 1: HTTP status, 2: answer from the server. */
				__( 'Tiamat answered with status %1$d: %2$s', 'tiamat' ),
				$code,
				$detail
			),
		};
	}

	private function sample(): int {
		$ids = get_posts(
			[
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'post_mime_type'   => [ 'image/jpeg', 'image/png', 'image/webp' ],
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'suppress_filters' => false,
			]
		);

		return (int) ( $ids[0] ?? 0 );
	}

	/**
	 * @param string $message Message.
	 * @return array{ok: bool, message: string}
	 */
	private static function fail( string $message ): array {
		return [
			'ok'      => false,
			'message' => $message,
		];
	}
}
