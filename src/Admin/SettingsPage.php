<?php
/**
 * Settings screen.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Admin;

use Tiamat\Integration\Builders;
use Tiamat\Plugin;
use Tiamat\Rewrite\Context;
use Tiamat\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Core markup only, so it needs no stylesheet and looks native on WordPress and ClassicPress alike.
 */
final class SettingsPage {

	private const PER_PAGE = 50;

	/**
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private Plugin $plugin ) {}

	/**
	 * @return array<string, string>
	 */
	private static function tabs(): array {
		return [
			'connection' => __( 'Connection', 'tiamat' ),
			'images'     => __( 'Images', 'tiamat' ),
			'coverage'   => __( 'Coverage', 'tiamat' ),
			'pages'      => __( 'Pages', 'tiamat' ),
		];
	}

	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$tab = array_key_exists( $tab, self::tabs() ) ? $tab : 'connection';

		echo '<div class="wrap">';
		printf( '<h1>%s</h1>', esc_html__( 'Tiamat', 'tiamat' ) );
		printf( '<nav class="nav-tab-wrapper wp-clearfix" aria-label="%s">', esc_attr__( 'Settings sections', 'tiamat' ) );
		foreach ( self::tabs() as $id => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url( Menu::url( $id ) ),
				$id === $tab ? ' nav-tab-active' : '',
				$id === $tab ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		match ( $tab ) {
			'images'   => $this->images(),
			'coverage' => $this->coverage(),
			'pages'    => $this->pages(),
			default    => $this->connection(),
		};

		echo '</div>';
	}

	private function connection(): void {
		$this->status();
		$this->open_form( Menu::ACTION_CONNECT );
		$this->open_table();

		$this->row( __( 'Address', 'tiamat' ), 'tiamat-url' );
		if ( Options::is_external( 'url' ) ) {
			$this->external( Options::base_url(), 'url' );
		} else {
			printf(
				'<input type="url" id="tiamat-url" name="url" value="%s" class="regular-text" placeholder="https://i.example.com" required />',
				esc_attr( Options::base_url() )
			);
			$this->help( __( 'One of the "hosts" of this site in tiamat.yaml, with its path prefix if it has one.', 'tiamat' ) );
		}
		$this->end_row();

		$this->secret( 'key', __( 'Key', 'tiamat' ), __( 'Printed by "tiamat genkey".', 'tiamat' ) );
		$this->secret( 'salt', __( 'Salt', 'tiamat' ) );

		$this->row( __( 'Signature', 'tiamat' ) );
		$this->checkbox( 'unsigned', __( 'Do not sign the URLs', 'tiamat' ), Options::flag( 'connection.unsigned' ) );
		$this->help( __( 'Only for tests, on a server with allow_unsigned. Anyone could ask it for any size.', 'tiamat' ) );
		$this->end_row();

		$source  = (string) Options::get( 'connection.source' );
		$uploads = wp_get_upload_dir();
		$choices = [
			/* translators: %s: folder on the server. */
			'uploads' => sprintf( __( 'Uploads folder (%s)', 'tiamat' ), $uploads['basedir'] ),
			/* translators: %s: folder on the server. */
			'site'    => sprintf( __( 'Site root (%s), to include images of themes and plugins', 'tiamat' ), untrailingslashit( ABSPATH ) ),
			'custom'  => __( 'Uploads, under another path in the source:', 'tiamat' ),
		];

		$this->row( __( 'What Tiamat reads', 'tiamat' ) );
		echo '<fieldset>';
		foreach ( $choices as $value => $label ) {
			printf(
				'<p><label><input type="radio" name="source" value="%s"%s /> %s</label></p>',
				esc_attr( $value ),
				checked( $source, $value, false ),
				esc_html( $label )
			);
		}
		printf(
			'<p><label class="screen-reader-text" for="tiamat-prefix">%s</label><input type="text" id="tiamat-prefix" name="prefix" value="%s" class="regular-text" placeholder="sites/3" /></p></fieldset>',
			esc_html__( 'Path of uploads inside the source', 'tiamat' ),
			esc_attr( (string) Options::get( 'connection.prefix' ) )
		);
		$this->help( __( 'Must point to the same folder, bucket or address as "source" in tiamat.yaml.', 'tiamat' ) );
		$this->end_row();

		$this->row( __( 'Encrypted paths', 'tiamat' ) );
		$this->checkbox( 'encrypt', __( 'Hide file names in the URLs', 'tiamat' ), Options::flag( 'connection.encrypt' ) );
		$this->help( __( 'Needs the encryption key below, also set in tiamat.yaml.', 'tiamat' ) );
		$this->end_row();

		$this->secret( 'enc_key', __( 'Encryption key', 'tiamat' ) );
		$this->close_table();
		submit_button( __( 'Save and test', 'tiamat' ) );
		echo '</form>';

		if ( Options::configured() ) {
			$this->tools();
		}
		$this->example();
	}

	private function status(): void {
		if ( $this->plugin->ready() ) {
			/* translators: %s: address of the Tiamat server. */
			$this->inline( 'success', sprintf( __( 'Connected to %s.', 'tiamat' ), Options::base_url() ) );
		} elseif ( Options::configured() ) {
			$this->inline( 'warning', __( 'The connection was not tested since it last changed. The site is showing its original images.', 'tiamat' ) );
		} else {
			$this->inline( 'info', __( 'Not connected. The site is showing its original images.', 'tiamat' ) );
		}

		if ( Options::disabled_by_constant() ) {
			$this->inline( 'warning', __( 'TIAMAT_DISABLE is on, so nothing is converted.', 'tiamat' ) );
		}
	}

	private function tools(): void {
		printf( '<h2>%s</h2>', esc_html__( 'Tools', 'tiamat' ) );
		$this->open_table();

		$this->row( __( 'Test connection', 'tiamat' ) );
		$this->open_form( Menu::ACTION_TEST );
		submit_button( __( 'Test connection', 'tiamat' ), 'secondary', 'submit', false );
		$this->help( __( 'Asks Tiamat for the newest image in the library. Pages are converted only after a successful test.', 'tiamat' ) );
		echo '</form>';
		$this->end_row();

		$this->row( __( 'Disconnect', 'tiamat' ) );
		$this->open_form( Menu::ACTION_DISCONNECT );
		printf( '<button type="submit" class="button button-link-delete">%s</button>', esc_html__( 'Disconnect and delete the stored keys', 'tiamat' ) );
		echo '</form>';
		$this->end_row();

		$this->close_table();
	}

	/**
	 * Ready to paste in tiamat.yaml.
	 */
	private function example(): void {
		$uploads = wp_get_upload_dir();
		$root    = 'site' === Options::get( 'connection.source' ) ? untrailingslashit( ABSPATH ) : $uploads['basedir'];
		$host    = wp_parse_url( Options::base_url(), PHP_URL_HOST ) ?: 'i.example.com';
		$prefix  = (string) wp_parse_url( Options::base_url(), PHP_URL_PATH );
		$lines   = [
			'sites:',
			'  - name: ' . sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'    hosts: ["' . $host . '"]',
		];
		if ( '' !== trim( $prefix, '/' ) ) {
			$lines[] = '    path_prefix: ' . untrailingslashit( $prefix );
		}
		array_push(
			$lines,
			'    source: { type: local, root: "' . wp_normalize_path( $root ) . '" }',
			'    signing:',
			'      keys:',
			'        - key: ${TIAMAT_KEY}',
			'          salt: ${TIAMAT_SALT}'
		);

		printf( '<h2>%s</h2>', esc_html__( 'Example for tiamat.yaml', 'tiamat' ) );
		printf( '<p>%s</p>', esc_html__( 'For a Tiamat server on the same machine. With Docker, use the path inside the container.', 'tiamat' ) );
		printf(
			'<textarea class="large-text code" rows="%d" readonly aria-label="%s">%s</textarea>',
			count( $lines ) + 1,
			esc_attr__( 'Example for tiamat.yaml', 'tiamat' ),
			esc_textarea( implode( "\n", $lines ) )
		);
	}

	private function images(): void {
		$this->open_settings( 'images' );
		$this->open_table();

		$this->row( __( 'Format', 'tiamat' ), 'tiamat-format' );
		$this->select(
			'tiamat-format',
			'image][format',
			(string) Options::get( 'image.format' ),
			[
				''     => __( 'Automatic, the best each browser accepts', 'tiamat' ),
				'avif' => 'AVIF',
				'webp' => 'WebP',
				'jpeg' => 'JPEG',
				'png'  => 'PNG',
				'jxl'  => 'JPEG XL',
			]
		);
		$this->help( __( 'Automatic needs a CDN that respects "Vary: Accept". Cloudflare needs an extra rule: see docs/cloudflare.md in the Tiamat repository.', 'tiamat' ) );
		$this->end_row();

		$this->row( __( 'Quality', 'tiamat' ), 'tiamat-quality' );
		$this->number( 'tiamat-quality', 'image][quality', (int) Options::get( 'image.quality' ), 100 );
		$this->help( __( '1 to 100. Use 0 for the quality set on the server, which can differ per format.', 'tiamat' ) );
		$this->end_row();

		$this->row( __( 'Crops', 'tiamat' ), 'tiamat-gravity' );
		$this->select(
			'tiamat-gravity',
			'image][gravity',
			(string) Options::get( 'image.gravity' ),
			[
				''     => __( 'As set on the server', 'tiamat' ),
				'ce'   => __( 'Centre', 'tiamat' ),
				'sm'   => __( 'Most interesting area', 'tiamat' ),
				'face' => __( 'Faces', 'tiamat' ),
			]
		);
		$this->help( __( 'For sizes that cut the image at the centre. Sizes registered with a position, such as top left, keep it.', 'tiamat' ) );
		$this->end_row();

		$this->row( __( 'Largest width', 'tiamat' ), 'tiamat-max-width' );
		$this->number( 'tiamat-max-width', 'image][max_width', (int) Options::get( 'image.max_width' ), Options::MAX_DIMENSION );
		$this->help( __( 'Limit in pixels for full size images. Use 0 for no limit.', 'tiamat' ) );
		$this->end_row();

		$this->row( __( 'Responsive images', 'tiamat' ) );
		$this->checkbox( $this->field( 'image][srcset' ), __( 'Offer several widths of each image (srcset)', 'tiamat' ), Options::flag( 'image.srcset' ) );
		$this->end_row();

		$this->row( __( 'File types', 'tiamat' ) );
		echo '<fieldset>';
		foreach ( Options::EXTENSIONS as $extension ) {
			printf(
				'<label style="display:inline-block;min-width:6em"><input type="checkbox" name="%s" value="%s"%s /> %s</label>',
				esc_attr( $this->field( 'image][extensions][' ) ),
				esc_attr( $extension ),
				checked( in_array( $extension, (array) Options::get( 'image.extensions' ), true ), true, false ),
				esc_html( strtoupper( $extension ) )
			);
		}
		echo '</fieldset>';
		$this->help( __( 'Tiamat removes scripts and external references from SVG files, which can change how some of them look.', 'tiamat' ) );
		$this->end_row();

		$this->row( __( 'Sizes on disk', 'tiamat' ) );
		$this->checkbox( $this->field( 'image][limit_sizes' ), __( 'For new uploads, create only the thumbnail and medium sizes', 'tiamat' ), Options::flag( 'image.limit_sizes' ) );
		$this->help( __( 'Saves space and upload time. Existing files are not touched. If you stop using Tiamat, run "wp media regenerate --only-missing": until then WordPress shows full size images in place of the missing sizes.', 'tiamat' ) );
		$this->end_row();

		$this->close_table();
		submit_button();
		echo '</form>';

		printf( '<h2>%s</h2>', esc_html__( 'Tools', 'tiamat' ) );
		$this->open_table();
		$this->row( __( 'Renew URLs', 'tiamat' ) );
		$this->open_form( Menu::ACTION_RENEW );
		submit_button( __( 'Renew every image URL', 'tiamat' ), 'secondary', 'submit', false );
		$this->help( __( 'A replaced image gets a new URL on its own. Use this after changing many files outside WordPress, such as over FTP: the CDN will fetch every image again.', 'tiamat' ) );
		echo '</form>';
		$this->end_row();
		$this->close_table();
	}

	private function coverage(): void {
		$this->open_settings( 'coverage' );
		$this->open_table();

		$current = (string) Options::get( 'mode' );
		$help    = [
			Options::MODE_FULL    => __( 'Everything below, plus image URLs printed by page builders, theme templates, inline CSS, lazy load attributes, social tags and JSON-LD.', 'tiamat' ),
			Options::MODE_FILTERS => __( 'Featured images, galleries and images in post content. Use it when a plugin breaks with the whole page.', 'tiamat' ),
			Options::MODE_OFF     => __( 'The site shows its original images.', 'tiamat' ),
		];

		$this->row( __( 'Convert', 'tiamat' ) );
		echo '<fieldset>';
		foreach ( Labels::modes() as $mode => $label ) {
			printf(
				'<p><label><input type="radio" name="%s" value="%s"%s /> <strong>%s</strong></label><br /><span class="description">%s</span></p>',
				esc_attr( $this->field( 'mode' ) ),
				esc_attr( $mode ),
				checked( $current, $mode, false ),
				esc_html( $label ),
				esc_html( $help[ $mode ] )
			);
		}
		echo '</fieldset>';
		$this->end_row();

		$scope = [
			'links'     => __( 'Links to images, such as the ones a lightbox opens', 'tiamat' ),
			'feeds'     => __( 'Feeds', 'tiamat' ),
			'scripts'   => __( 'Image URLs inside inline scripts', 'tiamat' ),
			'css_files' => __( 'CSS files that page builders write in the uploads folder', 'tiamat' ),
			'rest'      => __( 'REST API, for sites with a separate front end. Editors always get the original URLs', 'tiamat' ),
		];

		$this->row( __( 'Also convert', 'tiamat' ) );
		echo '<fieldset>';
		foreach ( $scope as $key => $label ) {
			echo '<p>';
			$this->checkbox( $this->field( 'scope][' . $key ), $label, Options::flag( 'scope.' . $key ) );
			echo '</p>';
		}
		echo '</fieldset>';
		$this->end_row();

		$this->row( __( 'Page builders', 'tiamat' ) );
		foreach ( Builders::names() as $id => $name ) {
			printf( '<p><label for="tiamat-builder-%s" style="display:inline-block;min-width:13em">%s</label>', esc_attr( $id ), esc_html( $name ) );
			Labels::mode_select( $this->field( 'builders][' . $id ), 'tiamat-builder-' . $id, (string) Options::get( 'builders.' . $id, '' ), __( 'Use the site setting', 'tiamat' ) );
			echo '</p>';
		}
		$this->help( __( 'Applies to pages made with each builder. Their editors always show the original images.', 'tiamat' ) );
		$this->end_row();

		$this->row( __( 'Rules by address', 'tiamat' ), 'tiamat-rules' );
		printf(
			'<textarea id="tiamat-rules" name="%s" rows="5" class="large-text code" placeholder="/shop/* = filters">%s</textarea>',
			esc_attr( $this->field( 'rules' ) ),
			esc_textarea( (string) Options::get( 'rules' ) )
		);
		$this->help( __( 'One per line: a path, an equals sign and full, filters or off. An asterisk stands for anything. The first match wins, and a choice made on the page itself comes before any rule.', 'tiamat' ) );
		$this->end_row();

		$this->row( __( 'Toolbar', 'tiamat' ) );
		$this->checkbox( $this->field( 'admin_bar' ), __( 'Show a switch for the current page in the toolbar', 'tiamat' ), Options::flag( 'admin_bar' ) );
		$this->end_row();

		$this->row( __( 'Uninstall', 'tiamat' ) );
		$this->checkbox( $this->field( 'delete_data_on_uninstall' ), __( 'Delete settings, keys and page choices when the plugin is deleted', 'tiamat' ), Options::flag( 'delete_data_on_uninstall' ) );
		$this->end_row();

		$this->close_table();
		submit_button();
		echo '</form>';
	}

	/**
	 * Every post with its own choice.
	 */
	private function pages(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$paged = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$query = new \WP_Query(
			[
				'post_type'      => array_diff( get_post_types( [], 'names' ), [ 'revision', 'attachment' ] ),
				'post_status'    => 'any',
				'posts_per_page' => self::PER_PAGE,
				'paged'          => $paged,
				'meta_key'       => Context::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only on this tab.
				'orderby'        => 'title',
				'order'          => 'ASC',
			]
		);

		printf( '<p>%s</p>', esc_html__( 'Pages that do not follow the site setting. Change it in the editor or in the toolbar while visiting the page.', 'tiamat' ) );

		if ( ! $query->have_posts() ) {
			printf( '<p><em>%s</em></p>', esc_html__( 'No page has its own choice.', 'tiamat' ) );
			return;
		}

		printf(
			'<table class="wp-list-table widefat fixed striped"><thead><tr><th scope="col">%s</th><th scope="col">%s</th><th scope="col">%s</th><th scope="col">%s</th></tr></thead><tbody>',
			esc_html__( 'Page', 'tiamat' ),
			esc_html__( 'Convert', 'tiamat' ),
			esc_html__( 'Page builder', 'tiamat' ),
			esc_html__( 'Action', 'tiamat' )
		);

		foreach ( $query->posts as $post ) {
			$title = get_the_title( $post );
			$title = '' !== $title ? $title : __( '(no title)', 'tiamat' );
			$edit  = get_edit_post_link( $post->ID, 'raw' );

			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				$edit ? sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( $title ) ) : esc_html( $title ),
				esc_html( Labels::mode( Context::own( $post->ID ) ?? '' ) ),
				esc_html( Builders::names()[ Builders::detect( $post->ID ) ] ?? '—' ),
				current_user_can( 'edit_post', $post->ID )
					? sprintf( '<a href="%s">%s</a>', esc_url( AdminBar::link( $post->ID, '' ) ), esc_html__( 'Use the site setting', 'tiamat' ) )
					: ''
			);
		}
		echo '</tbody></table>';

		$links = paginate_links(
			[
				'base'    => add_query_arg( 'paged', '%#%' ),
				'format'  => '',
				'current' => $paged,
				'total'   => (int) $query->max_num_pages,
			]
		);
		if ( $links ) {
			printf( '<div class="tablenav"><div class="tablenav-pages">%s</div></div>', wp_kses_post( $links ) );
		}
	}

	/**
	 * @param string $key   One of Options::SECRET_KEYS.
	 * @param string $label Label.
	 * @param string $help  Help text.
	 */
	private function secret( string $key, string $label, string $help = '' ): void {
		$value = Options::secret( $key );
		$mask  = '' === $value ? '' : substr( $value, 0, 4 ) . '…' . substr( $value, -4 );

		$this->row( $label, 'tiamat-' . $key );
		if ( Options::is_external( $key ) ) {
			$this->external( $mask, $key );
		} else {
			printf(
				'<input type="password" id="tiamat-%1$s" name="%1$s" value="" autocomplete="new-password" class="regular-text" placeholder="%2$s" />',
				esc_attr( $key ),
				esc_attr( $mask )
			);
			$this->help(
				trim(
					$help . ' ' . sprintf(
						/* translators: %s: constant name. */
						__( 'Leave blank to keep the current one. Can also be set as %s in wp-config.php or in the environment.', 'tiamat' ),
						Options::constant_name( $key )
					)
				)
			);
		}
		$this->end_row();
	}

	/**
	 * @param string $value Value to show.
	 * @param string $key   Key name.
	 */
	private function external( string $value, string $key ): void {
		printf( '<code>%s</code>', esc_html( $value ) );
		$this->help(
			sprintf(
				/* translators: %s: constant name. */
				__( 'Set by %s in wp-config.php or in the environment.', 'tiamat' ),
				Options::constant_name( $key )
			)
		);
	}

	/**
	 * @param string $tab Tab id.
	 */
	private function open_settings( string $tab ): void {
		echo '<form method="post" action="options.php">';
		settings_fields( Menu::GROUP );
		printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( $this->field( 'tab' ) ), esc_attr( $tab ) );
	}

	/**
	 * @param string $action admin-post action, also the nonce action.
	 */
	private function open_form( string $action ): void {
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( $action );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $action ) );
	}

	private function open_table(): void {
		echo '<table class="form-table" role="presentation"><tbody>';
	}

	private function close_table(): void {
		echo '</tbody></table>';
	}

	/**
	 * @param string $label  Label.
	 * @param string $target Id of the field, when there is a single one.
	 */
	private function row( string $label, string $target = '' ): void {
		echo '<tr><th scope="row">';
		if ( '' === $target ) {
			echo esc_html( $label );
		} else {
			printf( '<label for="%s">%s</label>', esc_attr( $target ), esc_html( $label ) );
		}
		echo '</th><td>';
	}

	private function end_row(): void {
		echo '</td></tr>';
	}

	/**
	 * @param string $text Help text.
	 */
	private function help( string $text ): void {
		printf( '<p class="description">%s</p>', esc_html( $text ) );
	}

	/**
	 * @param string $name    Field name.
	 * @param string $label   Label.
	 * @param bool   $checked Whether it is on.
	 */
	private function checkbox( string $name, string $label, bool $checked ): void {
		printf( '<label><input type="checkbox" name="%s" value="1"%s /> %s</label>', esc_attr( $name ), checked( $checked, true, false ), esc_html( $label ) );
	}

	/**
	 * @param string $id    Field id.
	 * @param string $name  Field name.
	 * @param int    $value Value.
	 * @param int    $max   Largest value.
	 */
	private function number( string $id, string $name, int $value, int $max ): void {
		printf( '<input type="number" id="%s" name="%s" value="%d" min="0" max="%d" class="small-text" />', esc_attr( $id ), esc_attr( $this->field( $name ) ), (int) $value, (int) $max );
	}

	/**
	 * @param string                $id      Field id.
	 * @param string                $name    Field name.
	 * @param string                $current Current value.
	 * @param array<string, string> $choices Value to label.
	 */
	private function select( string $id, string $name, string $current, array $choices ): void {
		printf( '<select id="%s" name="%s">', esc_attr( $id ), esc_attr( $this->field( $name ) ) );
		foreach ( $choices as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * @param string $type    Notice type.
	 * @param string $message Message.
	 */
	private function inline( string $type, string $message ): void {
		printf( '<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	/**
	 * @param string $path Field path, e.g. "image][format".
	 */
	private function field( string $path ): string {
		return Options::OPTION_SETTINGS . '[' . $path . ']';
	}
}
