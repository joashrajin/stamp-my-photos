<?php
/**
 * Minimal TrueType reader: character map, advances, kerning (GPOS pair
 * adjustments) and glyph outlines, straight from the bundled .ttf files.
 *
 * The plugin draws its own glyphs (see Stamp_My_Photos_Raster) instead of
 * relying on FreeType in GD or ImageMagick. Many PHP builds ship GD or
 * Imagick without FreeType, and the two libraries never place glyphs exactly
 * alike, so this keeps the mark identical on every server and editor.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * A parsed TrueType font.
 */
class Stamp_My_Photos_Font {

	/**
	 * Loaded fonts by path.
	 *
	 * @var array<string, Stamp_My_Photos_Font>
	 */
	private static $cache = array();

	/**
	 * Font bytes.
	 *
	 * @var string
	 */
	private $data;

	/**
	 * Table offsets by tag.
	 *
	 * @var array<string, int>
	 */
	private $tables = array();

	/**
	 * Units per em.
	 *
	 * @var int
	 */
	public $upem = 1000;

	/**
	 * Cap height in font units.
	 *
	 * @var int
	 */
	public $cap_height = 700;

	/**
	 * Ascender / descender (font units).
	 *
	 * @var int
	 */
	public $ascender = 800;

	/**
	 * Descender (negative, font units).
	 *
	 * @var int
	 */
	public $descender = -200;

	/**
	 * Long loca offsets.
	 *
	 * @var bool
	 */
	private $long_loca = false;

	/**
	 * Number of hMetrics.
	 *
	 * @var int
	 */
	private $num_hmetrics = 0;

	/**
	 * Offset of the chosen cmap subtable.
	 *
	 * @var int
	 */
	private $cmap = 0;

	/**
	 * Kerning lookup subtable offsets (absolute), or null until read.
	 *
	 * @var int[]|null
	 */
	private $kern_subtables = null;

	/**
	 * Memoised results.
	 *
	 * @var array
	 */
	private $memo = array(
		'gid'     => array(),
		'outline' => array(),
		'kern'    => array(),
	);

	/**
	 * Loads (once) and returns a font, or null when it cannot be read.
	 *
	 * @param string $path Path to a .ttf file.
	 * @return Stamp_My_Photos_Font|null
	 */
	public static function load( $path ) {
		if ( ! array_key_exists( $path, self::$cache ) ) {
			$data                 = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			self::$cache[ $path ] = null;
			if ( $data ) {
				$font = new self( $data );
				if ( $font->valid() ) {
					self::$cache[ $path ] = $font;
				}
			}
		}
		return self::$cache[ $path ];
	}

	/**
	 * Parses the table directory and the small header tables.
	 *
	 * @param string $data Font bytes.
	 */
	private function __construct( $data ) {
		$this->data = $data;
		if ( strlen( $data ) < 12 ) {
			return;
		}
		$count = $this->u16( 4 );
		for ( $i = 0; $i < $count; $i++ ) {
			$rec                                      = 12 + 16 * $i;
			$this->tables[ substr( $data, $rec, 4 ) ] = $this->u32( $rec + 8 );
		}
		foreach ( array( 'head', 'hhea', 'hmtx', 'maxp', 'loca', 'glyf', 'cmap' ) as $tag ) {
			if ( ! isset( $this->tables[ $tag ] ) ) {
				$this->tables = array();
				return;
			}
		}
		$head               = $this->tables['head'];
		$this->upem         = max( 16, $this->u16( $head + 18 ) );
		$this->long_loca    = 1 === $this->i16( $head + 50 );
		$hhea               = $this->tables['hhea'];
		$this->ascender     = $this->i16( $hhea + 4 );
		$this->descender    = $this->i16( $hhea + 6 );
		$this->num_hmetrics = $this->u16( $hhea + 34 );
		$this->cap_height   = (int) round( $this->upem * 0.7 );
		if ( isset( $this->tables['OS/2'] ) && $this->u16( $this->tables['OS/2'] ) >= 2 ) {
			$this->cap_height = $this->i16( $this->tables['OS/2'] + 88 );
		}
		$this->pick_cmap();
	}

	/**
	 * Whether the font parsed.
	 *
	 * @return bool
	 */
	public function valid() {
		return ! empty( $this->tables ) && $this->cmap > 0;
	}

	/**
	 * Unsigned 16-bit big-endian.
	 *
	 * @param int $at Offset.
	 * @return int
	 */
	private function u16( $at ) {
		return ( ord( $this->data[ $at ] ) << 8 ) | ord( $this->data[ $at + 1 ] );
	}

	/**
	 * Signed 16-bit.
	 *
	 * @param int $at Offset.
	 * @return int
	 */
	private function i16( $at ) {
		$v = $this->u16( $at );
		return $v >= 0x8000 ? $v - 0x10000 : $v;
	}

	/**
	 * Unsigned 32-bit.
	 *
	 * @param int $at Offset.
	 * @return int
	 */
	private function u32( $at ) {
		$v = unpack( 'N', substr( $this->data, $at, 4 ) );
		return (int) $v[1];
	}

	/**
	 * Chooses a Unicode cmap subtable (format 12 preferred, then 4).
	 */
	private function pick_cmap() {
		$cmap  = $this->tables['cmap'];
		$count = $this->u16( $cmap + 2 );
		$best  = 0;
		$rank  = 0;
		for ( $i = 0; $i < $count; $i++ ) {
			$rec      = $cmap + 4 + 8 * $i;
			$platform = $this->u16( $rec );
			$encoding = $this->u16( $rec + 2 );
			$offset   = $cmap + $this->u32( $rec + 4 );
			$format   = $this->u16( $offset );
			$score    = 0;
			if ( 12 === $format && ( ( 3 === $platform && 10 === $encoding ) || 0 === $platform ) ) {
				$score = 3;
			} elseif ( 4 === $format && ( ( 3 === $platform && 1 === $encoding ) || 0 === $platform ) ) {
				$score = 2;
			}
			if ( $score > $rank ) {
				$rank = $score;
				$best = $offset;
			}
		}
		$this->cmap = $best;
	}

	/**
	 * Glyph index for a Unicode code point (0 = missing).
	 *
	 * @param int $cp Code point.
	 * @return int
	 */
	public function glyph( $cp ) {
		if ( isset( $this->memo['gid'][ $cp ] ) ) {
			return $this->memo['gid'][ $cp ];
		}
		$t   = $this->cmap;
		$gid = 0;
		if ( 12 === $this->u16( $t ) ) {
			$groups = $this->u32( $t + 12 );
			$lo     = 0;
			$hi     = $groups - 1;
			while ( $lo <= $hi ) {
				$mid   = ( $lo + $hi ) >> 1;
				$g     = $t + 16 + 12 * $mid;
				$start = $this->u32( $g );
				$end   = $this->u32( $g + 4 );
				if ( $cp < $start ) {
					$hi = $mid - 1;
				} elseif ( $cp > $end ) {
					$lo = $mid + 1;
				} else {
					$gid = $this->u32( $g + 8 ) + $cp - $start;
					break;
				}
			}
		} elseif ( $cp <= 0xFFFF ) {
			$segs   = $this->u16( $t + 6 ) >> 1;
			$ends   = $t + 14;
			$starts = $ends + 2 * $segs + 2;
			$deltas = $starts + 2 * $segs;
			$ranges = $deltas + 2 * $segs;
			for ( $i = 0; $i < $segs; $i++ ) {
				if ( $this->u16( $ends + 2 * $i ) < $cp ) {
					continue;
				}
				$start = $this->u16( $starts + 2 * $i );
				if ( $start > $cp ) {
					break;
				}
				$delta = $this->u16( $deltas + 2 * $i );
				$range = $this->u16( $ranges + 2 * $i );
				if ( 0 === $range ) {
					$gid = ( $cp + $delta ) & 0xFFFF;
				} else {
					$at  = $ranges + 2 * $i + $range + 2 * ( $cp - $start );
					$gid = $at + 1 < strlen( $this->data ) ? $this->u16( $at ) : 0;
					if ( $gid ) {
						$gid = ( $gid + $delta ) & 0xFFFF;
					}
				}
				break;
			}
		}
		$this->memo['gid'][ $cp ] = $gid;
		return $gid;
	}

	/**
	 * Glyph index for a UTF-8 character (0 = missing).
	 *
	 * @param string $char One character.
	 * @return int
	 */
	public function char_glyph( $char ) {
		return $this->glyph( (int) ( function_exists( 'mb_ord' ) ? mb_ord( $char, 'UTF-8' ) : ord( $char ) ) );
	}

	/**
	 * Advance width (font units).
	 *
	 * @param int $gid Glyph index.
	 * @return int
	 */
	public function advance( $gid ) {
		$i = min( $gid, $this->num_hmetrics - 1 );
		return $this->u16( $this->tables['hmtx'] + 4 * $i );
	}

	/**
	 * Glyph data offset and length in glyf.
	 *
	 * @param int $gid Glyph index.
	 * @return int[] offset, length.
	 */
	private function glyph_location( $gid ) {
		$loca = $this->tables['loca'];
		if ( $this->long_loca ) {
			$a = $this->u32( $loca + 4 * $gid );
			$b = $this->u32( $loca + 4 * $gid + 4 );
		} else {
			$a = $this->u16( $loca + 2 * $gid ) * 2;
			$b = $this->u16( $loca + 2 * $gid + 2 ) * 2;
		}
		return array( $this->tables['glyf'] + $a, $b - $a );
	}

	/**
	 * Glyph outline as closed contours of points [x, y, on-curve], font units.
	 *
	 * @param int $gid   Glyph index.
	 * @param int $depth Composite nesting depth.
	 * @return array<int, array<int, array{0:float,1:float,2:bool}>>
	 */
	public function outline( $gid, $depth = 0 ) {
		if ( isset( $this->memo['outline'][ $gid ] ) ) {
			return $this->memo['outline'][ $gid ];
		}
		list( $at, $length ) = $this->glyph_location( $gid );
		$contours            = array();
		if ( $length > 0 && $depth < 8 ) {
			$n        = $this->i16( $at );
			$contours = $n >= 0 ? $this->simple_outline( $at, $n ) : $this->composite_outline( $at, $depth );
		}
		$this->memo['outline'][ $gid ] = $contours;
		return $contours;
	}

	/**
	 * Decodes a simple glyph.
	 *
	 * @param int $at Glyph offset.
	 * @param int $n  Number of contours.
	 * @return array
	 */
	private function simple_outline( $at, $n ) {
		$ends = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$ends[] = $this->u16( $at + 10 + 2 * $i );
		}
		if ( ! $ends ) {
			return array();
		}
		$points = end( $ends ) + 1;
		$p      = $at + 10 + 2 * $n;
		$p     += 2 + $this->u16( $p );
		$flags  = array();
		$read   = 0;
		while ( $read < $points ) {
			$f       = ord( $this->data[ $p++ ] );
			$flags[] = $f;
			++$read;
			if ( $f & 8 ) {
				$repeat = ord( $this->data[ $p++ ] );
				for ( $r = 0; $r < $repeat; $r++ ) {
					$flags[] = $f;
					++$read;
				}
			}
		}
		$xs = array();
		$v  = 0;
		for ( $i = 0; $i < $points; $i++ ) {
			$f = $flags[ $i ];
			if ( $f & 2 ) {
				$d  = ord( $this->data[ $p++ ] );
				$v += ( $f & 16 ) ? $d : -$d;
			} elseif ( ! ( $f & 16 ) ) {
				$v += $this->i16( $p );
				$p += 2;
			}
			$xs[] = $v;
		}
		$ys = array();
		$v  = 0;
		for ( $i = 0; $i < $points; $i++ ) {
			$f = $flags[ $i ];
			if ( $f & 4 ) {
				$d  = ord( $this->data[ $p++ ] );
				$v += ( $f & 32 ) ? $d : -$d;
			} elseif ( ! ( $f & 32 ) ) {
				$v += $this->i16( $p );
				$p += 2;
			}
			$ys[] = $v;
		}
		$contours = array();
		$start    = 0;
		foreach ( $ends as $end ) {
			$contour = array();
			for ( $i = $start; $i <= $end && $i < $points; $i++ ) {
				$contour[] = array( (float) $xs[ $i ], (float) $ys[ $i ], (bool) ( $flags[ $i ] & 1 ) );
			}
			if ( count( $contour ) > 1 ) {
				$contours[] = $contour;
			}
			$start = $end + 1;
		}
		return $contours;
	}

	/**
	 * Decodes a composite glyph (components with offsets and scales).
	 *
	 * @param int $at    Glyph offset.
	 * @param int $depth Depth.
	 * @return array
	 */
	private function composite_outline( $at, $depth ) {
		$p        = $at + 10;
		$contours = array();
		do {
			$flags = $this->u16( $p );
			$gid   = $this->u16( $p + 2 );
			$p    += 4;
			if ( $flags & 0x0001 ) {
				$dx = $this->i16( $p );
				$dy = $this->i16( $p + 2 );
				$p += 4;
			} else {
				$dx = ord( $this->data[ $p ] );
				$dy = ord( $this->data[ $p + 1 ] );
				$dx = $dx >= 128 ? $dx - 256 : $dx;
				$dy = $dy >= 128 ? $dy - 256 : $dy;
				$p += 2;
			}
			if ( ! ( $flags & 0x0002 ) ) {
				// Point-matched placement is not used by the bundled fonts.
				$dx = 0;
				$dy = 0;
			}
			$a = 1.0;
			$b = 0.0;
			$c = 0.0;
			$d = 1.0;
			if ( $flags & 0x0008 ) {
				$a  = $this->i16( $p ) / 16384;
				$d  = $a;
				$p += 2;
			} elseif ( $flags & 0x0040 ) {
				$a  = $this->i16( $p ) / 16384;
				$d  = $this->i16( $p + 2 ) / 16384;
				$p += 4;
			} elseif ( $flags & 0x0080 ) {
				$a  = $this->i16( $p ) / 16384;
				$b  = $this->i16( $p + 2 ) / 16384;
				$c  = $this->i16( $p + 4 ) / 16384;
				$d  = $this->i16( $p + 6 ) / 16384;
				$p += 8;
			}
			foreach ( $this->outline( $gid, $depth + 1 ) as $contour ) {
				$moved = array();
				foreach ( $contour as $pt ) {
					$moved[] = array( $a * $pt[0] + $c * $pt[1] + $dx, $b * $pt[0] + $d * $pt[1] + $dy, $pt[2] );
				}
				$contours[] = $moved;
			}
		} while ( $flags & 0x0020 );
		return $contours;
	}

	/**
	 * Kerning between two glyphs (font units), from GPOS "kern" lookups.
	 *
	 * @param int $left  Left glyph.
	 * @param int $right Right glyph.
	 * @return int
	 */
	public function kerning( $left, $right ) {
		$key = $left . ',' . $right;
		if ( isset( $this->memo['kern'][ $key ] ) ) {
			return $this->memo['kern'][ $key ];
		}
		if ( null === $this->kern_subtables ) {
			$this->kern_subtables = $this->read_kern_subtables();
		}
		$value = 0;
		foreach ( $this->kern_subtables as $sub ) {
			$found = $this->pair_value( $sub, $left, $right );
			if ( null !== $found ) {
				$value += $found;
				break;
			}
		}
		$this->memo['kern'][ $key ] = $value;
		return $value;
	}

	/**
	 * Finds the PairPos subtables of the "kern" feature.
	 *
	 * @return int[]
	 */
	private function read_kern_subtables() {
		if ( ! isset( $this->tables['GPOS'] ) ) {
			return array();
		}
		$gpos     = $this->tables['GPOS'];
		$features = $gpos + $this->u16( $gpos + 6 );
		$lookups  = $gpos + $this->u16( $gpos + 8 );
		$indices  = array();
		$count    = $this->u16( $features );
		for ( $i = 0; $i < $count; $i++ ) {
			$rec = $features + 2 + 6 * $i;
			if ( 'kern' !== substr( $this->data, $rec, 4 ) ) {
				continue;
			}
			$feature = $features + $this->u16( $rec + 4 );
			$n       = $this->u16( $feature + 2 );
			for ( $j = 0; $j < $n; $j++ ) {
				$indices[ $this->u16( $feature + 4 + 2 * $j ) ] = true;
			}
		}
		ksort( $indices );
		$subtables = array();
		foreach ( array_keys( $indices ) as $index ) {
			$lookup = $lookups + $this->u16( $lookups + 2 + 2 * $index );
			$type   = $this->u16( $lookup );
			$n      = $this->u16( $lookup + 4 );
			for ( $k = 0; $k < $n; $k++ ) {
				$sub = $lookup + $this->u16( $lookup + 6 + 2 * $k );
				if ( 9 === $type ) {
					if ( 2 !== $this->u16( $sub + 2 ) ) {
						continue;
					}
					$sub += $this->u32( $sub + 4 );
				} elseif ( 2 !== $type ) {
					continue;
				}
				$subtables[] = $sub;
			}
		}
		return $subtables;
	}

	/**
	 * Index of a glyph in a coverage table, or -1.
	 *
	 * @param int $cov Coverage offset.
	 * @param int $gid Glyph.
	 * @return int
	 */
	private function coverage( $cov, $gid ) {
		$format = $this->u16( $cov );
		$count  = $this->u16( $cov + 2 );
		if ( 1 === $format ) {
			$lo = 0;
			$hi = $count - 1;
			while ( $lo <= $hi ) {
				$mid = ( $lo + $hi ) >> 1;
				$g   = $this->u16( $cov + 4 + 2 * $mid );
				if ( $g === $gid ) {
					return $mid;
				}
				if ( $g < $gid ) {
					$lo = $mid + 1;
				} else {
					$hi = $mid - 1;
				}
			}
			return -1;
		}
		for ( $i = 0; $i < $count; $i++ ) {
			$r = $cov + 4 + 6 * $i;
			if ( $gid >= $this->u16( $r ) && $gid <= $this->u16( $r + 2 ) ) {
				return $this->u16( $r + 4 ) + $gid - $this->u16( $r );
			}
		}
		return -1;
	}

	/**
	 * Class of a glyph in a ClassDef table.
	 *
	 * @param int $def Offset.
	 * @param int $gid Glyph.
	 * @return int
	 */
	private function class_of( $def, $gid ) {
		$format = $this->u16( $def );
		if ( 1 === $format ) {
			$start = $this->u16( $def + 2 );
			$count = $this->u16( $def + 4 );
			return ( $gid >= $start && $gid < $start + $count ) ? $this->u16( $def + 6 + 2 * ( $gid - $start ) ) : 0;
		}
		$count = $this->u16( $def + 2 );
		for ( $i = 0; $i < $count; $i++ ) {
			$r = $def + 4 + 6 * $i;
			if ( $gid >= $this->u16( $r ) && $gid <= $this->u16( $r + 2 ) ) {
				return $this->u16( $r + 4 );
			}
		}
		return 0;
	}

	/**
	 * Size in bytes of a ValueRecord.
	 *
	 * @param int $format Value format.
	 * @return int
	 */
	private static function value_size( $format ) {
		$bits = 0;
		for ( $f = $format; $f; $f >>= 1 ) {
			$bits += $f & 1;
		}
		return 2 * $bits;
	}

	/**
	 * Reads the X advance from a ValueRecord.
	 *
	 * @param int $at     Record offset.
	 * @param int $format Value format.
	 * @return int
	 */
	private function x_advance( $at, $format ) {
		if ( ! ( $format & 0x0004 ) ) {
			return 0;
		}
		return $this->i16( $at + self::value_size( $format & 0x0003 ) );
	}

	/**
	 * Pair adjustment from one PairPos subtable, or null when the left glyph
	 * is not covered.
	 *
	 * @param int $sub   Subtable offset.
	 * @param int $left  Left glyph.
	 * @param int $right Right glyph.
	 * @return int|null
	 */
	private function pair_value( $sub, $left, $right ) {
		$format = $this->u16( $sub );
		$index  = $this->coverage( $sub + $this->u16( $sub + 2 ), $left );
		if ( $index < 0 ) {
			return null;
		}
		$vf1  = $this->u16( $sub + 4 );
		$vf2  = $this->u16( $sub + 6 );
		$size = self::value_size( $vf1 ) + self::value_size( $vf2 );
		if ( 1 === $format ) {
			$set   = $sub + $this->u16( $sub + 10 + 2 * $index );
			$count = $this->u16( $set );
			$lo    = 0;
			$hi    = $count - 1;
			while ( $lo <= $hi ) {
				$mid = ( $lo + $hi ) >> 1;
				$rec = $set + 2 + $mid * ( 2 + $size );
				$g   = $this->u16( $rec );
				if ( $g === $right ) {
					return $this->x_advance( $rec + 2, $vf1 );
				}
				if ( $g < $right ) {
					$lo = $mid + 1;
				} else {
					$hi = $mid - 1;
				}
			}
			return null;
		}
		if ( 2 === $format ) {
			$c1      = $this->class_of( $sub + $this->u16( $sub + 8 ), $left );
			$c2      = $this->class_of( $sub + $this->u16( $sub + 10 ), $right );
			$class2s = $this->u16( $sub + 14 );
			$rec     = $sub + 16 + ( $c1 * $class2s + $c2 ) * $size;
			return $this->x_advance( $rec, $vf1 );
		}
		return null;
	}
}
