<?php
/**
 * Byte-level JPEG and WebP helpers.
 *
 * GD throws away every metadata segment when it writes a JPEG or a WebP.
 * These helpers copy the EXIF, XMP, ICC and IPTC data from the original file
 * into the stamped one, with the EXIF orientation set to 1 (the pixels are
 * already upright by then). They also estimate the original JPEG quality and
 * add a small marker so a stamped file is never stamped again: a comment
 * segment in a JPEG, a property in the XMP chunk of a WebP.
 *
 * @package StampMyPhotos
 */

defined( 'ABSPATH' ) || exit;

/**
 * JPEG segment and WebP chunk helpers. Pure PHP, no extensions needed.
 */
class Stamp_My_Photos_Jpeg {

	/**
	 * Text that starts the marker of every stamped file.
	 */
	const MARKER = 'stamp-my-photos';

	/**
	 * XMP namespace of the WebP marker property.
	 */
	const XMP_NS = 'https://wordpress.org/plugins/stamp-my-photos/';

	/**
	 * Largest WebP metadata chunk read into memory (EXIF, XMP, ICC).
	 */
	const WEBP_META_MAX = 8388608;

	/**
	 * Reads the first bytes of a file, enough to cover the metadata segments.
	 *
	 * @param string $path File path.
	 * @param int    $max  Maximum bytes to read.
	 * @return string
	 */
	public static function head( $path, $max = 1048576 ) {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return '';
		}
		$data = (string) fread( $handle, $max ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $data;
	}

	/**
	 * Splits the header of a JPEG into segments, up to the start of scan.
	 *
	 * @param string $data JPEG bytes (at least the header part).
	 * @return array<int, array{marker:int, offset:int, length:int, payload:string}>|false
	 */
	public static function segments( $data ) {
		$size = strlen( $data );
		if ( $size < 4 || "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
			return false;
		}
		$out = array();
		$pos = 2;
		while ( $pos + 4 <= $size ) {
			if ( "\xFF" !== $data[ $pos ] ) {
				return $out;
			}
			$marker = ord( $data[ $pos + 1 ] );
			if ( 0xFF === $marker ) {
				// Fill byte.
				++$pos;
				continue;
			}
			if ( 0xDA === $marker || 0xD9 === $marker ) {
				break;
			}
			$length = ( ord( $data[ $pos + 2 ] ) << 8 ) | ord( $data[ $pos + 3 ] );
			if ( $length < 2 || $pos + 2 + $length > $size ) {
				break;
			}
			$out[] = array(
				'marker'  => $marker,
				'offset'  => $pos,
				'length'  => $length + 2,
				'payload' => substr( $data, $pos + 4, $length - 2 ),
			);
			$pos  += 2 + $length;
		}
		return $out;
	}

	/**
	 * Returns the metadata segments worth keeping, ready to splice back in.
	 *
	 * @param string $path     Original JPEG.
	 * @param bool   $keep_icc Keep the colour profile.
	 * @return string[] Raw segments (marker + length + payload), in file order.
	 */
	public static function metadata_segments( $path, $keep_icc = true ) {
		$segments = self::segments( self::head( $path ) );
		if ( ! $segments ) {
			return array();
		}
		$keep = array();
		foreach ( $segments as $segment ) {
			$marker  = $segment['marker'];
			$payload = $segment['payload'];
			if ( 0xE1 === $marker && 0 === strpos( $payload, "Exif\0\0" ) ) {
				$payload = "Exif\0\0" . self::patch_tiff( substr( $payload, 6 ) );
			} elseif ( 0xE1 === $marker && 0 === strpos( $payload, 'http://ns.adobe.com/xap/1.0/' ) ) {
				$payload = self::patch_xmp( $payload );
			} elseif ( $keep_icc && 0xE2 === $marker && 0 === strpos( $payload, "ICC_PROFILE\0" ) ) {
				// Colour profile: keep as is.
				$payload = $segment['payload'];
			} elseif ( 0xED === $marker ) {
				// IPTC (Photoshop 3.0 block): caption, credit, copyright, keywords.
				$payload = $segment['payload'];
			} else {
				continue;
			}
			$keep[] = self::build_segment( $marker, $payload );
		}
		return $keep;
	}

	/**
	 * Builds a raw segment.
	 *
	 * @param int    $marker  Marker byte.
	 * @param string $payload Payload.
	 * @return string
	 */
	public static function build_segment( $marker, $payload ) {
		$length = strlen( $payload ) + 2;
		if ( $length > 0xFFFF ) {
			return '';
		}
		return "\xFF" . chr( $marker ) . chr( ( $length >> 8 ) & 0xFF ) . chr( $length & 0xFF ) . $payload;
	}

	/**
	 * The comment segment that marks a stamped file.
	 *
	 * @param string $style Style slug.
	 * @param string $stamp ID of the stamp.
	 * @return string
	 */
	public static function marker_segment( $style, $stamp ) {
		return self::build_segment( 0xFE, self::marker_text( $style, $stamp ) );
	}

	/**
	 * The marker text: "stamp-my-photos:<design version>:<style>:<ID>". The
	 * ID is random and new for each stamped file, so that one stamped photo
	 * is not taken for another.
	 *
	 * @param string $style Style slug.
	 * @param string $stamp ID of the stamp.
	 * @return string
	 */
	public static function marker_text( $style, $stamp ) {
		return self::MARKER . ':' . STAMP_MY_PHOTOS_DESIGN_VERSION . ':' . $style . ':' . $stamp;
	}

	/**
	 * Texts that start a marker: this plugin's, and any a site adds because
	 * another tool stamped its photos before (in the option below, a list of
	 * texts, or with the filter).
	 *
	 * @return string[]
	 */
	private static function known_markers() {
		/**
		 * Filters the marker texts that make a file count as watermarked.
		 *
		 * @param string[] $markers Texts at the start of a JPEG comment, or
		 *                          anywhere in the XMP or EXIF of a WebP.
		 */
		$markers = (array) apply_filters(
			'stamp_my_photos_known_markers',
			array_merge( array( self::MARKER . ':' ), array_filter( (array) get_option( 'stamp_my_photos_known_markers', array() ), 'is_string' ) )
		);
		return array_filter( array_map( 'strval', $markers ), 'strlen' );
	}

	/**
	 * The marker in a text (or at its start) and what follows it.
	 *
	 * @param string   $text    Text.
	 * @param string[] $markers Markers.
	 * @param bool     $start   Only at the start.
	 * @return string '' when there is none.
	 */
	private static function find( $text, array $markers, $start ) {
		foreach ( $markers as $marker ) {
			$at = strpos( $text, $marker );
			if ( $start ? 0 === $at : false !== $at ) {
				return substr( $text, $at, 200 );
			}
		}
		return '';
	}

	/**
	 * Whether a file already carries this plugin's marker.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	public static function has_marker( $path ) {
		return '' !== self::marker( $path );
	}

	/**
	 * The ID of the stamp on a file.
	 *
	 * @param string $path File path.
	 * @return string '' when the file has no marker, or one without an ID.
	 */
	public static function stamp_id( $path ) {
		return preg_match( '/^' . self::MARKER . ':[0-9]+:[a-z]+:([0-9a-f]+)/', self::marker( $path ), $m ) ? $m[1] : '';
	}

	/**
	 * Reads the marker of a file.
	 *
	 * JPEG: walks the header segments up to the start of the image data and
	 * reads only comment segments, so it costs a few hundred bytes of reading.
	 * WebP: walks the RIFF chunks, seeking past the image data, and reads only
	 * the XMP and EXIF chunks (they come after the image data, so they can be
	 * megabytes into the file). Other formats never carry the marker.
	 *
	 * @param string $path File path.
	 * @return string '' when there is none.
	 */
	private static function marker( $path ) {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return '';
		}
		$found = '';
		$known = self::known_markers();
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$start = (string) fread( $handle, 12 );
		if ( self::is_webp_header( $start ) ) {
			foreach ( self::walk_webp( $handle ) as $chunk ) {
				$found = 'XMP ' === $chunk['id'] || 'EXIF' === $chunk['id'] ? self::find( self::read_chunk( $handle, $chunk ), $known, false ) : '';
				if ( '' !== $found ) {
					break;
				}
			}
		} elseif ( "\xFF\xD8" === substr( $start, 0, 2 ) ) {
			fseek( $handle, 2 );
			for ( $i = 0; $i < 256; $i++ ) {
				$head = fread( $handle, 4 );
				if ( 4 !== strlen( $head ) || "\xFF" !== $head[0] ) {
					break;
				}
				$marker = ord( $head[1] );
				if ( 0xFF === $marker ) {
					// A fill byte before the marker.
					fseek( $handle, -3, SEEK_CUR );
					continue;
				}
				$length = ( ord( $head[2] ) << 8 ) | ord( $head[3] );
				if ( 0xDA === $marker || 0xD9 === $marker || $length < 2 ) {
					break;
				}
				if ( 0xFE === $marker ) {
					// An empty comment is valid, but fread() refuses to read 0 bytes.
					$payload = $length > 2 ? (string) fread( $handle, $length - 2 ) : '';
					$found   = self::find( $payload, $known, true );
					if ( '' !== $found ) {
						break;
					}
				} elseif ( 0 !== fseek( $handle, $length - 2, SEEK_CUR ) ) {
					break;
				}
			}
		}
		// phpcs:enable
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $found;
	}

	/**
	 * Whether 12 bytes start a WebP file ("RIFF", size, "WEBP").
	 *
	 * @param string $head First bytes of the file.
	 * @return bool
	 */
	private static function is_webp_header( $head ) {
		return strlen( $head ) >= 12 && 'RIFF' === substr( $head, 0, 4 ) && 'WEBP' === substr( $head, 8, 4 );
	}

	/**
	 * Lists the chunks of an open WebP file, seeking past each payload, so
	 * the image data is never read. The handle must be just past the 12-byte
	 * RIFF header.
	 *
	 * @param resource $handle File handle.
	 * @return array<int, array{id:string, offset:int, size:int}> Payload offset and size.
	 */
	private static function walk_webp( $handle ) {
		$out  = array();
		$stat = fstat( $handle );
		$end  = $stat ? (int) $stat['size'] : 0;
		$pos  = 12;
		// Animations have one chunk per frame; 4096 covers any photo.
		for ( $i = 0; $i < 4096 && $pos + 8 <= $end; $i++ ) {
			if ( 0 !== fseek( $handle, $pos ) ) {
				break;
			}
			$head = (string) fread( $handle, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( 8 !== strlen( $head ) ) {
				break;
			}
			$size = unpack( 'V', substr( $head, 4, 4 ) );
			$size = (int) $size[1];
			if ( $size < 0 || $pos + 8 + $size > $end ) {
				break;
			}
			$out[] = array(
				'id'     => substr( $head, 0, 4 ),
				'offset' => $pos + 8,
				'size'   => $size,
			);
			$pos  += 8 + $size + ( $size & 1 );
		}
		return $out;
	}

	/**
	 * Reads a chunk payload found by walk_webp(), or '' when it is larger
	 * than WEBP_META_MAX.
	 *
	 * @param resource $handle File handle.
	 * @param array    $chunk  Chunk from walk_webp().
	 * @return string
	 */
	private static function read_chunk( $handle, array $chunk ) {
		if ( $chunk['size'] < 1 || $chunk['size'] > self::WEBP_META_MAX || 0 !== fseek( $handle, $chunk['offset'] ) ) {
			return '';
		}
		return (string) fread( $handle, $chunk['size'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
	}

	/**
	 * Whether an image file is there and not cut off. JPEG and WebP say where
	 * they end; of other types only an empty file is noticed.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function is_whole( $path ) {
		clearstatcache( true, $path );
		$size = is_file( $path ) ? (int) filesize( $path ) : 0;
		if ( ! $size ) {
			return false;
		}
		$head = self::head( $path, 12 );
		if ( "\xFF\xD8" === substr( $head, 0, 2 ) ) {
			// A few bytes may follow the end marker.
			$tail = (string) file_get_contents( $path, false, null, max( 0, $size - 4096 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			return false !== strpos( $tail, "\xFF\xD9" );
		}
		if ( self::is_webp_header( $head ) ) {
			$length = unpack( 'V', substr( $head, 4, 4 ) );
			return $size >= $length[1] + 8;
		}
		return true;
	}

	/**
	 * Whether a file is an animated WebP. Animation needs the extended
	 * format, whose VP8X chunk always comes first, with flag 0x02 set.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	public static function is_animated_webp( $path ) {
		$head = self::head( $path, 30 );
		return 30 === strlen( $head ) && self::is_webp_header( $head ) && 'VP8X' === substr( $head, 12, 4 ) && ( ord( $head[20] ) & 0x02 );
	}

	/**
	 * Reads the metadata chunks of a WebP file.
	 *
	 * @param string $path File path.
	 * @return array<string, string> Payloads keyed by chunk id ('ICCP', 'EXIF', 'XMP '); empty when not a WebP.
	 */
	public static function webp_metadata( $path ) {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return array();
		}
		$out = array();
		if ( self::is_webp_header( (string) fread( $handle, 12 ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			foreach ( self::walk_webp( $handle ) as $chunk ) {
				if ( in_array( $chunk['id'], array( 'ICCP', 'EXIF', 'XMP ' ), true ) && ! isset( $out[ $chunk['id'] ] ) ) {
					$payload = self::read_chunk( $handle, $chunk );
					if ( '' !== $payload ) {
						$out[ $chunk['id'] ] = $payload;
					}
				}
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $out;
	}

	/**
	 * The metadata a stamped WebP should carry: the original's colour
	 * profile, its EXIF with orientation 1 and no thumbnail, and its XMP with
	 * orientation 1 and the marker (a new XMP packet when it had none).
	 *
	 * @param string $path  Original WebP.
	 * @param string $style Style slug, for the marker.
	 * @param string $stamp ID of the stamp, for the marker.
	 * @return array<string, string> Payloads keyed by chunk id.
	 */
	public static function webp_stamp_metadata( $path, $style, $stamp ) {
		$meta = self::webp_metadata( $path );
		if ( isset( $meta['EXIF'] ) ) {
			// The spec wants bare TIFF; some writers put the JPEG "Exif" prefix first.
			$meta['EXIF'] = 0 === strpos( $meta['EXIF'], "Exif\0\0" )
				? "Exif\0\0" . self::patch_tiff( substr( $meta['EXIF'], 6 ) )
				: self::patch_tiff( $meta['EXIF'] );
		}
		$meta['XMP '] = self::xmp_with_marker( isset( $meta['XMP '] ) ? self::patch_xmp( $meta['XMP '] ) : '', $style, $stamp );
		return $meta;
	}

	/**
	 * Adds the marker to an XMP packet as a property in its own namespace,
	 * or builds a packet that holds only the marker.
	 *
	 * @param string $xmp   XMP packet (bare, no JPEG namespace prefix), or ''.
	 * @param string $style Style slug.
	 * @param string $stamp ID of the stamp.
	 * @return string
	 */
	public static function xmp_with_marker( $xmp, $style, $stamp ) {
		$value = esc_attr( self::marker_text( $style, $stamp ) );
		// An earlier marker goes: the first one in the file counts.
		$mine = self::MARKER . ':[0-9]+:[a-z]+:[0-9a-f]+';
		$xmp  = (string) preg_replace( '#<([A-Za-z_][\w.-]*):Description \1:about="" xmlns:smp="[^"]*" smp:Stamp="' . $mine . '"/>|<!-- ' . $mine . ' -->#', '', $xmp );
		if ( preg_match_all( '#</([A-Za-z_][\w.-]*):RDF\s*>#', $xmp, $m, PREG_OFFSET_CAPTURE ) ) {
			$last   = count( $m[0] ) - 1;
			$prefix = $m[1][ $last ][0];
			$desc   = '<' . $prefix . ':Description ' . $prefix . ':about="" xmlns:smp="' . self::XMP_NS . '" smp:Stamp="' . $value . '"/>';
			return substr_replace( $xmp, $desc, $m[0][ $last ][1], 0 );
		}
		if ( '' !== trim( $xmp ) ) {
			// Not a packet this helper can extend: an XML comment after it
			// still marks the file and keeps the packet as it was.
			return $xmp . '<!-- ' . $value . ' -->';
		}
		return '<?xpacket begin="' . "\xEF\xBB\xBF" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>'
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:smp="' . self::XMP_NS . '" smp:Stamp="' . $value . '"/>'
			. '</rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
	}

	/**
	 * Rebuilds a WebP written by GD into the extended format, so it carries
	 * the metadata chunks: VP8X, ICCP, the image data (ALPH, VP8 or VP8L),
	 * EXIF, XMP, in the order the WebP container spec asks for.
	 *
	 * @param string $webp WebP bytes from GD.
	 * @param array  $meta Payloads keyed by chunk id ('ICCP', 'EXIF', 'XMP ').
	 * @param int    $w    Canvas width.
	 * @param int    $h    Canvas height.
	 * @return string '' when GD's output is not a still WebP.
	 */
	public static function webp_container( $webp, array $meta, $w, $h ) {
		$size = strlen( $webp );
		if ( ! self::is_webp_header( $webp ) || $w < 1 || $h < 1 || $w > 16777216 || $h > 16777216 ) {
			return '';
		}
		$image = '';
		$alpha = false;
		$pos   = 12;
		while ( $pos + 8 <= $size ) {
			$id     = substr( $webp, $pos, 4 );
			$length = unpack( 'V', substr( $webp, $pos + 4, 4 ) );
			$length = (int) $length[1];
			if ( $length < 0 || $pos + 8 + $length > $size ) {
				return '';
			}
			$whole = substr( $webp, $pos, 8 + $length + ( $length & 1 ) );
			if ( 'ALPH' === $id ) {
				$alpha  = true;
				$image .= $whole;
			} elseif ( 'VP8 ' === $id ) {
				$image .= $whole;
			} elseif ( 'VP8L' === $id ) {
				// Lossless header: 0x2F, then 14 + 14 bits of size, then the alpha bit.
				$bits   = $length >= 5 ? unpack( 'V', substr( $webp, $pos + 9, 4 ) ) : array( 1 => 0 );
				$alpha  = $alpha || 1 === ( ( (int) $bits[1] >> 28 ) & 1 );
				$image .= $whole;
			} elseif ( 'ANIM' === $id || 'ANMF' === $id ) {
				return '';
			}
			$pos += 8 + $length + ( $length & 1 );
		}
		if ( '' === $image ) {
			return '';
		}
		$chunk = static function ( $id, $payload ) {
			$length = strlen( $payload );
			return $id . pack( 'V', $length ) . $payload . ( $length & 1 ? "\0" : '' );
		};
		$flags = ( $alpha ? 0x10 : 0 );
		$out   = '';
		if ( ! empty( $meta['ICCP'] ) ) {
			$flags |= 0x20;
			$out   .= $chunk( 'ICCP', $meta['ICCP'] );
		}
		$out .= $image;
		if ( ! empty( $meta['EXIF'] ) ) {
			$flags |= 0x08;
			$out   .= $chunk( 'EXIF', $meta['EXIF'] );
		}
		if ( ! empty( $meta['XMP '] ) ) {
			$flags |= 0x04;
			$out   .= $chunk( 'XMP ', $meta['XMP '] );
		}
		$vp8x = chr( $flags ) . "\0\0\0" . substr( pack( 'V', $w - 1 ), 0, 3 ) . substr( pack( 'V', $h - 1 ), 0, 3 );
		$out  = $chunk( 'VP8X', $vp8x ) . $out;
		return 'RIFF' . pack( 'V', 4 + strlen( $out ) ) . 'WEBP' . $out;
	}

	/**
	 * Number of colour components of a JPEG (1 grey, 3 colour, 4 CMYK), from
	 * its frame header, or 0 when unknown.
	 *
	 * @param string $path File path.
	 * @return int
	 */
	public static function components( $path ) {
		$segments = self::segments( self::head( $path, 524288 ) );
		if ( ! $segments ) {
			return 0;
		}
		foreach ( $segments as $segment ) {
			$m = $segment['marker'];
			if ( $m >= 0xC0 && $m <= 0xCF && 0xC4 !== $m && 0xC8 !== $m && 0xCC !== $m && strlen( $segment['payload'] ) >= 6 ) {
				return ord( $segment['payload'][5] );
			}
		}
		return 0;
	}

	/**
	 * Puts metadata segments into a JPEG produced by GD.
	 *
	 * @param string   $jpeg     JPEG bytes from GD.
	 * @param string[] $segments Raw segments to insert after SOI.
	 * @return string
	 */
	public static function splice( $jpeg, array $segments ) {
		if ( "\xFF\xD8" !== substr( $jpeg, 0, 2 ) ) {
			return $jpeg;
		}
		$rest     = substr( $jpeg, 2 );
		$exif     = array();
		$others   = array();
		$existing = self::segments( $jpeg );
		foreach ( $segments as $segment ) {
			if ( "\xFF\xE1" === substr( $segment, 0, 2 ) && "Exif\0\0" === substr( $segment, 4, 6 ) ) {
				$exif[] = $segment;
			} else {
				$others[] = $segment;
			}
		}
		// GD starts with a JFIF APP0. EXIF readers accept APP1 after it, but
		// the EXIF spec wants APP1 first, so drop JFIF when EXIF is present.
		if ( $exif && $existing && 0xE0 === $existing[0]['marker'] && 0 === strpos( $existing[0]['payload'], "JFIF\0" ) ) {
			$rest = substr( $jpeg, 2 + $existing[0]['length'] );
		}
		return "\xFF\xD8" . implode( '', $exif ) . implode( '', $others ) . $rest;
	}

	/**
	 * Reads the EXIF orientation (1-8) from a JPEG or WebP, 1 when absent.
	 *
	 * @param string $path File path.
	 * @return int
	 */
	public static function orientation( $path ) {
		if ( self::is_webp_header( self::head( $path, 12 ) ) ) {
			$meta = self::webp_metadata( $path );
			if ( empty( $meta['EXIF'] ) ) {
				return 1;
			}
			$tiff  = 0 === strpos( $meta['EXIF'], "Exif\0\0" ) ? substr( $meta['EXIF'], 6 ) : $meta['EXIF'];
			$value = self::tiff_orientation( $tiff );
			return ( $value >= 1 && $value <= 8 ) ? $value : 1;
		}
		$segments = self::segments( self::head( $path ) );
		if ( ! $segments ) {
			return 1;
		}
		foreach ( $segments as $segment ) {
			if ( 0xE1 === $segment['marker'] && 0 === strpos( $segment['payload'], "Exif\0\0" ) ) {
				$value = self::tiff_orientation( substr( $segment['payload'], 6 ) );
				return ( $value >= 1 && $value <= 8 ) ? $value : 1;
			}
		}
		return 1;
	}

	/**
	 * Reads orientation from a TIFF (EXIF) block.
	 *
	 * @param string $tiff TIFF bytes.
	 * @return int 0 when not found.
	 */
	public static function tiff_orientation( $tiff ) {
		$reader = self::tiff_reader( $tiff );
		if ( ! $reader ) {
			return 0;
		}
		$entry = self::find_entry( $tiff, $reader, $reader['ifd0'], 0x0112 );
		return $entry ? $reader['u16']( $entry + 8 ) : 0;
	}

	/**
	 * Sets orientation to 1 in a TIFF (EXIF) block, swaps the stored pixel
	 * dimensions when the image was turned a quarter, and unlinks the
	 * embedded thumbnail (IFD1): it would be a small clean copy of the photo.
	 *
	 * @param string $tiff TIFF bytes.
	 * @return string
	 */
	public static function patch_tiff( $tiff ) {
		$reader = self::tiff_reader( $tiff );
		if ( ! $reader ) {
			return $tiff;
		}
		$le    = $reader['le'];
		$ifd0  = $reader['ifd0'];
		$entry = self::find_entry( $tiff, $reader, $ifd0, 0x0112 );
		$turn  = false;
		if ( $entry ) {
			$value = $reader['u16']( $entry + 8 );
			$turn  = $value >= 5 && $value <= 8;
			$tiff  = substr_replace( $tiff, $le ? "\x01\x00" : "\x00\x01", $entry + 8, 2 );
		}

		// Unlink IFD1 (thumbnail).
		$count = $reader['u16']( $ifd0 );
		$next  = $ifd0 + 2 + 12 * $count;
		if ( $next + 4 <= strlen( $tiff ) ) {
			$tiff = substr_replace( $tiff, "\0\0\0\0", $next, 4 );
		}

		if ( $turn ) {
			$exif_ifd = self::find_entry( $tiff, $reader, $ifd0, 0x8769 );
			if ( $exif_ifd ) {
				$offset = $reader['u32']( $exif_ifd + 8 );
				$w      = self::find_entry( $tiff, $reader, $offset, 0xA002 );
				$h      = self::find_entry( $tiff, $reader, $offset, 0xA003 );
				if ( $w && $h ) {
					$w_raw = substr( $tiff, $w + 2, 10 );
					$h_raw = substr( $tiff, $h + 2, 10 );
					$tiff  = substr_replace( $tiff, $h_raw, $w + 2, 10 );
					$tiff  = substr_replace( $tiff, $w_raw, $h + 2, 10 );
				}
			}
		}
		return $tiff;
	}

	/**
	 * Sets tiff:Orientation to 1 inside an XMP packet.
	 *
	 * @param string $xmp XMP segment payload.
	 * @return string
	 */
	public static function patch_xmp( $xmp ) {
		$xmp = preg_replace( '/tiff:Orientation="\d"/', 'tiff:Orientation="1"', $xmp );
		return preg_replace( '#<tiff:Orientation>\d</tiff:Orientation>#', '<tiff:Orientation>1</tiff:Orientation>', $xmp );
	}

	/**
	 * Returns readers for a TIFF block, or false when invalid.
	 *
	 * @param string $tiff TIFF bytes.
	 * @return array|false
	 */
	private static function tiff_reader( $tiff ) {
		$size  = strlen( $tiff );
		$order = substr( $tiff, 0, 2 );
		if ( $size < 8 || ( 'II' !== $order && 'MM' !== $order ) ) {
			return false;
		}
		$le   = 'II' === $order;
		$u16  = static function ( $at ) use ( $tiff, $le, $size ) {
			if ( $at < 0 || $at + 2 > $size ) {
				return 0;
			}
			$v = unpack( $le ? 'v' : 'n', substr( $tiff, $at, 2 ) );
			return (int) $v[1];
		};
		$u32  = static function ( $at ) use ( $tiff, $le, $size ) {
			if ( $at < 0 || $at + 4 > $size ) {
				return 0;
			}
			$v = unpack( $le ? 'V' : 'N', substr( $tiff, $at, 4 ) );
			return (int) $v[1];
		};
		$ifd0 = $u32( 4 );
		if ( $ifd0 < 8 || $ifd0 + 2 > $size ) {
			return false;
		}
		return array(
			'le'   => $le,
			'u16'  => $u16,
			'u32'  => $u32,
			'ifd0' => $ifd0,
		);
	}

	/**
	 * Finds an IFD entry and returns its offset, or 0.
	 *
	 * @param string $tiff   TIFF bytes.
	 * @param array  $reader Reader from tiff_reader().
	 * @param int    $ifd    IFD offset.
	 * @param int    $tag    Tag number.
	 * @return int
	 */
	private static function find_entry( $tiff, $reader, $ifd, $tag ) {
		$count = $reader['u16']( $ifd );
		if ( $count > 1000 ) {
			return 0;
		}
		for ( $i = 0; $i < $count; $i++ ) {
			$at = $ifd + 2 + 12 * $i;
			if ( $at + 12 > strlen( $tiff ) ) {
				return 0;
			}
			if ( $reader['u16']( $at ) === $tag ) {
				return $at;
			}
		}
		return 0;
	}

	/**
	 * Estimates the JPEG quality (1-100) from the luminance quantisation
	 * table, using the libjpeg scaling formula. Works for any encoder that
	 * scales the standard tables (cameras, phones, libjpeg, mozjpeg).
	 *
	 * @param string $path JPEG path.
	 * @return int 0 when unknown.
	 */
	public static function estimate_quality( $path ) {
		$segments = self::segments( self::head( $path ) );
		if ( ! $segments ) {
			return 0;
		}
		$standard = array(
			16,
			11,
			10,
			16,
			24,
			40,
			51,
			61,
			12,
			12,
			14,
			19,
			26,
			58,
			60,
			55,
			14,
			13,
			16,
			24,
			40,
			57,
			69,
			56,
			14,
			17,
			22,
			29,
			51,
			87,
			80,
			62,
			18,
			22,
			37,
			56,
			68,
			109,
			103,
			77,
			24,
			35,
			55,
			64,
			81,
			104,
			113,
			92,
			49,
			64,
			78,
			87,
			103,
			121,
			120,
			101,
			72,
			92,
			95,
			98,
			112,
			100,
			103,
			99,
		);
		foreach ( $segments as $segment ) {
			if ( 0xDB !== $segment['marker'] ) {
				continue;
			}
			$payload = $segment['payload'];
			$pos     = 0;
			$len     = strlen( $payload );
			while ( $pos < $len ) {
				$info      = ord( $payload[ $pos ] );
				$precision = $info >> 4;
				$id        = $info & 0x0F;
				$step      = $precision ? 2 : 1;
				if ( $pos + 1 + 64 * $step > $len ) {
					break;
				}
				if ( 0 === $id ) {
					$sum_q = 0;
					for ( $i = 0; $i < 64; $i++ ) {
						$at     = $pos + 1 + $i * $step;
						$sum_q += $precision ? ( ord( $payload[ $at ] ) << 8 ) | ord( $payload[ $at + 1 ] ) : ord( $payload[ $at ] );
					}
					// Tables are stored in zigzag order, but the sum does not care.
					$scale = 100 * $sum_q / array_sum( $standard );
					if ( $scale <= 0 ) {
						return 100;
					}
					$quality = $scale <= 100 ? ( 200 - $scale ) / 2 : 5000 / $scale;
					return (int) max( 1, min( 100, round( $quality ) ) );
				}
				$pos += 1 + 64 * $step;
			}
		}
		return 0;
	}
}
