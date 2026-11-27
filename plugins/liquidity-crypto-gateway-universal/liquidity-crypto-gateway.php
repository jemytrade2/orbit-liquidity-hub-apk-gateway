<?php
/**
 * Plugin Name: Liquidity Crypto & E-Wallet Universal Gateway (Orbit Liquidity Hub)
 * Plugin URI:  https://orbitsoftware.xyz
 * Description: Universal payment gateway for WooCommerce & standalone WordPress: Crypto (USDT TRC20/BEP20) + Egyptian E-Wallets (Vodafone Cash, Etisalat, Orange, InstaPay, Fawry) with Multi-Site Android APK v2.0 Pairing QR, Claim Lock, and Heartbeat.
 * Version:     6.5.0
 * Author:      Orbit Software
 * Author URI:  https://orbitsoftware.xyz
 * Text Domain: lp-crypto
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

// Custom Debug Logger to catch Fatal Errors on Activation
register_shutdown_function(function() {
    $error = error_get_last();
    if ( $error !== null && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ) ) ) {
        $log_file = dirname(__FILE__) . '/activation_error.log';
        $message = "[" . date('Y-m-d H:i:s') . "] FATAL ERROR CAUGHT: " . $error['message'] . " in " . $error['file'] . " on line " . $error['line'] . "\r\n";
        // Also log the stack trace if available? Not easily possible with error_get_last, but this is enough.
        @file_put_contents($log_file, $message, FILE_APPEND);
    }
});

// Define Plugin Constants
if ( ! defined( 'LP_CRYPTO_VERSION' ) ) {
    define( 'LP_CRYPTO_VERSION', '6.5.0' );
}
if ( ! defined( 'LP_CRYPTO_PLUGIN_DIR' ) ) {
    define( 'LP_CRYPTO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'LP_CRYPTO_PLUGIN_URL' ) ) {
    define( 'LP_CRYPTO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}

/**
 * Initialize the gateway once WooCommerce is loaded.
 */
add_action( 'plugins_loaded', 'lp_crypto_gateway_init', 11 );
if ( ! function_exists( 'lp_crypto_gateway_init' ) ) {
    function lp_crypto_gateway_init() {
        
        // Always initialize universal DB, SMS/Notification Webhook, Claim Lock, Heartbeat, and QR Pairing UI
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-crypto-db.php';
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-ewallet-sms-handler.php';
        if ( class_exists( 'LP_EWallet_SMS_Handler' ) ) {
            LP_EWallet_SMS_Handler::get_instance();
        }
        if ( is_admin() ) {
            require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-universal-pairing-admin.php';
            if ( class_exists( 'LP_Universal_Pairing_Admin' ) ) {
                new LP_Universal_Pairing_Admin();
            }
        }

        // Load WooCommerce gateways when WooCommerce is active
        if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
            return;
        }
        // Include the main crypto gateway class
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-liquidity-crypto-gateway.php';
        
        // Include DB setup and logger
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-crypto-db.php';
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-ewallet-manager.php';
        
        // The REST API routes are registered via the class constructor which hooks into rest_api_init
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-crypto-api.php';
        if ( class_exists( 'LP_Crypto_API' ) ) {
            LP_Crypto_API::get_instance();
        }

        // ─── E-Wallet & Bank Gateway ──────────────────────────────────────
        // Core manager (data layer)
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-ewallet-manager.php';

        // E-Wallet WooCommerce Payment Gateway
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-ewallet-gateway.php';

        // E-Wallet REST API endpoints
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-ewallet-api.php';
        if ( class_exists( 'LP_EWallet_API' ) ) {
            LP_EWallet_API::get_instance();
        }

        // E-Wallet SMS Webhook Handler
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-ewallet-sms-handler.php';
        if ( class_exists( 'LP_EWallet_SMS_Handler' ) ) {
            LP_EWallet_SMS_Handler::get_instance();
        }

        // 6. Instructor App API & Webhooks
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-instructor-app-api.php';

        // 7. Next.js Checkout API
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-checkout-api.php';
        
        if ( class_exists( 'LP_Instructor_App_API' ) ) {
            LP_Instructor_App_API::get_instance();
        }

        // Auto-enable E-Wallet gateway on first install
        lp_ewallet_auto_enable();
        
        // Register the Admin UI (Crypto Logs + E-Wallet Settings Menu)
        if ( is_admin() ) {
            require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-crypto-admin.php';
            if ( class_exists( 'LP_Crypto_Admin' ) ) {
                new LP_Crypto_Admin();
            }
            require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-ewallet-admin.php';
            if ( class_exists( 'LP_EWallet_Admin' ) ) {
                new LP_EWallet_Admin();
            }
        }

        // ─── Register both gateways INSIDE plugins_loaded so classes are loaded first ───
        add_filter( 'woocommerce_payment_gateways', 'lp_crypto_add_gateway_class' );
    }
}

/**
 * Auto-enable the E-Wallet gateway on first activation (one-time only).
 * WooCommerce won't show any gateway unless 'enabled' = 'yes' is saved in its option.
 */
if ( ! function_exists( 'lp_ewallet_auto_enable' ) ) {
    function lp_ewallet_auto_enable() {
        // Seed default methods if empty
        $methods = get_option( 'lp_ewallet_methods', array() );
        if ( empty( $methods ) ) {
            $default_methods = array(
                array(
                    'enabled'           => 1,
                    'type'              => 'vodafone_cash',
                    'label'             => 'Vodafone Cash',
                    'label_ar'          => 'فودافون كاش',
                    'account_number'    => '01000000000',
                    'account_name'      => 'Jemypedia Store',
                    'extra_info'        => 'Please transfer the exact amount and submit the screenshot/reference.',
                    'image_id'          => 0,
                    'color'             => '#e2001a',
                    'require_screenshot'=> 1,
                    'require_ref'       => 1,
                ),
                array(
                    'enabled'           => 1,
                    'type'              => 'instapay',
                    'label'             => 'InstaPay',
                    'label_ar'          => 'انستابلي',
                    'account_number'    => 'jemypedia@instapay',
                    'account_name'      => 'Jemypedia Store',
                    'extra_info'        => 'Transfer instantly using our InstaPay Address.',
                    'image_id'          => 0,
                    'color'             => '#1a1f71',
                    'require_screenshot'=> 1,
                    'require_ref'       => 1,
                )
            );
            update_option( 'lp_ewallet_methods', $default_methods );
        }

        $flag = get_option( 'lp_ewallet_auto_enabled', 'no' );
        if ( $flag === 'yes' ) return;

        // Force-enable the E-Wallet gateway in WooCommerce settings
        $option_key = 'woocommerce_lp_ewallet_settings';
        $settings   = get_option( $option_key, array() );
        if ( empty( $settings['enabled'] ) || $settings['enabled'] !== 'yes' ) {
            $settings['enabled']     = 'yes';
            $settings['title']       = 'E-Wallet & Bank Transfer / محفظة إلكترونية أو تحويل بنكي';
            $settings['description'] = 'Pay via Vodafone Cash, InstaPay, Fawry, Orange Cash, or Bank Transfer. Confirm after sending.';
            update_option( $option_key, $settings );
        }

        update_option( 'lp_ewallet_auto_enabled', 'yes' );
    }
}

/**
 * Add both Gateways to WooCommerce.
 * Called from inside plugins_loaded (priority 11) to guarantee classes are loaded.
 */
if ( ! function_exists( 'lp_crypto_add_gateway_class' ) ) {
    function lp_crypto_add_gateway_class( $gateways ) {
        $gateways[] = 'WC_Gateway_Liquidity_Crypto'; // Crypto Gateway (TRC20/BEP20/BTC)
        $gateways[] = 'WC_Gateway_LP_EWallet';       // E-Wallet & Bank Gateway (Egypt)
        return $gateways;
    }
}

/**
 * Activation Hook: Create custom database table for logging TX Hashes.
 */
register_activation_hook( __FILE__, 'lp_crypto_plugin_activation' );
if ( ! function_exists( 'lp_crypto_plugin_activation' ) ) {
    function lp_crypto_plugin_activation() {
        require_once LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-crypto-db.php';
        if ( class_exists( 'LP_Crypto_DB' ) ) {
            LP_Crypto_DB::create_tables();
        }
    }
}

/**
 * WooCommerce Blocks Support
 */
add_action( 'woocommerce_blocks_payment_method_type_registration', 'lp_crypto_register_block_gateway' );
if ( ! function_exists( 'lp_crypto_register_block_gateway' ) ) {
    function lp_crypto_register_block_gateway( $payment_method_registry ) {
        if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
            return;
        }

        try {
            // Register Crypto Blocks integration
            $crypto_block_file = LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-crypto-block.php';
            if ( file_exists( $crypto_block_file ) ) {
                require_once $crypto_block_file;
                if ( class_exists( 'LP_Crypto_Block_Gateway' ) ) {
                    $payment_method_registry->register( new LP_Crypto_Block_Gateway() );
                }
            }

            // Register E-Wallet Blocks integration
            $ewallet_block_file = LP_CRYPTO_PLUGIN_DIR . 'includes/class-lp-ewallet-block.php';
            if ( file_exists( $ewallet_block_file ) ) {
                require_once $ewallet_block_file;
                if ( class_exists( 'LP_EWallet_Block_Gateway' ) ) {
                    $payment_method_registry->register( new LP_EWallet_Block_Gateway() );
                }
            }
        } catch ( Exception $e ) {
            error_log( 'Liquidity Crypto Block Registration Error: ' . $e->getMessage() );
        }
    }
}

/**
 * Handle Auto-Complete Order Cron Job
 */
add_action( 'lp_crypto_auto_complete_order', 'lp_crypto_handle_auto_complete_order' );
if ( ! function_exists( 'lp_crypto_handle_auto_complete_order' ) ) {
    function lp_crypto_handle_auto_complete_order( $order_id ) {
        if ( ! $order_id ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order || $order->get_status() === 'completed' ) {
            return;
        }

        // Sometimes in cron, WooCommerce needs this explicit call to save status bypassing some checks
        $order->set_status( 'completed', __( 'Order automatically marked as Completed after successful crypto payment timer.', 'lp-crypto' ) );
        $order->save();
    }
}
