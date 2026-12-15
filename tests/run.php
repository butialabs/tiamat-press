<?php
/**
 * Unit tests without WordPress: php tests/run.php
 *
 * @package Tiamat
 */

// phpcs:ignoreFile -- development only, never shipped.

declare( strict_types = 1 );

namespace {
	error_reporting( E_ALL );
	set_error_handler( static function ( int $no, string $message, string $file, int $line ): bool {
		throw new \ErrorException( $message, 0, $no, $file, $line );
	} );

	define( 'ABSPATH', '/srv/site/' );
	define( 'MB_IN_BYTES', 1048576 );
	define( 'HOUR_IN_SECONDS', 3600 );

	$GLOBALS['options'] = [];
	$GLOBALS['meta']    = [];
	$GLOBALS['filters'] = [];

	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value, ...$args ) : $value;
	}
	function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['options'][ $name ] ?? $default; }
	function update_option( string $name, mixed $value ): bool { $GLOBALS['options'][ $name ] = $value; return true; }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
	function wp_parse_url( string $url, int $part = -1 ): mixed { return parse_url( $url, $part ); }
	function esc_attr( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8', false ); }
	function wp_basename( string $path ): string { return basename( $path ); }
	function get_post_meta( int $id, string $key, bool $single ): mixed { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
	function wp_get_attachment_metadata( int $id ): mixed { return $GLOBALS['meta'][ $id ]['data'] ?? false; }
	function wp_attachment_is_image( int $id ): bool { return ! str_ends_with( $GLOBALS['meta'][ $id ]['_wp_attached_file'], '.pdf' ); }
	function image_get_intermediate_size( int $id, array $size ): array|false { return false; }
	function wp_get_registered_image_subsizes(): array {
		return [
			'thumbnail' => [ 'width' => 150, 'height' => 150, 'crop' => true ],
			'medium'    => [ 'width' => 300, 'height' => 300, 'crop' => false ],
			'corner'    => [ 'width' => 200, 'height' => 100, 'crop' => [ 'left', 'top' ] ],
		];
	}
	function wp_constrain_dimensions( int $w, int $h, int $max_w = 0, int $max_h = 0 ): array {
		$r = min( $max_w > 0 ? $max_w / $w : 1, $max_h > 0 ? $max_h / $h : 1, 1 );
		return [ (int) round( $w * $r ), (int) round( $h * $r ) ];
	}
	function wp_image_matches_ratio( int $sw, int $sh, int $tw, int $th ): bool {
		$a = $sw > $tw ? [ wp_constrain_dimensions( $sw, $sh, $tw ), [ $tw, $th ] ] : [ wp_constrain_dimensions( $tw, $th, $sw ), [ $sw, $sh ] ];
		return abs( $a[0][0] - $a[1][0] ) <= 1 && abs( $a[0][1] - $a[1][1] ) <= 1;
	}
	function image_resize_dimensions( int $ow, int $oh, int $w, int $h, mixed $crop ): array|false {
		$d = $crop ? [ min( $w, $ow ), min( $h, $oh ) ] : wp_constrain_dimensions( $ow, $oh, $w, $h );
		return $d[0] >= $ow && $d[1] >= $oh ? false : [ 0, 0, 0, 0, $d[0], $d[1], 0, 0 ];
	}

	spl_autoload_register( static function ( string $class ): void {
		$path = __DIR__ . '/../src/' . str_replace( '\\', '/', substr( $class, 7 ) ) . '.php';
		if ( str_starts_with( $class, 'Tiamat\\' ) && is_file( $path ) ) {
			require $path;
		}
	} );
}

namespace Tiamat\Tests {

	use Tiamat\Image\{Resolver, Sizes, Versions};
	use Tiamat\Rewrite\{Html, Stylesheets, Tag, Urls};
	use Tiamat\Support\{Options, Rules};
	use Tiamat\Url\{Builder, Reverter, Signer, SourceMap};

	const ENC  = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';
	const T    = 'https://i.test';
	const BASE = 'https://site.test/wp-content/uploads/';

	$dir = strtr( sys_get_temp_dir(), '\\', '/' ) . '/tiamat-tests-' . getmypid() . '/';
	mkdir( $dir . '2026/01', 0777, true );
	foreach ( [ 'a.jpg', 'big-scaled.jpg', 'big.jpg', 'café 1.jpg', 'odd-800x600.jpg' ] as $name ) {
		touch( $dir . '2026/01/' . $name );
	}
	register_shutdown_function( static function () use ( $dir ): void {
		array_map( 'unlink', glob( $dir . '2026/01/*' ) );
		rmdir( $dir . '2026/01' );
		rmdir( $dir . '2026' );
		rmdir( $dir );
	} );

	$total  = 0;
	$failed = 0;
	$is     = static function ( mixed $got, mixed $want, string $what ) use ( &$total, &$failed ): void {
		++$total;
		if ( $got !== $want ) {
			++$failed;
			echo "FAIL  $what\n  got:  ", var_export( $got, true ), "\n  want: ", var_export( $want, true ), "\n";
		}
	};

	/** Everything wired like Plugin does, unsigned unless told otherwise. */
	$make = static function ( string $prefix = '', ?Signer $signer = null, array $ext = Options::DEFAULT_EXTENSIONS, string $gravity = '' ) use ( $dir ): \stdClass {
		$o           = new \stdClass();
		$o->signer   = $signer ?? new Signer( '', '' );
		$uploads     = [ 'url' => BASE, 'dir' => $dir ];
		$o->map      = new SourceMap( [ $uploads + [ 'prefix' => $prefix ] ], [ 'site.test', 'www.site.test' ], $uploads, $ext );
		$o->versions = new Versions();
		$o->builder  = new Builder( T, $o->signer, $o->versions );
		$o->sizes    = new Sizes( $o->map, $o->builder, $gravity, 2560 );
		$o->resolver = new Resolver( $o->map, $o->sizes );
		$o->urls     = new Urls( $o->map, $o->resolver, T );
		$o->html     = new Html( $o->urls );
		$o->reverter = new Reverter( T, $o->signer, $o->map );
		return $o;
	};

	// --- Signatures: vectors from tiamat/src/urlopts/signature.rs.
	$is( ( new Signer( 'test-key', 'test-salt' ) )->sign( '/asd' ), 'oWaL7QoW5TsgbuiS9-5-DI8S3Ibbo1gdB2SteJh3a20', 'signature' );
	$enc = Signer::from_hex( '', '', ENC );
	$is( $enc->encrypt( 'secret/dir/a.jpg' ), 'r_fs6NQ4mR66auUQ31hPh-2HhTNE5Ez0wXvMutJ0U0udn_iRjCTiNtr9sCo', 'encrypted path' );
	$is( $enc->decrypt( 'r_fs6NQ4mR66auUQ31hPh-2HhTNE5Ez0wXvMutJ0U0udn_iRjCTiNtr9sCo' ), 'secret/dir/a.jpg', 'decrypted path' );
	$is( $enc->decrypt( 'AAAA' ), null, 'bad ciphertext' );
	$is( Signer::is_hex( 'abc' ), false, 'odd hex' );

	// --- Builder.
	$t = $make();
	$is( $t->builder->url( '2026/01/café 1@webp.jpg', [ 'w:10' ], 'avif' ), T . '/_/w:10/2026/01/caf%C3%A9%201%40webp.jpg@avif', 'escaping' );
	$is( $t->builder->url( 'plain/a.jpg' ), T . '/_/plain/plain/a.jpg', 'keyword as folder' );
	$is( $t->builder->url( 'a.svg', [], 'webp' ), T . '/_/a.svg', 'svg keeps its format' );
	$b64 = static fn ( string $s ): string => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	$is( $t->builder->url( $b64( 'https://evil.com/a.jpg' ) . '.jpg' ), T . '/_/plain/' . $b64( 'https://evil.com/a.jpg' ) . '.jpg', 'base64-looking path stays a path' );
	$is( $t->builder->url( '2026/01/YS5qcGc.jpg' ), T . '/_/2026/01/YS5qcGc.jpg', 'base64 of a path is just a name' );

	// --- Source map.
	$path = static fn ( \stdClass $t, string $url ): ?string => $t->map->from_url( $url )?->path;
	$is( $path( $t, BASE . '2026/01/a.jpg?ver=1#x' ), '2026/01/a.jpg', 'query and fragment' );
	$is( $path( $t, 'http://WWW.site.test/wp-content/uploads/a.JPG' ), 'a.JPG', 'scheme, www and case' );
	$is( $path( $t, '//site.test/wp-content/uploads/a.jpg' ), 'a.jpg', 'protocol-relative' );
	$is( $path( $t, '/wp-content/uploads/caf%C3%A9.jpg' ), 'café.jpg', 'root-relative' );
	$is( $path( $t, 'https://other.test/wp-content/uploads/a.jpg' ), null, 'another host' );
	$is( $path( $t, BASE . '../../wp-config.jpg' ), null, 'traversal' );
	$is( $path( $t, BASE . '%2e%2e/x.jpg' ), null, 'escaped traversal' );
	$is( $path( $t, BASE . 'doc.pdf' ), null, 'not an image' );
	$is( $path( $make( 'sites/3/' ), BASE . 'a.jpg' ), 'sites/3/a.jpg', 'prefix' );
	$is( $make( 'sites/3/' )->map->to_url( 'sites/3/é.jpg' ), BASE . '%C3%A9.jpg', 'back to url' );

	// --- Resolver.
	$is( $t->resolver->url( BASE . '2026/01/a-300x200.jpg' ), T . '/_/rs:fill:300:200/2026/01/a.jpg', 'size from name' );
	$is( $t->resolver->url( BASE . '2026/01/big-300x200.jpg' ), T . '/_/rs:fill:300:200/2026/01/big-scaled.jpg', 'scaled original' );
	$is( $t->resolver->url( BASE . '2026/01/odd-800x600.jpg' ), T . '/_/rs:fit:2560:0/2026/01/odd-800x600.jpg', 'name that only looks like a size' );
	$is( $t->resolver->url( BASE . '2026/01/a.jpg' ), T . '/_/rs:fit:2560:0/2026/01/a.jpg', 'full size' );

	// --- Attachments.
	$GLOBALS['meta'] = [
		1 => [ '_wp_attached_file' => '2026/01/a.jpg', 'data' => [ 'file' => '2026/01/a.jpg', 'width' => 3000, 'height' => 2000, 'sizes' => [] ] ],
		2 => [ '_wp_attached_file' => '2026/01/a.jpg', 'data' => [ 'file' => '2026/01/a.jpg', 'width' => 3000, 'height' => 2000, 'sizes' => [ 'thumbnail' => [ 'file' => 'a-e1700000000000-150x150.jpg', 'width' => 150, 'height' => 150 ] ] ] ],
		3 => [ '_wp_attached_file' => '2026/01/s.jpg', 'data' => [ 'file' => '2026/01/s.jpg', 'width' => 100, 'height' => 80, 'sizes' => [] ] ],
		4 => [ '_wp_attached_file' => '2026/01/d.pdf', 'data' => [ 'sizes' => [ 'full' => [ 'file' => 'd-pdf.jpg', 'width' => 1000, 'height' => 1400 ] ] ] ],
	];
	$f  = $make( gravity: 'face' );
	$is( $f->sizes->resolve( 1, 'medium' )->url(), T . '/_/rs:fill:300:200/2026/01/a.jpg', 'size missing on disk' );
	$is( $f->sizes->resolve( 1, 'thumbnail' )->url(), T . '/_/rs:fill:150:150/g:face/2026/01/a.jpg', 'crop uses the gravity' );
	$is( $f->sizes->resolve( 1, 'corner' )->url(), T . '/_/rs:fill:200:100/g:nowe/2026/01/a.jpg', 'crop position' );
	$is( $f->sizes->resolve( 1, [ 150, 150 ] )->url(), T . '/_/rs:fill:150:150/g:face/2026/01/a.jpg', 'box equal to a registered crop' );
	$is( $f->sizes->resolve( 1, [ 600, 600 ] )->url(), T . '/_/rs:fill:600:400/2026/01/a.jpg', 'box' );
	$is( $f->sizes->resolve( 2, 'thumbnail' )->url(), T . '/_/rs:fit:2560:0/2026/01/a-e1700000000000-150x150.jpg', 'thumbnail edited on its own' );
	$is( $f->sizes->resolve( 3, 'medium' )->full, true, 'smaller than the size' );
	$is( $f->sizes->resolve( 4, 'medium' )->url(), T . '/_/rs:fill:214:300/2026/01/d-pdf.jpg', 'pdf preview' );
	$is( $f->sizes->resolve( 9, 'medium' ), null, 'unknown attachment' );
	$is( [ $f->sizes->resolve( 1, 'full' )->width, $f->sizes->resolve( 1, 'full' )->height ], [ 2560, 1707 ], 'full size is capped' );

	$is( array_keys( $f->sizes->resolve( 1, 'medium' )->candidates() ), [ 300, 480, 600, 768, 1024 ], 'small srcset' );
	$is( max( array_keys( $f->sizes->resolve( 1, 'full' )->candidates() ) ), 2560, 'full srcset' );
	$is( $f->sizes->resolve( 3, 'full' )->srcset(), '', 'nothing to choose from' );

	$img = $f->resolver->rendition( BASE . '2026/01/a-1024x683.jpg', 1 );
	$is( [ $img->url(), $img->crop ], [ T . '/_/rs:fill:1024:683/2026/01/a.jpg', false ], 'content image with id' );

	$GLOBALS['filters']['tiamat_skip_image'] = static fn (): bool => true;
	$s = $make();
	$is( $s->sizes->resolve( 1, 'medium' ), null, 'skipped image' );
	$is( $s->resolver->url( BASE . '2026/01/a-300x200.jpg' ), null, 'skipped image in the HTML pass' );
	unset( $GLOBALS['filters']['tiamat_skip_image'] );

	// --- Versions.
	$v = $make();
	$v->versions->bump( '2026/01/a.jpg' );
	$is( 1 === preg_match( '~/cb:[0-9a-z]+/2026/01/a\.jpg$~', $v->builder->url( '2026/01/a.jpg' ) ), true, 'changed file' );
	$is( $v->builder->url( 'b.jpg' ), T . '/_/b.jpg', 'unchanged file' );
	for ( $i = 0; $i <= Versions::MAX_FILES; ++$i ) {
		$v->versions->bump( "f$i.jpg" );
	}
	$is( $v->versions->count() < 10 && str_contains( $v->builder->url( 'b.jpg' ), '/cb:' ), true, 'long list becomes one version' );
	$GLOBALS['options'] = [];

	// --- HTML.
	$h    = $make();
	$a    = T . '/_/rs:fit:2560:0/2026/01/a.jpg';
	$html = [
		'img, srcset and lazy attributes' => [
			'<img src="' . BASE . '2026/01/a.jpg" data-src=\'' . BASE . '2026/01/a.jpg\' srcset="' . BASE . '2026/01/a-300x200.jpg 300w, ' . BASE . '2026/01/a.jpg 3000w">',
			'<img src="' . $a . '" data-src=\'' . $a . '\' srcset="' . T . '/_/rs:fill:300:200/2026/01/a.jpg 300w, ' . $a . ' 3000w">',
		],
		'srcset without spaces'           => [ '<img srcset="/wp-content/uploads/2026/01/a.jpg 1x,/wp-content/uploads/2026/01/a.jpg 2x">', "<img srcset=\"$a 1x,$a 2x\">" ],
		'inline style'                    => [ '<div style="background:url(&quot;' . BASE . '2026/01/a.jpg&quot;)">', "<div style=\"background:url(&quot;$a&quot;)\">" ],
		'unquoted css url'                => [ '<style>.a{background:url(/wp-content/uploads/2026/01/a.jpg?ver=2) no-repeat}</style>', "<style>.a{background:url($a) no-repeat}</style>" ],
		'json attribute'                  => [
			'<div data-x="{&quot;p&quot;:&quot;https:\/\/site.test\/wp-content\/uploads\/doc.pdf&quot;,&quot;u&quot;:&quot;https:\/\/site.test\/wp-content\/uploads\/2026\/01\/a.jpg&quot;}">',
			'<div data-x="{&quot;p&quot;:&quot;https:\/\/site.test\/wp-content\/uploads\/doc.pdf&quot;,&quot;u&quot;:&quot;' . str_replace( '/', '\/', $a ) . '&quot;}">',
		],
		'json-ld with unicode escapes'    => [
			'<script type="application/ld+json">{"image":"https:\/\/site.test\/wp-content\/uploads\/2026\/01\/café 1.jpg","i":"https:\/\/site.test\/wp-content\/uploads\/café.jpg"}</script>',
			'<script type="application/ld+json">{"image":"https:\/\/site.test\/wp-content\/uploads\/2026\/01\/café 1.jpg","i":"' . str_replace( '/', '\/', T . '/_/rs:fit:2560:0/caf%C3%A9.jpg' ) . '"}</script>',
		],
		'social tag'                      => [ '<meta property="og:image" content="' . BASE . '2026/01/a.jpg" />', "<meta property=\"og:image\" content=\"$a\" />" ],
		'parentheses in the name'         => [ '<img src="' . BASE . 'x(1).jpg">', '<img src="' . T . '/_/rs:fit:2560:0/x%281%29.jpg">' ],
		'double extension'                => [ '<img src="' . BASE . 'x.jpg.webp">', '<img src="' . T . '/_/rs:fit:2560:0/x.jpg.webp">' ],
		'greater-than inside a value'     => [ '<img alt="a > b" src="' . BASE . '2026/01/a.jpg">', "<img alt=\"a > b\" src=\"$a\">" ],
	];
	foreach ( $html as $what => [ $in, $out ] ) {
		$is( $h->html->rewrite( $in ), $out, $what );
	}

	$same = [
		'inline script'     => '<script>var a="' . BASE . '2026/01/a.jpg";</script>',
		'code sample'       => '<pre><img src="' . BASE . '2026/01/a.jpg"></pre>',
		'comment'           => '<!-- <img src="' . BASE . '2026/01/a.jpg"> -->',
		'textarea'          => '<textarea>&lt;img src="' . BASE . '2026/01/a.jpg"&gt;<img src="' . BASE . '2026/01/a.jpg"></textarea>',
		'form value'        => '<input type="hidden" value="' . BASE . '2026/01/a.jpg">',
		'opt out attribute' => '<img data-no-tiamat src="' . BASE . '2026/01/a.jpg">',
		'opt out class'     => '<img class="x no-tiamat" src="' . BASE . '2026/01/a.jpg">',
		'plain text'        => '<p>' . BASE . '2026/01/a.jpg</p>',
		'another site'      => '<img src="https://other.test/wp-content/uploads/2026/01/a.jpg">',
		'already converted' => '<img src="' . $a . '">',
		'unclosed tag'      => '<img src="' . BASE . '2026/01/a.jpg',
		'video'             => '<video src="' . BASE . 'a.mp4"></video>',
		'download link'     => '<a download href="' . BASE . '2026/01/a.jpg">x</a>',
	];
	foreach ( $same as $what => $in ) {
		$is( $h->html->rewrite( $in ), $in, $what );
	}

	$links = new Html( $h->urls, false );
	$is( $links->rewrite( '<a href="' . BASE . '2026/01/a.jpg" data-thumb="' . BASE . '2026/01/a.jpg">' ), '<a href="' . BASE . "2026/01/a.jpg\" data-thumb=\"$a\">", 'links off' );
	$is( ( new Html( $h->urls ) )->buffer( '{"a":"' . BASE . '2026/01/a.jpg"}' ), '{"a":"' . BASE . '2026/01/a.jpg"}', 'not a page' );
	$once = $h->html->rewrite( '<img src="' . BASE . '2026/01/a.jpg">' );
	$is( $h->html->rewrite( $once ), $once, 'idempotent' );

	// The source is the whole site.
	$root  = new SourceMap( [ [ 'url' => 'https://site.test/', 'dir' => '/srv/site/', 'prefix' => '' ] ], [ 'site.test' ], [ 'url' => BASE, 'dir' => '/srv/site/wp-content/uploads/' ], [ 'jpg' ] );
	$sizes = new Sizes( $root, $h->builder, '', 0 );
	$site  = new Html( new Urls( $root, new Resolver( $root, $sizes ), T ) );
	$is( $site->rewrite( '<img src="/wp-content/themes/x/h.jpg">' ), '<img src="' . T . '/_/wp-content/themes/x/h.jpg">', 'theme image' );
	$is( $site->rewrite( '<img src="//cdn.test/h.jpg">' ), '<img src="//cdn.test/h.jpg">', 'another host, protocol-relative' );

	// --- Large page: no PCRE limit, and fast.
	$page  = '<!doctype html><html><body>' . str_repeat( '<div class="c" style="color:red"><img src="' . BASE . '2026/01/a-300x200.jpg" alt="x"><p>' . str_repeat( 'lorem ipsum ', 40 ) . '</p></div>', 3000 )
		. '<div data-big="' . str_repeat( '&quot;x&quot;:1,', 60000 ) . BASE . '2026/01/a.jpg"></div></body></html>';
	$start = microtime( true );
	$done  = $h->html->rewrite( $page );
	$ms    = ( microtime( true ) - $start ) * 1000;
	$is( str_contains( $done, BASE ), false, 'large page' );
	printf( "Large page: %.1f MB in %.0f ms\n", strlen( $page ) / 1048576, $ms );

	// --- Tag.
	$tag = new Tag( '<img alt="src=&quot;no&quot;" src=a.jpg data-src="b"/>' );
	$is( [ $tag->get( 'src' ), $tag->get( 'alt' ), $tag->get( 'nope' ) ], [ 'a.jpg', 'src="no"', null ], 'reads attributes' );
	$tag->set( 'src', 'x&y' );
	$tag->set( 'width', '5' );
	$tag->remove( 'data-src' );
	$is( $tag->html(), '<img width="5" alt="src=&quot;no&quot;" src="x&amp;y" />', 'writes attributes' );

	// --- CSS.
	$is(
		Stylesheets::absolute( '@import "x.css";a{b:url(../i/a.jpg)}c{d:url("data:x")}e{f:url(\'/g.png\')}', 'https://site.test/u/css/p.css' ),
		'@import "https://site.test/u/css/x.css";a{b:url(https://site.test/u/i/a.jpg)}c{d:url("data:x")}e{f:url(\'/g.png\')}',
		'absolute css urls'
	);

	// --- Reverter.
	foreach ( [ 'plain' => $make(), 'encrypted' => $make( '', $enc ), 'prefix' => $make( 'sites/3/' ) ] as $what => $r ) {
		$url = $r->resolver->url( BASE . '2026/01/caf%C3%A9%201.jpg' );
		$is( $r->reverter->text( "<img src=\"$url\" srcset=\"$url 1x, $url 2x\">" ), str_replace( '@', BASE . '2026/01/caf%C3%A9%201.jpg', '<img src="@" srcset="@ 1x, @ 2x">' ), "revert: $what" );
	}
	$is( $h->reverter->text( '{"h":"<img src=\\"https:\/\/i.test\/_\/w:1\/2026\/a.jpg\\" x>"}' ), '{"h":"<img src=\\"' . str_replace( '/', '\/', BASE ) . '2026\/a.jpg\\" x>"}', 'revert inside JSON' );
	$is( $h->reverter->url( T . '/_/w:1/cb:2/a.jpg@webp' ), BASE . 'a.jpg', 'revert with format' );
	$src = BASE . '2026/a.jpg';
	$is( $h->reverter->url( T . '/_/w:1/plain/' . $src . '@webp' ), $src, 'revert plain source URL' );
	$is( $h->reverter->url( T . '/_/w:1/plain/' . rawurlencode( $src ) ), $src, 'revert escaped source URL' );
	$is( $h->reverter->url( T . '/_/w:1/' . $b64( $src ) . '.webp' ), $src, 'revert base64 source URL' );
	$is( $h->reverter->url( T . '/_/w:1/' . implode( '/', str_split( $b64( $src ), 10 ) ) ), $src, 'revert split base64 source URL' );
	$is( $h->reverter->url( T . '/_/w:1/plain/local:///2026/caf%C3%A9.jpg' ), BASE . '2026/caf%C3%A9.jpg', 'revert local source' );
	$is( $h->reverter->url( T . '/_/w:1/plain/s3://bucket/a.jpg' ), null, 'leave s3 source' );
	$is( $h->reverter->url( T . '/_/plain/' . $b64( $src ) ), BASE . $b64( $src ), 'plain base64 is a path' );

	// --- Rules.
	$rules = "/ = filters\n/shop/* = off\nabout\n/blog/*/x=full";
	foreach ( [ '/' => 'filters', '/shop/' => 'off', '/shop/a/b' => 'off', '/shopping' => null, '/about/' => 'off', '/blog/a/x/' => 'full', '/other' => null ] as $p => $want ) {
		$is( Rules::mode_for( $rules, $p ), $want, "rule: $p" );
	}

	echo $failed ? "$failed of $total failed\n" : "$total passed\n";
	exit( $failed ? 1 : 0 );
}
