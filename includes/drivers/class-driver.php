<?php
/**
 * Base image conversion driver.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer\Drivers;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Contract implemented by every conversion backend.
 *
 * @since 1.0.0
 */
abstract class Driver {


	/**
	 * Whether the underlying PHP extension is loaded.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the extension is present.
	 */
	abstract public static function is_available(): bool;

	/**
	 * Machine name of the driver.
	 *
	 * @since 1.0.0
	 *
	 * @return string Driver slug.
	 */
	abstract public static function get_name(): string;

	/**
	 * Whether this driver can encode the given target format.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $format Target format slug.
	 * @return bool True when encoding is supported.
	 */
	abstract public function supports( string $format ): bool;

	/**
	 * Encode without changing dimensions to preserve `srcset` alignment.
	 *
	 * @since 1.0.0
	 *
	 * @param  string               $source      Absolute path to the source image.
	 * @param  string               $destination Absolute path to write.
	 * @param  string               $format      Target format slug.
	 * @param  array<string, mixed> $args        Encoding arguments.
	 * @return true|\WP_Error True on success, WP_Error on failure.
	 */
	abstract public function convert( string $source, string $destination, string $format, array $args );

	/**
	 * Normalise the encoding arguments.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed> $args Raw arguments.
	 * @return array<string, mixed> Normalised arguments.
	 */
	protected function parse_args( array $args ): array {
		$args = wp_parse_args(
			$args,
			array(
				'quality'       => 82,
				'lossless'      => false,
				'strip'         => true,
				'alpha_quality' => 90,
				'effort'        => 6,
				'max_bytes'     => 0,
			)
		);

		$args['quality']       = max( 1, min( 100, (int) $args['quality'] ) );
		$args['alpha_quality'] = max( 1, min( 100, (int) $args['alpha_quality'] ) );
		$args['effort']        = max( 0, min( 6, (int) $args['effort'] ) );
		$args['lossless']      = (bool) $args['lossless'];
		$args['strip']         = (bool) $args['strip'];
		$args['max_bytes']     = max( 0, (int) $args['max_bytes'] );

		return $args;
	}

	/**
	 * Write atomically so incomplete sidecars are never served.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $destination Final destination path.
	 * @param  callable  $writer      Receives the temporary path, returns bool.
	 * @param  int       $max_bytes   Reject the encode when it is not below this size. 0 disables the check.
	 * @param  ?callable $before_move Receives the checked temporary file before replacement.
	 * @return true|\WP_Error True on success, WP_Error on failure.
	 */
	protected function write_atomic( string $destination, callable $writer, int $max_bytes = 0, ?callable $before_move = null ) {
		$dir = dirname( $destination );

		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error(
				'wzio_dir_not_writable',
				/* translators: %s: directory path. */
				sprintf( __( 'Could not create or write to the directory %s.', 'webberzone-image-optimizer' ), $dir )
			);
		}

		// wp_tempnam() is not loaded in cron or WP-CLI requests.
		require_once ABSPATH . 'wp-admin/includes/file.php';

		// wp_tempnam() requires a trailing slash to place the file in the directory.
		$temp = wp_tempnam( basename( $destination ), trailingslashit( $dir ) );

		if ( ! $temp ) {
			return new \WP_Error( 'wzio_tempfile_failed', __( 'Could not create a temporary file for the conversion.', 'webberzone-image-optimizer' ) );
		}

		$written = false;

		try {
			$written = (bool) $writer( $temp );
		} catch ( \Throwable $e ) {
			wp_delete_file( $temp );
			return new \WP_Error( 'wzio_encode_exception', $e->getMessage() );
		}

		if ( ! $written || ! file_exists( $temp ) || 0 === filesize( $temp ) ) {
			wp_delete_file( $temp );
			return new \WP_Error( 'wzio_encode_failed', __( 'The encoder did not produce an image.', 'webberzone-image-optimizer' ) );
		}

		// Judged before the rename so a rejected encode never replaces a usable sidecar.
		if ( $max_bytes > 0 && filesize( $temp ) >= $max_bytes ) {
			wp_delete_file( $temp );
			return new \WP_Error( 'wzio_encode_larger', __( 'The converted image was not small enough to keep.', 'webberzone-image-optimizer' ) );
		}

		if ( null !== $before_move && ! $before_move( $temp ) ) {
			wp_delete_file( $temp );
			return new \WP_Error( 'wzio_original_record', __( 'The pending operation could not be recorded. The source was not changed.', 'webberzone-image-optimizer' ) );
		}

     // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! rename( $temp, $destination ) ) {
			wp_delete_file( $temp );
			return new \WP_Error( 'wzio_move_failed', __( 'Could not move the converted file into place.', 'webberzone-image-optimizer' ) );
		}

		$permissions = fileperms( $destination );

		if ( false !== $permissions ) {
			// Match the permissions WordPress uses for uploaded files.
			chmod( $destination, ( defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}

		clearstatcache( true, $destination );

		return true;
	}
}
