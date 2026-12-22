<?php
/**
 * Pure-PHP Streaming .vsabackup Binary Archive Writer.
 *
 * Implements the append-only, resumable VSABAK01 container format using
 * 32-bit-safe uint64 packing (N2) so it works across all PHP builds without
 * ZipArchive or shell commands.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Archive;

use VSA\WPM\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VSA_Writer {

	/**
	 * Stream buffer size for copying large files (1 MB).
	 */
	const STREAM_BUFFER = 1048576;

	/**
	 * Maximum file size eligible for in-memory gzdeflate compression (4 MB).
	 */
	const COMPRESS_THRESHOLD = 4194304;

	/**
	 * Archive file path.
	 *
	 * @var string
	 */
	private $archive_path;

	/**
	 * Whether zlib compression is enabled.
	 *
	 * @var bool
	 */
	private $use_compression;

	/**
	 * Open file handle.
	 *
	 * @var resource|null
	 */
	private $fp = null;

	/**
	 * Constructor.
	 *
	 * @param string $archive_path    Target .vsabackup file path.
	 * @param bool   $use_compression Enable gzdeflate compression when available.
	 */
	public function __construct( $archive_path, $use_compression = true ) {
		$this->archive_path    = $archive_path;
		$this->use_compression = $use_compression && Compat::supports_zlib();
	}

	/**
	 * Destructor ensures file handle is closed.
	 */
	public function __destruct() {
		$this->close();
	}

	/**
	 * Pack an unsigned integer into 8 big-endian bytes (32-bit & 64-bit PHP safe).
	 *
	 * @param int|float $value Non-negative integer value.
	 * @return string 8-byte binary string.
	 */
	public static function pack_uint64( $value ) {
		$val  = max( 0, (int) $value );
		$high = ( PHP_INT_SIZE >= 8 ) ? ( ( $val >> 32 ) & 0xFFFFFFFF ) : 0;
		$low  = $val & 0xFFFFFFFF;
		return pack( 'N2', $high, $low );
	}

	/**
	 * Initialize a brand-new .vsabackup file with the 16-byte VSABAK01 header.
	 *
	 * @return true|\WP_Error
	 */
	public function create() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $this->archive_path, 'wb' );
		if ( ! $fp ) {
			return new \WP_Error( 'archive_create_failed', __( 'Could not create .vsabackup archive file.', 'vsa-website-migration-tool' ) );
		}

		$flags  = $this->use_compression ? 1 : 0;
		$header = VSA_WPM_ARCHIVE_MAGIC . pack( 'N2', $flags, 0 );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$written = fwrite( $fp, $header );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		if ( 16 !== $written ) {
			return new \WP_Error( 'archive_header_failed', __( 'Failed to write .vsabackup header.', 'vsa-website-migration-tool' ) );
		}

		return true;
	}

	/**
	 * Open an existing .vsabackup file for appending entries.
	 *
	 * @param int|null $size Confirmed archive length; anything after it is discarded. Null keeps the whole file.
	 * @return true|\WP_Error
	 */
	public function open_for_append( $size = null ) {
		if ( $this->fp ) {
			return true;
		}
		if ( ! file_exists( $this->archive_path ) ) {
			return new \WP_Error( 'archive_missing', __( 'Archive file does not exist for appending.', 'vsa-website-migration-tool' ) );
		}
		if ( null === $size ) {
			clearstatcache( true, $this->archive_path );
			$size = (int) filesize( $this->archive_path );
		}
		$fp = Compat::open_at( $this->archive_path, $size );
		if ( ! $fp ) {
			return new \WP_Error( 'archive_open_failed', __( 'Could not open .vsabackup archive for appending.', 'vsa-website-migration-tool' ) );
		}
		$this->fp = $fp;
		return true;
	}

	/**
	 * Current archive length in bytes (while open for appending).
	 *
	 * @return int
	 */
	public function get_size() {
		return is_resource( $this->fp ) ? (int) ftell( $this->fp ) : 0;
	}

	/**
	 * Cut the open archive back to an earlier length, removing an incomplete entry.
	 *
	 * @param int $size Length in bytes.
	 * @return bool
	 */
	public function truncate( $size ) {
		return is_resource( $this->fp ) && fflush( $this->fp ) && ftruncate( $this->fp, $size ) && 0 === fseek( $this->fp, $size );
	}

	/**
	 * Whether an add_file() error only concerns the source file, so that the backup may skip it.
	 *
	 * @param \WP_Error $error Error returned by add_file().
	 * @return bool
	 */
	public static function is_source_error( $error ) {
		return in_array( $error->get_error_code(), array( 'source_unreadable', 'source_read_failed', 'source_open_failed', 'source_stream_failed' ), true );
	}

	/**
	 * Close the open archive file handle.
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
	 * Write an in-memory string payload (e.g. manifest.json) as an entry.
	 *
	 * @param string $type          Single-char entry type ('M', 'D', 'F').
	 * @param string $relative_path Normalized archive path.
	 * @param string $data          Raw payload bytes.
	 * @param int    $mtime         Unix modified timestamp.
	 * @return int|\WP_Error Stored payload size on success.
	 */
	public function add_from_string( $type, $relative_path, $data, $mtime = 0 ) {
		$open = $this->open_for_append();
		if ( is_wp_error( $open ) ) {
			return $open;
		}

		$relative_path     = ltrim( Compat::normalize_path( $relative_path ), '/' );
		$uncompressed_size = strlen( $data );
		$crc_bin           = hash( 'crc32b', $data, true );
		$crc               = unpack( 'N', $crc_bin )[1];
		$mtime             = $mtime > 0 ? $mtime : time();

		$entry_flags = 0;
		$payload     = $data;

		if ( $this->use_compression && $uncompressed_size > 64 && $uncompressed_size <= self::COMPRESS_THRESHOLD ) {
			$compressed = @gzdeflate( $data, 6 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $compressed && strlen( $compressed ) < $uncompressed_size ) {
				$payload     = $compressed;
				$entry_flags = 1;
			}
		}

		$stored_size = strlen( $payload );
		$header      = $this->build_entry_header( $type, $entry_flags, $relative_path, $uncompressed_size, $stored_size, $crc, $mtime );

		if ( ! $this->write_all( $header . $relative_path . $payload ) ) {
			return new \WP_Error( 'archive_write_failed', __( 'Could not write to the backup archive. The server disk may be full.', 'vsa-website-migration-tool' ) );
		}

		return $stored_size;
	}

	/**
	 * Add a filesystem file into the archive using streaming I/O for large files.
	 *
	 * @param string $type          Single-char entry type ('D' or 'F').
	 * @param string $source_path   Absolute filesystem path.
	 * @param string $relative_path Normalized archive relative path.
	 * @return int|\WP_Error Bytes written (stored size) on success.
	 */
	public function add_file( $type, $source_path, $relative_path ) {
		if ( ! is_readable( $source_path ) || ! is_file( $source_path ) ) {
			return new \WP_Error( 'source_unreadable', sprintf( 'Source file unreadable: %s', $relative_path ) );
		}

		$size  = (int) filesize( $source_path );
		$mtime = (int) filemtime( $source_path );

		// Small files can be read directly and compressed efficiently.
		if ( $size <= self::COMPRESS_THRESHOLD ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$data = @file_get_contents( $source_path );
			if ( false === $data ) {
				return new \WP_Error( 'source_read_failed', sprintf( 'Failed to read file: %s', $relative_path ) );
			}
			return $this->add_from_string( $type, $relative_path, $data, $mtime );
		}

		// Large files (> 4 MB) are streamed raw in 1 MB chunks to keep RAM O(1).
		$open = $this->open_for_append();
		if ( is_wp_error( $open ) ) {
			return $open;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$src = @fopen( $source_path, 'rb' );
		if ( ! $src ) {
			return new \WP_Error( 'source_open_failed', sprintf( 'Could not open file for streaming: %s', $relative_path ) );
		}

		$relative_path = ltrim( Compat::normalize_path( $relative_path ), '/' );
		$entry_start   = $this->get_size();
		$ctx           = hash_init( 'crc32b' );
		$copied        = 0;

		// The size and checksum are filled in afterwards, so a file that changes while it is read stays consistent.
		$ok = $this->write_all( $this->build_entry_header( $type, 0, $relative_path, 0, 0, 0, $mtime ) . $relative_path );

		while ( $ok && $copied < $size && ! feof( $src ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread( $src, min( self::STREAM_BUFFER, $size - $copied ) );
			if ( false === $chunk ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $src );
				return new \WP_Error( 'source_stream_failed', sprintf( 'Read error while streaming: %s', $relative_path ) );
			}
			hash_update( $ctx, $chunk );
			$copied += strlen( $chunk );
			$ok      = $this->write_all( $chunk );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $src );

		if ( $ok ) {
			$entry_end = $this->get_size();
			$crc       = unpack( 'N', hash_final( $ctx, true ) )[1];
			$ok        = 0 === fseek( $this->fp, $entry_start )
				&& $this->write_all( $this->build_entry_header( $type, 0, $relative_path, $copied, $copied, $crc, $mtime ) )
				&& fflush( $this->fp )
				&& 0 === fseek( $this->fp, $entry_end );
		}
		if ( ! $ok ) {
			return new \WP_Error( 'archive_stream_failed', __( 'Could not write to the backup archive. The server disk may be full.', 'vsa-website-migration-tool' ) );
		}

		return $copied;
	}

	/**
	 * Append the End-of-Archive ('E') marker block.
	 *
	 * @param int $total_entries Total archived entry count.
	 * @return true|\WP_Error
	 */
	public function finalize( $total_entries ) {
		$open = $this->open_for_append();
		if ( is_wp_error( $open ) ) {
			return $open;
		}

		$footer = $this->build_entry_header( 'E', 0, '', (int) $total_entries, 0, 0, time() );
		if ( ! $this->write_all( $footer ) || ! fflush( $this->fp ) ) {
			return new \WP_Error( 'archive_finalize_failed', __( 'Failed to finalize .vsabackup archive.', 'vsa-website-migration-tool' ) );
		}

		$this->close();
		return true;
	}

	/**
	 * Build the 36-byte binary entry header.
	 *
	 * @param string $type              Entry type char.
	 * @param int    $flags             Entry flags (0=raw, 1=gzdeflate).
	 * @param string $relative_path     Relative path bytes.
	 * @param int    $uncompressed_size Uncompressed size.
	 * @param int    $stored_size       Stored size.
	 * @param int    $crc32             Unsigned 32-bit CRC32.
	 * @param int    $mtime             Unix timestamp.
	 * @return string 36-byte binary header.
	 */
	private function build_entry_header( $type, $flags, $relative_path, $uncompressed_size, $stored_size, $crc32, $mtime ) {
		return substr( $type, 0, 1 )
			. pack( 'C', $flags & 0xFF )
			. pack( 'n', strlen( $relative_path ) )
			. self::pack_uint64( $uncompressed_size )
			. self::pack_uint64( $stored_size )
			. pack( 'N', $crc32 )
			. self::pack_uint64( $mtime )
			. pack( 'N', 0 );
	}

	/**
	 * Write an entire buffer reliably to the open archive file handle.
	 *
	 * @param string $data Bytes to write.
	 * @return bool
	 */
	private function write_all( $data ) {
		$len     = strlen( $data );
		$written = 0;
		while ( $written < $len ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$n = @fwrite( $this->fp, 0 === $written ? $data : substr( $data, $written ) );
			if ( false === $n || 0 === $n ) {
				return false;
			}
			$written += $n;
		}
		return true;
	}
}
