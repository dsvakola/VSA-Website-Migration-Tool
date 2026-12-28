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
	 * Row order columns already looked up, by table name.
	 *
	 * @var array<string,array{columns:string[],is_integer:bool,is_unsigned:bool}>
	 */
	private $row_keys = array();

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
				'last_key'    => null,
				'sql_size'    => 0,
			);

			$header = "-- VSA Website Migration Tool SQL Dump\n"
				. '-- Generated: ' . gmdate( 'c' ) . "\n"
				. "-- VSA-Percent-Mode: raw\n"
				. '-- Prefix: ' . $wpdb->prefix . "\n"
				. ( preg_match( '/^[a-z0-9]+$/', (string) $wpdb->charset ) ? '-- Charset: ' . $wpdb->charset . "\n" : '' )
				. "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";" . self::STMT_END
				. "SET FOREIGN_KEY_CHECKS = 0;" . self::STMT_END
				. "SET NAMES utf8mb4;" . self::STMT_END;

			if ( strlen( $header ) !== @file_put_contents( $sql_file, $header ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return new \WP_Error( 'db_sql_create_failed', __( 'Could not initialize database.sql dump file.', 'vsa-website-migration-tool' ) );
			}
			$cursor['sql_size'] = strlen( $header );
		}

		$fp = Compat::open_at( $sql_file, (int) $cursor['sql_size'] );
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
				if ( ! $this->write_sql( $fp, $ddl ) ) {
					return $this->write_error( $fp );
				}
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
			$offset   = (int) $cursor['row_offset'];
			$key      = $this->get_row_key( $table_name );
			$last_key = (string) $cursor['last_key'];

			if ( $key['is_integer'] ) {
				// Reading by key position is unaffected by rows that are added or deleted during the backup.
				$id = $key['columns'][0];
				if ( '' === $last_key ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i LIMIT %d', $table_name, $id, self::BATCH_ROWS ), ARRAY_A );
				} elseif ( $key['is_unsigned'] ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > CAST(%s AS UNSIGNED) ORDER BY %i LIMIT %d', $table_name, $id, $last_key, $id, self::BATCH_ROWS ), ARRAY_A );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > CAST(%s AS SIGNED) ORDER BY %i LIMIT %d', $table_name, $id, $last_key, $id, self::BATCH_ROWS ), ARRAY_A );
				}
			} else {
				$order = implode( ', ', array_fill( 0, count( $key['columns'] ), '%i' ) );
				$args  = array_merge( array( $table_name ), $key['columns'], array( self::BATCH_ROWS, $offset ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $order holds only %i placeholders, and $args has one value for each placeholder.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY {$order} LIMIT %d OFFSET %d", $args ), ARRAY_A );
			}

			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new \WP_Error( 'db_read_failed', sprintf( 'Could not read table %1$s: %2$s', $table_name, $wpdb->last_error ) );
			}

			if ( ! empty( $rows ) && ! $this->write_sql( $fp, $this->build_insert_statement( $table_name, $rows ) ) ) {
				return $this->write_error( $fp );
			}

			$fetched = count( $rows );
			if ( $fetched < self::BATCH_ROWS ) {
				++$table_index;
				$cursor['table_index'] = $table_index;
				$cursor['row_offset']  = 0;
				$cursor['last_key']    = null;
				$cursor['ddl_written'] = false;
			} else {
				$cursor['row_offset'] = $offset + $fetched;
				$cursor['last_key']   = $key['is_integer'] ? (string) $rows[ $fetched - 1 ][ $key['columns'][0] ] : null;
			}
		}

		$done = ( $table_index >= $total );
		if ( $done && ! $this->write_sql( $fp, 'SET FOREIGN_KEY_CHECKS = 1;' . self::STMT_END ) ) {
			return $this->write_error( $fp );
		}

		$cursor['sql_size'] = (int) ftell( $fp );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return array(
			'done'         => $done,
			'tables_total' => $total,
			'tables_done'  => min( $table_index, $total ),
		);
	}

	/**
	 * Write SQL text completely or report failure (for example when the disk is full).
	 *
	 * @param resource $fp  Open dump file.
	 * @param string   $sql SQL text.
	 * @return bool
	 */
	private function write_sql( $fp, $sql ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		return strlen( $sql ) === @fwrite( $fp, $sql ) && fflush( $fp );
	}

	/**
	 * Close the dump and return the matching error.
	 *
	 * @param resource $fp Open dump file.
	 * @return \WP_Error
	 */
	private function write_error( $fp ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );
		return new \WP_Error( 'db_sql_write_failed', __( 'Could not write the database dump. The server disk may be full.', 'vsa-website-migration-tool' ) );
	}

	/**
	 * Quote a table or column name.
	 *
	 * @param string $name Identifier.
	 * @return string
	 */
	private function quote_identifier( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Find the columns that give the rows of a table a fixed order.
	 *
	 * Uses the primary key, or every column when the table has none.
	 *
	 * @param string $table_name Table name.
	 * @return array{columns:string[],is_integer:bool,is_unsigned:bool}
	 */
	private function get_row_key( $table_name ) {
		global $wpdb;

		if ( isset( $this->row_keys[ $table_name ] ) ) {
			return $this->row_keys[ $table_name ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table_name ), ARRAY_A );
		$primary = array();
		$all     = array();
		$type    = '';
		foreach ( (array) $columns as $column ) {
			$all[] = $column['Field'];
			if ( 'PRI' === $column['Key'] ) {
				$primary[] = $column['Field'];
				$type      = strtolower( (string) $column['Type'] );
			}
		}

		$key = array(
			'columns'     => $primary ? $primary : $all,
			'is_integer'  => 1 === count( $primary ) && preg_match( '/^(?:tiny|small|medium|big)?int/', $type ),
			'is_unsigned' => strpos( $type, 'unsigned' ) !== false,
		);

		$this->row_keys[ $table_name ] = $key;
		return $key;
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
		$escaped = $this->quote_identifier( $table_name );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table_name ), ARRAY_N );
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

		$escaped_table = $this->quote_identifier( $table_name );
		$columns       = array_keys( $rows[0] );
		$col_list      = implode( ', ', array_map( array( $this, 'quote_identifier' ), $columns ) );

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
					// Detect binary data (null bytes or invalid UTF-8) and encode as hex literal.
					if ( strpos( $val, "\0" ) !== false || ! preg_match( '//u', $val ) ) {
						$cells[] = '0x' . bin2hex( $val );
					} else {
						// Strip wpdb's internal % placeholder hash so %3A / %sitename% remain intact.
						$escaped_val = $wpdb->remove_placeholder_escape( esc_sql( $val ) );
						$cells[]     = "'" . $escaped_val . "'";
					}
				} elseif ( is_int( $val ) || is_float( $val ) ) {
					$cells[] = (string) $val;
				} else {
					$escaped_val = $wpdb->remove_placeholder_escape( esc_sql( (string) $val ) );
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
