<?php
/**
 * Plugin Name:       Local WebP Converter & Reference Migrator
 * Plugin URI:        https://github.com/MarcGeppert/wdg-local-webp-migrator
 * Description:       Convert local WordPress media to WebP using Imagick or GD with zero API keys or SaaS limits, preserve attachment IDs, rewrite stored DB references transactionally, and support 1-click guarded rollback.
 * Version:           1.2.1
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Webdesign Geppert
 * Author URI:        https://webdesign-geppert.de/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wdg-local-webp-migrator
 * Domain Path:       /languages
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgLocalWebpMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WDG_WEBP_VERSION', '1.2.1' );
define( 'WDG_WEBP_FILE', __FILE__ );
define( 'WDG_WEBP_DIR', plugin_dir_path( __FILE__ ) );
define( 'WDG_WEBP_URL', plugin_dir_url( __FILE__ ) );
define( 'WDG_WEBP_OPTION_SETTINGS', 'wdg_webp_settings' );

// Declare WooCommerce HPOS compatibility when WooCommerce is present.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

require_once WDG_WEBP_DIR . 'includes/class-store.php';
require_once WDG_WEBP_DIR . 'includes/class-references.php';
require_once WDG_WEBP_DIR . 'includes/class-converter.php';
require_once WDG_WEBP_DIR . 'includes/class-plugin.php';

/**
 * Return plugin settings merged with safe defaults.
 *
 * @return array{quality:int,skip_if_larger:bool,auto_convert:bool,output_buffer:bool,max_megapixels:int,delete_data_on_uninstall:bool}
 */
function wdg_webp_get_settings() {
	$defaults = array(
		'quality'                  => 82,
		'skip_if_larger'           => true,
		'auto_convert'             => true,
		'output_buffer'            => true,
		'max_megapixels'           => 16,
		'delete_data_on_uninstall' => false,
	);
	$saved    = get_option( WDG_WEBP_OPTION_SETTINGS, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}

	$quality = isset( $saved['quality'] ) ? absint( $saved['quality'] ) : $defaults['quality'];
	$quality = max( 50, min( 100, $quality ) );

	$max_mp = isset( $saved['max_megapixels'] ) ? absint( $saved['max_megapixels'] ) : $defaults['max_megapixels'];
	$max_mp = max( 4, min( 64, $max_mp ) );

	return array(
		'quality'                  => $quality,
		'skip_if_larger'           => array_key_exists( 'skip_if_larger', $saved ) ? (bool) $saved['skip_if_larger'] : true,
		'auto_convert'             => array_key_exists( 'auto_convert', $saved ) ? (bool) $saved['auto_convert'] : true,
		'output_buffer'            => array_key_exists( 'output_buffer', $saved ) ? (bool) $saved['output_buffer'] : true,
		'max_megapixels'           => $max_mp,
		'delete_data_on_uninstall' => ! empty( $saved['delete_data_on_uninstall'] ),
	);
}

register_activation_hook( __FILE__, array( 'WDG_WebP_Store', 'install' ) );
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'wdg_webp_tick' );
	}
);

add_action(
	'init',
	static function () {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Register bundled translations on init for ZIP/GitHub installs; no remote translation dependency.
		load_plugin_textdomain(
			'wdg-local-webp-migrator',
			false,
			dirname( plugin_basename( __FILE__ ) ) . '/languages'
		);
	},
	0
);

add_action( 'plugins_loaded', array( 'WDG_WebP_Plugin', 'boot' ) );
