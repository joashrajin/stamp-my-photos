<?php
/**
 * Media Library controls: a status column and bulk actions in list view,
 * and a Watermark field in the attachment details (grid view modal and the
 * edit screen). The browser sends one image per request, so long runs never
 * meet PHP time limits.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI and AJAX.
 */
class Stamp_My_Photos_Admin {

	const NONCE = 'stamp_my_photos_process';

	/**
	 * Bulk actions and the operation each one runs.
	 */
	const ACTIONS = array(
		'stamp_my_photos_add'    => 'add',
		'stamp_my_photos_update' => 'update',
		'stamp_my_photos_remove' => 'remove',
	);

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'bulk_actions-upload', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
		add_filter( 'manage_media_columns', array( __CLASS__, 'column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'field' ), 10, 2 );
		add_action( 'wp_ajax_stamp_my_photos_process', array( __CLASS__, 'ajax_process' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_enqueue_media', array( __CLASS__, 'enqueue_media' ) );
	}

	/**
	 * Adds the bulk actions.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		if ( current_user_can( 'upload_files' ) ) {
			$actions['stamp_my_photos_add']    = __( 'Add watermark', 'stamp-my-photos' );
			$actions['stamp_my_photos_update'] = __( 'Update watermark', 'stamp-my-photos' );
			$actions['stamp_my_photos_remove'] = __( 'Remove watermark', 'stamp-my-photos' );
		}
		return $actions;
	}

	/**
	 * Fallback without JavaScript: processes up to five images, then
	 * reports. With JavaScript the browser takes over and sends one per request.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      Attachment IDs.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( ! isset( self::ACTIONS[ $action ] ) ) {
			return $redirect;
		}
		// Core has checked the bulk-media nonce before this filter runs.
		$done   = 0;
		$failed = 0;
		foreach ( array_slice( array_map( 'intval', (array) $ids ), 0, 5 ) as $id ) {
			$result = self::process( $id, self::ACTIONS[ $action ], true );
			if ( is_wp_error( $result ) ) {
				++$failed;
			} else {
				++$done;
			}
		}
		return add_query_arg(
			array(
				'stamp_my_photos_done'   => $done,
				'stamp_my_photos_failed' => $failed,
				'stamp_my_photos_more'   => max( 0, count( (array) $ids ) - 5 ),
			),
			$redirect
		);
	}

	/**
	 * Notice after the no-JavaScript fallback.
	 */
	public static function bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( ! isset( $_GET['stamp_my_photos_done'] ) ) {
			return;
		}
		$done   = absint( $_GET['stamp_my_photos_done'] );
		$failed = isset( $_GET['stamp_my_photos_failed'] ) ? absint( $_GET['stamp_my_photos_failed'] ) : 0;
		$more   = isset( $_GET['stamp_my_photos_more'] ) ? absint( $_GET['stamp_my_photos_more'] ) : 0;
		// phpcs:enable
		$text = sprintf(
			/* translators: 1: images done, 2: images that failed or were skipped. */
			__( 'Watermark finished. Done: %1$d. Skipped or failed: %2$d.', 'stamp-my-photos' ),
			$done,
			$failed
		);
		if ( $more ) {
			/* translators: %d: images not processed. */
			$text .= ' ' . sprintf( __( 'Not processed: %d. With JavaScript on, any number can be done in one go.', 'stamp-my-photos' ), $more );
		}
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Adds the list view column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function column( $columns ) {
		$columns['stamp_my_photos'] = __( 'Watermark', 'stamp-my-photos' );
		return $columns;
	}

	/**
	 * Prints the column cell.
	 *
	 * @param string $column Column.
	 * @param int    $id     Attachment ID.
	 */
	public static function column_content( $column, $id ) {
		if ( 'stamp_my_photos' !== $column ) {
			return;
		}
		echo self::status_html( $id, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
	}

	/**
	 * Status (and buttons) markup.
	 *
	 * @param int  $id      Attachment ID.
	 * @param bool $buttons Include the Add, Update and Remove buttons.
	 * @return string
	 */
	public static function status_html( $id, $buttons ) {
		$status = Stamp_My_Photos_Ondemand::status( $id );
		$short  = array(
			'upload'      => __( 'On upload', 'stamp-my-photos' ),
			'ondemand'    => __( 'Added', 'stamp-my-photos' ),
			'outdated'    => __( 'Old mark', 'stamp-my-photos' ),
			'derived'     => __( 'Maybe', 'stamp-my-photos' ),
			'ineligible'  => '—',
			'marked-file' => __( 'In file', 'stamp-my-photos' ),
			'none'        => __( 'None', 'stamp-my-photos' ),
			'pending'     => __( 'Unfinished', 'stamp-my-photos' ),
			'shared'      => __( 'Shared file', 'stamp-my-photos' ),
		);
		if ( ! $buttons ) {
			$label = isset( $short[ $status['state'] ] ) ? $short[ $status['state'] ] : $status['text'];
			return '<span class="stamp-my-photos-status stamp-my-photos-status--' . esc_attr( $status['state'] ) . '" data-id="' . esc_attr( (string) $id ) . '" title="' . esc_attr( $status['text'] ) . '">' . esc_html( $label ) . '</span>';
		}
		$html = '<div class="stamp-my-photos-field" data-id="' . esc_attr( (string) $id ) . '"><p class="stamp-my-photos-text">' . esc_html( $status['text'] ) . '</p>';
		if ( current_user_can( 'edit_post', $id ) ) {
			if ( $status['can_add'] ) {
				$html .= '<button type="button" class="button stamp-my-photos-button" data-op="add" data-id="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Add watermark', 'stamp-my-photos' ) . '</button>';
			}
			if ( $status['can_update'] ) {
				$html .= '<button type="button" class="button stamp-my-photos-button" data-op="update" data-id="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Update watermark', 'stamp-my-photos' ) . '</button>';
			}
			if ( $status['can_remove'] ) {
				$html .= '<button type="button" class="button stamp-my-photos-button" data-op="remove" data-id="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Remove watermark', 'stamp-my-photos' ) . '</button>';
			}
		}
		$html .= '<span class="stamp-my-photos-message" role="status" aria-live="polite"></span></div>';
		return $html;
	}

	/**
	 * Adds the Watermark field to the attachment details.
	 *
	 * @param array   $fields Fields.
	 * @param WP_Post $post   Attachment.
	 * @return array
	 */
	public static function field( $fields, $post ) {
		if ( ! $post || ! wp_attachment_is_image( $post ) || ! current_user_can( 'upload_files' ) ) {
			return $fields;
		}
		$fields['stamp_my_photos'] = array(
			'label'        => __( 'Watermark', 'stamp-my-photos' ),
			'input'        => 'html',
			'html'         => self::status_html( $post->ID, true ),
			'show_in_edit' => true,
		);
		return $fields;
	}

	/**
	 * Runs one operation with capability checks.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $op   add|update|remove.
	 * @param bool   $bulk Bulk run.
	 * @param bool   $sure Whether the owner said yes to the question about a
	 *                     file that has changed.
	 * @return array|WP_Error
	 */
	public static function process( $id, $op, $bulk = false, $sure = false ) {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'stamp_my_photos_not_found', __( 'Image not found.', 'stamp-my-photos' ) );
		}
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'stamp_my_photos_forbidden', __( 'Sorry, you are not allowed to change this image.', 'stamp-my-photos' ) );
		}
		if ( 'remove' === $op ) {
			return Stamp_My_Photos_Ondemand::remove( $id, $bulk, $sure );
		}
		return 'update' === $op ? Stamp_My_Photos_Ondemand::update( $id, $bulk, $sure ) : Stamp_My_Photos_Ondemand::add( $id, $bulk, $sure );
	}

	/**
	 * AJAX: one image per request.
	 */
	public static function ajax_process() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page and try again.', 'stamp-my-photos' ) ), 403 );
		}
		$id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$op   = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$op   = in_array( $op, self::ACTIONS, true ) ? $op : 'add';
		$bulk = ! empty( $_POST['bulk'] );
		$sure = ! empty( $_POST['sure'] );

		/*
		 * The script says where the request comes from. Only the Media Library
		 * and the attachment edit screen may change files: a post open in an
		 * editor keeps the old address in its unsaved content, puts it back on
		 * the next save and, with "Delete the unwatermarked files" on, shows a
		 * broken image.
		 */
		$context = isset( $_POST['context'] ) ? sanitize_key( wp_unslash( $_POST['context'] ) ) : '';
		if ( 'library' === $context ) {
			$result = self::process( $id, $op, $bulk, $sure );
		} else {
			$result = new WP_Error( 'stamp_my_photos_editor', self::use_library_text() );
		}
		$name = $id ? wp_basename( (string) get_attached_file( $id ) ) : '';
		if ( is_wp_error( $result ) ) {
			$status  = 'stamp_my_photos_forbidden' === $result->get_error_code() ? 403 : 200;
			$more    = (array) $result->get_error_data() + array(
				'ask'  => '',
				'many' => false,
			);
			$message = $result->get_error_message();
			if ( $bulk && $more['ask'] && ! $more['many'] ) {
				$message .= ' ' . __( 'Open the image to decide.', 'stamp-my-photos' );
			}
			wp_send_json_error(
				array(
					'message' => $message,
					'code'    => $result->get_error_code(),
					'ask'     => (string) $more['ask'],
					'many'    => (bool) $more['many'],
					'name'    => $name,
					'column'  => $id && current_user_can( 'edit_post', $id ) ? self::status_html( $id, false ) : '',
				),
				$status
			);
		}
		$done    = array(
			'add'    => __( 'Watermark added.', 'stamp-my-photos' ),
			'update' => __( 'Watermark updated.', 'stamp-my-photos' ),
			'remove' => __( 'Watermark removed.', 'stamp-my-photos' ),
		);
		$message = $done[ $op ] . ' ' . sprintf(
			/* translators: 1: number of posts, 2: number of image addresses. */
			__( 'Posts updated: %1$d. Image addresses changed: %2$d.', 'stamp-my-photos' ),
			$result['posts'],
			$result['urls']
		);
		$note = empty( $result['kept'] ) ? '' : __( 'Some unwatermarked files could not be deleted, because something on your site still uses them. Settings > Stamp My Photos lists them.', 'stamp-my-photos' );
		wp_send_json_success(
			array(
				'message' => trim( $message . ' ' . $note ),
				'note'    => $note,
				'posts'   => $result['posts'],
				'urls'    => $result['urls'],
				'name'    => wp_basename( (string) get_attached_file( $id ) ),
				'url'     => (string) wp_get_attachment_url( $id ),
				'image'   => (string) wp_get_attachment_image_url( $id, array( 900, 450 ) ), // The size on the edit screen.
				'field'   => self::status_html( $id, true ),
				'column'  => self::status_html( $id, false ),
			)
		);
	}

	/**
	 * Note shown instead of the buttons outside the Media Library.
	 *
	 * @return string
	 */
	private static function use_library_text() {
		return __( 'To add, update or remove the watermark, go to Media > Library. It cannot be changed here, because a post open in an editor would keep the old image address.', 'stamp-my-photos' );
	}

	/**
	 * Data for the script.
	 *
	 * @return array
	 */
	private static function script_data() {
		return array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'i18n'    => array(
				/* translators: 1: current number, 2: total, 3: file name. */
				'working'    => __( 'Watermark: %1$d of %2$d, %3$s', 'stamp-my-photos' ),
				/* translators: 1: done, 2: skipped, 3: failed, 4: posts updated. */
				'finished'   => __( 'Watermark finished. Done: %1$d. Skipped: %2$d. Failed: %3$d. Posts updated: %4$d.', 'stamp-my-photos' ),
				'reload'     => __( 'Reload the list', 'stamp-my-photos' ),
				'none'       => __( 'Select at least one image first.', 'stamp-my-photos' ),
				'busy'       => __( 'Working…', 'stamp-my-photos' ),
				'failed'     => __( 'The server did not answer as expected, so this image may or may not have been changed. Reload the page to see.', 'stamp-my-photos' ),
				'confirmAdd' => __( 'Watermark the selected images? New files are written and the posts that use them are updated.', 'stamp-my-photos' ),
				'confirmUpd' => __( 'Stamp the selected images again with your current design? New files are written and the posts that use them are updated.', 'stamp-my-photos' ),
				'confirmDel' => __( 'Remove the watermark from the selected images and restore the clean files?', 'stamp-my-photos' ),
				/* translators: %1$d: number of images. */
				'changed'    => __( 'Not changed yet: %1$d images whose files have changed since they were watermarked. An image optimiser may have done that: the pictures look the same. But if someone retouched one of these photos, even a small part of it, such as a face or a number plate, that would be undone.', 'stamp-my-photos' ),
				'goOn'       => __( 'Nobody retouched them, go on', 'stamp-my-photos' ),
				'stop'       => __( 'Stop', 'stamp-my-photos' ),
				'stopped'    => __( 'Stopped.', 'stamp-my-photos' ),
				'useLibrary' => self::use_library_text(),
			),
		);
	}

	/**
	 * Script on the Media Library and attachment edit screens.
	 *
	 * @param string $hook Hook.
	 */
	public static function enqueue( $hook ) {
		if ( ! in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		self::enqueue_media();
	}

	/**
	 * Script wherever the media modal loads.
	 */
	public static function enqueue_media() {
		if ( ! current_user_can( 'upload_files' ) || wp_script_is( 'stamp-my-photos-media', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( 'stamp-my-photos-admin', STAMP_MY_PHOTOS_URL . 'assets/css/admin.css', array(), STAMP_MY_PHOTOS_VERSION );
		wp_enqueue_script( 'stamp-my-photos-media', STAMP_MY_PHOTOS_URL . 'assets/js/media.js', array(), STAMP_MY_PHOTOS_VERSION, true );
		wp_localize_script( 'stamp-my-photos-media', 'stampMyPhotosData', self::script_data() );
	}
}
