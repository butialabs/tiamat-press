<?php
/**
 * Media library events: files that change under the same name, and which sizes go to disk.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Image;

use Tiamat\Plugin;
use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

final class Library {

	/** The media library itself shows these two. */
	public const KEPT_SIZES = [ 'thumbnail', 'medium' ];

	/**
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_filter( 'wp_update_attachment_metadata', [ $this, 'on_metadata' ], 99, 2 );
		add_filter( 'intermediate_image_sizes_advanced', [ $this, 'limit_sizes' ], 99 );
		add_action( 'delete_attachment', [ $this, 'changed' ] );
		add_action( 'tiamat_image_changed', [ $this, 'changed' ] );
		add_action( 'enable-media-replace-upload-done', [ $this, 'on_media_replace' ], 10, 3 );
	}

	/**
	 * Same file name with another size in bytes or pixels: the file was replaced.
	 *
	 * @param mixed      $data New metadata.
	 * @param int|string $id   Attachment id.
	 */
	public function on_metadata( mixed $data, $id ): mixed {
		$old = wp_get_attachment_metadata( (int) $id, true );

		if ( is_array( $data ) && is_array( $old ) && ! empty( $old['file'] ) && ( $data['file'] ?? '' ) === $old['file'] ) {
			foreach ( [ 'filesize', 'width', 'height' ] as $field ) {
				if ( isset( $data[ $field ], $old[ $field ] ) && (int) $data[ $field ] !== (int) $old[ $field ] ) {
					$this->changed( (int) $id );
					break;
				}
			}
		}

		return $data;
	}

	/**
	 * Also runs on deletion: a new upload may take the same name.
	 *
	 * @param int|string $id Attachment id.
	 */
	public function changed( $id ): void {
		$path = Options::configured() ? $this->plugin->sizes()->path( (int) $id ) : null;

		if ( null !== $path ) {
			$this->plugin->versions()->bump( $path );
		}
	}

	/**
	 * @param mixed $target_url New URL.
	 * @param mixed $source_url Old URL.
	 * @param mixed $id         Attachment id.
	 */
	public function on_media_replace( $target_url = '', $source_url = '', $id = 0 ): void {
		if ( is_numeric( $id ) && (int) $id > 0 ) {
			$this->changed( (int) $id );
		}
	}

	/**
	 * @param mixed $sizes Sizes about to be generated.
	 */
	public function limit_sizes( mixed $sizes ): mixed {
		if ( is_array( $sizes ) && Options::flag( 'image.limit_sizes' ) && $this->plugin->ready() ) {
			return array_intersect_key( $sizes, array_flip( self::KEPT_SIZES ) );
		}

		return $sizes;
	}
}
