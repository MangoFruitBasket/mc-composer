<?php
/**
 * The newsletter work itself: drafts, checks, preview, test and send.
 * Used by the Write page in wp-admin and by the AI abilities (MCP), so both behave the same.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Service {

	/* =========================================================
	 * Drafts (one per WordPress user, in user meta)
	 * ======================================================= */

	public static function get_draft( $uid ) {
		$user = get_userdata( $uid );
		$d    = get_user_meta( $uid, 'mcc_draft', true );
		$d    = wp_parse_args( is_array( $d ) ? $d : array(), array(
			'subject'     => '',
			'preheader'   => '',
			'items'       => array(),
			'template'    => '',
			'test_emails' => $user ? $user->user_email : '',
			'campaign_id' => '',
		) );
		// Drafts from version 0.2 had one free-text message: turn it into one item.
		if ( ! $d['items'] && ! empty( $d['content'] ) ) {
			$d['items'] = array( array( 'heading' => '', 'text' => $d['content'], 'image' => 0, 'buttons' => array() ) );
		}
		unset( $d['content'] );
		$all = mcc_get_templates();
		if ( ! isset( $all[ $d['template'] ] ) ) {
			$d['template'] = mcc_default_template_id();
		}
		return $d;
	}

	public static function save_draft( $uid, array $draft ) {
		update_user_meta( $uid, 'mcc_draft', $draft );
	}

	public static function clear_draft( $uid ) {
		delete_user_meta( $uid, 'mcc_draft' );
	}

	/**
	 * Cleans up message items; drops empty ones.
	 *
	 * @param mixed $raw     Items as posted or as sent by an AI tool.
	 * @param bool  $unslash true for $_POST data (WordPress adds slashes there).
	 */
	public static function sanitize_items( $raw, $unslash = true ) {
		$u     = $unslash ? 'wp_unslash' : function ( $v ) { return $v; };
		$items = array();
		foreach ( (array) $raw as $it ) {
			if ( ! is_array( $it ) ) {
				continue;
			}
			$buttons = array();
			foreach ( (array) ( $it['buttons'] ?? array() ) as $b ) {
				if ( ! is_array( $b ) ) {
					continue;
				}
				$label = sanitize_text_field( $u( (string) ( $b['label'] ?? '' ) ) );
				$url   = esc_url_raw( trim( $u( (string) ( $b['url'] ?? '' ) ) ) );
				if ( '' !== $label || '' !== $url ) {
					$buttons[] = array( 'label' => $label, 'url' => $url );
				}
			}
			$item = array(
				'heading' => sanitize_text_field( $u( (string) ( $it['heading'] ?? '' ) ) ),
				'text'    => wp_kses_post( $u( (string) ( $it['text'] ?? '' ) ) ),
				'image'   => absint( $it['image'] ?? 0 ),
				'buttons' => $buttons,
			);
			if ( $item['image'] && ! wp_attachment_is_image( $item['image'] ) ) {
				$item['image'] = 0;
			}
			if ( '' !== $item['heading'] || '' !== trim( $item['text'] ) || $item['image'] || $buttons ) {
				$items[] = $item;
			}
		}
		return $items;
	}

	/* =========================================================
	 * Checks before a test or a real send
	 * ======================================================= */

	/** Numbers (1-based) of the items that have no heading. */
	public static function items_without_heading( array $draft ) {
		$missing = array();
		foreach ( array_values( $draft['items'] ) as $n => $it ) {
			if ( '' === trim( (string) ( $it['heading'] ?? '' ) ) ) {
				$missing[] = $n + 1;
			}
		}
		return $missing;
	}

	/** @return true|WP_Error */
	public static function validate( array $draft ) {
		$no_subject = '' === trim( $draft['subject'] );

		// A standalone template (fixed text, no {{content}}) ignores the items: only the subject is needed.
		if ( mcc_template_is_standalone( $draft['template'] ) ) {
			if ( $no_subject ) {
				/* translators: %s: what is missing */
				return new WP_Error( 'mcc_titles', sprintf( __( 'Fill in all title fields first. Missing: %s.', 'mc-composer' ), __( 'the subject', 'mc-composer' ) ) );
			}
			return true;
		}

		$missing    = self::items_without_heading( $draft );

		if ( $no_subject || $missing ) {
			$parts = array();
			if ( $no_subject ) {
				$parts[] = __( 'the subject', 'mc-composer' );
			}
			if ( $missing ) {
				/* translators: %s: item numbers, e.g. "2, 4" */
				$parts[] = sprintf( _n( 'the heading of item %s', 'the headings of items %s', count( $missing ), 'mc-composer' ), implode( ', ', $missing ) );
			}
			/* translators: %s: what is missing */
			return new WP_Error( 'mcc_titles', sprintf( __( 'Fill in all title fields first. Missing: %s.', 'mc-composer' ), implode( __( ' and ', 'mc-composer' ), $parts ) ) );
		}
		if ( ! $draft['items'] ) {
			return new WP_Error( 'mcc_no_items', __( 'Add at least one item first.', 'mc-composer' ) );
		}
		foreach ( array_values( $draft['items'] ) as $n => $it ) {
			foreach ( $it['buttons'] as $b ) {
				if ( '' === $b['label'] || '' === $b['url'] ) {
					/* translators: %d: item number */
					return new WP_Error( 'mcc_button', sprintf( __( 'Item %d has a button without text or without a link. Fill in both, or remove the button.', 'mc-composer' ), $n + 1 ) );
				}
			}
		}
		return true;
	}

	public static function is_ready() {
		return MCC_Api::from_settings()->is_configured() && get_option( 'mcc_list_id' ) && get_option( 'mcc_reply_to' );
	}

	public static function parse_emails( $list ) {
		$parts = is_array( $list ) ? $list : explode( ',', (string) $list );
		return array_values( array_unique( array_filter( array_map( 'sanitize_email', array_map( 'trim', $parts ) ) ) ) );
	}

	/* =========================================================
	 * Preview, test and send
	 * ======================================================= */

	/** Email HTML with the WordPress image URLs (nothing is uploaded). */
	public static function preview_html( array $draft ) {
		$content = MCC_Builder::items_to_html( $draft['items'] );
		return ( new MCC_Builder( null, false ) )->build( $draft['subject'], $draft['preheader'], $content, mcc_get_template( $draft['template'] ) );
	}

	/**
	 * Builds the HTML (uploading images and files to Mailchimp), then creates the
	 * campaign or reuses the unsent one from an earlier test, and fills it.
	 *
	 * @return array|WP_Error The Mailchimp campaign.
	 */
	private static function prepare_campaign( $uid, array &$draft ) {
		if ( ! self::is_ready() ) {
			return new WP_Error( 'mcc_settings', __( 'Finish the newsletter settings first: API key, audience and from address.', 'mc-composer' ) );
		}
		$api     = MCC_Api::from_settings();
		$content = MCC_Builder::items_to_html( $draft['items'] );
		$html    = ( new MCC_Builder( $api, true ) )->build( $draft['subject'], $draft['preheader'], $content, mcc_get_template( $draft['template'] ) );
		if ( is_wp_error( $html ) ) {
			return $html;
		}

		$list_id  = get_option( 'mcc_list_id' );
		$settings = array(
			'subject_line' => $draft['subject'],
			'preview_text' => $draft['preheader'],
			'title'        => $draft['subject'] . ' (' . wp_date( 'Y-m-d H:i' ) . ')',
			'from_name'    => get_option( 'mcc_from_name', get_bloginfo( 'name' ) ),
			'reply_to'     => get_option( 'mcc_reply_to' ),
		);

		$campaign = null;
		if ( $draft['campaign_id'] ) {
			$existing = $api->get_campaign( $draft['campaign_id'] );
			if ( ! is_wp_error( $existing ) && 'save' === ( $existing['status'] ?? '' ) ) {
				$campaign = $api->update_campaign( $draft['campaign_id'], $list_id, $settings );
			}
		}
		if ( ! $campaign ) {
			$campaign = $api->create_campaign( $list_id, $settings );
		}
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$draft['campaign_id'] = $campaign['id'];
		self::save_draft( $uid, $draft );

		$res = $api->set_content( $campaign['id'], $html );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $campaign;
	}

	/** @return array|WP_Error array( campaign_id, emails ) */
	public static function send_test( $uid, array $draft, array $emails ) {
		$ok = self::validate( $draft );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! $emails ) {
			return new WP_Error( 'mcc_no_emails', __( 'Enter at least one email address for the test.', 'mc-composer' ) );
		}
		$campaign = self::prepare_campaign( $uid, $draft );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$res = MCC_Api::from_settings()->send_test( $campaign['id'], $emails );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array( 'campaign_id' => $campaign['id'], 'emails' => $emails );
	}

	/** Sends to the whole audience, logs it and clears the draft. @return array|WP_Error */
	public static function send( $uid, array $draft ) {
		$ok = self::validate( $draft );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$campaign = self::prepare_campaign( $uid, $draft );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$res = MCC_Api::from_settings()->send( $campaign['id'] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$entry     = array(
			'id'          => $campaign['id'],
			'subject'     => $draft['subject'],
			'time'        => time(),
			'archive_url' => $campaign['long_archive_url'] ?? ( $campaign['archive_url'] ?? '' ),
		);
		$history   = get_option( 'mcc_history', array() );
		$history[] = $entry;
		update_option( 'mcc_history', array_slice( $history, -50 ), false );
		self::clear_draft( $uid );

		return $entry;
	}

	/* =========================================================
	 * Audience info (cached 10 minutes)
	 * ======================================================= */

	/** @return array|null array( id, name, count ) */
	public static function audience() {
		$list_id = get_option( 'mcc_list_id' );
		if ( ! $list_id ) {
			return null;
		}
		$lists = get_transient( 'mcc_lists' );
		if ( false === $lists ) {
			$api = MCC_Api::from_settings();
			if ( ! $api->is_configured() ) {
				return array( 'id' => $list_id, 'name' => $list_id, 'count' => null );
			}
			$res = $api->lists();
			if ( is_wp_error( $res ) ) {
				return array( 'id' => $list_id, 'name' => $list_id, 'count' => null );
			}
			$lists = $res['lists'] ?? array();
			set_transient( 'mcc_lists', $lists, 10 * MINUTE_IN_SECONDS );
		}
		foreach ( (array) $lists as $l ) {
			if ( ( $l['id'] ?? '' ) === $list_id ) {
				return array( 'id' => $list_id, 'name' => $l['name'], 'count' => (int) ( $l['stats']['member_count'] ?? 0 ) );
			}
		}
		return array( 'id' => $list_id, 'name' => $list_id, 'count' => null );
	}
}
