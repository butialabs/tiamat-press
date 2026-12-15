<?php
/**
 * Replaces this site's image URLs inside any text: an HTML tag, CSS or JSON.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Rewrite;

use Tiamat\Image\Resolver;
use Tiamat\Url\SourceMap;

defined( 'ABSPATH' ) || exit;

final class Urls {

	private string $pattern;

	/**
	 * @param SourceMap $map      Source map.
	 * @param Resolver  $resolver Resolver.
	 * @param string    $base     Tiamat base URL.
	 */
	public function __construct( private SourceMap $map, private Resolver $resolver, private string $base ) {
		$this->pattern = $map->pattern();
	}

	/**
	 * Looks up every URL of a page at once.
	 *
	 * @param string $text Whole page.
	 */
	public function prime( string $text ): void {
		if ( preg_match_all( $this->pattern, $text, $m ) ) {
			$this->resolver->prime( array_map( [ self::class, 'decode' ], array_unique( $m[1] ) ) );
		}
	}

	/**
	 * @param string $text Text.
	 * @throws \RuntimeException When PCRE gives up.
	 */
	public function replace( string $text ): string {
		if ( ! $this->map->mentions( $text ) ) {
			return $text;
		}

		$out = preg_replace_callback( $this->pattern, [ $this, 'one' ], $text );

		if ( null === $out ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught by the callers, never printed.
			throw new \RuntimeException( preg_last_error_msg() );
		}

		return $out;
	}

	/**
	 * @param array<int, string> $m Match.
	 */
	private function one( array $m ): string {
		$url = self::decode( $m[1] );

		// A Tiamat that shares the site's host, under a path prefix.
		if ( str_starts_with( $url, $this->base . '/' ) ) {
			return $m[0];
		}

		$new = $this->resolver->url( $url );

		// The text is already escaped, so only plain URL characters may go in.
		if ( null === $new || 1 === preg_match( '/["\'<>\s\\\\&]/', $new ) ) {
			return $m[0];
		}

		return str_contains( $m[1], '\/' ) ? str_replace( '/', '\/', $new ) : $new;
	}

	/**
	 * @param string $url URL as written in HTML or JSON.
	 */
	private static function decode( string $url ): string {
		if ( str_contains( $url, '\\' ) ) {
			$json = json_decode( '"' . $url . '"' );
			$url  = is_string( $json ) ? $json : $url;
		}

		return str_contains( $url, '&' ) ? html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $url;
	}
}
