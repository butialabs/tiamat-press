<?php
/**
 * Names shared by the admin screens.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Admin;

use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

final class Labels {

	/**
	 * @return array<string, string>
	 */
	public static function modes(): array {
		return [
			Options::MODE_FULL    => __( 'Whole page', 'tiamat' ),
			Options::MODE_FILTERS => __( 'WordPress images only', 'tiamat' ),
			Options::MODE_OFF     => __( 'Off', 'tiamat' ),
		];
	}

	/**
	 * @param string $mode Mode.
	 */
	public static function mode( string $mode ): string {
		return self::modes()[ $mode ] ?? $mode;
	}

	/**
	 * Select with the three modes and an inherited option.
	 *
	 * @param string $name      Field name.
	 * @param string $id        Field id.
	 * @param string $current   Current value; empty means inherited.
	 * @param string $inherited Label of the inherited option.
	 */
	public static function mode_select( string $name, string $id, string $current, string $inherited ): void {
		printf( '<select name="%s" id="%s">', esc_attr( $name ), esc_attr( $id ) );
		foreach ( [ '' => $inherited ] + self::modes() as $mode => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $mode ), selected( $current, $mode, false ), esc_html( $label ) );
		}
		echo '</select>';
	}
}
