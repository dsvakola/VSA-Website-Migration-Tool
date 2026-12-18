<?php
/**
 * Google Drive OAuth 2.0 Manager (BYO Google Cloud Client Credentials).
 *
 * Implements Authorization Code flow with CSRF state protection, encrypted
 * token/secret storage via WordPress salts, and automatic token refresh
 * using wp_remote_post().
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\GDrive;

use VSA\WPM\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GDrive_OAuth {

	const OPTION_KEY  = 'vsa_wpm_gdrive_auth';
	const AUTH_URL    = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL   = 'https://oauth2.googleapis.com/token';
	const REVOKE_URL  = 'https://oauth2.googleapis.com/revoke';

	/**
	 * Return the OAuth2 redirect URI registered in Google Cloud Console.
	 *
	 * @return string
	 */
	public function get_redirect_uri() {
		return admin_url( 'admin-post.php?action=vsa_wpm_gdrive_callback' );
	}

	/**
	 * Return sanitized connection status (never exposes decrypted secrets/tokens).
	 *
	 * @return array<string,mixed>
	 */
	public function get_status() {
		$auth       = $this->load_auth_data();
		$has_creds  = ! empty( $auth['client_id'] ) && ! empty( $auth['client_secret'] );
		$connected  = $has_creds && ! empty( $auth['refresh_token'] );
		$settings   = get_option( 'vsa_wpm_settings', array() );
		$scope_mode = isset( $settings['gdrive_scope_mode'] ) ? (string) $settings['gdrive_scope_mode'] : 'drive.file';

		return array(
			'has_credentials' => $has_creds,
			'connected'       => $connected,
			'client_id'       => isset( $auth['client_id'] ) ? (string) $auth['client_id'] : '',
			'has_secret'      => ! empty( $auth['client_secret'] ),
			'scope_mode'      => $scope_mode,
			'redirect_uri'    => $this->get_redirect_uri(),
			'account_email'   => isset( $auth['account_email'] ) ? (string) $auth['account_email'] : '',
		);
	}

	/**
	 * Save user's Google Cloud Client ID, Client Secret, and Scope Mode.
	 *
	 * @param array<string,mixed> $params Input parameters.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function save_credentials( array $params ) {
		$client_id     = isset( $params['client_id'] ) ? trim( sanitize_text_field( (string) $params['client_id'] ) ) : '';
		$client_secret = isset( $params['client_secret'] ) ? trim( (string) $params['client_secret'] ) : '';
		$scope_mode    = isset( $params['scope_mode'] ) ? sanitize_text_field( (string) $params['scope_mode'] ) : 'drive.file';

		if ( '' === $client_id ) {
			return new \WP_Error( 'missing_client_id', __( 'Please enter your Google Cloud Client ID.', 'vsa-website-migration-tool' ), array( 'status' => 400 ) );
		}

		$existing = $this->load_auth_data();
		if ( '' === $client_secret && ! empty( $existing['client_secret'] ) ) {
			$client_secret = $existing['client_secret'];
		}

		if ( '' === $client_secret ) {
			return new \WP_Error( 'missing_client_secret', __( 'Please enter your Google Cloud Client Secret.', 'vsa-website-migration-tool' ), array( 'status' => 400 ) );
		}

		$scope_mode = in_array( $scope_mode, array( 'drive.file', 'drive' ), true ) ? $scope_mode : 'drive.file';
		$settings   = get_option( 'vsa_wpm_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$settings['gdrive_scope_mode'] = $scope_mode;
		update_option( 'vsa_wpm_settings', $settings, false );

		// If client ID changed, clear stale tokens.
		if ( isset( $existing['client_id'] ) && $existing['client_id'] !== $client_id ) {
			$existing['access_token']  = '';
			$existing['refresh_token'] = '';
			$existing['expires_at']    = 0;
			$existing['account_email'] = '';
		}

		$existing['client_id']     = $client_id;
		$existing['client_secret'] = $client_secret;
		$this->save_auth_data( $existing );

		return $this->get_status();
	}

	/**
	 * Build Google OAuth 2.0 authorization URL with CSRF state transient.
	 *
	 * @return array{auth_url:string}|\WP_Error
	 */
	public function get_authorization_url() {
		$auth = $this->load_auth_data();
		if ( empty( $auth['client_id'] ) || empty( $auth['client_secret'] ) ) {
			return new \WP_Error( 'missing_credentials', __( 'Save your Google Client ID and Client Secret first.', 'vsa-website-migration-tool' ), array( 'status' => 400 ) );
		}

		$settings   = get_option( 'vsa_wpm_settings', array() );
		$scope_mode = ( isset( $settings['gdrive_scope_mode'] ) && 'drive' === $settings['gdrive_scope_mode'] )
			? 'https://www.googleapis.com/auth/drive'
			: 'https://www.googleapis.com/auth/drive.file';

		$state = wp_generate_password( 32, false, false );
		set_transient( 'vsa_wpm_gdrive_state_' . get_current_user_id(), $state, 600 );

		$url = add_query_arg(
			array(
				'client_id'              => $auth['client_id'],
				'redirect_uri'           => $this->get_redirect_uri(),
				'response_type'          => 'code',
				'scope'                  => $scope_mode,
				'access_type'            => 'offline',
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'true',
				'state'                  => $state,
			),
			self::AUTH_URL
		);

		return array( 'auth_url' => $url );
	}

	/**
	 * Exchange OAuth authorization code for access and refresh tokens.
	 *
	 * @param array<string,mixed> $query $_GET parameters from Google redirect.
	 * @return true|\WP_Error
	 */
	public function handle_callback( array $query ) {
		if ( ! empty( $query['error'] ) ) {
			return new \WP_Error( 'oauth_denied', sanitize_text_field( (string) $query['error'] ) );
		}

		$state          = isset( $query['state'] ) ? sanitize_text_field( wp_unslash( (string) $query['state'] ) ) : '';
		$expected_state = (string) get_transient( 'vsa_wpm_gdrive_state_' . get_current_user_id() );
		delete_transient( 'vsa_wpm_gdrive_state_' . get_current_user_id() );

		if ( '' === $expected_state || '' === $state || ! hash_equals( $expected_state, $state ) ) {
			return new \WP_Error( 'invalid_state', __( 'Invalid or expired Google OAuth state token. Please try connecting again.', 'vsa-website-migration-tool' ) );
		}

		$code = isset( $query['code'] ) ? sanitize_text_field( wp_unslash( (string) $query['code'] ) ) : '';
		if ( '' === $code ) {
			return new \WP_Error( 'missing_code', __( 'Google did not return an authorization code.', 'vsa-website-migration-tool' ) );
		}

		$auth = $this->load_auth_data();
		if ( empty( $auth['client_id'] ) || empty( $auth['client_secret'] ) ) {
			return new \WP_Error( 'missing_credentials', __( 'Google Client credentials are missing.', 'vsa-website-migration-tool' ) );
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 30,
				'body'    => array(
					'code'          => $code,
					'client_id'     => $auth['client_id'],
					'client_secret' => $auth['client_secret'],
					'redirect_uri'  => $this->get_redirect_uri(),
					'grant_type'    => 'authorization_code',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$err = isset( $body['error_description'] ) ? $body['error_description'] : __( 'Failed to obtain Google OAuth access token.', 'vsa-website-migration-tool' );
			return new \WP_Error( 'token_exchange_failed', (string) $err );
		}

		$auth['access_token'] = (string) $body['access_token'];
		if ( ! empty( $body['refresh_token'] ) ) {
			$auth['refresh_token'] = (string) $body['refresh_token'];
		}
		$expires_in         = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3500;
		$auth['expires_at'] = time() + max( 60, $expires_in - 60 );
		$this->save_auth_data( $auth );

		// Fetch connected account email and verify Google Drive API is enabled on the project.
		$client = new GDrive_Client( $this );
		$about  = $client->get_about();
		if ( is_wp_error( $about ) ) {
			return $about;
		}
		if ( ! empty( $about['user']['emailAddress'] ) ) {
			$auth['account_email'] = sanitize_email( $about['user']['emailAddress'] );
			$this->save_auth_data( $auth );
		}

		return true;
	}

	/**
	 * Return a valid, non-expired OAuth access token, refreshing automatically if needed.
	 *
	 * @return string|\WP_Error
	 */
	public function get_valid_access_token() {
		$auth = $this->load_auth_data();
		if ( empty( $auth['client_id'] ) || empty( $auth['client_secret'] ) || empty( $auth['refresh_token'] ) ) {
			return new \WP_Error( 'gdrive_not_connected', __( 'Google Drive is not connected. Please authorize your Google account first.', 'vsa-website-migration-tool' ) );
		}

		if ( ! empty( $auth['access_token'] ) && ! empty( $auth['expires_at'] ) && time() < (int) $auth['expires_at'] ) {
			return (string) $auth['access_token'];
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 30,
				'body'    => array(
					'client_id'     => $auth['client_id'],
					'client_secret' => $auth['client_secret'],
					'refresh_token' => $auth['refresh_token'],
					'grant_type'    => 'refresh_token',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$err = isset( $body['error_description'] ) ? $body['error_description'] : __( 'Google Drive token refresh failed. Please reconnect Google Drive.', 'vsa-website-migration-tool' );
			return new \WP_Error( 'token_refresh_failed', (string) $err );
		}

		$auth['access_token'] = (string) $body['access_token'];
		$expires_in           = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3500;
		$auth['expires_at']   = time() + max( 60, $expires_in - 60 );
		$this->save_auth_data( $auth );

		return $auth['access_token'];
	}

	/**
	 * Disconnect tokens while keeping Client ID/Secret if user wants to re-authorize.
	 *
	 * @return void
	 */
	public function disconnect() {
		$auth = $this->load_auth_data();
		if ( ! empty( $auth['access_token'] ) ) {
			wp_remote_post(
				self::REVOKE_URL,
				array(
					'timeout' => 10,
					'body'    => array( 'token' => $auth['access_token'] ),
				)
			);
		}
		$auth['access_token']  = '';
		$auth['refresh_token'] = '';
		$auth['expires_at']    = 0;
		$auth['account_email'] = '';
		$this->save_auth_data( $auth );
	}

	/**
	 * Load and decrypt stored Google auth credentials/tokens.
	 *
	 * @return array<string,mixed>
	 */
	private function load_auth_data() {
		$raw = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		foreach ( array( 'client_secret', 'access_token', 'refresh_token' ) as $field ) {
			if ( ! empty( $raw[ $field ] ) && is_string( $raw[ $field ] ) ) {
				$raw[ $field ] = $this->decrypt_value( $raw[ $field ] );
			}
		}
		return $raw;
	}

	/**
	 * Encrypt sensitive fields and persist to wp_options.
	 *
	 * @param array<string,mixed> $data Auth array.
	 * @return void
	 */
	private function save_auth_data( array $data ) {
		$to_store = $data;
		foreach ( array( 'client_secret', 'access_token', 'refresh_token' ) as $field ) {
			if ( ! empty( $to_store[ $field ] ) && is_string( $to_store[ $field ] ) ) {
				$to_store[ $field ] = $this->encrypt_value( $to_store[ $field ] );
			}
		}
		update_option( self::OPTION_KEY, $to_store, false );
	}

	/**
	 * Encrypt a secret using AES-256-CBC keyed from wp_salt('auth').
	 *
	 * @param string $plaintext Plaintext value.
	 * @return string
	 */
	private function encrypt_value( $plaintext ) {
		if ( ! Compat::supports_openssl() ) {
			return 'b64:' . base64_encode( $plaintext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		$iv  = openssl_random_pseudo_bytes( 16 );
		$enc = openssl_encrypt( $plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $enc ) {
			return 'b64:' . base64_encode( $plaintext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return 'aes:' . base64_encode( $iv . $enc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored secret.
	 *
	 * @param string $encoded Stored ciphertext.
	 * @return string
	 */
	private function decrypt_value( $encoded ) {
		if ( strpos( $encoded, 'aes:' ) === 0 && Compat::supports_openssl() ) {
			$raw = base64_decode( substr( $encoded, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false !== $raw && strlen( $raw ) > 16 ) {
				$key = hash( 'sha256', wp_salt( 'auth' ), true );
				$iv  = substr( $raw, 0, 16 );
				$dec = openssl_decrypt( substr( $raw, 16 ), 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
				if ( false !== $dec ) {
					return $dec;
				}
			}
			return '';
		}
		if ( strpos( $encoded, 'b64:' ) === 0 ) {
			$dec = base64_decode( substr( $encoded, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			return false !== $dec ? $dec : '';
		}
		return $encoded;
	}
}
