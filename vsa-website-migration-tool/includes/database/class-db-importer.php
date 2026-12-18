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
			$hdr_sample    = $hdr_fp ? fread( $hdr_fp, 512 ) : '';
			if ( $hdr_fp ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $hdr_fp );
			}
			$needs_pct_fix = ( strpos( (string) $hdr_sample, '-- VSA-Percent-Mode: raw' ) === false );

			$cursor = array(
				'initialized'   => true,
				'offset'        => 0,
				'bytes_total'   => $total_size,
				'tables'        => array(),
				'needs_pct_fix' => $needs_pct_fix,
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $sql_file, 'rb' );
		if ( ! $fp ) {
			return new \WP_Error( 'sql_open_failed', __( 'Could not open database.sql for import.', 'vsa-website-migration-tool' ) );
		}

		fseek( $fp, (int) $cursor['offset'] );

		// Ensure foreign key checks stay off during this session.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

		$target_collation = $this->get_supported_collation();
		$safe_packet      = $this->get_safe_packet_limit();
		$delimiter        = DB_Exporter::STMT_END;
		$buffer           = '';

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

				$cursor['offset'] += strlen( $stmt ) + strlen( $delimiter );

				$stmt = trim( $stmt );
				if ( '' === $stmt || strpos( $stmt, '--' ) === 0 ) {
					continue;
				}

				// Strip leading SQL comment lines inside a chunk.
				$stmt = preg_replace( '/^(?:--[^\n]*\n)+/', '', $stmt );
				$stmt = trim( (string) $stmt );
				if ( '' === $stmt ) {
					continue;
				}

				$rewritten = $this->rewrite_statement( $stmt, $old_prefix, $shadow_prefix, $target_collation, $cursor['tables'], ! empty( $cursor['needs_pct_fix'] ) );
				if ( '' === $rewritten ) {
					continue;
				}

				$res = $this->execute_statement_with_packet_split( $rewritten, $safe_packet );
				if ( is_wp_error( $res ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $fp );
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
			$rewritten         = $this->rewrite_statement( trim( $buffer ), $old_prefix, $shadow_prefix, $target_collation, $cursor['tables'], ! empty( $cursor['needs_pct_fix'] ) );
			if ( '' !== $rewritten ) {
				$res = $this->execute_statement_with_packet_split( $rewritten, $safe_packet );
				if ( is_wp_error( $res ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $fp );
					return $res;
				}
			}
			$done = true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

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
	 * @return array{done:bool,tables_done:int,tables_total:int}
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

		while ( $cursor['table_index'] < $total ) {
			if ( ( microtime( true ) - $start ) >= $budget_sec || Compat::is_memory_low() ) {
				break;
			}

			$table         = $tables[ $cursor['table_index'] ];
			$escaped_table = '`' . str_replace( '`', '``', $table ) . '`';
			$pk_cols       = $this->get_primary_keys( $table );
			$text_cols     = $this->get_text_columns( $table );

			if ( empty( $pk_cols ) || empty( $text_cols ) ) {
				++$cursor['table_index'];
				$cursor['row_offset'] = 0;
				continue;
			}

			$offset = (int) $cursor['row_offset'];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$escaped_table} LIMIT %d OFFSET %d", self::SR_BATCH_ROWS, $offset ), ARRAY_A );

			if ( ! is_array( $rows ) || empty( $rows ) ) {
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
				++$cursor['table_index'];
				$cursor['row_offset'] = 0;
			} else {
				$cursor['row_offset'] = $offset + $fetched;
			}
		}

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

		// Preserve current target site's VSA settings and Google Drive OAuth tokens.
		$preserved_settings = get_option( 'vsa_wpm_settings', null );
		$preserved_oauth    = get_option( 'vsa_wpm_gdrive_auth', null );

		// Fix user_roles option name if prefix changed!
		$shadow_options = $shadow_prefix . 'options';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_options = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $shadow_options ) );
		if ( $has_options ) {
			// Ensure user_roles row matches new prefix if needed.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$old_role_row = $wpdb->get_row( "SELECT option_name, option_value FROM `{$shadow_options}` WHERE option_name LIKE '%\\_user\\_roles' LIMIT 1", ARRAY_A );
			if ( is_array( $old_role_row ) && $old_role_row['option_name'] !== $live_prefix . 'user_roles' ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$shadow_options,
					array( 'option_name' => $live_prefix . 'user_roles' ),
					array( 'option_name' => $old_role_row['option_name'] )
				);
			}
		}

		// Fix prefix-based usermeta keys (capabilities, user_level, user-settings, etc.) when prefix changed.
		if ( '' !== $old_prefix && $old_prefix !== $live_prefix ) {
			$shadow_usermeta = $shadow_prefix . 'usermeta';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$has_usermeta = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $shadow_usermeta ) );
			if ( $has_usermeta ) {
				$old_like = $wpdb->esc_like( $old_prefix ) . '%';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						"UPDATE `{$shadow_usermeta}` SET meta_key = CONCAT(%s, SUBSTRING(meta_key, CHAR_LENGTH(%s) + 1)) WHERE meta_key LIKE %s",
						$live_prefix,
						$old_prefix,
						$old_like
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

		$archive_prefix = 'vsaold_' . substr( md5( $shadow_prefix ), 0, 6 ) . '_';
		$rename_pairs   = array();
		$views_to_drop  = array();
		$old_to_drop    = array();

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
			$shadow_name = $sr[0];
			$suffix      = substr( $shadow_name, strlen( $shadow_prefix ) );
			$target_name = $live_prefix . $suffix;

			if ( isset( $existing_live[ $target_name ] ) ) {
				if ( 'VIEW' === $existing_live[ $target_name ] ) {
					$views_to_drop[] = $target_name;
				} else {
					$old_name       = $archive_prefix . $suffix;
					$rename_pairs[] = "`{$target_name}` TO `{$old_name}`";
					$old_to_drop[]  = $old_name;
				}
			}

			$rename_pairs[] = "`{$shadow_name}` TO `{$target_name}`";
		}

		foreach ( $views_to_drop as $view ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( "DROP VIEW IF EXISTS `{$view}`" );
		}

		if ( ! empty( $rename_pairs ) ) {
			$rename_sql = 'RENAME TABLE ' . implode( ', ', $rename_pairs );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$ok = $wpdb->query( $rename_sql );
			if ( false === $ok ) {
				return new \WP_Error( 'atomic_swap_failed', sprintf( 'Database swap failed: %s', $wpdb->last_error ) );
			}
		}

		// Clean up old replaced tables.
		foreach ( $old_to_drop as $drop_tbl ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( "DROP TABLE IF EXISTS `{$drop_tbl}`" );
		}

		// Flush object cache BEFORE restoring preserved options so update_option() never short-circuits on stale cache.
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}

		// Restore target site's VSA Website Migration Tool settings & GDrive credentials + clear rewrite rules for regeneration.
		if ( null !== $preserved_settings ) {
			update_option( 'vsa_wpm_settings', $preserved_settings, false );
		}
		if ( null !== $preserved_oauth ) {
			update_option( 'vsa_wpm_gdrive_auth', $preserved_oauth, false );
		}
		delete_option( 'vsa_wpm_maintenance_lock' );
		update_option( 'rewrite_rules', '' );

		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}

		return true;
	}

	/**
	 * Drop any leftover shadow tables if a restore job fails or is cancelled.
	 *
	 * @param string $shadow_prefix Shadow table prefix.
	 * @return void
	 */
	public function cleanup_shadow_tables( $shadow_prefix ) {
		global $wpdb;
		$like = $wpdb->esc_like( $shadow_prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $like ), ARRAY_N );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$name = '`' . str_replace( '`', '``', $row[0] ) . '`';
				if ( isset( $row[1] ) && 'VIEW' === strtoupper( $row[1] ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
					$wpdb->query( "DROP VIEW IF EXISTS {$name}" );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
					$wpdb->query( "DROP TABLE IF EXISTS {$name}" );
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
	 * Execute a SQL statement, automatically splitting oversized multi-row INSERTs
	 * so imports succeed even when max_allowed_packet is as small as 1 MB.
	 *
	 * @param string $sql        Rewritten SQL statement.
	 * @param int    $safe_limit Safe byte budget per query.
	 * @return true|\WP_Error
	 */
	private function execute_statement_with_packet_split( $sql, $safe_limit ) {
		global $wpdb;

		if ( strlen( $sql ) <= $safe_limit ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$res = $wpdb->query( $sql );
			if ( false === $res && ! empty( $wpdb->last_error ) ) {
				return new \WP_Error( 'sql_exec_failed', sprintf( 'SQL import error: %s', $wpdb->last_error ) );
			}
			return true;
		}

		// Split multi-row INSERT INTO ... VALUES (...), (...); into smaller batches.
		if ( ! preg_match( '/^(INSERT\s+(?:IGNORE\s+)?INTO\s+`[^`]+`\s*(?:\([^)]*\)\s*)?VALUES\s*)(.+);$/is', $sql, $m ) ) {
			// Non-INSERT statement; execute directly and report if server packet limit is still exceeded.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$res = $wpdb->query( $sql );
			if ( false === $res && ! empty( $wpdb->last_error ) ) {
				return new \WP_Error( 'sql_exec_failed', sprintf( 'SQL import error: %s', $wpdb->last_error ) );
			}
			return true;
		}

		$prefix     = $m[1];
		$body       = $m[2];
		$prefix_len = strlen( $prefix );
		$tuples     = $this->split_insert_tuples( $body );

		if ( count( $tuples ) <= 1 ) {
			// Single row itself exceeds server max_allowed_packet; attempt direct run.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$res = $wpdb->query( $sql );
			if ( false === $res && ! empty( $wpdb->last_error ) ) {
				return new \WP_Error( 'sql_exec_failed', sprintf( 'SQL import error (single row %s): %s', size_format( strlen( $sql ) ), $wpdb->last_error ) );
			}
			return true;
		}

		$batch     = array();
		$batch_len = $prefix_len + 2;

		foreach ( $tuples as $tuple ) {
			$t_len = strlen( $tuple ) + 2;
			if ( ! empty( $batch ) && ( $batch_len + $t_len ) > $safe_limit ) {
				$chunk_sql = $prefix . implode( ",\n", $batch ) . ';';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$res = $wpdb->query( $chunk_sql );
				if ( false === $res && ! empty( $wpdb->last_error ) ) {
					return new \WP_Error( 'sql_exec_failed', sprintf( 'SQL import error: %s', $wpdb->last_error ) );
				}
				$batch     = array();
				$batch_len = $prefix_len + 2;
			}
			$batch[]    = $tuple;
			$batch_len += $t_len;
		}

		if ( ! empty( $batch ) ) {
			$chunk_sql = $prefix . implode( ",\n", $batch ) . ';';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$res = $wpdb->query( $chunk_sql );
			if ( false === $res && ! empty( $wpdb->last_error ) ) {
				return new \WP_Error( 'sql_exec_failed', sprintf( 'SQL import error: %s', $wpdb->last_error ) );
			}
		}

		return true;
	}

	/**
	 * Parse top-level (...) value tuples inside an INSERT VALUES clause while
	 * respecting SQL single-quoted strings and escape sequences.
	 *
	 * @param string $body VALUES body without trailing semicolon.
	 * @return string[]
	 */
	private function split_insert_tuples( $body ) {
		$tuples   = array();
		$len      = strlen( $body );
		$depth    = 0;
		$in_quote = false;
		$start    = -1;

		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $body[ $i ];

			if ( $in_quote ) {
				if ( '\\' === $ch ) {
					++$i;
					continue;
				}
				if ( "'" === $ch ) {
					if ( ( $i + 1 ) < $len && "'" === $body[ $i + 1 ] ) {
						++$i;
						continue;
					}
					$in_quote = false;
				}
				continue;
			}

			if ( "'" === $ch ) {
				$in_quote = true;
			} elseif ( '(' === $ch ) {
				if ( 0 === $depth ) {
					$start = $i;
				}
				++$depth;
			} elseif ( ')' === $ch ) {
				--$depth;
				if ( 0 === $depth && $start >= 0 ) {
					$tuples[] = substr( $body, $start, $i - $start + 1 );
					$start    = -1;
				}
			}
		}

		return $tuples;
	}

	/**
	 * Rewrite table prefixes and normalize collations for cross-DB compatibility.
	 *
	 * @param string   $stmt             SQL statement.
	 * @param string   $old_prefix       Source prefix.
	 * @param string   $shadow_prefix    Shadow prefix.
	 * @param string   $target_collation Fallback collation supported by current DB.
	 * @param string[] $tracked_tables   Tracked table names (by ref).
	 * @param bool     $restore_percent  Whether to restore legacy wpdb placeholder hashes back to %.
	 * @return string
	 */
	private function rewrite_statement( $stmt, $old_prefix, $shadow_prefix, $target_collation, array &$tracked_tables, $restore_percent = false ) {
		if ( $restore_percent && strpos( $stmt, '{' ) !== false ) {
			$stmt = (string) preg_replace( '/\{[0-9a-f]{64}\}/', '%', $stmt );
		}
		// Replace backtick-quoted table names matching old prefix in DDL/DML headers.
		$quoted_old = preg_quote( $old_prefix, '/' );

		$stmt = preg_replace_callback(
			'/^(DROP\s+(?:TABLE|VIEW)\s+IF\s+EXISTS\s+|CREATE\s+(?:TABLE(?:\s+IF\s+NOT\s+EXISTS)?|(?:.*?\s+)?VIEW)\s+|INSERT\s+(?:IGNORE\s+)?INTO\s+)`' . $quoted_old . '([^`]+)`/i',
			function ( $m ) use ( $shadow_prefix, &$tracked_tables ) {
				$new_name = $shadow_prefix . $m[2];
				if ( ! in_array( $new_name, $tracked_tables, true ) ) {
					$tracked_tables[] = $new_name;
				}
				return $m[1] . '`' . $new_name . '`';
			},
			$stmt
		);

		// Also rewrite constraint REFERENCES `old_prefix...` in CREATE TABLE if present.
		$stmt = preg_replace( '/REFERENCES\s+`' . $quoted_old . '([^`]+)`/i', 'REFERENCES `' . $shadow_prefix . '$1`', (string) $stmt );

		// Normalize MySQL 8+ collations when restoring onto MariaDB or MySQL 5.7.
		if ( preg_match( '/^CREATE\s+TABLE/i', $stmt ) ) {
			$unsupported = array(
				'utf8mb4_0900_ai_ci',
				'utf8mb4_0900_as_cs',
				'utf8mb4_0900_as_ci',
				'utf8mb4_uca1400_ai_ci',
			);
			$stmt = str_ireplace( $unsupported, $target_collation, $stmt );
		}

		return $stmt;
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
		$escaped = '`' . str_replace( '`', '``', $table ) . '`';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$cols = $wpdb->get_results( "SHOW COLUMNS FROM {$escaped}", ARRAY_A );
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
	 * Get text-like column names eligible for search & replace.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private function get_text_columns( $table ) {
		global $wpdb;
		$escaped = '`' . str_replace( '`', '``', $table ) . '`';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$cols = $wpdb->get_results( "SHOW COLUMNS FROM {$escaped}", ARRAY_A );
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
