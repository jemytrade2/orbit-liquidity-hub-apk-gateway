<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LP_EWallet_Instructor_Wallets {

    public function __construct() {
        add_action( 'add_meta_boxes', array( $this, 'add_wallet_meta_boxes' ) );
        add_action( 'save_post', array( $this, 'save_wallet_meta_boxes' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
    }

    public function add_wallet_meta_boxes() {
        // Add to Courses only
        add_meta_box(
            'lp_course_payment_settings',
            __( 'Payment Gateway Settings (Smart Routing)', 'lp-crypto' ),
            array( $this, 'render_meta_box' ),
            'ja_course',
            'normal',
            'high'
        );
    }

    public function render_meta_box( $post ) {
        wp_nonce_field( 'lp_course_payment_nonce_action', 'lp_course_payment_nonce' );

        $payment_receiver = get_post_meta( $post->ID, '_payment_receiver', true );
        if ( empty( $payment_receiver ) ) $payment_receiver = 'instructor'; // Default

        $custom_instructor_id = get_post_meta( $post->ID, '_payment_receiver_instructor_id', true );

        echo '<h3>' . __('Payment Receiver (Where do funds go?)', 'lp-crypto') . '</h3>';
        echo '<p class="description">' . __('Choose which wallets (E-Wallet & Crypto) will be displayed to the student when buying this course.', 'lp-crypto') . '</p>';

        echo '<div style="margin-bottom:15px;">';
        echo '<label><input type="radio" name="lp_payment_receiver" class="lp-receiver-radio" value="instructor" ' . checked( $payment_receiver, 'instructor', false ) . '> <strong>' . __('Linked Instructor Wallets', 'lp-crypto') . '</strong> (Fetch wallets for the instructor currently assigned to this course)</label><br><br>';
        
        echo '<label><input type="radio" name="lp_payment_receiver" class="lp-receiver-radio" value="custom_instructor" ' . checked( $payment_receiver, 'custom_instructor', false ) . '> <strong>' . __('Other Instructor Wallets', 'lp-crypto') . '</strong> (Fetch wallets for a different specific instructor)</label><br>';
        
        // Dropdown for custom instructor
        echo '<div id="lp-custom-instructor-wrap" style="margin-top: 10px; margin-left: 25px; ' . ($payment_receiver === 'custom_instructor' ? '' : 'display:none;') . '">';
        echo '<select name="lp_payment_receiver_instructor_id" style="min-width:250px;">';
        echo '<option value="">' . __('Select an Instructor...', 'lp-crypto') . '</option>';
        $instructors = get_posts(array('post_type' => 'ja_instructor', 'numberposts' => -1, 'post_status' => 'publish'));
        foreach ( $instructors as $inst ) {
            echo '<option value="' . esc_attr($inst->ID) . '" ' . selected( $custom_instructor_id, $inst->ID, false ) . '>' . esc_html($inst->post_title) . '</option>';
        }
        echo '</select>';
        echo '</div><br>';

        echo '<label><input type="radio" name="lp_payment_receiver" class="lp-receiver-radio" value="platform" ' . checked( $payment_receiver, 'platform', false ) . '> <strong>' . __('Platform Wallets', 'lp-crypto') . '</strong> (Use the global platform wallets)</label>';
        echo '</div>';
    }

    public function save_wallet_meta_boxes( $post_id ) {
        if ( ! isset( $_POST['lp_course_payment_nonce'] ) || ! wp_verify_nonce( $_POST['lp_course_payment_nonce'], 'lp_course_payment_nonce_action' ) ) {
            return;
        }
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }

        if ( isset( $_POST['lp_payment_receiver'] ) ) {
            update_post_meta( $post_id, '_payment_receiver', sanitize_text_field( $_POST['lp_payment_receiver'] ) );
        }
        if ( isset( $_POST['lp_payment_receiver_instructor_id'] ) ) {
            update_post_meta( $post_id, '_payment_receiver_instructor_id', absint( $_POST['lp_payment_receiver_instructor_id'] ) );
        }
    }

    public function admin_scripts() {
        $screen = get_current_screen();
        if ( ! $screen || $screen->post_type !== 'ja_course' ) {
            return;
        }
        ?>
        <script>
        jQuery(document).ready(function($){
            $('.lp-receiver-radio').on('change', function() {
                if ( $(this).val() === 'custom_instructor' ) {
                    $('#lp-custom-instructor-wrap').slideDown();
                } else {
                    $('#lp-custom-instructor-wrap').slideUp();
                }
            });
        });
        </script>
        <?php
    }
}
new LP_EWallet_Instructor_Wallets();
