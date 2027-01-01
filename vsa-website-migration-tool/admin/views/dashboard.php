<?php
/**
 * Main Admin Dashboard View for VSA Website Migration Tool.
 *
 * @var string              $active_tab
 * @var array<string,mixed> $settings
 * @var string              $active_dir
 * @var string              $default_dir
 * @var string              $outside_example
 * @var string              $storage_problem
 * @var array<string,mixed> $diagnostics
 * @var array<string,mixed> $gdrive
 * @var array<int,array>    $tables
 * @var string              $cron_url
 * @var string              $email_format
 *
 * @package VSA_WPM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$gdrive_connected_notice = ! empty( $_GET['gdrive_connected'] );
// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$gdrive_error_notice = isset( $_GET['gdrive_error'] ) ? sanitize_text_field( wp_unslash( $_GET['gdrive_error'] ) ) : '';
?>
<div class="wrap vsa-wpm-wrap">
	<div class="vsa-wpm-header">
		<div class="vsa-brand-row">
			<img src="<?php echo esc_url( VSA_WPM_URL . 'admin/assets/img/plugin-icon.png' ); ?>" alt="<?php esc_attr_e( 'VSA Website Migration Tool Icon', 'vsa-website-migration-tool' ); ?>" class="vsa-brand-logo">
			<div>
				<h1><?php esc_html_e( 'VSA Website Migration Tool', 'vsa-website-migration-tool' ); ?> <span class="vsa-badge">v<?php echo esc_html( VSA_WPM_VERSION ); ?></span></h1>
				<p class="vsa-subtitle"><?php esc_html_e( 'Standalone full-site backup & migration (.vsabackup) with custom server storage and Google Drive integration.', 'vsa-website-migration-tool' ); ?></p>
				<p class="vsa-credits">
					<img src="<?php echo esc_url( VSA_WPM_URL . 'admin/assets/img/logo.png' ); ?>" alt="<?php esc_attr_e( 'Vidyasagar Academy Logo', 'vsa-website-migration-tool' ); ?>" class="vsa-academy-mini">
					<?php esc_html_e( 'Developed by Prof. Dattaraj S. Vidyasagar & Prof. Yash Vidyasagar for Vidyasagar Academy', 'vsa-website-migration-tool' ); ?>
					&bull; <a href="https://vsa.edu.in/" target="_blank" rel="noopener noreferrer">https://vsa.edu.in/</a>
					&bull; <a href="mailto:softinquiry@vsa.edu.in">softinquiry@vsa.edu.in</a>
					&bull; <a href="https://github.com/dsvakola/VSA-Website-Migration-Tool#readme" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'GitHub Docs & README', 'vsa-website-migration-tool' ); ?></a>
				</p>
			</div>
		</div>
	</div>

	<div id="vsa-top-notice" class="vsa-top-notice is-success" role="status" style="display:none;">
		<span id="vsa-top-notice-text"></span>
		<button type="button" id="vsa-top-notice-close" class="vsa-top-notice-close" aria-label="<?php esc_attr_e( 'Dismiss notice', 'vsa-website-migration-tool' ); ?>">&times;</button>
	</div>

	<?php if ( $gdrive_connected_notice ) : ?>
		<div class="vsa-top-notice is-success vsa-initial-notice" role="status">
			<span><?php esc_html_e( 'Google Drive connected successfully!', 'vsa-website-migration-tool' ); ?></span>
			<button type="button" class="vsa-top-notice-close" aria-label="<?php esc_attr_e( 'Dismiss notice', 'vsa-website-migration-tool' ); ?>">&times;</button>
		</div>
	<?php endif; ?>
	<?php if ( '' !== $gdrive_error_notice ) : ?>
		<div class="vsa-top-notice is-error vsa-initial-notice" role="alert">
			<span><?php echo esc_html( $gdrive_error_notice ); ?></span>
			<button type="button" class="vsa-top-notice-close" aria-label="<?php esc_attr_e( 'Dismiss notice', 'vsa-website-migration-tool' ); ?>">&times;</button>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $storage_problem ) : ?>
		<div class="vsa-top-notice is-error vsa-initial-notice" role="alert">
			<span><?php echo esc_html( $storage_problem ); ?></span>
			<button type="button" class="vsa-top-notice-close" aria-label="<?php esc_attr_e( 'Dismiss notice', 'vsa-website-migration-tool' ); ?>">&times;</button>
		</div>
	<?php endif; ?>

	<nav class="nav-tab-wrapper vsa-tabs" role="tablist">
		<a href="#backup" data-tab="backup" class="nav-tab <?php echo 'backup' === $active_tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Backup Website', 'vsa-website-migration-tool' ); ?></a>
		<a href="#restore" data-tab="restore" class="nav-tab <?php echo 'restore' === $active_tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Restore Website', 'vsa-website-migration-tool' ); ?></a>
		<a href="#gdrive" data-tab="gdrive" class="nav-tab <?php echo 'gdrive' === $active_tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Google Drive & Auto-Backup', 'vsa-website-migration-tool' ); ?></a>
		<a href="#settings" data-tab="settings" class="nav-tab <?php echo 'settings' === $active_tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings & Diagnostics', 'vsa-website-migration-tool' ); ?></a>
	</nav>

	<!-- Live Job Progress Panel -->
	<div id="vsa-job-panel" class="vsa-card vsa-job-panel" style="display:none;">
		<div class="vsa-job-head">
			<strong id="vsa-job-title"><?php esc_html_e( 'Running Task...', 'vsa-website-migration-tool' ); ?></strong>
			<span id="vsa-job-percent">0%</span>
		</div>
		<div class="vsa-progress-track">
			<div id="vsa-progress-bar" class="vsa-progress-bar" style="width:0%;"></div>
		</div>
		<p id="vsa-job-message" class="vsa-job-message"></p>
		<div id="vsa-job-actions" class="vsa-job-actions">
			<button type="button" id="vsa-cancel-job" class="button button-secondary"><?php esc_html_e( 'Cancel', 'vsa-website-migration-tool' ); ?></button>
			<a id="vsa-download-result" href="#" class="button button-primary" style="display:none;"><?php esc_html_e( 'Download .vsabackup File', 'vsa-website-migration-tool' ); ?></a>
		</div>
		<details class="vsa-logs-details">
			<summary><?php esc_html_e( 'Activity Log', 'vsa-website-migration-tool' ); ?></summary>
			<pre id="vsa-job-logs" class="vsa-job-logs"></pre>
		</details>
	</div>

	<!-- TAB 1: BACKUP -->
	<section id="vsa-tab-backup" class="vsa-tab-panel <?php echo 'backup' === $active_tab ? 'is-active' : ''; ?>">
		<!-- Advanced Backup Options: above both backup buttons, because they apply to both (collapsed for beginners) -->
		<details class="vsa-card vsa-advanced-card">
			<summary class="vsa-advanced-summary">
				<strong><?php esc_html_e( 'Advanced Backup Options (Optional)', 'vsa-website-migration-tool' ); ?></strong>
				<span class="description"><?php esc_html_e( 'These choices apply to both backup types below. The recommended ones are already selected.', 'vsa-website-migration-tool' ); ?></span>
			</summary>
			<div class="vsa-advanced-body">
				<div class="vsa-checkbox-grid">
					<label><input type="checkbox" id="vsa-opt-compression" <?php checked( ! empty( $settings['compression'] ) ); ?> <?php disabled( ! $diagnostics['zlib_supported'] ); ?>> <?php esc_html_e( 'Enable zlib compression (recommended)', 'vsa-website-migration-tool' ); ?></label>
					<label><input type="checkbox" id="vsa-opt-exclude-cache" checked> <?php esc_html_e( 'Exclude cache directories (recommended)', 'vsa-website-migration-tool' ); ?></label>
					<label><input type="checkbox" id="vsa-opt-exclude-themes"> <?php esc_html_e( 'Exclude inactive themes', 'vsa-website-migration-tool' ); ?></label>
					<label><input type="checkbox" id="vsa-opt-exclude-plugins"> <?php esc_html_e( 'Exclude inactive plugins', 'vsa-website-migration-tool' ); ?></label>
				</div>
				<div class="vsa-grid-2" style="margin-top:12px;">
					<div class="vsa-field">
						<label for="vsa-exclude-paths"><?php esc_html_e( 'Exclude wp-content sub-paths (one per line, e.g. uploads/temp)', 'vsa-website-migration-tool' ); ?></label>
						<textarea id="vsa-exclude-paths" rows="4" class="large-text"></textarea>
					</div>
					<div class="vsa-field">
						<label><?php esc_html_e( 'Exclude Database Tables', 'vsa-website-migration-tool' ); ?></label>
						<div class="vsa-table-checklist">
							<?php foreach ( $tables as $tbl ) : ?>
								<label><input type="checkbox" class="vsa-exclude-table" value="<?php echo esc_attr( $tbl['name'] ); ?>"> <?php echo esc_html( $tbl['name'] ); ?></label>
							<?php endforeach; ?>
						</div>
					</div>
				</div>
			</div>
		</details>

		<div class="vsa-grid-2">
			<!-- Option 1: Simple File Backup -->
			<div class="vsa-card">
				<h2><?php esc_html_e( 'Option 1: Simple File Backup (.vsabackup)', 'vsa-website-migration-tool' ); ?></h2>
				<p><?php esc_html_e( 'Packages your entire database and wp-content files into a single .vsabackup archive.', 'vsa-website-migration-tool' ); ?></p>

				<div class="vsa-field">
					<label><strong><?php esc_html_e( 'Backup Destination', 'vsa-website-migration-tool' ); ?></strong></label>
					<label class="vsa-radio">
						<input type="radio" name="vsa_file_dest" value="download" checked>
						<?php esc_html_e( 'Download .vsabackup file directly to my computer', 'vsa-website-migration-tool' ); ?>
					</label>
					<label class="vsa-radio">
						<input type="radio" name="vsa_file_dest" value="server">
						<?php esc_html_e( 'Store .vsabackup on server (default or your own folder)', 'vsa-website-migration-tool' ); ?>
					</label>
				</div>

				<div id="vsa-server-path-box" class="vsa-field" style="display:none;">
					<label for="vsa-backup-custom-path"><?php esc_html_e( 'Server Storage Directory Path', 'vsa-website-migration-tool' ); ?></label>
					<div class="vsa-inline-input">
						<input type="text" id="vsa-backup-custom-path" class="regular-text" value="<?php echo esc_attr( $active_dir ); ?>">
						<button type="button" id="vsa-validate-backup-path" class="button"><?php esc_html_e( 'Verify Path', 'vsa-website-migration-tool' ); ?></button>
					</div>
					<p class="vsa-path-status" id="vsa-path-status-msg" role="status"></p>
					<p class="description">
						<?php esc_html_e( 'Default path:', 'vsa-website-migration-tool' ); ?>
						<code id="vsa-default-path-text"><?php echo esc_html( $active_dir ); ?></code>
					</p>
					<?php $this->render_path_help( $outside_example ); ?>
				</div>

				<div class="vsa-btn-row">
					<button type="button" id="vsa-start-file-backup" class="button button-primary button-hero vsa-action-btn">
						<?php esc_html_e( 'Create File Backup (.vsabackup)', 'vsa-website-migration-tool' ); ?>
					</button>
					<button type="button" id="vsa-reset-backup-path" class="button button-hero" style="display:none;">
						<?php esc_html_e( 'Reset to Default Path', 'vsa-website-migration-tool' ); ?>
					</button>
				</div>
			</div>

			<!-- Option 2: Google Drive Backup -->
			<div class="vsa-card">
				<h2><?php esc_html_e( 'Option 2: Google Drive Backup', 'vsa-website-migration-tool' ); ?></h2>
				<p><?php esc_html_e( 'Automatically export your full website + database into a single .vsabackup file on your connected Google Drive.', 'vsa-website-migration-tool' ); ?></p>

				<?php if ( ! empty( $gdrive['connected'] ) ) : ?>
					<div class="vsa-status-pill is-ok">
						<?php
						printf(
							/* translators: %s: connected Google email */
							esc_html__( 'Connected: %s', 'vsa-website-migration-tool' ),
							esc_html( ! empty( $gdrive['account_email'] ) ? $gdrive['account_email'] : __( 'Google Account', 'vsa-website-migration-tool' ) )
						);
						?>
					</div>
					<div class="vsa-field">
						<label for="vsa-gdrive-backup-folder"><?php esc_html_e( 'Google Drive Target Folder Path', 'vsa-website-migration-tool' ); ?></label>
						<input type="text" id="vsa-gdrive-backup-folder" class="regular-text" value="<?php echo esc_attr( isset( $settings['gdrive_folder_path'] ) ? $settings['gdrive_folder_path'] : '/VSA-WP-Backups' ); ?>">
						<p class="description"><?php esc_html_e( 'If this folder (or a nested path like /VSA-WP-Backups/mysite) does not exist in your Google Drive, it will be created automatically.', 'vsa-website-migration-tool' ); ?></p>
					</div>
					<button type="button" id="vsa-start-gdrive-backup" class="button button-primary button-hero vsa-action-btn">
						<?php esc_html_e( 'Backup Now to Google Drive', 'vsa-website-migration-tool' ); ?>
					</button>
				<?php else : ?>
					<div class="vsa-status-pill is-warn"><?php esc_html_e( 'Google Drive is not connected yet.', 'vsa-website-migration-tool' ); ?></div>
					<p><?php esc_html_e( 'Connect your Google Drive credentials first to enable manual & automatic scheduled Google Drive backups.', 'vsa-website-migration-tool' ); ?></p>
					<button type="button" class="button button-secondary vsa-goto-tab" data-tab="gdrive">
						<?php esc_html_e( 'Configure Google Drive', 'vsa-website-migration-tool' ); ?>
					</button>
				<?php endif; ?>
			</div>
		</div>
	</section>

	<!-- TAB 2: RESTORE -->
	<section id="vsa-tab-restore" class="vsa-tab-panel <?php echo 'restore' === $active_tab ? 'is-active' : ''; ?>">
		<div class="vsa-grid-2">
			<!-- Restore Option A: Upload .vsabackup -->
			<div class="vsa-card">
				<h2><?php esc_html_e( 'Restore by Uploading .vsabackup File', 'vsa-website-migration-tool' ); ?></h2>
				<p><?php esc_html_e( 'Uploads in small adaptive chunks so large backups restore cleanly on any server upload limit.', 'vsa-website-migration-tool' ); ?></p>
				<div id="vsa-dropzone" class="vsa-dropzone">
					<input type="file" id="vsa-restore-file-input" accept=".vsabackup">
					<p id="vsa-selected-file-label"><?php esc_html_e( 'Drop a .vsabackup file here or click to browse', 'vsa-website-migration-tool' ); ?></p>
				</div>
				<button type="button" id="vsa-start-upload-restore" class="button button-primary button-hero vsa-action-btn" style="margin-top:12px;" disabled>
					<?php esc_html_e( 'Upload & Restore Backup', 'vsa-website-migration-tool' ); ?>
				</button>
			</div>

			<!-- Restore Option B: Google Drive Path -->
			<div class="vsa-card">
				<h2><?php esc_html_e( 'Restore from Google Drive', 'vsa-website-migration-tool' ); ?></h2>
				<?php if ( ! empty( $gdrive['connected'] ) ) : ?>
					<p><?php esc_html_e( 'Enter the Google Drive file path (or browse below) to download and restore a .vsabackup file.', 'vsa-website-migration-tool' ); ?></p>
					<div class="vsa-field">
						<label for="vsa-gdrive-restore-path"><?php esc_html_e( 'Google Drive Backup File Path', 'vsa-website-migration-tool' ); ?></label>
						<div class="vsa-inline-input">
							<input type="text" id="vsa-gdrive-restore-path" class="regular-text" placeholder="/VSA-WP-Backups/mysite-20261217.vsabackup">
							<button type="button" id="vsa-start-gdrive-path-restore" class="button button-primary vsa-action-btn" disabled><?php esc_html_e( 'Restore Path', 'vsa-website-migration-tool' ); ?></button>
						</div>
					</div>
					<div class="vsa-field">
						<div class="vsa-inline-input">
							<input type="text" id="vsa-gdrive-browse-folder" class="regular-text" value="<?php echo esc_attr( isset( $settings['gdrive_folder_path'] ) ? $settings['gdrive_folder_path'] : '/VSA-WP-Backups' ); ?>">
							<button type="button" id="vsa-gdrive-browse-btn" class="button"><?php esc_html_e( 'Browse Drive Folder', 'vsa-website-migration-tool' ); ?></button>
						</div>
					</div>
					<div id="vsa-gdrive-file-list" class="vsa-list-box"></div>
				<?php else : ?>
					<div class="vsa-status-pill is-warn"><?php esc_html_e( 'Authenticate Google Drive first to restore from Drive.', 'vsa-website-migration-tool' ); ?></div>
					<button type="button" class="button button-secondary vsa-goto-tab" data-tab="gdrive">
						<?php esc_html_e( 'Connect Google Drive', 'vsa-website-migration-tool' ); ?>
					</button>
				<?php endif; ?>
			</div>
		</div>

		<!-- Local Server Backups List -->
		<div class="vsa-card">
			<div class="vsa-card-header-row">
				<h3><?php esc_html_e( 'Backups Stored on Server', 'vsa-website-migration-tool' ); ?> (<code id="vsa-local-backups-dir"><?php echo esc_html( $active_dir ); ?></code>)</h3>
				<div class="vsa-refresh-box">
					<span id="vsa-refresh-msg" class="vsa-path-status is-ok" role="status"></span>
					<button type="button" id="vsa-refresh-local-backups" class="button"><?php esc_html_e( 'Refresh List', 'vsa-website-migration-tool' ); ?></button>
				</div>
			</div>
			<div id="vsa-local-backups-container"></div>
		</div>
	</section>

	<!-- TAB 3: GOOGLE DRIVE & AUTO-BACKUP -->
	<section id="vsa-tab-gdrive" class="vsa-tab-panel <?php echo 'gdrive' === $active_tab ? 'is-active' : ''; ?>">
		<div class="vsa-grid-2">
			<div class="vsa-card">
				<h2><?php esc_html_e( 'Google Drive OAuth Setup (Beginner Step-by-Step Guide)', 'vsa-website-migration-tool' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Follow these 4 simple steps once to connect your own free Google Cloud app (takes ~3 minutes, no monthly fees).', 'vsa-website-migration-tool' ); ?></p>

				<div class="vsa-wizard-step">
					<h4><?php esc_html_e( 'Step 1: Create a Google Cloud Project & Enable Drive API', 'vsa-website-migration-tool' ); ?></h4>
					<p><?php esc_html_e( 'Create a new project (e.g., "WP Backups"), then open the Drive API page and click the blue "Enable" button.', 'vsa-website-migration-tool' ); ?></p>
					<div class="vsa-btn-row">
						<a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener noreferrer" class="button button-secondary">
							<?php esc_html_e( '1A. Create Google Project ↗', 'vsa-website-migration-tool' ); ?>
						</a>
						<a href="https://console.cloud.google.com/apis/library/drive.googleapis.com" target="_blank" rel="noopener noreferrer" class="button button-secondary">
							<?php esc_html_e( '1B. Enable Google Drive API ↗', 'vsa-website-migration-tool' ); ?>
						</a>
					</div>
				</div>

				<div class="vsa-wizard-step">
					<h4><?php esc_html_e( 'Step 2: Configure Consent Screen & Add Your Gmail as Test User', 'vsa-website-migration-tool' ); ?></h4>
					<ol class="vsa-setup-steps">
						<li><?php esc_html_e( 'Click the button below, then click "Get Started" (or "Configure Consent Screen").', 'vsa-website-migration-tool' ); ?></li>
						<li><?php esc_html_e( 'App Name: enter "VSA Website Migration Tool", User Support Email: pick your Gmail, Audience: select "External", Contact Email: your Gmail → Create.', 'vsa-website-migration-tool' ); ?></li>
						<li><strong><?php esc_html_e( 'Important:', 'vsa-website-migration-tool' ); ?></strong> <?php esc_html_e( 'In Google left menu click "Audience" → under "Test users" click "+ Add users" → enter your own Gmail address and Save. (Skipping this causes "Access blocked".)', 'vsa-website-migration-tool' ); ?></li>
					</ol>
					<div class="vsa-btn-row">
						<a href="https://console.cloud.google.com/auth/overview" target="_blank" rel="noopener noreferrer" class="button button-secondary">
							<?php esc_html_e( '2A. Open OAuth Consent Screen ↗', 'vsa-website-migration-tool' ); ?>
						</a>
						<a href="https://console.cloud.google.com/auth/audience" target="_blank" rel="noopener noreferrer" class="button button-secondary">
							<?php esc_html_e( '2B. Add Gmail to Test Users (Audience) ↗', 'vsa-website-migration-tool' ); ?>
						</a>
					</div>
				</div>

				<div class="vsa-wizard-step">
					<h4><?php esc_html_e( 'Step 3: Create OAuth Client ID & Copy Redirect URI', 'vsa-website-migration-tool' ); ?></h4>
					<ol class="vsa-setup-steps">
						<li><?php esc_html_e( 'Open Credentials below → click "+ Create Credentials" → "OAuth client ID" (or "Clients" → "+ Create client").', 'vsa-website-migration-tool' ); ?></li>
						<li><?php esc_html_e( 'Application type: choose "Web application". Name: "WordPress Backup".', 'vsa-website-migration-tool' ); ?></li>
						<li>
							<?php esc_html_e( 'Under "Authorized redirect URIs", click "+ Add URI" and paste this exact URL:', 'vsa-website-migration-tool' ); ?>
							<div class="vsa-inline-input" style="margin-top:6px;">
								<code id="vsa-redirect-uri-code" class="vsa-code-block" style="flex:1;"><?php echo esc_html( $gdrive['redirect_uri'] ); ?></code>
								<button type="button" id="vsa-copy-redirect-uri" class="button button-secondary"><?php esc_html_e( 'Copy Redirect URI', 'vsa-website-migration-tool' ); ?></button>
							</div>
						</li>
						<li><?php esc_html_e( 'Click "Create" — a popup will display your Client ID and Client Secret.', 'vsa-website-migration-tool' ); ?></li>
					</ol>
					<div class="vsa-btn-row">
						<a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener noreferrer" class="button button-secondary">
							<?php esc_html_e( '3. Open Credentials (Get Client ID & Secret) ↗', 'vsa-website-migration-tool' ); ?>
						</a>
					</div>
				</div>

				<div class="vsa-wizard-step">
					<h4><?php esc_html_e( 'Step 4: Import OAuth JSON (or Paste Credentials) & Connect', 'vsa-website-migration-tool' ); ?></h4>
					<div class="vsa-field">
						<label for="vsa-gd-json-file"><?php esc_html_e( 'Quick Option: Import Google Cloud "Download JSON" File', 'vsa-website-migration-tool' ); ?></label>
						<div class="vsa-inline-input">
							<input type="file" id="vsa-gd-json-file" accept=".json,application/json">
						</div>
						<p class="description"><?php esc_html_e( 'Select the client_secret_*.json file downloaded from Google Cloud to auto-fill Client ID and Client Secret below.', 'vsa-website-migration-tool' ); ?></p>
					</div>
					<div class="vsa-field">
						<label for="vsa-gd-client-id"><?php esc_html_e( 'Google Client ID', 'vsa-website-migration-tool' ); ?></label>
						<input type="text" id="vsa-gd-client-id" class="large-text" autocomplete="off" placeholder="<?php esc_attr_e( 'Paste your Google Cloud OAuth Client ID', 'vsa-website-migration-tool' ); ?>" value="<?php echo esc_attr( $gdrive['client_id'] ); ?>">
					</div>
					<div class="vsa-field">
						<label for="vsa-gd-client-secret"><?php esc_html_e( 'Google Client Secret', 'vsa-website-migration-tool' ); ?></label>
						<input type="password" id="vsa-gd-client-secret" class="large-text" autocomplete="new-password" placeholder="<?php echo ! empty( $gdrive['has_secret'] ) ? esc_attr__( 'Saved (leave blank to keep existing)', 'vsa-website-migration-tool' ) : 'GOCSPX-xxxxxxxxxxxxxxxxxxxx'; ?>">
					</div>
					<div class="vsa-field">
						<label for="vsa-gd-scope"><?php esc_html_e( 'OAuth Scope', 'vsa-website-migration-tool' ); ?></label>
						<select id="vsa-gd-scope">
							<option value="drive.file" <?php selected( $gdrive['scope_mode'], 'drive.file' ); ?>><?php esc_html_e( 'drive.file — App-created files & folders (Recommended)', 'vsa-website-migration-tool' ); ?></option>
							<option value="drive" <?php selected( $gdrive['scope_mode'], 'drive' ); ?>><?php esc_html_e( 'drive — Full Google Drive access (needed if files are moved manually)', 'vsa-website-migration-tool' ); ?></option>
						</select>
					</div>

					<div class="vsa-btn-row">
						<button type="button" id="vsa-gd-save-creds" class="button button-primary"><?php esc_html_e( 'Save Credentials', 'vsa-website-migration-tool' ); ?></button>
						<button type="button" id="vsa-gd-connect" class="button button-secondary" <?php disabled( empty( $gdrive['has_credentials'] ) ); ?>>
							<?php echo ! empty( $gdrive['connected'] ) ? esc_html__( 'Re-authorize Google Drive', 'vsa-website-migration-tool' ) : esc_html__( 'Connect with Google', 'vsa-website-migration-tool' ); ?>
						</button>
						<?php if ( ! empty( $gdrive['connected'] ) ) : ?>
							<button type="button" id="vsa-gd-test" class="button"><?php esc_html_e( 'Test Connection', 'vsa-website-migration-tool' ); ?></button>
							<button type="button" id="vsa-gd-disconnect" class="button button-link-delete"><?php esc_html_e( 'Disconnect', 'vsa-website-migration-tool' ); ?></button>
						<?php endif; ?>
					</div>
					<p id="vsa-gd-msg" class="description"></p>
				</div>
			</div>

			<div class="vsa-card" data-gdrive-connected="<?php echo ! empty( $gdrive['connected'] ) ? '1' : '0'; ?>" id="vsa-schedule-card">
				<h2><?php esc_html_e( 'Automatic Google Drive Backup Schedule', 'vsa-website-migration-tool' ); ?></h2>
				<?php if ( empty( $gdrive['connected'] ) ) : ?>
					<p class="description" style="margin-bottom:10px;"><?php esc_html_e( 'Connect Google Drive on the left first to enable automatic scheduled backups.', 'vsa-website-migration-tool' ); ?></p>
				<?php endif; ?>
				<div class="vsa-field">
					<label>
						<input type="checkbox" id="vsa-sched-enabled" <?php checked( ! empty( $settings['schedule_enabled'] ) ); ?> <?php disabled( empty( $gdrive['connected'] ) ); ?>>
						<?php esc_html_e( 'Enable automatic scheduled backups to Google Drive', 'vsa-website-migration-tool' ); ?>
					</label>
				</div>
				<div class="vsa-field">
					<label for="vsa-sched-freq"><?php esc_html_e( 'Backup Frequency', 'vsa-website-migration-tool' ); ?></label>
					<select id="vsa-sched-freq">
						<?php
						$freq_val = isset( $settings['schedule_frequency'] ) ? $settings['schedule_frequency'] : 'daily';
						$freqs    = array(
							'hourly'     => __( 'Hourly', 'vsa-website-migration-tool' ),
							'twicedaily' => __( 'Twice Daily', 'vsa-website-migration-tool' ),
							'daily'      => __( 'Daily', 'vsa-website-migration-tool' ),
							'weekly'     => __( 'Weekly', 'vsa-website-migration-tool' ),
						);
						foreach ( $freqs as $k => $label ) :
							?>
							<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $freq_val, $k ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="vsa-field">
					<label for="vsa-sched-folder"><?php esc_html_e( 'Google Drive Backup Folder', 'vsa-website-migration-tool' ); ?></label>
					<input type="text" id="vsa-sched-folder" class="regular-text" value="<?php echo esc_attr( isset( $settings['gdrive_folder_path'] ) ? $settings['gdrive_folder_path'] : '/VSA-WP-Backups' ); ?>">
					<p class="description"><?php esc_html_e( 'If this folder (or a nested path like /VSA-WP-Backups/mysite) does not exist in your Google Drive, it will be created automatically.', 'vsa-website-migration-tool' ); ?></p>
				</div>
				<div class="vsa-field">
					<label for="vsa-sched-retention"><?php esc_html_e( 'Keep Latest N Backups in Google Drive (0 = unlimited)', 'vsa-website-migration-tool' ); ?></label>
					<input type="number" id="vsa-sched-retention" min="0" max="100" value="<?php echo esc_attr( isset( $settings['gdrive_retention'] ) ? (int) $settings['gdrive_retention'] : 5 ); ?>">
				</div>
				<button type="button" id="vsa-save-schedule-btn" class="button button-primary" <?php disabled( empty( $gdrive['connected'] ) ); ?>><?php esc_html_e( 'Save Schedule Settings', 'vsa-website-migration-tool' ); ?></button>
				<p class="description" style="margin-top:8px;"><?php esc_html_e( 'A detailed completion email with YYYY-MM-DD date, time, and Google Drive links is sent automatically after every scheduled backup.', 'vsa-website-migration-tool' ); ?></p>

				<hr>
				<h4><?php esc_html_e( 'cPanel / External Cron URL (Recommended for Shared Hosting)', 'vsa-website-migration-tool' ); ?></h4>
				<p class="description"><?php esc_html_e( 'If your site has low visitor traffic, add a cPanel cron job hitting this URL every 5–15 minutes to guarantee reliable background slices:', 'vsa-website-migration-tool' ); ?></p>
				<code class="vsa-code-block"><?php echo esc_html( $cron_url ); ?></code>
			</div>
		</div>
	</section>

	<!-- TAB 4: SETTINGS & DIAGNOSTICS -->
	<section id="vsa-tab-settings" class="vsa-tab-panel <?php echo 'settings' === $active_tab ? 'is-active' : ''; ?>">
		<div class="vsa-grid-2">
			<div class="vsa-card">
				<h2><?php esc_html_e( 'Storage & General Settings', 'vsa-website-migration-tool' ); ?></h2>
				<div class="vsa-field">
					<label for="vsa-set-storage-path"><?php esc_html_e( 'Default Server Backup Storage Path (blank = default protected folder)', 'vsa-website-migration-tool' ); ?></label>
					<div class="vsa-inline-input">
						<input type="text" id="vsa-set-storage-path" class="large-text" value="<?php echo esc_attr( isset( $settings['storage_path'] ) ? $settings['storage_path'] : '' ); ?>" placeholder="<?php echo esc_attr( $default_dir ); ?>">
						<button type="button" id="vsa-set-validate-path" class="button"><?php esc_html_e( 'Verify', 'vsa-website-migration-tool' ); ?></button>
						<button type="button" id="vsa-set-reset-path" class="button"><?php esc_html_e( 'Reset to Default Path', 'vsa-website-migration-tool' ); ?></button>
					</div>
					<p class="vsa-path-status" id="vsa-set-path-msg" role="status"></p>
					<?php $this->render_path_help( $outside_example ); ?>
				</div>
				<div class="vsa-field">
					<label for="vsa-set-local-retention"><?php esc_html_e( 'Keep Latest N Local Server Backups (0 = unlimited)', 'vsa-website-migration-tool' ); ?></label>
					<input type="number" id="vsa-set-local-retention" min="0" max="100" value="<?php echo esc_attr( isset( $settings['local_retention'] ) ? (int) $settings['local_retention'] : 5 ); ?>">
				</div>
				<hr>
				<h3><?php esc_html_e( 'Completion Email Notifications', 'vsa-website-migration-tool' ); ?></h3>
				<div class="vsa-field">
					<label>
						<input type="checkbox" id="vsa-set-email-notify" <?php checked( ! isset( $settings['email_notifications'] ) || ! empty( $settings['email_notifications'] ) ); ?>>
						<?php esc_html_e( 'Send a summary email after Google Drive backups, simple file backups, and website restorations', 'vsa-website-migration-tool' ); ?>
					</label>
				</div>
				<fieldset class="vsa-field" id="vsa-email-format-box">
					<legend><?php esc_html_e( 'Email Type', 'vsa-website-migration-tool' ); ?></legend>
					<label class="vsa-radio">
						<input type="radio" name="vsa_email_format" value="html" <?php checked( 'html', $email_format ); ?>>
						<?php esc_html_e( 'Professional email (formatted HTML with colours, table and buttons)', 'vsa-website-migration-tool' ); ?>
					</label>
					<label class="vsa-radio">
						<input type="radio" name="vsa_email_format" value="text" <?php checked( 'text', $email_format ); ?>>
						<?php esc_html_e( 'Plain text email (simple text, readable in every mail program)', 'vsa-website-migration-tool' ); ?>
					</label>
				</fieldset>
				<div class="vsa-field">
					<label for="vsa-set-notify-email"><?php esc_html_e( 'Notification Recipient Email (blank = WordPress Site Admin Email)', 'vsa-website-migration-tool' ); ?></label>
					<input type="email" id="vsa-set-notify-email" class="regular-text" value="<?php echo esc_attr( isset( $settings['notification_email'] ) ? $settings['notification_email'] : '' ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email', '' ) ); ?>">
				</div>
				<div class="vsa-btn-row">
					<button type="button" id="vsa-save-general-settings" class="button button-primary"><?php esc_html_e( 'Save Settings', 'vsa-website-migration-tool' ); ?></button>
					<button type="button" id="vsa-send-test-email" class="button"><?php esc_html_e( 'Send Test Email', 'vsa-website-migration-tool' ); ?></button>
				</div>
				<p id="vsa-settings-msg" class="description"></p>
			</div>

			<div class="vsa-card">
				<h2><?php esc_html_e( 'Universal Server Diagnostics', 'vsa-website-migration-tool' ); ?></h2>
				<table class="widefat striped">
					<tbody>
						<tr><th><?php esc_html_e( 'WordPress / PHP', 'vsa-website-migration-tool' ); ?></th><td><?php echo esc_html( $diagnostics['wp_version'] . ' / PHP ' . $diagnostics['php_version'] . ' (' . $diagnostics['os'] . ')' ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Web Server', 'vsa-website-migration-tool' ); ?></th><td><?php echo esc_html( $diagnostics['server_software'] ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Database Engine', 'vsa-website-migration-tool' ); ?></th><td><?php echo esc_html( $diagnostics['db_engine'] . ' ' . $diagnostics['db_version'] . ' (prefix: ' . $diagnostics['table_prefix'] . ')' ); ?></td></tr>
						<tr><th><?php esc_html_e( 'PHP Limits', 'vsa-website-migration-tool' ); ?></th><td><?php echo esc_html( 'Memory: ' . $diagnostics['memory_limit'] . ' | Max Exec: ' . $diagnostics['max_execution_time'] . 's | Upload: ' . $diagnostics['upload_max'] ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Adaptive Engine Slice', 'vsa-website-migration-tool' ); ?></th><td><?php echo esc_html( $diagnostics['time_budget_sec'] . 's/step | Upload chunk: ' . size_format( $diagnostics['chunk_size_bytes'] ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Compression (zlib) / OpenSSL', 'vsa-website-migration-tool' ); ?></th><td><?php echo esc_html( ( $diagnostics['zlib_supported'] ? 'Yes' : 'Fallback raw' ) . ' / ' . ( $diagnostics['openssl_supported'] ? 'AES-256-CBC' : 'Fallback' ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Free Disk Space', 'vsa-website-migration-tool' ); ?></th><td><?php echo null !== $diagnostics['disk_free_bytes'] ? esc_html( size_format( $diagnostics['disk_free_bytes'] ) ) : esc_html__( 'Unavailable on host', 'vsa-website-migration-tool' ); ?></td></tr>
					</tbody>
				</table>
			</div>
		</div>
	</section>
</div>
