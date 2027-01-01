<?php
/**
 * Unified REST API & admin-ajax / admin-post Endpoints.
 *
 * Registers WordPress REST routes under vsa-wpm/v1 plus an admin-ajax fallback
 * dispatcher so the plugin works even if a host or security plugin disables REST.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Api;

use VSA\WPM\Compat;
use VSA\WPM\Job_Manager;
use VSA\WPM\Notifier;
use VSA\WPM\Filesystem\Path_Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Endpoints {

	const REST_NAMESPACE = 'vsa-wpm/v1';

	/**
	 * Path security helper.
	 *
	 * @var Path_Security
	 */
	private $path_security;

	/**
	 * Job manager.
	 *
	 * @var Job_Manager
	 */
	private $job_manager;

	/**
	 * Constructor.
	 *
	 * @param Path_Security $path_security Path security instance.
	 * @param Job_Manager   $job_manager   Job manager instance.
	 */
	public function __construct( Path_Security $path_security, Job_Manager $job_manager ) {
		$this->path_security = $path_security;
		$this->job_manager   = $job_manager;
	}

	/**
	 * Hook REST, AJAX, and admin-post handlers.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'wp_ajax_vsa_wpm_dispatch', array( $this, 'handle_ajax_dispatch' ) );
		add_action( 'admin_post_vsa_wpm_download', array( $this, 'handle_download' ) );
		add_action( 'admin_post_vsa_wpm_gdrive_callback', array( $this, 'handle_gdrive_callback' ) );
	}

	/**
	 * Permission callback for admin-only endpoints.
	 *
	 * @return bool
	 */
	public function check_admin_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Permission callback for the external cron URL: requires the site's secret token.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function check_cron_token( \WP_REST_Request $request ) {
		$token    = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$settings = get_option( 'vsa_wpm_settings', array() );
		$expected = isset( $settings['cron_token'] ) ? (string) $settings['cron_token'] : '';
		return '' !== $expected && '' !== $token && hash_equals( $expected, $token );
	}

	/**
	 * Build the nonce-protected download link of a backup (plain URL, not HTML-escaped).
	 *
	 * @param string $filename Backup file name.
	 * @param string $job_id   Optional job ID for temporary downloads.
	 * @return string
	 */
	public static function get_download_url( $filename, $job_id = '' ) {
		$args = array(
			'action'   => 'vsa_wpm_download',
			'file'     => rawurlencode( $filename ),
			'_wpnonce' => wp_create_nonce( 'vsa_wpm_download_' . $filename ),
		);
		if ( '' !== $job_id ) {
			$args['job_id'] = rawurlencode( $job_id );
		}
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Sanitize request parameters. Only known parameters are kept, each cleaned for its own type.
	 *
	 * @param array<string,mixed> $raw Raw request parameters.
	 * @return array<string,mixed>
	 */
	private function sanitize_params( array $raw ) {
		$types = array(
			'path'                     => 'text',
			'storage_path'             => 'text',
			'file'                     => 'text',
			'job_id'                   => 'id',
			'upload_id'                => 'id',
			'chunk_index'              => 'int',
			'total_chunks'             => 'int',
			'source'                   => 'key',
			'mode'                     => 'key',
			'destination'              => 'key',
			'gdrive_file_id'           => 'text',
			'gdrive_path'              => 'text',
			'gdrive_folder_path'       => 'text',
			'gdrive_retention'         => 'int',
			'local_retention'          => 'int',
			'compression'              => 'bool',
			'exclude_cache'            => 'bool',
			'exclude_inactive_themes'  => 'bool',
			'exclude_inactive_plugins' => 'bool',
			'exclude_tables'           => 'list',
			'exclude_paths'            => 'list',
			'email_notifications'      => 'bool',
			'email_format'             => 'key',
			'notification_email'       => 'text', // Checked with sanitize_email() and is_email() later, so that a typing error can be reported.
			'schedule_enabled'         => 'bool',
			'schedule_frequency'       => 'key',
			'client_id'                => 'text',
			'client_secret'            => 'text',
			'scope_mode'               => 'text',
		);

		$clean = array();
		foreach ( $types as $name => $type ) {
			if ( ! isset( $raw[ $name ] ) ) {
				continue;
			}
			$value = $raw[ $name ];
			if ( 'list' === $type ) {
				$list           = is_array( $value ) ? array_filter( $value, 'is_scalar' ) : array();
				$list           = array_map( 'sanitize_text_field', array_map( 'strval', $list ) );
				$clean[ $name ] = array_values( array_filter( $list, 'strlen' ) );
				continue;
			}
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			switch ( $type ) {
				case 'int':
					$clean[ $name ] = absint( $value );
					break;
				case 'bool':
					$clean[ $name ] = rest_sanitize_boolean( $value ) ? 1 : 0;
					break;
				case 'key':
					$clean[ $name ] = sanitize_key( (string) $value );
					break;
				case 'id':
					$clean[ $name ] = preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $value );
					break;
				default:
					$clean[ $name ] = sanitize_text_field( (string) $value );
			}
		}
		return $clean;
	}

	/**
	 * Register REST API endpoints.
	 *
	 * @return void
	 */
	public function register_rest_routes() {
		$routes = array(
			'/diagnostics'             => array( 'GET', 'route_diagnostics' ),
			'/settings/save'           => array( 'POST', 'route_save_settings' ),
			'/settings/test-email'     => array( 'POST', 'route_test_email' ),
			'/backups'                 => array( 'GET', 'route_list_backups' ),
			'/backups/delete'          => array( 'POST', 'route_delete_backup' ),
			'/backups/validate-path'   => array( 'POST', 'route_validate_path' ),
			'/backup/start'            => array( 'POST', 'route_backup_start' ),
			'/backup/step'             => array( 'POST', 'route_backup_step' ),
			'/backup/cancel'           => array( 'POST', 'route_job_cancel' ),
			'/restore/upload-chunk'    => array( 'POST', 'route_upload_chunk' ),
			'/restore/start'           => array( 'POST', 'route_restore_start' ),
			'/restore/step'            => array( 'POST', 'route_restore_step' ),
			'/gdrive/status'           => array( 'GET', 'route_gdrive_status' ),
			'/gdrive/save-credentials' => array( 'POST', 'route_gdrive_save_credentials' ),
			'/gdrive/auth-url'         => array( 'GET', 'route_gdrive_auth_url' ),
			'/gdrive/disconnect'       => array( 'POST', 'route_gdrive_disconnect' ),
			'/gdrive/list'             => array( 'GET', 'route_gdrive_list' ),
			'/gdrive/test'             => array( 'POST', 'route_gdrive_test' ),
		);

		foreach ( $routes as $route => $config ) {
			register_rest_route(
				self::REST_NAMESPACE,
				$route,
				array(
					'methods'             => $config[0],
					'callback'            => array( $this, $config[1] ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				)
			);
		}

		// Token-authenticated external cron trigger for reliable shared-host scheduling.
		register_rest_route(
			self::REST_NAMESPACE,
			'/cron/run',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'route_cron_run' ),
				'permission_callback' => array( $this, 'check_cron_token' ),
			)
		);
	}

	/**
	 * Fallback admin-ajax.php dispatcher mirroring all REST routes.
	 *
	 * @return void
	 */
	public function handle_ajax_dispatch() {
		check_ajax_referer( 'vsa_wpm_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'vsa-website-migration-tool' ) ), 403 );
		}

		$route   = isset( $_POST['route'] ) ? sanitize_text_field( wp_unslash( $_POST['route'] ) ) : '';
		$payload = isset( $_POST['payload'] ) ? sanitize_textarea_field( wp_unslash( $_POST['payload'] ) ) : '';
		$decoded = '' !== $payload ? json_decode( $payload, true ) : array();
		$params  = $this->sanitize_params( is_array( $decoded ) ? $decoded : array() );

		// Fields of a multipart chunk upload are sent separately.
		if ( isset( $_POST['upload_id'], $_POST['chunk_index'], $_POST['total_chunks'] ) ) {
			$params['upload_id']    = preg_replace( '/[^a-zA-Z0-9\-]/', '', sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) );
			$params['chunk_index']  = absint( $_POST['chunk_index'] );
			$params['total_chunks'] = absint( $_POST['total_chunks'] );
		}

		$request = new \WP_REST_Request( 'POST', '/' . self::REST_NAMESPACE . $route );
		$request->set_body_params( $params );

		$map = array(
			'/diagnostics'             => 'route_diagnostics',
			'/settings/save'           => 'route_save_settings',
			'/settings/test-email'     => 'route_test_email',
			'/backups'                 => 'route_list_backups',
			'/backups/delete'          => 'route_delete_backup',
			'/backups/validate-path'   => 'route_validate_path',
			'/backup/start'            => 'route_backup_start',
			'/backup/step'             => 'route_backup_step',
			'/backup/cancel'           => 'route_job_cancel',
			'/restore/upload-chunk'    => 'route_upload_chunk',
			'/restore/start'           => 'route_restore_start',
			'/restore/step'            => 'route_restore_step',
			'/gdrive/status'           => 'route_gdrive_status',
			'/gdrive/save-credentials' => 'route_gdrive_save_credentials',
			'/gdrive/auth-url'         => 'route_gdrive_auth_url',
			'/gdrive/disconnect'       => 'route_gdrive_disconnect',
			'/gdrive/list'             => 'route_gdrive_list',
			'/gdrive/test'             => 'route_gdrive_test',
		);

		if ( ! isset( $map[ $route ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown endpoint route.', 'vsa-website-migration-tool' ) ), 404 );
		}

		$method   = $map[ $route ];
		$response = call_user_func( array( $this, $method ), $request );

		if ( is_wp_error( $response ) ) {
			$status = 400;
			$data   = $response->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) ) {
				$status = (int) $data['status'];
			}
			wp_send_json_error(
				array(
					'code'    => $response->get_error_code(),
					'message' => $response->get_error_message(),
				),
				$status
			);
		}

		if ( $response instanceof \WP_REST_Response ) {
			if ( $response->get_status() >= 400 ) {
				wp_send_json_error( $response->get_data(), $response->get_status() );
			}
			wp_send_json_success( $response->get_data(), $response->get_status() );
		}

		wp_send_json_success( $response );
	}

	/**
	 * Extract sanitized parameters from either JSON body, query, or form params.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return array<string,mixed>
	 */
	private function get_params( \WP_REST_Request $request ) {
		$json = $request->get_json_params();
		if ( is_array( $json ) && ! empty( $json ) ) {
			return $this->sanitize_params( $json );
		}
		$body = $request->get_body_params();
		if ( is_array( $body ) && ! empty( $body ) ) {
			return $this->sanitize_params( $body );
		}
		return $this->sanitize_params( (array) $request->get_query_params() );
	}

	/**
	 * Return server diagnostics.
	 *
	 * @return \WP_REST_Response
	 */
	public function route_diagnostics() {
		$backup_dir = $this->path_security->get_active_backup_dir();
		return rest_ensure_response( Compat::get_diagnostics( $backup_dir ) );
	}

	/**
	 * Validate a custom server storage directory path.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_validate_path( \WP_REST_Request $request ) {
		$params   = $this->get_params( $request );
		$raw_path = isset( $params['path'] ) ? sanitize_text_field( (string) $params['path'] ) : '';
		$result   = $this->path_security->validate_custom_path( $raw_path, true );

		if ( is_wp_error( $result ) ) {
			return new \WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 400 ) );
		}

		return rest_ensure_response( $result );
	}

	/**
	 * Save plugin settings (storage path, retention, compression, GDrive folder, schedule).
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_save_settings( \WP_REST_Request $request ) {
		$params   = $this->get_params( $request );
		$settings = get_option( 'vsa_wpm_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		if ( isset( $params['storage_path'] ) ) {
			$raw_path = trim( sanitize_text_field( (string) $params['storage_path'] ) );
			if ( '' !== $raw_path ) {
				$validated = $this->path_security->validate_custom_path( $raw_path, true );
				if ( is_wp_error( $validated ) ) {
					return new \WP_Error( $validated->get_error_code(), $validated->get_error_message(), array( 'status' => 400 ) );
				}
				$settings['storage_path'] = $validated['path'];
			} else {
				$settings['storage_path'] = '';
			}
		}

		if ( isset( $params['local_retention'] ) ) {
			$settings['local_retention'] = max( 0, min( 100, (int) $params['local_retention'] ) );
		}
		if ( isset( $params['email_notifications'] ) ) {
			$settings['email_notifications'] = ! empty( $params['email_notifications'] ) ? 1 : 0;
		}
		if ( isset( $params['email_format'] ) ) {
			$settings['email_format'] = Notifier::get_format( $params );
		}
		if ( isset( $params['notification_email'] ) ) {
			$raw_email = trim( sanitize_text_field( (string) $params['notification_email'] ) );
			if ( '' !== $raw_email ) {
				$clean_email = sanitize_email( $raw_email );
				if ( '' === $clean_email || ! is_email( $clean_email ) ) {
					return new \WP_Error(
						'invalid_email',
						__( 'Please enter a valid notification email address, or leave it blank to use the Site Admin Email.', 'vsa-website-migration-tool' ),
						array( 'status' => 400 )
					);
				}
				$settings['notification_email'] = $clean_email;
			} else {
				$settings['notification_email'] = '';
			}
		}
		if ( isset( $params['gdrive_retention'] ) ) {
			$settings['gdrive_retention'] = max( 0, min( 100, (int) $params['gdrive_retention'] ) );
		}
		if ( isset( $params['gdrive_folder_path'] ) ) {
			$folder = '/' . trim( sanitize_text_field( (string) $params['gdrive_folder_path'] ), "/\\ \t\n\r" );
			$settings['gdrive_folder_path'] = ( '/' === $folder ) ? '/VSA-WP-Backups' : $folder;
		}
		if ( isset( $params['compression'] ) ) {
			$settings['compression'] = ! empty( $params['compression'] ) ? 1 : 0;
		}
		if ( isset( $params['schedule_enabled'] ) ) {
			$settings['schedule_enabled'] = ! empty( $params['schedule_enabled'] ) ? 1 : 0;
		}
		if ( isset( $params['schedule_frequency'] ) ) {
			$freq = sanitize_key( (string) $params['schedule_frequency'] );
			$settings['schedule_frequency'] = in_array( $freq, array( 'hourly', 'twicedaily', 'daily', 'weekly' ), true ) ? $freq : 'daily';
		}

		if ( empty( $settings['cron_token'] ) ) {
			$settings['cron_token'] = wp_generate_password( 32, false, false );
		}

		update_option( 'vsa_wpm_settings', $settings, false );

		if ( class_exists( '\\VSA\\WPM\\Jobs\\Scheduler' ) ) {
			$scheduler = new \VSA\WPM\Jobs\Scheduler();
			$scheduler->sync_wp_cron( $settings );
		}

		return rest_ensure_response(
			array(
				'saved'      => true,
				'settings'   => $settings,
				'active_dir' => $this->path_security->get_active_backup_dir(),
			)
		);
	}

	/**
	 * Send a sample completion notification email to verify wp_mail() delivery.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_test_email( \WP_REST_Request $request ) {
		$params    = $this->get_params( $request );
		$raw_email = isset( $params['notification_email'] ) ? trim( sanitize_text_field( (string) $params['notification_email'] ) ) : '';
		$recipient = '';

		if ( '' !== $raw_email ) {
			$recipient = sanitize_email( $raw_email );
			if ( '' === $recipient || ! is_email( $recipient ) ) {
				return new \WP_Error(
					'invalid_email',
					__( 'Please enter a valid email address before sending a test email.', 'vsa-website-migration-tool' ),
					array( 'status' => 400 )
				);
			}
		}

		$notifier = new Notifier();
		$res      = $notifier->send_test_email( $recipient, isset( $params['email_format'] ) ? Notifier::get_format( $params ) : '' );

		if ( empty( $res['sent'] ) ) {
			return new \WP_Error(
				'test_email_failed',
				sprintf(
					/* translators: %s: recipient email */
					__( 'WordPress wp_mail() could not deliver the test email to %s. On local servers (XAMPP) or unconfigured hosts, configure SMTP.', 'vsa-website-migration-tool' ),
					$res['recipient'] ? $res['recipient'] : get_option( 'admin_email', '' )
				),
				array( 'status' => 500 )
			);
		}

		return rest_ensure_response( $res );
	}

	/**
	 * List the .vsabackup files in all server storage folders of this website.
	 *
	 * @return \WP_REST_Response
	 */
	public function route_list_backups() {
		$dir     = $this->path_security->get_active_backup_dir();
		$backups = array();

		clearstatcache();
		foreach ( $this->path_security->get_backup_dirs() as $folder ) {
			foreach ( is_dir( $folder ) ? (array) scandir( $folder ) : array() as $name ) {
				$file = $folder . '/' . $name;
				if ( '.vsabackup' !== substr( (string) $name, -10 ) || isset( $backups[ $name ] ) || ! is_file( $file ) ) {
					continue;
				}
				$modified         = (int) filemtime( $file );
				$backups[ $name ] = array(
					'name'          => $name,
					'size'          => (int) filesize( $file ),
					'modified'      => $modified,
					'modified_text' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $modified ),
					'directory'     => $folder,
					'download_url'  => self::get_download_url( $name ),
				);
			}
		}

		usort(
			$backups,
			function ( $a, $b ) {
				return $b['modified'] <=> $a['modified'];
			}
		);

		return rest_ensure_response(
			array(
				'directory'  => $dir,
				'backups'    => $backups,
				'checked_at' => Compat::log_time(),
			)
		);
	}

	/**
	 * Delete a local .vsabackup file.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_delete_backup( \WP_REST_Request $request ) {
		$params = $this->get_params( $request );
		$name   = isset( $params['file'] ) ? $this->path_security->sanitize_backup_filename( (string) $params['file'] ) : '';
		$target = '' !== $name ? $this->path_security->find_backup( $name ) : '';

		if ( '' === $target ) {
			return new \WP_Error( 'file_not_found', __( 'Backup file not found.', 'vsa-website-migration-tool' ), array( 'status' => 404 ) );
		}

		wp_delete_file( $target );
		return rest_ensure_response( array( 'deleted' => true, 'file' => $name ) );
	}

	/**
	 * Stream a .vsabackup file download safely without exhausting memory.
	 *
	 * @return void
	 */
	public function handle_download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'vsa-website-migration-tool' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_file = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$job_id   = isset( $_GET['job_id'] ) ? sanitize_text_field( wp_unslash( $_GET['job_id'] ) ) : '';
		$filename = $this->path_security->sanitize_backup_filename( $raw_file );
		check_admin_referer( 'vsa_wpm_download_' . $filename );

		if ( '' !== $job_id ) {
			$job = $this->job_manager->get_job( $job_id );
			if ( ! is_wp_error( $job ) && ! empty( $job['params']['target_dir'] ) ) {
				$dir = (string) $job['params']['target_dir'];
			} else {
				$dir = $this->path_security->get_work_dir() . '/downloads';
			}
			$filepath = $this->path_security->safe_join( $dir, $filename );
		} else {
			$filepath = $this->path_security->find_backup( $filename );
		}
		if ( is_wp_error( $filepath ) || ! is_readable( $filepath ) ) {
			wp_die( esc_html__( 'Backup file not found or unreadable.', 'vsa-website-migration-tool' ), 404 );
		}

		Compat::prepare_worker_environment();

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$size   = (int) filesize( $filepath );
		$start  = 0;
		$end    = max( 0, $size - 1 );
		$status = 200;

		if ( isset( $_SERVER['HTTP_RANGE'] ) ) {
			$range_header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) );
			if ( preg_match( '/bytes=(\d*)-(\d*)/i', $range_header, $matches ) ) {
				$req_start = ( '' !== $matches[1] ) ? (int) $matches[1] : 0;
				$req_end   = ( '' !== $matches[2] ) ? (int) $matches[2] : $end;
				if ( $req_start <= $req_end && $req_end < $size ) {
					$start  = $req_start;
					$end    = $req_end;
					$status = 206;
				}
			}
		}

		$length = ( $size > 0 ) ? ( $end - $start + 1 ) : 0;

		status_header( $status );
		nocache_headers();
		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . $length );
		if ( 206 === $status ) {
			header( sprintf( 'Content-Range: bytes %d-%d/%d', $start, $end, $size ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = fopen( $filepath, 'rb' );
		if ( ! $fp ) {
			exit;
		}
		if ( $start > 0 ) {
			fseek( $fp, $start );
		}

		$remaining  = $length;
		$chunk_size = 1024 * 1024; // 1 MB stream buffer.
		while ( $remaining > 0 && ! feof( $fp ) && connection_status() === CONNECTION_NORMAL ) {
			$read = min( $chunk_size, $remaining );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$buffer = fread( $fp, $read );
			if ( false === $buffer || '' === $buffer ) {
				break;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $buffer;
			flush();
			$remaining -= strlen( $buffer );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );
		exit;
	}

	/**
	 * Start a new backup job (delegates to Backup_Runner).
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_backup_start( \WP_REST_Request $request ) {
		if ( ! class_exists( '\\VSA\\WPM\\Jobs\\Backup_Runner' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Backup engine not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$runner = new \VSA\WPM\Jobs\Backup_Runner( $this->path_security, $this->job_manager );
		return rest_ensure_response( $runner->start( $this->get_params( $request ) ) );
	}

	/**
	 * Advance a running backup job by one time-boxed slice.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_backup_step( \WP_REST_Request $request ) {
		if ( ! class_exists( '\\VSA\\WPM\\Jobs\\Backup_Runner' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Backup engine not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$params = $this->get_params( $request );
		$job_id = isset( $params['job_id'] ) ? (string) $params['job_id'] : '';
		$runner = new \VSA\WPM\Jobs\Backup_Runner( $this->path_security, $this->job_manager );
		return rest_ensure_response( $runner->step( $job_id ) );
	}

	/**
	 * Cancel an active job and clean up everything it has written.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_job_cancel( \WP_REST_Request $request ) {
		$params = $this->get_params( $request );
		$job_id = isset( $params['job_id'] ) ? (string) $params['job_id'] : '';
		$job    = $this->job_manager->get_job( $job_id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$runner = strpos( (string) $job['type'], 'restore' ) === 0
			? new \VSA\WPM\Jobs\Restore_Runner( $this->path_security, $this->job_manager )
			: new \VSA\WPM\Jobs\Backup_Runner( $this->path_security, $this->job_manager );

		return rest_ensure_response( $runner->cancel( $job_id ) );
	}

	/**
	 * Receive a single upload chunk for .vsabackup restore.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_upload_chunk( \WP_REST_Request $request ) {
		if ( ! class_exists( '\\VSA\\WPM\\Jobs\\Restore_Runner' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Restore engine not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$runner = new \VSA\WPM\Jobs\Restore_Runner( $this->path_security, $this->job_manager );
		return rest_ensure_response( $runner->receive_upload_chunk( $this->get_params( $request ) ) );
	}

	/**
	 * Start a restore job from uploaded file, local server backup, or Google Drive path.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_restore_start( \WP_REST_Request $request ) {
		if ( ! class_exists( '\\VSA\\WPM\\Jobs\\Restore_Runner' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Restore engine not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$runner = new \VSA\WPM\Jobs\Restore_Runner( $this->path_security, $this->job_manager );
		return rest_ensure_response( $runner->start( $this->get_params( $request ) ) );
	}

	/**
	 * Advance a running restore job by one time-boxed slice.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_restore_step( \WP_REST_Request $request ) {
		if ( ! class_exists( '\\VSA\\WPM\\Jobs\\Restore_Runner' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Restore engine not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$params = $this->get_params( $request );
		$job_id = isset( $params['job_id'] ) ? (string) $params['job_id'] : '';
		$runner = new \VSA\WPM\Jobs\Restore_Runner( $this->path_security, $this->job_manager );
		return rest_ensure_response( $runner->step( $job_id ) );
	}

	/**
	 * Return Google Drive connection status and redirect URI.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_gdrive_status() {
		if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_OAuth' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Google Drive module not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$oauth = new \VSA\WPM\GDrive\GDrive_OAuth();
		return rest_ensure_response( $oauth->get_status() );
	}

	/**
	 * Save user's Google Cloud Client ID & Client Secret.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_gdrive_save_credentials( \WP_REST_Request $request ) {
		if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_OAuth' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Google Drive module not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$oauth = new \VSA\WPM\GDrive\GDrive_OAuth();
		return rest_ensure_response( $oauth->save_credentials( $this->get_params( $request ) ) );
	}

	/**
	 * Generate Google OAuth2 authorization URL.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_gdrive_auth_url() {
		if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_OAuth' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Google Drive module not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$oauth = new \VSA\WPM\GDrive\GDrive_OAuth();
		return rest_ensure_response( $oauth->get_authorization_url() );
	}

	/**
	 * Handle OAuth2 redirect callback from Google.
	 *
	 * @return void
	 */
	public function handle_gdrive_callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'vsa-website-migration-tool' ), 403 );
		}
		if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_OAuth' ) ) {
			wp_die( esc_html__( 'Google Drive module not loaded.', 'vsa-website-migration-tool' ), 501 );
		}
		$oauth = new \VSA\WPM\GDrive\GDrive_OAuth();
		// Google returns here without a WordPress nonce; handle_callback() verifies the one-time "state" value instead.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$query = array(
			'error' => isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '',
			'state' => isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '',
			'code'  => isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$result = $oauth->handle_callback( $query );

		$redirect = admin_url( 'admin.php?page=vsa-website-migration-tool&tab=gdrive' );
		if ( is_wp_error( $result ) ) {
			$redirect = add_query_arg( 'gdrive_error', rawurlencode( $result->get_error_message() ), $redirect );
		} else {
			$redirect = add_query_arg( 'gdrive_connected', '1', $redirect );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Disconnect Google Drive tokens.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_gdrive_disconnect() {
		if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_OAuth' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Google Drive module not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$oauth = new \VSA\WPM\GDrive\GDrive_OAuth();
		$oauth->disconnect();
		return rest_ensure_response( array( 'disconnected' => true ) );
	}

	/**
	 * List .vsabackup files from a Google Drive folder path.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_gdrive_list( \WP_REST_Request $request ) {
		if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_Browser' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Google Drive browser not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$params  = $this->get_params( $request );
		$path    = isset( $params['path'] ) ? sanitize_text_field( (string) $params['path'] ) : '';
		$browser = new \VSA\WPM\GDrive\GDrive_Browser();
		return rest_ensure_response( $browser->list_folder_backups( $path ) );
	}

	/**
	 * Test Google Drive connection & account info.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_gdrive_test() {
		if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_Client' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Google Drive client not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}
		$client = new \VSA\WPM\GDrive\GDrive_Client();
		return rest_ensure_response( $client->get_about() );
	}

	/**
	 * Token-authenticated external cron endpoint for cPanel/system cron jobs.
	 *
	 * The token is verified by check_cron_token() before this runs.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function route_cron_run() {
		if ( ! class_exists( '\\VSA\\WPM\\Jobs\\Scheduler' ) ) {
			return new \WP_Error( 'not_implemented', __( 'Scheduler not loaded.', 'vsa-website-migration-tool' ), array( 'status' => 501 ) );
		}

		$scheduler = new \VSA\WPM\Jobs\Scheduler();
		return rest_ensure_response( $scheduler->run_external_cron_slice() );
	}
}
