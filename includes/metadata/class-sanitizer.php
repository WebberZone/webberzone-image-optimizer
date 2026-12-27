<?php
/**
 * Upload metadata sanitization facade.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer\Metadata;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Sanitizes original image bytes according to the privacy setting.
 *
 * @since 1.4.0
 */
class Sanitizer {

	/**
	 * Maximum bytes to load for metadata sanitization (fail closed above this).
	 *
	 * @since 1.4.0
	 */
	public const MAX_SANITIZE_BYTES = 52428800;

	/**
	 * Peak memory used as a multiple of the file size.
	 *
	 * @since 1.4.0
	 */
	private const MEMORY_FACTOR = 4;

	/**
	 * Build a metadata validation error.
	 *
	 * @since 1.4.0
	 *
	 * @param string $code Format-specific error code.
	 * @return \WP_Error
	 */
	public static function verification_error( string $code ): \WP_Error {
		return new \WP_Error( $code, __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
	}

	/**
	 * Normalize a stored mode to a supported value.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $mode Raw setting value.
	 * @return string keep, location or all.
	 */
	public static function normalize_mode( $mode ): string {
		if ( in_array( $mode, array( 'location', 'all' ), true ) ) {
			return (string) $mode;
		}

		return 'keep';
	}

	/**
	 * Sanitize bytes in memory.
	 *
	 * @since 1.4.0
	 *
	 * @param string      $data File contents.
	 * @param string|null $mode Privacy mode; defaults to the site setting.
	 * @return string|\WP_Error Sanitized bytes or error.
	 */
	public static function sanitize( string $data, ?string $mode = null ) {
		$mode = null === $mode ? self::normalize_mode( \wzio_get_option( 'original_metadata', 'keep' ) ) : self::normalize_mode( $mode );
		if ( 'keep' === $mode || '' === $data ) {
			return $data;
		}

		if ( strlen( $data ) > self::MAX_SANITIZE_BYTES ) {
			return new \WP_Error( 'wzio_metadata_size', __( 'Images over 50 MB cannot have their metadata removed. Upload a smaller file or set Original image metadata to Keep metadata.', 'webberzone-image-optimizer' ) );
		}

		// The file is already in memory, so one multiple less is needed than from disk.
		if ( ! self::has_memory_for( strlen( $data ) * ( self::MEMORY_FACTOR - 1 ) ) ) {
			return self::memory_error();
		}

		$type = self::detect_type( $data );
		if ( 'jpeg' === $type ) {
			return Sanitizer_Jpeg::sanitize( $data, $mode );
		}
		if ( 'png' === $type ) {
			return Sanitizer_Png::sanitize( $data, $mode );
		}
		if ( 'webp' === $type ) {
			return Sanitizer_Webp::sanitize( $data, $mode );
		}

		return $data;
	}

	/**
	 * Sanitize a file on disk in place.
	 *
	 * @since 1.4.0
	 *
	 * @param string      $path File path.
	 * @param string|null $mode Privacy mode.
	 * @param string|null $verified_hash SHA-256 of verified bytes for upload callbacks.
	 * @return true|\WP_Error
	 */
	public static function sanitize_file( string $path, ?string $mode = null, ?string &$verified_hash = null ) {
		$verified_hash = null;
		$mode          = null === $mode ? self::normalize_mode( \wzio_get_option( 'original_metadata', 'keep' ) ) : self::normalize_mode( $mode );
		if ( 'keep' === $mode ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return new \WP_Error( 'wzio_metadata_read', __( 'The uploaded image could not be read.', 'webberzone-image-optimizer' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$header = fread( $handle, 12 );
		if ( false === $header || strlen( $header ) < 2 ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return true;
		}

		if ( ! self::is_supported_image_header( $header ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return true;
		}

		$stat = fstat( $handle );
		$size = is_array( $stat ) ? (int) $stat['size'] : 0;
		if ( $size > self::MAX_SANITIZE_BYTES ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return new \WP_Error( 'wzio_metadata_size', __( 'Images over 50 MB cannot have their metadata removed. Upload a smaller file or set Original image metadata to Keep metadata.', 'webberzone-image-optimizer' ) );
		}

		if ( ! self::has_memory_for( $size * self::MEMORY_FACTOR ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return self::memory_error();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$data = stream_get_contents( $handle, -1, 0 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( false === $data || '' === $data ) {
			return new \WP_Error( 'wzio_metadata_read', __( 'The uploaded image could not be read.', 'webberzone-image-optimizer' ) );
		}

		$result = self::sanitize( $data, $mode );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( $result !== $data && strlen( $result ) !== file_put_contents( $path, $result ) ) {
			return new \WP_Error( 'wzio_metadata_write', __( 'The uploaded image could not be saved after metadata removal.', 'webberzone-image-optimizer' ) );
		}

		if ( func_num_args() >= 3 ) {
			$verified_hash = hash( 'sha256', $result );
		}

		return true;
	}

	/**
	 * Whether enough memory is available, raising the limit the way WordPress does for images if not.
	 *
	 * @since 1.4.0
	 *
	 * @param int $bytes Additional bytes required.
	 * @return bool
	 */
	private static function has_memory_for( int $bytes ): bool {
		$needed = memory_get_usage( true ) + $bytes + 2097152;
		$limit  = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 || $needed <= $limit ) {
			return true;
		}

		wp_raise_memory_limit( 'image' );
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		return $limit <= 0 || $needed <= $limit;
	}

	/**
	 * Error for an image too large to process in the available memory.
	 *
	 * @since 1.4.0
	 *
	 * @return \WP_Error
	 */
	private static function memory_error(): \WP_Error {
		return new \WP_Error( 'wzio_metadata_memory', __( 'The image was not uploaded because the server does not have enough memory to remove its metadata. Upload a smaller file or set Original image metadata to Keep metadata.', 'webberzone-image-optimizer' ) );
	}

	/**
	 * Detect supported image type from content.
	 *
	 * @since 1.4.0
	 *
	 * @param string $data Bytes.
	 * @return string jpeg, png, webp or unknown.
	 */
	public static function detect_type( string $data ): string {
		return self::type_from_header( $data );
	}

	/**
	 * Whether the first bytes are a supported image container.
	 *
	 * @since 1.4.0
	 *
	 * @param string $header At least two bytes; twelve when checking WebP.
	 * @return bool
	 */
	public static function is_supported_image_header( string $header ): bool {
		return 'unknown' !== self::type_from_header( $header );
	}

	/**
	 * Detect image type from a short header prefix.
	 *
	 * @since 1.4.0
	 *
	 * @param string $header File prefix.
	 * @return string jpeg, png, webp or unknown.
	 */
	public static function type_from_header( string $header ): string {
		if ( substr( $header, 0, 2 ) === "\xff\xd8" ) {
			return 'jpeg';
		}
		if ( strlen( $header ) >= 8 && "\x89PNG\r\n\x1a\n" === substr( $header, 0, 8 ) ) {
			return 'png';
		}
		if ( strlen( $header ) >= 12 && 'RIFF' === substr( $header, 0, 4 ) && 'WEBP' === substr( $header, 8, 4 ) ) {
			return 'webp';
		}

		return 'unknown';
	}

	/**
	 * Human-readable label for a privacy mode.
	 *
	 * @since 1.4.0
	 *
	 * @param string $mode Mode slug.
	 * @return string
	 */
	public static function mode_label( string $mode ): string {
		switch ( self::normalize_mode( $mode ) ) {
			case 'location':
				return __( 'Remove location data only', 'webberzone-image-optimizer' );
			case 'all':
				return __( 'Remove all personal and descriptive metadata', 'webberzone-image-optimizer' );
			default:
				return __( 'Keep metadata', 'webberzone-image-optimizer' );
		}
	}
}
