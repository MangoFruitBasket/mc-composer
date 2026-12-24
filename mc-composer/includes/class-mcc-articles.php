<?php
/**
 * Published articles for the "Pick article" button on the Write page:
 * title, header photo, a suggested intro and the link, newest first.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Articles {

	const PER_PAGE    = 20;
	const INTRO_WORDS = 45; // At most; shortened to the last whole sentence when possible.

	/** Answers the request of the article pop-up. */
	public static function ajax() {
		check_ajax_referer( 'mcc_articles' );
		if ( ! current_user_can( MCC_Admin::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$search = sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) );
		$page   = max( 1, absint( $_POST['page'] ?? 1 ) );
		wp_send_json_success( self::find( $search, $page ) );
	}

	/** @return array articles, more (true when there is a next page) */
	public static function find( $search, $page ) {
		$query = new WP_Query( array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'has_password'        => false,
			'ignore_sticky_posts' => true, // Sticky posts would break the order by date.
			'orderby'             => array( 'date' => 'DESC', 'ID' => 'DESC' ),
			'posts_per_page'      => self::PER_PAGE,
			'paged'               => $page,
			's'                   => $search,
		) );
		return array(
			'articles' => array_map( array( __CLASS__, 'article' ), $query->posts ),
			'more'     => $page < $query->max_num_pages,
		);
	}

	private static function article( WP_Post $post ) {
		$image = (int) get_post_thumbnail_id( $post );
		if ( $image && ! wp_attachment_is_image( $image ) ) {
			$image = 0;
		}
		return array(
			'title'   => self::plain( get_the_title( $post ) ),
			'date'    => get_the_date( '', $post ),
			'url'     => get_permalink( $post ),
			'intro'   => self::intro( $post ),
			'image'   => $image,
			'preview' => $image ? (string) wp_get_attachment_image_url( $image, 'medium' ) : '',
		);
	}

	/** The article's own excerpt, or else its first sentences. */
	private static function intro( WP_Post $post ) {
		$excerpt = self::plain( strip_shortcodes( $post->post_excerpt ) );
		if ( '' !== $excerpt ) {
			return $excerpt;
		}

		$html = strip_shortcodes( excerpt_remove_blocks( $post->post_content ) );
		// Tags of page builders that are not registered here, such as [vc_row] and [/vc_column].
		$html = preg_replace( '#\[/?[a-z][a-z0-9]*[_-][^\]]*\]|\[/[a-z][^\]]*\]|\[[a-z]\w*\s[^\]]*=[^\]]*\]#i', ' ', $html );
		// Headings, captions and tables are not running text.
		$html = preg_replace( '#<(h[1-6]|figure|table|script|style)\b.*?</\1>#is', ' ', $html );

		$words = preg_split( '/\s+/u', self::plain( $html ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $words || count( $words ) <= self::INTRO_WORDS ) {
			return implode( ' ', (array) $words );
		}
		$intro = implode( ' ', array_slice( $words, 0, self::INTRO_WORDS + 1 ) );
		// Whole sentences: up to the last sentence end that a capital letter or digit follows.
		if ( preg_match( '/^(.{60,}[.!?]["\'”’)]*)\s+["\'“‘(]*[\p{Lu}\d]/us', $intro, $m ) ) {
			return $m[1];
		}
		return rtrim( implode( ' ', array_slice( $words, 0, self::INTRO_WORDS ) ), ' ,;:.-–' ) . '…';
	}

	/** HTML to one line of plain text. */
	private static function plain( $html ) {
		$html = preg_replace( '#<br\b[^>]*>|</(p|div|li|h[1-6]|blockquote)>#i', ' ', $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}
}
