<?php
/**
 * WooCommerce makes missing sizes on its own, during page views. Tiamat already has them.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Integration;

use Tiamat\Plugin;
use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

final class WooCommerce {

	/**
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_filter( 'woocommerce_resize_images', [ $this, 'resize' ] );
		add_filter( 'woocommerce_background_image_regeneration', [ $this, 'resize' ] );
	}

	/**
	 * @param mixed $resize Whether WooCommerce may create sizes.
	 */
	public function resize( mixed $resize ): mixed {
		return Options::flag( 'image.limit_sizes' ) && $this->plugin->ready() ? false : $resize;
	}
}
