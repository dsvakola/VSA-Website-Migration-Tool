<?php
/**
 * Resumable Restore & Migration Job Runner.
 *
 * Handles chunked .vsabackup uploads (File.slice()), local server-path
 * backups, and Google Drive path downloads, then executes a safe staged
 * file apply + shadow-prefix serialized-safe DB restore + atomic table swap.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Jobs;

use VSA\WPM\Compat;
use VSA\WPM\Job_Manager;
use VSA\WPM\Notifier;
use VSA\WPM\Archive\VSA_Reader;
use VSA\WPM\Database\DB_Importer;
use VSA\WPM\Database\Search_Replace;
use VSA\WPM\Filesystem\Path_Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Restore_Runner {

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
	 * Receive and append a single JS File.slice() upload chunk into uploads/<upload_id>.vsabackup.
	 *
	 * @param array<string,mixed> $params Chunk metadata.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function receive_upload_chunk( array $params ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_FILES['chunk'] ) || ! isset( $_FILES['chunk']['tmp_name'] ) ) {
			return new \WP_Error( 'missing_chunk', __( 'No upload chunk file received.', 'vsa-website-migration-tool' ), array( 'status' => 400 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$error_code = isset( $_FILES['chunk']['error'] ) ? (int) $_FILES['chunk']['error'] : UPLOAD_ERR_OK;
		if ( UPLOAD_ERR_OK !== $error_code ) {
			return new \WP_Error( 'upload_error', sprintf( 'PHP upload error code %d.', $error_code ), array( 'status' => 400 ) );
		}

		$upload_id    = isset( $params['upload_id'] ) ? preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $params['upload_id'] ) : '';
		$chunk_index  = isset( $params['chunk_index'] ) ? (int) $params['chunk_index'] : 0;
		$total_chunks = isset( $params['total_chunks'] ) ? max( 1, (int) $params['total_chunks'] ) : 1;

		if ( strlen( $upload_id ) < 8 ) {
			$upload_id = wp_generate_uuid4();
		}

		$uploads_dir = $this->path_security->get_work_dir() . '/uploads';
		if ( ! $this->path_security->ensure_default_directories() ) {
			return $this->path_security->unprotected_dir_error();
		}

		$part_file = $uploads_dir . '/' . $upload_id . '.vsabackup.part';
		$final     = $uploads_dir . '/' . $upload_id . '.vsabackup';

		$state_file = $uploads_dir . '/' . $upload_id . '.vsabackup.json';
		$state      = array(
			'next'  => 0,
			'bytes' => 0,
		);
		if ( file_exists( $state_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$saved = json_decode( (string) file_get_contents( $state_file ), true );
			if ( is_array( $saved ) && isset( $saved['next'], $saved['bytes'] ) ) {
				$state = array_map( 'intval', $saved );
			}
		}

		// The browser resends a chunk when it did not receive our answer: accept it without storing it twice.
		if ( $chunk_index < $state['next'] ) {
			return array(
				'upload_id'   => $upload_id,
				'chunk_index' => $chunk_index,
				'ready'       => $state['next'] >= $total_chunks && file_exists( $final ),
				'bytes'       => $state['bytes'],
			);
		}
		if ( $chunk_index > $state['next'] ) {
			return new \WP_Error( 'chunk_out_of_order', __( 'An earlier part of the upload is missing. Please start the upload again.', 'vsa-website-migration-tool' ), array( 'status' => 409 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$tmp_name = $_FILES['chunk']['tmp_name'];
		if ( ! is_uploaded_file( $tmp_name ) ) {
			return new \WP_Error( 'invalid_upload', __( 'Invalid uploaded chunk file.', 'vsa-website-migration-tool' ), array( 'status' => 400 ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$in = @fopen( $tmp_name, 'rb' );
		$out = Compat::open_at( $part_file, $state['bytes'] );

		if ( ! $in || ! $out ) {
			if ( $in ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $in );
			}
			if ( $out ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
			}
			return new \WP_Error( 'chunk_io_failed', __( 'Failed to write uploaded backup chunk.', 'vsa-website-migration-tool' ), array( 'status' => 500 ) );
		}

		$copied = stream_copy_to_stream( $in, $out );
		$saved  = fflush( $out ) && (int) filesize( $tmp_name ) === (int) $copied;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $in );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );

		if ( ! $saved ) {
			return new \WP_Error( 'chunk_io_failed', __( 'Could not save the uploaded part. The server disk may be full.', 'vsa-website-migration-tool' ), array( 'status' => 500 ) );
		}

		$ready = false;
		if ( $chunk_index >= ( $total_chunks - 1 ) ) {
			if ( file_exists( $final ) ) {
				wp_delete_file( $final );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! @rename( $part_file, $final ) ) {
				return new \WP_Error( 'upload_finalize_failed', __( 'Could not finalize uploaded .vsabackup file.', 'vsa-website-migration-tool' ), array( 'status' => 500 ) );
			}
			$ready = true;
		}

		$state['next']   = $chunk_index + 1;
		$state['bytes'] += (int) $copied;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $state_file, wp_json_encode( $state ), LOCK_EX ) ) {
			return new \WP_Error( 'chunk_io_failed', __( 'Could not save the uploaded part. The server disk may be full.', 'vsa-website-migration-tool' ), array( 'status' => 500 ) );
		}

		return array(
			'upload_id'   => $upload_id,
			'chunk_index' => $chunk_index,
			'ready'       => $ready,
			'bytes'       => $state['bytes'],
		);
	}

	/**
	 * Initialize a restore job from upload, server backup file, or Google Drive path.
	 *
	 * @param array<string,mixed> $params Restore parameters.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function start( array $params ) {
		if ( ! $this->path_security->ensure_default_directories() ) {
			return $this->path_security->unprotected_dir_error();
		}
		$this->job_manager->purge_stale();

		$source = isset( $params['source'] ) ? sanitize_key( (string) $params['source'] ) : 'upload';
		if ( ! in_array( $source, array( 'upload', 'server', 'gdrive' ), true ) ) {
			return new \WP_Error( 'invalid_source', __( 'Invalid restore source.', 'vsa-website-migration-tool' ), array( 'status' => 400 ) );
		}

		$archive_path     = '';
		$delete_on_finish = false;
		$gdrive_file_id   = isset( $params['gdrive_file_id'] ) ? sanitize_text_field( (string) $params['gdrive_file_id'] ) : '';
		$gdrive_path      = isset( $params['gdrive_path'] ) ? sanitize_text_field( (string) $params['gdrive_path'] ) : '';

		if ( 'upload' === $source ) {
			$upload_id    = isset( $params['upload_id'] ) ? preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $params['upload_id'] ) : '';
			$archive_path = $this->path_security->get_work_dir() . '/uploads/' . $upload_id . '.vsabackup';
			if ( ! is_readable( $archive_path ) ) {
				return new \WP_Error( 'upload_not_found', __( 'Uploaded .vsabackup file not found.', 'vsa-website-migration-tool' ), array( 'status' => 404 ) );
			}
			$delete_on_finish = true;
		} elseif ( 'server' === $source ) {
			$file         = isset( $params['file'] ) ? $this->path_security->sanitize_backup_filename( (string) $params['file'] ) : '';
			$archive_path = $this->path_security->find_backup( $file );
			if ( '' === $archive_path || ! is_readable( $archive_path ) ) {
				return new \WP_Error( 'backup_not_found', __( 'Selected server backup file not found.', 'vsa-website-migration-tool' ), array( 'status' => 404 ) );
			}
		} elseif ( 'gdrive' === $source ) {
			if ( '' === $gdrive_file_id && '' === $gdrive_path ) {
				return new \WP_Error( 'gdrive_target_missing', __( 'Please enter a Google Drive backup file path or select a backup file.', 'vsa-website-migration-tool' ), array( 'status' => 400 ) );
			}
		}

		$settings = get_option( 'vsa_wpm_settings', array() );
		$job_type = ( 'gdrive' === $source ) ? 'restore_gdrive' : 'restore_file';
		$job      = $this->job_manager->create_job(
			$job_type,
			array(
				'source'           => $source,
				'archive_path'     => $archive_path,
				'delete_on_finish' => $delete_on_finish,
				'gdrive_file_id'   => $gdrive_file_id,
				'gdrive_path'      => $gdrive_path,
				'notify_enabled'   => ( ! is_array( $settings ) || ! isset( $settings['email_notifications'] ) || ! empty( $settings['email_notifications'] ) ) ? 1 : 0,
				'notify_format'    => Notifier::get_format( is_array( $settings ) ? $settings : array() ),
				'notify_email'     => ( is_array( $settings ) && ! empty( $settings['notification_email'] ) ) ? sanitize_email( (string) $settings['notification_email'] ) : sanitize_email( (string) get_option( 'admin_email', '' ) ),
			)
		);

		if ( is_wp_error( $job ) ) {
			return $job;
		}

		if ( 'gdrive' === $source ) {
			$temp_dir                          = $this->job_manager->get_job_temp_dir( $job['id'] );
			$job['params']['archive_path']     = $temp_dir . '/downloaded.vsabackup';
			$job['params']['delete_on_finish'] = true;
			$job['phase']                      = 'download_gdrive';
			$job['message']                    = __( 'Downloading .vsabackup from Google Drive...', 'vsa-website-migration-tool' );
		} else {
			$job['phase']   = 'verify';
			$job['message'] = __( 'Verifying .vsabackup archive integrity...', 'vsa-website-migration-tool' );
		}

		$this->job_manager->save_job( $job['id'], $job );
		return $job;
	}

	/**
	 * Advance a restore job by one time-boxed slice.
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

		if ( ! $lock || 'running' !== $job['status'] ) {
			$this->job_manager->release_lock( $lock );
			return $job;
		}

		$temp_dir = $this->job_manager->get_job_temp_dir( $job['id'] );
		if ( is_wp_error( $temp_dir ) ) {
			$this->job_manager->release_lock( $lock );
			return $temp_dir;
		}

		if ( 'rollback' === $job['phase'] || $this->job_manager->is_cancel_requested( $job['id'] ) ) {
			$status  = ! empty( $job['cursor']['stop_status'] ) ? $job['cursor']['stop_status'] : 'cancelled';
			$message = ! empty( $job['cursor']['stop_message'] ) ? $job['cursor']['stop_message'] : __( 'Cancelled by user.', 'vsa-website-migration-tool' );
			$this->stop_job( $job, $status, $message );
			$this->job_manager->release_lock( $lock );
			return $job;
		}

		if ( ( empty( $job['version'] ) || VSA_WPM_VERSION !== $job['version'] ) && ! in_array( $job['phase'], array( 'download_gdrive', 'verify' ), true ) ) {
			$this->stop_job( $job, 'failed', __( 'The plugin was updated while this restore was running. Please start the restore again.', 'vsa-website-migration-tool' ) );
			$this->job_manager->release_lock( $lock );
			return $job;
		}

		$budget = Compat::get_time_budget();
		$res    = true;

		// Keep maintenance lock alive on every slice so large (10-50 GB) restores do not time out maintenance mode.
		if ( in_array( $job['phase'], array( 'extract_files', 'apply_files', 'db_import', 'search_replace', 'atomic_swap' ), true ) ) {
			update_option(
				'vsa_wpm_maintenance_lock',
				array(
					'job_id'     => $job['id'],
					'expires_at' => time() + 900,
				),
				false
			);
		}

		switch ( $job['phase'] ) {
			case 'download_gdrive':
				$res = $this->phase_download_gdrive( $job, $budget );
				break;

			case 'verify':
				$res = $this->phase_verify( $job );
				break;

			case 'extract_files':
				$res = $this->phase_extract_files( $job, $temp_dir, $budget );
				break;

			case 'apply_files':
				$res = $this->phase_apply_files( $job, $temp_dir, $budget );
				break;

			case 'db_import':
				$res = $this->phase_db_import( $job, $temp_dir, $budget );
				break;

			case 'search_replace':
				$res = $this->phase_search_replace( $job, $budget );
				break;

			case 'atomic_swap':
				$res = $this->phase_atomic_swap( $job );
				break;
		}

		if ( is_wp_error( $res ) ) {
			$this->stop_job( $job, 'failed', $res->get_error_message() );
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
	 * Cancel a restore and return the site to its earlier state.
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
			Compat::prepare_worker_environment();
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
	 * End a restore early: put replaced files back, drop temporary tables and delete temporary files.
	 *
	 * @param array<string,mixed> $job     Job state (by ref).
	 * @param string              $status  Final status: failed | cancelled.
	 * @param string              $message Message for the user.
	 * @return void
	 */
	private function stop_job( array &$job, $status, $message ) {
		// The new database is already live: going back now would mix old files with new data, so finish instead.
		if ( $this->is_swapped( $job ) ) {
			$this->finish_job( $job );
			$this->job_manager->save_job( $job['id'], $job );
			return;
		}

		if ( ! empty( $job['cursor']['apply_started'] ) ) {
			// Save the decision first, so that an interrupted rollback continues instead of the restore.
			$job['phase']                  = 'rollback';
			$job['cursor']['stop_status']  = $status;
			$job['cursor']['stop_message'] = $message;
			$this->job_manager->save_job( $job['id'], $job );

			$not_restored = $this->rollback_files( (string) $this->job_manager->get_job_temp_dir( $job['id'] ) );
			if ( $not_restored > 0 ) {
				$message .= ' ' . sprintf(
					/* translators: 1: number of files, 2: folder path */
					_n( '%1$d original file could not be put back; its copy is kept in %2$s.', '%1$d original files could not be put back; their copies are kept in %2$s.', $not_restored, 'vsa-website-migration-tool' ),
					$not_restored,
					$this->job_manager->get_job_temp_dir( $job['id'] ) . '/rollback'
				);
			} else {
				$this->job_manager->add_log( $job, 'Your original files were put back.' );
			}
		} else {
			$not_restored = 0;
		}

		if ( ! empty( $job['cursor']['shadow_prefix'] ) ) {
			$importer = new DB_Importer();
			$importer->cleanup_shadow_tables( $job['cursor']['shadow_prefix'] );
		}
		delete_option( 'vsa_wpm_maintenance_lock' );

		if ( ! empty( $job['params']['delete_on_finish'] ) && ! empty( $job['params']['archive_path'] ) && file_exists( $job['params']['archive_path'] ) ) {
			wp_delete_file( $job['params']['archive_path'] );
		}

		$job['status']  = $status;
		$job['message'] = $message;
		if ( 'failed' === $status ) {
			$job['error'] = $message;
		}
		$this->job_manager->add_log( $job, $message, 'failed' === $status ? 'error' : 'warning' );
		$this->job_manager->save_job( $job['id'], $job );
		if ( 0 === $not_restored ) {
			$this->job_manager->cleanup_job_temp( $job['id'] );
		}
	}

	/**
	 * Put back every file that this restore replaced and remove every file that it added.
	 *
	 * @param string $temp_dir Job temp directory.
	 * @return int Number of files that could not be put back.
	 */
	private function rollback_files( $temp_dir ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $temp_dir . '/apply.idx', 'rb' );
		if ( ! $fp ) {
			return 0;
		}

		$relocated = Compat::get_relocated_dirs();
		$failed    = 0;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
		while ( false !== ( $line = fgets( $fp ) ) ) {
			$rel = rtrim( $line, "\n" );
			if ( '' === $rel ) {
				continue;
			}
			$staged = $temp_dir . '/extracted/' . $rel;
			$old    = $temp_dir . '/rollback/' . $rel;
			$target = Compat::map_content_path( $rel, $relocated );
			if ( file_exists( $old ) || is_link( $old ) ) {
				if ( ! $this->move_file( $old, $target[0], $target[1] ) ) {
					++$failed;
				}
				continue;
			}
			$dest = $this->path_security->resolve_inside( $target[0], $target[1] );
			if ( ! is_wp_error( $dest ) && ! file_exists( $staged ) && is_file( $dest ) ) {
				wp_delete_file( $dest );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return $failed;
	}

	/**
	 * Move a file into a base directory, falling back to a verified copy when both folders are on different disks.
	 *
	 * The destination is resolved here, immediately before it is written: a path that leads out of the
	 * base directory through a symbolic link is refused.
	 *
	 * @param string $src      Source file.
	 * @param string $base     Directory that must contain the destination.
	 * @param string $relative Destination relative to that directory (replaced if present).
	 * @return bool
	 */
	private function move_file( $src, $base, $relative ) {
		$dest = $this->path_security->resolve_inside( $base, $relative );
		if ( is_wp_error( $dest ) ) {
			return false;
		}
		$parent = dirname( $dest );
		if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
			return false;
		}
		if ( is_dir( $dest ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( @rename( $src, $dest ) ) {
			return true;
		}
		$size = (int) filesize( $src );
		if ( ! Compat::get_filesystem()->copy( $src, $dest, true ) ) {
			return false;
		}
		clearstatcache( true, $dest );
		if ( (int) filesize( $dest ) !== $size ) {
			return false;
		}
		wp_delete_file( $src );
		return true;
	}

	/**
	 * Whether the restored tables have already replaced the live ones.
	 *
	 * @param array<string,mixed> $job Job state.
	 * @return bool
	 */
	private function is_swapped( array $job ) {
		if ( empty( $job['cursor']['swap_started'] ) ) {
			return false;
		}
		$importer = new DB_Importer();
		return ! $importer->has_tables( $job['cursor']['shadow_prefix'] );
	}

	/**
	 * Phase 0 (Google Drive restore): Resumable 5 MB chunk download from Drive.
	 *
	 * @param array<string,mixed> $job    Job state (by ref).
	 * @param int                 $budget Time budget in seconds.
	 * @return true|\WP_Error
	 */
	private function phase_download_gdrive( array &$job, $budget ) {
		if ( ! class_exists( '\\VSA\\WPM\\GDrive\\GDrive_Client' ) ) {
			return new \WP_Error( 'gdrive_missing', __( 'Google Drive client module is unavailable.', 'vsa-website-migration-tool' ) );
		}

		$client = new \VSA\WPM\GDrive\GDrive_Client();

		if ( empty( $job['params']['gdrive_file_id'] ) && ! empty( $job['params']['gdrive_path'] ) ) {
			$browser  = new \VSA\WPM\GDrive\GDrive_Browser( $client );
			$resolved = $browser->resolve_file_by_path( $job['params']['gdrive_path'] );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$job['params']['gdrive_file_id'] = $resolved['id'];
		}

		if ( ! isset( $job['cursor']['gdrive_dl'] ) ) {
			$job['cursor']['gdrive_dl'] = array();
		}

		$res = $client->download_file_slice(
			$job['params']['gdrive_file_id'],
			$job['params']['archive_path'],
			$job['cursor']['gdrive_dl'],
			$budget
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$ratio           = $res['total_bytes'] > 0 ? ( $res['downloaded_bytes'] / $res['total_bytes'] ) : 1;
		$job['progress'] = min( 20, (int) round( $ratio * 20 ) );
		$job['message']  = sprintf(
			/* translators: 1: downloaded bytes, 2: total bytes */
			__( 'Downloading from Google Drive (%1$s / %2$s)...', 'vsa-website-migration-tool' ),
			size_format( $res['downloaded_bytes'] ),
			size_format( $res['total_bytes'] )
		);

		if ( $res['done'] ) {
			$this->job_manager->add_log( $job, 'Downloaded .vsabackup from Google Drive.' );
			$job['phase']   = 'verify';
			$job['message'] = __( 'Verifying .vsabackup archive integrity...', 'vsa-website-migration-tool' );
		}

		return true;
	}

	/**
	 * Phase 1: Validate .vsabackup header, EOF, manifest, disk space, and enable maintenance mode.
	 *
	 * @param array<string,mixed> $job Job state (by ref).
	 * @return true|\WP_Error
	 */
	private function phase_verify( array &$job ) {
		$reader   = new VSA_Reader( $job['params']['archive_path'] );
		$manifest = $reader->read_manifest_and_validate();
		$reader->close();

		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}

		// The manifest comes from the backup file, so accept plain values and a valid WordPress table prefix only.
		$manifest = array_filter( $manifest, 'is_scalar' );
		if ( ! isset( $manifest['table_prefix'] ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', (string) $manifest['table_prefix'] ) ) {
			return new \WP_Error( 'invalid_manifest', __( 'The backup does not contain a valid database table prefix.', 'vsa-website-migration-tool' ) );
		}

		$work_dir = $this->path_security->get_work_dir();
		if ( ! Compat::has_disk_space( $work_dir, (int) $manifest['_archive_size'] ) ) {
			return new \WP_Error( 'insufficient_disk_space', __( 'Not enough free server disk space to extract this backup.', 'vsa-website-migration-tool' ) );
		}

		// Enable 15-minute maintenance lock during restore.
		update_option(
			'vsa_wpm_maintenance_lock',
			array(
				'job_id'     => $job['id'],
				'expires_at' => time() + 900,
			),
			false
		);

		$job['version']                 = VSA_WPM_VERSION;
		$shadow_prefix                  = 'vsatmp_' . substr( str_replace( '-', '', $job['id'] ), 0, 6 ) . '_';
		$job['cursor']['manifest']      = $manifest;
		$job['cursor']['shadow_prefix'] = $shadow_prefix;
		$job['cursor']['extract']       = array(
			'offset'        => VSA_Reader::FILE_HEADER_SIZE,
			'entries_total' => max( 1, (int) $manifest['_archive_entries'] ),
			'entries_done'  => 0,
			'idx_size'      => 0,
		);
		$job['stats']['files_total']    = isset( $manifest['files_total'] ) ? (int) $manifest['files_total'] : 0;

		$this->job_manager->add_log(
			$job,
			sprintf(
				'Verified .vsabackup from %s (WP %s, %d entries).',
				isset( $manifest['siteurl'] ) ? $manifest['siteurl'] : 'unknown',
				isset( $manifest['wp_version'] ) ? $manifest['wp_version'] : '?',
				$job['cursor']['extract']['entries_total']
			)
		);

		$job['phase']    = 'extract_files';
		$job['progress'] = 25;
		$job['message']  = __( 'Extracting backup archive...', 'vsa-website-migration-tool' );

		return true;
	}

	/**
	 * Phase 2: Stream-extract database.sql and wp-content files into job staging directory.
	 *
	 * @param array<string,mixed> $job      Job state (by ref).
	 * @param string              $temp_dir Job temp directory.
	 * @param int                 $budget   Time budget in seconds.
	 * @return true|\WP_Error
	 */
	private function phase_extract_files( array &$job, $temp_dir, $budget ) {
		$start   = microtime( true );
		$cursor  = &$job['cursor']['extract'];
		$reader  = new VSA_Reader( $job['params']['archive_path'] );
		$opened  = $reader->open();
		$list_fp = null;

		if ( is_wp_error( $opened ) ) {
			return $opened;
		}

		$relocated = Compat::get_relocated_dirs();

		// Maintain a list of extracted wp-content files for chunked apply_files phase.
		$list_fp = Compat::open_at( $temp_dir . '/apply.idx', (int) $cursor['idx_size'] );
		if ( ! $list_fp ) {
			$reader->close();
			return new \WP_Error( 'apply_idx_failed', __( 'Could not open extraction index file.', 'vsa-website-migration-tool' ) );
		}

		$done = false;

		while ( true ) {
			if ( ( microtime( true ) - $start ) >= $budget || Compat::is_memory_low() ) {
				break;
			}

			$entry = $reader->read_entry_at( (int) $cursor['offset'] );
			if ( is_wp_error( $entry ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $list_fp );
				$reader->close();
				return $entry;
			}

			if ( 'E' === $entry['type'] ) {
				$done = true;
				break;
			}

			if ( 'D' === $entry['type'] ) {
				$res = $reader->extract_entry_to_file( $entry, $temp_dir . '/database.sql' );
				if ( is_wp_error( $res ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $list_fp );
					$reader->close();
					return $res;
				}
			} elseif ( 'F' === $entry['type'] ) {
				$rel = ltrim( Compat::normalize_path( $entry['path'] ), '/' );
				// Strip leading 'wp-content/' if present.
				if ( strpos( $rel, 'wp-content/' ) === 0 ) {
					$rel = substr( $rel, strlen( 'wp-content/' ) );
				}

				if ( ! $this->should_skip_restore_path( $rel ) ) {
					$dest = $this->path_security->resolve_inside( $temp_dir, 'extracted/' . $rel );
					if ( is_wp_error( $dest ) ) {
						$this->job_manager->add_log( $job, 'Skipped an entry with an invalid file path: ' . sanitize_text_field( $rel ), 'warning' );
					} else {
						// Find out now, before anything on the site is changed, whether the file can go to its place.
						$target = Compat::map_content_path( $rel, $relocated );
						$res    = $this->path_security->resolve_inside( $target[0], $target[1] );
						if ( ! is_wp_error( $res ) ) {
							$res = $reader->extract_entry_to_file( $entry, $dest );
						}
						if ( is_wp_error( $res ) ) {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
							fclose( $list_fp );
							$reader->close();
							return $res;
						}
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
						if ( strlen( $rel ) + 1 !== @fwrite( $list_fp, $rel . "\n" ) ) {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
							fclose( $list_fp );
							$reader->close();
							return new \WP_Error( 'apply_idx_failed', __( 'Could not write the extraction index. The server disk may be full.', 'vsa-website-migration-tool' ) );
						}
					}
				}
			}

			$cursor['offset'] = (int) $entry['next_offset'];
			++$cursor['entries_done'];
		}

		$cursor['idx_size'] = (int) ftell( $list_fp );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $list_fp );
		$reader->close();

		$ratio           = $cursor['entries_done'] / max( 1, (int) $cursor['entries_total'] );
		$job['progress'] = min( 50, 25 + (int) round( $ratio * 25 ) );
		$job['message']  = sprintf(
			/* translators: 1: extracted entries, 2: total entries */
			__( 'Extracting archive (%1$d / %2$d entries)...', 'vsa-website-migration-tool' ),
			$cursor['entries_done'],
			$cursor['entries_total']
		);

		if ( $done ) {
			$job['cursor']['db_import'] = array();
			$job['phase']               = 'db_import';
			$job['message']             = __( 'Importing database into shadow tables...', 'vsa-website-migration-tool' );
			$this->job_manager->add_log( $job, 'Archive extracted and CRC32 verified.' );
		}

		return true;
	}

	/**
	 * Phase 3: Import database.sql into shadow-prefixed tables.
	 *
	 * @param array<string,mixed> $job      Job state (by ref).
	 * @param string              $temp_dir Job temp directory.
	 * @param int                 $budget   Time budget in seconds.
	 * @return true|\WP_Error
	 */
	private function phase_db_import( array &$job, $temp_dir, $budget ) {
		$sql_file      = $temp_dir . '/database.sql';
		$old_prefix    = (string) $job['cursor']['manifest']['table_prefix'];
		$shadow_prefix = $job['cursor']['shadow_prefix'];

		$importer = new DB_Importer();
		$res      = $importer->import_sql_slice( $sql_file, $old_prefix, $shadow_prefix, $job['cursor']['db_import'], $budget );

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$ratio           = $res['bytes_total'] > 0 ? ( $res['bytes_done'] / $res['bytes_total'] ) : 1;
		$job['progress'] = min( 70, 50 + (int) round( $ratio * 20 ) );
		$job['message']  = sprintf(
			/* translators: 1: imported bytes, 2: total SQL bytes */
			__( 'Importing database (%1$s / %2$s)...', 'vsa-website-migration-tool' ),
			size_format( $res['bytes_done'] ),
			size_format( $res['bytes_total'] )
		);

		if ( $res['done'] ) {
			$job['cursor']['sr'] = array();
			$job['phase']        = 'search_replace';
			$job['message']      = __( 'Updating URLs and paths (serialized-safe search & replace)...', 'vsa-website-migration-tool' );
			$this->job_manager->add_log( $job, 'Database imported into shadow tables.' );
		}

		return true;
	}

	/**
	 * Phase 4: Serialized-safe & JSON-safe Search & Replace across shadow tables.
	 *
	 * @param array<string,mixed> $job    Job state (by ref).
	 * @param int                 $budget Time budget in seconds.
	 * @return true|\WP_Error
	 */
	private function phase_search_replace( array &$job, $budget ) {
		$manifest = $job['cursor']['manifest'];
		$new_urls = Compat::get_site_urls();
		$new_meta = array(
			'siteurl'        => $new_urls['siteurl'],
			'home'           => $new_urls['home'],
			'content_url'    => $new_urls['content_url'],
			'abspath'        => untrailingslashit( Compat::normalize_path( ABSPATH ) ),
			'wp_content_dir' => Compat::get_content_dir(),
		);

		$pairs    = Search_Replace::build_replacement_map( $manifest, $new_meta );
		$importer = new DB_Importer();
		$res      = $importer->search_replace_slice( $job['cursor']['shadow_prefix'], $pairs, $job['cursor']['sr'], $budget );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$total           = max( 1, (int) $res['tables_total'] );
		$job['progress'] = min( 82, 70 + (int) round( ( $res['tables_done'] / $total ) * 12 ) );
		$job['message']  = sprintf(
			/* translators: 1: processed tables, 2: total tables */
			__( 'Updating site URLs (%1$d / %2$d tables)...', 'vsa-website-migration-tool' ),
			$res['tables_done'],
			$res['tables_total']
		);

		if ( $res['done'] ) {
			$job['phase']   = 'apply_files';
			$job['message'] = __( 'Applying extracted files to wp-content...', 'vsa-website-migration-tool' );
			$this->job_manager->add_log( $job, 'Search & replace completed.' );
		}

		return true;
	}

	/**
	 * Phase 5: Move staged files into the live site, keeping every replaced original for a rollback.
	 *
	 * Runs only after the database has been imported and prepared completely.
	 *
	 * @param array<string,mixed> $job      Job state (by ref).
	 * @param string              $temp_dir Job temp directory.
	 * @param int                 $budget   Time budget in seconds.
	 * @return true|\WP_Error
	 */
	private function phase_apply_files( array &$job, $temp_dir, $budget ) {
		$start    = microtime( true );
		$idx_file = $temp_dir . '/apply.idx';

		if ( empty( $job['cursor']['apply_started'] ) ) {
			$job['cursor']['apply_started'] = true;
			$job['cursor']['apply']         = array( 'offset' => 0 );
			$saved                          = $this->job_manager->save_job( $job['id'], $job );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $idx_file, 'rb' );
		if ( ! $fp ) {
			return new \WP_Error( 'apply_idx_open_failed', __( 'Could not read extracted files list.', 'vsa-website-migration-tool' ) );
		}

		$relocated = Compat::get_relocated_dirs();
		$cursor    = &$job['cursor']['apply'];
		$failed    = '';
		fseek( $fp, (int) $cursor['offset'] );

		while ( ! feof( $fp ) ) {
			if ( ( microtime( true ) - $start ) >= $budget || Compat::is_memory_low() ) {
				break;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			$rel = fgets( $fp );
			if ( false === $rel ) {
				break;
			}
			$next_offset = ftell( $fp );
			$rel         = rtrim( $rel, "\n" );
			$src         = $temp_dir . '/extracted/' . $rel;
			$old         = $temp_dir . '/rollback/' . $rel;

			// A missing staged file was already moved by a step that was interrupted.
			if ( '' !== $rel && file_exists( $src ) ) {
				$target = Compat::map_content_path( $rel, $relocated );
				$dest   = $this->path_security->resolve_inside( $target[0], $target[1] );
				if ( is_wp_error( $dest ) || is_dir( $dest ) ) {
					$failed = $rel;
					break;
				}
				$has_old = file_exists( $old ) || is_link( $old );
				if ( file_exists( $dest ) && ! $has_old && ! $this->move_file( $dest, $temp_dir, 'rollback/' . $rel ) ) {
					$failed = $rel;
					break;
				}
				if ( ! $this->move_file( $src, $target[0], $target[1] ) ) {
					$failed = $rel;
					break;
				}
				++$job['stats']['files_done'];
			}
			$cursor['offset'] = $next_offset;
		}

		$eof = feof( $fp );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		if ( '' !== $failed ) {
			return new \WP_Error(
				'apply_file_failed',
				sprintf(
					/* translators: %s: file path relative to wp-content */
					__( 'Could not replace the file %s. Check folder permissions and free disk space.', 'vsa-website-migration-tool' ),
					$failed
				)
			);
		}

		$total_bytes     = max( 1, (int) filesize( $idx_file ) );
		$job['progress'] = min( 95, 82 + (int) round( ( $cursor['offset'] / $total_bytes ) * 13 ) );

		if ( $eof ) {
			$job['phase']   = 'atomic_swap';
			$job['message'] = __( 'Finalizing atomic database swap...', 'vsa-website-migration-tool' );
			$this->job_manager->add_log( $job, 'Applied wp-content files.' );
		}

		return true;
	}

	/**
	 * Phase 6: Atomic table rename swap + temp cleanup + exit maintenance mode.
	 *
	 * @param array<string,mixed> $job Job state (by ref).
	 * @return true|\WP_Error
	 */
	private function phase_atomic_swap( array &$job ) {
		if ( ! $this->is_swapped( $job ) ) {
			$job['cursor']['swap_started'] = true;
			$saved                         = $this->job_manager->save_job( $job['id'], $job );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$importer   = new DB_Importer();
			$old_prefix = (string) $job['cursor']['manifest']['table_prefix'];
			$swapped    = $importer->atomic_swap( $job['cursor']['shadow_prefix'], $old_prefix );
			if ( is_wp_error( $swapped ) ) {
				return $swapped;
			}
		}

		$this->finish_job( $job );
		return true;
	}

	/**
	 * Clean up after a successful swap and report completion.
	 *
	 * @param array<string,mixed> $job Job state (by ref).
	 * @return void
	 */
	private function finish_job( array &$job ) {
		$importer = new DB_Importer();
		$importer->cleanup_shadow_tables( $importer->get_old_prefix( $job['cursor']['shadow_prefix'] ) );
		if ( ! empty( $job['cursor']['db_import']['views'] ) ) {
			$skipped = $importer->create_views( $job['cursor']['db_import']['views'], (string) $job['cursor']['manifest']['table_prefix'] );
			if ( $skipped ) {
				$this->job_manager->add_log( $job, 'These database views could not be created: ' . implode( ', ', $skipped ), 'warning' );
			}
		}
		delete_option( 'vsa_wpm_maintenance_lock' );

		// The restored database brought the source site's cron list; follow this site's own schedule setting.
		( new Scheduler() )->sync_wp_cron( (array) get_option( 'vsa_wpm_settings', array() ) );

		if ( ! empty( $job['params']['delete_on_finish'] ) && ! empty( $job['params']['archive_path'] ) ) {
			wp_delete_file( $job['params']['archive_path'] );
		}

		$this->job_manager->cleanup_job_temp( $job['id'] );

		$job['result']['completed_at'] = time();
		$job['status']                 = 'completed';
		$job['phase']                  = 'completed';
		$job['progress']               = 100;
		$job['message']                = __( 'Website restored successfully! Please log in again if your session changed.', 'vsa-website-migration-tool' );
		$this->job_manager->add_log( $job, 'Atomic database swap and cleanup completed.' );

		$override_recipient = isset( $job['params']['notify_email'] ) ? (string) $job['params']['notify_email'] : '';
		$override_enabled   = isset( $job['params']['notify_enabled'] ) ? ! empty( $job['params']['notify_enabled'] ) : null;
		$notifier           = new Notifier();
		$notifier->send_job_completion_email( $job, $this->job_manager, $override_recipient, $override_enabled );
	}

	/**
	 * Prevent restoring over the currently executing plugin or local backup folders.
	 *
	 * @param string $rel Relative path inside wp-content.
	 * @return bool
	 */
	private function should_skip_restore_path( $rel ) {
		$rel        = strtolower( $rel );
		$plugin_dir = 'plugins/' . strtolower( dirname( VSA_WPM_BASENAME ) );
		if (
			strpos( $rel, $plugin_dir . '/' ) === 0 ||
			strpos( $rel, 'uploads/' . Path_Security::BASE_DIR_NAME . '/' ) === 0 ||
			strpos( $rel, 'uploads/' . Path_Security::LEGACY_DIR_NAME . '/' ) === 0
		) {
			return true;
		}
		return false;
	}
}
