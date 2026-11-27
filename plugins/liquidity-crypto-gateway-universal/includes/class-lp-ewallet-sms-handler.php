<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * LP Universal E-Wallet SMS & Multi-Site APK Webhook Handler v6.5.0
 * Supports WooCommerce orders, Smart Payment Codes, Cross-Site Claim Locks, and Heartbeats.
 */
if ( ! class_exists( 'LP_EWallet_SMS_Handler' ) ) {
    class LP_EWallet_SMS_Handler {

        private static $instance = null;

        public static function get_instance() {
            if ( self::$instance === null ) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        private function __construct() {
            add_action( 'rest_api_init', array( $this, 'register_routes' ) );
        }

        public static function get_universal_secret() {
            $gateway_settings = get_option( 'woocommerce_lp_ewallet_settings', array() );
            $admin_token = isset( $gateway_settings['sms_sync_token'] ) ? trim( (string) $gateway_settings['sms_sync_token'] ) : '';
            if ( ! empty( $admin_token ) ) {
                return $admin_token;
            }
            $u = trim( (string) get_option( 'lp_universal_sms_secret', '' ) );
            if ( empty( $u ) ) {
                $u = 'lp_uni_' . wp_generate_password( 28, false, false );
                update_option( 'lp_universal_sms_secret', $u );
            }
            return $u;
        }

        public function register_routes() {
            register_rest_route( 'lp-crypto/v1', '/ewallet/sms-webhook', array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'handle_sms_webhook' ),
                'permission_callback' => array( $this, 'check_permissions' ),
            ));
            register_rest_route( 'lp-crypto/v1', '/ewallet/claim-lock', array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'handle_claim_lock' ),
                'permission_callback' => array( $this, 'check_permissions' ),
            ));
            register_rest_route( 'lp-crypto/v1', '/ewallet/heartbeat', array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'handle_heartbeat' ),
                'permission_callback' => array( $this, 'check_permissions' ),
            ));
        }

        public function check_permissions( $request ) {
            $header_key = $request->get_header( 'X-LP-SMS-Key' );
            $query_key  = $request->get_param( 'token' );
            $key = trim( (string) ( $header_key ? $header_key : $query_key ) );
            if ( empty( $key ) ) {
                return false;
            }

            $expected = self::get_universal_secret();
            if ( ! empty( $expected ) && hash_equals( $expected, $key ) ) {
                return true;
            }

            $users = get_users( array(
                'meta_key'   => 'lp_crypto_app_token',
                'meta_value' => $key,
                'number'     => 1,
            ) );
            if ( ! empty( $users ) ) {
                wp_set_current_user( $users[0]->ID );
                return true;
            }

            return false;
        }

        public function handle_heartbeat( $request ) {
            $params = $request->get_json_params() ?: $request->get_params();
            LP_Crypto_DB::upsert_apk_device( is_array( $params ) ? $params : array() );
            return rest_ensure_response( array(
                'success' => true,
                'status'  => 'ONLINE',
                'engine'  => class_exists( 'WooCommerce' ) ? 'woocommerce' : 'wordpress',
                'site'    => get_bloginfo( 'name' ),
            ) );
        }

        public function handle_claim_lock( $request ) {
            $ref_number   = strtoupper( preg_replace( '/[^a-zA-Z0-9]/', '', sanitize_text_field( (string) $request->get_param( 'ref_number' ) ) ) );
            $message_hash = sanitize_text_field( (string) $request->get_param( 'message_hash' ) );
            $claimed_site = sanitize_text_field( (string) $request->get_param( 'claimed_by_site' ) );
            LP_Crypto_DB::mark_claimed_elsewhere( $ref_number, $message_hash, $claimed_site );
            return rest_ensure_response( array(
                'success'      => true,
                'status'       => 'claimed_elsewhere',
                'claimed_site' => $claimed_site,
            ) );
        }

        public function handle_sms_webhook( $request ) {
            $sender  = sanitize_text_field( (string) $request->get_param( 'sender' ) );
            $message = sanitize_textarea_field( (string) $request->get_param( 'message' ) );

            if ( empty( $sender ) || empty( $message ) ) {
                return new WP_Error( 'missing_params', 'Sender and message are required.', array( 'status' => 400 ) );
            }

            $normalized_message = $this->normalize_arabic_numbers( $message );
            $message_hash = hash( 'sha256', preg_replace( '/\s+/', ' ', strtolower( trim( $normalized_message ) ) ) );

            $amount        = 0.0;
            $ref_number    = '';
            $sender_number = '';
            $smart_code    = '';

            if ( preg_match( '/(?:مبلغ|بقيمة|قيمة|received|credited|amount|egp|le|جم|جنيه|ج\.م)\s*(?:of|with|EGP|LE|جنيه|جم)?\s*([\d\.,]+)/iu', $normalized_message, $matches ) ) {
                $amount = floatval( str_replace( ',', '', $matches[1] ) );
            } elseif ( preg_match( '/([\d\.,]+)\s*(?:EGP|LE|جم|جنيه|ج\.م)/iu', $normalized_message, $matches ) ) {
                $amount = floatval( str_replace( ',', '', $matches[1] ) );
            } elseif ( preg_match( '/(?:received|credited|استلام|استقبال|تحويل)\s+([\d\.,]+)/iu', $normalized_message, $matches ) ) {
                $amount = floatval( str_replace( ',', '', $matches[1] ) );
            }

            if ( preg_match( '/\b((?:LP|MC)-\d{4,6})\b/i', $normalized_message, $sm ) ) {
                $smart_code = strtoupper( $sm[1] );
            }

            $ref_patterns = array(
                '/(?:العملية|المرجع|Reference|ID|Ref|كود|التحويل|code|Txn)\s*(?:ID|number|رقم)?\s*[\.:\-#]?\s*([a-zA-Z0-9\-]{4,})/iu',
                '/(?:العملية|المرجع|Reference|ID|Ref|كود|التحويل|code|Txn)\s+([a-zA-Z0-9\-]{4,})/iu'
            );
            foreach ( $ref_patterns as $pattern ) {
                if ( preg_match( $pattern, $normalized_message, $matches ) ) {
                    $ref_number = sanitize_text_field( trim( $matches[1] ) );
                    break;
                }
            }

            if ( preg_match( '/(?:\+?20|0)?(1\d{9})/', $normalized_message, $matches ) ) {
                $sender_number = '0' . $matches[1];
            }

            if ( ! empty( $ref_number ) ) {
                $ref_number = strtoupper( preg_replace( '/[^a-zA-Z0-9]/', '', $ref_number ) );
            }

            $is_duplicate = false;
            if ( ! empty( $ref_number ) && LP_Crypto_DB::ref_number_exists( $ref_number ) ) {
                $is_duplicate = true;
            } elseif ( LP_Crypto_DB::identical_sms_exists( $message, $message_hash ) ) {
                $is_duplicate = true;
            }

            if ( $is_duplicate ) {
                return rest_ensure_response( array(
                    'success'      => false,
                    'status'       => 'ignored',
                    'duplicate'    => true,
                    'message'      => 'Duplicate or already-claimed transaction.',
                    'message_hash' => $message_hash,
                    'ref_number'   => $ref_number,
                    'smart_code'   => $smart_code,
                    'parsed'       => array(
                        'amount'        => $amount,
                        'ref_number'    => $ref_number,
                        'sender_number' => $sender_number,
                    )
                ) );
            }

            $instructor_id = get_current_user_id();
            $log_id = LP_Crypto_DB::log_ewallet_sms( $sender, $message, $amount, $ref_number, $sender_number, 'pending', 0, $instructor_id, $smart_code, $message_hash );

            if ( ! function_exists( 'wc_get_orders' ) ) {
                // Custom headless WP site (non-WooCommerce hook extensibility)
                $custom_match = apply_filters( 'lp_universal_match_payment', false, array(
                    'sender'        => $sender,
                    'message'       => $message,
                    'amount'        => $amount,
                    'ref_number'    => $ref_number,
                    'sender_number' => $sender_number,
                    'smart_code'    => $smart_code,
                    'message_hash'  => $message_hash,
                ) );
                if ( $custom_match ) {
                    global $wpdb;
                    $wpdb->update( LP_Crypto_DB::get_ewallet_table_name(), array( 'status' => 'matched' ), array( 'id' => $log_id ) );
                    return rest_ensure_response( array(
                        'success'      => true,
                        'status'       => 'matched',
                        'message_hash' => $message_hash,
                        'ref_number'   => $ref_number,
                        'smart_code'   => $smart_code,
                        'message'      => 'Matched via universal custom hook.',
                    ) );
                }
                global $wpdb;
                $wpdb->update( LP_Crypto_DB::get_ewallet_table_name(), array( 'status' => 'unmatched' ), array( 'id' => $log_id ) );
                return rest_ensure_response( array(
                    'success'      => false,
                    'status'       => 'unmatched',
                    'message_hash' => $message_hash,
                    'ref_number'   => $ref_number,
                    'smart_code'   => $smart_code,
                    'message'      => 'Queued in custom WP mode (no WooCommerce active).',
                ) );
            }

            $order = null;
            $gateway_settings = get_option( 'woocommerce_lp_ewallet_settings', array() );
            $tolerance        = isset( $gateway_settings['tolerance'] ) ? floatval( $gateway_settings['tolerance'] ) : 20.00;

            $active_orders = wc_get_orders( array(
                'status'         => array( 'wc-pending', 'wc-on-hold' ),
                'payment_method' => 'lp_ewallet',
                'limit'          => 100
            ) );

            if ( ! empty( $ref_number ) ) {
                foreach ( $active_orders as $o ) {
                    $order_ref = $o->get_meta( '_lp_ewallet_ref_number' );
                    if ( ! empty( $order_ref ) ) {
                        $clean_order_ref = strtoupper( preg_replace( '/[^a-zA-Z0-9]/', '', $order_ref ) );
                        if ( $clean_order_ref === $ref_number ) {
                            $diff = floatval( $o->get_total() ) - $amount;
                            if ( $diff <= $tolerance ) {
                                $order = $o;
                                break;
                            }
                        }
                    }
                }
            }

            if ( ! $order && ! empty( $smart_code ) ) {
                foreach ( $active_orders as $o ) {
                    $code = strtoupper( (string) $o->get_meta( '_lp_ewallet_smart_code' ) );
                    if ( $code !== '' && $code === $smart_code && ( floatval( $o->get_total() ) - $amount ) <= $tolerance ) {
                        $order = $o;
                        break;
                    }
                }
            }

            if ( ! $order && ! empty( $sender_number ) && $amount > 0 ) {
                foreach ( $active_orders as $o ) {
                    $diff = floatval( $o->get_total() ) - $amount;
                    if ( $diff <= $tolerance ) {
                        $order_phone  = preg_replace( '/\D/', '', $o->get_billing_phone() );
                        $sender_phone = preg_replace( '/\D/', '', $o->get_meta( '_lp_ewallet_sender_phone' ) );
                        $sms_phone    = preg_replace( '/\D/', '', $sender_number );

                        $match_billing = ! empty( $order_phone ) && ! empty( $sms_phone ) && ( substr( $order_phone, -9 ) === substr( $sms_phone, -9 ) );
                        $match_sender  = ! empty( $sender_phone ) && ! empty( $sms_phone ) && ( substr( $sender_phone, -9 ) === substr( $sms_phone, -9 ) );
                        if ( $match_billing || $match_sender ) {
                            $order = $o;
                            break;
                        }
                    }
                }
            }

            if ( ! $order ) {
                global $wpdb;
                $wpdb->update(
                    LP_Crypto_DB::get_ewallet_table_name(),
                    array( 'status' => 'unmatched' ),
                    array( 'id' => $log_id )
                );

                return rest_ensure_response( array(
                    'success'      => false,
                    'status'       => 'unmatched',
                    'message_hash' => $message_hash,
                    'ref_number'   => $ref_number,
                    'smart_code'   => $smart_code,
                    'message'      => 'SMS parsed and queued (unmatched).',
                    'parsed'       => array(
                        'amount'        => $amount,
                        'ref_number'    => $ref_number,
                        'sender_number' => $sender_number,
                    )
                ) );
            }

            $target_status = isset( $gateway_settings['order_status_success'] ) ? $gateway_settings['order_status_success'] : 'processing';
            $target_status_label = ( $target_status === 'processing' ) ? 'processing' : 'completed';

            $order->update_meta_data( '_lp_ewallet_sms_log_id', $log_id );
            if ( ! empty( $ref_number ) ) {
                $order->set_transaction_id( $ref_number );
            }

            $note = sprintf(
                __( '🏦 Orbit Liquidity Hub Verified: Received %1$s EGP from %2$s. Ref: %3$s.', 'lp-crypto' ),
                number_format( $amount, 2 ),
                $sender_number ? $sender_number : $sender,
                $ref_number ? $ref_number : __( 'None', 'lp-crypto' )
            );

            $order->update_status( $target_status_label, $note );
            $order->save();

            global $wpdb;
            $wpdb->update(
                LP_Crypto_DB::get_ewallet_table_name(),
                array( 'status' => 'matched', 'order_id' => $order->get_id() ),
                array( 'id' => $log_id )
            );

            return rest_ensure_response( array(
                'success'      => true,
                'status'       => 'matched',
                'message'      => sprintf( 'Matched. Order #%d marked as %s.', $order->get_id(), $target_status_label ),
                'order_id'     => $order->get_id(),
                'message_hash' => $message_hash,
                'ref_number'   => $ref_number,
                'smart_code'   => $smart_code,
                'amount'       => $amount,
                'parsed'       => array(
                    'amount'        => $amount,
                    'ref_number'    => $ref_number,
                    'sender_number' => $sender_number,
                )
            ) );
        }

        private function normalize_arabic_numbers( $str ) {
            $arabic_digits  = array( '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' );
            $persian_digits = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' );
            $western_digits = range( 0, 9 );
            $str = str_replace( $arabic_digits, $western_digits, $str );
            $str = str_replace( $persian_digits, $western_digits, $str );
            return $str;
        }
    }
}
