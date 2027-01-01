<?php
/**
 * Universal Server Compatibility & Resource Budget Helper.
 *
 * Detects server capabilities, PHP limits, DB engine details, and calculates
 * safe execution time, memory, and chunk budgets for any hosting environment.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Compat {

	/**
	 * Convert a PHP shorthand size string (e.g. 128M, 1G) into bytes.
	 *
	 * @param string $value Shorthand value from ini_get().
	 * @return int Bytes (-1 if unlimited).
	 */
	public static function parse_size_to_bytes( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value || '-1' === $value ) {
			return -1;
		}

		$unit  = strtolower( substr( $value, -1 ) );
		$bytes = (float) $value;

		switch ( $unit ) {
			case 'g':
				$bytes *= 1024 * 1024 * 1024;
				break;
			case 'm':
				$bytes *= 1024 * 1024;
				break;
			case 'k':
				$bytes *= 1024;
				break;
		}

		return (int) round( $bytes );
	}

	/**
	 * Normalize a filesystem path across Linux, macOS, and Windows/IIS.
	 *
	 * @param string $path Raw path.
	 * @return string Normalized path with forward slashes.
	 */
	public static function normalize_path( $path ) {
		if ( function_exists( 'wp_normalize_path' ) ) {
			return wp_normalize_path( $path );
		}
		$path = str_replace( '\\', '/', (string) $path );
		return preg_replace( '|(?<=.)/+|', '/', $path );
	}

	/**
	 * WordPress filesystem object for direct access.
	 *
	 * @return \WP_Filesystem_Direct
	 */
	public static function get_filesystem() {
		static $filesystem = null;
		if ( null === $filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$filesystem = new \WP_Filesystem_Direct( null );
		}
		return $filesystem;
	}

	/**
	 * Normalized absolute path of the WordPress content directory.
	 *
	 * @return string
	 */
	public static function get_content_dir() {
		return untrailingslashit( self::normalize_path( self::get_filesystem()->wp_content_dir() ) );
	}

	/**
	 * Normalized absolute path of the plugins directory: the folder that contains this plugin's own folder.
	 *
	 * @return string
	 */
	public static function get_plugins_dir() {
		global $wp_plugin_paths;

		$plugin_dir = untrailingslashit( self::normalize_path( VSA_WPM_PATH ) );

		// __FILE__ holds the target of a symbolic link. WordPress remembers where a linked plugin folder is installed.
		$installed = array_search( $plugin_dir, (array) $wp_plugin_paths, true );
		return dirname( false !== $installed ? $installed : $plugin_dir );
	}

	/**
	 * Normalized absolute path of the must-use plugins directory.
	 *
	 * @return string
	 */
	public static function get_mu_plugins_dir() {
		$files = wp_get_mu_plugins();
		return $files ? dirname( self::normalize_path( $files[0] ) ) : self::get_content_dir() . '/mu-plugins';
	}

	/**
	 * Normalized absolute path of the active themes root directory.
	 *
	 * @return string
	 */
	public static function get_themes_dir() {
		return untrailingslashit( self::normalize_path( get_theme_root() ) );
	}

	/**
	 * Normalized absolute path of the uploads base directory.
	 *
	 * @return string
	 */
	public static function get_uploads_dir() {
		$upload_dir = wp_upload_dir( null, false );
		return untrailingslashit( self::normalize_path( $upload_dir['basedir'] ) );
	}

	/**
	 * Check whether a directory physically lives inside another one (symlinks resolved).
	 *
	 * @param string $path Directory path.
	 * @param string $root Possible parent directory.
	 * @return bool
	 */
	public static function is_path_inside( $path, $root ) {
		$real_path = realpath( $path );
		$real_root = realpath( $root );
		$path      = untrailingslashit( self::normalize_path( $real_path ? $real_path : $path ) );
		$root      = untrailingslashit( self::normalize_path( $real_root ? $real_root : $root ) );
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$path = strtolower( $path );
			$root = strtolower( $root );
		}
		return $path === $root || strpos( $path, $root . '/' ) === 0;
	}

	/**
	 * List uploads, plugins, mu-plugins and theme folders located outside wp-content.
	 *
	 * @return array<int,array{abs:string,name:string}> Actual path and its standard wp-content folder name.
	 */
	public static function get_relocated_dirs() {
		global $wp_theme_directories;

		$dirs = array(
			array( self::get_uploads_dir(), 'uploads' ),
			array( self::get_plugins_dir(), 'plugins' ),
			array( self::get_mu_plugins_dir(), 'mu-plugins' ),
			array( self::get_themes_dir(), 'themes' ),
		);
		foreach ( (array) $wp_theme_directories as $theme_root ) {
			$dirs[] = array( untrailingslashit( self::normalize_path( (string) $theme_root ) ), 'themes' );
		}

		$found   = array();
		$content = self::get_content_dir();
		foreach ( $dirs as $dir ) {
			if ( '' !== $dir[0] && is_dir( $dir[0] ) && ! self::is_path_inside( $dir[0], $content ) ) {
				$found[ $dir[0] ] = array(
					'abs'  => $dir[0],
					'name' => $dir[1],
				);
			}
		}
		return array_values( $found );
	}

	/**
	 * Convert a path relative to a standard wp-content folder into its real location on this site.
	 *
	 * @param string                                   $rel       Relative path, e.g. "uploads/2026/a.jpg".
	 * @param array<int,array{abs:string,name:string}> $relocated Result of get_relocated_dirs().
	 * @return array{0:string,1:string} Base directory and path relative to it.
	 */
	public static function map_content_path( $rel, array $relocated ) {
		foreach ( $relocated as $dir ) {
			if ( strpos( $rel, $dir['name'] . '/' ) === 0 ) {
				return array( $dir['abs'], substr( $rel, strlen( $dir['name'] ) + 1 ) );
			}
		}
		return array( self::get_content_dir(), $rel );
	}

	/**
	 * Open a file for writing at a known-good length, discarding anything after it.
	 *
	 * A step that is killed by the server can leave extra bytes behind. Cutting the file back to
	 * the length stored in the job cursor makes it safe to repeat that step.
	 *
	 * @param string $file File path.
	 * @param int    $size Length confirmed by the last completed step.
	 * @return resource|false
	 */
	public static function open_at( $file, $size ) {
		$size = max( 0, (int) $size );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $file, 'cb' );
		if ( ! $fp ) {
			return false;
		}
		$stat = fstat( $fp );
		if ( ! is_array( $stat ) || $stat['size'] < $size || ! ftruncate( $fp, $size ) || 0 !== fseek( $fp, $size ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			return false;
		}
		return $fp;
	}

	/**
	 * Generate a long, unguessable lowercase token for folder and file names.
	 *
	 * @param int $length Token length.
	 * @return string
	 */
	public static function random_token( $length = 32 ) {
		return strtolower( wp_generate_password( max( 8, (int) $length ), false, false ) );
	}

	/**
	 * Time of an activity log entry in the time zone chosen under Settings > General.
	 *
	 * @param int|null $timestamp Unix timestamp; the current time when left out.
	 * @return string
	 */
	public static function log_time( $timestamp = null ) {
		return (string) wp_date( 'H:i:s', $timestamp );
	}

	/**
	 * Get current WordPress site URLs accounting for reverse proxies.
	 *
	 * @return array{siteurl:string,home:string,content_url:string}
	 */
	public static function get_site_urls() {
		return array(
			'siteurl'     => untrailingslashit( site_url() ),
			'home'        => untrailingslashit( home_url() ),
			'content_url' => untrailingslashit( content_url() ),
		);
	}

	/**
	 * Calculate a safe per-HTTP-request time budget in seconds.
	 *
	 * Keeps slices short (5s–12s) so shared hosts (30s PHP limit), Nginx/FPM,
	 * and Cloudflare-proxied sites (100s timeout) never abort mid-step.
	 *
	 * @return int Safe time budget in seconds.
	 */
	public static function get_time_budget() {
		$max_exec = (int) ini_get( 'max_execution_time' );
		if ( $max_exec <= 0 ) {
			return 6;
		}
		$budget = (int) floor( $max_exec * 0.35 );
		return max( 4, min( 6, $budget ) );
	}

	/**
	 * Check whether current PHP memory usage is approaching its limit.
	 *
	 * @return bool True when >= 75% of memory_limit is consumed.
	 */
	public static function is_memory_low() {
		$limit = self::parse_size_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return false;
		}
		$used = memory_get_usage( true );
		return $used >= (int) ( $limit * 0.75 );
	}

	/**
	 * Calculate optimal upload chunk size in bytes for JS File.slice() and Google Drive.
	 *
	 * Adapts downward if server upload_max_filesize or post_max_size is small (e.g. 2MB).
	 *
	 * @return int Chunk size in bytes (between 512KB and 5MB).
	 */
	public static function get_upload_chunk_size() {
		$default_chunk = 2 * 1024 * 1024; // 2 MB default for universal reliability.
		$upload_max    = self::parse_size_to_bytes( (string) ini_get( 'upload_max_filesize' ) );
		$post_max      = self::parse_size_to_bytes( (string) ini_get( 'post_max_size' ) );

		$limits = array_filter(
			array( $upload_max, $post_max ),
			function ( $val ) {
				return $val > 0;
			}
		);

		if ( empty( $limits ) ) {
			return $default_chunk;
		}

		$server_cap = min( $limits );
		// Leave headroom for multipart headers and form fields.
		$safe_cap = (int) floor( $server_cap * 0.65 );
		$chunk    = min( $default_chunk, $safe_cap );

		return max( 512 * 1024, $chunk );
	}

	/**
	 * Attempt to raise execution time / ignore user abort cleanly when allowed.
	 *
	 * @return void
	 */
	public static function prepare_worker_environment() {
		if ( function_exists( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( function_exists( 'set_time_limit' ) && ! self::is_function_disabled( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
	}

	/**
	 * Check whether a PHP function is listed in disable_functions.
	 *
	 * @param string $fn Function name.
	 * @return bool
	 */
	public static function is_function_disabled( $fn ) {
		$disabled = (string) ini_get( 'disable_functions' );
		if ( '' === $disabled ) {
			return false;
		}
		$list = array_map( 'trim', explode( ',', strtolower( $disabled ) ) );
		return in_array( strtolower( $fn ), $list, true );
	}

	/**
	 * Check if a directory has enough free disk space (plus 15% safety margin).
	 *
	 * Returns true if disk_free_space() is unavailable or disabled on the host.
	 *
	 * @param string $dir          Directory path.
	 * @param int    $needed_bytes Required bytes.
	 * @return bool
	 */
	public static function has_disk_space( $dir, $needed_bytes ) {
		if ( ! function_exists( 'disk_free_space' ) || self::is_function_disabled( 'disk_free_space' ) ) {
			return true;
		}
		$free = @disk_free_space( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $free ) {
			return true;
		}
		return $free >= ( $needed_bytes * 1.15 );
	}

	/**
	 * Check whether zlib gzdeflate/gzinflate are available for .vsabackup compression.
	 *
	 * @return bool
	 */
	public static function supports_zlib() {
		return function_exists( 'gzdeflate' ) && function_exists( 'gzinflate' );
	}

	/**
	 * Check whether OpenSSL is available for token encryption.
	 *
	 * @return bool
	 */
	public static function supports_openssl() {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' );
	}

	/**
	 * Detect DB engine type (MariaDB vs MySQL) and version.
	 *
	 * @return array{engine:string,version:string}
	 */
	public static function get_db_info() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$raw_version = (string) $wpdb->get_var( 'SELECT VERSION()' );
		$engine      = ( stripos( $raw_version, 'mariadb' ) !== false ) ? 'MariaDB' : 'MySQL';
		return array(
			'engine'  => $engine,
			'version' => $raw_version ? $raw_version : (string) $wpdb->db_version(),
		);
	}

	/**
	 * Gather full server compatibility diagnostics for UI and manifest metadata.
	 *
	 * @param string $backup_dir Active backup storage directory.
	 * @return array<string,mixed>
	 */
	public static function get_diagnostics( $backup_dir = '' ) {
		global $wp_version, $wpdb;

		$db_info    = self::get_db_info();
		$free_bytes = null;
		if ( $backup_dir && is_dir( $backup_dir ) && function_exists( 'disk_free_space' ) && ! self::is_function_disabled( 'disk_free_space' ) ) {
			$free = @disk_free_space( $backup_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $free ) {
				$free_bytes = (float) $free;
			}
		}

		return array(
			'plugin_version'     => VSA_WPM_VERSION,
			'wp_version'         => $wp_version,
			'php_version'        => PHP_VERSION,
			'os'                 => PHP_OS_FAMILY,
			'server_software'    => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'Unknown',
			'db_engine'          => $db_info['engine'],
			'db_version'         => $db_info['version'],
			'table_prefix'       => $wpdb->prefix,
			'memory_limit'       => (string) ini_get( 'memory_limit' ),
			'max_execution_time' => (int) ini_get( 'max_execution_time' ),
			'upload_max'         => (string) ini_get( 'upload_max_filesize' ),
			'post_max'           => (string) ini_get( 'post_max_size' ),
			'chunk_size_bytes'   => self::get_upload_chunk_size(),
			'time_budget_sec'    => self::get_time_budget(),
			'zlib_supported'     => self::supports_zlib(),
			'openssl_supported'  => self::supports_openssl(),
			'disk_free_bytes'    => $free_bytes,
			'abspath'            => self::normalize_path( ABSPATH ),
			'wp_content_dir'     => self::get_content_dir(),
			'site_urls'          => self::get_site_urls(),
		);
	}
}
