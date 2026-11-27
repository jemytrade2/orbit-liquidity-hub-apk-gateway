<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * LP E-Wallet REST API Endpoints
 * Handles customer-side submission of payment proof (reference + screenshot).
 */
if ( ! class_exists( 'LP_EWallet_API' ) ) {
    class LP_EWallet_API {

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

        public function register_routes() {
            register_rest_route( 'lp-crypto/v1', '/ewallet/methods', array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_methods' ),
                'permission_callback' => '__return_true',
            ));

            register_rest_route( 'lp-crypto/v1', '/ewallet/debug', array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'debug_methods' ),
                'permission_callback' => '__return_true',
            ));

            register_rest_route( 'lp-crypto/v1', '/ewallet/submit', array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'submit_payment' ),
                'permission_callback' => array( $this, 'check_nonce' ),
            ));
        }

        public function debug_methods( $request ) {
            $all     = LP_EWallet_Manager::get_methods();
            $enabled = LP_EWallet_Manager::get_enabled_methods();

            // Also test instructor detection if order_id given
            $order_id = absint( $request->get_param( 'order_id' ) );
            $instructor_debug = array();
            if ( $order_id ) {
                $order = wc_get_order( $order_id );
                if ( $order ) {
                    foreach ( $order->get_items() as $item ) {
                        $pid   = $item->get_product_id();
                        $inst1 = (int) get_post_meta( $pid, 'ja_product_instructor_id', true );

                        $courses = get_posts( array(
                            'post_type'  => 'ja_course',
                            'meta_key'   => 'jemy_woo_product_id',
                            'meta_value' => (string) $pid,
                            'fields'     => 'ids',
                            'numberposts'=> 1
                        ) );
                        $inst2 = !empty($courses) ? (int) get_post_meta($courses[0], 'jemy_instructor_id', true) : 0;

                        $packages = get_posts( array(
                            'post_type'  => 'ja_package',
                            'meta_key'   => 'jemy_woo_product_id',
                            'meta_value' => (string) $pid,
                            'fields'     => 'ids',
                            'numberposts'=> 1
                        ) );
                        $inst3 = 0;
                        if (!empty($packages)) {
                            $pkg_courses = get_post_meta($packages[0], 'ja_package_courses', true);
                            if (is_array($pkg_courses) && !empty($pkg_courses)) {
                                $inst3 = (int) get_post_meta($pkg_courses[0], 'jemy_instructor_id', true);
                            }
                        }

                        $cid   = get_post_meta( $pid, '_ja_course_id', true );
                        $inst4 = $cid ? (int) get_post_meta( $cid, 'jemy_instructor_id', true ) : 0;

                        $instructor_debug[] = array(
                            'product_id'             => $pid,
                            'product_name'           => $item->get_name(),
                            'ja_product_instructor_id' => $inst1,
                            'reverse_course_lookup'  => $inst2,
                            'reverse_package_lookup' => $inst3,
                            '_ja_course_id'          => $cid,
                            'fallback_course_lookup' => $inst4,
                            'resolved_instructor'    => $inst1 ?: ($inst2 ?: ($inst3 ?: $inst4)),
                        );
                    }
                }
            }

            return rest_ensure_response( array(
                'all_count'        => count($all),
                'enabled_count'    => count($enabled),
                'all_methods'      => $all,
                'enabled_methods'  => $enabled,
                'instructor_debug' => $instructor_debug,
            ));
        }

        public function check_nonce( $request ) {
            $nonce = $request->get_header( 'X-WP-Nonce' );
            return wp_verify_nonce( $nonce, 'wp_rest' );
        }

        /**
         * Return all enabled payment methods (for the checkout UI).
         */
        public function get_methods( $request ) {
            $all_methods = LP_EWallet_Manager::get_enabled_methods();

            // Determine Instructor ID from the cart items via order
            $order_id    = absint( $request->get_param( 'order_id' ) );
            $instructor_id     = 0;
            $mixed_instructors = false;

            if ( $order_id ) {
                $order = wc_get_order( $order_id );
                if ( $order ) {
                    $inst_id_tracker = null;
                    foreach ( $order->get_items() as $item ) {
                        $product_id = $item->get_product_id();
                        $inst_id = 0;

                        // Check payment receiver override
                        $payment_receiver = get_post_meta( $product_id, '_payment_receiver', true );
                        if ( empty( $payment_receiver ) ) $payment_receiver = 'instructor';

                        if ( $payment_receiver === 'custom_instructor' ) {
                            $custom_id = get_post_meta( $product_id, '_payment_receiver_instructor_id', true );
                            if ( $custom_id ) {
                                $inst_id = (int) $custom_id;
                            }
                        } elseif ( $payment_receiver === 'platform' ) {
                            $inst_id = 0; // Force global
                        } else {
                            // 1. Check ja_product_instructor_id directly on WC product
                            $inst_id = (int) get_post_meta( $product_id, 'ja_product_instructor_id', true );

                            // 2. Reverse lookup: Find the ja_course that has jemy_woo_product_id = $product_id
                            if ( ! $inst_id ) {
                                $courses = get_posts( array(
                                    'post_type'  => 'ja_course',
                                    'meta_key'   => 'jemy_woo_product_id',
                                    'meta_value' => (string) $product_id,
                                    'fields'     => 'ids',
                                    'numberposts'=> 1
                                ) );
                                if ( ! empty( $courses ) ) {
                                    $inst_id = (int) get_post_meta( $courses[0], 'jemy_instructor_id', true );
                                }
                            }

                            // 3. Reverse lookup: Find ja_package
                            if ( ! $inst_id ) {
                                $packages = get_posts( array(
                                    'post_type'  => 'ja_package',
                                    'meta_key'   => 'jemy_woo_product_id',
                                    'meta_value' => (string) $product_id,
                                    'fields'     => 'ids',
                                    'numberposts'=> 1
                                ) );
                                if ( ! empty( $packages ) ) {
                                    $pkg_courses = get_post_meta( $packages[0], 'ja_package_courses', true );
                                    if ( is_array( $pkg_courses ) && ! empty( $pkg_courses ) ) {
                                        $inst_id = (int) get_post_meta( $pkg_courses[0], 'jemy_instructor_id', true );
                                    }
                                }
                            }

                            // 4. Fallback (if they used _ja_course_id directly)
                            if ( ! $inst_id ) {
                                $course_id = get_post_meta( $product_id, '_ja_course_id', true );
                                if ( $course_id ) {
                                    $inst_id = (int) get_post_meta( $course_id, 'jemy_instructor_id', true );
                                }
                            }
                        }

                        if ( $inst_id_tracker === null ) {
                            $inst_id_tracker = $inst_id;
                        } elseif ( (int) $inst_id_tracker !== (int) $inst_id ) {
                            $mixed_instructors = true;
                            break;
                        }
                    }

                    if ( ! $mixed_instructors && $inst_id_tracker !== null ) {
                        $instructor_id = (int) $inst_id_tracker;
                    }
                }
            }

            $instructor_methods = array();
            $global_methods     = array();

            foreach ( $all_methods as $idx => $m ) {
                $assigned_to = isset( $m['assigned_instructor'] ) ? (int) $m['assigned_instructor'] : 0;
                $limit       = isset( $m['max_limit'] ) ? floatval( $m['max_limit'] ) : 0;
                $usage       = isset( $m['usage'] )     ? floatval( $m['usage'] )     : 0;

                // Skip if wallet has hit its limit (only when limit > 0)
                if ( $limit > 0 && $usage >= $limit ) {
                    continue;
                }

                $image_url   = ! empty( $m['image_id'] ) ? wp_get_attachment_image_url( $m['image_id'], 'thumbnail' ) : '';
                $method_data = array(
                    'id'                 => $idx,
                    'type'               => $m['type'],
                    'label'              => $m['label'],
                    'label_ar'           => isset( $m['label_ar'] ) ? $m['label_ar'] : '',
                    'account_number'     => $m['account_number'],
                    'account_name'       => isset( $m['account_name'] ) ? $m['account_name'] : '',
                    'extra_info'         => isset( $m['extra_info'] ) ? $m['extra_info'] : '',
                    'image_url'          => $image_url ?: '',
                    'color'              => isset( $m['color'] ) ? $m['color'] : '#555555',
                    'require_ref'        => ! empty( $m['require_ref'] ),
                    'require_screenshot' => ! empty( $m['require_screenshot'] ),
                );

                if ( $assigned_to > 0 ) {
                    // This wallet is assigned to a specific instructor
                    if ( $instructor_id > 0 && $assigned_to === $instructor_id ) {
                        $instructor_methods[] = $method_data;
                    }
                    // If assigned to a different instructor, skip it entirely
                } else {
                    // Global wallet - always available
                    $global_methods[] = $method_data;
                }
            }

            /*
             * Priority logic:
             * 1. Found instructor AND they have specific wallets → show ONLY their wallets
             * 2. No instructor-specific wallets → show Global wallets
             * 3. No global wallets either (all methods are instructor-assigned) → show ALL enabled methods as fallback
             *    This prevents the "No payment methods" error when admin hasn't set up Global wallets
             */
            if ( $instructor_id > 0 && ! empty( $instructor_methods ) ) {
                // Instructor-specific wallets found — show them
                $output = $instructor_methods;
            } elseif ( ! empty( $global_methods ) ) {
                // No instructor match, fall back to global wallets
                $output = $global_methods;
            } else {
                // Last resort: show ALL enabled methods (avoids blank checkout)
                $output = array_values( array_map( function( $idx, $m ) {
                    $image_url = ! empty( $m['image_id'] ) ? wp_get_attachment_image_url( $m['image_id'], 'thumbnail' ) : '';
                    return array(
                        'id'                 => $idx,
                        'type'               => $m['type'],
                        'label'              => $m['label'],
                        'label_ar'           => isset( $m['label_ar'] ) ? $m['label_ar'] : '',
                        'account_number'     => $m['account_number'],
                        'account_name'       => isset( $m['account_name'] ) ? $m['account_name'] : '',
                        'extra_info'         => isset( $m['extra_info'] ) ? $m['extra_info'] : '',
                        'image_url'          => $image_url ?: '',
                        'color'              => isset( $m['color'] ) ? $m['color'] : '#555555',
                        'require_ref'        => ! empty( $m['require_ref'] ),
                        'require_screenshot' => ! empty( $m['require_screenshot'] ),
                    );
                }, array_keys( $all_methods ), $all_methods ) );
            }

            return rest_ensure_response( $output );
        }

        /**
         * Handle customer's payment submission (reference + optional screenshot).
         */
        public function submit_payment( $request ) {
            $order_id     = absint( $request->get_param( 'order_id' ) );
            $method_id    = sanitize_text_field( $request->get_param( 'method_id' ) );
            $ref_number   = sanitize_text_field( $request->get_param( 'ref_number' ) );
            $sender_phone = sanitize_text_field( $request->get_param( 'sender_phone' ) );

            if ( ! $order_id ) {
                return new WP_Error( 'invalid_order', __( 'Invalid order ID.', 'lp-crypto' ), array( 'status' => 400 ) );
            }

            $order = wc_get_order( $order_id );
            if ( ! $order ) {
                return new WP_Error( 'order_not_found', __( 'Order not found.', 'lp-crypto' ), array( 'status' => 404 ) );
            }

            $method = LP_EWallet_Manager::get_method_by_index( intval( $method_id ) );

            if ( ! $method ) {
                return new WP_Error( 'invalid_method', __( 'Payment method not found.', 'lp-crypto' ), array( 'status' => 400 ) );
            }

            // Clean sender phone to numbers only
            if ( ! empty( $sender_phone ) ) {
                $sender_phone = preg_replace( '/\D/', '', $sender_phone );
            }

            // Save submission metadata on order
            $method_label = ! empty( $method['label_ar'] ) ? $method['label_ar'] . ' / ' . $method['label'] : $method['label'];
            $order->update_meta_data( '_lp_ewallet_method_id',    $method_id );
            $order->update_meta_data( '_lp_ewallet_method_label', $method_label );
            $order->update_meta_data( '_lp_ewallet_ref_number',   $ref_number );
            $order->update_meta_data( '_lp_ewallet_sender_phone', $sender_phone );
            $order->update_meta_data( '_lp_ewallet_submitted_at', current_time( 'mysql' ) );

            // Increment wallet usage
            $all_methods = LP_EWallet_Manager::get_methods();
            if ( isset( $all_methods[ $method_id ] ) ) {
                $all_methods[ $method_id ]['usage'] = floatval($all_methods[ $method_id ]['usage']) + floatval($order->get_total());
                LP_EWallet_Manager::save_methods( $all_methods );
            }

            // Handle screenshot upload (sent as base64 or via form)
            $screenshot_url = '';
            $screenshot_b64 = $request->get_param( 'screenshot_base64' );
            if ( ! empty( $screenshot_b64 ) ) {
                $upload_result = $this->save_base64_image( $screenshot_b64, $order_id );
                if ( ! is_wp_error( $upload_result ) ) {
                    $screenshot_url = $upload_result;
                    $order->update_meta_data( '_lp_ewallet_screenshot_url', $screenshot_url );
                }
            }

            // Change order status to "on-hold" pending manual admin review
            $note = sprintf(
                __( '🏦 E-Wallet Payment Submitted: %1$s | Ref: %2$s | Sender Phone: %3$s | Screenshot: %4$s', 'lp-crypto' ),
                $method_label,
                $ref_number ?: __('Not provided', 'lp-crypto'),
                $sender_phone ?: __('Not provided', 'lp-crypto'),
                $screenshot_url ?: __('Not provided', 'lp-crypto')
            );
            
            // Check if there is already an unmatched SMS in the DB that matches this submission (Case: SMS arrived first)
            global $wpdb;
            $table_name = LP_Crypto_DB::get_ewallet_table_name();
            $matched_sms = null;

            // Strategy A: Match by Reference
            if ( ! empty( $ref_number ) ) {
                $clean_ref = strtoupper( preg_replace( '/[^a-zA-Z0-9]/', '', $ref_number ) );
                $results = $wpdb->get_results( "SELECT * FROM $table_name WHERE status = 'unmatched' AND ref_number != ''" );
                foreach ( $results as $row ) {
                    $clean_row_ref = strtoupper( preg_replace( '/[^a-zA-Z0-9]/', '', $row->ref_number ) );
                    if ( $clean_row_ref === $clean_ref ) {
                        // Security: Verify amount!
                        $gateway_settings = get_option( 'woocommerce_lp_ewallet_settings', array() );
                        $tolerance        = isset( $gateway_settings['tolerance'] ) ? floatval( $gateway_settings['tolerance'] ) : 20.00;
                        $order_total      = floatval( $order->get_total() );
                        
                        $diff = $order_total - floatval($row->amount); // Positive if underpaid
                        if ( $diff <= $tolerance ) {
                            $matched_sms = $row;
                            break;
                        }
                    }
                }
            }

            // Strategy B: Match by Phone + Amount (if reference not matched and phone/amount provided)
            if ( ! $matched_sms && ! empty( $sender_phone ) ) {
                $gateway_settings = get_option( 'woocommerce_lp_ewallet_settings', array() );
                $tolerance        = isset( $gateway_settings['tolerance'] ) ? floatval( $gateway_settings['tolerance'] ) : 20.00;
                $order_total      = floatval( $order->get_total() );

                $results = $wpdb->get_results( "SELECT * FROM $table_name WHERE status = 'unmatched' AND sender_number != ''" );

                foreach ( $results as $row ) {
                    $diff = $order_total - floatval($row->amount); // Positive if underpaid
                    if ( $diff <= $tolerance ) {
                        $sms_phone   = preg_replace( '/\D/', '', $row->sender_number );
                        $clean_phone = preg_replace( '/\D/', '', $sender_phone );
                        if ( substr( $sms_phone, -9 ) === substr( $clean_phone, -9 ) ) {
                            $matched_sms = $row;
                            break;
                        }
                    }
                }
            }

            if ( $matched_sms ) {
                // Woohoo! Instant auto-verification because the SMS arrived before checkout submission!
                $gateway_settings = get_option( 'woocommerce_lp_ewallet_settings', array() );
                $target_status = isset( $gateway_settings['order_status_success'] ) ? $gateway_settings['order_status_success'] : 'processing';
                $target_status_label = ($target_status === 'processing') ? 'processing' : 'completed';

                $order->update_meta_data( '_lp_ewallet_sms_log_id', $matched_sms->id );
                if ( ! empty( $matched_sms->ref_number ) ) {
                    $order->set_transaction_id( $matched_sms->ref_number );
                }

                $note = sprintf(
                    __( '🏦 E-Wallet Auto-Verified (SMS arrived first): Received %1$s EGP from %2$s. Ref: %3$s. SMS: "%4$s"', 'lp-crypto' ),
                    number_format($matched_sms->amount, 2),
                    $matched_sms->sender_number ? $matched_sms->sender_number : $matched_sms->sender,
                    $matched_sms->ref_number ? $matched_sms->ref_number : __('None', 'lp-crypto'),
                    $matched_sms->message
                );

                $order->update_status( $target_status_label, $note );
                $order->save();

                // Update SMS log in DB to matched
                $wpdb->update(
                    $table_name,
                    array(
                        'status'   => 'matched',
                        'order_id' => $order->get_id()
                    ),
                    array( 'id' => $matched_sms->id )
                );

                // Send admin notification email
                $this->send_admin_notification( $order, $method_label, $ref_number, $sender_phone, $screenshot_url );

                return rest_ensure_response( array(
                    'success'  => true,
                    'message'  => sprintf( __( 'Payment automatically verified! Order #%d marked as %s.', 'lp-crypto' ), $order->get_id(), $target_status_label ),
                    'redirect' => $order->get_checkout_order_received_url(),
                ));
            }

            $order->update_status( 'on-hold', $note );
            $order->save();

            // Send admin notification email
            $this->send_admin_notification( $order, $method_label, $ref_number, $sender_phone, $screenshot_url );

            return rest_ensure_response( array(
                'success'  => true,
                'message'  => __( 'Payment submitted successfully! Your order is pending admin confirmation.', 'lp-crypto' ),
                'redirect' => $order->get_checkout_order_received_url(),
            ));
        }

        /**
         * Save a base64 image to the WP uploads folder.
         * @return string|WP_Error  URL on success, WP_Error on failure.
         */
        private function save_base64_image( $base64_string, $order_id ) {
            // Strip data URI header if present
            if ( strpos( $base64_string, ';base64,' ) !== false ) {
                list( $type_part, $base64_string ) = explode( ';base64,', $base64_string );
                $ext = str_replace( 'data:image/', '', $type_part );
            } else {
                $ext = 'jpg';
            }

            $allowed_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );
            if ( ! in_array( strtolower($ext), $allowed_exts ) ) {
                return new WP_Error( 'invalid_type', 'Invalid image type.' );
            }

            $decoded = base64_decode( $base64_string );
            if ( $decoded === false || strlen($decoded) < 100 ) {
                return new WP_Error( 'decode_failed', 'Could not decode image.' );
            }

            // Limit file size to 5MB
            if ( strlen($decoded) > 5 * 1024 * 1024 ) {
                return new WP_Error( 'too_large', 'Screenshot exceeds 5MB limit.' );
            }

            $upload_dir = wp_upload_dir();
            $filename   = 'ewallet-proof-order' . $order_id . '-' . time() . '.' . $ext;
            $filepath   = trailingslashit( $upload_dir['path'] ) . $filename;

            $result = file_put_contents( $filepath, $decoded );
            if ( $result === false ) {
                return new WP_Error( 'write_failed', 'Could not save screenshot.' );
            }

            return trailingslashit( $upload_dir['url'] ) . $filename;
        }

        /**
         * Send admin notification email about new e-wallet payment submission.
         */
        private function send_admin_notification( $order, $method_label, $ref_number, $sender_phone, $screenshot_url ) {
            $admin_email = get_option('admin_email');
            $subject     = sprintf( __('[%s] New E-Wallet Payment Submission - Order #%d', 'lp-crypto'), get_bloginfo('name'), $order->get_id() );
            $message     = sprintf(
                "A new e-wallet payment has been submitted and requires your review.\n\n" .
                "Order: #%d\n" .
                "Customer: %s\n" .
                "Method: %s\n" .
                "Reference: %s\n" .
                "Sender Phone: %s\n" .
                "Screenshot: %s\n\n" .
                "View Order: %s",
                $order->get_id(),
                $order->get_formatted_billing_full_name(),
                $method_label,
                $ref_number ?: 'Not provided',
                $sender_phone ?: 'Not provided',
                $screenshot_url ?: 'Not provided',
                admin_url( 'post.php?post=' . $order->get_id() . '&action=edit' )
            );
            wp_mail( $admin_email, $subject, $message );
        }
    }
}
