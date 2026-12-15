<?php
/**
 * Cache busters, kept only for files that changed under the same name.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Image;

defined( 'ABSPATH' ) || exit;

final class Versions {

	public const OPTION = 'tiamat_versions';

	/** Past this many files, one global version replaces the list. */
	public const MAX_FILES = 1000;

	/** @var array{all: string, files: array<string, string>}|null */
	private ?array $data = null;

	/**
	 * @param string $path Path relative to the Tiamat source.
	 */
	public function get( string $path ): string {
		$data = $this->data();

		return $data['all'] . ( $data['files'][ self::key( $path ) ] ?? '' );
	}

	/**
	 * @param string $path Path whose file changed.
	 */
	public function bump( string $path ): void {
		$data = $this->data();

		if ( count( $data['files'] ) >= self::MAX_FILES ) {
			$this->bump_all();
			return;
		}

		$data['files'][ self::key( $path ) ] = self::token();
		$this->save( $data );
	}

	public function bump_all(): void {
		$this->save(
			[
				'all'   => self::token(),
				'files' => [],
			]
		);
	}

	public function count(): int {
		return count( $this->data()['files'] );
	}

	/**
	 * Changes when any version does.
	 */
	public function fingerprint(): string {
		return md5( (string) wp_json_encode( $this->data() ) );
	}

	/**
	 * @return array{all: string, files: array<string, string>}
	 */
	private function data(): array {
		if ( null === $this->data ) {
			$stored     = get_option( self::OPTION, [] );
			$stored     = is_array( $stored ) ? $stored : [];
			$this->data = [
				'all'   => (string) ( $stored['all'] ?? '' ),
				'files' => (array) ( $stored['files'] ?? [] ),
			];
		}

		return $this->data;
	}

	/**
	 * @param array{all: string, files: array<string, string>} $data Versions.
	 */
	private function save( array $data ): void {
		$this->data = $data;
		update_option( self::OPTION, $data, false );
	}

	/**
	 * @param string $path Path.
	 */
	private static function key( string $path ): string {
		return substr( md5( $path ), 0, 10 );
	}

	/**
	 * Milliseconds, so two changes in the same second still differ.
	 */
	private static function token(): string {
		return base_convert( (string) (int) ( microtime( true ) * 1000 ), 10, 36 );
	}
}
