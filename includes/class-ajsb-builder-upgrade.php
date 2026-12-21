<?php
/**
 * One-time data upgrade.
 *
 * Version 1.14.0 moved every stored name from "ajs_builder_" to "ajsbu_".
 * Version 1.15.0 moved them again, to "ajsb_builder_" (code and data) and
 * "ajsb-" (CSS names). This class carries content made with an older
 * version over to the current names.
 *
 * @package AJSB_Builder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Moves data saved by versions before 1.15.0.
 */
class Ajsb_Builder_Upgrade {

	/**
	 * Prefix of the options saved by 1.14.x.
	 */
	const PREFIX_1_14 = 'ajsbu_';

	/**
	 * Post type of templates saved by 1.14.x.
	 */
	const POST_TYPE_1_14 = 'ajsbu_template';

	/**
	 * Old CSS names, loaded on demand.
	 *
	 * @var array<string, bool>|null
	 */
	private static $css_names = null;

	/**
	 * Option holding the version the stored data belongs to.
	 */
	const VERSION_OPTION = 'ajsb_builder_version';

	/**
	 * Prefix of the options saved before 1.14.0.
	 */
	const OLD_PREFIX = 'ajs_builder_';

	/**
	 * Run when the stored data is older than the plugin.
	 */
	public static function maybe_run() {
		$stored = (string) get_option( self::VERSION_OPTION, '' );
		if ( AJSB_BUILDER_VERSION === $stored ) {
			return;
		}
		if ( '' === $stored ) {
			$before_1_14 = self::has_old_data();
			$from_1_14   = self::has_1_14_data();
			if ( $before_1_14 ) {
				self::rename_data();
			}
			if ( $from_1_14 ) {
				self::rename_1_14_data();
			}
			if ( $before_1_14 || $from_1_14 ) {
				self::rename_css_names();
			}
		}
		update_option( self::VERSION_OPTION, AJSB_BUILDER_VERSION );
	}

	/**
	 * Was version 1.14.x used on this site?
	 *
	 * @return bool
	 */
	private static function has_1_14_data() {
		return false !== get_option( self::PREFIX_1_14 . 'version' ) || false !== get_option( self::PREFIX_1_14 . 'settings' );
	}

	/**
	 * Move options, post meta, user meta and templates saved by 1.14.x from
	 * "ajsbu_" to "ajsb_builder_". Every step can safely run again.
	 */
	private static function rename_1_14_data() {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time bulk rename; the cache is flushed below.
		$names = $wpdb->get_col(
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX_1_14 ) . '%' )
		);
		foreach ( $names as $name ) {
			$new    = 'ajsb_builder_' . substr( $name, strlen( self::PREFIX_1_14 ) );
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $new ) );
			if ( $exists || self::VERSION_OPTION === $new ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
			} else {
				$wpdb->update( $wpdb->options, array( 'option_name' => $new ), array( 'option_name' => $name ) );
			}
		}

		// Cached image sizes are rebuilt on demand.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . self::PREFIX_1_14 ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . self::PREFIX_1_14 ) . '%'
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) ) WHERE meta_key LIKE %s",
				'_ajsb_builder_',
				strlen( '_' . self::PREFIX_1_14 ) + 1,
				$wpdb->esc_like( '_' . self::PREFIX_1_14 ) . '%'
			)
		);

		$wpdb->update( $wpdb->posts, array( 'post_type' => Ajsb_Builder_Templates::POST_TYPE ), array( 'post_type' => self::POST_TYPE_1_14 ) );

		// Screen options and similar per-user settings.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->usermeta} SET meta_key = REPLACE( REPLACE( meta_key, %s, %s ), %s, %s ) WHERE meta_key LIKE %s",
				self::POST_TYPE_1_14,
				Ajsb_Builder_Templates::POST_TYPE,
				self::PREFIX_1_14,
				'ajsb_builder_',
				'%' . $wpdb->esc_like( 'ajsbu' ) . '%'
			)
		);
		// phpcs:enable

		wp_cache_flush();
	}

	/**
	 * Rename the old builder names inside the plugin's own data: builder
	 * meta, the content of builder posts and templates (revisions included)
	 * and its settings. Theme settings and other posts are not touched.
	 */
	private static function rename_css_names() {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time bulk rename; the cache is flushed below.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s AND meta_value LIKE %s",
				$wpdb->esc_like( '_ajsb_builder_' ) . '%',
				'%' . $wpdb->esc_like( 'ajs' ) . '%'
			)
		);
		foreach ( $rows as $row ) {
			$value = self::convert_value( maybe_unserialize( $row->meta_value ) );
			$raw   = maybe_serialize( $value );
			if ( $raw !== $row->meta_value ) {
				$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $raw ), array( 'meta_id' => $row->meta_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			}
		}

		// Only posts built with the builder, its templates, and their revisions.
		$last = 0;
		do {
			$posts = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_content FROM {$wpdb->posts} p
					WHERE p.ID > %d AND p.post_content LIKE %s AND (
						p.post_type = %s
						OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s )
						OR ( p.post_type = 'revision' AND (
							EXISTS ( SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.post_parent AND pm.meta_key = %s )
							OR EXISTS ( SELECT 1 FROM {$wpdb->posts} t WHERE t.ID = p.post_parent AND t.post_type = %s )
						) )
					)
					ORDER BY p.ID LIMIT 200",
					$last,
					'%' . $wpdb->esc_like( 'ajs' ) . '%',
					Ajsb_Builder_Templates::POST_TYPE,
					AJSB_BUILDER_META,
					AJSB_BUILDER_META,
					Ajsb_Builder_Templates::POST_TYPE
				)
			);
			foreach ( $posts as $post ) {
				$last    = (int) $post->ID;
				$content = self::convert_string( $post->post_content );
				if ( $content !== $post->post_content ) {
					$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $post->ID ) );
				}
			}
		} while ( count( $posts ) === 200 );

		// The plugin's own shortcode can be used in any post.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET post_content = REPLACE( post_content, %s, %s ) WHERE post_content LIKE %s",
				'[ajsbu_wishlist',
				'[ajsb_builder_wishlist',
				'%' . $wpdb->esc_like( '[ajsbu_wishlist' ) . '%'
			)
		);
		// phpcs:enable

		wp_cache_flush();

		// Of the plugin's settings, only the style values can hold builder names.
		$settings = get_option( Ajsb_Builder_Settings::OPTION );
		if ( is_array( $settings ) ) {
			$new = $settings;
			foreach ( $settings as $key => $value ) {
				if ( 0 === strpos( (string) $key, 'style_' ) ) {
					$new[ $key ] = 'style_presets' === $key && is_array( $value )
						? array_map( array( __CLASS__, 'convert_value' ), $value )
						: self::convert_value( $value );
				}
			}
			if ( $new !== $settings ) {
				update_option( Ajsb_Builder_Settings::OPTION, $new );
			}
		}

		self::$css_names = null;
	}

	/**
	 * Apply convert_string() to a string or, recursively, to an array.
	 *
	 * @param mixed $value Saved value.
	 * @return mixed
	 */
	private static function convert_value( $value ) {
		if ( is_string( $value ) ) {
			return self::convert_string( $value );
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				$out[ is_string( $key ) ? self::convert_string( $key ) : $key ] = self::convert_value( $item );
			}
			return $out;
		}
		return $value;
	}

	/**
	 * Rename the builder's old names in a string. URLs are never changed, and
	 * names of the same shape that belong to themes or other plugins
	 * (ajs-canvas, ajs-slider, ...) are left alone.
	 *
	 * @param string $text Text, HTML or JSON.
	 * @return string
	 */
	private static function convert_string( $text ) {
		if ( false === strpos( $text, 'ajs' ) ) {
			return $text;
		}
		// Absolute, protocol-relative and quoted root-relative URLs, also with
		// the slashes escaped as in JSON. A #fragment is not part of the match.
		$url   = '~((?:(?:https?:)?(?:\\\\?/){2}|(?<=["\'(])\\\\?/)(?:\\\\/|(?!&quot;|&\#0?39;)[^\s"\'<>()\\\\\#])++)~i';
		$parts = preg_split( $url, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $text;
		}
		foreach ( $parts as $i => $part ) {
			// Odd entries are the URLs.
			if ( 0 === $i % 2 ) {
				$parts[ $i ] = self::convert_names( $part );
			}
		}
		return implode( '', $parts );
	}

	/**
	 * Rename the builder's old names in text without URLs.
	 *
	 * @param string $text Text.
	 * @return string The text, unchanged when it cannot be processed.
	 */
	private static function convert_names( $text ) {
		$names = self::css_names();
		// A name starts outside words and paths, or after \n, \r or \t in JSON.
		$start = '(?:(?<![A-Za-z0-9_\/-])|(?<=\\\\[nrt]))';
		$new   = preg_replace(
			array(
				'/' . $start . self::POST_TYPE_1_14 . '(?![A-Za-z0-9_])/',
				'/(?:(?<![A-Za-z0-9\/])|(?<=\\\\[nrt]))' . self::PREFIX_1_14 . '(?=[a-z0-9])/',
				'/' . $start . 'ajsbu-(?=[a-z])/',
				'/' . $start . 'ajs-builder-(?=(?:content|template|editing)(?![A-Za-z0-9_-]))/',
				'/' . $start . '--ajs-(?=[a-z])/',
			),
			array( Ajsb_Builder_Templates::POST_TYPE, 'ajsb_builder_', 'ajsb-builder-', 'ajsb-builder-', '--ajsb-' ),
			$text
		);
		if ( is_string( $new ) ) {
			$new = preg_replace_callback(
				'/' . $start . '(?:data-)?ajs-[A-Za-z0-9_-]*/',
				function ( $m ) {
					return self::is_builder_css_name( $m[0] ) ? (string) preg_replace( '/^(data-)?ajs-/', '$1ajsb-', $m[0] ) : $m[0];
				},
				$new
			);
		}
		if ( is_string( $new ) ) {
			$new = preg_replace_callback(
				'/(?<![A-Za-z0-9_])__ajs[A-Z][A-Za-z0-9]*/',
				function ( $m ) use ( $names ) {
					return isset( $names[ $m[0] ] ) ? '__ajsb' . substr( $m[0], 5 ) : $m[0];
				},
				$new
			);
		}
		return is_string( $new ) ? $new : $text;
	}

	/**
	 * Is this "ajs-" name one of the builder's own? Some families are built
	 * from parts (ajs-b-widget--{type}, ajs-w-{module}--{option}), and
	 * ajs-cf-* comes from the contact form, now ajsb-cf-*.
	 *
	 * @param string $name CSS name.
	 * @return bool
	 */
	private static function is_builder_css_name( $name ) {
		if ( preg_match( '/^(?:data-)?ajs-(?:canvas|slider|sld|ly|tools|commerce|hide-login|simple-maintenance|form-submissions|shopify-price-sync)(?![a-z])/', $name ) ) {
			return false;
		}
		$names = self::css_names();
		return isset( $names[ $name ] ) || preg_match( '/^(?:data-)?ajs-(?:b|w)-|^ajs-accph|^ajs-cf(?:-|$)/', $name );
	}

	/**
	 * Old CSS names as a lookup table.
	 *
	 * @return array<string, bool>
	 */
	private static function css_names() {
		if ( null === self::$css_names ) {
			$list            = include AJSB_BUILDER_DIR . 'includes/upgrade-css-names.php';
			self::$css_names = array_fill_keys( is_array( $list ) ? $list : array(), true );
		}
		return self::$css_names;
	}

	/**
	 * Was a version before 1.14.0 used on this site?
	 *
	 * @return bool
	 */
	private static function has_old_data() {
		return false !== get_option( self::OLD_PREFIX . 'version' ) || false !== get_option( self::OLD_PREFIX . 'settings' );
	}

	/**
	 * Move options, post meta and templates to the new names. Every step can
	 * safely run again if a request is interrupted.
	 */
	private static function rename_data() {
		global $wpdb;

		$settings = get_option( self::OLD_PREFIX . 'settings' );
		if ( is_array( $settings ) && false === get_option( Ajsb_Builder_Settings::OPTION ) ) {
			update_option( Ajsb_Builder_Settings::OPTION, self::convert_settings( $settings ) );
		}

		$meta = array(
			'_ajs_builder_data'        => AJSB_BUILDER_META,
			'_ajs_builder_enabled'     => AJSB_BUILDER_ENABLED_META,
			'_ajs_builder_layout'      => '_ajsb_builder_layout',
			'_ajs_editor_mode'         => '_ajsb_builder_editor_mode',
			'_ajs_template_type'       => Ajsb_Builder_Templates::META_TYPE,
			'_ajs_template_conditions' => Ajsb_Builder_Templates::META_COND,
			'_ajs_template_sticky'     => Ajsb_Builder_Templates::META_STICKY,
			'_ajs_template_classes'    => Ajsb_Builder_Templates::META_CLASSES,
			'_ajs_template_source'     => Ajsb_Builder_Templates::META_SOURCE,
			'_ajs_template_enabled'    => Ajsb_Builder_Templates::META_ENABLED,
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time bulk rename; the cache is flushed below.
		foreach ( $meta as $old => $new ) {
			$wpdb->update( $wpdb->postmeta, array( 'meta_key' => $new ), array( 'meta_key' => $old ) );
		}
		$wpdb->update( $wpdb->posts, array( 'post_type' => Ajsb_Builder_Templates::POST_TYPE ), array( 'post_type' => 'ajs_template' ) );

		// The wishlist shortcode was renamed too.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = REPLACE( meta_value, %s, %s ) WHERE meta_key = %s",
				'[ajs_wishlist',
				'[ajsb_builder_wishlist',
				AJSB_BUILDER_META
			)
		);

		// Older versions kept style blocks in the post_content copy.
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_content FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_content LIKE %s",
				AJSB_BUILDER_META,
				'%' . $wpdb->esc_like( '<style>' ) . '%'
			)
		);
		foreach ( $posts as $post ) {
			$content = self::strip_styles( $post->post_content );
			if ( $content !== $post->post_content ) {
				$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $post->ID ) );
			}
		}

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . self::OLD_PREFIX . 'img_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . self::OLD_PREFIX . 'img_' ) . '%'
			)
		);
		// phpcs:enable

		wp_cache_flush();

		foreach ( array( 'settings', 'cache_ver', 'opt_scan', 'version' ) as $name ) {
			delete_option( self::OLD_PREFIX . $name );
		}
	}

	/**
	 * Remove the style blocks older versions wrote, and only those.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	private static function strip_styles( $content ) {
		$clean = preg_replace_callback(
			'#<style>(.*?)</style>#s',
			function ( $m ) {
				// Content from before 1.14.0 still carries the old "ajs-" names.
				$ours = false !== strpos( $m[1], '[data-ajs-id=' ) || false !== strpos( $m[1], '--ajs-' );
				return $ours ? '' : $m[0];
			},
			$content
		);
		return is_string( $clean ) ? $clean : $content;
	}

	/**
	 * Convert the font setting in the saved settings and presets.
	 *
	 * @param array $settings Saved settings.
	 * @return array
	 */
	private static function convert_settings( $settings ) {
		$settings = self::convert_font_url( $settings );
		if ( ! empty( $settings['style_presets'] ) && is_array( $settings['style_presets'] ) ) {
			foreach ( $settings['style_presets'] as $name => $tokens ) {
				if ( is_array( $tokens ) ) {
					$settings['style_presets'][ $name ] = self::convert_font_url( $tokens );
				}
			}
		}
		return $settings;
	}

	/**
	 * Replace the old font stylesheet URL with Google Fonts family names.
	 * Addresses of any other host are dropped.
	 *
	 * @param array $tokens Settings or preset tokens.
	 * @return array
	 */
	private static function convert_font_url( $tokens ) {
		if ( ! array_key_exists( 'style_webfonts_url', $tokens ) ) {
			return $tokens;
		}
		$url = html_entity_decode( (string) $tokens['style_webfonts_url'] );
		unset( $tokens['style_webfonts_url'] );

		$names = array();
		if ( 'fonts.googleapis.com' === wp_parse_url( $url, PHP_URL_HOST )
			&& preg_match_all( '/(?:^|&)family=([^&]+)/', (string) wp_parse_url( $url, PHP_URL_QUERY ), $m ) ) {
			foreach ( $m[1] as $value ) {
				foreach ( explode( '|', urldecode( $value ) ) as $family ) {
					$names[] = (string) strtok( $family, ':' );
				}
			}
		}
		$tokens['style_google_fonts'] = implode( ', ', Ajsb_Builder_Styles::font_families( implode( ',', $names ) ) );
		return $tokens;
	}
}
