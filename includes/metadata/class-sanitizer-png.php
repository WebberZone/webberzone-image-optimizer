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
			return Sanitizer::verification_error( 'wzio_metadata_png' );
		}

		if ( 'keep' === $mode ) {
			return $input;
		}

		$output    = '';
		$copy_from = 0;
		$length    = strlen( $input );

		for ( $offset = 8; $offset + 12 <= $length; $offset = $end ) {
			$size = unpack( 'N', substr( $input, $offset, 4 ) )[1];
			if ( $size > $length - $offset - 12 ) {
				break;
			}

			$type = substr( $input, $offset + 4, 4 );
			$end  = $offset + $size + 12;
			$crc  = hash_init( 'crc32b' );
			hash_update( $crc, $type );
			for ( $pos = $offset + 8; $pos < $end - 4; $pos += 65536 ) {
				hash_update( $crc, substr( $input, $pos, min( 65536, $end - 4 - $pos ) ) );
			}
			if ( hash_final( $crc, true ) !== substr( $input, $end - 4, 4 ) ) {
				break;
			}

			$replacement = null;
			if ( 'all' === $mode && ! in_array( $type, self::RENDERING_CHUNKS, true ) ) {
				$replacement = '';
			} elseif ( 'eXIf' === $type || ( 'all' !== $mode && in_array( $type, array( 'tEXt', 'zTXt', 'iTXt' ), true ) ) ) {
				$payload = substr( $input, $offset + 8, $size );
				$edited  = 'eXIf' === $type ? Sanitizer_Exif::sanitize_payload( $payload, $mode ) : self::sanitize_text( $type, $payload );
				if ( is_wp_error( $edited ) ) {
					return $edited;
				}
				if ( null === $edited || ( 'eXIf' === $type && 'all' === $mode && '' === $edited ) ) {
					$replacement = '';
				} elseif ( $edited !== $payload ) {
					$replacement = self::pack_chunk( $type, $edited );
				}
			}

			if ( null !== $replacement ) {
				$output   .= substr( $input, $copy_from, $offset - $copy_from ) . $replacement;
				$copy_from = $end;
			}
			if ( 'IEND' === $type ) {
				return $output . substr( $input, $copy_from, $end - $copy_from );
			}
		}

		return Sanitizer::verification_error( 'wzio_metadata_png' );
	}

	/**
	 * Edit recognized location-bearing text and drop opaque profiles.
	 *
	 * @since 1.4.0
	 *
	 * @param string $type    Text chunk type.
	 * @param string $payload Chunk bytes.
	 * @return string|\WP_Error|null Null drops the chunk.
	 */
	private static function sanitize_text( string $type, string $payload ) {
		$nul = strpos( $payload, "\0" );
		if ( false !== $nul && 'XML:com.adobe.xmp' === substr( $payload, 0, $nul ) ) {
			switch ( $type ) {
				case 'iTXt':
					return self::strip_xmp_itxt( $payload );
				case 'zTXt':
					return self::strip_xmp_ztext( $payload );
				default:
					return self::strip_xmp_text( $payload );
			}
		}
		if ( 'iTXt' === $type && 'XML:com.adobe.xmp' === $payload ) {
			return Sanitizer::verification_error( 'wzio_metadata_png' );
		}
		if ( ( 'zTXt' !== $type || false !== $nul ) && 0 === strpos( $payload, 'Raw profile type ' ) ) {
			return null;
		}
		if ( ( 'iTXt' === $type || false !== $nul ) && 0 === strpos( $payload, 'exif:' ) ) {
			return null;
		}

		return $payload;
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
			return Sanitizer::verification_error( 'wzio_metadata_png' );
		}

		$compressed = $payload[ $keyword_end + 1 ];
		$method     = $payload[ $keyword_end + 2 ];
		$pos        = $keyword_end + 3;
		$lang_end   = strpos( $payload, "\0", $pos );
		if ( false === $lang_end ) {
			return Sanitizer::verification_error( 'wzio_metadata_png' );
		}
		$trans_end = strpos( $payload, "\0", $lang_end + 1 );
		if ( false === $trans_end ) {
			return Sanitizer::verification_error( 'wzio_metadata_png' );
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
				return Sanitizer::verification_error( 'wzio_metadata_png' );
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
			return Sanitizer::verification_error( 'wzio_metadata_png' );
		}

		$inflated = @zlib_decode( $data, self::MAX_TEXT_INFLATE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $inflated ) {
			return Sanitizer::verification_error( 'wzio_metadata_png' );
		}

		return $inflated;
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
			return Sanitizer::verification_error( 'wzio_metadata_png' );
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
			return Sanitizer::verification_error( 'wzio_metadata_png' );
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
			return Sanitizer::verification_error( 'wzio_metadata_png' );
		}

		return $prefix . $compressed;
	}
}
