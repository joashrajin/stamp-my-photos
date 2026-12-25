<?php
/**
 * Anti-aliased glyph rasteriser (exact area coverage, the accumulation
 * method used by font-rs and stb_truetype), drawing into a GD image.
 *
 * Needs only GD's basic pixel functions, not FreeType.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Glyph rasteriser.
 */
class Stamp_My_Photos_Raster {

	/**
	 * Most pixels fill() works on at once. A PHP array takes 16 bytes per
	 * pixel, so a long word at a large size does not fit in memory as a whole.
	 */
	const BAND_PIXELS = 131072;

	/**
	 * Lays out a run of text.
	 *
	 * @param Stamp_My_Photos_Font $font     Font.
	 * @param float                $em       Pixels per em.
	 * @param string               $text     Text (UTF-8).
	 * @param float                $tracking Extra pixels after each character but the last.
	 * @return array{glyphs:array, left:float, right:float, top:float, bottom:float, em:float}
	 *         Glyph pen positions relative to the run origin (baseline at y = 0,
	 *         y grows downwards) and the ink box.
	 */
	public static function layout( Stamp_My_Photos_Font $font, $em, $text, $tracking ) {
		$scale = $em / $font->upem;
		$chars = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		$chars = is_array( $chars ) ? $chars : array();
		$gids  = array();
		foreach ( $chars as $char ) {
			$gid    = $font->char_glyph( $char );
			$gids[] = $gid ? $gid : $font->glyph( 0x3F ); // "?" for missing glyphs.
		}
		$pen    = 0.0;
		$glyphs = array();
		$left   = INF;
		$right  = -INF;
		$top    = INF;
		$bottom = -INF;
		$count  = count( $gids );
		foreach ( $gids as $i => $gid ) {
			$glyphs[] = array( $gid, $pen );
			foreach ( $font->outline( $gid ) as $contour ) {
				foreach ( $contour as $pt ) {
					$x      = $pen + $pt[0] * $scale;
					$y      = -$pt[1] * $scale;
					$left   = min( $left, $x );
					$right  = max( $right, $x );
					$top    = min( $top, $y );
					$bottom = max( $bottom, $y );
				}
			}
			$advance = $font->advance( $gid );
			if ( $i + 1 < $count ) {
				$advance += $font->kerning( $gid, $gids[ $i + 1 ] );
			}
			$pen += $advance * $scale + ( $i + 1 < $count ? $tracking : 0 );
		}
		if ( INF === $left ) {
			$left   = 0;
			$right  = 0;
			$top    = 0;
			$bottom = 0;
		}
		return array(
			'glyphs' => $glyphs,
			'left'   => $left,
			'right'  => $right,
			'top'    => $top,
			'bottom' => $bottom,
			'em'     => $em,
		);
	}

	/**
	 * Draws a laid-out run onto a GD image.
	 *
	 * @param resource|\GdImage    $im     Image (alpha blending on).
	 * @param Stamp_My_Photos_Font $font   Font.
	 * @param array                $run    Run from layout().
	 * @param float                $x      Origin x in the image.
	 * @param float                $y      Baseline y in the image.
	 * @param int[]                $rgb    Colour.
	 * @param int[]|null           $rgb2   Colour from glyph $split on, or null.
	 * @param int                  $split  Glyph index where $rgb2 starts.
	 */
	public static function draw( $im, Stamp_My_Photos_Font $font, array $run, $x, $y, array $rgb, $rgb2 = null, $split = 0 ) {
		$groups = array( array( 0, null === $rgb2 ? count( $run['glyphs'] ) : $split, $rgb ) );
		if ( null !== $rgb2 ) {
			$groups[] = array( $split, count( $run['glyphs'] ), $rgb2 );
		}
		foreach ( $groups as $group ) {
			list( $from, $to, $color ) = $group;
			if ( $to <= $from ) {
				continue;
			}
			$segments = array();
			$scale    = $run['em'] / $font->upem;
			for ( $i = $from; $i < $to; $i++ ) {
				list( $gid, $pen ) = $run['glyphs'][ $i ];
				foreach ( $font->outline( $gid ) as $contour ) {
					self::contour_segments( $contour, $x + $pen, $y, $scale, $segments );
				}
			}
			self::fill( $im, $segments, $color );
		}
	}

	/**
	 * Converts a TrueType contour (quadratic B-spline) into line segments in
	 * image coordinates.
	 *
	 * @param array $contour  Points [x, y, on].
	 * @param float $ox       Origin x.
	 * @param float $oy       Baseline y.
	 * @param float $scale    Pixels per font unit.
	 * @param array $segments Output: list of [x0, y0, x1, y1].
	 */
	private static function contour_segments( array $contour, $ox, $oy, $scale, array &$segments ) {
		$pts = array();
		foreach ( $contour as $pt ) {
			$pts[] = array( $ox + $pt[0] * $scale, $oy - $pt[1] * $scale, $pt[2] );
		}
		$n = count( $pts );
		if ( $n < 2 ) {
			return;
		}
		// Start on an on-curve point (or the midpoint of two off-curve ones).
		$start = -1;
		for ( $i = 0; $i < $n; $i++ ) {
			if ( $pts[ $i ][2] ) {
				$start = $i;
				break;
			}
		}
		if ( $start < 0 ) {
			$first = array( ( $pts[0][0] + $pts[1][0] ) / 2, ( $pts[0][1] + $pts[1][1] ) / 2, true );
			array_unshift( $pts, $first );
			++$n;
			$start = 0;
		}
		$current = $pts[ $start ];
		$control = null;
		for ( $k = 1; $k <= $n; $k++ ) {
			$p = $pts[ ( $start + $k ) % $n ];
			if ( $p[2] ) {
				if ( null === $control ) {
					$segments[] = array( $current[0], $current[1], $p[0], $p[1] );
				} else {
					self::quad( $current, $control, $p, $segments );
					$control = null;
				}
				$current = $p;
			} elseif ( null === $control ) {
				$control = $p;
			} else {
				$mid = array( ( $control[0] + $p[0] ) / 2, ( $control[1] + $p[1] ) / 2, true );
				self::quad( $current, $control, $mid, $segments );
				$current = $mid;
				$control = $p;
			}
		}
	}

	/**
	 * Flattens a quadratic curve to within about 0.1 px.
	 *
	 * @param array $p0       Start.
	 * @param array $p1       Control.
	 * @param array $p2       End.
	 * @param array $segments Output.
	 */
	private static function quad( $p0, $p1, $p2, array &$segments ) {
		$ddx = $p0[0] - 2 * $p1[0] + $p2[0];
		$ddy = $p0[1] - 2 * $p1[1] + $p2[1];
		$dd  = sqrt( $ddx * $ddx + $ddy * $ddy );
		$n   = (int) max( 1, min( 64, ceil( sqrt( $dd / 0.8 ) ) ) );
		$px  = $p0[0];
		$py  = $p0[1];
		for ( $i = 1; $i <= $n; $i++ ) {
			$t          = $i / $n;
			$mt         = 1 - $t;
			$x          = $mt * $mt * $p0[0] + 2 * $mt * $t * $p1[0] + $t * $t * $p2[0];
			$y          = $mt * $mt * $p0[1] + 2 * $mt * $t * $p1[1] + $t * $t * $p2[1];
			$segments[] = array( $px, $py, $x, $y );
			$px         = $x;
			$py         = $y;
		}
	}

	/**
	 * Fills line segments (non-zero winding, exact coverage) in a colour.
	 *
	 * Works from top to bottom in bands of whole rows. The bands hold every
	 * glyph of the run: where two glyphs touch or overlap, their coverage is
	 * added up before the pixel is drawn, so the seam gets no darker edge.
	 *
	 * @param resource|\GdImage $im       Image.
	 * @param array             $segments Segments.
	 * @param int[]             $rgb      Colour.
	 */
	private static function fill( $im, array $segments, array $rgb ) {
		if ( ! $segments ) {
			return;
		}
		$min_x = INF;
		$min_y = INF;
		$max_x = -INF;
		$max_y = -INF;
		foreach ( $segments as $s ) {
			$min_x = min( $min_x, $s[0], $s[2] );
			$max_x = max( $max_x, $s[0], $s[2] );
			$min_y = min( $min_y, $s[1], $s[3] );
			$max_y = max( $max_y, $s[1], $s[3] );
		}
		$bx = (int) floor( $min_x );
		$by = (int) floor( $min_y );
		$w  = (int) ceil( $max_x ) - $bx + 2;
		$h  = (int) ceil( $max_y ) - $by + 1;
		if ( $w <= 0 || $h <= 0 ) {
			return;
		}

		$img_w = imagesx( $im );
		$img_h = imagesy( $im );
		$base  = ( $rgb[0] << 16 ) | ( $rgb[1] << 8 ) | $rgb[2];
		$rows  = max( 1, intdiv( self::BAND_PIXELS, $w ) );
		for ( $top = 0; $top < $h; $top += $rows ) {
			$band  = min( $rows, $h - $top );
			$total = $w * $band;
			$acc   = array_fill( 0, $total + 2, 0.0 );
			foreach ( $segments as $s ) {
				self::line( $acc, $w, $band, $s[0] - $bx, $s[1] - $by - $top, $s[2] - $bx, $s[3] - $by - $top );
			}
			$sum = 0.0;
			for ( $i = 0; $i < $total; $i++ ) {
				$sum += $acc[ $i ];
				$cov  = abs( $sum );
				if ( $cov < 0.004 ) {
					continue;
				}
				$cov = $cov > 1 ? 1 : $cov;
				$px  = $bx + ( $i % $w );
				$py  = $by + $top + intdiv( $i, $w );
				if ( $px < 0 || $py < 0 || $px >= $img_w || $py >= $img_h ) {
					continue;
				}
				$alpha = 127 - (int) round( $cov * 127 );
				imagesetpixel( $im, $px, $py, ( $alpha << 24 ) | $base );
			}
		}
	}

	/**
	 * Accumulates the signed area of one line segment. Rows of the segment
	 * above or below the buffer are left out.
	 *
	 * @param array $a  Accumulation buffer.
	 * @param int   $w  Buffer width.
	 * @param int   $h  Buffer height.
	 * @param float $x0 Start x.
	 * @param float $y0 Start y.
	 * @param float $x1 End x.
	 * @param float $y1 End y.
	 */
	private static function line( array &$a, $w, $h, $x0, $y0, $x1, $y1 ) {
		if ( $y0 === $y1 ) {
			return;
		}
		$dir = 1.0;
		if ( $y0 > $y1 ) {
			$dir             = -1.0;
			list( $x0, $x1 ) = array( $x1, $x0 );
			list( $y0, $y1 ) = array( $y1, $y0 );
		}
		$dxdy = ( $x1 - $x0 ) / ( $y1 - $y0 );
		$x    = $x0;
		if ( $y0 < 0 ) {
			$x -= $y0 * $dxdy;
		}
		$y_end = min( $h, (int) ceil( $y1 ) );
		for ( $y = max( 0, (int) floor( $y0 ) ); $y < $y_end; $y++ ) {
			$row   = $y * $w;
			$dy    = min( $y + 1.0, $y1 ) - max( (float) $y, $y0 );
			$xnext = $x + $dxdy * $dy;
			$d     = $dy * $dir;
			if ( $x < $xnext ) {
				$xa = $x;
				$xb = $xnext;
			} else {
				$xa = $xnext;
				$xb = $x;
			}
			$xa_floor = floor( $xa );
			$xa_i     = (int) $xa_floor;
			$xb_ceil  = ceil( $xb );
			$xb_i     = (int) $xb_ceil;
			if ( $xa_i < 0 ) {
				$xa_i = 0;
			}
			if ( $xb_i <= $xa_i + 1 ) {
				$xmf                    = 0.5 * ( $x + $xnext ) - $xa_floor;
				$a[ $row + $xa_i ]     += $d - $d * $xmf;
				$a[ $row + $xa_i + 1 ] += $d * $xmf;
			} else {
				$s                  = 1.0 / ( $xb - $xa );
				$xaf                = $xa - $xa_floor;
				$a0                 = 0.5 * $s * ( 1 - $xaf ) * ( 1 - $xaf );
				$xbf                = $xb - $xb_ceil + 1.0;
				$am                 = 0.5 * $s * $xbf * $xbf;
				$a[ $row + $xa_i ] += $d * $a0;
				if ( $xb_i === $xa_i + 2 ) {
					$a[ $row + $xa_i + 1 ] += $d * ( 1.0 - $a0 - $am );
				} else {
					$a1                     = $s * ( 1.5 - $xaf );
					$a[ $row + $xa_i + 1 ] += $d * ( $a1 - $a0 );
					for ( $xi = $xa_i + 2; $xi < $xb_i - 1; $xi++ ) {
						$a[ $row + $xi ] += $d * $s;
					}
					$a2                     = $a1 + ( $xb_i - $xa_i - 3 ) * $s;
					$a[ $row + $xb_i - 1 ] += $d * ( 1.0 - $a2 - $am );
				}
				$a[ $row + $xb_i ] += $d * $am;
			}
			$x = $xnext;
		}
	}
}
