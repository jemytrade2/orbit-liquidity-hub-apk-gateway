<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * REST API Endpoints for Liquidity Print Crypto Gateway
 * Handles the actual verification of the TX Hash submitted by the customer.
 */
if ( ! class_exists( 'LP_Crypto_API' ) ) {
    class LP_Crypto_API {
        private static $instance = null;

        public static function get_instance() {
            if ( null === self::$instance ) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        private function __construct() {
            add_action( 'rest_api_init', array( $this, 'register_routes' ) );
        }

        /**
         * Register the /wp-json/lp-crypto/v1/verify endpoint.
         */
        public function register_routes() {
            register_rest_route( 'lp-crypto/v1', '/verify', array(
                'methods'  => 'POST',
                'callback' => array( $this, 'verify_payment' ),
                'permission_callback' => function() { return true; }, // Validation inside the method
            ) );
        }

        /**
         * The core logic for verifying the TX hash against the blockchain.
         */
        public function verify_payment( $request ) {
            try {
                // 1. Basic validation
                $order_id = intval( $request->get_param( 'order_id' ) );
                $tx_hash  = sanitize_text_field( $request->get_param( 'tx_hash' ) );
                $network  = sanitize_text_field( $request->get_param( 'network' ) ); 
                
                if ( empty( $order_id ) || empty( $tx_hash ) || empty( $network ) ) {
                    return new WP_Error( 'invalid_data', 'Missing required fields.', array( 'status' => 400 ) );
                }

                $order = wc_get_order( $order_id );
                if ( ! $order ) {
                    return new WP_Error( 'invalid_order', 'Order not found.', array( 'status' => 404 ) );
                }

                // 2. Prevent Double Spend / Replay Attacks
                if ( LP_Crypto_DB::tx_hash_exists( $tx_hash ) ) {
                    return new WP_Error( 'tx_used', 'This Transaction Hash has already been used for another order.', array( 'status' => 400 ) );
                }

                // 3. Load Gateway Settings
                $gateways = WC()->payment_gateways->payment_gateways();
                if ( ! isset( $gateways['liquidity_crypto'] ) ) {
                    return new WP_Error( 'gateway_disabled', 'Crypto Gateway is disabled.', array( 'status' => 500 ) );
                }
                $settings = $gateways['liquidity_crypto'];

                $exchange_rate          = isset( $settings->settings['usd_exchange_rate'] ) ? (float) $settings->settings['usd_exchange_rate'] : 1.0;
                if ( $exchange_rate <= 0 ) {
                    $exchange_rate = 1.0;
                }
                $expected_amount        = (float) $order->get_total() / $exchange_rate;
                $tolerance              = isset( $settings->settings['tolerance'] ) ? (float) $settings->settings['tolerance'] : 0.0;
                $expected_wallet        = '';
                
                // 3.5 Sandbox Mode Check
                $sandbox_enabled = isset($settings->settings['sandbox_enabled']) ? $settings->settings['sandbox_enabled'] : 'no';
                $sandbox_tx_hash = isset($settings->settings['sandbox_tx_hash']) ? $settings->settings['sandbox_tx_hash'] : '';
                
                if ( $sandbox_enabled === 'yes' && $tx_hash === $sandbox_tx_hash ) {
                    // Bypass Blockchain Check & log as successful Sandbox transaction
                    LP_Crypto_DB::log_transaction( $order_id, $tx_hash, $expected_amount, $expected_amount, $network, 'success_sandbox' );
                    
                    $order->add_order_note( sprintf( 'SANDBOX: Crypto Payment Verified! Fake Test TX Hash used: %s', $tx_hash ) );
                    $order->payment_complete( $tx_hash );

                    $auto_complete_time = isset($settings->settings['auto_complete_time']) ? (int) $settings->settings['auto_complete_time'] : 0;
                    if ( $auto_complete_time > 0 ) {
                        wp_schedule_single_event( time() + ( $auto_complete_time * 60 ), 'lp_crypto_auto_complete_order', array( $order_id ) );
                        $order->add_order_note( sprintf( 'Order scheduled to auto-complete in %d minutes.', $auto_complete_time ) );
                    }

                    return rest_ensure_response( array(
                        'success'  => true,
                        'message'  => 'Sandbox Payment verified successfully! Redirecting...',
                        'redirect' => $order->get_checkout_order_received_url()
                    ) );
                }
                
                // 4. Determine Network & Target Wallet
                $api_key = '';
                $expected_wallet = '';

                if ( $network === 'trc20' ) {
                    $expected_wallet = isset($settings->settings['wallet_trc20']) ? trim($settings->settings['wallet_trc20']) : '';
                    $api_key         = isset($settings->settings['api_trongrid']) ? trim($settings->settings['api_trongrid']) : '';
                } elseif ( $network === 'bep20' ) {
                    $expected_wallet = isset($settings->settings['wallet_bep20']) ? trim($settings->settings['wallet_bep20']) : '';
                    $api_key         = isset($settings->settings['api_bscscan']) ? trim($settings->settings['api_bscscan']) : '';
                } else {
                    return new WP_Error( 'unsupported_network', 'Network verification not yet supported.', array( 'status' => 400 ) );
                }

                $items = $order->get_items();
                $product_id = 0;
                foreach ( $items as $item ) {
                    $product_id = $item->get_product_id();
                    break;
                }

                if ( $product_id ) {
                    $payment_receiver = get_post_meta( $product_id, '_payment_receiver', true );
                    if ( empty( $payment_receiver ) ) $payment_receiver = 'instructor';

                    $target_instructor_id = 0;
                    if ( $payment_receiver === 'instructor' ) {
                        $instructor_id = get_post_meta( $product_id, 'jemy_instructor_id', true );
                        if ( ! $instructor_id ) $instructor_id = get_post_meta( $product_id, 'ja_product_instructor_id', true );
                        
                        if ( ! $instructor_id ) {
                            $wc_product_id = get_post_meta( $product_id, 'pack_wc_product_id', true );
                            if ( empty( $wc_product_id ) ) $wc_product_id = get_post_meta( $product_id, 'jemy_woo_product_id', true );
                            if ( ! empty( $wc_product_id ) ) $instructor_id = get_post_meta( $wc_product_id, 'ja_product_instructor_id', true );
                        }
                        if ( $instructor_id ) $target_instructor_id = (int) $instructor_id;
                    } elseif ( $payment_receiver === 'custom_instructor' ) {
                        $custom_id = get_post_meta( $product_id, '_payment_receiver_instructor_id', true );
                        if ( $custom_id ) $target_instructor_id = (int) $custom_id;
                    }

                    $all_crypto = LP_EWallet_Manager::get_enabled_crypto_methods();
                    foreach ( $all_crypto as $net ) {
                        $m_inst = isset($net['assigned_instructor']) ? (int) $net['assigned_instructor'] : 0;
                        if ( $m_inst === $target_instructor_id ) {
                            if ( strtolower($net['network']) === strtolower($network) || (strtolower($network) === 'bep20' && strtolower($net['network']) === 'bep20') || (strtolower($network) === 'trc20' && strtolower($net['network']) === 'trc20') ) {
                                $expected_wallet = trim($net['address']);
                                break;
                            }
                        }
                    }
                }

                if ( $network === 'trc20' ) {
                    $result = $this->query_trongrid( $tx_hash, $api_key, $expected_wallet );
                } elseif ( $network === 'bep20' ) {
                    $result = $this->query_bscscan( $tx_hash, $api_key, $expected_wallet );
                }

                // 5. Check API Query Results
                if ( is_wp_error( $result ) ) {
                    return $result;
                }
                
                if ( ! is_array( $result ) || ! isset( $result['amount'] ) || ! isset( $result['to'] ) || ! isset( $result['status'] ) ) {
                    return new WP_Error( 'invalid_api_response', 'Invalid response from blockchain network API.', array( 'status' => 500 ) );
                }

                $received_amount = $result['amount'];
                $received_wallet = $result['to'];
                $status          = $result['status'];
                $block_timestamp = isset( $result['block_timestamp'] ) ? $result['block_timestamp'] : null;

                // Build advanced data array for database logging
                $advanced_data = array(
                    'block_timestamp'  => $block_timestamp,
                    'sender_wallet'    => isset( $result['sender_wallet'] ) ? $result['sender_wallet'] : '',
                    'contract_address' => isset( $result['contract_address'] ) ? $result['contract_address'] : '',
                    'block_number'     => isset( $result['block_number'] ) ? $result['block_number'] : 0,
                );

                // 5.5 TX Age / Expiration Validation
                $expiration_mode = isset($settings->settings['expiration_mode']) ? $settings->settings['expiration_mode'] : 'disabled';
                
                if ( $status === 'SUCCESS' && $block_timestamp && $expiration_mode !== 'disabled' ) {
                    $is_expired = false;
                    $tx_time    = strtotime( $block_timestamp );
                    
                    if ( $expiration_mode === 'absolute_date' ) {
                        $start_date_str = isset($settings->settings['expiration_start_date']) ? $settings->settings['expiration_start_date'] : '';
                        $start_time     = strtotime( $start_date_str );
                        if ( $start_time && $tx_time < $start_time ) {
                            $is_expired = true;
                        }
                    } elseif ( $expiration_mode === 'rolling_window' ) {
                        $limit = isset($settings->settings['max_tx_age_limit']) ? (int) $settings->settings['max_tx_age_limit'] : 24;
                        $unit  = isset($settings->settings['max_tx_age_unit']) ? $settings->settings['max_tx_age_unit'] : 'hours';
                        
                        $cutoff_time = strtotime( "-{$limit} {$unit}" );
                        if ( $tx_time < $cutoff_time ) {
                            $is_expired = true;
                        }
                    }

                    if ( $is_expired ) {
                        $order->add_order_note( sprintf( 'Blocked: Attempted to use an expired transaction (TX Hash: %s, Block Date: %s).', $tx_hash, $block_timestamp ) );
                        LP_Crypto_DB::log_transaction( $order_id, $tx_hash, $expected_amount, $received_amount, $network, 'failed_expired', $advanced_data );
                        return new WP_Error( 'tx_expired', 'This transaction is too old and has expired. Please make a new transfer.', array( 'status' => 400 ) );
                    }
                }

                // Log the attempt regardless of success/fail based on the API response structure
                // If it reaches here, the TX exists.
                
                if ( $status !== 'SUCCESS' ) {
                    return new WP_Error( 'tx_pending', 'Transaction is pending or failed. Wait for network confirmation.', array( 'status' => 400 ) );
                }

                // 6. Validation Checks
                $norm_received = $this->normalize_address($received_wallet);
                $norm_expected = $this->normalize_address($expected_wallet);

                if ( empty($norm_received) || $norm_received !== $norm_expected ) {
                    LP_Crypto_DB::log_transaction( $order_id, $tx_hash, $expected_amount, $received_amount, $network, 'failed_wrong_wallet', $advanced_data );
                    return new WP_Error( 'wrong_wallet', 'The transaction was sent to a different wallet address, not ours. (Expected: '.esc_html($expected_wallet).', Found: '.esc_html($received_wallet).')', array( 'status' => 400 ) );
                }

                // 7. Amount Check with Tolerance
                $difference = $expected_amount - $received_amount;
                
                if ( $difference > $tolerance ) {
                    // Unacceptable underpayment
                    $order->update_status( 'on-hold', sprintf( 'Insufficient crypto funds received. Expected: %s, Received: %s. TX: %s', $expected_amount, $received_amount, $tx_hash ) );
                    LP_Crypto_DB::log_transaction( $order_id, $tx_hash, $expected_amount, $received_amount, $network, 'failed_underpaid', $advanced_data );
                    return new WP_Error( 'underpaid', 'The amount received is less than the order total (beyond the allowed tolerance margin).', array( 'status' => 400 ) );
                }

                // 8. Success!
                LP_Crypto_DB::log_transaction( $order_id, $tx_hash, $expected_amount, $received_amount, $network, 'success', $advanced_data );
                
                $order->add_order_note( sprintf( 'Crypto Payment Verified! Received %s %s on wallet %s. TX: %s', $received_amount, strtoupper($network), $received_wallet, $tx_hash ) );
                $order->payment_complete( $tx_hash );

                $auto_complete_time = isset($settings->settings['auto_complete_time']) ? (int) $settings->settings['auto_complete_time'] : 0;
                if ( $auto_complete_time > 0 ) {
                    wp_schedule_single_event( time() + ( $auto_complete_time * 60 ), 'lp_crypto_auto_complete_order', array( $order_id ) );
                    $order->add_order_note( sprintf( 'Order scheduled to auto-complete in %d minutes.', $auto_complete_time ) );
                }

                return rest_ensure_response( array(
                    'success'  => true,
                    'message'  => 'Payment verified successfully! Redirecting...',
                    'redirect' => $order->get_checkout_order_received_url()
                ) );
            } catch ( Exception $e ) {
                error_log( 'Liquidity Crypto Gateway Error: ' . $e->getMessage() );
                return new WP_Error( 'system_error', 'System Error: We could not process the transaction verification. Please try again.', array( 'status' => 500 ) );
            }
        }

        /**
         * Normalizes a cryptocurrency address to its 40-character hex payload for comparison.
         */
        private function normalize_address( $address ) {
            $address = trim( $address );
            if ( empty( $address ) ) return '';

            // EVM Hex format (starts with 0x)
            if ( stripos( $address, '0x' ) === 0 ) {
                return strtolower( substr( $address, 2 ) );
            }

            // Tron Hex format (starts with 41 and is 42 chars long)
            if ( strlen( $address ) === 42 && stripos( $address, '41' ) === 0 ) {
                return strtolower( substr( $address, 2 ) );
            }

            // Base58 format (Tron base58 starts with T)
            if ( strpos( $address, 'T' ) === 0 && function_exists('bcadd') ) {
                $hex = $this->base58_to_hex( $address );
                if ( strlen( $hex ) >= 42 && stripos( $hex, '41' ) === 0 ) {
                    return strtolower( substr( $hex, 2, 40 ) );
                }
            }

            // Fallback
            return strtolower( $address );
        }

        /**
         * Decodes Base58 to Hex string
         */
        private function base58_to_hex( $base58 ) {
            $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
            $base = '58';
            $decoded = '0';
            $multi = '1';
            for ($i = strlen($base58) - 1; $i >= 0; $i--) {
                $decoded = bcadd((string)$decoded, bcmul((string)$multi, (string)strpos($alphabet, $base58[$i])));
                $multi = bcmul((string)$multi, $base);
            }
            $hex = '';
            while (bccomp((string)$decoded, '0') > 0) {
                $rem = bcmod((string)$decoded, '256');
                $hex = str_pad(dechex((int)$rem), 2, '0', STR_PAD_LEFT) . $hex;
                $decoded = bcdiv((string)$decoded, '256', 0);
            }
            return $hex;
        }

        /**
         * Query TronGrid for USDT TRC20 transfer data.
         */
        private function query_trongrid( $tx_hash, $api_key, $expected_wallet = '' ) {
            // Tron USDT Contract: TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t
            $url = "https://api.trongrid.io/v1/transactions/" . $tx_hash . "/events";
            
            $args = array(
                'timeout' => 15,
                'headers' => array(
                    'Accept' => 'application/json'
                )
            );
            
            if ( ! empty( $api_key ) ) {
                $args['headers']['TRON-PRO-API-KEY'] = $api_key;
            }

            $response = wp_remote_get( $url, $args );
            if ( is_wp_error( $response ) ) {
                return new WP_Error( 'api_error', 'Could not connect to TRON network.', array( 'status' => 500 ) );
            }

            $body = wp_remote_retrieve_body( $response );
            $data = json_decode( $body, true );

            if ( empty( $data ) || ! is_array( $data ) || empty( $data['data'] ) || ! is_array( $data['data'] ) ) {
                return new WP_Error( 'tx_not_found', 'Transaction not found or not confirmed yet on TRON.', array( 'status' => 400 ) );
            }

            $events = $data['data'];
            $target_event = null;

            // Loop through all events to find the specific transfer to our wallet (e.g. ignoring network sweeps)
            foreach ( $events as $ev ) {
                // Ensure it's a Transfer event and the contract is USDT
                if ( isset( $ev['event_name'] ) && $ev['event_name'] === 'Transfer' ) {
                    if ( isset( $ev['contract_address'] ) && strtolower(trim($ev['contract_address'])) === 'tr7nhqjekqxgtci8q8zy4pl8otszgjlj6t' ) {
                        $to = isset($ev['result']['to']) ? $ev['result']['to'] : '';
                        if ( !empty($expected_wallet) && $this->normalize_address($to) === $this->normalize_address($expected_wallet) ) {
                            $target_event = $ev;
                            break;
                        }
                    }
                }
            }

            // Fallback to first valid USDT transfer if an exact wallet match isn't found
            if ( ! $target_event ) {
                foreach ( $events as $ev ) {
                    if ( isset( $ev['event_name'] ) && $ev['event_name'] === 'Transfer' ) {
                        if ( isset( $ev['contract_address'] ) && strtolower(trim($ev['contract_address'])) === 'tr7nhqjekqxgtci8q8zy4pl8otszgjlj6t' ) {
                            $target_event = $ev;
                            break;
                        }
                    }
                }
            }

            // If still absolutely nothing, error out
            if ( ! $target_event ) {
                 return new WP_Error( 'invalid_contract', 'This transaction does not contain a USDT TRC20 transfer.', array( 'status' => 400 ) );
            }

            $event = $target_event;

            // amount is usually in 6 decimals for USDT TRC20
            $amount = isset( $event['result']['value'] ) ? (float) $event['result']['value'] / 1000000 : 0;
            
            // The 'to' address comes back encoded, we assume Base58 check or hex. 
            $to_address = isset( $event['result']['to'] ) ? $event['result']['to'] : '';
            $from_address = isset( $event['result']['from'] ) ? $event['result']['from'] : '';
            
            // Extract advanced data
            $block_timestamp_ms = isset( $event['block_timestamp'] ) ? (int) $event['block_timestamp'] : 0;
            $block_timestamp = $block_timestamp_ms > 0 ? date( 'Y-m-d H:i:s', $block_timestamp_ms / 1000 ) : null;
            $contract_address = isset( $event['contract_address'] ) ? $event['contract_address'] : '';
            $block_number = isset( $event['block_number'] ) ? (int) $event['block_number'] : 0;

            return array(
                'amount'           => $amount,
                'to'               => $to_address,
                'status'           => 'SUCCESS', // If event is emitted, it's successful in TRON.
                'block_timestamp'  => $block_timestamp,
                'sender_wallet'    => $from_address,
                'contract_address' => $contract_address,
                'block_number'     => $block_number
            );
        }

        /**
         * Query BscScan for USDT BEP20 transfer data.
         */
        private function query_bscscan( $tx_hash, $api_key, $expected_wallet = '' ) {
            // Use BSC public RPC instead of BscScan to avoid API Key limits and V1 proxy deprecation
            $url = "https://bsc-dataseed.binance.org/";
            
            $payload = json_encode(array(
                'jsonrpc' => '2.0',
                'method'  => 'eth_getTransactionReceipt',
                'params'  => array( $tx_hash ),
                'id'      => 1
            ));

            $args = array(
                'timeout' => 15,
                'headers' => array('Content-Type' => 'application/json'),
                'body'    => $payload
            );

            $response = wp_remote_post( $url, $args );
            if ( is_wp_error( $response ) ) {
                return new WP_Error( 'api_error', 'Could not connect to BSC network.', array( 'status' => 500 ) );
            }

            $body = wp_remote_retrieve_body( $response );
            $data = json_decode( $body, true );

            if ( empty( $data ) || ! is_array( $data ) || empty( $data['result'] ) ) {
                return new WP_Error( 'tx_not_found', 'Transaction not found on BSC. Waiting for block confirmation.', array( 'status' => 400 ) );
            }

            $receipt = $data['result'];
            $receipt_status = isset($receipt['status']) ? (string) $receipt['status'] : '';
            
            if ( $receipt_status !== '0x1' && $receipt_status !== '1' ) {
                return array( 'amount' => 0, 'to' => '', 'status' => 'FAILED' );
            }

            if ( empty( $receipt['logs'] ) || ! is_array( $receipt['logs'] ) ) {
                return new WP_Error( 'invalid_tx', 'No token transfer logs found in this transaction.', array( 'status' => 400 ) );
            }

            // BSC USDT Contract: 0x55d398326f99059ff775485246999027b3197955
            // Find the Transfer log. Topic[0] is Transfer event signature. Topic[1] is From, Topic[2] is To. Data is amount.
            $transfer_topic = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
            $found_log      = null;

            foreach ( $receipt['logs'] as $log ) {
                if ( is_array( $log ) && isset( $log['address'] ) && strtolower( trim($log['address']) ) === '0x55d398326f99059ff775485246999027b3197955' ) {
                    if ( isset( $log['topics'][0] ) && strtolower( trim($log['topics'][0]) ) === $transfer_topic ) {
                        
                        $temp_to_hex = isset( $log['topics'][2] ) ? $log['topics'][2] : '';
                        $temp_to_address = '';
                        if ( !empty($temp_to_hex) ) {
                            $temp_to_address = strlen( $temp_to_hex ) >= 26 ? '0x' . substr( $temp_to_hex, 26 ) : $temp_to_hex;
                        }

                        if ( !empty($expected_wallet) && $this->normalize_address($temp_to_address) === $this->normalize_address($expected_wallet) ) {
                            $found_log = $log;
                            break;
                        }

                        if ( ! $found_log ) {
                            $found_log = $log; // Fallback to first if strict match fails
                        }
                    }
                }
            }

            if ( ! $found_log ) {
                return new WP_Error( 'invalid_contract', 'This transaction does not contain a USDT BEP20 transfer.', array( 'status' => 400 ) );
            }

            // Decode 'to' address (Topic 2). It's padded with zeros.
            $to_hex = isset( $found_log['topics'][2] ) ? $found_log['topics'][2] : '';
            $to_address = '';
            if ( !empty($to_hex) ) {
                $to_address = strlen( $to_hex ) >= 26 ? '0x' . substr( $to_hex, 26 ) : $to_hex;
            }

            // Extract sender (Topic 1)
            $from_hex = isset( $found_log['topics'][1] ) ? $found_log['topics'][1] : '';
            $from_address = '';
            if ( !empty($from_hex) ) {
                $from_address = strlen( $from_hex ) >= 26 ? '0x' . substr( $from_hex, 26 ) : $from_hex;
            }

            // Decode amount from Data. It's hex. USDT BEP20 has 18 decimals.
            $hex_amount = isset( $found_log['data'] ) ? $found_log['data'] : '0x0';
            $amount_wei = hexdec( $hex_amount );
            // BIGNUM math would be better in PHP but floats work for small amounts < $1M
            $amount = (float) $amount_wei / 1000000000000000000;

            // Extract advanced block info
            $block_number_hex = isset( $receipt['blockNumber'] ) ? $receipt['blockNumber'] : '0x0';
            $block_number = hexdec( $block_number_hex );
            $contract_address = isset( $found_log['address'] ) ? $found_log['address'] : '';
            
            // We must query eth_getBlockByNumber to get the true timestamp.
            $block_timestamp = null;
            if ( $block_number > 0 ) {
                $block_payload = json_encode(array(
                    'jsonrpc' => '2.0',
                    'method'  => 'eth_getBlockByNumber',
                    'params'  => array( $block_number_hex, false ),
                    'id'      => 2
                ));
                $block_args = array(
                    'timeout' => 10,
                    'headers' => array('Content-Type' => 'application/json'),
                    'body'    => $block_payload
                );
                
                $block_response = wp_remote_post( $url, $block_args );
                if ( ! is_wp_error( $block_response ) ) {
                    $block_body = wp_remote_retrieve_body( $block_response );
                    $block_data = json_decode( $block_body, true );
                    if ( isset( $block_data['result']['timestamp'] ) ) {
                        $timestamp_hex = $block_data['result']['timestamp'];
                        $timestamp_sec = hexdec( $timestamp_hex );
                        $block_timestamp = date( 'Y-m-d H:i:s', $timestamp_sec );
                    }
                }
            }

            return array(
                'amount'           => $amount,
                'to'               => $to_address,
                'status'           => 'SUCCESS',
                'block_timestamp'  => $block_timestamp,
                'sender_wallet'    => $from_address,
                'contract_address' => $contract_address,
                'block_number'     => $block_number
            );
        }

    }
}
// Removed instantiation to be handled properly by the main gateway class or gateway init
