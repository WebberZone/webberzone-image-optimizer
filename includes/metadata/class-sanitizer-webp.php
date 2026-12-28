<?php
/**
 * WebP metadata sanitization.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer\Metadata;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Byte-level WebP metadata editing.
 *
 * @since 1.4.0
 */
class Sanitizer_Webp {

	/**
	 * Sanitize WebP bytes.
	 *
	 * @since 1.4.0
	 *
	 * @param string $input Image bytes.
	 * @param string $mode  keep, location or all.
	 * @return string|\WP_Error
	 */
	public static function sanitize( string $input, string $mode ) {
		if ( 'RIFF' !== substr( $input, 0, 4 ) || 'WEBP' !== substr( $input, 8, 4 ) ) {
			return Sanitizer::verification_error( 'wzio_metadata_webp' );
		}

		if ( 'keep' === $mode ) {
			return $input;
		}

		$length = strlen( $input );
		if ( $length < 12 ) {
			return Sanitizer::verification_error( 'wzio_metadata_webp' );
		}

		$riff_len = unpack( 'V', substr( $input, 4, 4 ) );
		if ( ! $riff_len ) {
			return Sanitizer::verification_error( 'wzio_metadata_webp' );
		}
		$riff_end = 8 + (int) $riff_len[1];
		if ( $riff_end > $length ) {
			return Sanitizer::verification_error( 'wzio_metadata_webp' );
		}

		$chunks = array();
		$offset = 12;

		while ( $offset + 8 <= $riff_end ) {
			$tag  = substr( $input, $offset, 4 );
			$size = unpack( 'V', substr( $input, $offset + 4, 4 ) );
			if ( ! $size ) {
				return Sanitizer::verification_error( 'wzio_metadata_webp' );
			}

			$chunk_size = (int) $size[1];
			if ( $offset + 8 + $chunk_size > $riff_end ) {
				return Sanitizer::verification_error( 'wzio_metadata_webp' );
			}

			$pad = $chunk_size % 2;
			if ( $offset + 8 + $chunk_size + $pad > $riff_end ) {
				$pad = 0;
			}

			$chunks[] = array(
				'tag'     => $tag,
				'payload' => substr( $input, $offset + 8, $chunk_size ),
			);
			$offset  += 8 + $chunk_size + $pad;
		}

		$keep_exif = false;
		$keep_xmp  = false;
		$built     = array();

		foreach ( $chunks as $chunk ) {
			$tag     = $chunk['tag'];
			$payload = $chunk['payload'];

			if ( 'EXIF' === $tag ) {
				$payload = Sanitizer_Exif::sanitize_payload( $payload, $mode );
				if ( is_wp_error( $payload ) ) {
					return $payload;
				}
				if ( '' === $payload && 'all' === $mode ) {
					continue;
				}
				$keep_exif = true;
			} elseif ( 'XMP ' === $tag ) {
				if ( 'all' === $mode ) {
					continue;
				}
				$payload = Sanitizer_Xmp::strip_location( $payload );
				if ( is_wp_error( $payload ) ) {
					return $payload;
				}
				$keep_xmp = true;
			} elseif ( 'all' === $mode && ! in_array( $tag, array( 'VP8 ', 'VP8L', 'VP8X', 'ICCP', 'ANIM', 'ANMF', 'ALPH' ), true ) ) {
				continue;
			}

			$built[] = array(
				'tag'     => $tag,
				'payload' => $payload,
			);
		}

		foreach ( $built as $index => $chunk ) {
			if ( 'VP8X' !== $chunk['tag'] || strlen( $chunk['payload'] ) < 4 ) {
				continue;
			}
			$flags                      = ord( $chunk['payload'][0] );
			$flags                      = $keep_exif ? ( $flags | 0x08 ) : ( $flags & ~0x08 );
			$flags                      = $keep_xmp ? ( $flags | 0x04 ) : ( $flags & ~0x04 );
			$built[ $index ]['payload'] = chr( $flags ) . substr( $chunk['payload'], 1 );
		}

		$output = 'RIFF' . pack( 'V', 0 ) . 'WEBP';
		foreach ( $built as $chunk ) {
			$payload = $chunk['payload'];
			$output .= $chunk['tag'] . pack( 'V', strlen( $payload ) ) . $payload;
			if ( strlen( $payload ) % 2 ) {
				$output .= "\0";
			}
		}

		$size = strlen( $output ) - 8;
		return substr_replace( $output, pack( 'V', $size ), 4, 4 );
	}
}
