<?php
/**
 * Resumable Shadow-Prefix Database Importer & Collation Normalizer.
 *
 * Imports database.sql into temporary shadow tables, applies serialized-safe
 * search-and-replace across rows, preserves active target VSA Website Migration Tool
 * settings, and atomically swaps shadow tables into live prefix.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Database;

use VSA\WPM\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DB_Importer {

	/**
	 * Rows processed per search-and-replace slice batch.
	 */
	const SR_BATCH_ROWS = 200;

	/**
	 * Temporary row-number column used for tables without a primary key.
	 */
	const ROW_KEY = 'vsa_wpm_row_key';

	/**
	 * Options that belong to this site and must survive a restore.
	 */
	const PRESERVED_OPTIONS = array( 'vsa_wpm_settings', 'vsa_wpm_gdrive_auth', 'vsa_wpm_dir_key', 'vsa_wpm_storage_dirs' );

	/**
	 * Table names accepted from a backup file. A backtick or a control character is never allowed.
	 */
	const TABLE_NAME_PATTERN = '/^[0-9A-Za-z_$ .\-\x80-\xFF]+$/D';

	/**
	 * Execute a time-boxed SQL import slice from $sql_file into $shadow_prefix tables.
	 *
	 * @param string              $sql_file      Path to extracted database.sql.
	 * @param string              $old_prefix    Source table prefix from manifest.
	 * @param string              $shadow_prefix Temporary shadow prefix (e.g. vsatmp_abc123_).
	 * @param array<string,mixed> $cursor        Import cursor (passed by reference).
	 * @param int                 $budget_sec    Time budget in seconds.
	 * @return array{done:bool,bytes_done:int,bytes_total:int}|\WP_Error
	 */
	public function import_sql_slice( $sql_file, $old_prefix, $shadow_prefix, array &$cursor, $budget_sec = 8 ) {
		global $wpdb;

		if ( ! is_readable( $sql_file ) ) {
			return new \WP_Error( 'sql_missing', __( 'Extracted database.sql file not found.', 'vsa-website-migration-tool' ) );
		}

		$start      = microtime( true );
		$total_size = (int) filesize( $sql_file );

		if ( empty( $cursor['initialized'] ) ) {
			// Inspect header to check whether % characters were already exported raw.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$hdr_fp = @fopen( $sql_file, 'rb' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$hdr_sample = $hdr_fp ? fread( $hdr_fp, 512 ) : '';
			if ( $hdr_fp ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $hdr_fp );
			}
			$needs_pct_fix = ( strpos( (string) $hdr_sample, '-- VSA-Percent-Mode: raw' ) === false );
			$charset       = preg_match( '/^-- Charset: ([a-z0-9]+)$/m', (string) $hdr_sample, $m ) ? $m[1] : 'utf8mb4';

			$cursor = array(
				'initialized'   => true,
				'offset'        => 0,
				'bytes_total'   => $total_size,
				'views'         => array(),
				'needs_pct_fix' => $needs_pct_fix,
				'charset'       => $charset,
				'table_start'   => 0,
			);
		}

		// If the previous step was killed, its last rows may already be imported: start that table again.
		$marker = $sql_file . '.pos';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( file_exists( $marker ) && (string) (int) $cursor['offset'] !== (string) @file_get_contents( $marker ) ) {
			$cursor['offset'] = (int) $cursor['table_start'];
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $marker, 'running' ) ) {
			return new \WP_Error( 'sql_marker_failed', __( 'Could not write to the restore working folder.', 'vsa-website-migration-tool' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $sql_file, 'rb' );
		if ( ! $fp ) {
			return new \WP_Error( 'sql_open_failed', __( 'Could not open database.sql for import.', 'vsa-website-migration-tool' ) );
		}

		fseek( $fp, (int) $cursor['offset'] );

		$sql_mode  = $this->begin_import_session( $cursor );
		$context   = array(
			'old_prefix'    => $old_prefix,
			'shadow_prefix' => $shadow_prefix,
			'collation'     => $this->get_supported_collation(),
			'max_bytes'     => min( 1048576, $this->get_safe_packet_limit() ),
		);
		$delimiter = DB_Exporter::STMT_END;
		$buffer    = '';

		while ( ! feof( $fp ) ) {
			if ( ( microtime( true ) - $start ) >= $budget_sec || Compat::is_memory_low() ) {
				break;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread( $fp, 262144 ); // 256 KB read chunks.
			if ( false === $chunk ) {
				break;
			}
			$buffer .= $chunk;

			while ( ( $pos = strpos( $buffer, $delimiter ) ) !== false ) {
				$stmt   = substr( $buffer, 0, $pos );
				$buffer = substr( $buffer, $pos + strlen( $delimiter ) );

				if ( preg_match( '/^\s*DROP\s+(?:TABLE|VIEW)\s/i', $stmt ) ) {
					$cursor['table_start'] = (int) $cursor['offset'];
				}
				$cursor['offset'] += strlen( $stmt ) + strlen( $delimiter );

				$res = $this->import_statement( $stmt, $context, $cursor );
				if ( is_wp_error( $res ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $fp );
					$this->end_import_session( $sql_mode );
					return $res;
				}

				if ( ( microtime( true ) - $start ) >= $budget_sec || Compat::is_memory_low() ) {
					break 2;
				}
			}
		}

		$done = ( feof( $fp ) && '' === trim( $buffer ) );
		// Handle final statement if file didn't end with marker.
		if ( feof( $fp ) && '' !== trim( $buffer ) ) {
			$cursor['offset'] += strlen( $buffer );
			$res               = $this->import_statement( $buffer, $context, $cursor );
			if ( is_wp_error( $res ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				$this->end_import_session( $sql_mode );
				return $res;
			}
			$done = true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $marker, (string) (int) $cursor['offset'] );
		$this->end_import_session( $sql_mode );

		return array(
			'done'        => $done,
			'bytes_done'  => min( $total_size, (int) $cursor['offset'] ),
			'bytes_total' => $total_size,
		);
	}

	/**
	 * Run a time-boxed Search & Replace slice over imported shadow tables.
	 *
	 * @param string               $shadow_prefix Shadow table prefix.
	 * @param array<string,string> $pairs         Search => replace pairs.
	 * @param array<string,mixed>  $cursor        Search-replace cursor (passed by reference).
	 * @param int                  $budget_sec    Time budget in seconds.
	 * @return array{done:bool,tables_done:int,tables_total:int}|\WP_Error
	 */
	public function search_replace_slice( $shadow_prefix, array $pairs, array &$cursor, $budget_sec = 8 ) {
		global $wpdb;

		if ( empty( $pairs ) ) {
			return array(
				'done'         => true,
				'tables_done'  => 0,
				'tables_total' => 0,
			);
		}

		$start = microtime( true );

		if ( empty( $cursor['initialized'] ) ) {
			$like = $wpdb->esc_like( $shadow_prefix ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows   = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $like ), ARRAY_N );
			$tables = array();
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					if ( isset( $row[1] ) && 'BASE TABLE' === strtoupper( $row[1] ) ) {
						$tables[] = $row[0];
					}
				}
			}
			$cursor = array(
				'initialized' => true,
				'tables'      => $tables,
				'table_index' => 0,
				'row_offset'  => 0,
			);
		}

		$tables = $cursor['tables'];
		$total  = count( $tables );

		// If this step is killed, the database undoes it, so no value is ever replaced twice.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'START TRANSACTION' );

		while ( $cursor['table_index'] < $total ) {
			if ( ( microtime( true ) - $start ) >= $budget_sec || Compat::is_memory_low() ) {
				break;
			}

			$table     = $tables[ $cursor['table_index'] ];
			$text_cols = $this->get_text_columns( $table );

			if ( empty( $text_cols ) ) {
				++$cursor['table_index'];
				$cursor['row_offset'] = 0;
				continue;
			}

			$pk_cols = $this->get_primary_keys( $table );
			if ( empty( $pk_cols ) ) {
				$pk_cols = $this->add_row_key( $table );
				if ( is_wp_error( $pk_cols ) ) {
					return $pk_cols;
				}
			}

			$offset = (int) $cursor['row_offset'];
			$order  = implode( ', ', array_fill( 0, count( $pk_cols ), '%i' ) );
			$args   = array_merge( array( $table ), $pk_cols, array( self::SR_BATCH_ROWS, $offset ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $order holds only %i placeholders, and $args has one value for each placeholder.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY {$order} LIMIT %d OFFSET %d", $args ), ARRAY_A );

			if ( ! is_array( $rows ) || empty( $rows ) ) {
				$this->drop_row_key( $table, $pk_cols );
				++$cursor['table_index'];
				$cursor['row_offset'] = 0;
				continue;
			}

			$is_posts_table = ( substr( $table, -6 ) === '_posts' );

			foreach ( $rows as $row ) {
				$updates = array();
				foreach ( $text_cols as $col ) {
					// Preserve WordPress post GUIDs per WordPress migration best practice.
					if ( $is_posts_table && 'guid' === $col ) {
						continue;
					}
					if ( isset( $row[ $col ] ) && is_string( $row[ $col ] ) && '' !== $row[ $col ] ) {
						$replaced = Search_Replace::replace_value( $row[ $col ], $pairs );
						if ( $replaced !== $row[ $col ] ) {
							$updates[ $col ] = $replaced;
						}
					}
				}

				if ( ! empty( $updates ) ) {
					$where = array();
					foreach ( $pk_cols as $pk ) {
						$where[ $pk ] = $row[ $pk ];
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update( $table, $updates, $where );
				}
			}

			$fetched = count( $rows );
			if ( $fetched < self::SR_BATCH_ROWS ) {
				$this->drop_row_key( $table, $pk_cols );
				++$cursor['table_index'];
				$cursor['row_offset'] = 0;
			} else {
				$cursor['row_offset'] = $offset + $fetched;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'COMMIT' );

		return array(
			'done'         => ( $cursor['table_index'] >= $total ),
			'tables_done'  => min( (int) $cursor['table_index'], $total ),
			'tables_total' => $total,
		);
	}

	/**
	 * Atomically swap shadow tables into the live WordPress prefix, preserving
	 * active VSA Website Migration Tool settings & Google Drive credentials.
	 *
	 * @param string $shadow_prefix Shadow table prefix.
	 * @param string $old_prefix    Source table prefix from backup manifest.
	 * @return true|\WP_Error
	 */
	public function atomic_swap( $shadow_prefix, $old_prefix = '' ) {
		global $wpdb;

		$live_prefix = $wpdb->prefix;

		// Preserve current target site's plugin settings, Google Drive tokens and storage folder key.
		$preserved = array();
		foreach ( self::PRESERVED_OPTIONS as $option ) {
			$preserved[ $option ] = get_option( $option, null );
		}

		$shadow_options = $shadow_prefix . 'options';
		if ( $this->table_exists( $shadow_options ) ) {
			// Write the preserved options into the new table first, so they are in place the moment it goes live.
			foreach ( $preserved as $option => $value ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $shadow_options, array( 'option_name' => $option ) );
				if ( null !== $value ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->insert(
						$shadow_options,
						array(
							'option_name'  => $option,
							'option_value' => maybe_serialize( $value ),
							'autoload'     => 'no',
						)
					);
				}
			}

			// Ensure user_roles row matches new prefix if needed.
			if ( '' !== $old_prefix && $old_prefix !== $live_prefix ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$has_roles = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $shadow_options, $old_prefix . 'user_roles' ) );
				if ( $has_roles ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->delete( $shadow_options, array( 'option_name' => $live_prefix . 'user_roles' ) );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$shadow_options,
						array( 'option_name' => $live_prefix . 'user_roles' ),
						array( 'option_name' => $old_prefix . 'user_roles' )
					);
				}
			}
		}

		// Fix prefix-based usermeta keys (capabilities, user_level, user-settings, etc.) when prefix changed.
		if ( '' !== $old_prefix && $old_prefix !== $live_prefix ) {
			$shadow_usermeta = $shadow_prefix . 'usermeta';
			if ( $this->table_exists( $shadow_usermeta ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET meta_key = CONCAT(%s, SUBSTRING(meta_key, CHAR_LENGTH(%s) + 1)) WHERE meta_key LIKE %s',
						$shadow_usermeta,
						$live_prefix,
						$old_prefix,
						$wpdb->esc_like( $old_prefix ) . '%'
					)
				);
			}
		}

		// Collect shadow tables.
		$like_shadow = $wpdb->esc_like( $shadow_prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$shadow_rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $like_shadow ), ARRAY_N );
		if ( empty( $shadow_rows ) ) {
			return new \WP_Error( 'no_shadow_tables', __( 'No imported tables found for swap.', 'vsa-website-migration-tool' ) );
		}

		$archive_prefix = $this->get_old_prefix( $shadow_prefix );
		$rename_pairs   = array();

		// Collect existing live tables so we move them aside atomically.
		$like_live = $wpdb->esc_like( $live_prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$live_rows     = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $like_live ), ARRAY_N );
		$existing_live = array();
		if ( is_array( $live_rows ) ) {
			foreach ( $live_rows as $lr ) {
				$existing_live[ $lr[0] ] = strtoupper( (string) $lr[1] );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

		foreach ( $shadow_rows as $sr ) {
			$shadow_name = (string) $sr[0];
			$suffix      = substr( $shadow_name, strlen( $shadow_prefix ) );
			if ( ! preg_match( self::TABLE_NAME_PATTERN, $suffix ) ) {
				return new \WP_Error( 'invalid_table_name', __( 'The backup contains a database table with an invalid name.', 'vsa-website-migration-tool' ) );
			}
			$target_name = $live_prefix . $suffix;

			if ( isset( $existing_live[ $target_name ] ) ) {
				array_push( $rename_pairs, $target_name, $archive_prefix . $suffix );
			}
			array_push( $rename_pairs, $shadow_name, $target_name );
		}

		// One statement renames all tables, so the site never sees a mixture of old and new ones.
		$placeholders = implode( ', ', array_fill( 0, count( $rename_pairs ) / 2, '%i TO %i' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders holds only %i placeholders.
		$ok = $wpdb->query( $wpdb->prepare( "RENAME TABLE {$placeholders}", $rename_pairs ) );
		if ( false === $ok ) {
			return new \WP_Error( 'atomic_swap_failed', sprintf( 'Database swap failed: %s', $wpdb->last_error ) );
		}

		// Clean up old replaced tables.
		$this->cleanup_shadow_tables( $archive_prefix );

		// Flush object cache BEFORE restoring preserved options so update_option() never short-circuits on stale cache.
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}

		// Restore target site's VSA Website Migration Tool settings & GDrive credentials + clear rewrite rules for regeneration.
		foreach ( $preserved as $option => $value ) {
			if ( null !== $value ) {
				update_option( $option, $value, false );
			}
		}
		delete_option( 'vsa_wpm_maintenance_lock' );
		update_option( 'rewrite_rules', '' );

		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}

		return true;
	}

	/**
	 * Prefix under which the replaced live tables are kept until the swap is complete.
	 *
	 * @param string $shadow_prefix Shadow table prefix.
	 * @return string
	 */
	public function get_old_prefix( $shadow_prefix ) {
		return 'vsaold_' . substr( md5( $shadow_prefix ), 0, 6 ) . '_';
	}

	/**
	 * Whether any tables with this prefix exist.
	 *
	 * @param string $prefix Table prefix.
	 * @return bool
	 */
	public function has_tables( $prefix ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
	}

	/**
	 * Whether a table with exactly this name exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private function table_exists( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Drop any leftover shadow tables if a restore job fails or is cancelled.
	 *
	 * @param string $shadow_prefix Shadow table prefix.
	 * @return void
	 */
	public function cleanup_shadow_tables( $shadow_prefix ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		$like = $wpdb->esc_like( $shadow_prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $like ), ARRAY_N );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $row[1] ) && 'VIEW' === strtoupper( $row[1] ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
					$wpdb->query( $wpdb->prepare( 'DROP VIEW IF EXISTS %i', $row[0] ) );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
					$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $row[0] ) );
				}
			}
		}
	}

	/**
	 * Query MariaDB/MySQL max_allowed_packet and return a 70% safe query byte cap.
	 *
	 * @return int Safe byte limit per SQL query.
	 */
	private function get_safe_packet_limit() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( "SHOW VARIABLES LIKE 'max_allowed_packet'", ARRAY_A );
		$max = ( is_array( $row ) && isset( $row['Value'] ) ) ? (int) $row['Value'] : 1048576;
		if ( $max <= 0 ) {
			$max = 1048576;
		}
		return max( 65536, (int) floor( $max * 0.70 ) );
	}

	/**
	 * Put the database connection into the state that the import needs.
	 *
	 * @param array<string,mixed> $cursor Import cursor.
	 * @return string Previous SQL mode, for end_import_session().
	 */
	private function begin_import_session( array $cursor ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql_mode = (string) $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

		// Write the text through the same character set through which the source site read it.
		$charset = isset( $cursor['charset'] ) ? $cursor['charset'] : 'utf8mb4';
		if ( $charset !== $wpdb->charset ) {
			$wpdb->set_charset( $wpdb->dbh, $charset, '' );
		}
		return $sql_mode;
	}

	/**
	 * Return the database connection to its normal state.
	 *
	 * @param string $sql_mode SQL mode returned by begin_import_session().
	 * @return void
	 */
	private function end_import_session( $sql_mode ) {
		global $wpdb;
		$wpdb->set_charset( $wpdb->dbh );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $sql_mode ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
	}

	/**
	 * Import one statement of the backup into the temporary tables.
	 *
	 * SQL from the file is never run as it is. Only the statements that DB_Exporter writes are understood;
	 * each one is taken apart, checked and built again for a temporary table. Anything else stops the
	 * restore, so a manipulated backup cannot touch the live tables.
	 *
	 * @param string              $stmt    SQL statement.
	 * @param array<string,mixed> $context Values with the keys old_prefix, shadow_prefix, collation and max_bytes.
	 * @param array<string,mixed> $cursor  Import cursor (by ref).
	 * @return true|\WP_Error
	 */
	private function import_statement( $stmt, array $context, array &$cursor ) {
		global $wpdb;

		// Backups made by very old versions contain placeholder hashes instead of percent signs.
		if ( ! empty( $cursor['needs_pct_fix'] ) && strpos( $stmt, '{' ) !== false ) {
			$stmt = (string) preg_replace( '/\{[0-9a-f]{64}\}/', '%', $stmt );
		}

		// Remove the comment lines at the top of the file.
		$stmt = trim( (string) preg_replace( '/^\s*(?:--[^\n]*(?:\n\s*|$))+/', '', $stmt ) );

		// Session settings are made by begin_import_session(), and views are replaced when they are created.
		if ( '' === $stmt || preg_match( '/^(?:SET|DROP\s+VIEW)\s/i', $stmt ) ) {
			return true;
		}

		if ( ! preg_match( '/^(DROP\s+TABLE\s+IF\s+EXISTS|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|CREATE\s+VIEW|INSERT\s+INTO)\s+`([^`]+)`(?!`)\s*/i', $stmt, $m ) ) {
			return new \WP_Error( 'sql_not_allowed', __( 'The backup contains a database command that this plugin does not create. The restore was stopped for safety.', 'vsa-website-migration-tool' ) );
		}
		$suffix = substr( $m[2], strlen( $context['old_prefix'] ) );
		if ( 0 !== stripos( $m[2], $context['old_prefix'] ) || ! preg_match( self::TABLE_NAME_PATTERN, (string) $suffix ) ) {
			return new \WP_Error( 'invalid_table_name', __( 'The backup contains a database table with an invalid name.', 'vsa-website-migration-tool' ) );
		}
		$table = $context['shadow_prefix'] . $suffix;
		$body  = substr( $stmt, strlen( $m[0] ) );

		switch ( strtoupper( substr( $m[1], 0, 1 ) . substr( $m[1], -4 ) ) ) {
			case 'DISTS': // DROP TABLE IF EXISTS.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
				return $this->check_result( $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ) );

			case 'CVIEW': // CREATE VIEW.
				$cursor['views'][ $suffix ] = (string) preg_replace( '/^AS\s+/i', '', rtrim( $body, "; \n\r\t" ) );
				return true;

			case 'IINTO': // INSERT INTO.
				return $this->insert_rows( $table, $body, $context['max_bytes'] );
		}
		return $this->create_table( $table, $body, $context );
	}

	/**
	 * Turn the result of a query into true or an error.
	 *
	 * @param int|bool $result Result of $wpdb->query().
	 * @return true|\WP_Error
	 */
	private function check_result( $result ) {
		global $wpdb;
		if ( false === $result ) {
			return new \WP_Error( 'sql_exec_failed', sprintf( 'SQL import error: %s', $wpdb->last_error ) );
		}
		return true;
	}

	/**
	 * Create a temporary table from the definition stored in the backup.
	 *
	 * @param string              $table      Temporary table name.
	 * @param string              $definition Column list and table options, as returned by SHOW CREATE TABLE.
	 * @param array<string,mixed> $context    See import_statement().
	 * @return true|\WP_Error
	 */
	private function create_table( $table, $definition, array $context ) {
		global $wpdb;

		// Files of a restored table belong in the normal database folder, not at a path from the source server.
		$definition = (string) preg_replace( '/\s(?:DATA|INDEX) DIRECTORY\s*=\s*\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'/is', '', rtrim( $definition, "; \n\r\t" ) );
		if ( ! $this->is_safe_table_definition( $definition ) ) {
			return new \WP_Error( 'invalid_table_definition', sprintf( 'The definition of the database table %s in the backup is not valid.', substr( $table, strlen( $context['shadow_prefix'] ) ) ) );
		}

		// Let foreign keys point to the temporary tables.
		$definition = (string) preg_replace_callback(
			'/REFERENCES\s+`' . preg_quote( $context['old_prefix'], '/' ) . '([^`]+)`/i',
			function ( $m ) use ( $context ) {
				return 'REFERENCES `' . $context['shadow_prefix'] . $m[1] . '`';
			},
			$definition
		);

		// A foreign key name may exist only once in a database and the live table still uses it, so the database chooses one.
		$definition = (string) preg_replace( '/^(\s*)CONSTRAINT\s+`[^`]+`\s+FOREIGN\s+KEY/im', '$1FOREIGN KEY', $definition );

		// Normalize MySQL 8+ collations when restoring onto MariaDB or MySQL 5.7.
		$definition = str_ireplace(
			array( 'utf8mb4_0900_ai_ci', 'utf8mb4_0900_as_cs', 'utf8mb4_0900_as_ci', 'utf8mb4_uca1400_ai_ci' ),
			$context['collation'],
			$definition
		);

		// The table name is a placeholder. Column definitions cannot be placeholders; is_safe_table_definition() has checked them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $this->check_result( $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ', $table ) . $definition ) );
	}

	/**
	 * Check that a table definition consists of one column list and table options, and reads no other table.
	 *
	 * @param string $definition Everything after the table name.
	 * @return bool
	 */
	private function is_safe_table_definition( $definition ) {
		$bare = $this->strip_quoted( $definition );
		if ( false === $bare || ! preg_match( '/^\s*(\((?:[^()]++|(?1))*+\))(.*)$/s', $bare, $m ) ) {
			return false;
		}
		return ! preg_match( '/\bSELECT\b/i', $m[1] )
			&& ! preg_match( '/\b(?:SELECT|TABLE|LIKE|UNION|CONNECTION|DIRECTORY)\b/i', $m[2] );
	}

	/**
	 * Replace quoted names and texts of a definition with "?", so that only its SQL keywords remain.
	 *
	 * @param string $sql SQL text.
	 * @return string|false False when quotes are not balanced, a name contains a backtick, or there are comments or several statements.
	 */
	private function strip_quoted( $sql ) {
		$quoted = '\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|`[^`]++`(?!`)';
		$bare   = preg_replace_callback(
			'~' . $quoted . '|/\*!\d*+(.*?)\*/~s',
			function ( $m ) use ( $quoted ) {
				// SHOW CREATE TABLE writes newer options as /*!80016 ... */ and the server reads them as SQL.
				return isset( $m[1] ) ? ' ' . preg_replace( '~' . $quoted . '~s', ' ? ', $m[1] ) . ' ' : ' ? ';
			},
			$sql
		);
		return is_string( $bare ) && ! preg_match( '~[\'"`;#]|/\*|\*/|--~', $bare ) ? $bare : false;
	}

	/**
	 * Create the views of the backup, after the tables that they read are live.
	 *
	 * @param array<string,string> $views      SELECT statements by view name (without prefix).
	 * @param string               $old_prefix Source table prefix.
	 * @return string[] Names of views that could not be created.
	 */
	public function create_views( array $views, $old_prefix ) {
		global $wpdb;

		$skipped  = array();
		$sql_mode = $this->begin_import_session( array( 'charset' => $wpdb->charset ) );
		foreach ( $views as $suffix => $select ) {
			$view = $wpdb->prefix . $suffix;
			$bare = $this->strip_quoted( $select );
			if ( false === $bare || ! preg_match( '/^[\s(]*(?:SELECT|WITH)\b/i', $bare ) || preg_match( '/\bINTO\b/i', $bare ) || ! preg_match( self::TABLE_NAME_PATTERN, (string) $suffix ) ) {
				$skipped[] = $view;
				continue;
			}
			$select = str_replace( '`' . $old_prefix, '`' . $wpdb->prefix, $select );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'DROP VIEW IF EXISTS %i', $view ) );
			// The view name is a placeholder. The SELECT of a view cannot be one; it has been checked above.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( false === $wpdb->query( $wpdb->prepare( 'CREATE VIEW %i AS ', $view ) . $select ) ) {
				$skipped[] = $view;
			}
		}
		$this->end_import_session( $sql_mode );
		return $skipped;
	}

	/**
	 * Read the rows of an INSERT statement and store them with prepared queries.
	 *
	 * Rows are sent in batches, so that imports succeed even when max_allowed_packet is as small as 1 MB.
	 *
	 * @param string $table     Temporary table name.
	 * @param string $body      Everything after the table name: column list, VALUES and rows.
	 * @param int    $max_bytes Safe size of one query.
	 * @return true|\WP_Error
	 */
	private function insert_rows( $table, $body, $max_bytes ) {
		$malformed = new \WP_Error( 'sql_not_allowed', __( 'The backup contains database rows that cannot be read. The restore was stopped for safety.', 'vsa-website-migration-tool' ) );

		if ( ! preg_match( '/^\(((?:\s*+`[^`]++`\s*+,?)++)\)\s*VALUES\s*/i', $body, $m ) ) {
			return $malformed;
		}
		preg_match_all( '/`([^`]+)`/', $m[1], $names );
		$columns = $names[1];
		$last    = count( $columns ) - 1;
		$length  = strlen( $body );
		$pos     = strlen( $m[0] );
		$rows    = array();
		$values  = array();
		$bytes   = 0;

		while ( true ) {
			$pos += strspn( $body, " ,\r\n\t", $pos );
			if ( $pos >= $length || ';' === $body[ $pos ] ) {
				break;
			}
			if ( '(' !== $body[ $pos ] ) {
				return $malformed;
			}
			$row_start = $pos++;
			$row       = array();
			$row_args  = array();

			for ( $i = 0; $i <= $last; $i++ ) {
				$value = $this->read_value( $body, $pos );
				if ( ! $value ) {
					return $malformed;
				}
				$row[] = $value[0];
				if ( isset( $value[1] ) ) {
					$row_args[] = $value[1];
				}
				$pos += strspn( $body, " \r\n\t", $pos );
				if ( $pos >= $length || ( $i === $last ? ')' : ',' ) !== $body[ $pos ] ) {
					return $malformed;
				}
				++$pos;
			}

			// The query needs about as many bytes as the row has in the file, plus UNHEX() around binary values.
			$row_bytes = $pos - $row_start + 10 * count( $columns );
			if ( $rows && $bytes + $row_bytes > $max_bytes ) {
				$res = $this->insert_batch( $table, $columns, $rows, $values );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$rows   = array();
				$values = array();
				$bytes  = 0;
			}
			$rows[] = '(' . implode( ', ', $row ) . ')';
			array_push( $values, ...$row_args );
			$bytes += $row_bytes;
		}

		return $rows ? $this->insert_batch( $table, $columns, $rows, $values ) : true;
	}

	/**
	 * Store one batch of rows.
	 *
	 * @param string   $table   Temporary table name.
	 * @param string[] $columns Column names.
	 * @param string[] $rows    Row templates that hold only NULL, %s and UNHEX(%s).
	 * @param string[] $values  Values for the placeholders in $rows.
	 * @return true|\WP_Error
	 */
	private function insert_batch( $table, array $columns, array $rows, array $values ) {
		global $wpdb;

		$column_placeholders = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
		$row_placeholders    = implode( ', ', $rows );
		$args                = array_merge( array( $table ), $columns, $values );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Both variables hold only placeholders.
		return $this->check_result( $wpdb->query( $wpdb->prepare( "INSERT INTO %i ({$column_placeholders}) VALUES {$row_placeholders}", $args ) ) );
	}

	/**
	 * Read one literal value (text, number, hexadecimal or NULL) of an INSERT statement.
	 *
	 * @param string $sql SQL text.
	 * @param int    $pos Position of the value; moved behind it (by ref).
	 * @return array{0:string,1?:string}|false Placeholder and its value. False when there is no plain value.
	 */
	private function read_value( $sql, &$pos ) {
		$pos  += strspn( $sql, " \r\n\t", $pos );
		$first = isset( $sql[ $pos ] ) ? $sql[ $pos ] : '';

		if ( "'" === $first ) {
			$start = $pos + 1;
			$end   = $start;
			while ( true ) {
				$end += strcspn( $sql, "'\\", $end );
				if ( ! isset( $sql[ $end ] ) ) {
					return false;
				}
				if ( '\\' === $sql[ $end ] || ( isset( $sql[ $end + 1 ] ) && "'" === $sql[ $end + 1 ] ) ) {
					$end += 2;
					continue;
				}
				break;
			}
			$pos = $end + 1;
			return array(
				'%s',
				strtr(
					substr( $sql, $start, $end - $start ),
					array(
						'\\\\' => '\\',
						"\\'"  => "'",
						"''"   => "'",
						'\\"'  => '"',
						'\\n'  => "\n",
						'\\r'  => "\r",
						'\\t'  => "\t",
						'\\0'  => "\0",
						'\\Z'  => "\x1A",
					)
				),
			);
		}

		if ( 0 === strcasecmp( substr( $sql, $pos, 4 ), 'NULL' ) ) {
			$pos += 4;
			return array( 'NULL' );
		}

		if ( '0x' === substr( $sql, $pos, 2 ) ) {
			$digits = strspn( $sql, '0123456789abcdefABCDEF', $pos + 2 );
			$hex    = substr( $sql, $pos + 2, $digits );
			$pos   += 2 + $digits;
			return array( 'UNHEX(%s)', $hex );
		}

		if ( preg_match( '/\G-?\d++(?:\.\d++)?(?:[eE][+-]?\d++)?/', $sql, $m, 0, $pos ) ) {
			$pos += strlen( $m[0] );
			return array( '%s', $m[0] );
		}
		return false;
	}

	/**
	 * Determine best utf8mb4 collation supported by the current DB server.
	 *
	 * @return string
	 */
	private function get_supported_collation() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( "SHOW COLLATION LIKE 'utf8mb4_unicode_520_ci'" );
		if ( $exists ) {
			return 'utf8mb4_unicode_520_ci';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$fallback = $wpdb->get_var( "SHOW COLLATION LIKE 'utf8mb4_unicode_ci'" );
		return $fallback ? 'utf8mb4_unicode_ci' : 'utf8mb4_general_ci';
	}

	/**
	 * Get primary key column names for a table.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private function get_primary_keys( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$cols = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		$pks  = array();
		if ( is_array( $cols ) ) {
			foreach ( $cols as $col ) {
				if ( isset( $col['Key'] ) && 'PRI' === $col['Key'] ) {
					$pks[] = $col['Field'];
				}
			}
		}
		return $pks;
	}

	/**
	 * Give a temporary table without a primary key a numbered column, so each row can be updated on its own.
	 *
	 * @param string $table Temporary (shadow) table name.
	 * @return string[]|\WP_Error Key column names.
	 */
	private function add_row_key( $table ) {
		global $wpdb;

		// An existing AUTO_INCREMENT column already numbers the rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ) as $col ) {
			if ( stripos( (string) $col['Extra'], 'auto_increment' ) !== false ) {
				return array( $col['Field'] );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$added = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN %i BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY', $table, self::ROW_KEY ) );
		if ( false === $added ) {
			return new \WP_Error( 'row_key_failed', sprintf( 'Could not prepare table %1$s for URL replacement: %2$s', $table, $wpdb->last_error ) );
		}
		// The ALTER statement ended the open transaction.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'START TRANSACTION' );
		return array( self::ROW_KEY );
	}

	/**
	 * Remove the numbered column added by add_row_key().
	 *
	 * @param string   $table   Temporary (shadow) table name.
	 * @param string[] $pk_cols Key columns in use.
	 * @return void
	 */
	private function drop_row_key( $table, array $pk_cols ) {
		global $wpdb;
		if ( array( self::ROW_KEY ) !== $pk_cols ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $table, self::ROW_KEY ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * Get text-like column names eligible for search & replace.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private function get_text_columns( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$cols = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		$text = array();
		if ( is_array( $cols ) ) {
			foreach ( $cols as $col ) {
				$type = strtolower( (string) $col['Type'] );
				if ( preg_match( '/char|text|enum|set/i', $type ) && strpos( $type, 'blob' ) === false ) {
					$text[] = $col['Field'];
				}
			}
		}
		return $text;
	}
}
