<?php
/**
 * Other plugins that rewrite image URLs.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Integration;

defined( 'ABSPATH' ) || exit;

final class Conflicts {

	private const PLUGINS = [
		'optimole-wp/optimole-wp.php'                   => 'Optimole',
		'shortpixel-adaptive-images/short-pixel-ai.php' => 'ShortPixel Adaptive Images',
		'cloudinary-image-management-and-manipulation-in-the-cloud-cdn/cloudinary.php' => 'Cloudinary',
		'sirv/sirv.php'                                 => 'Sirv',
		'imgix/imgix.php'                               => 'imgix',
	];

	/**
	 * @return array<int, string> Names of the active ones.
	 */
	public static function active(): array {
		$found = [];

		foreach ( self::PLUGINS as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$found[] = $name;
			}
		}

		if ( class_exists( '\Jetpack' ) && method_exists( '\Jetpack', 'is_module_active' ) && \Jetpack::is_module_active( 'photon' ) ) {
			$found[] = 'Jetpack Site Accelerator';
		}

		return $found;
	}
}
