<?php
/**
 * Resumable Job State Machine.
 *
 * Persists job state, cursor offsets, progress percentage, and logs to atomic
 * JSON files inside the protected work directory so multi-step backups and
 * restores resume cleanly across HTTP requests on any server.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM;

use VSA\WPM\Filesystem\Path_Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Job_Manager {

	/**
	 * Path security helper.
	 *
	 * @var Path_Security
	 */
	private $path_security;

	/**
	 * Constructor.
	 *
	 * @param Path_Security|null $path_security Optional Path_Security instance.
	 */
	public function __construct( ?Path_Security $path_security = null ) {
		$this->path_security = $path_security ? $path_security : new Path_Security();
	}

	/**
	 * Return jobs directory path.
	 *
	 * @return string
	 */
	public function get_jobs_dir() {
		$dir = $this->path_security->get_work_dir() . '/jobs';
		$this->path_security->ensure_directory_protected( $dir );
		return $dir;
	}

	/**
	 * Validate a job ID format (alphanumeric + hyphens only).
	 *
	 * @param string $job_id Job ID.
	 * @return string|\WP_Error
	 */
	public function sanitize_job_id( $job_id ) {
		$job_id = preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $job_id );
		if ( strlen( $job_id ) < 8 ) {
			return new \WP_Error( 'invalid_job_id', __( 'Invalid job ID.', 'vsa-website-migration-tool' ) );
		}
		return $job_id;
	}

	/**
	 * Create a new resumable job.
	 *
	 * @param string               $type   Job type ('backup_file', 'backup_gdrive', 'restore_file', 'restore_gdrive').
	 * @param array<string,mixed>  $params Initial job parameters.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function create_job( $type, array $params = array() ) {
		$job_id = wp_generate_uuid4();
		$now    = time();

		$state = array(
			'id'         => $job_id,
			'type'       => sanitize_key( $type ),
			'version'    => VSA_WPM_VERSION,
			'status'     => 'running', // running | completed | failed | cancelled
			'phase'      => 'init',
			'progress'   => 0,
			'message'    => __( 'Initializing job...', 'vsa-website-migration-tool' ),
			'created_at' => $now,
			'updated_at' => $now,
			'params'     => $params,
			'cursor'     => array(),
			'stats'      => array(
				'db_tables_total' => 0,
				'db_tables_done'  => 0,
				'files_total'     => 0,
				'files_done'      => 0,
				'bytes_processed' => 0,
			),
			'result'     => array(),
			'error'      => '',
			'logs'       => array(
				array(
					'time'  => Compat::log_time( $now ),
					'level' => 'info',
					'text'  => sprintf( 'Job %s (%s) created.', $job_id, sanitize_key( $type ) ),
				),
			),
		);

		$saved = $this->save_job( $job_id, $state );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return $state;
	}

	/**
	 * Load an existing job state.
	 *
	 * @param string $job_id Job ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function get_job( $job_id ) {
		$job_id = $this->sanitize_job_id( $job_id );
		if ( is_wp_error( $job_id ) ) {
			return $job_id;
		}

		$file = $this->get_jobs_dir() . '/' . $job_id . '.json';
		if ( ! is_readable( $file ) ) {
			return new \WP_Error( 'job_not_found', __( 'Backup/restore job state not found.', 'vsa-website-migration-tool' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = file_get_contents( $file );
		if ( false === $raw ) {
			return new \WP_Error( 'job_read_failed', __( 'Could not read job state file.', 'vsa-website-migration-tool' ) );
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'job_corrupt', __( 'Job state file is corrupted.', 'vsa-website-migration-tool' ) );
		}

		// A job started before the storage folder was renamed continues at the new location.
		foreach ( array( 'params', 'cursor', 'result' ) as $section ) {
			if ( isset( $data[ $section ] ) && is_array( $data[ $section ] ) ) {
				array_walk_recursive( $data[ $section ], array( $this->path_security, 'update_legacy_path' ) );
			}
		}

		return $data;
	}

	/**
	 * Atomically save job state to disk (temp file + rename).
	 *
	 * @param string              $job_id Job ID.
	 * @param array<string,mixed> $state  Job state array.
	 * @return true|\WP_Error
	 */
	public function save_job( $job_id, array $state ) {
		$job_id = $this->sanitize_job_id( $job_id );
		if ( is_wp_error( $job_id ) ) {
			return $job_id;
		}

		$state['updated_at'] = time();
		if ( isset( $state['logs'] ) && count( $state['logs'] ) > 120 ) {
			$state['logs'] = array_slice( $state['logs'], -120 );
		}

		$target = $this->get_jobs_dir() . '/' . $job_id . '.json';
		$tmp    = $target . '.tmp-' . wp_generate_password( 6, false, false );
		$json   = wp_json_encode( $state, JSON_PRETTY_PRINT );

		if ( false === $json ) {
			return new \WP_Error( 'job_encode_failed', __( 'Failed to encode job state.', 'vsa-website-migration-tool' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $tmp, $json, LOCK_EX ) ) {
			return new \WP_Error( 'job_write_failed', __( 'Failed to write job state file.', 'vsa-website-migration-tool' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $tmp, $target ) ) {
			// Fallback copy+unlink on Windows if file handle was briefly held.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$ok = @file_put_contents( $target, $json, LOCK_EX );
			wp_delete_file( $tmp );
			if ( false === $ok ) {
				return new \WP_Error( 'job_rename_failed', __( 'Failed to commit job state update.', 'vsa-website-migration-tool' ) );
			}
		}

		return true;
	}

	/**
	 * Append a log entry to an in-memory job state array.
	 *
	 * @param array<string,mixed> $state   Job state (passed by reference).
	 * @param string              $message Log message.
	 * @param string              $level   info | warning | error.
	 * @return void
	 */
	public function add_log( array &$state, $message, $level = 'info' ) {
		if ( ! isset( $state['logs'] ) || ! is_array( $state['logs'] ) ) {
			$state['logs'] = array();
		}
		$state['logs'][] = array(
			'time'  => Compat::log_time(),
			'level' => $level,
			'text'  => (string) $message,
		);
	}

	/**
	 * Acquire a non-blocking step lock for a job to prevent concurrent step execution.
	 *
	 * @param string $job_id Job ID.
	 * @return resource|false File handle lock on success, false if already locked.
	 */
	public function acquire_lock( $job_id ) {
		$job_id = $this->sanitize_job_id( $job_id );
		if ( is_wp_error( $job_id ) ) {
			return false;
		}

		$lock_file = $this->get_jobs_dir() . '/' . $job_id . '.lock';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $lock_file, 'c+' );
		if ( ! $fp ) {
			return false;
		}

		if ( ! @flock( $fp, LOCK_EX | LOCK_NB ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			return false;
		}

		return $fp;
	}

	/**
	 * Release a previously acquired job step lock.
	 *
	 * @param resource|false $handle Lock file handle.
	 * @return void
	 */
	public function release_lock( $handle ) {
		if ( is_resource( $handle ) ) {
			@flock( $handle, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			@fclose( $handle );
		}
	}

	/**
	 * Ask a job to stop. A step that is still running notices this before it saves its state.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function request_cancel( $job_id ) {
		$job_id = $this->sanitize_job_id( $job_id );
		if ( ! is_wp_error( $job_id ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $this->get_jobs_dir() . '/' . $job_id . '.cancel', '1' );
		}
	}

	/**
	 * Whether the user has asked this job to stop.
	 *
	 * @param string $job_id Job ID.
	 * @return bool
	 */
	public function is_cancel_requested( $job_id ) {
		$job_id = $this->sanitize_job_id( $job_id );
		if ( is_wp_error( $job_id ) ) {
			return false;
		}
		$file = $this->get_jobs_dir() . '/' . $job_id . '.cancel';
		clearstatcache( true, $file );
		return file_exists( $file );
	}

	/**
	 * Remove old downloads, uploads, job files and abandoned jobs from the working folder.
	 *
	 * @return void
	 */
	public function purge_stale() {
		$work_dir = $this->path_security->get_work_dir();
		$day_ago  = time() - DAY_IN_SECONDS;
		$in_use   = array();

		foreach ( (array) glob( $this->get_jobs_dir() . '/*.json' ) as $file ) {
			if ( ! $file ) {
				continue;
			}
			$job     = $this->get_job( basename( $file, '.json' ) );
			$running = ! is_wp_error( $job ) && 'running' === $job['status'];
			$recent  = (int) @filemtime( $file ) > $day_ago;

			// Long jobs, such as large Google Drive uploads, still need files that are older than a day.
			if ( $running && ( $recent || ! empty( $job['cursor']['apply_started'] ) ) ) {
				$in_use[] = $job['id'] . '.lock';
				if ( ! empty( $job['params']['archive_path'] ) ) {
					$in_use[] = basename( $job['params']['archive_path'] );
				}
			}
			if ( $recent ) {
				continue;
			}
			if ( $running ) {
				// Files already replaced by an interrupted restore need the administrator's decision.
				if ( ! empty( $job['cursor']['apply_started'] ) ) {
					continue;
				}
				$runner = strpos( (string) $job['type'], 'restore' ) === 0
					? new \VSA\WPM\Jobs\Restore_Runner( $this->path_security, $this )
					: new \VSA\WPM\Jobs\Backup_Runner( $this->path_security, $this );
				$runner->cancel( $job['id'] );
			}
			if ( (int) @filemtime( $file ) < time() - WEEK_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}

		$patterns = array( '/downloads/*.vsabackup', '/uploads/*.vsabackup*', '/jobs/*.lock', '/jobs/*.cancel', '/jobs/*.tmp-*' );
		foreach ( $patterns as $pattern ) {
			foreach ( (array) glob( $work_dir . $pattern ) as $file ) {
				if ( $file && (int) @filemtime( $file ) < $day_ago && ! in_array( basename( $file ), $in_use, true ) ) {
					wp_delete_file( $file );
				}
			}
		}
	}

	/**
	 * Get working temp directory dedicated to a specific job ID.
	 *
	 * @param string $job_id Job ID.
	 * @return string|\WP_Error
	 */
	public function get_job_temp_dir( $job_id ) {
		$job_id = $this->sanitize_job_id( $job_id );
		if ( is_wp_error( $job_id ) ) {
			return $job_id;
		}
		$dir = $this->path_security->get_work_dir() . '/staging/' . $job_id;
		$this->path_security->ensure_directory_protected( $dir );
		return $dir;
	}

	/**
	 * Recursively remove a job's temporary staging directory.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function cleanup_job_temp( $job_id ) {
		$job_id = $this->sanitize_job_id( $job_id );
		if ( is_wp_error( $job_id ) ) {
			return;
		}
		$dir = $this->path_security->get_work_dir() . '/staging/' . $job_id;
		if ( is_dir( $dir ) ) {
			$this->delete_directory_recursive( $dir );
		}
		$lock_file = $this->get_jobs_dir() . '/' . $job_id . '.lock';
		if ( file_exists( $lock_file ) ) {
			wp_delete_file( $lock_file );
		}
	}

	/**
	 * Recursively delete a directory and all contents safely.
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	public function delete_directory_recursive( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = @scandir( $dir );
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$target = $dir . '/' . $item;
			if ( is_dir( $target ) && ! is_link( $target ) ) {
				$this->delete_directory_recursive( $target );
			} else {
				wp_delete_file( $target );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $dir );
	}
}
