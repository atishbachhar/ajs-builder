<?php
/**
 * Front-end integration.
 *
 * @package AJSB_Builder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Front-end behaviour: template, assets and body classes.
 */
class Ajsb_Builder_Frontend {

	/**
	 * Query var flagging an editor preview request.
	 */
	const PREVIEW_VAR = 'ajsb_builder_preview';

	/**
	 * Style handle of the document being edited. The editor script replaces
	 * this block's CSS on every live render.
	 */
	const LIVE_HANDLE = 'ajsb-builder-live';

	/**
	 * Documents whose CSS is already enqueued (hash => true).
	 *
	 * @var array
	 */
	private static $enqueued_css = array();

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_filter( 'template_include', array( __CLASS__, 'template' ), 99 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// Late, so per-element rules print after the theme's stylesheets.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'element_styles' ), 999 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'wp_head', array( __CLASS__, 'preload_hero_bg' ), 2 );
		add_filter( 'get_the_excerpt', array( __CLASS__, 'excerpt' ), 10, 2 );
	}

	/**
	 * Is the current request an editor preview?
	 *
	 * @return bool
	 */
	public static function is_preview() {
		return isset( $_GET[ self::PREVIEW_VAR ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Is the current singular view an allowed builder post type?
	 *
	 * @return bool
	 */
	public static function is_allowed_singular() {
		if ( ! is_singular() && ! is_front_page() && ! ( is_home() && ! is_front_page() && (int) get_option( 'page_for_posts' ) > 0 ) ) {
			return false;
		}
		$id = self::queried_id();
		if ( ! $id ) {
			return false;
		}
		$type = get_post_type( $id );
		return $type && ( in_array( $type, Ajsb_Builder_Plugin::post_types(), true ) || Ajsb_Builder_Templates::POST_TYPE === $type );
	}

	/**
	 * Is the current singular view built with the builder?
	 *
	 * @return bool
	 */
	public static function is_builder_view() {
		if ( ! self::is_allowed_singular() ) {
			return false;
		}
		return Ajsb_Builder_Document::is_enabled( self::queried_id() );
	}

	/**
	 * Queried post id (works on the front page too).
	 *
	 * @return int
	 */
	private static function queried_id() {
		// A static Posts page is queried as the posts archive, not as a singular
		// page. Use its page ID so the builder can preview and enqueue assets for
		// the blog intro section while the theme keeps rendering the post list.
		if ( is_home() && ! is_front_page() ) {
			return (int) get_option( 'page_for_posts' );
		}
		if ( is_front_page() && ! is_home() ) {
			$front = (int) get_option( 'page_on_front' );
			if ( $front ) {
				return $front;
			}
		}
		return (int) get_queried_object_id();
	}

	/**
	 * Load our template for builder pages.
	 *
	 * The plugin owns the front-end template by default, but a theme can opt
	 * out (via `ajsb_builder_render_frontend`) or swap the file (via
	 * `ajsb_builder_tpl`) so a standalone theme can render builder pages
	 * its own way while staying compatible.
	 *
	 * @param string $template Template path.
	 * @return string
	 */
	public static function template( $template ) {
		if ( ! self::is_builder_view() && ! ( self::is_preview() && self::is_allowed_singular() ) ) {
			return $template;
		}

		/**
		 * Filter whether the plugin supplies the front-end template for a
		 * builder view. Return false to let the active theme handle it.
		 *
		 * @param bool   $render   Default true.
		 * @param string $template The theme template WordPress picked.
		 */
		if ( ! apply_filters( 'ajsb_builder_render_frontend', true, $template ) ) {
			return $template;
		}

		// Header/footer templates always render on a blank canvas so the user
		// designs the header/footer content on its own (never recursively).
		if ( Ajsb_Builder_Templates::POST_TYPE === get_post_type( self::queried_id() ) ) {
			$canvas = AJSB_BUILDER_DIR . 'templates/builder-canvas.php';
			$custom = file_exists( $canvas ) ? $canvas : $template;
		} else {
			$layout = get_post_meta( self::queried_id(), '_ajsb_builder_layout', true );
			$file   = ( 'canvas' === $layout ) ? 'builder-canvas.php' : 'builder.php';
			$path   = AJSB_BUILDER_DIR . 'templates/' . $file;
			$custom = file_exists( $path ) ? $path : $template;
		}

		/**
		 * Filter the front-end template chosen for a builder view.
		 *
		 * @param string $custom   Template the plugin selected.
		 * @param string $template The theme template WordPress picked.
		 */
		return apply_filters( 'ajsb_builder_tpl', $custom, $template );
	}

	/**
	 * Should front-end builder assets load for the current request?
	 *
	 * @return bool
	 */
	private static function needs_assets() {
		if ( self::is_builder_view() || self::is_preview() ) {
			return true;
		}
		return Ajsb_Builder_Templates::is_active( 'header' ) || Ajsb_Builder_Templates::is_active( 'footer' );
	}

	/**
	 * Enqueue front-end assets.
	 */
	public static function assets() {
		if ( ! self::needs_assets() ) {
			return;
		}

		wp_enqueue_style( 'ajsb-builder-frontend', AJSB_BUILDER_URL . 'assets/css/builder-frontend.css', array(), Ajsb_Builder_Cache::asset_ver( 'assets/css/builder-frontend.css' ) );

		wp_enqueue_script( 'ajsb-builder-frontend', AJSB_BUILDER_URL . 'assets/js/builder-frontend.js', array(), Ajsb_Builder_Cache::asset_ver( 'assets/js/builder-frontend.js' ), true );

		$webfonts = Ajsb_Builder_Styles::webfonts_url();
		if ( '' !== $webfonts ) {
			wp_enqueue_style( 'ajsb-builder-webfonts', $webfonts, array(), AJSB_BUILDER_VERSION );
		}

		$css = self::global_css();
		if ( '' !== $css ) {
			// With browser cache on, serve it as a cacheable file (the editor
			// preview keeps it inline). Falls back to inline if writing fails.
			$file = self::is_preview() ? '' : Ajsb_Builder_Cache::css_file_url( 'global', $css );
			if ( '' !== $file ) {
				wp_enqueue_style( 'ajsb-builder-global', $file, array( 'ajsb-builder-frontend' ), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the file name carries a content hash.
			} else {
				wp_add_inline_style( 'ajsb-builder-frontend', $css );
			}
		}
	}

	/**
	 * Enqueue the per-element CSS of every document this request will show.
	 */
	public static function element_styles() {
		if ( self::needs_assets() ) {
			if ( self::is_builder_view() || ( self::is_preview() && self::is_allowed_singular() ) ) {
				self::enqueue_document_css(
					Ajsb_Builder_Document::get( self::queried_id() ),
					self::is_preview() ? self::LIVE_HANDLE : ''
				);
			}
			foreach ( array( 'header', 'footer' ) as $type ) {
				$template = Ajsb_Builder_Templates::find( $type );
				if ( $template ) {
					self::enqueue_document_css( Ajsb_Builder_Document::get( $template ) );
				}
			}
		}

		// Builder switched off: the theme prints the markup copy kept in
		// post_content, which still needs its per-device rules.
		if ( self::is_allowed_singular() && ! self::is_builder_view() && ! self::is_preview() ) {
			$id = self::queried_id();
			if ( Ajsb_Builder_Document::has_saved_document( $id ) && false !== strpos( (string) get_post_field( 'post_content', $id ), 'data-ajsb-id=' ) ) {
				self::enqueue_document_css( Ajsb_Builder_Document::get( $id ) );
			}
		}
	}

	/**
	 * Enqueue the per-element CSS of a document (once per request).
	 *
	 * Called from wp_enqueue_scripts for known documents. When a document is
	 * first rendered after wp_head, WordPress prints the style in the footer.
	 *
	 * @param array  $data   Document data.
	 * @param string $handle Style handle; derived from the CSS when empty.
	 */
	public static function enqueue_document_css( $data, $handle = '' ) {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$css = Ajsb_Builder_Render::document_css( $data );
		if ( '' === $css ) {
			return;
		}
		$hash = substr( md5( $css ), 0, 12 );
		if ( isset( self::$enqueued_css[ $hash ] ) ) {
			return;
		}
		self::$enqueued_css[ $hash ] = true;

		$handle = '' !== $handle ? $handle : 'ajsb-builder-doc-' . $hash;
		$deps   = wp_style_is( 'ajsb-builder-frontend', 'registered' ) ? array( 'ajsb-builder-frontend' ) : array();
		wp_register_style( $handle, false, $deps, AJSB_BUILDER_VERSION );
		wp_add_inline_style( $handle, $css );
		wp_enqueue_style( $handle );
	}

	/**
	 * Preload the first section's background image with fetchpriority="high".
	 */
	public static function preload_hero_bg() {
		if ( self::is_preview() || ! self::is_builder_view() ) {
			return;
		}
		echo Ajsb_Builder_Render::hero_bg_preloads( Ajsb_Builder_Document::get( self::queried_id() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in hero_bg_preloads().
	}

	/**
	 * Global CSS from the settings: style tokens + container width.
	 *
	 * @return string
	 */
	private static function global_css() {
		return Ajsb_Builder_Styles::css();
	}

	/**
	 * Body classes.
	 *
	 * @param array $classes Classes.
	 * @return array
	 */
	public static function body_class( $classes ) {
		if ( self::is_builder_view() || ( self::is_preview() && self::is_allowed_singular() ) ) {
			$classes[] = 'ajsb-builder-page';
		}
		if ( self::is_preview() ) {
			$classes[] = 'ajsb-builder-preview';
		}
		if ( Ajsb_Builder_Templates::is_active( 'header' ) ) {
			$classes[] = 'ajsb-has-custom-header';
		}
		if ( Ajsb_Builder_Templates::is_active( 'footer' ) ) {
			$classes[] = 'ajsb-has-custom-footer';
		}
		return $classes;
	}

	/**
	 * Replace a builder page excerpt with a text summary.
	 *
	 * @param string  $excerpt Excerpt.
	 * @param WP_Post $post    Post.
	 * @return string
	 */
	public static function excerpt( $excerpt, $post = null ) {
		$post = $post ? $post : get_post();
		if ( ! $post || ! Ajsb_Builder_Document::is_enabled( $post->ID ) ) {
			return $excerpt;
		}
		$text = self::collect_text( Ajsb_Builder_Document::get( $post->ID ) );
		if ( '' === $text ) {
			return $excerpt;
		}
		return wp_trim_words( $text, 40 );
	}

	/**
	 * Pull the first bit of text out of a document (for excerpts/search).
	 *
	 * @param array $data Document.
	 * @return string
	 */
	private static function collect_text( $data ) {
		$out = '';
		if ( empty( $data['sections'] ) || ! is_array( $data['sections'] ) ) {
			return $out;
		}
		foreach ( $data['sections'] as $section ) {
			if ( empty( $section['columns'] ) ) {
				continue;
			}
			foreach ( $section['columns'] as $column ) {
				if ( empty( $column['widgets'] ) ) {
					continue;
				}
				foreach ( $column['widgets'] as $widget ) {
					foreach ( array( 'text', 'title', 'content', 'html' ) as $key ) {
						if ( ! empty( $widget['settings'][ $key ] ) && is_string( $widget['settings'][ $key ] ) ) {
							$out .= ' ' . wp_strip_all_tags( $widget['settings'][ $key ] );
						}
					}
					if ( strlen( trim( $out ) ) > 300 ) {
						return trim( $out );
					}
				}
			}
		}
		return trim( $out );
	}
}
