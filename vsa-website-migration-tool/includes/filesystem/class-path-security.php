<?php
/**
 * Filesystem Path Validation & Backup Directory Security.
 *
 * Manages default and user-selected custom server storage directories,
 * prevents path traversal, blocks unsafe system locations, and automatically
 * writes Apache (.htaccess), IIS (web.config), and index.php protections.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Filesystem;

use VSA\WPM\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Path_Security {

	/**
	 * Default folder name inside wp-content/uploads.
	 */
	const DEFAULT_DIR_NAME = 'vsa-website-migration-tool-backups';

	/**
	 * Return the default protected backup directory path.
	 *
	 * @return string Normalized absolute path without trailing slash.
	 */
	public function get_default_backup_dir() {
		$upload_dir = wp_upload_dir( null, false );
		$base       = ! empty( $upload_dir['basedir'] ) ? $upload_dir['basedir'] : WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'uploads';
		return untrailingslashit( Compat::normalize_path( $base ) ) . '/' . self::DEFAULT_DIR_NAME;
	}

	/**
	 * Return the active backup storage directory (custom path if valid, else default).
	 *
	 * @return string Normalized absolute path without trailing slash.
	 */
	public function get_active_backup_dir() {
		$settings = get_option( 'vsa_wpm_settings', array() );
		$custom   = isset( $settings['storage_path'] ) ? trim( (string) $settings['storage_path'] ) : '';

		if ( '' !== $custom ) {
			$validation = $this->validate_custom_path( $custom, false );
			if ( ! is_wp_error( $validation ) ) {
				return $validation['path'];
			}
		}

		$default = $this->get_default_backup_dir();
		$this->ensure_directory_protected( $default );
		return $default;
	}

	/**
	 * Return the internal working directory for jobs, uploaded chunks, and staging.
	 *
	 * Always lives inside the default protected uploads directory so it stays
	 * predictable and isolated from custom user export directories.
	 *
	 * @return string
	 */
	public function get_work_dir() {
		$work_dir = $this->get_default_backup_dir() . '/.vsa-work';
		$this->ensure_directory_protected( $work_dir );
		return $work_dir;
	}

	/**
	 * Ensure default backup and work directories exist and are protected.
	 *
	 * @return void
	 */
	public function ensure_default_directories() {
		$this->ensure_directory_protected( $this->get_default_backup_dir() );
		$this->ensure_directory_protected( $this->get_work_dir() );
		$this->ensure_directory_protected( $this->get_work_dir() . '/jobs' );
		$this->ensure_directory_protected( $this->get_work_dir() . '/uploads' );
		$this->ensure_directory_protected( $this->get_work_dir() . '/staging' );
	}

	/**
	 * Validate and optionally create/protect a user-supplied custom server directory.
	 *
	 * @param string $raw_path User-entered directory path.
	 * @param bool   $create   Whether to attempt creating and testing writability.
	 * @return array{path:string,is_web_accessible:bool,free_bytes:float|null}|\WP_Error
	 */
	public function validate_custom_path( $raw_path, $create = true ) {
		$raw_path = trim( (string) $raw_path );
		if ( '' === $raw_path ) {
			return array(
				'path'              => $this->get_default_backup_dir(),
				'is_web_accessible' => true,
				'free_bytes'        => null,
			);
		}

		if ( strpos( $raw_path, "\0" ) !== false || strpos( $raw_path, '..' ) !== false ) {
			return new \WP_Error( 'invalid_path', __( 'Path contains invalid traversal characters.', 'vsa-website-migration-tool' ) );
		}

		$normalized = untrailingslashit( Compat::normalize_path( $raw_path ) );

		// Require an absolute path (Unix /... or Windows C:/...).
		$is_absolute = ( strpos( $normalized, '/' ) === 0 ) || ( preg_match( '/^[A-Za-z]:\//', $normalized ) === 1 );
		if ( ! $is_absolute ) {
			return new \WP_Error( 'relative_path', __( 'Please provide an absolute server directory path.', 'vsa-website-migration-tool' ) );
		}

		if ( $this->is_forbidden_system_path( $normalized ) ) {
			return new \WP_Error( 'forbidden_path', __( 'This system or WordPress core directory cannot be used for backup storage.', 'vsa-website-migration-tool' ) );
		}

		if ( $create && ! is_dir( $normalized ) ) {
			if ( ! wp_mkdir_p( $normalized ) ) {
				return new \WP_Error( 'mkdir_failed', __( 'Could not create the specified directory. Check parent folder permissions.', 'vsa-website-migration-tool' ) );
			}
		}

		if ( ! is_dir( $normalized ) ) {
			return new \WP_Error( 'not_a_dir', __( 'The specified directory does not exist.', 'vsa-website-migration-tool' ) );
		}

		$real = realpath( $normalized );
		if ( false !== $real ) {
			$normalized = untrailingslashit( Compat::normalize_path( $real ) );
			if ( $this->is_forbidden_system_path( $normalized ) ) {
				return new \WP_Error( 'forbidden_path', __( 'Resolved directory points to a protected system or WordPress core folder.', 'vsa-website-migration-tool' ) );
			}
		}

		if ( $create ) {
			if ( ! wp_is_writable( $normalized ) || ! $this->probe_write( $normalized ) ) {
				return new \WP_Error( 'not_writable', __( 'The specified directory is not writable by PHP.', 'vsa-website-migration-tool' ) );
			}
			$this->ensure_directory_protected( $normalized );
		}

		$abspath_norm    = untrailingslashit( Compat::normalize_path( ABSPATH ) );
		$is_web_exposed  = ( stripos( $normalized . '/', $abspath_norm . '/' ) === 0 );
		$free_bytes      = null;

		if ( function_exists( 'disk_free_space' ) && ! Compat::is_function_disabled( 'disk_free_space' ) ) {
			$free = @disk_free_space( $normalized ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $free ) {
				$free_bytes = (float) $free;
			}
		}

		return array(
			'path'              => $normalized,
			'is_web_accessible' => $is_web_exposed,
			'free_bytes'        => $free_bytes,
		);
	}

	/**
	 * Block dangerous OS root, system, or WordPress core/plugin directories.
	 *
	 * @param string $path Normalized path without trailing slash.
	 * @return bool
	 */
	private function is_forbidden_system_path( $path ) {
		$lower = strtolower( $path );

		// Root paths like "/" or "c:".
		if ( '' === $lower || '/' === $lower || preg_match( '/^[a-z]:$/', $lower ) ) {
			return true;
		}

		$blocked_exact = array(
			'/bin',
			'/boot',
			'/dev',
			'/etc',
			'/lib',
			'/lib64',
			'/proc',
			'/root',
			'/sbin',
			'/sys',
			'/usr',
			'/var/log',
			'c:/windows',
			'c:/program files',
			'c:/program files (x86)',
		);

		foreach ( $blocked_exact as $sys ) {
			if ( $lower === $sys || strpos( $lower, $sys . '/' ) === 0 ) {
				return true;
			}
		}

		$abspath_norm  = untrailingslashit( strtolower( Compat::normalize_path( ABSPATH ) ) );
		$plugin_norm   = untrailingslashit( strtolower( Compat::normalize_path( VSA_WPM_PATH ) ) );
		$wp_admin_norm = $abspath_norm . '/wp-admin';
		$wp_inc_norm   = $abspath_norm . '/wp-includes';

		if (
			$lower === $abspath_norm ||
			$lower === $wp_admin_norm || strpos( $lower, $wp_admin_norm . '/' ) === 0 ||
			$lower === $wp_inc_norm || strpos( $lower, $wp_inc_norm . '/' ) === 0 ||
			$lower === $plugin_norm || strpos( $lower, $plugin_norm . '/' ) === 0
		) {
			return true;
		}

		return false;
	}

	/**
	 * Test actual file creation and deletion inside a directory.
	 *
	 * @param string $dir Directory path.
	 * @return bool
	 */
	private function probe_write( $dir ) {
		$probe = $dir . '/.vsa-write-test-' . wp_generate_password( 6, false, false );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$ok = @file_put_contents( $probe, 'ok' );
		if ( false === $ok ) {
			return false;
		}
		wp_delete_file( $probe );
		return true;
	}

	/**
	 * Create directory if missing and write .htaccess, web.config, and index.php guards.
	 *
	 * @param string $dir Directory path.
	 * @return bool
	 */
	public function ensure_directory_protected( $dir ) {
		$dir = untrailingslashit( Compat::normalize_path( $dir ) );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "# VSA Website Migration Tool - Block direct public access to backups\n"
				. "<IfModule mod_authz_core.c>\n"
				. "    Require all denied\n"
				. "</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n"
				. "    Order deny,allow\n"
				. "    Deny from all\n"
				. "</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $htaccess, $rules );
		}

		$web_config = $dir . '/web.config';
		if ( ! file_exists( $web_config ) ) {
			$iis_rules = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
				. "<configuration>\n"
				. "    <system.webServer>\n"
				. "        <authorization>\n"
				. "            <deny users=\"*\" />\n"
				. "        </authorization>\n"
				. "    </system.webServer>\n"
				. "</configuration>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $web_config, $iis_rules );
		}

		$index_php = $dir . '/index.php';
		if ( ! file_exists( $index_php ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $index_php, "<?php\n// Silence is golden.\n" );
		}

		return true;
	}

	/**
	 * Safely join a base directory and a relative filename/path without traversal.
	 *
	 * @param string $base     Base directory.
	 * @param string $relative Relative path or filename.
	 * @return string|\WP_Error
	 */
	public function safe_join( $base, $relative ) {
		$relative = str_replace( "\0", '', (string) $relative );
		$relative = ltrim( Compat::normalize_path( $relative ), '/' );

		if ( '' === $relative || strpos( $relative, '..' ) !== false ) {
			return new \WP_Error( 'invalid_relative_path', __( 'Invalid file path.', 'vsa-website-migration-tool' ) );
		}

		return untrailingslashit( Compat::normalize_path( $base ) ) . '/' . $relative;
	}

	/**
	 * Sanitize a backup filename and guarantee the .vsabackup extension.
	 *
	 * @param string $filename Raw filename.
	 * @return string
	 */
	public function sanitize_backup_filename( $filename ) {
		$name = sanitize_file_name( basename( (string) $filename ) );
		if ( '' === $name ) {
			$name = 'backup-' . gmdate( 'Ymd-His' );
		}
		if ( strtolower( substr( $name, -10 ) ) !== '.vsabackup' ) {
			$name .= '.vsabackup';
		}
		return $name;
	}
}
