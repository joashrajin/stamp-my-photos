<?php
/**
 * Settings: one option, one screen (Settings > Stamp My Photos), and a live
 * preview rendered on the server.
 *
 * Nothing is stamped until the site owner has saved this screen once: the
 * mark is theirs to choose.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings section and preview endpoint.
 */
class Stamp_My_Photos_Settings {

	/**
	 * How many photos the list of files at their old address names.
	 */
	const LISTED = 50;

	const OPTION = 'stamp_my_photos_settings';
	const PAGE   = 'stamp-my-photos';

	/**
	 * Transient that sends the owner to the setup screen after activation.
	 */
	const WELCOME = 'stamp_my_photos_welcome';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_init', array( __CLASS__, 'welcome' ), 20 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_action( 'wp_ajax_stamp_my_photos_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'wp_ajax_stamp_my_photos_move', array( __CLASS__, 'ajax_move' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'look_notice' ), 10, 2 );
	}

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'auto'               => 1,
			'keep_clean'         => 1,
			'sideloads'          => 0,
			'style'              => 'wordmark',
			'logo_id'            => 0,
			'logo_color'         => 'original',
			'color_light'        => Stamp_My_Photos_Renderer::DEFAULT_COLORS['light'],
			'color_dark'         => Stamp_My_Photos_Renderer::DEFAULT_COLORS['dark'],
			'color_accent_light' => Stamp_My_Photos_Renderer::DEFAULT_COLORS['accent_light'],
			'color_accent_dark'  => Stamp_My_Photos_Renderer::DEFAULT_COLORS['accent_dark'],
			'color_date'         => Stamp_My_Photos_Renderer::DEFAULT_COLORS['date'],
			'tone'               => 'auto',
			'size'               => 3.2,
			'opacity'            => 100,
			'corner'             => 'br',
			'margin'             => 2.8,
			'min_size'           => 1200,
			'text'               => self::default_text(),
			'show_year'          => 1,
			'delete_originals'   => 0,
			'skip_before'        => '',
		);
	}

	/**
	 * The text to start from: the site's own address, without "www.".
	 *
	 * @return string
	 */
	public static function default_text() {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = (string) preg_replace( '/^www\./i', '', $host );
		return '' === $host ? 'Photo' : mb_substr( $host, 0, 40 );
	}

	/**
	 * Whether the site owner has saved the settings at least once.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return is_array( get_option( self::OPTION, false ) );
	}

	/**
	 * Current settings merged with defaults. Until the owner has saved them,
	 * new uploads are left alone.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION, false );
		if ( ! is_array( $saved ) ) {
			return array_merge( self::defaults(), array( 'auto' => 0 ) );
		}
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * A short hash of everything that decides how the mark looks. It is stored
	 * with every stamped photo, to tell whether its mark is out of date.
	 *
	 * @param array|null $settings Settings, or null for the saved ones.
	 * @return string
	 */
	public static function look( ?array $settings = null ) {
		$s    = null === $settings ? self::get() : array_merge( self::defaults(), $settings );
		$look = array( STAMP_MY_PHOTOS_DESIGN_VERSION );
		foreach ( self::look_keys( $s ) as $key ) {
			// 100 and "100" are the same look.
			$number       = in_array( $key, array( 'logo_id', 'size', 'opacity', 'margin', 'show_year' ), true );
			$look[ $key ] = $number ? (float) $s[ $key ] : (string) $s[ $key ];
		}
		return substr( md5( (string) wp_json_encode( $look ) ), 0, 12 );
	}

	/**
	 * The settings that the renderer draws the chosen style with. The others
	 * must not count: changing them does not make a stamped photo out of date.
	 *
	 * @param array $s Settings.
	 * @return string[]
	 */
	private static function look_keys( array $s ) {
		$keys = array( 'style', 'corner', 'size', 'margin', 'opacity' );
		if ( $s['logo_id'] && in_array( $s['style'], array( 'wordmark', 'logo' ), true ) ) {
			$keys[] = 'logo_id';
			$keys[] = 'logo_color';
		}
		if ( 'logo' === $s['style'] && 'match' !== $s['logo_color'] ) {
			return $keys; // The logo as it is, on every photo.
		}

		// With a fixed tone only one version of the mark is ever drawn. Each
		// version has the other colour as its shadow.
		$light  = 'on-light' !== $s['tone'];
		$dark   = 'on-dark' !== $s['tone'];
		$keys[] = 'tone';
		$keys[] = 'color_dark';
		if ( 'datestamp' !== $s['style'] || $dark ) {
			$keys[] = 'color_light';
		}
		if ( 'logo' === $s['style'] ) {
			return $keys;
		}

		$keys[] = 'text';
		if ( 'datestamp' === $s['style'] ) {
			if ( $light ) {
				$keys[] = 'color_date';
			}
			return $keys;
		}
		// The accent is for the text from the last dot on.
		$accent = (int) strrpos( (string) $s['text'], '.' ) > 0;
		if ( 'label' === $s['style'] ) {
			$keys[] = 'show_year';
			$keys[] = 'color_accent_light'; // Also the edge of the tag.
			if ( $accent && $light ) {
				$keys[] = 'color_accent_dark'; // The light tag has dark text.
			}
			return $keys;
		}
		if ( $accent && $light ) {
			$keys[] = 'color_accent_light';
		}
		if ( $accent && $dark ) {
			$keys[] = 'color_accent_dark';
		}
		return $keys;
	}

	/**
	 * After a save that changes the look, says that photos already stamped keep
	 * their old mark and how to change them. It never starts a run by itself.
	 *
	 * @param mixed $before Settings before the save.
	 * @param mixed $after  Settings saved.
	 */
	public static function look_notice( $before, $after ) {
		if ( ! function_exists( 'add_settings_error' ) || ! is_array( $before ) || ! is_array( $after ) || self::look( $before ) === self::look( $after ) ) {
			return;
		}
		$stamped = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => Stamp_My_Photos_Ondemand::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one row, by an indexed key.
			)
		);
		if ( ! $stamped ) {
			return;
		}
		// WordPress leaves out its own "Settings saved." when there is another message.
		$message = sprintf(
			/* translators: 1: opening link tag, 2: closing link tag. */
			esc_html__( 'Settings saved. Photos that are already stamped keep their old mark. To change them, open the %1$slist view of the Media Library%2$s, select the photos and choose "Update watermark" under Bulk actions.', 'stamp-my-photos' ),
			'<a href="' . esc_url( admin_url( 'upload.php?mode=list' ) ) . '">',
			'</a>'
		);
		add_settings_error( self::OPTION, 'stamp-my-photos-look', $message, 'success' );
	}

	/**
	 * Cleans submitted values. Also used for unsaved preview values.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$d     = self::defaults();
		$out   = array();

		$out['auto']             = empty( $input['auto'] ) ? 0 : 1;
		$out['keep_clean']       = empty( $input['keep_clean'] ) ? 0 : 1;
		$out['sideloads']        = empty( $input['sideloads'] ) ? 0 : 1;
		$out['show_year']        = empty( $input['show_year'] ) ? 0 : 1;
		$out['delete_originals'] = empty( $input['delete_originals'] ) ? 0 : 1;

		$style        = isset( $input['style'] ) ? sanitize_key( $input['style'] ) : $d['style'];
		$out['style'] = array_key_exists( $style, Stamp_My_Photos_Renderer::styles() ) ? $style : $d['style'];

		$logo           = isset( $input['logo_id'] ) && is_scalar( $input['logo_id'] ) ? absint( $input['logo_id'] ) : 0;
		$out['logo_id'] = $logo && Stamp_My_Photos_Renderer::logo_usable( $logo ) ? $logo : 0;
		if ( $logo && ! $out['logo_id'] ) {
			self::warn( 'logo', self::bad_logo_text() );
		}
		if ( 'logo' === $out['style'] && ! $out['logo_id'] ) {
			$out['style'] = 'wordmark';
			self::warn( 'style', __( 'The "Logo only" style needs a logo, so the text style is used until you choose one.', 'stamp-my-photos' ) );
		}
		$out['logo_color'] = isset( $input['logo_color'] ) && 'match' === $input['logo_color'] ? 'match' : 'original';

		foreach ( array_keys( Stamp_My_Photos_Renderer::DEFAULT_COLORS ) as $name ) {
			$key         = 'color_' . $name;
			$color       = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? sanitize_hex_color( $input[ $key ] ) : '';
			$out[ $key ] = $color ? $color : $d[ $key ];
		}

		$tone        = isset( $input['tone'] ) ? sanitize_key( $input['tone'] ) : $d['tone'];
		$out['tone'] = in_array( $tone, array( 'auto', 'on-dark', 'on-light' ), true ) ? $tone : $d['tone'];

		$corner        = isset( $input['corner'] ) ? sanitize_key( $input['corner'] ) : $d['corner'];
		$out['corner'] = in_array( $corner, array( 'br', 'bl' ), true ) ? $corner : $d['corner'];

		$out['size']     = self::clamp( $input, 'size', 1.5, 8, $d['size'], 1 );
		$out['margin']   = self::clamp( $input, 'margin', 0.5, 8, $d['margin'], 1 );
		$out['opacity']  = (int) self::clamp( $input, 'opacity', 20, 100, $d['opacity'], 0 );
		$out['min_size'] = (int) self::clamp( $input, 'min_size', 300, 20000, $d['min_size'], 0 );

		// options.php and the preview endpoint have already unslashed the input.
		$text        = isset( $input['text'] ) ? self::sanitize_text( $input['text'] ) : $d['text'];
		$out['text'] = '' === $text ? $d['text'] : $text;

		// Tell the admin why their text was replaced.
		if ( '' === $text && isset( $input['text'] ) && is_string( $input['text'] ) && '' !== trim( $input['text'] ) ) {
			self::warn( 'text', __( 'The watermark text had no visible characters, so it was reset to your site address.', 'stamp-my-photos' ) );
		}
		$out['text'] = self::printable_text( $out['text'], $out['style'] );

		$skip               = isset( $input['skip_before'] ) ? sanitize_text_field( $input['skip_before'] ) : '';
		$out['skip_before'] = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $skip ) ? $skip : '';

		return $out;
	}

	/**
	 * Why a chosen logo is not used.
	 *
	 * @return string
	 */
	private static function bad_logo_text() {
		return __( 'That logo cannot be used: the file is missing, damaged, fully transparent or not a PNG. Choose a PNG image from the Media Library, up to 2000 by 2000 pixels.', 'stamp-my-photos' );
	}

	/**
	 * Shows a warning on the settings screen, once per request: WordPress can
	 * run the sanitize callback twice on one save (when the option is first
	 * added), and the preview uses it as well.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	private static function warn( $code, $message ) {
		static $shown = array();
		if ( isset( $shown[ $code ] ) || wp_doing_ajax() || ! function_exists( 'add_settings_error' ) ) {
			return;
		}
		$shown[ $code ] = true;
		// WordPress prints these messages as HTML.
		add_settings_error( self::OPTION, 'stamp-my-photos-' . $code, esc_html( $message ), 'warning' );
	}

	/**
	 * Cleans the watermark text as plain text, not HTML.
	 *
	 * The renderer draws the string glyph by glyph, so it must hold the
	 * characters the admin typed. sanitize_text_field() is no good here: it
	 * also takes out a percent sign with two hex characters after it ("50%ab
	 * off"). This removes what that function is for (tags, line breaks) and
	 * control and other invisible characters. A lone "<" is escaped before the
	 * tags are stripped and put back after; output escaping stays with the
	 * settings field. Text with no visible characters counts as empty.
	 *
	 * @param mixed $raw Submitted value (already unslashed).
	 * @return string Clean text of at most 40 characters, or '' when empty.
	 */
	private static function sanitize_text( $raw ) {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$text = wp_check_invalid_utf8( $raw );
		$text = (string) preg_replace( '/[\s\p{Z}]+/u', ' ', $text );
		$text = (string) preg_replace( '/[\p{Cc}\p{Cf}]+/u', '', $text );
		$text = wp_specialchars_decode( wp_strip_all_tags( wp_pre_kses_less_than( $text ) ), ENT_QUOTES );

		// Trim invisible characters that trim() keeps.
		$text = preg_replace( '/^[\p{Z}\p{C}\s]+|[\p{Z}\p{C}\s]+$/u', '', $text );
		if ( ! is_string( $text ) || '' === $text ) {
			return '';
		}
		// Text from a PDF or a Mac file name can have its accents as separate
		// characters: join them to their letters, as the fonts have them.
		if ( function_exists( 'normalizer_normalize' ) ) {
			$joined = normalizer_normalize( $text, Normalizer::FORM_C );
			$text   = is_string( $joined ) ? $joined : $text;
		}
		return rtrim( mb_substr( $text, 0, 40 ) );
	}

	/**
	 * Leaves out the characters that the fonts of a style cannot draw (they
	 * would be stamped as question marks) and tells the admin which. An accent
	 * that is still a separate character counts too: it would be drawn beside
	 * its letter. When no letter or number is left, the text saved before stays.
	 *
	 * @param string $text  Clean text.
	 * @param string $style Style.
	 * @return string
	 */
	private static function printable_text( $text, $style ) {
		if ( 'logo' === $style ) {
			return $text; // Not printed.
		}
		$missing = Stamp_My_Photos_Renderer::missing_chars( $text, $style );
		// Parts of an emoji can be invisible on their own: do not name those.
		$named = preg_grep( '/^[^\p{Z}\p{C}\p{M}]/u', $missing );
		if ( preg_match_all( '/(\p{L})(\p{M}+)/u', $text, $accents, PREG_SET_ORDER ) ) {
			foreach ( $accents as $accent ) {
				if ( ! in_array( $accent[1], $missing, true ) ) {
					$named[] = $accent[0];
				}
			}
		}
		preg_match_all( '/\p{M}/u', $text, $marks );
		$missing = array_merge( $missing, $marks[0] );
		if ( ! $missing ) {
			return $text;
		}
		$text = trim( (string) preg_replace( '/ +/', ' ', str_replace( $missing, '', $text ) ) );
		if ( ! preg_match( '/[\p{L}\p{N}]/u', $text ) ) {
			$saved = self::get();
			$text  = Stamp_My_Photos_Renderer::missing_chars( $saved['text'], $style ) ? self::default_text() : $saved['text'];
		}
		if ( $named ) {
			self::warn(
				'characters',
				sprintf(
					/* translators: 1: list of characters, 2: the text that is used. */
					__( 'These characters cannot be printed: %1$s. Your watermark text is now "%2$s". The fonts have most Latin, Greek and Cyrillic letters, but the date stamp style has no Vietnamese ones. For other letters, use a PNG image of your text as the logo.', 'stamp-my-photos' ),
					implode( ' ', array_unique( $named ) ),
					$text
				)
			);
		}
		return $text;
	}

	/**
	 * Reads a number from input and keeps it in range.
	 *
	 * @param array  $input    Input.
	 * @param string $key      Key.
	 * @param float  $min      Minimum.
	 * @param float  $max      Maximum.
	 * @param float  $fallback Value when missing or not a number.
	 * @param int    $decimals Decimals.
	 * @return float
	 */
	private static function clamp( $input, $key, $min, $max, $fallback, $decimals ) {
		if ( ! isset( $input[ $key ] ) || ! is_numeric( $input[ $key ] ) ) {
			return $fallback;
		}
		return round( min( $max, max( $min, (float) $input[ $key ] ) ), $decimals );
	}

	/**
	 * Registers the setting and its fields.
	 *
	 * No 'default' here: with one, WordPress would not store settings that
	 * equal the defaults, and is_configured() would never turn true.
	 */
	public static function register() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);

		add_settings_section(
			'stamp_my_photos',
			'',
			array( __CLASS__, 'render_section' ),
			self::PAGE
		);

		$fields = array(
			'style'    => __( 'Style', 'stamp-my-photos' ),
			'logo'     => __( 'Your logo', 'stamp-my-photos' ),
			'text'     => __( 'Your text', 'stamp-my-photos' ),
			'colors'   => __( 'Your colours', 'stamp-my-photos' ),
			'tone'     => __( 'Light or dark', 'stamp-my-photos' ),
			'size'     => __( 'Size and placement', 'stamp-my-photos' ),
			'preview'  => __( 'Preview', 'stamp-my-photos' ),
			'auto'     => __( 'New uploads', 'stamp-my-photos' ),
			'min_size' => __( 'Smallest photo', 'stamp-my-photos' ),
			'existing' => __( 'Existing images', 'stamp-my-photos' ),
		);
		foreach ( $fields as $id => $label ) {
			add_settings_field( 'stamp_my_photos_' . $id, $label, array( __CLASS__, 'field_' . $id ), self::PAGE, 'stamp_my_photos' );
		}
	}

	/**
	 * Adds the settings screen.
	 */
	public static function menu() {
		add_options_page(
			__( 'Stamp My Photos', 'stamp-my-photos' ),
			__( 'Stamp My Photos', 'stamp-my-photos' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Address of the settings screen.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * Renders the settings screen.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$configured = self::is_configured();
		echo '<div class="wrap"><h1>' . esc_html__( 'Stamp My Photos', 'stamp-my-photos' ) . '</h1>';
		if ( ! $configured ) {
			echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Set up your watermark.', 'stamp-my-photos' ) . '</strong> ' . esc_html__( 'Choose your logo, text and colours, check the preview, then save. No photo is stamped until you do.', 'stamp-my-photos' ) . '</p></div>';
		}
		echo '<form action="' . esc_url( admin_url( 'options.php' ) ) . '" method="post">';
		settings_fields( self::PAGE );
		do_settings_sections( self::PAGE );
		submit_button( $configured ? __( 'Save Changes', 'stamp-my-photos' ) : __( 'Save and start', 'stamp-my-photos' ) );
		echo '</form></div>';
	}

	/**
	 * Whether a person is opening an admin page. WP-CLI, cron and AJAX run the
	 * same hooks, and a redirect there would end the job they are doing.
	 *
	 * @return bool
	 */
	private static function is_page_view() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '';
		return 'get' === $method && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! wp_doing_cron() && ! wp_doing_ajax() && ! defined( 'IFRAME_REQUEST' );
	}

	/**
	 * Marks a fresh activation, so the owner lands on the setup screen once.
	 *
	 * @param bool $network_wide Activated for a whole network.
	 */
	public static function activated( $network_wide ) {
		if ( ! $network_wide && self::is_page_view() && ! self::is_configured() ) {
			set_transient( self::WELCOME, get_current_user_id(), MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Opens the setup screen once, for the person who activated the plugin.
	 */
	public static function welcome() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a link that does something, not a page to read: let it.
		if ( ! self::is_page_view() || isset( $_GET['action'] ) ) {
			return;
		}
		$user = (int) get_transient( self::WELCOME );
		if ( ! $user || get_current_user_id() !== $user ) {
			return;
		}
		delete_transient( self::WELCOME );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks that several plugins were activated at once.
		if ( isset( $_GET['activate-multi'] ) || self::is_configured() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Reminds the owner to finish the setup, on the screens where it matters.
	 */
	public static function setup_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'upload', 'media' ), true ) || self::is_configured() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html__( 'Stamp My Photos is not stamping photos yet: it needs your logo, text and colours first.', 'stamp-my-photos' ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Set up your watermark', 'stamp-my-photos' ) . '</a></p></div>';
	}

	/**
	 * Section intro.
	 */
	public static function render_section() {
		echo '<p>' . esc_html__( 'Puts your mark in the corner of JPEG and WebP photos. New uploads are stamped before WordPress makes the smaller sizes, so every size carries the mark. Photos you uploaded before can be stamped from the Media Library.', 'stamp-my-photos' ) . '</p>';

		if ( ! Stamp_My_Photos_Renderer::available() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This server cannot draw the watermark: the GD extension is needed (FreeType is not), and the fonts in the plugin\'s assets/fonts folder must be readable. Nothing will be stamped.', 'stamp-my-photos' ) . '</p></div>';
		} else {
			self::logo_notice();
		}

		$log = Stamp_My_Photos_Log::entries();
		if ( $log ) {
			echo '<details class="stamp-my-photos-log"><summary>' . esc_html(
				sprintf(
					/* translators: %d: number of log entries. */
					_n( '%d recent problem', '%d recent problems', count( $log ), 'stamp-my-photos' ),
					count( $log )
				)
			) . '</summary><ul>';
			foreach ( $log as $entry ) {
				echo '<li><code>' . esc_html( wp_date( 'Y-m-d H:i', (int) $entry['time'] ) ) . '</code> ' . esc_html( $entry['message'] ) . '</li>';
			}
			echo '</ul></details>';
		}
	}

	/**
	 * Warns when the saved logo is in use but gone, deleted from the Media
	 * Library for example.
	 */
	private static function logo_notice() {
		$s  = self::get();
		$id = (int) $s['logo_id'];
		if ( ! $id || ! in_array( $s['style'], array( 'wordmark', 'logo' ), true ) || Stamp_My_Photos_Renderer::logo_usable( $id ) ) {
			return;
		}
		$text = 'logo' === $s['style']
			? __( 'Your logo is gone or can no longer be read, so photos are not stamped. Choose your logo again below, then save.', 'stamp-my-photos' )
			: __( 'Your logo is gone or can no longer be read, so photos get your text only. Choose your logo again below, then save.', 'stamp-my-photos' );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Name attribute for a setting.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function name( $key ) {
		return self::OPTION . '[' . $key . ']';
	}

	/**
	 * Field: new uploads.
	 */
	public static function field_auto() {
		$s = self::is_configured() ? self::get() : self::defaults();
		printf(
			'<label><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label><p class="description">%4$s</p>',
			esc_attr( self::name( 'auto' ) ),
			checked( 1, (int) $s['auto'], false ),
			esc_html__( 'Watermark new uploads', 'stamp-my-photos' ),
			esc_html__( 'Skipped automatically: PNG, GIF, SVG, HEIC and AVIF files, animated WebP files, photos smaller than the size below, WooCommerce downloadable files (so buyers get a clean file), and any file with "nowm" or "no-watermark" as a separate word in its name ("beach-nowm.jpg"; "snowman.jpg" is still stamped).', 'stamp-my-photos' )
		);
		printf(
			'<label><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label><p class="description">%4$s</p>',
			esc_attr( self::name( 'keep_clean' ) ),
			checked( 1, (int) $s['keep_clean'], false ),
			esc_html__( 'Keep a clean copy of each photo', 'stamp-my-photos' ),
			esc_html__( 'With a clean copy you can change or remove the watermark later. The copies use extra disk space, and sit in a private folder under random names.', 'stamp-my-photos' )
		);
		printf(
			'<label><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label><p class="description">%4$s</p>',
			esc_attr( self::name( 'sideloads' ) ),
			checked( 1, (int) $s['sideloads'], false ),
			esc_html__( 'Also watermark images that plugins, import tools and visitors bring in', 'stamp-my-photos' ),
			esc_html__( 'Off by default: the block editor\'s free photo sources (such as Openverse and Pexels) and importers bring in other people\'s photos this way, and those must not carry your name. The same goes for photos that visitors send through a form, such as a review, a contact form or an avatar. Openverse photos inserted in the block editor and external images copied in with the image block\'s "Upload to Media Library" count as imported images. Your own uploads from the Media Library, the block editor, the REST API and the WordPress apps are always included.', 'stamp-my-photos' )
		);
	}

	/**
	 * Field: style.
	 */
	public static function field_style() {
		$s = self::get();
		echo '<fieldset class="stamp-my-photos-styles">';
		echo '<p class="stamp-my-photos-style-list">';
		foreach ( Stamp_My_Photos_Renderer::styles() as $slug => $label ) {
			printf(
				'<label><input type="radio" name="%1$s" value="%2$s" %3$s> %4$s</label><br>',
				esc_attr( self::name( 'style' ) ),
				esc_attr( $slug ),
				checked( $s['style'], $slug, false ),
				esc_html( $label )
			);
		}
		echo '</p><p class="stamp-my-photos-style-options">';
		printf(
			'<label><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label>',
			esc_attr( self::name( 'show_year' ) ),
			checked( 1, (int) $s['show_year'], false ),
			esc_html__( 'Label: show the year the photo was taken', 'stamp-my-photos' )
		);
		echo '</p><p class="description">' . esc_html__( 'The year, and the date of the date stamp, are the camera\'s "date taken". If the photo has none, it is another date in its data, such as the day it was scanned. If it has none of those, it is a date in the file name. Without any of them, no date is printed.', 'stamp-my-photos' ) . '</p></fieldset>';
	}

	/**
	 * Field: logo.
	 */
	public static function field_logo() {
		$s   = self::get();
		$id  = (int) $s['logo_id'];
		$src = $id ? (string) wp_get_attachment_image_url( $id, 'medium' ) : '';
		echo '<div class="stamp-my-photos-logo" data-title="' . esc_attr__( 'Choose your logo', 'stamp-my-photos' ) . '" data-button="' . esc_attr__( 'Use this logo', 'stamp-my-photos' ) . '">';
		printf( '<input type="hidden" name="%1$s" value="%2$d">', esc_attr( self::name( 'logo_id' ) ), (int) $id );
		printf( '<img class="stamp-my-photos-logo-img" alt="%1$s" src="%2$s"%3$s>', esc_attr__( 'Your logo', 'stamp-my-photos' ), esc_url( $src ), $src ? '' : ' hidden' );
		echo '<button type="button" class="button stamp-my-photos-logo-choose">' . esc_html__( 'Choose logo', 'stamp-my-photos' ) . '</button> ';
		echo '<button type="button" class="button-link stamp-my-photos-logo-remove"' . ( $id ? '' : ' hidden' ) . '>' . esc_html__( 'Remove logo', 'stamp-my-photos' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'A PNG with a transparent background works best. Used by the "Text with your logo" and "Logo only" styles.', 'stamp-my-photos' ) . '</p>';
		$options = array(
			'original' => __( 'Keep the colours of the logo', 'stamp-my-photos' ),
			'match'    => __( 'One colour, light or dark to match the photo', 'stamp-my-photos' ),
		);
		echo '<p>';
		foreach ( $options as $value => $label ) {
			printf(
				'<label><input type="radio" name="%1$s" value="%2$s" %3$s> %4$s</label><br>',
				esc_attr( self::name( 'logo_color' ) ),
				esc_attr( $value ),
				checked( $s['logo_color'], $value, false ),
				esc_html( $label )
			);
		}
		echo '</p></div>';
	}

	/**
	 * Field: colours.
	 */
	public static function field_colors() {
		$s      = self::get();
		$labels = array(
			'light'        => __( 'Light text', 'stamp-my-photos' ),
			'accent_light' => __( 'Accent with light text', 'stamp-my-photos' ),
			'dark'         => __( 'Dark text', 'stamp-my-photos' ),
			'accent_dark'  => __( 'Accent with dark text', 'stamp-my-photos' ),
			'date'         => __( 'Date stamp', 'stamp-my-photos' ),
		);
		echo '<fieldset class="stamp-my-photos-grid">';
		foreach ( $labels as $name => $label ) {
			printf(
				'<span class="stamp-my-photos-pair"><label><input type="color" name="%1$s" value="%2$s"> %3$s</label></span>',
				esc_attr( self::name( 'color_' . $name ) ),
				esc_attr( $s[ 'color_' . $name ] ),
				esc_html( $label )
			);
		}
		echo '</fieldset><p class="description">' . esc_html__( 'Light text gets a dark shadow, and dark text a light one. The accent colours the last part of the text, such as ".com".', 'stamp-my-photos' ) . '</p>';
	}

	/**
	 * Field: tone.
	 */
	public static function field_tone() {
		$s       = self::get();
		$options = array(
			'auto'     => __( 'Automatic, to suit each photo', 'stamp-my-photos' ),
			'on-dark'  => __( 'Always light, for dark photos', 'stamp-my-photos' ),
			'on-light' => __( 'Always dark, for bright photos', 'stamp-my-photos' ),
		);
		printf( '<select name="%s">', esc_attr( self::name( 'tone' ) ) );
		foreach ( $options as $value => $label ) {
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $value ), selected( $s['tone'], $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Field: size, margin, opacity, corner.
	 */
	public static function field_size() {
		$s = self::get();
		echo '<fieldset class="stamp-my-photos-grid">';
		printf(
			'<span class="stamp-my-photos-pair"><label>%1$s <input type="number" step="0.1" min="1.5" max="8" name="%2$s" value="%3$s" class="small-text"> %4$s</label></span>',
			esc_html__( 'Height', 'stamp-my-photos' ),
			esc_attr( self::name( 'size' ) ),
			esc_attr( (string) $s['size'] ),
			esc_html__( '% of the short side', 'stamp-my-photos' )
		);
		printf(
			'<span class="stamp-my-photos-pair"><label>%1$s <input type="number" step="0.1" min="0.5" max="8" name="%2$s" value="%3$s" class="small-text"> %4$s</label></span>',
			esc_html__( 'Margin', 'stamp-my-photos' ),
			esc_attr( self::name( 'margin' ) ),
			esc_attr( (string) $s['margin'] ),
			esc_html__( '% of the short side', 'stamp-my-photos' )
		);
		printf(
			'<span class="stamp-my-photos-pair"><label>%1$s <input type="number" step="5" min="20" max="100" name="%2$s" value="%3$s" class="small-text"> %%</label></span>',
			esc_html__( 'Opacity', 'stamp-my-photos' ),
			esc_attr( self::name( 'opacity' ) ),
			esc_attr( (string) $s['opacity'] )
		);
		printf( '<span class="stamp-my-photos-pair"><label>%1$s <select name="%2$s">', esc_html__( 'Corner', 'stamp-my-photos' ), esc_attr( self::name( 'corner' ) ) );
		printf( '<option value="br" %1$s>%2$s</option>', selected( $s['corner'], 'br', false ), esc_html__( 'Bottom right', 'stamp-my-photos' ) );
		printf( '<option value="bl" %1$s>%2$s</option>', selected( $s['corner'], 'bl', false ), esc_html__( 'Bottom left', 'stamp-my-photos' ) );
		echo '</select></label></span></fieldset>';
	}

	/**
	 * Field: text.
	 */
	public static function field_text() {
		$s = self::get();
		printf(
			'<input type="text" name="%1$s" value="%2$s" class="regular-text" maxlength="40"><p class="description">%3$s</p>',
			esc_attr( self::name( 'text' ) ),
			esc_attr( $s['text'] ),
			esc_html__( 'Your name, business or website, up to 40 characters. The fonts have most Latin, Greek and Cyrillic letters, but the date stamp style has no Vietnamese ones. For other letters, use a PNG image of your text as the logo. The part from the last dot on (such as ".com") is printed in the accent colour.', 'stamp-my-photos' )
		);
	}

	/**
	 * Field: minimum size.
	 */
	public static function field_min_size() {
		$s = self::get();
		printf(
			'<input type="number" step="1" min="300" max="20000" name="%1$s" value="%2$s" class="small-text"> %3$s',
			esc_attr( self::name( 'min_size' ) ),
			esc_attr( (string) $s['min_size'] ),
			esc_html__( 'pixels on the long side. Smaller images are left alone.', 'stamp-my-photos' )
		);
	}

	/**
	 * Field: options for existing images.
	 */
	public static function field_existing() {
		$s = self::get();
		printf(
			'<label><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label><p class="description">%4$s</p>',
			esc_attr( self::name( 'delete_originals' ) ),
			checked( 1, (int) $s['delete_originals'], false ),
			esc_html__( 'Delete the unwatermarked files after watermarking an existing image', 'stamp-my-photos' ),
			esc_html__( 'Watermarking an existing image writes new files with a "-wm" name, so image CDNs and browsers pick up the stamped version straight away, and updates the posts that use it. Off (recommended): the clean files stay at their old addresses for a week, because cached pages can still show them, and then move to a private folder. The old addresses then stop working, also in e-mails you have sent and on other sites that show the photo. The watermark can be changed or removed at any time. On: the clean files are deleted at once, and the watermark can no longer be changed or removed. An old file that a post, an excerpt, a widget, a custom field, a page builder, a theme file or another Media Library entry still uses stays where it is, and this screen lists it. With this option on, it stays until you delete the photo from the Media Library. When you update or remove a watermark, the files with the old mark stay for a week as well.', 'stamp-my-photos' )
		);
		self::move_box();
		printf(
			'<p><label>%1$s <input type="date" name="%2$s" value="%3$s"></label></p><p class="description">%4$s</p>',
			esc_html__( 'Bulk "Add watermark" skips images uploaded before', 'stamp-my-photos' ),
			esc_attr( self::name( 'skip_before' ) ),
			esc_attr( $s['skip_before'] ),
			esc_html__( 'Use this for older photos that already have a watermark baked in by hand. The day starts at midnight in your site\'s time zone. Leave empty to skip nothing.', 'stamp-my-photos' )
		);
	}

	/**
	 * Says how many photos have clean files at a public address, with a button
	 * that moves them to the private folder.
	 */
	private static function move_box() {
		list( $photos, $more ) = Stamp_My_Photos_Ondemand::staying( self::LISTED, true );
		if ( $photos ) {
			echo '<div class="stamp-my-photos-move">';
			self::move_list( __( 'These unwatermarked files could not be deleted, because something else on your site still uses them, or because the search could not be finished. They are still at their old, public addresses, and are deleted when you delete the photo from the Media Library.', 'stamp-my-photos' ), $photos, $more );
			echo '</div>';
		}

		$count = count( Stamp_My_Photos_Ondemand::public_photos() );
		if ( ! $count ) {
			return;
		}
		printf(
			'<div class="stamp-my-photos-move" data-max="%11$d" data-endpoint="%1$s" data-nonce="%2$s" data-working="%3$s" data-done="%4$s" data-stay="%5$s" data-failed="%6$s" data-more="%7$s"><p class="stamp-my-photos-move-intro"><strong>%8$s</strong> %9$s</p><p><button type="button" class="button hide-if-no-js">%10$s</button> <span class="stamp-my-photos-move-status" role="status" aria-live="polite"></span></p>',
			esc_url( admin_url( 'admin-ajax.php' ) ),
			esc_attr( wp_create_nonce( 'stamp_my_photos_move' ) ),
			/* translators: 1: photos done, 2: all photos. */
			esc_attr__( 'Moving: %1$d of %2$d photos…', 'stamp-my-photos' ),
			/* translators: %1$d: number of photos. */
			esc_attr__( 'Finished. Photos moved just now: %1$d.', 'stamp-my-photos' ),
			/* translators: %1$d: number of photos. */
			esc_attr__( 'Photos with a file that is still at its old address: %1$d. The list below says which.', 'stamp-my-photos' ),
			esc_attr__( 'The server did not answer as expected. Reload the page to see how many are left.', 'stamp-my-photos' ),
			/* translators: %1$d: number of photos. */
			esc_attr__( 'And %1$d more. Change these first.', 'stamp-my-photos' ),
			esc_html(
				sprintf(
					/* translators: %d: number of photos. */
					_n( '%d watermarked photo still has clean files at a public address.', '%d watermarked photos still have clean files at a public address.', $count, 'stamp-my-photos' ),
					$count
				)
			),
			esc_html__( 'Photos that you stamp now follow after a week, as long as the plugin is active. Use the button for photos that you stamped with version 1.0.0, or if you do not want to wait. Empty your page cache first if you stamped photos in the last few days: a cached page can still show the old files.', 'stamp-my-photos' ),
			esc_html__( 'Move them to the private folder now', 'stamp-my-photos' ),
			(int) self::LISTED
		);
		list( $photos, $more ) = Stamp_My_Photos_Ondemand::staying( self::LISTED );
		self::move_list( __( 'These files are still at their old addresses. Most often a widget, a custom field or a theme file still uses them. Change it there, then use the button again.', 'stamp-my-photos' ), $photos, $more );
		echo '</div>';
	}

	/**
	 * A list of photos with files at their old address.
	 *
	 * @param string             $intro  Text above it.
	 * @param array<int, string> $photos File names, by attachment ID.
	 * @param int                $more   How many photos are not in the list.
	 */
	private static function move_list( $intro, array $photos, $more ) {
		printf( '<div class="stamp-my-photos-move-list"%1$s><p>%2$s</p><ul>', $photos ? '' : ' hidden', esc_html( $intro ) );
		foreach ( $photos as $id => $files ) {
			$line = self::move_line( $id, $files );
			printf( '<li><a href="%1$s">%2$s</a>: %3$s</li>', esc_url( $line['url'] ), esc_html( $line['name'] ), esc_html( $line['text'] ) );
		}
		if ( $more ) {
			/* translators: %1$d: number of photos. */
			printf( '<li>%s</li>', esc_html( sprintf( __( 'And %1$d more. Change these first.', 'stamp-my-photos' ), $more ) ) );
		}
		echo '</ul></div>';
	}

	/**
	 * A line of the list of photos with files at their old address.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $text File names, or why nothing was moved.
	 * @return array{url:string, name:string, text:string}
	 */
	private static function move_line( $id, $text ) {
		return array(
			'url'  => admin_url( 'post.php?post=' . (int) $id . '&action=edit' ),
			'name' => wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ),
			'text' => $text,
		);
	}

	/**
	 * AJAX: moves the clean files of some photos to the private folder. The
	 * script asks again, from the last photo on, until there are none left.
	 */
	public static function ajax_move() {
		if ( ! check_ajax_referer( 'stamp_my_photos_move', 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$after = isset( $_POST['after'] ) ? absint( $_POST['after'] ) : 0;
		$ids   = Stamp_My_Photos_Ondemand::public_photos( $after );
		$end   = time() + 5;
		$out   = array(
			'moved' => 0,
			'stay'  => 0,
			'after' => $after,
			'left'  => count( $ids ),
			'list'  => array(),
		);
		foreach ( $ids as $id ) {
			$result = Stamp_My_Photos_Ondemand::move( $id );
			if ( is_wp_error( $result ) || $result['stay'] ) {
				++$out['stay'];
				$out['list'][] = self::move_line( $id, is_wp_error( $result ) ? $result->get_error_message() : $result['names'] );
			} else {
				++$out['moved'];
			}
			$out['after'] = $id;
			--$out['left'];
			if ( time() >= $end ) {
				break;
			}
		}
		wp_send_json_success( $out );
	}

	/**
	 * Field: live preview.
	 */
	public static function field_preview() {
		echo '<div class="stamp-my-photos-preview" data-endpoint="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'stamp_my_photos_preview' ) ) . '">';
		echo '<p><label>' . esc_html__( 'Show on', 'stamp-my-photos' ) . ' <select class="stamp-my-photos-preview-source">';
		echo '<option value="sample">' . esc_html__( 'Test card: a bright and a dark corner', 'stamp-my-photos' ) . '</option>';
		foreach ( self::preview_images() as $image ) {
			$title = get_the_title( $image );
			printf( '<option value="%1$d">%2$s</option>', (int) $image->ID, esc_html( $title ? $title : wp_basename( (string) get_attached_file( $image->ID ) ) ) );
		}
		echo '</select></label> <label><input type="checkbox" class="stamp-my-photos-preview-corner"> ' . esc_html__( 'Zoom into the corner', 'stamp-my-photos' ) . '</label></p>';
		echo '<img class="stamp-my-photos-preview-img" alt="' . esc_attr__( 'Watermark preview', 'stamp-my-photos' ) . '" src="" width="1240" height="300">';
		echo '<p class="stamp-my-photos-preview-note" role="status" data-failed="' . esc_attr__( 'The preview could not be drawn.', 'stamp-my-photos' ) . '" hidden></p>';
		echo '<p class="description">' . esc_html__( 'The preview follows the fields above before you save. Nothing is written to your images.', 'stamp-my-photos' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Recent photos to try the mark on. The preview draws on the file in the
	 * Media Library, so photos that carry a mark are left out: two marks would
	 * show, which real stamping never does.
	 *
	 * @return WP_Post[]
	 */
	private static function preview_images() {
		$recent = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => Stamp_My_Photos_Stamper::mime_types(),
				'post_status'    => 'inherit',
				'posts_per_page' => 100,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		$images = array();
		foreach ( $recent as $image ) {
			$status = Stamp_My_Photos_Ondemand::status( $image->ID );
			if ( 'none' === $status['state'] ) {
				$images[] = $image;
			}
			if ( 30 === count( $images ) ) {
				break;
			}
		}
		return $images;
	}

	/**
	 * Loads the script and styles of the settings screen.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'stamp-my-photos-admin', STAMP_MY_PHOTOS_URL . 'assets/css/admin.css', array(), STAMP_MY_PHOTOS_VERSION );
		wp_enqueue_script( 'stamp-my-photos-settings', STAMP_MY_PHOTOS_URL . 'assets/js/settings.js', array(), STAMP_MY_PHOTOS_VERSION, true );
	}

	/**
	 * Renders a preview JPEG with unsaved settings. GET, admin only.
	 */
	public static function ajax_preview() {
		check_ajax_referer( 'stamp_my_photos_preview' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'stamp-my-photos' ), '', array( 'response' => 403 ) );
		}
		$raw      = isset( $_GET[ self::OPTION ] ) && is_array( $_GET[ self::OPTION ] ) ? wp_unslash( $_GET[ self::OPTION ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
		$settings = self::sanitize( $raw );
		$source   = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : 'sample';
		$corner   = ! empty( $_GET['corner'] );

		// Saving would drop a logo that cannot be used, and use the text style
		// when there is none for "Logo only". Say why, instead of drawing
		// something that was not chosen.
		$only_logo = isset( $raw['style'] ) && 'logo' === $raw['style'];
		if ( ! empty( $raw['logo_id'] ) && ! $settings['logo_id'] && ( $only_logo || 'wordmark' === $settings['style'] ) ) {
			wp_send_json_error( self::bad_logo_text(), 400 );
		}
		if ( $only_logo && 'logo' !== $settings['style'] ) {
			wp_send_json_error( __( 'Choose a PNG logo above to see the "Logo only" style.', 'stamp-my-photos' ), 400 );
		}
		$jpeg = Stamp_My_Photos_Stamper::preview( $source, $settings, $corner );
		if ( is_wp_error( $jpeg ) ) {
			wp_send_json_error( $jpeg->get_error_message(), 400 );
		}
		nocache_headers();
		header( 'Content-Type: image/jpeg' );
		header( 'Content-Length: ' . strlen( $jpeg ) );
		echo $jpeg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary image.
		exit;
	}
}
