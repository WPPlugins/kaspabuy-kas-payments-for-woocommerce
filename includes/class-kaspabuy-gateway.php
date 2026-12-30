<?php
/**
 * WooCommerce Kaspa payment gateway.
 *
 * @package KaspaBuy
 */

defined( 'ABSPATH' ) || exit;

/** Integrate classic checkout and order receipt payment checks. */
class KaspaBuy_Gateway extends WC_Payment_Gateway {

	const SOMPI_PER_KAS = 100000000;

	/**
	 * Load the existing gateway settings and register display hooks.
	 */
	public function __construct() {
		$this->id                 = 'kaspa_gateway';
		$this->icon               = esc_url_raw( apply_filters( 'kaspabuy_gateway_icon', apply_filters( 'kaspa_gateway_icon', KASPABUY_GATEWAY_URL . 'assets/kaspa.png' ) ) );
		$this->has_fields         = false;
		$this->method_title       = __( 'KaspaPay', 'kaspabuy-kas-payments-for-woocommerce' );
		$this->method_description = __( 'Derives a unique receive address from your Kaspa account kpub for every order and verifies its on-chain UTXO payments.', 'kaspabuy-kas-payments-for-woocommerce' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title               = sanitize_text_field( $this->get_option( 'title', 'KaspaPay' ) );
		$stored_description        = wp_kses_post( $this->get_option( 'description', '' ) );
		$legacy_description_hashes = array(
			'7c38869953b35e9fabf92ca834aa4520d61c2ecc3a887a17162ac57025ada1f1',
			'cc30ddaff742b0f714087b1ed0a3816238c8f9cffe36871416e7cba33304844c',
		);
		if ( in_array( hash( 'sha256', $stored_description ), $legacy_description_hashes, true ) ) {
			$stored_description = 'Pay with Kaspa (KAS). Your unique payment address, amount, and QR code will be shown after placing the order.';
		}
		$this->description = $stored_description ? $stored_description : __( 'Pay with Kaspa (KAS).', 'kaspabuy-kas-payments-for-woocommerce' );
		$this->enabled     = $this->get_option( 'enabled', 'no' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'display_order_info' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_payment_scripts' ) );
	}

	/**
	 * Define the WooCommerce settings form.
	 */
	public function init_form_fields() {
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';

		$this->form_fields = array(
			'enabled'                => array(
				'title'       => __( 'Enable/Disable', 'kaspabuy-kas-payments-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable Kaspa payments', 'kaspabuy-kas-payments-for-woocommerce' ),
				'description' => __( 'Review External services in the readme before enabling. Your chosen server receives price requests and public receiving addresses for payment checks. QR codes are generated in the browser.', 'kaspabuy-kas-payments-for-woocommerce' ),
				'default'     => 'no',
			),
			'api_base'               => array(
				'title'       => __( 'Kaspa REST server URL', 'kaspabuy-kas-payments-for-woocommerce' ),
				'type'        => 'url',
				'default'     => '',
				'description' => __( 'Enter the HTTPS base URL of the Kaspa mainnet REST server you operate. Omit credentials, query parameters and endpoint paths such as /info/price. This server determines which orders are marked paid.', 'kaspabuy-kas-payments-for-woocommerce' ),
			),
			'title'                  => array(
				'title'       => __( 'Checkout title', 'kaspabuy-kas-payments-for-woocommerce' ),
				'type'        => 'text',
				'default'     => 'KaspaPay',
				'desc_tip'    => true,
				'description' => __( 'The payment method name shown to customers at checkout.', 'kaspabuy-kas-payments-for-woocommerce' ),
			),
			'description'            => array(
				'title'   => __( 'Description', 'kaspabuy-kas-payments-for-woocommerce' ),
				'type'    => 'textarea',
				'default' => __( 'Pay with Kaspa (KAS). Your unique payment address, amount, and QR code will be shown after placing the order.', 'kaspabuy-kas-payments-for-woocommerce' ),
			),
			'kpub'                   => array(
				'title'       => __( 'Kaspa account extended public key (kpub)', 'kaspabuy-kas-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Required. Enter the account-level kpub exported by your wallet (m/44\'/111111\'/account\'). The plugin derives a new address from receive branch 0 for each order. Never enter a kprv or seed phrase.', 'kaspabuy-kas-payments-for-woocommerce' ),
				'desc_tip'    => false,
			),
			'kno'                    => array(
				'title'             => __( 'Starting address index', 'kaspabuy-kas-payments-for-woocommerce' ),
				'type'              => 'number',
				'description'       => __( 'Preserves the legacy kno setting. The plugin increments it using the address history table. Never lower it after addresses have been used.', 'kaspabuy-kas-payments-for-woocommerce' ),
				'default'           => '0',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '2147483647',
					'step' => '1',
				),
			),
			'currency_to_usd_rate'   => array(
				/* translators: %s: store currency code. */
				'title'             => sprintf( __( 'USD value of 1 %s', 'kaspabuy-kas-payments-for-woocommerce' ), $currency ),
				'type'              => 'decimal',
				'description'       => 'USD' === $currency
					? __( 'Your store currency is USD, so this value is automatically set to 1.', 'kaspabuy-kas-payments-for-woocommerce' )
					: __( 'The Kaspa price API returns USD prices. For a non-USD store, enter the conversion rate; for example, enter 0.14 when 1 CNY equals 0.14 USD.', 'kaspabuy-kas-payments-for-woocommerce' ),
				'default'           => 'USD' === $currency ? '1' : '',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '0.00000001',
				),
			),
			'fallback_kas_usd_price' => array(
				'title'             => __( 'Fallback KAS/USD price', 'kaspabuy-kas-payments-for-woocommerce' ),
				'type'              => 'decimal',
				'description'       => __( 'Optional. Used only when the Kaspa price API is unavailable. Leave blank to prevent checkout when a safe price cannot be obtained.', 'kaspabuy-kas-payments-for-woocommerce' ),
				'default'           => '',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '0.00000001',
				),
			),
			'payment_check_interval' => array(
				'title'             => __( 'Payment check interval (seconds)', 'kaspabuy-kas-payments-for-woocommerce' ),
				'type'              => 'number',
				'default'           => '15',
				'custom_attributes' => array(
					'min'  => '10',
					'max'  => '300',
					'step' => '1',
				),
			),
			'debug'                  => array(
				'title'   => __( 'Debug logging', 'kaspabuy-kas-payments-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Write Kaspa API errors to the WooCommerce log', 'kaspabuy-kas-payments-for-woocommerce' ),
				'default' => 'no',
			),
		);
	}

	/**
	 * Display wallet prerequisites and the WooCommerce form.
	 */
	public function admin_options() {
		$server = self::get_api_base( $this->settings );
		if ( '' === $server && 'yes' !== $this->enabled ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Set up your Kaspa REST server to enable checkout and resume verification for unpaid orders. No public server is selected automatically.', 'kaspabuy-kas-payments-for-woocommerce' ) . '</p></div>';
		}
		if ( self::normalize_api_base( $this->get_option( 'api_base', '' ) ) !== $server ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Site code overrides the server URL. Check your Kaspa API filters before saving.', 'kaspabuy-kas-payments-for-woocommerce' ) . '</p></div>';
		}

		if ( ! KaspaBuy_HD_Deriver::is_supported() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The PHP BCMath extension is not enabled, so Kaspa addresses cannot be derived from your kpub. Enable BCMath in your hosting control panel.', 'kaspabuy-kas-payments-for-woocommerce' ) . '</p></div>';
		} elseif ( ! KaspaBuy_HD_Deriver::validate_kpub( $this->get_option( 'kpub', '' ) ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Enter a valid account-level Kaspa kpub. This payment method will remain hidden at checkout until it is configured.', 'kaspabuy-kas-payments-for-woocommerce' ) . '</p></div>';
		}

		parent::admin_options();
	}

	/**
	 * Use the same WooCommerce permission for setup notices and settings.
	 *
	 * @return bool
	 */
	public static function can_manage_settings() {
		// WC_Install registers this capability for administrators and shop managers.
		// phpcs:set WordPress.WP.Capabilities custom_capabilities[] manage_woocommerce
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Validate the whole form before WooCommerce writes any wallet settings.
	 *
	 * @return bool Whether settings changed.
	 */
	public function process_admin_options() {
		if ( ! self::can_manage_settings() ) {
			return false;
		}
		check_admin_referer( 'woocommerce-settings' );

		$lock = KaspaBuy_Lock::acquire( 'settings', 5 );
		if ( ! $lock ) {
			WC_Admin_Settings::add_error( __( 'Payment settings are busy. Please try again.', 'kaspabuy-kas-payments-for-woocommerce' ) );
			return false;
		}

		try {
			$this->refresh_settings();
			$values = array();
			$data   = $this->get_post_data();
			foreach ( $this->get_form_fields() as $key => $field ) {
				$value = $data[ $this->get_field_key( $key ) ] ?? null;
				if ( null === $value && 'checkbox' === $field['type'] ) {
					continue;
				}
				if ( ! is_string( $value ) ) {
					WC_Admin_Settings::add_error( __( 'Incomplete payment settings. Please reload the form.', 'kaspabuy-kas-payments-for-woocommerce' ) );
					return false;
				}
				$values[ $key ] = trim( wp_unslash( $value ) );
			}

			if ( '' !== $values['api_base'] && ! self::normalize_api_base( $values['api_base'] ) ) {
				WC_Admin_Settings::add_error( __( 'Use an HTTPS hostname with an optional path prefix. Omit credentials, query parameters and fragments.', 'kaspabuy-kas-payments-for-woocommerce' ) );
				return false;
			}
			if ( isset( $values['enabled'] ) && ! self::get_api_base( $values ) ) {
				WC_Admin_Settings::add_error( __( 'Configure a Kaspa REST server before enabling KaspaPay.', 'kaspabuy-kas-payments-for-woocommerce' ) );
				return false;
			}

			$kpub = $values['kpub'];
			if ( '' !== $kpub && ( strlen( $kpub ) > 120 || ! KaspaBuy_HD_Deriver::validate_kpub( $kpub ) ) ) {
				WC_Admin_Settings::add_error( __( 'The Kaspa kpub is invalid. Confirm that it is an account-level mainnet kpub, not a kprv, seed phrase, or regular address.', 'kaspabuy-kas-payments-for-woocommerce' ) );
				return false;
			}

			$index    = filter_var(
				$values['kno'],
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 0,
						'max_range' => 2147483647,
					),
				)
			);
			$interval = filter_var(
				$values['payment_check_interval'],
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 10,
						'max_range' => 300,
					),
				)
			);
			if ( false === $interval || false === $index || $index < (int) $this->get_option( 'kno', 0 ) ) {
				WC_Admin_Settings::add_error( __( 'Keep the current address index or increase it. Use a polling interval of 10 to 300 seconds.', 'kaspabuy-kas-payments-for-woocommerce' ) );
				return false;
			}

			foreach ( array( 'currency_to_usd_rate', 'fallback_kas_usd_price' ) as $key ) {
				$value = $values[ $key ];
				if ( '' !== $value && ( ! preg_match( '/^(?:[0-9]+[.,]?[0-9]*|[.,][0-9]+)$/D', $value ) || ! self::positive_number( $this->validate_decimal_field( $key, $value ) ) ) ) {
					WC_Admin_Settings::add_error( __( 'Enter a positive decimal rate or leave it blank.', 'kaspabuy-kas-payments-for-woocommerce' ) );
					return false;
				}
			}

			$saved = parent::process_admin_options();
			$this->init_settings();
			return $saved;
		} finally {
			KaspaBuy_Lock::release( $lock );
		}
	}

	/**
	 * Normalize the decimal separator before WooCommerce strips characters.
	 *
	 * @param string $key   Setting name.
	 * @param string $value Decimal field value.
	 * @return string
	 */
	public function validate_decimal_field( $key, $value ) {
		return parent::validate_decimal_field( $key, str_replace( ',', '.', (string) $value ) );
	}

	/**
	 * Store only a normalized base URL after validating the whole form.
	 *
	 * @param string $key   Setting name.
	 * @param mixed  $value Submitted URL.
	 * @return string
	 */
	public function validate_api_base_field( $key, $value ) {
		return self::normalize_api_base( $value );
	}

	/** Refresh the options cache after waiting for a concurrent save. */
	private function refresh_settings() {
		// The built-in request-only cache ignores the force argument.
		if ( ! wp_using_ext_object_cache() ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( $this->get_option_key(), 'options' );
		}
		wp_load_alloptions( true );
		wp_cache_get( $this->get_option_key(), 'options', true );
		$this->init_settings();
	}

	/**
	 * Reject non-numeric, negative, infinite and underflowed prices.
	 *
	 * @param mixed $value Price or rate.
	 * @return bool
	 */
	private static function positive_number( $value ) {
		return is_numeric( $value ) && is_finite( (float) $value ) && (float) $value > 0;
	}

	/**
	 * Check checkout prerequisites.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() || ! self::get_api_base( $this->settings ) || ! KaspaBuy_HD_Deriver::is_supported() || ! KaspaBuy_HD_Deriver::validate_kpub( $this->get_option( 'kpub', '' ) ) ) {
			return false;
		}

		$currency = get_woocommerce_currency();
		if ( 'USD' !== $currency && ! self::positive_number( $this->get_option( 'currency_to_usd_rate', 0 ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Validate a mainnet address before using it in a request.
	 *
	 * @param string $address Receive address.
	 * @return bool
	 */
	public static function is_valid_address( $address ) {
		return is_string( $address ) && 1 === preg_match( '/^kaspa:[a-z0-9]{61,63}$/D', $address );
	}

	/**
	 * Always return a failed checkout, even outside a customer session.
	 *
	 * @param string $message Customer-facing error.
	 * @return array
	 */
	private static function checkout_failure( $message ) {
		if ( function_exists( 'wc_add_notice' ) && did_action( 'woocommerce_init' ) && WC()->session ) {
			wc_add_notice( $message, 'error' );
		}
		return array( 'result' => 'failure' );
	}

	/**
	 * Serialize simultaneous submissions of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$lock = KaspaBuy_Lock::acquire( 'order_' . (int) $order_id );
		if ( ! $lock ) {
			return self::checkout_failure( __( 'Payment setup is busy. Please try again.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}
		try {
			return $this->prepare_payment( $order_id );
		} finally {
			KaspaBuy_Lock::release( $lock );
		}
	}

	/**
	 * Reuse existing quotes, including those from older versions.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 * @throws RuntimeException Caught locally if wallet settings or a reservation are invalid.
	 */
	private function prepare_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $this->id !== $order->get_payment_method() || $order->has_status( array( 'cancelled', 'refunded', 'trash' ) ) ) {
			return self::checkout_failure( __( 'The order could not be loaded. Please try again.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}

		if ( $order->is_paid() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}
		$base = self::get_api_base( $this->settings );
		if ( '' === $base ) {
			return self::checkout_failure( __( 'Kaspa payment verification is unavailable. Please contact the store before paying.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}

		// A checkout retry must keep its original unique address and quoted amount.
		if ( '' !== $order->get_meta( 'kaspa_address' ) ) {
			if ( ! self::is_valid_address( $order->get_meta( 'kaspa_address' ) ) || self::required_sompi( $order ) <= 0 ) {
				return self::checkout_failure( __( 'The existing payment details could not be verified. Please contact the store administrator.', 'kaspabuy-kas-payments-for-woocommerce' ) );
			}
			return array(
				'result'   => 'success',
				'redirect' => add_query_arg( 'show_kaspa_payment', 'yes', $this->get_return_url( $order ) ),
			);
		}

		$kpub = trim( (string) $this->get_option( 'kpub', '' ) );
		if ( ! KaspaBuy_HD_Deriver::is_supported() || ! KaspaBuy_HD_Deriver::validate_kpub( $kpub ) ) {
			return self::checkout_failure( __( 'The Kaspa extended public key or the server BCMath extension is not configured correctly. Please contact the store administrator.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}

		$kas_price = $this->get_kas_usd_price( $base );
		if ( is_wp_error( $kas_price ) ) {
			$this->log( 'Kaspa price request failed.', 'error' );
			return self::checkout_failure( __( 'The KAS price is temporarily unavailable. Please try again later.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}

		$currency_rate = 'USD' === $order->get_currency() ? 1.0 : $this->get_option( 'currency_to_usd_rate', 0 );
		if ( ! self::positive_number( $currency_rate ) ) {
			return self::checkout_failure( __( 'The store currency to USD conversion rate has not been configured. Please contact the store administrator.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}

		$quote = ceil( ( (float) $order->get_total() * (float) $currency_rate / (float) $kas_price ) * self::SOMPI_PER_KAS );
		if ( ! self::positive_number( $quote ) || $quote >= PHP_INT_MAX ) {
			return self::checkout_failure( __( 'The order amount cannot be quoted in KAS.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}
		$required_sompi = (int) $quote;
		$amount         = self::format_kas_amount( $required_sompi );

		$lock = KaspaBuy_Lock::acquire( 'settings', 5 );
		if ( ! $lock ) {
			return self::checkout_failure( __( 'Payment setup is busy. Please try again.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}
		try {
			$this->refresh_settings();
			if ( trim( (string) $this->get_option( 'kpub', '' ) ) !== $kpub || self::get_api_base( $this->settings ) !== $base ) {
				throw new RuntimeException( 'Payment settings changed.' );
			}
			$reservation = KaspaBuy_Counter::reserve_address( $kpub, max( 0, (int) $this->get_option( 'kno', 0 ) ), $order_id );
			$address     = $reservation['address'];
			$kno         = (int) $reservation['kno'];
			if ( ! self::is_valid_address( $address ) ) {
				throw new RuntimeException( 'Invalid address reservation.' );
			}
			$this->update_option( 'kno', max( $kno + 1, (int) $this->get_option( 'kno', 0 ) ) );
		} catch ( Exception $exception ) {
			$this->log( 'Address reservation failed.', 'error' );
			return self::checkout_failure( __( 'A Kaspa payment address could not be generated. Please contact the store administrator.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		} finally {
			KaspaBuy_Lock::release( $lock );
		}

		$order->update_meta_data( 'kaspa_address', $address );
		$order->update_meta_data( 'kaspa_kno', (string) $kno );
		$order->update_meta_data( 'kaspa_rate', (string) $kas_price );
		$order->update_meta_data( 'kaspa_kasqt', $amount );
		$order->update_meta_data( 'kaspa_required_sompi', (string) $required_sompi );
		$order->update_meta_data( 'kaspa_payment_created_ms', (string) ( time() * 1000 ) );
		$order->delete_meta_data( 'kaspa_txid' );
		if ( ! $order->save() || ! $order->update_status( 'on-hold', __( 'Awaiting Kaspa blockchain payment confirmation', 'kaspabuy-kas-payments-for-woocommerce' ) ) ) {
			return self::checkout_failure( __( 'The payment details could not be saved. Please try again.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}
		/* translators: 1: amount in KAS, 2: receiving address, 3: USD price per KAS. */
		$order->add_order_note( sprintf( __( 'Awaiting a payment of %1$s KAS to %2$s (KAS/USD: %3$s).', 'kaspabuy-kas-payments-for-woocommerce' ), $amount, $address, $kas_price ) );

		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => add_query_arg( 'show_kaspa_payment', 'yes', $this->get_return_url( $order ) ),
		);
	}

	/**
	 * Load the payment popup only on the order details pages.
	 */
	public function enqueue_payment_scripts() {
		if ( ! function_exists( 'is_order_received_page' ) || ( ! is_order_received_page() && ! is_wc_endpoint_url( 'view-order' ) ) ) {
			return;
		}

		$dependencies = array( 'jquery' );
		$qr_path      = '/assets/js/jquery-qrcode/jquery.qrcode.js';
		if ( wp_script_is( 'wc-qrcode', 'registered' ) ) {
			$dependencies[] = 'wc-qrcode';
		} elseif ( is_readable( WC()->plugin_path() . $qr_path ) ) {
			wp_register_script( 'kaspabuy-gateway-qrcode', WC()->plugin_url() . $qr_path, array( 'jquery' ), WC_VERSION, true );
			$dependencies[] = 'kaspabuy-gateway-qrcode';
		}
		wp_enqueue_style( 'kaspabuy-payment-styles', KASPABUY_GATEWAY_URL . 'assets/css/payment-popup.css', array(), KASPABUY_GATEWAY_VERSION );
		wp_enqueue_script( 'kaspabuy-payment-scripts', KASPABUY_GATEWAY_URL . 'assets/js/payment-popup.js', $dependencies, (string) filemtime( KASPABUY_GATEWAY_PATH . 'assets/js/payment-popup.js' ), true );
		wp_localize_script(
			'kaspabuy-payment-scripts',
			'kaspabuy_payment_vars',
			array(
				'ajax_url'       => class_exists( 'WC_AJAX' ) ? WC_AJAX::get_endpoint( 'kaspabuy_check_payment' ) : admin_url( 'admin-ajax.php' ),
				'fallback_url'   => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'kaspabuy_check_payment' ),
				'check_interval' => max( 10, min( 300, (int) $this->get_option( 'payment_check_interval', 15 ) ) ) * 1000,
				'i18n'           => array(
					// Keep the customer payment UI in English even when a stale
					// site-level translation file exists from an older release.
					'copied'            => 'Copied',
					'copy_failed'       => 'Copy failed. Please copy the address manually.',
					'waiting_payment'   => 'Waiting for payment confirmation...',
					'payment_confirmed' => 'Payment confirmed!',
					'check_failed'      => 'Payment status is temporarily unavailable. Retrying automatically.',
					'refresh_required'  => 'Payment checking has stopped. Refresh the page to continue.',
					'timed_out'         => 'Automatic checking has paused. Refresh the page to continue.',
				),
			)
		);
	}

	/**
	 * Render payment information for the authorized viewer.
	 *
	 * @param WC_Order $order Current order.
	 */
	public function display_order_info( $order ) {
		if ( ! $order instanceof WC_Order || $this->id !== $order->get_payment_method() ) {
			return;
		}

		// Only display the order key on an authorized, read-only WooCommerce page.
		$key = filter_input( INPUT_GET, 'key', FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[!-~]{1,200}$/D' ) ) );
		if ( ! self::can_view_payment( $order, $key ) ) {
			return;
		}

		$address = (string) $order->get_meta( 'kaspa_address' );
		$amount  = (string) $order->get_meta( 'kaspa_kasqt' );
		$paid    = self::format_kas_amount( max( 0, (int) $order->get_meta( 'kaspa_received_sompi' ) ) );
		$txid    = (string) $order->get_meta( 'kaspa_txid' );
		if ( ! self::is_valid_address( $address ) || ! self::positive_number( $amount ) || $order->has_status( array( 'cancelled', 'refunded', 'trash' ) ) ) {
			return;
		}

		echo '<section class="kaspa-payment-section">';
		echo '<h2>' . esc_html( 'Kaspa Payment Information' ) . '</h2>';
		if ( $order->is_paid() ) {
			echo '<p class="kaspa-payment-confirmed">' . esc_html( 'Payment confirmed.' ) . '</p>';
			if ( $txid ) {
				echo '<p><strong>' . esc_html( 'Transaction ID:' ) . '</strong> <code>' . esc_html( $txid ) . '</code></p>';
			}
			echo '</section>';
			return;
		}

		if ( ! self::get_api_base( $this->settings ) ) {
			echo '<p>' . esc_html__( 'Payment verification is unavailable. Please contact the store before sending funds. If you already paid, do not pay again.', 'kaspabuy-kas-payments-for-woocommerce' ) . '</p></section>';
			return;
		}

		$payment_uri = $address . '?amount=' . rawurlencode( $amount );
		echo '<p><button type="button" class="button show-kaspa-payment-popup" data-order-id="' . esc_attr( $order->get_id() ) . '">' . esc_html( 'Show payment details' ) . '</button></p>';
		echo '<div id="kaspa-payment-popup" class="kaspa-payment-modal" aria-hidden="true">';
		echo '<div class="kaspa-payment-modal-content" role="dialog" aria-modal="true" aria-labelledby="kaspa-payment-title">';
		echo '<button type="button" class="kaspa-payment-close" aria-label="' . esc_attr( 'Close' ) . '">&times;</button>';
		echo '<h2 id="kaspa-payment-title">' . esc_html( 'Kaspa Payment Details' ) . '</h2>';
		echo '<div class="kaspa-payment-info"><div class="kaspa-payment-qr">';
		echo '<img data-kaspabuy-uri="' . esc_attr( $payment_uri ) . '" alt="' . esc_attr( 'Kaspa payment QR code' ) . '">';
		echo '</div><div class="kaspa-payment-details">';
		echo '<p><strong>' . esc_html( 'Payment address:' ) . '</strong><br><code class="kaspa-address">' . esc_html( $address ) . '</code> <button type="button" class="button copy-address" data-address="' . esc_attr( $address ) . '">' . esc_html( 'Copy' ) . '</button></p>';
		echo '<p class="kaspa-exact-amount-note">' . esc_html( 'This is the unique payment address for this order. You may pay in one or multiple transfers; the order is confirmed automatically once the total received reaches the amount due.' ) . '</p>';
		echo '<div class="payment-status" data-order-id="' . esc_attr( $order->get_id() ) . '" data-order-key="' . esc_attr( $order->get_order_key() ) . '">';
		echo '<div class="kaspa-payment-progress">';
		echo '<div class="kaspa-payment-progress-row"><span>' . esc_html( 'Payment required' ) . '</span><strong class="kaspa-payment-progress-value"><span class="kaspa-required-amount">' . esc_html( $amount ) . '</span> KAS</strong></div>';
		echo '<div class="kaspa-payment-progress-row"><span>' . esc_html( 'Amount paid' ) . '</span><strong class="kaspa-payment-progress-value"><span class="kaspa-paid-amount">' . esc_html( $paid ) . '</span> KAS</strong></div>';
		echo '</div>';
		echo '<p class="status-message">' . esc_html( 'Waiting for payment confirmation...' ) . '</p><div class="loading-spinner"></div></div>';
		echo '</div></div></div></div></section>';
	}

	/**
	 * An account order requires the signed-in owner. A guest order always
	 * requires the original, non-empty order key, even after login.
	 *
	 * @param WC_Order $order     Requested order.
	 * @param mixed    $order_key Key provided by the visitor.
	 * @return bool
	 */
	private static function can_view_payment( $order, $order_key ) {
		$owner = (int) $order->get_user_id();
		if ( $owner > 0 ) {
			return is_user_logged_in() && get_current_user_id() === $owner;
		}

		return is_string( $order_key ) && '' !== $order_key && hash_equals( (string) $order->get_order_key(), $order_key );
	}

	/**
	 * Verify the POST nonce before looking up an order or creating a gateway.
	 */
	public static function kaspabuy_check_payment() {
		if ( ! isset( $_POST['nonce'] ) || ! is_string( $_POST['nonce'] ) || ! check_ajax_referer( 'kaspabuy_check_payment', 'nonce', false ) ) {
			wp_send_json_error(
				array(
					'code'    => 'invalid_nonce',
					'message' => 'Refresh the page to continue.',
				),
				403
			);
			return;
		}

		$order_id = isset( $_POST['order_id'] ) && is_string( $_POST['order_id'] ) ? filter_var( wp_unslash( $_POST['order_id'] ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) : false;
		$key      = isset( $_POST['order_key'] ) && is_string( $_POST['order_key'] ) ? filter_var( wp_unslash( $_POST['order_key'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[!-~]{1,200}$/D' ) ) ) : '';
		if ( ! $order_id || false === $key || sanitize_text_field( $key ) !== $key ) {
			wp_send_json_error(
				array(
					'code'    => 'forbidden',
					'message' => 'Invalid order request.',
				),
				403
			);
			return;
		}

		$lock = KaspaBuy_Lock::acquire( 'order_' . $order_id );
		if ( ! $lock ) {
			wp_send_json_error( array( 'message' => 'Payment check is busy. Retrying automatically.' ), 503 );
			return;
		}

		try {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || 'kaspa_gateway' !== $order->get_payment_method() || ! self::can_view_payment( $order, $key ) ) {
				$result = new WP_Error( 'forbidden', 'You are not authorized to view this order.' );
			} elseif ( ! $order->is_paid() && ! $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
				$result = new WP_Error( 'forbidden', 'This order is no longer awaiting payment.' );
			} else {
				$gateway = new self();
				$result  = $gateway->check_order_payment( $order );
			}
		} finally {
			KaspaBuy_Lock::release( $lock );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				),
				'forbidden' === $result->get_error_code() ? 403 : 503
			);
			return;
		}
		wp_send_json_success( $result );
	}

	/**
	 * Verify and persist payment under the order lock.
	 *
	 * @param WC_Order $order Authorized order.
	 * @return array|WP_Error
	 */
	private function check_order_payment( $order ) {
		if ( $order->is_paid() ) {
			return $this->completed_response( $order );
		}

		$base = self::get_api_base( $this->settings );
		if ( '' === $base ) {
			return new WP_Error( 'kaspabuy_missing_server', 'Payment verification is unavailable. Contact the store before sending funds. If you already paid, do not pay again.' );
		}

		$result = $this->find_payment_transaction( $order, $base );
		if ( is_wp_error( $result ) ) {
			$this->log( 'Kaspa payment check failed.', 'error' );
			return new WP_Error( 'kaspabuy_unavailable', 'Payment status is temporarily unavailable. Retrying automatically.' );
		}

		$stored_received_sompi = max( 0, (int) $order->get_meta( 'kaspa_received_sompi' ) );
		$reported_sompi        = isset( $result['received_sompi'] ) ? max( 0, (int) $result['received_sompi'] ) : 0;
		$received_sompi        = max( $stored_received_sompi, $reported_sompi );
		$metadata_changed      = false;
		if ( $received_sompi !== $stored_received_sompi ) {
			$order->update_meta_data( 'kaspa_received_sompi', (string) $received_sompi );
			$metadata_changed = true;
		}

		if ( ! empty( $result['transaction_ids'] ) ) {
			$transaction_ids = array_map( 'sanitize_text_field', $result['transaction_ids'] );
			if ( $transaction_ids !== (array) $order->get_meta( 'kaspa_transaction_ids' ) ) {
				$order->update_meta_data( 'kaspa_transaction_ids', $transaction_ids );
				$metadata_changed = true;
			}
		}

		if ( ! empty( $result['transaction_id'] ) ) {
			$txid = sanitize_text_field( $result['transaction_id'] );
			// WooCommerce persists the pending metadata with the status change.
			$order->update_meta_data( 'kaspa_txid', $txid );
			if ( ! $order->payment_complete( $txid ) || ! $order->is_paid() ) {
				return new WP_Error( 'kaspabuy_incomplete', 'Payment confirmation is pending. Retrying automatically.' );
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: received KAS amount, 2: comma-separated transaction IDs. */
					__( 'Kaspa payment confirmed. Received %1$s KAS in total. Transaction ID(s): %2$s', 'kaspabuy-kas-payments-for-woocommerce' ),
					self::format_kas_amount( (int) $result['received_sompi'] ),
					implode( ', ', $result['transaction_ids'] )
				)
			);
			return $this->completed_response( $order );
		}

		if ( $metadata_changed ) {
			$order->save();
		}

		$response_data            = $this->get_payment_progress_data( $order, $received_sompi );
		$response_data['status']  = 'pending';
		$response_data['message'] = 'Waiting for payment confirmation...';
		return $response_data;
	}

	/**
	 * Build the successful payment response.
	 *
	 * @param WC_Order $order Paid order.
	 * @return array
	 */
	private function completed_response( $order ) {
		$response_data             = $this->get_payment_progress_data( $order );
		$response_data['status']   = 'completed';
		$response_data['message']  = 'Payment confirmed!';
		$response_data['txid']     = (string) $order->get_meta( 'kaspa_txid' );
		$response_data['redirect'] = esc_url_raw( $order->get_checkout_order_received_url() );
		return $response_data;
	}

	/**
	 * Format payment amounts for the customer.
	 *
	 * @param WC_Order $order          Order being checked.
	 * @param int|null $received_sompi Updated received amount, if known.
	 * @return array
	 */
	private function get_payment_progress_data( $order, $received_sompi = null ) {
		$required_sompi = max( 0, (int) $order->get_meta( 'kaspa_required_sompi' ) );
		if ( null === $received_sompi ) {
			$received_sompi = max( 0, (int) $order->get_meta( 'kaspa_received_sompi' ) );
		}

		$required_amount = $required_sompi > 0
			? self::format_kas_amount( $required_sompi )
			: (string) $order->get_meta( 'kaspa_kasqt' );

		return array(
			'required_amount' => $required_amount,
			'paid_amount'     => self::format_kas_amount( max( 0, (int) $received_sompi ) ),
		);
	}

	/**
	 * Support pre-sompi orders without replacing their original quote.
	 *
	 * @param WC_Order $order Payment order.
	 * @return int
	 */
	private static function required_sompi( $order ) {
		$required = $order->get_meta( 'kaspa_required_sompi' );
		if ( '' !== $required && '0' !== (string) $required ) {
			return self::parse_sompi( $required );
		}
		$legacy = $order->get_meta( 'kaspa_kasqt' );
		if ( ! self::positive_number( $legacy ) || (float) $legacy * self::SOMPI_PER_KAS >= PHP_INT_MAX ) {
			return 0;
		}
		return (int) round( (float) $legacy * self::SOMPI_PER_KAS );
	}

	/**
	 * Check accepted transaction outputs for this order.
	 *
	 * @param WC_Order $order Order being checked.
	 * @param string   $base  Validated Kaspa REST server for this check.
	 * @return array|WP_Error
	 */
	private function find_payment_transaction( $order, $base ) {
		$address        = (string) $order->get_meta( 'kaspa_address' );
		$required_sompi = self::required_sompi( $order );
		$created_ms     = (int) $order->get_meta( 'kaspa_payment_created_ms' );

		if ( $created_ms <= 0 && $order->get_date_created() ) {
			$created_ms = (int) $order->get_date_created()->getTimestamp() * 1000;
		}

		if ( ! self::is_valid_address( $address ) || $required_sompi <= 0 ) {
			return new WP_Error( 'invalid_payment_data', __( 'The order does not contain valid Kaspa payment data.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}

		$after = max( 0, $created_ms - 120000 );
		$url   = add_query_arg(
			array(
				'limit'      => 200,
				'after'      => $after,
				'fields'     => 'transaction_id,is_accepted,outputs,block_time',
				'acceptance' => 'accepted',
			),
			$base . '/addresses/' . rawurlencode( $address ) . '/full-transactions-page'
		);

		$transactions = $this->api_get_json( $url );
		if ( is_wp_error( $transactions ) || array_values( $transactions ) !== $transactions ) {
			$this->log( 'Transaction history unavailable. Trying the address UTXO set.', 'warning' );
			$utxo_result = $this->find_payment_from_utxos( $order, $address, $required_sompi, $base );
			if ( is_wp_error( $utxo_result ) ) {
				return new WP_Error(
					'kaspa_api_unavailable',
					'Kaspa payment information is unavailable.'
				);
			}
			return $utxo_result;
		}

		$received_sompi       = 0;
		$transaction_ids      = array();
		$counted_transactions = array();

		foreach ( $transactions as $transaction ) {
			if ( true !== ( $transaction['is_accepted'] ?? false ) || ! self::valid_transaction_id( $transaction['transaction_id'] ?? null ) || ! is_array( $transaction['outputs'] ?? null ) || ( isset( $transaction['block_time'] ) && ( ! is_int( $transaction['block_time'] ) || $transaction['block_time'] < $after ) ) ) {
				continue;
			}

			$transaction_id = strtolower( $transaction['transaction_id'] );
			if ( isset( $counted_transactions[ $transaction_id ] ) ) {
				continue;
			}

			$transaction_received = 0;
			$seen_outputs         = array();
			foreach ( $transaction['outputs'] as $output ) {
				$index  = $output['index'] ?? null;
				$amount = self::parse_sompi( $output['amount'] ?? null );
				if ( ! is_int( $index ) || $index < 0 || isset( $seen_outputs[ $index ] ) || ( $output['script_public_key_address'] ?? null ) !== $address || $amount <= 0 ) {
					continue;
				}
				$seen_outputs[ $index ] = true;
				$transaction_received  += $amount;
			}

			if ( $transaction_received > 0 && ! $this->is_transaction_used( $transaction_id, $order->get_id() ) ) {
				$counted_transactions[ $transaction_id ] = true;
				$transaction_ids[]                       = $transaction_id;
				$received_sompi                         += $transaction_received;
			}
		}

		if ( ! is_int( $received_sompi ) ) {
			return new WP_Error( 'kaspabuy_amount_overflow', 'Invalid transaction amount.' );
		}
		$result = array(
			'transaction_ids' => $transaction_ids,
			'received_sompi'  => $received_sompi,
		);
		if ( $received_sompi >= $required_sompi && ! empty( $transaction_ids ) ) {
			$result['transaction_id'] = $transaction_ids[0];
		}

		return $result;
	}

	/**
	 * Fall back to the current accepted UTXO set when transaction history is
	 * unavailable. Each order owns a fresh address, so its UTXOs cannot belong
	 * to a different order.
	 *
	 * @param WC_Order $order          Current order.
	 * @param string   $address        Expected recipient.
	 * @param int      $required_sompi Required amount in sompi.
	 * @param string   $base           Same validated server as the history request.
	 * @return array|WP_Error
	 */
	private function find_payment_from_utxos( $order, $address, $required_sompi, $base ) {
		$url   = $base . '/addresses/' . rawurlencode( $address ) . '/utxos';
		$utxos = $this->api_get_json( $url );
		if ( is_wp_error( $utxos ) ) {
			return $utxos;
		}

		if ( array_values( $utxos ) !== $utxos ) {
			return new WP_Error( 'kaspabuy_invalid_utxos', 'Invalid UTXO response.' );
		}
		$received_sompi  = 0;
		$transaction_ids = array();
		$used_cache      = array();
		$seen            = array();

		foreach ( $utxos as $utxo ) {
			$transaction_id = $utxo['outpoint']['transactionId'] ?? null;
			$index          = $utxo['outpoint']['index'] ?? null;
			$amount         = self::parse_sompi( $utxo['utxoEntry']['amount'] ?? null );
			if ( ( $utxo['address'] ?? null ) !== $address || ! self::valid_transaction_id( $transaction_id ) || ! is_int( $index ) || $index < 0 || $amount <= 0 ) {
				continue;
			}
			$transaction_id = strtolower( $transaction_id );
			if ( isset( $seen[ $transaction_id ][ $index ] ) ) {
				continue;
			}
			$seen[ $transaction_id ][ $index ] = true;

			if ( ! array_key_exists( $transaction_id, $used_cache ) ) {
				$used_cache[ $transaction_id ] = $this->is_transaction_used( $transaction_id, $order->get_id() );
			}
			if ( $used_cache[ $transaction_id ] ) {
				continue;
			}

			$received_sompi                    += $amount;
			$transaction_ids[ $transaction_id ] = true;
		}

		$transaction_ids = array_keys( $transaction_ids );
		if ( ! is_int( $received_sompi ) ) {
			return new WP_Error( 'kaspabuy_amount_overflow', 'Invalid transaction amount.' );
		}
		$result = array(
			'transaction_ids' => $transaction_ids,
			'received_sompi'  => $received_sompi,
		);
		if ( $received_sompi >= $required_sompi && ! empty( $transaction_ids ) ) {
			$result['transaction_id'] = $transaction_ids[0];
		}

		return $result;
	}

	/**
	 * Validate the API transaction identifier before using it in an order query.
	 *
	 * @param mixed $value Transaction ID.
	 * @return bool
	 */
	private static function valid_transaction_id( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{64}$/iD', $value );
	}

	/**
	 * History returns integers, the UTXO endpoint returns decimal strings.
	 *
	 * @param mixed $value Output amount.
	 * @return int
	 */
	private static function parse_sompi( $value ) {
		if ( ! is_int( $value ) && ! is_string( $value ) ) {
			return 0;
		}
		$amount = filter_var( $value, FILTER_VALIDATE_INT );
		return $amount > 0 && (string) $amount === (string) $value ? $amount : 0;
	}

	/**
	 * Look up the transaction ID recorded by WC_Order::payment_complete().
	 *
	 * WooCommerce maps this field to the appropriate store for HPOS and
	 * legacy orders. At most one match can be this checkout retry.
	 *
	 * @param string $transaction_id   Transaction identifier.
	 * @param int    $current_order_id Order being checked.
	 * @return bool
	 */
	private function is_transaction_used( $transaction_id, $current_order_id ) {
		$orders = wc_get_orders(
			array(
				'transaction_id' => $transaction_id,
				'limit'          => 2,
				'return'         => 'ids',
			)
		);

		return ! empty( array_diff( $orders, array( $current_order_id ) ) );
	}

	/**
	 * Read the cached price, live quote or configured fallback.
	 *
	 * @param string $base Validated Kaspa REST server for this quote.
	 * @return float|WP_Error
	 */
	private function get_kas_usd_price( $base ) {
		if ( '' === $base ) {
			return new WP_Error( 'kaspabuy_missing_server', 'A Kaspa REST server is required.' );
		}

		$cache_key = 'kaspabuy_gateway_usd_price_' . md5( $base );
		$cached    = get_transient( $cache_key );
		if ( self::positive_number( $cached ) ) {
			return (float) $cached;
		}

		$result = $this->api_get_json( $base . '/info/price' );
		if ( ! is_wp_error( $result ) && self::positive_number( $result['price'] ?? null ) ) {
			$price = (float) $result['price'];
			set_transient( $cache_key, $price, MINUTE_IN_SECONDS );
			return $price;
		}

		$fallback = $this->get_option( 'fallback_kas_usd_price', 0 );
		if ( self::positive_number( $fallback ) ) {
			$this->log( 'Using the configured fallback KAS/USD price.', 'warning' );
			return (float) $fallback;
		}

		return is_wp_error( $result ) ? $result : new WP_Error( 'invalid_price', __( 'The Kaspa API returned an invalid price.', 'kaspabuy-kas-payments-for-woocommerce' ) );
	}

	/**
	 * Use WordPress HTTP transports for both attempts. Keep the certificate
	 * bundle filter for sites which need a custom trust store on the retry.
	 *
	 * @param string $url API endpoint.
	 * @return array|WP_Error
	 */
	private function api_get_json( $url ) {
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return new WP_Error( 'kaspabuy_https_required', 'The Kaspa API requires HTTPS.' );
		}
		$args = array(
			'timeout'     => 8,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array( 'Accept' => 'application/json' ),
			'user-agent'  => 'WooCommerce-Kaspa-Gateway/' . KASPABUY_GATEWAY_VERSION,
		);

		$initial = $this->request_api_json( $url, $args );
		if ( ! is_wp_error( $initial ) ) {
			return $initial;
		}

		$ca_bundle = apply_filters( 'kaspabuy_gateway_ca_bundle', apply_filters( 'kaspa_gateway_ca_bundle', ABSPATH . WPINC . '/certificates/ca-bundle.crt' ) );
		if ( is_string( $ca_bundle ) && is_readable( $ca_bundle ) ) {
			$args['sslcertificates'] = $ca_bundle;
		}

		$retry = $this->request_api_json( $url, $args );
		if ( ! is_wp_error( $retry ) ) {
			$this->log( 'Kaspa API request succeeded on retry.', 'warning' );
			return $retry;
		}

		return new WP_Error(
			'kaspa_http_request_failed',
			'Kaspa API request failed after retry.'
		);
	}

	/**
	 * Perform one verified HTTP request.
	 *
	 * @param string $url  API endpoint.
	 * @param array  $args WordPress HTTP arguments.
	 * @return array|WP_Error
	 */
	private function request_api_json( $url, $args ) {
		$response = wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return $this->decode_api_json(
			wp_remote_retrieve_body( $response ),
			(int) wp_remote_retrieve_response_code( $response )
		);
	}

	/**
	 * Validate the HTTP status and JSON envelope.
	 *
	 * @param string $body Response body.
	 * @param int    $code HTTP status.
	 * @return array|WP_Error
	 */
	private function decode_api_json( $body, $code ) {
		if ( 200 !== (int) $code ) {
			return new WP_Error( 'kaspa_api_http_error', sprintf( 'Kaspa API HTTP %d', (int) $code ) );
		}

		$data = json_decode( $body, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
			return new WP_Error( 'kaspa_api_json_error', __( 'The Kaspa API returned an invalid response format.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}

		return $data;
	}

	/**
	 * Resolve a store-configured server for both checkout implementations.
	 *
	 * @param array $settings WooCommerce gateway settings.
	 * @return string Empty if the store has no supported server.
	 */
	public static function get_api_base( $settings ) {
		$base = $settings['api_base'] ?? '';
		if ( ! is_string( $base ) ) {
			return '';
		}
		$base = apply_filters( 'kaspabuy_gateway_api_base', apply_filters( 'kaspa_gateway_api_base', $base ) );
		return self::normalize_api_base( $base );
	}

	/**
	 * Require a public HTTPS hostname and a simple optional path prefix.
	 * WordPress validates the destination again when performing the request.
	 *
	 * @param mixed $base Value from settings or a site filter.
	 * @return string
	 */
	private static function normalize_api_base( $base ) {
		if ( ! is_string( $base ) ) {
			return '';
		}
		$base = rtrim( trim( $base ), '/' );
		if ( strlen( $base ) > 512 || ! preg_match( '~^https://([a-z0-9.-]+)(?::443)?((?:/[a-z0-9_-][a-z0-9._-]*)*)$~iD', $base, $parts ) ) {
			return '';
		}
		if ( preg_match( '~/(?:info/price|addresses/[^/]+/(?:utxos|full-transactions-page)|docs|openapi\.json)$~iD', $parts[2] ) ) {
			return '';
		}
		$host = strtolower( $parts[1] );
		if ( ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) || ! preg_match( '/\.[a-z][a-z0-9-]*$/D', $host ) ) {
			return '';
		}
		return 'https://' . $host . $parts[2];
	}

	/**
	 * Represent sompi as a decimal KAS string.
	 *
	 * @param int $sompi Amount in sompi.
	 * @return string
	 */
	private static function format_kas_amount( $sompi ) {
		$sompi    = (int) $sompi;
		$whole    = intdiv( $sompi, self::SOMPI_PER_KAS );
		$fraction = $sompi % self::SOMPI_PER_KAS;
		if ( 0 === $fraction ) {
			return (string) $whole;
		}

		return $whole . '.' . rtrim( str_pad( (string) $fraction, 8, '0', STR_PAD_LEFT ), '0' );
	}

	/**
	 * Log a fixed diagnostic message when enabled.
	 *
	 * @param string $message Diagnostic text.
	 * @param string $level   WooCommerce log level.
	 */
	private function log( $message, $level = 'info' ) {
		if ( 'yes' !== $this->get_option( 'debug', 'no' ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		wc_get_logger()->log( $level, $message, array( 'source' => 'kaspa-gateway' ) );
	}
}
