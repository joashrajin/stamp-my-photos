<?php
/**
 * Draws the watermark ("stamp") as a small transparent GD image.
 *
 * The stamp is always drawn the same way, by this plugin's own glyph
 * rasteriser on a GD canvas (no FreeType needed), whichever editor later
 * puts it on the photo. Glyph metrics, spacing and edges are therefore
 * identical in the GD and Imagick paths: Imagick only composites the
 * finished stamp.
 *
 * All sizes come from one unit, U = size% of the photo's short side, and are
 * rounded to whole pixels so plates, rules and shadows stay hard-edged.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stamp renderer.
 */
class Stamp_My_Photos_Renderer {

	/**
	 * Default colours, as hex. The site owner can change every one.
	 *
	 * The light and dark colours are for the type and its shadow, accent_light
	 * and accent_dark are the second colour next to each of them, and date is
	 * the colour of the date stamp.
	 *
	 * @var array<string, string>
	 */
	const DEFAULT_COLORS = array(
		'light'        => '#ffffff',
		'dark'         => '#1a1a1a',
		'accent_light' => '#8ec5ff',
		'accent_dark'  => '#1d5fa8',
		'date'         => '#f0b429',
	);

	/**
	 * Colours in use, as RGB. Set by prepare().
	 *
	 * @var array<string, int[]>
	 */
	private static $palette = array();

	/**
	 * The logo in use, or null. Set by prepare().
	 *
	 * @var array|null
	 */
	private static $logo = null;

	/**
	 * Whether the logo keeps its own colours. Set by prepare().
	 *
	 * @var bool
	 */
	private static $logo_original = true;

	/**
	 * Logos read in this request, by attachment ID.
	 *
	 * @var array<int, array|null>
	 */
	private static $logos = array();

	/**
	 * Longest side the logo is held at, in pixels.
	 */
	const LOGO_MASTER = 512;

	/**
	 * Largest logo file that is opened, in pixels (width times height).
	 */
	const LOGO_MAX_PIXELS = 4194304;

	/**
	 * Logo only: height of the logo as a multiple of the unit.
	 */
	const LOGO_ONLY_SCALE = 1.6;

	/**
	 * Widest a logo gets, as a multiple of its normal height. A wider logo is
	 * drawn less tall instead.
	 */
	const LOGO_MAX_RATIO = 6;

	/**
	 * Wordmark logo: height of the logo's ink (what is left after cropping)
	 * as a multiple of the cap height.
	 */
	const LOGO_SCALE = 1.35;

	/**
	 * Wordmark logo: gap between the logo and the word, times the cap height.
	 */
	const LOGO_GAP = 0.28;

	/**
	 * Wordmark logo: shift down from the centre of the cap band, times the
	 * cap height. At 0.10 the logo is centred on the whole ink band of a
	 * lowercase word (ascenders to descenders), its optical centre, instead of
	 * riding high on the cap band.
	 */
	const LOGO_DROP = 0.10;

	/**
	 * Font file paths.
	 *
	 * @return array{slab:string, mono:string}
	 */
	public static function fonts() {
		$dir = STAMP_MY_PHOTOS_DIR . 'assets/fonts/';
		return array(
			'slab'        => $dir . 'RobotoSlab-ExtraBold.ttf',
			'mono'        => $dir . 'FiraCode-SemiBold.ttf',
			'mono_medium' => $dir . 'FiraCode-Medium.ttf',
		);
	}

	/**
	 * Whether this server can draw stamps.
	 *
	 * @return bool
	 */
	public static function available() {
		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagesetpixel' ) ) {
			return false;
		}
		foreach ( self::fonts() as $font ) {
			if ( ! Stamp_My_Photos_Font::load( $font ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Style slugs and labels.
	 *
	 * @return array<string, string>
	 */
	public static function styles() {
		return array(
			'wordmark'  => __( 'Text with your logo in front of it (the logo is optional)', 'stamp-my-photos' ),
			'logo'      => __( 'Logo only', 'stamp-my-photos' ),
			'label'     => __( 'Label: a small tag with your text and the year the photo was taken', 'stamp-my-photos' ),
			'datestamp' => __( 'Date stamp: a film-camera line with your text and the date (best on darker photos)', 'stamp-my-photos' ),
		);
	}

	/**
	 * Works out the unit and margin in pixels for a photo.
	 *
	 * @param int   $width    Photo width.
	 * @param int   $height   Photo height.
	 * @param array $settings Settings.
	 * @return array{unit:int, margin:int}
	 */
	public static function geometry( $width, $height, array $settings ) {
		$short  = max( 1, min( (int) $width, (int) $height ) );
		$unit   = (int) max( 12, round( $short * (float) $settings['size'] / 100 ) );
		$margin = (int) max( 4, round( $short * (float) $settings['margin'] / 100 ) );
		return array(
			'unit'   => $unit,
			'margin' => $margin,
		);
	}

	/**
	 * Builds the stamp image.
	 *
	 * @param array $args {
	 *     Stamp arguments.
	 *
	 *     @type string   $style    wordmark|logo|label|datestamp.
	 *     @type int      $unit     Unit in pixels.
	 *     @type string   $tone     'on-dark' (light mark), 'on-light' (dark mark) or,
	 *                              for the date stamp only, 'strip' (on a dark strip).
	 *     @type string   $text     Text, e.g. "example.com".
	 *     @type int|null $date     Photo date (camera or file name) for the
	 *                              year/date line, or null to leave it out.
	 *     @type bool     $show_year Label: show the year line.
	 *     @type bool     $logo     Wordmark: draw the logo before the word.
	 *     @type int      $opacity  0-100.
	 * }
	 * @return resource|\GdImage|false Transparent truecolor image, or false when
	 *                                 there is nothing to draw it with.
	 */
	public static function stamp( array $args ) {
		$image = self::draw( $args, false );
		if ( $image && isset( $args['opacity'] ) && (int) $args['opacity'] < 100 ) {
			self::fade( $image, max( 0, (int) $args['opacity'] ) / 100 );
		}
		return $image;
	}

	/**
	 * The size of the image stamp() would draw, without drawing it.
	 *
	 * @param array $args Stamp arguments, see stamp().
	 * @return int[]|false Width and height.
	 */
	public static function measure( array $args ) {
		return self::draw( $args, true );
	}

	/**
	 * Draws the stamp in its style, or only works out its size.
	 *
	 * @param array $args    Stamp arguments, see stamp().
	 * @param bool  $measure Return the width and height instead of the image.
	 * @return resource|\GdImage|int[]|false
	 */
	private static function draw( array $args, $measure ) {
		if ( ! self::available() ) {
			return false;
		}
		if ( ! self::$palette ) {
			self::prepare( Stamp_My_Photos_Settings::get() );
		}
		$args = wp_parse_args(
			$args,
			array(
				'style'     => 'wordmark',
				'unit'      => 40,
				'tone'      => 'on-dark',
				'text'      => Stamp_My_Photos_Settings::default_text(),
				'date'      => null,
				'show_year' => true,
				'logo'      => false,
			)
		);

		switch ( $args['style'] ) {
			case 'label':
				return self::draw_label( $args, $measure );
			case 'datestamp':
				return self::draw_datestamp( $args, $measure );
			case 'logo':
				// Never the text instead: the owner chose not to print it.
				return self::$logo ? self::draw_logo( $args, $measure ) : false;
			default:
				return self::draw_wordmark( $args, $measure );
		}
	}

	/**
	 * Style 1: the text in bold slab type with a hard offset shadow, led by the
	 * site owner's logo when there is one.
	 *
	 * The logo is centred on the text's whole ink band. The text keeps its
	 * size, so the logo adds to the width of the mark, and its bounds are part
	 * of the stamp: the corner sampling and the margins cover it.
	 *
	 * @param array $args    Stamp arguments.
	 * @param bool  $measure Return the width and height instead of the image.
	 * @return resource|\GdImage|int[]
	 */
	private static function draw_wordmark( array $args, $measure ) {
		$u                  = (int) $args['unit'];
		$slab               = self::font( 'slab' );
		$dark               = 'on-light' === $args['tone'];
		list( $main, $tld ) = self::split_text( $args['text'] );

		// Text whose glyphs leave no ink (a blank glyph the settings did not
		// catch) would give a mark of the logo alone at a size taken from
		// nothing: draw the default word instead.
		$probe = Stamp_My_Photos_Raster::layout( $slab, 100, $main . $tld, -2 );
		if ( $probe['right'] <= $probe['left'] || $probe['bottom'] <= $probe['top'] ) {
			list( $main, $tld ) = self::split_text( Stamp_My_Photos_Settings::default_text() );
			$probe              = Stamp_My_Photos_Raster::layout( $slab, 100, $main . $tld, -2 );
		}

		// Size so the ink of the whole word (ascender to descender) is U.
		// Text with less ink than a capital (only x-height letters, or only
		// punctuation such as "..." or "-") is sized as if it were a capital
		// high, so the word and the logo cannot balloon past the mark's
		// normal size. The cap on em is a last safety net for odd fonts.
		$floor = 100 * $slab->cap_height / max( 1, $slab->upem );
		$em    = 100 * $u / max( 1, $floor, $probe['bottom'] - $probe['top'] );
		$em    = self::snap_cap( $slab, min( $em, 3 * $u ) );
		$run   = Stamp_My_Photos_Raster::layout( $slab, $em, $main . $tld, -0.02 * $em );
		$cap   = $em * $slab->cap_height / $slab->upem;

		// Ink box of the whole mark, relative to the word's origin (baseline y = 0).
		$left   = $run['left'];
		$right  = $run['right'];
		$top    = $run['top'];
		$bottom = $run['bottom'];

		$logo = ! empty( $args['logo'] ) ? self::$logo : null;
		if ( $logo ) {
			$logo_h = $cap * self::LOGO_SCALE;
			$logo_w = $logo_h * $logo['w'] / $logo['h'];
			if ( $logo_w > $logo_h * self::LOGO_MAX_RATIO ) {
				$logo_w = $logo_h * self::LOGO_MAX_RATIO;
				$logo_h = $logo_w * $logo['h'] / $logo['w'];
			}
			$logo_x = $run['left'] - $cap * self::LOGO_GAP - $logo_w;
			$logo_y = -$cap / 2 - $logo_h / 2 + $cap * self::LOGO_DROP;
			$left   = $logo_x;
			$top    = min( $top, $logo_y );
			$bottom = max( $bottom, $logo_y + $logo_h );
		}

		// A quiet hard edge, not a feature.
		$shadow = (int) max( 1, round( $u * ( $dark ? 0.05 : 0.06 ) ) );
		$pad    = $shadow + 2;
		$ox     = $pad - floor( $left );
		$oy     = $pad - floor( $top );
		$w      = (int) ( ceil( $right ) - floor( $left ) + $shadow + 2 * $pad );
		$h      = (int) ( ceil( $bottom ) - floor( $top ) + $shadow + 2 * $pad );
		if ( $measure ) {
			return array( $w, $h );
		}

		$im     = self::canvas( $w, $h );
		$colors = $dark
			? array(
				'main'   => 'dark',
				'tld'    => 'accent_dark',
				'shadow' => 'light',
			)
			: array(
				'main'   => 'light',
				'tld'    => 'accent_light',
				'shadow' => 'dark',
			);

		// The shadow is the same mark, solid, shifted down-right: no blur.
		// The logo ends before the text starts, so neither covers the other.
		if ( $logo ) {
			self::draw_logo_at( $im, $logo, $ox + $logo_x, $oy + $logo_y, $logo_w, $logo_h, $colors['main'], $colors['shadow'], $shadow );
		}
		Stamp_My_Photos_Raster::draw( $im, $slab, $run, $ox + $shadow, $oy + $shadow, self::rgb( $colors['shadow'] ) );
		Stamp_My_Photos_Raster::draw( $im, $slab, $run, $ox, $oy, self::rgb( $colors['main'] ), self::rgb( $colors['tld'] ), self::char_count( $main ) );
		return $im;
	}

	/**
	 * Style 2: the logo on its own.
	 *
	 * @param array $args    Stamp arguments.
	 * @param bool  $measure Return the width and height instead of the image.
	 * @return resource|\GdImage|int[]
	 */
	private static function draw_logo( array $args, $measure ) {
		$u    = (int) $args['unit'];
		$dark = 'on-light' === $args['tone'];
		$logo = self::$logo;

		$logo_h = $u * self::LOGO_ONLY_SCALE;
		$logo_w = $logo_h * $logo['w'] / $logo['h'];
		if ( $logo_w > $logo_h * self::LOGO_MAX_RATIO ) {
			$logo_w = $logo_h * self::LOGO_MAX_RATIO;
			$logo_h = $logo_w * $logo['h'] / $logo['w'];
		}
		$shadow = (int) max( 1, round( $u * 0.05 ) );
		$w      = (int) ceil( $logo_w ) + $shadow + 2;
		$h      = (int) ceil( $logo_h ) + $shadow + 2;
		if ( $measure ) {
			return array( $w, $h );
		}

		$im = self::canvas( $w, $h );
		self::draw_logo_at( $im, $logo, 1, 1, $logo_w, $logo_h, $dark ? 'dark' : 'light', $dark ? 'light' : 'dark', $shadow );
		return $im;
	}

	/**
	 * Draws the logo: in its own colours, or in one colour with the same hard
	 * shadow as the text.
	 *
	 * @param resource|\GdImage $im     Canvas (alpha blending on).
	 * @param array             $logo   From load_logo().
	 * @param float             $x      Left edge.
	 * @param float             $y      Top edge.
	 * @param float             $w      Width.
	 * @param float             $h      Height.
	 * @param string            $color  Colour name for a one-colour logo.
	 * @param string            $under  Colour name of its shadow.
	 * @param int               $shadow Shadow offset in pixels.
	 */
	private static function draw_logo_at( $im, array $logo, $x, $y, $w, $h, $color, $under, $shadow ) {
		// A logo that fills its whole box has no shape of its own: in one
		// colour it would print as a solid block.
		if ( self::$logo_original || $logo['solid'] ) {
			imagecopyresampled( $im, $logo['image'], (int) round( $x ), (int) round( $y ), 0, 0, (int) max( 1, round( $w ) ), (int) max( 1, round( $h ) ), $logo['w'], $logo['h'] );
			return;
		}
		$mask = self::scale_mask( $logo, $x, $y, $h );
		self::draw_coverage( $im, self::extrude( $mask, $shadow ), 0, 0, self::rgb( $under ) );
		self::draw_coverage( $im, $mask, 0, 0, self::rgb( $color ) );
	}

	/**
	 * Takes the colours and the logo from the settings. Call it before
	 * drawing, and before a photo is decoded, so that the GD memory check can
	 * see the logo's memory.
	 *
	 * @param array $settings Settings.
	 */
	public static function prepare( array $settings ) {
		foreach ( self::DEFAULT_COLORS as $name => $default ) {
			$hex = isset( $settings[ 'color_' . $name ] ) ? sanitize_hex_color( $settings[ 'color_' . $name ] ) : '';
			$hex = ltrim( $hex ? $hex : $default, '#' );
			if ( 3 === strlen( $hex ) ) {
				$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
			}
			self::$palette[ $name ] = array_map( 'hexdec', str_split( $hex, 2 ) );
		}
		self::$logo_original = ! isset( $settings['logo_color'] ) || 'match' !== $settings['logo_color'];
		self::$logo          = null;
		$id                  = isset( $settings['logo_id'] ) ? (int) $settings['logo_id'] : 0;
		if ( $id && isset( $settings['style'] ) && in_array( $settings['style'], array( 'wordmark', 'logo' ), true ) && self::available() ) {
			self::$logo = self::logo( $id );
		}
	}

	/**
	 * A logo, read once per request.
	 *
	 * @param int $id Attachment ID.
	 * @return array|null From load_logo().
	 */
	private static function logo( $id ) {
		if ( ! array_key_exists( $id, self::$logos ) ) {
			self::$logos[ $id ] = self::load_logo( $id );
		}
		return self::$logos[ $id ];
	}

	/**
	 * Whether prepare() found a logo that can be drawn.
	 *
	 * @return bool
	 */
	public static function has_logo() {
		return null !== self::$logo;
	}

	/**
	 * Whether an image can be used as the logo: a PNG that really opens and
	 * is not fully transparent.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function logo_usable( $id ) {
		$id = (int) $id;
		return $id > 0 && null !== self::logo( $id );
	}

	/**
	 * The characters of a text that the font of a style does not have. They
	 * would be printed as "?".
	 *
	 * @param string $text  Text (UTF-8).
	 * @param string $style Style slug.
	 * @return string[] Each character once, in the order of the text. Empty for
	 *                  the "logo" style, which prints no text.
	 */
	public static function missing_chars( $text, $style ) {
		if ( 'logo' === $style || ! self::available() ) {
			return array();
		}
		$caps    = 'datestamp' === $style; // Printed in capitals.
		$font    = self::font( $caps ? 'mono' : 'slab' );
		$missing = array();
		foreach ( self::chars( self::visible_text( $text ) ) as $char ) {
			foreach ( self::chars( $caps ? self::upper( $char ) : $char ) as $printed ) {
				if ( ! $font->char_glyph( $printed ) ) {
					$missing[ $char ] = $char;
				}
			}
		}
		return array_values( $missing );
	}

	/**
	 * The PNG file to read a logo from: the original, or a smaller size
	 * WordPress made when the original is very large.
	 *
	 * @param int $id Attachment ID.
	 * @return string Path, or '' when the attachment cannot be used as a logo.
	 */
	public static function logo_file( $id ) {
		if ( 'attachment' !== get_post_type( $id ) ) {
			return '';
		}
		$file  = (string) get_attached_file( $id );
		$files = array( $file );
		foreach ( array( 'large', 'medium_large', 'medium' ) as $size ) {
			$smaller = image_get_intermediate_size( $id, $size );
			if ( $smaller && ! empty( $smaller['file'] ) ) {
				$files[] = path_join( dirname( $file ), wp_basename( $smaller['file'] ) );
			}
		}
		foreach ( $files as $path ) {
			if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) || 'image/png' !== wp_get_image_mime( $path ) ) {
				continue;
			}
			$size = wp_getimagesize( $path );
			if ( $size && $size[0] > 0 && $size[1] > 0 && $size[0] * $size[1] <= self::LOGO_MAX_PIXELS ) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * Reads the logo, cropped to its ink: the picture itself, and its alpha
	 * channel as one byte of coverage (0-255) per pixel.
	 *
	 * @param int $id Attachment ID.
	 * @return array{w:int, h:int, data:string, image:mixed, solid:bool}|null
	 */
	private static function load_logo( $id ) {
		$file = self::logo_file( $id );
		if ( '' === $file || ! function_exists( 'imagecreatefrompng' ) ) {
			return null;
		}
		wp_raise_memory_limit( 'image' );
		$png = @imagecreatefrompng( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken file only drops the logo.
		if ( ! $png ) {
			return null;
		}
		// A copy at the master size, in true colour with full alpha.
		$pw = imagesx( $png );
		$ph = imagesy( $png );
		$s  = min( 1, self::LOGO_MASTER / max( $pw, $ph ) );
		$w  = (int) max( 1, round( $pw * $s ) );
		$h  = (int) max( 1, round( $ph * $s ) );
		$im = self::canvas( $w, $h );
		imagealphablending( $im, false );
		imagecopyresampled( $im, $png, 0, 0, 0, 0, $w, $h, $pw, $ph );
		self::free( $png );

		// GD alpha (0 opaque to 127 transparent) to coverage bytes.
		$rows = array();
		$sum  = 0;
		$x0   = $w;
		$x1   = -1;
		$y0   = $h;
		$y1   = -1;
		for ( $y = 0; $y < $h; $y++ ) {
			$row = '';
			for ( $x = 0; $x < $w; $x++ ) {
				$cover = 127 - ( ( imagecolorat( $im, $x, $y ) >> 24 ) & 0x7F );
				if ( $cover > 0 ) {
					$sum += $cover;
					$x0   = min( $x0, $x );
					$x1   = max( $x1, $x );
					$y0   = min( $y0, $y );
					$y1   = max( $y1, $y );
				}
				$row .= chr( (int) round( $cover * 255 / 127 ) );
			}
			$rows[] = $row;
		}
		if ( $x1 < 0 ) {
			self::free( $im );
			return null; // Fully transparent.
		}
		$cw   = $x1 - $x0 + 1;
		$ch   = $y1 - $y0 + 1;
		$data = '';
		for ( $y = $y0; $y <= $y1; $y++ ) {
			$data .= substr( $rows[ $y ], $x0, $cw );
		}
		$crop = self::canvas( $cw, $ch );
		imagealphablending( $crop, false );
		imagecopy( $crop, $im, 0, 0, $x0, $y0, $cw, $ch );
		self::free( $im );
		return array(
			'w'     => $cw,
			'h'     => $ch,
			'data'  => $data,
			'image' => $crop,
			'solid' => $sum > 0.92 * 127 * $cw * $ch,
		);
	}

	/**
	 * Scales a coverage mask to a height at a sub-pixel position.
	 *
	 * Going down (the normal case: the master is up to 512 px), every output
	 * pixel gets the exact area average of the mask under it (a box filter
	 * with fractional weights at the edges), so thin strokes stay smooth and
	 * keep their weight instead of breaking up. Going up (a stamp taller than
	 * the master, only on very large photos at large sizes), coverage is
	 * interpolated bilinearly, so edges stay soft instead of stepping.
	 *
	 * @param array $mask   From load_logo().
	 * @param float $x      Left edge in the image.
	 * @param float $y      Top edge in the image.
	 * @param float $height Height in pixels.
	 * @return array{x:int, y:int, w:int, rows:string[]} One coverage byte per
	 *         output pixel, from (x, y).
	 */
	private static function scale_mask( array $mask, $x, $y, $height ) {
		$s = max( 0.001, $height / $mask['h'] ); // Output pixels per mask pixel.
		return $s > 1 ? self::scale_up( $mask, $x, $y, $s ) : self::scale_down( $mask, $x, $y, $s );
	}

	/**
	 * Box-filter reduction for scale_mask(). Mask rows are reduced to the
	 * output columns as the output rows need them, so only a row or two is
	 * held at a time.
	 *
	 * @param array $mask Mask.
	 * @param float $x    Left edge.
	 * @param float $y    Top edge.
	 * @param float $s    Output pixels per mask pixel (at most 1).
	 * @return array
	 */
	private static function scale_down( array $mask, $x, $y, $s ) {
		$mw   = $mask['w'];
		$data = $mask['data'];
		$cols = self::box_weights( $x, $mw, $s );
		$rows = self::box_weights( $y, $mask['h'], $s );

		// Weights are lengths in mask pixels, and one output pixel covers
		// 1/s^2 mask pixels.
		$norm  = $s * $s;
		$cache = array();
		$out   = array();
		foreach ( $rows['w'] as $j => $taps ) {
			$line = array_fill( 0, count( $cols['w'] ), 0.0 );
			foreach ( $taps as $sy => $wy ) {
				if ( ! isset( $cache[ $sy ] ) ) {
					$o   = $sy * $mw;
					$red = array();
					foreach ( $cols['w'] as $i => $col ) {
						$sum = 0;
						foreach ( $col as $sx => $wx ) {
							$sum += ord( $data[ $o + $sx ] ) * $wx;
						}
						$red[ $i ] = $sum;
					}
					$cache = array( $sy => $red ); // The next output row starts on this mask row at most.
				}
				foreach ( $cache[ $sy ] as $i => $v ) {
					$line[ $i ] += $v * $wy;
				}
			}
			$bytes = '';
			foreach ( $line as $v ) {
				$v      = (int) round( $v * $norm );
				$bytes .= chr( $v > 255 ? 255 : $v );
			}
			$out[ $j ] = $bytes;
		}
		return array(
			'x'    => $cols['start'],
			'y'    => $rows['start'],
			'w'    => count( $cols['w'] ),
			'rows' => $out,
		);
	}

	/**
	 * Bilinear enlargement for scale_mask() (outside the mask is empty).
	 *
	 * @param array $mask Mask.
	 * @param float $x    Left edge.
	 * @param float $y    Top edge.
	 * @param float $s    Output pixels per mask pixel (above 1).
	 * @return array
	 */
	private static function scale_up( array $mask, $x, $y, $s ) {
		$mw   = $mask['w'];
		$mh   = $mask['h'];
		$data = $mask['data'];
		$cols = self::lerp_taps( $x, $mw, $s );
		$rows = self::lerp_taps( $y, $mh, $s );
		$out  = array();
		foreach ( $rows['t'] as $j => $ty ) {
			list( $ky, $fy ) = $ty;
			$bytes           = '';
			foreach ( $cols['t'] as $tx ) {
				list( $kx, $fx ) = $tx;
				$v               = 0.0;
				foreach ( array( array( $ky, 1 - $fy ), array( $ky + 1, $fy ) ) as $py ) {
					if ( $py[0] < 0 || $py[0] >= $mh || $py[1] <= 0 ) {
						continue;
					}
					$o = $py[0] * $mw;
					if ( $kx >= 0 && $kx < $mw ) {
						$v += ord( $data[ $o + $kx ] ) * ( 1 - $fx ) * $py[1];
					}
					if ( $kx + 1 >= 0 && $kx + 1 < $mw ) {
						$v += ord( $data[ $o + $kx + 1 ] ) * $fx * $py[1];
					}
				}
				$v      = (int) round( $v );
				$bytes .= chr( $v > 255 ? 255 : $v );
			}
			$out[ $j ] = $bytes;
		}
		return array(
			'x'    => $cols['start'],
			'y'    => $rows['start'],
			'w'    => count( $cols['t'] ),
			'rows' => $out,
		);
	}

	/**
	 * Bilinear sample points along one axis: for each output pixel centre,
	 * the mask pixel before it and the fraction towards the next.
	 *
	 * @param float $offset Output position of the mask's first edge.
	 * @param int   $length Mask length in pixels.
	 * @param float $scale  Output pixels per mask pixel.
	 * @return array{start:int, t:array<int, array{0:int, 1:float}>}
	 */
	private static function lerp_taps( $offset, $length, $scale ) {
		$start = (int) floor( $offset );
		$end   = (int) ceil( $offset + $length * $scale );
		$out   = array();
		for ( $p = $start; $p < $end; $p++ ) {
			$u                  = ( $p + 0.5 - $offset ) / $scale - 0.5;
			$k                  = (int) floor( $u );
			$out[ $p - $start ] = array( $k, $u - $k );
		}
		return array(
			'start' => $start,
			't'     => $out,
		);
	}

	/**
	 * Draws scaled coverage in one colour, shifted by whole pixels.
	 *
	 * @param resource|\GdImage $im     Image (alpha blending on).
	 * @param array             $scaled From scale_mask() or extrude().
	 * @param int               $dx     Shift right.
	 * @param int               $dy     Shift down.
	 * @param int[]             $rgb    Colour.
	 */
	private static function draw_coverage( $im, array $scaled, $dx, $dy, array $rgb ) {
		$img_w = imagesx( $im );
		$img_h = imagesy( $im );
		$base  = ( $rgb[0] << 16 ) | ( $rgb[1] << 8 ) | $rgb[2];
		foreach ( $scaled['rows'] as $j => $line ) {
			$py = $scaled['y'] + $j + (int) $dy;
			if ( $py < 0 || $py >= $img_h ) {
				continue;
			}
			for ( $i = 0, $n = strlen( $line ); $i < $n; $i++ ) {
				$cov = ord( $line[ $i ] );
				$px  = $scaled['x'] + $i + (int) $dx;
				if ( $cov < 2 || $px < 0 || $px >= $img_w ) {
					continue;
				}
				$alpha = 127 - (int) round( $cov * 127 / 255 );
				imagesetpixel( $im, $px, $py, ( $alpha << 24 ) | $base );
			}
		}
	}

	/**
	 * The hard shadow of a scaled mask: the mask swept down-right from 1 to
	 * $shadow pixels (the union of every step). On thick shapes this is the
	 * same as one copy at the full offset; on thin strokes it keeps the shadow
	 * attached as a solid edge instead of a second, detached outline.
	 *
	 * @param array $scaled From scale_mask().
	 * @param int   $shadow Offset in pixels.
	 * @return array Same shape as scale_mask(), grown by $shadow.
	 */
	private static function extrude( array $scaled, $shadow ) {
		$shadow = max( 1, (int) $shadow );
		$h      = count( $scaled['rows'] );
		$w      = $scaled['w'];
		$out    = array();
		for ( $j = 0; $j < $h + $shadow; $j++ ) {
			$line = array_fill( 0, $w + $shadow, 0 );
			for ( $k = 1; $k <= $shadow; $k++ ) {
				$sj = $j - $k;
				if ( $sj < 0 || $sj >= $h ) {
					continue;
				}
				$src = $scaled['rows'][ $sj ];
				for ( $i = 0; $i < $w; $i++ ) {
					if ( "\0" === $src[ $i ] ) {
						continue;
					}
					$cov = ord( $src[ $i ] );
					if ( $cov > $line[ $i + $k ] ) {
						$line[ $i + $k ] = $cov;
					}
				}
			}
			$out[ $j ] = pack( 'C*', ...$line );
		}
		return array(
			'x'    => $scaled['x'],
			'y'    => $scaled['y'],
			'w'    => $w + $shadow,
			'rows' => $out,
		);
	}

	/**
	 * Box filter taps along one axis: for each output pixel, the mask pixels
	 * it covers and by how much (in mask pixels).
	 *
	 * @param float $offset Output position of the mask's first edge.
	 * @param int   $length Mask length in pixels.
	 * @param float $scale  Output pixels per mask pixel.
	 * @return array{start:int, w:array<int, array<int, float>>}
	 */
	private static function box_weights( $offset, $length, $scale ) {
		$start = (int) floor( $offset );
		$end   = (int) ceil( $offset + $length * $scale );
		$out   = array();
		for ( $p = $start; $p < $end; $p++ ) {
			// The output pixel [p, p+1) in mask coordinates.
			$a    = max( 0.0, ( $p - $offset ) / $scale );
			$b    = min( (float) $length, ( $p + 1 - $offset ) / $scale );
			$taps = array();
			for ( $k = (int) floor( $a ); $k < $b && $k < $length; $k++ ) {
				$wt = min( $b, $k + 1 ) - max( $a, $k );
				if ( $wt > 0 ) {
					$taps[ $k ] = $wt;
				}
			}
			$out[ $p - $start ] = $taps;
		}
		return array(
			'start' => $start,
			'w'     => $out,
		);
	}

	/**
	 * Style 3: printed label. A dark plate (light only on near-black corners)
	 * with the text, a hairline rule and the year in mono, plus a hard block
	 * shadow in the light accent colour. Without a photo date there is no
	 * rule and no year.
	 *
	 * @param array $args    Stamp arguments.
	 * @param bool  $measure Return the width and height instead of the image.
	 * @return resource|\GdImage|int[]
	 */
	private static function draw_label( array $args, $measure ) {
		$u                  = (int) $args['unit'];
		$slab               = self::font( 'slab' );
		$mono               = self::font( 'mono_medium' );
		$light              = 'on-dark' === $args['tone'];
		list( $main, $tld ) = self::split_text( $args['text'] );

		$plate_h = $u;
		$border  = $light ? (int) max( 1, round( $u * 0.045 ) ) : 0;
		$shadow  = (int) max( 2, round( $u * 0.15 ) );
		$pad_x   = (int) round( $u * 0.34 );

		$cap = (int) max( 5, round( $u * 0.42 ) );
		$em  = $cap * $slab->upem / $slab->cap_height;
		$run = Stamp_My_Photos_Raster::layout( $slab, $em, $main . $tld, -0.02 * $em );

		$year_run = null;
		$year_cap = (int) max( 5, round( $u * 0.28 ) );
		if ( $args['show_year'] && $args['date'] ) {
			$year_em  = $year_cap * $mono->upem / $mono->cap_height;
			$year_run = Stamp_My_Photos_Raster::layout( $mono, $year_em, gmdate( 'Y', (int) $args['date'] ), 0.10 * $year_em );
		}

		$rule = (int) max( 1, round( $u * 0.022 ) );
		$gap  = (int) round( $u * 0.26 );

		$word_w  = $run['right'] - $run['left'];
		$year_w  = $year_run ? $year_run['right'] - $year_run['left'] : 0;
		$plate_w = (int) ceil( $pad_x + $word_w + ( $year_run ? $gap + $rule + $gap + $year_w : 0 ) + $pad_x );

		$w = $plate_w + $shadow;
		$h = $plate_h + $shadow;
		if ( $measure ) {
			return array( $w, $h );
		}

		$im = self::canvas( $w, $h );

		$text_color = $light ? 'dark' : 'light';
		$tld_color  = $light ? 'accent_dark' : 'accent_light';

		// Block shadow, then the plate (with a dark border when it is light).
		imagefilledrectangle( $im, $shadow, $shadow, $w - 1, $h - 1, self::color( $im, 'accent_light' ) );
		if ( $border ) {
			imagefilledrectangle( $im, 0, 0, $plate_w - 1, $plate_h - 1, self::color( $im, 'dark' ) );
		}
		imagefilledrectangle( $im, $border, $border, $plate_w - 1 - $border, $plate_h - 1 - $border, self::color( $im, $light ? 'light' : 'dark' ) );

		// Cap height centred on the plate, baseline on a whole pixel.
		$baseline = (int) round( ( $plate_h + $cap ) / 2 );
		Stamp_My_Photos_Raster::draw( $im, $slab, $run, $pad_x - $run['left'], $baseline, self::rgb( $text_color ), self::rgb( $tld_color ), self::char_count( $main ) );

		if ( $year_run ) {
			$rx     = (int) round( $pad_x + $word_w + $gap );
			$rule_h = (int) round( $plate_h * 0.5 );
			$ry     = (int) round( ( $plate_h - $rule_h ) / 2 );
			imagefilledrectangle( $im, $rx, $ry, $rx + $rule - 1, $ry + $rule_h - 1, self::color( $im, $text_color, $light ? 0 : 40 ) );

			$yx = $rx + $rule + $gap - $year_run['left'];
			$yb = (int) round( ( $plate_h + $year_cap ) / 2 );
			Stamp_My_Photos_Raster::draw( $im, $mono, $year_run, $yx, $yb, self::rgb( $text_color ) );
		}
		return $im;
	}

	/**
	 * Style 4: film-camera date imprint. Mono caps with a hard 1px-scale
	 * shadow: ochre on dark corners, ink on bright ones, and on a dark strip
	 * when the corner is half bright and half dark. Without a photo date it
	 * prints the name only, never a made-up date.
	 *
	 * @param array $args    Stamp arguments.
	 * @param bool  $measure Return the width and height instead of the image.
	 * @return resource|\GdImage|int[]
	 */
	private static function draw_datestamp( array $args, $measure ) {
		$u     = (int) $args['unit'];
		$mono  = self::font( 'mono' );
		$tone  = (string) $args['tone'];
		$strip = 'strip' === $tone;

		$text = self::visible_text( $args['text'] );
		$text = self::upper( '' === $text ? Stamp_My_Photos_Settings::default_text() : $text );
		if ( $args['date'] ) {
			$text .= ' · ' . self::upper( self::format_date( (int) $args['date'] ) );
		}

		$cap = (int) max( 6, round( $u * 0.46 ) );
		$em  = $cap * $mono->upem / $mono->cap_height;
		$run = Stamp_My_Photos_Raster::layout( $mono, $em, $text, 0.04 * $em );

		if ( $strip ) {
			// Type on a solid dark strip: reads on any mix of light and dark.
			// The strip is centred on the cap band. Ink that rises above the
			// caps (accents on capitals, brackets, "|", "$") or drops below
			// the baseline grows the strip on that side, so it keeps at least
			// $clear of ink around it instead of running off the edge.
			$pad_x = (int) round( $cap * 0.55 );
			$pad_y = (int) round( $cap * 0.42 );
			$clear = (int) max( 1, round( $cap * 0.12 ) );
			$above = (int) max( 0, ceil( -$run['top'] ) - $cap - ( $pad_y - $clear ) );
			$below = (int) max( 0, ceil( $run['bottom'] ) - ( $pad_y - $clear ) );
			$w     = (int) ( ceil( $run['right'] ) - floor( $run['left'] ) + 2 * $pad_x );
			$h     = $cap + 2 * $pad_y + $above + $below;
			if ( $measure ) {
				return array( $w, $h );
			}

			$im = self::canvas( $w, $h );
			imagefilledrectangle( $im, 0, 0, $w - 1, $h - 1, self::color( $im, 'dark' ) );
			Stamp_My_Photos_Raster::draw( $im, $mono, $run, $pad_x - floor( $run['left'] ), $pad_y + $above + $cap, self::rgb( 'date' ) );
			return $im;
		}

		// The canvas starts at the cap line plus the padding. The overshoot
		// of round capitals and digits fits in that padding; ink that rises
		// higher (accents on capitals, brackets, "|", "$") grows the canvas
		// upwards so it is not cropped, keeping a pixel clear above it.
		$shadow = (int) max( 1, round( $cap * 0.08 ) );
		$pad    = $shadow + 2;
		$above  = (int) max( 0, ceil( -$run['top'] ) - $cap - ( $pad - 1 ) );
		$ox     = $pad - floor( $run['left'] );
		$oy     = $pad + $above + $cap;
		$w      = (int) ( ceil( $run['right'] ) - floor( $run['left'] ) + $shadow + 2 * $pad );
		$h      = (int) ( ceil( $run['bottom'] ) + $cap + $above + $shadow + 2 * $pad );
		if ( $measure ) {
			return array( $w, $h );
		}

		$im   = self::canvas( $w, $h );
		$dark = 'on-light' === $tone;
		$fg   = $dark ? 'dark' : 'date';
		$sh   = $dark ? 'light' : 'dark';
		Stamp_My_Photos_Raster::draw( $im, $mono, $run, $ox + $shadow, $oy + $shadow, self::rgb( $sh ) );
		Stamp_My_Photos_Raster::draw( $im, $mono, $run, $ox, $oy, self::rgb( $fg ) );
		return $im;
	}

	/**
	 * Rounds an em size so the cap height lands on whole pixels, which keeps
	 * the baseline and the tops of capitals and ascenders sharp.
	 *
	 * @param Stamp_My_Photos_Font $font Font.
	 * @param float                $em   Pixels per em.
	 * @return float
	 */
	private static function snap_cap( Stamp_My_Photos_Font $font, $em ) {
		$cap = max( 1, round( $em * $font->cap_height / $font->upem ) );
		return $cap * $font->upem / $font->cap_height;
	}

	/**
	 * A bundled font.
	 *
	 * @param string $key slab|mono|mono_medium.
	 * @return Stamp_My_Photos_Font
	 */
	private static function font( $key ) {
		$fonts = self::fonts();
		return Stamp_My_Photos_Font::load( $fonts[ $key ] );
	}

	/**
	 * Formats a date like "22 Jan 2026", in the site language, or like
	 * "2026-01-22" when the font does not have the letters of that language.
	 *
	 * The timestamp is a "wall clock" value (EXIF has no time zone), so it is
	 * formatted as UTC.
	 *
	 * @param int $timestamp Timestamp.
	 * @return string
	 */
	public static function format_date( $timestamp ) {
		/* translators: Date format for the date stamp, see https://www.php.net/manual/datetime.format.php */
		$format = _x( 'j M Y', 'date stamp format', 'stamp-my-photos' );
		$date   = (string) wp_date( $format, $timestamp, new DateTimeZone( 'UTC' ) );
		return self::missing_chars( $date, 'datestamp' ) ? gmdate( 'Y-m-d', $timestamp ) : $date;
	}

	/**
	 * Splits "example.com" into "example" and ".com" (the coloured part).
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function split_text( $text ) {
		$text = self::visible_text( $text );
		if ( '' === $text ) {
			$text = Stamp_My_Photos_Settings::default_text();
		}
		$dot = strrpos( $text, '.' );
		if ( false === $dot || 0 === $dot ) {
			return array( $text, '' );
		}
		return array( substr( $text, 0, $dot ), substr( $text, $dot ) );
	}

	/**
	 * Trims the text, Unicode spaces (U+00A0, U+2009, U+3000...) and
	 * invisible format characters included, which trim() keeps. Text made
	 * only of those comes back as ''.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function visible_text( $text ) {
		$text    = trim( (string) $text );
		$trimmed = preg_replace( '/^[\p{Z}\p{C}\s]+|[\p{Z}\p{C}\s]+$/u', '', $text );
		return is_string( $trimmed ) ? $trimmed : $text; // Invalid UTF-8: keep it, missing glyphs draw as "?".
	}

	/**
	 * Multibyte-safe upper case.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function upper( $text ) {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $text, 'UTF-8' ) : strtoupper( $text );
	}

	/**
	 * Number of characters (UTF-8).
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function char_count( $text ) {
		return count( self::chars( $text ) );
	}

	/**
	 * Splits a string into UTF-8 characters.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function chars( $text ) {
		$chars = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $chars ) ? $chars : str_split( (string) $text );
	}

	/**
	 * A transparent truecolor canvas.
	 *
	 * @param int $w Width.
	 * @param int $h Height.
	 * @return resource|\GdImage
	 */
	private static function canvas( $w, $h ) {
		$im = imagecreatetruecolor( max( 1, (int) $w ), max( 1, (int) $h ) );
		imagealphablending( $im, false );
		imagesavealpha( $im, true );
		imagefilledrectangle( $im, 0, 0, (int) $w - 1, (int) $h - 1, imagecolorallocatealpha( $im, 0, 0, 0, 127 ) );
		imagealphablending( $im, true );
		return $im;
	}

	/**
	 * A colour in use.
	 *
	 * @param string $name Colour name.
	 * @return int[]
	 */
	private static function rgb( $name ) {
		if ( ! self::$palette ) {
			self::prepare( Stamp_My_Photos_Settings::get() );
		}
		return self::$palette[ $name ];
	}

	/**
	 * Allocates a colour in use.
	 *
	 * @param resource|\GdImage $im    Image.
	 * @param string            $name  Colour name.
	 * @param int               $alpha GD alpha 0 (opaque) to 127.
	 * @return int
	 */
	private static function color( $im, $name, $alpha = 0 ) {
		$rgb = self::rgb( $name );
		return imagecolorallocatealpha( $im, $rgb[0], $rgb[1], $rgb[2], $alpha );
	}

	/**
	 * Multiplies the stamp's alpha by an opacity.
	 *
	 * @param resource|\GdImage $im      Stamp.
	 * @param float             $opacity 0-1.
	 */
	private static function fade( $im, $opacity ) {
		$w = imagesx( $im );
		$h = imagesy( $im );
		imagealphablending( $im, false );
		for ( $y = 0; $y < $h; $y++ ) {
			for ( $x = 0; $x < $w; $x++ ) {
				$rgba  = imagecolorat( $im, $x, $y );
				$alpha = ( $rgba >> 24 ) & 0x7F;
				if ( 127 === $alpha ) {
					continue;
				}
				$new = 127 - (int) round( ( 127 - $alpha ) * $opacity );
				imagesetpixel( $im, $x, $y, ( $rgba & 0xFFFFFF ) | ( $new << 24 ) );
			}
		}
		imagealphablending( $im, true );
	}

	/**
	 * Where the stamp goes on a photo.
	 *
	 * @param int    $width   Photo width.
	 * @param int    $height  Photo height.
	 * @param int    $stamp_w Stamp width.
	 * @param int    $stamp_h Stamp height.
	 * @param int    $margin  Margin in pixels.
	 * @param string $corner  'br' or 'bl'.
	 * @return int[] x, y.
	 */
	public static function position( $width, $height, $stamp_w, $stamp_h, $margin, $corner ) {
		$x = 'bl' === $corner ? $margin : $width - $margin - $stamp_w;
		$y = $height - $margin - $stamp_h;
		return array( (int) max( 0, $x ), (int) max( 0, $y ) );
	}

	/**
	 * Frees a GD image. imagedestroy() has done nothing since PHP 8.0 and is
	 * deprecated in PHP 8.5, so it is only called on PHP 7.
	 *
	 * @param mixed $im Image.
	 */
	public static function free( $im ) {
		if ( PHP_VERSION_ID < 80000 && is_resource( $im ) ) {
			imagedestroy( $im ); // phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions -- PHP 7 only.
		}
	}

	/**
	 * Lightness (0-1) of a colour in use on the same scale as the samples.
	 *
	 * @param string $name Colour name.
	 * @return float
	 */
	private static function luma( $name ) {
		$c = self::rgb( $name );
		return self::pixel_luminance( $c[0], $c[1], $c[2] );
	}

	/**
	 * Picks the version of the mark for the corner behind it.
	 *
	 * Label: the dark plate carries its own contrast, so it is used everywhere
	 * except on near-black corners, where its edges would merge into the
	 * photo and the light plate is used instead.
	 *
	 * Wordmark and date stamp: each version is scored on every sample of the
	 * corner as the better of "text against the photo" and, weighted down,
	 * "shadow against the photo" (the hard shadow outlines the letters where
	 * the text colour is close to the photo). The score of a version is its
	 * 10th percentile, so a corner that is half bright and half dark is judged
	 * by the half where the mark would vanish, not by the average. The
	 * wordmark leans towards the light version (light type with a dark shadow
	 * reads well up to mid-tones). The date stamp uses the date colour where it reads,
	 * dark type only on clearly bright corners, and a dark strip with date colour
	 * type on mid-tones and mixed corners, where neither reads cleanly.
	 *
	 * @param float[] $samples Lightness samples 0-1 of the area behind the mark.
	 * @param string  $setting auto|on-dark|on-light.
	 * @param string  $style   Style slug.
	 * @return string on-dark|on-light|strip
	 */
	public static function pick_tone( $samples, $setting, $style = '' ) {
		if ( 'on-dark' === $setting || 'on-light' === $setting ) {
			return $setting;
		}
		$samples = array_values( array_map( 'floatval', (array) $samples ) );
		if ( ! $samples ) {
			$samples = array( 0.5 );
		}
		if ( 'label' === $style ) {
			return array_sum( $samples ) / count( $samples ) < 0.15 ? 'on-dark' : 'on-light';
		}

		if ( 'datestamp' === $style ) {
			$versions = array(
				'on-dark'  => array( self::luma( 'date' ), self::luma( 'dark' ), 0.3, 0.0 ),
				'on-light' => array( self::luma( 'dark' ), self::luma( 'light' ), 0.3, 0.0 ),
			);
		} else {
			$versions = array(
				'on-dark'  => array( self::luma( 'light' ), self::luma( 'dark' ), 0.5, 0.18 ),
				'on-light' => array( self::luma( 'dark' ), self::luma( 'light' ), 0.5, 0.0 ),
			);
		}

		$raw = array();
		foreach ( $versions as $tone => $v ) {
			$scores = array();
			foreach ( $samples as $l ) {
				$scores[] = max( abs( $v[0] - $l ), $v[2] * abs( $v[1] - $l ) );
			}
			sort( $scores );
			$raw[ $tone ] = $scores[ (int) floor( 0.1 * ( count( $scores ) - 1 ) ) ];
		}

		if ( 'datestamp' === $style ) {
			// Ink type only on clearly bright corners (on mid-tones it looks
			// muddy), the date colour wherever it reads, the strip everywhere else.
			if ( $raw['on-light'] >= 0.5 && $raw['on-light'] > $raw['on-dark'] ) {
				return 'on-light';
			}
			return $raw['on-dark'] >= 0.26 ? 'on-dark' : 'strip';
		}
		return $raw['on-dark'] + $versions['on-dark'][3] >= $raw['on-light'] + $versions['on-light'][3] ? 'on-dark' : 'on-light';
	}

	/**
	 * Lightness samples (0-1) of a region of a GD image, from a 24x24 grid.
	 *
	 * @param resource|\GdImage $im Image.
	 * @param int               $x  X.
	 * @param int               $y  Y.
	 * @param int               $w  Width.
	 * @param int               $h  Height.
	 * @return float[]
	 */
	public static function samples_gd( $im, $x, $y, $w, $h ) {
		$x      = max( 0, (int) $x );
		$y      = max( 0, (int) $y );
		$w      = max( 1, min( (int) $w, imagesx( $im ) - $x ) );
		$h      = max( 1, min( (int) $h, imagesy( $im ) - $y ) );
		$sample = imagecreatetruecolor( 24, 24 );
		imagecopyresampled( $sample, $im, 0, 0, $x, $y, 24, 24, $w, $h );
		$out = array();
		for ( $j = 0; $j < 24; $j++ ) {
			for ( $i = 0; $i < 24; $i++ ) {
				$rgb   = imagecolorat( $sample, $i, $j );
				$out[] = self::pixel_luminance( ( $rgb >> 16 ) & 0xFF, ( $rgb >> 8 ) & 0xFF, $rgb & 0xFF );
			}
		}
		self::free( $sample );
		return $out;
	}

	/**
	 * Lightness of one sRGB pixel, 0-1: Rec. 709 weights on the gamma-encoded
	 * values, which is close to perceived lightness.
	 *
	 * @param int $r Red 0-255.
	 * @param int $g Green 0-255.
	 * @param int $b Blue 0-255.
	 * @return float
	 */
	public static function pixel_luminance( $r, $g, $b ) {
		return ( 0.2126 * $r + 0.7152 * $g + 0.0722 * $b ) / 255;
	}

	/**
	 * Plain mean of lightness samples (recorded with each stamp).
	 *
	 * @param float[] $samples Samples 0-1.
	 * @return float
	 */
	public static function mean( array $samples ) {
		return $samples ? array_sum( $samples ) / count( $samples ) : 0.5;
	}
}
