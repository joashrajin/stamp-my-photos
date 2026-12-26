<?php
/**
 * The private folder for clean files.
 *
 * A new upload is stamped in place, so nothing unmarked is ever at a public
 * address. To let the owner change or remove the mark later, the clean
 * original is first copied to a folder of its own under a random name that
 * appears nowhere on the site. The clean files of a photo that was stamped
 * from the Media Library are moved to the same folder. Apache is told to
 * refuse the folder; on other servers the name (32 random characters) is the
 * protection.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Clean copies.
 */
class Stamp_My_Photos_Clean {

	const META   = '_stamp_my_photos_clean';
	const FOLDER = 'stamp-my-photos';

	/**
	 * Files that can be in the folder, by extension. An image can have clean
	 * files of other types than the ones that are stamped: WordPress makes a
	 * JPEG of a HEIC photo and keeps the HEIC.
	 */
	const TYPES = 'jpe?g|jpe|webp|png|avif|hei[cf]s?|jxl|gif|bmp|tiff?';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'delete_attachment', array( __CLASS__, 'forget' ) );
	}

	/**
	 * Copies a file to the private folder.
	 *
	 * @param string $file Path of the clean file.
	 * @return string|WP_Error Path relative to the uploads folder.
	 */
	public static function keep( $file ) {
		$error = new WP_Error( 'stamp_my_photos_clean', __( 'A clean copy of this photo could not be kept, so its watermark cannot be changed later.', 'stamp-my-photos' ) );
		$types = array(
			'image/jpeg' => 'jpg',
			'image/webp' => 'webp',
		);
		$mime  = wp_get_image_mime( $file );
		if ( ! isset( $types[ $mime ] ) || ! self::folder() ) {
			return $error;
		}
		$uploads = wp_get_upload_dir();
		$rel     = self::FOLDER . '/' . strtolower( wp_generate_password( 32, false ) ) . '.' . $types[ $mime ];
		$path    = path_join( $uploads['basedir'], $rel );
		if ( ! @copy( $file, $path ) || filesize( $file ) !== filesize( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported below.
			self::delete( $rel );
			return $error;
		}
		return $rel;
	}

	/**
	 * A new name in the private folder for a file that is to be moved there.
	 *
	 * @param string $file File name or path.
	 * @return string Path relative to the uploads folder, or '' when the file is
	 *                not an image or the folder cannot be used.
	 */
	public static function new_name( $file ) {
		$rel = self::FOLDER . '/' . strtolower( wp_generate_password( 32, false ) ) . '.' . strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		return self::valid( $rel ) && self::folder() ? $rel : '';
	}

	/**
	 * Makes the folder, closed to visitors where the server allows it.
	 *
	 * @return bool Whether it can be written to.
	 */
	private static function folder() {
		$uploads = wp_get_upload_dir();
		$dir     = path_join( $uploads['basedir'], self::FOLDER );
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			return false;
		}
		$files = array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		return true;
	}

	/**
	 * Records the clean copy of an attachment.
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $rel Path from keep().
	 */
	public static function attach( $id, $rel ) {
		if ( self::valid( $rel ) ) {
			update_post_meta( $id, self::META, $rel );
		}
	}

	/**
	 * Path of an attachment's clean copy.
	 *
	 * @param int $id Attachment ID.
	 * @return string Absolute path, or '' when there is none.
	 */
	public static function path( $id ) {
		$rel = get_post_meta( $id, self::META, true );
		if ( ! self::valid( $rel ) ) {
			return '';
		}
		$uploads = wp_get_upload_dir();
		$path    = path_join( $uploads['basedir'], $rel );
		return is_file( $path ) ? $path : '';
	}

	/**
	 * Deletes an attachment's clean copy and its record. A copy that another
	 * attachment records too (translation plugins duplicate attachments with
	 * all their data) stays.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function forget( $id ) {
		global $wpdb;
		$rel = get_post_meta( $id, self::META, true );
		if ( ! self::valid( $rel ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$shared = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id <> %d LIMIT 1", self::META, $rel, $id ) );
		if ( ! $shared ) {
			self::delete( $rel );
		}
		delete_post_meta( $id, self::META );
	}

	/**
	 * Deletes a clean copy that no attachment records.
	 *
	 * @param string $rel Path from keep().
	 */
	public static function delete( $rel ) {
		if ( ! self::valid( $rel ) ) {
			return;
		}
		$uploads = wp_get_upload_dir();
		$path    = path_join( $uploads['basedir'], $rel );
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Takes the names of private files out of a message. An image library
	 * names the file it could not read, and the name is all that protects a
	 * file on servers that ignore .htaccess.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function hide( $text ) {
		return (string) preg_replace( '#[^\s\'"`]*' . self::FOLDER . '[\\\\/]+[a-z0-9]{32}\.[a-z0-9]+#', __( '(clean copy)', 'stamp-my-photos' ), (string) $text );
	}

	/**
	 * Whether a recorded path is one that this class makes, and nothing else.
	 *
	 * @param mixed $rel Path.
	 * @return bool
	 */
	public static function valid( $rel ) {
		return is_string( $rel ) && (bool) preg_match( '#\A' . self::FOLDER . '/[a-z0-9]{32}\.(?:' . self::TYPES . ')\z#', $rel );
	}
}
