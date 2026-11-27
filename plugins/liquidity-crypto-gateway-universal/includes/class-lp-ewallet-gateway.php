<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * WooCommerce E-Wallet Payment Gateway
 * Displays Egyptian electronic wallets & bank accounts at checkout.
 */
if ( ! class_exists( 'WC_Gateway_LP_EWallet' ) ) {
    class WC_Gateway_LP_EWallet extends WC_Payment_Gateway {

        public function __construct() {
            $this->id                 = 'lp_ewallet';
            $this->icon               = apply_filters( 'woocommerce_lp_ewallet_icon', '' );
            $this->has_fields         = false;
            $this->method_title       = __( 'E-Wallet & Bank Payment (Local Egypt)', 'lp-crypto' );
            $this->method_description = __( 'Accept payments via Vodafone Cash, Etisalat Cash, Orange Cash, InstaPay, Fawry, Bank Transfer and more. Customers send money and submit their reference or screenshot for manual admin confirmation.', 'lp-crypto' );

            $this->init_form_fields();
            $this->init_settings();

            // Auto-generate SMS sync token if not exists
            if ( empty( $this->settings['sms_sync_token'] ) ) {
                $this->settings['sms_sync_token'] = wp_generate_password( 32, false );
                update_option( 'woocommerce_' . $this->id . '_settings', $this->settings );
            }

            $this->enabled     = $this->get_option( 'enabled' );
            $this->title       = $this->get_option( 'title' );
            $this->description = $this->get_option( 'description' );

            add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
            add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );

            // Show order meta in admin
            add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'display_order_meta' ), 10, 1 );
        }

        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array(
                    'title'   => __( 'Enable/Disable', 'lp-crypto' ),
                    'type'    => 'checkbox',
                    'label'   => __( 'Enable E-Wallet & Bank Payment Gateway', 'lp-crypto' ),
                    'default' => 'yes',
                ),
                'title' => array(
                    'title'       => __( 'Checkout Title', 'lp-crypto' ),
                    'type'        => 'text',
                    'default'     => __( 'E-Wallet / Bank Transfer', 'lp-crypto' ),
                    'desc_tip'    => true,
                    'description' => __( 'Title shown to customer at checkout.', 'lp-crypto' ),
                ),
                'description' => array(
                    'title'       => __( 'Checkout Description', 'lp-crypto' ),
                    'type'        => 'textarea',
                    'default'     => __( 'Pay via Vodafone Cash, InstaPay, Fawry, or Bank Transfer. Your order will be confirmed after manual verification.', 'lp-crypto' ),
                ),
                'tolerance' => array(
                    'title'       => __( 'Underpayment Tolerance (EGP)', 'lp-crypto' ),
                    'type'        => 'number',
                    'description' => __( 'Allow completion if the received amount is slightly less than expected (e.g. 20.00 to account for cash-out/transfer fees).', 'lp-crypto' ),
                    'default'     => '20.00',
                    'custom_attributes' => array(
                        'step' => '0.01',
                        'min'  => '0'
                    )
                ),
                'order_status_success' => array(
                    'title'       => __( 'Success Order Status', 'lp-crypto' ),
                    'type'        => 'select',
                    'description' => __( 'Choose the WooCommerce order status to set after a matching SMS transaction is verified.', 'lp-crypto' ),
                    'default'     => 'processing',
                    'options'     => array(
                        'processing' => __( 'Processing', 'lp-crypto' ),
                        'completed'  => __( 'Completed', 'lp-crypto' ),
                    )
                ),
                'sms_sync_title' => array(
                    'title'       => __( 'SMS Automation (Android App Integration)', 'lp-crypto' ),
                    'type'        => 'title',
                    'description' => __( 'Configure the credentials to connect your Android SMS listener app to automate Vodafone Cash and InstaPay verification.', 'lp-crypto' ),
                ),
                'sms_sync_token' => array(
                    'title'       => __( 'SMS Sync Token', 'lp-crypto' ),
                    'type'        => 'text',
                    'description' => __( 'Secret token to authenticate the Android app webhook. Copy this into the app settings.', 'lp-crypto' ),
                    'default'     => '',
                ),
                'sms_allowed_senders' => array(
                    'title'       => __( 'Allowed SMS Senders', 'lp-crypto' ),
                    'type'        => 'text',
                    'description' => __( 'Comma-separated sender IDs to listen to (e.g., Vodafone,VF-Cash,InstaPay,OrangeCash,Etisalat,Fawry).', 'lp-crypto' ),
                    'default'     => 'Vodafone,VF-Cash,InstaPay,OrangeCash,Etisalat,Fawry',
                ),
                'methods_hint' => array(
                    'title'       => __( 'Payment Methods Configuration', 'lp-crypto' ),
                    'type'        => 'title',
                    'description' => sprintf(
                        __( 'Configure your wallet numbers and bank accounts on the <a href="%s">E-Wallet Methods</a> page.', 'lp-crypto' ),
                        admin_url('admin.php?page=lp-ewallet-settings')
                    ),
                ),
            );
        }

        /**
         * Check if the gateway is available for use.
         */
        public function is_available() {
            if ( 'yes' !== $this->enabled ) {
                return false;
            }

            // Hide if no payment methods are configured & enabled
            if ( class_exists('LP_EWallet_Manager') ) {
                $methods = LP_EWallet_Manager::get_enabled_methods();
                if ( empty( $methods ) ) {
                    return false;
                }
            }

            return parent::is_available();
        }

        public function process_payment( $order_id ) {
            $order = wc_get_order( $order_id );
            $order->update_status( 'pending', __( 'Awaiting E-Wallet / Bank payment confirmation.', 'lp-crypto' ) );
            if ( function_exists('wc_reduce_stock_levels') ) {
                wc_reduce_stock_levels( $order_id );
            }
            WC()->cart->empty_cart();
            return array(
                'result'   => 'success',
                'redirect' => $order->get_checkout_payment_url( true ),
            );
        }

        public function receipt_page( $order_id ) {
            $order = wc_get_order( $order_id );
            ?>
            <div id="lp-ewallet-checkout-root"
                 data-order-id="<?php echo esc_attr($order_id); ?>"
                 data-order-total="<?php echo esc_attr($order->get_total()); ?>"
                 data-order-currency="<?php echo esc_attr($order->get_currency()); ?>">
            </div>
            <?php

            wp_enqueue_style( 'lp-ewallet-checkout-css', LP_CRYPTO_PLUGIN_URL . 'assets/css/ewallet-checkout.css', array(), LP_CRYPTO_VERSION );
            wp_enqueue_script( 'lp-ewallet-checkout-js', LP_CRYPTO_PLUGIN_URL . 'assets/js/ewallet-checkout.js', array('jquery'), LP_CRYPTO_VERSION, true );
            wp_localize_script( 'lp-ewallet-checkout-js', 'LP_EWalletVars', array(
                'api_url'        => esc_url_raw( rest_url( 'lp-crypto/v1/' ) ),
                'order_id'       => $order_id,
                'order_total'    => $order ? number_format_i18n( $order->get_total(), 2 ) : '0',
                'order_currency' => $order ? $order->get_currency() : 'EGP',
                'nonce'          => wp_create_nonce( 'wp_rest' ),
                'strings'        => array(
                    'select_method'     => __( 'Select Payment Method', 'lp-crypto' ),
                    'send_to'           => __( 'Send to', 'lp-crypto' ),
                    'account_name'      => __( 'Account Name', 'lp-crypto' ),
                    'copy'              => __( 'Copy Number', 'lp-crypto' ),
                    'copied'            => __( 'Copied!', 'lp-crypto' ),
                    'ref_label'         => __( 'Transaction Reference / رقم العملية', 'lp-crypto' ),
                    'ref_placeholder'   => __( 'Paste the transaction reference number here...', 'lp-crypto' ),
                    'phone_label'       => __( 'Sender Phone Number / رقم الهاتف المحوّل منه', 'lp-crypto' ),
                    'phone_placeholder' => __( 'e.g. 01012345678', 'lp-crypto' ),
                    'screenshot_label'  => __( 'Payment Screenshot / صورة الإيصال', 'lp-crypto' ),
                    'submit_btn'        => __( 'Confirm Payment', 'lp-crypto' ),
                    'submitting'        => __( 'Submitting...', 'lp-crypto' ),
                    'success_msg'       => __( '✅ Payment submitted! Redirecting...', 'lp-crypto' ),
                    'error_msg'         => __( 'Error occurred. Please try again.', 'lp-crypto' ),
                    'no_methods'        => __( 'No payment methods configured. Please contact support.', 'lp-crypto' ),
                    'complete_transfer' => __( 'Complete Your Transfer', 'lp-crypto' ),
                    'total_label'       => __( 'Amount to Transfer', 'lp-crypto' ),
                    'extra_info_label'  => __( 'Additional Info', 'lp-crypto' ),
                    'step1'             => __( '1. Choose Method', 'lp-crypto' ),
                    'step2'             => __( '2. Transfer Amount', 'lp-crypto' ),
                    'step3'             => __( '3. Confirm Payment', 'lp-crypto' ),
                ),
            ));
        }

        /**
         * Show e-wallet payment info in admin order view.
         */
        public function display_order_meta( $order ) {
            $method_label  = $order->get_meta( '_lp_ewallet_method_label' );
            $ref_number    = $order->get_meta( '_lp_ewallet_ref_number' );
            $sender_phone  = $order->get_meta( '_lp_ewallet_sender_phone' );
            $screenshot    = $order->get_meta( '_lp_ewallet_screenshot_url' );
            $submitted_at  = $order->get_meta( '_lp_ewallet_submitted_at' );

            if ( ! $method_label ) return;
            ?>
            <div class="lp-ewallet-order-meta" style="background:#f0f6fc;border:1px solid #a8cff0;border-radius:6px;padding:15px;margin-top:15px;">
                <h4 style="margin:0 0 10px 0;color:#1a3c6e;">🏦 <?php _e('E-Wallet Payment Submission', 'lp-crypto'); ?></h4>
                <table style="width:100%;border-collapse:collapse;">
                    <tr><td style="padding:4px 0;font-weight:600;width:40%;"><?php _e('Method:', 'lp-crypto'); ?></td><td><?php echo esc_html($method_label); ?></td></tr>
                    <tr><td style="padding:4px 0;font-weight:600;"><?php _e('Reference:', 'lp-crypto'); ?></td><td><?php echo $ref_number ? esc_html($ref_number) : '<em style="color:#999;">Not provided</em>'; ?></td></tr>
                    <tr><td style="padding:4px 0;font-weight:600;"><?php _e('Sender Phone:', 'lp-crypto'); ?></td><td><?php echo $sender_phone ? esc_html($sender_phone) : '<em style="color:#999;">Not provided</em>'; ?></td></tr>
                    <tr><td style="padding:4px 0;font-weight:600;"><?php _e('Submitted:', 'lp-crypto'); ?></td><td><?php echo esc_html($submitted_at); ?></td></tr>
                    <?php if ( $screenshot ) : ?>
                    <tr>
                        <td style="padding:4px 0;font-weight:600;"><?php _e('Screenshot:', 'lp-crypto'); ?></td>
                        <td><a href="<?php echo esc_url($screenshot); ?>" target="_blank">
                            <img src="<?php echo esc_url($screenshot); ?>" style="max-width:200px;max-height:150px;border:1px solid #ddd;border-radius:4px;display:block;margin-top:5px;" />
                        </a></td>
                    </tr>
                    <?php endif; ?>
                </table>
                <div style="margin-top:10px;">
                    <a href="<?php echo $order->get_view_order_url(); ?>" class="button button-small" style="margin-right:5px;"><?php _e('Mark as Processing', 'lp-crypto'); ?></a>
                </div>
            </div>
            <?php
        }
    }
}
