<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LP_Checkout_API {

    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
    }

    public function register_routes() {
        register_rest_route( 'jemy/v1', '/collection-checkout', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_gateways' ),
                'permission_callback' => '__return_true'
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'process_checkout' ),
                'permission_callback' => '__return_true'
            )
        ) );
    }

    public function get_gateways( $request ) {
        $plan_id = sanitize_text_field( $request->get_param( 'plan_id' ) );
        $woo_id  = intval( $request->get_param( 'woo_id' ) );
        
        $product_id = 0;

        if ( $woo_id ) {
            $variation = wc_get_product( $woo_id );
            if ( $variation && $variation->get_parent_id() ) {
                $product_id = $variation->get_parent_id();
            } else {
                $product_id = $woo_id;
            }
        }

        if ( ! $product_id && is_numeric( $plan_id ) ) {
            $post = get_post( $plan_id );
            if ( $post && in_array( $post->post_type, array('ja_course', 'subscription_pack', 'product') ) ) {
                $product_id = $post->ID;
            }
        }
        
        if ( ! $product_id ) {
            $args = array(
                'post_type' => array('ja_course', 'subscription_pack', 'product'),
                'name'      => $plan_id,
                'posts_per_page' => 1
            );
            $posts = get_posts( $args );
            $product_id = ! empty( $posts ) ? $posts[0]->ID : 0;
        }

        $gateways = array();
        $payment_receiver = get_post_meta( $product_id, '_payment_receiver', true );
        if ( empty( $payment_receiver ) ) $payment_receiver = 'instructor'; // Default

        $target_instructor_id = 0;

        if ( $payment_receiver === 'instructor' ) {
            $instructor_id = get_post_meta( $product_id, 'jemy_instructor_id', true );
            if ( ! $instructor_id ) {
                $instructor_id = get_post_meta( $product_id, 'ja_product_instructor_id', true );
            }
            if ( ! $instructor_id ) {
                $wc_product_id = get_post_meta( $product_id, 'pack_wc_product_id', true );
                if ( empty( $wc_product_id ) ) {
                    $wc_product_id = get_post_meta( $product_id, 'jemy_woo_product_id', true );
                }
                
                // If the product_id was a course, try to find the woo product linking to it
                if ( empty( $wc_product_id ) && get_post_type($product_id) === 'ja_course' ) {
                    $linked_products = get_posts(array(
                        'post_type' => 'product',
                        'meta_query' => array(
                            array(
                                'key' => 'jemy_linked_courses',
                                'value' => '"' . $product_id . '"',
                                'compare' => 'LIKE'
                            )
                        ),
                        'posts_per_page' => 1
                    ));
                    if ( ! empty( $linked_products ) ) {
                        $wc_product_id = $linked_products[0]->ID;
                    }
                }

                if ( ! empty( $wc_product_id ) ) {
                    $instructor_id = get_post_meta( $wc_product_id, 'ja_product_instructor_id', true );
                }
            }
            if ( $instructor_id ) {
                $target_instructor_id = (int) $instructor_id;
            }
        } elseif ( $payment_receiver === 'custom_instructor' ) {
            $custom_id = get_post_meta( $product_id, '_payment_receiver_instructor_id', true );
            if ( $custom_id ) {
                $target_instructor_id = (int) $custom_id;
            }
        } // 'platform' will leave $target_instructor_id = 0 (Global)

        // Get local wallets from LP_EWallet_Manager
        $all_local = LP_EWallet_Manager::get_enabled_methods();
        
        $local_wallets = array();
        $crypto_networks = array();
        
        foreach ( $all_local as $m ) {
            $m_inst = isset($m['assigned_instructor']) ? (int) $m['assigned_instructor'] : 0;
            if ( $m_inst === $target_instructor_id || $m_inst === 0 ) {
                $local_wallets[] = array(
                    'method_name' => isset($m['label']) ? $m['label'] : '',
                    'number'      => isset($m['account_number']) ? $m['account_number'] : '',
                    'max_limit'   => isset($m['max_limit']) ? $m['max_limit'] : 0,
                    'usage'       => isset($m['usage']) ? $m['usage'] : 0,
                    'type'        => isset($m['type']) ? $m['type'] : '',
                    'require_ref' => true,
                    'require_screenshot' => true
                );
            }
        }
        
        // Get crypto wallets from lp_crypto_methods (instructor-assigned crypto networks)
        $crypto_methods = get_option( 'lp_crypto_methods', array() );
        if ( ! empty( $crypto_methods ) && is_array( $crypto_methods ) ) {
            foreach ( $crypto_methods as $m ) {
                if ( empty( $m['enabled'] ) ) continue;
                $m_inst = isset($m['assigned_instructor']) ? (int) $m['assigned_instructor'] : 0;
                if ( $m_inst === $target_instructor_id || $m_inst === 0 ) {
                    $crypto_networks[] = array(
                        'network'        => isset($m['network']) ? $m['network'] : '',
                        'wallet_address' => isset($m['address']) ? $m['address'] : '',
                        'gas_fee'        => isset($m['gas_fee']) ? (float) $m['gas_fee'] : 0
                    );
                }
            }
        }

        // Fallback: also check WooCommerce gateway settings
        if ( empty( $crypto_networks ) ) {
            $crypto_gw_settings = get_option( 'woocommerce_liquidity_crypto_settings', array() );
            if ( ! empty( $crypto_gw_settings ) ) {
                $trc20 = isset( $crypto_gw_settings['wallet_trc20'] ) ? trim( $crypto_gw_settings['wallet_trc20'] ) : '';
                $bep20 = isset( $crypto_gw_settings['wallet_bep20'] ) ? trim( $crypto_gw_settings['wallet_bep20'] ) : '';
                $btc   = isset( $crypto_gw_settings['wallet_btc'] )   ? trim( $crypto_gw_settings['wallet_btc'] )   : '';

                if ( ! empty( $trc20 ) ) {
                    $crypto_networks[] = array(
                        'network'        => 'TRC20',
                        'wallet_address' => $trc20,
                        'gas_fee'        => 0
                    );
                }
                if ( ! empty( $bep20 ) ) {
                    $crypto_networks[] = array(
                        'network'        => 'BEP20',
                        'wallet_address' => $bep20,
                        'gas_fee'        => 0
                    );
                }
                if ( ! empty( $btc ) ) {
                    $crypto_networks[] = array(
                        'network'        => 'BTC',
                        'wallet_address' => $btc,
                        'gas_fee'        => 0
                    );
                }
            }
        }

        if ( ! empty( $local_wallets ) ) {
            $gateways[] = array(
                'id' => 'pgcr_local',
                'type' => 'ewallet',
                'title' => 'E-Wallet / Bank Account',
                'title_ar' => 'محفظة إلكترونية / حساب بنكي',
                'account_number' => $local_wallets[0]['number'], 
                'instructions' => 'Please transfer to the number above and provide receipt.',
                'instructions_ar' => 'برجاء التحويل للرقم الموضح ورفع صورة الإيصال.',
                'wallets' => $local_wallets
            );
        }

        if ( ! empty( $crypto_networks ) ) {
            $gateways[] = array(
                'id' => 'pgcr_crypto',
                'type' => 'crypto',
                'title' => 'Pay with Crypto',
                'title_ar' => 'الدفع عن طريق العملات الرقمية',
                'instructions' => 'Select a network below, send the amount + gas fee, then paste your TX Hash.',
                'instructions_ar' => 'اختر الشبكة بالأسفل، قم بتحويل المبلغ + رسوم الشبكة، ثم أدخل رقم العملية (TX Hash).',
                'networks' => $crypto_networks
            );
        }

        // Find the correct base post ID for settings (course or pack)
        $settings_post_id = 0;
        if ( is_numeric( $plan_id ) ) {
            $settings_post_id = intval($plan_id);
        } elseif ( ! empty( $product_id ) ) {
            $settings_post_id = $product_id;
        }

        // Check if PayPal is enabled for this product
        if ( $settings_post_id ) {
            $enable_paypal = get_post_meta( $settings_post_id, '_pgcr_enable_paypal', true );
            $require_receipt = get_post_meta( $settings_post_id, '_pgcr_require_receipt', true );
            if ( $enable_paypal === 'yes' ) {
                $gateways[] = array(
                    'id' => 'paypal',
                    'type' => 'paypal',
                    'title' => 'PayPal',
                    'title_ar' => 'باي بال (PayPal)',
                    'instructions' => 'Pay securely using your PayPal account.',
                    'instructions_ar' => 'ادفع بأمان باستخدام حساب باي بال الخاص بك.',
                );
            }
        } else {
            $require_receipt = 'no';
        }

        return rest_ensure_response( array(
            'success' => true,
            'require_receipt' => ( $require_receipt === 'yes' ),
            'timer_minutes' => 60,
            'gateways' => $gateways
        ) );
    }

    public function process_checkout( $request ) {
        $plan_id  = sanitize_text_field( $request->get_param( 'planId' ) );
        $user_id  = intval( $request->get_param( 'userId' ) );
        $gateway  = sanitize_text_field( $request->get_param( 'gateway' ) );
        $tx_hash  = sanitize_text_field( $request->get_param( 'txHash' ) );
        $network  = sanitize_text_field( $request->get_param( 'network' ) );
        $gas_fee  = (float) $request->get_param( 'gasFee' );
        $woo_id   = intval( $request->get_param( 'wooId' ) );
        
        $post_id = 0;
        if ( is_numeric( $plan_id ) ) {
            $post = get_post( $plan_id );
            if ( $post && in_array( $post->post_type, array('ja_course', 'subscription_pack', 'product') ) ) {
                $post_id = $post->ID;
            }
        }

        if ( ! $post_id ) {
            $args = array(
                'post_type' => array('ja_course', 'subscription_pack', 'product'),
                'name'      => $plan_id,
                'posts_per_page' => 1
            );
            $posts = get_posts( $args );
            if ( empty( $posts ) ) {
                return new WP_Error( 'product_not_found', 'Product not found', array( 'status' => 404 ) );
            }
            $post_id = $posts[0]->ID;
        }
        $product = wc_get_product( $post_id );
        if ( ! $product ) {
            $wc_product_id = get_post_meta( $post_id, 'pack_wc_product_id', true );
            if ( empty( $wc_product_id ) ) {
                $wc_product_id = get_post_meta( $post_id, 'jemy_woo_product_id', true );
            }
            $product = wc_get_product( $wc_product_id );
        }

        if ( ! $product ) {
            return new WP_Error( 'wc_product_not_found', 'WooCommerce Product not linked correctly.', array( 'status' => 404 ) );
        }

        $item_to_add = $product;
        if ( $woo_id ) {
            $variation = wc_get_product( $woo_id );
            if ( $variation ) {
                $item_to_add = $variation;
            }
        }

        $receipt_url = '';
        if ( ! empty( $_FILES['receiptImage'] ) ) {
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
            $uploadedfile = $_FILES['receiptImage'];
            $movefile = wp_handle_upload( $uploadedfile, array( 'test_form' => false ) );
            if ( $movefile && ! isset( $movefile['error'] ) ) {
                $receipt_url = $movefile['url'];
            }
        }

        $order = wc_create_order( array( 'customer_id' => $user_id ) );
        $order->add_product( $item_to_add, 1 );
        
        if ( $gas_fee > 0 ) {
            $fee = new WC_Order_Item_Fee();
            $fee->set_name( 'Network Gas Fee (' . $network . ')' );
            $fee->set_amount( $gas_fee );
            $fee->set_total( $gas_fee );
            $order->add_item( $fee );
        }

        $order->set_payment_method( $gateway );
        $order->calculate_totals();

        $order->update_meta_data( '_tx_hash', $tx_hash );
        if ( $network ) {
            $order->update_meta_data( '_crypto_network', $network );
        }
        if ( $receipt_url ) {
            $order->update_meta_data( '_receipt_image_url', $receipt_url );
        }

        if ( $gateway === 'pgcr_crypto' && class_exists( 'LP_Crypto_API' ) ) {
            $order->update_status( 'on-hold', 'Waiting for blockchain verification.' );
            $order->save(); 
            
            $mock_request = new WP_REST_Request( 'POST', '/lp-crypto/v1/verify' );
            $mock_request->set_param( 'order_id', $order->get_id() );
            $mock_request->set_param( 'tx_hash', $tx_hash );
            $mock_request->set_param( 'network', strtolower($network) ); 
            
            $result = LP_Crypto_API::get_instance()->verify_payment( $mock_request );
        } elseif ( $gateway === 'paypal' ) {
            $order->update_status( 'pending', 'Awaiting PayPal payment.' );
            $order->save();
            return rest_ensure_response( array(
                'success' => true,
                'order_id' => $order->get_id(),
                'payment_url' => $order->get_checkout_payment_url()
            ) );
        } else {
            $order->update_status( 'on-hold', 'Awaiting manual e-wallet receipt review.' );
            $order->save();
        }

        return rest_ensure_response( array(
            'success' => true,
            'order_id' => $order->get_id()
        ) );
    }
}
new LP_Checkout_API();
