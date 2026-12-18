<?php
/**
 * Cursor-Based WordPress Content File Scanner.
 *
 * Traverses WP_CONTENT_DIR incrementally without holding full file trees
 * in memory, writing normalized relative paths to an index file for O(1)
 * resumable archiving.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Filesystem;

use VSA\WPM\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class File_Scanner {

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
	public function __construct( Path_Security $path_security = null ) {
		$this->path_security = $path_security ? $path_security : new Path_Security();
	}

	/**
	 * Run a time-boxed file-scanning slice, appending discovered files to $index_file.
	 *
	 * @param string              $index_file Path to newline-delimited JSON index file.
	 * @param array<string,mixed> $cursor     Scanner cursor state (passed by reference).
	 * @param array<string,mixed> $options    Exclusion options.
	 * @param int                 $budget_sec Time budget in seconds.
	 * @return array{done:bool,files_found:int,total_bytes:int}
	 */
	public function scan_slice( $index_file, array &$cursor, array $options = array(), $budget_sec = 8 ) {
		$start = microtime( true );

		$content_root = untrailingslashit( Compat::normalize_path( WP_CONTENT_DIR ) );
		if ( empty( $cursor['initialized'] ) ) {
			$cursor = array(
				'initialized' => true,
				'queue'       => array( $content_root ),
				'files_found' => 0,
				'total_bytes' => 0,
				'excludes'    => $this->build_exclusion_prefixes( $content_root, $options ),
			);
			// Reset index file.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $index_file, '' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$idx_fp = @fopen( $index_file, 'ab' );
		if ( ! $idx_fp ) {
			return array(
				'done'        => true,
				'files_found' => (int) $cursor['files_found'],
				'total_bytes' => (int) $cursor['total_bytes'],
			);
		}

		$excludes = isset( $cursor['excludes'] ) ? (array) $cursor['excludes'] : array();

		while ( ! empty( $cursor['queue'] ) ) {
			if ( ( microtime( true ) - $start ) >= $budget_sec || Compat::is_memory_low() ) {
				break;
			}

			$dir = array_pop( $cursor['queue'] );
			if ( ! is_dir( $dir ) || ! is_readable( $dir ) ) {
				continue;
			}

			$items = @scandir( $dir );
			if ( ! is_array( $items ) ) {
				continue;
			}

			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}

				$full = $dir . '/' . $item;
				// Skip symlinks to prevent infinite directory loops.
				if ( is_link( $full ) ) {
					continue;
				}

				$norm = Compat::normalize_path( $full );
				if ( $this->is_excluded( $norm, $excludes ) ) {
					continue;
				}

				if ( is_dir( $full ) ) {
					$cursor['queue'][] = $norm;
				} elseif ( is_file( $full ) && is_readable( $full ) ) {
					$rel = 'wp-content' . substr( $norm, strlen( $content_root ) );
					$size = (int) @filesize( $full );
					$line = wp_json_encode(
						array(
							'abs' => $norm,
							'rel' => $rel,
							'sz'  => $size,
						)
					) . "\n";
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					fwrite( $idx_fp, $line );
					++$cursor['files_found'];
					$cursor['total_bytes'] += $size;
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $idx_fp );

		return array(
			'done'        => empty( $cursor['queue'] ),
			'files_found' => (int) $cursor['files_found'],
			'total_bytes' => (int) $cursor['total_bytes'],
		);
	}

	/**
	 * Build normalized absolute path prefixes that must never be archived.
	 *
	 * @param string              $content_root Normalized WP_CONTENT_DIR.
	 * @param array<string,mixed> $options      User exclusion options.
	 * @return string[]
	 */
	private function build_exclusion_prefixes( $content_root, array $options ) {
		$excludes = array(
			$this->path_security->get_default_backup_dir(),
			$this->path_security->get_active_backup_dir(),
			$this->path_security->get_work_dir(),
			$content_root . '/upgrade',
			$content_root . '/updraft',
			$content_root . '/ai1wm-backups',
		);

		// Common cache folders if requested (enabled by default).
		if ( ! isset( $options['exclude_cache'] ) || ! empty( $options['exclude_cache'] ) ) {
			$cache_dirs = array(
				$content_root . '/cache',
				$content_root . '/w3tc-config',
				$content_root . '/litespeed',
				$content_root . '/et-cache',
				$content_root . '/wp-rocket-config',
			);
			$excludes = array_merge( $excludes, $cache_dirs );
		}

		if ( ! empty( $options['exclude_inactive_themes'] ) ) {
			$active_stylesheet = get_stylesheet();
			$active_template   = get_template();
			$themes_dir        = Compat::normalize_path( get_theme_root() );
			if ( is_dir( $themes_dir ) ) {
				$theme_entries = @scandir( $themes_dir );
				if ( is_array( $theme_entries ) ) {
					foreach ( $theme_entries as $entry ) {
						if ( '.' === $entry || '..' === $entry ) {
							continue;
						}
						if ( is_dir( $themes_dir . '/' . $entry ) && $entry !== $active_stylesheet && $entry !== $active_template ) {
							$excludes[] = $themes_dir . '/' . $entry;
						}
					}
				}
			}
		}

		if ( ! empty( $options['exclude_inactive_plugins'] ) ) {
			$active_plugins = (array) get_option( 'active_plugins', array() );
			$active_slugs   = array();
			foreach ( $active_plugins as $plugin_file ) {
				$parts = explode( '/', (string) $plugin_file );
				if ( ! empty( $parts[0] ) ) {
					$active_slugs[] = $parts[0];
				}
			}
			// Never exclude VSA Website Migration Tool itself.
			$active_slugs[] = dirname( VSA_WPM_BASENAME );

			$plugins_dir = untrailingslashit( Compat::normalize_path( WP_PLUGIN_DIR ) );
			if ( is_dir( $plugins_dir ) ) {
				$plugin_entries = @scandir( $plugins_dir );
				if ( is_array( $plugin_entries ) ) {
					foreach ( $plugin_entries as $entry ) {
						if ( '.' === $entry || '..' === $entry ) {
							continue;
						}
						if ( ! in_array( $entry, $active_slugs, true ) ) {
							$excludes[] = $plugins_dir . '/' . $entry;
						}
					}
				}
			}
		}

		if ( ! empty( $options['exclude_paths'] ) && is_array( $options['exclude_paths'] ) ) {
			foreach ( $options['exclude_paths'] as $rel ) {
				$clean = trim( Compat::normalize_path( (string) $rel ), '/' );
				if ( '' !== $clean ) {
					$excludes[] = $content_root . '/' . $clean;
				}
			}
		}

		return array_values( array_unique( array_map( 'untrailingslashit', $excludes ) ) );
	}

	/**
	 * Check whether a normalized path matches any excluded prefix or noisy folder name.
	 *
	 * @param string   $norm_path Normalized absolute path.
	 * @param string[] $excludes  Excluded prefixes.
	 * @return bool
	 */
	private function is_excluded( $norm_path, array $excludes ) {
		$base = basename( $norm_path );
		if ( '.git' === $base || 'node_modules' === $base || '.DS_Store' === $base ) {
			return true;
		}

		foreach ( $excludes as $prefix ) {
			if ( $norm_path === $prefix || strpos( $norm_path, $prefix . '/' ) === 0 ) {
				return true;
			}
		}

		return false;
	}
}
