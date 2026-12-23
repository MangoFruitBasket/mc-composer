<?php
/**
 * The newsletter work itself: drafts, checks, preview, test and send.
 * Used by the Write page in wp-admin and by the AI abilities (MCP), so both behave the same.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Service {

	const PROVIDERS = array( 'mailchimp' => 'Mailchimp', 'laposta' => 'Laposta' );

	/* =========================================================
	 * Drafts (per WordPress user, each in its own user meta row)
	 * ======================================================= */

	const DRAFT_PREFIX = 'mcc_draft_';
	const OPEN_DRAFT   = 'mcc_open_draft'; // Id of the draft this user worked on last.

	private static function new_draft_id() {
		return strtolower( wp_generate_password( 16, false, false ) );
	}

	/** Fills in what is missing in a stored draft; an empty array gives a new newsletter. */
	private static function complete_draft( $uid, array $d ) {
		$user = get_userdata( $uid );
		$d    = wp_parse_args( $d, array(
			'subject'     => '',
			'preheader'   => '',
			'items'       => array(),
			'template'    => '',
			'test_emails' => $user ? $user->user_email : '',
			'campaign_id' => '', // Mailchimp campaign of the last test.
			'laposta_id'  => '', // Laposta campaign of the last test.
			'provider'    => '', // Which service sends it; '' = not chosen yet.
			'draft_id'    => '', // Recognises this newsletter, so it cannot be sent twice.
			'updated'     => 0,  // When it was last saved.
			'send_date'   => '', // Planned moment in the site's time zone (Y-m-d and H:i); both empty = send right away.
			'send_time'   => '',
		) );
		if ( '' === $d['draft_id'] ) {
			$d['draft_id'] = self::new_draft_id();
		}
		$all = mcc_get_templates();
		if ( ! isset( $all[ $d['template'] ] ) ) {
			$d['template'] = mcc_default_template_id();
		}
		return $d;
	}

	/** Up to version 0.10 every user had one draft, in mcc_draft: move it into the list and keep it open. */
	private static function migrate_draft( $uid ) {
		$d = get_user_meta( $uid, 'mcc_draft', true );
		if ( ! is_array( $d ) || ! $d ) {
			return;
		}
		// Drafts from version 0.2 had one free-text message: turn it into one item.
		if ( empty( $d['items'] ) && ! empty( $d['content'] ) ) {
			$d['items'] = array( array( 'heading' => '', 'text' => $d['content'], 'image' => 0, 'buttons' => array() ) );
		}
		unset( $d['content'] );
		$d = self::complete_draft( $uid, $d );
		if ( self::is_sent( $d['draft_id'] ) ) {
			$d = self::as_new( $d ); // Written further after sending, so it is a different newsletter.
		}
		self::store_draft( $uid, $d ); // Also without a subject: nothing may get lost in the update.
		self::open_draft( $uid, $d['draft_id'] );
		delete_user_meta( $uid, 'mcc_draft' );
	}

	/** Whether this newsletter already went out. */
	public static function is_sent( $draft_id ) {
		$mark = MCC_Send_Guard::get( $draft_id );
		return $mark && 'sent' === $mark['state'];
	}

	/** The same text and settings as a separate, unsent newsletter. */
	public static function as_new( array $draft ) {
		return array( 'draft_id' => self::new_draft_id(), 'campaign_id' => '', 'laposta_id' => '' ) + $draft;
	}

	/** All saved drafts of a user, last saved first. @return array draft_id => draft */
	public static function drafts( $uid ) {
		self::migrate_draft( $uid );
		$drafts = array();
		foreach ( (array) get_user_meta( $uid ) as $key => $values ) {
			$d = 0 === strpos( $key, self::DRAFT_PREFIX ) ? maybe_unserialize( $values[0] ) : null;
			if ( ! is_array( $d ) || empty( $d['draft_id'] ) ) {
				continue;
			}
			// A second tab can write a draft back just after it was sent.
			if ( self::is_sent( $d['draft_id'] ) ) {
				self::delete_draft( $uid, $d['draft_id'] );
				continue;
			}
			$drafts[ $d['draft_id'] ] = self::complete_draft( $uid, $d );
		}
		uasort( $drafts, function ( $a, $b ) {
			return $b['updated'] <=> $a['updated'];
		} );
		return $drafts;
	}

	/** A new, empty newsletter. It is not in the list until it is saved. */
	public static function new_draft( $uid ) {
		return self::complete_draft( $uid, array() );
	}

	/**
	 * @param string $id Draft id; '' = the draft this user worked on last, or else a new one.
	 * @return array|null Null when there is no draft with this id.
	 */
	public static function get_draft( $uid, $id = '' ) {
		$drafts = self::drafts( $uid );
		if ( '' !== $id ) {
			return $drafts[ $id ] ?? null;
		}
		return $drafts[ (string) get_user_meta( $uid, self::OPEN_DRAFT, true ) ] ?? self::new_draft( $uid );
	}

	/** Marks a draft as the one to show when the Write page opens; '' = start with a new one. */
	public static function open_draft( $uid, $id ) {
		if ( '' === $id ) {
			delete_user_meta( $uid, self::OPEN_DRAFT );
		} else {
			update_user_meta( $uid, self::OPEN_DRAFT, $id );
		}
	}

	/** Saves a draft. The subject is its name in the list, so it is required. @return true|WP_Error */
	public static function save_draft( $uid, array $draft ) {
		if ( '' === trim( $draft['subject'] ) ) {
			return new WP_Error( 'mcc_subject', __( 'Fill in the subject first. It is the name of the draft.', 'mc-composer' ) );
		}
		self::store_draft( $uid, $draft );
		return true;
	}

	private static function store_draft( $uid, array $draft ) {
		$draft['updated'] = time();
		// WordPress strips slashes from meta values, so add them first.
		update_user_meta( $uid, self::DRAFT_PREFIX . $draft['draft_id'], wp_slash( $draft ) );
	}

	public static function delete_draft( $uid, $id ) {
		delete_user_meta( $uid, self::DRAFT_PREFIX . $id );
		if ( get_user_meta( $uid, self::OPEN_DRAFT, true ) === $id ) {
			self::open_draft( $uid, '' );
		}
	}

	/** Name of a draft in the list. Only a draft from before version 0.11 can be without a subject. */
	public static function draft_label( array $draft ) {
		return '' !== trim( $draft['subject'] ) ? $draft['subject'] : __( '(no subject yet)', 'mc-composer' );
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

	/**
	 * When the draft is to be sent.
	 *
	 * @return int|WP_Error Timestamp, or 0 = right away. An error when the moment is incomplete, does
	 *                      not exist or has passed: that must never turn into sending right away.
	 */
	public static function planned_time( array $draft ) {
		$date = $draft['send_date'];
		$time = $draft['send_time'];
		if ( '' === $date && '' === $time ) {
			return 0;
		}
		if ( '' === $date || '' === $time ) {
			return new WP_Error( 'mcc_plan', __( 'Fill in both the date and the time to plan the newsletter, or clear both to send it right away.', 'mc-composer' ) );
		}
		$at = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', "$date $time", wp_timezone() );
		// A date like 31 February, or the hour that is skipped when summer time starts, comes back different.
		if ( ! $at || $at->format( 'Y-m-d H:i' ) !== "$date $time" ) {
			return new WP_Error( 'mcc_plan', __( 'This date and time do not exist. Choose another moment to send the newsletter.', 'mc-composer' ) );
		}
		if ( $at->getTimestamp() <= time() ) {
			/* translators: %s: date and time */
			return new WP_Error( 'mcc_plan_past', sprintf( __( 'The planned moment, %s, has passed. Choose a new date and time, or clear them to send right away.', 'mc-composer' ), self::format_time( $at->getTimestamp() ) ) );
		}
		return $at->getTimestamp();
	}

	/** Whether the draft was meant to go out at a moment that has passed. */
	public static function plan_expired( array $draft ) {
		$at = self::planned_time( $draft );
		return is_wp_error( $at ) && 'mcc_plan_past' === $at->get_error_code();
	}

	/** Date and time in the site's format and time zone. */
	public static function format_time( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/** Whether Mailchimp is set up. */
	public static function is_ready() {
		return MCC_Api::from_settings()->is_configured() && get_option( 'mcc_list_id' ) && get_option( 'mcc_reply_to' );
	}

	/** Whether Laposta is switched on and set up. */
	public static function laposta_ready() {
		return '1' === get_option( 'mcc_laposta_on' ) && MCC_Laposta::from_settings()->is_configured()
			&& get_option( 'mcc_laposta_list_id' ) && get_option( 'mcc_laposta_from_name' ) && get_option( 'mcc_laposta_from_email' );
	}

	/** @return string[] Ids of the services that can send now. */
	public static function ready_providers() {
		return array_keys( array_filter( array(
			'mailchimp' => self::is_ready(),
			'laposta'   => self::laposta_ready(),
		) ) );
	}

	/** The service a draft goes out with: the chosen one, or the only one that is set up. '' = still to choose. */
	public static function provider( array $draft ) {
		$chosen = $draft['provider'] ?? '';
		if ( isset( self::PROVIDERS[ $chosen ] ) ) {
			return $chosen;
		}
		$ready = self::ready_providers();
		return 1 === count( $ready ) ? $ready[0] : '';
	}

	/** @return string|WP_Error The service to use for a test or a real send. */
	private static function usable_provider( array $draft ) {
		$ready    = self::ready_providers();
		$provider = self::provider( $draft );
		if ( ! $ready ) {
			return new WP_Error( 'mcc_settings', __( 'Finish the newsletter settings first: API key, audience and from address.', 'mc-composer' ) );
		}
		if ( '' === $provider ) {
			return new WP_Error( 'mcc_provider', __( 'Choose Mailchimp or Laposta first.', 'mc-composer' ) );
		}
		if ( ! in_array( $provider, $ready, true ) ) {
			/* translators: %s: Mailchimp or Laposta */
			return new WP_Error( 'mcc_settings', sprintf( __( '%s is not set up yet. Finish it in the settings, or choose the other one.', 'mc-composer' ), self::PROVIDERS[ $provider ] ) );
		}
		return $provider;
	}

	public static function parse_emails( $list ) {
		$parts = is_array( $list ) ? $list : explode( ',', (string) $list );
		return array_values( array_unique( array_filter( array_map( 'sanitize_email', array_map( 'trim', $parts ) ) ) ) );
	}

	/* =========================================================
	 * Preview, test and send
	 * ======================================================= */

	/** Email HTML with the WordPress image URLs (nothing is uploaded). */
	private static function local_html( array $draft ) {
		$content = MCC_Builder::items_to_html( $draft['items'] );
		return ( new MCC_Builder( null, false ) )->build( $draft['subject'], $draft['preheader'], $content, mcc_get_template( $draft['template'] ) );
	}

	/** The email with the feed items filled in, as far as the feeds can be read. */
	public static function preview_html( array $draft ) {
		$html = self::local_html( $draft );
		return is_wp_error( $html ) ? $html : MCC_Tags::fill_feeds( $html, false );
	}

	/** The email as Laposta gets it: images on this site (large ones shrunk), feeds filled in, Laposta's own tags. @return string|WP_Error */
	private static function laposta_html( array $draft ) {
		$html = self::local_html( $draft );
		if ( ! is_wp_error( $html ) ) {
			// Laposta has no separate field for the preview text, so it must be in the email itself.
			if ( '' !== $draft['preheader'] && false === strpos( mcc_get_template( $draft['template'] ), '{{preheader}}' ) ) {
				$hidden = '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">' . esc_html( $draft['preheader'] ) . '</div>';
				$html   = preg_replace_callback( '/<body\b[^>]*>/i', function ( $m ) use ( $hidden ) {
					return $m[0] . $hidden;
				}, $html, 1 );
			}
			$html = MCC_Tags::fill_feeds( ( new MCC_Builder( null, false ) )->shrink_images( $html ) );
		}
		return is_wp_error( $html ) ? $html : MCC_Tags::for_laposta( $html, $draft['subject'] );
	}

	/**
	 * Builds the HTML (uploading images and files to Mailchimp), then creates the
	 * campaign or reuses the unsent one from an earlier test, and fills it.
	 *
	 * @return array|WP_Error The Mailchimp campaign.
	 */
	private static function prepare_campaign( $uid, array &$draft ) {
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

	/**
	 * The same for Laposta: creates the campaign, or reuses the one from an earlier test.
	 *
	 * @return array|WP_Error The Laposta campaign, with a 'report' of problems in the HTML.
	 */
	private static function prepare_laposta( $uid, array &$draft ) {
		$html = self::laposta_html( $draft );
		if ( is_wp_error( $html ) ) {
			return $html;
		}
		$api    = MCC_Laposta::from_settings();
		$from   = get_option( 'mcc_laposta_from_email' );
		$reply  = get_option( 'mcc_laposta_reply_to' );
		$fields = array(
			'name'      => $draft['subject'] . ' (' . wp_date( 'Y-m-d H:i' ) . ')',
			'subject'   => $draft['subject'],
			'from'      => array( 'name' => get_option( 'mcc_laposta_from_name' ), 'email' => $from ),
			'reply_to'  => $reply ? $reply : $from,
			'list_ids'  => array( get_option( 'mcc_laposta_list_id' ) ),
		);

		$campaign = null;
		if ( $draft['laposta_id'] ) {
			$existing = $api->get_campaign( $draft['laposta_id'] );
			if ( is_wp_error( $existing ) ) {
				// Code 203: deleted in Laposta, so make a new one. Anything else is a real problem.
				if ( 203 !== ( $existing->get_error_data()['code'] ?? 0 ) ) {
					return $existing;
				}
			} elseif ( ! MCC_Laposta::is_sent( $existing ) ) {
				$campaign = $api->update_campaign( $draft['laposta_id'], $fields );
			}
		}
		if ( ! $campaign ) {
			$campaign = $api->create_campaign( $fields );
		}
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$draft['laposta_id'] = $campaign['campaign_id'];
		self::save_draft( $uid, $draft );

		$content = $api->set_content( $campaign['campaign_id'], $html );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		$campaign['report'] = (array) ( $content['report'] ?? array() );
		return $campaign;
	}

	/** Laposta's remarks about the HTML, in words. @return string[] */
	private static function laposta_warnings( array $report ) {
		$w = array();
		if ( ! empty( $report['no_unsubscribe'] ) || ! empty( $report['empty_unsubscribe'] ) ) {
			$w[] = __( 'Laposta did not recognise the unsubscribe link in this template and adds its own. Check the footer of the test.', 'mc-composer' );
		}
		if ( ! empty( $report['images'] ) ) {
			/* translators: %s: image addresses */
			$w[] = sprintf( __( 'Laposta could not load these images: %s.', 'mc-composer' ), implode( ', ', (array) $report['images'] ) );
		}
		if ( ! empty( $report['css'] ) ) {
			/* translators: %s: style sheet addresses */
			$w[] = sprintf( __( 'Laposta could not load these style sheets: %s.', 'mc-composer' ), implode( ', ', (array) $report['css'] ) );
		}
		if ( ! empty( $report['javascript'] ) || ! empty( $report['flash'] ) ) {
			$w[] = __( 'Laposta removed scripts from the email.', 'mc-composer' );
		}
		return $w;
	}

	/** @return array|WP_Error array( campaign_id, emails, provider, warnings ) */
	public static function send_test( $uid, array $draft, array $emails ) {
		$ok = self::validate( $draft );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! $emails ) {
			return new WP_Error( 'mcc_no_emails', __( 'Enter at least one email address for the test.', 'mc-composer' ) );
		}
		$provider = self::usable_provider( $draft );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		if ( 'laposta' === $provider ) {
			return self::send_test_laposta( $uid, $draft, $emails );
		}
		$campaign = self::prepare_campaign( $uid, $draft );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$res = MCC_Api::from_settings()->send_test( $campaign['id'], $emails );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array( 'campaign_id' => $campaign['id'], 'emails' => $emails, 'provider' => 'mailchimp', 'warnings' => array() );
	}

	private static function send_test_laposta( $uid, array $draft, array $emails ) {
		$campaign = self::prepare_laposta( $uid, $draft );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$done = array();
		foreach ( $emails as $email ) {
			$res = MCC_Laposta::from_settings()->send_test( $campaign['campaign_id'], $email );
			if ( is_wp_error( $res ) ) {
				if ( ! $done ) {
					return $res;
				}
				/* translators: 1: addresses, 2: address, 3: reason */
				return new WP_Error( 'mcc_test_part', sprintf( __( 'The test was sent to %1$s, but not to %2$s. %3$s', 'mc-composer' ), implode( ', ', $done ), $email, $res->get_error_message() ) );
			}
			$done[] = $email;
		}
		return array(
			'campaign_id' => $campaign['campaign_id'],
			'emails'      => $emails,
			'provider'    => 'laposta',
			'warnings'    => self::laposta_warnings( $campaign['report'] ),
		);
	}

	/**
	 * Sends to the whole audience, or plans that with Laposta. Logs it and removes the draft.
	 *
	 * @return array|WP_Error The log entry, with 'planned' = true when it goes out later.
	 */
	public static function send( $uid, array $draft ) {
		$ok = self::validate( $draft );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$provider = self::usable_provider( $draft );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		$at = self::planned_time( $draft );
		if ( is_wp_error( $at ) ) {
			return $at;
		}
		if ( 'laposta' === $provider ) {
			return self::send_laposta( $uid, $draft, $at );
		}
		if ( $at ) {
			return new WP_Error( 'mcc_plan', __( 'Planning only works with Laposta. Choose Laposta, or clear the date and time to send right away.', 'mc-composer' ) );
		}

		// Already sent (or perhaps sent), for example from another open tab.
		$mark = MCC_Send_Guard::get( $draft['draft_id'] );
		if ( $mark ) {
			return 'sent' === $mark['state'] ? self::already_sent() : self::send_unclear();
		}

		$campaign = self::prepare_campaign( $uid, $draft );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$res = MCC_Api::from_settings()->send( $campaign['id'] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		MCC_Send_Guard::record( $draft['draft_id'], 'mailchimp', $campaign['id'] );

		return self::log_sent( $uid, $draft, 'mailchimp', $campaign['id'], $campaign['long_archive_url'] ?? ( $campaign['archive_url'] ?? '' ) );
	}

	public static function already_sent() {
		return new WP_Error( 'mcc_already_sent', __( 'This newsletter was already sent or planned, so it was not sent again. Choose New newsletter to write another one.', 'mc-composer' ) );
	}

	private static function send_unclear() {
		return new WP_Error( 'mcc_send_unclear', __( 'Laposta did not confirm the sending, so it is not certain whether this newsletter went out. Check it in Laposta before you try again.', 'mc-composer' ) );
	}

	/**
	 * Laposta sends again on every call, so a send is claimed first and only released
	 * when Laposta clearly refused it.
	 */
	private static function send_laposta( $uid, array $draft, $at ) {
		$api  = MCC_Laposta::from_settings();
		$mark = MCC_Send_Guard::get( $draft['draft_id'] );

		if ( $mark && 'sent' === $mark['state'] ) {
			return self::already_sent();
		}
		if ( $mark ) {
			// An earlier attempt never got an answer: ask Laposta what became of it.
			$earlier = $api->get_campaign( $mark['campaign_id'] );
			if ( ! is_wp_error( $earlier ) && MCC_Laposta::is_sent( $earlier ) ) {
				$when = MCC_Laposta::send_time( $earlier );
				return self::finish_laposta( $uid, $draft, $earlier, $when > time() + MINUTE_IN_SECONDS ? $when : 0 );
			}
			if ( is_wp_error( $earlier ) || time() - $mark['time'] < MCC_Send_Guard::WAIT ) {
				return self::send_unclear();
			}
			if ( ! MCC_Send_Guard::release( $draft['draft_id'], $mark ) ) {
				return self::send_unclear();
			}
		}

		$campaign = self::prepare_laposta( $uid, $draft );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$at = self::planned_time( $draft ); // Building the email takes a while: the moment can have passed by now.
		if ( is_wp_error( $at ) ) {
			return $at;
		}
		$id = $campaign['campaign_id'];
		if ( ! MCC_Send_Guard::claim( $draft['draft_id'], 'laposta', $id ) ) {
			$mark = MCC_Send_Guard::get( $draft['draft_id'] );
			return $mark && 'sent' === $mark['state'] ? self::already_sent() : self::send_unclear();
		}
		$res = $api->send( $id, $at );
		if ( is_wp_error( $res ) ) {
			$status = (int) ( $res->get_error_data()['status'] ?? 0 );
			if ( $status >= 400 && $status < 500 ) {
				MCC_Send_Guard::release( $draft['draft_id'], MCC_Send_Guard::get( $draft['draft_id'] ) );
				return $res;
			}
			$check = $api->get_campaign( $id );
			if ( is_wp_error( $check ) || ! MCC_Laposta::is_sent( $check ) ) {
				return self::send_unclear();
			}
			$campaign = $check;
		} else {
			$campaign = array_filter( (array) ( $res['campaign'] ?? array() ) ) + $campaign;
		}
		// Laposta's own time counts, so that the page never shows another moment than the real one.
		$when = $at ? MCC_Laposta::send_time( $campaign ) : 0;
		return self::finish_laposta( $uid, $draft, $campaign, $when ? $when : $at );
	}

	/** @param int $at When it goes out; 0 = it is being sent now. */
	private static function finish_laposta( $uid, array $draft, array $campaign, $at ) {
		MCC_Send_Guard::record( $draft['draft_id'], 'laposta', $campaign['campaign_id'] );
		if ( $at ) {
			return self::log_planned( $uid, $draft, $campaign, $at );
		}
		return self::log_sent( $uid, $draft, 'laposta', $campaign['campaign_id'], $campaign['web'] ?? '' );
	}

	private static function log_sent( $uid, array $draft, $provider, $id, $url ) {
		$entry = array(
			'id'          => $id,
			'subject'     => $draft['subject'],
			'time'        => time(),
			'archive_url' => $url,
			'provider'    => $provider,
		);
		self::add_history( $entry );
		self::delete_draft( $uid, $draft['draft_id'] );

		return $entry;
	}

	private static function add_history( array $entry ) {
		$history   = get_option( 'mcc_history', array() );
		$history[] = $entry;
		update_option( 'mcc_history', array_slice( $history, -50 ), false );
	}

	/* =========================================================
	 * Planned with Laposta: kept apart, with the draft, until they are sent
	 * ======================================================= */

	private static function log_planned( $uid, array $draft, array $campaign, $at ) {
		$entry   = array(
			'id'       => $campaign['campaign_id'],
			'subject'  => $draft['subject'],
			'time'     => $at,
			'provider' => 'laposta',
			'planned'  => true,
			'draft'    => $draft,
		);
		$planned = get_option( 'mcc_planned', array() );
		$planned[ $entry['id'] ] = $entry;
		update_option( 'mcc_planned', $planned, false );
		self::delete_draft( $uid, $draft['draft_id'] );

		return $entry;
	}

	private static function forget_planned( $id ) {
		$planned = get_option( 'mcc_planned', array() );
		unset( $planned[ $id ] );
		update_option( 'mcc_planned', $planned, false );
	}

	/**
	 * The planned newsletters, first one first. The ones that went out move to the history.
	 *
	 * @return array id => entry, with 'status': planned, waiting (moment passed, not sent yet),
	 *               gone (deleted in Laposta) or unknown (Laposta gave no answer).
	 */
	public static function planned() {
		$planned = get_option( 'mcc_planned', array() );
		foreach ( $planned as $id => $p ) {
			$planned[ $id ]['status'] = 'planned';
			if ( $p['time'] > time() ) {
				continue;
			}
			$campaign = MCC_Laposta::from_settings()->get_campaign( $id );
			if ( MCC_Laposta::is_gone( $campaign ) ) {
				$planned[ $id ]['status'] = 'gone';
			} elseif ( is_wp_error( $campaign ) ) {
				$planned[ $id ]['status'] = 'unknown';
			} elseif ( MCC_Laposta::has_started( $campaign ) ) {
				self::forget_planned( $id );
				self::add_history( array(
					'id'          => $id,
					'subject'     => $p['subject'],
					'time'        => $p['time'],
					'archive_url' => $campaign['web'] ?? '',
					'provider'    => 'laposta',
				) );
				unset( $planned[ $id ] );
			} else {
				$planned[ $id ]['status'] = 'waiting';
			}
		}
		uasort( $planned, function ( $a, $b ) {
			return $a['time'] <=> $b['time'];
		} );
		return $planned;
	}

	/** Cancels a planned newsletter and puts it back in the drafts of this user. @return array|WP_Error The draft. */
	public static function cancel_planned( $uid, $id ) {
		$p = get_option( 'mcc_planned', array() )[ $id ] ?? null;
		if ( ! $p ) {
			return new WP_Error( 'mcc_plan', __( 'This newsletter is no longer planned.', 'mc-composer' ) );
		}
		$api      = MCC_Laposta::from_settings();
		$campaign = $api->get_campaign( $id );
		if ( ! MCC_Laposta::is_gone( $campaign ) ) {
			if ( is_wp_error( $campaign ) ) {
				return $campaign;
			}
			if ( MCC_Laposta::has_started( $campaign ) || abs( $p['time'] - time() ) < MINUTE_IN_SECONDS ) {
				return new WP_Error( 'mcc_plan', __( 'It is too late to cancel: this newsletter is being sent.', 'mc-composer' ) );
			}
			$res = $api->delete_campaign( $id );
			if ( is_wp_error( $res ) && ! MCC_Laposta::is_gone( $api->get_campaign( $id ) ) ) {
				/* translators: %s: reason */
				return new WP_Error( 'mcc_plan', sprintf( __( 'Cancelling did not work, so the newsletter may still go out. Try again or delete it in Laposta. %s', 'mc-composer' ), $res->get_error_message() ) );
			}
		}
		$draft = self::as_new( $p['draft'] );
		self::store_draft( $uid, $draft );
		self::open_draft( $uid, $draft['draft_id'] );
		self::forget_planned( $id );
		return $draft;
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

	/** The lists in Laposta (cached 10 minutes). @return array|WP_Error */
	public static function laposta_lists() {
		$lists = get_transient( 'mcc_laposta_lists' );
		if ( false === $lists ) {
			$lists = MCC_Laposta::from_settings()->lists();
			if ( ! is_wp_error( $lists ) ) {
				set_transient( 'mcc_laposta_lists', $lists, 10 * MINUTE_IN_SECONDS );
			}
		}
		return $lists;
	}

	/** Who gets the newsletter, for any service. @return array|null array( id, name, count ) */
	public static function recipients( $provider ) {
		if ( 'laposta' !== $provider ) {
			return self::audience();
		}
		$id    = get_option( 'mcc_laposta_list_id' );
		$lists = self::laposta_lists();
		foreach ( is_wp_error( $lists ) ? array() : $lists as $l ) {
			if ( $l['id'] === $id ) {
				return $l;
			}
		}
		return $id ? array( 'id' => $id, 'name' => $id, 'count' => null ) : null;
	}
}
