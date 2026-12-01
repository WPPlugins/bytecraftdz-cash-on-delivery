<?php
/**
 * Plugin Name:       ByteCraftDZ Cash on Delivery for WooCommerce
 * Description:       Highly customizable one-page Cash On Delivery order form for Algerian WooCommerce stores: 69 wilayas (or the previous 58), communes, per-wilaya home/stop-desk shipping, product variations, custom fields and full style control.
 * Version:           1.0.1
 * Author:            ByteCraftDZ
 * Author URI:        https://www.facebook.com/bytecraftdz
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * Text Domain:       bytecraftdz-cash-on-delivery
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'DZCOD_VERSION', '1.0.1' );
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

		add_filter( 'woocommerce_states', array( 'DZCOD_Settings', 'woocommerce_states' ) );

		DZCOD_Frontend::init();
		DZCOD_Order::init();
		DZCOD_Cart::init();

		if ( is_admin() ) {
			require_once DZCOD_PATH . 'includes/class-dzcod-admin.php';
			DZCOD_Admin::init();
		}
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=dzcod' ) ) . '">' . esc_html__( 'Settings', 'bytecraftdz-cash-on-delivery' ) . '</a>' );
		return $links;
	}
);
