<?php
/**
 * Track generated sidecars across naming changes.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer;

use WebberZone\Image_Optimizer\Drivers\Driver;
use WebberZone\Image_Optimizer\Frontend\Resolver;
use WebberZone\Image_Optimizer\Util\Helpers;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Provenance for naming-switch cleanup.
 *
 * @since 1.4.0
 */
class Sidecar_Ownership {

	const META_KEY = '_wzio_owned_sidecar';

	/**
	 * Capture the encoder's actual output and record it only after placement.
	 *
	 * @since 1.4.0
	 *
	 * @param Driver $driver Encoder.
	 * @param int    $id Attachment ID.
	 * @param string $source Source path.
	 * @param string $destination Sidecar path.
	 * @param string $format Output format.
	 * @param string $naming Naming convention.
	 * @param array  $args Encoder arguments.
	 * @return bool|\WP_Error Encode result.
	 */
	public static function convert( Driver $driver, int $id, string $source, string $destination, string $format, string $naming, array $args ) {
		if ( ! $id ) {
			return $driver->convert( $source, $destination, $format, $args );
		}

		return Original_Backups::locked(
			$id,
			static function () use ( $driver, $id, $source, $destination, $format, $naming, $args ) {
				$output              = new \stdClass();
				$args['before_move'] = static function ( string $temp ) use ( $output ): bool {
					$output->hash = hash_file( 'sha256', $temp );
					return true;
				};
				$result              = $driver->convert( $source, $destination, $format, $args );
				if ( true !== $result || empty( $output->hash ) ) {
					return $result;
				}

				$relative = Original_Backups::relative( $destination );
				$original = Original_Backups::relative( $source );
				if ( $relative && $original && Helpers::sidecar_path( $original, $format, $naming ) === $relative ) {
					$entry = array(
						'path'   => $relative,
						'source' => $original,
						'format' => $format,
						'naming' => $naming,
						'hash'   => $output->hash,
					);
					foreach ( get_post_meta( $id, self::META_KEY, false ) as $previous ) {
						if ( ( $previous['path'] ?? '' ) === $relative ) {
							delete_post_meta( $id, self::META_KEY, $previous );
						}
					}
					add_post_meta( $id, self::META_KEY, wp_slash( $entry ) );
				}
				return $result;
			},
			wp_normalize_path( $destination )
		);
	}

	/**
	 * Collect eligible files for one page of attachment IDs.
	 *
	 * @since 1.4.0
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array Eligible entries and their current sizes.
	 */
	public static function preview( array $ids ): array {
		$candidates = array();
		foreach ( $ids as $id ) {
			$entries = get_post_meta( $id, self::META_KEY, false );
			foreach ( $entries as $entry ) {
				$path = self::eligible_path( $entry, $entries );
				if ( '' !== $path ) {
					$candidates[ $entry['path'] ] = array(
						'id'    => $id,
						'entry' => $entry,
						'bytes' => (int) filesize( $path ),
					);
				}
			}
		}
		return $candidates;
	}

	/**
	 * Delete only the files shown in the preview and still eligible under lock.
	 *
	 * @since 1.4.0
	 *
	 * @param array $candidates Preview entries.
	 * @return int Number of files removed.
	 */
	public static function remove( array $candidates ): int {
		$count = 0;
		foreach ( $candidates as $candidate ) {
			$id    = $candidate['id'];
			$entry = $candidate['entry'];
			$path  = Helpers::get_upload_basedir() . '/' . $entry['path'];
			$done  = Original_Backups::locked(
				$id,
				static function () use ( $id, $entry ): bool {
					wp_cache_delete( $id, 'post_meta' );
					Options_API::flush_cache( get_current_blog_id() );
					$entries = get_post_meta( $id, self::META_KEY, false );
					$path    = self::eligible_path( $entry, $entries );
					if ( '' === $path || ! in_array( $entry, $entries, true ) || ! self::naming_is_current() || ! Helpers::delete_file( $path ) ) {
						return false;
					}
					delete_post_meta( $id, self::META_KEY, $entry );
					Resolver::invalidate_path( Helpers::get_upload_basedir() . '/' . $entry['source'], $entry['naming'] );
					return true;
				},
				wp_normalize_path( $path )
			);
			if ( true === $done ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Check the saved convention again without relying on an options cache.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether the saved and effective choices still agree.
	 */
	private static function naming_is_current(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Options_API::SETTINGS_OPTION ) );
		if ( null === $raw ) {
			return false;
		}
		$settings = maybe_unserialize( $raw );
		return ( $settings['sidecar_naming'] ?? 'append' ) === \wzio_get_option( 'sidecar_naming', 'append' );
	}

	/**
	 * Resolve an inactive, unreferenced sidecar with intact provenance.
	 *
	 * @since 1.4.0
	 *
	 * @param array $entry Ownership record.
	 * @param array $entries Ownership records for the same attachment.
	 * @return string Safe path or an empty string.
	 */
	private static function eligible_path( array $entry, array $entries ): string {
		$current = (string) \wzio_get_option( 'sidecar_naming', 'append' );
		$naming  = $entry['naming'];
		$format  = $entry['format'];
		if ( ! in_array( $current, array( 'append', 'replace' ), true ) || ! in_array( $naming, array( 'append', 'replace' ), true )
			|| $current === $naming || ! in_array( $format, Helpers::get_formats(), true )
			|| Helpers::sidecar_path( $entry['source'], $format, $naming ) !== $entry['path'] ) {
			return '';
		}

		$base = Helpers::get_upload_basedir();
		$path = $base . '/' . $entry['path'];
		clearstatcache( true );
		if ( '' === $base || Original_Backups::relative( $path ) !== $entry['path'] || ! is_readable( $path )
			|| Converter::is_owned_by_other_attachment( $path, 0 ) || self::has_active_source( $path, $entry, $current, $entries ) ) {
			return '';
		}

		return hash_file( 'sha256', $path ) === $entry['hash'] ? $path : '';
	}

	/**
	 * Check whether another source could use this destination under the active convention.
	 *
	 * @since 1.4.0
	 *
	 * @param string $path Sidecar path.
	 * @param array  $entry Ownership record.
	 * @param string $naming Active naming convention.
	 * @param array  $entries Ownership records for the same attachment.
	 * @return bool Whether the file could still be in use.
	 */
	private static function has_active_source( string $path, array $entry, string $naming, array $entries ): bool {
		$format = $entry['format'];
		$stem   = substr( $path, 0, -strlen( $format ) - 1 );
		if ( 'append' === $naming ) {
			return is_file( $stem ) || Converter::is_owned_by_other_attachment( $stem, 0 );
		}

		try {
			foreach ( new \FilesystemIterator( dirname( $path ) ) as $source ) {
				$source_path = $source->getPathname();
				if ( 0 !== strcasecmp( $path, Helpers::sidecar_path( $source_path, $format, $naming ) ) || ! $source->isFile() ) {
					continue;
				}
				$mime = wp_check_filetype( $source_path )['type'];
				if ( ! in_array( $mime, Converter::source_mime_types( array( $format ) ), true ) ) {
					continue;
				}
				if ( ! self::is_inactive_sibling( $source_path, $entry, $entries ) ) {
					return true;
				}
			}
		} catch ( \UnexpectedValueException $exception ) {
			return true;
		}
		return false;
	}

	/**
	 * A matching, unreferenced sibling from the same encode convention is also a sidecar.
	 *
	 * @since 1.4.0
	 *
	 * @param string $path Possible source file.
	 * @param array  $entry Current ownership record.
	 * @param array  $entries Ownership records for the same attachment.
	 * @return bool Whether the possible source is a proven sibling.
	 */
	private static function is_inactive_sibling( string $path, array $entry, array $entries ): bool {
		$relative = Original_Backups::relative( $path );
		if ( '' === $relative || Converter::is_owned_by_other_attachment( $path, 0 ) ) {
			return false;
		}
		foreach ( $entries as $sibling ) {
			if ( $sibling['path'] === $relative && $sibling['source'] === $entry['source'] && $sibling['naming'] === $entry['naming'] ) {
				return hash_file( 'sha256', $path ) === $sibling['hash'];
			}
		}
		return false;
	}
}
