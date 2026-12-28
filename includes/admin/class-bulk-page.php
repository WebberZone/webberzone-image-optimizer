<?php
/**
 * Bulk conversion screen.
 *
 * @package WebberZone\Image_Optimizer\Admin
 */

namespace WebberZone\Image_Optimizer\Admin;

use WebberZone\Image_Optimizer\Capabilities;
use WebberZone\Image_Optimizer\Converter;
use WebberZone\Image_Optimizer\Cron_Health;
use WebberZone\Image_Optimizer\Database;
use WebberZone\Image_Optimizer\Processor;
use WebberZone\Image_Optimizer\Original_Backups;
use WebberZone\Image_Optimizer\Queue;
use WebberZone\Image_Optimizer\Scanner;
use WebberZone\Image_Optimizer\Sidecar_Ownership;
use WebberZone\Image_Optimizer\Util\Helpers;
use WebberZone\Image_Optimizer\Util\Hook_Registry;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Provides the resumable Bulk Optimize screen and AJAX endpoints.
 *
 * @since 1.0.0
 */
class Bulk_Page {


	/**
	 * Menu slug.
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	const SLUG = 'wzio-bulk';

	/**
	 * Capability required to run a bulk conversion.
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		// Run after the settings menu so this item appears below it.
		Hook_Registry::add_action( 'admin_menu', array( $this, 'register_page' ), 12 );
		Hook_Registry::add_action( 'wp_ajax_wzio_bulk_scan', array( $this, 'ajax_scan' ) );
		Hook_Registry::add_action( 'wp_ajax_wzio_bulk_step', array( $this, 'ajax_step' ) );
		Hook_Registry::add_action( 'wp_ajax_wzio_bulk_status', array( $this, 'ajax_status' ) );
		Hook_Registry::add_action( 'wp_ajax_wzio_bulk_reset', array( $this, 'ajax_reset' ) );
	}

	/**
	 * Register the screen under the Media menu.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_page(): void {
		$hook = add_submenu_page(
			'upload.php',
			esc_html__( 'Bulk Optimize Images', 'webberzone-image-optimizer' ),
			esc_html__( 'Bulk Optimize', 'webberzone-image-optimizer' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);

		if ( $hook ) {
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		}
	}

	/**
	 * Enqueue the screen assets.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ): void {
		if ( 'media_page_' . self::SLUG !== $hook_suffix ) {
			return;
		}

		\WebberZone\Image_Optimizer\Admin\Dialog::enqueue_assets();

		$minimize = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ? '' : '.min';

		wp_enqueue_style(
			'wzio-bulk',
			WZIO_PLUGIN_URL . 'includes/admin/css/bulk' . $minimize . '.css',
			array(),
			WZIO_VERSION
		);

		wp_enqueue_script(
			'wzio-bulk',
			WZIO_PLUGIN_URL . 'includes/admin/js/bulk' . $minimize . '.js',
			array(),
			WZIO_VERSION,
			true
		);

		wp_localize_script(
			'wzio-bulk',
			'wzioBulk',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wzio_bulk' ),
				'strings' => array(
					'scanning'     => esc_html__( 'Building the queue…', 'webberzone-image-optimizer' ),
					'running'      => esc_html__( 'Optimizing…', 'webberzone-image-optimizer' ),
					'paused'       => esc_html__( 'Paused. Nothing is lost — press Start to carry on.', 'webberzone-image-optimizer' ),
					'done'         => esc_html__( 'All done.', 'webberzone-image-optimizer' ),
					'nothing'      => esc_html__( 'Every image is already optimized.', 'webberzone-image-optimizer' ),
					'error'        => esc_html__( 'Something went wrong. The queue is intact; try again.', 'webberzone-image-optimizer' ),
					/* translators: %s: HTTP status code. */
					'badResponse'  => esc_html__( 'The server returned an error page instead of a result (HTTP %s), usually because PHP ran out of memory or time on a large image. The queue is intact.', 'webberzone-image-optimizer' ),
					'network'      => esc_html__( 'The server could not be reached. The queue is intact.', 'webberzone-image-optimizer' ),
					/* translators: 1: retry number, 2: maximum retries. */
					'retrying'     => esc_html__( 'Retrying (%1$d of %2$d)…', 'webberzone-image-optimizer' ),
					'busy'         => esc_html__( 'Another process is working through the queue. Waiting…', 'webberzone-image-optimizer' ),
					'confirm'      => esc_html__( 'Clear the queue? Images already optimized stay optimized.', 'webberzone-image-optimizer' ),
					'confirmTitle' => esc_html__( 'Clear the optimization queue?', 'webberzone-image-optimizer' ),
					'confirmLabel' => esc_html__( 'Clear queue', 'webberzone-image-optimizer' ),
					'cancelLabel'  => esc_html__( 'Cancel', 'webberzone-image-optimizer' ),
					'remaining'    => esc_html__( 'remaining', 'webberzone-image-optimizer' ),
					'saved'        => esc_html__( 'saved', 'webberzone-image-optimizer' ),
					/* translators: 1: original total size, 2: percentage saved. */
					'savedOf'      => esc_html__( 'Bandwidth saved of %1$s originally (%2$s%)', 'webberzone-image-optimizer' ),
				),
			)
		);
	}

	/**
	 * Render the screen.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to optimize images.', 'webberzone-image-optimizer' ) );
		}

		Database::maybe_upgrade();

		$stats       = self::get_stats();
		$formats     = Converter::get_args()['formats'];
		$cron_status = Cron_Health::get_status();

		?>
		<div class="wrap wzio-bulk">
			<h1><?php esc_html_e( 'Bulk Optimize Images', 'webberzone-image-optimizer' ); ?></h1>

			<?php $this->render_cron_health_notice( $cron_status ); ?>

		<?php if ( empty( Capabilities::get_supported_formats() ) ) : ?>
				<div class="notice notice-error">
					<p><?php esc_html_e( 'This server cannot encode WebP or AVIF. Ask your host to enable the Imagick extension, or GD compiled with WebP support.', 'webberzone-image-optimizer' ); ?></p>
				</div>
			<?php elseif ( empty( $formats ) ) : ?>
				<div class="notice notice-warning">
					<p>
				<?php
				printf(
				/* translators: %s: settings page URL. */
					wp_kses_post( __( 'No output formats are selected, so there is nothing to generate. <a href="%s">Choose a format</a> first.', 'webberzone-image-optimizer' ) ),
					esc_url( admin_url( 'upload.php?page=wzio-settings' ) )
				);
				?>
					</p>
				</div>
			<?php endif; ?>

			<p class="wzio-lede">
		<?php
		printf(
		/* translators: %s: comma separated list of formats. */
			esc_html__( 'Generating: %s. Modern copies are written alongside the source. Optional original compression keeps a restorable backup.', 'webberzone-image-optimizer' ),
			esc_html( empty( $formats ) ? esc_html__( 'nothing', 'webberzone-image-optimizer' ) : strtoupper( implode( ', ', $formats ) ) )
		);
		?>
			</p>

			<div class="wzio-cards">
				<div class="wzio-card">
					<span class="wzio-card__value" id="wzio-stat-original-saved"><?php echo esc_html( $stats['original_saved_human'] ); ?></span>
					<span class="wzio-card__label"><?php esc_html_e( 'Original bytes saved', 'webberzone-image-optimizer' ); ?></span>
				</div>
				<div class="wzio-card">
					<span class="wzio-card__value" id="wzio-stat-backup-bytes"><?php echo esc_html( $stats['backup_bytes_human'] ); ?></span>
					<span class="wzio-card__label"><?php esc_html_e( 'Backups occupy', 'webberzone-image-optimizer' ); ?></span>
				</div>
				<div class="wzio-card">
					<span class="wzio-card__value" id="wzio-stat-original-resized"><?php echo esc_html( number_format_i18n( $stats['original_resized'] ) ); ?></span>
					<span class="wzio-card__label"><?php esc_html_e( 'Main images resized', 'webberzone-image-optimizer' ); ?></span>
				</div>
				<div class="wzio-card">
					<span class="wzio-card__value" id="wzio-stat-total"><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?></span>
					<span class="wzio-card__label"><?php esc_html_e( 'Images in the library', 'webberzone-image-optimizer' ); ?></span>
				</div>
				<div class="wzio-card">
					<span class="wzio-card__value" id="wzio-stat-optimized"><?php echo esc_html( number_format_i18n( $stats['optimized'] ) ); ?></span>
					<span class="wzio-card__label"><?php esc_html_e( 'Already optimized', 'webberzone-image-optimizer' ); ?></span>
				</div>
				<div class="wzio-card">
					<span class="wzio-card__value" id="wzio-stat-remaining"><?php echo esc_html( number_format_i18n( $stats['remaining'] ) ); ?></span>
					<span class="wzio-card__label"><?php esc_html_e( 'Waiting in the queue', 'webberzone-image-optimizer' ); ?></span>
				</div>
				<div class="wzio-card">
					<span class="wzio-card__value" id="wzio-stat-copies"><?php echo esc_html( $stats['copies_human'] ); ?></span>
					<span class="wzio-card__label"><?php esc_html_e( 'Optimized copies occupy', 'webberzone-image-optimizer' ); ?></span>
					<span class="wzio-card__label" id="wzio-stat-copies-breakdown"><?php echo esc_html( $stats['copies_breakdown'] ); ?></span>
				</div>
				<div class="wzio-card">
					<span class="wzio-card__value" id="wzio-stat-saved"><?php echo esc_html( $stats['saved_human'] ); ?></span>
					<span class="wzio-card__label" id="wzio-stat-saved-label">
			<?php
			if ( $stats['source'] > 0 ) {
				printf(
					/* translators: 1: original total size, 2: percentage saved. */
					esc_html__( 'Bandwidth saved of %1$s originally (%2$s%%)', 'webberzone-image-optimizer' ),
					esc_html( $stats['source_human'] ),
					esc_html( (string) $stats['saved_percent'] )
				);
			} else {
				esc_html_e( 'Bandwidth saved', 'webberzone-image-optimizer' );
			}
			?>
					</span>
				</div>
			</div>

			<div class="wzio-progress" id="wzio-progress" hidden>
				<div class="wzio-progress__bar"><span id="wzio-progress-fill"></span></div>
				<p class="wzio-progress__text" id="wzio-progress-text"></p>
			</div>

			<p class="wzio-actions">
				<button type="button" class="button button-primary" id="wzio-start"><?php esc_html_e( 'Start optimizing', 'webberzone-image-optimizer' ); ?></button>
				<button type="button" class="button" id="wzio-pause" hidden><?php esc_html_e( 'Pause', 'webberzone-image-optimizer' ); ?></button>
				<button type="button" class="button button-link-delete" id="wzio-reset"><?php esc_html_e( 'Clear queue', 'webberzone-image-optimizer' ); ?></button>
				<label class="wzio-force">
					<input type="checkbox" id="wzio-force" />
		<?php esc_html_e( 'Re-optimize images that are already done', 'webberzone-image-optimizer' ); ?>
				</label>
				<label class="wzio-force">
					<input type="checkbox" id="wzio-outdated" />
					<?php esc_html_e( 'Regenerate only images made with older settings', 'webberzone-image-optimizer' ); ?>
				</label>
				<label class="wzio-force">
					<input type="checkbox" id="wzio-retry" />
					<?php esc_html_e( 'Retry skipped and failed images', 'webberzone-image-optimizer' ); ?>
				</label>
			</p>

			<?php $this->render_naming_cleanup(); ?>

		<?php $failures = Queue::get_failures(); ?>
		<?php if ( ! empty( $failures ) ) : ?>
				<h2><?php esc_html_e( 'Images that could not be optimized', 'webberzone-image-optimizer' ); ?></h2>
				<table class="widefat striped wzio-failures">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Image', 'webberzone-image-optimizer' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Reason', 'webberzone-image-optimizer' ); ?></th>
						</tr>
					</thead>
					<tbody>
			<?php foreach ( $failures as $failure ) : ?>
						<tr>
							<td>
								<a href="<?php echo esc_url( (string) get_edit_post_link( (int) $failure->attachment_id ) ); ?>">
				<?php echo esc_html( get_the_title( (int) $failure->attachment_id ) ); ?>
								</a>
							</td>
							<td><?php echo esc_html( $failure->error ); ?></td>
						</tr>
			<?php endforeach; ?>
					</tbody>
				</table>
		<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Preview or confirm one bounded page of previous-convention copies.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	private function render_naming_cleanup(): void {
		$action = isset( $_POST['wzio_cleanup'] ) ? sanitize_key( wp_unslash( $_POST['wzio_cleanup'] ) ) : '';
		$after  = 0;
		?>
		<h2><?php esc_html_e( 'Copies from the previous naming convention', 'webberzone-image-optimizer' ); ?></h2>
		<p><?php esc_html_e( 'Preview verified copies after changing Optimized file naming. Check for direct links and cached pages using the old URLs before removing these files.', 'webberzone-image-optimizer' ); ?></p>
		<?php
		if ( in_array( $action, array( 'preview', 'remove' ), true ) ) {
			check_admin_referer( 'wzio_naming_cleanup', '_wzio_cleanup_nonce' );
			$after      = isset( $_POST['wzio_after'] ) ? absint( $_POST['wzio_after'] ) : 0;
			$ids        = Scanner::get_candidate_ids( 25, $after, false, array( 'formats' => Helpers::get_formats() ), Sidecar_Ownership::META_KEY );
			$candidates = Sidecar_Ownership::preview( $ids );
			$preview    = 'wzio_naming_remove_' . hash( 'sha256', (string) wp_json_encode( $candidates ) );

			if ( 'remove' === $action ) {
				$confirmation = isset( $_POST['wzio_confirmation'] ) ? sanitize_text_field( wp_unslash( $_POST['wzio_confirmation'] ) ) : '';
				if ( wp_verify_nonce( $confirmation, $preview ) ) {
					$removed = Sidecar_Ownership::remove( $candidates );
					printf(
						'<p role="status">%s</p>',
						esc_html(
							sprintf(
							/* translators: %d: number of files removed. */
								__( 'Removed %d files. Copies that changed or became busy were left in place.', 'webberzone-image-optimizer' ),
								$removed
							)
						)
					);
					$candidates = array();
				} else {
					echo '<p role="status">' . esc_html__( 'The preview changed. Review the current results before removing files.', 'webberzone-image-optimizer' ) . '</p>';
				}
			}

			if ( $candidates ) {
				printf(
					'<p>%s</p>',
					esc_html(
						sprintf(
						/* translators: %1$d: count of files, %2$s: disk space. */
							__( '%1$d verified files occupy %2$s in this batch.', 'webberzone-image-optimizer' ),
							count( $candidates ),
							Helpers::format_bytes( (int) array_sum( array_column( $candidates, 'bytes' ) ) )
						)
					)
				);
				echo '<ul>';
				foreach ( $candidates as $candidate ) {
					echo '<li><code>' . esc_html( $candidate['entry']['path'] ) . '</code></li>';
				}
				echo '</ul>';
				self::cleanup_form( 'remove', $after, __( 'Remove verified copies', 'webberzone-image-optimizer' ), wp_create_nonce( $preview ) );
			} elseif ( 'preview' === $action ) {
				echo '<p>' . esc_html__( 'No verified copies to remove in this batch.', 'webberzone-image-optimizer' ) . '</p>';
			}

			if ( 25 === count( $ids ) ) {
				self::cleanup_form( 'preview', (int) end( $ids ), __( 'Preview next batch', 'webberzone-image-optimizer' ) );
			}
			printf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'upload.php?page=' . self::SLUG ) ), esc_html__( 'Cancel cleanup', 'webberzone-image-optimizer' ) );
			return;
		}

		self::cleanup_form( 'preview', $after, __( 'Preview old copies', 'webberzone-image-optimizer' ) );
	}

	/**
	 * Render a cleanup form with a cursor and optional confirmation of the preview.
	 *
	 * @since 1.4.0
	 *
	 * @param string $action Cleanup step.
	 * @param int    $after Attachment cursor.
	 * @param string $label Button label.
	 * @param string $confirmation Preview nonce.
	 * @return void
	 */
	private static function cleanup_form( string $action, int $after, string $label, string $confirmation = '' ): void {
		?>
		<form method="post">
			<?php wp_nonce_field( 'wzio_naming_cleanup', '_wzio_cleanup_nonce' ); ?>
			<input type="hidden" name="wzio_after" value="<?php echo esc_attr( (string) $after ); ?>">
			<input type="hidden" name="wzio_confirmation" value="<?php echo esc_attr( $confirmation ); ?>">
			<button type="submit" class="button" name="wzio_cleanup" value="<?php echo esc_attr( $action ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Render a warning when the background queue has stopped being processed.
	 *
	 * @since 1.1.0
	 *
	 * @param  string|null $status Cron health status. Defaults to the current status.
	 * @return void
	 */
	public function render_cron_health_notice( ?string $status = null ): void {
		$status = null === $status ? Cron_Health::get_status() : $status;

		if ( Cron_Health::HEALTHY === $status ) {
			return;
		}

		if ( Cron_Health::DISABLED === $status ) {
			$reason = __( 'Page-load cron is switched off by DISABLE_WP_CRON, and nothing else has run the queue since it was last checked.', 'webberzone-image-optimizer' );
		} else {
			$reason = __( 'The queue has not moved since it was last checked, so WP-Cron or the loopback request it depends on may not be working.', 'webberzone-image-optimizer' );
		}

		$fix = sprintf(
			/* translators: 1: WP-CLI command, 2: example system cron entry. */
			esc_html__( 'Run %1$s to process the queue now. For ongoing processing, add a system cron entry such as %2$s', 'webberzone-image-optimizer' ),
			'<code>wp wzio run</code>',
			'<code>*/5 * * * * wp --path=/path/to/wordpress cron event run --due-now --quiet</code>'
		);

		printf(
			'<div class="notice notice-warning wzio-cron-health-notice"><p><strong>%1$s</strong> %2$s</p><p>%3$s</p></div>',
			esc_html__( 'Queued images are not being optimized in the background.', 'webberzone-image-optimizer' ),
			esc_html( $reason ),
			$fix // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
	}

	/**
	 * Collect the numbers shown on the screen.
	 *
	 * @since 1.0.0
	 *
	 * @return array{total: int, optimized: int, remaining: int, saved: int, saved_human: string, source: int, source_human: string, saved_percent: float, done: int, original_saved_human: string, backup_bytes_human: string, original_resized: int, copies_human: string, copies_breakdown: string} Stats.
	 */
	public static function get_stats(): array {
		$counts    = Queue::get_counts();
		$bytes     = Scanner::get_byte_totals();
		$saved     = $bytes['saved'];
		$source    = $bytes['source'];
		$originals = Original_Backups::library_totals();

		return array(
			'total'                => Scanner::count_candidates(),
			// Images queued again still carry a record, so they would be counted twice.
			'optimized'            => max( 0, Scanner::count_optimized() - Queue::count_requeued() ),
			'remaining'            => (int) $counts[ Queue::PENDING ] + (int) $counts[ Queue::PROCESSING ],
			'done'                 => (int) $counts[ Queue::DONE ] + (int) $counts[ Queue::SKIPPED ],
			'original_saved_human' => Helpers::format_bytes( $originals['saved'] ),
			'backup_bytes_human'   => Helpers::format_bytes( $originals['bytes'] ),
			'original_resized'     => $originals['resized'],
			'copies_human'         => Helpers::format_bytes( $bytes['copies'] ),
			'copies_breakdown'     => self::format_breakdown( $bytes['formats'] ),
			'saved'                => $saved,
			'saved_human'          => Helpers::format_bytes( $saved ),
			'source'               => $source,
			'source_human'         => Helpers::format_bytes( $source ),
			'saved_percent'        => $source > 0 ? round( ( $saved / $source ) * 100, 1 ) : 0.0,
		);
	}

	/**
	 * Refresh expensive dashboard totals at most every ten seconds during a run.
	 *
	 * @param bool $finished Whether to show final totals.
	 * @return array<string, mixed> Dashboard stats.
	 */
	private static function get_progress_stats( bool $finished ): array {
		if ( $finished ) {
			delete_transient( 'wzio_bulk_stats' );
			return self::get_stats();
		}

		$stats = get_transient( 'wzio_bulk_stats' );
		if ( ! is_array( $stats ) ) {
			$stats = self::get_stats();
			set_transient( 'wzio_bulk_stats', $stats, 10 );
		}

		return $stats;
	}

	/**
	 * Describe the bytes held by each format.
	 *
	 * @since 1.2.0
	 *
	 * @param  array<string, int> $formats Format slug to bytes.
	 * @return string Breakdown such as "WebP 4 MB, AVIF 2 MB".
	 */
	public static function format_breakdown( array $formats ): string {
		$parts = array();

		foreach ( $formats as $format => $bytes ) {
			if ( $bytes > 0 ) {
				$parts[] = strtoupper( $format ) . ' ' . Helpers::format_bytes( $bytes );
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * Verify the request before touching anything.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function verify_request(): void {
		check_ajax_referer( 'wzio_bulk', 'nonce' );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to optimize images.', 'webberzone-image-optimizer' ) ), 403 );
		}
	}

	/**
	 * Build the queue.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_scan(): void {
		$this->verify_request();

		Database::maybe_upgrade();

		// The nonce and capability are both verified in verify_request() above.
     // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$force = isset( $_POST['force'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['force'] ) );
     // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$retry = isset( $_POST['retry'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['retry'] ) );
     // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$outdated = isset( $_POST['outdated'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['outdated'] ) );
     // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$after_id = isset( $_POST['after_id'] ) ? absint( wp_unslash( $_POST['after_id'] ) ) : 0;

		if ( 0 === $after_id ) {
			Scanner::flush_counts();
		}

		$pass = Scanner::enqueue_batch( $after_id, $force, null, $outdated, $retry );

		$pass['remaining'] = Processor::get_remaining();
		wp_send_json_success( array_merge( self::get_progress_stats( $pass['done'] ), $pass ) );
	}

	/**
	 * Process one batch.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_step(): void {
		$this->verify_request();

		$result = Processor::run_batch();

		wp_send_json_success( array_merge( self::get_progress_stats( 0 === $result['remaining'] ), $result ) );
	}

	/**
	 * Report the current numbers.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_status(): void {
		$this->verify_request();

		wp_send_json_success( self::get_stats() );
	}

	/**
	 * Empty the queue.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_reset(): void {
		$this->verify_request();

		Scanner::cancel_requeues();
		delete_transient( 'wzio_bulk_stats' );
		Queue::clear_pending();
		Processor::unschedule();
		Scanner::flush_counts();

		wp_send_json_success( self::get_stats() );
	}
}
