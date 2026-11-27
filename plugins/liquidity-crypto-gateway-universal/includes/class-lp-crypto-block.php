<?php
use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Handles the WooCommerce Blocks integration for the checkout page.
 */
if ( ! class_exists( 'LP_Crypto_Block_Gateway' ) ) {
    final class LP_Crypto_Block_Gateway extends AbstractPaymentMethodType {

        protected $name = 'liquidity_crypto'; // Matches Gateway ID

        public function initialize() {
            // Core option name used by WooCommerce
            $this->settings = get_option( 'woocommerce_liquidity_crypto_settings', [] );
        }

        public function is_active() {
            return ! empty( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
        }

        public function get_payment_method_script_handles() {
            wp_register_script(
                'lp-crypto-blocks-integration',
                LP_CRYPTO_PLUGIN_URL . 'assets/js/blocks.js',
                [
                    'wc-blocks-registry',
                    'wc-settings',
                    'wp-element',
                    'wp-html-entities'
                ],
                LP_CRYPTO_VERSION,
                true
            );

            return [ 'lp-crypto-blocks-integration' ];
        }

        public function get_payment_method_data() {
            return [
                'title'       => ! empty( $this->settings['title'] ) ? $this->settings['title'] : 'Liquidity Print Crypto',
                'description' => ! empty( $this->settings['description'] ) ? $this->settings['description'] : 'Pay securely using Crypto.',
                'supports'    => [ 'products', 'subscriptions' ]
            ];
        }
    }
}
