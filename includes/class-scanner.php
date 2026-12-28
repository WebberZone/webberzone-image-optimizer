<?php
/**
 * Media library scanning.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer;

use WebberZone\Image_Optimizer\Util\Helpers;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Finds convertible attachments via direct queries to avoid loading post objects.
 *
 * @since 1.0.0
 */
class Scanner {

	/**
	 * How many IDs to insert into the queue per statement.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const CHUNK = 500;

	/**
	 * Maximum candidate IDs examined in one retry query.
	 *
	 * @var int
	 */
	const REQUEUE_CHUNK = 100;

	/**
	 * Cron hook for continuing automatic requeue scans.
	 *
	 * @var string
	 */
	const REQUEUE_HOOK = 'wzio_scan_requeue';

	/**
	 * Checkpoint for the manual retry phase shared by the bulk entry points.
	 *
	 * @var string
	 */
	const RETRY_CURSOR = 'wzio_retry_cursor';

	/**
	 * Wall-clock budget for one scanning pass.
	 *
	 * @since 1.0.2
	 * @var int
	 */
	const MAX_SCAN_SECONDS = 10;

	/**
	 * Options that checkpoint each requeue scan.
	 *
	 * @var array<string, string>
	 */
	private const REQUEUE_CURSORS = array(
		'png'         => 'wzio_png_requeue_cursor',
		'unsupported' => 'wzio_encoder_requeue_cursor',
		'retry'       => self::RETRY_CURSOR,
	);

	/**
	 * How long the candidate count is trusted.
	 *
	 * @since 1.0.2
	 * @var int
	 */
	const CANDIDATE_TTL = HOUR_IN_SECONDS;

	/**
	 * How long the optimized count is trusted while a run is in progress.
	 *
	 * @since 1.0.2
	 * @var int
	 */
	const OPTIMIZED_TTL = MINUTE_IN_SECONDS;

	/**
	 * Count the attachments the plugin could convert.
	 *
	 * @since 1.0.0
	 *
	 * @return int Attachment count.
	 */
	public static function count_candidates(): int {
		global $wpdb;

		$mimes  = Converter::source_mime_types();
		$key    = 'wzio_count_candidates' . ( in_array( 'image/webp', $mimes, true ) ? '_avif' : '_webp' );
		$cached = get_transient( $key );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$placeholders = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ({$placeholders})",
				$mimes
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

		set_transient( $key, $count, self::CANDIDATE_TTL );

		return $count;
	}

	/**
	 * Count the attachments that already carry a conversion record.
	 *
	 * @since 1.0.0
	 *
	 * @return int Attachment count.
	 */
	public static function count_optimized(): int {
		global $wpdb;

		$mimes  = Converter::source_mime_types();
		$key    = 'wzio_count_optimized' . ( in_array( 'image/webp', $mimes, true ) ? '_avif' : '_webp' );
		$cached = get_transient( $key );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$placeholders = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );

		// Join posts so records left behind by deleted attachments cannot push the count past the candidate count.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT m.post_id) FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key = %s AND p.post_type = 'attachment' AND p.post_mime_type IN ({$placeholders})",
				array_merge( array( Attachment_Meta::META_KEY ), $mimes )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Not invalidated per conversion: that would uncache it exactly during a bulk run.
		set_transient( $key, $count, self::OPTIMIZED_TTL );

		return $count;
	}

	/**
	 * Sum the source bytes and bytes saved across every conversion record.
	 *
	 * @since 1.1.2
	 *
	 * @return array{source: int, saved: int, formats: array<string, int>, copies: int} Byte totals.
	 */
	public static function get_byte_totals(): array {
		global $wpdb;

		$cached = get_transient( 'wzio_byte_totals' );

		if ( is_array( $cached ) && isset( $cached['copies'] ) ) {
			return $cached;
		}

		// Stats polls run every step of a bulk run, so the upgrade backfill gets a small slice of each.
		$complete = self::backfill_byte_totals( 2 );

		$keys = array( Attachment_Meta::SOURCE_META_KEY, Attachment_Meta::SAVED_META_KEY );

		foreach ( Helpers::get_formats() as $format ) {
			$keys[] = Attachment_Meta::FORMAT_META_PREFIX . $format;
		}

		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_key, SUM( CAST( m.meta_value AS UNSIGNED ) ) AS total FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment'
				WHERE m.meta_key IN ( {$placeholders} ) GROUP BY m.meta_key",
				$keys
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$sums = array();

		foreach ( $rows as $row ) {
			$sums[ $row->meta_key ] = (int) $row->total;
		}

		$formats = array();

		foreach ( Helpers::get_formats() as $format ) {
			$formats[ $format ] = $sums[ Attachment_Meta::FORMAT_META_PREFIX . $format ] ?? 0;
		}

		$totals = array(
			'source'  => $sums[ Attachment_Meta::SOURCE_META_KEY ] ?? 0,
			'saved'   => $sums[ Attachment_Meta::SAVED_META_KEY ] ?? 0,
			'formats' => $formats,
			'copies'  => array_sum( $formats ),
		);

		if ( $complete ) {
			set_transient( 'wzio_byte_totals', $totals, self::OPTIMIZED_TTL );
		}

		return $totals;
	}

	/**
	 * Write byte totals for records stored before they were tracked.
	 *
	 * @since 1.1.2
	 *
	 * @param int $time_limit Seconds to spend before deferring the rest to a later call.
	 * @return bool True when no record is left without totals.
	 */
	public static function backfill_byte_totals( int $time_limit = 10 ): bool {
		global $wpdb;

		$started = microtime( true );

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT d.post_id FROM {$wpdb->postmeta} d
					LEFT JOIN {$wpdb->postmeta} s ON s.post_id = d.post_id AND s.meta_key = %s
					WHERE d.meta_key = %s AND s.meta_id IS NULL
					LIMIT 500",
					Attachment_Meta::FORMAT_META_PREFIX . Helpers::get_formats()[0],
					Attachment_Meta::META_KEY
				)
			);

			foreach ( $ids as $id ) {
				if ( microtime( true ) - $started >= $time_limit ) {
					return false;
				}

				Attachment_Meta::set_byte_totals( (int) $id, Attachment_Meta::get( (int) $id ) );
			}

			if ( count( $ids ) < 500 ) {
				return true;
			}
		} while ( microtime( true ) - $started < $time_limit );

		return false;
	}

	/**
	 * Discard the cached library-wide counts.
	 *
	 * @since 1.0.2
	 *
	 * @return void
	 */
	public static function flush_counts(): void {
		delete_transient( 'wzio_count_candidates_avif' );
		delete_transient( 'wzio_count_candidates_webp' );
		delete_transient( 'wzio_count_optimized_avif' );
		delete_transient( 'wzio_count_optimized_webp' );
		delete_transient( 'wzio_byte_totals' );
	}

	/**
	 * Queue PNG attachments the lossy fallback may now rescue.
	 *
	 * @since 1.1.1
	 *
	 * @param bool $defer Whether to defer work beyond a short time budget.
	 * @return int Attachments queued before returning.
	 */
	public static function requeue_png_skips( bool $defer = false ): int {
		return self::run_requeue( 'png', true, $defer ? 2 : INF );
	}

	/**
	 * Queue attachments skipped for want of an encoder that now exists.
	 *
	 * @since 1.1.2
	 *
	 * @param bool $defer Whether to defer work beyond a short time budget.
	 * @return int Attachments queued before returning.
	 */
	public static function requeue_unsupported_skips( bool $defer = false ): int {
		$available = array_filter(
			Converter::get_args()['formats'],
			static function ( string $format ): bool {
				return null !== Capabilities::get_driver( $format );
			}
		);

		return $available ? self::run_requeue( 'unsupported', true, $defer ? 2 : INF ) : 0;
	}

	/**
	 * Start or continue retrying skipped or failed images.
	 *
	 * @since 1.1.2
	 *
	 * @param bool $defer Whether to defer work beyond a short time budget.
	 * @return int Attachments queued before returning.
	 */
	public static function requeue_retryable( bool $defer = false ): int {
		return self::run_requeue( 'retry', true, $defer ? 2 : INF );
	}

	/**
	 * Advance a deferred requeue scan and schedule its next pass.
	 *
	 * @param string $mode Type of result to retry.
	 * @param bool   $start Whether to start a scan.
	 * @param float  $budget Seconds before deferring the rest of the scan.
	 * @return int Attachments queued in this pass.
	 */
	public static function run_requeue( string $mode, bool $start = false, float $budget = 2 ): int {
		if ( ! isset( self::REQUEUE_CURSORS[ $mode ] ) ) {
			return 0;
		}

		$pass = self::advance_requeue( $mode, microtime( true ) + $budget, $start );
		if ( ! $pass['done'] ) {
			self::schedule_requeue( $mode, $pass['restart'] );
		}

		return $pass['queued'];
	}

	/**
	 * Advance one time-bounded scan and save its cursor for any entry point.
	 *
	 * @param string $mode Type of result to retry.
	 * @param float  $deadline Wall-clock deadline.
	 * @param bool   $start Whether to start a scan.
	 * @return array{queued: int, done: bool, restart: bool} Scan result.
	 */
	private static function advance_requeue( string $mode, float $deadline, bool $start = false ): array {
		global $wpdb;

		$option = self::REQUEUE_CURSORS[ $mode ];
		$result = array(
			'queued'  => 0,
			'done'    => true,
			'restart' => false,
		);

		if ( ! $start && false === get_option( $option ) ) {
			return $result;
		}

		$lock = 'wzio_scan_' . md5( $wpdb->dbname . ':' . $wpdb->prefix . ':' . $mode );

		$wait = INF === $deadline ? self::MAX_SCAN_SECONDS : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, $wait ) ) ) {
			$result['done']    = false;
			$result['restart'] = $start;
			return $result;
		}

		try {
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$cursor = get_option( $option );

			if ( 'png' === $mode && ( ! \wzio_get_option( 'lossless_png', true ) || (int) \wzio_get_option( 'png_lossy_quality', 95 ) < 1 ) ) {
				delete_option( $option );
				return $result;
			}

			if ( $start && ( 'retry' !== $mode || false === $cursor ) ) {
				$cursor = 0;
				update_option( $option, $cursor, false );
			}

			if ( false !== $cursor ) {
				do {
					$pass              = self::requeue_page( $mode, (int) $cursor );
					$result['queued'] += $pass['queued'];
					$result['done']    = $pass['done'];
					$cursor            = $pass['after_id'];

					if ( $pass['done'] ) {
						delete_option( $option );
					} else {
						update_option( $option, $cursor, false );
					}
				} while ( ! $pass['done'] && ! $pass['failed'] && microtime( true ) < $deadline );
			}
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}

		if ( $result['queued'] > 0 ) {
			Processor::maybe_schedule();
		}

		return $result;
	}

	/**
	 * Test retry predicates against one ID page and queue matching attachments.
	 *
	 * @param string $mode Type of result to retry.
	 * @param int    $after_id Last candidate examined.
	 * @return array{queued: int, after_id: int, done: bool, failed: bool} Pass result.
	 */
	private static function requeue_page( string $mode, int $after_id ): array {
		global $wpdb;

		$result = array(
			'queued'   => 0,
			'after_id' => $after_id,
			'done'     => false,
			'failed'   => true,
		);

		if ( ! Database::is_installed() ) {
			return $result;
		}

		$candidates = self::get_candidate_ids( self::REQUEUE_CHUNK, $after_id, false );
		if ( ! $candidates && $wpdb->last_error ) {
			return $result;
		}

		$ids = array();

		if ( $candidates ) {
			$retry        = 'retry' === $mode;
			$pattern      = 'png' === $mode ? 's:6:"larger"' : ( $retry ? 's:4:"skip"' : 's:11:"unsupported"' );
			$placeholders = implode( ',', array_fill( 0, count( $candidates ), '%d' ) );
			$args         = array_merge( $candidates, array( Attachment_Meta::META_KEY, '%' . $wpdb->esc_like( $pattern ) . '%' ) );
			$predicate    = 'm.meta_value LIKE %s';
			$mime         = 'png' === $mode ? "AND p.post_mime_type = 'image/png'" : '';
			$failed       = '';

			if ( $retry ) {
				$predicate .= ' OR m.meta_value LIKE %s';
				$failed     = 'OR EXISTS (SELECT 1 FROM %i q WHERE q.attachment_id = p.ID AND q.status = %s)';
				$args       = array_merge( $args, array( '%' . $wpdb->esc_like( 's:5:"error"' ) . '%', Database::get_table(), Queue::FAILED ) );
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID IN ({$placeholders}) {$mime}
					 AND ( EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND ({$predicate})) {$failed} )",
					$args
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

			if ( $wpdb->last_error || ! Queue::add_retry_candidates( array_map( 'intval', $ids ), $retry ) ) {
				return $result;
			}

			$result['after_id'] = (int) end( $candidates );
		}

		$result['queued'] = count( $ids );
		$result['done']   = count( $candidates ) < self::REQUEUE_CHUNK;
		$result['failed'] = false;

		return $result;
	}

	/**
	 * Cancel deferred requeue scans.
	 *
	 * @return void
	 */
	public static function cancel_requeues(): void {
		foreach ( self::REQUEUE_CURSORS as $option ) {
			delete_option( $option );
		}
		self::pause_requeues();
	}

	/**
	 * Pause scheduled scans while retaining checkpoints.
	 *
	 * @return void
	 */
	public static function pause_requeues(): void {
		wp_unschedule_hook( self::REQUEUE_HOOK );
	}

	/**
	 * Rearm scans saved before plugin deactivation.
	 *
	 * @return void
	 */
	public static function resume_requeues(): void {
		foreach ( self::REQUEUE_CURSORS as $mode => $option ) {
			if ( false !== get_option( $option ) ) {
				self::schedule_requeue( $mode );
			}
		}
	}

	/**
	 * Schedule a scan continuation if one is not pending.
	 *
	 * @param string $mode Type of result to retry.
	 * @param bool   $start Whether the next pass should start the scan.
	 * @return void
	 */
	private static function schedule_requeue( string $mode, bool $start = false ): void {
		$args = array( $mode, $start );

		if ( ! wp_next_scheduled( self::REQUEUE_HOOK, $args ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::REQUEUE_HOOK, $args );
		}
	}

	/**
	 * Get a page of attachment IDs that could be converted.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $limit          Maximum IDs to return.
	 * @param int    $after_id       Only return IDs greater than this.
	 * @param bool   $only_unhandled Whether to skip attachments that already have a record.
	 * @param array  $overrides Conversion overrides.
	 * @param string $required_meta Only include attachments with this meta key.
	 * @return array<int, int> Attachment IDs, ascending.
	 */
	public static function get_candidate_ids( int $limit = 500, int $after_id = 0, bool $only_unhandled = true, array $overrides = array(), string $required_meta = '' ): array {
		global $wpdb;

		$mimes        = Converter::source_mime_types( Converter::get_args( $overrides )['formats'] );
		$placeholders = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );

		$join  = '';
		$where = '';
		$args  = $mimes;

		if ( $only_unhandled ) {
			$join  = "LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s";
			$where = 'AND m.post_id IS NULL';
			$args  = array_merge( array( Attachment_Meta::META_KEY ), $args );
		}

		if ( '' !== $required_meta ) {
			$where .= " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} required WHERE required.post_id = p.ID AND required.meta_key = %s)";
			$args[] = $required_meta;
		}

		$args[] = $after_id;
		$args[] = $limit;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 {$join}
				 WHERE p.post_type = 'attachment'
				 AND p.post_mime_type IN ({$placeholders})
				 {$where}
				 AND p.ID > %d
				 ORDER BY p.ID ASC
				 LIMIT %d",
				$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Get a page of attachment IDs holding copies made with older settings.
	 *
	 * @since 1.2.0
	 *
	 * @param int   $limit    Maximum IDs to return.
	 * @param int   $after_id Only return IDs greater than this.
	 * @param array $overrides Conversion argument overrides.
	 * @return array{ids: array<int, int>, last: int, exhausted: bool} Matching IDs, the last ID examined and whether the library ran out.
	 */
	public static function get_outdated_ids( int $limit = 500, int $after_id = 0, array $overrides = array() ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, p.post_mime_type FROM {$wpdb->postmeta} m
				 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				 WHERE m.meta_key = %s AND m.post_id > %d AND p.post_type = 'attachment' AND p.post_status <> 'trash'
				 ORDER BY m.post_id ASC
				 LIMIT %d",
				Attachment_Meta::META_KEY,
				$after_id,
				$limit
			)
		);

		if ( empty( $rows ) ) {
			return array(
				'ids'       => array(),
				'last'      => $after_id,
				'exhausted' => true,
			);
		}

		update_meta_cache( 'post', wp_list_pluck( $rows, 'post_id' ) );

		$args  = Converter::get_args( $overrides );
		$mimes = Converter::source_mime_types( $args['formats'] );
		$ids   = array();

		foreach ( $rows as $row ) {
			$id = (int) $row->post_id;

			if ( in_array( $row->post_mime_type, $mimes, true ) && Attachment_Meta::is_outdated( Attachment_Meta::get( $id ), $args, (string) $row->post_mime_type ) ) {
				$ids[] = $id;
			}
		}

		return array(
			'ids'       => $ids,
			'last'      => (int) end( $rows )->post_id,
			'exhausted' => count( $rows ) < $limit,
		);
	}

	/**
	 * Fill the queue with every attachment that still needs work.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $force    Whether to include attachments that already have a record.
	 * @param bool $outdated Whether to queue only attachments made with older settings.
	 * @return int Number of attachments queued.
	 */
	public static function enqueue_all( bool $force = false, bool $outdated = false ): int {
		$pass = self::enqueue_batch( 0, $force, INF, $outdated );

		return $pass['queued'];
	}

	/**
	 * Queue one time-bounded page of attachments that still need work.
	 *
	 * @since 1.0.2
	 *
	 * @param int        $after_id Cursor; only attachments above this ID are considered.
	 * @param bool       $force    Whether to include attachments that already have a record.
	 * @param float|null $deadline Wall-clock deadline, or null for the default budget.
	 * @param bool       $outdated Whether to queue only attachments made with older settings.
	 * @param bool       $retry    Whether to start a retry phase before the normal scan.
	 * @return array{queued: int, after_id: int, done: bool} Pass result.
	 */
	public static function enqueue_batch( int $after_id = 0, bool $force = false, ?float $deadline = null, bool $outdated = false, bool $retry = false ): array {
		$outdated = $outdated && ! $force;
		$deadline = null === $deadline ? microtime( true ) + self::MAX_SCAN_SECONDS : $deadline;
		$queued   = 0;
		$found    = 0;

		if ( 0 === $after_id ) {
			foreach ( array( 'retry', 'png', 'unsupported' ) as $mode ) {
				$pass    = self::advance_requeue( $mode, $deadline, 'retry' === $mode && $retry );
				$queued += $pass['queued'];

				if ( ! $pass['done'] ) {
					return array(
						'queued'   => $queued,
						'after_id' => 0,
						'done'     => false,
					);
				}
			}
		}

		if ( $outdated ) {
			do {
				$page = self::get_outdated_ids( self::CHUNK, $after_id );

				if ( ! empty( $page['ids'] ) ) {
					Queue::add( $page['ids'], true, false, true );
					$queued += count( $page['ids'] );
				}

				$after_id = $page['last'];
			} while ( ! $page['exhausted'] && microtime( true ) < $deadline );

			return array(
				'queued'   => $queued,
				'after_id' => $after_id,
				'done'     => $page['exhausted'],
			);
		}

		do {
			$ids   = self::get_candidate_ids( self::CHUNK, $after_id, ! $force );
			$found = count( $ids );

			if ( 0 === $found ) {
				break;
			}

			Queue::add( $ids, $force, $force );

			$queued  += $found;
			$after_id = (int) end( $ids );
		} while ( self::CHUNK === $found && microtime( true ) < $deadline );

		return array(
			'queued'   => $queued,
			'after_id' => $after_id,
			'done'     => self::CHUNK !== $found,
		);
	}
}
