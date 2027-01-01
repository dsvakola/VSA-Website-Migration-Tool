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
wp_clear_scheduled_hook( 'vsa_wpm_cleanup' );

// Remove the temporary working folder (.vsa-work). Backups stay, and a later installation finds them again.
$vsa_wpm_uploads = wp_upload_dir( null, false );
$vsa_wpm_folders = array();
if ( ! empty( $vsa_wpm_uploads['basedir'] ) ) {
	$vsa_wpm_base    = trailingslashit( $vsa_wpm_uploads['basedir'] ) . 'vsa-website-migration-tool';
	$vsa_wpm_folders = array_merge( array( $vsa_wpm_base . '-backups/.vsa-work' ), (array) glob( $vsa_wpm_base . '/*/.vsa-work', GLOB_ONLYDIR ) );
}

foreach ( $vsa_wpm_folders as $vsa_wpm_work_dir ) {
	if ( ! $vsa_wpm_work_dir || is_link( $vsa_wpm_work_dir ) || ! is_dir( $vsa_wpm_work_dir ) ) {
		continue;
	}
	$vsa_wpm_items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $vsa_wpm_work_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $vsa_wpm_items as $vsa_wpm_item ) {
		if ( $vsa_wpm_item->isDir() && ! $vsa_wpm_item->isLink() ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			@rmdir( $vsa_wpm_item->getPathname() );
		} else {
			wp_delete_file( $vsa_wpm_item->getPathname() );
		}
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	@rmdir( $vsa_wpm_work_dir );
}

delete_option( 'vsa_wpm_dir_key' );
delete_option( 'vsa_wpm_storage_dirs' );
