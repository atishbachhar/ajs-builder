<?php
/**
 * Browser caching.
 *
 * When the "Browser cache" setting is on:
 * - an .htaccess file in the generated-files folder (uploads/ajsb-builder/cache)
 *   tells browsers to keep CSS/JS for a year. This is safe because every
 *   file name carries a hash that changes whenever the content or the cache
 *   version changes. Nothing is written inside the plugin folder: hidden
 *   files there are not allowed, and plugin updates would wipe them anyway.
 * - the global style (generated from the Style settings: colours, fonts,
 *   sizes) is written to a file in uploads instead of being repeated inline
 *   in every page.
 *
 * Only generated stylesheets (.css) are ever written. No user-entered code
 * and no JavaScript is written to disk.
 *
 * "Clear cache" deletes the generated files and the image-size transients,
 * then bumps the cache version so every asset URL changes and browsers
 * download fresh copies.
 *
 * @package AJSB_Builder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Browser cache helpers.
 */
class Ajsb_Builder_Cache {

	/**
	 * Option holding the cache version (a timestamp, bumped on clear).
	 */
	const VERSION_OPTION = 'ajsb_builder_cache_ver';

	/**
	 * Marker written at the top of the .htaccess files we own.
	 */
	const MARKER = '# AJSB Builder browser cache';

	/**
	 * Hooks.
	 */
	public static function init() {
		// Restores the rules if the cache folder was emptied, and removes the
		// .htaccess older versions wrote into the plugin's assets folder.
		add_action( 'admin_init', array( __CLASS__, 'maybe_restore' ) );
	}

	/**
	 * Is browser caching switched on?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) Ajsb_Builder_Settings::get( 'browser_cache', false );
	}

	/**
	 * Current cache version.
	 *
	 * @return int
	 */
	public static function version() {
		return (int) get_option( self::VERSION_OPTION, 0 );
	}

	/**
	 * When the cache was last cleared (0 = never).
	 *
	 * @return int Unix timestamp.
	 */
	public static function last_cleared() {
		return self::version();
	}

	/**
	 * Version string for a plugin asset: plugin version + file time + cache version.
	 *
	 * @param string $relative Path relative to the plugin folder, e.g. assets/js/builder-frontend.js.
	 * @return string
	 */
	public static function asset_ver( $relative ) {
		$file  = AJSB_BUILDER_DIR . $relative;
		$mtime = file_exists( $file ) ? filemtime( $file ) : 0;
		$ver   = AJSB_BUILDER_VERSION . '.' . $mtime;
		$cache = self::version();
		return $cache ? $ver . '.' . $cache : $ver;
	}

	/**
	 * Folder (path and URL) for generated CSS files.
	 *
	 * @return array{dir:string,url:string}
	 */
	private static function cache_dir() {
		$uploads = wp_get_upload_dir();
		return array(
			'dir' => trailingslashit( $uploads['basedir'] ) . 'ajsb-builder/cache',
			'url' => trailingslashit( $uploads['baseurl'] ) . 'ajsb-builder/cache',
		);
	}

	/**
	 * URL of a cached CSS file holding $css, writing it first if needed.
	 * Returns '' when caching is off or the file can't be written, so the
	 * caller can fall back to inline CSS.
	 *
	 * @param string $name File prefix, e.g. "global".
	 * @param string $css  CSS.
	 * @return string
	 */
	public static function css_file_url( $name, $css ) {
		if ( ! self::enabled() || '' === trim( $css ) ) {
			return '';
		}

		$loc  = self::cache_dir();
		$name = sanitize_key( $name );
		$file = $name . '-' . substr( md5( $css . '|' . self::version() ), 0, 12 ) . '.css';

		$url = self::stored_url( $file );
		if ( '' !== $url ) {
			return $url;
		}
		// Drop older copies of this file before writing the new one.
		foreach ( (array) glob( $loc['dir'] . '/' . $name . '-*.css' ) as $old ) {
			wp_delete_file( $old );
		}
		return self::store( $file, $css );
	}

	/**
	 * URL of an already generated cache file, or '' if it doesn't exist.
	 *
	 * @param string $file File name.
	 * @return string
	 */
	public static function stored_url( $file ) {
		$loc = self::cache_dir();
		return is_file( $loc['dir'] . '/' . $file ) ? $loc['url'] . '/' . $file : '';
	}

	/**
	 * Write a generated stylesheet to the cache folder.
	 *
	 * @param string $file    File name; must be a plain *.css name.
	 * @param string $content CSS.
	 * @return string URL, or '' on failure.
	 */
	public static function store( $file, $content ) {
		// Only generated CSS is stored here: never scripts or other code.
		if ( ! preg_match( '/^[a-z0-9_-]+\.css$/', $file ) ) {
			return '';
		}
		$loc = self::cache_dir();
		if ( ! wp_mkdir_p( $loc['dir'] ) ) {
			return '';
		}
		$path = $loc['dir'] . '/' . $file;
		$tmp  = $path . '.' . wp_generate_password( 6, false ) . '.tmp';
		// Write then rename, so a visitor never gets a half-written file.
		if ( false === file_put_contents( $tmp, $content ) || ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $tmp );
			return '';
		}
		if ( self::enabled() ) {
			self::write_htaccess( $loc['dir'] );
		}
		return $loc['url'] . '/' . $file;
	}

	/**
	 * .htaccess rules for long-lived browser caching.
	 *
	 * @return string
	 */
	private static function rules() {
		return self::MARKER . "\n"
			. "# Managed by AJSB Builder > Settings > Performance. Changes are overwritten.\n"
			. "<IfModule mod_headers.c>\n"
			. "\t<FilesMatch \"\\.(css|js|woff2?|ttf|otf|svg|png|jpe?g|gif|webp|avif)$\">\n"
			. "\t\tHeader set Cache-Control \"public, max-age=31536000, immutable\"\n"
			. "\t</FilesMatch>\n"
			. "</IfModule>\n";
	}

	/**
	 * Write our .htaccess into a folder (only if the folder has none of its own).
	 *
	 * @param string $dir Folder path.
	 * @return bool
	 */
	private static function write_htaccess( $dir ) {
		$file = trailingslashit( $dir ) . '.htaccess';
		if ( file_exists( $file ) && ! self::owns( $file ) ) {
			return false;
		}
		return false !== @file_put_contents( $file, self::rules() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Remove our .htaccess from a folder (never touches someone else's file).
	 *
	 * @param string $dir Folder path.
	 */
	private static function remove_htaccess( $dir ) {
		$file = trailingslashit( $dir ) . '.htaccess';
		if ( file_exists( $file ) && self::owns( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Was this .htaccess written by us?
	 *
	 * @param string $file Path.
	 * @return bool
	 */
	private static function owns( $file ) {
		$head = (string) @file_get_contents( $file, false, null, 0, strlen( self::MARKER ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return self::MARKER === $head;
	}

	/**
	 * Folders that get our .htaccess.
	 *
	 * @return string[]
	 */
	private static function managed_dirs() {
		$loc = self::cache_dir();
		return is_dir( $loc['dir'] ) ? array( $loc['dir'] ) : array();
	}

	/**
	 * Remove the .htaccess that versions before 1.12.2 wrote into the
	 * plugin's assets folder.
	 */
	private static function remove_legacy() {
		self::remove_htaccess( AJSB_BUILDER_DIR . 'assets' );
	}

	/**
	 * Apply the current setting: write rules when on, remove them when off.
	 *
	 * @return bool False when the rules should be there but couldn't be written.
	 */
	public static function sync() {
		self::remove_legacy();
		if ( self::enabled() ) {
			$loc = self::cache_dir();
			if ( ! wp_mkdir_p( $loc['dir'] ) ) {
				return false;
			}
		}
		$ok = true;
		foreach ( self::managed_dirs() as $dir ) {
			if ( self::enabled() ) {
				$ok = self::write_htaccess( $dir ) && $ok;
			} else {
				self::remove_htaccess( $dir );
			}
		}
		if ( ! self::enabled() ) {
			// Only the global CSS file belongs to this setting; optimised files stay.
			self::delete_files( 'global-*.css' );
		}
		return $ok;
	}

	/**
	 * Are the cache rules in place?
	 *
	 * @return bool
	 */
	public static function rules_active() {
		$loc  = self::cache_dir();
		$file = $loc['dir'] . '/.htaccess';
		return file_exists( $file ) && self::owns( $file );
	}

	/**
	 * Is the old .htaccess still in the plugin's assets folder?
	 *
	 * @return bool
	 */
	private static function has_legacy() {
		$file = AJSB_BUILDER_DIR . 'assets/.htaccess';
		return file_exists( $file ) && self::owns( $file );
	}

	/**
	 * Does the web server read .htaccess files (Apache / LiteSpeed)?
	 *
	 * @return bool
	 */
	public static function server_reads_htaccess() {
		global $is_apache;
		return (bool) $is_apache;
	}

	/**
	 * Re-write missing rules and clean up the pre-1.12.2 file.
	 */
	public static function maybe_restore() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Versions before 1.13.0 could store optimised scripts; remove them.
		$loc = self::cache_dir();
		if ( glob( $loc['dir'] . '/*.js' ) ) {
			self::delete_files( '*.js' );
		}
		if ( self::has_legacy() || ( self::enabled() && ! self::rules_active() ) ) {
			self::sync();
		}
	}

	/**
	 * Delete generated files.
	 *
	 * @param string $pattern Glob pattern; default is every generated CSS/JS file.
	 */
	private static function delete_files( $pattern = '' ) {
		$loc      = self::cache_dir();
		$patterns = '' === $pattern ? array( '*.css', '*.js', '*.tmp' ) : array( $pattern );
		foreach ( $patterns as $glob ) {
			foreach ( (array) glob( $loc['dir'] . '/' . $glob ) as $file ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Clear everything: generated files, image-size transients, and force
	 * browsers to re-download every asset by changing the version.
	 */
	public static function clear() {
		global $wpdb;

		self::delete_files();

		// Image width/height lookups cached by the renderer.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_ajsb_builder_img_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_ajsb_builder_img_' ) . '%',
				// Names used before 1.13.0.
				$wpdb->esc_like( '_transient_ajs_img_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_ajs_img_' ) . '%'
			)
		);

		delete_option( 'ajsb_builder_opt_scan' );

		update_option( self::VERSION_OPTION, time() );
		self::sync();

		/**
		 * Fires after the AJSB Builder cache is cleared.
		 */
		do_action( 'ajsb_builder_cache_cleared' );
	}

	/**
	 * Plugin deactivation: remove everything we wrote.
	 */
	public static function on_deactivate() {
		self::remove_legacy();
		foreach ( self::managed_dirs() as $dir ) {
			self::remove_htaccess( $dir );
		}
		self::delete_files();
	}
}
