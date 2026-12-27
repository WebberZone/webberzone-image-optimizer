<?php
/**
 * Conversion queue.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Manages one queue row per attachment and its files.
 *
 * @since 1.0.0
 */
class Queue {


	/**
	 * Waiting to be processed.
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	const PENDING = 'pending';

	/**
	 * Claimed by a worker.
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	const PROCESSING = 'processing';

	/**
	 * Finished successfully.
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	const DONE = 'done';

	/**
	 * Finished with an error.
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	const FAILED = 'failed';

	/**
	 * Nothing to do for this attachment.
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	const SKIPPED = 'skipped';

	/**
	 * Maximum times a failing attachment is retried before it is left alone.
	 *
	 * @since 1.0.0
	 * @var   int
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * Clear previous skips and errors when the worker claims the attachment.
	 *
	 * @var int
	 */
	const RETRY_MODE = 4;

	/**
	 * Low bits of reencode hold the active conversion mode.
	 *
	 * @var int
	 */
	const MODE_MASK = 7;

	/**
	 * Follow-up flags request a new pass without changing a worker's claim.
	 *
	 * @var int
	 */
	private const NEXT_REQUEUE = 8;
	private const NEXT_RETRY   = 16;

	/**
	 * Add attachments, resetting existing rows only when requeued.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<int, int> $attachment_ids Attachment IDs.
	 * @since 1.1.2 Added the `$reencode` parameter.
	 *
	 * @param  bool            $requeue        Whether to requeue rows that already finished.
	 * @param  bool            $reencode       Whether the next pass should re-encode copies that are already up to date.
	 * @param  bool            $outdated       Whether to re-encode only copies with changed settings.
	 * @return int Number of rows written.
	 */
	public static function add( array $attachment_ids, bool $requeue = false, bool $reencode = false, bool $outdated = false ): int {
		$mode   = $reencode ? 1 : ( $outdated ? 2 : 0 );
		$result = self::write( $attachment_ids, $requeue, $mode );

		return false === $result ? 0 : $result;
	}

	/**
	 * Queue a bounded page of retry candidates.
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 * @param bool  $clear_results Whether the worker should clear existing skips and errors.
	 * @return bool Whether the queue write succeeded.
	 */
	public static function add_retry_candidates( array $attachment_ids, bool $clear_results ): bool {
		return false !== self::write( $attachment_ids, true, $clear_results ? self::RETRY_MODE : 0, true );
	}

	/**
	 * Write queue rows.
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 * @param bool  $requeue Whether to reset existing rows.
	 * @param int   $mode Conversion mode.
	 * @param bool  $keep_claimed Whether to defer changes to rows managed by a worker.
	 * @return int|false Affected rows, or false on failure.
	 */
	private static function write( array $attachment_ids, bool $requeue, int $mode, bool $keep_claimed = false ) {
		global $wpdb;

		$attachment_ids = array_values( array_unique( array_filter( array_map( 'intval', $attachment_ids ) ) ) );

		if ( empty( $attachment_ids ) ) {
			return 0;
		}

		if ( ! Database::is_installed() ) {
			return false;
		}

		$attachment_ids = self::filter_sources( $attachment_ids );
		if ( ! $attachment_ids ) {
			return 0;
		}

		$table = Database::get_table();
		$now   = current_time( 'mysql' );
		$rows  = array();

		foreach ( $attachment_ids as $id ) {
			$rows[] = $mode
				? $wpdb->prepare( '(%d, %s, 0, 0, %s, %s, %s, %d)', $id, self::PENDING, '', $now, $now, $mode )
				: $wpdb->prepare( '(%d, %s, 0, 0, %s, %s, %s)', $id, self::PENDING, '', $now, $now );
		}

		$values = implode( ',', $rows );

		// Omit reencode from plain inserts so they can run before the schema upgrade.
		$columns = $mode ? ', reencode' : '';
		$sql     = "INSERT INTO `{$table}` (attachment_id, status, attempts, saved, error, created, updated{$columns}) VALUES {$values} ";

		if ( $requeue ) {
			// A pending force or outdated pass can also clear retryable results.
			$keep     = $keep_claimed ? "status = 'processing'" : 'FALSE';
			$on_retry = $mode ? "IF( status = 'pending', reencode | VALUES(reencode), VALUES(reencode) )" : 'reencode';
			$next     = self::RETRY_MODE === $mode ? self::NEXT_RETRY : self::NEXT_REQUEUE;
			$sql     .= 'ON DUPLICATE KEY UPDATE ';
			if ( $keep_claimed || $mode ) {
				$sql .= "reencode = IF( {$keep}, reencode | {$next}, {$on_retry} ), ";
			}
			$sql .= "attempts = IF( {$keep}, attempts, 0 ), error = IF( {$keep}, error, VALUES(error) ), updated = IF( {$keep}, updated, VALUES(updated) ), status = IF( {$keep}, status, VALUES(status) )";
		} else {
			// Touching `id` is the standard no-op that keeps a duplicate from erroring.
			$sql .= 'ON DUPLICATE KEY UPDATE id = id';
		}

     // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$result = $wpdb->query( $sql );

		if ( $result > 0 ) {
			self::flush_counts();
		}

		return false === $result ? false : (int) $result;
	}

	/**
	 * Exclude WebP sources in one query before queueing or resetting retry data.
	 *
	 * @since 1.3.5
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return int[] Eligible IDs.
	 */
	public static function filter_sources( array $ids ): array {
		global $wpdb;

		if ( ! $ids || in_array( 'image/webp', Converter::source_mime_types(), true ) ) {
			return $ids;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$excluded = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_mime_type = 'image/webp' AND ID IN ({$placeholders})", $ids ) );

		return array_values( array_diff( $ids, $excluded ) );
	}

	/**
	 * Claim the next batch of pending rows.
	 *
	 * @since 1.0.0
	 *
	 * @param  int $limit Maximum rows to claim.
	 * @return array<int, object> Claimed rows.
	 */
	public static function claim( int $limit ): array {
		global $wpdb;

		if ( $limit < 1 || ! Database::is_installed() ) {
			return array();
		}

		$table = Database::get_table();

     // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM `{$table}` WHERE status = %s ORDER BY id ASC LIMIT %d",
				self::PENDING,
				$limit
			)
		);

		if ( empty( $ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// The status guard lets only the first concurrent InnoDB update claim rows.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, updated = %s WHERE id IN ({$placeholders}) AND status = %s",
				array_merge( array( self::PROCESSING, current_time( 'mysql' ) ), $ids, array( self::PENDING ) )
			)
		);

		if ( 0 === (int) $claimed ) {
			self::flush_counts();

			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE id IN ({$placeholders}) AND status = %s ORDER BY id ASC",
				array_merge( $ids, array( self::PROCESSING ) )
			)
		);
     // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::flush_counts();

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Get the current status of an attachment's row.
	 *
	 * @since 1.0.0
	 *
	 * @param  int $attachment_id Attachment ID.
	 * @return string Status, or an empty string when there is no row.
	 */
	public static function get_status( int $attachment_id ): string {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return '';
		}

		$table = Database::get_table();

     // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM `{$table}` WHERE attachment_id = %d", $attachment_id ) );

		return null === $status ? '' : (string) $status;
	}

	/**
	 * Get the row ID for an attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param  int $attachment_id Attachment ID.
	 * @return int Row ID, or 0 when there is no row.
	 */
	public static function get_id( int $attachment_id ): int {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return 0;
		}

		$table = Database::get_table();

     // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE attachment_id = %d", $attachment_id ) );
	}

	/**
	 * Claim the pending row for one specific attachment, bypassing queue order.
	 *
	 * @since 1.0.0
	 *
	 * @param  int $attachment_id Attachment ID.
	 * @return object|null Claimed row, or null when nothing was pending for it.
	 */
	public static function claim_attachment( int $attachment_id ) {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return null;
		}

		$table = Database::get_table();

     // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, updated = %s WHERE attachment_id = %d AND status = %s",
				self::PROCESSING,
				current_time( 'mysql' ),
				$attachment_id,
				self::PENDING
			)
		);

		if ( 0 === (int) $claimed ) {
			self::flush_counts();

			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE attachment_id = %d AND status = %s",
				$attachment_id,
				self::PROCESSING
			)
		);
     // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::flush_counts();

		return $row;
	}

	/**
	 * Record the outcome of a claimed row.
	 *
	 * @since 1.0.0
	 *
	 * @param  int    $id     Queue row ID.
	 * @param  string $status New status.
	 * @param  int    $saved  Bytes saved.
	 * @param  string $error  Error message, if any.
	 * @param  int    $source Total source bytes considered.
	 * @return void
	 */
	public static function complete( int $id, string $status, int $saved = 0, string $error = '', int $source = 0 ): void {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return;
		}

		$failed     = (int) ( self::FAILED === $status );
		$followup   = self::NEXT_REQUEUE;
		$retry      = self::NEXT_RETRY;
		$retry_mode = self::RETRY_MODE;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET
				 status = CASE WHEN reencode >= {$followup} OR (%d AND attempts + 1 < %d) THEN %s ELSE %s END,
				 attempts = IF(reencode >= {$followup}, 0, attempts + %d),
				 error = IF(reencode >= {$followup}, '', %s),
				 saved = IF(%d, saved, %d), source_bytes = IF(%d, source_bytes, %d),
				 updated = %s,
				 reencode = CASE WHEN reencode >= {$retry} THEN {$retry_mode} WHEN reencode >= {$followup} THEN 0 WHEN status = %s THEN reencode ELSE 0 END
				 WHERE id = %d",
				Database::get_table(),
				$failed,
				self::MAX_ATTEMPTS,
				self::PENDING,
				$status,
				$failed,
				mb_substr( $error, 0, 250 ),
				$failed,
				$saved,
				$failed,
				$source,
				current_time( 'mysql' ),
				self::PENDING,
				$id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::flush_counts();
	}

	/**
	 * Requeue stale claims left by terminated workers.
	 *
	 * @since 1.0.0
	 *
	 * @param  int $older_than_seconds Age in seconds after which a claim is stale.
	 * @return int Rows released.
	 */
	public static function release_stale( int $older_than_seconds = 600 ): int {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return 0;
		}

		$table      = Database::get_table();
		$cutoff     = gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) - $older_than_seconds ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$now        = current_time( 'mysql' );
		$followup   = self::NEXT_REQUEUE;
		$retry      = self::NEXT_RETRY;
		$retry_mode = self::RETRY_MODE;

     // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
		// A worker killed mid-row never reported its attempt. Counting it here is what
		// stops an image that kills every worker from being claimed forever.
		$exhausted = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, attempts = attempts + 1, error = %s, updated = %s WHERE status = %s AND updated < %s AND attempts + 1 >= %d AND reencode < {$followup}",
				self::FAILED,
				__( 'The worker stopped before this image finished.', 'webberzone-image-optimizer' ),
				$now,
				self::PROCESSING,
				$cutoff,
				self::MAX_ATTEMPTS
			)
		);

		$released = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, attempts = IF(reencode >= {$followup}, 0, attempts + 1), updated = %s,
				 reencode = CASE WHEN reencode >= {$retry} THEN {$retry_mode} WHEN reencode >= {$followup} THEN 0 ELSE reencode END WHERE status = %s AND updated < %s",
				self::PENDING,
				$now,
				self::PROCESSING,
				$cutoff
			)
		);
     // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( $released || $exhausted ) {
			self::flush_counts();
		}

		return false === $released ? 0 : (int) $released;
	}

	/**
	 * Hand a claimed row back for the next batch without counting an attempt.
	 *
	 * Used when the worker yields on its own deadline, which is a deliberate stop
	 * rather than a failure, so the row keeps its full retry budget.
	 *
	 * @since 1.1.0
	 *
	 * @param  int $id Queue row ID.
	 * @return void
	 */
	public static function defer( int $id ): void {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return;
		}

		$table = Database::get_table();

     // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, updated = %s WHERE id = %d",
				self::PENDING,
				current_time( 'mysql' ),
				$id
			)
		);
     // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::flush_counts();
	}

	/**
	 * Count the rows in each status.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, int> Status to count, plus a `total` key.
	 */
	public static function get_counts(): array {
		global $wpdb;

		$empty = array(
			self::PENDING    => 0,
			self::PROCESSING => 0,
			self::DONE       => 0,
			self::FAILED     => 0,
			self::SKIPPED    => 0,
			'total'          => 0,
		);

		if ( ! Database::is_installed() ) {
			return $empty;
		}

		$cached = wp_cache_get( 'queue_counts', 'wzio' );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$table = Database::get_table();

     // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS num, SUM(saved) AS saved, SUM(source_bytes) AS source_bytes FROM `{$table}` GROUP BY status" );

		$counts                 = $empty;
		$counts['bytes_saved']  = 0;
		$counts['bytes_source'] = 0;

		foreach ( (array) $rows as $row ) {
			$status = (string) $row->status;

			if ( isset( $counts[ $status ] ) ) {
				$counts[ $status ] = (int) $row->num;
			}

			$counts['total']        += (int) $row->num;
			$counts['bytes_saved']  += (int) $row->saved;
			$counts['bytes_source'] += (int) $row->source_bytes;
		}

		wp_cache_set( 'queue_counts', $counts, 'wzio', MINUTE_IN_SECONDS );

		return $counts;
	}

	/**
	 * Discard the cached status counts.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function flush_counts(): void {
		wp_cache_delete( 'queue_counts', 'wzio' );
	}

	/**
	 * Count pending and processing rows using the status index.
	 *
	 * @return int Rows that still need work.
	 */
	public static function count_remaining(): int {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s)', Database::get_table(), self::PENDING, self::PROCESSING )
		);
	}

	/**
	 * Whether any row is waiting to be processed.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when work remains.
	 */
	public static function has_pending(): bool {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var(
			$wpdb->prepare( 'SELECT 1 FROM %i WHERE status IN (%s, %s) LIMIT 1', Database::get_table(), self::PENDING, self::PROCESSING )
		);
	}

	/**
	 * Add previously unseen attachments from a frontend request.
	 *
	 * @param int[] $ids Attachment IDs from this request.
	 * @return int Rows added.
	 */
	public static function add_new( array $ids ): int {
		global $wpdb;

		if ( ! $ids || ! Database::is_installed() ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$existing = $wpdb->get_col(
			$wpdb->prepare( "SELECT attachment_id FROM %i WHERE attachment_id IN ({$placeholders})", array_merge( array( Database::get_table() ), $ids ) )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return self::add( array_diff( $ids, $existing ) );
	}

	/**
	 * Remove rows for a single attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param  int $attachment_id Attachment ID.
	 * @return void
	 */
	public static function remove( int $attachment_id ): void {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return;
		}

     // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( Database::get_table(), array( 'attachment_id' => $attachment_id ), array( '%d' ) );

		self::flush_counts();
	}

	/**
	 * Empty the queue.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function clear(): void {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return;
		}

		$table = Database::get_table();

     // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( "DELETE FROM `{$table}`" );

		self::flush_counts();
	}

	/**
	 * Remove pending claims while retaining completed totals.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function clear_pending(): void {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return;
		}

		$table = Database::get_table();

     // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'status' => self::PENDING ), array( '%s' ) );
     // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'status' => self::PROCESSING ), array( '%s' ) );

		self::flush_counts();
	}

	/**
	 * Count waiting or in-progress rows whose attachment already has a conversion record.
	 *
	 * @since 1.1.2
	 *
	 * @return int Row count.
	 */
	public static function count_requeued(): int {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return 0;
		}

		$table = Database::get_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT q.attachment_id) FROM `{$table}` q INNER JOIN {$wpdb->postmeta} m ON m.post_id = q.attachment_id AND m.meta_key = %s WHERE q.status IN (%s, %s)",
				Attachment_Meta::META_KEY,
				self::PENDING,
				self::PROCESSING
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $count;
	}

	/**
	 * Get the IDs of every attachment whose row failed.
	 *
	 * @since 1.1.2
	 *
	 * @return array<int, int> Attachment IDs.
	 */
	public static function get_failed_ids(): array {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return array();
		}

		$table = Database::get_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM `{$table}` WHERE status = %s", self::FAILED ) );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Get the most recent failures.
	 *
	 * @since 1.0.0
	 *
	 * @param  int $limit Maximum rows to return.
	 * @return array<int, object> Failed rows.
	 */
	public static function get_failures( int $limit = 20 ): array {
		global $wpdb;

		if ( ! Database::is_installed() ) {
			return array();
		}

		$table = Database::get_table();

     // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT attachment_id, error, attempts, updated FROM `{$table}` WHERE status = %s ORDER BY updated DESC LIMIT %d",
				self::FAILED,
				$limit
			)
		);
     // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_array( $rows ) ? $rows : array();
	}
}
