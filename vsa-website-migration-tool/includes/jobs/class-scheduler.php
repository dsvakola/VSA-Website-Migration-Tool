<?php
/**
 * Scheduled Automatic Google Drive Backup Runner.
 *
 * Supports both WordPress WP-Cron (self-chaining background slices) and an
 * external token-authenticated cPanel/system Cron URL for 100% reliability
 * on shared hosts like BigRock.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Jobs;

use VSA\WPM\Job_Manager;
use VSA\WPM\Filesystem\Path_Security;
use VSA\WPM\GDrive\GDrive_OAuth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Scheduler {

	const CRON_HOOK        = 'vsa_wpm_scheduled_gdrive_backup';
	const SLICE_HOOK       = 'vsa_wpm_continue_scheduled_backup';
	const CLEANUP_HOOK     = 'vsa_wpm_cleanup';
	const ACTIVE_JOB_OPT   = 'vsa_wpm_cron_active_job';
	const LAST_CRON_RUN    = 'vsa_wpm_cron_last_run';

	/**
	 * Register WP-Cron hooks and custom weekly schedule.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'cron_schedules', array( $this, 'add_weekly_schedule' ) );
		add_action( self::CRON_HOOK, array( $this, 'handle_scheduled_event' ) );
		add_action( self::SLICE_HOOK, array( $this, 'handle_continue_slice' ) );
		add_action( self::CLEANUP_HOOK, array( $this, 'handle_cleanup' ) );
	}

	/**
	 * Delete expired downloads, unused uploads and old job files.
	 *
	 * @return void
	 */
	public function handle_cleanup() {
		( new Job_Manager() )->purge_stale();
	}

	/**
	 * Add 'weekly' interval if not registered by WP/other plugins.
	 *
	 * @param array<string,mixed> $schedules Existing schedules.
	 * @return array<string,mixed>
	 */
	public function add_weekly_schedule( array $schedules ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once Weekly', 'vsa-website-migration-tool' ),
			);
		}
		return $schedules;
	}

	/**
	 * Synchronize WP-Cron schedule with plugin settings.
	 *
	 * @param array<string,mixed> $settings Plugin settings.
	 * @return void
	 */
	public function sync_wp_cron( array $settings ) {
		wp_clear_scheduled_hook( self::CRON_HOOK );

		if ( empty( $settings['schedule_enabled'] ) ) {
			return;
		}

		$freq = isset( $settings['schedule_frequency'] ) ? (string) $settings['schedule_frequency'] : 'daily';
		if ( ! in_array( $freq, array( 'hourly', 'twicedaily', 'daily', 'weekly' ), true ) ) {
			$freq = 'daily';
		}

		wp_schedule_event( time() + 60, $freq, self::CRON_HOOK );
	}

	/**
	 * Start a scheduled Google Drive backup when WP-Cron triggers.
	 *
	 * @return void
	 */
	public function handle_scheduled_event() {
		$settings = get_option( 'vsa_wpm_settings', array() );
		if ( empty( $settings['schedule_enabled'] ) ) {
			return;
		}
		$this->start_or_advance_scheduled_backup();
	}

	/**
	 * Continue an active scheduled backup slice via single-event WP-Cron.
	 *
	 * @return void
	 */
	public function handle_continue_slice() {
		$this->start_or_advance_scheduled_backup();
	}

	/**
	 * Entrypoint for external cPanel / server Cron URL (/wp-json/vsa-wpm/v1/cron/run?token=...).
	 *
	 * @return array<string,mixed>
	 */
	public function run_external_cron_slice() {
		$active_id = (string) get_option( self::ACTIVE_JOB_OPT, '' );
		if ( '' !== $active_id ) {
			return $this->advance_job( $active_id, true );
		}

		$settings = get_option( 'vsa_wpm_settings', array() );
		if ( empty( $settings['schedule_enabled'] ) ) {
			return array( 'status' => 'disabled', 'message' => 'Scheduled Google Drive backups are disabled.' );
		}

		$freq      = isset( $settings['schedule_frequency'] ) ? (string) $settings['schedule_frequency'] : 'daily';
		$intervals = array(
			'hourly'     => HOUR_IN_SECONDS,
			'twicedaily' => 12 * HOUR_IN_SECONDS,
			'daily'      => DAY_IN_SECONDS,
			'weekly'     => WEEK_IN_SECONDS,
		);
		$interval  = isset( $intervals[ $freq ] ) ? $intervals[ $freq ] : DAY_IN_SECONDS;
		$last_run  = (int) get_option( self::LAST_CRON_RUN, 0 );

		if ( $last_run > 0 && ( time() - $last_run ) < $interval ) {
			return array(
				'status'   => 'waiting',
				'next_due' => $last_run + $interval,
			);
		}

		return $this->start_or_advance_scheduled_backup( true );
	}

	/**
	 * Start a new Google Drive backup if none active, or advance the active one.
	 *
	 * @param bool $external_cron Whether triggered by external cron endpoint.
	 * @return array<string,mixed>
	 */
	private function start_or_advance_scheduled_backup( $external_cron = false ) {
		$oauth  = new GDrive_OAuth();
		$status = $oauth->get_status();
		if ( empty( $status['connected'] ) ) {
			return array( 'status' => 'skipped', 'message' => 'Google Drive not connected.' );
		}

		$active_id = (string) get_option( self::ACTIVE_JOB_OPT, '' );
		if ( '' === $active_id ) {
			// Skip starting a scheduled backup if a manual backup is already actively running.
			$running_manual = (string) get_transient( 'vsa_wpm_active_backup_lock' );
			if ( '' !== $running_manual ) {
				$jm       = new Job_Manager();
				$existing = $jm->get_job( $running_manual );
				if ( ! is_wp_error( $existing ) && isset( $existing['status'] ) && 'running' === $existing['status'] ) {
					return array( 'status' => 'skipped', 'message' => 'Another backup job is already in progress.' );
				}
			}

			$runner = new Backup_Runner();
			$job    = $runner->start(
				array(
					'mode'    => 'gdrive',
					'trigger' => 'scheduled',
				)
			);
			if ( is_wp_error( $job ) ) {
				return array( 'status' => 'error', 'message' => $job->get_error_message() );
			}
			$active_id = $job['id'];
			update_option( self::ACTIVE_JOB_OPT, $active_id, false );
			update_option( self::LAST_CRON_RUN, time(), false );
		}

		return $this->advance_job( $active_id, $external_cron );
	}

	/**
	 * Advance one slice of the scheduled Google Drive backup and chain next slice if needed.
	 *
	 * @param string $job_id        Active job ID.
	 * @param bool   $external_cron External cron flag.
	 * @return array<string,mixed>
	 */
	private function advance_job( $job_id, $external_cron ) {
		$path_security = new Path_Security();
		$job_manager   = new Job_Manager( $path_security );
		$runner        = new Backup_Runner( $path_security, $job_manager );
		$job           = $runner->step( $job_id );

		if ( is_wp_error( $job ) ) {
			delete_option( self::ACTIVE_JOB_OPT );
			return array( 'status' => 'error', 'message' => $job->get_error_message() );
		}

		if ( 'running' !== $job['status'] ) {
			delete_option( self::ACTIVE_JOB_OPT );
			return array(
				'status'  => $job['status'],
				'job_id'  => $job['id'],
				'message' => $job['message'],
			);
		}

		// Chain next slice so scheduled backups complete automatically without browser UI open.
		if ( ! wp_next_scheduled( self::SLICE_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::SLICE_HOOK );
		}

		// Also trigger a non-blocking loopback hit to cron/run when possible for instant chaining.
		if ( ! $external_cron ) {
			$settings = get_option( 'vsa_wpm_settings', array() );
			if ( ! empty( $settings['cron_token'] ) ) {
				wp_remote_get(
					add_query_arg(
						array( 'token' => $settings['cron_token'] ),
						rest_url( 'vsa-wpm/v1/cron/run' )
					),
					array(
						'timeout'   => 0.5,
						'blocking'  => false,
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter for requests to the own site.
						'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
					)
				);
			}
		}

		return array(
			'status'   => 'running',
			'job_id'   => $job['id'],
			'phase'    => $job['phase'],
			'progress' => $job['progress'],
			'message'  => $job['message'],
		);
	}
}
