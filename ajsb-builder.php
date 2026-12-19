<?php
/**
 * Plugin Name:       AJSB Builder
 * Plugin URI:        https://github.com/atishbachhar/ajsb-builder/
 * Author URI: https://atish.co.in
 * Description:       A lightweight, dependency-free Elementor-style visual page builder. Drag & drop sections, columns and modules (heading, text, image, logo, navigation, search, cart, my account, compare, button, social icons, image slider, icon box, icon list, gallery, tabs, accordion, counter, Google Map, Posts, Loop Carousel, Author Box, WooCommerce product tabs, product slider and more) and design pages visually with per-device visibility controls. Includes global colors, typography, buttons and design presets, six responsive starter header/footer templates plus JSON template export and import.
 * Version:           1.15.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            AJS
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ajs-builder
 *
 * @package AJSB_Builder
 */

defined( 'ABSPATH' ) || exit;

define( 'AJSB_BUILDER_VERSION', '1.15.0' );
define( 'AJSB_BUILDER_FILE', __FILE__ );
define( 'AJSB_BUILDER_DIR', plugin_dir_path( __FILE__ ) );
define( 'AJSB_BUILDER_URL', plugin_dir_url( __FILE__ ) );
define( 'AJSB_BUILDER_META', '_ajsb_builder_data' );
define( 'AJSB_BUILDER_ENABLED_META', '_ajsb_builder_enabled' );

require_once AJSB_BUILDER_DIR . 'includes/helpers.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-settings.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-cache.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-optimize.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-styles.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-icons.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-widgets.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-render.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-document.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-rest.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-templates.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-frontend.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-admin.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-upgrade.php';
require_once AJSB_BUILDER_DIR . 'includes/class-ajsb-builder-plugin.php';

/**
 * Main plugin bootstrap.
 *
 * @return Ajsb_Builder_Plugin
 */
function ajsb_builder_plugin() {
	return Ajsb_Builder_Plugin::instance();
}

ajsb_builder_plugin();

register_activation_hook( __FILE__, array( 'Ajsb_Builder_Plugin', 'on_activate' ) );
register_deactivation_hook( __FILE__, array( 'Ajsb_Builder_Plugin', 'on_deactivate' ) );

/**
 * Add plugin action links.
 *
 * @param array $links Existing links.
 * @return array
 */
function ajsb_builder_plugin_action_links( $links ) {
	$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=ajsb-builder-settings' ) ) . '">' . esc_html__( 'Settings', 'ajs-builder' ) . '</a>';
	$links[] = '<a href="' . esc_url( AJSB_BUILDER_URL . 'docs/index.html' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Documentation', 'ajs-builder' ) . '</a>';
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'ajsb_builder_plugin_action_links' );

