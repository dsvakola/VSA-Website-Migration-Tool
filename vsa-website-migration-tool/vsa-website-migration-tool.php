<?php
/**
 * Plugin Name:       VSA Website Migration Tool
 * Plugin URI:        https://github.com/dsvakola/VSA-Website-Migration-Tool
 * Description:       Standalone, universal WordPress backup and migration plugin with single-file .vsabackup export/restore, custom server storage path, and Google Drive auto-backup.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Prof. Dattaraj S. Vidyasagar, Prof. Yash Vidyasagar (Vidyasagar Academy)
 * Author URI:        https://vsa.edu.in/
 * License:           GPLv3 or later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       vsa-website-migration-tool
 *
 * @package VSA_WPM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VSA_WPM_VERSION', '1.1.0' );
define( 'VSA_WPM_FILE', __FILE__ );
define( 'VSA_WPM_PATH', plugin_dir_path( __FILE__ ) );
define( 'VSA_WPM_URL', plugin_dir_url( __FILE__ ) );
define( 'VSA_WPM_BASENAME', plugin_basename( __FILE__ ) );
define( 'VSA_WPM_ARCHIVE_MAGIC', 'VSABAK01' );

/**
 * Autoloader for VSA\WPM\* classes using WordPress-style class-*.php filenames.
 *
 * @param string $class_name Fully-qualified class name.
 * @return void
 */
spl_autoload_register(
	function ( $class_name ) {
		$prefix = 'VSA\\WPM\\';
		if ( strpos( $class_name, $prefix ) !== 0 ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$parts    = explode( '\\', $relative );
		$class    = array_pop( $parts );

		$subdir = '';
		if ( ! empty( $parts ) ) {
			$subdir = strtolower( implode( DIRECTORY_SEPARATOR, $parts ) ) . DIRECTORY_SEPARATOR;
		}

		$filename = 'class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';

		// Check includes/ first, then admin/.
		$candidates = array(
			VSA_WPM_PATH . 'includes' . DIRECTORY_SEPARATOR . $subdir . $filename,
			VSA_WPM_PATH . 'admin' . DIRECTORY_SEPARATOR . $subdir . $filename,
		);

		foreach ( $candidates as $file ) {
			if ( is_readable( $file ) ) {
				require_once $file;
				return;
			}
		}
	}
);

/**
 * Plugin activation routine.
 *
 * @return void
 */
function vsa_wpm_activate() {
	if ( is_multisite() ) {
		deactivate_plugins( VSA_WPM_BASENAME );
		wp_die(
			esc_html__( 'VSA Website Migration Tool currently supports single-site WordPress installations only.', 'vsa-website-migration-tool' ),
			esc_html__( 'Plugin Activation Error', 'vsa-website-migration-tool' ),
			array( 'back_link' => true )
		);
	}

	$path_security = new \VSA\WPM\Filesystem\Path_Security();
	$path_security->ensure_default_directories();

	$defaults = array(
		'storage_path'        => '',
		'local_retention'     => 5,
		'gdrive_retention'    => 5,
		'gdrive_folder_path'  => '/VSA-WP-Backups',
		'gdrive_scope_mode'   => 'drive.file',
		'compression'         => 1,
		'email_notifications' => 1,
		'email_format'        => 'html',
		'notification_email'  => '',
		'cron_token'          => wp_generate_password( 32, false, false ),
		'schedule_enabled'    => 0,
		'schedule_frequency'  => 'daily',
	);

	$existing = get_option( 'vsa_wpm_settings', array() );
	if ( ! is_array( $existing ) ) {
		$existing = array();
	}
	$settings = wp_parse_args( $existing, $defaults );
	update_option( 'vsa_wpm_settings', $settings, false );

	// Deactivation removes the schedule, so set it up again from the saved settings.
	( new \VSA\WPM\Jobs\Scheduler() )->sync_wp_cron( $settings );
}
register_activation_hook( __FILE__, 'vsa_wpm_activate' );

/**
 * Plugin deactivation routine.
 *
 * @return void
 */
function vsa_wpm_deactivate() {
	wp_clear_scheduled_hook( 'vsa_wpm_scheduled_gdrive_backup' );
	wp_clear_scheduled_hook( 'vsa_wpm_continue_scheduled_backup' );
	wp_clear_scheduled_hook( 'vsa_wpm_cleanup' );
	delete_option( 'vsa_wpm_maintenance_lock' );
}
register_deactivation_hook( __FILE__, 'vsa_wpm_deactivate' );

/**
 * Initialize plugin once all plugins are loaded.
 *
 * @return void
 */
function vsa_wpm_init() {
	if ( is_multisite() ) {
		return;
	}
	\VSA\WPM\Plugin::instance()->init();
}
add_action( 'plugins_loaded', 'vsa_wpm_init' );
