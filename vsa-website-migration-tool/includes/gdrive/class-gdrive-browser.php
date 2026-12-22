<?php
/**
 * Google Drive Folder Browser & Path Resolver.
 *
 * Allows browsing folders and resolving typed Google Drive file paths
 * (e.g. /VSA-WP-Backups/my-site.vsabackup) for one-click restore.
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\GDrive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GDrive_Browser {

	/**
	 * Drive client.
	 *
	 * @var GDrive_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param GDrive_Client|null $client Optional GDrive_Client instance.
	 */
	public function __construct( ?GDrive_Client $client = null ) {
		$this->client = $client ? $client : new GDrive_Client();
	}

	/**
	 * List .vsabackup files and subfolders inside a Drive path.
	 *
	 * @param string $folder_path Folder path (empty for configured default).
	 * @return array<string,mixed>|\WP_Error
	 */
	public function list_folder_backups( $folder_path = '' ) {
		if ( '' === trim( $folder_path ) ) {
			$settings    = get_option( 'vsa_wpm_settings', array() );
			$folder_path = isset( $settings['gdrive_folder_path'] ) ? (string) $settings['gdrive_folder_path'] : '/VSA-WP-Backups';
		}

		$folder_id = $this->resolve_folder_id_readonly( $folder_path );
		if ( is_wp_error( $folder_id ) ) {
			return $folder_id;
		}
		if ( null === $folder_id ) {
			return array(
				'path'    => $folder_path,
				'folders' => array(),
				'files'   => array(),
			);
		}

		$items   = $this->client->list_folder_contents( $folder_id );
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		$folders = array();
		$files   = array();

		foreach ( $items as $item ) {
			$mime = isset( $item['mimeType'] ) ? (string) $item['mimeType'] : '';
			$name = isset( $item['name'] ) ? (string) $item['name'] : '';

			if ( 'application/vnd.google-apps.folder' === $mime ) {
				$folders[] = array(
					'id'   => $item['id'],
					'name' => $name,
					'path' => rtrim( $folder_path, '/' ) . '/' . $name,
				);
			} elseif ( strtolower( substr( $name, -10 ) ) === '.vsabackup' ) {
				$files[] = array(
					'id'       => $item['id'],
					'name'     => $name,
					'size'     => isset( $item['size'] ) ? (int) $item['size'] : 0,
					'modified' => isset( $item['modifiedTime'] ) ? $item['modifiedTime'] : '',
					'path'     => rtrim( $folder_path, '/' ) . '/' . $name,
				);
			}
		}

		return array(
			'path'    => $folder_path,
			'folders' => $folders,
			'files'   => $files,
		);
	}

	/**
	 * Resolve a full Google Drive file path (e.g. /VSA-WP-Backups/site.vsabackup) to its file metadata.
	 *
	 * @param string $full_path Drive path or bare Drive file ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function resolve_file_by_path( $full_path ) {
		$clean = trim( str_replace( '\\', '/', $full_path ) );
		if ( '' === $clean ) {
			return new \WP_Error( 'empty_gdrive_path', __( 'Please specify a Google Drive backup file path.', 'vsa-website-migration-tool' ) );
		}

		// If no slashes, check if it exists in root or configured backup folder.
		$trimmed  = trim( $clean, '/' );
		$segments = array_values( array_filter( explode( '/', $trimmed ) ) );
		$filename = array_pop( $segments );

		$parent_id = 'root';
		if ( ! empty( $segments ) ) {
			$parent_id = $this->resolve_folder_id_readonly( '/' . implode( '/', $segments ) );
			if ( is_wp_error( $parent_id ) ) {
				return $parent_id;
			}
			if ( null === $parent_id ) {
				return new \WP_Error( 'gdrive_folder_missing', sprintf( 'Google Drive folder not found: /%s', implode( '/', $segments ) ) );
			}
		}

		$file = $this->client->find_item_in_folder( $filename, $parent_id );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! is_array( $file ) || empty( $file['id'] ) ) {
			return new \WP_Error( 'gdrive_file_missing', sprintf( 'Backup file not found on Google Drive: %s', $clean ) );
		}

		return $file;
	}

	/**
	 * Traverse folder segments without creating missing folders.
	 *
	 * @param string $folder_path Folder path.
	 * @return string|null|\WP_Error Folder ID, or null if not found.
	 */
	private function resolve_folder_id_readonly( $folder_path ) {
		$trimmed = trim( str_replace( '\\', '/', $folder_path ), '/' );
		if ( '' === $trimmed ) {
			return 'root';
		}

		$segments  = array_values( array_filter( explode( '/', $trimmed ) ) );
		$parent_id = 'root';

		foreach ( $segments as $segment ) {
			$found = $this->client->find_item_in_folder( $segment, $parent_id, 'application/vnd.google-apps.folder' );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			if ( ! is_array( $found ) || empty( $found['id'] ) ) {
				return null;
			}
			$parent_id = $found['id'];
		}

		return $parent_id;
	}
}
