<?php
/**
 * EXIF/TIFF helpers for metadata sanitization.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer\Metadata;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Parses and edits TIFF structures embedded in EXIF.
 *
 * @since 1.4.0
 */
class Sanitizer_Exif {

	/**
	 * Extract a TIFF block from a JPEG EXIF segment, PNG eXIf chunk, or WebP EXIF chunk.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload Raw EXIF container bytes.
	 * @return string|null TIFF bytes or null when unrecognized.
	 */
	public static function tiff_from_exif_payload( string $payload ): ?string {
		if ( strlen( $payload ) >= 6 && "Exif\0\0" === substr( $payload, 0, 6 ) ) {
			return substr( $payload, 6 );
		}

		if ( strlen( $payload ) < 8 ) {
			return null;
		}

		if ( ! is_wp_error( self::tiff_endian( $payload ) ) ) {
			return $payload;
		}

		return null;
	}

	/**
	 * Re-wrap TIFF bytes using the same container as the original EXIF payload.
	 *
	 * @since 1.4.0
	 *
	 * @param string $original Original EXIF or eXIf bytes.
	 * @param string $tiff     TIFF block.
	 * @return string
	 */
	public static function rebuild_exif_payload( string $original, string $tiff ): string {
		if ( strlen( $original ) >= 6 && "Exif\0\0" === substr( $original, 0, 6 ) ) {
			return "Exif\0\0" . $tiff;
		}

		return $tiff;
	}

	/**
	 * Strip GPS from a TIFF payload that follows an Exif header.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff Full TIFF block (II/MM header through end).
	 * @return string|\WP_Error Updated TIFF or error when malformed.
	 */
	public static function strip_gps( string $tiff ) {
		$ends = self::tiff_endian( $tiff );
		if ( is_wp_error( $ends ) ) {
			return $ends;
		}

		list( $short, $long ) = $ends;
		$ifd0                 = unpack( $long . 'offset', substr( $tiff, 4, 4 ) );
		if ( ! $ifd0 || (int) $ifd0['offset'] < 8 ) {
			return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		return self::strip_gps_ifd( $tiff, (int) $ifd0['offset'], $short, $long, true );
	}

	/**
	 * Build a minimal TIFF block carrying only orientation, when needed.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff Full TIFF block.
	 * @return string Empty when orientation is normal or absent.
	 */
	public static function orientation_only_tiff( string $tiff ): string {
		$orientation = self::read_orientation( $tiff );
		if ( null === $orientation || $orientation < 2 || $orientation > 8 ) {
			return '';
		}

		return 'MM' . "\0\x2a\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0" . chr( $orientation ) . "\0\0\0\0\0\0";
	}

	/**
	 * Read orientation from a TIFF block.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff TIFF bytes.
	 * @return int|null Orientation tag value or null when unreadable.
	 */
	public static function read_orientation( string $tiff ): ?int {
		if ( strlen( $tiff ) < 8 ) {
			return null;
		}

		$ends = self::tiff_endian( $tiff );
		if ( is_wp_error( $ends ) ) {
			return null;
		}

		list( $short, $long ) = $ends;
		$ifd0                 = unpack( $long . 'offset', substr( $tiff, 4, 4 ) );
		if ( ! $ifd0 ) {
			return null;
		}

		return self::read_orientation_ifd( $tiff, (int) $ifd0['offset'], $short, $long, 0 );
	}

	/**
	 * Resolve endian pack codes for a TIFF block.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff TIFF bytes.
	 * @return array{0:string,1:string}|\WP_Error
	 */
	private static function tiff_endian( string $tiff ) {
		if ( strlen( $tiff ) < 8 ) {
			return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$endian = substr( $tiff, 0, 2 );
		if ( 'II' === $endian ) {
			return array( 'v', 'V' );
		}
		if ( 'MM' === $endian ) {
			return array( 'n', 'N' );
		}

		return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
	}

	/**
	 * Strip GPS from one IFD chain, including IFD1 thumbnails.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff   Mutable TIFF bytes.
	 * @param int    $offset IFD offset.
	 * @param string $short  Endian pack for short.
	 * @param string $long   Endian pack for long.
	 * @param bool   $root   Whether this is IFD0.
	 * @return string|\WP_Error
	 */
	private static function strip_gps_ifd( string $tiff, int $offset, string $short, string $long, bool $root ) {
		$length = strlen( $tiff );
		if ( $offset + 2 > $length ) {
			return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$count = unpack( $short . 'c', substr( $tiff, $offset, 2 ) );
		if ( ! $count ) {
			return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$entries   = (int) $count['c'];
		$start     = $offset + 2;
		$thumb_off = 0;
		$thumb_len = 0;

		if ( $start + $entries * 12 + ( $root ? 4 : 0 ) > $length ) {
			return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		for ( $i = 0; $i < $entries; $i++ ) {
			$entry = $start + $i * 12;
			$raw   = substr( $tiff, $entry, 12 );
			$tag   = unpack( $short . 'tag', substr( $raw, 0, 2 ) );
			if ( ! $tag ) {
				return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$tag_id = (int) $tag['tag'];
			if ( 0x8825 === $tag_id ) {
				$gps  = unpack( $long . 'off', substr( $raw, 8, 4 ) );
				$tiff = self::remove_ifd_entry( $tiff, $start, $i, $entries, $short );
				--$entries;
				--$i;
				if ( $gps && (int) $gps['off'] >= 8 ) {
					$zeroed = self::zero_gps_ifd( $tiff, (int) $gps['off'], $short, $long );
					if ( is_wp_error( $zeroed ) ) {
						return $zeroed;
					}
					$tiff = $zeroed;
				}
				continue;
			}

			if ( 0x0201 === $tag_id ) {
				$val = unpack( $long . 'v', substr( $raw, 8, 4 ) );
				if ( $val ) {
					$thumb_off = (int) $val['v'];
				}
			}
			if ( 0x0202 === $tag_id ) {
				$val = unpack( $long . 'v', substr( $raw, 8, 4 ) );
				if ( $val ) {
					$thumb_len = (int) $val['v'];
				}
			}
		}

		$next_ifd = 0;
		if ( $root ) {
			$next     = unpack( $long . 'next', substr( $tiff, $start + $entries * 12, 4 ) );
			$next_ifd = $next ? (int) $next['next'] : 0;
		}

		if ( $thumb_off > 0 && $thumb_len > 0 ) {
			$cleaned = self::sanitize_embedded_jpeg( $tiff, $thumb_off, $thumb_len );
			if ( is_wp_error( $cleaned ) ) {
				return $cleaned;
			}
			$tiff = $cleaned;
		}

		if ( $next_ifd > 0 ) {
			return self::strip_gps_ifd( $tiff, $next_ifd, $short, $long, false );
		}

		return $tiff;
	}

	/**
	 * Sanitize GPS inside an embedded JPEG thumbnail.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff      TIFF block.
	 * @param int    $thumb_off Thumbnail offset inside the TIFF.
	 * @param int    $thumb_len Thumbnail length.
	 * @return string|\WP_Error
	 */
	private static function sanitize_embedded_jpeg( string $tiff, int $thumb_off, int $thumb_len ) {
		$length = strlen( $tiff );
		if ( $thumb_off < 0 || $thumb_len <= 0 || $thumb_off + $thumb_len > $length ) {
			return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$thumb = substr( $tiff, $thumb_off, $thumb_len );
		if ( "\xff\xd8" !== substr( $thumb, 0, 2 ) ) {
			return $tiff;
		}

		$logical = self::jpeg_through_primary_eoi( $thumb );
		$cleaned = Sanitizer::sanitize( $logical, 'location' );
		if ( is_wp_error( $cleaned ) ) {
			return $cleaned;
		}

		if ( strlen( $cleaned ) > $thumb_len ) {
			return self::clear_thumbnail_tags( $tiff, $thumb_off, $thumb_len );
		}

		$padded = str_pad( $cleaned, $thumb_len, "\0" );
		if ( $padded === $thumb ) {
			return $tiff;
		}

		return substr_replace( $tiff, $padded, $thumb_off, $thumb_len );
	}

	/**
	 * Truncate a JPEG blob at the primary EOI marker.
	 *
	 * @since 1.4.0
	 *
	 * @param string $jpeg JPEG bytes.
	 * @return string
	 */
	private static function jpeg_through_primary_eoi( string $jpeg ): string {
		$length = strlen( $jpeg );
		$offset = 2;

		while ( $offset + 1 < $length ) {
			if ( "\xff" !== $jpeg[ $offset ] ) {
				++$offset;
				continue;
			}
			while ( $offset + 1 < $length && "\xff" === $jpeg[ $offset ] && "\xff" === $jpeg[ $offset + 1 ] ) {
				++$offset;
			}
			$marker = ord( $jpeg[ $offset + 1 ] );
			if ( 0xd9 === $marker ) {
				return substr( $jpeg, 0, $offset + 2 );
			}
			if ( 0xda === $marker ) {
				$size = ( ord( $jpeg[ $offset + 2 ] ) << 8 ) + ord( $jpeg[ $offset + 3 ] );
				$end  = Sanitizer_Jpeg::find_entropy_end( $jpeg, $offset + 2 + $size );
				if ( is_wp_error( $end ) ) {
					return $jpeg;
				}
				if ( "\xff\xd9" === substr( $jpeg, $end - 2, 2 ) ) {
					return substr( $jpeg, 0, $end );
				}
				$offset = $end;
				continue;
			}
			if ( $offset + 4 > $length ) {
				return $jpeg;
			}
			$size    = ( ord( $jpeg[ $offset + 2 ] ) << 8 ) + ord( $jpeg[ $offset + 3 ] );
			$offset += $size + 2;
		}

		return $jpeg;
	}

	/**
	 * Zero thumbnail offset/length tags and embedded bytes.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff      TIFF block.
	 * @param int    $thumb_off Offset of embedded thumbnail.
	 * @param int    $thumb_len Length of embedded thumbnail.
	 * @return string
	 */
	private static function clear_thumbnail_tags( string $tiff, int $thumb_off, int $thumb_len ): string {
		$length = strlen( $tiff );
		$ends   = self::tiff_endian( $tiff );
		if ( is_wp_error( $ends ) ) {
			return $tiff;
		}

		list( $short, $long ) = $ends;
		$ifd0                 = unpack( $long . 'offset', substr( $tiff, 4, 4 ) );
		if ( ! $ifd0 ) {
			return $tiff;
		}

		$tiff = self::zero_ifd_thumb_tags( $tiff, (int) $ifd0['offset'], $short, 0 );
		if ( $thumb_len > 0 && $thumb_off + $thumb_len <= $length ) {
			$tiff = substr_replace( $tiff, str_repeat( "\0", $thumb_len ), $thumb_off, $thumb_len );
		}

		return $tiff;
	}

	/**
	 * Zero compression tags pointing at an IFD1 thumbnail.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff   TIFF bytes.
	 * @param int    $offset IFD offset.
	 * @param string $short  Short pack code.
	 * @param int    $depth  Recursion guard.
	 * @return string
	 */
	private static function zero_ifd_thumb_tags( string $tiff, int $offset, string $short, int $depth ): string {
		if ( $depth > 4 || $offset + 2 > strlen( $tiff ) ) {
			return $tiff;
		}

		$ends = self::tiff_endian( $tiff );
		if ( is_wp_error( $ends ) ) {
			return $tiff;
		}
		list( , $long ) = $ends;

		$count = unpack( $short . 'c', substr( $tiff, $offset, 2 ) );
		if ( ! $count ) {
			return $tiff;
		}

		$entries = (int) $count['c'];
		$start   = $offset + 2;
		for ( $i = 0; $i < $entries; $i++ ) {
			$entry = $start + $i * 12;
			$tag   = unpack( $short . 'tag', substr( $tiff, $entry, 2 ) );
			if ( ! $tag ) {
				continue;
			}
			$tag_id = (int) $tag['tag'];
			if ( 0x0201 === $tag_id || 0x0202 === $tag_id ) {
				$tiff = self::remove_ifd_entry( $tiff, $start, $i, $entries, $short );
				--$entries;
				--$i;
			}
		}

		if ( 0 === $depth ) {
			$next = unpack( $long . 'next', substr( $tiff, $start + $entries * 12, 4 ) );
			if ( $next && (int) $next['next'] > 0 ) {
				$tiff = self::zero_ifd_thumb_tags( $tiff, (int) $next['next'], $short, $depth + 1 );
			}
		}

		return $tiff;
	}

	/**
	 * Remove one IFD entry, closing the gap so readers see no empty tag.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff    TIFF bytes.
	 * @param int    $start   Offset of the first entry.
	 * @param int    $index   Entry to remove.
	 * @param int    $entries Current entry count.
	 * @param string $short   Short pack code.
	 * @return string
	 */
	private static function remove_ifd_entry( string $tiff, int $start, int $index, int $entries, string $short ): string {
		$entry = $start + $index * 12;
		$end   = min( strlen( $tiff ), $start + $entries * 12 + 4 );
		$rest  = substr( $tiff, $entry + 12, $end - $entry - 12 );
		$tiff  = substr_replace( $tiff, $rest . str_repeat( "\0", 12 ), $entry, $end - $entry );

		return substr_replace( $tiff, pack( $short, $entries - 1 ), $start - 2, 2 );
	}

	/**
	 * Zero a GPS IFD and values it points at without shrinking the TIFF.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff   TIFF bytes.
	 * @param int    $offset GPS IFD offset.
	 * @param string $short  Short pack.
	 * @param string $long   Long pack.
	 * @return string|\WP_Error
	 */
	private static function zero_gps_ifd( string $tiff, int $offset, string $short, string $long ) {
		$length = strlen( $tiff );
		if ( $offset + 2 > $length ) {
			return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$count = unpack( $short . 'c', substr( $tiff, $offset, 2 ) );
		if ( ! $count ) {
			return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$entries = (int) $count['c'];
		$start   = $offset + 2;
		if ( $start + $entries * 12 > $length ) {
			return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$tiff = substr_replace( $tiff, "\0\0", $offset, 2 );

		for ( $i = 0; $i < $entries; $i++ ) {
			$entry = $start + $i * 12;
			$type  = unpack( $short . 'typ', substr( $tiff, $entry + 2, 2 ) );
			$cnt   = unpack( $long . 'c', substr( $tiff, $entry + 4, 4 ) );
			if ( ! $type || ! $cnt ) {
				return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$type_id   = (int) $type['typ'];
			$count_val = (int) $cnt['c'];
			$value_off = unpack( $long . 'v', substr( $tiff, $entry + 8, 4 ) );
			$inline    = $entry + 8;
			$unit      = self::type_size( $type_id );
			if ( $unit <= 0 ) {
				return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}
			$bytes = $unit * $count_val;

			if ( $bytes > 4 && $value_off && (int) $value_off['v'] > 0 ) {
				$data_off = (int) $value_off['v'];
				if ( $data_off + $bytes > $length ) {
					return new \WP_Error( 'wzio_metadata_exif', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
				}
				$tiff = substr_replace( $tiff, str_repeat( "\0", $bytes ), $data_off, $bytes );
			} elseif ( $bytes > 0 && $bytes <= 4 ) {
				$tiff = substr_replace( $tiff, str_repeat( "\0", $bytes ), $inline, $bytes );
			}

			$tiff = substr_replace( $tiff, str_repeat( "\0", 12 ), $entry, 12 );
		}

		return $tiff;
	}

	/**
	 * Bytes per TIFF field type.
	 *
	 * @since 1.4.0
	 *
	 * @param int $type_id TIFF type id.
	 * @return int
	 */
	private static function type_size( int $type_id ): int {
		$sizes = array(
			1  => 1,
			2  => 1,
			3  => 2,
			4  => 4,
			5  => 8,
			6  => 1,
			7  => 1,
			8  => 2,
			9  => 4,
			10 => 8,
			11 => 4,
			12 => 8,
		);

		if ( ! isset( $sizes[ $type_id ] ) ) {
			return 0;
		}

		return $sizes[ $type_id ];
	}

	/**
	 * Walk IFDs for orientation.
	 *
	 * @since 1.4.0
	 *
	 * @param string $tiff   TIFF bytes.
	 * @param int    $offset IFD offset.
	 * @param string $short  Short pack.
	 * @param string $long   Long pack.
	 * @param int    $depth  Recursion guard.
	 * @return int|null
	 */
	private static function read_orientation_ifd( string $tiff, int $offset, string $short, string $long, int $depth ): ?int {
		if ( $depth > 4 || $offset + 2 > strlen( $tiff ) ) {
			return null;
		}

		$count = unpack( $short . 'c', substr( $tiff, $offset, 2 ) );
		if ( ! $count ) {
			return null;
		}

		$entries = (int) $count['c'];
		$start   = $offset + 2;
		if ( $start + $entries * 12 + 4 > strlen( $tiff ) ) {
			return null;
		}

		for ( $i = 0; $i < $entries; $i++ ) {
			$entry = $start + $i * 12;
			$tag   = unpack( $short . 'tag', substr( $tiff, $entry, 2 ) );
			if ( $tag && 0x0112 === (int) $tag['tag'] ) {
				$value = unpack( $short . 'v', substr( $tiff, $entry + 8, 2 ) );
				return $value ? (int) $value['v'] : null;
			}
		}

		return null;
	}
}
