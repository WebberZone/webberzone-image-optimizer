<?php
/**
 * PNG metadata sanitization.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer\Metadata;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Byte-level PNG metadata editing.
 *
 * @since 1.4.0
 */
class Sanitizer_Png {

	/**
	 * Maximum inflated size for compressed PNG text chunks.
	 *
	 * @since 1.4.0
	 */
	private const MAX_TEXT_INFLATE = 4194304;

	/**
	 * Rendering-related chunk types preserved in full-removal mode.
	 *
	 * @since 1.4.0
	 * @var array<int, string>
	 */
	private const RENDERING_CHUNKS = array(
		'IHDR',
		'PLTE',
		'IDAT',
		'IEND',
		'iCCP',
		'sRGB',
		'gAMA',
		'cHRM',
		'tRNS',
		'pHYs',
		'sBIT',
		'bKGD',
		'eXIf',
		'acTL',
		'fcTL',
		'fdAT',
		'cICP',
		'mDCv',
		'cLLi',
	);

	/**
	 * Sanitize PNG bytes.
	 *
	 * @since 1.4.0
	 *
	 * @param string $input Image bytes.
	 * @param string $mode  keep, location or all.
	 * @return string|\WP_Error
	 */
	public static function sanitize( string $input, string $mode ) {
		if ( "\x89PNG\r\n\x1a\n" !== substr( $input, 0, 8 ) ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		if ( 'keep' === $mode ) {
			return $input;
		}

		$chunks = self::parse_chunks( $input );
		if ( is_wp_error( $chunks ) ) {
			return $chunks;
		}

		$out = "\x89PNG\r\n\x1a\n";
		foreach ( $chunks as $chunk ) {
			$type    = $chunk['type'];
			$payload = $chunk['data'];

			if ( 'all' === $mode ) {
				if ( in_array( $type, self::RENDERING_CHUNKS, true ) ) {
					if ( 'eXIf' === $type ) {
						$payload = self::exif_payload_all( $payload );
						if ( '' === $payload ) {
							continue;
						}
					}
					$out .= self::pack_chunk( $type, $payload );
				}
				continue;
			}

			if ( 'eXIf' === $type ) {
				$payload = self::exif_payload_location( $payload );
				if ( is_wp_error( $payload ) ) {
					return $payload;
				}
				$out .= self::pack_chunk( $type, $payload );
				continue;
			}

			if ( 'iTXt' === $type && self::is_xmp_itxt( $payload ) ) {
				$payload = self::strip_xmp_itxt( $payload );
				if ( is_wp_error( $payload ) ) {
					return $payload;
				}
				$out .= self::pack_chunk( $type, $payload );
				continue;
			}

			if ( 'iTXt' === $type && ( 0 === strpos( $payload, 'Raw profile type ' ) || 0 === strpos( $payload, 'exif:' ) ) ) {
				continue;
			}

			if ( 'tEXt' === $type && self::is_metadata_text( $payload ) ) {
				if ( self::is_xmp_text_keyword( $payload ) ) {
					$payload = self::strip_xmp_text( $payload );
					if ( is_wp_error( $payload ) ) {
						return $payload;
					}
					$out .= self::pack_chunk( $type, $payload );
					continue;
				}
				continue;
			}

			if ( 'zTXt' === $type && self::is_metadata_ztext( $payload ) ) {
				if ( self::is_xmp_ztext_keyword( $payload ) ) {
					$stripped = self::strip_xmp_ztext( $payload );
					if ( is_wp_error( $stripped ) ) {
						return $stripped;
					}
					if ( '' === $stripped ) {
						continue;
					}
					$out .= self::pack_chunk( $type, $stripped );
					continue;
				}
				continue;
			}

			$out .= self::pack_chunk( $type, $payload );
		}

		return $out;
	}

	/**
	 * Parse PNG chunks.
	 *
	 * @since 1.4.0
	 *
	 * @param string $input PNG bytes.
	 * @return array<int, array{type:string,data:string}>|\WP_Error
	 */
	private static function parse_chunks( string $input ) {
		$chunks  = array();
		$offset  = 8;
		$length  = strlen( $input );
		$saw_end = false;

		while ( $offset + 12 <= $length ) {
			$decoded = unpack( 'Nlength', substr( $input, $offset, 4 ) );
			if ( ! $decoded ) {
				return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$size = (int) $decoded['length'];
			if ( $size > $length - $offset - 12 ) {
				return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$type    = substr( $input, $offset + 4, 4 );
			$payload = substr( $input, $offset + 8, $size );
			$crc     = substr( $input, $offset + 8 + $size, 4 );
			$crc_ok  = pack( 'N', crc32( $type . $payload ) & 0xffffffff );
			if ( $crc !== $crc_ok ) {
				return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$chunks[] = array(
				'type' => $type,
				'data' => $payload,
			);
			$offset  += $size + 12;
			if ( 'IEND' === $type ) {
				$saw_end = true;
				break;
			}
		}

		if ( ! $saw_end ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		return $chunks;
	}

	/**
	 * Pack one PNG chunk with a fresh CRC.
	 *
	 * @since 1.4.0
	 *
	 * @param string $type    Chunk type.
	 * @param string $payload Chunk data.
	 * @return string
	 */
	private static function pack_chunk( string $type, string $payload ): string {
		return pack( 'N', strlen( $payload ) ) . $type . $payload . pack( 'N', crc32( $type . $payload ) & 0xffffffff );
	}

	/**
	 * Whether a tEXt chunk is an ImageMagick raw profile container.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload tEXt data.
	 * @return bool
	 */
	private static function is_imagemagick_profile( string $payload ): bool {
		return 0 === strpos( $payload, 'Raw profile type ' );
	}

	/**
	 * Whether a zTXt chunk is an ImageMagick raw profile container.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload zTXt data.
	 * @return bool
	 */
	private static function is_exif_text( string $payload ): bool {
		$nul = strpos( $payload, "\0" );
		if ( false === $nul ) {
			return false;
		}

		return 0 === strpos( substr( $payload, 0, $nul ), 'exif:' );
	}

	/**
	 * Whether zTXt holds an exif: keyword from ImageMagick.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload zTXt data.
	 * @return bool
	 */
	private static function is_exif_ztext( string $payload ): bool {
		$nul = strpos( $payload, "\0" );
		if ( false === $nul ) {
			return false;
		}

		return 0 === strpos( substr( $payload, 0, $nul ), 'exif:' );
	}

	/**
	 * Whether a zTXt chunk is an ImageMagick raw profile container.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload zTXt data.
	 * @return bool
	 */
	private static function is_imagemagick_ztext_profile( string $payload ): bool {
		$nul = strpos( $payload, "\0" );
		if ( false === $nul ) {
			return false;
		}

		return 0 === strpos( substr( $payload, 0, $nul ), 'Raw profile type ' );
	}

	/**
	 * Whether an iTXt chunk carries XMP.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload iTXt data.
	 * @return bool
	 */
	private static function is_xmp_itxt( string $payload ): bool {
		$parts = explode( "\0", $payload, 3 );
		return 'XML:com.adobe.xmp' === $parts[0];
	}

	/**
	 * Strip location from XMP held in iTXt.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload iTXt bytes.
	 * @return string|\WP_Error
	 */
	private static function strip_xmp_itxt( string $payload ) {
		$parsed = self::parse_itxt( $payload );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$cleaned = Sanitizer_Xmp::strip_location( $parsed['text'] );
		if ( is_wp_error( $cleaned ) ) {
			return $cleaned;
		}

		return self::pack_itxt(
			$parsed['keyword'],
			$parsed['compressed'],
			$parsed['method'],
			$parsed['language'],
			$parsed['translated'],
			$cleaned
		);
	}

	/**
	 * Parse an iTXt chunk payload.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload iTXt bytes.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function parse_itxt( string $payload ) {
		$keyword_end = strpos( $payload, "\0" );
		if ( false === $keyword_end || $keyword_end + 3 > strlen( $payload ) ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$compressed = $payload[ $keyword_end + 1 ];
		$method     = $payload[ $keyword_end + 2 ];
		$pos        = $keyword_end + 3;
		$lang_end   = strpos( $payload, "\0", $pos );
		if ( false === $lang_end ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}
		$trans_end = strpos( $payload, "\0", $lang_end + 1 );
		if ( false === $trans_end ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$text = substr( $payload, $trans_end + 1 );
		if ( "\x01" === $compressed ) {
			$text = self::inflate_png_text( $text );
			if ( is_wp_error( $text ) ) {
				return $text;
			}
		}

		return array(
			'keyword'    => substr( $payload, 0, $keyword_end ),
			'compressed' => $compressed,
			'method'     => $method,
			'language'   => substr( $payload, $pos, $lang_end - $pos ),
			'translated' => substr( $payload, $lang_end + 1, $trans_end - $lang_end - 1 ),
			'text'       => $text,
		);
	}

	/**
	 * Pack an iTXt chunk payload.
	 *
	 * @since 1.4.0
	 *
	 * @param string $keyword    Keyword.
	 * @param string $compressed Compression flag byte.
	 * @param string $method     Compression method byte.
	 * @param string $language   Language tag.
	 * @param string $translated Translated keyword.
	 * @param string $text       Text payload.
	 * @return string|\WP_Error
	 */
	private static function pack_itxt( string $keyword, string $compressed, string $method, string $language, string $translated, string $text ) {
		if ( "\x01" === $compressed ) {
			$deflated = gzcompress( $text );
			if ( false === $deflated ) {
				return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}
			$text = $deflated;
		}

		return $keyword . "\0" . $compressed . $method . $language . "\0" . $translated . "\0" . $text;
	}

	/**
	 * Inflate zlib-compressed PNG text with a size cap.
	 *
	 * @since 1.4.0
	 *
	 * @param string $data Compressed bytes.
	 * @return string|\WP_Error
	 */
	private static function inflate_png_text( string $data ) {
		if ( ! function_exists( 'zlib_decode' ) ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$inflated = @zlib_decode( $data, self::MAX_TEXT_INFLATE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $inflated ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		return $inflated;
	}

	/**
	 * Whether tEXt is metadata that should be dropped or rewritten in location mode.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload tEXt bytes.
	 * @return bool
	 */
	private static function is_metadata_text( string $payload ): bool {
		return self::is_imagemagick_profile( $payload ) || self::is_exif_text( $payload ) || self::is_xmp_text_keyword( $payload );
	}

	/**
	 * Whether zTXt is metadata that should be dropped or rewritten in location mode.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload zTXt bytes.
	 * @return bool
	 */
	private static function is_metadata_ztext( string $payload ): bool {
		return self::is_imagemagick_ztext_profile( $payload ) || self::is_exif_ztext( $payload ) || self::is_xmp_ztext_keyword( $payload );
	}

	/**
	 * Whether tEXt uses the Adobe XMP keyword.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload tEXt bytes.
	 * @return bool
	 */
	private static function is_xmp_text_keyword( string $payload ): bool {
		$nul = strpos( $payload, "\0" );
		if ( false === $nul ) {
			return false;
		}

		return 'XML:com.adobe.xmp' === substr( $payload, 0, $nul );
	}

	/**
	 * Whether zTXt uses the Adobe XMP keyword.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload zTXt bytes.
	 * @return bool
	 */
	private static function is_xmp_ztext_keyword( string $payload ): bool {
		$nul = strpos( $payload, "\0" );
		if ( false === $nul ) {
			return false;
		}

		return 'XML:com.adobe.xmp' === substr( $payload, 0, $nul );
	}

	/**
	 * Strip location fields from uncompressed tEXt XMP.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload tEXt bytes.
	 * @return string|\WP_Error
	 */
	private static function strip_xmp_text( string $payload ) {
		$nul = strpos( $payload, "\0" );
		if ( false === $nul ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$xmp     = substr( $payload, $nul + 1 );
		$cleaned = Sanitizer_Xmp::strip_location( $xmp );
		if ( is_wp_error( $cleaned ) ) {
			return $cleaned;
		}

		return substr( $payload, 0, $nul + 1 ) . $cleaned;
	}

	/**
	 * Strip location from zTXt XMP or return empty to drop the chunk.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload zTXt bytes.
	 * @return string|\WP_Error
	 */
	private static function strip_xmp_ztext( string $payload ) {
		$nul = strpos( $payload, "\0" );
		if ( false === $nul || $nul + 2 > strlen( $payload ) ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$prefix  = substr( $payload, 0, $nul + 2 );
		$deflate = substr( $payload, $nul + 2 );
		$xmp     = self::inflate_png_text( $deflate );
		if ( is_wp_error( $xmp ) ) {
			return $xmp;
		}

		$cleaned = Sanitizer_Xmp::strip_location( $xmp );
		if ( is_wp_error( $cleaned ) ) {
			return $cleaned;
		}

		$compressed = gzcompress( $cleaned );
		if ( false === $compressed ) {
			return new \WP_Error( 'wzio_metadata_png', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		return $prefix . $compressed;
	}

	/**
	 * Reduce eXIf chunk to orientation-only for full removal.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload eXIf data.
	 * @return string
	 */
	private static function exif_payload_all( string $payload ): string {
		$tiff = Sanitizer_Exif::tiff_from_exif_payload( $payload );
		if ( null === $tiff ) {
			return '';
		}

		$mini = Sanitizer_Exif::orientation_only_tiff( $tiff );
		if ( '' === $mini ) {
			return '';
		}

		return Sanitizer_Exif::rebuild_exif_payload( $payload, $mini );
	}

	/**
	 * Strip GPS from eXIf chunk.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload eXIf data.
	 * @return string|\WP_Error
	 */
	private static function exif_payload_location( string $payload ) {
		$tiff = Sanitizer_Exif::tiff_from_exif_payload( $payload );
		if ( null === $tiff ) {
			return $payload;
		}

		$stripped = Sanitizer_Exif::strip_gps( $tiff );
		if ( is_wp_error( $stripped ) ) {
			return $stripped;
		}

		return Sanitizer_Exif::rebuild_exif_payload( $payload, $stripped );
	}
}
