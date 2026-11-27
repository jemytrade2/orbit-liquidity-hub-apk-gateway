<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

class LP_Instructor_App_API {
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
        register_rest_route( 'lp-crypto/v1', '/auth/login', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'handle_login' ),
            'permission_callback' => '__return_true', // Public
        ));

        register_rest_route( 'lp-crypto/v1', '/instructor/dashboard/overview', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'get_dashboard_overview' ),
            'permission_callback' => array( $this, 'check_permissions' ),
        ));

        register_rest_route( 'lp-crypto/v1', '/instructor/courses', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'get_courses' ),
            'permission_callback' => array( $this, 'check_permissions' ),
        ));

        register_rest_route( 'lp-crypto/v1', '/instructor/subscriptions', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'get_subscriptions' ),
            'permission_callback' => array( $this, 'check_permissions' ),
        ));

        register_rest_route( 'lp-crypto/v1', '/instructor/transactions', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'get_transactions' ),
            'permission_callback' => array( $this, 'check_permissions' ),
        ));

        register_rest_route( 'lp-crypto/v1', '/instructor/transactions/reset', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'reset_transactions' ),
            'permission_callback' => array( $this, 'check_permissions' ),
        ));

        register_rest_route( 'lp-crypto/v1', '/instructor/list', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'get_instructors_list' ),
            'permission_callback' => array( $this, 'check_permissions' ),
        ));

        register_rest_route( 'lp-crypto/v1', '/instructor/filter', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'get_filtered_stats' ),
            'permission_callback' => array( $this, 'check_permissions' ),
        ));
    }

    public function handle_login( $request ) {
        $email    = sanitize_email( $request->get_param( 'email' ) );
        $password = $request->get_param( 'password' );

        if ( empty( $email ) || empty( $password ) ) {
            return new WP_Error( 'missing_credentials', 'Email and password are required.', array( 'status' => 400 ) );
        }

        $user = get_user_by( 'email', $email );
        if ( ! $user ) {
            $user = get_user_by( 'login', $email );
            if ( ! $user ) {
                return new WP_Error( 'invalid_credentials', 'Invalid email or password.', array( 'status' => 401 ) );
            }
        }

        if ( ! wp_check_password( $password, $user->user_pass, $user->ID ) ) {
            return new WP_Error( 'invalid_credentials', 'Invalid email or password.', array( 'status' => 401 ) );
        }

        $token = bin2hex( random_bytes( 32 ) );
        update_user_meta( $user->ID, 'lp_crypto_app_token', $token );

        $roles = $user->roles;
        $is_admin = in_array( 'administrator', $roles ) || in_array( 'shop_manager', $roles );
        $is_instructor = in_array( 'instructor', $roles ) || $is_admin;
        if ( ! $is_instructor ) {
            return new WP_Error( 'unauthorized_role', 'Only instructors, shop managers, and admins can log in to this app.', array( 'status' => 403 ) );
        }

        return rest_ensure_response( array(
            'success' => true,
            'token'   => $token,
            'user'    => array(
                'id'            => $user->ID,
                'name'          => $user->display_name,
                'email'         => $user->user_email,
                'is_admin'      => $is_admin,
                'is_true_admin' => in_array( 'administrator', $roles )
            )
        ));
    }

    public function check_permissions( $request ) {
        $header_token = $request->get_header( 'Authorization' );
        if ( ! empty( $header_token ) && preg_match( '/Bearer\s+(.*)/i', $header_token, $matches ) ) {
            $token = trim( $matches[1] );
            $users = get_users( array(
                'meta_key'   => 'lp_crypto_app_token',
                'meta_value' => $token,
                'number'     => 1,
            ) );

            if ( ! empty( $users ) ) {
                wp_set_current_user( $users[0]->ID );
                return true;
            }
        }
        return new WP_Error( 'unauthorized', 'Invalid or missing API token.', array( 'status' => 401 ) );
    }

    private function get_target_user( $request ) {
        $user_id = get_current_user_id();
        $is_admin = current_user_can('manage_options') || current_user_can('manage_woocommerce');
        if ($is_admin && !empty($request->get_param('instructor_id'))) {
            $user_id = intval($request->get_param('instructor_id'));
            $is_admin = false; // Treat as specific instructor
        }
        return array($user_id, $is_admin);
    }

    private function get_instructor_post_ids( $user_id ) {
        global $wpdb;
        $user = get_userdata( $user_id );
        $user_email = $user ? trim(strtolower($user->user_email)) : '';

        $all_instructors = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'ja_instructor'");
        $matched_ids = array();

        foreach ( $all_instructors as $inst_id ) {
            $post_author = (int) get_post_field('post_author', $inst_id);
            $ja_inst_user_id = (int) get_post_meta($inst_id, 'ja_inst_user_id', true);
            $ja_inst_email = trim(strtolower(get_post_meta($inst_id, 'ja_inst_email', true)));

            if ( $post_author === $user_id || $ja_inst_user_id === $user_id || ($user_email && $ja_inst_email === $user_email) ) {
                $matched_ids[] = $inst_id;
            }
        }

        return $matched_ids;
    }

    private function get_instructor_product_ids( $user_id, $is_admin = false ) {
        if ( ! class_exists( 'WooCommerce' ) ) return array();
        global $wpdb;
        
        $all_products = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'");
        
        if ( $is_admin ) {
            return $all_products;
        }

        $instructor_post_ids = $this->get_instructor_post_ids( $user_id );
        $matched_products = array();
        $instructor_courses = array();

        // 1. Find all courses and packages for this instructor (matching the theme's logic)
        $courses_and_packages = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('ja_course', 'ja_package', 'ja_subscription')");
        foreach ( $courses_and_packages as $cp_id ) {
            $post_author = (int) get_post_field('post_author', $cp_id);
            // The theme checks jemy_instructor_id on the course
            $inst_id = (int) get_post_meta($cp_id, 'jemy_instructor_id', true);
            // Also check ja_course_instructor just in case
            if (!$inst_id) $inst_id = (int) get_post_meta($cp_id, 'ja_course_instructor', true);
            if (!$inst_id) $inst_id = (int) get_post_meta($cp_id, 'ja_package_instructor', true);
            
            if ( in_array($inst_id, $instructor_post_ids) || $post_author === $user_id ) {
                $instructor_courses[] = $cp_id;
                
                // If course explicitly links to a woo product
                $woo_id = (int) get_post_meta($cp_id, 'jemy_woo_product_id', true);
                if ( $woo_id && !in_array($woo_id, $matched_products) ) {
                    $matched_products[] = $woo_id;
                }
            }
        }

        // 2. Check all products for direct assignment OR linked to instructor's course
        foreach ( $all_products as $pid ) {
            $post_author = (int) get_post_field('post_author', $pid);
            // Theme checks ja_product_instructor_id on the product
            $ja_inst_id = (int) get_post_meta($pid, 'ja_product_instructor_id', true);
            $jemy_inst_id = (int) get_post_meta($pid, 'jemy_instructor_id', true);
            $linked_course_id = (int) get_post_meta($pid, '_jemy_course_id', true);

            if ( $post_author === $user_id || 
                 in_array($ja_inst_id, $instructor_post_ids) || 
                 in_array($jemy_inst_id, $instructor_post_ids) ||
                 in_array($linked_course_id, $instructor_courses) ) {
                 
                if (!in_array($pid, $matched_products)) {
                    $matched_products[] = $pid;
                }
            }
        }

        return $matched_products;
    }

    private function get_instructor_orders_data( $user_id, $is_admin = false ) {
        $product_ids = $this->get_instructor_product_ids( $user_id, $is_admin );
        if ( empty( $product_ids ) ) return array();

        global $wpdb;
        $order_items = $wpdb->get_results("
            SELECT oi.order_item_id, oi.order_id, oim.meta_value as product_id, oi.order_item_name
            FROM {$wpdb->prefix}woocommerce_order_items oi
            JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id
            WHERE oi.order_item_type = 'line_item' AND oim.meta_key = '_product_id'
        ");

        $matched_items = array();
        foreach ( $order_items as $item ) {
            if ( in_array( (int) $item->product_id, $product_ids ) ) {
                $matched_items[] = $item;
            }
        }

        return $matched_items;
    }

    public function get_dashboard_overview( $request ) {
        list($user_id, $is_admin) = $this->get_target_user( $request );
        $instructor_post_ids = $this->get_instructor_post_ids( $user_id );

        $commission_pct = 70; // Default
        if (!empty($instructor_post_ids)) {
            $commission_pct = (float)get_post_meta($instructor_post_ids[0], 'ja_inst_commission', true) ?: 70;
        }

        $all_methods = LP_EWallet_Manager::get_methods();
        $my_methods  = array();
        foreach ( $all_methods as $idx => $m ) {
            $assigned = isset($m['assigned_instructor']) ? (int) $m['assigned_instructor'] : 0;
            if ( $is_admin || in_array($assigned, $instructor_post_ids) || $assigned === $user_id ) {
                $enabled = !empty($m['enabled']);
                $usage = isset($m['usage']) ? floatval($m['usage']) : 0;
                $max_limit = isset($m['max_limit']) ? floatval($m['max_limit']) : 0;
                $my_methods[] = array(
                    'id'             => $idx,
                    'type'           => $m['type'],
                    'label'          => $m['label'],
                    'account_number' => $m['account_number'],
                    'usage'          => $usage,
                    'max_limit'      => $max_limit,
                    'enabled'        => $enabled,
                );
            }
        }

        $order_items = $this->get_instructor_orders_data( $user_id, $is_admin );
        $total_sales = 0;
        $total_students = 0;
        
        $r1 = get_user_meta( $user_id, 'lp_crypto_last_reset', true );
        $r1 = $r1 ? strtotime($r1) : 0;
        $r2 = 0;
        if (!empty($instructor_post_ids)) {
            $r2_val = get_post_meta($instructor_post_ids[0], 'ja_last_withdrawal_date', true);
            if ($r2_val) $r2 = strtotime($r2_val);
        }
        $reset_time = max($r1, $r2);

        $unique_orders = array();
        foreach ( $order_items as $item ) {
            $order = wc_get_order( $item->order_id );
            if ( $order && in_array( $order->get_status(), array('completed', 'processing') ) ) {
                $order_date = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
                if ( ! $reset_time || $order_date > $reset_time ) {
                    try {
                        $order_item = $order->get_item( $item->order_item_id );
                        if ($order_item) {
                            $total_sales += $order->get_line_total( $order_item ); 
                        } else {
                            $total_sales += $order->get_total();
                        }
                    } catch (Exception $e) {
                        $total_sales += $order->get_total();
                    }
                    if(!in_array($item->order_id, $unique_orders)) {
                        $unique_orders[] = $item->order_id;
                        $total_students++;
                    }
                }
            }
        }

        $instructor_earnings = $total_sales * ($commission_pct / 100);
        $platform_earnings = $total_sales - $instructor_earnings;

        $target_user_obj = get_userdata( $user_id );

        return rest_ensure_response( array(
            'success' => true,
            'data'    => array(
                'total_sales'         => $total_sales,
                'instructor_earnings' => $instructor_earnings,
                'platform_earnings'   => $platform_earnings,
                'commission_pct'      => $commission_pct,
                'total_students'      => $total_students,
                'my_methods'          => $my_methods,
                'instructor_name'     => $target_user_obj ? $target_user_obj->display_name : '',
                'instructor_email'    => $target_user_obj ? $target_user_obj->user_email : '',
                'is_admin'            => current_user_can('manage_options')
            )
        ));
    }

    public function get_courses( $request ) {
        list($user_id, $is_admin) = $this->get_target_user( $request );
        $product_ids = $this->get_instructor_product_ids( $user_id, $is_admin );

        $courses = array();
        foreach ( $product_ids as $pid ) {
            $product = wc_get_product( $pid );
            if ( $product ) {
                $courses[$pid] = array(
                    'id' => $pid,
                    'name' => $product->get_name(),
                    'price' => (float)$product->get_price(),
                    'earnings' => 0,
                    'students' => 0
                );
            }
        }

        $order_items = $this->get_instructor_orders_data( $user_id, $is_admin );
        foreach ( $order_items as $item ) {
            $order = wc_get_order( $item->order_id );
            if ( $order && in_array( $order->get_status(), array('completed', 'processing') ) ) {
                if ( isset( $courses[$item->product_id] ) ) {
                    $courses[$item->product_id]['students']++;
                    try {
                        $order_item = $order->get_item( $item->order_item_id );
                        $courses[$item->product_id]['earnings'] += $order_item ? $order->get_line_total( $order_item ) : $order->get_total();
                    } catch(Exception $e) {
                        $courses[$item->product_id]['earnings'] += $order->get_total();
                    }
                }
            }
        }

        return rest_ensure_response( array(
            'success' => true,
            'data'    => array_values($courses)
        ));
    }

    public function get_subscriptions( $request ) {
        list($user_id, $is_admin) = $this->get_target_user( $request );
        $order_items = $this->get_instructor_orders_data( $user_id, $is_admin );
        
        $subscriptions = array();
        foreach ( $order_items as $item ) {
            $order = wc_get_order( $item->order_id );
            if ( $order && in_array( $order->get_status(), array('completed', 'processing') ) ) {
                $email = $order->get_billing_email();
                $name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
                
                global $wpdb;
                $query = $wpdb->prepare("
                    SELECT post_id FROM {$wpdb->postmeta}
                    WHERE meta_key = 'ja_order_id' AND meta_value = %d
                ", $order->get_id());
                $sub_post_id = $wpdb->get_var($query);
                
                $expire_date = '';
                $price = '';
                if ($sub_post_id) {
                    $expire_time_str = get_post_meta($sub_post_id, 'ja_expire_time', true);
                    if ($expire_time_str && strtotime($expire_time_str)) {
                        $expire_date = date('Y-m-d', strtotime($expire_time_str));
                    }
                    $price = get_post_meta($sub_post_id, 'ja_subscription_price', true);
                }

                if (!$price) {
                    try {
                        $order_item = $order->get_item( $item->order_item_id );
                        $price = $order_item ? $order->get_line_total( $order_item ) : $order->get_total();
                    } catch(Exception $e) {
                        $price = $order->get_total();
                    }
                }

                $subscriptions[] = array(
                    'email'       => $email,
                    'name'        => $name,
                    'course_name' => $item->order_item_name,
                    'date'        => $order->get_date_created() ? $order->get_date_created()->date('Y-m-d H:i') : '',
                    'expire_date' => $expire_date,
                    'price'       => $price
                );
            }
        }

        return rest_ensure_response( array(
            'success' => true,
            'data'    => $subscriptions
        ));
    }

    public function get_transactions( $request ) {
        list($user_id, $is_admin) = $this->get_target_user( $request );
        $order_items = $this->get_instructor_orders_data( $user_id, $is_admin );
        $instructor_post_ids = $this->get_instructor_post_ids( $user_id );

        $reset_time = get_user_meta( $user_id, 'lp_crypto_last_reset', true );
        if (empty($reset_time) && !empty($instructor_post_ids)) {
            $reset_time = get_post_meta($instructor_post_ids[0], 'ja_last_withdrawal_date', true);
            if ($reset_time) $reset_time = strtotime($reset_time);
        }

        $transactions = array();

        if ( $reset_time ) {
            $transactions[] = array(
                'order_id'       => 0,
                'course_name'    => 'System Reset (History Cleared)',
                'status'         => 'completed',
                'type'           => 'Admin Reset',
                'sender_number'  => '-',
                'receiver_info'  => '-',
                'transaction_id' => '-',
                'date'           => date('Y-m-d H:i', $reset_time),
                'timestamp'      => $reset_time,
                'is_archived'    => false,
                'student_email'  => '',
                'total'          => 0
            );
        }

        foreach ( $order_items as $item ) {
            $order = wc_get_order( $item->order_id );
            if ( ! $order ) continue;

            $status = $order->get_status();
            $date = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
            $payment_method = $order->get_payment_method();
            
            $is_online = in_array( $payment_method, array('vodafone_cash', 'liquidity_crypto', 'stripe', 'paypal') );
            $type_label = $is_online ? 'Online Payment' : 'Offline Payment';

            $sender = $order->get_meta('_wc_vodafone_cash_phone');
            $transaction_id = $order->get_transaction_id();
            if ( empty( $transaction_id ) ) {
                $transaction_id = $order->get_meta('_crypto_transaction_id');
            }

            $is_archived = ($reset_time && $date <= $reset_time);

            try {
                $order_item = $order->get_item( $item->order_item_id );
                $total = $order_item ? $order->get_line_total( $order_item ) : $order->get_total();
            } catch(Exception $e) {
                $total = $order->get_total();
            }

            // Cleanup specific labels for frontend
            if ( empty($sender) ) $sender = '-';
            if ( empty($transaction_id) ) $transaction_id = '-';
            if ( $payment_method == 'liquidity_crypto' ) $payment_method = 'Payment Gateway';

            $transactions[] = array(
                'order_id'       => $order->get_id(),
                'course_name'    => $item->order_item_name,
                'status'         => $status,
                'type'           => $type_label,
                'sender_number'  => $sender,
                'receiver_info'  => $payment_method,
                'transaction_id' => $transaction_id,
                'date'           => $order->get_date_created() ? $order->get_date_created()->date('Y-m-d H:i') : '',
                'timestamp'      => $date,
                'is_archived'    => $is_archived,
                'student_email'  => $order->get_billing_email(),
                'total'          => $total
            );
        }

        usort($transactions, function($a, $b) {
            return $b['timestamp'] - $a['timestamp'];
        });

        return rest_ensure_response( array(
            'success' => true,
            'data'    => $transactions
        ));
    }

    public function reset_transactions( $request ) {
        if ( ! current_user_can('manage_options') ) {
            return new WP_Error( 'forbidden', 'Only True Admins can reset accounts.', array( 'status' => 403 ) );
        }

        $target_user_id = $request->get_param( 'instructor_id' );
        if ( empty($target_user_id) || $target_user_id === 'all' ) {
            $target_user_id = get_current_user_id(); 
        }

        $current_time = time();
        update_user_meta( $target_user_id, 'lp_crypto_last_reset', $current_time );
        
        $instructor_post_ids = $this->get_instructor_post_ids( $target_user_id );
        foreach ($instructor_post_ids as $pid) {
            update_post_meta($pid, 'ja_last_withdrawal_date', current_time('mysql'));
        }

        return rest_ensure_response( array(
            'success' => true,
            'message' => 'History has been reset.',
            'reset_time' => $current_time
        ));
    }

    public function get_instructors_list( $request ) {
        if ( ! current_user_can('manage_options') && ! current_user_can('manage_woocommerce') ) {
            return new WP_Error( 'forbidden', 'Admins only.', array( 'status' => 403 ) );
        }

        $instructors = get_users( array( 'role' => 'instructor' ) );
        $data = array();
        
        foreach( $instructors as $inst ) {
            $earnings = 0;
            $order_items = $this->get_instructor_orders_data( $inst->ID, false );
            
            $r1 = get_user_meta( $inst->ID, 'lp_crypto_last_reset', true );
            $r1 = $r1 ? strtotime($r1) : 0;
            $r2 = 0;
            $instructor_post_ids = $this->get_instructor_post_ids( $inst->ID );
            if (!empty($instructor_post_ids)) {
                $r2_val = get_post_meta($instructor_post_ids[0], 'ja_last_withdrawal_date', true);
                if ($r2_val) $r2 = strtotime($r2_val);
            }
            $reset_time = max($r1, $r2);

            foreach( $order_items as $item ) {
                $order = wc_get_order( $item->order_id );
                if ( $order && in_array( $order->get_status(), array('completed', 'processing') ) ) {
                    $order_date = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
                    if ( ! $reset_time || $order_date > $reset_time ) {
                        try {
                            $order_item = $order->get_item( $item->order_item_id );
                            $earnings += $order_item ? $order->get_line_total( $order_item ) : $order->get_total();
                        } catch(Exception $e) {
                            $earnings += $order->get_total();
                        }
                    }
                }
            }
            
            $data[] = array(
                'id' => $inst->ID,
                'name' => $inst->display_name,
                'email' => $inst->user_email,
                'earnings' => $earnings,
                'last_reset' => $reset_time ? date('Y-m-d H:i', $reset_time) : 'لم يتم التصفير'
            );
        }

        return rest_ensure_response( array( 'success' => true, 'data' => $data ) );
    }

    public function get_filtered_stats( $request ) {
        list($user_id, $is_admin) = $this->get_target_user( $request );
        $course_id = $request->get_param('course_id');
        $start_date = $request->get_param('start_date'); 
        $end_date = $request->get_param('end_date'); 

        $order_items = $this->get_instructor_orders_data( $user_id, $is_admin );
        $instructor_post_ids = $this->get_instructor_post_ids( $user_id );
        
        $commission_pct = 70; // Default
        if (!empty($instructor_post_ids)) {
            $commission_pct = (float)get_post_meta($instructor_post_ids[0], 'ja_inst_commission', true) ?: 70;
        }

        $total_sales = 0;
        $unique_orders = array();

        $start_ts = !empty($start_date) ? strtotime($start_date . ' 00:00:00') : 0;
        $end_ts = !empty($end_date) ? strtotime($end_date . ' 23:59:59') : time();

        foreach ( $order_items as $item ) {
            if ($course_id && $item->product_id != $course_id) continue;

            $order = wc_get_order( $item->order_id );
            if ( $order && in_array( $order->get_status(), array('completed', 'processing') ) ) {
                $order_date = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
                
                if ( $order_date >= $start_ts && $order_date <= $end_ts ) {
                    try {
                        $order_item = $order->get_item( $item->order_item_id );
                        $total_sales += $order_item ? $order->get_line_total( $order_item ) : $order->get_total();
                    } catch(Exception $e) {
                        $total_sales += $order->get_total();
                    }
                    if(!in_array($item->order_id, $unique_orders)) {
                        $unique_orders[] = $item->order_id;
                    }
                }
            }
        }

        $instructor_earnings = $total_sales * ($commission_pct / 100);
        $platform_earnings = $total_sales - $instructor_earnings;

        return rest_ensure_response( array(
            'success' => true,
            'data'    => array(
                'total_sales'         => $total_sales,
                'instructor_earnings' => $instructor_earnings,
                'platform_earnings'   => $platform_earnings,
                'total_students'      => count($unique_orders),
                'commission_pct'      => $commission_pct
            )
        ));
    }
}
