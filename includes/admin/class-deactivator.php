<?php
/**
 * Plugin deactivation.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer\Admin;

use WebberZone\Image_Optimizer\Cron_Health;
use WebberZone\Image_Optimizer\Database;
use WebberZone\Image_Optimizer\Processor;
use WebberZone\Image_Optimizer\Scanner;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Runs on deactivation.
 *
 * @since 1.0.0
 */
class Deactivator {

	/**
	 * Stop background work without deleting generated files.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $network_wide Whether the plugin was deactivated for the whole network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			foreach ( Database::get_site_ids() as $site_id ) {
				switch_to_blog( $site_id );
				Scanner::pause_requeues();
				Processor::unschedule();
				Cron_Health::forget();
				restore_current_blog();
			}

			return;
		}

		Scanner::pause_requeues();
		Processor::unschedule();
		Cron_Health::forget();
	}
}
