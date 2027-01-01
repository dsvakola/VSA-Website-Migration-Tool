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
	 * Option with the folders chosen by the user that have received backups.
	 */
	const DIRS_OPTION = 'vsa_wpm_storage_dirs';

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
		if ( $this->is_outside_site( $chosen ) ) {
			return; // That folder may hold the backups of other websites.
		}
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
		return (string) preg_replace( '~/' . preg_quote( self::BASE_DIR_NAME, '~' ) . '(?:/(?:[a-z0-9-]+-)?[a-z0-9]{24,})?$~', '', $path );
	}

	/**
	 * Return the plugin's own storage folder inside a folder chosen by the user.
	 *
	 * Inside the website it is <parent>/<plugin-slug>/<random key>. A folder outside the website is often
	 * shared by several websites, so the name of the website is put in front of the key there. After a
	 * crash a new installation on the same address finds the existing folder by that name.
	 *
	 * @param string $parent Folder chosen by the user, normalized.
	 * @return string
	 */
	private function get_storage_target( $parent ) {
		$base = $parent . '/' . self::BASE_DIR_NAME;
		$key  = $this->get_dir_key();
		if ( ! $this->is_outside_site( $parent ) ) {
			return $base . '/' . $key;
		}

		$site   = $this->get_site_slug();
		$target = $base . '/' . $site . '-' . $key;
		if ( @is_dir( $target ) || ! @is_dir( $base ) ) {
			return $target;
		}

		$newest = 0;
		foreach ( (array) @scandir( $base ) as $name ) {
			$found = $base . '/' . $name;
			if ( preg_match( '/^' . $site . '-[a-z0-9]{24,}$/', (string) $name ) && is_dir( $found ) && ! is_link( $found ) && (int) @filemtime( $found ) > $newest ) {
				$newest = (int) @filemtime( $found );
				$target = $found;
			}
		}
		return $target;
	}

	/**
	 * Short folder name for this website, made from its address.
	 *
	 * @return string Lowercase letters, digits and hyphens only.
	 */
	private function get_site_slug() {
		$address = (string) preg_replace( '~^[a-z]+://(?:www\.)?~', '', strtolower( untrailingslashit( home_url() ) ) );
		$slug    = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $address ), '-' );
		if ( strlen( $slug ) > 60 || preg_match( '/[^\x20-\x7E]/', $address ) ) {
			$slug = trim( substr( $slug, 0, 50 ), '-' ) . '-' . substr( md5( $address ), 0, 8 );
		}
		return trim( $slug, '-' );
	}

	/**
	 * Remember a folder that received backups, so that its files stay listed when the setting changes.
	 *
	 * @param string $dir Storage folder.
	 * @return void
	 */
	public function remember_storage_dir( $dir ) {
		$parent = $this->get_storage_parent( $dir );
		$saved  = array_filter( (array) get_option( self::DIRS_OPTION, array() ), 'is_string' );
		if ( $dir !== $this->get_default_backup_dir() && ! in_array( $parent, $saved, true ) ) {
			$saved[] = $parent;
			update_option( self::DIRS_OPTION, array_slice( array_values( $saved ), -20 ), false );
		}
	}

	/**
	 * Return every existing folder that holds server backups of this website; the active one comes first.
	 *
	 * @return string[]
	 */
	public function get_backup_dirs() {
		$dirs = array( $this->get_active_backup_dir(), $this->get_default_backup_dir() );
		foreach ( (array) get_option( self::DIRS_OPTION, array() ) as $parent ) {
			$dir = is_string( $parent ) ? $this->resolve_custom_path( $parent ) : '';
			if ( is_string( $dir ) && '' !== $dir && is_dir( $dir ) ) {
				$dirs[] = $dir;
			}
		}
		return array_values( array_unique( $dirs ) );
	}

	/**
	 * Find a stored backup by its file name in all storage folders of this website.
	 *
	 * @param string $name File name.
	 * @return string Full path, or an empty string when there is no such backup.
	 */
	public function find_backup( $name ) {
		foreach ( $this->get_backup_dirs() as $dir ) {
			$file = $this->safe_join( $dir, $name );
			if ( ! is_wp_error( $file ) && is_file( $file ) ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * Explain why the saved storage folder is not in use.
	 *
	 * @return string Message for the administrator, or an empty string when all is well.
	 */
	public function get_storage_problem() {
		$settings = get_option( 'vsa_wpm_settings', array() );
		$custom   = isset( $settings['storage_path'] ) ? trim( (string) $settings['storage_path'] ) : '';
		$result   = '' === $custom ? array() : $this->validate_custom_path( $custom, true );
		if ( ! is_wp_error( $result ) ) {
			return '';
		}
		return sprintf(
			/* translators: 1: folder path, 2: reason */
			__( 'The saved backup folder %1$s cannot be used now, so server backups go to the default folder. Reason: %2$s', 'vsa-website-migration-tool' ),
			$this->get_storage_parent( $custom ),
			$result->get_error_message()
		);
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
	 * to this plugin only and always carries its deny rules. Outside the website, the address of the
	 * website is added to the name of the last folder.
	 *
	 * @param string $raw_path   User-entered directory path.
	 * @param bool   $test_write Whether to test writing with a temporary file.
	 * @return array{path:string,outside:bool}|\WP_Error
	 */
	public function validate_custom_path( $raw_path, $test_write = true ) {
		$target = $this->resolve_custom_path( $raw_path );
		if ( is_wp_error( $target ) ) {
			return $target;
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

		return array(
			'path'    => $target,
			'outside' => $this->is_outside_site( $target ),
		);
	}

	/**
	 * Check a folder chosen by the user and return the plugin's own folder inside it, without creating anything.
	 *
	 * @param string $raw_path User-entered directory path.
	 * @return string|\WP_Error
	 */
	private function resolve_custom_path( $raw_path ) {
		$raw_path = trim( (string) $raw_path );
		if ( '' === $raw_path ) {
			return $this->get_default_backup_dir();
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
		if ( ! $this->is_in_open_basedir( $parent ) ) {
			return new \WP_Error( 'open_basedir', __( 'The server does not allow PHP to use this folder (open_basedir restriction). Ask your hosting provider to allow it, or choose another folder.', 'vsa-website-migration-tool' ) );
		}
		$target = $this->get_storage_target( $parent );

		// Check the path as written and also where it really leads, so that a symlink can never lead outside the allowed area.
		if ( ! $this->is_allowed_storage_path( $parent, $target ) || ! $this->is_allowed_storage_path( $parent, $this->get_real_path( $target ) ) ) {
			return $this->forbidden_path_error();
		}

		return $target;
	}

	/**
	 * Resolve symbolic links in a path whose last folders may not exist yet.
	 *
	 * @param string $path Normalized absolute path.
	 * @return string Normalized real path, or an empty string when it cannot be resolved.
	 */
	private function get_real_path( $path ) {
		$existing = $path;
		while ( ! @file_exists( $existing ) && ! is_link( $existing ) && dirname( $existing ) !== $existing ) {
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
		$message = sprintf(
			/* translators: 1: uploads directory path, 2: wp-content directory path */
			__( 'This folder cannot be used for backups. Choose a folder inside the uploads directory (%1$s) or the content directory (%2$s), or a private folder outside the website. Plugin, theme, core and system folders, other websites and public web folders are not allowed.', 'vsa-website-migration-tool' ),
			Compat::get_uploads_dir(),
			Compat::get_content_dir()
		);
		$example = $this->get_outside_example();
		if ( '' !== $example ) {
			/* translators: %s: example of a folder path outside the website */
			$message .= ' ' . sprintf( __( 'Example: %s', 'vsa-website-migration-tool' ), $example );
		}
		return new \WP_Error( 'forbidden_path', $message );
	}

	/**
	 * Suggest a private folder outside the website, e.g. /home/user/BACKUP.
	 *
	 * @return string Example path, or an empty string when there is no suitable place.
	 */
	public function get_outside_example() {
		$dir = dirname( untrailingslashit( Compat::normalize_path( ABSPATH ) ) );
		while ( dirname( $dir ) !== $dir && '.' !== $dir ) {
			if ( $this->is_private_folder( $dir . '/BACKUP' ) && $this->is_in_open_basedir( $dir . '/BACKUP' ) ) {
				return $dir . '/BACKUP';
			}
			$dir = dirname( $dir );
		}
		return '';
	}

	/**
	 * Allow folders inside uploads or wp-content, never plugin, theme, core or upgrade folders,
	 * and private folders outside the website.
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
		if ( $this->is_outside_site( $path ) ) {
			return $this->is_private_folder( $path );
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
	 * Whether a path lies outside WordPress and outside every folder that WordPress uses.
	 *
	 * @param string $path Normalized absolute path.
	 * @return bool
	 */
	private function is_outside_site( $path ) {
		$roots = array( ABSPATH, VSA_WPM_PATH, Compat::get_content_dir(), Compat::get_uploads_dir(), Compat::get_plugins_dir(), Compat::get_themes_dir() );
		foreach ( $roots as $root ) {
			if ( Compat::is_path_inside( $path, $root ) || $this->is_below( $path, $root ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a path is the given folder or lies in it, compared as written and without regard to case.
	 *
	 * @param string $path   Absolute path.
	 * @param string $folder Absolute folder path.
	 * @return bool
	 */
	private function is_below( $path, $folder ) {
		$folder = strtolower( untrailingslashit( Compat::normalize_path( $folder ) ) );
		return '' !== $folder && strpos( strtolower( $path ) . '/', $folder . '/' ) === 0;
	}

	/**
	 * Whether a folder outside this website is private: not a system or hidden folder, not public on the web,
	 * and not part of another WordPress website.
	 *
	 * @param string $path Normalized absolute path outside this website.
	 * @return bool
	 */
	private function is_private_folder( $path ) {
		// Hidden folders hold keys, mail or settings of the server account. These names are public web folders.
		if ( preg_match( '~/(?:\.[^/]*|public_html|htdocs|httpdocs)(?:/|$)~i', $path ) ) {
			return false;
		}
		if ( preg_match( '~^[a-z]:/(?:windows|program files[^/]*|programdata|\$recycle\.bin|system volume information|recovery|perflogs)(?:/|$)~i', $path ) ) {
			return false;
		}

		$public = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		$system = array(
			'/bin', '/boot', '/dev', '/etc', '/lib', '/lib32', '/lib64', '/proc', '/root', '/run', '/sbin', '/sys', '/tmp',
			'/usr/bin', '/usr/include', '/usr/lib', '/usr/lib64', '/usr/libexec', '/usr/local/bin', '/usr/local/etc', '/usr/local/lib', '/usr/local/sbin', '/usr/sbin', '/usr/share', '/usr/src',
			'/var/cache', '/var/lib', '/var/log', '/var/mail', '/var/run', '/var/spool', '/var/tmp',
			'/applications', '/library', '/private', '/system',
			$public,
			$public ? (string) realpath( $public ) : '',
		);
		foreach ( $system as $folder ) {
			if ( $this->is_below( $path, $folder ) ) {
				return false;
			}
		}

		for ( $dir = $path; dirname( $dir ) !== $dir; $dir = dirname( $dir ) ) {
			if ( @file_exists( $dir . '/wp-load.php' ) || @file_exists( $dir . '/wp-includes/version.php' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether PHP may use a folder under the server's open_basedir setting.
	 *
	 * @param string $path Normalized absolute path.
	 * @return bool
	 */
	private function is_in_open_basedir( $path ) {
		$allowed = array_filter( explode( PATH_SEPARATOR, (string) ini_get( 'open_basedir' ) ) );
		foreach ( $allowed as $folder ) {
			$real = realpath( $folder );
			if ( '.' !== $folder && ( '/' === $folder || $this->is_below( $path, $folder ) || ( $real && $this->is_below( $path, $real ) ) ) ) {
				return true;
			}
		}
		return ! $allowed;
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
