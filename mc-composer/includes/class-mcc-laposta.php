<?php
/**
 * Thin wrapper around the Laposta API v2. All calls run on the server,
 * so the API key never reaches the browser.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Laposta {

	const BASE = 'https://api.laposta.nl/v2';

	private $key;

	public function __construct( $key ) {
		$this->key = trim( (string) $key );
	}

	/** Uses MCC_LAPOSTA_API_KEY from wp-config.php when defined, otherwise the saved setting. */
	public static function from_settings() {
		$key = defined( 'MCC_LAPOSTA_API_KEY' ) ? MCC_LAPOSTA_API_KEY : get_option( 'mcc_laposta_api_key', '' );
		return new self( $key );
	}

	public function is_configured() {
		return '' !== $this->key;
	}

	/**
	 * The error data holds 'status': the HTTP status, or 0 when there was no usable answer.
	 * After 0 or 5xx it is unknown whether Laposta carried out the request.
	 *
	 * @return array|WP_Error
	 */
	public function request( $method, $path, $body = null ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'mcc_no_key', __( 'No Laposta API key is set.', 'mc-composer' ), array( 'status' => 400 ) );
		}
		$args = array(
			'method'  => $method,
			'timeout' => 60,
			'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $this->key . ':' ) ),
		);
		if ( null !== $body ) {
			$args['body'] = $body; // Sent form-encoded, as Laposta expects.
		}

		$res = wp_remote_request( self::BASE . $path, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'mcc_laposta', 'Laposta: ' . $res->get_error_message(), array( 'status' => 0 ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( 429 === $code ) {
			$wait = max( 1, (int) wp_remote_retrieve_header( $res, 'retry-after' ) );
			/* translators: %d: seconds */
			return new WP_Error( 'mcc_laposta', sprintf( __( 'Laposta: too many requests in a short time. Try again in %d seconds.', 'mc-composer' ), $wait ), array( 'status' => 429 ) );
		}
		if ( $code >= 400 ) {
			$msg = is_array( $data ) && ! empty( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'mcc_laposta', 'Laposta: ' . $msg, array(
				'status' => $code,
				'code'   => (int) ( $data['error']['code'] ?? 0 ),
			) );
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'mcc_laposta', __( 'Laposta: the answer could not be read.', 'mc-composer' ), array( 'status' => 0 ) );
		}
		return $data;
	}

	/** @return array|WP_Error List of array( id, name, count ). */
	public function lists() {
		$res = $this->request( 'GET', '/list' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = array();
		foreach ( (array) ( $res['data'] ?? array() ) as $row ) {
			$l = $row['list'] ?? $row;
			if ( ! empty( $l['list_id'] ) && 'deleted' !== ( $l['state'] ?? '' ) ) {
				$out[] = array(
					'id'    => (string) $l['list_id'],
					'name'  => (string) ( $l['name'] ?? $l['list_id'] ),
					'count' => (int) ( $l['members']['active'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	private function campaign( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['campaign']['campaign_id'] ) ) {
			return new WP_Error( 'mcc_laposta', __( 'Laposta: the answer could not be read.', 'mc-composer' ), array( 'status' => 0 ) );
		}
		return $res['campaign'];
	}

	public function get_campaign( $id ) {
		return $this->campaign( $this->request( 'GET', '/campaign/' . rawurlencode( $id ) ) );
	}

	public function create_campaign( array $fields ) {
		return $this->campaign( $this->request( 'POST', '/campaign', array( 'type' => 'regular' ) + $fields ) );
	}

	public function update_campaign( $id, array $fields ) {
		return $this->campaign( $this->request( 'POST', '/campaign/' . rawurlencode( $id ), $fields ) );
	}

	/** The answer can hold a 'report' with problems Laposta found in the HTML. */
	public function set_content( $id, $html ) {
		return $this->campaign( $this->request( 'POST', '/campaign/' . rawurlencode( $id ) . '/content', array( 'html' => $html ) ) );
	}

	/** One address per call. */
	public function send_test( $id, $email ) {
		return $this->request( 'POST', '/campaign/' . rawurlencode( $id ) . '/action/testmail', array( 'email' => $email ) );
	}

	/**
	 * Laposta does not refuse a second call: it sends again. Only call this through MCC_Service.
	 *
	 * @param int $at Timestamp to send at; 0 = right away.
	 */
	public function send( $id, $at = 0 ) {
		$path = '/campaign/' . rawurlencode( $id ) . '/action/';
		// With the UTC offset, so the time zone set in Laposta does not matter.
		return $at
			? $this->request( 'POST', $path . 'schedule', array( 'delivery_requested' => wp_date( 'Y-m-d\TH:i:sP', $at ) ) )
			: $this->request( 'POST', $path . 'send' );
	}

	/** Deleting a planned campaign is Laposta's way to cancel it. */
	public function delete_campaign( $id ) {
		return $this->request( 'DELETE', '/campaign/' . rawurlencode( $id ) );
	}

	/** Whether the campaign was deleted in Laposta. @param array|WP_Error $campaign Answer of get_campaign(). */
	public static function is_gone( $campaign ) {
		return is_wp_error( $campaign )
			? 203 === ( $campaign->get_error_data()['code'] ?? 0 )
			: 'deleted' === ( $campaign['state'] ?? '' );
	}

	/** Whether the emails are going out or went out. */
	public static function has_started( array $campaign ) {
		return ! empty( $campaign['delivery_started'] ) || ! empty( $campaign['delivery_ended'] );
	}

	/** When the campaign goes out, if Laposta says so. @return int Timestamp, or 0. */
	public static function send_time( array $campaign ) {
		return empty( $campaign['delivery_requested_iso'] ) ? 0 : (int) strtotime( $campaign['delivery_requested_iso'] );
	}

	/** Whether a send was ever requested or planned for this campaign (by hand in Laposta or from here). */
	public static function is_sent( array $campaign ) {
		return ! empty( $campaign['delivery_requested'] ) || ! empty( $campaign['delivery_started'] ) || ! empty( $campaign['delivery_ended'] );
	}
}
