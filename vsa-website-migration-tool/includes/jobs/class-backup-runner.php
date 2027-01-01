<?php
/**
 * Resumable Backup Job Runner.
 *
 * Orchestrates database export, file scanning, streaming .vsabackup archive
 * construction, local server storage/download, and optional Google Drive upload.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Jobs;

use VSA\WPM\Compat;
use VSA\WPM\Job_Manager;
use VSA\WPM\Notifier;
use VSA\WPM\Archive\VSA_Writer;
use VSA\WPM\Database\DB_Exporter;
use VSA\WPM\Filesystem\File_Scanner;
use VSA\WPM\Filesystem\Path_Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Backup_Runner {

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
	 * @param Path_Security|null $path_security Optional Path_Security.
	 * @param Job_Manager|null   $job_manager   Optional Job_Manager.
	 */
	public function __construct( ?Path_Security $path_security = null, ?Job_Manager $job_manager = null ) {
		$this->path_security = $path_security ? $path_security : new Path_Security();
		$this->job_manager   = $job_manager ? $job_manager : new Job_Manager( $this->path_security );
	}

	/**
	 * Create and initialize a new backup job.
	 *
	 * @param array<string,mixed> $params Request parameters.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function start( array $params ) {
		if ( ! $this->path_security->ensure_default_directories() ) {
			return $this->path_security->unprotected_dir_error();
		}
		$this->job_manager->purge_stale();

		$settings    = get_option( 'vsa_wpm_settings', array() );
		$mode        = isset( $params['mode'] ) ? sanitize_key( (string) $params['mode'] ) : 'file';
		$destination = isset( $params['destination'] ) ? sanitize_key( (string) $params['destination'] ) : 'download';
		$custom_path = isset( $params['storage_path'] ) ? trim( sanitize_text_field( (string) $params['storage_path'] ) ) : '';

		if ( ! in_array( $mode, array( 'file', 'gdrive' ), true ) ) {
			$mode = 'file';
		}
		if ( ! in_array( $destination, array( 'download', 'server', 'gdrive' ), true ) ) {
			$destination = 'download';
		}
		if ( 'gdrive' === $mode ) {
			$destination = 'gdrive';
			if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_Client' ) ) {
				return new \WP_Error( 'gdrive_missing', __( 'Google Drive client module is unavailable.', 'vsa-website-migration-tool' ), array( 'status' => 500 ) );
			}
			$gd_client = new \VSA\WPM\GDrive\GDrive_Client();
			$about     = $gd_client->get_about();
			if ( is_wp_error( $about ) ) {
				return new \WP_Error( $about->get_error_code(), $about->get_error_message(), array( 'status' => 400 ) );
			}
		}

		$target_dir = $this->path_security->get_active_backup_dir();
		if ( 'server' === $destination && '' !== $custom_path ) {
			$validated = $this->path_security->validate_custom_path( $custom_path, true );
			if ( is_wp_error( $validated ) ) {
				return new \WP_Error( $validated->get_error_code(), $validated->get_error_message(), array( 'status' => 400 ) );
			}
			$target_dir = $validated['path'];
		} elseif ( 'download' === $destination || 'gdrive' === $destination ) {
			$target_dir = $this->path_security->get_work_dir() . '/downloads';
		}
		if ( 'server' === $destination ) {
			$this->path_security->remember_storage_dir( $target_dir );
		}

		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = $host ? preg_replace( '/[^a-zA-Z0-9\-]/', '-', (string) $host ) : 'wordpress';
		$name = sanitize_file_name( $host . '-' . wp_date( 'Ymd-His' ) . '-' . Compat::random_token( 32 ) ) . '.vsabackup';

		$job_params = array(
			'mode'                     => $mode,
			'trigger'                  => isset( $params['trigger'] ) && 'scheduled' === $params['trigger'] ? 'scheduled' : 'manual',
			'destination'              => $destination,
			'target_dir'               => $target_dir,
			'archive_name'             => $name,
			'archive_path'             => $target_dir . '/' . $name,
			'compression'              => isset( $params['compression'] ) ? (bool) $params['compression'] : ! empty( $settings['compression'] ),
			'exclude_cache'            => isset( $params['exclude_cache'] ) ? (bool) $params['exclude_cache'] : true,
			'exclude_inactive_themes'  => ! empty( $params['exclude_inactive_themes'] ),
			'exclude_inactive_plugins' => ! empty( $params['exclude_inactive_plugins'] ),
			'exclude_tables'           => ! empty( $params['exclude_tables'] ) && is_array( $params['exclude_tables'] ) ? $params['exclude_tables'] : array(),
			'exclude_paths'            => ! empty( $params['exclude_paths'] ) && is_array( $params['exclude_paths'] ) ? $params['exclude_paths'] : array(),
			'gdrive_folder_path'       => ! empty( $params['gdrive_folder_path'] )
				? sanitize_text_field( (string) $params['gdrive_folder_path'] )
				: ( isset( $settings['gdrive_folder_path'] ) ? (string) $settings['gdrive_folder_path'] : '/VSA-WP-Backups' ),
		);

		$job_type = ( 'gdrive' === $mode ) ? 'backup_gdrive' : 'backup_file';
		$job      = $this->job_manager->create_job( $job_type, $job_params );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		$job['phase']   = 'db_export';
		$job['message'] = __( 'Exporting WordPress database...', 'vsa-website-migration-tool' );
		$this->job_manager->add_log( $job, 'Target archive: ' . $name );
		$this->job_manager->save_job( $job['id'], $job );
		set_transient( 'vsa_wpm_active_backup_lock', $job['id'], 1800 );

		return $job;
	}

	/**
	 * Advance a running backup job by one time-boxed slice.
	 *
	 * @param string $job_id Job ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function step( $job_id ) {
		Compat::prepare_worker_environment();

		$lock = $this->job_manager->acquire_lock( $job_id );
		$job  = $this->job_manager->get_job( $job_id );
		if ( is_wp_error( $job ) ) {
			$this->job_manager->release_lock( $lock );
			return $job;
		}

		if ( ! $lock ) {
			return $job;
		}

		if ( 'running' !== $job['status'] ) {
			$this->job_manager->release_lock( $lock );
			return $job;
		}

		$temp_dir = $this->job_manager->get_job_temp_dir( $job['id'] );
		if ( is_wp_error( $temp_dir ) ) {
			$this->job_manager->release_lock( $lock );
			return $temp_dir;
		}

		if ( $this->job_manager->is_cancel_requested( $job['id'] ) ) {
			$this->stop_job( $job, 'cancelled', __( 'Cancelled by user.', 'vsa-website-migration-tool' ) );
			$this->job_manager->release_lock( $lock );
			return $job;
		}

		$budget = Compat::get_time_budget();
		$result = true;

		if ( empty( $job['version'] ) ) {
			$this->upgrade_job( $job );
		}

		switch ( $job['phase'] ) {
			case 'db_export':
				$result = $this->phase_db_export( $job, $temp_dir, $budget );
				break;

			case 'file_scan':
				$result = $this->phase_file_scan( $job, $temp_dir, $budget );
				break;

			case 'archive_init':
				$result = $this->phase_archive_init( $job, $temp_dir );
				break;

			case 'archive_files':
				$result = $this->phase_archive_files( $job, $temp_dir, $budget );
				break;

			case 'upload_gdrive':
				$result = $this->phase_upload_gdrive( $job, $budget );
				break;

			case 'finalize':
				$result = $this->phase_finalize( $job );
				break;
		}

		if ( is_wp_error( $result ) ) {
			$this->stop_job( $job, 'failed', $result->get_error_message() );
			$this->job_manager->release_lock( $lock );
			return $job;
		}

		if ( 'running' === $job['status'] && $this->job_manager->is_cancel_requested( $job['id'] ) ) {
			$this->stop_job( $job, 'cancelled', __( 'Cancelled by user.', 'vsa-website-migration-tool' ) );
			$this->job_manager->release_lock( $lock );
			return $job;
		}

		$this->job_manager->save_job( $job['id'], $job );
		$this->job_manager->release_lock( $lock );
		return $job;
	}

	/**
	 * Adapt a job that was started before the plugin was updated from 1.0.8 or earlier.
	 *
	 * Those versions did not record confirmed file lengths, so an archive that is still
	 * being built is started again. A finished archive that is being uploaded is kept.
	 *
	 * @param array<string,mixed> $job Job state (by ref).
	 * @return void
	 */
	private function upgrade_job( array &$job ) {
		if ( in_array( $job['phase'], array( 'db_export', 'file_scan', 'archive_files' ), true ) ) {
			$job['phase']  = 'db_export';
			$job['cursor'] = array();
			foreach ( array( 'files_total', 'files_done', 'bytes_processed' ) as $counter ) {
				$job['stats'][ $counter ] = 0;
			}
		}
		$job['version'] = VSA_WPM_VERSION;
	}

	/**
	 * Cancel a job and remove everything it has written so far.
	 *
	 * @param string $job_id Job ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function cancel( $job_id ) {
		$this->job_manager->request_cancel( $job_id );
		$lock = $this->job_manager->acquire_lock( $job_id );
		$job  = $this->job_manager->get_job( $job_id );
		if ( is_wp_error( $job ) || 'running' !== $job['status'] ) {
			$this->job_manager->release_lock( $lock );
			return $job;
		}
		if ( $lock ) {
			$this->stop_job( $job, 'cancelled', __( 'Cancelled by user.', 'vsa-website-migration-tool' ) );
			$this->job_manager->release_lock( $lock );
			return $job;
		}

		// A step is still running and will clean up as soon as it ends.
		$job['status']  = 'cancelled';
		$job['message'] = __( 'Cancelled by user.', 'vsa-website-migration-tool' );
		return $job;
	}

	/**
	 * End a job early: delete its partial archive and temporary files, then save the final state.
	 *
	 * @param array<string,mixed> $job     Job state (by ref).
	 * @param string              $status  Final status: failed | cancelled.
	 * @param string              $message Message for the user.
	 * @return void
	 */
	private function stop_job( array &$job, $status, $message ) {
		$job['status']  = $status;
		$job['message'] = $message;
		if ( 'failed' === $status ) {
			$job['error'] = $message;
		}
		$this->job_manager->add_log( $job, $message, 'failed' === $status ? 'error' : 'warning' );

		if ( ! empty( $job['params']['archive_path'] ) && file_exists( $job['params']['archive_path'] ) ) {
			wp_delete_file( $job['params']['archive_path'] );
		}
		$this->job_manager->save_job( $job['id'], $job );
		$this->job_manager->cleanup_job_temp( $job['id'] );
		delete_transient( 'vsa_wpm_active_backup_lock' );
	}

	/**
	 * Phase 1: Pure-PHP database export.
	 *
	 * @param array<string,mixed> $job      Job state (by ref).
	 * @param string              $temp_dir Job temp directory.
	 * @param int                 $budget   Time budget in seconds.
	 * @return true|\WP_Error
	 */
	private function phase_db_export( array &$job, $temp_dir, $budget ) {
		if ( ! isset( $job['cursor']['db'] ) ) {
			$job['cursor']['db'] = array();
		}

		$sql_file = $temp_dir . '/database.sql';
		$exporter = new DB_Exporter();
		$res      = $exporter->export_slice( $sql_file, $job['cursor']['db'], $job['params'], $budget );

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$job['stats']['db_tables_total'] = $res['tables_total'];
		$job['stats']['db_tables_done']  = $res['tables_done'];

		$ratio           = $res['tables_total'] > 0 ? ( $res['tables_done'] / $res['tables_total'] ) : 1;
		$job['progress'] = min( 20, (int) round( $ratio * 20 ) );
		$job['message']  = sprintf(
			/* translators: 1: completed tables, 2: total tables */
			__( 'Exporting database (%1$d / %2$d tables)...', 'vsa-website-migration-tool' ),
			$res['tables_done'],
			$res['tables_total']
		);

		if ( $res['done'] ) {
			$this->job_manager->add_log( $job, sprintf( 'Database exported (%d tables).', $res['tables_total'] ) );
			$job['phase']    = 'file_scan';
			$job['progress'] = 22;
			$job['message']  = __( 'Scanning wp-content files...', 'vsa-website-migration-tool' );
		}

		return true;
	}

	/**
	 * Phase 2: Cursor-based wp-content scanning.
	 *
	 * @param array<string,mixed> $job      Job state (by ref).
	 * @param string              $temp_dir Job temp directory.
	 * @param int                 $budget   Time budget in seconds.
	 * @return true|\WP_Error
	 */
	private function phase_file_scan( array &$job, $temp_dir, $budget ) {
		if ( ! isset( $job['cursor']['scan'] ) ) {
			$job['cursor']['scan'] = array();
		}

		$index_file = $temp_dir . '/files.idx';
		$scanner    = new File_Scanner( $this->path_security );
		$res        = $scanner->scan_slice( $index_file, $job['cursor']['scan'], $job['params'], $budget );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$job['stats']['files_total'] = $res['files_found'];
		$job['progress']             = $res['done'] ? 35 : 28;
		$job['message']              = sprintf(
			/* translators: %d: discovered file count */
			__( 'Scanning files (%d discovered)...', 'vsa-website-migration-tool' ),
			$res['files_found']
		);

		if ( $res['done'] ) {
			$target_dir = $job['params']['target_dir'];
			if ( ! Compat::has_disk_space( $target_dir, $res['total_bytes'] ) ) {
				return new \WP_Error( 'insufficient_disk_space', __( 'Insufficient free disk space on the server to build this backup.', 'vsa-website-migration-tool' ) );
			}
			$this->job_manager->add_log( $job, sprintf( 'Scanned %d files (%s).', $res['files_found'], size_format( $res['total_bytes'] ) ) );
			$job['phase']   = 'archive_init';
			$job['message'] = __( 'Creating .vsabackup archive header and database entry...', 'vsa-website-migration-tool' );
		}

		return true;
	}

	/**
	 * Phase 3: Create .vsabackup archive, write manifest.json and database.sql.
	 *
	 * @param array<string,mixed> $job      Job state (by ref).
	 * @param string              $temp_dir Job temp directory.
	 * @return true|\WP_Error
	 */
	private function phase_archive_init( array &$job, $temp_dir ) {
		global $wp_version, $wpdb;

		// Write the archive only into a folder of this plugin that refuses direct access.
		if ( ! $this->path_security->protect_storage_dir( $job['params']['target_dir'] ) ) {
			return $this->path_security->unprotected_dir_error();
		}

		$archive_path = $job['params']['archive_path'];
		$writer       = new VSA_Writer( $archive_path, ! empty( $job['params']['compression'] ) );

		$created = $writer->create();
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$db_info  = Compat::get_db_info();
		$urls     = Compat::get_site_urls();
		$manifest = array(
			'format_version' => '1.0',
			'plugin_version' => VSA_WPM_VERSION,
			'wp_version'     => $wp_version,
			'php_version'    => PHP_VERSION,
			'db_engine'      => $db_info['engine'],
			'db_version'     => $db_info['version'],
			'table_prefix'   => $wpdb->prefix,
			'siteurl'        => $urls['siteurl'],
			'home'           => $urls['home'],
			'content_url'    => $urls['content_url'],
			'abspath'        => untrailingslashit( Compat::normalize_path( ABSPATH ) ),
			'wp_content_dir' => Compat::get_content_dir(),
			'created_at'     => gmdate( 'c' ),
			'files_total'    => (int) $job['stats']['files_total'],
		);

		$m_res = $writer->add_from_string( 'M', 'manifest.json', (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT ) );
		if ( is_wp_error( $m_res ) ) {
			return $m_res;
		}

		$sql_file = $temp_dir . '/database.sql';
		$d_res    = $writer->add_file( 'D', $sql_file, 'database.sql' );
		if ( is_wp_error( $d_res ) ) {
			return $d_res;
		}

		$archive_size = $writer->get_size();
		$writer->close();

		$job['cursor']['archive'] = array(
			'size'          => $archive_size,
			'idx_offset'    => 0,
			'entries_count' => 2,
		);
		$job['phase']             = 'archive_files';
		$job['progress']          = 40;
		$job['message']           = __( 'Archiving website files into .vsabackup...', 'vsa-website-migration-tool' );

		return true;
	}

	/**
	 * Phase 4: Stream wp-content files from files.idx into .vsabackup in time-boxed slices.
	 *
	 * @param array<string,mixed> $job      Job state (by ref).
	 * @param string              $temp_dir Job temp directory.
	 * @param int                 $budget   Time budget in seconds.
	 * @return true|\WP_Error
	 */
	private function phase_archive_files( array &$job, $temp_dir, $budget ) {
		$start      = microtime( true );
		$index_file = $temp_dir . '/files.idx';
		$cursor     = &$job['cursor']['archive'];

		// The dump is safely inside the archive now, so free its disk space.
		if ( file_exists( $temp_dir . '/database.sql' ) ) {
			wp_delete_file( $temp_dir . '/database.sql' );
		}

		$writer = new VSA_Writer( $job['params']['archive_path'], ! empty( $job['params']['compression'] ) );
		$opened = $writer->open_for_append( (int) $cursor['size'] );
		if ( is_wp_error( $opened ) ) {
			return $opened;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $index_file, 'rb' );
		if ( ! $fp ) {
			return new \WP_Error( 'index_open_failed', __( 'Could not open file index.', 'vsa-website-migration-tool' ) );
		}

		fseek( $fp, (int) $cursor['idx_offset'] );

		while ( ! feof( $fp ) ) {
			if ( ( microtime( true ) - $start ) >= $budget || Compat::is_memory_low() ) {
				break;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			$line = fgets( $fp );
			if ( false === $line ) {
				break;
			}

			$cursor['idx_offset'] = ftell( $fp );
			$line                 = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$item = json_decode( $line, true );
			if ( ! is_array( $item ) || empty( $item['abs'] ) || empty( $item['rel'] ) ) {
				continue;
			}

			$entry_start = $writer->get_size();
			$written     = $writer->add_file( 'F', $item['abs'], $item['rel'] );
			if ( ! is_wp_error( $written ) ) {
				++$cursor['entries_count'];
				$job['stats']['bytes_processed'] += (int) $item['sz'];
			} elseif ( VSA_Writer::is_source_error( $written ) && $writer->truncate( $entry_start ) ) {
				// The file vanished or cannot be read: leave it out completely and say so.
				$job['stats']['files_skipped'] = isset( $job['stats']['files_skipped'] ) ? $job['stats']['files_skipped'] + 1 : 1;
				$this->job_manager->add_log( $job, 'Skipped file: ' . $item['rel'] . ' (' . $written->get_error_message() . ')', 'warning' );
			} else {
				// Anything else means the archive itself could not be written.
				$writer->close();
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return $written;
			}
			++$job['stats']['files_done'];
		}

		$eof = feof( $fp );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		$total = max( 1, (int) $job['stats']['files_total'] );
		$done  = min( $total, (int) $job['stats']['files_done'] );
		$max_p = ( 'gdrive' === $job['params']['mode'] ) ? 75 : 95;

		$job['progress'] = min( $max_p, 40 + (int) round( ( $done / $total ) * ( $max_p - 40 ) ) );
		$job['message']  = sprintf(
			/* translators: 1: archived files count, 2: total files count */
			__( 'Archiving files (%1$d / %2$d)...', 'vsa-website-migration-tool' ),
			$done,
			$total
		);

		if ( $eof ) {
			$fin = $writer->finalize( (int) $cursor['entries_count'] );
			if ( is_wp_error( $fin ) ) {
				return $fin;
			}
			$this->job_manager->add_log( $job, 'Archive .vsabackup built successfully.' );

			if ( 'gdrive' === $job['params']['mode'] ) {
				$job['phase']   = 'upload_gdrive';
				$job['message'] = __( 'Uploading .vsabackup to Google Drive...', 'vsa-website-migration-tool' );
			} else {
				$job['phase']   = 'finalize';
				$job['message'] = __( 'Finalizing backup...', 'vsa-website-migration-tool' );
			}
		} else {
			$cursor['size'] = $writer->get_size();
			$writer->close();
		}

		return true;
	}

	/**
	 * Phase 5 (Google Drive mode): Resumable 5 MB chunk upload to Google Drive.
	 *
	 * @param array<string,mixed> $job    Job state (by ref).
	 * @param int                 $budget Time budget in seconds.
	 * @return true|\WP_Error
	 */
	private function phase_upload_gdrive( array &$job, $budget ) {
		if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_Client' ) ) {
			return new \WP_Error( 'gdrive_missing', __( 'Google Drive client module is unavailable.', 'vsa-website-migration-tool' ) );
		}

		if ( ! isset( $job['cursor']['gdrive'] ) ) {
			$job['cursor']['gdrive'] = array();
		}

		$client = new \VSA\WPM\GDrive\GDrive_Client();
		$res    = $client->upload_file_slice(
			$job['params']['archive_path'],
			$job['params']['archive_name'],
			$job['params']['gdrive_folder_path'],
			$job['cursor']['gdrive'],
			$budget
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$ratio           = $res['total_bytes'] > 0 ? ( $res['uploaded_bytes'] / $res['total_bytes'] ) : 1;
		$job['progress'] = min( 98, 75 + (int) round( $ratio * 23 ) );
		$job['message']  = sprintf(
			/* translators: 1: uploaded size, 2: total size */
			__( 'Uploading to Google Drive (%1$s / %2$s)...', 'vsa-website-migration-tool' ),
			size_format( $res['uploaded_bytes'] ),
			size_format( $res['total_bytes'] )
		);

		if ( $res['done'] ) {
			$oauth_status                         = ( new \VSA\WPM\GDrive\GDrive_OAuth() )->get_status();
			$job['result']['gdrive_file_id']      = $res['file_id'];
			$job['result']['gdrive_folder_id']    = isset( $res['folder_id'] ) ? (string) $res['folder_id'] : '';
			$job['result']['gdrive_file_path']    = trailingslashit( $job['params']['gdrive_folder_path'] ) . $job['params']['archive_name'];
			$job['result']['gdrive_account_email'] = isset( $oauth_status['account_email'] ) ? (string) $oauth_status['account_email'] : '';
			$job['result']['file_size']           = (int) $res['total_bytes'];
			$this->job_manager->add_log( $job, 'Uploaded to Google Drive: ' . $job['result']['gdrive_file_path'] );

			// Apply Google Drive retention policy.
			$settings  = get_option( 'vsa_wpm_settings', array() );
			$retention = isset( $settings['gdrive_retention'] ) ? (int) $settings['gdrive_retention'] : 5;
			if ( $retention > 0 ) {
				$client->apply_retention( $job['params']['gdrive_folder_path'], $retention );
			}

			// Remove staging archive from local disk after Drive upload succeeds.
			wp_delete_file( $job['params']['archive_path'] );
			$job['phase'] = 'finalize';
		}

		return true;
	}

	/**
	 * Phase 6: Retention cleanup, temp cleanup, and output URLs.
	 *
	 * @param array<string,mixed> $job Job state (by ref).
	 * @return true
	 */
	private function phase_finalize( array &$job ) {
		$archive_path = $job['params']['archive_path'];
		$archive_name = $job['params']['archive_name'];
		$destination  = $job['params']['destination'];

		if ( 'server' === $destination && file_exists( $archive_path ) ) {
			$job['result']['file_path'] = $archive_path;
			$job['result']['file_size'] = (int) filesize( $archive_path );
			$this->job_manager->add_log( $job, 'Stored on the server: ' . $archive_path );
			$this->apply_local_retention( $job['params']['target_dir'] );
		}

		if ( 'download' === $destination && file_exists( $archive_path ) ) {
			$job['result']['file_size']    = (int) filesize( $archive_path );
			$job['result']['download_url'] = \VSA\WPM\Api\Endpoints::get_download_url( $archive_name, $job['id'] );
			$this->job_manager->add_log( $job, 'The download stays available for 24 hours and is then deleted from the server.' );
			wp_schedule_single_event( time() + DAY_IN_SECONDS + HOUR_IN_SECONDS, Scheduler::CLEANUP_HOOK );
		}

		$job['result']['archive_name'] = $archive_name;
		$job['result']['completed_at'] = time();
		$job['status']                 = 'completed';
		$job['phase']                  = 'completed';
		$job['progress']               = 100;
		$job['message']                = __( 'Backup completed successfully!', 'vsa-website-migration-tool' );
		if ( ! empty( $job['stats']['files_skipped'] ) ) {
			$job['message'] = sprintf(
				/* translators: %d: number of files that could not be read */
				_n( 'Backup completed, but %d file could not be read and was left out. See the log.', 'Backup completed, but %d files could not be read and were left out. See the log.', (int) $job['stats']['files_skipped'], 'vsa-website-migration-tool' ),
				(int) $job['stats']['files_skipped']
			);
		}

		$this->job_manager->add_log( $job, 'Backup job completed.' );

		$notifier = new Notifier();
		$notifier->send_job_completion_email( $job, $this->job_manager );

		$this->job_manager->cleanup_job_temp( $job['id'] );
		delete_transient( 'vsa_wpm_active_backup_lock' );

		return true;
	}

	/**
	 * Keep only the newest N .vsabackup files in a local server directory.
	 *
	 * @param string $dir Backup storage directory.
	 * @return void
	 */
	private function apply_local_retention( $dir ) {
		$settings  = get_option( 'vsa_wpm_settings', array() );
		$retention = isset( $settings['local_retention'] ) ? (int) $settings['local_retention'] : 5;
		if ( $retention <= 0 || ! is_dir( $dir ) ) {
			return;
		}

		$files = glob( $dir . '/*.vsabackup' );
		if ( ! is_array( $files ) || count( $files ) <= $retention ) {
			return;
		}

		usort(
			$files,
			function ( $a, $b ) {
				return filemtime( $b ) <=> filemtime( $a );
			}
		);

		$to_delete = array_slice( $files, $retention );
		foreach ( $to_delete as $old_file ) {
			wp_delete_file( $old_file );
		}
	}
}
