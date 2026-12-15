<?php
/**
 * Plugin Name:       Tiamat
 * Plugin URI:        https://github.com/butialabs/tiamat
 * Description:       Serves every image on the site through a Tiamat server: thumbnails, post content, srcset and the URLs page builders print.
 * Version:           1.0.1
 * Requires at least: 6.2
 * Requires PHP:      8.1
 * Requires CP:       2.0
 * Author:            Butiá Labs
 * Author URI:        https://butialabs.com
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       tiamat
 * Domain Path:       /languages
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.1';
const MIN_PHP = '8.1';
const MIN_WP  = '6.2';
const MIN_CP  = '2.0';

define( 'Tiamat\PLUGIN_FILE', __FILE__ );
define( 'Tiamat\PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

if ( function_exists( 'classicpress_version' ) ) {
	$tiamat_platform = 'ClassicPress';
	$tiamat_version  = (string) classicpress_version();
	$tiamat_min      = MIN_CP;
} else {
	$tiamat_platform = 'WordPress';
	$tiamat_version  = (string) ( $GLOBALS['wp_version'] ?? get_bloginfo( 'version' ) );
	$tiamat_min      = MIN_WP;
}

if ( version_compare( PHP_VERSION, MIN_PHP, '<' ) || version_compare( $tiamat_version, $tiamat_min, '<' ) ) {
	add_action(
		'admin_notices',
		static function () use ( $tiamat_platform, $tiamat_version ): void {
			if ( 'plugins.php' !== ( $GLOBALS['pagenow'] ?? '' ) || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: required PHP version, 2: required ClassicPress version, 3: required WordPress version, 4: running PHP version, 5: platform name (ClassicPress or WordPress), 6: running platform version */
						__( 'Tiamat requires PHP %1$s and ClassicPress %2$s or WordPress %3$s or newer. This site runs PHP %4$s and %5$s %6$s, so the plugin is idle.', 'tiamat' ),
						MIN_PHP,
						MIN_CP,
						MIN_WP,
						PHP_VERSION,
						$tiamat_platform,
						$tiamat_version
					)
				)
			);
		}
	);
	return;
}

unset( $tiamat_platform, $tiamat_version, $tiamat_min );

if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( string $class_name ): void {
			$prefix = __NAMESPACE__ . '\\';
			if ( ! str_starts_with( $class_name, $prefix ) ) {
				return;
			}
			$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}
	);
}

require_once __DIR__ . '/api.php';

Plugin::boot();
