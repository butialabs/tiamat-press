<?php
/**
 * Optional copies of the CSS files page builders write in uploads, with Tiamat URLs inside.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Rewrite;

defined( 'ABSPATH' ) || exit;

final class Stylesheets {

	private const MAX_BYTES = 2 * MB_IN_BYTES;

	/**
	 * @param Urls   $urls        URL replacer.
	 * @param string $fingerprint Changes when the resulting URLs would.
	 */
	public function __construct( private Urls $urls, private string $fingerprint ) {}

	/**
	 * Filter for style_loader_src. Returns the original on any problem.
	 *
	 * @param string $src Stylesheet URL.
	 */
	public function src( string $src ): string {
		$uploads = wp_get_upload_dir();
		$clean   = set_url_scheme( (string) preg_replace( '/[?#].*$/', '', $src ) );
		$base    = set_url_scheme( trailingslashit( $uploads['baseurl'] ) );

		if ( ! str_ends_with( strtolower( $clean ), '.css' ) || ! str_starts_with( $clean, $base ) || str_starts_with( $clean, $base . 'tiamat/' ) ) {
			return $src;
		}

		$path = rawurldecode( substr( $clean, strlen( $base ) ) );
		$file = trailingslashit( $uploads['basedir'] ) . $path;

		if ( str_contains( $path, '..' ) || ! is_file( $file ) || filesize( $file ) > self::MAX_BYTES ) {
			return $src;
		}

		$id   = substr( md5( $path ), 0, 12 );
		$name = $id . '-' . substr( md5( $this->fingerprint . $base . filemtime( $file ) . filesize( $file ) ), 0, 12 ) . '.css';
		$dir  = trailingslashit( $uploads['basedir'] ) . 'tiamat/css';

		if ( ! is_file( $dir . '/' . $name ) && ! $this->write( $file, $clean, $dir, $name, $id ) ) {
			return $src;
		}

		return $base . 'tiamat/css/' . $name;
	}

	/**
	 * Makes relative URLs absolute: the copy lives in another folder.
	 *
	 * @param string $css CSS.
	 * @param string $url URL of the original file.
	 */
	public static function absolute( string $css, string $url ): string {
		$folder = dirname( $url ) . '/';
		$fix    = static function ( string $target ) use ( $folder ): string {
			if ( '' === $target || 1 === preg_match( '~^(?:[a-z][a-z0-9+.-]*:|/|#)~i', $target ) ) {
				return $target;
			}

			preg_match( '~^([a-z]+://[^/]+)(/.*)$~i', $folder, $m );
			$out = [];
			foreach ( explode( '/', ( $m[2] ?? '/' ) . $target ) as $part ) {
				if ( '..' === $part ) {
					if ( count( $out ) > 1 ) {
						array_pop( $out );
					}
				} elseif ( '.' !== $part ) {
					$out[] = $part;
				}
			}

			return ( $m[1] ?? '' ) . implode( '/', $out );
		};

		$css = preg_replace_callback(
			'~url\(\s*(["\']?)([^"\')]+?)\1\s*\)~i',
			static fn ( array $m ): string => 'url(' . $m[1] . $fix( $m[2] ) . $m[1] . ')',
			$css
		) ?? $css;

		return preg_replace_callback(
			'~(@import\s+)(["\'])([^"\']+)\2~i',
			static fn ( array $m ): string => $m[1] . $m[2] . $fix( $m[3] ) . $m[2],
			$css
		) ?? $css;
	}

	/**
	 * @param string $file Original file.
	 * @param string $url  Original URL.
	 * @param string $dir  Folder of the copies.
	 * @param string $name File name of the copy.
	 * @param string $id   Part of the name shared by every copy of this file.
	 */
	private function write( string $file, string $url, string $dir, string $name, string $id ): bool {
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem may need credentials, which a visitor's request cannot give.
		try {
			$css = $this->urls->replace( self::absolute( (string) file_get_contents( $file ), $url ) );
		} catch ( \RuntimeException ) {
			return false;
		}

		// Renamed into place, so nobody reads half a file.
		$temp = $dir . '/' . wp_unique_id( $name . '.' . getmypid() . '.' ) . '.tmp';
		if ( false === @file_put_contents( $temp, $css ) || ! @rename( $temp, $dir . '/' . $name ) ) {
			@unlink( $temp );
			return false;
		}
		// phpcs:enable

		// Cached pages may still use an old copy for a while.
		foreach ( glob( $dir . '/' . $id . '-*.css' ) ?: [] as $old ) {
			if ( basename( $old ) !== $name && filemtime( $old ) < time() - MONTH_IN_SECONDS ) {
				wp_delete_file( $old );
			}
		}

		return true;
	}
}
