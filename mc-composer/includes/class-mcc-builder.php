<?php
/**
 * Turns the composer fields into the final email HTML: fills the template,
 * uploads images and attachments to Mailchimp's content studio and swaps in their URLs.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Builder {

	const MAX_IMAGE_BYTES = 1000000;   // Mailchimp's content studio limit for images is about 1 MB.
	const MAX_FILE_BYTES  = 10000000;  // ...and about 10 MB for other files.
	const MAX_IMAGE_WIDTH = 1200;

	private $api;
	private $upload;
	private $error = null;

	/**
	 * @param MCC_Api|null $api    Required when $upload is true.
	 * @param bool         $upload false = preview only, keep the WordPress URLs.
	 */
	public function __construct( $api, $upload = true ) {
		$this->api    = $api;
		$this->upload = $upload;
	}

	/** @return string|WP_Error */
	public function build( $subject, $preheader, $content, $template ) {
		$content = $this->captions( $content );
		$content = wpautop( $content );
		$content = $this->process_images( $content );
		if ( ! $this->error ) {
			$content = $this->process_links( $content );
		}
		if ( $this->error ) {
			return $this->error;
		}
		$content = $this->style_content( $content );

		$template = $this->template_assets( $template );
		if ( $this->error ) {
			return $this->error;
		}

		return strtr( $template, array(
			'{{subject}}'     => esc_html( $subject ),
			'{{preheader}}'   => esc_html( $preheader ),
			'{{content}}'     => $content,
			'{{attachments}}' => '', // Used by version 0.1 templates; files are buttons now.
		) );
	}

	/**
	 * {{asset:file.gif}} in a template points to uploads/mc-composer/ on this site.
	 * {{media:123}} points to attachment 123 in the media library (so a template can
	 * use images without a plugin update). When sending, the file is uploaded to
	 * Mailchimp (once, then cached); in the preview the WordPress URL is used.
	 */
	private function template_assets( $template ) {
		$template = preg_replace_callback( '/\{\{media:(\d+)\}\}/', function ( $m ) {
			$path = get_attached_file( (int) $m[1] );
			if ( $this->error || ! $path || ! file_exists( $path ) ) {
				return '';
			}
			if ( ! $this->upload ) {
				return esc_url( wp_get_attachment_url( (int) $m[1] ) );
			}
			$url = $this->upload_local( $path );
			if ( is_wp_error( $url ) ) {
				$this->error = $url;
				return '';
			}
			return esc_url( $url );
		}, $template );
		return preg_replace_callback( '/\{\{asset:([A-Za-z0-9._-]+)\}\}/', function ( $m ) {
			$path = mcc_asset_path( $m[1] );
			if ( $this->error || ! file_exists( $path ) ) {
				return '';
			}
			if ( ! $this->upload ) {
				return esc_url( mcc_asset_url( $m[1] ) );
			}
			$url = $this->upload_local( $path );
			if ( is_wp_error( $url ) ) {
				$this->error = $url;
				return '';
			}
			return esc_url( $url );
		}, $template );
	}

	/* ---------- message items → HTML ---------- */

	/**
	 * Turns the items from the Write page into one HTML message:
	 * heading, photo, text and buttons per item, with a divider between items.
	 *
	 * @param array $items Each: heading, text, image (attachment ID), buttons (label, url).
	 */
	public static function items_to_html( array $items ) {
		$parts = array();
		foreach ( $items as $it ) {
			$p = '';
			if ( '' !== trim( (string) ( $it['heading'] ?? '' ) ) ) {
				$p .= '<h2>' . esc_html( $it['heading'] ) . "</h2>\n\n";
			}
			$img_id = (int) ( $it['image'] ?? 0 );
			if ( $img_id ) {
				$url = wp_get_attachment_image_url( $img_id, 'large' );
				if ( ! $url ) {
					$url = wp_get_attachment_url( $img_id );
				}
				if ( $url ) {
					$alt = (string) get_post_meta( $img_id, '_wp_attachment_image_alt', true );
					$p  .= '<p><img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . "\" /></p>\n\n";
				}
			}
			if ( '' !== trim( (string) ( $it['text'] ?? '' ) ) ) {
				$p .= trim( $it['text'] ) . "\n\n";
			}
			foreach ( (array) ( $it['buttons'] ?? array() ) as $b ) {
				$label = trim( (string) ( $b['label'] ?? '' ) );
				$url   = trim( (string) ( $b['url'] ?? '' ) );
				if ( '' !== $label && '' !== $url ) {
					$p .= '<p><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . "</a></p>\n\n";
				}
			}
			if ( '' !== trim( $p ) ) {
				$parts[] = $p;
			}
		}
		return implode( "<hr />\n\n", $parts );
	}

	/* ---------- email styling of the message ---------- */

	const PAD   = 'padding-left:32px;padding-right:32px;';
	const GREEN = '#089469';
	const BLUE  = '#006492';

	/** [caption]<img> Text[/caption] → image paragraph + caption paragraph. */
	private function captions( $html ) {
		return preg_replace_callback( '#\[caption[^\]]*\](.*?)\[/caption\]#is', function ( $m ) {
			if ( preg_match( '#^\s*((?:<a\b[^>]*>\s*)?<img\b[^>]*>(?:\s*</a>)?)(.*)$#is', $m[1], $p ) ) {
				$text = trim( $p[2] );
				return $p[1] . ( '' !== $text ? "\n\n<p class=\"mcc-caption\">" . $text . '</p>' : '' );
			}
			return $m[1];
		}, $html );
	}

	/**
	 * Gives every top-level block inline email styles:
	 * - a paragraph with only an image (or linked image) → full width, edge to edge
	 * - a paragraph with only a link → a button
	 * - <hr> → a green/blue divider line
	 * - headings, text, lists, quotes → padded text with the club colours
	 */
	private function style_content( $html ) {
		if ( '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
			return $html;
		}

		$doc = new DOMDocument( '1.0', 'UTF-8' );
		$prev = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"?><div id="mcc-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$root = ( new DOMXPath( $doc ) )->query( '//div[@id="mcc-root"]' )->item( 0 );
		if ( ! $root ) {
			return $html;
		}

		$out = '';
		foreach ( iterator_to_array( $root->childNodes ) as $node ) {
			if ( XML_TEXT_NODE === $node->nodeType ) {
				$text = trim( $node->textContent );
				if ( '' !== $text ) {
					$out .= '<p class="mcc-pad" style="margin:0 0 16px;' . self::PAD . '">' . esc_html( $text ) . '</p>';
				}
				continue;
			}
			if ( XML_ELEMENT_NODE !== $node->nodeType ) {
				continue;
			}
			$out .= $this->style_block( $doc, $node );
		}
		return $out;
	}

	private function style_block( DOMDocument $doc, DOMElement $el ) {
		$tag = strtolower( $el->tagName );

		// Divider.
		if ( 'hr' === $tag ) {
			return '<div class="mcc-pad" style="padding:14px 32px 22px;"><div style="height:3px;line-height:3px;font-size:0;background:' . self::GREEN . ';background-image:linear-gradient(90deg,' . self::GREEN . ',' . self::BLUE . ');border-radius:3px;">&nbsp;</div></div>';
		}

		// An image (or linked image) directly at the top level: treat it like an image paragraph.
		if ( 'img' === $tag || ( 'a' === $tag && 1 === count( $this->element_children( $el ) ) && 'img' === strtolower( $this->element_children( $el )[0]->tagName ) ) ) {
			$wrap = $doc->createElement( 'p' );
			$el->parentNode->replaceChild( $wrap, $el );
			$wrap->appendChild( $el );
			$el  = $wrap;
			$tag = 'p';
		}

		if ( 'p' === $tag || 'div' === $tag || 'figure' === $tag ) {
			$kids = $this->element_children( $el );

			// Image alone (optionally inside a link): full width.
			$img = null;
			if ( 1 === count( $kids ) && '' === trim( $this->own_text( $el ) ) ) {
				$only = $kids[0];
				if ( 'img' === strtolower( $only->tagName ) ) {
					$img = $only;
				} elseif ( 'a' === strtolower( $only->tagName ) ) {
					$inner = $this->element_children( $only );
					if ( 1 === count( $inner ) && 'img' === strtolower( $inner[0]->tagName ) && '' === trim( $this->own_text( $only ) ) ) {
						$img = $inner[0];
					}
				}
			}
			if ( $img ) {
				$img->removeAttribute( 'height' );
				$img->removeAttribute( 'class' );
				$img->setAttribute( 'width', '600' );
				$img->setAttribute( 'style', 'display:block;width:100%;max-width:100%;height:auto;border:0;' );
				if ( ! $img->hasAttribute( 'alt' ) ) {
					$img->setAttribute( 'alt', '' );
				}
				return '<div style="margin:6px 0 18px;">' . $doc->saveHTML( $kids[0] ) . '</div>';
			}

			// Link alone: button.
			if ( 1 === count( $kids ) && 'a' === strtolower( $kids[0]->tagName ) && '' === trim( $this->own_text( $el ) )
				&& ! $this->element_children( $kids[0] ) && '' !== trim( $kids[0]->textContent ) ) {
				$href  = $kids[0]->getAttribute( 'href' );
				$class = ' ' . $kids[0]->getAttribute( 'class' ) . ' ';
				$icon  = ( false !== strpos( $class, ' mcc-file ' ) || preg_match( '/\.(pdf|docx?|xlsx?|pptx?|zip|txt|odt|ods)(\?|$)/i', $href ) ) ? '&#128196;&nbsp; ' : '';
				return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="mcc-pad" align="center" style="padding:4px 32px 22px;">'
					. '<table role="presentation" class="mcc-btn-table" cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="' . self::GREEN . '" style="background:' . self::GREEN . ';background-image:linear-gradient(90deg,' . self::GREEN . ',' . self::BLUE . ');border-radius:10px;">'
					. '<a class="mcc-btn-a" href="' . esc_url( $href ) . '" target="_blank" style="display:inline-block;padding:14px 26px;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;">'
					. $icon . esc_html( trim( $kids[0]->textContent ) ) . '</a></td></tr></table></td></tr></table>';
			}

			// Caption under an image.
			if ( false !== strpos( ' ' . $el->getAttribute( 'class' ) . ' ', ' mcc-caption ' ) ) {
				$el->setAttribute( 'style', 'margin:-10px 0 18px;' . self::PAD . 'font-size:13px;line-height:1.45;color:#6b7c76;text-align:center;font-style:italic;' );
				$el->setAttribute( 'class', 'mcc-pad' );
				return $doc->saveHTML( $el );
			}
		}

		$styles = array(
			'h1'         => 'margin:0 0 12px;padding-top:22px;font-size:26px;line-height:1.25;font-weight:bold;color:#0d3b2e;',
			'h2'         => 'margin:0 0 12px;padding-top:22px;font-size:23px;line-height:1.25;font-weight:bold;color:#0d3b2e;',
			'h3'         => 'margin:0 0 10px;padding-top:16px;font-size:19px;line-height:1.3;font-weight:bold;color:' . self::BLUE . ';',
			'h4'         => 'margin:0 0 8px;padding-top:12px;font-size:16px;line-height:1.3;font-weight:bold;color:' . self::BLUE . ';',
			'ul'         => 'margin:0 0 16px;padding-left:52px;padding-right:32px;',
			'ol'         => 'margin:0 0 16px;padding-left:52px;padding-right:32px;',
			'blockquote' => 'margin:0 32px 16px;padding:12px 16px;border-left:4px solid ' . self::GREEN . ';background:#f5faf8;border-radius:0 8px 8px 0;font-style:italic;',
		);

		if ( isset( $styles[ $tag ] ) ) {
			$style = $styles[ $tag ];
			if ( in_array( $tag, array( 'h1', 'h2', 'h3', 'h4' ), true ) ) {
				$style .= self::PAD;
			}
		} else {
			$style = 'margin:0 0 16px;' . self::PAD;
		}
		$align = $this->text_align( $el );
		$el->setAttribute( 'style', $style . $align . 'font-family:Arial,Helvetica,sans-serif;' );
		if ( 'blockquote' !== $tag ) {
			$el->setAttribute( 'class', 'mcc-pad' );
		}

		// Inline links in the club colour; inline images stay inside the column.
		foreach ( iterator_to_array( $el->getElementsByTagName( 'a' ) ) as $a ) {
			if ( ! $a->hasAttribute( 'style' ) ) {
				$a->setAttribute( 'style', 'color:' . self::GREEN . ';font-weight:bold;text-decoration:underline;' );
			}
		}
		foreach ( iterator_to_array( $el->getElementsByTagName( 'li' ) ) as $li ) {
			$li->setAttribute( 'style', 'margin:0 0 6px;' );
		}

		return $doc->saveHTML( $el );
	}

	/** Keeps the editor's left/center/right alignment. */
	private function text_align( DOMElement $el ) {
		$style = $el->getAttribute( 'style' );
		if ( preg_match( '/text-align:\s*(left|center|right)/i', $style, $m ) ) {
			return 'text-align:' . strtolower( $m[1] ) . ';';
		}
		return '';
	}

	private function element_children( DOMElement $el ) {
		$kids = array();
		foreach ( $el->childNodes as $c ) {
			if ( XML_ELEMENT_NODE === $c->nodeType && 'br' !== strtolower( $c->tagName ) ) {
				$kids[] = $c;
			}
		}
		return $kids;
	}

	private function own_text( DOMElement $el ) {
		$t = '';
		foreach ( $el->childNodes as $c ) {
			if ( XML_TEXT_NODE === $c->nodeType ) {
				$t .= $c->textContent;
			}
		}
		return str_replace( "\xC2\xA0", '', $t );
	}

	/* ---------- images inside the message ---------- */

	private function process_images( $html ) {
		return preg_replace_callback( '/<img\b[^>]*>/i', function ( $m ) {
			$tag = $m[0];
			if ( $this->error ) {
				return $tag;
			}

			// srcset/sizes point at WordPress copies; email clients don't need them.
			$tag = preg_replace( '/\s(srcset|sizes)=("[^"]*"|\'[^\']*\')/i', '', $tag );

			if ( ! preg_match( '/\ssrc=("|\')(.*?)\1/i', $tag, $src ) ) {
				return $tag;
			}

			if ( $this->upload ) {
				$path = $this->url_to_path( html_entity_decode( $src[2] ) );
				if ( $path ) {
					$url = $this->upload_local( $path );
					if ( is_wp_error( $url ) ) {
						$this->error = $url;
						return $tag;
					}
					$tag = str_replace( $src[0], ' src="' . esc_url( $url ) . '"', $tag );
				}
				// Images from other sites are left as they are.
			}

			// Keep images inside the email width on phones.
			if ( ! preg_match( '/\sstyle=/i', $tag ) ) {
				$tag = preg_replace( '/^<img\b/i', '<img style="max-width:100%;height:auto;border:0;"', $tag );
			}
			return $tag;
		}, $html );
	}

	/** Maps a URL in wp-content/uploads to its file on disk, or returns null. */
	private function url_to_path( $url ) {
		$uploads = wp_get_upload_dir();
		$base    = set_url_scheme( $uploads['baseurl'], 'https' );
		$url     = strtok( set_url_scheme( $url, 'https' ), '?#' );

		if ( 0 !== strpos( $url, $base . '/' ) ) {
			return null;
		}
		$rel  = rawurldecode( substr( $url, strlen( $base ) ) );
		$path = wp_normalize_path( $uploads['basedir'] . $rel );

		$real = realpath( $path );
		$root = realpath( $uploads['basedir'] );
		if ( ! $real || ! $root || 0 !== strpos( wp_normalize_path( $real ), wp_normalize_path( $root ) . '/' ) ) {
			return null;
		}
		return $real;
	}

	/* ---------- links to files in the media library ---------- */

	/** Uploads files that links point to (in wp-content/uploads) to Mailchimp and swaps the URL. */
	private function process_links( $html ) {
		if ( ! $this->upload ) {
			return $html;
		}
		return preg_replace_callback( '/<a\b[^>]*>/i', function ( $m ) {
			$tag = $m[0];
			if ( $this->error || ! preg_match( '/\shref=("|\')(.*?)\1/i', $tag, $href ) ) {
				return $tag;
			}
			$path = $this->url_to_path( html_entity_decode( $href[2] ) );
			if ( ! $path ) {
				return $tag;
			}
			$url = $this->upload_local( $path );
			if ( is_wp_error( $url ) ) {
				$this->error = $url;
				return $tag;
			}
			return str_replace( $href[0], ' href="' . esc_url( $url ) . '"', $tag );
		}, $html );
	}

	/* ---------- upload to Mailchimp (with cache and image shrinking) ---------- */

	/** @return string|WP_Error Public Mailchimp URL. */
	private function upload_local( $path ) {
		$cache_key = md5( $path . '|' . filemtime( $path ) . '|' . filesize( $path ) );
		$cache     = get_option( 'mcc_file_cache', array() );
		if ( isset( $cache[ $cache_key ] ) ) {
			return $cache[ $cache_key ];
		}

		$name     = basename( $path );
		$is_image = (bool) preg_match( '/\.(jpe?g|png|gif)$/i', $name );
		$bytes    = file_get_contents( $path );

		if ( $is_image && strlen( $bytes ) > self::MAX_IMAGE_BYTES ) {
			$bytes = $this->shrink_image( $path );
			if ( is_wp_error( $bytes ) ) {
				return $bytes;
			}
		} elseif ( ! $is_image && strlen( $bytes ) > self::MAX_FILE_BYTES ) {
			/* translators: %s: file name */
			return new WP_Error( 'mcc_too_big', sprintf( __( '%s is larger than 10 MB, which Mailchimp does not accept. Link to it from somewhere else instead.', 'mc-composer' ), $name ) );
		}

		$res = $this->api->upload_file( $name, $bytes );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['full_size_url'] ) ) {
			return new WP_Error( 'mcc_upload', __( 'Mailchimp accepted the upload but returned no URL.', 'mc-composer' ) );
		}

		$cache[ $cache_key ] = $res['full_size_url'];
		if ( count( $cache ) > 500 ) {
			$cache = array_slice( $cache, -500, null, true );
		}
		update_option( 'mcc_file_cache', $cache, false );

		return $res['full_size_url'];
	}

	/**
	 * For Laposta, which takes images from this site: images over 1 MB are swapped for a smaller
	 * copy in uploads/mc-composer/small/. GIFs stay as they are, because shrinking stops them from
	 * moving. Links to an image (a button, for example) keep pointing to the original.
	 */
	public function shrink_images( $html ) {
		$swap = function ( $m ) {
			return $m[1] . $this->small_copy_url( $m[2] ) . $m[3];
		};
		foreach ( array(
			'/(<[a-z][^>]*?\s(?:src|background)=")([^"]+)(")/i',
			"/(<[a-z][^>]*?\s(?:src|background)=')([^']+)(')/i",
			'/(\burl\(\s*(?:["\']|&quot;|&\#0?39;)?)([^"\'()\s]+?)((?:["\']|&quot;|&\#0?39;)?\s*\))/i',
		) as $pattern ) {
			$out  = preg_replace_callback( $pattern, $swap, $html );
			$html = null === $out ? $html : $out;
		}
		return $html;
	}

	/** The (escaped) address of the smaller copy, or the address itself when there is nothing to shrink. */
	private function small_copy_url( $url ) {
		$path = $this->url_to_path( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( ! $path || ! preg_match( '/\.(jpe?g|png)$/i', $path ) || filesize( $path ) <= self::MAX_IMAGE_BYTES ) {
			return $url;
		}
		$name = 'small/' . substr( md5( $path . '|' . filemtime( $path ) . '|' . filesize( $path ) ), 0, 12 ) . '-' . sanitize_file_name( basename( $path ) );
		$copy = mcc_asset_path( $name );
		if ( ! file_exists( $copy ) ) {
			// Laposta has no size limit, so when this fails the original is still better than no email.
			$bytes = $this->shrink_image( $path, true );
			if ( is_wp_error( $bytes ) || strlen( $bytes ) >= filesize( $path ) || ! wp_mkdir_p( dirname( $copy ) ) ) {
				return $url;
			}
			if ( strlen( $bytes ) !== file_put_contents( $copy, $bytes ) ) {
				@unlink( $copy );
				return $url;
			}
		}
		return esc_url( mcc_asset_url( $name ) );
	}

	/** @param bool $any_size true: when it stays over 1 MB, return the smallest version instead of an error. */
	private function shrink_image( $path, $any_size = false ) {
		require_once ABSPATH . 'wp-admin/includes/file.php'; // wp_tempnam(), not loaded outside wp-admin.
		$attempts = array( array( self::MAX_IMAGE_WIDTH, 82 ), array( 1000, 70 ), array( 800, 60 ) );
		foreach ( $attempts as list( $width, $quality ) ) {
			$editor = wp_get_image_editor( $path );
			if ( is_wp_error( $editor ) ) {
				return $editor;
			}
			$editor->resize( $width, null, false );
			$editor->set_quality( $quality );

			$tmp   = wp_tempnam( basename( $path ) );
			$saved = $editor->save( $tmp . '.' . pathinfo( $path, PATHINFO_EXTENSION ) );
			@unlink( $tmp );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$bytes = file_get_contents( $saved['path'] );
			@unlink( $saved['path'] );

			if ( strlen( $bytes ) <= self::MAX_IMAGE_BYTES ) {
				return $bytes;
			}
		}
		if ( $any_size ) {
			return $bytes;
		}
		/* translators: %s: file name */
		return new WP_Error( 'mcc_too_big', sprintf( __( '%s could not be shrunk below 1 MB. Try a smaller image.', 'mc-composer' ), basename( $path ) ) );
	}
}
