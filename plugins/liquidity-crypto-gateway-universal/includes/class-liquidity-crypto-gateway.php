<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Main WooCommerce Payment Gateway Class
 */
if ( ! class_exists( 'WC_Gateway_Liquidity_Crypto' ) ) {
    class WC_Gateway_Liquidity_Crypto extends WC_Payment_Gateway {

        public function __construct() {
            $this->id                 = 'liquidity_crypto';
            $this->icon               = apply_filters( 'woocommerce_liquidity_crypto_icon', '' ); // Optional icon URL
            $this->has_fields         = false; // We don't take CC fields on checkout page
            $this->method_title       = __( 'Liquidity Print Crypto (USDT/BTC)', 'lp-crypto' );
            $this->method_description = __( 'Allows customers to pay securely with cryptocurrencies by verifying their TX Hash on the blockchain.', 'lp-crypto' );

            // Load settings
            $this->init_form_fields();
            $this->init_settings();

            // Gateway variables
            $this->enabled     = $this->get_option( 'enabled' );
            $this->title       = $this->get_option( 'title' );
            $this->description = $this->get_option( 'description' );
            
            // Wallets
            $this->wallet_trc20 = $this->get_option( 'wallet_trc20' );
            $this->wallet_bep20 = $this->get_option( 'wallet_bep20' );
            $this->wallet_btc   = $this->get_option( 'wallet_btc' );

            // APIs
            $this->api_trongrid = $this->get_option( 'api_trongrid' );
            $this->api_bscscan  = $this->get_option( 'api_bscscan' );

            // Limits & Rules
            $this->tolerance = $this->get_option( 'tolerance' );
            
            // Colors
            $this->color_primary   = $this->get_option( 'color_primary', '#000000' );
            $this->color_secondary = $this->get_option( 'color_secondary', '#333333' );
            $this->color_bg        = $this->get_option( 'color_bg', '#ffffff' );

            // Advanced
            $this->auto_complete_time = $this->get_option( 'auto_complete_time', '0' );

            // Actions
            add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
            add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) ); // For the custom redirect page
        }

        /**
         * Define the Settings layout for WooCommerce Admin.
         */
        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array(
                    'title'   => __( 'Enable/Disable', 'lp-crypto' ),
                    'type'    => 'checkbox',
                    'label'   => __( 'Enable Crypto Payment Gateway', 'lp-crypto' ),
                    'default' => 'yes'
                ),
                'title' => array(
                    'title'       => __( 'Checkout Title', 'lp-crypto' ),
                    'type'        => 'text',
                    'description' => __( 'This controls the title which the user sees during checkout.', 'lp-crypto' ),
                    'default'     => __( 'Pay with Crypto (USDT / BTC)', 'lp-crypto' ),
                    'desc_tip'    => true,
                ),
                'description' => array(
                    'title'       => __( 'Checkout Description', 'lp-crypto' ),
                    'type'        => 'textarea',
                    'description' => __( 'Payment method description that the customer will see on your checkout.', 'lp-crypto' ),
                    'default'     => __( 'Pay securely using USDT (TRC20 / BEP20) or Bitcoin.', 'lp-crypto' ),
                ),
                'wallet_title' => array(
                    'title'       => __( 'Wallet Addresses', 'lp-crypto' ),
                    'type'        => 'title',
                    'description' => __( 'Enter the specific wallet addresses to receive payments.', 'lp-crypto' ),
                ),
                'wallet_trc20' => array(
                    'title'       => __( 'USDT TRC20 Wallet', 'lp-crypto' ),
                    'type'        => 'text',
                    'default'     => '',
                ),
                'wallet_bep20' => array(
                    'title'       => __( 'USDT BEP20 Wallet', 'lp-crypto' ),
                    'type'        => 'text',
                    'default'     => '',
                ),
                'wallet_btc' => array(
                    'title'       => __( 'Bitcoin Wallet', 'lp-crypto' ),
                    'type'        => 'text',
                    'default'     => '',
                ),
                'api_title' => array(
                    'title'       => __( 'API Keys (For Verification)', 'lp-crypto' ),
                    'type'        => 'title',
                    'description' => __( 'Required API keys to query the blockchain.', 'lp-crypto' ),
                ),
                'api_trongrid' => array(
                    'title'       => __( 'TronGrid API Key', 'lp-crypto' ),
                    'type'        => 'text',
                    'description' => __( 'Get a free key from strongly recommended at trongrid.io.', 'lp-crypto' ),
                    'desc_tip'    => true,
                ),
                'api_bscscan' => array(
                    'title'       => __( 'BscScan API Key', 'lp-crypto' ),
                    'type'        => 'text',
                    'description' => __( 'Get a free key from bscscan.com/apis.', 'lp-crypto' ),
                    'desc_tip'    => true,
                ),
                'rule_title' => array(
                    'title'       => __( 'Validation Rules', 'lp-crypto' ),
                    'type'        => 'title'
                ),
                'tolerance' => array(
                    'title'       => __( 'Underpayment Tolerance', 'lp-crypto' ),
                    'type'        => 'number',
                    'description' => __( 'Allow completion if the received amount is slightly less than expected (e.g. 1.00 for withdrawal fees).', 'lp-crypto' ),
                    'default'     => '1.00',
                    'custom_attributes' => array(
                        'step' => '0.01',
                        'min'  => '0'
                    )
                ),
                'usd_exchange_rate' => array(
                    'title'       => __( 'USD Exchange Rate', 'lp-crypto' ),
                    'type'        => 'number',
                    'description' => __( 'If your store currency is NOT USD (e.g. EGP), enter the exchange rate (e.g. 50) to calculate the correct USDT/USD amount. Leave as 1 if your store is in USD.', 'lp-crypto' ),
                    'default'     => '1',
                    'custom_attributes' => array(
                        'step' => 'any',
                        'min'  => '0.0001'
                    )
                ),
                'design_title' => array(
                    'title'       => __( 'Checkout UX Design', 'lp-crypto' ),
                    'type'        => 'title',
                    'description' => __( 'Customize the colors of the custom payment screen.', 'lp-crypto' ),
                ),
                'color_bg' => array(
                    'title'       => __( 'Background Color', 'lp-crypto' ),
                    'type'        => 'color',
                    'default'     => '#ffffff',
                ),
                'color_primary' => array(
                    'title'       => __( 'Primary Element Color', 'lp-crypto' ),
                    'type'        => 'color',
                    'description' => __( 'Used for Buttons and strong borders.', 'lp-crypto' ),
                    'default'     => '#000000',
                ),
                'color_secondary' => array(
                    'title'       => __( 'Secondary/Text Color', 'lp-crypto' ),
                    'type'        => 'color',
                    'default'     => '#333333',
                ),
                'expiration_title' => array(
                    'title'       => __( 'TX Expiration Rules', 'lp-crypto' ),
                    'type'        => 'title',
                    'description' => __( 'Protect against Replay Attacks by enforcing a maximum age limit for accepted cryptocurrency transactions.', 'lp-crypto' ),
                ),
                'expiration_mode' => array(
                    'title'       => __( 'Validation Mode', 'lp-crypto' ),
                    'type'        => 'select',
                    'description' => __( 'Choose how to validate the transaction date.', 'lp-crypto' ),
                    'default'     => 'rolling_window',
                    'desc_tip'    => true,
                    'options'     => array(
                        'rolling_window' => __( 'Time Limit (e.g. Max 3 Days old)', 'lp-crypto' ),
                        'absolute_date'  => __( 'Specific Start Date', 'lp-crypto' ),
                        'disabled'       => __( 'Disabled (Accept everything)', 'lp-crypto' ),
                    )
                ),
                'max_tx_age_limit' => array(
                    'title'       => __( 'Time Limit Value', 'lp-crypto' ),
                    'type'        => 'number',
                    'description' => __( 'Enter the number associated with the rule (e.g., "5"). Applies to Time Limit mode.', 'lp-crypto' ),
                    'default'     => '24',
                    'custom_attributes' => array(
                        'step' => '1',
                        'min'  => '1'
                    )
                ),
                'max_tx_age_unit' => array(
                    'title'       => __( 'Time Limit Unit', 'lp-crypto' ),
                    'type'        => 'select',
                    'default'     => 'hours',
                    'options'     => array(
                        'minutes' => __( 'Minutes', 'lp-crypto' ),
                        'hours'   => __( 'Hours', 'lp-crypto' ),
                        'days'    => __( 'Days', 'lp-crypto' ),
                        'months'  => __( 'Months', 'lp-crypto' ),
                        'years'   => __( 'Years', 'lp-crypto' ),
                    )
                ),
                'expiration_start_date' => array(
                    'title'       => __( 'Absolute Start Date', 'lp-crypto' ),
                    'type'        => 'text',
                    'description' => __( 'Enter the strict calendar cutoff date (YYYY-MM-DD). TXs before this date will be rejected.', 'lp-crypto' ),
                    'default'     => date('Y-m-d'),
                    'desc_tip'    => true,
                    'placeholder' => '2026-02-25'
                ),
                'sandbox_title' => array(
                    'title'       => __( 'Sandbox / Testing', 'lp-crypto' ),
                    'type'        => 'title',
                    'description' => __( 'Use these settings to test the checkout flow without real cryptocurrency.', 'lp-crypto' ),
                ),
                'sandbox_enabled' => array(
                    'title'       => __( 'Enable Sandbox Mode', 'lp-crypto' ),
                    'type'        => 'checkbox',
                    'label'       => __( 'Enable Sandbox', 'lp-crypto' ),
                    'default'     => 'no',
                    'description' => __( 'If enabled, any TX Hash matching the "Test TX Hash" below will be considered successful automatically.', 'lp-crypto' ),
                ),
                'sandbox_tx_hash' => array(
                    'title'       => __( 'Test TX Hash', 'lp-crypto' ),
                    'type'        => 'text',
                    'default'     => 'TEST-HASH-12345',
                    'description' => __( 'Enter the fake TX Hash that customers must enter to trigger a successful payment in Sandbox Mode.', 'lp-crypto' ),
                    'desc_tip'    => true,
                ),
                'advanced_title' => array(
                    'title'       => __( 'Advanced Operations', 'lp-crypto' ),
                    'type'        => 'title',
                    'description' => __( 'Advanced automation settings.', 'lp-crypto' ),
                ),
                'auto_complete_time' => array(
                    'title'       => __( 'Auto-Complete Timer (Minutes)', 'lp-crypto' ),
                    'type'        => 'number',
                    'default'     => '0',
                    'description' => __( 'Time in minutes after a successful crypto payment to automatically change the order status to "Completed". Leave 0 to disable automated completion.', 'lp-crypto' ),
                    'desc_tip'    => true,
                    'custom_attributes' => array(
                        'step' => '1',
                        'min'  => '0'
                    )
                ),
            );
        }

        /**
         * Process the payment and redirect to the receipt/verify page
         */
        public function process_payment( $order_id ) {
            $order = wc_get_order( $order_id );

            // Keep as 'Pending Payment' while waiting for crypto payment
            $order->update_status( 'pending', __( 'Awaiting Crypto Payment Validation via TX Hash.', 'lp-crypto' ) );

            // Reduce stock levels
            if ( function_exists('wc_reduce_stock_levels') ) {
                wc_reduce_stock_levels( $order_id );
            }

            // Remove cart
            WC()->cart->empty_cart();

            // Redirect to the custom receipt page (this plugin's checkout phase 2)
            return array(
                'result'   => 'success',
                'redirect' => $order->get_checkout_payment_url( true ),
            );
        }

        /**
         * Output the Custom Crypto Checkout Page
         */
        public function receipt_page( $order_id ) {
            // We will include the React/HTML UI for the checkout here.
            // It fetches data via REST API and validates TX Hash.
            echo '<div id="lp-crypto-checkout-root" data-order-id="' . esc_attr($order_id) . '"></div>';
            
            // Enqueue JS / CSS representing the frontend UI
            wp_enqueue_style( 'lp-crypto-ui', LP_CRYPTO_PLUGIN_URL . 'assets/css/checkout.css', array(), LP_CRYPTO_VERSION );
            wp_enqueue_script( 'lp-crypto-app', LP_CRYPTO_PLUGIN_URL . 'assets/js/app.js', array('jquery'), LP_CRYPTO_VERSION, true );
            
            $order = wc_get_order( $order_id );
            
            // Pass variables to JS
            wp_localize_script( 'lp-crypto-app', 'LPCryptoVars', array(
                'api_url'        => esc_url_raw( rest_url( 'lp-crypto/v1/' ) ),
                'order_id'       => $order_id,
                'order_total'    => $order ? $order->get_total() : 0,
                'order_currency' => $order ? $order->get_currency() : 'USD',
                'exchange_rate'  => $this->get_option('usd_exchange_rate', 1),
                'nonce'          => wp_create_nonce( 'wp_rest' ),
                
                // Design Variables mapped to CSS root
                'color_bg'       => $this->color_bg,
                'color_primary'  => $this->color_primary,
                'color_secondary'=> $this->color_secondary,
                
                // Wallet References (just to show initially)
                'wallet_trc20' => $this->wallet_trc20,
                'wallet_bep20' => $this->wallet_bep20,
                'wallet_btc'   => $this->wallet_btc,
            ));
        }
    }
}
