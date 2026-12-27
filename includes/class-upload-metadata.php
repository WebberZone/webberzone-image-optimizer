<?php
/**
 * Sanitize new uploads before WordPress reads embedded metadata.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer;

use WebberZone\Image_Optimizer\Metadata\Sanitizer;
use WebberZone\Image_Optimizer\Util\Hook_Registry;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Hooks upload paths for original metadata privacy.
 *
 * @since 1.4.0
 */
class Upload_Metadata {

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 */
	public function __construct() {
		Hook_Registry::add_filter( 'wp_handle_upload_prefilter', array( $this, 'prefilter' ), 9999 );
		Hook_Registry::add_filter( 'wp_handle_sideload_prefilter', array( $this, 'prefilter' ), 9999 );
		Hook_Registry::add_filter( 'wp_upload_bits', array( $this, 'upload_bits' ), 9999 );
		Hook_Registry::add_filter( 'wp_handle_upload', array( $this, 'handle_upload' ), 9999 );
	}

	/**
	 * Sanitize a temporary upload before WordPress moves it.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $file Upload array.
	 * @return mixed
	 */
	public function prefilter( $file ) {
		if ( ! is_array( $file ) || ! empty( $file['error'] ) ) {
			return $file;
		}

		if ( 'keep' === Sanitizer::normalize_mode( \wzio_get_option( 'original_metadata', 'keep' ) ) ) {
			return $file;
		}

		$tmp = $file['tmp_name'] ?? '';
		if ( ! is_string( $tmp ) || '' === $tmp || ! is_readable( $tmp ) ) {
			return $file;
		}

		$result = Sanitizer::sanitize_file( $tmp );
		if ( is_wp_error( $result ) ) {
			$file['error'] = $result->get_error_message();
			return $file;
		}

		$file['size'] = (int) filesize( $tmp );
		return $file;
	}

	/**
	 * Reject wp_upload_bits() when in-memory sanitization would fail.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $data Upload bits array with name, bits and time keys.
	 * @return mixed
	 */
	public function upload_bits( $data ) {
		if ( 'keep' === Sanitizer::normalize_mode( \wzio_get_option( 'original_metadata', 'keep' ) ) ) {
			return $data;
		}

		if ( ! is_array( $data ) ) {
			return $data;
		}

		$bits = $data['bits'] ?? '';
		if ( ! is_string( $bits ) || '' === $bits ) {
			return $data;
		}

		if ( ! Sanitizer::is_supported_image_header( substr( $bits, 0, 12 ) ) ) {
			return $data;
		}

		$result = Sanitizer::sanitize( $bits );
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}

		return $data;
	}

	/**
	 * Sanitize the moved upload; backstop for wp_upload_bits() and normal uploads.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $upload Upload result.
	 * @param mixed $context Upload context.
	 * @return mixed
	 */
	public function handle_upload( $upload, $context = 'upload' ) {
		unset( $context );

		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) ) {
			return $upload;
		}

		if ( 'keep' === Sanitizer::normalize_mode( \wzio_get_option( 'original_metadata', 'keep' ) ) ) {
			return $upload;
		}

		$path = $upload['file'] ?? '';
		if ( ! is_string( $path ) || '' === $path || ! is_readable( $path ) ) {
			return $upload;
		}

		$result = Sanitizer::sanitize_file( $path );
		if ( is_wp_error( $result ) ) {
			wp_delete_file( $path );
			return array(
				'error' => $result->get_error_message(),
			);
		}

		return $upload;
	}
}
