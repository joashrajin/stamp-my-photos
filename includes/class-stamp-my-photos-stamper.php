<?php
/**
 * Puts the stamp on a photo file, with GD or Imagick.
 *
 * Order of work, for both editors:
 * 1. Turn the pixels upright using the EXIF orientation.
 * 2. Read the brightness behind the mark and pick the light or dark version.
 * 3. Composite the stamp (drawn by Stamp_My_Photos_Renderer).
 * 4. Save with orientation 1 and the original metadata (EXIF, XMP, IPTC,
 *    colour profile), plus a marker so the file is never stamped twice.
 *
 * Any failure returns a WP_Error and leaves the source file untouched.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * File-level stamping.
 */
class Stamp_My_Photos_Stamper {

	/**
	 * Long side of the small views on which two pictures are compared, and the
	 * size of the blocks they are compared in.
	 */
	const VIEW  = 512;
	const BLOCK = 8;

	/**
	 * How far a block of an optimised photo can be from the photo it was made
	 * from (0 to 255), measured on photographs, drawings and pages of text:
	 * its brightness, at least and for each unit of contrast in the block, for
	 * a file of the same size and for one that was made smaller; and its
	 * average colour. Compression down to quality 75 stays under it, more than
	 * that not always. A face or a number plate that was blurred does not,
	 * unless it is very small or touches the mark.
	 */
	const LIGHT_SAME   = array( 3, 0.08 );
	const LIGHT_SCALED = array( 3.5, 0.1 );
	const COLOUR       = 9;

	/**
	 * Columns and rows of the fingerprint of the marked area.
	 */
	const CELLS = array( 16, 4 );

	/**
	 * Metadata read before stamping, keyed by normalised file path.
	 *
	 * @var array<string, array>
	 */
	private static $stash = array();

	/**
	 * Whether the metadata filter is hooked.
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * Mime types that can be stamped.
	 *
	 * @return string[]
	 */
	public static function mime_types() {
		return array( 'image/jpeg', 'image/webp' );
	}

	/**
	 * Picks the engine the way WordPress picks its image editor, so the
	 * `wp_image_editors` filter decides for this plugin too.
	 *
	 * @param string $mime Mime type.
	 * @return string 'imagick', 'gd' or '' when neither can do it.
	 */
	public static function engine( $mime ) {
		$engine = '';
		if ( ! function_exists( '_wp_image_editor_choose' ) ) {
			require_once ABSPATH . WPINC . '/media.php';
		}
		$class = _wp_image_editor_choose( array( 'mime_type' => $mime ) );
		if ( $class && is_a( $class, 'WP_Image_Editor_Imagick', true ) && extension_loaded( 'imagick' ) && class_exists( 'Imagick', false ) ) {
			$engine = 'imagick';
		} elseif ( $class && function_exists( 'imagecreatetruecolor' ) ) {
			$engine = 'gd';
		}

		/**
		 * Filters the engine used to stamp a photo.
		 *
		 * @param string $engine 'imagick', 'gd' or ''.
		 * @param string $mime   Mime type.
		 */
		return (string) apply_filters( 'stamp_my_photos_engine', $engine, $mime );
	}

	/**
	 * JPEG/WebP quality for the stamped file: the editor quality, raised
	 * towards the original's own quality so the full-size file stays close to
	 * what the camera wrote without growing. The cap is 90 with Imagick and 89
	 * with GD: libgd stops subsampling colour at 90 and above, which makes
	 * files larger than the camera's own without a visible gain.
	 *
	 * @param string $file   Source file.
	 * @param string $mime   Mime type.
	 * @param int    $w      Width.
	 * @param int    $h      Height.
	 * @param string $engine 'gd' or 'imagick'.
	 * @return int[] Target quality and the editor quality.
	 */
	public static function quality( $file, $mime, $w, $h, $engine = 'imagick' ) {
		$editor = 'image/webp' === $mime ? 86 : 82;
		/** This filter is documented in wp-includes/class-wp-image-editor.php */
		$editor = (int) apply_filters(
			'wp_editor_set_quality',
			$editor,
			$mime,
			array(
				'width'  => $w,
				'height' => $h,
			)
		);
		if ( 'image/jpeg' === $mime ) {
			/** This filter is documented in wp-includes/class-wp-image-editor.php */
			$editor = (int) apply_filters( 'jpeg_quality', $editor, 'image_resize' );
		}
		$editor   = max( 1, min( 100, $editor ) );
		$original = 'image/jpeg' === $mime ? Stamp_My_Photos_Jpeg::estimate_quality( $file ) : 0;
		$cap      = 'gd' === $engine ? 89 : 90;
		$target   = $original ? max( $editor, min( $original, $cap ) ) : $editor;
		return array( $target, $editor );
	}

	/**
	 * Converts a php.ini size to bytes.
	 *
	 * @param string $value Value.
	 * @return int -1 for unlimited.
	 */
	private static function bytes( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value || '-1' === $value ) {
			return -1;
		}
		return function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( $value ) : (int) $value;
	}

	/**
	 * Checks there is room in PHP memory to draw the stamp and, with GD, to
	 * hold the photo. Imagick keeps the photo outside PHP's memory.
	 *
	 * @param string $engine 'gd' or 'imagick'.
	 * @param string $src    Source file.
	 * @param string $mime   Mime type.
	 * @param int    $w      Width.
	 * @param int    $h      Height.
	 * @param bool   $turn   Whether a rotated copy is needed.
	 * @param array  $plan   Stamp from plan_stamp().
	 * @return true|WP_Error
	 */
	private static function check_memory( $engine, $src, $mime, $w, $h, $turn, array $plan ) {
		wp_raise_memory_limit( 'image' );
		$limit = self::bytes( ini_get( 'memory_limit' ) );
		// The stamp: 4 bytes per pixel for its canvas and up to as many again
		// for the PNG that Imagick reads, plus the glyph work.
		$need = $plan['w'] * $plan['h'] * 9 + 8 * MB_IN_BYTES;
		// The new file is held a few times while its metadata is put back. It
		// is about as large as the original.
		$bytes = (int) filesize( $src );
		$webp  = 'image/webp' === $mime;
		if ( 'gd' === $engine ) {
			// GD truecolor: 4 bytes per pixel plus row pointers. Turning a photo
			// and writing a WebP both take a second copy.
			$need += $w * $h * 4.2 * ( $turn || $webp ? 2 : 1 ) + max( 16 * MB_IN_BYTES, 3 * $bytes );
		} else {
			$need += ( $webp ? 4 : 2 ) * $bytes;
		}
		return self::room( $need, $limit );
	}

	/**
	 * Whether PHP has this much memory left.
	 *
	 * @param float $need  Bytes needed.
	 * @param int   $limit Bytes PHP may use, -1 for no limit.
	 * @return true|WP_Error
	 */
	private static function room( $need, $limit ) {
		$free = $limit - memory_get_usage( true );
		if ( $limit >= 0 && $need > $free ) {
			return new WP_Error(
				'stamp_my_photos_memory',
				sprintf(
					/* translators: 1: needed megabytes, 2: free megabytes. */
					__( 'Not enough memory to watermark this photo (needs about %1$d MB, %2$d MB free). The file was left as it is.', 'stamp-my-photos' ),
					(int) ceil( $need / MB_IN_BYTES ),
					(int) floor( $free / MB_IN_BYTES )
				)
			);
		}
		return true;
	}

	/**
	 * What became of a stamped photo whose file changed since. Image
	 * optimisers rewrite files without changing the picture. This is a good
	 * guess, not a proof: it picks what the owner is asked.
	 *
	 * "same" takes two things: the mark is there, where it was drawn, and the
	 * rest of the picture is that of the clean photo, down to small details.
	 *
	 * @param string $file  File.
	 * @param string $clean Clean photo it was made from.
	 * @param array  $mark  What stamp_file() said about the mark ("box" and
	 *                      "cells").
	 * @return string|WP_Error "same"; "other": another picture, or one without
	 *                         the mark; "changed": the stamped photo, but
	 *                         someone may have edited it.
	 */
	public static function compare( $file, $clean, array $mark ) {
		$box  = isset( $mark['box'], $mark['cells'] ) && is_array( $mark['box'] ) && 4 === count( $mark['box'] ) ? array_map( 'floatval', array_values( $mark['box'] ) ) : null;
		$then = self::view( $clean, $box );
		if ( is_wp_error( $then ) ) {
			return $then;
		}
		if ( ! $then ) {
			return 'changed';
		}
		$now = self::view( $file, $box, $then['w'], $then['h'] );
		if ( is_wp_error( $now ) ) {
			return $now;
		}
		if ( ! $now || abs( $now['wide'] * $then['high'] / ( $now['high'] * $then['wide'] ) - 1 ) > 0.02 ) {
			return 'other';
		}
		$marked = false;
		if ( $box ) {
			$shift  = self::cells_apart( $mark['cells'], $then['cells'] );
			$marked = self::cells_apart( $mark['cells'], $now['cells'] ) < min( 12, $shift / 2 );
			if ( ! $marked && self::cells_apart( $then['cells'], $now['cells'] ) < min( 12, $shift / 2 ) ) {
				return 'other';
			}
		}
		$apart = self::blocks_apart( $now, $then, $box );
		if ( $marked ) {
			return $apart['most'] <= 1 ? 'same' : 'changed';
		}
		return $apart['share'] > 0.3 ? 'other' : 'changed';
	}

	/**
	 * Whether two files of one photo show something else, so that someone must
	 * have retouched or replaced one of them.
	 *
	 * @param string $one File.
	 * @param string $two File.
	 * @return bool False as well when they cannot be compared.
	 */
	public static function differ( $one, $two ) {
		$then = self::view( $two, null );
		$now  = is_array( $then ) ? self::view( $one, null, $then['w'], $then['h'] ) : null;
		if ( ! is_array( $now ) ) {
			return false;
		}
		return abs( $now['wide'] * $then['high'] / ( $now['high'] * $then['wide'] ) - 1 ) > 0.02 || self::blocks_apart( $now, $then, null )['most'] > 1;
	}

	/**
	 * Whether a file is a copy of a photo: all of it, or a part of it as
	 * WordPress crops its sizes, which is as wide or as high as the photo.
	 * A watermark on one of them, or other compression, makes no difference.
	 *
	 * @param string $file  File.
	 * @param string $photo Photo.
	 * @return bool|null Null when they cannot be compared.
	 */
	public static function shows( $file, $photo ) {
		if ( ! is_file( $file ) || ! is_file( $photo ) ) {
			return null;
		}
		$same = self::matches( $file, $photo, true );
		if ( false === $same && ( Stamp_My_Photos_Jpeg::orientation( $file ) > 1 || Stamp_My_Photos_Jpeg::orientation( $photo ) > 1 ) ) {
			// Some optimisers copy the pixels and forget how the camera was held.
			$same = self::matches( $file, $photo, false );
		}
		return $same;
	}

	/**
	 * The work of shows().
	 *
	 * @param string $file    File.
	 * @param string $photo   Photo.
	 * @param bool   $upright Whether to turn them as their EXIF data says.
	 * @return bool|null
	 */
	private static function matches( $file, $photo, $upright ) {
		$side = 48;
		$part = self::view( $file, null, $side, $side, $upright );
		$size = is_array( $part ) ? wp_getimagesize( $photo ) : false;
		if ( ! $size || ! $size[0] || ! $size[1] ) {
			return null;
		}
		$turned = $upright && Stamp_My_Photos_Jpeg::orientation( $photo ) > 4;
		$shape  = $turned ? $size[1] / $size[0] : $size[0] / $size[1];
		// How much of the photo's width (below 1) or height (above 1) the part has.
		$cut = $part['wide'] / $part['high'] / $shape;
		$w   = $cut < 0.98 ? (int) round( $side / $cut ) : $side;
		$h   = $cut > 1.02 ? (int) round( $side * $cut ) : $side;
		if ( max( $w, $h ) > 10 * $side ) {
			return null;
		}
		$whole = self::view( $photo, null, $w, $h, $upright );
		if ( ! is_array( $whole ) ) {
			return null;
		}
		$one = self::soften( self::light( $part['pixels'] ), $side, $side );
		$two = self::soften( self::light( $whole['pixels'] ), $w, $h );
		$all = $side * $side;
		for ( $left = 0; $left <= $w - $side; $left++ ) {
			for ( $top = 0; $top <= $h - $side; $top++ ) {
				$apart = 0;
				$sums  = array( 0, 0, 0, 0, 0 );
				for ( $at = 0; $at < $all; $at++ ) {
					$a        = $one[ $at ];
					$b        = $two[ ( $top + intdiv( $at, $side ) ) * $w + $left + $at % $side ];
					$apart   += abs( $a - $b );
					$sums[0] += $a;
					$sums[1] += $b;
					$sums[2] += $a * $a;
					$sums[3] += $b * $b;
					$sums[4] += $a * $b;
				}
				// Measured with crops of real photos: copies are at most 7.1 apart and
				// at least 0.917 alike; of different photos, even sunsets with the same
				// colours are more than 9.7 apart.
				$apart /= $all;
				$spread = sqrt( max( 0, $sums[2] - $sums[0] ** 2 / $all ) * max( 0, $sums[3] - $sums[1] ** 2 / $all ) ) / $all;
				if ( $spread < 9 ? $apart < 3 : $apart < 8.5 && ( $sums[4] - $sums[0] * $sums[1] / $all ) / $all / $spread > 0.9 ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Averages each value with its neighbours to the right and below, so that
	 * a crop that falls between two values makes less of a difference.
	 *
	 * @param float[] $values Values, row by row.
	 * @param int     $w      Values in a row.
	 * @param int     $h      Rows.
	 * @return float[]
	 */
	private static function soften( array $values, $w, $h ) {
		$out = array();
		for ( $y = 0; $y < $h; $y++ ) {
			$row  = $y * $w;
			$next = min( $h - 1, $y + 1 ) * $w;
			for ( $x = 0; $x < $w; $x++ ) {
				$right = min( $w - 1, $x + 1 );
				$out[] = ( $values[ $row + $x ] + $values[ $row + $right ] + $values[ $next + $x ] + $values[ $next + $right ] ) / 4;
			}
		}
		return $out;
	}

	/**
	 * How far two fingerprints of the marked area are apart.
	 *
	 * @param string $a Colours in hexadecimal.
	 * @param string $b Colours in hexadecimal.
	 * @return float Average difference, 0 to 255.
	 */
	private static function cells_apart( $a, $b ) {
		$a = preg_match( '/^(?:[0-9a-f]{2})+$/', (string) $a ) ? array_values( unpack( 'C*', hex2bin( $a ) ) ) : array();
		$b = preg_match( '/^(?:[0-9a-f]{2})+$/', (string) $b ) ? array_values( unpack( 'C*', hex2bin( $b ) ) ) : array();
		if ( ! $a || count( $a ) !== count( $b ) ) {
			return 255;
		}
		$sum = 0;
		foreach ( $a as $i => $value ) {
			$sum += abs( $value - $b[ $i ] );
		}
		return $sum / count( $a );
	}

	/**
	 * Compares two views block by block, leaving out the marked area.
	 *
	 * @param array      $now  View.
	 * @param array      $then View of the same size.
	 * @param array|null $box  Marked area (left, top, width, height) as parts
	 *                         of the photo's sides.
	 * @return array{most:float, share:float} How far the worst block is apart
	 *         (1 is the most that optimising does), and the part of the blocks
	 *         that show something else.
	 */
	private static function blocks_apart( array $now, array $then, $box ) {
		$w      = $then['w'];
		$h      = $then['h'];
		$size   = self::BLOCK;
		$skip   = $box ? array( $box[0] * $w - $size, $box[1] * $h - $size, ( $box[0] + $box[2] ) * $w + $size, ( $box[1] + $box[3] ) * $h + $size ) : array( 0, 0, 0, 0 );
		$scaled = $now['wide'] !== $then['wide'] || $now['high'] !== $then['high'];
		$limit  = $scaled ? self::LIGHT_SCALED : self::LIGHT_SAME;
		$one    = self::light( $now['pixels'] );
		$two    = self::light( $then['pixels'] );
		if ( $scaled ) {
			list( $one_low, $one_high ) = self::spread( $one, $w, $h );
			list( $two_low, $two_high ) = self::spread( $two, $w, $h );
		}
		$most = 0;
		$far  = 0;
		$all  = 0;
		for ( $block = 0, $columns = (int) ceil( $w / $size ), $blocks = $columns * (int) ceil( $h / $size ); $block < $blocks; $block++ ) {
			$left = $size * ( $block % $columns );
			$top  = $size * intdiv( $block, $columns );
			if ( $left < $skip[2] && $left + $size > $skip[0] && $top < $skip[3] && $top + $size > $skip[1] ) {
				continue;
			}
			$count  = 0;
			$apart  = 0;
			$light  = 0;
			$square = 0;
			$blue   = 0;
			$red    = 0;
			$bottom = min( $h, $top + $size );
			$right  = min( $w, $left + $size );
			for ( $y = $top; $y < $bottom; $y++ ) {
				for ( $at = $y * $w + $left, $end = $y * $w + $right; $at < $end; $at++ ) {
					$a = $one[ $at ];
					$b = $two[ $at ];
					// Making a photo smaller moves its edges by part of a pixel:
					// there, only what is outside the range around it counts.
					$gap     = $scaled ? max( 0, $a - $two_high[ $at ], $two_low[ $at ] - $a, $b - $one_high[ $at ], $one_low[ $at ] - $b ) : $a - $b;
					$apart  += $gap * $gap;
					$light  += $b;
					$square += $b * $b;
					$blue   += ( $now['pixels'][ $at ] & 255 ) - ( $then['pixels'][ $at ] & 255 ) - $a + $b;
					$red    += ( $now['pixels'][ $at ] >> 16 ) - ( $then['pixels'][ $at ] >> 16 ) - $a + $b;
					++$count;
				}
			}
			$contrast = sqrt( max( 0, $square / $count - ( $light / $count ) ** 2 ) );
			$apart    = sqrt( $apart / $count );
			$colour   = hypot( 0.56 * $blue, 0.71 * $red ) / $count;
			$most     = max( $most, $apart / ( $limit[0] + $limit[1] * $contrast ), $colour / self::COLOUR );
			$far     += $apart > 25 || $colour > 25 ? 1 : 0;
			++$all;
		}
		return array(
			'most'  => $most,
			'share' => $all ? $far / $all : 0,
		);
	}

	/**
	 * Brightness of pixels.
	 *
	 * @param int[] $pixels Colours.
	 * @return float[]
	 */
	private static function light( array $pixels ) {
		foreach ( $pixels as $i => $pixel ) {
			$pixels[ $i ] = 0.299 * ( $pixel >> 16 ) + 0.587 * ( ( $pixel >> 8 ) & 255 ) + 0.114 * ( $pixel & 255 );
		}
		return $pixels;
	}

	/**
	 * The lowest and the highest value around each point.
	 *
	 * @param float[] $values Values, row by row.
	 * @param int     $w      Width.
	 * @param int     $h      Height.
	 * @return array{0:float[], 1:float[]}
	 */
	private static function spread( array $values, $w, $h ) {
		$low  = array();
		$high = array();
		for ( $y = 0; $y < $h; $y++ ) {
			for ( $x = 0; $x < $w; $x++ ) {
				$at     = $y * $w + $x;
				$near   = array( $values[ $at ], $values[ $x ? $at - 1 : $at ], $values[ $x < $w - 1 ? $at + 1 : $at ] );
				$low[]  = min( $near );
				$high[] = max( $near );
			}
		}
		$lowest  = array();
		$highest = array();
		foreach ( $low as $at => $value ) {
			$up        = $at >= $w ? $at - $w : $at;
			$down      = $at < $w * ( $h - 1 ) ? $at + $w : $at;
			$lowest[]  = min( $value, $low[ $up ], $low[ $down ] );
			$highest[] = max( $high[ $at ], $high[ $up ], $high[ $down ] );
		}
		return array( $lowest, $highest );
	}

	/**
	 * A small upright view of a photo, and the fingerprint of the area where
	 * the mark is.
	 *
	 * @param string     $file    File.
	 * @param array|null $box     Marked area as parts of the photo's sides.
	 * @param int        $w       Width of the view, 0 for the photo's own shape.
	 * @param int        $h       Height of the view.
	 * @param bool       $upright Whether to turn it as its EXIF data says.
	 * @return array{wide:int, high:int, w:int, h:int, pixels:int[], cells:string}|null|WP_Error
	 *         Null when it is not a photo that can be stamped.
	 */
	private static function view( $file, $box, $w = 0, $h = 0, $upright = true ) {
		$mime = wp_get_image_mime( $file );
		$size = in_array( $mime, self::mime_types(), true ) ? wp_getimagesize( $file ) : false;
		if ( ! $size || ! $size[0] || ! $size[1] ) {
			return null;
		}
		$turn = $upright ? Stamp_My_Photos_Jpeg::orientation( $file ) : 1;
		$wide = $turn > 4 ? $size[1] : $size[0];
		$high = $turn > 4 ? $size[0] : $size[1];
		if ( ! $w ) {
			$scale = min( 1, self::VIEW / max( $wide, $high ) );
			$w     = max( 1, (int) round( $wide * $scale ) );
			$h     = max( 1, (int) round( $high * $scale ) );
		}
		$out = array(
			'wide'   => $wide,
			'high'   => $high,
			'w'      => $w,
			'h'      => $h,
			'pixels' => array(),
			'cells'  => '',
		);
		if ( 'imagick' === self::engine( $mime ) ) {
			try {
				$image = new Imagick();
				// A JPEG can be read at half its size or less, which is much faster.
				$image->setOption( 'jpeg:size', ( 4 * self::VIEW ) . 'x' . ( 4 * self::VIEW ) );
				$image->readImage( $file );
				self::imagick_upright( $image, $turn );
				$image->transformImageColorspace( Imagick::COLORSPACE_SRGB );
				if ( $box ) {
					$iw           = $image->getImageWidth();
					$ih           = $image->getImageHeight();
					$out['cells'] = self::cells_imagick( $image, (int) round( $box[0] * $iw ), (int) round( $box[1] * $ih ), (int) round( $box[2] * $iw ), (int) round( $box[3] * $ih ) );
				}
				$image->resizeImage( $w, $h, Imagick::FILTER_BOX, 1 );
				$values = $image->exportImagePixels( 0, 0, $w, $h, 'RGB', Imagick::PIXEL_CHAR );
				$image->clear();
				for ( $i = 0, $n = 3 * $w * $h; $i < $n; $i += 3 ) {
					$out['pixels'][] = ( $values[ $i ] << 16 ) | ( $values[ $i + 1 ] << 8 ) | $values[ $i + 2 ];
				}
			} catch ( Throwable $e ) {
				return null;
			}
			return $out;
		}
		wp_raise_memory_limit( 'image' );
		$room = self::room( $size[0] * $size[1] * 4.2 * ( $turn > 1 ? 2 : 1 ) + 32 * MB_IN_BYTES, self::bytes( ini_get( 'memory_limit' ) ) );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$image = 'image/webp' === $mime ? @imagecreatefromwebp( $file ) : @imagecreatefromjpeg( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged file is no photo.
		if ( ! $image ) {
			return null;
		}
		$image = self::gd_orient( $image, $turn );
		if ( $box ) {
			$out['cells'] = self::cells_gd( $image, (int) round( $box[0] * $wide ), (int) round( $box[1] * $high ), (int) round( $box[2] * $wide ), (int) round( $box[3] * $high ) );
		}
		$small = imagecreatetruecolor( $w, $h );
		imagecopyresampled( $small, $image, 0, 0, 0, 0, $w, $h, $wide, $high );
		Stamp_My_Photos_Renderer::free( $image );
		for ( $y = 0; $y < $h; $y++ ) {
			for ( $x = 0; $x < $w; $x++ ) {
				$out['pixels'][] = imagecolorat( $small, $x, $y ) & 0xFFFFFF;
			}
		}
		Stamp_My_Photos_Renderer::free( $small );
		return $out;
	}

	/**
	 * Fingerprint of an area of a GD image: its average colours on a small
	 * grid.
	 *
	 * @param resource|\GdImage $im Image.
	 * @param int               $x  Left.
	 * @param int               $y  Top.
	 * @param int               $w  Width.
	 * @param int               $h  Height.
	 * @return string Colours in hexadecimal.
	 */
	private static function cells_gd( $im, $x, $y, $w, $h ) {
		$small = imagecreatetruecolor( self::CELLS[0], self::CELLS[1] );
		imagecopyresampled( $small, $im, 0, 0, $x, $y, self::CELLS[0], self::CELLS[1], max( 1, $w ), max( 1, $h ) );
		$cells = '';
		for ( $i = 0, $n = self::CELLS[0] * self::CELLS[1]; $i < $n; $i++ ) {
			$cells .= sprintf( '%06x', imagecolorat( $small, $i % self::CELLS[0], intdiv( $i, self::CELLS[0] ) ) & 0xFFFFFF );
		}
		Stamp_My_Photos_Renderer::free( $small );
		return $cells;
	}

	/**
	 * The same for an Imagick image.
	 *
	 * @param Imagick $image Image.
	 * @param int     $x     Left.
	 * @param int     $y     Top.
	 * @param int     $w     Width.
	 * @param int     $h     Height.
	 * @return string Colours in hexadecimal.
	 */
	private static function cells_imagick( $image, $x, $y, $w, $h ) {
		$area = $image->getImageRegion( max( 1, $w ), max( 1, $h ), $x, $y );
		$area->transformImageColorspace( Imagick::COLORSPACE_SRGB );
		$area->setImagePage( 0, 0, 0, 0 );
		$area->resizeImage( self::CELLS[0], self::CELLS[1], Imagick::FILTER_BOX, 1 );
		$cells = '';
		foreach ( $area->exportImagePixels( 0, 0, self::CELLS[0], self::CELLS[1], 'RGB', Imagick::PIXEL_CHAR ) as $value ) {
			$cells .= sprintf( '%02x', $value );
		}
		$area->clear();
		return $cells;
	}

	/**
	 * Turns an Imagick image upright for an EXIF orientation.
	 *
	 * @param Imagick $image       Image.
	 * @param int     $orientation 1-8.
	 */
	private static function imagick_upright( $image, $orientation ) {
		switch ( $orientation ) {
			case 2:
				$image->flopImage();
				break;
			case 3:
				$image->rotateImage( new ImagickPixel( 'none' ), 180 );
				break;
			case 4:
				$image->flipImage();
				break;
			case 5:
				$image->transposeImage();
				break;
			case 6:
				$image->rotateImage( new ImagickPixel( 'none' ), 90 );
				break;
			case 7:
				$image->transverseImage();
				break;
			case 8:
				$image->rotateImage( new ImagickPixel( 'none' ), 270 );
				break;
		}
		$image->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
		$image->setImagePage( 0, 0, 0, 0 );
	}

	/**
	 * What the note about a stamped photo keeps of a stamp_file() result, so
	 * that the file can be told from another one later.
	 *
	 * @param array $result Result of stamp_file().
	 * @return array{id:string, box:float[], cells:string}
	 */
	public static function identity( array $result ) {
		return array_intersect_key(
			$result,
			array(
				'id'    => 1,
				'box'   => 1,
				'cells' => 1,
			)
		);
	}

	/**
	 * Takes the colours and the logo from the settings.
	 *
	 * @param array $settings Settings.
	 * @return true|WP_Error An error when the mark is only a logo and the logo
	 *                       cannot be read: the text is never printed instead.
	 */
	private static function prepare( array $settings ) {
		Stamp_My_Photos_Renderer::prepare( $settings );
		if ( 'logo' === $settings['style'] && ! Stamp_My_Photos_Renderer::has_logo() ) {
			return new WP_Error( 'stamp_my_photos_logo', __( 'Your logo is missing or cannot be read, so the photo was not watermarked. Choose your logo again under Settings > Stamp My Photos.', 'stamp-my-photos' ) );
		}
		return true;
	}

	/**
	 * Stamps a file.
	 *
	 * @param string $src  Source file.
	 * @param string $dest Destination (may equal $src; written atomically).
	 * @param array  $opts {
	 *     Options.
	 *
	 *     @type array    $settings Settings (defaults to saved ones).
	 *     @type int|null $date     Photo date for the label/date stamp.
	 *     @type bool     $marked   Whether to stamp a file that has a marker.
	 * }
	 * @return array|WP_Error Info about the stamp.
	 */
	public static function stamp_file( $src, $dest, array $opts = array() ) {
		$settings = isset( $opts['settings'] ) ? $opts['settings'] : Stamp_My_Photos_Settings::get();
		$date     = isset( $opts['date'] ) ? $opts['date'] : null;

		if ( ! Stamp_My_Photos_Renderer::available() ) {
			return new WP_Error( 'stamp_my_photos_no_renderer', __( 'The watermark cannot be drawn: the GD extension is missing or the bundled fonts could not be read.', 'stamp-my-photos' ) );
		}
		if ( ! is_readable( $src ) ) {
			return new WP_Error( 'stamp_my_photos_missing', __( 'The image file is missing.', 'stamp-my-photos' ) );
		}
		$mime = wp_get_image_mime( $src );
		if ( ! in_array( $mime, self::mime_types(), true ) ) {
			return new WP_Error( 'stamp_my_photos_type', __( 'Only JPEG and WebP photos are watermarked.', 'stamp-my-photos' ) );
		}
		if ( 'image/webp' === $mime && Stamp_My_Photos_Jpeg::is_animated_webp( $src ) ) {
			return new WP_Error( 'stamp_my_photos_type', __( 'Animated images are not watermarked.', 'stamp-my-photos' ) );
		}
		if ( empty( $opts['marked'] ) && Stamp_My_Photos_Jpeg::has_marker( $src ) ) {
			return new WP_Error( 'stamp_my_photos_already', __( 'This file already carries the watermark.', 'stamp-my-photos' ) );
		}
		$size = wp_getimagesize( $src );
		if ( ! $size ) {
			return new WP_Error( 'stamp_my_photos_size', __( 'Could not read the image size.', 'stamp-my-photos' ) );
		}
		$w = (int) $size[0];
		$h = (int) $size[1];

		/**
		 * Filters the largest photo (in pixels) the plugin will try to stamp.
		 *
		 * @param int $max Default 120 million pixels.
		 */
		$max_pixels = (int) apply_filters( 'stamp_my_photos_max_pixels', 120000000 );
		if ( $w * $h > $max_pixels ) {
			return new WP_Error( 'stamp_my_photos_too_big', __( 'The photo is too large to watermark safely.', 'stamp-my-photos' ) );
		}

		$engine = self::engine( $mime );
		if ( '' === $engine ) {
			return new WP_Error( 'stamp_my_photos_no_editor', __( 'No image editor is available for this file type.', 'stamp-my-photos' ) );
		}

		list( $quality, $editor_quality ) = self::quality( $src, $mime, $w, $h, $engine );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		// Read the logo before the photo, so the memory check counts it.
		$ready = self::prepare( $settings );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		try {
			$stamp = bin2hex( random_bytes( 6 ) );
			// The size of the stamp follows from the upright photo.
			$orientation = Stamp_My_Photos_Jpeg::orientation( $src );
			$plan        = $orientation > 4 ? self::plan_stamp( $h, $w, $settings, $date ) : self::plan_stamp( $w, $h, $settings, $date );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			$memory = self::check_memory( $engine, $src, $mime, $w, $h, $orientation > 1, $plan );
			if ( is_wp_error( $memory ) ) {
				return $memory;
			}
			if ( 'imagick' === $engine ) {
				$result = self::stamp_imagick( $src, $dest, $mime, $settings, $date, $quality, $editor_quality, $stamp );
			} else {
				$result = self::stamp_gd( $src, $dest, $mime, $settings, $date, $quality, $editor_quality, $orientation, $stamp );
			}
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'stamp_my_photos_exception', Stamp_My_Photos_Clean::hide( $e->getMessage() ) );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result['id']      = $stamp;
		$result['engine']  = $engine;
		$result['style']   = $settings['style'];
		$result['logo']    = Stamp_My_Photos_Renderer::has_logo();
		$result['mime']    = $mime;
		$result['bytes']   = array( (int) filesize( $src ), (int) filesize( $dest ) );
		$result['quality'] = $quality;
		return $result;
	}

	/**
	 * Works out the stamp for a photo size without drawing it. A long text or
	 * a wide logo can be wider than the photo: the mark then gets smaller, down
	 * to the smallest readable size.
	 *
	 * @param int      $w        Photo width.
	 * @param int      $h        Photo height.
	 * @param array    $settings Settings.
	 * @param int|null $date     Date.
	 * @param string   $tone     Version of the mark.
	 * @param int      $unit     Largest unit to use, 0 for the one from the settings.
	 * @return array{args:array, w:int, h:int, margin:int}|WP_Error Arguments for
	 *         the renderer, the size of the stamp and its margin.
	 */
	private static function plan_stamp( $w, $h, array $settings, $date, $tone = 'on-dark', $unit = 0 ) {
		$geometry = Stamp_My_Photos_Renderer::geometry( $w, $h, $settings );
		$margin   = $geometry['margin'];
		$room     = max( 1, $w - 2 * $margin );
		$args     = array(
			'style'     => $settings['style'],
			'unit'      => $unit ? $unit : $geometry['unit'],
			'tone'      => $tone,
			'text'      => $settings['text'],
			'date'      => $date,
			'show_year' => ! empty( $settings['show_year'] ),
			'logo'      => true, // The one from prepare(), if any.
			'opacity'   => (int) $settings['opacity'],
		);
		$size     = Stamp_My_Photos_Renderer::measure( $args );
		while ( $size && $size[0] > $room && $args['unit'] > 12 ) {
			$args['unit'] = (int) max( 12, floor( $args['unit'] * $room / $size[0] ) );
			$size         = Stamp_My_Photos_Renderer::measure( $args );
		}
		if ( ! $size ) {
			return new WP_Error( 'stamp_my_photos_render', __( 'The watermark could not be drawn.', 'stamp-my-photos' ) );
		}
		if ( $size[0] > $room || $size[1] + 2 * $margin > $h ) {
			return new WP_Error( 'stamp_my_photos_fit', __( 'The photo is too small for the watermark.', 'stamp-my-photos' ) );
		}
		return array(
			'args'   => $args,
			'w'      => $size[0],
			'h'      => $size[1],
			'margin' => $margin,
		);
	}

	/**
	 * Builds the stamp for a photo size and picks its tone.
	 *
	 * @param int      $w        Photo width.
	 * @param int      $h        Photo height.
	 * @param array    $settings Settings.
	 * @param int|null $date     Date.
	 * @param callable $samples  Callback ( x, y, w, h ) => float[] lightness samples 0-1.
	 * @return array{image:mixed, x:int, y:int, w:int, h:int, margin:int, tone:string, unit:int, luma:float}|WP_Error
	 */
	private static function build_stamp( $w, $h, array $settings, $date, callable $samples ) {
		$plan = self::plan_stamp( $w, $h, $settings, $date );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		list( $x, $y ) = Stamp_My_Photos_Renderer::position( $w, $h, $plan['w'], $plan['h'], $plan['margin'], $settings['corner'] );
		$light         = (array) call_user_func( $samples, $x, $y, $plan['w'], $plan['h'] );
		$tone          = Stamp_My_Photos_Renderer::pick_tone( $light, $settings['tone'], $settings['style'] );
		if ( 'on-dark' !== $tone ) {
			// Another version can have another size (the date stamp's strip).
			$plan = self::plan_stamp( $w, $h, $settings, $date, $tone, $plan['args']['unit'] );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			list( $x, $y ) = Stamp_My_Photos_Renderer::position( $w, $h, $plan['w'], $plan['h'], $plan['margin'], $settings['corner'] );
		}
		$image = Stamp_My_Photos_Renderer::stamp( $plan['args'] );
		if ( ! $image ) {
			return new WP_Error( 'stamp_my_photos_render', __( 'The watermark could not be drawn.', 'stamp-my-photos' ) );
		}
		return array(
			'image'  => $image,
			'x'      => $x,
			'y'      => $y,
			'w'      => $plan['w'],
			'h'      => $plan['h'],
			'margin' => $plan['margin'],
			'tone'   => $tone,
			'unit'   => $plan['args']['unit'],
			'luma'   => round( Stamp_My_Photos_Renderer::mean( $light ), 3 ),
		);
	}

	/**
	 * Turns a GD image upright for an EXIF orientation.
	 *
	 * @param resource|\GdImage $im          Image.
	 * @param int               $orientation 1-8.
	 * @return resource|\GdImage
	 */
	private static function gd_orient( $im, $orientation ) {
		$rotate = array(
			3 => 180,
			5 => 270,
			6 => 270,
			7 => 270,
			8 => 90,
		);
		if ( isset( $rotate[ $orientation ] ) ) {
			// imagerotate() turns counter-clockwise: 270 is a quarter turn clockwise.
			$turned = imagerotate( $im, $rotate[ $orientation ], 0 );
			if ( $turned ) {
				Stamp_My_Photos_Renderer::free( $im );
				$im = $turned;
			}
		}
		if ( 2 === $orientation || 5 === $orientation ) {
			imageflip( $im, IMG_FLIP_HORIZONTAL );
		} elseif ( 4 === $orientation || 7 === $orientation ) {
			imageflip( $im, IMG_FLIP_VERTICAL );
		}
		return $im;
	}

	/**
	 * GD path.
	 *
	 * @param string   $src            Source.
	 * @param string   $dest           Destination.
	 * @param string   $mime           Mime.
	 * @param array    $settings       Settings.
	 * @param int|null $date           Date.
	 * @param int      $quality        Quality.
	 * @param int      $editor_quality Editor quality (fallback against bloat).
	 * @param int      $orientation    EXIF orientation.
	 * @param string   $stamp_id       ID of the stamp.
	 * @return array|WP_Error
	 */
	private static function stamp_gd( $src, $dest, $mime, $settings, $date, $quality, $editor_quality, $orientation, $stamp_id ) {
		$im = 'image/webp' === $mime ? @imagecreatefromwebp( $src ) : @imagecreatefromjpeg( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $im ) {
			return new WP_Error( 'stamp_my_photos_load', __( 'GD could not open the image.', 'stamp-my-photos' ) );
		}
		if ( ! imageistruecolor( $im ) ) {
			imagepalettetotruecolor( $im );
		}
		$im = self::gd_orient( $im, $orientation );
		$w  = imagesx( $im );
		$h  = imagesy( $im );

		$stamp = self::build_stamp(
			$w,
			$h,
			$settings,
			$date,
			static function ( $x, $y, $sw, $sh ) use ( $im ) {
				return Stamp_My_Photos_Renderer::samples_gd( $im, $x, $y, $sw, $sh );
			}
		);
		if ( is_wp_error( $stamp ) ) {
			Stamp_My_Photos_Renderer::free( $im );
			return $stamp;
		}
		imagealphablending( $im, true );
		imagecopy( $im, $stamp['image'], $stamp['x'], $stamp['y'], 0, 0, imagesx( $stamp['image'] ), imagesy( $stamp['image'] ) );
		Stamp_My_Photos_Renderer::free( $stamp['image'] );
		$cells = self::cells_gd( $im, $stamp['x'], $stamp['y'], $stamp['w'], $stamp['h'] );

		// GD writes a JPEG as RGB: a grey or CMYK colour profile would no
		// longer match it. A WebP is rebuilt with its chunks and the marker.
		if ( 'image/webp' === $mime ) {
			$webp_meta = Stamp_My_Photos_Jpeg::webp_stamp_metadata( $src, $settings['style'], $stamp_id );
		} else {
			$keep_icc   = ! in_array( Stamp_My_Photos_Jpeg::components( $src ), array( 1, 4 ), true );
			$segments   = Stamp_My_Photos_Jpeg::metadata_segments( $src, $keep_icc );
			$segments[] = Stamp_My_Photos_Jpeg::marker_segment( $settings['style'], $stamp_id );
		}
		$limit = (int) ( filesize( $src ) * 1.1 );
		$bytes = '';
		foreach ( array_unique( array( $quality, $editor_quality ) ) as $q ) {
			ob_start();
			if ( 'image/webp' === $mime ) {
				imagewebp( $im, null, $q );
			} else {
				imageinterlace( $im, false );
				imagejpeg( $im, null, $q );
			}
			$bytes = (string) ob_get_clean();
			if ( 'image/webp' === $mime ) {
				$bytes = Stamp_My_Photos_Jpeg::webp_container( $bytes, $webp_meta, $w, $h );
			} else {
				$bytes = Stamp_My_Photos_Jpeg::splice( $bytes, $segments );
			}
			if ( strlen( $bytes ) <= $limit ) {
				break;
			}
		}
		Stamp_My_Photos_Renderer::free( $im );

		if ( '' === $bytes ) {
			return new WP_Error( 'stamp_my_photos_encode', __( 'GD could not encode the image.', 'stamp-my-photos' ) );
		}
		$written = self::write( $dest, $bytes );
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		return array(
			'width'  => $w,
			'height' => $h,
			'tone'   => $stamp['tone'],
			'unit'   => $stamp['unit'],
			'luma'   => $stamp['luma'],
			'turned' => $orientation > 1,
			'box'    => array( round( $stamp['x'] / $w, 5 ), round( $stamp['y'] / $h, 5 ), round( $stamp['w'] / $w, 5 ), round( $stamp['h'] / $h, 5 ) ),
			'cells'  => $cells,
		);
	}

	/**
	 * Imagick path. Keeps all profiles (EXIF, XMP, IPTC, ICC).
	 *
	 * @param string   $src            Source.
	 * @param string   $dest           Destination.
	 * @param string   $mime           Mime.
	 * @param array    $settings       Settings.
	 * @param int|null $date           Date.
	 * @param int      $quality        Quality.
	 * @param int      $editor_quality Editor quality.
	 * @param string   $stamp_id       ID of the stamp.
	 * @return array|WP_Error
	 */
	private static function stamp_imagick( $src, $dest, $mime, $settings, $date, $quality, $editor_quality, $stamp_id ) {
		$image = new Imagick();
		$image->readImage( $src );
		if ( $image->getNumberImages() > 1 ) {
			// Only the first frame would get the mark.
			$image->clear();
			return new WP_Error( 'stamp_my_photos_type', __( 'Animated images are not watermarked.', 'stamp-my-photos' ) );
		}
		$image->setIteratorIndex( 0 );

		// ImageMagick 6 does not read the orientation of a WebP.
		$orientation = (int) $image->getImageOrientation();
		if ( $orientation < 1 && 'image/webp' === $mime ) {
			$orientation = Stamp_My_Photos_Jpeg::orientation( $src );
		}
		self::imagick_upright( $image, $orientation );

		// The stamp is sRGB. A CMYK or grey photo is turned into sRGB colour
		// first, as GD does: otherwise a CMYK mark comes out inverted and a
		// grey one loses its colours. Its CMYK or grey colour profile no
		// longer applies and is dropped.
		$colorspace = $image->getImageColorspace();
		if ( ! in_array( $colorspace, array( Imagick::COLORSPACE_UNDEFINED, Imagick::COLORSPACE_SRGB, Imagick::COLORSPACE_RGB ), true ) ) {
			$icc = $image->getImageProfiles( 'icc', false );
			if ( $icc ) {
				$image->profileImage( 'icc', null );
			}
			$image->transformImageColorspace( Imagick::COLORSPACE_SRGB );
			// Without this the JPEG coder still writes one grey channel.
			$image->setImageType( Imagick::IMGTYPE_TRUECOLOR );
		}

		$w = $image->getImageWidth();
		$h = $image->getImageHeight();

		$stamp = self::build_stamp(
			$w,
			$h,
			$settings,
			$date,
			static function ( $x, $y, $sw, $sh ) use ( $image ) {
				$region = $image->getImageRegion( max( 1, $sw ), max( 1, $sh ), $x, $y );
				$region->transformImageColorspace( Imagick::COLORSPACE_SRGB );
				$region->resizeImage( 24, 24, Imagick::FILTER_TRIANGLE, 1 );
				$pixels = $region->exportImagePixels( 0, 0, 24, 24, 'RGB', Imagick::PIXEL_CHAR );
				$region->clear();
				$list = array();
				$n    = count( $pixels );
				for ( $i = 0; $i + 2 < $n; $i += 3 ) {
					$list[] = Stamp_My_Photos_Renderer::pixel_luminance( $pixels[ $i ], $pixels[ $i + 1 ], $pixels[ $i + 2 ] );
				}
				return $list;
			}
		);
		if ( is_wp_error( $stamp ) ) {
			$image->clear();
			return $stamp;
		}

		ob_start();
		imagepng( $stamp['image'] );
		$png = (string) ob_get_clean();
		Stamp_My_Photos_Renderer::free( $stamp['image'] );

		$overlay = new Imagick();
		$overlay->readImageBlob( $png );
		$image->compositeImage( $overlay, Imagick::COMPOSITE_OVER, $stamp['x'], $stamp['y'] );
		$overlay->clear();
		$cells = self::cells_imagick( $image, $stamp['x'], $stamp['y'], $stamp['w'], $stamp['h'] );

		// Orientation 1 and no thumbnail inside the EXIF block itself.
		$profiles = $image->getImageProfiles( 'exif', true );
		if ( ! empty( $profiles['exif'] ) ) {
			$exif = $profiles['exif'];
			if ( 0 === strpos( $exif, "Exif\0\0" ) ) {
				$exif = "Exif\0\0" . Stamp_My_Photos_Jpeg::patch_tiff( substr( $exif, 6 ) );
			} else {
				$exif = Stamp_My_Photos_Jpeg::patch_tiff( $exif );
			}
			$image->setImageProfile( 'exif', $exif );
		}
		if ( 'image/webp' === $mime ) {
			// ImageMagick writes no comment into a WebP, does not read its XMP
			// chunk, and writes metadata only when built with libwebpmux. The
			// container is rebuilt as on the GD path, with the marker in XMP.
			$webp_meta = Stamp_My_Photos_Jpeg::webp_stamp_metadata( $src, $settings['style'], $stamp_id );
		} else {
			$xmp = $image->getImageProfiles( 'xmp', true );
			if ( ! empty( $xmp['xmp'] ) ) {
				$image->setImageProfile( 'xmp', Stamp_My_Photos_Jpeg::patch_xmp( $xmp['xmp'] ) );
			}
			$image->commentImage( Stamp_My_Photos_Jpeg::marker_text( $settings['style'], $stamp_id ) );
		}

		$limit = (int) ( filesize( $src ) * 1.1 );
		$bytes = '';
		foreach ( array_unique( array( $quality, $editor_quality ) ) as $q ) {
			$image->setImageCompressionQuality( $q );
			$image->setCompressionQuality( $q );
			if ( 'image/jpeg' === $mime ) {
				$image->setInterlaceScheme( Imagick::INTERLACE_NO );
			}
			$bytes = $image->getImagesBlob();
			if ( 'image/webp' === $mime ) {
				$bytes = Stamp_My_Photos_Jpeg::webp_container( $bytes, $webp_meta, $w, $h );
			}
			if ( strlen( $bytes ) <= $limit ) {
				break;
			}
		}
		$image->clear();

		$written = self::write( $dest, $bytes );
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		return array(
			'width'  => $w,
			'height' => $h,
			'tone'   => $stamp['tone'],
			'unit'   => $stamp['unit'],
			'luma'   => $stamp['luma'],
			'turned' => $orientation > 1,
			'box'    => array( round( $stamp['x'] / $w, 5 ), round( $stamp['y'] / $h, 5 ), round( $stamp['w'] / $w, 5 ), round( $stamp['h'] / $h, 5 ) ),
			'cells'  => $cells,
		);
	}

	/**
	 * Writes bytes to a file through a temporary file and a rename, so a
	 * failure never leaves a half-written photo.
	 *
	 * @param string $dest  Destination.
	 * @param string $bytes Bytes.
	 * @return true|WP_Error
	 */
	private static function write( $dest, $bytes ) {
		if ( '' === $bytes ) {
			return new WP_Error( 'stamp_my_photos_encode', __( 'The image could not be encoded.', 'stamp-my-photos' ) );
		}
		$tmp = $dest . '.stamp-my-photos-tmp';
		if ( strlen( $bytes ) !== @file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			// A full disk takes part of the file.
			wp_delete_file( $tmp );
			return new WP_Error( 'stamp_my_photos_write', __( 'The stamped image could not be written.', 'stamp-my-photos' ) );
		}
		if ( ! @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $tmp );
			return new WP_Error( 'stamp_my_photos_write', __( 'The stamped image could not be written.', 'stamp-my-photos' ) );
		}
		$stat  = stat( dirname( $dest ) );
		$perms = $stat ? $stat['mode'] & 0000666 : 0644;
		chmod( $dest, $perms ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		return true;
	}

	/**
	 * Keeps metadata read before stamping, so WordPress sees the same camera
	 * data afterwards even if an editor dropped some of it.
	 *
	 * @param string $file File the metadata belongs to (after stamping).
	 * @param array  $meta Result of wp_read_image_metadata().
	 */
	public static function stash_meta( $file, $meta ) {
		if ( ! is_array( $meta ) ) {
			return;
		}
		self::$stash[ wp_normalize_path( $file ) ] = $meta;
		if ( ! self::$hooked ) {
			add_filter( 'wp_read_image_metadata', array( __CLASS__, 'filter_image_meta' ), 10, 2 );
			self::$hooked = true;
		}
	}

	/**
	 * Fills empty metadata fields from the stash, and reports orientation 1.
	 *
	 * @param array  $meta Metadata WordPress read.
	 * @param string $file File.
	 * @return array
	 */
	public static function filter_image_meta( $meta, $file ) {
		$key = wp_normalize_path( (string) $file );
		if ( ! isset( self::$stash[ $key ] ) || ! is_array( $meta ) ) {
			return $meta;
		}
		foreach ( self::$stash[ $key ] as $field => $value ) {
			if ( ( ! isset( $meta[ $field ] ) || '' === $meta[ $field ] || 0 === $meta[ $field ] || '0' === $meta[ $field ] || array() === $meta[ $field ] ) && ! empty( $value ) ) {
				$meta[ $field ] = $value;
			}
		}
		$meta['orientation'] = '1';
		return $meta;
	}

	/**
	 * The date printed on the stamp: the day the photo was taken according to
	 * the camera data in the file, else the camera date WordPress keeps (for a
	 * scan that can be the day it was scanned), else a date in the file name
	 * ("20251231_175047", "IMG-20251231-WA0001", "2025-12-31 beach"), else
	 * none. The upload date is never used: it would print a wrong "taken on"
	 * date.
	 *
	 * @param array  $image_meta Image meta from WordPress.
	 * @param string $file       File path or name. A name alone gives only the
	 *                           file name date.
	 * @return int|null Wall-clock timestamp (formatted as UTC), or null.
	 */
	public static function photo_date( $image_meta, $file = '' ) {
		$file = (string) $file;
		$time = self::exif_date( $file );
		if ( $time ) {
			return $time;
		}
		if ( is_array( $image_meta ) && ! empty( $image_meta['created_timestamp'] ) && (int) $image_meta['created_timestamp'] > 0 ) {
			return (int) $image_meta['created_timestamp'];
		}
		$name = wp_basename( $file );
		if ( preg_match( '/(?<![0-9])((?:19|20)[0-9]{2})(0[1-9]|1[0-2])(0[1-9]|[12][0-9]|3[01])[_-]([01][0-9]|2[0-3])([0-5][0-9])([0-5][0-9])/', $name, $m ) ) {
			$time = self::past_date( $m );
			if ( $time ) {
				return $time;
			}
		}
		// A date on its own: eight digits, or the same separator twice. Not
		// right after other digits, as in a phone number.
		if ( preg_match_all( '/(?<![0-9])(?<![0-9][-. ])((?:19|20)[0-9]{2})([-_. ]?)([0-9]{2})\2([0-9]{2})(?![0-9])/', $name, $found, PREG_SET_ORDER ) ) {
			foreach ( $found as $m ) {
				$time = self::past_date( array( $m[0], $m[1], $m[3], $m[4] ) );
				if ( $time ) {
					return $time;
				}
			}
		}
		return null;
	}

	/**
	 * The day a photo was taken, from the EXIF data in the file
	 * (DateTimeOriginal). WordPress reads another field, the day the picture
	 * was digitised, and reads nothing from a WebP.
	 *
	 * @param string $file File path.
	 * @return int|null Wall-clock timestamp, or null.
	 */
	private static function exif_date( $file ) {
		if ( '' === $file || ! is_file( $file ) || ! function_exists( 'exif_read_data' ) ) {
			return null;
		}
		$source = $file;
		if ( 'image/webp' === wp_get_image_mime( $file ) ) {
			// PHP does not open a WebP, but it does read the EXIF block in it.
			$meta = Stamp_My_Photos_Jpeg::webp_metadata( $file );
			if ( empty( $meta['EXIF'] ) ) {
				return null;
			}
			$source = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			fwrite( $source, preg_replace( '/^Exif\0\0/', '', $meta['EXIF'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			rewind( $source );
		}
		$exif = @exif_read_data( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- damaged camera data only means no date.
		if ( empty( $exif['DateTimeOriginal'] ) || ! is_string( $exif['DateTimeOriginal'] ) ) {
			return null;
		}
		return preg_match( '/^([0-9]{4})[:-]([0-9]{2})[:-]([0-9]{2})(?:[ T]([0-9]{2}):([0-9]{2}):([0-9]{2}))?/', $exif['DateTimeOriginal'], $m ) ? self::past_date( $m ) : null;
	}

	/**
	 * Timestamp of a date, when it exists in the calendar and is not in the
	 * future.
	 *
	 * @param string[] $m Regex match: 1 year, 2 month, 3 day and, if known,
	 *                    4 hours, 5 minutes, 6 seconds.
	 * @return int|null
	 */
	private static function past_date( array $m ) {
		if ( (int) $m[1] < 1 || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$time = gmmktime( (int) ( $m[4] ?? 0 ), (int) ( $m[5] ?? 0 ), (int) ( $m[6] ?? 0 ), (int) $m[2], (int) $m[3], (int) $m[1] );
		return $time && $time <= time() + DAY_IN_SECONDS ? (int) $time : null;
	}

	/**
	 * Renders a preview JPEG for the settings screen. Writes nothing.
	 *
	 * @param string $source   'sample' or an attachment ID.
	 * @param array  $settings Settings to try.
	 * @param bool   $corner   Zoom into the corner at 100%.
	 * @return string|WP_Error JPEG bytes.
	 */
	public static function preview( $source, array $settings, $corner ) {
		if ( ! Stamp_My_Photos_Renderer::available() ) {
			return new WP_Error( 'stamp_my_photos_no_renderer', __( 'The watermark cannot be drawn: the GD extension is missing or the bundled fonts could not be read.', 'stamp-my-photos' ) );
		}
		$date  = gmmktime( 0, 0, 0, 1, 22, 2026 );
		$ready = self::prepare( $settings );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		if ( 'sample' === $source ) {
			// Two generated 2000 x 1333 "photos" (bright sky, dark bush); the
			// preview shows the stamped corner of each at 100%, or both at the
			// same smaller scale when the mark needs more room.
			$panels = array();
			$scale  = 1;
			foreach ( array( true, false ) as $bright ) {
				$panel = self::sample_panel( $bright );
				$stamp = self::stamp_gd_image( $panel, $settings, $date );
				if ( is_wp_error( $stamp ) ) {
					return $stamp;
				}
				$scale    = max( $scale, self::corner_scale( $stamp, 610, 300 ) );
				$panels[] = $panel;
			}
			$out = imagecreatetruecolor( 1240, 300 );
			imagefill( $out, 0, 0, imagecolorallocate( $out, 0xF0, 0xF0, 0xF1 ) );
			foreach ( $panels as $i => $panel ) {
				$crop = self::corner( $panel, $settings['corner'], 610, 300, $scale );
				imagecopy( $out, $crop, $i * 630, 0, 0, 0, 610, 300 );
				Stamp_My_Photos_Renderer::free( $crop );
				Stamp_My_Photos_Renderer::free( $panel );
			}
		} else {
			$id = absint( $source );
			if ( ! $id || ! current_user_can( 'edit_post', $id ) || ! wp_attachment_is_image( $id ) ) {
				return new WP_Error( 'stamp_my_photos_preview', __( 'That image cannot be previewed.', 'stamp-my-photos' ) );
			}
			$meta = wp_get_attachment_metadata( $id );
			$file = self::preview_file( $id, $corner ? 2560 : 1400 );
			if ( ! $file ) {
				return new WP_Error( 'stamp_my_photos_preview', __( 'That image cannot be previewed.', 'stamp-my-photos' ) );
			}
			// The original: a "-scaled" copy can have lost its camera data.
			$date = self::photo_date( isset( $meta['image_meta'] ) ? $meta['image_meta'] : array(), (string) wp_get_original_image_path( $id ) );
			$mime = wp_get_image_mime( $file );
			$im   = 'image/webp' === $mime ? @imagecreatefromwebp( $file ) : @imagecreatefromjpeg( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $im ) {
				return new WP_Error( 'stamp_my_photos_preview', __( 'That image cannot be previewed.', 'stamp-my-photos' ) );
			}
			$im = self::gd_orient( $im, Stamp_My_Photos_Jpeg::orientation( $file ) );
			$w  = imagesx( $im );
			if ( ! $corner && $w > 1240 ) {
				$scaled = imagescale( $im, 1240 );
				Stamp_My_Photos_Renderer::free( $im );
				$im = $scaled;
			}
			$stamp = self::stamp_gd_image( $im, $settings, $date );
			if ( is_wp_error( $stamp ) ) {
				return $stamp;
			}
			$out = $im;
			if ( $corner ) {
				$cw  = min( imagesx( $im ), 1240 );
				$ch  = min( imagesy( $im ), 420 );
				$out = self::corner( $im, $settings['corner'], $cw, $ch, self::corner_scale( $stamp, $cw, $ch ) );
				Stamp_My_Photos_Renderer::free( $im );
			}
		}
		ob_start();
		imagejpeg( $out, null, 85 );
		Stamp_My_Photos_Renderer::free( $out );
		return (string) ob_get_clean();
	}

	/**
	 * Picks a file for the preview: the smallest stored size at least
	 * $min wide, else the attached file.
	 *
	 * @param int $id  Attachment ID.
	 * @param int $min Minimum width.
	 * @return string
	 */
	private static function preview_file( $id, $min ) {
		$meta = wp_get_attachment_metadata( $id );
		$file = get_attached_file( $id );
		if ( ! $file || ! is_readable( $file ) ) {
			return '';
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			$best = null;
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['width'] ) && $size['width'] >= $min && in_array( $size['mime-type'] ?? '', self::mime_types(), true ) && ( ! $best || $size['width'] < $best['width'] ) ) {
					$best = $size;
				}
			}
			if ( $best ) {
				$path = path_join( dirname( $file ), $best['file'] );
				if ( is_readable( $path ) ) {
					return $path;
				}
			}
		}
		return in_array( wp_get_image_mime( $file ), self::mime_types(), true ) ? $file : '';
	}

	/**
	 * Stamps a GD image in memory (preview only).
	 *
	 * @param resource|\GdImage $im       Image.
	 * @param array             $settings Settings.
	 * @param int|null          $date     Date.
	 * @return array|WP_Error Stamp from build_stamp().
	 */
	private static function stamp_gd_image( $im, array $settings, $date ) {
		$stamp = self::build_stamp(
			imagesx( $im ),
			imagesy( $im ),
			$settings,
			$date,
			static function ( $x, $y, $sw, $sh ) use ( $im ) {
				return Stamp_My_Photos_Renderer::samples_gd( $im, $x, $y, $sw, $sh );
			}
		);
		if ( ! is_wp_error( $stamp ) ) {
			imagealphablending( $im, true );
			imagecopy( $im, $stamp['image'], $stamp['x'], $stamp['y'], 0, 0, $stamp['w'], $stamp['h'] );
			Stamp_My_Photos_Renderer::free( $stamp['image'] );
		}
		return $stamp;
	}

	/**
	 * How many photo pixels go into one pixel of a cut-out corner, so that it
	 * shows the whole mark and the margin around it. 1 is 100%.
	 *
	 * @param array $stamp Stamp from build_stamp().
	 * @param int   $w     Width of the cut-out.
	 * @param int   $h     Height of the cut-out.
	 * @return float
	 */
	private static function corner_scale( array $stamp, $w, $h ) {
		return max( 1, ( $stamp['w'] + 2 * $stamp['margin'] ) / $w, ( $stamp['h'] + 2 * $stamp['margin'] ) / $h );
	}

	/**
	 * Cuts the stamped corner out of a photo.
	 *
	 * @param resource|\GdImage $im     Photo.
	 * @param string            $corner 'br' or 'bl'.
	 * @param int               $w      Width of the cut-out.
	 * @param int               $h      Height of the cut-out.
	 * @param float             $scale  From corner_scale().
	 * @return resource|\GdImage
	 */
	private static function corner( $im, $corner, $w, $h, $scale ) {
		$cw  = min( imagesx( $im ), (int) round( $w * $scale ) );
		$ch  = min( imagesy( $im ), (int) round( $h * $scale ) );
		$w   = (int) round( $cw / $scale );
		$h   = (int) round( $ch / $scale );
		$out = imagecreatetruecolor( $w, $h );
		imagecopyresampled( $out, $im, 0, 0, 'bl' === $corner ? 0 : imagesx( $im ) - $cw, imagesy( $im ) - $ch, $w, $h, $cw, $ch );
		return $out;
	}

	/**
	 * Small deterministic random numbers (a linear congruential generator),
	 * so the test card looks the same on every load without touching PHP's
	 * global random state.
	 *
	 * @param int $seed State, updated in place.
	 * @param int $min  Minimum.
	 * @param int $max  Maximum.
	 * @return int
	 */
	private static function noise( &$seed, $min, $max ) {
		$seed = ( $seed * 1103515245 + 12345 ) & 0x7FFFFFFF;
		return $min + ( $seed % ( $max - $min + 1 ) );
	}

	/**
	 * A generated 2000 x 1333 test photo: bright sky or dark bush. Only the
	 * lower part gets texture, since only the corner is shown. The dark
	 * panel is typical dark bush (lightness about 0.2), not black, so the
	 * preview shows the version most photos get.
	 *
	 * @param bool $bright Bright panel.
	 * @return resource|\GdImage
	 */
	private static function sample_panel( $bright ) {
		$w      = 2000;
		$h      = 1333;
		$im     = imagecreatetruecolor( $w, $h );
		$top    = $bright ? array( 0x8C, 0xBA, 0xE2 ) : array( 0x4A, 0x5C, 0x38 );
		$bottom = $bright ? array( 0xE4, 0xEC, 0xF0 ) : array( 0x2C, 0x36, 0x22 );
		for ( $y = 0; $y < $h; $y++ ) {
			$t = $y / ( $h - 1 );
			$c = imagecolorallocate(
				$im,
				(int) round( $top[0] + ( $bottom[0] - $top[0] ) * $t ),
				(int) round( $top[1] + ( $bottom[1] - $top[1] ) * $t ),
				(int) round( $top[2] + ( $bottom[2] - $top[2] ) * $t )
			);
			imageline( $im, 0, $y, $w - 1, $y, $c );
		}
		// Deterministic texture: thin cloud streaks on the sky, small leaves
		// and twigs in the bush. The bottom band first, then the band above it,
		// which only shows when a large mark is scaled down.
		$seed = $bright ? 7 : 11;
		foreach ( array( array( $h - 420, $h ), array( $h - 1000, $h - 420 ) ) as $band ) {
			$count = (int) ( ( $bright ? 140 : 2600 ) * ( $band[1] - $band[0] ) / 420 );
			for ( $i = 0; $i < $count; $i++ ) {
				$x = self::noise( $seed, 0, $w );
				$y = self::noise( $seed, $band[0], $band[1] );
				if ( $bright ) {
					$c = imagecolorallocatealpha( $im, 255, 255, 255, self::noise( $seed, 90, 118 ) );
					imagefilledellipse( $im, $x, $y, self::noise( $seed, 120, 420 ), self::noise( $seed, 6, 18 ), $c );
				} else {
					$g = self::noise( $seed, 30, 120 );
					$c = imagecolorallocatealpha( $im, (int) ( $g * 0.75 ), $g, (int) ( $g * 0.45 ), self::noise( $seed, 20, 80 ) );
					imagefilledellipse( $im, $x, $y, self::noise( $seed, 3, 14 ), self::noise( $seed, 2, 8 ), $c );
				}
			}
		}
		return $im;
	}
}
