<?php
/**
 * One-time import of a site's own templates.
 *
 * The plugin itself only ships a plain template. An install zip made for one organisation
 * can carry a seed folder with that organisation's templates and images:
 *   seed/manifest.json  list of { id, file, name }
 *   seed/*.html         the templates
 *   seed/assets/*       images, used in the templates as {{asset:name.gif}}
 * They are copied to the database and the uploads folder, so later plugin updates,
 * which replace the whole plugin folder, leave them alone.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Seed {

	const DONE = 'mcc_seed_done';

	public static function init() {
		if ( is_file( MCC_DIR . 'seed/manifest.json' ) && ! get_option( self::DONE ) ) {
			// Before anything reads templates: a draft must never see its template missing.
			add_action( 'init', array( __CLASS__, 'import' ), 0 );
		}
	}

	public static function import() {
		$error = self::copy_assets();
		if ( ! $error ) {
			$error = self::add_templates();
		}
		if ( $error ) {
			// Not marked as done, so the next page load tries again.
			add_action( 'admin_notices', function () use ( $error ) {
				printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $error ) );
			} );
			return;
		}
		update_option( self::DONE, MCC_VERSION );
	}

	/** @return string Error message, or '' when every image is in place. */
	private static function copy_assets() {
		$files = glob( MCC_DIR . 'seed/assets/*' );
		if ( ! $files ) {
			return '';
		}
		$dir = dirname( mcc_asset_path( 'x' ) );
		if ( ! wp_mkdir_p( $dir ) ) {
			/* translators: %s: folder */
			return sprintf( __( 'Newsletter templates: could not create the folder %s.', 'mc-composer' ), $dir );
		}
		foreach ( $files as $file ) {
			$to = mcc_asset_path( basename( $file ) );
			if ( is_file( $to ) && md5_file( $to ) === md5_file( $file ) ) {
				continue;
			}
			if ( ! copy( $file, $to ) || md5_file( $to ) !== md5_file( $file ) ) {
				/* translators: %s: file name */
				return sprintf( __( 'Newsletter templates: could not copy the image %s.', 'mc-composer' ), basename( $file ) );
			}
		}
		return '';
	}

	/** Never overwrites a template that is already there. @return string Error message or ''. */
	private static function add_templates() {
		$list = json_decode( (string) file_get_contents( MCC_DIR . 'seed/manifest.json' ), true );
		if ( ! is_array( $list ) ) {
			return __( 'Newsletter templates: the template list could not be read.', 'mc-composer' );
		}
		$templates = (array) get_option( 'mcc_templates', array() );
		foreach ( $list as $t ) {
			if ( isset( $templates[ $t['id'] ] ) ) {
				continue;
			}
			$html = (string) file_get_contents( MCC_DIR . 'seed/' . $t['file'] );
			if ( '' === $html ) {
				/* translators: %s: template name */
				return sprintf( __( 'Newsletter templates: could not read %s.', 'mc-composer' ), $t['name'] );
			}
			$templates[ $t['id'] ] = array( 'name' => $t['name'], 'html' => $html );
		}
		update_option( 'mcc_templates', $templates, false );
		$saved = (array) get_option( 'mcc_templates', array() );
		foreach ( $list as $t ) {
			if ( ! isset( $saved[ $t['id'] ] ) ) {
				/* translators: %s: template name */
				return sprintf( __( 'Newsletter templates: could not save %s.', 'mc-composer' ), $t['name'] );
			}
		}
		return '';
	}
}
