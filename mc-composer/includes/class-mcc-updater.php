<?php
/**
 * Plugin updates through WordPress's own update screen.
 *
 * Every release in the GitHub repository named in the plugin's "Update URI" header
 * carries two files: the plugin zip and update.json (written by build.py). WordPress asks
 * for updates twice a day; this class answers with the contents of update.json.
 * Installing, rolling back and the auto-update switch are all handled by WordPress itself.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Updater {

	const SLUG = 'mc-composer';

	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
	}

	/**
	 * Called by WordPress for every plugin with a github.com Update URI, so check it is ours.
	 *
	 * @return array|false
	 */
	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( MCC_DIR . 'mc-composer.php' ) !== $plugin_file ) {
			return $update;
		}
		$repo = untrailingslashit( $plugin_data['UpdateURI'] );
		$m    = self::manifest( $repo );
		if ( ! $m ) {
			return $update;
		}
		return array(
			'slug'         => self::SLUG,
			'version'      => $m['version'],
			'url'          => $repo,
			'package'      => $m['package'],
			'requires'     => $m['requires'],
			'requires_php' => $m['requires_php'],
			'tested'       => $m['tested'],
		);
	}

	/**
	 * The "View details" popup. Without this WordPress would look the slug up on wordpress.org.
	 */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$data = get_plugin_data( MCC_DIR . 'mc-composer.php', false );
		$repo = untrailingslashit( $data['UpdateURI'] );
		$m    = self::manifest( $repo );
		if ( ! $m ) {
			return new WP_Error( 'mcc_update_unavailable', __( 'The update information could not be loaded. Try again later.', 'mc-composer' ) );
		}
		return (object) array(
			'name'          => $data['Name'],
			'slug'          => self::SLUG,
			'version'       => $m['version'],
			'homepage'      => $repo,
			'requires'      => $m['requires'],
			'requires_php'  => $m['requires_php'],
			'tested'        => $m['tested'],
			'download_link' => $m['package'],
			'sections'      => array(
				'description' => esc_html( $data['Description'] ),
				'changelog'   => wp_kses_post( $m['changelog'] ),
			),
		);
	}

	/**
	 * Reads update.json of the newest release.
	 *
	 * @return array|null Null when it cannot be read or does not look right.
	 */
	private static function manifest( $repo ) {
		$res = wp_safe_remote_get( $repo . '/releases/latest/download/update.json', array( 'timeout' => 10 ) );
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$m = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $m ) ) {
			return null;
		}
		foreach ( array( 'version', 'package', 'requires', 'requires_php', 'tested', 'changelog' ) as $key ) {
			if ( ! isset( $m[ $key ] ) || ! is_string( $m[ $key ] ) ) {
				return null;
			}
		}
		// Only ever install a zip from a release of this same repository.
		if ( ! preg_match( '/^\d+(\.\d+)+$/', $m['version'] ) || 0 !== strpos( $m['package'], $repo . '/releases/download/' ) ) {
			return null;
		}
		return $m;
	}
}
