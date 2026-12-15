<?php
/**
 * Bootstrap and services.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat;

use Tiamat\Image\Resolver;
use Tiamat\Image\Sizes;
use Tiamat\Image\Versions;
use Tiamat\Rewrite\Context;
use Tiamat\Rewrite\Filters;
use Tiamat\Rewrite\Html;
use Tiamat\Rewrite\Stylesheets;
use Tiamat\Rewrite\Urls;
use Tiamat\Support\Options;
use Tiamat\Url\Builder;
use Tiamat\Url\Reverter;
use Tiamat\Url\Signer;
use Tiamat\Url\SourceMap;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	/** @var array<string, object> */
	private array $services = [];

	private ?bool $ready = null;

	private Context $context;

	private function __construct() {
		$this->context = new Context();
	}

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	public static function boot(): void {
		$plugin = self::instance();

		$plugin->context->register();
		$filters = new Filters( $plugin );
		$filters->register();
		( new Integration\Generated( $plugin, $filters ) )->register();
		( new Image\Library( $plugin ) )->register();
		( new Integration\WooCommerce( $plugin ) )->register();
		( new Admin\AdminBar( $plugin ) )->register();

		add_action( 'init', [ self::class, 'load_translations' ], 1 );
		add_action( 'switch_blog', [ $plugin, 'flush' ] );
		foreach ( [ Options::OPTION_SETTINGS, Options::OPTION_SECRETS, Options::OPTION_STATE, Versions::OPTION ] as $option ) {
			add_action( 'update_option_' . $option, [ $plugin, 'flush' ] );
			add_action( 'add_option_' . $option, [ $plugin, 'flush' ] );
		}

		if ( is_admin() ) {
			( new Admin\Menu( $plugin ) )->register();
			( new Admin\MetaBox() )->register();
			( new Admin\Notices() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'tiamat', Cli\Command::class );
		}
	}

	/**
	 * ClassicPress and WordPress before 6.7 do not find the bundled files on their own.
	 */
	public static function load_translations(): void {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- needed outside wordpress.org.
		load_plugin_textdomain( 'tiamat', false, dirname( PLUGIN_BASENAME ) . '/languages' );
	}

	/**
	 * Whether the connection is configured and passed its test. Until then nothing is converted.
	 */
	public function ready(): bool {
		return $this->ready ??= Options::configured() && Options::verified();
	}

	/**
	 * Forgets everything built from the settings of one site.
	 */
	public function flush(): void {
		Options::flush();
		$this->services = [];
		$this->ready    = null;
	}

	public function context(): Context {
		return $this->context;
	}

	public function signer(): Signer {
		return $this->service(
			Signer::class,
			static function (): Signer {
				$unsigned = Options::flag( 'connection.unsigned' );

				return Signer::from_hex(
					$unsigned ? '' : Options::secret( 'key' ),
					$unsigned ? '' : Options::secret( 'salt' ),
					Options::flag( 'connection.encrypt' ) ? Options::secret( 'enc_key' ) : ''
				);
			}
		);
	}

	public function versions(): Versions {
		return $this->service( Versions::class, static fn (): Versions => new Versions() );
	}

	public function map(): SourceMap {
		return $this->service( SourceMap::class, static fn (): SourceMap => SourceMap::from_site() );
	}

	public function builder(): Builder {
		return $this->service(
			Builder::class,
			fn (): Builder => new Builder(
				Options::base_url(),
				$this->signer(),
				$this->versions(),
				(string) Options::get( 'image.format', '' ),
				(int) Options::get( 'image.quality', 0 )
			)
		);
	}

	public function reverter(): Reverter {
		return $this->service( Reverter::class, fn (): Reverter => new Reverter( Options::base_url(), $this->signer(), $this->map() ) );
	}

	public function sizes(): Sizes {
		return $this->service(
			Sizes::class,
			fn (): Sizes => new Sizes(
				$this->map(),
				$this->builder(),
				(string) Options::get( 'image.gravity', '' ),
				(int) Options::get( 'image.max_width', 0 )
			)
		);
	}

	public function resolver(): Resolver {
		return $this->service( Resolver::class, fn (): Resolver => new Resolver( $this->map(), $this->sizes() ) );
	}

	public function urls(): Urls {
		return $this->service( Urls::class, fn (): Urls => new Urls( $this->map(), $this->resolver(), Options::base_url() ) );
	}

	public function html(): Html {
		return new Html( $this->urls(), Options::flag( 'scope.links' ), Options::flag( 'scope.scripts' ) );
	}

	public function stylesheets(): Stylesheets {
		return $this->service(
			Stylesheets::class,
			fn (): Stylesheets => new Stylesheets(
				$this->urls(),
				VERSION . Options::connection_hash() . wp_json_encode( Options::get( 'image' ) ) . $this->versions()->fingerprint()
			)
		);
	}

	/**
	 * @template T of object
	 * @param string        $id      Service id, the class name.
	 * @param callable(): T $factory Factory.
	 * @return T
	 */
	private function service( string $id, callable $factory ): object {
		return $this->services[ $id ] ??= $factory();
	}
}
