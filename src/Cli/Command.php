<?php
/**
 * WP-CLI commands.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Cli;

use Tiamat\Connection;
use Tiamat\Plugin;
use Tiamat\Rewrite\Context;
use Tiamat\Support\Options;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the Tiamat connection and its URLs.
 */
final class Command {

	/**
	 * Shows the connection and what is converted.
	 *
	 * @param array<int, string> $args Arguments.
	 */
	public function status( array $args ): void {
		unset( $args );
		WP_CLI::log( 'URL:        ' . ( Options::base_url() ?: '-' ) );
		WP_CLI::log( 'Connection: ' . ( Plugin::instance()->ready() ? 'tested' : ( Options::configured() ? 'not tested' : 'not configured' ) ) );
		WP_CLI::log( 'Mode:       ' . Options::get( 'mode' ) );
		WP_CLI::log( 'Source:     ' . Options::get( 'connection.source' ) . ' ' . Options::get( 'connection.prefix' ) );
		WP_CLI::log( 'Changed:    ' . Plugin::instance()->versions()->count() );
	}

	/**
	 * Tests the connection. Pages are converted only after a success, so run it after changing keys.
	 *
	 * @param array<int, string> $args Arguments.
	 */
	public function test( array $args ): void {
		unset( $args );
		$result = ( new Connection( Plugin::instance() ) )->test();

		if ( ! $result['ok'] ) {
			WP_CLI::error( $result['message'] );
		}
		WP_CLI::success( $result['message'] );
	}

	/**
	 * Prints the Tiamat URL of an attachment or of an image URL.
	 *
	 * ## OPTIONS
	 *
	 * <image>
	 * : Attachment id or image URL.
	 *
	 * [--size=<size>]
	 * : Registered size or WIDTHxHEIGHT. Only for attachment ids.
	 * ---
	 * default: full
	 * ---
	 *
	 * @param array<int, string>    $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 */
	public function url( array $args, array $assoc ): void {
		$plugin = Plugin::instance();

		if ( ! Options::configured() ) {
			WP_CLI::error( 'Tiamat is not configured.' );
		}

		if ( ctype_digit( $args[0] ) ) {
			$size = $assoc['size'] ?? 'full';
			$size = 1 === preg_match( '/^(\d+)x(\d+)$/', $size, $m ) ? [ (int) $m[1], (int) $m[2] ] : $size;
			$url  = $plugin->sizes()->resolve( (int) $args[0], $size )?->url();
		} else {
			$plugin->resolver()->prime( [ $args[0] ] );
			$url = $plugin->resolver()->url( $args[0] );
		}

		if ( null === $url ) {
			WP_CLI::error( 'Tiamat cannot reach this image with the current settings.' );
		}
		WP_CLI::log( $url );
	}

	/**
	 * Gives new URLs to images that changed, so caches ask for them again.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment ids.
	 *
	 * [--all]
	 * : Every image.
	 *
	 * @param array<int, string>    $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 */
	public function bump( array $args, array $assoc ): void {
		if ( isset( $assoc['all'] ) ) {
			Plugin::instance()->versions()->bump_all();
			WP_CLI::success( 'Every image has a new URL.' );
			return;
		}

		if ( ! $args ) {
			WP_CLI::error( 'Give attachment ids or --all.' );
		}

		foreach ( $args as $id ) {
			$path = Plugin::instance()->sizes()->path( (int) $id );
			if ( null === $path ) {
				WP_CLI::warning( "{$id}: not an image Tiamat can reach." );
				continue;
			}
			Plugin::instance()->versions()->bump( $path );
			WP_CLI::log( "{$id}: {$path}" );
		}
	}

	/**
	 * Sets how much of a page is converted.
	 *
	 * ## OPTIONS
	 *
	 * <post>
	 * : Post id.
	 *
	 * <mode>
	 * : How much to convert.
	 * ---
	 * options:
	 *   - default
	 *   - full
	 *   - filters
	 *   - "off"
	 * ---
	 *
	 * @param array<int, string> $args Arguments.
	 */
	public function mode( array $args ): void {
		if ( ! get_post( (int) $args[0] ) ) {
			WP_CLI::error( 'Post not found.' );
		}

		Context::set_own( (int) $args[0], 'default' === $args[1] ? '' : $args[1] );
		WP_CLI::success( "Post {$args[0]}: " . Context::for_post( (int) $args[0] ) );
	}
}
