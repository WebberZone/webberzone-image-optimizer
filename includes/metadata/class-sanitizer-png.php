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
			return self::strip_text_xmp( $type, $payload, $nul );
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
	 * Sanitize XMP in PNG text chunks, preserving the original text header.
	 *
	 * @since 1.4.0
	 *
	 * @param string $type    Text chunk type.
	 * @param string $payload Chunk bytes.
	 * @param int    $nul     Offset of the keyword terminator.
	 * @return string|\WP_Error
	 */
	private static function strip_text_xmp( string $type, string $payload, int $nul ) {
		$offset     = $nul + 1;
		$compressed = 'zTXt' === $type;
		if ( 'iTXt' === $type ) {
			if ( $offset + 2 > strlen( $payload ) ) {
				return Sanitizer::verification_error( 'wzio_metadata_png' );
			}

			$compressed = "\x01" === $payload[ $offset ];
			$language   = strpos( $payload, "\0", $offset + 2 );
			$translated = false === $language ? false : strpos( $payload, "\0", $language + 1 );
			if ( false === $translated ) {
				return Sanitizer::verification_error( 'wzio_metadata_png' );
			}
			$offset = $translated + 1;
		} elseif ( $compressed ) {
			if ( $offset >= strlen( $payload ) ) {
				return Sanitizer::verification_error( 'wzio_metadata_png' );
			}
			++$offset;
		}

		$text = substr( $payload, $offset );
		if ( $compressed ) {
			$text = function_exists( 'zlib_decode' ) ? @zlib_decode( $text, self::MAX_TEXT_INFLATE ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $text ) {
				return Sanitizer::verification_error( 'wzio_metadata_png' );
			}
		}

		$text = Sanitizer_Xmp::strip_location( $text );
		if ( is_wp_error( $text ) ) {
			return $text;
		}

		if ( $compressed ) {
			$text = gzcompress( $text );
			if ( false === $text ) {
				return Sanitizer::verification_error( 'wzio_metadata_png' );
			}
		}

		return substr( $payload, 0, $offset ) . $text;
	}
}
