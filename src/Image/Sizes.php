<?php
/**
 * Turns an attachment and a WordPress size into a rendition made from the original.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Image;

use Tiamat\Url\Builder;
use Tiamat\Url\Source;
use Tiamat\Url\SourceMap;

defined( 'ABSPATH' ) || exit;

final class Sizes {

	/** @var array<string, true> Images a filter asked to leave alone, by path without size or extension. */
	private array $skipped = [];

	/**
	 * @param SourceMap $map       Source map.
	 * @param Builder   $builder   URL builder.
	 * @param string    $gravity   Gravity for centred crops; empty uses the server's.
	 * @param int       $max_width Cap for full size images; 0 for none.
	 */
	public function __construct( private SourceMap $map, private Builder $builder, private string $gravity, private int $max_width ) {}

	/**
	 * @param int                    $id   Attachment id.
	 * @param string|array<int, int> $size Registered size or [ width, height ].
	 */
	public function resolve( int $id, string|array $size ): ?Rendition {
		$original = $this->original( $id );
		if ( ! $original ) {
			return null;
		}

		[ $source, $width, $height ] = $original;

		if ( is_array( $size ) ) {
			return $this->box( $id, $original, (int) ( $size[0] ?? 0 ), (int) ( $size[1] ?? 0 ) );
		}

		$registered = wp_get_registered_image_subsizes()[ $size ] ?? null;
		if ( 'full' === $size || ! $registered ) {
			return $this->full( $source, $width, $height );
		}

		$edited = $this->edited( $id, $source, $size );
		if ( $edited ) {
			return $edited;
		}

		$crop = $registered['crop'] ?? false;
		$dims = image_resize_dimensions( $width, $height, (int) $registered['width'], (int) $registered['height'], $crop );

		// Nothing to resize: WordPress serves the full image too.
		if ( ! $dims ) {
			return $this->full( $source, $width, $height );
		}

		return $this->sized( $source, $width, $height, (int) $dims[4], (int) $dims[5], (bool) $crop, $this->gravity( $crop ) );
	}

	/**
	 * Rendition for a file of an attachment, e.g. "photo-300x200.jpg" found in the content.
	 *
	 * @param int    $id   Attachment id.
	 * @param Source $file The file.
	 */
	public function for_file( int $id, Source $file ): ?Rendition {
		$original = $this->original( $id );
		if ( ! $original || dirname( $original[0]->path ) !== dirname( $file->path ) ) {
			return null;
		}

		[ $source, $width, $height ] = $original;

		if ( $source->path === $file->path ) {
			return $this->full( $source, $width, $height );
		}

		$meta = wp_get_attachment_metadata( $id );
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $name => $data ) {
			if ( ( $data['file'] ?? '' ) !== $file->name() ) {
				continue;
			}
			$edited = $this->edited( $id, $source, (string) $name );
			if ( $edited ) {
				return $edited;
			}
			$crop = wp_get_registered_image_subsizes()[ $name ]['crop'] ?? true;

			return $this->exact( $source, $width, $height, (int) $data['width'], (int) $data['height'], $crop );
		}

		// A size that is gone from the metadata but still written in the content.
		$parts = self::split( $file->name() );
		if ( $parts && self::stem( $source->name() ) === $parts['stem'] ) {
			return $this->exact( $source, $width, $height, $parts['width'], $parts['height'], true );
		}

		return null;
	}

	/**
	 * Whether any size of this file was left alone, so the HTML pass does the same.
	 *
	 * @param Source $source A file.
	 */
	public function is_skipped( Source $source ): bool {
		return isset( $this->skipped[ self::family( $source ) ] );
	}

	/**
	 * Splits "photo-300x200.jpg".
	 *
	 * @param string $name File name.
	 * @return array{stem: string, ext: string, width: int, height: int}|null
	 */
	public static function split( string $name ): ?array {
		if ( 1 !== preg_match( '/^(.+)-([1-9]\d{0,4})x([1-9]\d{0,4})\.([a-z0-9]+)$/i', $name, $m ) ) {
			return null;
		}

		return [
			'stem'   => $m[1],
			'ext'    => $m[4],
			'width'  => (int) $m[2],
			'height' => (int) $m[3],
		];
	}

	/**
	 * @param Source $source Source.
	 * @param int    $width  Width; 0 when unknown.
	 * @param int    $height Height; 0 when unknown.
	 */
	public function full( Source $source, int $width = 0, int $height = 0 ): Rendition {
		$out = [ $width, $height ];
		if ( $this->max_width > 0 && $width > $this->max_width ) {
			$out = wp_constrain_dimensions( $width, $height, $this->max_width );
		}

		return new Rendition( $this->builder, $source->path, $out[0], $out[1], $width, $height, false, '', $this->max_width, true );
	}

	/**
	 * @param Source $source        Original.
	 * @param int    $source_width  Width of the original; 0 when unknown.
	 * @param int    $source_height Height of the original; 0 when unknown.
	 * @param int    $width         Width.
	 * @param int    $height        Height.
	 * @param bool   $crop          Whether the size cuts the image.
	 * @param string $gravity       Gravity.
	 */
	public function sized( Source $source, int $source_width, int $source_height, int $width, int $height, bool $crop = false, string $gravity = '' ): Rendition {
		return new Rendition( $this->builder, $source->path, $width, $height, $source_width, $source_height, $crop, $gravity );
	}

	/**
	 * Path of the original in the Tiamat source.
	 *
	 * @param int $id Attachment id.
	 */
	public function path( int $id ): ?string {
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );

		return '' === $file ? null : $this->map->from_upload( $file )?->path;
	}

	/**
	 * The attached file with its dimensions. For a PDF, the preview WordPress made.
	 *
	 * @param int $id Attachment id.
	 * @return array{0: Source, 1: int, 2: int}|null
	 */
	private function original( int $id ): ?array {
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		$meta = wp_get_attachment_metadata( $id );

		if ( '' === $file || ! is_array( $meta ) ) {
			return null;
		}

		if ( ! wp_attachment_is_image( $id ) ) {
			$meta = $meta['sizes']['full'] ?? null;
			if ( empty( $meta['file'] ) ) {
				return null;
			}
			$file = ltrim( dirname( $file ) . '/' . $meta['file'], './' );
		}

		$source = empty( $meta['width'] ) || empty( $meta['height'] ) ? null : $this->map->from_upload( $file );
		if ( ! $source ) {
			return null;
		}

		/**
		 * Filters whether to leave an attachment alone.
		 *
		 * @param bool $skip Whether to skip it.
		 * @param int  $id   Attachment id.
		 */
		if ( apply_filters( 'tiamat_skip_image', false, $id ) ) {
			$this->skipped[ self::family( $source ) ] = true;
			return null;
		}

		return [ $source, (int) $meta['width'], (int) $meta['height'] ];
	}

	/**
	 * Follows core: the closest existing size decides whether the box is a crop.
	 *
	 * @param int                              $id       Attachment id.
	 * @param array{0: Source, 1: int, 2: int} $original Original.
	 * @param int                              $max_w    Box width.
	 * @param int                              $max_h    Box height.
	 */
	private function box( int $id, array $original, int $max_w, int $max_h ): Rendition {
		[ $source, $width, $height ] = $original;

		$shape = $max_w > 0 && $max_h > 0 ? image_get_intermediate_size( $id, [ $max_w, $max_h ] ) : false;
		if ( ! $shape ) {
			foreach ( wp_get_registered_image_subsizes() as $registered ) {
				if ( $registered['crop'] && (int) $registered['width'] === $max_w && (int) $registered['height'] === $max_h ) {
					$dims  = image_resize_dimensions( $width, $height, $max_w, $max_h, $registered['crop'] );
					$shape = $dims ? [
						'width'  => $dims[4],
						'height' => $dims[5],
					] : false;
					break;
				}
			}
		}

		$shape_w = (int) ( $shape['width'] ?? 0 );
		$shape_h = (int) ( $shape['height'] ?? 0 );

		if ( $shape_w > 0 && $shape_h > 0 && ! wp_image_matches_ratio( $width, $height, $shape_w, $shape_h ) ) {
			[ $out_w, $out_h ] = wp_constrain_dimensions( $shape_w, $shape_h, $max_w, $max_h );

			return $this->sized( $source, $width, $height, $out_w, $out_h, true, $this->gravity );
		}

		[ $out_w, $out_h ] = wp_constrain_dimensions( $width, $height, $max_w, $max_h );

		return $out_w >= $width ? $this->full( $source, $width, $height ) : $this->sized( $source, $width, $height, $out_w, $out_h );
	}

	/**
	 * @param Source                        $source        Original.
	 * @param int                           $source_width  Width of the original.
	 * @param int                           $source_height Height of the original.
	 * @param int                           $width         Width.
	 * @param int                           $height        Height.
	 * @param bool|array<int, string>|mixed $crop          Registered crop, used when the shape differs.
	 */
	private function exact( Source $source, int $source_width, int $source_height, int $width, int $height, mixed $crop ): Rendition {
		$cut = ! wp_image_matches_ratio( $source_width, $source_height, $width, $height );

		return $this->sized( $source, $source_width, $source_height, $width, $height, $cut, $cut ? $this->gravity( $crop ) : '' );
	}

	/**
	 * A thumbnail edited on its own in the media library is not a copy of the original: use the file itself.
	 *
	 * @param int    $id     Attachment id.
	 * @param Source $source Original.
	 * @param string $size   Size name.
	 */
	private function edited( int $id, Source $source, string $size ): ?Rendition {
		$data = wp_get_attachment_metadata( $id )['sizes'][ $size ] ?? null;

		if ( empty( $data['file'] ) || self::edit_hash( $data['file'] ) === self::edit_hash( $source->name() ) ) {
			return null;
		}

		return $this->full( $source->sibling( $data['file'] ), (int) $data['width'], (int) $data['height'] );
	}

	/**
	 * WordPress marks each edit with "-e" and a timestamp.
	 *
	 * @param string $name File name.
	 */
	private static function edit_hash( string $name ): string {
		return 1 === preg_match( '/-e\d{13}/', $name, $m ) ? $m[0] : '';
	}

	/**
	 * Key shared by a file and its sizes.
	 *
	 * @param Source $source A file.
	 */
	private static function family( Source $source ): string {
		$parts = self::split( $source->name() );

		return dirname( $source->path ) . '/' . ( $parts ? $parts['stem'] : self::stem( $source->name() ) );
	}

	/**
	 * Name the sizes of a file start with: no extension, "-scaled" or "-rotated".
	 *
	 * @param string $name File name.
	 */
	private static function stem( string $name ): string {
		return (string) preg_replace( '/(?:-scaled|-rotated)?\.[a-z0-9]+$/i', '', $name );
	}

	/**
	 * @param mixed $crop Registered crop: bool or [ x, y ].
	 */
	private function gravity( mixed $crop ): string {
		if ( ! is_array( $crop ) ) {
			return $crop ? $this->gravity : '';
		}

		$vertical   = [
			'top'    => 'no',
			'bottom' => 'so',
		][ $crop[1] ?? '' ] ?? '';
		$horizontal = [
			'left'  => 'we',
			'right' => 'ea',
		][ $crop[0] ?? '' ] ?? '';

		return '' === $vertical . $horizontal ? 'ce' : $vertical . $horizontal;
	}
}
