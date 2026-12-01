<?php
/**
 * Plugin Name:       ByteCraftDZ Cash on Delivery for WooCommerce
 * Description:       Highly customizable one-page Cash On Delivery order form for Algerian WooCommerce stores: 69 wilayas (or the previous 58), communes, per-wilaya home/stop-desk shipping, product variations, custom fields and full style control.
 * Version:           1.1.1
 * Author:            ByteCraftDZ
 * Author URI:        https://www.facebook.com/bytecraftdz
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * Text Domain:       bytecraftdz-cash-on-delivery
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'DZCOD_VERSION', '1.1.1' );
define( 'DZCOD_FILE', __FILE__ );
define( 'DZCOD_PATH', plugin_dir_path( __FILE__ ) );
define( 'DZCOD_URL', plugin_dir_url( __FILE__ ) );

// Declare HPOS (custom order tables) compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'ByteCraftDZ Cash on Delivery for WooCommerce requires WooCommerce to be installed and active.', 'bytecraftdz-cash-on-delivery' ) . '</p></div>';
				}
			);
			return;
		}

		require_once DZCOD_PATH . 'includes/class-dzcod-settings.php';
		require_once DZCOD_PATH . 'includes/class-dzcod-frontend.php';
		require_once DZCOD_PATH . 'includes/class-dzcod-order.php';
		require_once DZCOD_PATH . 'includes/class-dzcod-cart.php';
		require_once DZCOD_PATH . 'includes/class-dzcod-risk.php';
		require_once DZCOD_PATH . 'includes/class-dzcod-leads.php';
		require_once DZCOD_PATH . 'includes/class-dzcod-sheets.php';
		require_once DZCOD_PATH . 'includes/class-dzcod-courier.php';

		add_filter( 'woocommerce_states', array( 'DZCOD_Settings', 'woocommerce_states' ) );

		DZCOD_Frontend::init();
		DZCOD_Order::init();
		DZCOD_Cart::init();
		DZCOD_Risk::init();
		DZCOD_Leads::init();
		DZCOD_Sheets::init();
		DZCOD_Courier::init();

		if ( is_admin() ) {
			require_once DZCOD_PATH . 'includes/class-dzcod-admin.php';
			DZCOD_Admin::init();
		}
	}
);

// Bundled French and Arabic translations (WordPress.org language packs, when present, take priority).
add_action(
	'init',
	function () {
		load_plugin_textdomain( 'bytecraftdz-cash-on-delivery', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- ships its own translations.
	}
);

// Stop the background jobs when the plugin is deactivated.
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'dzcod_purge_leads' );
		wp_clear_scheduled_hook( 'dzcod_courier_sync' );
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=dzcod' ) ) . '">' . esc_html__( 'Settings', 'bytecraftdz-cash-on-delivery' ) . '</a>' );
		return $links;
	}
);
