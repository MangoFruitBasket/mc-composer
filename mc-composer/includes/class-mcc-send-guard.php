<?php
/**
 * Remembers per newsletter whether it was sent, so that a double click, a second tab or a
 * retry after a lost connection does not send it to everyone again.
 *
 * One option row per newsletter. It is read and written directly in the database, because
 * the claim has to succeed for only one of two requests that arrive at the same time.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Send_Guard {

	const PREFIX = 'mcc_send_';
	const WAIT   = 600; // Seconds before a send that never got an answer may be tried again.
	const KEEP   = 90 * DAY_IN_SECONDS;

	private static function name( $draft_id ) {
		return self::PREFIX . sanitize_key( $draft_id );
	}

	private static function value( $state, $provider, $campaign_id ) {
		return wp_json_encode( array(
			'state'       => $state,
			'provider'    => $provider,
			'campaign_id' => (string) $campaign_id,
			'time'        => time(),
		) );
	}

	/** @return array|null state (sending or sent), provider, campaign_id, time */
	public static function get( $draft_id ) {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", self::name( $draft_id ) ) ); // phpcs:ignore WordPress.DB
		$row = $raw ? json_decode( $raw, true ) : null;
		return is_array( $row ) ? $row + array( 'raw' => $raw ) : null;
	}

	/** Claims the send. False when another request already has it. */
	public static function claim( $draft_id, $provider, $campaign_id ) {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB
			"INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
			self::name( $draft_id ),
			self::value( 'sending', $provider, $campaign_id )
		) );
	}

	/** Gives up a claim. False when it changed in the meantime. */
	public static function release( $draft_id, $mark ) {
		global $wpdb;
		return $mark && 1 === $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB
			"DELETE FROM $wpdb->options WHERE option_name = %s AND option_value = %s",
			self::name( $draft_id ),
			$mark['raw']
		) );
	}

	/** Records that the newsletter was sent. */
	public static function record( $draft_id, $provider, $campaign_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB
			"INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
			self::name( $draft_id ),
			self::value( 'sent', $provider, $campaign_id )
		) );
		self::clean_up();
	}

	private static function clean_up() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB
		foreach ( $rows as $r ) {
			$row = json_decode( $r->option_value, true );
			if ( time() - (int) ( $row['time'] ?? 0 ) > self::KEEP ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $r->option_name ) ); // phpcs:ignore WordPress.DB
			}
		}
	}
}
