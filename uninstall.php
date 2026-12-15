<?php
/**
 * Removes the plugin data, only when the setting asks for it.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes the data of the current site.
 */
function tiamat_uninstall_site(): void {
	$settings = get_option( 'tiamat_settings', [] );

	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	foreach ( [ 'tiamat_settings', 'tiamat_secrets', 'tiamat_state', 'tiamat_versions' ] as $option ) {
		delete_option( $option );
	}

	delete_post_meta_by_key( '_tiamat_mode' );

	$uploads = wp_get_upload_dir();
	$dir     = $uploads['basedir'] . '/tiamat/css';

	foreach ( (array) glob( $dir . '/*.css' ) as $file ) {
		wp_delete_file( (string) $file );
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- only our own directories, and only when empty.
	if ( is_dir( $dir ) ) {
		@rmdir( $dir );
		@rmdir( dirname( $dir ) );
	}
	// phpcs:enable
}

if ( is_multisite() ) {
	$tiamat_sites = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);

	foreach ( $tiamat_sites as $tiamat_site ) {
		switch_to_blog( (int) $tiamat_site );
		tiamat_uninstall_site();
		restore_current_blog();
	}
} else {
	tiamat_uninstall_site();
}
