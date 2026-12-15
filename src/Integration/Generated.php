<?php
/**
 * Page builders store what they render: CSS files, cached markup. While they do it the
 * filters must hand out original URLs, or the stored copy would outlive every setting.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Integration;

use Tiamat\Plugin;
use Tiamat\Rewrite\Filters;
use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

final class Generated {

	/** Builders write their CSS files during these. */
	private const CSS_ACTIONS = [ 'wp_enqueue_scripts', 'elementor/frontend/after_enqueue_post_styles' ];

	private bool $has_elements = false;

	/**
	 * @param Plugin  $plugin  Services.
	 * @param Filters $filters Converts the markup once it is out of reach of the caches.
	 */
	public function __construct( private Plugin $plugin, private Filters $filters ) {}

	public function register(): void {
		$context = $this->plugin->context();

		foreach ( self::CSS_ACTIONS as $action ) {
			add_action( $action, [ $context, 'pause' ], PHP_INT_MIN, 0 );
			add_action( $action, [ $context, 'resume' ], PHP_INT_MAX, 0 );
		}

		add_action( 'elementor/element/before_parse_css', [ $context, 'pause' ], PHP_INT_MIN, 0 );
		add_action( 'elementor/element/parse_css', [ $context, 'resume' ], PHP_INT_MAX, 0 );

		add_filter( 'elementor/frontend/builder_content_data', [ $this, 'elementor_data' ], PHP_INT_MAX );
		add_action( 'elementor/frontend/before_get_builder_content', [ $this, 'elementor_start' ], PHP_INT_MIN, 0 );
		add_filter( 'elementor/frontend/the_content', [ $this, 'elementor_end' ], PHP_INT_MAX );
		add_filter( 'sanitize_post_meta__elementor_element_cache', [ $this, 'elementor_cache' ] );
	}

	/**
	 * Elementor leaves without its closing hook when a document is empty.
	 *
	 * @param mixed $data Elements.
	 */
	public function elementor_data( mixed $data ): mixed {
		$this->has_elements = ! empty( $data );

		return $data;
	}

	public function elementor_start(): void {
		if ( $this->has_elements ) {
			$this->plugin->context()->pause();
		}
	}

	/**
	 * @param mixed $html Rendered document.
	 */
	public function elementor_end( mixed $html ): mixed {
		$this->plugin->context()->resume();

		return is_string( $html ) ? $this->filters->images( $html ) : $html;
	}

	/**
	 * Documents rendered by a path without the hooks above.
	 *
	 * @param mixed $cache Cached markup, as JSON.
	 */
	public function elementor_cache( mixed $cache ): mixed {
		return is_string( $cache ) && Options::configured() ? $this->plugin->reverter()->text( $cache ) : $cache;
	}
}
