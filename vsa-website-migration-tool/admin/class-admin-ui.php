<?php
/**
 * WordPress Admin Menu, Asset Enqueueing & Dashboard Renderer.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM;

use VSA\WPM\Database\DB_Exporter;
use VSA\WPM\Filesystem\Path_Security;
use VSA\WPM\GDrive\GDrive_OAuth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin_UI {

	/**
	 * Path security helper.
	 *
	 * @var Path_Security
	 */
	private $path_security;

	/**
	 * Constructor.
	 *
	 * @param Path_Security $path_security Path security helper.
	 */
	public function __construct( Path_Security $path_security ) {
		$this->path_security = $path_security;
	}

	/**
	 * Register WordPress admin hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register top-level VSA Website Migration Tool admin menu.
	 *
	 * @return void
	 */
	public function add_menu_page() {
		add_menu_page(
			__( 'VSA Website Migration Tool', 'vsa-website-migration-tool' ),
			__( 'VSA Migration', 'vsa-website-migration-tool' ),
			'manage_options',
			'vsa-website-migration-tool',
			array( $this, 'render_page' ),
			'dashicons-migrate',
			80
		);
	}

	/**
	 * Enqueue admin CSS & JS only on the plugin's own page.
	 *
	 * @param string $hook Current admin hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( 'toplevel_page_vsa-website-migration-tool' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'vsa-wpm-admin',
			VSA_WPM_URL . 'admin/assets/css/admin.css',
			array(),
			VSA_WPM_VERSION
		);

		wp_enqueue_script(
			'vsa-wpm-admin',
			VSA_WPM_URL . 'admin/assets/js/admin.js',
			array(),
			VSA_WPM_VERSION,
			true
		);

		$settings = get_option( 'vsa_wpm_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		wp_localize_script(
			'vsa-wpm-admin',
			'vsaWpmConfig',
			array(
				'restUrl'       => untrailingslashit( rest_url( 'vsa-wpm/v1' ) ),
				'restNonce'     => wp_create_nonce( 'wp_rest' ),
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'ajaxNonce'     => wp_create_nonce( 'vsa_wpm_nonce' ),
				'chunkSize'     => Compat::get_upload_chunk_size(),
				'defaultDir'    => $this->path_security->get_default_backup_dir(),
				'activeDir'     => $this->path_security->get_active_backup_dir(),
				'settings'      => $settings,
				'i18n'          => array(
					'confirmRestore'     => __( 'Restoring will overwrite your current database and wp-content files. Make sure you have a recent backup before proceeding. Continue?', 'vsa-website-migration-tool' ),
					'confirmDelete'      => __( 'Permanently delete this .vsabackup file from the server?', 'vsa-website-migration-tool' ),
					'confirmDisconnect'  => __( 'Disconnect your Google Drive account from this site?', 'vsa-website-migration-tool' ),
					'selectFileFirst'    => __( 'Please choose a .vsabackup file first.', 'vsa-website-migration-tool' ),
					'invalidExtension'   => __( 'Please select a valid .vsabackup file.', 'vsa-website-migration-tool' ),
					'uploadingChunks'    => __( 'Uploading .vsabackup in safe chunks...', 'vsa-website-migration-tool' ),
					'startingRestore'    => __( 'Starting restoration...', 'vsa-website-migration-tool' ),
					'startingBackup'     => __( 'Initializing backup...', 'vsa-website-migration-tool' ),
					'noBackups'          => __( 'No .vsabackup files found in this directory.', 'vsa-website-migration-tool' ),
				),
			)
		);
	}

	/**
	 * Render the plugin admin dashboard.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'vsa-website-migration-tool' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'backup';
		if ( ! in_array( $active_tab, array( 'backup', 'restore', 'gdrive', 'settings' ), true ) ) {
			$active_tab = 'backup';
		}

		$settings    = get_option( 'vsa_wpm_settings', array() );
		$active_dir  = $this->path_security->get_active_backup_dir();
		$default_dir = $this->path_security->get_default_backup_dir();
		$diagnostics = Compat::get_diagnostics( $active_dir );
		$oauth       = new GDrive_OAuth();
		$gdrive      = $oauth->get_status();
		$db_exporter = new DB_Exporter();
		$tables      = $db_exporter->get_tables();
		$cron_token  = isset( $settings['cron_token'] ) ? (string) $settings['cron_token'] : '';
		$cron_url    = add_query_arg( array( 'token' => $cron_token ), rest_url( 'vsa-wpm/v1/cron/run' ) );

		include VSA_WPM_PATH . 'admin/views/dashboard.php';
	}
}
