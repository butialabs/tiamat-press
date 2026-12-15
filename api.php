<?php
/**
 * Tiamat public API.
 *
 * Both functions return the original URL when Tiamat is not connected or cannot reach the file.
 *
 *     tiamat_url( 'https://example.com/wp-content/uploads/a.jpg', [ 'rs:fill:300:200', 'g:face' ], 'webp' );
 *     tiamat_attachment_url( 123, 'medium' );
 *     do_action( 'tiamat_image_changed', 123 );
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'tiamat_url' ) ) {
	/**
	 * @param string             $url     URL of an image on this site.
	 * @param array<int, string> $options Tiamat options, e.g. "rs:fill:300:200".
	 * @param string             $format  Output format; empty uses the setting.
	 */
	function tiamat_url( string $url, array $options = [], string $format = '' ): string {
		$plugin = \Tiamat\Plugin::instance();

		if ( ! $plugin->ready() ) {
			return $url;
		}

		if ( ! $options && '' === $format ) {
			return $plugin->resolver()->url( $url ) ?? $url;
		}

		$source = $plugin->map()->from_url( $url );

		return $source ? $plugin->builder()->url( $source->path, $options, $format ) : $url;
	}
}

if ( ! function_exists( 'tiamat_attachment_url' ) ) {
	/**
	 * @param int                    $attachment_id Attachment id.
	 * @param string|array<int, int> $size          Registered size or [ width, height ].
	 */
	function tiamat_attachment_url( int $attachment_id, string|array $size = 'full' ): string {
		$plugin    = \Tiamat\Plugin::instance();
		$rendition = $plugin->ready() ? $plugin->sizes()->resolve( $attachment_id, $size ) : null;

		return $rendition ? $rendition->url() : (string) wp_get_attachment_image_url( $attachment_id, $size );
	}
}
