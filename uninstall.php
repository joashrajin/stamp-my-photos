<?php
/**
 * Uninstall: removes the plugin's options only. Images, their files, the
 * clean copies (uploads/stamp-my-photos) and the per-image watermark records
 * are never touched, so watermarked photos stay as they are, and their mark
 * can still be changed or removed if the plugin is installed again.
 *
 * @package StampMyPhotos
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes the plugin's options on the current site.
 */
function stamp_my_photos_uninstall_site() {
	global $wpdb;
	delete_option( 'stamp_my_photos_settings' );
	delete_option( 'stamp_my_photos_log' );
	delete_option( 'stamp_my_photos_known_markers' );
	delete_transient( 'stamp_my_photos_welcome' );
	foreach ( array( 'stamp_my_photos_tidy', 'stamp_my_photos_refresh', 'stamp_my_photos_clear_caches' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
	// Locks and notes that an interrupted run or upload left.
	foreach ( array( 'stamp_my_photos_lock_', 'stamp_my_photos_upload_' ) as $prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $stamp_my_photos_site ) {
		switch_to_blog( (int) $stamp_my_photos_site );
		stamp_my_photos_uninstall_site();
		restore_current_blog();
	}
} else {
	stamp_my_photos_uninstall_site();
}
