<?php
/**
 * Plugin Name:       Velo Nieuwsbrief
 * Description:       Write newsletters in WordPress (text, images, file buttons) and send them through Mailchimp or Laposta using your own HTML templates.
 * Version:           0.14.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       mc-composer
 * Update URI:        https://github.com/MangoFruitBasket/mc-composer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MCC_VERSION', '0.14.0' );
define( 'MCC_DIR', plugin_dir_path( __FILE__ ) );
define( 'MCC_URL', plugin_dir_url( __FILE__ ) );

require_once MCC_DIR . 'includes/class-mcc-api.php';
require_once MCC_DIR . 'includes/class-mcc-laposta.php';
require_once MCC_DIR . 'includes/class-mcc-builder.php';
require_once MCC_DIR . 'includes/class-mcc-tags.php';
require_once MCC_DIR . 'includes/class-mcc-send-guard.php';
require_once MCC_DIR . 'includes/class-mcc-articles.php';
require_once MCC_DIR . 'includes/class-mcc-admin.php';
require_once MCC_DIR . 'includes/class-mcc-templates.php';
require_once MCC_DIR . 'includes/class-mcc-service.php';
require_once MCC_DIR . 'includes/class-mcc-abilities.php';
require_once MCC_DIR . 'includes/class-mcc-updater.php';
require_once MCC_DIR . 'includes/class-mcc-seed.php';

MCC_Abilities::init();
MCC_Updater::init();
MCC_Seed::init();
add_action( 'init', array( 'MCC_Tags', 'redirect_video' ), 1 );

add_action( 'plugins_loaded', function () {
	if ( is_admin() ) {
		new MCC_Admin();
		new MCC_Templates_Page();
	}
} );

/* ---------------------------------------------------------------
 * Templates
 * The built-in template (templates/plain.html) is always available.
 * Your own templates are stored in the option mcc_templates.
 * ------------------------------------------------------------- */

/** Templates that ship with the plugin: id => array( file, name ). */
function mcc_builtin_templates() {
	return array(
		'plain' => array( 'file' => 'plain.html', 'name' => __( 'Plain (built-in)', 'mc-composer' ) ),
	);
}

/**
 * Images for {{asset:file.gif}} live in the uploads folder, so plugin updates do not touch them.
 */
function mcc_asset_path( $file ) {
	return wp_upload_dir( null, false )['basedir'] . '/mc-composer/' . $file;
}

function mcc_asset_url( $file ) {
	return wp_upload_dir( null, false )['baseurl'] . '/mc-composer/' . $file;
}

/**
 * A standalone template has its own fixed text and no {{content}} placeholder,
 * so the items on the Write page are not used and not required.
 */
function mcc_template_is_standalone( $id ) {
	return false === strpos( mcc_get_template( $id ), '{{content}}' );
}

function mcc_builtin_template( $id = 'plain' ) {
	$b = mcc_builtin_templates();
	$f = isset( $b[ $id ] ) ? $b[ $id ]['file'] : 'plain.html';
	return (string) file_get_contents( MCC_DIR . 'templates/' . $f );
}

/** @return array id => array( name, html, builtin ) */
function mcc_get_templates() {
	$list = array();
	foreach ( mcc_builtin_templates() as $id => $b ) {
		$list[ $id ] = array(
			'name'    => $b['name'],
			'html'    => null,
			'builtin' => true,
			'edited'  => 0,
			'edited_by' => '',
		);
	}
	foreach ( (array) get_option( 'mcc_templates', array() ) as $id => $t ) {
		if ( is_array( $t ) && isset( $t['name'], $t['html'] ) && ! isset( $list[ $id ] ) ) {
			$list[ $id ] = array(
				'name'    => $t['name'],
				'html'    => $t['html'],
				'builtin' => false,
				'edited'  => (int) ( $t['edited'] ?? 0 ),
				'edited_by' => (string) ( $t['edited_by'] ?? '' ),
			);
		}
	}
	return $list;
}

function mcc_default_template_id() {
	$all = mcc_get_templates();
	// 'builtin' was the id of the default up to version 0.8. It is now one of the site's own templates.
	foreach ( array( get_option( 'mcc_default_template', '' ), 'builtin' ) as $id ) {
		if ( isset( $all[ $id ] ) ) {
			return $id;
		}
	}
	return 'plain';
}

/** HTML of a template; falls back to the default template. */
function mcc_get_template( $id = null ) {
	$all = mcc_get_templates();
	if ( ! $id || ! isset( $all[ $id ] ) ) {
		$id = mcc_default_template_id();
	}
	return $all[ $id ]['builtin'] ? mcc_builtin_template( $id ) : $all[ $id ]['html'];
}

/**
 * The array stored for one of your own templates. The moment and the editor change only when the
 * name or the HTML does, so saving just to pick the default is not an edit.
 *
 * @param array|null $old The stored template, or null for a new one.
 * @param string     $via 'ai' for an assistant, else the user's name is kept.
 */
function mcc_template_entry( $old, $name, $html, $via = '' ) {
	$same = function ( $a, $b ) {
		// A textarea sends CRLF line ends.
		return str_replace( "\r\n", "\n", (string) $a ) === str_replace( "\r\n", "\n", (string) $b );
	};
	if ( $old && $same( $old['name'] ?? '', $name ) && $same( $old['html'] ?? '', $html ) ) {
		return array( 'name' => $name, 'html' => $html ) + $old;
	}
	return array(
		'name'      => $name,
		'html'      => $html,
		'edited'    => time(),
		'edited_by' => 'ai' === $via ? 'ai' : wp_get_current_user()->display_name,
	);
}

/** When a template was last edited and by whom, for the screens. '' = built in. */
function mcc_template_edited_label( array $t ) {
	if ( $t['builtin'] ) {
		return '';
	}
	if ( ! $t['edited'] ) {
		return __( 'Not recorded yet', 'mc-composer' );
	}
	$who = 'ai' === $t['edited_by'] ? __( 'AI assistant', 'mc-composer' ) : $t['edited_by'];
	$at  = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $t['edited'] );
	/* translators: 1: date and time, 2: who made the edit */
	return '' === $who ? $at : sprintf( __( '%1$s by %2$s', 'mc-composer' ), $at, $who );
}

/**
 * Saves one of your own templates (never a built-in one).
 * Used by the AI abilities; the Templates screen has its own form handler with the same rules.
 *
 * @param string $id   Existing own template id, or '' for a new template.
 * @return array|WP_Error array( id, filtered ) — filtered = true when HTML was stripped
 *                        because the user may not save unfiltered HTML.
 */
function mcc_save_template( $id, $name, $html, $make_default = false ) {
	$id   = sanitize_key( (string) $id );
	$name = sanitize_text_field( (string) $name );
	$html = (string) $html;
	if ( '' === $name || '' === trim( $html ) ) {
		return new WP_Error( 'mcc_template_empty', __( 'A template needs a name and HTML.', 'mc-composer' ) );
	}
	if ( $id && isset( mcc_builtin_templates()[ $id ] ) ) {
		return new WP_Error( 'mcc_template_builtin', __( 'The built-in templates cannot be changed. Save it under a new id (leave id empty) instead.', 'mc-composer' ) );
	}
	$filtered = false;
	if ( ! current_user_can( 'unfiltered_html' ) ) {
		$clean    = wp_kses_post( $html );
		$filtered = $clean !== $html;
		$html     = $clean;
	}
	$templates = (array) get_option( 'mcc_templates', array() );
	if ( $id && ! isset( $templates[ $id ] ) ) {
		return new WP_Error( 'mcc_template_unknown', sprintf( __( 'There is no own template with id "%s". Leave id empty to create a new one.', 'mc-composer' ), $id ) );
	}
	if ( ! $id ) {
		$id = 't' . strtolower( wp_generate_password( 8, false, false ) );
	}
	$templates[ $id ] = mcc_template_entry( $templates[ $id ] ?? null, $name, $html, 'ai' );
	update_option( 'mcc_templates', $templates, false );
	if ( $make_default ) {
		update_option( 'mcc_default_template', $id );
	}
	return array( 'id' => $id, 'filtered' => $filtered );
}

/** Deletes one of your own templates. @return true|WP_Error */
function mcc_delete_template( $id ) {
	$id        = sanitize_key( (string) $id );
	$templates = (array) get_option( 'mcc_templates', array() );
	if ( isset( mcc_builtin_templates()[ $id ] ) ) {
		return new WP_Error( 'mcc_template_builtin', __( 'The built-in templates cannot be deleted.', 'mc-composer' ) );
	}
	if ( ! isset( $templates[ $id ] ) ) {
		return new WP_Error( 'mcc_template_unknown', sprintf( __( 'There is no own template with id "%s".', 'mc-composer' ), $id ) );
	}
	unset( $templates[ $id ] );
	update_option( 'mcc_templates', $templates, false );
	if ( get_option( 'mcc_default_template' ) === $id ) {
		delete_option( 'mcc_default_template' );
	}
	return true;
}

/** Problems in a template's HTML that would stop or spoil a send. @return string[] */
function mcc_template_warnings( $html ) {
	$w = array();
	if ( false === strpos( $html, '*|UNSUB|*' ) ) {
		$w[] = 'No *|UNSUB|* tag: Mailchimp refuses to send without an unsubscribe link.';
	}
	if ( false === strpos( $html, '*|REWARDS|*' ) ) {
		$w[] = 'No *|REWARDS|* tag: on the free Mailchimp plan it must stay in the footer.';
	}
	if ( preg_match_all( '/\{\{asset:([A-Za-z0-9._-]+)\}\}/', $html, $m ) ) {
		foreach ( array_unique( $m[1] ) as $f ) {
			if ( ! file_exists( mcc_asset_path( $f ) ) ) {
				$w[] = sprintf( '{{asset:%s}}: no such file in the uploads/mc-composer folder.', $f );
			}
		}
	}
	if ( preg_match_all( '/\{\{media:(\d+)\}\}/', $html, $m ) ) {
		foreach ( array_unique( $m[1] ) as $aid ) {
			$path = get_attached_file( (int) $aid );
			if ( ! $path || ! file_exists( $path ) ) {
				$w[] = sprintf( '{{media:%s}}: no such file in the media library.', $aid );
			} elseif ( preg_match( '/\.(jpe?g|png|gif)$/i', $path ) && filesize( $path ) > 1000000 ) {
				$w[] = sprintf( '{{media:%s}} is larger than 1 MB: it will be shrunk before upload, which stops a GIF from moving.', $aid );
			}
		}
	}
	return $w;
}

/** Version 0.1 kept one template in mcc_template: move it into the list. */
function mcc_migrate() {
	$old = get_option( 'mcc_template', null );
	if ( null === $old ) {
		return;
	}
	if ( '' !== trim( (string) $old ) ) {
		$templates                = (array) get_option( 'mcc_templates', array() );
		$templates['migrated']    = array(
			'name' => __( 'My template', 'mc-composer' ),
			'html' => $old,
		);
		update_option( 'mcc_templates', $templates, false );
		update_option( 'mcc_default_template', 'migrated' );
	}
	delete_option( 'mcc_template' );
}
add_action( 'admin_init', 'mcc_migrate' );
