<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Admin interface for viewing Crypto TX Logs
 */
if ( ! class_exists( 'LP_Crypto_Admin' ) ) {
    class LP_Crypto_Admin {

        public function __construct() {
            add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
        }

        public function register_menu_page() {
            add_menu_page(
                __( 'Crypto Logs', 'lp-crypto' ),
                __( 'Crypto Logs', 'lp-crypto' ),
                'manage_woocommerce',
                'lp-crypto-logs',
                array( $this, 'render_logs_page' ),
                'dashicons-chart-pie',
                56
            );
        }

        public function render_logs_page() {
            global $wpdb;
            $table_name = $wpdb->prefix . 'lp_crypto_logs';

            // Check if table exists (in case activation hook failed)
            if ( $wpdb->get_var( "SHOW TABLES LIKE '$table_name'" ) != $table_name ) {
                echo '<div class="wrap"><h1>Crypto Logs</h1><p>Database table missing. Please deactivate and reactivate the plugin to create the logs table.</p></div>';
                return;
            }

            // Handle Delete Actions
            if ( isset( $_POST['lp_crypto_delete_action'] ) && check_admin_referer( 'lp_crypto_delete_hashes' ) ) {
                $action = sanitize_text_field( $_POST['lp_crypto_delete_action'] );
                if ( $action === 'delete_all' ) {
                    $wpdb->query( "TRUNCATE TABLE $table_name" );
                    echo '<div class="notice notice-success is-dismissible"><p>All hashes deleted successfully.</p></div>';
                } elseif ( $action === 'delete_trc20' ) {
                    $wpdb->delete( $table_name, array( 'network' => 'trc20' ) );
                    echo '<div class="notice notice-success is-dismissible"><p>All TRC20 hashes deleted successfully.</p></div>';
                } elseif ( $action === 'delete_bep20' ) {
                    $wpdb->delete( $table_name, array( 'network' => 'bep20' ) );
                    echo '<div class="notice notice-success is-dismissible"><p>All BEP20 hashes deleted successfully.</p></div>';
                }
            }

            // Fetch logs
            $logs = $wpdb->get_results( "SELECT * FROM $table_name ORDER BY created_at DESC LIMIT 100" );

            echo '<div class="wrap">';
            echo '<h1 class="wp-heading-inline">Liquidity Print Crypto Transactions</h1>';
            echo '<p>View the last 100 payment attempts verified by the blockchain (TronGrid / BscScan).</p>';

            // Add Delete Buttons Form
            echo '<form method="post" style="margin-bottom: 20px;">';
            wp_nonce_field( 'lp_crypto_delete_hashes' );
            echo '<button type="submit" name="lp_crypto_delete_action" value="delete_all" class="button button-secondary" onclick="return confirm(\'Are you sure you want to delete ALL transaction hashes? This cannot be undone.\');" style="margin-right: 10px; color: #a00; border-color: #a00;">Delete ALL Hashes</button>';
            echo '<button type="submit" name="lp_crypto_delete_action" value="delete_trc20" class="button button-secondary" onclick="return confirm(\'Are you sure you want to delete TRC20 hashes?\');" style="margin-right: 10px;">Delete TRC20 Hashes</button>';
            echo '<button type="submit" name="lp_crypto_delete_action" value="delete_bep20" class="button button-secondary" onclick="return confirm(\'Are you sure you want to delete BEP20 hashes?\');">Delete BEP20 Hashes</button>';
            echo '</form>';

            echo '<table class="wp-list-table widefat fixed striped table-view-list">';
            echo '<thead><tr>';
            echo '<th>ID</th>';
            echo '<th>Order ID</th>';
            echo '<th>Network</th>';
            echo '<th>Status</th>';
            echo '<th>Amount</th>';
            echo '<th>Sender Wallet</th>';
            echo '<th>TX Hash</th>';
            echo '<th>Block Time & Date</th>';
            echo '</tr></thead>';
            echo '<tbody>';

            if ( empty( $logs ) ) {
                echo '<tr><td colspan="8">No transactions logged yet.</td></tr>';
            } else {
                foreach ( $logs as $log ) {
                    $status_color = 'inherit';
                    if ( $log->status === 'success' ) $status_color = 'green';
                    if ( strpos( $log->status, 'failed' ) !== false ) $status_color = 'red';

                    echo '<tr>';
                    echo '<td>' . esc_html( $log->id ) . '</td>';
                    echo '<td><a href="' . admin_url('post.php?post=' . absint( $log->order_id ) . '&action=edit') . '">#' . esc_html( $log->order_id ) . '</a></td>';
                    echo '<td>' . esc_html( strtoupper($log->network) ) . '</td>';
                    echo '<td style="color:' . $status_color . '; font-weight:bold;">' . esc_html( $log->status ) . '</td>';
                    
                    // Amount Column (expected vs received)
                    echo '<td>';
                    if ( floatval($log->expected_amount) === floatval($log->received_amount) ) {
                        echo '$' . esc_html( number_format($log->expected_amount, 2) );
                    } else {
                        echo '<span style="color:red" title="Expected: $'.esc_html($log->expected_amount).'">$' . esc_html( number_format($log->received_amount, 2) ) . '</span>';
                    }
                    echo '</td>';

                    // Sender Wallet Column
                    echo '<td>';
                    if ( !empty($log->sender_wallet) ) {
                        echo '<code title="' . esc_attr($log->sender_wallet) . '" style="display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' . esc_html( $log->sender_wallet ) . '</code>';
                    } else {
                        echo '<span style="color:#aaa;">-</span>';
                    }
                    echo '</td>';

                    // TX Hash Column
                    echo '<td><code title="' . esc_attr($log->tx_hash) . '" style="display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' . esc_html( $log->tx_hash ) . '</code></td>';
                    
                    // Dates Column (Blockchain Time / System Insert Time)
                    echo '<td>';
                    if ( !empty($log->block_timestamp) && $log->block_timestamp !== '0000-00-00 00:00:00') {
                        echo '<strong>Block:</strong> ' . esc_html( $log->block_timestamp ) . '<br/>';
                    }
                    echo '<span style="font-size:11px; color:#777;">Checked: ' . esc_html( $log->created_at ) . '</span>';
                    echo '</td>';

                    echo '</tr>';
                }
            }

            echo '</tbody></table></div>';
        }
    }
}
