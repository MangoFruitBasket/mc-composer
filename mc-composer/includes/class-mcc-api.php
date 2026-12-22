<?php
/**
 * Thin wrapper around the Mailchimp Marketing API v3. All calls run on the server,
 * so the API key never reaches the browser.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Api {

	private $key;
	private $dc;

	public function __construct( $key ) {
		$this->key = trim( (string) $key );
		$parts     = explode( '-', $this->key );
		$this->dc  = ( 2 === count( $parts ) && preg_match( '/^[a-z]+[0-9]+$/', $parts[1] ) ) ? $parts[1] : '';
	}

	/** Uses MCC_API_KEY from wp-config.php when defined, otherwise the saved setting. */
	public static function from_settings() {
		$key = defined( 'MCC_API_KEY' ) ? MCC_API_KEY : get_option( 'mcc_api_key', '' );
		return new self( $key );
	}

	public function is_configured() {
		return '' !== $this->key && '' !== $this->dc;
	}

	public function datacenter() {
		return $this->dc;
	}

	public function request( $method, $path, $body = null ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'mcc_no_key', __( 'No valid Mailchimp API key is set (it should end in something like -us21).', 'mc-composer' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 60,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->key,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$res = wp_remote_request( 'https://' . $this->dc . '.api.mailchimp.com/3.0' . $path, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( $code >= 400 ) {
			$msg = 'HTTP ' . $code;
			if ( is_array( $data ) ) {
				$msg = $data['detail'] ?? ( $data['title'] ?? $msg );
				if ( ! empty( $data['errors'] ) && is_array( $data['errors'] ) ) {
					foreach ( $data['errors'] as $e ) {
						$msg .= ' | ' . ( $e['field'] ?? '' ) . ': ' . ( $e['message'] ?? '' );
					}
				}
			}
			return new WP_Error( 'mcc_api', 'Mailchimp: ' . $msg, array( 'status' => $code ) );
		}

		return is_array( $data ) ? $data : array();
	}

	public function ping() {
		return $this->request( 'GET', '/ping' );
	}

	public function lists() {
		return $this->request( 'GET', '/lists?count=100&fields=lists.id,lists.name,lists.stats.member_count' );
	}

	/** Adds a file to the content studio (File Manager). Returns the file record incl. full_size_url. */
	public function upload_file( $name, $bytes ) {
		return $this->request( 'POST', '/file-manager/files', array(
			'name'      => $name,
			'file_data' => base64_encode( $bytes ),
		) );
	}

	public function get_campaign( $id ) {
		return $this->request( 'GET', '/campaigns/' . rawurlencode( $id ) );
	}

	public function create_campaign( $list_id, $settings ) {
		return $this->request( 'POST', '/campaigns', array(
			'type'       => 'regular',
			'recipients' => array( 'list_id' => $list_id ),
			'settings'   => $settings,
		) );
	}

	public function update_campaign( $id, $list_id, $settings ) {
		return $this->request( 'PATCH', '/campaigns/' . rawurlencode( $id ), array(
			'recipients' => array( 'list_id' => $list_id ),
			'settings'   => $settings,
		) );
	}

	public function set_content( $id, $html ) {
		return $this->request( 'PUT', '/campaigns/' . rawurlencode( $id ) . '/content', array( 'html' => $html ) );
	}

	public function send_test( $id, array $emails ) {
		return $this->request( 'POST', '/campaigns/' . rawurlencode( $id ) . '/actions/test', array(
			'test_emails' => array_values( $emails ),
			'send_type'   => 'html',
		) );
	}

	public function send( $id ) {
		return $this->request( 'POST', '/campaigns/' . rawurlencode( $id ) . '/actions/send' );
	}
}
