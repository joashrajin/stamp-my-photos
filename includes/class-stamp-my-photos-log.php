<?php
/**
 * Small problem log: PHP error log plus the last few entries in an option,
 * so they can be shown on the settings screen.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Logs problems without ever interrupting an upload.
 */
class Stamp_My_Photos_Log {

	const OPTION = 'stamp_my_photos_log';
	const KEEP   = 100;

	/**
	 * Records a problem.
	 *
	 * @param string $message Plain-text message.
	 * @param string $file    Optional file the message is about.
	 */
	public static function add( $message, $file = '' ) {
		$line = Stamp_My_Photos_Clean::hide( $file ? $message . ' [' . wp_basename( $file ) . ']' : $message );

		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( 'stamp_my_photos: ' . $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		$entries = get_option( self::OPTION, array() );
		if ( ! is_array( $entries ) ) {
			$entries = array();
		}
		array_unshift(
			$entries,
			array(
				'time'    => time(),
				'message' => $line,
			)
		);
		update_option( self::OPTION, array_slice( $entries, 0, self::KEEP ), false );
	}

	/**
	 * Returns the stored entries, newest first.
	 *
	 * @return array<int, array{time:int, message:string}>
	 */
	public static function entries() {
		$entries = get_option( self::OPTION, array() );
		return is_array( $entries ) ? $entries : array();
	}

	/**
	 * Clears the stored entries.
	 */
	public static function clear() {
		delete_option( self::OPTION );
	}
}
