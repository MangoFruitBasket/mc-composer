<?php
/**
 * Templates use Mailchimp's *|TAGS|*. Mailchimp fills them in itself; for Laposta and for the
 * preview the plugin does it: feed blocks get their items here, and the other tags are
 * translated to Laposta's own tags or to plain text.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Tags {

	const FEED_BLOCK = '/\*\|FEEDBLOCK:(.+?)\|\*(.*?)\*\|END:FEEDBLOCK\|\*/s';
	const FEED_ITEMS = '/\*\|FEEDITEMS(?::\[(.*?)\])?\|\*(.*?)\*\|END:FEEDITEMS\|\*/s';
	const ANY_TAG    = '/\*\|(?:END:|IF:|ELSE:|ELSEIF:|IFNOT:)?[A-Z][A-Z0-9_]*(?::[^|]*)?\|\*/';

	/** Link tags: Mailchimp's href => Laposta's element. */
	const LINKS = array(
		'UNSUB'          => 'lp-unsubscribe',
		'UPDATE_PROFILE' => 'lp-editprofile',
		'ARCHIVE'        => 'lp-webversion',
	);

	/* ---------- feeds ---------- */

	/**
	 * Fills in the feed blocks.
	 *
	 * @param bool $strict true: a feed that cannot be read is an error.
	 *                     false (preview): that block keeps its tags.
	 * @return string|WP_Error
	 */
	public static function fill_feeds( $html, $strict = true ) {
		$error = null;
		$out   = preg_replace_callback( self::FEED_BLOCK, function ( $m ) use ( &$error, $strict ) {
			if ( $error ) {
				return $m[0];
			}
			$url  = html_entity_decode( trim( $m[1] ) );
			$feed = self::read_feed( $url );
			if ( is_wp_error( $feed ) ) {
				if ( $strict ) {
					/* translators: 1: feed address, 2: reason */
					$error = new WP_Error( 'mcc_feed', sprintf( __( 'The feed %1$s could not be read, so nothing was sent. %2$s', 'mc-composer' ), $url, $feed->get_error_message() ) );
				}
				return $m[0];
			}
			$body = preg_replace_callback( self::FEED_ITEMS, function ( $i ) use ( $feed ) {
				$count = preg_match( '/\$count=(\d+)/', $i[1], $c ) ? (int) $c[1] : 0;
				$rows  = '';
				foreach ( $feed->get_items( 0, $count ) as $item ) {
					$rows .= self::fill_item( $i[2], $item );
				}
				return $rows;
			}, $m[2] );
			return preg_replace_callback( '/\*\|FEED:(TITLE|URL|DESCRIPTION)\|\*/', function ( $t ) use ( $feed ) {
				switch ( $t[1] ) {
					case 'TITLE':
						return self::text( $feed->get_title() );
					case 'URL':
						return self::safe( esc_url( (string) $feed->get_permalink() ) );
				}
				return self::text( $feed->get_description() );
			}, $body );
		}, $html );

		if ( null === $out ) {
			return $strict ? new WP_Error( 'mcc_feed', __( 'The feed blocks in this template could not be filled in.', 'mc-composer' ) ) : $html;
		}
		return $error ? $error : $out;
	}

	/** @return SimplePie\SimplePie|WP_Error */
	private static function read_feed( $url ) {
		require_once ABSPATH . WPINC . '/feed.php';
		// WordPress keeps feeds for 12 hours; a newsletter needs the current items, in the feed's own order.
		$life  = function () { return MINUTE_IN_SECONDS; };
		$order = function ( $feed ) { $feed->enable_order_by_date( false ); };
		add_filter( 'wp_feed_cache_transient_lifetime', $life, 99 );
		add_action( 'wp_feed_options', $order, 99 );
		$feed = fetch_feed( $url );
		remove_filter( 'wp_feed_cache_transient_lifetime', $life, 99 );
		remove_action( 'wp_feed_options', $order, 99 );
		return $feed;
	}

	private static function fill_item( $row, $item ) {
		return preg_replace_callback( '/\*\|FEEDITEM:(TITLE|URL|CONTENT_TEXT|CONTENT_FULL|CONTENT|AUTHOR|DATE)(?::([^|]*))?\|\*/', function ( $m ) use ( $item ) {
			switch ( $m[1] ) {
				case 'TITLE':
					return self::text( $item->get_title() );
				case 'URL':
					return self::safe( esc_url( (string) $item->get_permalink() ) );
				case 'CONTENT_TEXT':
					return self::text( $item->get_description() );
				case 'CONTENT_FULL':
					return self::safe( wp_kses_post( (string) $item->get_content() ) );
				case 'CONTENT':
					return self::safe( wp_kses_post( (string) $item->get_description() ) );
				case 'AUTHOR':
					$author = $item->get_author();
					return $author ? self::text( $author->get_name() ) : '';
			}
			$time = (int) $item->get_date( 'U' );
			return $time ? esc_html( wp_date( empty( $m[2] ) ? get_option( 'date_format' ) : $m[2], $time ) ) : '';
		}, $row );
	}

	/** Feed text (which can hold HTML and entities) as plain, escaped text. */
	private static function text( $html ) {
		$plain = html_entity_decode( wp_strip_all_tags( (string) $html, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return self::safe( esc_html( $plain ) );
	}

	/** Text from a feed must never work as a Mailchimp tag or a Laposta variable. */
	private static function safe( $html ) {
		return str_replace( array( '*|', '{{' ), array( '&#42;&#124;', '&#123;&#123;' ), $html );
	}

	/* ---------- the other tags, for Laposta ---------- */

	/** @return string|WP_Error */
	public static function for_laposta( $html, $subject ) {
		foreach ( self::LINKS as $tag => $element ) {
			$html = preg_replace_callback( '#<a\b([^>]*?)\shref=("|\')\s*\*\|' . $tag . '\|\*\s*\2([^>]*)>(.*?)</a>#is', function ( $m ) use ( $element ) {
				// Laposta makes the link itself, so the look moves to a span inside it.
				$style = preg_match( '/\sstyle=("[^"]*"|\'[^\']*\')/i', $m[1] . $m[3], $s ) ? ' style=' . $s[1] : '';
				return "<$element><span$style>{$m[4]}</span></$element>";
			}, $html );
		}

		$name    = (string) get_option( 'mcc_laposta_from_name', get_bloginfo( 'name' ) );
		$address = trim( (string) get_option( 'mcc_laposta_address', '' ) );
		if ( '' === $address && preg_match( '/\*\|LIST:ADDRESS(LINE)?\|\*/', $html ) ) {
			return new WP_Error( 'mcc_laposta_address', __( 'This template shows your postal address. Fill it in under Newsletter → Settings → Laposta first.', 'mc-composer' ) );
		}

		$html = strtr( $html, array(
			'*|MC:SUBJECT|*'       => esc_html( $subject ),
			'*|CURRENT_YEAR|*'     => esc_html( wp_date( 'Y' ) ),
			'*|LIST:COMPANY|*'     => esc_html( $name ),
			'*|LIST:ADDRESS|*'     => esc_html( $address ),
			'*|LIST:ADDRESSLINE|*' => esc_html( $address ),
			'*|REWARDS|*'          => '', // Mailchimp's badge. Laposta adds its own footer on the free plan.
		) );
		$html = preg_replace_callback( '/\*\|DATE:([^|]*)\|\*/', function ( $m ) {
			return esc_html( wp_date( $m[1] ) );
		}, $html );

		$left = self::unknown( $html );
		if ( $left ) {
			/* translators: %s: list of tags */
			return new WP_Error( 'mcc_laposta_tags', sprintf( __( 'These Mailchimp tags do not work with Laposta: %s. Remove them, or send this one with Mailchimp.', 'mc-composer' ), implode( ', ', $left ) ) );
		}
		return $html;
	}

	/** @return string[] The Mailchimp tags still in the HTML. */
	private static function unknown( $html ) {
		return preg_match_all( self::ANY_TAG, $html, $m ) ? array_values( array_unique( $m[0] ) ) : array();
	}
}
