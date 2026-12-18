<?php
/**
 * Main Plugin Coordinator.
 *
 * Wires admin UI, REST/AJAX endpoints, maintenance mode protection during
 * active restore operations, and scheduled backup hooks.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM;

use VSA\WPM\Api\Endpoints;
use VSA\WPM\Filesystem\Path_Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Path security helper.
	 *
	 * @var Path_Security
	 */
	public $path_security;

	/**
	 * Job manager.
	 *
	 * @var Job_Manager
	 */
	public $job_manager;

	/**
	 * API endpoints controller.
	 *
	 * @var Endpoints
	 */
	public $endpoints;

	/**
	 * Retrieve singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->path_security = new Path_Security();
		$this->job_manager   = new Job_Manager( $this->path_security );
		$this->endpoints     = new Endpoints( $this->path_security, $this->job_manager );
	}

	/**
	 * Initialize plugin hooks.
	 *
	 * @return void
	 */
	public function init() {
		load_plugin_textdomain( 'vsa-wp-migration', false, dirname( VSA_WPM_BASENAME ) . '/languages' );

		$this->endpoints->register();
		add_action( 'template_redirect', array( $this, 'maybe_render_maintenance_mode' ), 1 );

		if ( is_admin() && class_exists( '\\VSA\\WPM\\Admin_UI' ) ) {
			$admin_ui = new \VSA\WPM\Admin_UI( $this->path_security );
			$admin_ui->register();
		}

		add_filter( 'plugin_row_meta', array( $this, 'filter_plugin_row_meta' ), 10, 2 );

		if ( class_exists( '\\VSA\\WPM\\Jobs\\Scheduler' ) ) {
			$scheduler = new \VSA\WPM\Jobs\Scheduler();
			$scheduler->register();
		}
	}

	/**
	 * Serve HTTP 503 maintenance notice to public visitors while a restore swap is active.
	 *
	 * Automatically expires after 15 minutes as a safety fallback if a browser closes.
	 *
	 * @return void
	 */
	public function maybe_render_maintenance_mode() {
		$lock = get_option( 'vsa_wpm_maintenance_lock', false );
		if ( ! is_array( $lock ) || empty( $lock['expires_at'] ) ) {
			return;
		}

		if ( time() > (int) $lock['expires_at'] ) {
			delete_option( 'vsa_wpm_maintenance_lock' );
			return;
		}

		if ( current_user_can( 'manage_options' ) ) {
			return;
		}

		status_header( 503 );
		header( 'Retry-After: 120' );
		wp_die(
			esc_html__( 'Site restoration in progress. Please check back in a couple of minutes.', 'vsa-wp-migration' ),
			esc_html__( 'Maintenance Mode', 'vsa-wp-migration' ),
			array( 'response' => 503 )
		);
	}

	/**
	 * Add Documentation (GitHub), Website, and Support links on the Plugins list screen.
	 *
	 * @param string[] $links Existing plugin row meta links.
	 * @param string   $file  Plugin basename being rendered.
	 * @return string[]
	 */
	public function filter_plugin_row_meta( array $links, $file ) {
		if ( VSA_WPM_BASENAME !== $file ) {
			return $links;
		}

		$links[] = '<a href="https://github.com/dsvakola/VSA-WP-Migration-Plugin#readme" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation (GitHub)', 'vsa-wp-migration' ) . '</a>';
		$links[] = '<a href="https://vsa.edu.in/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Vidyasagar Academy', 'vsa-wp-migration' ) . '</a>';
		$links[] = '<a href="mailto:softinquiry@vsa.edu.in">' . esc_html__( 'Support', 'vsa-wp-migration' ) . '</a>';

		return $links;
	}
}
