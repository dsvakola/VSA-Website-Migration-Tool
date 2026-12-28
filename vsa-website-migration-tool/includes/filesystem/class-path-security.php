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
		$uploads = wp_upload_dir( null, false );
		return Compat::normalize_path( trailingslashit( $uploads['basedir'] ) . self::BASE_DIR_NAME );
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
		if ( $this->ensure_directory_protected( $this->get_base_dir() ) ) {
			$this->move_directory( $legacy, $new_dir );
		}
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
				$this->maybe_migrate_custom_dir( $custom, $validation['path'] );
				return $validation['path'];
			}
		}

		$default = $this->get_default_backup_dir();
		$this->protect_storage_dir( $default );
		return $default;
	}

	/**
	 * Create and protect a storage folder together with the plugin's own folder that contains it.
	 *
	 * @param string $dir Storage folder (<parent>/<plugin-slug>/<random key>).
	 * @return bool True only when both folders exist and refuse direct access.
	 */
	public function protect_storage_dir( $dir ) {
		return $this->ensure_directory_protected( dirname( $dir ) ) && $this->ensure_directory_protected( $dir );
	}

	/**
	 * Move backups that version 1.0.9 stored directly in the folder chosen by the user into the plugin's own folder.
	 *
	 * @param string $chosen Saved storage path.
	 * @param string $target The plugin's own storage folder inside it.
	 * @return void
	 */
	private function maybe_migrate_custom_dir( $chosen, $target ) {
		$chosen = untrailingslashit( Compat::normalize_path( $chosen ) );
		if ( $chosen === $target || $chosen !== $this->get_storage_parent( $chosen ) || get_transient( 'vsa_wpm_active_backup_lock' ) ) {
			return;
		}
		foreach ( (array) glob( $chosen . '/*.vsabackup' ) as $file ) {
			$new_file = $target . '/' . basename( (string) $file );
			if ( $file && is_file( $file ) && ! file_exists( $new_file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				@rename( $file, $new_file );
			}
		}
		$settings                 = get_option( 'vsa_wpm_settings', array() );
		$settings['storage_path'] = $target;
		update_option( 'vsa_wpm_settings', $settings, false );
	}

	/**
	 * Remove the plugin's own folder names from the end of a storage path.
	 *
	 * @param string $path Normalized path without trailing slash.
	 * @return string Folder in which the plugin's own folder is created.
	 */
	private function get_storage_parent( $path ) {
		return (string) preg_replace( '~/' . preg_quote( self::BASE_DIR_NAME, '~' ) . '(?:/[a-z0-9]{24,})?$~', '', $path );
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
	 * @return bool True only when every directory is in place and protected.
	 */
	public function ensure_default_directories() {
		$work_dir = $this->get_work_dir();
		return $this->protect_storage_dir( $this->get_default_backup_dir() )
			&& $this->ensure_directory_protected( $work_dir )
			&& $this->ensure_directory_protected( $work_dir . '/jobs' )
			&& $this->ensure_directory_protected( $work_dir . '/uploads' )
			&& $this->ensure_directory_protected( $work_dir . '/downloads' )
			&& $this->ensure_directory_protected( $work_dir . '/staging' );
	}

	/**
	 * Validate a folder chosen by the user and prepare the plugin's own protected folder inside it.
	 *
	 * Backups are never written directly into the chosen folder, because it may hold other files or an
	 * .htaccess file of its own. They go into <chosen folder>/<plugin-slug>/<random key>, which belongs
	 * to this plugin only and always carries its deny rules.
	 *
	 * @param string $raw_path   User-entered directory path.
	 * @param bool   $test_write Whether to test writing with a temporary file.
	 * @return array{path:string}|\WP_Error
	 */
	public function validate_custom_path( $raw_path, $test_write = true ) {
		$raw_path = trim( (string) $raw_path );
		if ( '' === $raw_path ) {
			return array( 'path' => $this->get_default_backup_dir() );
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

		$parent = $this->get_storage_parent( $normalized );
		$target = $parent . '/' . self::BASE_DIR_NAME . '/' . $this->get_dir_key();

		// Check the path as written and also where it really leads, so that a symlink can never lead outside the allowed area.
		if ( ! $this->is_allowed_storage_path( $parent, $target ) || ! $this->is_allowed_storage_path( $parent, $this->get_real_path( $target ) ) ) {
			return $this->forbidden_path_error();
		}

		if ( ! wp_mkdir_p( $target ) ) {
			return new \WP_Error( 'mkdir_failed', __( 'Could not create the specified directory. Check parent folder permissions.', 'vsa-website-migration-tool' ) );
		}
		if ( $test_write && ( ! wp_is_writable( $target ) || ! $this->probe_write( $target ) ) ) {
			return new \WP_Error( 'not_writable', __( 'The specified directory is not writable by PHP.', 'vsa-website-migration-tool' ) );
		}
		if ( ! $this->protect_storage_dir( $target ) ) {
			return $this->unprotected_dir_error();
		}

		return array( 'path' => $target );
	}

	/**
	 * Resolve symbolic links in a path whose last folders may not exist yet.
	 *
	 * @param string $path Normalized absolute path.
	 * @return string Normalized real path, or an empty string when it cannot be resolved.
	 */
	private function get_real_path( $path ) {
		$existing = $path;
		while ( ! file_exists( $existing ) && ! is_link( $existing ) && dirname( $existing ) !== $existing ) {
			$existing = dirname( $existing );
		}
		$real = realpath( $existing );
		return false === $real ? '' : untrailingslashit( Compat::normalize_path( $real ) ) . substr( $path, strlen( $existing ) );
	}

	/**
	 * Error returned when a storage folder cannot be protected against direct access.
	 *
	 * @return \WP_Error
	 */
	public function unprotected_dir_error() {
		return new \WP_Error( 'storage_not_protected', __( 'The backup folder could not be protected against direct access, so no backup was stored there. Check the folder permissions.', 'vsa-website-migration-tool' ) );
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
				__( 'Backups can only be stored inside the uploads directory (%1$s) or the content directory (%2$s). Plugin, theme, core and system folders are not allowed.', 'vsa-website-migration-tool' ),
				Compat::get_uploads_dir(),
				Compat::get_content_dir()
			)
		);
	}

	/**
	 * Only allow folders inside uploads or wp-content, never plugin, theme, core or upgrade folders.
	 *
	 * @param string $parent Folder chosen by the user, normalized.
	 * @param string $path   The plugin's own folder inside it (as written, or with symbolic links resolved).
	 * @return bool
	 */
	private function is_allowed_storage_path( $parent, $path ) {
		// A storage folder never contains another one.
		if ( strpos( $parent . '/', '/' . self::BASE_DIR_NAME . '/' ) !== false ) {
			return false;
		}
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
	 * Create one of the plugin's own directories if missing and make sure that it refuses direct access.
	 *
	 * The guard files are compared with the expected content and rewritten when they differ. This is
	 * only ever called for directories that belong to this plugin.
	 *
	 * @param string $dir Directory path.
	 * @return bool True only when the directory exists and every guard file is in place.
	 */
	public function ensure_directory_protected( $dir ) {
		static $protected = array();

		$dir = untrailingslashit( Compat::normalize_path( $dir ) );
		if ( isset( $protected[ $dir ] ) && is_dir( $dir ) ) {
			return true;
		}
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$guards = array(
			'.htaccess'  => "# VSA Website Migration Tool - Block direct public access to backups\n"
				. "<IfModule mod_authz_core.c>\n"
				. "    Require all denied\n"
				. "</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n"
				. "    Order deny,allow\n"
				. "    Deny from all\n"
				. "</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
				. "<configuration>\n"
				. "    <system.webServer>\n"
				. "        <security>\n"
				. "            <requestFiltering>\n"
				. "                <fileExtensions allowUnlisted=\"false\" />\n"
				. "            </requestFiltering>\n"
				. "        </security>\n"
				. "    </system.webServer>\n"
				. "</configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);

		foreach ( $guards as $name => $content ) {
			$file = $dir . '/' . $name;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( is_file( $file ) && @file_get_contents( $file ) === $content ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( strlen( $content ) !== @file_put_contents( $file, $content ) ) {
				return false;
			}
		}

		$protected[ $dir ] = true;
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
		$relative = ltrim( Compat::normalize_path( (string) $relative ), '/' );
		$valid    = ! preg_match( 'Windows' === PHP_OS_FAMILY ? '/[\x00-\x1F\x7F:]/' : '/[\x00-\x1F\x7F]/', $relative );

		// Refuse empty, "." and ".." folder names, also when written with extra dots or spaces that Windows ignores.
		foreach ( explode( '/', $relative ) as $segment ) {
			$valid = $valid && '' !== rtrim( $segment, '. ' );
		}
		if ( ! $valid ) {
			return new \WP_Error( 'invalid_relative_path', __( 'Invalid file path.', 'vsa-website-migration-tool' ) );
		}

		return untrailingslashit( Compat::normalize_path( $base ) ) . '/' . $relative;
	}

	/**
	 * Join a base directory and a relative path, and make sure that the result really lies inside the base directory.
	 *
	 * Symbolic links in the existing part of the path are resolved, so a linked folder cannot lead the
	 * caller to a location outside the base directory.
	 *
	 * @param string $base     Base directory.
	 * @param string $relative Relative path or filename.
	 * @return string|\WP_Error
	 */
	public function resolve_inside( $base, $relative ) {
		$path = $this->safe_join( $base, $relative );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$real = $this->get_real_path( $path );
		if ( '' === $real || ! Compat::is_path_inside( $real, $base ) ) {
			return new \WP_Error(
				'path_outside_base',
				sprintf(
					/* translators: %s: file path relative to wp-content */
					__( 'The file %s cannot be restored, because its path contains a symbolic link to a location outside the website content.', 'vsa-website-migration-tool' ),
					$relative
				)
			);
		}
		return $path;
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
