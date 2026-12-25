<?php
/**
 * Stamps new uploads.
 *
 * The `wp_handle_upload` filter runs for Media Library uploads, block editor
 * uploads, REST uploads (file and raw body) and sideloads, after the file has
 * been moved into the uploads folder and before WordPress creates the
 * attachment, the "-scaled" copy and the sub-sizes. Stamping the original
 * there means every size is made from the stamped file.
 *
 * Sideloads other than REST and XML-RPC uploads (images that plugins and
 * the editor's free photo sources copy in from elsewhere) are left alone
 * unless the "imported images" setting is on: they may be other people's
 * photos. The same goes for the two block editor paths that bring in other
 * people's images through POST /wp/v2/media: the inserter's Openverse tab
 * (a normal file upload, recognised by the licence caption the editor sends
 * with it) and "Upload to Media Library" for an external image (a `url`
 * the server fetches).
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Upload hooks.
 */
class Stamp_My_Photos_Uploads {

	/**
	 * Files stamped in this request: normalised path => stamp info.
	 *
	 * @var array<string, array>
	 */
	private static $stamped = array();

	/**
	 * Attachments of files that were stamped in this request.
	 *
	 * @var array<int, bool>
	 */
	private static $fresh = array();

	/**
	 * Clean copies made in this request that no attachment has yet.
	 *
	 * @var array<string, bool>
	 */
	private static $copies = array();

	/**
	 * The upload that is being drawn on: its path and that of its clean copy.
	 *
	 * @var string[]|null
	 */
	private static $drawing = null;

	const UNFINISHED = 'stamp_my_photos_upload_';

	/**
	 * Whether the current REST request is a client-side sub-size sideload.
	 *
	 * @var bool
	 */
	private static $subsize_sideload = false;

	/**
	 * Whether the current request is a REST upload to /wp/v2/media.
	 *
	 * @var bool
	 */
	private static $rest_media = false;

	/**
	 * Whether the current REST upload brings in someone else's image
	 * (Openverse inserter, external image URL).
	 *
	 * @var bool
	 */
	private static $foreign = false;

	/**
	 * The REST request the flags above belong to.
	 *
	 * @var WP_REST_Request|null
	 */
	private static $flagged_request = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'wp_handle_upload', array( __CLASS__, 'handle_upload' ), 20, 2 );
		add_action( 'add_attachment', array( __CLASS__, 'mark_attachment' ) );
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'mark_from_metadata' ), 5, 3 );
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'note_files' ), PHP_INT_MAX, 2 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'watch_rest_route' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'forget_rest_route' ), 10, 3 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_stale_editor_routes' ), 100 );
		add_filter( 'wp_update_attachment_metadata', array( __CLASS__, 'mark_edited_copy' ), 5, 2 );
		add_filter( 'wp_ajax_cropped_attachment_id', array( __CLASS__, 'mark_cropped_copy' ) );
		// WordPress's own daily clean-up, and any look at the dashboard.
		add_action( 'admin_init', array( __CLASS__, 'drop_dead_uploads' ) );
		add_action( 'wp_scheduled_delete', array( __CLASS__, 'drop_dead_uploads' ) );

		/*
		 * WordPress 7.1 can make image sub-sizes in the browser (block editor,
		 * secure sites). Those would be cut from the clean original before the
		 * server stamps it, so keep image processing on the server while new
		 * uploads are being watermarked.
		 */
		add_filter( 'wp_client_side_media_processing_enabled', array( __CLASS__, 'client_side_processing' ), 20 );
	}

	/**
	 * Turns off browser-side image processing while auto-stamping is on.
	 *
	 * @param bool $enabled Enabled.
	 * @return bool
	 */
	public static function client_side_processing( $enabled ) {
		$settings = Stamp_My_Photos_Settings::get();
		return empty( $settings['auto'] ) ? $enabled : false;
	}

	/**
	 * Whether WordPress would process images in the browser if this plugin
	 * did not turn it off.
	 *
	 * @return bool
	 */
	private static function core_wants_client_side() {
		if ( ! function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
			return false;
		}
		$priority = has_filter( 'wp_client_side_media_processing_enabled', array( __CLASS__, 'client_side_processing' ) );
		if ( false !== $priority ) {
			remove_filter( 'wp_client_side_media_processing_enabled', array( __CLASS__, 'client_side_processing' ), $priority );
		}
		$enabled = wp_is_client_side_media_processing_enabled();
		if ( false !== $priority ) {
			add_filter( 'wp_client_side_media_processing_enabled', array( __CLASS__, 'client_side_processing' ), $priority );
		}
		return $enabled;
	}

	/**
	 * Notes what kind of REST media request is running: a sub-size upload
	 * for an existing image (not stamped again on its own), an upload to
	 * /wp/v2/media (the owner's own), or one that brings in someone else's
	 * image. Also makes the server build the image sizes for uploads from
	 * editor tabs that still process images in the browser.
	 *
	 * @param mixed           $response Response.
	 * @param array           $handler  Handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function watch_rest_route( $response, $handler, $request ) {
		if ( ! $request instanceof WP_REST_Request ) {
			return $response;
		}
		$route = $request->get_route();
		if ( preg_match( '#^/wp/v2/media/\d+/sideload/?$#', $route ) ) {
			self::reset_flags( $request );
			self::$subsize_sideload = true;
		} elseif ( 'POST' === $request->get_method() && preg_match( '#^/wp/v2/media/?$#', $route ) ) {
			self::reset_flags( $request );
			self::$rest_media = true;
			self::$foreign    = self::is_foreign_request( $request );

			/*
			 * An editor tab opened before auto-stamping was turned on still
			 * makes the image sizes in the browser: it asks the server to
			 * skip them (generate_sub_sizes=false) and would then send sizes
			 * cut from the clean original. Make them here, from the stamped
			 * file, so the tab has nothing left to send.
			 */
			$settings = Stamp_My_Photos_Settings::get();
			if ( ! empty( $settings['auto'] ) && false === $request->get_param( 'generate_sub_sizes' ) ) {
				$request->set_param( 'generate_sub_sizes', true );
			}
		}
		return $response;
	}

	/**
	 * Clears the request flags once the request that set them has run, so
	 * a later upload in the same PHP process (WP-CLI, tests) starts clean.
	 *
	 * @param mixed           $response Response.
	 * @param array           $handler  Handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function forget_rest_route( $response, $handler, $request ) {
		if ( null !== self::$flagged_request && $request === self::$flagged_request ) {
			self::reset_flags( null );
		}
		return $response;
	}

	/**
	 * Resets the per-request flags.
	 *
	 * @param WP_REST_Request|null $request Request the next flags belong to.
	 */
	private static function reset_flags( $request ) {
		self::$subsize_sideload = false;
		self::$rest_media       = false;
		self::$foreign          = false;
		self::$flagged_request  = $request;
	}

	/**
	 * Whether a POST to /wp/v2/media brings in someone else's image.
	 *
	 * - A `url` makes the server fetch an image from another site (the image
	 *   block's "Upload to Media Library" for an external image).
	 * - The block inserter's Openverse tab fetches the photo in the browser
	 *   and uploads it as a normal file, with the credit as the caption. The
	 *   editor links the licence as "<licence url>?ref=openverse"; a link to
	 *   a Creative Commons licence or public domain mark counts as well.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function is_foreign_request( $request ) {
		$url = $request->get_param( 'url' );
		if ( is_string( $url ) && '' !== trim( $url ) ) {
			return true;
		}
		$caption = $request->get_param( 'caption' );
		if ( is_array( $caption ) ) {
			$caption = isset( $caption['raw'] ) ? $caption['raw'] : '';
		}
		if ( ! is_string( $caption ) || '' === $caption ) {
			return false;
		}
		$caption = html_entity_decode( $caption, ENT_QUOTES, 'UTF-8' );
		return false !== stripos( $caption, '?ref=openverse' )
			|| (bool) preg_match( '#creativecommons\.org/(?:licenses|publicdomain)/#i', $caption );
	}

	/**
	 * Keeps editor tabs that were opened before auto-stamping was turned on
	 * working.
	 *
	 * WordPress registers /wp/v2/media/{id}/sideload and /finalize only while
	 * browser-side image processing is on, but such a tab still calls them
	 * after each upload; a 404 there makes the editor report the upload as
	 * failed and delete it. The server has already built every size from the
	 * stamped file (see watch_rest_route()), so these stand-ins accept the
	 * calls without storing anything: a file sent to /sideload is discarded,
	 * never added to the image, so nothing cut from the clean original can be
	 * published. /finalize returns the attachment as it is.
	 */
	public static function register_stale_editor_routes() {
		$settings = Stamp_My_Photos_Settings::get();
		// Only when this plugin is why WordPress left the routes out.
		if ( empty( $settings['auto'] ) || ! class_exists( 'WP_REST_Attachments_Controller' )
			|| ! self::core_wants_client_side() || wp_is_client_side_media_processing_enabled() ) {
			return;
		}
		$args = array(
			'id' => array(
				'type' => 'integer',
			),
		);
		register_rest_route(
			'wp/v2',
			'/media/(?P<id>[\d]+)/sideload',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'stale_sideload' ),
				'permission_callback' => array( __CLASS__, 'stale_permission' ),
				'args'                => $args,
			)
		);
		register_rest_route(
			'wp/v2',
			'/media/(?P<id>[\d]+)/finalize',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'stale_finalize' ),
				'permission_callback' => array( __CLASS__, 'stale_permission' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Permission check for the stand-in routes: the user may upload files and
	 * edit this attachment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function stale_permission( $request ) {
		$id = (int) $request['id'];
		if ( 'attachment' !== get_post_type( $id ) ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'stamp-my-photos' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'rest_cannot_edit', __( 'Sorry, you are not allowed to edit this image.', 'stamp-my-photos' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Stand-in /sideload: discards the file the tab made in the browser.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function stale_sideload( $request ) {
		return rest_ensure_response(
			array(
				'image_size' => $request->get_param( 'image_size' ),
				'skipped'    => true,
			)
		);
	}

	/**
	 * Stand-in /finalize: returns the attachment as the server made it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function stale_finalize( $request ) {
		$controller = new WP_REST_Attachments_Controller( 'attachment' );
		$read       = new WP_REST_Request( 'GET', '/wp/v2/media/' . (int) $request['id'] );
		$read->set_param( 'context', 'edit' );
		if ( isset( $request['_fields'] ) ) {
			$read->set_param( '_fields', $request['_fields'] );
		}
		return $controller->prepare_item_for_response( get_post( (int) $request['id'] ), $read );
	}

	/**
	 * Whether a file name asks for no watermark: "nowm", "no-watermark" or
	 * "nowatermark" as a word of its own in the name ("beach-nowm.jpg",
	 * "nowm_beach.jpg", "beach-nowm-1.jpg"), not inside another word
	 * ("snowman.jpg", "snowmelt.jpg").
	 *
	 * @param string $name File name or path.
	 * @return bool
	 */
	public static function opted_out( $name ) {
		$stem = strtolower( pathinfo( wp_basename( $name ), PATHINFO_FILENAME ) );
		return (bool) preg_match( '/(?:^|[^a-z0-9])(?:nowm|no-?watermark)(?:[^a-z0-9]|$)/', $stem );
	}

	/**
	 * Why an upload would be skipped, or '' when it should be stamped.
	 *
	 * @param string $file     Path.
	 * @param string $name     Original or stored file name.
	 * @param array  $settings Settings.
	 * @return string Reason code.
	 */
	public static function skip_reason( $file, $name, array $settings ) {
		if ( self::opted_out( $name ) ) {
			return 'opt-out';
		}
		$mime = wp_get_image_mime( $file );
		if ( ! in_array( $mime, Stamp_My_Photos_Stamper::mime_types(), true ) ) {
			return 'type';
		}
		// Only the first frame of an animation would get the mark.
		if ( 'image/webp' === $mime && Stamp_My_Photos_Jpeg::is_animated_webp( $file ) ) {
			return 'type';
		}
		$size = wp_getimagesize( $file );
		if ( ! $size || max( (int) $size[0], (int) $size[1] ) < (int) $settings['min_size'] ) {
			return 'small';
		}
		if ( Stamp_My_Photos_Jpeg::has_marker( $file ) ) {
			return 'already';
		}
		return '';
	}

	/**
	 * Stamps an uploaded file in place.
	 *
	 * @param array  $upload  { file, url, type } or { error }.
	 * @param string $context 'upload' or 'sideload'.
	 * @return array
	 */
	public static function handle_upload( $upload, $context = 'upload' ) {
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
			return $upload;
		}
		$settings = Stamp_My_Photos_Settings::get();
		if ( empty( $settings['auto'] ) || self::$subsize_sideload ) {
			return $upload;
		}
		// Of the sideloads, REST raw-body uploads and XML-RPC uploads are the
		// owner's own; anything else (importers, free photo sources, Openverse
		// and external image URLs sent through REST) only when asked.
		if ( self::$foreign ) {
			$own = false;
		} elseif ( 'sideload' === $context ) {
			$own = self::$rest_media || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
		} else {
			// Visitors also send photos, through the review, contact or avatar
			// form of another plugin.
			$own = current_user_can( 'upload_files' );
		}
		if ( ! $own && empty( $settings['sideloads'] ) ) {
			return $upload;
		}

		// A photo sold as a WooCommerce download has to reach the buyer clean.
		$stamp = false === strpos( wp_normalize_path( $upload['file'] ), '/woocommerce_uploads/' );

		/**
		 * Filters whether a new upload is watermarked.
		 *
		 * @param bool   $stamp   Whether to stamp. False for a file that
		 *                        WooCommerce sells as a download.
		 * @param array  $upload  Upload data.
		 * @param string $context 'upload' or 'sideload'.
		 */
		if ( ! apply_filters( 'stamp_my_photos_stamp_upload', $stamp, $upload, $context ) ) {
			return $upload;
		}

		$file = $upload['file'];
		if ( '' !== self::skip_reason( $file, $file, $settings ) ) {
			return $upload;
		}

		// Read camera data before the pixels change; used for the date and
		// handed back to WordPress if an editor drops any of it.
		if ( ! function_exists( 'wp_read_image_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$meta = wp_read_image_metadata( $file );
		$date = Stamp_My_Photos_Stamper::photo_date( is_array( $meta ) ? $meta : array(), $file );

		self::drop_dead_uploads();
		if ( ! has_action( 'shutdown', array( __CLASS__, 'clean_up' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'clean_up' ) );
		}
		$clean = '';
		if ( ! empty( $settings['keep_clean'] ) ) {
			$clean = Stamp_My_Photos_Clean::keep( $file );
			if ( is_wp_error( $clean ) ) {
				Stamp_My_Photos_Log::add( $clean->get_error_message(), $file );
				$clean = '';
			} else {
				self::$copies[ $clean ] = true;
			}
		}

		// If the request dies while it draws (memory, time limit), WordPress
		// never adds the photo to the Media Library, but the unmarked file is
		// at its public address already. The note is for a request that is
		// killed and cannot even clean up after itself.
		self::$drawing = array( $file, $clean );
		$note          = self::UNFINISHED . md5( $file );
		add_option( $note, array( time(), self::relative( $file ), $clean ), '', false );

		$result = Stamp_My_Photos_Stamper::stamp_file(
			$file,
			$file,
			array(
				'settings' => $settings,
				'date'     => $date,
			)
		);

		self::$drawing = null;
		delete_option( $note );
		if ( is_wp_error( $result ) ) {
			Stamp_My_Photos_Log::add( $result->get_error_message(), $file );
			return $upload;
		}
		if ( is_array( $meta ) ) {
			Stamp_My_Photos_Stamper::stash_meta( $file, $meta );
		}
		$result['look']                              = Stamp_My_Photos_Settings::look( $settings );
		$result['clean']                             = $clean;
		self::$stamped[ wp_normalize_path( $file ) ] = $result;
		return $upload;
	}

	/**
	 * At the end of the request: deletes an upload that was not finished, and
	 * clean copies of uploads that never became an attachment (a plugin may
	 * only use WordPress to receive a file): nothing would ever use them.
	 */
	public static function clean_up() {
		if ( self::$drawing ) {
			self::drop_upload( self::relative( self::$drawing[0] ), self::$drawing[1] );
			delete_option( self::UNFINISHED . md5( self::$drawing[0] ) );
			self::$drawing = null;
		}
		foreach ( array_keys( self::$copies ) as $clean ) {
			Stamp_My_Photos_Clean::delete( $clean );
		}
		self::$copies = array();
	}

	/**
	 * Deletes what uploads left behind that were killed while the watermark
	 * was drawn, ten minutes ago or more.
	 */
	public static function drop_dead_uploads() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::UNFINISHED ) . '%' ) ) as $note ) {
			$dead = get_option( $note );
			if ( ! is_array( $dead ) || (int) $dead[0] < time() - 10 * MINUTE_IN_SECONDS ) {
				if ( is_array( $dead ) ) {
					self::drop_upload( $dead[1], $dead[2] );
				}
				delete_option( $note );
			}
		}
	}

	/**
	 * Deletes the files of an upload that did not get as far as the Media
	 * Library.
	 *
	 * @param string $rel   Uploaded file, relative to the uploads folder.
	 * @param string $clean Its clean copy, or ''.
	 */
	private static function drop_upload( $rel, $clean ) {
		if ( '' !== $clean ) {
			Stamp_My_Photos_Clean::delete( $clean );
			unset( self::$copies[ $clean ] );
		}
		$uploads = wp_get_upload_dir();
		$path    = path_join( $uploads['basedir'], $rel );
		if ( '' === $rel || ! is_file( $path ) || Stamp_My_Photos_Jpeg::has_marker( $path ) ) {
			return;
		}
		if ( Stamp_My_Photos_Ondemand::owned_elsewhere( 0, array( $rel ) ) ) {
			return; // Another plugin put it over the file of an existing image.
		}
		wp_delete_file( $path );
		Stamp_My_Photos_Log::add( __( 'The upload stopped while the watermark was drawn, and its file was deleted. Upload the photo again. If it happens each time, the photo is too large for this server.', 'stamp-my-photos' ), $path );
	}

	/**
	 * A path relative to the uploads folder, or '' when it is elsewhere.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private static function relative( $path ) {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$path    = wp_normalize_path( $path );
		return 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : '';
	}

	/**
	 * Notes an image that the block editor's crop and rotate tools made from
	 * a watermarked one: WordPress saves it as a new attachment, and the new
	 * file has the mark in its pixels but not this plugin's marker.
	 *
	 * @param array $data          Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public static function mark_edited_copy( $data, $attachment_id ) {
		if ( is_array( $data ) && ! empty( $data['parent_image']['attachment_id'] ) ) {
			// Only when WordPress first notes the parent: that one may be
			// watermarked later, and this data saved again.
			$stored = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
			if ( empty( $stored['parent_image'] ) ) {
				self::mark_copy( (int) $attachment_id, (int) $data['parent_image']['attachment_id'] );
			}
		}
		return $data;
	}

	/**
	 * The same for core's "crop image" dialog (headers and logos).
	 *
	 * @param int $attachment_id New attachment ID.
	 * @return int
	 */
	public static function mark_cropped_copy( $attachment_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- core checked the nonce for this ID before it cropped the image.
		$parent = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( $parent && $parent !== (int) $attachment_id ) {
			self::mark_copy( (int) $attachment_id, $parent );
		}
		return $attachment_id;
	}

	/**
	 * Records that an image was made from a watermarked one.
	 *
	 * @param int $id   New attachment ID.
	 * @param int $from Attachment it was made from.
	 */
	private static function mark_copy( $id, $from ) {
		if ( get_post_meta( $id, Stamp_My_Photos_Ondemand::META, true ) || get_post_meta( $id, Stamp_My_Photos_Ondemand::DERIVED, true ) ) {
			return;
		}
		$file = get_attached_file( $from, true );
		if ( get_post_meta( $from, Stamp_My_Photos_Ondemand::META, true )
			|| get_post_meta( $from, Stamp_My_Photos_Ondemand::DERIVED, true )
			|| ( $file && Stamp_My_Photos_Jpeg::has_marker( $file ) ) ) {
			update_post_meta( $id, Stamp_My_Photos_Ondemand::DERIVED, 1 );
		}
	}

	/**
	 * Records the stamp on the new attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function mark_attachment( $attachment_id ) {
		$file = get_attached_file( $attachment_id, true );
		if ( $file ) {
			self::maybe_mark( $attachment_id, $file );
		}
	}

	/**
	 * Fallback: records the stamp when metadata is generated.
	 *
	 * @param array  $metadata      Metadata.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       Context.
	 * @return array
	 */
	public static function mark_from_metadata( $metadata, $attachment_id, $context = 'create' ) {
		if ( 'create' === $context && is_array( $metadata ) && ! get_post_meta( $attachment_id, '_stamp_my_photos', true ) ) {
			$original = wp_get_original_image_path( $attachment_id, true );
			if ( $original ) {
				self::maybe_mark( $attachment_id, $original );
			}
		}
		return $metadata;
	}

	/**
	 * At the very end, after image optimisers: notes the files that WordPress
	 * made of a stamped upload.
	 *
	 * @param array $metadata      Metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public static function note_files( $metadata, $attachment_id ) {
		if ( is_array( $metadata ) ) {
			Stamp_My_Photos_Ondemand::note_files( (int) $attachment_id, $metadata, isset( self::$fresh[ (int) $attachment_id ] ) );
			unset( self::$fresh[ (int) $attachment_id ] ); // The next time, the file can be another one.
		}
		return $metadata;
	}

	/**
	 * Whether a file has a stamp from this request that no attachment has a
	 * note about yet.
	 *
	 * @param string $file File path.
	 * @return bool
	 */
	public static function is_new_stamp( $file ) {
		return in_array( Stamp_My_Photos_Jpeg::stamp_id( $file ), array_column( self::$stamped, 'id' ), true );
	}

	/**
	 * Writes the post meta of an image whose file was replaced, if this
	 * request stamped the new file. It may have been moved since then.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file          File path.
	 */
	public static function mark_replacement( $attachment_id, $file ) {
		$stamp = '' !== $file ? Stamp_My_Photos_Jpeg::stamp_id( $file ) : '';
		foreach ( '' !== $stamp ? self::$stamped : array() as $key => $info ) {
			if ( isset( $info['id'] ) && $info['id'] === $stamp ) {
				unset( self::$stamped[ $key ] );
				self::$stamped[ wp_normalize_path( $file ) ] = $info;
				self::maybe_mark( $attachment_id, $file );
				return;
			}
		}
	}

	/**
	 * Writes the post meta if this request stamped the file.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file          File path.
	 */
	private static function maybe_mark( $attachment_id, $file ) {
		$key = wp_normalize_path( $file );
		if ( ! isset( self::$stamped[ $key ] ) || get_post_meta( $attachment_id, '_stamp_my_photos', true ) ) {
			return;
		}
		$info = self::$stamped[ $key ];
		// The way back first, then the note that there is a watermark.
		if ( ! empty( $info['clean'] ) ) {
			Stamp_My_Photos_Clean::attach( $attachment_id, $info['clean'] );
			unset( self::$copies[ $info['clean'] ] );
		}
		update_post_meta(
			$attachment_id,
			'_stamp_my_photos',
			array(
				'style'   => $info['style'],
				'version' => STAMP_MY_PHOTOS_DESIGN_VERSION,
				'time'    => time(),
				'mode'    => 'upload',
				'tone'    => $info['tone'],
				'engine'  => $info['engine'],
				'logo'    => ! empty( $info['logo'] ),
				'look'    => $info['look'],
				'files'   => Stamp_My_Photos_Ondemand::fingerprints( array( $file ) ),
			) + Stamp_My_Photos_Stamper::identity( $info )
		);
		self::$fresh[ (int) $attachment_id ] = true;
		// A translation plugin may add another attachment for this file at once:
		// the record belongs to the first.
		unset( self::$stamped[ $key ] );
	}
}
