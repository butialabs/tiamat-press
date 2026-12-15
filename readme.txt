=== Tiamat ===
Contributors: butialabs
Tags: images, webp, avif, performance, classicpress
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.1
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Serves every image on the site through your own Tiamat server: thumbnails, post content, srcset and page builders.

== Description ==

[Tiamat](https://github.com/butialabs/tiamat) is an image server you run yourself. It reads the
original files and resizes, crops and converts them on demand, in the format each browser accepts.
This plugin makes WordPress and ClassicPress ask Tiamat for every image, with signed URLs.

What it converts:

* Featured images, galleries, widgets and images in post content, each with its own srcset
* Any registered size, including sizes that were never created on disk
* Images printed by page builders and themes: inline CSS, lazy load attributes, sliders, links that
  open in a lightbox, social tags and JSON-LD
* Optionally: CSS files written by page builders, inline scripts, feeds and the REST API

Your content is not changed. URLs are converted while the page is being built, and editors always
work with the original ones. Deactivate the plugin and the site shows its original images again.

= Turning it off where it causes trouble =

There are three modes: the whole page, WordPress images only, and off. You can choose one for:

* the whole site
* one page, in its editor or in the toolbar while visiting it
* an address, such as `/shop/*`
* every page made with Elementor, Divi, Beaver Builder, WPBakery, Bricks or Oxygen

To leave out a single image, give its tag the class `no-tiamat` or the attribute `data-no-tiamat`.
It applies to that tag only, not to what is inside it.

= When an image changes =

An image replaced under the same file name gets a new URL, so the CDN asks for it again. Versions
already stored by the CDN stay there until they expire, including those of deleted images.

== Installation ==

1. Run a [Tiamat server](https://github.com/butialabs/tiamat) and create a key and a salt with
   `tiamat genkey`.
2. Activate the plugin and open Settings → Tiamat. The screen shows an example for `tiamat.yaml`
   with the folder of your site.
3. Fill in the address, the key and the salt, and press "Save and test". Pages are converted only
   after a successful test.
4. Clear your page cache.

= Keeping the keys out of the database =

Set these in `wp-config.php` or in the environment:

`define( 'TIAMAT_URL', 'https://i.example.com' );`
`define( 'TIAMAT_KEY', '...' );`
`define( 'TIAMAT_SALT', '...' );`
`define( 'TIAMAT_ENC_KEY', '...' ); // Only for encrypted paths.`

Then test the connection in the settings screen or with `wp tiamat test`. `TIAMAT_DISABLE` set to
true stops the conversion, for a staging copy.

== External services ==

The plugin works with one service: the Tiamat server whose address you fill in. Nothing is sent
anywhere else, and nothing happens before you configure it.

* When you test the connection, your site asks that server for the newest image in the library.
* After that, the browsers of your visitors load images from that server. Like any image request,
  it carries their IP address and browser details.

Tiamat is open source software that you, or someone you hire, run. Its terms and privacy policy are
the ones of whoever runs the server.

== Frequently Asked Questions ==

= Does it replace a CDN? =

No. Tiamat processes an image every time it is asked for, so keep a CDN such as Cloudflare in front
of it.

= Can the server use only_presets or allowed_sizes? =

No. Themes and srcset need many different sizes. URLs are signed, so visitors cannot ask for others.

= What about the sizes WordPress creates on disk? =

They are still created, and simply not used. To save space, turn on "Sizes on disk" in the Images
tab: new uploads get only the thumbnail and medium sizes. Before you stop using Tiamat, run
`wp media regenerate --only-missing` to create the others.

With that option on, a size that crops the image may show the whole image inside Elementor widgets.

= My uploads folder is in S3 =

Point Tiamat at the same bucket. The plugin does not need the files on the server.

= Does it work with multisite? =

Yes. Each site has its own settings. When one source holds the uploads of the whole network, use the
third choice in "What Tiamat reads" to give the path of each site.

== For developers ==

`tiamat_url( $url, $options, $format )` returns the Tiamat URL of an image, with any Tiamat options:

`echo esc_url( tiamat_url( $url, [ 'rs:fill:400:400', 'g:face' ] ) );`

`tiamat_attachment_url( $id, $size )` does the same for an attachment. Both return the original URL
when Tiamat is not available.

Filters:

* `tiamat_mode`: how much of the current page is converted
* `tiamat_skip_image`: leaves an attachment alone
* `tiamat_options`: options of each URL
* `tiamat_url`: the final URL
* `tiamat_source_path`, `tiamat_source_hosts`: how site URLs map to the source
* `tiamat_srcset_widths`: widths offered in srcset
* `tiamat_page_builder`, `tiamat_is_editing`: support for other page builders

After changing a file yourself, call `do_action( 'tiamat_image_changed', $attachment_id )`.

WP-CLI: `wp tiamat status`, `test`, `url`, `bump` and `mode`.

== Changelog ==

= 1.0.1 =
* Release package published to the ClassicPress Directory as well as WordPress.org.

= 1.0.0 =
* First release.
