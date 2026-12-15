<?php
/**
 * Settings page registration, sanitizing and the buttons outside the settings form.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Admin;

use Tiamat\Connection;
use Tiamat\Integration\Builders;
use Tiamat\Plugin;
use Tiamat\Support\Options;
use Tiamat\Support\Rules;
use Tiamat\Url\Signer;
use const Tiamat\PLUGIN_BASENAME;

defined( 'ABSPATH' ) || exit;

final class Menu {

	public const SLUG              = 'tiamat';
	public const GROUP             = 'tiamat';
	public const ACTION_CONNECT    = 'tiamat_connect';
	public const ACTION_TEST       = 'tiamat_test';
	public const ACTION_DISCONNECT = 'tiamat_disconnect';
	public const ACTION_RENEW      = 'tiamat_renew';

	/**
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_page' ] );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_filter( 'plugin_action_links_' . PLUGIN_BASENAME, [ $this, 'action_links' ] );

		add_action( 'admin_post_' . self::ACTION_CONNECT, [ $this, 'connect' ] );
		add_action( 'admin_post_' . self::ACTION_TEST, [ $this, 'test' ] );
		add_action( 'admin_post_' . self::ACTION_DISCONNECT, [ $this, 'disconnect' ] );
		add_action( 'admin_post_' . self::ACTION_RENEW, [ $this, 'renew' ] );
	}

	/**
	 * @param string $tab Tab id.
	 */
	public static function url( string $tab = 'connection' ): string {
		return add_query_arg(
			[
				'page' => self::SLUG,
				'tab'  => $tab,
			],
			admin_url( 'options-general.php' )
		);
	}

	public function add_page(): void {
		add_options_page( __( 'Tiamat', 'tiamat' ), __( 'Tiamat', 'tiamat' ), 'manage_options', self::SLUG, [ new SettingsPage( $this->plugin ), 'render' ] );
	}

	public function register_settings(): void {
		register_setting(
			self::GROUP,
			Options::OPTION_SETTINGS,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize' ],
			]
		);
	}

	/**
	 * @param mixed $links Links.
	 */
	public function action_links( mixed $links ): mixed {
		if ( is_array( $links ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'tiamat' ) ) );
		}

		return $links;
	}

	/**
	 * Each tab posts only its own fields; everything else stays as it was.
	 *
	 * @param mixed $input Submitted values, or the whole tree when the plugin saves it.
	 * @return array<string, mixed>
	 */
	public function sanitize( mixed $input ): array {
		$input    = is_array( $input ) ? $input : [];
		$settings = Options::all();
		$tab      = $input['tab'] ?? '';

		if ( '' === $tab ) {
			return $input ? $input : $settings;
		}

		if ( 'images' === $tab ) {
			$image      = (array) ( $input['image'] ?? [] );
			$extensions = array_values( array_intersect( Options::EXTENSIONS, array_map( 'sanitize_key', (array) ( $image['extensions'] ?? [] ) ) ) );
			$max_width  = absint( $image['max_width'] ?? 0 );

			$settings['image'] = [
				'format'      => self::one_of( $image['format'] ?? '', Options::FORMATS ),
				'quality'     => min( 100, absint( $image['quality'] ?? 0 ) ),
				'gravity'     => self::one_of( $image['gravity'] ?? '', Options::GRAVITIES ),
				'max_width'   => 0 === $max_width ? 0 : min( Options::MAX_DIMENSION, max( 320, $max_width ) ),
				'extensions'  => $extensions ? $extensions : Options::DEFAULT_EXTENSIONS,
				'srcset'      => ! empty( $image['srcset'] ),
				'limit_sizes' => ! empty( $image['limit_sizes'] ),
			];
		}

		if ( 'coverage' === $tab ) {
			$mode             = self::one_of( $input['mode'] ?? '', Options::MODES );
			$settings['mode'] = '' === $mode ? Options::MODE_FULL : $mode;

			foreach ( array_keys( $settings['scope'] ) as $key ) {
				$settings['scope'][ $key ] = ! empty( $input['scope'][ $key ] );
			}

			$settings['builders'] = [];
			foreach ( array_keys( Builders::names() ) as $builder ) {
				$mode = self::one_of( $input['builders'][ $builder ] ?? '', Options::MODES );
				if ( '' !== $mode ) {
					$settings['builders'][ $builder ] = $mode;
				}
			}

			$rules             = Rules::parse( sanitize_textarea_field( is_string( $input['rules'] ?? null ) ? $input['rules'] : '' ) );
			$settings['rules'] = implode( "\n", array_map( static fn ( array $rule ): string => $rule['path'] . ' = ' . $rule['mode'], $rules ) );

			$settings['admin_bar']                = ! empty( $input['admin_bar'] );
			$settings['delete_data_on_uninstall'] = ! empty( $input['delete_data_on_uninstall'] );
		}

		return $settings;
	}

	/**
	 * Saves the connection and tests it. Empty secret fields keep what is stored.
	 */
	public function connect(): void {
		$this->authorize( self::ACTION_CONNECT );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in authorize().
		$url    = isset( $_POST['url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['url'] ) ) ), [ 'http', 'https' ] ) : '';
		$source = isset( $_POST['source'] ) ? self::one_of( sanitize_key( wp_unslash( $_POST['source'] ) ), Options::SOURCES ) : '';
		$prefix = isset( $_POST['prefix'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['prefix'] ) ), "/ \t" ) : '';

		$secrets = [];
		foreach ( Options::SECRET_KEYS as $key ) {
			$value = isset( $_POST[ $key ] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) ) : '';
			if ( '' === $value ) {
				continue;
			}
			if ( ! Signer::is_hex( $value ) || ( 'enc_key' === $key && 64 !== strlen( $value ) ) ) {
				$this->back( 'connection', 'error', __( 'Keys must be hexadecimal, exactly as "tiamat genkey" prints them. Nothing was saved.', 'tiamat' ) );
			}
			$secrets[ $key ] = $value;
		}

		$settings               = Options::all();
		$settings['connection'] = [
			'url'      => Options::is_external( 'url' ) ? (string) $settings['connection']['url'] : untrailingslashit( $url ),
			'source'   => '' === $source ? 'uploads' : $source,
			'prefix'   => str_contains( $prefix, '..' ) ? '' : $prefix,
			'unsigned' => ! empty( $_POST['unsigned'] ),
			'encrypt'  => ! empty( $_POST['encrypt'] ),
		];
		// phpcs:enable

		Options::save( $settings );
		Options::save_secrets( $secrets );

		if ( $settings['connection']['encrypt'] && '' === Options::secret( 'enc_key' ) ) {
			$this->back( 'connection', 'error', __( 'To encrypt paths, fill in the encryption key too.', 'tiamat' ) );
		}

		$this->test_and_return();
	}

	public function test(): void {
		$this->authorize( self::ACTION_TEST );
		$this->test_and_return();
	}

	public function disconnect(): void {
		$this->authorize( self::ACTION_DISCONNECT );

		delete_option( Options::OPTION_SECRETS );
		delete_option( Options::OPTION_STATE );
		$this->plugin->flush();

		$this->back( 'connection', 'success', __( 'Disconnected. The site is showing its original images.', 'tiamat' ) );
	}

	public function renew(): void {
		$this->authorize( self::ACTION_RENEW );
		$this->plugin->versions()->bump_all();
		$this->back( 'images', 'success', __( 'Every image has a new URL. Clear your page cache so visitors get them.', 'tiamat' ) );
	}

	private function test_and_return(): never {
		$this->plugin->flush();
		$result = ( new Connection( $this->plugin ) )->test();
		$this->back( 'connection', $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	/**
	 * @param string $action Nonce action.
	 */
	private function authorize( string $action ): void {
		check_admin_referer( $action );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Tiamat.', 'tiamat' ), '', [ 'response' => 403 ] );
		}
	}

	/**
	 * @param string $tab     Tab id.
	 * @param string $type    Notice type.
	 * @param string $message Message.
	 */
	private function back( string $tab, string $type, string $message ): never {
		Notices::flash( $type, $message );
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/**
	 * @param mixed              $value   Submitted value.
	 * @param array<int, string> $allowed Allowed values.
	 */
	private static function one_of( mixed $value, array $allowed ): string {
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : '';
	}
}
