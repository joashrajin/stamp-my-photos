<?php
/**
 * Watermarks images already in the Media Library, and removes it again.
 *
 * Files are never overwritten in place: Jetpack's image CDN (i0.wp.com) and
 * browsers cache by URL for a long time, so a changed file at the same
 * address could keep showing the clean version. Like core's image editor,
 * this writes a new set of files ("photo-wm1a2b3c.jpg" and its sizes),
 * points the attachment at them, keeps the old set as a backup and swaps the
 * old URLs for the new ones in the posts that use the image.
 *
 * Safety:
 * - One run per image at a time (an atomic lock row in the options table).
 * - The backup record is written, marked "pending", before the attachment
 *   changes. If the request dies part way (memory, time limit, a crash in
 *   core's size generation), a shutdown handler puts everything back; if
 *   even that cannot run, "Remove watermark" finishes the undo later.
 * - Each post's exact replacements are recorded, so Remove gives back the
 *   content exactly as it was.
 * - Old files with a watermark stay for another week: cached pages, feeds and
 *   e-mails still show them. Clean files that the owner wants gone go at once.
 * - Before old files are deleted, the whole site is searched for their names.
 *   What is still in use stays, and goes when the image itself is deleted.
 * - A file that is not as this plugin left it may have been retouched. Then
 *   the owner is asked before it is made again from the clean copy.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * On-demand stamping and restoring.
 */
class Stamp_My_Photos_Ondemand {

	const META        = '_stamp_my_photos';
	const BACKUP      = '_stamp_my_photos_backup';
	const CORE_BACKUP = '_wp_attachment_backup_sizes';
	const DERIVED     = '_stamp_my_photos_derived';
	const LEFT        = '_stamp_my_photos_left';
	const KEPT        = '_stamp_my_photos_kept';
	const LATER       = '_stamp_my_photos_later';
	const LOCK_PREFIX = 'stamp_my_photos_lock_';
	const LOCK_TTL    = 600;

	/**
	 * Tables of other plugins are searched for file names up to this size.
	 */
	const TABLE_MAX = 256 * MB_IN_BYTES;

	/**
	 * Tables, without the prefix, that list or log files but do not use them:
	 * optimisers, SEO indexes, security scans, statistics, activity logs and
	 * queues.
	 */
	const INDEXES = '/^(?:ewwwio_|shortpixel_|smush_|imagify_|ngg_imagify|litespeed_|wpr_|as3cf_|mclean_|blc_|yoast_|rank_math_|aioseo_cache|seopress_|redirection_|jetpack_|actionscheduler_|wf(?:hits|filemods|filechanges|knownfile|issues|pendingissues|livetraffic|logins|crawlers|status)|itsec_|wsal_|simple_history|stream(?:_meta)?$|aryo_|statistics_|slim_|matomo_|burst_|koko_|duplicator_|icl_translat)/i';

	/**
	 * The same for single columns, as "table.column": the image list of All in
	 * One SEO, and the names of files that NextGEN Gallery keeps in a folder
	 * of its own.
	 */
	const INDEX_COLUMNS = '/^(?:aioseo_posts\.images|ngg_pictures\.filename)$/i';

	/**
	 * Events for WP-Cron.
	 */
	const TIDY    = 'stamp_my_photos_tidy';
	const REFRESH = 'stamp_my_photos_refresh';
	const CACHES  = 'stamp_my_photos_clear_caches';

	/**
	 * A post lock older than this many seconds is taken over (a post save
	 * takes well under a second; this only matters after a crash).
	 */
	const POST_LOCK_TTL = 120;

	/**
	 * How long a run waits for another run to finish with a post, in seconds.
	 */
	const POST_LOCK_WAIT = 10;

	/**
	 * Runs in progress in this request, for the shutdown rollback. For each
	 * post changed so far: "b" its content before, "h" the hash of the content
	 * written, "r" the replacements made (new => old).
	 *
	 * @var array<int, array{posts: array<int, array{b:string, h:string, r:array}>}>
	 */
	private static $running = array();

	/**
	 * Attachment locks this request holds, by attachment ID.
	 *
	 * @var array<int, bool>
	 */
	private static $image_locks = array();

	/**
	 * Post locks this request holds, by post ID.
	 *
	 * @var array<int, string>
	 */
	private static $post_locks = array();

	/**
	 * Whether the shutdown handler is registered.
	 *
	 * @var bool
	 */
	private static $shutdown = false;

	/**
	 * The value of each lock this request holds, by option name: the time and
	 * a random part.
	 *
	 * @var array<string, string>
	 */
	private static $tokens = array();

	/**
	 * How often status() finished the work of an earlier run in this request.
	 *
	 * @var int
	 */
	private static $finished = 0;

	/**
	 * Whether the last search for uses of files could not be finished.
	 *
	 * @var bool
	 */
	private static $unsure = false;

	/**
	 * What other_tables() found.
	 *
	 * @var array<string, string[]>|null
	 */
	private static $tables = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		// Before the clean copy goes: it may be handed to another attachment.
		add_action( 'delete_attachment', array( __CLASS__, 'delete_backup_files' ), 5 );
		// The plugin "Enable Media Replace" put another picture in the place of this one.
		add_action( 'enable-media-replace-upload-done', array( __CLASS__, 'after_replace' ), 10, 3 );
		add_filter( 'import_post_meta_key', array( __CLASS__, 'skip_import' ) );
		add_action( self::TIDY, array( __CLASS__, 'tidy' ) );
		add_action( 'wp_scheduled_delete', array( __CLASS__, 'tidy' ) ); // WordPress's own daily clean-up.
		add_action( self::REFRESH, array( __CLASS__, 'refresh_posts' ), 10, 2 );
		add_action( self::CACHES, array( __CLASS__, 'clear_page_caches' ) );
	}

	/**
	 * Takes the plugin's events out of WP-Cron.
	 */
	public static function deactivated() {
		foreach ( array( self::TIDY, self::REFRESH, self::CACHES ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Plans an event, unless it is planned for that time or earlier.
	 *
	 * @param string $hook Event.
	 * @param int    $at   Time.
	 * @param array  $args Arguments.
	 */
	private static function plan( $hook, $at, array $args = array() ) {
		$next = wp_next_scheduled( $hook, $args );
		if ( ! $next || $next > $at ) {
			if ( $next ) {
				wp_unschedule_event( $next, $hook, $args );
			}
			wp_schedule_single_event( $at, $hook, $args );
		}
	}

	/**
	 * Keeps records that name files out of an import with the WordPress
	 * Importer: the files are on the other site, and here the same names may
	 * belong to other photos. The note that an image is watermarked comes along.
	 *
	 * @param string|false $key Meta key.
	 * @return string|false False to leave it out.
	 */
	public static function skip_import( $key ) {
		return in_array( $key, array( self::BACKUP, self::LEFT, self::KEPT, self::LATER, Stamp_My_Photos_Clean::META ), true ) ? false : $key;
	}

	/**
	 * When an attachment is deleted, WordPress removes its current files; this
	 * removes everything else its watermark records name.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function delete_backup_files( $id ) {
		if ( self::hand_over( $id ) ) {
			return;
		}
		$files = self::record_files( $id );
		$keep  = array_merge( self::current_files( $id ), self::owned_elsewhere( $id, $files ) );
		// "photo.webp" next to "photo.jpg" can be a picture of its own.
		$loose = preg_match( '/\.(?:webp|avif)$/i', (string) get_post_meta( $id, '_wp_attached_file', true ) ) ? array() : preg_grep( '/\.(?:webp|avif)$/', array_merge( $files, self::copies_of( $files ) ) );
		// These were deleted once: a file with such a name can be someone else's by now.
		foreach ( self::file_list( $id, self::LATER ) as $entry ) {
			$loose = empty( $entry[2] ) ? $loose : array_merge( $loose, array_diff( $entry[1], self::file_list( $id, self::KEPT ) ) );
		}
		$loose = array_values( array_filter( array_unique( $loose ), array( __CLASS__, 'is_there' ) ) );
		self::delete_set( $files, array_merge( $keep, $loose ? self::in_use( $id, $loose ) : array() ) );
	}

	/**
	 * Whether a file is in the uploads folder.
	 *
	 * @param string $rel File (relative).
	 * @return bool
	 */
	private static function is_there( $rel ) {
		return is_file( path_join( wp_get_upload_dir()['basedir'], $rel ) );
	}

	/**
	 * Every file the watermark records of an attachment name, apart from its
	 * current ones: the clean files, old files that something still used, and
	 * what an interrupted run left behind.
	 *
	 * @param int  $id    Attachment ID.
	 * @param bool $lists Whether to add the lists of old files. Their names may
	 *                    be free, and used again by another photo.
	 * @return string[] Files (relative).
	 */
	private static function record_files( $id, $lists = true ) {
		$files  = $lists ? array_merge( self::file_list( $id, self::LEFT ), self::file_list( $id, self::KEPT ), ...array_column( self::file_list( $id, self::LATER ), 1 ) ) : array();
		$backup = get_post_meta( $id, self::BACKUP, true );
		$backup = is_array( $backup ) ? $backup : array();
		foreach ( array( $backup, isset( $backup['previous'] ) ? $backup['previous'] : null ) as $record ) {
			if ( ! is_array( $record ) || empty( $record['file'] ) ) {
				continue;
			}
			if ( empty( $record['deleted'] ) ) {
				$files = array_merge( $files, array_values( self::clean_set( $record ) ) );
			}
			if ( ! empty( $record['kept'] ) && is_array( $record['kept'] ) ) {
				$files = array_merge( $files, array_values( $record['kept'] ) );
			}
			if ( ! empty( $record['pending'] ) && ! empty( $record['new_file'] ) ) {
				$files = array_merge( $files, self::made_files( $record['new_file'] ) );
			}
			if ( ! empty( $record['removing'] ) && is_array( $record['removing'] ) ) {
				$files = array_merge( $files, array_values( $record['removing']['set'] ), array_values( $record['removing']['extra'] ) );
			}
		}
		return array_values( array_unique( $files ) );
	}

	/**
	 * A list of files stored with an attachment.
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $key LEFT, KEPT or LATER.
	 * @return array Files (relative); for LATER: { time, files, and true if
	 *               they were deleted already and this is another look }.
	 */
	private static function file_list( $id, $key ) {
		$files = get_post_meta( $id, $key, true );
		return is_array( $files ) ? array_values( $files ) : array();
	}

	/**
	 * Stores a list of files with an attachment, or removes an empty one.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string   $key   LEFT or KEPT.
	 * @param string[] $files Files (relative).
	 */
	private static function save_file_list( $id, $key, array $files ) {
		if ( $files ) {
			update_post_meta( $id, $key, wp_slash( array_values( array_unique( $files ) ) ) );
		} else {
			delete_post_meta( $id, $key );
		}
	}

	/**
	 * The files an attachment uses now.
	 *
	 * @param int $id Attachment ID.
	 * @return string[] Files (relative).
	 */
	private static function current_files( $id ) {
		$meta = wp_get_attachment_metadata( $id, true );
		return array_values( self::file_set( is_array( $meta ) ? $meta : array(), (string) get_post_meta( $id, '_wp_attached_file', true ) ) );
	}

	/**
	 * Other attachments with the same file. Translation plugins make one for
	 * each language; the watermark records are on the one that was stamped.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	private static function twins( $id ) {
		global $wpdb;
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( '' === $file ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d", $file, $id ) ) );
	}

	/**
	 * Whether another attachment with the same file has a record of its own.
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $key META or DERIVED.
	 * @return bool
	 */
	private static function twin_has( $id, $key ) {
		foreach ( self::twins( $id ) as $twin ) {
			if ( get_post_meta( $twin, $key, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Passes the watermark records of an attachment that is being deleted to
	 * another one with the same file, if there is one without records.
	 *
	 * @param int $id Attachment ID.
	 * @return bool Whether they were passed on.
	 */
	private static function hand_over( $id ) {
		$keys = array( self::META, self::BACKUP, self::LEFT, self::KEPT, self::LATER, self::DERIVED, Stamp_My_Photos_Clean::META );
		$mine = array();
		foreach ( $keys as $key ) {
			$value = get_post_meta( $id, $key, true );
			if ( $value ) {
				$mine[ $key ] = $value;
			}
		}
		if ( ! $mine ) {
			return false;
		}
		foreach ( self::twins( $id ) as $twin ) {
			foreach ( $keys as $key ) {
				if ( get_post_meta( $twin, $key, true ) ) {
					continue 2;
				}
			}
			foreach ( $mine as $key => $value ) {
				update_post_meta( $twin, $key, wp_slash( $value ) );
				delete_post_meta( $id, $key );
			}
			return true;
		}
		return false;
	}

	/**
	 * After Enable Media Replace put another picture in the place of an image.
	 * If that picture was stamped as it came in, the image gets its record. If
	 * not, the old record stays, and shows that the file has changed.
	 *
	 * @param string $new_url Address of the new file.
	 * @param string $old_url Address of the old file.
	 * @param int    $id      Attachment ID.
	 */
	public static function after_replace( $new_url, $old_url, $id = 0 ) {
		unset( $new_url, $old_url );
		if ( $id && self::lock( (int) $id ) ) {
			$files = self::large_files( (int) $id );
			if ( $files && Stamp_My_Photos_Uploads::is_new_stamp( $files[0] ) ) {
				self::forget( (int) $id );
				Stamp_My_Photos_Uploads::mark_replacement( (int) $id, $files[0] );
				self::note_files( (int) $id, null, true );
			}
			self::unlock( (int) $id );
		}
	}

	/**
	 * Lets go of everything that is known about the watermark of an image:
	 * its file is another picture now.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function forget( $id ) {
		self::let_go( $id, self::record_files( $id ), self::current_files( $id ), array(), 0 );
		foreach ( array( self::META, self::BACKUP, self::DERIVED ) as $key ) {
			delete_post_meta( $id, $key );
		}
		self::finish_deleting( $id );
		Stamp_My_Photos_Clean::forget( $id );
	}

	/**
	 * Every clean file a backup record names, core's own editor backup
	 * included.
	 *
	 * @param array $backup Backup record.
	 * @return string[] Files (relative).
	 */
	private static function clean_set( array $backup ) {
		$set = self::file_set( isset( $backup['meta'] ) && is_array( $backup['meta'] ) ? $backup['meta'] : array(), $backup['file'] );
		if ( ! empty( $backup['core_backup'] ) && is_array( $backup['core_backup'] ) ) {
			$set = array_merge( $set, self::core_backup_files( $backup['core_backup'], $backup['file'] ) );
		}
		return $set;
	}

	/**
	 * Whether the current file of an image is one that core's image editor
	 * made (cropped, rotated, flipped). Core keeps its list of old files after
	 * "Restore original image", so the list alone does not say so.
	 *
	 * @param int    $id       Attachment ID.
	 * @param string $attached Attached file path.
	 * @return bool
	 */
	public static function is_edited( $id, $attached ) {
		$name = wp_basename( (string) $attached );
		if ( preg_match( '/-e[0-9]{13}$/', pathinfo( $name, PATHINFO_FILENAME ) ) ) {
			return true;
		}
		$sizes = get_post_meta( $id, self::CORE_BACKUP, true );
		return is_array( $sizes ) && ! empty( $sizes['full-orig']['file'] ) && wp_basename( $sizes['full-orig']['file'] ) !== $name;
	}

	/**
	 * The file that "Add watermark" stamps, or '' when there is none.
	 *
	 * Normally the full-resolution upload (original_image). For an image that
	 * was edited in core's image editor it is the edited file, so the edit is
	 * kept. When the original is not a JPEG or WebP (for example a HEIC that
	 * WordPress turned into a JPEG) it is the converted file.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public static function source( $id ) {
		$attached = get_attached_file( $id, true );
		if ( ! $attached || ! file_exists( $attached ) ) {
			return '';
		}
		$types = Stamp_My_Photos_Stamper::mime_types();
		if ( ! self::is_edited( $id, $attached ) ) {
			$original = wp_get_original_image_path( $id, true );
			if ( $original && file_exists( $original ) && in_array( wp_get_image_mime( $original ), $types, true ) ) {
				return $original;
			}
		}
		return in_array( wp_get_image_mime( $attached ), $types, true ) ? $attached : '';
	}

	/**
	 * The clean file a watermarked image can be stamped from again, or ''
	 * when none was kept.
	 *
	 * @param int   $id     Attachment ID.
	 * @param mixed $mark   META value.
	 * @param mixed $backup BACKUP value.
	 * @return string Path.
	 */
	private static function clean_source( $id, $mark, $backup ) {
		if ( ! is_array( $mark ) || empty( $mark['mode'] ) ) {
			return '';
		}
		if ( 'upload' === $mark['mode'] ) {
			return Stamp_My_Photos_Clean::path( $id );
		}
		if ( ! is_array( $backup ) || ! empty( $backup['deleted'] ) || empty( $backup['file'] ) || ! is_array( $backup['meta'] ) ) {
			return '';
		}
		$uploads = wp_get_upload_dir();
		$set     = self::file_set( $backup['meta'], $backup['file'], ! empty( $backup['edited'] ) );
		foreach ( array( 'original', 'full' ) as $role ) {
			$path = isset( $set[ $role ] ) ? path_join( $uploads['basedir'], $set[ $role ] ) : '';
			if ( '' !== $path && is_file( $path ) && in_array( wp_get_image_mime( $path ), Stamp_My_Photos_Stamper::mime_types(), true ) ) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * Whether a mark was made with other settings than the current ones.
	 *
	 * @param array $mark META value.
	 * @return bool
	 */
	private static function outdated( array $mark ) {
		return empty( $mark['look'] ) || Stamp_My_Photos_Settings::look() !== $mark['look'];
	}

	/**
	 * The large files of an image that visitors can see: the photo in full
	 * size and, if WordPress made one, the "-scaled" copy. All other sizes can
	 * be made from them.
	 *
	 * @param int        $id   Attachment ID.
	 * @param array|null $meta Attachment metadata, if it is not stored yet.
	 * @return string[] Paths of the files that are there.
	 */
	private static function large_files( $id, $meta = null ) {
		$uploads = wp_get_upload_dir();
		$meta    = is_array( $meta ) ? $meta : wp_get_attachment_metadata( $id, true );
		$set     = self::file_set( is_array( $meta ) ? $meta : array(), (string) get_post_meta( $id, '_wp_attached_file', true ) );
		$out     = array();
		foreach ( array( 'original', 'full' ) as $role ) {
			$path = isset( $set[ $role ] ) ? path_join( $uploads['basedir'], $set[ $role ] ) : '';
			if ( '' !== $path && is_file( $path ) ) {
				$out[] = $path;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * What the record of a watermark says about files, to notice later that
	 * one was changed.
	 *
	 * @param string[] $paths Files.
	 * @return array<string, array{0:string, 1:int}> Checksum and size in bytes, by name.
	 */
	public static function fingerprints( array $paths ) {
		$out = array();
		foreach ( $paths as $path ) {
			$out[ wp_basename( $path ) ] = array( (string) md5_file( $path ), (int) filesize( $path ) );
		}
		return $out;
	}

	/**
	 * Notes the "-scaled" copy that WordPress made of a photo stamped on
	 * upload, and what an optimiser did to the files at once.
	 *
	 * @param int        $id    Attachment ID.
	 * @param array|null $meta  Attachment metadata.
	 * @param bool       $fresh Whether the photo was stamped in this request:
	 *                          nobody can have edited its files yet.
	 */
	public static function note_files( $id, $meta, $fresh ) {
		$mark  = get_post_meta( $id, self::META, true );
		$files = is_array( $mark ) && ! empty( $mark['files'] ) ? self::large_files( $id, $meta ) : array();
		if ( ! $files ) {
			return;
		}
		$now  = self::fingerprints( $files );
		$name = wp_basename( $files[0] );
		if ( ! $fresh ) {
			// A copy that is not known yet was made from the photo, if that one is as it was.
			$now = isset( $mark['files'][ $name ] ) && $mark['files'][ $name ] === $now[ $name ] ? $mark['files'] + $now : $mark['files'];
		}
		if ( $now !== $mark['files'] ) {
			$mark['files'] = $now;
			update_post_meta( $id, self::META, wp_slash( $mark ) );
		}
	}

	/**
	 * The large files of a watermarked image that are not as they were when it
	 * was stamped.
	 *
	 * @param int   $id    Attachment ID.
	 * @param array $mark  META value.
	 * @param bool  $quick Only look at their size in bytes.
	 * @return string[] Paths.
	 */
	private static function changed_files( $id, array $mark, $quick = false ) {
		$files = self::large_files( $id );
		if ( empty( $mark['files'] ) || ! is_array( $mark['files'] ) ) {
			// Stamped by an earlier tool, which noted nothing but its marker in the file.
			return ! $files || ( Stamp_My_Photos_Jpeg::has_marker( $files[0] ) && '' === Stamp_My_Photos_Jpeg::stamp_id( $files[0] ) ) ? array() : array( $files[0] );
		}
		$out = array();
		foreach ( $files as $path ) {
			$was = isset( $mark['files'][ wp_basename( $path ) ] ) ? (array) $mark['files'][ wp_basename( $path ) ] : array( '', -1 );
			if ( (int) filesize( $path ) !== (int) $was[1] || ( ! $quick && md5_file( $path ) !== $was[0] ) ) {
				$out[] = $path;
			}
		}
		return $out;
	}

	/**
	 * What changed files show now, compared with the clean photo.
	 *
	 * @param string[] $files Paths.
	 * @param string   $clean Path of the clean photo.
	 * @param array    $mark  META value.
	 * @return string|WP_Error "same", "changed" or "other", see
	 *                         Stamp_My_Photos_Stamper::compare(), or "marked":
	 *                         it has a watermark, but not the one that was put
	 *                         on this image.
	 */
	private static function look_at( array $files, $clean, array $mark ) {
		$out = 'same';
		foreach ( $files as $path ) {
			if ( Stamp_My_Photos_Jpeg::has_marker( $path ) && Stamp_My_Photos_Jpeg::stamp_id( $path ) !== ( isset( $mark['id'] ) ? $mark['id'] : '' ) ) {
				return 'marked';
			}
			$look = Stamp_My_Photos_Stamper::compare( $path, $clean, $mark );
			if ( is_wp_error( $look ) || 'other' === $look ) {
				return $look;
			}
			$out = 'changed' === $look ? $look : $out;
		}
		return $out;
	}

	/**
	 * An error that ends with a question: if the owner says yes, the same run
	 * is tried again with "sure".
	 *
	 * @param string $message Message.
	 * @param string $ask     Question.
	 * @param bool   $many    Whether it can be answered for many images at once.
	 * @return WP_Error
	 */
	private static function ask( $message, $ask, $many = false ) {
		return new WP_Error(
			'stamp_my_photos_changed',
			$message,
			array(
				'ask'  => $ask,
				'many' => $many,
			)
		);
	}

	/**
	 * Whether a watermarked image may be made again from its clean copy.
	 *
	 * Optimisers rewrite files, but someone may also have retouched the photo
	 * or put another one in its place: then the clean copy would undo that. So
	 * the owner is asked about every file that is not as this plugin left it.
	 * Comparing the pictures only picks the question: it can miss a small edit.
	 *
	 * @param int    $id    Attachment ID.
	 * @param string $clean Path of the clean photo.
	 * @param array  $mark  META value.
	 * @param bool   $sure  Whether the owner said yes.
	 * @param bool   $bulk  Whether that was for many images at once.
	 * @return true|WP_Error
	 */
	private static function may_redo( $id, $clean, array $mark, $sure, $bulk ) {
		$files = self::changed_files( $id, $mark );
		if ( ! $files ) {
			return true;
		}
		$look = self::look_at( $files, $clean, $mark );
		if ( 'marked' === $look ) {
			return new WP_Error( 'stamp_my_photos_replaced', __( 'Not changed: the file was replaced by another picture, which already has a watermark. There is no clean copy of the new picture. For another watermark, or none, upload it again as a new photo.', 'stamp-my-photos' ) );
		}
		if ( $sure && ( 'same' === $look || ! $bulk ) ) {
			return true;
		}
		if ( is_wp_error( $look ) || 'other' === $look ) {
			return self::ask(
				__( 'Not changed: the file looks like another picture than the one that was watermarked, or it cannot be read. The earlier photo would come back.', 'stamp-my-photos' ),
				__( 'The file looks like another picture than the one that was watermarked, or it cannot be read. The earlier photo comes back in its place. If you put another picture there and want to keep it, choose Cancel and use "Add watermark". Go on?', 'stamp-my-photos' )
			);
		}
		if ( 'same' === $look ) {
			return self::ask(
				__( 'Not changed: the file has changed since it was watermarked.', 'stamp-my-photos' ),
				__( 'The file of this photo has changed since it was watermarked. An image optimiser may have done that: the picture looks the same. But if someone retouched the photo, even a small part of it, such as a face or a number plate, that is undone. Go on?', 'stamp-my-photos' ),
				true
			);
		}
		return self::ask(
			__( 'Not changed: the photo looks edited since it was watermarked, and that would be undone.', 'stamp-my-photos' ),
			__( 'This photo looks edited since it was watermarked. It is made again from the clean copy, so the edits are lost: a face or a number plate that was blurred can be seen again. Go on?', 'stamp-my-photos' )
		);
	}

	/**
	 * Whether "Add watermark" may stamp an image that has a record of a
	 * watermark: only when its file is another picture now.
	 *
	 * @param int   $id   Attachment ID.
	 * @param array $mark META value.
	 * @param bool  $sure Whether the owner said yes.
	 * @return true|WP_Error
	 */
	private static function may_stamp_again( $id, array $mark, $sure ) {
		$already = new WP_Error( 'stamp_my_photos_already', __( 'This image is already watermarked.', 'stamp-my-photos' ) );
		$files   = self::is_edited( $id, get_attached_file( $id, true ) ) ? array() : self::changed_files( $id, $mark );
		if ( ! $files || Stamp_My_Photos_Jpeg::has_marker( $files[0] ) ) {
			return $already;
		}
		$clean = self::clean_source( $id, $mark, get_post_meta( $id, self::BACKUP, true ) );
		$look  = '' === $clean ? 'changed' : self::look_at( $files, $clean, $mark );
		if ( is_wp_error( $look ) ) {
			return $look;
		}
		if ( 'same' === $look || 'marked' === $look ) {
			return $already;
		}
		return $sure ? true : self::ask(
			__( 'Skipped: the file was edited or replaced after it was watermarked.', 'stamp-my-photos' ),
			__( 'This image was watermarked before, and its file has changed since. If it is another picture now, go on. If it is the same photo with some edits, it still shows the old mark and gets a second one. The clean copy of the earlier picture is deleted. Go on?', 'stamp-my-photos' )
		);
	}

	/**
	 * Describes an attachment's watermark state for the UI.
	 *
	 * @param int $id Attachment ID.
	 * @return array{state:string, text:string, can_add:bool, can_remove:bool, can_update:bool}
	 */
	public static function status( $id ) {
		$id = (int) $id;
		// Taking the lock finishes what a run that died left to delete. For a
		// few images at a time: it takes a search through the whole site.
		if ( self::$finished < 3 && ( get_post_meta( $id, self::LEFT, true ) || self::due_files( $id )[0] ) && self::lock( $id ) ) {
			++self::$finished;
			self::unlock( $id );
		}
		$status = array_merge(
			array(
				'can_add'    => false,
				'can_remove' => false,
				'can_update' => false,
			),
			self::describe( $id )
		);
		if ( 'pending' !== $status['state'] && get_post_meta( $id, self::LEFT, true ) ) {
			$status['text'] .= ' ' . __( 'Some of its old files could not be deleted yet; this is tried again each time you look here.', 'stamp-my-photos' );
		}
		return $status;
	}

	/**
	 * The work of status().
	 *
	 * @param int $id Attachment ID.
	 * @return array
	 */
	private static function describe( $id ) {
		$mark   = get_post_meta( $id, self::META, true );
		$backup = get_post_meta( $id, self::BACKUP, true );
		if ( is_array( $backup ) && ! empty( $backup['pending'] ) ) {
			return array(
				'state'      => 'pending',
				'text'       => __( 'A watermark run on this image did not finish. "Remove watermark" puts the image and its posts back as they were.', 'stamp-my-photos' ),
				'can_remove' => true,
			);
		}
		if ( is_array( $backup ) && ! empty( $backup['removing'] ) ) {
			return array(
				'state'      => 'pending',
				'text'       => __( 'Removing the watermark did not finish. Use "Remove watermark" again to finish it.', 'stamp-my-photos' ),
				'can_remove' => true,
			);
		}
		if ( is_array( $mark ) && ! empty( $mark['mode'] ) ) {
			$out = self::describe_mark( $mark, self::clean_source( $id, $mark, $backup ) );
			if ( self::changed_files( $id, $mark, true ) && ! self::is_edited( $id, get_attached_file( $id, true ) ) ) {
				$out['text']   .= ' ' . __( 'Its file has changed since, as image optimisers do. If it is another picture now, "Add watermark" stamps it.', 'stamp-my-photos' );
				$out['can_add'] = true;
			}
			return $out;
		}

		$source = self::source( $id );
		if ( '' === $source ) {
			return array(
				'state' => 'ineligible',
				'text'  => __( 'Only JPEG and WebP photos can be watermarked.', 'stamp-my-photos' ),
			);
		}
		if ( 'image/webp' === wp_get_image_mime( $source ) && Stamp_My_Photos_Jpeg::is_animated_webp( $source ) ) {
			return array(
				'state' => 'ineligible',
				'text'  => __( 'Animated images are not watermarked.', 'stamp-my-photos' ),
			);
		}
		// Before the marker: a crop can keep that when the mark itself was cut off.
		if ( get_post_meta( $id, self::DERIVED, true ) ) {
			return array(
				'state'   => 'derived',
				'text'    => __( 'Made from a watermarked image, so the mark may already be in the picture. Bulk actions skip it.', 'stamp-my-photos' ),
				'can_add' => true,
			);
		}
		if ( Stamp_My_Photos_Jpeg::has_marker( $source ) ) {
			return array(
				'state' => 'marked-file',
				'text'  => __( 'The file already carries the watermark.', 'stamp-my-photos' ),
			);
		}
		// Only with a translation plugin: a search for each image in a long list is slow.
		if ( ( function_exists( 'pll_languages_list' ) || defined( 'ICL_SITEPRESS_VERSION' ) ) && self::twin_has( $id, self::META ) ) {
			return array(
				'state' => 'shared',
				'text'  => self::shared_file()->get_error_message(),
			);
		}
		return array(
			'state'   => 'none',
			'text'    => __( 'Not watermarked.', 'stamp-my-photos' ),
			'can_add' => true,
		);
	}

	/**
	 * Describes the mark of a watermarked image.
	 *
	 * @param array  $mark  META value.
	 * @param string $clean Path of the clean copy, or ''.
	 * @return array
	 */
	private static function describe_mark( array $mark, $clean ) {
		$styles = array(
			'wordmark'  => empty( $mark['logo'] ) ? __( 'text', 'stamp-my-photos' ) : __( 'text with logo', 'stamp-my-photos' ),
			'logo'      => __( 'logo', 'stamp-my-photos' ),
			'label'     => __( 'label', 'stamp-my-photos' ),
			'datestamp' => __( 'date stamp', 'stamp-my-photos' ),
		);
		$style  = isset( $styles[ $mark['style'] ] ) ? $styles[ $mark['style'] ] : $mark['style'];
		$when   = wp_date( get_option( 'date_format' ), (int) $mark['time'] );
		$out    = array(
			'state'      => $mark['mode'],
			'can_remove' => '' !== $clean,
		);
		if ( $clean && self::outdated( $mark ) ) {
			$out['state']      = 'outdated';
			$out['can_update'] = true;
			/* translators: 1: style name, 2: date. */
			$out['text'] = sprintf( __( 'Watermarked (%1$s, %2$s) with other settings than the current ones. "Update watermark" stamps it again.', 'stamp-my-photos' ), $style, $when );
		} elseif ( $clean ) {
			/* translators: 1: style name, 2: date. */
			$out['text'] = sprintf( __( 'Watermarked (%1$s, %2$s). A clean copy is kept.', 'stamp-my-photos' ), $style, $when );
		} elseif ( 'upload' === $mark['mode'] ) {
			/* translators: 1: style name, 2: date. */
			$out['text'] = sprintf( __( 'Watermarked on upload (%1$s, %2$s). No clean copy was kept; upload the file again with "-nowm" at the end of its name for an unmarked version.', 'stamp-my-photos' ), $style, $when );
		} else {
			/* translators: 1: style name, 2: date. */
			$out['text'] = sprintf( __( 'Watermarked (%1$s, %2$s). There is no clean copy.', 'stamp-my-photos' ), $style, $when );
		}
		return $out;
	}

	/**
	 * The error for an image whose file belongs to a watermarked image too.
	 *
	 * @return WP_Error
	 */
	private static function shared_file() {
		return new WP_Error( 'stamp_my_photos_already', __( 'This image has the same file as another image in the Media Library (a translation, for example), and that one is watermarked. Change the watermark there.', 'stamp-my-photos' ) );
	}

	/**
	 * Stamps an existing attachment.
	 *
	 * @param int  $id   Attachment ID.
	 * @param bool $bulk Whether this is part of a bulk run (applies the date skip).
	 * @param bool $sure Whether the owner said yes to the question about a
	 *                   file that has changed.
	 * @return array|WP_Error Result with counts.
	 */
	public static function add( $id, $bulk = false, $sure = false ) {
		$id   = (int) $id;
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type || ! wp_attachment_is_image( $id ) ) {
			return new WP_Error( 'stamp_my_photos_not_image', __( 'This is not an image.', 'stamp-my-photos' ) );
		}
		if ( ! Stamp_My_Photos_Settings::is_configured() ) {
			return new WP_Error( 'stamp_my_photos_setup', __( 'Set up your watermark first, under Settings > Stamp My Photos.', 'stamp-my-photos' ) );
		}
		$settings = Stamp_My_Photos_Settings::get();
		// Both dates are in the site's own time zone, as the owner sees them.
		if ( $bulk && $settings['skip_before'] && substr( $post->post_date, 0, 10 ) < $settings['skip_before'] ) {
			return new WP_Error( 'stamp_my_photos_skipped', __( 'Skipped: uploaded before the date set in the settings.', 'stamp-my-photos' ) );
		}
		if ( $bulk && ( get_post_meta( $id, self::DERIVED, true ) || self::twin_has( $id, self::DERIVED ) ) ) {
			return new WP_Error( 'stamp_my_photos_skipped', __( 'Skipped: made from a watermarked image, so the mark may already be in the picture. Open the image to add it anyway.', 'stamp-my-photos' ) );
		}
		if ( ! self::lock( $id ) ) {
			return new WP_Error( 'stamp_my_photos_busy', __( 'This image is being processed already.', 'stamp-my-photos' ) );
		}
		$result = self::add_locked( $id, $settings, array( 'sure' => $sure && ! $bulk ) );
		self::unlock( $id );
		return $result;
	}

	/**
	 * Stamps a watermarked image again with the current settings, from the
	 * clean copy.
	 *
	 * The result gets a new file name, like every other change to an image:
	 * browsers and image CDNs hold on to the old one.
	 *
	 * @param int  $id   Attachment ID.
	 * @param bool $bulk Whether this is part of a bulk run. The date skip is
	 *                   for photos marked by hand, never for these.
	 * @param bool $sure Whether the owner said yes to the question about a
	 *                   file that has changed.
	 * @return array|WP_Error Result with counts.
	 */
	public static function update( $id, $bulk = false, $sure = false ) {
		$id = (int) $id;
		if ( ! Stamp_My_Photos_Settings::is_configured() ) {
			return new WP_Error( 'stamp_my_photos_setup', __( 'Set up your watermark first, under Settings > Stamp My Photos.', 'stamp-my-photos' ) );
		}
		if ( ! self::lock( $id ) ) {
			return new WP_Error( 'stamp_my_photos_busy', __( 'This image is being processed already.', 'stamp-my-photos' ) );
		}
		$result = self::again_locked( $id, true, $sure, $bulk );
		self::unlock( $id );
		return $result;
	}

	/**
	 * Replaces a watermarked image by one made from its clean copy: with the
	 * current mark, or with none.
	 *
	 * @param int  $id    Attachment ID.
	 * @param bool $stamp Whether to stamp the new one.
	 * @param bool $sure  Whether the owner said yes to the question about a
	 *                    file that has changed.
	 * @param bool $bulk  Whether this is part of a bulk run.
	 * @return array|WP_Error
	 */
	private static function again_locked( $id, $stamp, $sure, $bulk ) {
		wp_cache_delete( $id, 'post_meta' );
		$mark   = get_post_meta( $id, self::META, true );
		$backup = get_post_meta( $id, self::BACKUP, true );
		if ( is_array( $backup ) && ( ! empty( $backup['pending'] ) || ! empty( $backup['removing'] ) ) ) {
			return new WP_Error( 'stamp_my_photos_pending', __( 'A watermark run on this image did not finish. Use "Remove watermark" to undo it first.', 'stamp-my-photos' ) );
		}
		if ( ! is_array( $mark ) || empty( $mark['mode'] ) ) {
			return new WP_Error( 'stamp_my_photos_not_marked', __( 'This image is not watermarked.', 'stamp-my-photos' ) );
		}
		if ( $stamp && ! self::outdated( $mark ) ) {
			return new WP_Error( 'stamp_my_photos_skipped', __( 'This image already has the current watermark.', 'stamp-my-photos' ) );
		}
		$source = self::clean_source( $id, $mark, $backup );
		if ( '' === $source ) {
			return new WP_Error( 'stamp_my_photos_no_backup', __( 'There is no clean copy of this image, so its watermark cannot be changed. Upload the photo again instead.', 'stamp-my-photos' ) );
		}
		if ( self::is_edited( $id, get_attached_file( $id, true ) ) ) {
			return self::edited_since();
		}
		$may = self::may_redo( $id, $source, $mark, $sure, $bulk );
		if ( is_wp_error( $may ) ) {
			return $may;
		}
		return self::add_locked(
			$id,
			Stamp_My_Photos_Settings::get(),
			array(
				'source'   => $source,
				'stamp'    => $stamp,
				'mark'     => $mark,
				'previous' => is_array( $backup ) ? $backup : null,
			)
		);
	}

	/**
	 * The error for an image edited in core's image editor after stamping.
	 *
	 * @return WP_Error
	 */
	private static function edited_since() {
		return new WP_Error( 'stamp_my_photos_edited', __( 'The image was edited after it was watermarked. Restore the original in the image editor first, then try again.', 'stamp-my-photos' ) );
	}

	/**
	 * The part of add() that runs under the lock. Also stamps an image again,
	 * or replaces it by its clean copy, when $job says so.
	 *
	 * @param int   $id       Attachment ID.
	 * @param array $settings Settings.
	 * @param array $job {
	 *     All but "sure" only for an image that is watermarked already.
	 *
	 *     @type bool       $sure     Whether to stamp an image whose file was
	 *                                replaced after it was watermarked.
	 *     @type string     $source   Clean file to work from.
	 *     @type bool       $stamp    Whether the new files get the mark.
	 *     @type array      $mark     Current META record.
	 *     @type array|null $previous Current BACKUP record, if any.
	 * }
	 * @return array|WP_Error
	 */
	private static function add_locked( $id, array $settings, array $job = array() ) {
		$again = ! empty( $job['source'] );
		$stamp = ! $again || $job['stamp'];
		$stale = array(); // Files of a picture that was here before this one.
		if ( ! $again ) {
			// Another request may have finished while this one waited: read again.
			wp_cache_delete( $id, 'post_meta' );
			$mark    = get_post_meta( $id, self::META, true );
			$pending = get_post_meta( $id, self::BACKUP, true );
			if ( is_array( $pending ) && ( ! empty( $pending['pending'] ) || ! empty( $pending['removing'] ) ) ) {
				return new WP_Error( 'stamp_my_photos_pending', __( 'A watermark run on this image did not finish. Use "Remove watermark" to undo it first.', 'stamp-my-photos' ) );
			}
			if ( $mark ) {
				$may = self::may_stamp_again( $id, (array) $mark, ! empty( $job['sure'] ) );
				if ( is_wp_error( $may ) ) {
					return $may;
				}
				$stale           = self::record_files( $id );
				$job['mark']     = $mark;
				$job['previous'] = is_array( $pending ) ? $pending : null;
			}
			if ( self::twin_has( $id, self::META ) ) {
				return self::shared_file();
			}
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';

		$old_rel  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$old_meta = wp_get_attachment_metadata( $id, true );
		$old_meta = is_array( $old_meta ) ? $old_meta : array();
		$attached = get_attached_file( $id, true );
		if ( ! $attached || ! file_exists( $attached ) ) {
			return new WP_Error( 'stamp_my_photos_missing', __( 'The image file is missing.', 'stamp-my-photos' ) );
		}
		$source = $again ? $job['source'] : self::source( $id );
		if ( '' === $source ) {
			return new WP_Error( 'stamp_my_photos_skipped', __( 'Only JPEG and WebP photos can be watermarked.', 'stamp-my-photos' ) );
		}
		$edited = self::is_edited( $id, $attached );
		if ( ! $again && ! $edited && $source !== $attached && Stamp_My_Photos_Stamper::differ( $attached, $source ) ) {
			// Someone retouched or replaced only the smaller file, the one that
			// the site shows: like an edit in core's image editor, it counts.
			$edited = true;
			$source = $attached;
		}
		$reason = $stamp ? Stamp_My_Photos_Uploads::skip_reason( $source, 'image', $settings ) : '';
		// A crop of a watermarked photo can keep the marker without the mark.
		$derived = (bool) get_post_meta( $id, self::DERIVED, true );
		$reason  = $derived && 'already' === $reason ? '' : $reason;
		if ( 'small' === $reason || 'type' === $reason || 'already' === $reason ) {
			$messages = array(
				'small'   => __( 'Skipped: smaller than the minimum size in the settings.', 'stamp-my-photos' ),
				'type'    => Stamp_My_Photos_Jpeg::is_animated_webp( $source )
					? __( 'Animated images are not watermarked.', 'stamp-my-photos' )
					: __( 'Only JPEG and WebP photos can be watermarked.', 'stamp-my-photos' ),
				'already' => __( 'The file already carries the watermark.', 'stamp-my-photos' ),
			);
			return new WP_Error( 'stamp_my_photos_skipped', $messages[ $reason ] );
		}

		// The pre-edit original of an edited image belongs to core's editor
		// backup: it is kept, not rewritten.
		$old_set     = self::file_set( $old_meta, $old_rel, $edited );
		$core_backup = get_post_meta( $id, self::CORE_BACKUP, true );
		$core_backup = is_array( $core_backup ) && $core_backup ? $core_backup : null;
		// The files of an old mark always go: only its clean copy is kept.
		$delete = $again || ! empty( $settings['delete_originals'] );
		// If core's editor backup is about to be deleted too, posts that still
		// use its files (core never updates posts after an edit) are moved to
		// the new image, or they would show broken images.
		$pre_edit = $delete && ( $edited || $core_backup ) ? self::pre_edit_set( $old_meta, $old_rel, $core_backup, $old_set ) : array();
		$swap     = array_merge( $old_set, $pre_edit );
		$busy     = self::open_in_editor( $swap );
		if ( is_wp_error( $busy ) ) {
			return $busy;
		}

		$dir      = dirname( $attached );
		$ext      = strtolower( pathinfo( $source, PATHINFO_EXTENSION ) );
		$original = $again ? wp_get_original_image_path( $id, true ) : $source;
		$original = $original ? $original : $attached;
		$stem     = preg_replace( '/(-e[0-9]{13}|-scaled|-rotated|-wm[0-9a-f]{6}|-nowm-[0-9a-f]{6})+$/', '', pathinfo( $original, PATHINFO_FILENAME ) );
		$hash     = substr( md5( $id . '|' . microtime() . '|' . wp_rand() ), 0, 6 );
		$new_name = wp_unique_filename( $dir, $stem . ( $stamp ? '-wm' : '-nowm-' ) . $hash . '.' . $ext );
		$new_file = $dir . '/' . $new_name;

		$started    = time();
		$posts      = self::find_posts( $swap );
		$image_meta = isset( $old_meta['image_meta'] ) && is_array( $old_meta['image_meta'] ) ? $old_meta['image_meta'] : array();

		// Record how to undo the run before it writes anything.
		$backup = array(
			'file'        => $old_rel,
			'meta'        => $old_meta,
			'deleted'     => false,
			'stamped'     => '',
			'pending'     => true,
			'new_file'    => self::relative( $new_file ),
			'edited'      => $edited,
			'core_backup' => $core_backup,
			'posts'       => array(),
		);
		if ( ! empty( $job['mark'] ) ) {
			$backup['mark']     = $job['mark'];
			$backup['previous'] = $job['previous'];
		}
		self::save_record( $id, $backup );
		self::$running[ $id ] = array( 'posts' => array() );
		self::ensure_shutdown();

		if ( $stamp ) {
			$date = Stamp_My_Photos_Stamper::photo_date( $image_meta, $source );
			if ( null === $date && $again ) {
				// A private clean copy has a random name; the date may be in the image's own.
				$date = Stamp_My_Photos_Stamper::photo_date( array(), $original );
			}
			$result = Stamp_My_Photos_Stamper::stamp_file(
				$source,
				$new_file,
				array(
					'settings' => $settings,
					'date'     => $date,
					'marked'   => $derived,
				)
			);
			if ( is_wp_error( $result ) ) {
				self::rollback( $id );
				Stamp_My_Photos_Log::add( $result->get_error_message(), $original );
				return $result;
			}
			Stamp_My_Photos_Stamper::stash_meta( $new_file, $image_meta );
		} elseif ( ! @copy( $source, $new_file ) || filesize( $source ) !== filesize( $new_file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported below.
			self::rollback( $id );
			return new WP_Error( 'stamp_my_photos_write', __( 'The clean image could not be written.', 'stamp-my-photos' ) );
		}
		if ( ! self::keep_lock( $id ) ) {
			return self::lost( $id );
		}

		// Point the attachment at the new file and let WordPress make the
		// "-scaled" copy and every sub-size from it.
		$new_meta = false;
		$wanted   = array();
		$note     = static function ( $sizes ) use ( &$wanted ) {
			$wanted = (array) $sizes;
			return $sizes;
		};
		add_filter( 'intermediate_image_sizes_advanced', $note, PHP_INT_MAX );
		try {
			update_attached_file( $id, $new_file );
			$new_meta = wp_generate_attachment_metadata( $id, $new_file );
		} catch ( Throwable $e ) {
			Stamp_My_Photos_Log::add( $e->getMessage(), $original );
			$new_meta = false;
		}
		remove_filter( 'intermediate_image_sizes_advanced', $note, PHP_INT_MAX );
		if ( ! self::keep_lock( $id ) ) {
			return self::lost( $id );
		}
		if ( empty( $new_meta ) || empty( $new_meta['file'] ) ) {
			self::rollback( $id );
			$message = __( 'WordPress could not make the image sizes; the image was left unchanged.', 'stamp-my-photos' );
			Stamp_My_Photos_Log::add( $message, $original );
			return new WP_Error( 'stamp_my_photos_meta', $message );
		}
		// Keep text WordPress had stored (title, caption) if the file lost it.
		if ( isset( $new_meta['image_meta'] ) && is_array( $new_meta['image_meta'] ) ) {
			foreach ( $image_meta as $key => $value ) {
				if ( 'orientation' !== $key && empty( $new_meta['image_meta'][ $key ] ) && ! empty( $value ) ) {
					$new_meta['image_meta'][ $key ] = $value;
				}
			}
		}
		$new_rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		$new_set = self::file_set( $new_meta, $new_rel );

		// On a full disk PHP writes half a file, or an empty one, and reports
		// success. Nothing old may be let go of before the new files are whole.
		if ( ! self::complete( $new_set, array_intersect_key( $wanted, isset( $old_meta['sizes'] ) ? (array) $old_meta['sizes'] : array() ), $new_file ) ) {
			self::rollback( $id );
			$message = __( 'The new image files are not complete, so nothing was changed. The disk of this site may be full.', 'stamp-my-photos' );
			Stamp_My_Photos_Log::add( $message, $original );
			return new WP_Error( 'stamp_my_photos_write', $message );
		}
		wp_update_attachment_metadata( $id, $new_meta );

		// Each pre-edit file goes to the new file of the same role.
		$swap_to = $new_set;
		foreach ( array_keys( $pre_edit ) as $key ) {
			$role            = self::pre_edit_role( $key );
			$swap_to[ $key ] = isset( $new_set[ $role ] ) ? $new_set[ $role ] : $new_set['full'];
		}
		// Making the sizes of a large photo takes a while: someone may have
		// opened one of the posts in the meantime.
		$content = self::open_in_editor( $swap );
		if ( ! is_wp_error( $content ) ) {
			$posts   = array_unique( array_merge( $posts, self::find_posts( $swap, $started ) ) );
			$content = self::apply_to_posts( $id, $posts, $swap, $swap_to, self::url_map( $new_set, $old_set ) );
		}
		if ( is_wp_error( $content ) ) {
			self::rollback( $id );
			Stamp_My_Photos_Log::add( $content->get_error_message(), $original );
			return $content;
		}

		self::swap_revisions( $swap, self::url_map( $swap, $swap_to ) );
		self::drop_builder_caches();
		self::refresh_posts( $id, 0, array_keys( $content['hits'] ) );
		$kept = array();
		if ( $again ) {
			self::let_go( $id, $swap, $new_set, array_keys( $content['hits'] ), self::wait() );
		} elseif ( $delete || $stale ) {
			// For an edited image this includes the pre-edit files (core's
			// editor backup), swapped in posts above.
			$gone = $delete ? array_merge( array_values( $swap ), $stale ) : array_diff( $stale, $swap );
			$kept = array_intersect( $swap, self::let_go( $id, $gone, $new_set, array_keys( $content['hits'] ), 0 ) );
			// If every clean file is still in use, the image has a clean copy after all.
			$delete = $delete && array_diff( $swap, $kept );
		}
		// Core's "Restore original image" would skip past the watermark: its
		// record moves into this plugin's backup until the watermark is removed.
		if ( $core_backup ) {
			delete_post_meta( $id, self::CORE_BACKUP );
		}

		// The mark first, the backup record last: until that one stops being
		// "pending", every step above can be undone.
		if ( $stamp ) {
			update_post_meta(
				$id,
				self::META,
				array(
					'style'   => $result['style'],
					'version' => STAMP_MY_PHOTOS_DESIGN_VERSION,
					'time'    => time(),
					'mode'    => $again ? $job['mark']['mode'] : 'ondemand',
					'tone'    => $result['tone'],
					'engine'  => $result['engine'],
					'logo'    => ! empty( $result['logo'] ),
					'look'    => Stamp_My_Photos_Settings::look( $settings ),
					'files'   => self::fingerprints( self::large_files( $id ) ),
				) + Stamp_My_Photos_Stamper::identity( $result )
			);
		} else {
			delete_post_meta( $id, self::META );
		}
		if ( ! $again ) {
			$backup['stamped'] = $new_rel;
			$backup['deleted'] = (bool) $delete;
			$backup['pending'] = false;
			$backup['posts']   = array_map( array( __CLASS__, 'way_back' ), $content['hits'] );
			unset( $backup['mark'], $backup['previous'] );
			if ( $delete ) {
				$backup['core_backup'] = null;
			}
			self::save_record( $id, $backup );
		} elseif ( $job['previous'] && $stamp ) {
			// The record keeps pointing at the clean files; only the names of
			// the stamped ones changed.
			$record             = $job['previous'];
			$record['stamped']  = $new_rel;
			$record['new_file'] = self::relative( $new_file );
			$record['posts']    = self::join_records( isset( $record['posts'] ) && is_array( $record['posts'] ) ? $record['posts'] : array(), $content['hits'] );
			self::save_record( $id, $record );
		} else {
			delete_post_meta( $id, self::BACKUP );
		}
		unset( self::$running[ $id ] );
		// Only now, with the run recorded as finished: a request that dies
		// while deleting leaves a complete image, never one with no files.
		self::finish_deleting( $id );
		if ( ! $stamp || ( ! $again && ! empty( $job['mark'] ) ) ) {
			Stamp_My_Photos_Clean::forget( $id );
		}
		self::changed();

		$counts = array(
			'posts' => $content['posts'],
			'urls'  => $content['urls'],
			'kept'  => count( $kept ),
		);
		if ( ! $stamp ) {
			/** This action is documented in remove_locked() */
			do_action( 'stamp_my_photos_removed', $id, $counts );
		} else {
			/**
			 * Fires after an existing image was watermarked, or watermarked
			 * again with new settings.
			 *
			 * @param int   $id     Attachment ID.
			 * @param array $counts Counts of updated posts and URLs.
			 * @param bool  $again  Whether it had a watermark before.
			 */
			do_action( 'stamp_my_photos_added', $id, $counts, $again );
		}

		return array_merge( $counts, array( 'url' => wp_get_attachment_url( $id ) ) );
	}

	/**
	 * How long old files with a watermark stay, in seconds.
	 *
	 * @return int
	 */
	private static function wait() {
		/**
		 * Filters how long the files of an earlier watermark stay on the server
		 * after "Update watermark" or "Remove watermark", for cached pages.
		 *
		 * @param int $seconds A week by default. 0 deletes them at once.
		 */
		return max( 0, (int) apply_filters( 'stamp_my_photos_keep_old_files', WEEK_IN_SECONDS ) );
	}

	/**
	 * Notes files that an image no longer needs. finish_deleting() deletes
	 * them, once the run is recorded as finished.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string[] $files Files (relative).
	 * @param string[] $now   Files the image uses after the run (relative).
	 * @param int[]    $posts Posts this run changed.
	 * @param int      $wait  Seconds until they may go.
	 * @return string[] Files that stay, because something still uses them.
	 */
	private static function let_go( $id, array $files, array $now, array $posts, $wait ) {
		$files = array_values( array_diff( array_merge( $files, self::copies_of( $files ) ), $now ) );
		$later = self::file_list( $id, self::LATER );
		if ( ! $files ) {
			return array();
		}
		if ( $wait ) {
			$later[] = array( time() + $wait, $files );
			update_post_meta( $id, self::LATER, wp_slash( $later ) );
			self::plan( self::TIDY, time() + $wait );
			return array();
		}
		$files = array_values( array_unique( array_merge( $files, self::file_list( $id, self::KEPT ) ) ) );
		$kept  = self::must_stay( $id, $files, $now, $posts, $files[0] );
		$gone  = array_values( array_diff( $files, $kept, $now ) );
		self::save_file_list( $id, self::KEPT, $kept );
		self::save_file_list( $id, self::LEFT, array_merge( self::file_list( $id, self::LEFT ), $gone ) );
		if ( $gone ) {
			// An optimiser that was at work on one of them can write it once
			// more: another look in an hour, and the next day.
			array_push( $later, array( time() + HOUR_IN_SECONDS, $gone, true ), array( time() + DAY_IN_SECONDS, $gone, true ) );
			update_post_meta( $id, self::LATER, wp_slash( $later ) );
			self::plan( self::TIDY, time() + HOUR_IN_SECONDS );
		}
		return $kept;
	}

	/**
	 * The old files of an image whose time has come, and the other entries of
	 * its list.
	 *
	 * @param int $id Attachment ID.
	 * @return array{0:string[], 1:array, 2:string[]} Files (relative) that are
	 *         there, the rest of the list, and those of the files that were
	 *         deleted before.
	 */
	private static function due_files( $id ) {
		$uploads = wp_get_upload_dir();
		$due     = array();
		$rest    = array();
		$again   = array();
		foreach ( self::file_list( $id, self::LATER ) as $entry ) {
			if ( $entry[0] > time() ) {
				$rest[] = $entry;
				continue;
			}
			$new = array();
			foreach ( array_merge( $entry[1], self::copies_of( $entry[1] ) ) as $rel ) {
				$path = path_join( $uploads['basedir'], $rel );
				if ( is_file( $path ) && filemtime( $path ) > time() - 10 * MINUTE_IN_SECONDS ) {
					$new[] = $rel; // Maybe an upload with the same name that has only just come in.
				} elseif ( is_file( $path ) ) {
					$due[] = $rel;
					if ( ! empty( $entry[2] ) ) {
						$again[] = $rel;
					}
				}
			}
			if ( $new ) {
				$rest[] = array( time() + 10 * MINUTE_IN_SECONDS, $new ) + $entry;
			}
		}
		return array( array_values( array_unique( $due ) ), $rest, $again );
	}

	/**
	 * WP-Cron: deletes old files whose time has come.
	 */
	public static function tidy() {
		global $wpdb;
		$end  = time() + 20;
		$next = 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::LATER ) ) as $id ) {
			$times = array_column( self::file_list( (int) $id, self::LATER ), 0 );
			if ( $times && min( $times ) <= time() && time() < $end && self::lock( (int) $id ) ) {
				self::unlock( (int) $id );
				$times = array_column( self::file_list( (int) $id, self::LATER ), 0 );
			}
			$next = $times ? min( $next ? $next : PHP_INT_MAX, min( $times ) ) : $next;
		}
		if ( $next ) {
			self::plan( self::TIDY, max( $next, time() + MINUTE_IN_SECONDS ) );
		}
	}

	/**
	 * Deletes the files a finished run no longer needs. Their list is stored
	 * until that is done, so when the request dies half-way, its shutdown
	 * handler, the next run on this image or a look at it in the Media Library
	 * deletes the rest.
	 *
	 * @param int  $id    Attachment ID.
	 * @param bool $later Whether the list is from an earlier request:
	 *                    something may have started to use a file since.
	 */
	private static function finish_deleting( $id, $later = false ) {
		$left   = self::file_list( $id, self::LEFT );
		$due    = array();
		$backup = get_post_meta( $id, self::BACKUP, true );
		if ( is_array( $backup ) && ! empty( $backup['pending'] ) ) {
			return;
		}
		if ( $later && self::file_list( $id, self::LATER ) ) {
			list( $due, $rest, $again ) = self::due_files( $id );
			if ( ! $due ) {
				self::save_later( $id, $rest );
			}
		}
		if ( ! $left && ! $due ) {
			return;
		}
		// What core's "Restore original image" needs stays as well.
		$keep = array_merge( self::current_files( $id ), array_values( self::core_backup_files( get_post_meta( $id, self::CORE_BACKUP, true ), (string) get_post_meta( $id, '_wp_attached_file', true ) ) ) );
		if ( is_array( $backup ) && empty( $backup['deleted'] ) && ! empty( $backup['file'] ) ) {
			$keep = array_merge( $keep, array_values( self::clean_set( $backup ) ) );
		}
		if ( $later ) {
			// What something used before may be free by now.
			$kept = self::file_list( $id, self::KEPT );
			$left = array_values( array_unique( array_diff( array_merge( $left, $due, $due ? $kept : array() ), $keep ) ) );
			$used = $left ? self::must_stay( $id, $left, $keep, array(), $left[0] ) : array();
			$left = array_diff( $left, $used );
			if ( $due ) {
				// Deleted before, and the name is in use again: not a file of this image.
				$used = array_diff( $used, array_diff( $again, $kept ) );
			}
			self::save_file_list( $id, self::KEPT, $due ? $used : array_merge( $kept, $used ) );
			self::save_file_list( $id, self::LEFT, $left );
			if ( $due ) {
				self::save_later( $id, $rest );
			}
		}
		$keep  = array_merge( $keep, self::file_list( $id, self::KEPT ) );
		$stuck = self::delete_set( $left, array_merge( $keep, self::owned_elsewhere( $id, $left ) ) );
		self::save_file_list( $id, self::LEFT, $stuck );
		if ( $stuck && ! $later ) {
			Stamp_My_Photos_Log::add(
				/* translators: %s: list of files. */
				sprintf( __( 'These files could not be deleted: %s. It is tried again when you open the image in the Media Library.', 'stamp-my-photos' ), implode( ', ', array_map( 'wp_basename', $stuck ) ) ),
				$stuck[0]
			);
		}
	}

	/**
	 * Stores the list of files that go later, or removes an empty one.
	 *
	 * @param int   $id   Attachment ID.
	 * @param array $entries Entries: { time, files }.
	 */
	private static function save_later( $id, array $entries ) {
		if ( $entries ) {
			update_post_meta( $id, self::LATER, wp_slash( $entries ) );
		} else {
			delete_post_meta( $id, self::LATER );
		}
	}

	/**
	 * Whether every file of a set is there and whole.
	 *
	 * @param array  $set    Files (relative), by role.
	 * @param array  $wanted Sizes that must be among them: name => { width,
	 *                       height, crop }.
	 * @param string $source Path of the file they were made from.
	 * @return bool
	 */
	private static function complete( array $set, array $wanted, $source ) {
		$uploads = wp_get_upload_dir();
		foreach ( array_unique( $set ) as $rel ) {
			if ( ! Stamp_My_Photos_Jpeg::is_whole( path_join( $uploads['basedir'], $rel ) ) ) {
				return false;
			}
		}
		$dims = wp_getimagesize( $source );
		foreach ( $dims ? $wanted : array() as $name => $size ) {
			if ( isset( $set[ 'size:' . $name ] ) || ! is_array( $size ) ) {
				continue;
			}
			$size += array(
				'width'  => 0,
				'height' => 0,
				'crop'   => false,
			);
			// Not every photo is large enough for every size.
			if ( image_resize_dimensions( $dims[0], $dims[1], (int) $size['width'], (int) $size['height'], $size['crop'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Saves the backup record. Saving unslashes, and the record holds
	 * JSON-escaped addresses, so it is slashed first.
	 *
	 * @param int   $id     Attachment ID.
	 * @param array $record Record.
	 */
	private static function save_record( $id, array $record ) {
		update_post_meta( $id, self::BACKUP, wp_slash( $record ) );
	}

	/**
	 * The files of a set, and the copies next to them, that must not be
	 * deleted after a run, with a line in the log that says why.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string[] $files Files about to be deleted (relative).
	 * @param array    $now   Files the image uses after the run (relative).
	 * @param int[]    $posts Posts this run changed.
	 * @param string   $name  File name for the log.
	 * @return string[]
	 */
	private static function must_stay( $id, array $files, array $now, array $posts, $name ) {
		$files = array_merge( $files, self::copies_of( $files ) );
		foreach ( $posts as $post_id ) {
			if ( self::being_edited( $post_id ) ) {
				// Opened while it was being changed: that editor may hold the
				// old addresses and save them again.
				Stamp_My_Photos_Log::add( __( 'The old files were not deleted, because a post that uses them was opened in the editor during the run.', 'stamp-my-photos' ), $name );
				return array_values( array_diff( $files, $now ) );
			}
		}
		self::$unsure = false;
		$kept         = array_merge( self::in_use( $id, $files ), self::owned_elsewhere( $id, $files ) );
		$kept         = array_values( array_diff( array_unique( $kept ), $now ) );
		$new          = implode( ', ', array_map( 'wp_basename', array_diff( $kept, self::file_list( $id, self::KEPT ) ) ) );
		if ( '' !== $new ) {
			Stamp_My_Photos_Log::add(
				self::$unsure
					/* translators: %s: list of files. */
					? sprintf( __( 'Not deleted, because the search for places that still use them could not be finished: %s', 'stamp-my-photos' ), $new )
					/* translators: %s: list of files. */
					: sprintf( __( 'Not deleted, because something else on this site still uses them: %s', 'stamp-my-photos' ), $new ),
				$name
			);
		}
		return $kept;
	}

	/**
	 * What to put back in a post that was changed: for each new address the
	 * old one or, when several old addresses became the same new one, the old
	 * one of each place in order.
	 *
	 * @param array $hits Replacements in a text, from swap().
	 * @return array{r: array<string, string|string[]>}
	 */
	private static function way_back( array $hits ) {
		$back = array();
		foreach ( $hits as $hit ) {
			$back[ $hit[1] ][] = $hit[0];
		}
		foreach ( $back as $new => $olds ) {
			$back[ $new ] = 1 === count( array_unique( $olds ) ) ? $olds[0] : $olds;
		}
		return array( 'r' => $back );
	}

	/**
	 * Joins the post record of the first run (stamped to clean addresses)
	 * with the replacements of a later run (stamped to newer ones), so that
	 * Remove still finds the exact clean address of every place.
	 *
	 * @param array $first Post records of the backup record.
	 * @param array $later Replacements per post, from apply_to_posts().
	 * @return array
	 */
	private static function join_records( array $first, array $later ) {
		foreach ( $later as $post_id => $hits ) {
			if ( ! isset( $first[ $post_id ]['r'] ) ) {
				continue; // Written since the first run: Remove maps it by role.
			}
			$was   = $first[ $post_id ]['r'];
			$count = array_count_values( array_column( $hits, 0 ) );
			$nth   = array();
			$known = array();
			foreach ( $hits as $hit ) {
				list( $stamped, $new ) = $hit;
				if ( isset( $was[ $stamped ] ) ) {
					$nth[ $stamped ] = isset( $nth[ $stamped ] ) ? $nth[ $stamped ] + 1 : 0;
					$known[]         = array( self::nth_address( $was[ $stamped ], $nth[ $stamped ], $count[ $stamped ] ), $new );
				}
			}
			$first[ $post_id ] = self::way_back( $known );
		}
		return $first;
	}

	/**
	 * The address for one place in a text.
	 *
	 * @param string|string[] $to    Address, or one for each place in order.
	 * @param int             $n     Which place, from 0.
	 * @param int             $count Number of places in the text. If it is not
	 *                               the number in the list, the text was
	 *                               changed and the order says nothing.
	 * @return string
	 */
	private static function nth_address( $to, $n, $count ) {
		if ( ! is_array( $to ) ) {
			return (string) $to;
		}
		return count( $to ) === $count ? $to[ $n ] : $to[0];
	}

	/**
	 * Restores the clean version of a watermarked image, or undoes a run that
	 * did not finish.
	 *
	 * @param int  $id   Attachment ID.
	 * @param bool $bulk Whether this is part of a bulk run.
	 * @param bool $sure Whether the owner said yes to the question about a
	 *                   file that has changed.
	 * @return array|WP_Error
	 */
	public static function remove( $id, $bulk = false, $sure = false ) {
		$id = (int) $id;
		if ( ! self::lock( $id ) ) {
			return new WP_Error( 'stamp_my_photos_busy', __( 'This image is being processed already.', 'stamp-my-photos' ) );
		}
		$result = self::remove_locked( $id, $sure, $bulk );
		self::unlock( $id );
		return $result;
	}

	/**
	 * The part of remove() that runs under the lock.
	 *
	 * @param int  $id   Attachment ID.
	 * @param bool $sure Whether the owner said yes to the question about a
	 *                   file that has changed.
	 * @param bool $bulk Whether this is part of a bulk run.
	 * @return array|WP_Error
	 */
	private static function remove_locked( $id, $sure, $bulk ) {
		wp_cache_delete( $id, 'post_meta' );
		$meta   = get_post_meta( $id, self::META, true );
		$backup = get_post_meta( $id, self::BACKUP, true );

		if ( is_array( $backup ) && ! empty( $backup['pending'] ) ) {
			$content = self::rollback( $id );
			if ( is_wp_error( $content ) ) {
				return $content;
			}
			return array(
				'posts' => $content['posts'],
				'urls'  => $content['urls'],
				'url'   => wp_get_attachment_url( $id ),
			);
		}
		// A Remove that died after it started to change the attachment.
		$resume = is_array( $backup ) && ! empty( $backup['removing'] ) && is_array( $backup['removing'] );
		if ( ! $resume && ( ! is_array( $meta ) || empty( $meta['mode'] ) ) ) {
			return new WP_Error( 'stamp_my_photos_not_marked', __( 'This image is not watermarked.', 'stamp-my-photos' ) );
		}
		if ( ! $resume && 'upload' === $meta['mode'] ) {
			// Its public files were never clean: make new ones from the private copy.
			return '' !== Stamp_My_Photos_Clean::path( $id )
				? self::again_locked( $id, false, $sure, $bulk )
				: new WP_Error( 'stamp_my_photos_upload', __( 'This image was watermarked on upload, and no clean copy was kept.', 'stamp-my-photos' ) );
		}
		if ( ! is_array( $backup ) || ! empty( $backup['deleted'] ) || empty( $backup['file'] ) ) {
			return new WP_Error( 'stamp_my_photos_no_backup', __( 'The clean files were deleted, so the watermark cannot be removed.', 'stamp-my-photos' ) );
		}
		$uploads = wp_get_upload_dir();
		$old_set = self::file_set( $backup['meta'], $backup['file'], ! empty( $backup['edited'] ) );
		if ( ! file_exists( path_join( $uploads['basedir'], $old_set['full'] ) ) ) {
			return new WP_Error( 'stamp_my_photos_no_backup', __( 'The clean files are missing, so the watermark cannot be removed.', 'stamp-my-photos' ) );
		}
		$cur_rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( ! $resume ) {
			if ( self::is_edited( $id, $cur_rel ) && ( empty( $backup['stamped'] ) || $backup['stamped'] !== $cur_rel ) ) {
				return self::edited_since();
			}
			$clean = isset( $old_set['original'] ) ? path_join( $uploads['basedir'], $old_set['original'] ) : '';
			$may   = self::may_redo( $id, is_file( $clean ) ? $clean : path_join( $uploads['basedir'], $old_set['full'] ), $meta, $sure, $bulk );
			if ( is_wp_error( $may ) ) {
				return $may;
			}
		}

		if ( $resume ) {
			$cur_set = $backup['removing']['set'];
			$extra   = $backup['removing']['extra'];
		} else {
			$cur_meta = wp_get_attachment_metadata( $id, true );
			$cur_set  = self::file_set( is_array( $cur_meta ) ? $cur_meta : array(), $cur_rel );
			// Files the image editor made from the stamped image after Add.
			$extra = array();
			$later = get_post_meta( $id, self::CORE_BACKUP, true );
			if ( is_array( $later ) && $later ) {
				$stem = preg_replace( '/-scaled$/', '', pathinfo( $cur_rel, PATHINFO_FILENAME ) );
				foreach ( self::core_backup_files( $later, $cur_rel ) as $rel ) {
					if ( false !== strpos( wp_basename( $rel ), $stem ) ) {
						$extra[ 'extra|' . count( $extra ) ] = $rel;
					}
				}
			}
		}
		$swap = array_merge( $cur_set, $extra );
		$busy = self::open_in_editor( $swap );
		if ( is_wp_error( $busy ) ) {
			return $busy;
		}

		$content = self::restore_posts( $id, self::find_posts( $swap ), $swap, $old_set, $backup );
		if ( is_wp_error( $content ) ) {
			// Nothing else changed yet: posts already done use the clean files,
			// which are still there, and running Remove again finishes the rest.
			return $content;
		}
		self::swap_revisions( $swap, self::url_map( $swap, $old_set ) );

		if ( ! $resume ) {
			// From here on the attachment changes: note what is left to do.
			$backup['removing'] = array(
				'set'   => $cur_set,
				'extra' => $extra,
			);
			self::save_record( $id, $backup );
		}
		update_post_meta( $id, '_wp_attached_file', $backup['file'] );
		wp_update_attachment_metadata( $id, $backup['meta'] );
		if ( ! empty( $backup['core_backup'] ) && is_array( $backup['core_backup'] ) ) {
			update_post_meta( $id, self::CORE_BACKUP, $backup['core_backup'] );
		} else {
			delete_post_meta( $id, self::CORE_BACKUP );
		}
		self::drop_builder_caches();
		// All of them: SEO plugins read the image's address when a post is
		// saved, and the posts above were saved before it changed.
		self::refresh_posts( $id );
		self::let_go( $id, $swap, array_values( self::clean_set( $backup ) ), $content['ids'], self::wait() );
		delete_post_meta( $id, self::META );
		delete_post_meta( $id, self::BACKUP );
		self::finish_deleting( $id );
		self::changed();

		/**
		 * Fires after the watermark was removed from an image.
		 *
		 * @param int   $id     Attachment ID.
		 * @param array $counts Counts of updated posts and URLs.
		 */
		do_action(
			'stamp_my_photos_removed',
			$id,
			array(
				'posts' => $content['posts'],
				'urls'  => $content['urls'],
			)
		);

		return array(
			'posts' => $content['posts'],
			'urls'  => $content['urls'],
			'url'   => wp_get_attachment_url( $id ),
		);
	}

	/**
	 * Shutdown handler: undoes runs that did not reach the end of add(), and
	 * releases every lock this request still holds.
	 */
	public static function shutdown() {
		// A post lock held here belongs to a save that died: the rollback
		// below needs it.
		foreach ( array_keys( self::$post_locks ) as $post_id ) {
			self::unlock_post( $post_id );
		}
		foreach ( array_keys( self::$running ) as $id ) {
			self::rollback( $id );
		}
		foreach ( array_keys( self::$image_locks ) as $id ) {
			self::finish_deleting( $id );
			self::unlock( $id );
		}
	}

	/**
	 * Every file on disk that WordPress made from a file this plugin wrote.
	 *
	 * Core can write a size file before it records it in the metadata. Those
	 * are the names core makes from the "-wm" file: itself, its "-scaled" or
	 * "-rotated" copy and "-WxH" sizes. Nothing looser: a later upload of a
	 * file with this name is called "<name>-1.jpg".
	 *
	 * @param string $new_file File this plugin wrote (relative).
	 * @return string[] Files (relative).
	 */
	private static function made_files( $new_file ) {
		$stem = pathinfo( (string) $new_file, PATHINFO_FILENAME );
		if ( ! preg_match( '/-(?:wm|nowm-)[0-9a-f]{6}$/', $stem ) ) {
			return array();
		}
		$uploads = wp_get_upload_dir();
		$dir     = self::dir_of( $new_file );
		$names   = @scandir( path_join( $uploads['basedir'], untrailingslashit( $dir ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$pattern = '/^' . preg_quote( $stem, '/' ) . '(?:-scaled|-rotated)?(?:-[0-9]+x[0-9]+)?\.[a-z0-9]+$/i';
		$out     = array();
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( preg_match( $pattern, $name ) ) {
				$out[] = $dir . $name;
			}
		}
		return $out;
	}

	/**
	 * Puts an attachment back as it was before an unfinished run of
	 * add_locked(): posts, attached file, metadata, watermark records;
	 * deletes the new files.
	 *
	 * Uses what was recorded in memory when the run is still in this request,
	 * otherwise maps the new addresses back to the old ones (the "-wm" name
	 * with its random part only exists because of this run).
	 *
	 * When a post cannot be put back (another run holds it), nothing else is
	 * undone: the record stays "pending" and Remove finishes the undo later.
	 *
	 * @param int $id Attachment ID.
	 * @return array{posts:int, urls:int}|WP_Error
	 */
	private static function rollback( $id ) {
		wp_cache_delete( $id, 'post_meta' );
		$backup = get_post_meta( $id, self::BACKUP, true );
		$saved  = isset( self::$running[ $id ] ) ? self::$running[ $id ]['posts'] : array();
		unset( self::$running[ $id ] );
		$counts = array(
			'posts' => 0,
			'urls'  => 0,
		);
		if ( ! is_array( $backup ) || empty( $backup['pending'] ) || empty( $backup['file'] ) ) {
			return $counts;
		}
		$old_meta = is_array( $backup['meta'] ) ? $backup['meta'] : array();
		$old_set  = self::file_set( $old_meta, $backup['file'], ! empty( $backup['edited'] ) );
		$cur_rel  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$cur_meta = get_post_meta( $id, '_wp_attachment_metadata', true );
		$cur_set  = self::file_set( is_array( $cur_meta ) ? $cur_meta : array(), $cur_rel );
		$leftover = array();
		if ( ! empty( $backup['new_file'] ) ) {
			$leftover = self::made_files( $backup['new_file'] );
			// The run may have died before the attachment got its new sizes: the
			// files it had before are not this run's.
			$stem    = pathinfo( $backup['new_file'], PATHINFO_FILENAME );
			$cur_set = array_filter(
				$cur_set,
				static function ( $rel ) use ( $stem ) {
					return 0 === strpos( wp_basename( $rel ), $stem );
				}
			);
			// Only when no role names it yet: a second entry for the same file
			// would send links to the original to the "-scaled" copy.
			if ( ! in_array( $backup['new_file'], $cur_set, true ) ) {
				$cur_set['new'] = $backup['new_file'];
			}
		}

		foreach ( $saved as $post_id => $entry ) {
			if ( ! self::lock_post( $post_id ) ) {
				return self::post_busy( $post_id );
			}
			$now = self::content( $post_id );
			// Unchanged since this run wrote it: back exactly as it was.
			// Changed since (another run swapped another image): only this
			// run's replacements are undone.
			$back = md5( $now ) === $entry['h'] ? $entry['b'] : self::swap( $now, $entry['r'] );
			if ( $back !== $now && self::save_content( $post_id, $back, $now ) ) {
				++$counts['posts'];
			}
			self::unlock_post( $post_id );
		}
		if ( $cur_rel !== $backup['file'] ) {
			$left = self::restore_posts( $id, self::find_posts( $cur_set ), $cur_set, $old_set, $backup );
			if ( is_wp_error( $left ) ) {
				return $left;
			}
			self::swap_revisions( $cur_set, self::url_map( $cur_set, $old_set ) );
			$counts['posts'] += $left['posts'];
			$counts['urls']  += $left['urls'];
		}

		if ( $cur_rel !== $backup['file'] || $cur_meta !== $old_meta ) {
			update_post_meta( $id, '_wp_attached_file', $backup['file'] );
			wp_update_attachment_metadata( $id, $old_meta );
		}
		if ( ! empty( $backup['core_backup'] ) && is_array( $backup['core_backup'] ) && ! get_post_meta( $id, self::CORE_BACKUP, true ) ) {
			update_post_meta( $id, self::CORE_BACKUP, $backup['core_backup'] );
		}
		$gone = array_merge( array_values( $cur_set ), $leftover );
		self::delete_set( $gone, array_merge( array_values( self::clean_set( $backup ) ), self::owned_elsewhere( $id, $gone ) ) );
		// An image that had a mark before the run has it again.
		if ( ! empty( $backup['mark'] ) ) {
			update_post_meta( $id, self::META, $backup['mark'] );
		} else {
			delete_post_meta( $id, self::META );
		}
		delete_post_meta( $id, self::LEFT );
		if ( ! empty( $backup['previous'] ) ) {
			self::save_record( $id, $backup['previous'] );
		} else {
			delete_post_meta( $id, self::BACKUP );
		}
		if ( $cur_rel !== $backup['file'] ) {
			self::drop_builder_caches();
			self::refresh_posts( $id );
			self::changed();
		}
		return $counts;
	}

	/**
	 * Files of an attachment, relative to the uploads folder, keyed by role.
	 *
	 * @param array  $meta          Attachment metadata.
	 * @param string $attached_rel  _wp_attached_file value.
	 * @param bool   $skip_original Leave out original_image (edited images:
	 *                              that file is core's pre-edit backup).
	 * @return array<string, string>
	 */
	public static function file_set( array $meta, $attached_rel, $skip_original = false ) {
		$dir = self::dir_of( $attached_rel );
		$set = array( 'full' => $dir . wp_basename( $attached_rel ) );
		if ( ! $skip_original && ! empty( $meta['original_image'] ) ) {
			$set['original'] = $dir . $meta['original_image'];
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $name => $size ) {
				if ( ! empty( $size['file'] ) ) {
					$set[ 'size:' . $name ] = $dir . $size['file'];
				}
			}
		}
		return $set;
	}

	/**
	 * Files listed in core's image editor backup, relative to uploads.
	 *
	 * @param array|null $sizes        _wp_attachment_backup_sizes value.
	 * @param string     $attached_rel Attached file, for the folder.
	 * @return string[]
	 */
	private static function core_backup_files( $sizes, $attached_rel ) {
		$out = array();
		if ( ! is_array( $sizes ) ) {
			return $out;
		}
		$dir = self::dir_of( $attached_rel );
		foreach ( $sizes as $key => $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) ) {
				$out[ 'core:' . $key ] = $dir . $size['file'];
			}
		}
		return $out;
	}

	/**
	 * The pre-edit files of an image edited in core's image editor: the
	 * full-resolution upload (original_image) and every file in core's editor
	 * backup, less the files of $current. Keyed "pre|<role>|<n>", where role
	 * is the role of the file in a file_set() ("full", "original",
	 * "size:<name>") that takes its place.
	 *
	 * @param array      $meta         Attachment metadata (before the run).
	 * @param string     $attached_rel _wp_attached_file value (before the run).
	 * @param array|null $core_backup  _wp_attachment_backup_sizes value.
	 * @param array      $current      Files of the current (edited) version.
	 * @return array<string, string>
	 */
	private static function pre_edit_set( array $meta, $attached_rel, $core_backup, array $current ) {
		$seen = array_flip( array_values( $current ) );
		$out  = array();
		$n    = 0;
		$add  = static function ( $role, $rel ) use ( &$seen, &$out, &$n ) {
			if ( '' !== $rel && ! isset( $seen[ $rel ] ) ) {
				$key          = 'pre|' . $role . '|' . $n;
				$out[ $key ]  = $rel;
				$seen[ $rel ] = true;
				++$n;
			}
		};
		if ( ! empty( $meta['original_image'] ) ) {
			$add( 'original', self::dir_of( $attached_rel ) . $meta['original_image'] );
		}
		foreach ( self::core_backup_files( $core_backup, $attached_rel ) as $key => $rel ) {
			// Core's keys: "full-orig", "<size>-orig", and "<size>-<time>"
			// (time() and three random digits) for the versions of later edits.
			$name = preg_replace( '/-(?:orig|[0-9]{13,})$/', '', substr( $key, strlen( 'core:' ) ) );
			$add( 'full' === $name ? 'full' : 'size:' . $name, $rel );
		}
		return $out;
	}

	/**
	 * The file_set() role a pre_edit_set() key stands for.
	 *
	 * @param string $key Key from pre_edit_set().
	 * @return string
	 */
	private static function pre_edit_role( $key ) {
		$parts = explode( '|', $key );
		return isset( $parts[1] ) ? $parts[1] : 'full';
	}

	/**
	 * Folder part of a relative upload path, with a trailing slash, or ''.
	 *
	 * @param string $rel Relative path.
	 * @return string
	 */
	private static function dir_of( $rel ) {
		$dir = dirname( (string) $rel );
		return ( '.' === $dir || '' === $dir ) ? '' : trailingslashit( $dir );
	}

	/**
	 * A path relative to the uploads folder.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private static function relative( $path ) {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$path    = wp_normalize_path( $path );
		return 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : $path;
	}

	/**
	 * The copies in another format that image optimisers put next to files:
	 * "photo.jpg.webp", "photo-jpg.webp" or "photo.webp" for "photo.jpg".
	 *
	 * @param string[] $rels Files (relative).
	 * @return string[] Files that are there (relative), but not in $rels.
	 */
	private static function copies_of( array $rels ) {
		$uploads = wp_get_upload_dir();
		$out     = array();
		foreach ( array_unique( $rels ) as $rel ) {
			$path = path_join( $uploads['basedir'], $rel );
			$name = pathinfo( $rel );
			$ext  = isset( $name['extension'] ) ? $name['extension'] : '';
			$dir  = self::dir_of( $rel );
			foreach ( array( 'webp', 'avif' ) as $type ) {
				foreach ( array( "$rel.$type", "$dir{$name['filename']}-$ext.$type" ) as $copy ) {
					if ( is_file( path_join( $uploads['basedir'], $copy ) ) ) {
						$out[] = $copy;
					}
				}
				// This name can also be that of another picture.
				$copy = "$dir{$name['filename']}.$type";
				if ( $type !== $ext && is_file( path_join( $uploads['basedir'], $copy ) ) && is_file( $path ) ) {
					$one = wp_getimagesize( $path );
					$two = wp_getimagesize( path_join( $uploads['basedir'], $copy ) );
					if ( $one && $two && $one[0] === $two[0] && $one[1] === $two[1] ) {
						$out[] = $copy;
					}
				}
			}
		}
		return array_values( array_diff( array_unique( $out ), $rels ) );
	}

	/**
	 * Deletes the files of $set that are not part of $keep, each with the
	 * copies that image optimisers put next to it.
	 *
	 * @param array $set  Files to delete (relative).
	 * @param array $keep Files to keep (relative).
	 * @return string[] Files of the set that are still there (relative).
	 */
	private static function delete_set( array $set, array $keep ) {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$paths   = array();
		foreach ( array_diff( array_unique( array_map( 'strval', $set ) ), $keep, array( '' ) ) as $rel ) {
			// Only ever delete inside this site's uploads folder: no "..", no
			// absolute paths, and not the folders of a network's other sites.
			if ( is_multisite() && is_main_site() && 0 === stripos( $rel, 'sites/' ) ) {
				continue;
			}
			if ( preg_match( '#(^|[\\\\/])\.\.?([\\\\/]|$)#', $rel ) || '/' === $rel[0] || '\\' === $rel[0] || preg_match( '#^[a-zA-Z]:#', $rel ) ) {
				continue;
			}
			$path = wp_normalize_path( path_join( $uploads['basedir'], $rel ) );
			if ( 0 !== strpos( $path, $base ) ) {
				continue;
			}
			$paths[ $path ] = $rel;
		}
		// Someone may have uploaded a photo with such a name.
		$copies = self::copies_of( array_values( $paths ) );
		foreach ( array_diff( $copies, $keep, self::owned_elsewhere( 0, $copies ) ) as $rel ) {
			$paths[ wp_normalize_path( path_join( $uploads['basedir'], $rel ) ) ] = $rel;
		}
		$stuck = array();
		foreach ( $paths as $path => $rel ) {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
				clearstatcache( true, $path );
				if ( file_exists( $path ) ) {
					$stuck[] = $rel;
				}
			}
		}
		return $stuck;
	}

	/**
	 * Path of the uploads folder as it appears in URLs ("wp-content/uploads/").
	 *
	 * @return string
	 */
	private static function url_prefix() {
		$uploads = wp_get_upload_dir();
		$prefix  = trim( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ), '/' );
		return '' === $prefix ? '' : $prefix . '/';
	}

	/**
	 * The ways a file's address is written in post content: plain, with
	 * slashes escaped (JSON block attributes), and with the file name
	 * percent-encoded (non-ASCII names), in both forms.
	 *
	 * @param string $rel Relative file path.
	 * @return string[]
	 */
	private static function forms( $rel ) {
		$path  = self::url_prefix() . $rel;
		$forms = array( $path, str_replace( '/', '\\/', $path ) );
		$enc   = self::url_prefix() . self::dir_of( $rel ) . rawurlencode( wp_basename( $rel ) );
		if ( $enc !== $path ) {
			$forms[] = $enc;
			$forms[] = str_replace( '/', '\\/', $enc );
		}
		return $forms;
	}

	/**
	 * Whether a file name has no character that could end an HTML attribute
	 * or start a tag.
	 *
	 * @param string $rel File (relative).
	 * @return bool
	 */
	private static function is_plain( $rel ) {
		return ! preg_match( '/[<>"\'`\\\\\x00-\x1f]/', (string) $rel );
	}

	/**
	 * Address replacements from one file set to another, role by role. A
	 * role the target lacks maps to the target's full file, unless another
	 * role with the same file has its own target. A target whose name could
	 * break out of an HTML attribute is left out: posts are saved without the
	 * usual HTML filter, see save_content().
	 *
	 * @param array $from Files (relative), by role.
	 * @param array $to   Files (relative), by role.
	 * @return array<string, string>
	 */
	private static function url_map( array $from, array $to ) {
		$map = array();
		foreach ( array_intersect_key( $from, $to ) + $from as $role => $rel ) {
			$goal = (string) ( isset( $to[ $role ] ) ? $to[ $role ] : $to['full'] );
			if ( ! self::is_plain( $goal ) ) {
				continue;
			}
			$old = self::forms( $rel );
			$new = self::forms( $goal );
			foreach ( $old as $i => $form ) {
				if ( ! isset( $map[ $form ] ) ) {
					$map[ $form ] = isset( $new[ $i ] ) ? $new[ $i ] : $new[ $i % 2 ];
				}
			}
		}
		foreach ( $map as $old => $new ) {
			if ( $old === $new ) {
				unset( $map[ $old ] );
			}
		}
		return $map;
	}

	/**
	 * Finds the addresses of this site's files in a text.
	 *
	 * A hit must be a whole address: "photo.jpg" is not found in
	 * "sunny-photo.jpg" or "photo.jpg.webp". It must also be on this site:
	 * other WordPress sites use the same folder names, and cameras the same
	 * file names. Only for the "-wm" names, which nothing but this plugin
	 * makes, the host does not matter.
	 *
	 * @param string   $text  Text.
	 * @param string[] $forms Addresses without the host, from forms().
	 * @return array<int, array{0:int, 1:string}> Offset and address, in order.
	 */
	private static function locate( $text, array $forms ) {
		$found = array();
		$text  = (string) $text;
		$forms = array_values( array_unique( array_map( 'strval', $forms ) ) );
		// In parts: a photo can have dozens of sizes, and a pattern has a limit.
		foreach ( array_chunk( $forms, 100 ) as $part ) {
			$quoted = array();
			foreach ( $part as $form ) {
				$quoted[] = preg_quote( $form, '~' );
			}
			$pattern = '~(?<![\w.%-])(?:' . implode( '|', $quoted ) . ')(?![\w%-]|\.\w)~';
			if ( ! preg_match_all( $pattern, $text, $hits, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $hits[0] as $hit ) {
				if ( preg_match( '/-(?:wm|nowm-)[0-9a-f]{6}(?:-[a-z0-9]+)*\.[a-z0-9]+$/i', $hit[0] ) || self::is_ours( $text, $hit[1] ) ) {
					$found[ $hit[1] ] = array( $hit[1], $hit[0] );
				}
			}
		}
		ksort( $found );
		return array_values( $found );
	}

	/**
	 * Whether the address that a file path is part of belongs to this site:
	 * one of its hosts, an address without a host, or WordPress.com's image
	 * CDN, which has the site's host in the path (i0.wp.com/<host>/...).
	 *
	 * @param string $text Text.
	 * @param int    $at   Offset of the path in the text.
	 * @return bool
	 */
	private static function is_ours( $text, $at ) {
		$before = substr( $text, max( 0, $at - 300 ), min( 300, $at ) );
		$length = strcspn( strrev( $before ), " \t\r\n\"'<>()" );
		$lead   = $length ? str_replace( '\\/', '/', substr( $before, -$length ) ) : '';
		$prefix = self::url_prefix();
		$slash  = strrpos( $lead, '//' );
		if ( false === $slash ) {
			// An address without a scheme: from the root, relative, or with a host.
			$first = strtolower( (string) strtok( $lead, '/' ) );
			if ( preg_match( '/^[a-z0-9-]+(?:\.[a-z0-9-]+)+(?::\d+)?$/', $first ) ) {
				$path = explode( '/', $lead );
			} else {
				return '' !== $prefix || '/' === $lead;
			}
		} else {
			$path = explode( '/', substr( $lead, $slash + 2 ) );
		}
		$host = strtolower( (string) array_shift( $path ) );
		if ( preg_match( '/^i[0-9]\.wp\.com$/', $host ) ) {
			$host = strtolower( (string) array_shift( $path ) );
		}
		if ( ! in_array( preg_replace( '/:\d+$/', '', $host ), self::hosts(), true ) ) {
			return false;
		}
		// Uploads served from the top of a host: a file in some other folder
		// there is another file.
		return '' !== $prefix || array( '' ) === $path;
	}

	/**
	 * The hosts this site's uploads are found under, with and without "www.".
	 *
	 * @return string[]
	 */
	private static function hosts() {
		$uploads = wp_get_upload_dir();
		$hosts   = array();
		foreach ( array( home_url(), site_url(), $uploads['baseurl'], get_option( 'home' ), get_option( 'siteurl' ) ) as $url ) {
			$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
			if ( '' !== $host ) {
				$bare    = preg_replace( '/^www\./', '', $host );
				$hosts[] = $bare;
				$hosts[] = 'www.' . $bare;
			}
		}

		/**
		 * Filters the hosts whose image addresses are updated in posts. Add
		 * the site's earlier address, or an image CDN, if posts use it.
		 *
		 * @param string[] $hosts Host names in lower case, without a port.
		 */
		return array_values( array_unique( (array) apply_filters( 'stamp_my_photos_hosts', $hosts ) ) );
	}

	/**
	 * Replaces addresses in a text.
	 *
	 * @param string $text Text.
	 * @param array  $map  Old address => new address (or a list, see
	 *                     nth_address()).
	 * @param array  $hits Set to the replacements made, in order: old address
	 *                     and new address.
	 * @return string
	 */
	private static function swap( $text, array $map, &$hits = array() ) {
		$found = self::locate( $text, array_keys( $map ) );
		$count = array_count_values( array_column( $found, 1 ) );
		$nth   = array();
		$hits  = array();
		$out   = '';
		$at    = 0;
		foreach ( $found as $hit ) {
			list( $start, $form ) = $hit;
			$nth[ $form ]         = isset( $nth[ $form ] ) ? $nth[ $form ] + 1 : 0;
			if ( $start < $at ) {
				continue;
			}
			$new    = self::nth_address( $map[ $form ], $nth[ $form ], $count[ $form ] );
			$out   .= substr( $text, $at, $start - $at ) . $new;
			$at     = $start + strlen( $form );
			$hits[] = array( $form, $new );
		}
		return $out . substr( $text, $at );
	}

	/**
	 * Posts (any type but revisions and attachments) whose content mentions
	 * one of the files of a set.
	 *
	 * @param array $set       Files (relative).
	 * @param int   $since     Only posts saved since this time, 0 for all.
	 * @param bool  $revisions Only revisions and autosaves instead.
	 * @return int[]
	 */
	private static function find_posts( array $set, $since = 0, $revisions = false ) {
		global $wpdb;
		$where = self::stem_where( $set );
		if ( ! $where ) {
			return array();
		}
		// A minute earlier: web servers of one site may differ a little.
		$args = array_merge( array( $revisions ? 1 : 0, $since ? gmdate( 'Y-m-d H:i:s', $since - MINUTE_IN_SECONDS ) : '0000-00-00 00:00:00' ), $where[1] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where[0] only holds "post_content LIKE %s" placeholders.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type <> 'attachment' AND ( post_type = 'revision' ) = %d AND post_modified_gmt >= %s AND ({$where[0]})", $args ) );
		return array_map( 'intval', $ids );
	}

	/**
	 * SQL condition (with its LIKE arguments) matching post content that
	 * mentions one of the files of a set, by its path less the extension and
	 * any "-WxH" size suffix. The path, not only the name: "1.jpg" would match
	 * nearly every post. A path that contains a shorter one is covered by it.
	 *
	 * @param array $set Files (relative).
	 * @return array{0:string, 1:string[]}|null
	 */
	private static function stem_where( array $set ) {
		global $wpdb;
		$prefix = self::url_prefix();
		$stems  = array();
		foreach ( $set as $rel ) {
			$stem = preg_replace( '/-[0-9]+x[0-9]+$/', '', pathinfo( (string) $rel, PATHINFO_FILENAME ) );
			if ( '' === $stem ) {
				continue;
			}
			foreach ( array( $stem, rawurlencode( $stem ) ) as $name ) {
				$path    = ( '' === $prefix ? '/' : $prefix ) . self::dir_of( $rel ) . $name;
				$stems[] = $path;
				$stems[] = str_replace( '/', '\\/', $path );
			}
		}
		$stems = array_values( array_unique( $stems ) );
		usort(
			$stems,
			static function ( $a, $b ) {
				return strlen( $a ) - strlen( $b );
			}
		);
		$short = array();
		foreach ( $stems as $stem ) {
			foreach ( $short as $have ) {
				if ( false !== strpos( $stem, $have ) ) {
					continue 2;
				}
			}
			$short[] = $stem;
		}
		if ( ! $short ) {
			return null;
		}
		$args = array();
		foreach ( $short as $stem ) {
			$args[] = '%' . $wpdb->esc_like( $stem ) . '%';
		}
		return array( implode( ' OR ', array_fill( 0, count( $args ), 'post_content LIKE %s' ) ), $args );
	}

	/**
	 * The files of a list that something on the site still names: the content
	 * or excerpt of a post, a comment, a custom field, an option (widgets,
	 * theme settings) or a table that another plugin made (sliders).
	 *
	 * This decides what may be deleted, so it looks for the file name in any
	 * form of address, on any host. Only a name that follows another
	 * year/month folder is taken for another file. One file kept too many does
	 * no harm.
	 *
	 * @param int   $id   Attachment ID whose own records do not count.
	 * @param array $rels Files (relative).
	 * @return string[]
	 */
	private static function in_use( $id, array $rels ) {
		global $wpdb;
		$rels   = array_values( array_unique( array_filter( array_map( 'strval', $rels ) ) ) );
		$own    = array( '_wp_attached_file', '_wp_attachment_metadata', self::CORE_BACKUP, self::META, self::BACKUP, self::LEFT, self::KEPT, self::LATER, Stamp_My_Photos_Clean::META );
		$own    = "'" . implode( "','", $own ) . "'";
		$id     = (int) $id;
		$places = array(
			array( $wpdb->posts, 'ID', array( 'post_content', 'post_excerpt' ), "post_type NOT IN ('revision','attachment')" ),
			array( "{$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id", 'm.meta_id', array( 'm.meta_value' ), "m.post_id <> $id AND m.meta_key NOT IN ($own) AND ( p.post_type IS NULL OR p.post_type <> 'revision' )" ),
			array( $wpdb->options, 'option_id', array( 'option_value' ), "option_name NOT REGEXP '^(_transient_|_site_transient_|stamp_my_photos_)'" ),
			array( $wpdb->termmeta, 'meta_id', array( 'meta_value' ), '1 = 1' ),
			array( $wpdb->usermeta, 'umeta_id', array( 'meta_value' ), '1 = 1' ),
			array( $wpdb->comments, 'comment_ID', array( 'comment_content' ), '1 = 1' ),
			array( $wpdb->commentmeta, 'meta_id', array( 'meta_value' ), '1 = 1' ),
		);
		$sites  = is_multisite() ? get_sites(
			array(
				'fields'       => 'ids',
				'site__not_in' => array( get_current_blog_id() ),
				'number'       => 101,
			)
		) : array();
		if ( count( $sites ) > 100 ) {
			// Too many to search. When in doubt, the files stay.
			self::$unsure = true;
			return $rels;
		}
		foreach ( $sites as $site ) {
			$places[] = array( $wpdb->get_blog_prefix( $site ) . 'posts', 'ID', array( 'post_content', 'post_excerpt' ), "post_type NOT IN ('revision','attachment')" );
		}
		$used = array();
		foreach ( $places as $place ) {
			try {
				foreach ( $rels ? self::mentions( $place, $rels ) : array() as $row ) {
					$used = array_merge( $used, self::named_in( implode( ' ', $row ), $rels ) );
					$rels = array_diff( $rels, $used );
					if ( ! $rels ) {
						return $used;
					}
				}
			} catch ( RuntimeException $e ) {
				self::$unsure = true;
				return array_merge( $used, $rels );
			}
		}
		return array_merge( $used, self::in_other_tables( $rels ) );
	}

	/**
	 * The files of a list that are named in a table which is not one of those
	 * in_use() reads: tables of plugins, and category descriptions.
	 *
	 * @param string[] $rels Files (relative).
	 * @return string[]
	 */
	private static function in_other_tables( array $rels ) {
		global $wpdb;
		$used   = array();
		$likes  = self::name_likes( $rels );
		$quiet  = $wpdb->suppress_errors(); // A broken table of another plugin is not this plugin's to report.
		$tables = $rels ? self::other_tables() : array();
		if ( null === $tables ) {
			self::$unsure = true;
			$used         = $rels;
			$tables       = array();
		}
		foreach ( $tables as $table => $columns ) {
			$forms = $likes;
			// A few rows at a time: some plugins keep a whole page in one.
			for ( $from = 0; true; $from += 10 ) {
				$rows = self::rows_like( $table, $columns, $forms, $from );
				if ( '' !== $wpdb->last_error && preg_grep( '/[^\x00-\x7F]/', $forms ) ) {
					// A table that cannot hold these letters at all: there, a
					// name with them can only be there as code.
					$forms = preg_grep( '/[^\x00-\x7F]/', $forms, PREG_GREP_INVERT );
					$rows  = self::rows_like( $table, $columns, $forms, $from );
				}
				if ( '' !== $wpdb->last_error || $from >= 500 ) {
					// It cannot be read, or not all of it. When in doubt, the files stay.
					self::$unsure = true;
					$used         = array_merge( $used, $rels );
					$rels         = array();
					break;
				}
				foreach ( $rows as $row ) {
					$used = array_merge( $used, self::named_in( implode( ' ', $row ), $rels ) );
				}
				$rels = array_diff( $rels, $used );
				if ( ! $rels || count( $rows ) < 10 ) {
					break;
				}
			}
			if ( ! $rels ) {
				break;
			}
		}
		$wpdb->suppress_errors( $quiet );
		return $used;
	}

	/**
	 * Ten rows of a table that match one of some patterns.
	 *
	 * @param string   $table   Table.
	 * @param string[] $columns Columns to read and to search.
	 * @param string[] $likes   LIKE patterns.
	 * @param int      $from    Number of rows to pass over.
	 * @return array[]
	 */
	private static function rows_like( $table, array $columns, array $likes, $from ) {
		global $wpdb;
		$fields = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
		$match  = array();
		$args   = array_merge( $columns, array( $table ) );
		foreach ( $columns as $column ) {
			foreach ( $likes as $like ) {
				$match[] = '%i LIKE %s';
				array_push( $args, $column, $like );
			}
		}
		$match = $match ? implode( ' OR ', $match ) : '1 = 0';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $fields and $match only hold placeholders. Runs only when files are about to be deleted.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT $fields FROM %i WHERE $match LIMIT %d, 10", array_merge( $args, array( $from ) ) ), ARRAY_A );
	}

	/**
	 * Tables of this site that other plugins made, with their text columns.
	 * Left out are very large ones, and those that only list or log files:
	 * they would keep every old file.
	 *
	 * @return array<string, string[]>|null Columns by table name, null when
	 *                                      the database does not say.
	 */
	private static function other_tables() {
		global $wpdb;
		if ( null !== self::$tables ) {
			return self::$tables;
		}
		$known = array_map( 'strtolower', array( $wpdb->posts, $wpdb->postmeta, $wpdb->options, $wpdb->termmeta, $wpdb->usermeta, $wpdb->comments, $wpdb->commentmeta, $wpdb->users, $wpdb->terms, $wpdb->term_relationships ) );
		$names = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the list is only read when files are about to be deleted.
		$list = (array) $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		self::$tables = array();
		foreach ( $list as $table ) {
			$name = (string) $table['Name'];
			$own  = substr( $name, strlen( $wpdb->prefix ) );
			// A view, or a table that cannot be read, has no engine.
			if ( ! empty( $table['Engine'] ) && (float) $table['Data_length'] < self::TABLE_MAX && ! in_array( strtolower( $name ), $known, true )
				&& ! preg_match( self::INDEXES, $own ) && ! ( is_multisite() && preg_match( '/^[0-9]+_/', $own ) ) ) {
				$names[] = $name;
			}
		}

		/**
		 * Filters the tables of other plugins in which the name of an old
		 * image file is looked for before the file is deleted.
		 *
		 * @param string[] $names Full table names.
		 */
		foreach ( array_filter( (array) apply_filters( 'stamp_my_photos_searched_tables', $names ), 'is_string' ) as $name ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $name ), ARRAY_A ) as $column ) {
				if ( preg_match( '/char|text|json|blob/i', $column['Type'] ) && ! preg_match( self::INDEX_COLUMNS, substr( $name, strlen( $wpdb->prefix ) ) . '.' . $column['Field'] ) ) {
					self::$tables[ $name ][] = (string) $column['Field'];
				}
			}
		}
		// phpcs:enable
		return self::$tables;
	}

	/**
	 * The files of a list that a text names.
	 *
	 * @param string   $text Text from the database.
	 * @param string[] $rels Files (relative).
	 * @return string[]
	 */
	private static function named_in( $text, array $rels ) {
		// JSON escapes slashes, line breaks and letters, more than once when
		// there is JSON inside JSON.
		$text  = (string) preg_replace_callback(
			'/(?:\\\\+u[0-9a-f]{4})+/i',
			static function ( $hit ) {
				return (string) json_decode( '"' . preg_replace( '/\\\\+/', '\\\\', $hit[0] ) . '"' );
			},
			$text
		);
		$text  = str_replace( '\\', '', (string) preg_replace( '/\\\\+[nrt]/', ' ', $text ) );
		$texts = false === strpos( $text, '%' ) ? array( $text ) : array( $text, rawurldecode( $text ) );
		$site  = is_multisite() && ! is_main_site() ? 'sites/' . get_current_blog_id() . '/' : '';
		$named = array();
		foreach ( $rels as $rel ) {
			$name    = wp_basename( $rel );
			$pattern = '~((?:sites/\d+/)?\d{4}/\d{2}/)?(?<![\w.%-])' . preg_quote( $name, '~' ) . '(?![\w%-]|\.\w)~';
			foreach ( $texts as $form ) {
				if ( false === strpos( $form, $name ) || ! preg_match_all( $pattern, $form, $hits ) ) {
					continue;
				}
				foreach ( $hits[1] as $folder ) {
					if ( '' === $folder || substr( $site . self::dir_of( $rel ), -strlen( $folder ) ) === $folder ) {
						$named[] = $rel;
						continue 3;
					}
				}
			}
		}
		return $named;
	}

	/**
	 * Rows of a table that may mention one of some files. They are read a few
	 * at a time: a short file name can turn up in thousands of long posts.
	 *
	 * @param array    $place Table (with any join), its key, the columns to
	 *                        search and a condition. All of it is fixed text
	 *                        from this class.
	 * @param string[] $rels  Files (relative).
	 * @return Generator<array<string, string>>
	 * @throws RuntimeException When the database refuses the search.
	 */
	private static function mentions( array $place, array $rels ) {
		global $wpdb;
		list( $from, $key, $columns, $where ) = $place;

		$likes = self::name_likes( $rels );
		$match = array();
		$args  = array();
		foreach ( $columns as $column ) {
			$match[] = implode( ' OR ', array_fill( 0, count( $likes ), "$column LIKE %s" ) );
			$args    = array_merge( $args, $likes );
		}
		$match  = implode( ' OR ', $match );
		$fields = implode( ', ', $columns );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- names come from this class, IDs are integers, $match only holds "<column> LIKE %s" placeholders. Runs only when files are about to be deleted.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT $key FROM $from WHERE $where AND ( $match )", $args ) );
		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'search' );
		}
		foreach ( array_chunk( $ids, 10 ) as $part ) {
			$part = implode( ',', array_map( 'absint', $part ) );
			$rows = $wpdb->get_results( "SELECT $fields FROM $from WHERE $key IN ( $part )", ARRAY_A );
			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( 'search' );
			}
			foreach ( $rows as $row ) {
				yield $row;
			}
		}
		// phpcs:enable
	}

	/**
	 * LIKE patterns that find every text with one of some file names in it.
	 *
	 * @param string[] $rels Files (relative).
	 * @return string[]
	 */
	private static function name_likes( array $rels ) {
		global $wpdb;
		$stems = array();
		foreach ( $rels as $rel ) {
			$stems[] = preg_replace( '/(?:-scaled|-rotated)?(?:-[0-9]+x[0-9]+)?$/', '', pathinfo( (string) $rel, PATHINFO_FILENAME ) );
		}
		$likes = array();
		foreach ( array_unique( $stems ) as $stem ) {
			// As it is, in an address and in JSON.
			foreach ( array_unique( array( $stem, rawurlencode( $stem ), trim( (string) wp_json_encode( $stem ), '"' ) ) ) as $form ) {
				$form = $wpdb->esc_like( $form );
				foreach ( array( '.', '-' ) as $after ) {
					if ( strlen( $stem ) > 4 ) {
						$likes[] = '%' . $form . $after . '%';
						continue;
					}
					// "1" is in nearly every text: only as the start of a file name.
					$likes[] = $form . $after . '%';
					foreach ( array( '/', '\%2F', '"' ) as $before ) {
						$likes[] = '%' . $before . $form . $after . '%';
					}
				}
			}
		}
		return $likes;
	}

	/**
	 * The files of a list that another attachment uses or keeps.
	 *
	 * @param int   $id   Attachment ID whose own records are ignored.
	 * @param array $rels Files (relative).
	 * @return string[]
	 */
	public static function owned_elsewhere( $id, array $rels ) {
		global $wpdb;
		$rels = array_values( array_unique( array_filter( array_map( 'strval', $rels ) ) ) );
		if ( ! $rels ) {
			return array();
		}
		$keys   = "'" . implode( "','", array( '_wp_attached_file', '_wp_attachment_metadata', self::CORE_BACKUP, self::BACKUP, self::KEPT ) ) . "'";
		$place  = array( $wpdb->postmeta, 'meta_id', array( 'post_id', 'meta_value' ), 'post_id <> ' . (int) $id . " AND meta_key IN ($keys)" );
		$theirs = array();
		try {
			foreach ( self::mentions( $place, $rels ) as $row ) {
				$other = (int) $row['post_id'];
				if ( ! isset( $theirs[ $other ] ) ) {
					$theirs[ $other ] = array_merge(
						self::current_files( $other ),
						array_values( self::core_backup_files( get_post_meta( $other, self::CORE_BACKUP, true ), get_post_meta( $other, '_wp_attached_file', true ) ) ),
						self::record_files( $other, false )
					);
				}
			}
		} catch ( RuntimeException $e ) {
			self::$unsure = true;
			return $rels;
		}
		$owned = $theirs ? array_values( array_intersect( $rels, array_merge( ...array_values( $theirs ) ) ) ) : array();
		// "photo.jpg.webp" is a copy itself: "photo.jpg.avif" does not belong to it.
		$photos = preg_grep( '/\.(?:jpe?g|png|webp)\.(?:webp|avif)$/i', $owned, PREG_GREP_INVERT );
		return array_values( array_unique( array_merge( $owned, array_intersect( $rels, self::copies_of( $photos ) ) ) ) );
	}

	/**
	 * Current content of a post, straight from the database.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function content( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	}

	/**
	 * Refuses when a post that would change is open in the block editor (by
	 * anyone, the current user included): the editor would save its own copy
	 * with the old addresses over the change. A post whose autosave uses the
	 * image counts too: the image may have been inserted since the post was
	 * last saved.
	 *
	 * @param array $set Files whose addresses would change.
	 * @return true|WP_Error
	 */
	private static function open_in_editor( array $set ) {
		global $wpdb;
		// The value is "<time>:<user>". Times have ten digits, so they compare as text.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$open = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_edit_lock' AND meta_value > %s", (string) ( time() - self::lock_window() ) ) );
		if ( ! $open ) {
			return true;
		}
		$open = implode( ',', array_map( 'absint', $open ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- integers.
		$rows  = $wpdb->get_results( "SELECT ID, post_type, post_parent, post_content FROM {$wpdb->posts} WHERE ( ID IN ($open) AND post_type <> 'attachment' ) OR ( post_parent IN ($open) AND post_type = 'revision' AND post_name LIKE '%-autosave-v1' )" );
		$forms = array_merge( ...array_values( array_map( array( __CLASS__, 'forms' ), $set ) ) );
		foreach ( $rows as $row ) {
			if ( self::locate( $row->post_content, $forms ) ) {
				return new WP_Error(
					'stamp_my_photos_post_open',
					sprintf(
						/* translators: %s: post title in quotes, or "a post you cannot open". */
						__( 'Not changed: %s uses this image and is open in the editor. Close it, then try again.', 'stamp-my-photos' ),
						self::post_label( (int) ( 'revision' === $row->post_type ? $row->post_parent : $row->ID ) )
					)
				);
			}
		}
		return true;
	}

	/**
	 * Whether someone has a post open in an editor right now.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function being_edited( $post_id ) {
		if ( ! $post_id ) {
			return false;
		}
		wp_cache_delete( $post_id, 'post_meta' ); // Someone may have opened it since this request started.
		$lock = explode( ':', (string) get_post_meta( $post_id, '_edit_lock', true ) );
		return ! empty( $lock[0] ) && (int) $lock[0] > time() - self::lock_window();
	}

	/**
	 * How long an editor that stopped sending signs of life counts as open.
	 *
	 * @return int Seconds.
	 */
	private static function lock_window() {
		/** This filter is documented in wp-admin/includes/post.php */
		return (int) apply_filters( 'wp_check_post_lock_window', 150 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
	}

	/**
	 * How a message names a post: its title, but only for people who may read
	 * the post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function post_label( $post_id ) {
		if ( ! current_user_can( 'read_post', $post_id ) ) {
			return __( 'a post you cannot open', 'stamp-my-photos' );
		}
		$title = get_the_title( $post_id );
		return '"' . ( '' !== $title ? $title : '#' . $post_id ) . '"';
	}

	/**
	 * Swaps the old addresses for the new ones in every post that uses them,
	 * and notes each replacement for Remove.
	 *
	 * Each post is read and written under a post lock, so a run on another
	 * image in the same post cannot write its copy over this one's.
	 *
	 * @param int   $id   Attachment ID (for the shutdown rollback).
	 * @param int[] $ids  Posts that may mention the old files.
	 * @param array $from Old files.
	 * @param array $to   New files.
	 * @param array $back New address => old address, as an undo without any
	 *                    notes would do it.
	 * @return array{posts:int, urls:int, hits:array}|WP_Error "hits" holds the
	 *         replacements of each post, see swap(). Error when a post could
	 *         not be updated; posts done so far stay recorded for the rollback.
	 */
	private static function apply_to_posts( $id, array $ids, array $from, array $to, array $back ) {
		$map = self::url_map( $from, $to );
		$out = array(
			'posts' => 0,
			'urls'  => 0,
			'hits'  => array(),
		);
		foreach ( $map ? $ids : array() as $post_id ) {
			// A look first: most posts found by path do not need the lock.
			if ( ! self::locate( self::content( $post_id ), array_keys( $map ) ) ) {
				continue;
			}
			if ( ! self::keep_lock( $id ) || ! self::lock_post( $post_id ) ) {
				return self::post_busy( $post_id );
			}
			// Read under the lock: another run may just have changed it.
			$before = self::content( $post_id );
			$after  = self::swap( $before, $map, $hits );
			if ( ! $hits ) {
				self::unlock_post( $post_id );
				continue;
			}
			$undo = self::way_back( $hits );
			if ( isset( self::$running[ $id ] ) ) {
				self::$running[ $id ]['posts'][ $post_id ] = array(
					'b' => $before,
					'h' => md5( $after ),
				) + $undo;
			}
			if ( array_intersect_key( $back, $undo['r'] ) != $undo['r'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- in any order.
				// Two old addresses became the same new one. If this request is
				// killed, only a stored note can tell them apart.
				$record = get_post_meta( $id, self::BACKUP, true );
				if ( is_array( $record ) && ! empty( $record['pending'] ) ) {
					$record['posts'][ $post_id ] = $undo;
					self::save_record( $id, $record );
				}
			}
			if ( ! self::save_content( $post_id, $after, $before ) ) {
				// Someone else saved the post at the same moment. Fine if the
				// new addresses went in all the same; otherwise give up.
				$now = self::content( $post_id );
				if ( self::locate( $now, array_keys( $map ) ) ) {
					self::unlock_post( $post_id );
					return self::post_changed( $post_id );
				}
				if ( isset( self::$running[ $id ] ) ) {
					self::$running[ $id ]['posts'][ $post_id ]['h'] = md5( $now );
				}
			}
			self::unlock_post( $post_id );

			$out['hits'][ $post_id ] = $hits;
			$out['urls']            += count( $hits );
			++$out['posts'];
		}
		return $out;
	}

	/**
	 * The error for a post that someone saved during the run.
	 *
	 * @param int $post_id Post ID.
	 * @return WP_Error
	 */
	private static function post_changed( $post_id ) {
		return new WP_Error(
			'stamp_my_photos_post_changed',
			sprintf(
				/* translators: %s: post title in quotes, or "a post you cannot open". */
				__( 'Not finished: %s uses this image and was saved by someone else during the run. Try again.', 'stamp-my-photos' ),
				self::post_label( $post_id )
			)
		);
	}

	/**
	 * Puts the old addresses back in posts.
	 *
	 * A post recorded by Add gets its recorded replacements reversed. Any
	 * other post that uses the new addresses (one written after Add) gets
	 * them mapped back role by role.
	 *
	 * @param int   $id     Attachment ID.
	 * @param int[] $ids    Posts that mention the new files.
	 * @param array $from   New (stamped) files.
	 * @param array $to     Old (clean) files.
	 * @param array $backup Backup record.
	 * @return array{posts:int, urls:int, ids:int[]}|WP_Error Error when a post
	 *         could not be updated (another run held it); posts done so far
	 *         keep the old addresses.
	 */
	private static function restore_posts( $id, array $ids, array $from, array $to, array $backup ) {
		$general = self::url_map( $from, $to );
		$record  = isset( $backup['posts'] ) && is_array( $backup['posts'] ) ? $backup['posts'] : array();
		// Only addresses of the photo's own clean files go back into a post,
		// whatever a record says.
		$known = array();
		foreach ( self::clean_set( $backup ) as $rel ) {
			$known = array_merge( $known, self::is_plain( $rel ) ? self::forms( $rel ) : array() );
		}
		$out = array(
			'posts' => 0,
			'urls'  => 0,
			'ids'   => array(),
		);
		foreach ( $ids as $post_id ) {
			$back = isset( $record[ $post_id ]['r'] ) && is_array( $record[ $post_id ]['r'] ) ? $record[ $post_id ]['r'] : array();
			foreach ( $back as $new => $olds ) {
				if ( array_diff( (array) $olds, $known ) ) {
					unset( $back[ $new ] );
				}
			}
			$map = array_merge( $general, $back );
			if ( ! self::locate( self::content( $post_id ), array_keys( $map ) ) ) {
				continue;
			}
			if ( ! self::keep_lock( $id ) || ! self::lock_post( $post_id ) ) {
				return self::post_busy( $post_id );
			}
			// Read under the lock: another run may just have changed it.
			$content = self::content( $post_id );
			$updated = self::swap( $content, $map, $hits );
			if ( $hits ) {
				if ( ! self::save_content( $post_id, $updated, $content ) && self::locate( self::content( $post_id ), array_keys( $map ) ) ) {
					self::unlock_post( $post_id );
					return self::post_changed( $post_id );
				}
				$out['ids'][] = $post_id;
				$out['urls'] += count( $hits );
				++$out['posts'];
			}
			self::unlock_post( $post_id );
		}
		return $out;
	}

	/**
	 * Swaps addresses in revisions and autosaves too: restoring one would
	 * bring the address of a deleted file back into the post. They are
	 * written directly, because nothing but the editor reads them.
	 *
	 * @param array $from Old files.
	 * @param array $map  Old address => new address.
	 */
	private static function swap_revisions( array $from, array $map ) {
		global $wpdb;
		foreach ( $map ? self::find_posts( $from, 0, true ) : array() as $revision ) {
			$was = self::content( $revision );
			$new = self::swap( $was, $map, $hits );
			if ( $hits ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = %s WHERE ID = %d AND MD5(post_content) = %s", $new, $revision, md5( $was ) ) );
				clean_post_cache( $revision );
			}
		}
	}

	/**
	 * Saves new content for a post through wp_update_post(), so page
	 * caches and sync tools hear about it, without a new
	 * revision, without kses (the content only changes image addresses) and
	 * without changing anything but the content: every other field stays as it
	 * is stored at that moment (wp_insert_post() would otherwise publish a
	 * "Missed schedule" post, give a draft a fixed date, or undo a title that
	 * someone else just changed).
	 *
	 * If a filter altered the content on the way in, the exact content is
	 * written directly, but only over what wp_update_post() wrote: if someone
	 * else saved the post in the meantime, their save is kept.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $content  Content.
	 * @param string $expected The content the change was made from.
	 * @return bool Whether the post now holds exactly $content.
	 */
	private static function save_content( $post_id, $content, $expected ) {
		global $wpdb;
		// Another request may have changed the post: no cached copy.
		clean_post_cache( (int) $post_id );
		$post = get_post( $post_id );
		if ( ! $post || $post->post_content !== $expected ) {
			return false; // Gone, or saved by someone else since it was read.
		}
		$kses     = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$revision = has_action( 'post_updated', 'wp_save_post_revision' );
		if ( $kses ) {
			kses_remove_filters();
		}
		if ( false !== $revision ) {
			remove_action( 'post_updated', 'wp_save_post_revision', $revision );
		}
		// WordPress plans the publication of a scheduled post again with every
		// save. A post that missed its time and has no plan left must not get
		// one here: it would be published at once.
		$planned = wp_next_scheduled( 'publish_future_post', array( (int) $post->ID ) );
		$future  = $planned ? false : has_action( 'future_post', '_future_post_hook' );
		if ( false !== $future ) {
			remove_action( 'future_post', '_future_post_hook', $future );
		}
		// Not news for ping services: the post is the same.
		$ping = has_action( 'publish_post', '_publish_post_hook' );
		if ( false !== $ping ) {
			remove_action( 'publish_post', '_publish_post_hook', $ping );
		}
		$stored  = null;
		$changed = false;
		$keep    = static function ( $data, $postarr ) use ( $wpdb, $post, $expected, &$stored, &$changed ) {
			if ( isset( $postarr['ID'] ) && (int) $postarr['ID'] === (int) $post->ID ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$now = (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $post->ID ), ARRAY_A );
				foreach ( array_diff_key( array_intersect_key( $now, $data ), array( 'post_content' => 1 ) ) as $field => $value ) {
					$data[ $field ] = wp_slash( $value ); // $data is slashed here.
				}
				if ( isset( $now['post_content'] ) && $now['post_content'] !== $expected ) {
					// Someone saved the post while the save hooks ran: write back
					// what they saved.
					$changed              = true;
					$data['post_content'] = wp_slash( $now['post_content'] );
				}
				$stored = wp_unslash( $data['post_content'] );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX, 2 );

		$result = wp_update_post(
			wp_slash(
				array(
					'ID'            => $post->ID,
					'post_content'  => $content,
					// Leaves it as it is. WordPress stops at a template that
					// the current theme does not have.
					'page_template' => '',
				)
			),
			true
		);

		remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
		if ( false !== $revision ) {
			add_action( 'post_updated', 'wp_save_post_revision', $revision );
		}
		if ( false !== $future ) {
			add_action( 'future_post', '_future_post_hook', $future, 2 );
		}
		if ( false !== $ping ) {
			add_action( 'publish_post', '_publish_post_hook', $ping, 1 );
		}
		if ( $kses ) {
			kses_init_filters();
		}

		if ( self::content( $post->ID ) === $content ) {
			return true;
		}
		if ( $changed ) {
			return false;
		}
		// Compare and swap: write only over what is expected to be there.
		$was = ( is_wp_error( $result ) || null === $stored ) ? (string) $expected : $stored;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = %s WHERE ID = %d AND MD5(post_content) = %s", $content, $post->ID, md5( $was ) ) );
		clean_post_cache( (int) $post->ID );
		return $done > 0 || self::content( $post->ID ) === $content;
	}

	/**
	 * Saves the posts that show an image as their featured or product image
	 * again, as they are. Their content does not name the image, so nothing
	 * else tells page caches and SEO plugins that its address changed. What
	 * takes too long is done in the background.
	 *
	 * @param int   $id    Attachment ID.
	 * @param int   $after Only posts with a higher ID.
	 * @param int[] $done  Posts that this run saved already.
	 */
	public static function refresh_posts( $id, $after = 0, array $done = array() ) {
		global $wpdb;
		$id  = (int) $id;
		$end = time() + 10;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$posts = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.post_id > %d AND p.post_type <> 'revision' AND ( ( m.meta_key = '_thumbnail_id' AND m.meta_value = %s ) OR ( m.meta_key = '_product_image_gallery' AND ( m.meta_value = %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s ) ) ) ORDER BY m.post_id", (int) $after, $id, $id, "$id,%", "%,$id", "%,$id,%" ) );
		$last  = (int) $after;
		foreach ( array_diff( array_map( 'intval', $posts ), $done ) as $post_id ) {
			if ( time() >= $end || ( isset( self::$image_locks[ $id ] ) && ! self::keep_lock( $id ) ) || ! self::lock_post( $post_id ) ) {
				self::plan( self::REFRESH, time() + 30, array( $id, $last ) );
				return;
			}
			$content = self::content( $post_id );
			self::save_content( $post_id, $content, $content );
			self::unlock_post( $post_id );
			$last = $post_id;
		}
	}

	/**
	 * Tells themes and plugins that keep lists of image addresses to rebuild.
	 */
	private static function changed() {
		// Once for a whole bulk run.
		self::plan( self::CACHES, time() + 30 );
		/**
		 * Fires after the addresses of an image changed in the database.
		 */
		do_action( 'stamp_my_photos_urls_changed' );
	}

	/**
	 * WP-Cron: empties the page cache of well-known cache plugins. Pages can
	 * show an image without a post that says so: galleries, categories,
	 * product variations.
	 */
	public static function clear_page_caches() {
		foreach ( array( 'wp_cache_clear_cache', 'w3tc_flush_posts', 'rocket_clean_domain', 'wpfc_clear_all_cache', 'sg_cachepress_purge_cache', 'wpo_cache_flush' ) as $clear ) {
			if ( function_exists( $clear ) ) {
				$clear();
			}
		}
		foreach ( array( 'cache_enabler_clear_complete_cache', 'litespeed_purge_all', 'breeze_clear_all_cache', 'wphb_clear_page_cache' ) as $hook ) {
			do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hooks of other plugins, meant for this.
		}
	}

	/**
	 * Makes Elementor write its stylesheets and stored page parts again: they
	 * hold the addresses of background images, which are nowhere else.
	 */
	private static function drop_builder_caches() {
		if ( class_exists( '\\Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
	}

	/**
	 * Takes the lock on an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	private static function lock( $id ) {
		if ( ! self::take_lock( self::LOCK_PREFIX . (int) $id, self::LOCK_TTL ) ) {
			return false;
		}
		self::$image_locks[ (int) $id ] = true;
		self::ensure_shutdown();
		wp_cache_delete( (int) $id, 'post_meta' ); // Another run may have finished while this one waited.
		self::finish_deleting( (int) $id, true );
		return true;
	}

	/**
	 * Renews the lock on an attachment during a long run: an image can be in
	 * thousands of posts.
	 *
	 * @param int $id Attachment ID.
	 * @return bool False when another request took the lock over.
	 */
	private static function keep_lock( $id ) {
		global $wpdb;
		$name = self::LOCK_PREFIX . (int) $id;
		if ( ! isset( self::$tokens[ $name ] ) || (int) self::$tokens[ $name ] > time() - MINUTE_IN_SECONDS ) {
			return isset( self::$tokens[ $name ] );
		}
		$token = self::token();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, self::$tokens[ $name ] ) ) ) {
			return false;
		}
		self::$tokens[ $name ] = $token;
		return true;
	}

	/**
	 * Ends a run whose lock another request took over. That one has undone
	 * the run or can still do so, so nothing is touched here.
	 *
	 * @param int $id Attachment ID.
	 * @return WP_Error
	 */
	private static function lost( $id ) {
		unset( self::$running[ $id ] );
		return new WP_Error( 'stamp_my_photos_busy', __( 'This image is being processed already.', 'stamp-my-photos' ) );
	}

	/**
	 * A value for a lock: the time, and a part no other request has.
	 *
	 * @return string
	 */
	private static function token() {
		return time() . ':' . wp_generate_password( 12, false );
	}

	/**
	 * Releases the lock on an attachment.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function unlock( $id ) {
		self::release_lock( self::LOCK_PREFIX . (int) $id );
		unset( self::$image_locks[ (int) $id ] );
	}

	/**
	 * Takes the lock on a post for one read and write of its content, waiting
	 * up to POST_LOCK_WAIT seconds for another run to finish with it. Runs on
	 * different images can share a post; the attachment lock does not cover it.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function lock_post( $post_id ) {
		$name     = self::LOCK_PREFIX . 'post_' . (int) $post_id;
		$deadline = microtime( true ) + self::POST_LOCK_WAIT;
		while ( ! self::take_lock( $name, self::POST_LOCK_TTL ) ) {
			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			usleep( 100000 );
		}
		self::$post_locks[ (int) $post_id ] = $name;
		self::ensure_shutdown();
		return true;
	}

	/**
	 * Releases the lock on a post.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function unlock_post( $post_id ) {
		self::release_lock( self::LOCK_PREFIX . 'post_' . (int) $post_id );
		unset( self::$post_locks[ (int) $post_id ] );
	}

	/**
	 * The error for a post another run kept busy.
	 *
	 * @param int $post_id Post ID.
	 * @return WP_Error
	 */
	private static function post_busy( $post_id ) {
		return new WP_Error(
			'stamp_my_photos_post_busy',
			sprintf(
				/* translators: %s: post title in quotes, or "a post you cannot open". */
				__( 'Not changed: %s uses this image and is being updated by another watermark run. Try again in a moment.', 'stamp-my-photos' ),
				self::post_label( $post_id )
			)
		);
	}

	/**
	 * Registers the shutdown handler once.
	 */
	private static function ensure_shutdown() {
		if ( ! self::$shutdown ) {
			register_shutdown_function( array( __CLASS__, 'shutdown' ) );
			self::$shutdown = true;
		}
	}

	/**
	 * Takes a lock. Atomic: a row in the options table, inserted with INSERT
	 * IGNORE, so only one request can create it (the same approach as core's
	 * upgrader lock). A lock older than $ttl seconds is taken over.
	 *
	 * @param string $name Option name.
	 * @param int    $ttl  Seconds after which the lock counts as stale.
	 * @return bool
	 */
	private static function take_lock( $name, $ttl ) {
		global $wpdb;
		$now   = time();
		$token = self::token();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'off' ) /* LOCK */", $name, $token ) );
		if ( ! $got ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$since = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name ) );
			if ( '' === $since || (int) $since > $now - $ttl ) {
				return false;
			}
			// Stale: take it over, unless another request just did.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$got = $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, $since ) );
			if ( ! $got ) {
				return false;
			}
		}
		self::$tokens[ $name ] = $token;
		wp_cache_delete( $name, 'options' );
		return true;
	}

	/**
	 * Releases a lock, if it is still this request's.
	 *
	 * @param string $name Option name.
	 */
	private static function release_lock( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => isset( self::$tokens[ $name ] ) ? self::$tokens[ $name ] : '',
			)
		);
		unset( self::$tokens[ $name ] );
		wp_cache_delete( $name, 'options' );
	}
}
