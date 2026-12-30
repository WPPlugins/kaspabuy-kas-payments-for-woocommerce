<?php
/**
 * Plugin Name: KaspaBuy – KAS Payments for WooCommerce
 * Plugin URI: https://github.com/hapince-code/kaspa-woocommerce-gateway
 * Description: Accept Kaspa (KAS) payments for WooCommerce orders.
 * Version: 2.3.7
 * Author: KaspaBuy
 * Author URI: https://kaspabuy.shop
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: kaspabuy-kas-payments-for-woocommerce
 * Requires at least: 6.0
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 * WC requires at least: 7.4
 * WC tested up to: 11.3
 *
 * @package KaspaBuy
 */

defined( 'ABSPATH' ) || exit;

define( 'KASPABUY_GATEWAY_VERSION', '2.3.7' );
define( 'KASPABUY_GATEWAY_PATH', plugin_dir_path( __FILE__ ) );
define( 'KASPABUY_GATEWAY_URL', plugin_dir_url( __FILE__ ) );

require_once KASPABUY_GATEWAY_PATH . 'includes/class-kaspabuy-install.php';
register_activation_hook( __FILE__, array( 'KaspaBuy_Install', 'install' ) );

/**
 * Declare support for current WooCommerce storage and checkout features.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Load and register the classic Payment Gateway API implementation.
 */
function kaspabuy_gateway_init() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}

	require_once KASPABUY_GATEWAY_PATH . 'includes/class-kaspabuy-hd-deriver.php';
	require_once KASPABUY_GATEWAY_PATH . 'includes/class-kaspabuy-counter.php';
	require_once KASPABUY_GATEWAY_PATH . 'includes/class-kaspabuy-lock.php';
	require_once KASPABUY_GATEWAY_PATH . 'includes/class-kaspabuy-gateway.php';
	add_action( 'admin_init', array( 'KaspaBuy_Install', 'maybe_install' ) );

	add_filter(
		'woocommerce_payment_gateways',
		static function ( $methods ) {
			$methods[] = 'KaspaBuy_Gateway';
			return $methods;
		}
	);

	// AJAX requests do not reliably instantiate every configured payment
	// gateway before WordPress dispatches the requested action. Register the
	// payment-status endpoint here so it is always available to guests and
	// signed-in customers.
	$ajax_callback = array( 'KaspaBuy_Gateway', 'kaspabuy_check_payment' );
	add_action( 'wp_ajax_kaspabuy_check_payment', $ajax_callback );
	add_action( 'wp_ajax_nopriv_kaspabuy_check_payment', $ajax_callback );
	add_action( 'wc_ajax_kaspabuy_check_payment', $ajax_callback );
}
add_action( 'plugins_loaded', 'kaspabuy_gateway_init', 11 );

/**
 * Register the Checkout block adapter when WooCommerce Blocks is available.
 */
function kaspabuy_gateway_register_blocks_support() {
	if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		return;
	}

	require_once KASPABUY_GATEWAY_PATH . 'includes/class-kaspabuy-gateway-blocks-support.php';

	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		static function ( $payment_method_registry ) {
			$payment_method_registry->register( new KaspaBuy_Gateway_Blocks_Support() );
		}
	);
}
add_action( 'woocommerce_blocks_loaded', 'kaspabuy_gateway_register_blocks_support' );

/**
 * Explain the missing dependency instead of failing silently.
 */
add_action(
	'admin_notices',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'KaspaBuy requires WooCommerce to be installed and activated.', 'kaspabuy-kas-payments-for-woocommerce' ) . '</p></div>';
			}
			return;
		}
		if ( ! class_exists( 'KaspaBuy_Gateway' ) || ! KaspaBuy_Gateway::can_manage_settings() ) {
			return;
		}
		$settings = get_option( 'woocommerce_kaspa_gateway_settings', array() );
		if ( 'yes' === ( $settings['enabled'] ?? 'no' ) && ! KaspaBuy_Gateway::get_api_base( $settings ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'KaspaPay checkout and unpaid order verification are paused. Configure your Kaspa REST server to resume.', 'kaspabuy-kas-payments-for-woocommerce' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=kaspa_gateway' ) ) . '">' . esc_html__( 'Open KaspaPay settings', 'kaspabuy-kas-payments-for-woocommerce' ) . '</a></p></div>';
		}
	}
);
