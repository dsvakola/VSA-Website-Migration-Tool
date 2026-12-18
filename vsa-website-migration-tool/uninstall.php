<?php
/**
 * Uninstall routine for VSA Website Migration Tool.
 *
 * Removes plugin options, scheduled cron hooks, and temporary working files
 * while preserving user-created .vsabackup archives in the backup folder.
 *
 * @package VSA_WPM
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'vsa_wpm_settings' );
delete_option( 'vsa_wpm_gdrive_auth' );
delete_option( 'vsa_wpm_maintenance_lock' );
delete_option( 'vsa_wpm_cron_active_job' );
delete_option( 'vsa_wpm_cron_last_run' );

wp_clear_scheduled_hook( 'vsa_wpm_scheduled_gdrive_backup' );
wp_clear_scheduled_hook( 'vsa_wpm_continue_scheduled_backup' );

// Remove temporary working directory (.vsa-work) inside uploads/vsa-website-migration-tool-backups.
$upload_dir = wp_upload_dir( null, false );
if ( ! empty( $upload_dir['basedir'] ) ) {
	$work_dir = trailingslashit( $upload_dir['basedir'] ) . 'vsa-website-migration-tool-backups/.vsa-work';
	if ( is_dir( $work_dir ) ) {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $work_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $fileinfo ) {
			if ( $fileinfo->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				@rmdir( $fileinfo->getRealPath() );
			} else {
				wp_delete_file( $fileinfo->getRealPath() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $work_dir );
	}
}
