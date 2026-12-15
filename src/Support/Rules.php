<?php
/**
 * Path rules: one "/path/* = mode" per line.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Support;

defined( 'ABSPATH' ) || exit;

final class Rules {

	/**
	 * A line without a mode means off.
	 *
	 * @param string $text Raw text.
	 * @return array<int, array{path: string, mode: string}>
	 */
	public static function parse( string $text ): array {
		$rules = [];

		foreach ( preg_split( '/\R/', $text ) ?: [] as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$mode  = Options::MODE_OFF;
			$at    = strrpos( $line, '=' );
			$given = false === $at ? '' : strtolower( trim( substr( $line, $at + 1 ) ) );
			if ( in_array( $given, Options::MODES, true ) ) {
				$mode = $given;
				$line = trim( substr( $line, 0, (int) $at ) );
			}

			$rules[] = [
				'path' => '/' . ltrim( $line, '/' ),
				'mode' => $mode,
			];
		}

		return $rules;
	}

	/**
	 * Mode of the first rule that matches, or null.
	 *
	 * @param string $text Raw rules.
	 * @param string $path Request path below the home URL, decoded.
	 */
	public static function mode_for( string $text, string $path ): ?string {
		$path = '/' . trim( $path, '/' );

		foreach ( self::parse( $text ) as $rule ) {
			$pattern = $rule['path'];

			// "/shop/*" also covers "/shop/" itself.
			if ( str_ends_with( $pattern, '/*' ) && '/' . trim( substr( $pattern, 0, -2 ), '/' ) === $path ) {
				return $rule['mode'];
			}

			$regex = str_replace( '\*', '.*', preg_quote( '/' . trim( $pattern, '/' ), '~' ) );
			if ( 1 === preg_match( '~^' . $regex . '$~iu', $path ) ) {
				return $rule['mode'];
			}
		}

		return null;
	}
}
