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
	 * Plugin-slug folder name inside the uploads directory.
	 */
	const BASE_DIR_NAME = 'vsa-website-migration-tool';

	/**
	 * Legacy (pre-1.0.9) predictable folder name inside the uploads directory.
	 */
	const LEGACY_DIR_NAME = 'vsa-website-migration-tool-backups';

	/**
	 * Option that stores the secret, unguessable folder key.
	 */
	const DIR_KEY_OPTION = 'vsa_wpm_dir_key';

	/**
	 * Return the plugin's base storage folder (uploads/<plugin-slug>).
	 *
	 * @return string Normalized absolute path without trailing slash.
	 */
	public function get_base_dir() {
		return Compat::get_uploads_dir() . '/' . self::BASE_DIR_NAME;
	}

	/**
	 * Return the secret key used to build unguessable folder names.
	 *
	 * @return string
	 */
	private function get_dir_key() {
		$key = (string) get_option( self::DIR_KEY_OPTION, '' );
		if ( preg_match( '/^[a-z0-9]{24,}$/', $key ) ) {
			return $key;
		}

		// Reuse the folder of an earlier installation so preserved backups stay listed after a reinstall.
		$key     = '';
		$folders = glob( $this->get_base_dir() . '/*', GLOB_ONLYDIR );
		if ( is_array( $folders ) ) {
			foreach ( $folders as $folder ) {
				if ( preg_match( '/^[a-z0-9]{24,}$/', basename( $folder ) ) ) {
					$key = basename( $folder );
					break;
				}
			}
		}
		if ( '' === $key ) {
			$key = Compat::random_token( 32 );
		}
		update_option( self::DIR_KEY_OPTION, $key, false );
		return $key;
	}

	/**
	 * Return the default protected backup directory path.
	 *
	 * The final folder name contains a long random key so that archives cannot be
	 * located by guessing, even on web servers that ignore .htaccess / web.config.
	 *
	 * @return string Normalized absolute path without trailing slash.
	 */
	public function get_default_backup_dir() {
		$dir = $this->get_base_dir() . '/' . $this->get_dir_key();
		$this->maybe_migrate_legacy_dir( $dir );
		return $dir;
	}

	/**
	 * Move a pre-1.0.9 predictable backup folder to the new unguessable location.
	 *
	 * @param string $new_dir New directory path.
	 * @return void
	 */
	private function maybe_migrate_legacy_dir( $new_dir ) {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done   = true;
		$legacy = Compat::get_uploads_dir() . '/' . self::LEGACY_DIR_NAME;
		if ( ! is_dir( $legacy ) || is_link( $legacy ) ) {
			return;
		}
		$this->ensure_directory_protected( $this->get_base_dir() );
		$this->move_directory( $legacy, $new_dir );
	}

	/**
	 * Move a folder. Items that are in use stay behind and are moved on a later request.
	 *
	 * @param string $source Source folder.
	 * @param string $target Target folder; merged into when it already exists.
	 * @return void
	 */
	private function move_directory( $source, $target ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! file_exists( $target ) && @rename( $source, $target ) ) {
			return;
		}
		if ( ! wp_mkdir_p( $target ) ) {
			return;
		}
		foreach ( array_diff( (array) @scandir( $source ), array( '.', '..' ) ) as $item ) {
			$from = $source . '/' . $item;
			$to   = $target . '/' . $item;
			if ( is_dir( $from ) && ! is_link( $from ) ) {
				$this->move_directory( $from, $to );
			} elseif ( ! file_exists( $to ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				@rename( $from, $to );
			} elseif ( in_array( $item, array( 'index.php', '.htaccess', 'web.config' ), true ) ) {
				wp_delete_file( $from );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $source );
	}

	/**
	 * Point a stored path from the pre-1.0.9 backup folder to its new location.
	 *
	 * @param mixed $value Stored value (by ref); anything but a moved path is left as it is.
	 * @return void
	 */
	public function update_legacy_path( &$value ) {
		if ( ! is_string( $value ) || false === strpos( $value, self::LEGACY_DIR_NAME ) ) {
			return;
		}
		$legacy = Compat::get_uploads_dir() . '/' . self::LEGACY_DIR_NAME;
		$path   = Compat::normalize_path( $value );
		if ( $path !== $legacy && strpos( $path, $legacy . '/' ) !== 0 ) {
			return;
		}
		if ( ! file_exists( $value ) ) {
			$value = $this->get_default_backup_dir() . substr( $path, strlen( $legacy ) );
		}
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
		$this->ensure_directory_protected( $this->get_base_dir() );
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
		$this->ensure_directory_protected( $this->get_base_dir() );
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

		if ( ! $this->is_allowed_storage_path( $normalized ) ) {
			return $this->forbidden_path_error();
		}

		// Resolve the closest existing parent first so that a symlink can never lead outside the allowed area.
		$parent = $normalized;
		while ( ! file_exists( $parent ) && dirname( $parent ) !== $parent ) {
			$parent = dirname( $parent );
		}
		$real_parent = realpath( $parent );
		if ( false !== $real_parent ) {
			$resolved = untrailingslashit( Compat::normalize_path( $real_parent ) ) . substr( $normalized, strlen( $parent ) );
			if ( ! $this->is_allowed_storage_path( $resolved ) ) {
				return $this->forbidden_path_error();
			}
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
			if ( ! $this->is_allowed_storage_path( $normalized ) ) {
				return $this->forbidden_path_error();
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
	 * Error returned when a custom storage path is outside the allowed area.
	 *
	 * @return \WP_Error
	 */
	private function forbidden_path_error() {
		return new \WP_Error(
			'forbidden_path',
			sprintf(
				/* translators: 1: uploads directory path, 2: wp-content directory path */
				__( 'Backups can only be stored in a sub-folder of the uploads directory (%1$s) or of the content directory (%2$s). Plugin, theme, core and system folders are not allowed.', 'vsa-website-migration-tool' ),
				Compat::get_uploads_dir(),
				Compat::get_content_dir()
			)
		);
	}

	/**
	 * Only allow a sub-folder of uploads or wp-content, never plugin, theme, core or upgrade folders.
	 *
	 * @param string $path Normalized path without trailing slash.
	 * @return bool
	 */
	private function is_allowed_storage_path( $path ) {
		$path    = strtolower( $path );
		$roots   = array( Compat::get_uploads_dir(), Compat::get_content_dir() );
		$content = strtolower( Compat::get_content_dir() );
		$blocked = array(
			strtolower( Compat::get_plugins_dir() ),
			strtolower( Compat::get_themes_dir() ),
			strtolower( untrailingslashit( Compat::normalize_path( VSA_WPM_PATH ) ) ),
			strtolower( untrailingslashit( Compat::normalize_path( ABSPATH ) ) ) . '/wp-admin',
			strtolower( untrailingslashit( Compat::normalize_path( ABSPATH ) ) ) . '/' . strtolower( WPINC ),
		);
		foreach ( array( 'plugins', 'themes', 'mu-plugins', 'languages', 'upgrade', 'upgrade-temp-backup', 'cache' ) as $folder ) {
			$blocked[] = $content . '/' . $folder;
		}

		foreach ( $roots as $root ) {
			$real = realpath( $root );
			foreach ( array_filter( array( $root, $real ? untrailingslashit( Compat::normalize_path( $real ) ) : '' ) ) as $base ) {
				$base = strtolower( $base );
				if ( strpos( $path, $base . '/' ) === 0 ) {
					foreach ( $blocked as $bad ) {
						if ( $path === $bad || strpos( $path, $bad . '/' ) === 0 ) {
							return false;
						}
					}
					return true;
				}
			}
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! file_exists( $web_config ) || strpos( (string) @file_get_contents( $web_config ), '<deny users=' ) !== false ) {
			$iis_rules = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
				. "<configuration>\n"
				. "    <system.webServer>\n"
				. "        <security>\n"
				. "            <requestFiltering>\n"
				. "                <fileExtensions allowUnlisted=\"false\" />\n"
				. "            </requestFiltering>\n"
				. "        </security>\n"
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
