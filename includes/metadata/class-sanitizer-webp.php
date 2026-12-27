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
			return new \WP_Error( 'wzio_metadata_webp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		if ( 'keep' === $mode ) {
			return $input;
		}

		$length = strlen( $input );
		if ( $length < 12 ) {
			return new \WP_Error( 'wzio_metadata_webp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$riff_len = unpack( 'V', substr( $input, 4, 4 ) );
		if ( ! $riff_len ) {
			return new \WP_Error( 'wzio_metadata_webp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}
		$riff_end = 8 + (int) $riff_len[1];
		if ( $riff_end > $length ) {
			return new \WP_Error( 'wzio_metadata_webp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$chunks = array();
		$offset = 12;

		while ( $offset + 8 <= $riff_end ) {
			$tag  = substr( $input, $offset, 4 );
			$size = unpack( 'V', substr( $input, $offset + 4, 4 ) );
			if ( ! $size ) {
				return new \WP_Error( 'wzio_metadata_webp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$chunk_size = (int) $size[1];
			if ( $offset + 8 + $chunk_size > $riff_end ) {
				return new \WP_Error( 'wzio_metadata_webp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			$pad = $chunk_size % 2;
			if ( $offset + 8 + $chunk_size + $pad > $riff_end && $offset + 8 + $chunk_size <= $riff_end ) {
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
				if ( 'all' === $mode ) {
					$payload = self::exif_all( $payload );
					if ( '' === $payload ) {
						continue;
					}
				} else {
					$payload = self::exif_location( $payload );
					if ( is_wp_error( $payload ) ) {
						return $payload;
					}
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

	/**
	 * EXIF chunk payload for location-only mode.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload Chunk data.
	 * @return string|\WP_Error
	 */
	private static function exif_location( string $payload ) {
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

	/**
	 * EXIF chunk payload for full-removal mode.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload Chunk data.
	 * @return string
	 */
	private static function exif_all( string $payload ): string {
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
}
