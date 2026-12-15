<?php
/**
 * Settings access: options, environment variables and constants.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Support;

defined( 'ABSPATH' ) || exit;

final class Options {

	public const OPTION_SETTINGS = 'tiamat_settings';
	public const OPTION_SECRETS  = 'tiamat_secrets';
	public const OPTION_STATE    = 'tiamat_state';

	public const SECRET_KEYS = [ 'key', 'salt', 'enc_key' ];

	public const MODE_FULL    = 'full';
	public const MODE_FILTERS = 'filters';
	public const MODE_OFF     = 'off';
	public const MODES        = [ self::MODE_FULL, self::MODE_FILTERS, self::MODE_OFF ];

	public const FORMATS   = [ 'avif', 'webp', 'jpeg', 'png', 'jxl' ];
	public const GRAVITIES = [ 'ce', 'sm', 'face' ];
	public const SOURCES   = [ 'uploads', 'site', 'custom' ];

	public const EXTENSIONS         = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'heif', 'jxl', 'tif', 'tiff', 'bmp', 'ico', 'svg' ];
	public const DEFAULT_EXTENSIONS = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'heif', 'jxl', 'tif', 'tiff', 'bmp' ];

	/** Default max_result_dim of a Tiamat server. */
	public const MAX_DIMENSION = 4096;

	/** @var array<string, mixed>|null */
	private static ?array $settings_cache = null;

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'mode'                     => self::MODE_FULL,
			'connection'               => [
				'url'      => '',
				'source'   => 'uploads',
				'prefix'   => '',
				'unsigned' => false,
				'encrypt'  => false,
			],
			'image'                    => [
				'format'      => '',
				'quality'     => 0,
				'gravity'     => '',
				'max_width'   => 2560,
				'extensions'  => self::DEFAULT_EXTENSIONS,
				'srcset'      => true,
				'limit_sizes' => false,
			],
			'scope'                    => [
				'links'     => true,
				'scripts'   => false,
				'css_files' => false,
				'feeds'     => true,
				'rest'      => false,
			],
			'builders'                 => [],
			'rules'                    => '',
			'admin_bar'                => true,
			'delete_data_on_uninstall' => false,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		if ( null === self::$settings_cache ) {
			$stored = get_option( self::OPTION_SETTINGS, [] );

			self::$settings_cache = self::merge( self::defaults(), is_array( $stored ) ? $stored : [] );
		}

		return self::$settings_cache;
	}

	/**
	 * @param string $path          Dot path.
	 * @param mixed  $default_value Returned when the path is absent.
	 */
	public static function get( string $path, mixed $default_value = null ): mixed {
		$node = self::all();

		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $node ) || ! array_key_exists( $segment, $node ) ) {
				return $default_value;
			}
			$node = $node[ $segment ];
		}

		return $node;
	}

	/**
	 * @param string $path Dot path.
	 */
	public static function flag( string $path ): bool {
		return filter_var( self::get( $path, false ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * @param array<string, mixed> $settings Full settings tree.
	 */
	public static function save( array $settings ): void {
		update_option( self::OPTION_SETTINGS, $settings, true );
		self::flush();
	}

	/**
	 * Base URL of the Tiamat site, without a trailing slash.
	 */
	public static function base_url(): string {
		return rtrim( self::external( 'url' ) ?? (string) self::get( 'connection.url', '' ), '/' );
	}

	/**
	 * @param string $key One of SECRET_KEYS.
	 */
	public static function secret( string $key ): string {
		$external = self::external( $key );
		if ( null !== $external ) {
			return $external;
		}

		$stored = get_option( self::OPTION_SECRETS, [] );

		return is_array( $stored ) && isset( $stored[ $key ] ) ? (string) $stored[ $key ] : '';
	}

	/**
	 * Autoloaded: signing needs them on every page.
	 *
	 * @param array<string, string> $secrets Key to value; an empty value deletes it.
	 */
	public static function save_secrets( array $secrets ): void {
		$stored = get_option( self::OPTION_SECRETS, [] );
		$stored = is_array( $stored ) ? $stored : [];

		foreach ( $secrets as $key => $value ) {
			if ( ! in_array( $key, self::SECRET_KEYS, true ) || self::is_external( $key ) ) {
				continue;
			}
			if ( '' === $value ) {
				unset( $stored[ $key ] );
			} else {
				$stored[ $key ] = $value;
			}
		}

		update_option( self::OPTION_SECRETS, $stored, true );
	}

	/**
	 * Value from the environment or wp-config.php, e.g. TIAMAT_ENC_KEY.
	 *
	 * @param string $key Key name.
	 */
	public static function external( string $key ): ?string {
		$name = self::constant_name( $key );
		$env  = getenv( $name );

		if ( is_string( $env ) && '' !== $env ) {
			return trim( $env );
		}

		if ( defined( $name ) && '' !== (string) constant( $name ) ) {
			return trim( (string) constant( $name ) );
		}

		return null;
	}

	/**
	 * @param string $key Key name.
	 */
	public static function is_external( string $key ): bool {
		return null !== self::external( $key );
	}

	/**
	 * @param string $key Key name.
	 */
	public static function constant_name( string $key ): string {
		return 'TIAMAT_' . strtoupper( $key );
	}

	public static function disabled_by_constant(): bool {
		return filter_var( self::external( 'disable' ) ?? false, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Changes whenever anything that can break the URLs changes.
	 */
	public static function connection_hash(): string {
		return hash(
			'sha256',
			implode(
				"\n",
				[
					self::base_url(),
					self::secret( 'key' ),
					self::secret( 'salt' ),
					self::secret( 'enc_key' ),
					(string) self::get( 'connection.source' ),
					(string) self::get( 'connection.prefix' ),
					self::flag( 'connection.unsigned' ) ? '1' : '0',
					self::flag( 'connection.encrypt' ) ? '1' : '0',
				]
			)
		);
	}

	public static function configured(): bool {
		return '' !== self::base_url()
			&& ( self::flag( 'connection.unsigned' ) || ( '' !== self::secret( 'key' ) && '' !== self::secret( 'salt' ) ) );
	}

	/**
	 * Whether the current connection passed its test.
	 */
	public static function verified(): bool {
		$state = get_option( self::OPTION_STATE, [] );

		return is_array( $state ) && hash_equals( self::connection_hash(), (string) ( $state['verified'] ?? '' ) );
	}

	/**
	 * @param bool $verified Test outcome for the current connection.
	 */
	public static function set_verified( bool $verified ): void {
		update_option( self::OPTION_STATE, [ 'verified' => $verified ? self::connection_hash() : '' ], true );
	}

	public static function flush(): void {
		self::$settings_cache = null;
	}

	/**
	 * Trees merge, lists replace. An unknown key keeps its stored value.
	 *
	 * @param array<string, mixed> $defaults Defaults.
	 * @param array<string, mixed> $stored   Stored values.
	 * @return array<string, mixed>
	 */
	private static function merge( array $defaults, array $stored ): array {
		foreach ( $stored as $key => $value ) {
			$is_tree          = is_array( $value ) && is_array( $defaults[ $key ] ?? null ) && is_string( array_key_first( $defaults[ $key ] ) );
			$defaults[ $key ] = $is_tree ? self::merge( $defaults[ $key ], $value ) : $value;
		}

		return $defaults;
	}
}
