<?php
/**
 * Attachment lifecycle integration.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer;

use WebberZone\Image_Optimizer\Util\Hook_Registry;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Keeps the sidecars in step with the attachments they belong to.
 *
 * @since 1.0.0
 */
class Attachment_Hooks {

	/**
	 * Attachments whose incremental metadata has been saved by core.
	 *
	 * @var array<int, array<int, bool>>
	 */
	private $generating = array();

	/**
	 * Generated metadata awaiting core's final save.
	 *
	 * @var array<int, array<int, array>>
	 */
	private $generated = array();

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		Hook_Registry::add_filter( 'wp_calculate_image_srcset', array( Original_Optimizer::class, 'filter_srcset' ), 10, 5 );
		Hook_Registry::add_filter( 'wp_image_editors', array( Original_Optimizer::class, 'image_editors' ) );
		// WP-CLI, REST and direct option writes bypass the disabled checkbox on the settings screen.
		Hook_Registry::add_filter( 'pre_update_option_wzio_settings', array( Original_Optimizer::class, 'guard_png_setting' ) );
		Hook_Registry::add_filter( 'wzio_get_option_compress_png_originals', array( Original_Optimizer::class, 'filter_png_setting' ) );
		Hook_Registry::add_filter( 'big_image_size_threshold', array( $this, 'maximum_image_dimension' ), 10, 4 );
		Hook_Registry::add_filter( 'wp_update_attachment_metadata', array( $this, 'on_metadata_updated' ), 9999, 2 );
		Hook_Registry::add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_metadata_generated' ), PHP_INT_MAX, 2 );
		Hook_Registry::add_action( 'shutdown', array( $this, 'queue_interrupted_generation' ) );

		Hook_Registry::add_filter( 'pre_delete_attachment', array( Original_Optimizer::class, 'prepare_delete' ), 10, 2 );
		Hook_Registry::add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ) );
		Hook_Registry::add_action( 'deleted_post', array( Original_Optimizer::class, 'release_delete_lock' ) );
		Hook_Registry::add_action( 'add_attachment', array( Scanner::class, 'flush_counts' ) );
	}

	/**
	 * Apply the configured upload dimension without replacing the default filter value.
	 *
	 * @since 1.2.0
	 * @param int|false $threshold Incoming threshold.
	 * @param array     $imagesize Image dimensions.
	 * @param string    $file Upload path.
	 * @param int       $attachment_id Attachment ID.
	 * @return int|false Upload threshold.
	 */
	public function maximum_image_dimension( $threshold, $imagesize = array(), $file = '', $attachment_id = 0 ) {
		unset( $imagesize, $file );
		if ( $attachment_id && wp_get_attachment_metadata( (int) $attachment_id ) ) {
			return $threshold;
		}
		if ( \wzio_get_option( 'disable_image_scaling', false ) ) {
			return false;
		}

		$dimension = \wzio_get_option( 'maximum_image_dimension', 0 );
		$dimension = is_scalar( $dimension ) ? absint( $dimension ) : 0;

		return $dimension > 0 ? $dimension : $threshold;
	}

	/**
	 * Convert or queue changed files when core saves finalized metadata.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $data          Attachment metadata about to be stored.
	 * @param int   $attachment_id Attachment ID.
	 * @return mixed Attachment metadata.
	 */
	public function on_metadata_updated( $data, $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		if ( Original_Optimizer::$updating_metadata || ! is_array( $data ) || ! Converter::is_convertible_attachment( $attachment_id ) ) {
			return $data;
		}

		$site = get_current_blog_id();

		if ( isset( $this->generated[ $site ][ $attachment_id ] ) ) {
			$generated = $this->generated[ $site ][ $attachment_id ];
			unset( $this->generated[ $site ][ $attachment_id ] );

			if ( $generated === $data ) {
				return $data;
			}
		}

		// Core checkpoints successful sizes before it applies the generation filter.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$calls  = array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 ), 'function' );
		$update = array_search( 'wp_update_attachment_metadata', $calls, true );

		if ( false !== $update
			&& in_array( $calls[ $update + 1 ] ?? '', array( '_wp_make_subsizes', 'wp_create_image_subsizes' ), true )
			&& array_intersect( array_slice( $calls, $update + 2 ), array( 'wp_generate_attachment_metadata', 'wp_update_image_subsizes' ) )
		) {
			$this->generating[ $site ][ $attachment_id ] = true;
			return $data;
		}

		return $this->process_metadata( $data, $attachment_id );
	}

	/**
	 * Process the complete set of generated sizes before core's final metadata save.
	 *
	 * @param mixed $data Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return mixed Attachment metadata.
	 */
	public function on_metadata_generated( $data, int $attachment_id ) {
		$site = get_current_blog_id();
		if ( is_array( $data ) && isset( $this->generating[ $site ][ $attachment_id ] ) ) {
			$data = $this->process_metadata( $data, $attachment_id );
			unset( $this->generating[ $site ][ $attachment_id ] );
			$this->generated[ $site ][ $attachment_id ] = $data;
		}

		return $data;
	}

	/**
	 * Queue sizes saved before core generation was interrupted.
	 *
	 * @return void
	 */
	public function queue_interrupted_generation(): void {
		foreach ( $this->generating as $site => $ids ) {
			if ( ! $ids ) {
				continue;
			}

			$switched = is_multisite() && get_current_blog_id() !== $site;
			if ( $switched ) {
				switch_to_blog( $site );
			}

			Queue::add_retry_candidates( array_keys( $ids ), false );
			Processor::maybe_schedule();

			if ( $switched ) {
				restore_current_blog();
			}
		}

		$this->generating = array();
	}

	/**
	 * Convert or queue all files in finalized metadata.
	 *
	 * @param array $data Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array Attachment metadata.
	 */
	private function process_metadata( array $data, int $attachment_id ): array {
		Original_Optimizer::locked(
			$attachment_id,
			static function () use ( $attachment_id, $data ) {
				Original_Optimizer::retire_regenerated( $attachment_id, $data );
			}
		);

		if ( ! \wzio_get_option( 'convert_on_upload', true ) ) {
			Queue::add( array( $attachment_id ) );
			Processor::maybe_schedule();

			return $data;
		}

		Converter::convert_attachment( $attachment_id, array(), $data );

		return Original_Optimizer::reconcile_metadata( $attachment_id, $data );
	}

	/**
	 * Remove sidecars and the queue row before attachment files disappear.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function on_delete_attachment( $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		Original_Optimizer::delete_backups( $attachment_id );
		Converter::delete_sidecars( $attachment_id );
		Queue::remove( $attachment_id );
		Scanner::flush_counts();
	}
}
