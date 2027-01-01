<?php
/**
 * Cursor-Based WordPress Content File Scanner.
 *
 * Traverses wp-content (plus uploads, plugins and themes folders located
 * elsewhere) incrementally without holding full file trees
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
	public function __construct( ?Path_Security $path_security = null ) {
		$this->path_security = $path_security ? $path_security : new Path_Security();
	}

	/**
	 * Run a time-boxed file-scanning slice, appending discovered files to $index_file.
	 *
	 * @param string              $index_file Path to newline-delimited JSON index file.
	 * @param array<string,mixed> $cursor     Scanner cursor state (passed by reference).
	 * @param array<string,mixed> $options    Exclusion options.
	 * @param int                 $budget_sec Time budget in seconds.
	 * @return array{done:bool,files_found:int,total_bytes:int}|\WP_Error
	 */
	public function scan_slice( $index_file, array &$cursor, array $options = array(), $budget_sec = 8 ) {
		$start = microtime( true );

		if ( empty( $cursor['initialized'] ) ) {
			$content_root = Compat::get_content_dir();
			$relocated    = Compat::get_relocated_dirs();
			$roots        = array(
				array(
					'abs' => $content_root,
					'rel' => 'wp-content',
				),
			);
			foreach ( $relocated as $dir ) {
				$roots[] = array(
					'abs' => $dir['abs'],
					'rel' => 'wp-content/' . $dir['name'],
				);
			}

			$cursor = array(
				'initialized' => true,
				'roots'       => $roots,
				'queue'       => array_values( array_unique( array_column( $roots, 'abs' ) ) ),
				'idx_size'    => 0,
				'files_found' => 0,
				'total_bytes' => 0,
				'excludes'    => $this->build_exclusion_prefixes( $content_root, $relocated, $options ),
			);
		}

		$idx_fp = Compat::open_at( $index_file, (int) $cursor['idx_size'] );
		if ( ! $idx_fp ) {
			return new \WP_Error( 'index_create_failed', __( 'Could not write the file index.', 'vsa-website-migration-tool' ) );
		}

		$roots    = (array) $cursor['roots'];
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
					$rel  = $this->get_relative_path( $norm, $roots );
					$size = (int) @filesize( $full );
					$line = wp_json_encode(
						array(
							'abs' => $norm,
							'rel' => $rel,
							'sz'  => $size,
						)
					) . "\n";
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					if ( fwrite( $idx_fp, $line ) !== strlen( $line ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $idx_fp );
						return new \WP_Error( 'index_write_failed', __( 'Could not write the file index. The server disk may be full.', 'vsa-website-migration-tool' ) );
					}
					++$cursor['files_found'];
					$cursor['total_bytes'] += $size;
				}
			}
		}

		$cursor['idx_size'] = (int) ftell( $idx_fp );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $idx_fp );

		return array(
			'done'        => empty( $cursor['queue'] ),
			'files_found' => (int) $cursor['files_found'],
			'total_bytes' => (int) $cursor['total_bytes'],
		);
	}

	/**
	 * Build the archive path of a file from the scan root that contains it.
	 *
	 * @param string                                  $path  Normalized absolute file path.
	 * @param array<int,array{abs:string,rel:string}> $roots Scan roots.
	 * @return string
	 */
	private function get_relative_path( $path, array $roots ) {
		$best = $roots[0];
		foreach ( $roots as $root ) {
			$is_parent = ( strpos( $path, $root['abs'] . '/' ) === 0 );
			if ( $is_parent && ( strlen( $root['abs'] ) > strlen( $best['abs'] ) || strpos( $path, $best['abs'] . '/' ) !== 0 ) ) {
				$best = $root;
			}
		}
		return $best['rel'] . substr( $path, strlen( $best['abs'] ) );
	}

	/**
	 * Build normalized absolute path prefixes that must never be archived.
	 *
	 * @param string                                   $content_root Normalized content directory.
	 * @param array<int,array{abs:string,name:string}> $relocated    Folders located outside wp-content.
	 * @param array<string,mixed>                      $options      User exclusion options.
	 * @return string[]
	 */
	private function build_exclusion_prefixes( $content_root, array $relocated, array $options ) {
		$excludes = array(
			$this->path_security->get_base_dir(),
			Compat::get_uploads_dir() . '/' . Path_Security::LEGACY_DIR_NAME,
			Compat::get_uploads_dir() . '/vsa-wp-migration-backups',
			$this->path_security->get_default_backup_dir(),
			$this->path_security->get_work_dir(),
			$content_root . '/upgrade',
			$content_root . '/updraft',
			$content_root . '/ai1wm-backups',
		);

		// Leave out every folder that holds server backups, also one that was chosen for a single backup.
		$excludes = array_merge( $excludes, $this->path_security->get_backup_dirs() );

		// A leftover standard folder must not be mixed with the relocated one that is really in use.
		foreach ( $relocated as $dir ) {
			if ( $dir['abs'] !== $content_root . '/' . $dir['name'] && 'themes' !== $dir['name'] ) {
				$excludes[] = $content_root . '/' . $dir['name'];
			}
		}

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
			$themes_dir        = Compat::get_themes_dir();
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

			$plugins_dir = Compat::get_plugins_dir();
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
					$mapped     = Compat::map_content_path( $clean . '/', $relocated );
					$excludes[] = untrailingslashit( $mapped[0] . '/' . $mapped[1] );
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

		// Storage folders carry the plugin's name wherever the user keeps them. Only the plugin itself is archived.
		if ( Path_Security::BASE_DIR_NAME === $base && 'plugins' !== basename( dirname( $norm_path ) ) && dirname( $norm_path ) !== Compat::get_plugins_dir() ) {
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
