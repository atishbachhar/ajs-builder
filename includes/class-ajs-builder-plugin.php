<?php
/**
 * Plugin bootstrap.
 *
 * @package Ajs_Builder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ties the pieces together.
 */
class Ajs_Builder_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Ajs_Builder_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Instance accessor.
	 *
	 * @return Ajs_Builder_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		Ajs_Builder_Cache::init();
		Ajs_Builder_Optimize::init();
		Ajs_Builder_Rest::init();
		Ajs_Builder_Templates::init();
		Ajs_Builder_Frontend::init();

		add_action( 'init', array( __CLASS__, 'theme_shortcodes' ) );

		if ( is_admin() ) {
			Ajs_Builder_Admin::init();
		}
	}

	/**
	 * Shortcodes for features of the AJS Canvas theme.
	 *
	 * Themes may not register shortcodes, so the plugin does it for them.
	 * [ajs_wishlist] prints the AJS Canvas wishlist (e.g. in a Shortcode
	 * module) and is only added while that theme is active.
	 */
	public static function theme_shortcodes() {
		if ( function_exists( 'ajs_canvas_wishlist_markup' ) && ! shortcode_exists( 'ajs_wishlist' ) ) {
			add_shortcode( 'ajs_wishlist', 'ajs_canvas_wishlist_markup' );
		}
	}

	/**
	 * Post types the builder is available for.
	 *
	 * @return array
	 */
	public static function post_types() {
		$types = Ajs_Builder_Settings::get( 'post_types', array( 'page' ) );
		if ( ! is_array( $types ) || ! $types ) {
			$types = array( 'page' );
		}

		/**
		 * Filter which post types can use the builder.
		 *
		 * @param array $types Post type slugs.
		 */
		return apply_filters( 'ajs_builder_post_types', $types );
	}

	/**
	 * Deactivation: remove the cache/compression rules and generated files.
	 */
	public static function on_deactivate() {
		Ajs_Builder_Cache::on_deactivate();
		Ajs_Builder_Optimize::on_deactivate();
	}

	/**
	 * Activation.
	 */
	public static function on_activate() {
		if ( ! get_option( 'ajs_builder_version' ) ) {
			update_option( 'ajs_builder_version', AJS_BUILDER_VERSION );
		}
		if ( ! get_option( Ajs_Builder_Settings::OPTION ) ) {
			update_option( Ajs_Builder_Settings::OPTION, Ajs_Builder_Settings::defaults() );
		}
	}
}
