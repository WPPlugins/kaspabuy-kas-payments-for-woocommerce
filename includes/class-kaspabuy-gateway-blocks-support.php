<?php
/**
 * Checkout block adapter for the Kaspa gateway.
 *
 * @package KaspaBuy
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Keep the gateway identifier shared by Checkout Blocks, orders and saved options.
 */
final class KaspaBuy_Gateway_Blocks_Support extends AbstractPaymentMethodType {

	/**
	 * WooCommerce payment method identifier.
	 *
	 * @var string
	 */
	protected $name = 'kaspa_gateway';

	/**
	 * Load the existing WooCommerce settings.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_kaspa_gateway_settings', array() );
	}

	/**
	 * Check that the merchant can offer this payment method.
	 *
	 * @return bool
	 */
	public function is_active() {
		$rate           = $this->get_setting( 'currency_to_usd_rate', 0 );
		$currency_ready = 'USD' === get_woocommerce_currency() || ( is_numeric( $rate ) && is_finite( (float) $rate ) && (float) $rate > 0 );
		$kpub           = $this->get_setting( 'kpub', '' );

		return $currency_ready
			&& 'yes' === $this->get_setting( 'enabled', 'no' )
			&& class_exists( 'KaspaBuy_Gateway' )
			&& KaspaBuy_Gateway::get_api_base( $this->settings )
			&& class_exists( 'KaspaBuy_HD_Deriver' )
			&& KaspaBuy_HD_Deriver::is_supported()
			&& is_string( $kpub )
			&& KaspaBuy_HD_Deriver::validate_kpub( $kpub );
	}

	/**
	 * Register the checkout adapter and its WordPress and WooCommerce dependencies.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		$path = KASPABUY_GATEWAY_PATH . 'assets/js/blocks.js';
		wp_register_script(
			'kaspabuy-gateway-blocks',
			KASPABUY_GATEWAY_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
			file_exists( $path ) ? (string) filemtime( $path ) : KASPABUY_GATEWAY_VERSION,
			true
		);
		return array( 'kaspabuy-gateway-blocks' );
	}

	/**
	 * Expose only the checkout display values to the Blocks client.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$title                     = $this->get_setting( 'title', 'KaspaPay' );
		$description               = $this->get_setting( 'description', '' );
		$legacy_description_hashes = array(
			'7c38869953b35e9fabf92ca834aa4520d61c2ecc3a887a17162ac57025ada1f1',
			'cc30ddaff742b0f714087b1ed0a3816238c8f9cffe36871416e7cba33304844c',
		);
		if ( ! is_string( $description ) || in_array( hash( 'sha256', $description ), $legacy_description_hashes, true ) ) {
			$description = '';
		}
		return array(
			'title'       => is_string( $title ) ? $title : 'KaspaPay',
			'description' => $description ? $description : 'Pay with Kaspa (KAS).',
			'icon'        => esc_url_raw( KASPABUY_GATEWAY_URL . 'assets/kaspa.png' ),
			'supports'    => array( 'products' ),
		);
	}
}
