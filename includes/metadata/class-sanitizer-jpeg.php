<?php
/**
 * JPEG metadata sanitization.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer\Metadata;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Byte-level JPEG metadata editing.
 *
 * @since 1.4.0
 */
class Sanitizer_Jpeg {

	/**
	 * Location IPTC dataset numbers to clear.
	 *
	 * @since 1.4.0
	 * @var array<int, int>
	 */
	private const IPTC_LOCATION_DATASETS = array( 26, 27, 90, 92, 95, 100, 101 );

	/**
	 * Sanitize JPEG bytes.
	 *
	 * @since 1.4.0
	 *
	 * @param string $input Image bytes.
	 * @param string $mode  keep, location or all.
	 * @return string|\WP_Error
	 */
	public static function sanitize( string $input, string $mode ) {
		if ( substr( $input, 0, 2 ) !== "\xff\xd8" ) {
			return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		if ( 'keep' === $mode ) {
			return $input;
		}

		$extended = 'location' === $mode ? self::rewrite_extended_xmp( $input ) : array();
		if ( is_wp_error( $extended ) ) {
			return $extended;
		}

		$segments = array();
		$offset   = 2;
		$length   = strlen( $input );
		$has_sos  = false;
		$has_eoi  = false;

		while ( $offset < $length ) {
			if ( "\xff" !== $input[ $offset ] ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			while ( $offset + 1 < $length && "\xff" === $input[ $offset ] && "\xff" === $input[ $offset + 1 ] ) {
				++$offset;
			}

			if ( $offset + 1 >= $length ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$marker = ord( $input[ $offset + 1 ] );
			if ( 0xd9 === $marker ) {
				$segments[] = substr( $input, $offset, 2 );
				$offset    += 2;
				$has_eoi    = true;
				break;
			}

			if ( 0xda === $marker ) {
				$has_sos = true;
				if ( $offset + 4 > $length ) {
					return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
				}
				$size = ( ord( $input[ $offset + 2 ] ) << 8 ) + ord( $input[ $offset + 3 ] );
				if ( $size < 2 || $offset + $size + 2 > $length ) {
					return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
				}
				$end = self::find_entropy_end( $input, $offset + 2 + $size );
				if ( is_wp_error( $end ) ) {
					return $end;
				}
				$entropy    = substr( $input, $offset, $end - $offset );
				$segments[] = $entropy;
				$offset     = $end;
				if ( $end >= 2 && "\xff\xd9" === substr( $input, $end - 2, 2 ) ) {
					$has_eoi = true;
					break;
				}
				continue;
			}

			if ( $offset + 4 > $length ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$size = ( ord( $input[ $offset + 2 ] ) << 8 ) + ord( $input[ $offset + 3 ] );
			if ( $size < 2 || $offset + $size + 2 > $length ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$segment = substr( $input, $offset, $size + 2 );
			$payload = substr( $segment, 4 );

			if ( 'all' === $mode ) {
				$keep = self::segment_kept_in_all( $marker, $payload ) || ( ( $marker < 0xe0 || $marker > 0xef ) && 0xfe !== $marker );
				if ( $keep ) {
					if ( 0xe1 === $marker && "Exif\0\0" === substr( $payload, 0, 6 ) ) {
						$segment = self::reduce_exif_segment( $segment, 'all' );
						if ( is_wp_error( $segment ) ) {
							return $segment;
						}
						if ( '' !== $segment ) {
							$segments[] = $segment;
						}
					} elseif ( '' !== $segment ) {
						$segments[] = $segment;
					}
				}
			} else {
				if ( 0xe1 === $marker && Sanitizer_Xmp::is_extension_segment( $payload ) ) {
					$guid = substr( $payload, 35, 32 );
					if ( isset( $extended[ $guid ] ) ) {
						$segments[]                    = $extended[ $guid ]['segments'];
						$extended[ $guid ]['segments'] = '';
						$offset                       += $size + 2;
						continue;
					}
				}

				if ( self::is_mpf_app2( $marker, $payload ) ) {
					$offset += $size + 2;
					continue;
				}

				if ( 0xed === $marker && 0 === strpos( $payload, "Photoshop 3.0\0" ) ) {
					$body = $payload;
					$next = $offset + $size + 2;
					while ( $next + 4 <= $length && "\xff\xed" === substr( $input, $next, 2 ) ) {
						$next_size = unpack( 'n', substr( $input, $next + 2, 2 ) )[1];
						if ( $next_size < 2 || $next + $next_size + 2 > $length ) {
							return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
						}
						$part   = (string) substr( $input, $next + 4, $next_size - 2 );
						$prefix = "Photoshop 3.0\0";
						if ( 0 === strpos( $part, 'Adobe_' ) ) {
							break;
						}
						$body .= 0 === strpos( $part, $prefix ) ? substr( $part, strlen( $prefix ) ) : $part;
						$next += $next_size + 2;
					}
					$edited = self::strip_iptc_location( "\xff\xed\0\0" . $body );
					$offset = $next;
					if ( is_wp_error( $edited ) ) {
						return $edited;
					}
					$segments[] = $edited;
					continue;
				}

				$edited = self::edit_location_segment( $marker, $segment );
				if ( is_wp_error( $edited ) ) {
					return $edited;
				}
				if ( 0xe1 === $marker ) {
					foreach ( $extended as $old_guid => $replacement ) {
						$edited = str_replace( $old_guid, $replacement['guid'], $edited );
					}
				}
				$segments[] = $edited;
			}

			$offset += $size + 2;
		}

		if ( ! $has_sos || ! $has_eoi ) {
			return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		return "\xff\xd8" . implode( '', $segments );
	}

	/**
	 * Whether a marker is kept in full-removal mode.
	 *
	 * @since 1.4.0
	 *
	 * @param int    $marker  JPEG marker byte.
	 * @param string $payload Segment payload.
	 * @return bool
	 */
	private static function segment_kept_in_all( int $marker, string $payload ): bool {
		if ( 0xe0 === $marker ) {
			return strlen( $payload ) >= 5 && 'JFIF' === substr( $payload, 0, 4 ) && "\0" === $payload[4];
		}
		if ( 0xe2 === $marker ) {
			return 'ICC_PROFILE' === substr( $payload, 0, 11 ) && ! self::is_mpf_app2( $marker, $payload );
		}
		if ( 0xee === $marker ) {
			return 0 === strpos( $payload, 'Adobe' );
		}
		if ( 0xe1 === $marker && "Exif\0\0" === substr( $payload, 0, 6 ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Detect Fuji MPF in APP2.
	 *
	 * @since 1.4.0
	 *
	 * @param int    $marker  Marker byte.
	 * @param string $payload Payload.
	 * @return bool
	 */
	private static function is_mpf_app2( int $marker, string $payload ): bool {
		return 0xe2 === $marker && 0 === strpos( $payload, "MPF\x00" );
	}

	/**
	 * Edit one metadata segment for location-only mode.
	 *
	 * @since 1.4.0
	 *
	 * @param int    $marker  Marker.
	 * @param string $segment Full segment including marker and length.
	 * @return string|\WP_Error
	 */
	private static function edit_location_segment( int $marker, string $segment ) {
		$payload = substr( $segment, 4 );

		if ( 0xe1 === $marker ) {
			if ( Sanitizer_Xmp::is_extension_segment( $payload ) ) {
				return $segment;
			}
			if ( "Exif\0\0" === substr( $payload, 0, 6 ) ) {
				return self::reduce_exif_segment( $segment, 'location' );
			}
			if ( 0 === strpos( $payload, "http://ns.adobe.com/xap/1.0/\0" ) || Sanitizer_Xmp::looks_like_xmp( $payload ) ) {
				return self::strip_xmp_segment( $segment );
			}
		}

		if ( 0xed === $marker ) {
			return self::strip_iptc_location( $segment );
		}

		return $segment;
	}

	/**
	 * Shrink or rewrite an APP1 Exif segment.
	 *
	 * @since 1.4.0
	 *
	 * @param string $segment Full APP1 segment.
	 * @param string $mode    location or all.
	 * @return string|\WP_Error
	 */
	private static function reduce_exif_segment( string $segment, string $mode ) {
		$payload = substr( $segment, 4 );
		$tiff    = substr( $payload, 6 );

		if ( 'all' === $mode ) {
			$mini = Sanitizer_Exif::orientation_only_tiff( $tiff );
			if ( '' === $mini ) {
				return '';
			}
			$body = "Exif\0\0" . $mini;
		} else {
			$stripped = Sanitizer_Exif::strip_gps( $tiff );
			if ( is_wp_error( $stripped ) ) {
				return $stripped;
			}
			$body = "Exif\0\0" . $stripped;
		}

		return self::pack_app_segment( 0xe1, $body );
	}

	/**
	 * Strip XMP location fields from an APP1 segment.
	 *
	 * @since 1.4.0
	 *
	 * @param string $segment Full segment.
	 * @return string|\WP_Error
	 */
	private static function strip_xmp_segment( string $segment ) {
		$payload = substr( $segment, 4 );
		$prefix  = '';
		$xmp     = $payload;
		if ( 0 === strpos( $payload, "http://ns.adobe.com/xap/1.0/\0" ) ) {
			$prefix = "http://ns.adobe.com/xap/1.0/\0";
			$xmp    = substr( $payload, strlen( $prefix ) );
		}

		$cleaned = Sanitizer_Xmp::strip_location( $xmp );
		if ( is_wp_error( $cleaned ) ) {
			return $cleaned;
		}

		$body = $prefix . $cleaned;
		if ( $body === $payload ) {
			return $segment;
		}

		return self::pack_app_segment( 0xe1, $body );
	}

	/**
	 * Pack an APP segment and fail closed when the payload exceeds JPEG length limits.
	 *
	 * @since 1.4.0
	 *
	 * @param int    $marker APP marker byte.
	 * @param string $body   Segment payload without length prefix.
	 * @return string|\WP_Error
	 */
	private static function pack_app_segment( int $marker, string $body ) {
		$length = strlen( $body ) + 2;
		if ( $length > 65535 ) {
			return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		return "\xff" . chr( $marker ) . pack( 'n', $length ) . $body;
	}

	/**
	 * Strip location fields from extended XMP, which is split across APP1 segments and keyed by its MD5.
	 *
	 * @since 1.4.0
	 *
	 * @param string $input JPEG bytes.
	 * @return array<string, array{guid:string, segments:string}>|\WP_Error Replacements keyed by the old GUID.
	 */
	private static function rewrite_extended_xmp( string $input ) {
		$prefix  = "http://ns.adobe.com/xmp/extension/\0";
		$offset  = 2;
		$length  = strlen( $input );
		$packets = array();

		while ( $offset + 4 < $length && "\xff" === $input[ $offset ] ) {
			$marker = ord( $input[ $offset + 1 ] );
			if ( 0xff === $marker ) {
				++$offset;
				continue;
			}
			$size = ( ord( $input[ $offset + 2 ] ) << 8 ) + ord( $input[ $offset + 3 ] );
			if ( 0xd9 === $marker || 0xda === $marker || $size < 2 || $offset + $size + 2 > $length ) {
				break;
			}
			$payload = substr( $input, $offset + 4, $size - 2 );
			if ( 0xe1 === $marker && Sanitizer_Xmp::is_extension_segment( $payload ) ) {
				if ( strlen( $payload ) < 75 ) {
					return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
				}
				$guid                     = substr( $payload, 35, 32 );
				$packets[ $guid ]['size'] = unpack( 'N', substr( $payload, 67, 4 ) )[1];
				$start                    = unpack( 'N', substr( $payload, 71, 4 ) )[1];
				if ( isset( $packets[ $guid ]['parts'][ $start ] ) ) {
					return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
				}
				$packets[ $guid ]['parts'][ $start ] = substr( $payload, 75 );
			}
			$offset += $size + 2;
		}

		$replacements = array();
		foreach ( $packets as $guid => $packet ) {
			ksort( $packet['parts'] );
			$xmp      = implode( '', $packet['parts'] );
			$expected = 0;
			foreach ( $packet['parts'] as $start => $part ) {
				if ( $start !== $expected ) {
					return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
				}
				$expected += strlen( $part );
			}
			if ( $expected !== $packet['size'] ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			if ( ! Sanitizer_Xmp::extension_has_location( $prefix . $xmp ) ) {
				continue;
			}

			$cleaned = Sanitizer_Xmp::strip_location( $xmp );
			if ( is_wp_error( $cleaned ) ) {
				return $cleaned;
			}

			$new_guid = strtoupper( md5( $cleaned ) );
			$segments = '';
			foreach ( str_split( $cleaned, 65458 ) as $index => $part ) {
				$segment = self::pack_app_segment( 0xe1, $prefix . $new_guid . pack( 'NN', strlen( $cleaned ), $index * 65458 ) . $part );
				if ( is_wp_error( $segment ) ) {
					return $segment;
				}
				$segments .= $segment;
			}
			$replacements[ $guid ] = array(
				'guid'     => $new_guid,
				'segments' => $segments,
			);
		}

		return $replacements;
	}

	/**
	 * Remove IPTC location datasets from Photoshop APP13.
	 *
	 * @since 1.4.0
	 *
	 * @param string $segment Full APP13 segment.
	 * @return string|\WP_Error
	 */
	private static function strip_iptc_location( string $segment ) {
		$payload    = substr( $segment, 4 );
		$prefix     = "Photoshop 3.0\0";
		$had_prefix = 0 === strpos( $payload, $prefix );
		if ( ! $had_prefix ) {
			$lead = substr( $payload, 0, 4 );
			if ( ! in_array( $lead, array( '8BIM', 'MeSa', 'PHUT', 'AgHg', 'DCSR' ), true ) ) {
				return $segment;
			}
		}

		$cursor = $had_prefix ? strlen( $prefix ) : 0;
		$tail   = '';
		$length = strlen( $payload );

		while ( $cursor + 10 <= $length ) {
			$sig = substr( $payload, $cursor, 4 );
			if ( "\0" === $payload[ $cursor ] ) {
				++$cursor;
				continue;
			}
			if ( ! in_array( $sig, array( '8BIM', 'MeSa', 'PHUT', 'AgHg', 'DCSR' ), true ) ) {
				break;
			}

			$resource = unpack( 'n', substr( $payload, $cursor + 4, 2 ) );
			if ( false === $resource ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$res_id   = (int) $resource[1];
			$name_len = ord( $payload[ $cursor + 6 ] );
			$name_tot = 1 + $name_len;
			if ( $name_tot % 2 ) {
				++$name_tot;
			}

			$header_end = $cursor + 6 + $name_tot;
			if ( $header_end + 4 > $length ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$data_size = unpack( 'N', substr( $payload, $header_end, 4 ) );
			if ( ! $data_size ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$size  = (int) $data_size[1];
			$value = $header_end + 4;
			if ( $value + $size > $length ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$pad        = $size % 2;
			$block_end  = $value + $size + $pad;
			$header     = substr( $payload, $cursor, $header_end - $cursor );
			$block_data = substr( $payload, $value, $size );

			if ( 0x0425 === $res_id ) {
				$cursor = $block_end;
				continue;
			}

			if ( 0x0422 === $res_id || 0x0423 === $res_id ) {
				$block_data = self::sanitize_photoshop_exif( $block_data );
				if ( is_wp_error( $block_data ) ) {
					return $block_data;
				}
			} elseif ( 0x0424 === $res_id ) {
				$cleaned = Sanitizer_Xmp::strip_location( $block_data );
				if ( is_wp_error( $cleaned ) ) {
					return $cleaned;
				}
				$block_data = $cleaned;
			} elseif ( 0x0404 === $res_id ) {
				$iptc = self::strip_iptc_block( $block_data );
				if ( is_wp_error( $iptc ) ) {
					return $iptc;
				}
				$block_data = $iptc;
			}

			$block = $header . pack( 'N', strlen( $block_data ) ) . $block_data;
			if ( strlen( $block_data ) % 2 ) {
				$block .= "\0";
			}

			$tail  .= $block;
			$cursor = $block_end;
		}

		if ( $cursor < $length && '' !== trim( substr( $payload, $cursor ), "\0" ) ) {
			return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$body   = ( $had_prefix ? $prefix : '' ) . $tail;
		$output = '';
		$prefix = $had_prefix ? $prefix : '';
		$data   = $had_prefix ? substr( $body, strlen( $prefix ) ) : $body;
		do {
			$part    = substr( $data, 0, 65533 - strlen( $prefix ) );
			$data    = substr( $data, strlen( $part ) );
			$output .= self::pack_app_segment( 0xed, $prefix . $part );
		} while ( '' !== $data );
		return $output;
	}

	/**
	 * Strip GPS from EXIF bytes stored in a Photoshop 8BIM resource.
	 *
	 * @since 1.4.0
	 *
	 * @param string $data Resource payload.
	 * @return string|\WP_Error
	 */
	private static function sanitize_photoshop_exif( string $data ) {
		$tiff = Sanitizer_Exif::tiff_from_exif_payload( $data );
		if ( null === $tiff ) {
			return $data;
		}

		$stripped = Sanitizer_Exif::strip_gps( $tiff );
		if ( is_wp_error( $stripped ) ) {
			return $stripped;
		}

		return Sanitizer_Exif::rebuild_exif_payload( $data, $stripped );
	}

	/**
	 * Remove location datasets from a binary IPTC block.
	 *
	 * @since 1.4.0
	 *
	 * @param string $iptc IPTC-IIM data.
	 * @return string|\WP_Error
	 */
	private static function strip_iptc_block( string $iptc ) {
		$output = '';
		$offset = 0;
		$length = strlen( $iptc );

		while ( $offset + 5 <= $length ) {
			if ( "\x1c" !== $iptc[ $offset ] ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$record  = ord( $iptc[ $offset + 1 ] );
			$dataset = ord( $iptc[ $offset + 2 ] );
			$size    = ( ord( $iptc[ $offset + 3 ] ) << 8 ) + ord( $iptc[ $offset + 4 ] );
			if ( $offset + 5 + $size > $length ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$record_bytes = substr( $iptc, $offset, 5 + $size );
			if ( 2 !== $record || ! in_array( $dataset, self::IPTC_LOCATION_DATASETS, true ) ) {
				$output .= $record_bytes;
			}

			$offset += 5 + $size;
		}

		$remainder = $length - $offset;
		if ( $remainder > 0 && '' !== trim( substr( $iptc, $offset ), "\0" ) ) {
			return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		return $output;
	}

	/**
	 * Find the byte offset after entropy-coded data that ends at EOI.
	 *
	 * @since 1.4.0
	 *
	 * @param string $input  JPEG bytes.
	 * @param int    $offset Offset after SOS length field.
	 * @return int|\WP_Error
	 */
	public static function find_entropy_end( string $input, int $offset ) {
		$length = strlen( $input );
		while ( $offset < $length ) {
			if ( "\xff" !== $input[ $offset ] ) {
				++$offset;
				continue;
			}

			$pos = $offset;
			while ( $pos < $length && "\xff" === $input[ $pos ] ) {
				++$pos;
			}
			if ( $pos >= $length ) {
				return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$marker = ord( $input[ $pos ] );
			if ( 0x00 === $marker ) {
				$offset = $pos + 1;
				continue;
			}
			if ( 0xd9 === $marker ) {
				return $pos + 1;
			}
			if ( $marker >= 0xd0 && $marker <= 0xd7 ) {
				$offset = $pos + 1;
				continue;
			}

			return $pos - 1;
		}

		return new \WP_Error( 'wzio_metadata_jpeg', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
	}
}
