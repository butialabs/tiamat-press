<?php
/**
 * Builds Tiamat URLs.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Url;

use Tiamat\Image\Versions;

defined( 'ABSPATH' ) || exit;

final class Builder {

	/**
	 * @param string   $base     Base URL, without a trailing slash.
	 * @param Signer   $signer   Signer.
	 * @param Versions $versions Cache busters.
	 * @param string   $format   Default output format; empty negotiates by Accept.
	 * @param int      $quality  Default quality; 0 uses the server's.
	 */
	public function __construct(
		private string $base,
		private Signer $signer,
		private Versions $versions,
		private string $format = '',
		private int $quality = 0
	) {}

	public function base(): string {
		return $this->base;
	}

	/**
	 * @param string             $path    Path relative to the Tiamat source, not escaped.
	 * @param array<int, string> $options Options, e.g. "rs:fill:300:200".
	 * @param string             $format  Output format; empty uses the default.
	 */
	public function url( string $path, array $options = [], string $format = '' ): string {
		if ( $this->quality > 0 && ! self::has( $options, 'q' ) ) {
			$options[] = 'q:' . $this->quality;
		}

		$version = $this->versions->get( $path );
		if ( '' !== $version ) {
			$options[] = 'cb:' . $version;
		}

		/**
		 * Filters the options of one URL.
		 *
		 * @param array<int, string> $options Options, e.g. [ 'rs:fill:300:200', 'g:face' ].
		 * @param string             $path    Path relative to the Tiamat source.
		 */
		$options = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'tiamat_options', $options, $path ) ), 'strlen' ) );

		$source = $this->source( $path );
		$format = '' !== $format ? $format : $this->format;
		// A vector has no use for a raster format.
		if ( '' !== $format && ! str_ends_with( strtolower( $path ), '.svg' ) ) {
			$source .= '@' . $format;
		}

		$signed = '/' . implode( '/', [ ...$options, $source ] );
		$url    = $this->base . '/' . $this->signer->sign( $signed ) . $signed;

		/**
		 * Filters a finished Tiamat URL. It is signed: changing anything after the host breaks it.
		 *
		 * @param string             $url     Tiamat URL.
		 * @param string             $path    Path relative to the Tiamat source.
		 * @param array<int, string> $options Options in the URL.
		 */
		return (string) apply_filters( 'tiamat_url', $url, $path, $options );
	}

	/**
	 * URL of the JSON description of an image.
	 *
	 * @param string $path Path relative to the Tiamat source.
	 */
	public function info_url( string $path ): string {
		$signed = '/' . $this->source( $path );

		return $this->base . '/info/' . $this->signer->sign_info( $signed ) . $signed;
	}

	/**
	 * @param string $path Relative path, not escaped.
	 */
	private function source( string $path ): string {
		if ( $this->signer->encrypts() ) {
			return 'enc/' . $this->signer->encrypt( $path );
		}

		$escaped = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );

		// "plain" and "enc" are keywords of the URL format, and Tiamat reads a path that decodes
		// to an absolute URL as an imgproxy base64 source.
		$keyword = 1 === preg_match( '~^(?:plain|enc)(?:/|$)~', $escaped );

		return $keyword || null !== self::base64_source( $escaped ) ? 'plain/' . $escaped : $escaped;
	}

	/**
	 * Decodes imgproxy's "{base64url URL}[.ext]", which may be split by '/', as Tiamat does.
	 *
	 * @param string $source Source part of a Tiamat URL, after any "plain/" or "enc/".
	 * @return string|null The absolute source URL, or null when it is a path.
	 */
	public static function base64_source( string $source ): ?string {
		$b64 = str_replace( '/', '', explode( '.', $source, 2 )[0] );

		if ( '' === $b64 || 1 !== preg_match( '~^[A-Za-z0-9_-]+=*$~', $b64 ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- imgproxy source URL.
		$url = base64_decode( strtr( rtrim( $b64, '=' ), '-_', '+/' ), true );

		return false !== $url && self::is_absolute( $url ) ? $url : null;
	}

	/**
	 * @param string $source Source URL.
	 */
	public static function is_absolute( string $source ): bool {
		return 1 === preg_match( '~^(?:https?|s3|local)://~', $source );
	}

	/**
	 * @param array<int, string> $options Options.
	 * @param string             $name    Option name.
	 */
	private static function has( array $options, string $name ): bool {
		foreach ( $options as $option ) {
			if ( str_starts_with( $option, $name . ':' ) ) {
				return true;
			}
		}

		return false;
	}
}
