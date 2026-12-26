<?php
/**
 * Plugin Name:       Stamp My Photos
 * Plugin URI:        https://github.com/joashrajin/stamp-my-photos
 * Description:       Puts your own logo or text on your photos: on every new upload, or on photos already in the Media Library, with a way back to the clean files.
 * Version:           1.0.1
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            joashrajin
 * Author URI:        https://profiles.wordpress.org/joashrajin/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       stamp-my-photos
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

define( 'STAMP_MY_PHOTOS_VERSION', '1.0.1' );
define( 'STAMP_MY_PHOTOS_FILE', __FILE__ );
define( 'STAMP_MY_PHOTOS_DIR', plugin_dir_path( __FILE__ ) );
define( 'STAMP_MY_PHOTOS_URL', plugin_dir_url( __FILE__ ) );

/*
 * Version of the stamp design. It is stored with every stamped attachment so
 * a later design change can tell old stamps from new ones.
 */
define( 'STAMP_MY_PHOTOS_DESIGN_VERSION', 1 );

require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-log.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-settings.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-jpeg.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-font.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-raster.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-renderer.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-stamper.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-clean.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-uploads.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-ondemand.php';
require_once STAMP_MY_PHOTOS_DIR . 'includes/class-stamp-my-photos-admin.php';

/**
 * Boots the plugin once all plugins are loaded.
 */
function stamp_my_photos_boot() {
	Stamp_My_Photos_Settings::init();
	Stamp_My_Photos_Clean::init();
	Stamp_My_Photos_Uploads::init();
	Stamp_My_Photos_Ondemand::init();
	Stamp_My_Photos_Admin::init();
}
add_action( 'plugins_loaded', 'stamp_my_photos_boot' );

register_activation_hook( __FILE__, array( 'Stamp_My_Photos_Settings', 'activated' ) );
register_deactivation_hook( __FILE__, array( 'Stamp_My_Photos_Ondemand', 'deactivated' ) );

/**
 * Adds a Settings link on the Plugins screen.
 *
 * @param string[] $links Existing action links.
 * @return string[]
 */
function stamp_my_photos_action_links( $links ) {
	$url = Stamp_My_Photos_Settings::url();
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'stamp-my-photos' ) . '</a>' );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'stamp_my_photos_action_links' );
