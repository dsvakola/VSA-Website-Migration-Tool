<?php
/**
 * Pure-PHP Streaming .vsabackup Binary Archive Reader & Verifier.
 *
 * Supports resumable offset-based reading, CRC32 integrity verification,
 * manifest extraction, and streaming large-file extraction in constant memory.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Archive;

use VSA\WPM\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VSA_Reader {

	/**
	 * Header sizes.
	 */
	const FILE_HEADER_SIZE  = 16;
	const ENTRY_HEADER_SIZE = 36;
	const STREAM_BUFFER     = 1048576;

	/**
	 * Path to .vsabackup file.
	 *
	 * @var string
	 */
	private $archive_path;

	/**
	 * Open file handle.
	 *
	 * @var resource|null
	 */
	private $fp = null;

	/**
	 * Constructor.
	 *
	 * @param string $archive_path Archive file path.
	 */
	public function __construct( $archive_path ) {
		$this->archive_path = $archive_path;
	}

	/**
	 * Destructor closes open handle.
	 */
	public function __destruct() {
		$this->close();
	}

	/**
	 * Unpack 8 big-endian bytes into an integer (32-bit & 64-bit safe).
	 *
	 * @param string $bytes 8-byte binary string.
	 * @return int
	 */
	public static function unpack_uint64( $bytes ) {
		$parts = unpack( 'N2', $bytes );
		if ( PHP_INT_SIZE >= 8 ) {
			return ( $parts[1] << 32 ) | $parts[2];
		}
		return (int) ( ( $parts[1] * 4294967296 ) + $parts[2] );
	}

	/**
	 * Open the archive and validate its 16-byte VSABAK01 magic header.
	 *
	 * @return array{flags:int,file_size:int}|\WP_Error
	 */
	public function open() {
		if ( ! is_readable( $this->archive_path ) || ! is_file( $this->archive_path ) ) {
			return new \WP_Error( 'archive_unreadable', __( 'Backup archive file not found or unreadable.', 'vsa-website-migration-tool' ) );
		}

		$file_size = (int) filesize( $this->archive_path );
		if ( $file_size < self::FILE_HEADER_SIZE ) {
			return new \WP_Error( 'archive_too_small', __( 'File is too small to be a valid .vsabackup archive.', 'vsa-website-migration-tool' ) );
		}

		if ( ! $this->fp ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$fp = @fopen( $this->archive_path, 'rb' );
			if ( ! $fp ) {
				return new \WP_Error( 'archive_open_failed', __( 'Failed to open .vsabackup archive.', 'vsa-website-migration-tool' ) );
			}
			$this->fp = $fp;
		} else {
			fseek( $this->fp, 0 );
		}

		$header = $this->read_exact( self::FILE_HEADER_SIZE );
		if ( false === $header ) {
			return new \WP_Error( 'archive_header_read_failed', __( 'Could not read .vsabackup file header.', 'vsa-website-migration-tool' ) );
		}

		$magic = substr( $header, 0, 8 );
		if ( VSA_WPM_ARCHIVE_MAGIC !== $magic ) {
			return new \WP_Error( 'invalid_magic', __( 'Invalid backup file format. Expected a .vsabackup (VSABAK01) archive.', 'vsa-website-migration-tool' ) );
		}

		$meta = unpack( 'N2', substr( $header, 8, 8 ) );
		return array(
			'flags'     => (int) $meta[1],
			'file_size' => $file_size,
		);
	}

	/**
	 * Close open file handle.
	 *
	 * @return void
	 */
	public function close() {
		if ( is_resource( $this->fp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $this->fp );
		}
		$this->fp = null;
	}

	/**
	 * Read and decode manifest.json (must be near start of archive) plus verify EOF marker exists.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function read_manifest_and_validate() {
		$info = $this->open();
		if ( is_wp_error( $info ) ) {
			return $info;
		}

		// Verify archive ends with a valid 36-byte 'E' EOF marker.
		$eof_offset = $info['file_size'] - self::ENTRY_HEADER_SIZE;
		if ( $eof_offset < self::FILE_HEADER_SIZE ) {
			return new \WP_Error( 'archive_truncated', __( 'Backup archive appears incomplete or truncated.', 'vsa-website-migration-tool' ) );
		}
		fseek( $this->fp, $eof_offset );
		$eof_raw = $this->read_exact( self::ENTRY_HEADER_SIZE );
		if ( false === $eof_raw || 'E' !== $eof_raw[0] ) {
			return new \WP_Error( 'archive_missing_eof', __( 'Backup archive is incomplete (missing end-of-archive marker).', 'vsa-website-migration-tool' ) );
		}

		$eof_header = $this->parse_entry_header( $eof_raw );

		// Read first entry at offset 16 (expected to be manifest.json).
		fseek( $this->fp, self::FILE_HEADER_SIZE );
		$entry = $this->read_next_entry_header();
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		if ( 'M' !== $entry['type'] ) {
			return new \WP_Error( 'manifest_missing', __( 'Backup archive does not start with a manifest entry.', 'vsa-website-migration-tool' ) );
		}

		$payload = $this->read_entry_payload_string( $entry );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$manifest = json_decode( $payload, true );
		if ( ! is_array( $manifest ) ) {
			return new \WP_Error( 'manifest_corrupt', __( 'Backup manifest JSON is corrupted.', 'vsa-website-migration-tool' ) );
		}

		$manifest['_archive_entries'] = $eof_header['uncompressed_size'];
		$manifest['_archive_size']    = $info['file_size'];
		return $manifest;
	}

	/**
	 * Seek to a specific byte offset and read the next entry header + path.
	 *
	 * @param int $offset Byte offset (>= 16).
	 * @return array<string,mixed>|\WP_Error
	 */
	public function read_entry_at( $offset ) {
		if ( ! $this->fp ) {
			$open = $this->open();
			if ( is_wp_error( $open ) ) {
				return $open;
			}
		}
		fseek( $this->fp, (int) $offset );
		return $this->read_next_entry_header();
	}

	/**
	 * Read the entry header and relative path at the current file cursor.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function read_next_entry_header() {
		$header_offset = ftell( $this->fp );
		$raw           = $this->read_exact( self::ENTRY_HEADER_SIZE );
		if ( false === $raw ) {
			return new \WP_Error( 'unexpected_eof', __( 'Unexpected end of .vsabackup archive.', 'vsa-website-migration-tool' ) );
		}

		$meta = $this->parse_entry_header( $raw );
		$path = '';
		if ( $meta['path_len'] > 0 ) {
			$path = $this->read_exact( $meta['path_len'] );
			if ( false === $path ) {
				return new \WP_Error( 'path_read_failed', __( 'Failed to read archived entry path.', 'vsa-website-migration-tool' ) );
			}
		}

		$payload_offset = ftell( $this->fp );
		$next_offset    = $payload_offset + $meta['stored_size'];

		return array(
			'type'              => $meta['type'],
			'flags'             => $meta['flags'],
			'path'              => $path,
			'uncompressed_size' => $meta['uncompressed_size'],
			'stored_size'       => $meta['stored_size'],
			'crc32'             => $meta['crc32'],
			'mtime'             => $meta['mtime'],
			'header_offset'     => $header_offset,
			'payload_offset'    => $payload_offset,
			'next_offset'       => $next_offset,
		);
	}

	/**
	 * Extract the current entry (cursor positioned at payload_offset) to a target file,
	 * verifying its CRC32 checksum.
	 *
	 * @param array<string,mixed> $entry       Entry descriptor from read_entry_at().
	 * @param string              $target_path Destination filesystem path.
	 * @return true|\WP_Error
	 */
	public function extract_entry_to_file( array $entry, $target_path ) {
		if ( ! $this->fp ) {
			return new \WP_Error( 'archive_not_open', __( 'Archive handle is not open.', 'vsa-website-migration-tool' ) );
		}

		$parent = dirname( $target_path );
		if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
			return new \WP_Error( 'extract_mkdir_failed', sprintf( 'Could not create directory: %s', $parent ) );
		}

		fseek( $this->fp, (int) $entry['payload_offset'] );

		// Compressed entry (small <= 4 MB).
		if ( 1 === (int) $entry['flags'] ) {
			$data = $this->read_entry_payload_string( $entry );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( strlen( $data ) !== @file_put_contents( $target_path, $data ) ) {
				return new \WP_Error( 'extract_write_failed', sprintf( 'Failed to write extracted file: %s', $entry['path'] ) );
			}
			if ( $entry['mtime'] > 0 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
				@touch( $target_path, (int) $entry['mtime'] );
			}
			return true;
		}

		// Raw entry: stream directly to disk in 1 MB chunks while verifying CRC32.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = @fopen( $target_path, 'wb' );
		if ( ! $out ) {
			return new \WP_Error( 'extract_open_failed', sprintf( 'Failed to open destination file: %s', $entry['path'] ) );
		}

		$ctx       = hash_init( 'crc32b' );
		$remaining = (int) $entry['stored_size'];

		while ( $remaining > 0 ) {
			$to_read = min( self::STREAM_BUFFER, $remaining );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$buf = fread( $this->fp, $to_read );
			if ( false === $buf || '' === $buf ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
				return new \WP_Error( 'extract_read_failed', sprintf( 'Archive read error extracting: %s', $entry['path'] ) );
			}
			hash_update( $ctx, $buf );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( strlen( $buf ) !== @fwrite( $out, $buf ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
				return new \WP_Error( 'extract_disk_write_failed', sprintf( 'Disk write error extracting: %s', $entry['path'] ) );
			}
			$remaining -= strlen( $buf );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );

		$actual_crc = unpack( 'N', hash_final( $ctx, true ) )[1];
		if ( (int) $entry['crc32'] !== (int) $actual_crc ) {
			wp_delete_file( $target_path );
			return new \WP_Error( 'crc_mismatch', sprintf( 'Checksum mismatch for %s. Archive may be corrupted.', $entry['path'] ) );
		}

		if ( $entry['mtime'] > 0 ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
			@touch( $target_path, (int) $entry['mtime'] );
		}

		return true;
	}

	/**
	 * Read and decompress (if flagged) an in-memory entry payload and verify CRC32.
	 *
	 * @param array<string,mixed> $entry Entry descriptor.
	 * @return string|\WP_Error
	 */
	public function read_entry_payload_string( array $entry ) {
		fseek( $this->fp, (int) $entry['payload_offset'] );
		$stored = (int) $entry['stored_size'];
		$raw    = ( $stored > 0 ) ? $this->read_exact( $stored ) : '';

		if ( false === $raw ) {
			return new \WP_Error( 'payload_read_failed', sprintf( 'Failed to read payload for: %s', $entry['path'] ) );
		}

		if ( 1 === (int) $entry['flags'] ) {
			if ( ! Compat::supports_zlib() ) {
				return new \WP_Error( 'zlib_missing', __( 'This backup uses zlib compression, but PHP zlib/gzinflate is unavailable on this server.', 'vsa-website-migration-tool' ) );
			}
			$uncompressed = @gzinflate( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $uncompressed ) {
				return new \WP_Error( 'decompress_failed', sprintf( 'Failed to decompress entry: %s', $entry['path'] ) );
			}
			$data = $uncompressed;
		} else {
			$data = $raw;
		}

		$actual_crc = unpack( 'N', hash( 'crc32b', $data, true ) )[1];
		if ( (int) $entry['crc32'] !== (int) $actual_crc ) {
			return new \WP_Error( 'crc_mismatch', sprintf( 'Checksum mismatch for %s.', $entry['path'] ) );
		}

		return $data;
	}

	/**
	 * Parse a 36-byte raw entry header.
	 *
	 * @param string $raw 36-byte string.
	 * @return array<string,mixed>
	 */
	private function parse_entry_header( $raw ) {
		$flags_and_path = unpack( 'Cflags/npath_len', substr( $raw, 1, 3 ) );
		$crc            = unpack( 'N', substr( $raw, 20, 4 ) )[1];

		return array(
			'type'              => $raw[0],
			'flags'             => (int) $flags_and_path['flags'],
			'path_len'          => (int) $flags_and_path['path_len'],
			'uncompressed_size' => self::unpack_uint64( substr( $raw, 4, 8 ) ),
			'stored_size'       => self::unpack_uint64( substr( $raw, 12, 8 ) ),
			'crc32'             => (int) $crc,
			'mtime'             => self::unpack_uint64( substr( $raw, 24, 8 ) ),
		);
	}

	/**
	 * Read an exact byte count from the open archive handle.
	 *
	 * @param int $length Byte count.
	 * @return string|false
	 */
	private function read_exact( $length ) {
		if ( 0 === $length ) {
			return '';
		}
		$buf = '';
		while ( strlen( $buf ) < $length ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread( $this->fp, $length - strlen( $buf ) );
			if ( false === $chunk || '' === $chunk ) {
				return false;
			}
			$buf .= $chunk;
		}
		return $buf;
	}
}
