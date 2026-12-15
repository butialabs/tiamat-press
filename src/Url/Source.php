<?php
/**
 * One file Tiamat can read.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Url;

defined( 'ABSPATH' ) || exit;

final class Source {

	/**
	 * @param string $path   Path relative to the Tiamat source.
	 * @param string $file   Where the file should be on this server.
	 * @param string $upload Path relative to the uploads folder; empty when outside it.
	 */
	public function __construct(
		public readonly string $path,
		public readonly string $file,
		public readonly string $upload
	) {}

	/**
	 * The same folder with another file name.
	 *
	 * @param string $name File name.
	 */
	public function sibling( string $name ): self {
		$swap = static function ( string $path ) use ( $name ): string {
			$at = strrpos( $path, '/' );

			return false === $at ? $name : substr( $path, 0, $at + 1 ) . $name;
		};

		return new self( $swap( $this->path ), $swap( $this->file ), '' === $this->upload ? '' : $swap( $this->upload ) );
	}

	public function name(): string {
		$at = strrpos( $this->path, '/' );

		return false === $at ? $this->path : substr( $this->path, $at + 1 );
	}
}
