<?php
/**
 * Core image filters.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Rewrite;

use Tiamat\Image\Rendition;
use Tiamat\Plugin;
use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

final class Filters {

	/**
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_filter( 'image_downsize', [ $this, 'downsize' ], 20, 3 );
		add_filter( 'wp_calculate_image_srcset_meta', [ $this, 'srcset_meta' ], 20 );
		add_filter( 'wp_calculate_image_srcset', [ $this, 'srcset' ], 20, 5 );
		add_filter( 'wp_get_attachment_image_attributes', [ $this, 'attributes' ], 20, 3 );
		add_filter( 'wp_content_img_tag', [ $this, 'content_image' ], 20, 3 );
		add_filter( 'style_loader_src', [ $this, 'stylesheet' ], 20 );
		add_filter( 'wp_resource_hints', [ $this, 'hints' ], 10, 2 );
		add_filter( 'wp_insert_post_data', [ $this, 'saved_content' ], 20 );
		add_action( 'template_redirect', [ $this, 'start_buffer' ], PHP_INT_MIN );
	}

	/**
	 * @param mixed                  $out  Result of another plugin.
	 * @param int|string             $id   Attachment id.
	 * @param string|array<int, int> $size Size.
	 */
	public function downsize( mixed $out, $id, $size ): mixed {
		if ( $out || ! $this->active() || ! ( is_string( $size ) || is_array( $size ) ) ) {
			return $out;
		}

		$image = $this->plugin->sizes()->resolve( (int) $id, $size );
		if ( ! $image ) {
			return $out;
		}

		[ $width, $height ] = image_constrain_size_for_editor( $image->width, $image->height, $size );

		return [ $image->url(), $width, $height, ! $image->full ];
	}

	/**
	 * Core gives up on srcset when no size exists on disk. Tiamat does not need them.
	 *
	 * @param mixed $meta Attachment metadata.
	 */
	public function srcset_meta( mixed $meta ): mixed {
		if ( is_array( $meta ) && empty( $meta['sizes'] ) && ! empty( $meta['file'] ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) && $this->srcset_on() ) {
			$meta['sizes'] = [
				'tiamat' => [
					'file'      => wp_basename( $meta['file'] ),
					'width'     => $meta['width'],
					'height'    => $meta['height'],
					'mime-type' => '',
				],
			];
		}

		return $meta;
	}

	/**
	 * @param mixed           $sources Sources found by core.
	 * @param array<int, int> $size    Width and height in use.
	 * @param string          $src     Image URL.
	 * @param mixed           $meta    Attachment metadata.
	 * @param int             $id      Attachment id.
	 */
	public function srcset( mixed $sources, $size, $src, $meta, $id ): mixed {
		if ( ! $this->active() || ! is_array( $sources ) || empty( $meta['width'] ) || empty( $meta['height'] ) ) {
			return $sources;
		}

		$width  = (int) ( $size[0] ?? 0 );
		$height = (int) ( $size[1] ?? 0 );
		$image  = $this->srcset_on() && $width > 0 && $height > 0 ? $this->plugin->sizes()->resolve( (int) $id, [ $width, $height ] ) : null;

		if ( $image && abs( $image->width - $width ) <= 1 && count( $image->candidates() ) > 1 ) {
			$sources = [];
			foreach ( $image->candidates() as $value => $url ) {
				$sources[ $value ] = [
					'url'        => $url,
					'descriptor' => 'w',
					'value'      => $value,
				];
			}

			return $sources;
		}

		foreach ( $sources as $key => $source ) {
			$sources[ $key ]['url'] = $this->plugin->resolver()->url( (string) $source['url'] ) ?? $source['url'];
		}

		return $sources;
	}

	/**
	 * @param array<string, mixed>   $attr       Attributes.
	 * @param \WP_Post               $attachment Attachment.
	 * @param string|array<int, int> $size       Size.
	 * @return array<string, mixed>
	 */
	public function attributes( $attr, $attachment, $size ): array {
		$attr = (array) $attr;
		$src  = (string) ( $attr['src'] ?? '' );

		if ( ! $this->active() || ! str_starts_with( $src, $this->plugin->builder()->base() . '/' ) ) {
			return $attr;
		}

		if ( isset( $attr['data-no-tiamat'] ) || in_array( 'no-tiamat', explode( ' ', (string) ( $attr['class'] ?? '' ) ), true ) ) {
			$attr['src'] = $this->plugin->reverter()->url( $src ) ?? $src;
			unset( $attr['srcset'], $attr['sizes'] );

			return $attr;
		}

		$image  = $this->srcset_on() ? $this->plugin->sizes()->resolve( (int) $attachment->ID, $size ) : null;
		$srcset = $image ? $image->srcset() : '';

		if ( '' !== $srcset ) {
			$attr['srcset'] = $srcset;
			$attr['sizes']  = ! empty( $attr['sizes'] ) ? $attr['sizes'] : self::sizes_attribute( $image->width );
		} elseif ( ! $this->srcset_on() ) {
			unset( $attr['srcset'], $attr['sizes'] );
		}

		return $attr;
	}

	/**
	 * Images written in posts, widgets and block templates.
	 *
	 * @param string $html    Image tag.
	 * @param string $context Where it is.
	 * @param int    $id      Attachment id, or 0.
	 */
	public function content_image( $html, $context, $id ): string {
		$html = (string) $html;
		$tag  = new Tag( $html );
		$src  = (string) $tag->get( 'src' );

		if ( '' === $src || ! $this->active() || $tag->opted_out() ) {
			return $html;
		}

		$image = $this->plugin->resolver()->rendition( $src, (int) $id );
		if ( ! $image ) {
			return $html;
		}

		$tag->set( 'src', $image->url() );

		$srcset = $this->srcset_on() ? $image->srcset() : '';
		if ( '' !== $srcset ) {
			$tag->set( 'srcset', $srcset );
			if ( '' === (string) $tag->get( 'sizes' ) ) {
				$shown = (int) $tag->get( 'width' );
				$tag->set( 'sizes', self::sizes_attribute( $shown > 0 ? $shown : $image->width ) );
			}
		} elseif ( $this->srcset_on() && null !== $tag->get( 'srcset' ) ) {
			$tag->set( 'srcset', $this->rewrite( (string) $tag->get( 'srcset' ) ) );
		} elseif ( ! $this->srcset_on() ) {
			$tag->remove( 'srcset' );
			$tag->remove( 'sizes' );
		}

		return $tag->html();
	}

	/**
	 * Every image tag in some markup. Harmless when they are already converted.
	 *
	 * @param string $html Markup.
	 */
	public function images( string $html ): string {
		if ( ! $this->active() || ! str_contains( $html, '<img' ) ) {
			return $html;
		}

		return preg_replace_callback(
			'/<img\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*+>/i',
			function ( array $m ): string {
				preg_match( '/wp-image-(\d+)/', $m[0], $id );

				return $this->content_image( $m[0], 'tiamat', (int) ( $id[1] ?? 0 ) );
			},
			$html
		) ?? $html;
	}

	/**
	 * @param mixed $src Stylesheet URL.
	 */
	public function stylesheet( mixed $src ): mixed {
		if ( ! is_string( $src ) || ! Options::flag( 'scope.css_files' ) || ! $this->plugin->ready() || ! $this->plugin->context()->html() ) {
			return $src;
		}

		return $this->plugin->stylesheets()->src( $src );
	}

	/**
	 * @param mixed  $urls     Hints.
	 * @param string $relation Relation type.
	 */
	public function hints( mixed $urls, $relation ): mixed {
		if ( 'preconnect' === $relation && is_array( $urls ) && $this->active() ) {
			$parts  = wp_parse_url( $this->plugin->builder()->base() );
			$urls[] = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		}

		return $urls;
	}

	/**
	 * Safety net: no Tiamat URL ever reaches the database.
	 *
	 * @param mixed $data Post data.
	 */
	public function saved_content( mixed $data ): mixed {
		if ( is_array( $data ) && Options::configured() ) {
			foreach ( [ 'post_content', 'post_excerpt' ] as $field ) {
				if ( ! empty( $data[ $field ] ) ) {
					$data[ $field ] = $this->plugin->reverter()->text( (string) $data[ $field ] );
				}
			}
		}

		return $data;
	}

	/**
	 * Opened as late as page caches allow, inside theirs, so they store the converted page.
	 */
	public function start_buffer(): void {
		if ( is_feed() || is_robots() || is_favicon() || is_trackback() || ! $this->plugin->ready() || ! $this->plugin->context()->html() ) {
			return;
		}

		ob_start( [ $this->plugin->html(), 'buffer' ] );
	}

	private function active(): bool {
		return $this->plugin->ready() && $this->plugin->context()->filters();
	}

	private function srcset_on(): bool {
		return Options::flag( 'image.srcset' ) && $this->active();
	}

	/**
	 * @param string $text Text with image URLs.
	 */
	private function rewrite( string $text ): string {
		try {
			return $this->plugin->urls()->replace( $text );
		} catch ( \RuntimeException ) {
			return $text;
		}
	}

	/**
	 * @param int $width Width in use.
	 */
	private static function sizes_attribute( int $width ): string {
		return sprintf( '(max-width: %1$dpx) 100vw, %1$dpx', $width );
	}
}
