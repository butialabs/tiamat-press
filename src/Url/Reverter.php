<?php
/**
 * Turns Tiamat URLs back into the originals, so none is ever stored in the content.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Url;

defined( 'ABSPATH' ) || exit;

final class Reverter {

	/**
	 * @param string    $base   Tiamat base URL.
	 * @param Signer    $signer Signer, for encrypted paths.
	 * @param SourceMap $map    Source map.
	 */
	public function __construct( private string $base, private Signer $signer, private SourceMap $map ) {}

	/**
	 * @param string $url Tiamat URL.
	 */
	public function url( string $url ): ?string {
		if ( '' === $this->base || ! str_starts_with( $url, $this->base . '/' ) ) {
			return null;
		}

		$segments = explode( '/', substr( $url, strlen( $this->base ) + 1 ) );
		array_shift( $segments );

		while ( $segments && 1 === preg_match( '/^[a-z_]+:/', $segments[0] ) ) {
			array_shift( $segments );
		}

		$encrypted = 'enc' === ( $segments[0] ?? '' );
		$plain     = 'plain' === ( $segments[0] ?? '' );
		if ( $encrypted || $plain ) {
			array_shift( $segments );
		}

		$source = implode( '/', $segments );
		if ( ! $encrypted && ! $plain ) {
			$b64 = Builder::base64_source( $source );
			if ( null !== $b64 ) {
				return $this->absolute( $b64 );
			}
		}

		$path = (string) preg_replace( '/@[a-z0-9]+$/', '', $source );
		if ( Builder::is_absolute( $path ) ) {
			return $this->absolute( $path, true );
		}

		$path = $encrypted ? $this->signer->decrypt( $path ) : rawurldecode( $path );
		if ( null !== $path && ! $encrypted && Builder::is_absolute( $path ) ) {
			return $this->absolute( $path );
		}

		return null === $path || '' === $path ? null : $this->map->to_url( $path );
	}

	/**
	 * Absolute source URLs from imgproxy-style links: http(s) is already the original,
	 * local:/// is relative to the source root, s3:// has no public URL here.
	 *
	 * @param string $source  Source URL.
	 * @param bool   $escaped Whether a local:/// path is still escaped.
	 */
	private function absolute( string $source, bool $escaped = false ): ?string {
		if ( str_starts_with( $source, 'local:///' ) ) {
			$path = ltrim( substr( $source, strlen( 'local:///' ) ), '/' );
			$path = $escaped ? rawurldecode( $path ) : $path;

			return '' === $path ? null : $this->map->to_url( $path );
		}

		return str_starts_with( $source, 'http' ) ? $source : null;
	}

	/**
	 * @param string $text Post content.
	 */
	public function text( string $text ): string {
		$escaped = str_replace( '/', '\/', $this->base ) . '\/';

		if ( '' === $this->base || ! ( str_contains( $text, $this->base . '/' ) || str_contains( $text, $escaped ) ) ) {
			return $text;
		}

		$text = preg_replace_callback(
			'~' . preg_quote( $this->base, '~' ) . '/[^\s"\'<>()\\\\,]+~',
			fn ( array $m ): string => $this->url( $m[0] ) ?? $m[0],
			$text
		) ?? $text;

		// The same inside JSON.
		return preg_replace_callback(
			'~' . preg_quote( $escaped, '~' ) . '(?:[^\s"\'<>()\\\\,]|\\\\/)+~',
			function ( array $m ): string {
				$url = $this->url( str_replace( '\/', '/', $m[0] ) );

				return null === $url ? $m[0] : str_replace( '/', '\/', $url );
			},
			$text
		) ?? $text;
	}
}
