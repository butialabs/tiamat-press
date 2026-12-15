<?php
/**
 * Maps this site's URLs to paths inside the Tiamat source, and back.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Url;

use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

final class SourceMap {

	/**
	 * @param array<int, array{url: string, dir: string, prefix: string}> $bases      Folders Tiamat can read, the most specific first; every value ends with a slash or is empty.
	 * @param array<int, string>                                          $hosts      Hosts (with port) that are this site.
	 * @param array{url: string, dir: string}                             $uploads    Uploads folder.
	 * @param array<int, string>                                          $extensions Extensions to convert.
	 */
	public function __construct( private array $bases, private array $hosts, private array $uploads, private array $extensions ) {}

	public static function from_site(): self {
		$dir     = wp_get_upload_dir();
		$uploads = [
			'url' => trailingslashit( $dir['baseurl'] ),
			'dir' => trailingslashit( wp_normalize_path( $dir['basedir'] ) ),
		];
		$source  = (string) Options::get( 'connection.source', 'uploads' );
		$bases   = [];

		if ( 'site' === $source ) {
			$root    = trailingslashit( wp_normalize_path( ABSPATH ) );
			$folders = [
				$uploads['url']                  => $uploads['dir'],
				trailingslashit( content_url() ) => trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ),
				trailingslashit( site_url() )    => $root,
			];

			foreach ( $folders as $url => $folder ) {
				// A folder moved outside the WordPress root is out of Tiamat's reach.
				if ( str_starts_with( $folder, $root ) ) {
					$bases[] = [
						'url'    => $url,
						'dir'    => $folder,
						'prefix' => substr( $folder, strlen( $root ) ),
					];
				}
			}
		} else {
			$prefix  = 'custom' === $source ? trim( (string) Options::get( 'connection.prefix', '' ), '/' ) : '';
			$bases[] = $uploads + [ 'prefix' => '' === $prefix ? '' : $prefix . '/' ];
		}

		$hosts = [];
		foreach ( [ $uploads['url'], home_url(), site_url() ] as $url ) {
			$host = self::host( $url );
			if ( '' !== $host ) {
				$hosts[] = $host;
				$hosts[] = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
			}
		}

		/**
		 * Filters the hosts whose image URLs belong to this site, e.g. an old domain.
		 *
		 * @param array<int, string> $hosts Hosts, with the port when there is one.
		 */
		$hosts = array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'tiamat_source_hosts', $hosts ) ) );

		return new self( $bases, array_values( array_unique( $hosts ) ), $uploads, (array) Options::get( 'image.extensions', [] ) );
	}

	/**
	 * @param string $url Absolute, protocol-relative or root-relative URL.
	 */
	public function from_url( string $url ): ?Source {
		$url = (string) preg_replace( '/[?#].*$/s', '', trim( $url ) );

		if ( 1 === preg_match( '~^(?:https?:)?//([^/]+)(/.*)$~is', $url, $m ) ) {
			if ( ! in_array( strtolower( $m[1] ), $this->hosts, true ) ) {
				return null;
			}
			$path = $m[2];
		} elseif ( str_starts_with( $url, '/' ) ) {
			$path = $url;
		} else {
			return null;
		}

		$path = rawurldecode( $path );

		foreach ( $this->bases as $base ) {
			$root = self::path( $base['url'] );
			if ( str_starts_with( $path, $root ) ) {
				return $this->make( $base, substr( $path, strlen( $root ) ) );
			}
		}

		return null;
	}

	/**
	 * @param string $upload Path relative to uploads, as in _wp_attached_file.
	 */
	public function from_upload( string $upload ): ?Source {
		$file = $this->uploads['dir'] . ltrim( $upload, '/' );

		foreach ( $this->bases as $base ) {
			if ( str_starts_with( $file, $base['dir'] ) ) {
				return $this->make( $base, substr( $file, strlen( $base['dir'] ) ) );
			}
		}

		return null;
	}

	/**
	 * Original URL of a path inside the Tiamat source.
	 *
	 * @param string $path Relative path, not escaped.
	 */
	public function to_url( string $path ): ?string {
		foreach ( $this->bases as $base ) {
			if ( '' === $base['prefix'] || str_starts_with( $path, $base['prefix'] ) ) {
				$rest = substr( $path, strlen( $base['prefix'] ) );

				return $base['url'] . implode( '/', array_map( 'rawurlencode', explode( '/', $rest ) ) );
			}
		}

		return null;
	}

	/**
	 * Matches image URLs of this site inside HTML, CSS or JSON (where "/" may be "\/").
	 * Group 1 is the URL without its query string.
	 */
	public function pattern(): string {
		$paths = array_unique(
			array_map(
				static fn ( array $base ): string => str_replace( '/', '\\\\?/', preg_quote( self::path( $base['url'] ), '~' ) ),
				$this->bases
			)
		);
		$hosts = array_map( static fn ( string $host ): string => preg_quote( $host, '~' ), $this->hosts );
		$exts  = array_map( static fn ( string $ext ): string => preg_quote( $ext, '~' ), $this->extensions );
		$quote = '&quot;|&\#0*3[49];|&\#x2[27];';

		return '~((?:(?:https?:)?(?:\\\\?/){2}(?:' . implode( '|', $hosts ) . ')|(?<=["\'(,\s=;]))'
			. '(?:' . implode( '|', $paths ) . ')(?!\\\\?/)'
			. '(?:(?!' . $quote . '|https?:)[^"\'<>\s?])*?'
			. '\.(?:' . implode( '|', $exts ) . '))'
			. '(?=$|["\'\s<>),;?\#&\\\\])'
			. '(?:\?(?:(?!' . $quote . ')[^"\'\s<>),\\\\\#])*)?~i';
	}

	/**
	 * Cheap check before running the pattern.
	 *
	 * @param string $text Any text.
	 */
	public function mentions( string $text ): bool {
		foreach ( $this->bases as $base ) {
			$path = self::path( $base['url'] );
			if ( str_contains( $text, $path ) || str_contains( $text, str_replace( '/', '\/', $path ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array{url: string, dir: string, prefix: string} $base Folder.
	 * @param string                                          $rest Path below it.
	 */
	private function make( array $base, string $rest ): ?Source {
		$ext = strtolower( pathinfo( $rest, PATHINFO_EXTENSION ) );

		if ( ! in_array( $ext, $this->extensions, true ) || 1 === preg_match( '~(?:^|/)\.\.(?:/|$)|[\\\\\0]~', $rest ) ) {
			return null;
		}

		$rest   = ltrim( (string) preg_replace( '~/{2,}~', '/', $rest ), '/' );
		$file   = $base['dir'] . $rest;
		$upload = str_starts_with( $file, $this->uploads['dir'] ) ? substr( $file, strlen( $this->uploads['dir'] ) ) : '';

		/**
		 * Filters the path sent to Tiamat. Return an empty string to leave the image alone.
		 *
		 * @param string $path   Path relative to the Tiamat source.
		 * @param string $upload Path relative to uploads, or empty.
		 */
		$path = (string) apply_filters( 'tiamat_source_path', $base['prefix'] . $rest, $upload );

		return '' === $path ? null : new Source( $path, $file, $upload );
	}

	/**
	 * @param string $url URL.
	 */
	private static function path( string $url ): string {
		return rawurldecode( (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?: '/' ) );
	}

	/**
	 * @param string $url URL.
	 */
	private static function host( string $url ): string {
		$parts = wp_parse_url( $url );

		return strtolower( ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
	}
}
