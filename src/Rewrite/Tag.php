<?php
/**
 * Minimal reader for one HTML tag. ClassicPress has no HTML API, so both platforms use this.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Rewrite;

defined( 'ABSPATH' ) || exit;

final class Tag {

	/**
	 * @param string $html One opening tag, "<img ...>".
	 */
	public function __construct( private string $html ) {}

	public function html(): string {
		return $this->html;
	}

	public function name(): string {
		return 1 === preg_match( '/^<([a-z][a-z0-9:-]*)/i', $this->html, $m ) ? strtolower( $m[1] ) : '';
	}

	/**
	 * Decoded value, an empty string for a bare attribute, or null.
	 *
	 * @param string $name Attribute name.
	 */
	public function get( string $name ): ?string {
		$found = $this->find( $name );

		return $found ? html_entity_decode( $found['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : null;
	}

	/**
	 * @param string $name  Attribute name.
	 * @param string $value Raw value; escaped here.
	 */
	public function set( string $name, string $value ): void {
		$attribute = $name . '="' . esc_attr( $value ) . '"';
		$found     = $this->find( $name );

		if ( $found ) {
			$this->html = substr_replace( $this->html, $attribute, $found['start'], $found['length'] );
			return;
		}

		$this->html = (string) preg_replace_callback(
			'~^<[a-z][a-z0-9:-]*~i',
			static fn ( array $m ): string => $m[0] . ' ' . $attribute,
			$this->html,
			1
		);
	}

	/**
	 * @param string $name Attribute name.
	 */
	public function remove( string $name ): void {
		$found = $this->find( $name );

		if ( $found ) {
			$this->html = substr_replace( $this->html, '', $found['start'], $found['length'] );
		}
	}

	/**
	 * Whether the author asked to leave this tag alone.
	 */
	public function opted_out(): bool {
		if ( false === stripos( $this->html, 'no-tiamat' ) ) {
			return false;
		}

		return null !== $this->find( 'data-no-tiamat' )
			|| in_array( 'no-tiamat', preg_split( '/\s+/', (string) $this->get( 'class' ) ) ?: [], true );
	}

	/**
	 * Walks the attributes in order, so text inside another attribute's value never matches.
	 *
	 * @param string $name Attribute name.
	 * @return array{start: int, length: int, value: string}|null
	 */
	private function find( string $name ): ?array {
		$offset = 1 + strlen( $this->name() );
		$regex  = '~[\s/]*+([^\s=>"\'/]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s>"\']++)))?~A';

		while ( 1 === preg_match( $regex, $this->html, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset ) ) {
			if ( 0 === strcasecmp( (string) $m[1][0], $name ) ) {
				return [
					'start'  => $m[1][1],
					'length' => $m[0][1] + strlen( (string) $m[0][0] ) - $m[1][1],
					'value'  => (string) ( $m[2][0] ?? $m[3][0] ?? $m[4][0] ?? '' ),
				];
			}
			$offset = $m[0][1] + strlen( (string) $m[0][0] );
		}

		return null;
	}
}
