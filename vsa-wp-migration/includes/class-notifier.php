<?php
/**
 * Email Notification Sender for Backups & Restores.
 *
 * Sends professionally formatted HTML completion emails via wp_mail() whenever
 * an automatic/manual Google Drive backup, simple file backup, or website
 * restoration finishes.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Notifier {

	/**
	 * Send a completion notification email for a finished backup or restore job.
	 *
	 * Never throws or fails the underlying job if server mail is unconfigured.
	 *
	 * @param array<string,mixed> $job                Job state array (passed by ref to allow logging).
	 * @param Job_Manager|null    $job_manager        Optional Job_Manager for logging.
	 * @param string              $override_recipient Optional pre-captured recipient email.
	 * @param bool|null           $override_enabled   Optional pre-captured enabled flag.
	 * @return bool True if wp_mail accepted the message, false otherwise.
	 */
	public function send_job_completion_email( array &$job, Job_Manager $job_manager = null, $override_recipient = '', $override_enabled = null ) {
		$settings = get_option( 'vsa_wpm_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$enabled = ( null !== $override_enabled )
			? (bool) $override_enabled
			: ( ! isset( $settings['email_notifications'] ) || ! empty( $settings['email_notifications'] ) );

		if ( ! $enabled ) {
			return false;
		}

		$recipient = $this->resolve_recipient( $override_recipient, $settings );
		if ( '' === $recipient ) {
			return false;
		}

		$completed_ts = ! empty( $job['result']['completed_at'] ) ? (int) $job['result']['completed_at'] : time();
		$created_ts   = ! empty( $job['created_at'] ) ? (int) $job['created_at'] : $completed_ts;
		$duration_sec = max( 1, $completed_ts - $created_ts );
		$date_ymd     = $this->format_date_ymd( $completed_ts );
		$time_str     = $this->format_time( $completed_ts );
		$duration_str = $this->format_duration( $duration_sec );

		$site_name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		if ( '' === trim( $site_name ) ) {
			$site_name = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		$site_url = home_url( '/' );
		$job_type = isset( $job['type'] ) ? (string) $job['type'] : 'backup_file';
		$params   = isset( $job['params'] ) && is_array( $job['params'] ) ? $job['params'] : array();
		$result   = isset( $job['result'] ) && is_array( $job['result'] ) ? $job['result'] : array();
		$stats    = isset( $job['stats'] ) && is_array( $job['stats'] ) ? $job['stats'] : array();

		$archive_name = isset( $result['archive_name'] ) ? (string) $result['archive_name'] : ( isset( $params['archive_name'] ) ? (string) $params['archive_name'] : '' );
		$file_size    = isset( $result['file_size'] ) ? size_format( (int) $result['file_size'] ) : '';
		$tables_count = isset( $stats['db_tables_total'] ) ? (int) $stats['db_tables_total'] : 0;
		$files_done   = isset( $stats['files_done'] ) ? (int) $stats['files_done'] : 0;

		$rows        = array();
		$cta_buttons = array();
		$extra_note  = '';

		$rows[] = array(
			'label' => __( 'Website', 'vsa-wp-migration' ),
			'value' => $site_name . ' (' . $site_url . ')',
		);
		$rows[] = array(
			'label' => __( 'Date (YYYY-MM-DD)', 'vsa-wp-migration' ),
			'value' => $date_ymd,
		);
		$rows[] = array(
			'label' => __( 'Completion Time', 'vsa-wp-migration' ),
			'value' => $time_str,
		);
		$rows[] = array(
			'label' => __( 'Duration', 'vsa-wp-migration' ),
			'value' => $duration_str,
		);

		if ( 'backup_gdrive' === $job_type ) {
			$is_scheduled = isset( $params['trigger'] ) && 'scheduled' === $params['trigger'];
			$freq_label   = $this->get_frequency_label( isset( $settings['schedule_frequency'] ) ? (string) $settings['schedule_frequency'] : 'daily' );
			$trigger_text = $is_scheduled
				? sprintf(
					/* translators: %s: backup frequency */
					__( 'Automatic Scheduled Google Drive Backup (%s)', 'vsa-wp-migration' ),
					$freq_label
				)
				: __( 'Manual Google Drive Backup', 'vsa-wp-migration' );

			$subject = sprintf(
				/* translators: 1: site name, 2: date YYYY-MM-DD */
				__( 'VSA WP Backup successfully completed on your Google Drive — %1$s (%2$s)', 'vsa-wp-migration' ),
				$site_name,
				$date_ymd
			);
			$heading = $is_scheduled
				? __( 'Automatic Google Drive Backup Completed', 'vsa-wp-migration' )
				: __( 'Google Drive Backup Completed', 'vsa-wp-migration' );
			$intro   = __( 'Your complete WordPress website database and files have been securely packaged into a single .vsabackup archive and uploaded to your Google Drive.', 'vsa-wp-migration' );

			$file_id      = isset( $result['gdrive_file_id'] ) ? (string) $result['gdrive_file_id'] : '';
			$folder_id    = isset( $result['gdrive_folder_id'] ) ? (string) $result['gdrive_folder_id'] : '';
			$drive_path   = isset( $result['gdrive_file_path'] ) ? (string) $result['gdrive_file_path'] : '';
			$folder_path  = isset( $params['gdrive_folder_path'] ) ? (string) $params['gdrive_folder_path'] : '/VSA-WP-Backups';
			$drive_email  = isset( $result['gdrive_account_email'] ) ? (string) $result['gdrive_account_email'] : '';

			$file_url   = '' !== $file_id ? 'https://drive.google.com/file/d/' . rawurlencode( $file_id ) . '/view' : '';
			$folder_url = '' !== $folder_id ? 'https://drive.google.com/drive/folders/' . rawurlencode( $folder_id ) : 'https://drive.google.com/drive/my-drive';

			$rows[] = array( 'label' => __( 'Operation Type', 'vsa-wp-migration' ), 'value' => $trigger_text );
			if ( '' !== $archive_name ) {
				$rows[] = array(
					'label' => __( 'Backup File (.vsabackup)', 'vsa-wp-migration' ),
					'value' => '' !== $file_size ? $archive_name . ' (' . $file_size . ')' : $archive_name,
				);
			}
			$rows[] = array(
				'label' => __( 'Backed Up Content', 'vsa-wp-migration' ),
				'value' => sprintf(
					/* translators: 1: DB tables count, 2: archived files count */
					__( '%1$d database tables, %2$d wp-content files', 'vsa-wp-migration' ),
					$tables_count,
					$files_done
				),
			);
			if ( '' !== $drive_email ) {
				$rows[] = array( 'label' => __( 'Google Drive Account', 'vsa-wp-migration' ), 'value' => $drive_email );
			}
			$rows[] = array(
				'label' => __( 'Google Drive Path', 'vsa-wp-migration' ),
				'value' => '' !== $drive_path ? $drive_path : $folder_path,
			);
			if ( '' !== $file_url ) {
				$rows[]        = array(
					'label' => __( 'Google Drive File Link', 'vsa-wp-migration' ),
					'url'   => $file_url,
					'value' => $file_url,
				);
				$cta_buttons[] = array(
					'label'   => __( 'Open Backup File in Google Drive', 'vsa-wp-migration' ),
					'url'     => $file_url,
					'primary' => true,
				);
			}
			$rows[]        = array(
				'label' => __( 'Google Drive Folder Link', 'vsa-wp-migration' ),
				'url'   => $folder_url,
				'value' => $folder_url,
			);
			$cta_buttons[] = array(
				'label'   => __( 'Open Drive Backup Folder', 'vsa-wp-migration' ),
				'url'     => $folder_url,
				'primary' => '' === $file_url,
			);
		} elseif ( 0 === strpos( $job_type, 'restore_' ) ) {
			$source = isset( $params['source'] ) ? (string) $params['source'] : 'upload';
			if ( 'gdrive' === $source ) {
				$source_label = __( 'Website Restoration from Google Drive', 'vsa-wp-migration' );
				$location     = ! empty( $params['gdrive_path'] ) ? (string) $params['gdrive_path'] : ( ! empty( $params['gdrive_file_id'] ) ? 'Drive File ID: ' . (string) $params['gdrive_file_id'] : '/VSA-WP-Backups' );
			} elseif ( 'server' === $source ) {
				$source_label = __( 'Website Restoration from Server Backup', 'vsa-wp-migration' );
				$location     = isset( $params['archive_path'] ) ? (string) $params['archive_path'] : '';
			} else {
				$source_label = __( 'Website Restoration from Uploaded .vsabackup', 'vsa-wp-migration' );
				$location     = __( 'Uploaded .vsabackup archive', 'vsa-wp-migration' );
			}

			$subject = sprintf(
				/* translators: 1: site name, 2: date YYYY-MM-DD */
				__( 'VSA WP Migration: Website restoration completed — %1$s (%2$s)', 'vsa-wp-migration' ),
				$site_name,
				$date_ymd
			);
			$heading = __( 'Website Restoration Completed', 'vsa-wp-migration' );
			$intro   = __( 'Your WordPress website database and files have been restored cleanly using atomic table swap and serialized-safe URL replacement.', 'vsa-wp-migration' );

			$rows[] = array( 'label' => __( 'Operation Type', 'vsa-wp-migration' ), 'value' => $source_label );
			if ( '' !== $location ) {
				$rows[] = array( 'label' => __( 'Backup Source', 'vsa-wp-migration' ), 'value' => $location );
			}
			$rows[] = array(
				'label' => __( 'Restored Content', 'vsa-wp-migration' ),
				'value' => sprintf(
					/* translators: %d: files count */
					__( 'Database swapped + %d wp-content files applied', 'vsa-wp-migration' ),
					$files_done
				),
			);

			$extra_note    = __( 'Tip: If this backup came from another domain or user set, please log in to WordPress Admin again and verify Settings → Permalinks.', 'vsa-wp-migration' );
			$cta_buttons[] = array(
				'label'   => __( 'Visit Restored Website', 'vsa-wp-migration' ),
				'url'     => $site_url,
				'primary' => true,
			);
			$cta_buttons[] = array(
				'label'   => __( 'Open WordPress Admin', 'vsa-wp-migration' ),
				'url'     => admin_url( 'admin.php?page=vsa-wp-migration' ),
				'primary' => false,
			);
		} else {
			$dest      = isset( $params['destination'] ) ? (string) $params['destination'] : 'download';
			$is_server = ( 'server' === $dest );
			$dest_text = $is_server
				? __( 'Simple File Backup (Stored on Server)', 'vsa-wp-migration' )
				: __( 'Simple File Backup (Direct Download)', 'vsa-wp-migration' );

			$subject = sprintf(
				/* translators: 1: site name, 2: date YYYY-MM-DD */
				__( 'VSA WP Backup completed successfully — %1$s (%2$s)', 'vsa-wp-migration' ),
				$site_name,
				$date_ymd
			);
			$heading = __( 'Website Backup Completed', 'vsa-wp-migration' );
			$intro   = $is_server
				? __( 'Your complete WordPress website database and files have been packaged into a single .vsabackup file and saved on your server.', 'vsa-wp-migration' )
				: __( 'Your complete WordPress website database and files have been packaged into a single .vsabackup file ready for download.', 'vsa-wp-migration' );

			$rows[] = array( 'label' => __( 'Operation Type', 'vsa-wp-migration' ), 'value' => $dest_text );
			if ( '' !== $archive_name ) {
				$rows[] = array(
					'label' => __( 'Backup File (.vsabackup)', 'vsa-wp-migration' ),
					'value' => '' !== $file_size ? $archive_name . ' (' . $file_size . ')' : $archive_name,
				);
			}
			$rows[] = array(
				'label' => __( 'Backed Up Content', 'vsa-wp-migration' ),
				'value' => sprintf(
					/* translators: 1: DB tables count, 2: archived files count */
					__( '%1$d database tables, %2$d wp-content files', 'vsa-wp-migration' ),
					$tables_count,
					$files_done
				),
			);
			if ( $is_server && ! empty( $result['file_path'] ) ) {
				$rows[] = array( 'label' => __( 'Server Storage Path', 'vsa-wp-migration' ), 'value' => (string) $result['file_path'] );
			}
			$cta_buttons[] = array(
				'label'   => __( 'Open VSA WP Migration', 'vsa-wp-migration' ),
				'url'     => admin_url( 'admin.php?page=vsa-wp-migration' ),
				'primary' => true,
			);
		}

		$html = $this->render_html_email(
			array(
				'subject'     => $subject,
				'heading'     => $heading,
				'badge'       => __( 'COMPLETED', 'vsa-wp-migration' ),
				'intro'       => $intro,
				'rows'        => $rows,
				'cta_buttons' => $cta_buttons,
				'extra_note'  => $extra_note,
			)
		);

		$sent = $this->deliver_mail( $recipient, $subject, $html );

		if ( $job_manager ) {
			if ( $sent ) {
				$job_manager->add_log( $job, 'Notification email sent to ' . $recipient . '.' );
			} else {
				$job_manager->add_log( $job, 'Notification email skipped or rejected by server mail handler.', 'warning' );
			}
		}

		return $sent;
	}

	/**
	 * Send a sample test email to preview formatting and verify server mail delivery.
	 *
	 * @param string $recipient Optional target email address.
	 * @return array{sent:bool,recipient:string}
	 */
	public function send_test_email( $recipient = '' ) {
		$settings = get_option( 'vsa_wpm_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$target = $this->resolve_recipient( $recipient, $settings );
		if ( '' === $target ) {
			return array(
				'sent'      => false,
				'recipient' => '',
			);
		}

		$now       = time();
		$date_ymd  = $this->format_date_ymd( $now );
		$time_str  = $this->format_time( $now );
		$site_name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		if ( '' === trim( $site_name ) ) {
			$site_name = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		$site_url = home_url( '/' );

		$subject = sprintf(
			/* translators: 1: site name, 2: date YYYY-MM-DD */
			__( 'VSA WP Backup successfully completed on your GDrive (Test Email) — %1$s (%2$s)', 'vsa-wp-migration' ),
			$site_name,
			$date_ymd
		);

		$html = $this->render_html_email(
			array(
				'subject'     => $subject,
				'heading'     => __( 'Test Notification Email', 'vsa-wp-migration' ),
				'badge'       => __( 'MAIL TEST OK', 'vsa-wp-migration' ),
				'intro'       => __( 'This is a sample notification preview from VSA WP Migration. Whenever an automatic Google Drive backup, simple file backup, or website restoration finishes, you will receive a summary like this.', 'vsa-wp-migration' ),
				'rows'        => array(
					array( 'label' => __( 'Website', 'vsa-wp-migration' ), 'value' => $site_name . ' (' . $site_url . ')' ),
					array( 'label' => __( 'Date (YYYY-MM-DD)', 'vsa-wp-migration' ), 'value' => $date_ymd ),
					array( 'label' => __( 'Time', 'vsa-wp-migration' ), 'value' => $time_str ),
					array( 'label' => __( 'Operation Type', 'vsa-wp-migration' ), 'value' => __( 'Automatic Google Drive Backup / Simple Backup / Restoration', 'vsa-wp-migration' ) ),
					array( 'label' => __( 'Sample Archive', 'vsa-wp-migration' ), 'value' => 'mysite-' . str_replace( '-', '', $date_ymd ) . '.vsabackup' ),
					array( 'label' => __( 'Google Drive Folder Link', 'vsa-wp-migration' ), 'url' => 'https://drive.google.com/drive/my-drive', 'value' => 'https://drive.google.com/drive/my-drive' ),
				),
				'cta_buttons' => array(
					array(
						'label'   => __( 'Open VSA WP Migration', 'vsa-wp-migration' ),
						'url'     => admin_url( 'admin.php?page=vsa-wp-migration' ),
						'primary' => true,
					),
				),
				'extra_note'  => __( 'Your server WordPress wp_mail() delivery is working properly.', 'vsa-wp-migration' ),
			)
		);

		$sent = $this->deliver_mail( $target, $subject, $html );
		return array(
			'sent'      => $sent,
			'recipient' => $target,
		);
	}

	/**
	 * Resolve recipient email from override, plugin settings, or WordPress admin email.
	 *
	 * @param string              $override Optional email override.
	 * @param array<string,mixed> $settings Plugin settings.
	 * @return string Sanitized email or empty string.
	 */
	private function resolve_recipient( $override, array $settings ) {
		$candidates = array(
			$override,
			isset( $settings['notification_email'] ) ? (string) $settings['notification_email'] : '',
			(string) get_option( 'admin_email', '' ),
		);

		foreach ( $candidates as $email ) {
			$clean = sanitize_email( trim( (string) $email ) );
			if ( '' !== $clean && is_email( $clean ) ) {
				return $clean;
			}
		}

		return '';
	}

	/**
	 * Send HTML email via wp_mail() cleanly.
	 *
	 * @param string $to      Recipient email.
	 * @param string $subject Email subject.
	 * @param string $html    Rendered HTML body.
	 * @return bool
	 */
	private function deliver_mail( $to, $subject, $html ) {
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
		);

		try {
			return (bool) wp_mail( $to, $subject, $html, $headers );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Format timestamp as YYYY-MM-DD in site timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	private function format_date_ymd( $timestamp ) {
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( 'Y-m-d', $timestamp );
		}
		return gmdate( 'Y-m-d', $timestamp );
	}

	/**
	 * Format timestamp with readable time and timezone offset.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	private function format_time( $timestamp ) {
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( 'h:i:s A (T, P)', $timestamp );
		}
		return gmdate( 'H:i:s', $timestamp ) . ' UTC';
	}

	/**
	 * Format elapsed duration cleanly.
	 *
	 * @param int $seconds Duration in seconds.
	 * @return string
	 */
	private function format_duration( $seconds ) {
		$seconds = max( 1, (int) $seconds );
		if ( $seconds < 60 ) {
			return sprintf( '%d sec', $seconds );
		}
		$mins = (int) floor( $seconds / 60 );
		$secs = $seconds % 60;
		if ( $mins < 60 ) {
			return sprintf( '%d min %d sec', $mins, $secs );
		}
		$hours = (int) floor( $mins / 60 );
		$mins  = $mins % 60;
		return sprintf( '%d hr %d min %d sec', $hours, $mins, $secs );
	}

	/**
	 * Human-readable label for scheduled backup frequency.
	 *
	 * @param string $freq Frequency key.
	 * @return string
	 */
	private function get_frequency_label( $freq ) {
		$map = array(
			'hourly'     => __( 'Hourly', 'vsa-wp-migration' ),
			'twicedaily' => __( 'Twice Daily', 'vsa-wp-migration' ),
			'daily'      => __( 'Daily', 'vsa-wp-migration' ),
			'weekly'     => __( 'Weekly', 'vsa-wp-migration' ),
		);
		return isset( $map[ $freq ] ) ? $map[ $freq ] : ucfirst( $freq );
	}

	/**
	 * Build a responsive, inline-CSS HTML email with Vidyasagar Academy footer.
	 *
	 * @param array<string,mixed> $data Email template variables.
	 * @return string
	 */
	private function render_html_email( array $data ) {
		$heading     = isset( $data['heading'] ) ? (string) $data['heading'] : '';
		$badge       = isset( $data['badge'] ) ? (string) $data['badge'] : 'COMPLETED';
		$intro       = isset( $data['intro'] ) ? (string) $data['intro'] : '';
		$rows        = isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array();
		$cta_buttons = isset( $data['cta_buttons'] ) && is_array( $data['cta_buttons'] ) ? $data['cta_buttons'] : array();
		$extra_note  = isset( $data['extra_note'] ) ? (string) $data['extra_note'] : '';

		ob_start();
		?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo esc_html( $heading ); ?></title>
</head>
<body style="margin:0;padding:0;background-color:#f3f5f8;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1d2327;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f3f5f8;padding:24px 12px;">
	<tr>
		<td align="center">
			<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:640px;background-color:#ffffff;border:1px solid #dcdcde;border-radius:8px;overflow:hidden;">
				<!-- Header -->
				<tr>
					<td style="background:linear-gradient(135deg,#0d2a70 0%,#0762a8 100%);background-color:#0d2a70;padding:22px 26px;color:#ffffff;">
						<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
							<tr>
								<td style="vertical-align:middle;">
									<div style="font-size:12px;letter-spacing:0.6px;text-transform:uppercase;color:#cfe4ff;font-weight:600;margin-bottom:4px;">
										<?php echo esc_html__( 'VSA WP Migration', 'vsa-wp-migration' ); ?>
									</div>
									<div style="font-size:20px;font-weight:700;line-height:1.3;color:#ffffff;">
										<?php echo esc_html( $heading ); ?>
									</div>
								</td>
								<td align="right" style="vertical-align:middle;">
									<span style="display:inline-block;background-color:#edfaef;color:#005c12;border:1px solid #46b450;border-radius:4px;padding:4px 10px;font-size:11px;font-weight:700;letter-spacing:0.5px;">
										<?php echo esc_html( $badge ); ?>
									</span>
								</td>
							</tr>
						</table>
					</td>
				</tr>

				<!-- Body -->
				<tr>
					<td style="padding:24px 26px;">
						<p style="margin:0 0 18px 0;font-size:14px;line-height:1.6;color:#3c434a;">
							<?php echo esc_html( $intro ); ?>
						</p>

						<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border-collapse:collapse;border:1px solid #e2e6ea;border-radius:6px;">
							<?php foreach ( $rows as $idx => $row ) : ?>
								<?php
								$bg    = ( 0 === $idx % 2 ) ? '#fafbfc' : '#ffffff';
								$label = isset( $row['label'] ) ? (string) $row['label'] : '';
								$val   = isset( $row['value'] ) ? (string) $row['value'] : '';
								$url   = isset( $row['url'] ) ? (string) $row['url'] : '';
								?>
								<tr>
									<td style="width:36%;padding:10px 12px;border-bottom:1px solid #e2e6ea;background-color:<?php echo esc_attr( $bg ); ?>;font-size:13px;font-weight:600;color:#2c3338;vertical-align:top;">
										<?php echo esc_html( $label ); ?>
									</td>
									<td style="width:64%;padding:10px 12px;border-bottom:1px solid #e2e6ea;background-color:<?php echo esc_attr( $bg ); ?>;font-size:13px;color:#1d2327;word-break:break-word;vertical-align:top;">
										<?php if ( '' !== $url ) : ?>
											<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer" style="color:#135e96;text-decoration:underline;"><?php echo esc_html( $val ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $val ); ?>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</table>

						<?php if ( ! empty( $cta_buttons ) ) : ?>
							<div style="margin:22px 0 6px 0;">
								<?php foreach ( $cta_buttons as $btn ) : ?>
									<?php
									$btn_bg     = ! empty( $btn['primary'] ) ? '#135e96' : '#f6f7f7';
									$btn_color  = ! empty( $btn['primary'] ) ? '#ffffff' : '#135e96';
									$btn_border = '#135e96';
									?>
									<a href="<?php echo esc_url( $btn['url'] ); ?>" target="_blank" rel="noopener noreferrer" style="display:inline-block;margin:0 8px 8px 0;padding:10px 16px;background-color:<?php echo esc_attr( $btn_bg ); ?>;color:<?php echo esc_attr( $btn_color ); ?>;border:1px solid <?php echo esc_attr( $btn_border ); ?>;border-radius:4px;font-size:13px;font-weight:600;text-decoration:none;">
										<?php echo esc_html( $btn['label'] ); ?>
									</a>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>

						<?php if ( '' !== $extra_note ) : ?>
							<p style="margin:14px 0 0 0;padding:10px 12px;background-color:#f0f6fc;border-left:3px solid #2271b1;font-size:12px;line-height:1.5;color:#2c3338;">
								<?php echo esc_html( $extra_note ); ?>
							</p>
						<?php endif; ?>
					</td>
				</tr>

				<!-- Vidyasagar Academy Footer -->
				<tr>
					<td style="background-color:#f6f7f7;border-top:1px solid #dcdcde;padding:18px 26px;">
						<p style="margin:0 0 4px 0;font-size:13px;font-weight:700;color:#1d2327;">
							<?php echo esc_html__( 'Vidyasagar Academy — VSA WP Migration', 'vsa-wp-migration' ); ?>
							<span style="font-weight:400;color:#646970;">(v<?php echo esc_html( VSA_WPM_VERSION ); ?>)</span>
						</p>
						<p style="margin:0 0 6px 0;font-size:12px;line-height:1.5;color:#50575e;">
							<?php echo esc_html__( 'Free, universal single-file (.vsabackup) WordPress backup & migration plugin developed by Prof. Dattaraj S. Vidyasagar & Prof. Yash Vidyasagar for Vidyasagar Academy.', 'vsa-wp-migration' ); ?>
						</p>
						<p style="margin:0;font-size:12px;line-height:1.5;color:#50575e;">
							<a href="https://vsa.edu.in/" target="_blank" rel="noopener noreferrer" style="color:#135e96;text-decoration:none;"><?php echo esc_html__( 'Website: vsa.edu.in', 'vsa-wp-migration' ); ?></a>
							&nbsp;&middot;&nbsp;
							<a href="mailto:softinquiry@vsa.edu.in" style="color:#135e96;text-decoration:none;">softinquiry@vsa.edu.in</a>
							&nbsp;&middot;&nbsp;
							<a href="https://github.com/dsvakola/VSA-WP-Migration-Plugin" target="_blank" rel="noopener noreferrer" style="color:#135e96;text-decoration:none;"><?php echo esc_html__( 'GitHub Docs', 'vsa-wp-migration' ); ?></a>
						</p>
					</td>
				</tr>
			</table>
		</td>
	</tr>
</table>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}
}
