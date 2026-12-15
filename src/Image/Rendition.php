<?php
/**
 * One image at one size.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Image;

use Tiamat\Support\Options;
use Tiamat\Url\Builder;

defined( 'ABSPATH' ) || exit;

final class Rendition {

	/** Candidate widths for srcset. */
	private const LADDER = [ 320, 480, 640, 768, 1024, 1280, 1536, 1920, 2048 ];

	/**
	 * Source dimensions are 0 when unknown; then there is no srcset.
	 *
	 * @param Builder $builder       URL builder.
	 * @param string  $path          Path relative to the Tiamat source.
	 * @param int     $width         Width; 0 when unknown.
	 * @param int     $height        Height; 0 when unknown.
	 * @param int     $source_width  Width of the original.
	 * @param int     $source_height Height of the original.
	 * @param bool    $crop          Whether the size cuts the image.
	 * @param string  $gravity       Gravity of the crop, e.g. "nowe"; empty uses the server's.
	 * @param int     $max_width     Cap for full size images; 0 for none.
	 * @param bool    $full          Full size image.
	 */
	public function __construct(
		private Builder $builder,
		public readonly string $path,
		public readonly int $width,
		public readonly int $height,
		private int $source_width = 0,
		private int $source_height = 0,
		public readonly bool $crop = false,
		private string $gravity = '',
		private int $max_width = 0,
		public readonly bool $full = false
	) {}

	public function url(): string {
		if ( $this->full ) {
			// Tiamat never enlarges, so the cap is safe without knowing the dimensions.
			return $this->builder->url( $this->path, $this->max_width > 0 ? [ 'rs:fit:' . $this->max_width . ':0' ] : [] );
		}

		return $this->resized( $this->width, $this->height );
	}

	/**
	 * Width to URL, the current size first (an old iOS bug needs that order).
	 *
	 * @return array<int, string>
	 */
	public function candidates(): array {
		if ( $this->width < 1 || $this->height < 1 || $this->source_width < 1 || $this->source_height < 1 ) {
			return [];
		}

		$urls = [ $this->width => $this->url() ];

		foreach ( $this->widths() as $width ) {
			$height = $this->crop
				? $width * $this->height / $this->width
				: $width * $this->source_height / $this->source_width;

			$urls[ $width ] = $this->resized( $width, (int) round( $height ) );
		}

		return $urls;
	}

	/**
	 * Empty when there is nothing to choose from.
	 */
	public function srcset(): string {
		$parts = [];
		foreach ( $this->candidates() as $width => $url ) {
			$parts[] = $url . ' ' . $width . 'w';
		}

		return count( $parts ) > 1 ? implode( ', ', $parts ) : '';
	}

	/**
	 * @return array<int, int>
	 */
	private function widths(): array {
		// The widest crop of this shape that fits in the original.
		$available = $this->crop
			? (int) floor( min( $this->source_width, $this->source_height * $this->width / $this->height ) )
			: $this->source_width;

		/** This filter is documented in wp-includes/media.php */
		$limit = (int) apply_filters( 'max_srcset_image_width', 2048, [ $this->width, $this->height ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		$limit = min( $available, $limit > 0 ? $limit : Options::MAX_DIMENSION, Options::MAX_DIMENSION );
		if ( $this->full && $this->max_width > 0 ) {
			$limit = min( $limit, $this->max_width );
		}
		// A thumbnail needs high density copies, not a 2048px one.
		if ( $this->width <= 300 ) {
			$limit = min( $limit, $this->width * 4 );
		}

		$widths = [];
		foreach ( [ $this->width * 2, ...self::LADDER ] as $width ) {
			$close = array_filter( [ $this->width, ...$widths ], static fn ( int $other ): bool => abs( $other - $width ) < $width * 0.1 );
			if ( $width <= $limit && ! $close ) {
				$widths[] = $width;
			}
		}
		sort( $widths );

		/**
		 * Filters the extra widths offered in srcset.
		 *
		 * @param array<int, int> $widths Widths in pixels.
		 * @param Rendition       $image  Image being printed.
		 */
		$widths = array_map( 'intval', (array) apply_filters( 'tiamat_srcset_widths', $widths, $this ) );

		return array_filter( $widths, fn ( int $width ): bool => $width > 0 && $width <= $available && $width !== $this->width );
	}

	/**
	 * @param int $width  Width.
	 * @param int $height Height.
	 */
	private function resized( int $width, int $height ): string {
		$width  = max( 1, $width );
		$height = max( 1, $height );
		$scale  = min( 1, Options::MAX_DIMENSION / max( $width, $height ) );

		// Always "fill": the exact size WordPress declares, without off-by-one rounding.
		$options = [ sprintf( 'rs:fill:%d:%d', max( 1, (int) round( $width * $scale ) ), max( 1, (int) round( $height * $scale ) ) ) ];
		if ( $this->crop && '' !== $this->gravity ) {
			$options[] = 'g:' . $this->gravity;
		}

		return $this->builder->url( $this->path, $options );
	}
}
