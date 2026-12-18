<?php
/**
 * Pure-PHP Resumable WordPress Database Exporter.
 *
 * Exports schema (tables & views) and table rows via $wpdb in time-boxed
 * slices without requiring mysqldump or shell access.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Database;

use VSA\WPM\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DB_Exporter {

	/**
	 * Number of rows fetched per SELECT batch.
	 */
	const BATCH_ROWS = 250;

	/**
	 * Statement delimiter marker for reliable streaming SQL import.
	 */
	const STMT_END = "/*VSA_EOL*/\n";

	/**
	 * List all tables/views belonging to the current WordPress prefix.
	 *
	 * @param string[] $exclude_tables Optional table names to skip.
	 * @return array<int,array{name:string,type:string}>
	 */
	public function get_tables( array $exclude_tables = array() ) {
		global $wpdb;

		$like = $wpdb->esc_like( $wpdb->prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $like ), ARRAY_N );

		$tables = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$name = isset( $row[0] ) ? (string) $row[0] : '';
				$type = isset( $row[1] ) ? strtoupper( (string) $row[1] ) : 'BASE TABLE';
				if ( '' !== $name && ! in_array( $name, $exclude_tables, true ) ) {
					$tables[] = array(
						'name' => $name,
						'type' => $type,
					);
				}
			}
		}

		return $tables;
	}

	/**
	 * Execute a time-boxed database export slice, appending SQL to $sql_file.
	 *
	 * @param string              $sql_file       Destination database.sql path.
	 * @param array<string,mixed> $cursor         Export cursor (passed by reference).
	 * @param array<string,mixed> $options        Export options (exclude_tables).
	 * @param int                 $budget_sec     Time budget in seconds.
	 * @return array{done:bool,tables_total:int,tables_done:int}|\WP_Error
	 */
	public function export_slice( $sql_file, array &$cursor, array $options = array(), $budget_sec = 8 ) {
		global $wpdb;

		$start = microtime( true );

		if ( empty( $cursor['initialized'] ) ) {
			$exclude_tables = ! empty( $options['exclude_tables'] ) && is_array( $options['exclude_tables'] )
				? array_map( 'sanitize_text_field', $options['exclude_tables'] )
				: array();

			$tables = $this->get_tables( $exclude_tables );
			$cursor = array(
				'initialized' => true,
				'tables'      => $tables,
				'table_index' => 0,
				'row_offset'  => 0,
				'ddl_written' => false,
			);

			$header = "-- VSA Website Migration Tool SQL Dump\n"
				. '-- Generated: ' . gmdate( 'c' ) . "\n"
				. "-- VSA-Percent-Mode: raw\n"
				. '-- Prefix: ' . $wpdb->prefix . "\n"
				. "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";" . self::STMT_END
				. "SET FOREIGN_KEY_CHECKS = 0;" . self::STMT_END
				. "SET NAMES utf8mb4;" . self::STMT_END;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === @file_put_contents( $sql_file, $header ) ) {
				return new \WP_Error( 'db_sql_create_failed', __( 'Could not initialize database.sql dump file.', 'vsa-website-migration-tool' ) );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $sql_file, 'ab' );
		if ( ! $fp ) {
			return new \WP_Error( 'db_sql_open_failed', __( 'Could not open database.sql for writing.', 'vsa-website-migration-tool' ) );
		}

		$tables      = $cursor['tables'];
		$total       = count( $tables );
		$table_index = (int) $cursor['table_index'];

		while ( $table_index < $total ) {
			if ( ( microtime( true ) - $start ) >= $budget_sec || Compat::is_memory_low() ) {
				break;
			}

			$table_meta = $tables[ $table_index ];
			$table_name = $table_meta['name'];
			$is_view    = ( 'VIEW' === $table_meta['type'] );

			// Write DROP + CREATE statement once per table.
			if ( empty( $cursor['ddl_written'] ) ) {
				$ddl = $this->build_create_statement( $table_name, $is_view );
				if ( is_wp_error( $ddl ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $fp );
					return $ddl;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $fp, $ddl );
				$cursor['ddl_written'] = true;

				if ( $is_view ) {
					++$table_index;
					$cursor['table_index'] = $table_index;
					$cursor['row_offset']  = 0;
					$cursor['ddl_written'] = false;
					continue;
				}
			}

			// Export rows in batches of BATCH_ROWS.
			$offset        = (int) $cursor['row_offset'];
			$escaped_table = '`' . str_replace( '`', '``', $table_name ) . '`';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$escaped_table} LIMIT %d OFFSET %d", self::BATCH_ROWS, $offset ), ARRAY_A );

			if ( ! is_array( $rows ) || empty( $rows ) ) {
				++$table_index;
				$cursor['table_index'] = $table_index;
				$cursor['row_offset']  = 0;
				$cursor['ddl_written'] = false;
				continue;
			}

			$insert_sql = $this->build_insert_statement( $table_name, $rows );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $fp, $insert_sql );

			$fetched = count( $rows );
			if ( $fetched < self::BATCH_ROWS ) {
				++$table_index;
				$cursor['table_index'] = $table_index;
				$cursor['row_offset']  = 0;
				$cursor['ddl_written'] = false;
			} else {
				$cursor['row_offset'] = $offset + $fetched;
			}
		}

		$done = ( $table_index >= $total );
		if ( $done ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $fp, 'SET FOREIGN_KEY_CHECKS = 1;' . self::STMT_END );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return array(
			'done'         => $done,
			'tables_total' => $total,
			'tables_done'  => min( $table_index, $total ),
		);
	}

	/**
	 * Build DROP + CREATE SQL for a table or view.
	 *
	 * @param string $table_name Table name.
	 * @param bool   $is_view    Whether object is a SQL view.
	 * @return string|\WP_Error
	 */
	private function build_create_statement( $table_name, $is_view ) {
		global $wpdb;
		$escaped = '`' . str_replace( '`', '``', $table_name ) . '`';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row( "SHOW CREATE TABLE {$escaped}", ARRAY_N );
		if ( ! is_array( $row ) || empty( $row[1] ) ) {
			return new \WP_Error( 'show_create_failed', sprintf( 'Failed to inspect schema for table %s', $table_name ) );
		}

		$create_sql = (string) $row[1];
		if ( $is_view ) {
			// Normalize CREATE VIEW so shared hosts without SUPER privilege can import cleanly.
			$create_sql = preg_replace( '/^CREATE\s+.*?\s+VIEW\s+/i', 'CREATE VIEW ', $create_sql );
			$drop_sql   = "DROP VIEW IF EXISTS {$escaped};" . self::STMT_END;
		} else {
			$drop_sql = "DROP TABLE IF EXISTS {$escaped};" . self::STMT_END;
		}

		return $drop_sql . $create_sql . ';' . self::STMT_END;
	}

	/**
	 * Build a multi-row INSERT statement with exact SQL escaping.
	 *
	 * @param string                      $table_name Table name.
	 * @param array<int,array<string,mixed>> $rows       Rows fetched as ARRAY_A.
	 * @return string
	 */
	private function build_insert_statement( $table_name, array $rows ) {
		global $wpdb;

		$escaped_table = '`' . str_replace( '`', '``', $table_name ) . '`';
		$columns       = array_keys( $rows[0] );
		$col_list      = implode(
			', ',
			array_map(
				function ( $col ) {
					return '`' . str_replace( '`', '``', $col ) . '`';
				},
				$columns
			)
		);

		$header     = "INSERT INTO {$escaped_table} ({$col_list}) VALUES\n";
		$max_bytes  = 262144; // Keep each INSERT <= 256 KB so hosts with 1 MB max_allowed_packet import cleanly.
		$output     = '';
		$values_sql = array();
		$cur_bytes  = strlen( $header );

		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $columns as $col ) {
				$val = $row[ $col ];
				if ( null === $val ) {
					$cells[] = 'NULL';
				} elseif ( is_string( $val ) ) {
					// Detect binary blobs containing null bytes and encode as hex literal.
					if ( strpos( $val, "\0" ) !== false ) {
						$cells[] = '0x' . bin2hex( $val );
					} else {
						// Strip wpdb's internal % placeholder hash so %3A / %sitename% remain intact.
						$escaped_val = $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $val ) );
						$cells[]     = "'" . $escaped_val . "'";
					}
				} elseif ( is_int( $val ) || is_float( $val ) ) {
					$cells[] = (string) $val;
				} else {
					$escaped_val = $wpdb->remove_placeholder_escape( $wpdb->_real_escape( (string) $val ) );
					$cells[]     = "'" . $escaped_val . "'";
				}
			}
			$tuple     = '(' . implode( ', ', $cells ) . ')';
			$tuple_len = strlen( $tuple ) + 2;

			if ( ! empty( $values_sql ) && ( $cur_bytes + $tuple_len ) > $max_bytes ) {
				$output    .= $header . implode( ",\n", $values_sql ) . ';' . self::STMT_END;
				$values_sql = array();
				$cur_bytes  = strlen( $header );
			}

			$values_sql[] = $tuple;
			$cur_bytes   += $tuple_len;
		}

		if ( ! empty( $values_sql ) ) {
			$output .= $header . implode( ",\n", $values_sql ) . ';' . self::STMT_END;
		}

		return $output;
	}
}
