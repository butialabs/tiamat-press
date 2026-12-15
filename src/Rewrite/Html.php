<?php
/**
 * Last pass over the finished page, for the URLs no filter sees: page builders, theme templates,
 * inline CSS, lazy load attributes, social tags and JSON-LD.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Rewrite;

defined( 'ABSPATH' ) || exit;

final class Html {

	private const MAX_BYTES = 10 * MB_IN_BYTES;

	/** Comments and raw text elements come first, so tags inside them are never matched on their own. */
	private const TOKENS = '~<!--.*?-->|<(script|style|textarea|pre|code|xmp)\b(?:[^>"\']|"[^"]*+"|\'[^\']*+\')*+>.*?</\1\s*>|<[a-z](?:[^>"\']|"[^"]*+"|\'[^\']*+\')*+>~is';

	private bool $started = false;

	private bool $skip = false;

	/**
	 * @param Urls $urls    URL replacer.
	 * @param bool $links   Convert links to images.
	 * @param bool $scripts Convert inline scripts other than JSON-LD.
	 */
	public function __construct( private Urls $urls, private bool $links = true, private bool $scripts = false ) {}

	/**
	 * Output buffer callback. Anything unexpected returns the page as it came.
	 *
	 * @param string $html Buffer.
	 */
	public function buffer( string $html ): string {
		if ( ! $this->started ) {
			$this->started = true;
			$this->skip    = ! self::is_page( $html );
		}

		if ( $this->skip || '' === $html || strlen( $html ) > self::MAX_BYTES ) {
			return $html;
		}

		try {
			return $this->rewrite( $html );
		} catch ( \Throwable ) {
			return $html;
		}
	}

	/**
	 * @param string $html HTML.
	 * @throws \RuntimeException When PCRE gives up.
	 */
	public function rewrite( string $html ): string {
		$this->urls->prime( $html );

		$out = preg_replace_callback( self::TOKENS, [ $this, 'token' ], $html );

		if ( null === $out ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught in buffer(), never printed.
			throw new \RuntimeException( preg_last_error_msg() );
		}

		return $out;
	}

	/**
	 * @param array<int, string> $m Match.
	 */
	private function token( array $m ): string {
		$token = $m[0];

		if ( str_starts_with( $token, '<!--' ) ) {
			return $token;
		}

		$raw = strtolower( $m[1] ?? '' );

		if ( 'style' === $raw ) {
			return $this->opening( $token )->opted_out() ? $token : $this->urls->replace( $token );
		}

		if ( 'script' === $raw ) {
			$tag  = $this->opening( $token );
			$json = 'application/ld+json' === strtolower( trim( (string) $tag->get( 'type' ) ) );

			return ( $json || $this->scripts ) && ! $tag->opted_out() ? $this->urls->replace( $token ) : $token;
		}

		return '' === $raw ? $this->tag( $token ) : $token;
	}

	/**
	 * @param string $html One tag.
	 */
	private function tag( string $html ): string {
		// The HTML went through here already if nothing changes, which is most tags.
		$new = $this->urls->replace( $html );
		if ( $new === $html ) {
			return $html;
		}

		$tag = new Tag( $html );
		if ( $tag->opted_out() ) {
			return $html;
		}

		switch ( $tag->name() ) {
			case 'input':
				// A form must send back what it was given.
				return 'image' === strtolower( (string) $tag->get( 'type' ) ) ? $new : $html;

			case 'option':
			case 'button':
				return $html;

			case 'a':
				if ( ! $this->links || null !== $tag->get( 'download' ) ) {
					$changed = new Tag( $new );
					$changed->set( 'href', (string) $tag->get( 'href' ) );

					return $changed->html();
				}
		}

		return $new;
	}

	/**
	 * @param string $element Whole element.
	 */
	private function opening( string $element ): Tag {
		preg_match( '~^<[a-z]+(?:[^>"\']|"[^"]*+"|\'[^\']*+\')*+>~i', $element, $m );

		return new Tag( $m[0] ?? $element );
	}

	/**
	 * @param string $html Start of the output.
	 */
	private static function is_page( string $html ): bool {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && 1 !== preg_match( '~text/html|application/xhtml~i', $header ) ) {
				return false;
			}
		}

		return 1 === preg_match( '~^\s*(?:\xEF\xBB\xBF|<!--.*?-->|\s)*<(?:!doctype\s+html|html|head|body)\b~is', $html );
	}
}
