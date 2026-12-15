<?php
/**
 * Page builders: which one made a page, and whether its editor is open.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Integration;

defined( 'ABSPATH' ) || exit;

final class Builders {

	/** Query arguments that open a visual editor or its preview on the front end. */
	private const EDITOR_ARGS = [
		'elementor-preview',
		'et_fb',
		'et_pb_preview',
		'fl_builder',
		'fl_builder_ui_iframe',
		'vc_editable',
		'vc_action',
		'bricks',
		'ct_builder',
		'oxygen_iframe',
		'breakdance',
		'brizy-edit',
		'brizy-edit-iframe',
	];

	/**
	 * @return array<string, string> Id to name. Product names, not translated.
	 */
	public static function names(): array {
		return [
			'elementor' => 'Elementor',
			'divi'      => 'Divi',
			'beaver'    => 'Beaver Builder',
			'wpbakery'  => 'WPBakery Page Builder',
			'bricks'    => 'Bricks',
			'oxygen'    => 'Oxygen',
		];
	}

	/**
	 * Builder that made a post, or an empty string.
	 *
	 * @param int $post_id Post id.
	 */
	public static function detect( int $post_id ): string {
		$meta = static function ( string $key ) use ( $post_id ): string {
			$value = get_post_meta( $post_id, $key, true );

			return is_scalar( $value ) ? (string) $value : 'set';
		};

		$builder = match ( true ) {
			'builder' === $meta( '_elementor_edit_mode' ) => 'elementor',
			'on' === $meta( '_et_pb_use_builder' )        => 'divi',
			'1' === $meta( '_fl_builder_enabled' )        => 'beaver',
			'bricks' === $meta( '_bricks_editor_mode' )   => 'bricks',
			'' !== $meta( 'ct_builder_shortcodes' ), '' !== $meta( 'ct_builder_json' ), '' !== $meta( '_ct_builder_json' ) => 'oxygen',
			'true' === $meta( '_wpb_vc_js_status' ), str_contains( (string) get_post_field( 'post_content', $post_id, 'raw' ), '[vc_row' ) => 'wpbakery',
			default                                       => '',
		};

		/**
		 * Filters the page builder found on a post.
		 *
		 * @param string $builder Builder id, or empty.
		 * @param int    $post_id Post id.
		 */
		return (string) apply_filters( 'tiamat_page_builder', $builder, $post_id );
	}

	public static function is_editing(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether images are converted.
		$editing = [] !== array_intersect_key( array_flip( self::EDITOR_ARGS ), $_GET );

		/**
		 * Filters whether a visual editor is open, so images stay original.
		 *
		 * @param bool $editing Whether one is.
		 */
		return (bool) apply_filters( 'tiamat_is_editing', $editing );
	}
}
