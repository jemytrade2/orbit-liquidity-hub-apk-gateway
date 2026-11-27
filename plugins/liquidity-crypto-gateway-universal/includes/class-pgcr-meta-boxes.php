<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PGCR_Meta_Boxes {

    public function __construct() {
        add_action( 'add_meta_boxes', array( $this, 'add_wallet_meta_boxes' ) );
        add_action( 'save_post', array( $this, 'save_wallet_meta_boxes' ) );
        add_action( 'admin_footer', array( $this, 'print_admin_scripts' ) );
        
        // WooCommerce Order details
        add_action( 'add_meta_boxes', array( $this, 'add_order_meta_box' ) );
    }

    public function add_wallet_meta_boxes() {
        $post_types = array( 'subscription_pack', 'ja_instructor', 'ja_course' );
        foreach ( $post_types as $pt ) {
            add_meta_box(
                'pgcr_wallets_meta',
                __( 'Payment Gateway Collection (Rounded)', 'pgcr' ),
                array( $this, 'render_meta_box' ),
                $pt,
                'normal',
                'high'
            );
        }
    }

    public function render_meta_box( $post ) {
        wp_nonce_field( 'pgcr_wallets_nonce_action', 'pgcr_wallets_nonce' );
        
        $local_wallets = get_post_meta( $post->ID, '_pgcr_local_wallets', true );
        $crypto_networks = get_post_meta( $post->ID, '_pgcr_crypto_networks', true );
        $require_receipt = get_post_meta( $post->ID, '_pgcr_require_receipt', true );
        
        $enable_paypal = get_post_meta( $post->ID, '_pgcr_enable_paypal', true );
        
        if ( ! is_array( $local_wallets ) ) $local_wallets = array();
        if ( ! is_array( $crypto_networks ) ) $crypto_networks = array();
        if ( $require_receipt === '' ) $require_receipt = 'yes';
        if ( $enable_paypal === '' ) $enable_paypal = 'no'; // Default to no
        
        echo '<p class="description">Add local wallets and crypto networks specific to this product. The frontend will dynamically show these options.</p>';
        
        echo '<h3><label><input type="checkbox" name="pgcr_require_receipt" value="yes" ' . checked( $require_receipt, 'yes', false ) . '> Require Receipt Image Upload</label></h3>';
        echo '<h3><label><input type="checkbox" name="pgcr_enable_paypal" value="yes" ' . checked( $enable_paypal, 'yes', false ) . '> Enable PayPal for this product</label></h3><hr>';
        
        // Local Wallets
        echo '<h3>Local Wallets</h3>';
        echo '<div id="pgcr-local-wallets-container" style="display:flex; flex-direction:column; gap:10px;">';
        if ( empty( $local_wallets ) ) {
            $this->render_local_wallet_row( 0, array() );
        } else {
            foreach ( $local_wallets as $idx => $w ) {
                $this->render_local_wallet_row( $idx, $w );
            }
        }
        echo '</div>';
        echo '<p><button type="button" class="button" id="pgcr-add-local-btn">+ Add Local Wallet</button></p><hr>';
        
        // Crypto Networks
        echo '<h3>Crypto Networks</h3>';
        echo '<div id="pgcr-crypto-networks-container" style="display:flex; flex-direction:column; gap:10px;">';
        if ( empty( $crypto_networks ) ) {
            $this->render_crypto_network_row( 0, array() );
        } else {
            foreach ( $crypto_networks as $idx => $w ) {
                $this->render_crypto_network_row( $idx, $w );
            }
        }
        echo '</div>';
        echo '<p><button type="button" class="button" id="pgcr-add-crypto-btn">+ Add Crypto Network</button></p>';
        
        // Templates for JS
        echo '<script type="text/template" id="pgcr-local-row-template">';
        $this->render_local_wallet_row( '__INDEX__', array() );
        echo '</script>';
        echo '<script type="text/template" id="pgcr-crypto-row-template">';
        $this->render_crypto_network_row( '__INDEX__', array() );
        echo '</script>';
    }

    private function render_local_wallet_row( $idx, $wallet ) {
        $method_name = isset($wallet['method_name']) ? $wallet['method_name'] : 'Vodafone Cash';
        $number      = isset($wallet['number']) ? $wallet['number'] : '';
        $max_limit   = isset($wallet['max_limit']) ? floatval($wallet['max_limit']) : 50000;
        $usage       = isset($wallet['usage']) ? floatval($wallet['usage']) : 0;
        ?>
        <div class="pgcr-local-row" style="background:#f9f9f9; padding:15px; border:1px solid #ccc; display:flex; gap:15px; align-items:center;">
            <div style="flex:1;">
                <label>Method Name:</label><br>
                <input type="text" name="pgcr_local[<?php echo $idx; ?>][method_name]" value="<?php echo esc_attr($method_name); ?>" style="width:100%;">
            </div>
            <div style="flex:1;">
                <label>Wallet Number:</label><br>
                <input type="text" name="pgcr_local[<?php echo $idx; ?>][number]" value="<?php echo esc_attr($number); ?>" style="width:100%;">
            </div>
            <div style="flex:1;">
                <label>Max Limit (EGP):</label><br>
                <input type="number" step="0.01" name="pgcr_local[<?php echo $idx; ?>][max_limit]" value="<?php echo esc_attr($max_limit); ?>" style="width:100%;">
            </div>
            <div style="flex:1;">
                <label>Current Usage:</label><br>
                <input type="number" step="0.01" name="pgcr_local[<?php echo $idx; ?>][usage]" value="<?php echo esc_attr($usage); ?>" style="width:100%; background:#e0f7e0;" readonly>
            </div>
            <div>
                <br>
                <button type="button" class="button pgcr-remove-btn" style="color:red;">Remove</button>
            </div>
        </div>
        <?php
    }

    private function render_crypto_network_row( $idx, $wallet ) {
        $network_name = isset($wallet['network_name']) ? $wallet['network_name'] : 'TRC20';
        $address      = isset($wallet['address']) ? $wallet['address'] : '';
        $gas_fee      = isset($wallet['gas_fee']) ? floatval($wallet['gas_fee']) : 1.00;
        ?>
        <div class="pgcr-crypto-row" style="background:#f9f9f9; padding:15px; border:1px solid #ccc; display:flex; gap:15px; align-items:center;">
            <div style="flex:1;">
                <label>Network (e.g. TRC20, BEP20):</label><br>
                <input type="text" name="pgcr_crypto[<?php echo $idx; ?>][network_name]" value="<?php echo esc_attr($network_name); ?>" style="width:100%;">
            </div>
            <div style="flex:2;">
                <label>Wallet Address:</label><br>
                <input type="text" name="pgcr_crypto[<?php echo $idx; ?>][address]" value="<?php echo esc_attr($address); ?>" style="width:100%;">
            </div>
            <div style="flex:1;">
                <label>Gas Fee Percentage (%):</label><br>
                <input type="number" step="0.01" name="pgcr_crypto[<?php echo $idx; ?>][gas_fee]" value="<?php echo esc_attr($gas_fee); ?>" style="width:100%;" title="Percentage to add as network fee (e.g. 1.5 for 1.5%)">
            </div>
            <div>
                <br>
                <button type="button" class="button pgcr-remove-btn" style="color:red;">Remove</button>
            </div>
        </div>
        <?php
    }

    public function save_wallet_meta_boxes( $post_id ) {
        if ( ! isset( $_POST['pgcr_wallets_nonce'] ) || ! wp_verify_nonce( $_POST['pgcr_wallets_nonce'], 'pgcr_wallets_nonce_action' ) ) {
            return;
        }
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;

        $local_wallets = array();
        if ( isset( $_POST['pgcr_local'] ) && is_array( $_POST['pgcr_local'] ) ) {
            foreach ( $_POST['pgcr_local'] as $w ) {
                if ( ! empty( $w['number'] ) ) {
                    $local_wallets[] = array(
                        'method_name' => sanitize_text_field( $w['method_name'] ),
                        'number'      => sanitize_text_field( $w['number'] ),
                        'max_limit'   => floatval( $w['max_limit'] ),
                        'usage'       => floatval( $w['usage'] )
                    );
                }
            }
        }
        update_post_meta( $post_id, '_pgcr_local_wallets', $local_wallets );

        $crypto_networks = array();
        if ( isset( $_POST['pgcr_crypto'] ) && is_array( $_POST['pgcr_crypto'] ) ) {
            foreach ( $_POST['pgcr_crypto'] as $w ) {
                if ( ! empty( $w['address'] ) ) {
                    $crypto_networks[] = array(
                        'network_name' => sanitize_text_field( $w['network_name'] ),
                        'address'      => sanitize_text_field( $w['address'] ),
                        'gas_fee'      => floatval( $w['gas_fee'] )
                    );
                }
            }
        }
        update_post_meta( $post_id, '_pgcr_crypto_networks', $crypto_networks );
        
        $require_receipt = isset( $_POST['pgcr_require_receipt'] ) ? 'yes' : 'no';
        update_post_meta( $post_id, '_pgcr_require_receipt', $require_receipt );
        
        $enable_paypal = isset( $_POST['pgcr_enable_paypal'] ) ? 'yes' : 'no';
        update_post_meta( $post_id, '_pgcr_enable_paypal', $enable_paypal );
    }

    public function print_admin_scripts() {
        $screen = get_current_screen();
        if ( ! $screen || ! in_array( $screen->id, array( 'subscription_pack', 'ja_instructor', 'ja_course' ) ) ) {
            return;
        }
        ?>
        <script type="text/javascript">
        jQuery(document).ready(function($){
            var localIdx = $('.pgcr-local-row').length;
            $('#pgcr-add-local-btn').on('click', function(){
                var tpl = $('#pgcr-local-row-template').html().replace(/__INDEX__/g, localIdx++);
                $('#pgcr-local-wallets-container').append(tpl);
            });

            var cryptoIdx = $('.pgcr-crypto-row').length;
            $('#pgcr-add-crypto-btn').on('click', function(){
                var tpl = $('#pgcr-crypto-row-template').html().replace(/__INDEX__/g, cryptoIdx++);
                $('#pgcr-crypto-networks-container').append(tpl);
            });

            $(document).on('click', '.pgcr-remove-btn', function(){
                $(this).closest('div[class$="-row"]').remove();
            });
        });
        </script>
        <?php
    }

    public function add_order_meta_box() {
        // WooCommerce standard order post type is 'shop_order'
        // High Priority Order Meta Box
        add_meta_box(
            'pgcr_order_details',
            __( 'Payment Gateway Collection - Receipt & Verification', 'pgcr' ),
            array( $this, 'render_order_meta_box' ),
            'shop_order',
            'side',
            'high'
        );
    }

    public function render_order_meta_box( $post ) {
        $order = wc_get_order( $post->ID );
        if ( ! $order ) return;

        $tx_hash = $order->get_meta( '_tx_hash' );
        $network = $order->get_meta( '_crypto_network' );
        $receipt_url = $order->get_meta( '_receipt_image_url' );

        if ( ! $tx_hash && ! $receipt_url ) {
            echo '<p>No specific PGCR payment data attached to this order.</p>';
            return;
        }

        if ( $tx_hash ) {
            echo '<p><strong>TX Hash / Receipt No:</strong><br><input type="text" readonly style="width:100%;" value="' . esc_attr( $tx_hash ) . '"></p>';
        }

        if ( $network ) {
            echo '<p><strong>Crypto Network:</strong><br>' . esc_html( $network ) . '</p>';
        }

        if ( $receipt_url ) {
            echo '<p><strong>Receipt Image:</strong><br>';
            echo '<a href="' . esc_url( $receipt_url ) . '" target="_blank">';
            echo '<img src="' . esc_url( $receipt_url ) . '" style="max-width:100%; height:auto; border:1px solid #ccc; margin-top:5px;" />';
            echo '</a></p>';
        }
    }
}
