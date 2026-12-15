<?php
/**
 * Turns any image URL of this site into a rendition, finding the original behind "-300x200" names.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Image;

use Tiamat\Url\Source;
use Tiamat\Url\SourceMap;

defined( 'ABSPATH' ) || exit;

final class Resolver {

	/** @var array<string, string|null> URL to Tiamat URL. */
	private array $urls = [];

	/** @var array<string, bool> Uploads path to whether an attachment uses it. */
	private array $attached = [];

	/**
	 * @param SourceMap $map   Source map.
	 * @param Sizes     $sizes Sizes.
	 */
	public function __construct( private SourceMap $map, private Sizes $sizes ) {}

	/**
	 * @param string $url URL as found, without HTML or JSON escaping.
	 */
	public function url( string $url ): ?string {
		if ( ! array_key_exists( $url, $this->urls ) ) {
			$this->urls[ $url ] = $this->rendition( $url )?->url();
		}

		return $this->urls[ $url ];
	}

	/**
	 * @param string $url URL as found.
	 * @param int    $id  Attachment id, when known.
	 */
	public function rendition( string $url, int $id = 0 ): ?Rendition {
		$source = $this->map->from_url( $url );
		if ( ! $source ) {
			return null;
		}

		$known = $id > 0 ? $this->sizes->for_file( $id, $source ) : null;
		if ( $known ) {
			return $known;
		}
		if ( $this->sizes->is_skipped( $source ) ) {
			return null;
		}

		$parts = Sizes::split( $source->name() );
		if ( $parts ) {
			$original = $this->original( $source, $parts );
			if ( $original ) {
				return $this->sizes->sized( $original, 0, 0, $parts['width'], $parts['height'] );
			}
		}

		return $this->sizes->full( $source );
	}

	/**
	 * Looks up, in one query, the originals that are not on this server's disk.
	 *
	 * @param array<int, string> $urls URLs found in the page.
	 */
	public function prime( array $urls ): void {
		$missing = [];

		foreach ( $urls as $url ) {
			$source = $this->map->from_url( $url );
			$parts  = $source ? Sizes::split( $source->name() ) : null;

			// With the resized file on disk there is nothing to ask the database: the original is there too, or gone.
			if ( ! $parts || '' === $source->upload || is_file( $source->file ) || $this->on_disk( $source, $parts ) ) {
				continue;
			}
			foreach ( self::names( $parts ) as $name ) {
				$missing[] = $source->sibling( $name )->upload;
			}
		}

		$missing = array_values( array_diff( array_unique( $missing ), array_map( 'strval', array_keys( $this->attached ) ) ) );
		sort( $missing );

		foreach ( array_chunk( $missing, 500 ) as $chunk ) {
			$found = $this->query( $chunk );
			foreach ( $chunk as $path ) {
				$this->attached[ $path ] = in_array( $path, $found, true );
			}
		}
	}

	/**
	 * @param Source                                                    $source The resized file.
	 * @param array{stem: string, ext: string, width: int, height: int} $parts  Its name, split.
	 */
	private function original( Source $source, array $parts ): ?Source {
		$local = $this->on_disk( $source, $parts );
		if ( $local ) {
			return $local;
		}

		foreach ( self::names( $parts ) as $name ) {
			$candidate = $source->sibling( $name );
			if ( ! empty( $this->attached[ $candidate->upload ] ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * @param Source                                                    $source The resized file.
	 * @param array{stem: string, ext: string, width: int, height: int} $parts  Its name, split.
	 */
	private function on_disk( Source $source, array $parts ): ?Source {
		foreach ( self::names( $parts ) as $name ) {
			$candidate = $source->sibling( $name );
			if ( is_file( $candidate->file ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * When WordPress made a "-scaled" or "-rotated" copy, that is the one attached.
	 *
	 * @param array{stem: string, ext: string, width: int, height: int} $parts Split name.
	 * @return array<int, string>
	 */
	private static function names( array $parts ): array {
		return [ $parts['stem'] . '-scaled.' . $parts['ext'], $parts['stem'] . '-rotated.' . $parts['ext'], $parts['stem'] . '.' . $parts['ext'] ];
	}

	/**
	 * @param array<int, string> $paths Paths relative to uploads.
	 * @return array<int, string> Those that belong to an attachment.
	 */
	private function query( array $paths ): array {
		global $wpdb;

		$key   = md5( implode( "\n", $paths ) );
		$found = wp_cache_get( $key, 'tiamat' );

		if ( ! is_array( $found ) ) {
			$marks = implode( ',', array_fill( 0, count( $paths ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- only %s marks are interpolated; cached below.
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ( {$marks} )", $paths ) );
			wp_cache_set( $key, $found, 'tiamat', HOUR_IN_SECONDS );
		}

		return $found;
	}
}
