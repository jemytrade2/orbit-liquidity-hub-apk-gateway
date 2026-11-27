<?php
use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Handles the WooCommerce Blocks integration for the checkout page (E-Wallet).
 */
if ( ! class_exists( 'LP_EWallet_Block_Gateway' ) ) {
    final class LP_EWallet_Block_Gateway extends AbstractPaymentMethodType {

        protected $name = 'lp_ewallet'; // Matches Gateway ID

        public function initialize() {
            // Core option name used by WooCommerce
            $this->settings = get_option( 'woocommerce_lp_ewallet_settings', [] );
        }

        public function is_active() {
            return ! empty( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
        }

        public function get_payment_method_script_handles() {
            wp_register_script(
                'lp-ewallet-blocks-integration',
                LP_CRYPTO_PLUGIN_URL . 'assets/js/ewallet-blocks.js',
                [
                    'wc-blocks-registry',
                    'wc-settings',
                    'wp-element',
                    'wp-html-entities'
                ],
                LP_CRYPTO_VERSION,
                true
            );

            return [ 'lp-ewallet-blocks-integration' ];
        }

        public function get_payment_method_data() {
            return [
                'title'       => ! empty( $this->settings['title'] ) ? $this->settings['title'] : 'E-Wallet / Bank Transfer',
                'description' => ! empty( $this->settings['description'] ) ? $this->settings['description'] : 'Pay via Vodafone Cash, InstaPay, Fawry, or Bank Transfer. Your order will be confirmed after manual verification.',
                'supports'    => [ 'products' ]
            ];
        }
    }
}
