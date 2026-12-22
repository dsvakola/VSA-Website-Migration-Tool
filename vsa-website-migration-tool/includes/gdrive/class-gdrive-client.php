<?php
/**
 * Google Drive API v3 Client (WordPress HTTP API).
 *
 * Uses wp_remote_request() exclusively (no raw cURL) with 5 MB resumable
 * uploads and Range-based downloads for universal WordPress.org compliance.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\GDrive;

use VSA\WPM\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GDrive_Client {

	const API_BASE    = 'https://www.googleapis.com/drive/v3';
	const UPLOAD_BASE = 'https://www.googleapis.com/upload/drive/v3';

	/**
	 * Chunk size: 5 MB (multiple of 256 KB as required by Drive resumable uploads).
	 */
	const CHUNK_SIZE = 5242880;

	/**
	 * OAuth manager.
	 *
	 * @var GDrive_OAuth
	 */
	private $oauth;

	/**
	 * Constructor.
	 *
	 * @param GDrive_OAuth|null $oauth Optional GDrive_OAuth instance.
	 */
	public function __construct( ?GDrive_OAuth $oauth = null ) {
		$this->oauth = $oauth ? $oauth : new GDrive_OAuth();
	}

	/**
	 * Fetch connected Google Drive user & storage quota info.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function get_about() {
		return $this->api_json( 'GET', self::API_BASE . '/about?fields=user(displayName,emailAddress),storageQuota' );
	}

	/**
	 * Ensure a slash-separated Google Drive folder path exists, returning its folder ID.
	 *
	 * @param string $folder_path Folder path (e.g. '/VSA-WP-Backups/site').
	 * @return string|\WP_Error Folder ID.
	 */
	public function ensure_folder_path( $folder_path ) {
		$segments  = array_values( array_filter( explode( '/', trim( str_replace( '\\', '/', $folder_path ), '/' ) ) ) );
		$parent_id = 'root';

		foreach ( $segments as $segment ) {
			$existing = $this->find_item_in_folder( $segment, $parent_id, 'application/vnd.google-apps.folder' );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			if ( is_array( $existing ) && ! empty( $existing['id'] ) ) {
				$parent_id = $existing['id'];
				continue;
			}

			$created = $this->api_json(
				'POST',
				self::API_BASE . '/files?fields=id,name',
				array(
					'name'     => $segment,
					'mimeType' => 'application/vnd.google-apps.folder',
					'parents'  => array( $parent_id ),
				)
			);
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			if ( empty( $created['id'] ) ) {
				return new \WP_Error( 'gdrive_folder_create_failed', sprintf( 'Failed to create Google Drive folder: %s', $segment ) );
			}
			$parent_id = $created['id'];
		}

		return $parent_id;
	}

	/**
	 * Find a file or folder by exact name inside a parent folder ID.
	 *
	 * @param string      $name      Item name.
	 * @param string      $parent_id Parent folder ID ('root' or folder ID).
	 * @param string|null $mime_type Optional MIME type filter.
	 * @return array<string,mixed>|null|\WP_Error
	 */
	public function find_item_in_folder( $name, $parent_id = 'root', $mime_type = null ) {
		$escaped_name = str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $name );
		$escaped_par  = str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $parent_id );

		$q = sprintf( "name = '%s' and '%s' in parents and trashed = false", $escaped_name, $escaped_par );
		if ( $mime_type ) {
			$q .= sprintf( " and mimeType = '%s'", $mime_type );
		}

		$url = add_query_arg(
			array(
				'q'        => $q,
				'fields'   => 'files(id,name,size,mimeType,createdTime)',
				'pageSize' => 5,
			),
			self::API_BASE . '/files'
		);

		$res = $this->api_json( 'GET', $url );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		if ( ! empty( $res['files'][0] ) ) {
			return $res['files'][0];
		}

		return null;
	}

	/**
	 * List items inside a specific Google Drive folder ID.
	 *
	 * @param string $folder_id Folder ID ('root' or folder ID).
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function list_folder_contents( $folder_id = 'root' ) {
		$escaped_par = str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $folder_id );
		$q           = sprintf( "'%s' in parents and trashed = false", $escaped_par );

		$url = add_query_arg(
			array(
				'q'        => $q,
				'orderBy'  => 'folder,createdTime desc',
				'fields'   => 'files(id,name,size,mimeType,createdTime,modifiedTime)',
				'pageSize' => 100,
			),
			self::API_BASE . '/files'
		);

		$res = $this->api_json( 'GET', $url );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		return isset( $res['files'] ) && is_array( $res['files'] ) ? $res['files'] : array();
	}

	/**
	 * Resumable 5 MB chunk upload slice to Google Drive API v3.
	 *
	 * @param string              $local_path  Path to local .vsabackup file.
	 * @param string              $filename    Destination filename on Drive.
	 * @param string              $folder_path Target folder path on Drive.
	 * @param array<string,mixed> $cursor      Upload cursor (passed by ref).
	 * @param int                 $budget_sec  Time budget in seconds.
	 * @return array{done:bool,uploaded_bytes:int,total_bytes:int,file_id:string,folder_id:string}|\WP_Error
	 */
	public function upload_file_slice( $local_path, $filename, $folder_path, array &$cursor, $budget_sec = 8 ) {
		if ( ! is_readable( $local_path ) ) {
			return new \WP_Error( 'local_archive_missing', __( 'Local .vsabackup file missing for Google Drive upload.', 'vsa-website-migration-tool' ) );
		}

		$start      = microtime( true );
		$total_size = (int) filesize( $local_path );

		if ( empty( $cursor['upload_uri'] ) ) {
			$folder_id = $this->ensure_folder_path( $folder_path );
			if ( is_wp_error( $folder_id ) ) {
				return $folder_id;
			}

			$session_uri = $this->create_resumable_upload_session( $filename, $folder_id, $total_size );
			if ( is_wp_error( $session_uri ) ) {
				return $session_uri;
			}

			$cursor = array(
				'upload_uri' => $session_uri,
				'offset'     => 0,
				'file_id'    => '',
				'folder_id'  => (string) $folder_id,
			);
		}

		$token = $this->oauth->get_valid_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $local_path, 'rb' );
		if ( ! $fp ) {
			return new \WP_Error( 'upload_open_failed', __( 'Could not open local backup for Drive upload.', 'vsa-website-migration-tool' ) );
		}

		$done = false;

		while ( (int) $cursor['offset'] < $total_size ) {
			if ( ( microtime( true ) - $start ) >= $budget_sec || Compat::is_memory_low() ) {
				break;
			}

			$offset     = (int) $cursor['offset'];
			$chunk_len  = min( self::CHUNK_SIZE, $total_size - $offset );
			$end_byte   = $offset + $chunk_len - 1;

			fseek( $fp, $offset );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk_data = fread( $fp, $chunk_len );
			if ( false === $chunk_data ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new \WP_Error( 'upload_read_failed', __( 'Failed reading backup file chunk.', 'vsa-website-migration-tool' ) );
			}

			$response = wp_remote_request(
				$cursor['upload_uri'],
				array(
					'method'  => 'PUT',
					'timeout' => 45,
					'headers' => array(
						'Authorization'  => 'Bearer ' . $token,
						'Content-Type'   => 'application/octet-stream',
						'Content-Length' => (string) $chunk_len,
						'Content-Range'  => sprintf( 'bytes %d-%d/%d', $offset, $end_byte, $total_size ),
					),
					'body'    => $chunk_data,
				)
			);

			if ( is_wp_error( $response ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 308 === $code ) {
				$range_hdr = (string) wp_remote_retrieve_header( $response, 'range' );
				if ( preg_match( '/bytes=0-(\d+)/i', $range_hdr, $m ) ) {
					$cursor['offset'] = (int) $m[1] + 1;
				} else {
					$cursor['offset'] = $end_byte + 1;
				}
			} elseif ( 200 === $code || 201 === $code ) {
				$body              = json_decode( wp_remote_retrieve_body( $response ), true );
				$cursor['offset']  = $total_size;
				$cursor['file_id'] = isset( $body['id'] ) ? (string) $body['id'] : '';
				$done              = true;
				break;
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new \WP_Error(
					'gdrive_upload_http_error',
					sprintf( 'Google Drive upload failed (HTTP %d): %s', $code, wp_remote_retrieve_body( $response ) )
				);
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return array(
			'done'           => $done,
			'uploaded_bytes' => min( $total_size, (int) $cursor['offset'] ),
			'total_bytes'    => $total_size,
			'file_id'        => (string) $cursor['file_id'],
			'folder_id'      => isset( $cursor['folder_id'] ) ? (string) $cursor['folder_id'] : '',
		);
	}

	/**
	 * Resumable 5 MB Range chunk download slice from Google Drive API v3.
	 *
	 * @param string              $file_id     Drive file ID.
	 * @param string              $local_path  Destination file path.
	 * @param array<string,mixed> $cursor      Download cursor (by ref).
	 * @param int                 $budget_sec  Time budget in seconds.
	 * @return array{done:bool,downloaded_bytes:int,total_bytes:int}|\WP_Error
	 */
	public function download_file_slice( $file_id, $local_path, array &$cursor, $budget_sec = 8 ) {
		$start = microtime( true );

		if ( empty( $cursor['initialized'] ) ) {
			$meta = $this->api_json( 'GET', self::API_BASE . '/files/' . rawurlencode( $file_id ) . '?fields=id,name,size' );
			if ( is_wp_error( $meta ) ) {
				return $meta;
			}
			$total_size = isset( $meta['size'] ) ? (int) $meta['size'] : 0;
			if ( $total_size <= 0 ) {
				return new \WP_Error( 'gdrive_empty_file', __( 'Selected Google Drive file has zero size or cannot be downloaded.', 'vsa-website-migration-tool' ) );
			}
			// Initialize clean destination file.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $local_path, '' );

			$cursor = array(
				'initialized' => true,
				'total_size'  => $total_size,
				'offset'      => 0,
			);
		}

		$token = $this->oauth->get_valid_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$total_size = (int) $cursor['total_size'];

		$fp = Compat::open_at( $local_path, (int) $cursor['offset'] );
		if ( ! $fp ) {
			return new \WP_Error( 'dl_open_failed', __( 'Could not open local staging file for Google Drive download.', 'vsa-website-migration-tool' ) );
		}

		while ( (int) $cursor['offset'] < $total_size ) {
			if ( ( microtime( true ) - $start ) >= $budget_sec || Compat::is_memory_low() ) {
				break;
			}

			$offset   = (int) $cursor['offset'];
			$end_byte = min( $total_size - 1, $offset + self::CHUNK_SIZE - 1 );

			$response = wp_remote_get(
				self::API_BASE . '/files/' . rawurlencode( $file_id ) . '?alt=media',
				array(
					'timeout' => 45,
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Range'         => sprintf( 'bytes=%d-%d', $offset, $end_byte ),
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 206 !== $code && ( 200 !== $code || $offset > 0 ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new \WP_Error(
					'gdrive_download_http_error',
					sprintf( 'Google Drive download failed (HTTP %d).', $code )
				);
			}

			$body = wp_remote_retrieve_body( $response );
			if ( '' === $body ) {
				break;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( strlen( $body ) !== @fwrite( $fp, $body ) || ! fflush( $fp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new \WP_Error( 'dl_write_failed', __( 'Could not save the downloaded backup. The server disk may be full.', 'vsa-website-migration-tool' ) );
			}
			$cursor['offset'] += strlen( $body );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return array(
			'done'             => ( (int) $cursor['offset'] >= $total_size ),
			'downloaded_bytes' => min( $total_size, (int) $cursor['offset'] ),
			'total_bytes'      => $total_size,
		);
	}

	/**
	 * Keep only the newest N .vsabackup files in the target Google Drive folder.
	 *
	 * @param string $folder_path Folder path on Drive.
	 * @param int    $keep_count  Number of backups to retain.
	 * @return void
	 */
	public function apply_retention( $folder_path, $keep_count ) {
		if ( $keep_count <= 0 ) {
			return;
		}
		$folder_id = $this->ensure_folder_path( $folder_path );
		if ( is_wp_error( $folder_id ) ) {
			return;
		}
		$items = $this->list_folder_contents( $folder_id );
		if ( is_wp_error( $items ) ) {
			return;
		}

		$backups = array_values(
			array_filter(
				$items,
				function ( $item ) {
					return isset( $item['name'] ) && strtolower( substr( $item['name'], -10 ) ) === '.vsabackup';
				}
			)
		);

		if ( count( $backups ) <= $keep_count ) {
			return;
		}

		$to_delete = array_slice( $backups, $keep_count );
		foreach ( $to_delete as $old ) {
			if ( ! empty( $old['id'] ) ) {
				$this->api_json( 'DELETE', self::API_BASE . '/files/' . rawurlencode( $old['id'] ) );
			}
		}
	}

	/**
	 * Initiate a resumable upload session on Google Drive API v3.
	 *
	 * @param string $filename   Target filename.
	 * @param string $folder_id  Parent Drive folder ID.
	 * @param int    $total_size Total archive size in bytes.
	 * @return string|\WP_Error Upload session URI.
	 */
	private function create_resumable_upload_session( $filename, $folder_id, $total_size ) {
		$token = $this->oauth->get_valid_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_post(
			self::UPLOAD_BASE . '/files?uploadType=resumable&fields=id,name',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization'           => 'Bearer ' . $token,
					'Content-Type'            => 'application/json; charset=UTF-8',
					'X-Upload-Content-Type'   => 'application/octet-stream',
					'X-Upload-Content-Length' => (string) $total_size,
				),
				'body'    => wp_json_encode(
					array(
						'name'    => $filename,
						'parents' => array( $folder_id ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = (string) wp_remote_retrieve_header( $response, 'location' );

		if ( 200 !== $code || '' === $location ) {
			return new \WP_Error(
				'gdrive_session_failed',
				sprintf( 'Could not initiate Google Drive upload session (HTTP %d): %s', $code, wp_remote_retrieve_body( $response ) )
			);
		}

		return $location;
	}

	/**
	 * Execute an authenticated JSON request against Google Drive API v3.
	 *
	 * @param string               $method HTTP verb.
	 * @param string               $url    Full API URL.
	 * @param array<string,mixed>|null $body   Optional JSON payload.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function api_json( $method, $url, $body = null ) {
		$token = $this->oauth->get_valid_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json; charset=UTF-8';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$data = '' !== $raw ? json_decode( $raw, true ) : array();

		if ( $code >= 400 ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : sprintf( 'Google Drive API error (HTTP %d)', $code );
			return new \WP_Error( 'gdrive_api_error', (string) $msg, array( 'status' => $code ) );
		}

		return is_array( $data ) ? $data : array();
	}
}
