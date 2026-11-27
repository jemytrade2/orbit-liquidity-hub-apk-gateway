<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Liquidity Universal Database Handler
 * Manages TX Hash anti-replay, SMS/Notification logs, Cross-Site Claim Locks, and APK Heartbeats.
 */
if ( ! class_exists( 'LP_Crypto_DB' ) ) {
    class LP_Crypto_DB {

        public static function get_table_name() {
            global $wpdb;
            return $wpdb->prefix . 'lp_crypto_logs';
        }

        public static function get_ewallet_table_name() {
            global $wpdb;
            return $wpdb->prefix . 'lp_ewallet_sms_logs';
        }

        public static function get_devices_table_name() {
            global $wpdb;
            return $wpdb->prefix . 'lp_apk_devices';
        }

        public static function create_tables() {
            global $wpdb;
            $charset_collate = $wpdb->get_charset_collate();

            $crypto_table = self::get_table_name();
            $sql1 = "CREATE TABLE $crypto_table (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                order_id bigint(20) NOT NULL,
                tx_hash varchar(255) NOT NULL,
                expected_amount decimal(18,8) NOT NULL,
                received_amount decimal(18,8) NOT NULL,
                network varchar(50) NOT NULL,
                status varchar(50) NOT NULL,
                block_timestamp datetime DEFAULT NULL,
                sender_wallet varchar(255) DEFAULT '',
                contract_address varchar(255) DEFAULT '',
                block_number bigint(20) DEFAULT 0,
                created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY tx_hash (tx_hash)
            ) $charset_collate;";

            $ewallet_table = self::get_ewallet_table_name();
            $sql2 = "CREATE TABLE $ewallet_table (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                sender varchar(100) NOT NULL,
                message text NOT NULL,
                amount decimal(10,2) NOT NULL,
                ref_number varchar(100) NOT NULL,
                sender_number varchar(100) DEFAULT '',
                smart_code varchar(32) DEFAULT '',
                message_hash varchar(64) DEFAULT '',
                claimed_site varchar(190) DEFAULT '',
                status varchar(50) NOT NULL,
                order_id bigint(20) DEFAULT 0,
                instructor_id bigint(20) DEFAULT 0,
                created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
                PRIMARY KEY  (id),
                KEY idx_ref_number (ref_number),
                KEY idx_message_hash (message_hash)
            ) $charset_collate;";

            $dev_table = self::get_devices_table_name();
            $sql3 = "CREATE TABLE $dev_table (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                device_id varchar(96) NOT NULL,
                device_name varchar(160) DEFAULT '',
                battery_pct int DEFAULT 100,
                network_type varchar(48) DEFAULT '',
                sim_info varchar(190) DEFAULT '',
                app_version varchar(32) DEFAULT '2.0.0',
                total_forwarded int DEFAULT 0,
                last_heartbeat_at datetime NOT NULL,
                status varchar(24) DEFAULT 'ONLINE',
                PRIMARY KEY  (id),
                UNIQUE KEY uniq_device_id (device_id)
            ) $charset_collate;";

            require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
            dbDelta( $sql1 );
            dbDelta( $sql2 );
            dbDelta( $sql3 );
        }

        public static function tx_hash_exists( $tx_hash ) {
            global $wpdb;
            $table_name = self::get_table_name();
            $result = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table_name WHERE tx_hash = %s", $tx_hash ) );
            return ( $result > 0 );
        }

        public static function log_transaction( $order_id, $tx_hash, $expected_amount, $received_amount, $network, $status, $advanced_data = array() ) {
            global $wpdb;
            $table_name = self::get_table_name();

            $block_timestamp  = isset($advanced_data['block_timestamp']) ? $advanced_data['block_timestamp'] : null;
            $sender_wallet    = isset($advanced_data['sender_wallet']) ? $advanced_data['sender_wallet'] : '';
            $contract_address = isset($advanced_data['contract_address']) ? $advanced_data['contract_address'] : '';
            $block_number     = isset($advanced_data['block_number']) ? intval($advanced_data['block_number']) : 0;

            $wpdb->insert(
                $table_name,
                array(
                    'order_id'         => $order_id,
                    'tx_hash'          => $tx_hash,
                    'expected_amount'  => $expected_amount,
                    'received_amount'  => $received_amount,
                    'network'          => $network,
                    'status'           => $status,
                    'block_timestamp'  => $block_timestamp,
                    'sender_wallet'    => $sender_wallet,
                    'contract_address' => $contract_address,
                    'block_number'     => $block_number,
                    'created_at'       => current_time( 'mysql' )
                ),
                array( '%d', '%s', '%f', '%f', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
            );
        }

        public static function log_ewallet_sms( $sender, $message, $amount, $ref_number, $sender_number, $status, $order_id = 0, $instructor_id = 0, $smart_code = '', $message_hash = '' ) {
            global $wpdb;
            $table_name = self::get_ewallet_table_name();

            $wpdb->insert(
                $table_name,
                array(
                    'sender'        => $sender,
                    'message'       => $message,
                    'amount'        => $amount,
                    'ref_number'    => $ref_number,
                    'sender_number' => $sender_number,
                    'smart_code'    => $smart_code,
                    'message_hash'  => $message_hash,
                    'status'        => $status,
                    'order_id'      => $order_id,
                    'instructor_id' => $instructor_id,
                    'created_at'    => current_time( 'mysql' )
                ),
                array( '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
            );
            return $wpdb->insert_id;
        }

        public static function ref_number_exists( $ref_number ) {
            global $wpdb;
            $table_name = self::get_ewallet_table_name();
            $result = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table_name WHERE ref_number = %s AND ref_number != ''", $ref_number ) );
            return ( $result > 0 );
        }

        public static function identical_sms_exists( $message, $message_hash = '' ) {
            global $wpdb;
            $table_name = self::get_ewallet_table_name();
            if ( ! empty( $message_hash ) ) {
                $r2 = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table_name WHERE message_hash = %s", $message_hash ) );
                if ( $r2 > 0 ) return true;
            }
            $result = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table_name WHERE message = %s", $message ) );
            return ( $result > 0 );
        }

        public static function mark_claimed_elsewhere( $ref_number, $message_hash, $claimed_site ) {
            global $wpdb;
            $table_name = self::get_ewallet_table_name();
            $updated = false;
            if ( ! empty( $message_hash ) ) {
                $res = $wpdb->query( $wpdb->prepare(
                    "UPDATE $table_name SET status = 'claimed_elsewhere', claimed_site = %s WHERE message_hash = %s AND status != 'matched'",
                    $claimed_site, $message_hash
                ) );
                if ( $res ) $updated = true;
            }
            if ( ! empty( $ref_number ) ) {
                $res2 = $wpdb->query( $wpdb->prepare(
                    "UPDATE $table_name SET status = 'claimed_elsewhere', claimed_site = %s WHERE ref_number = %s AND status != 'matched'",
                    $claimed_site, $ref_number
                ) );
                if ( $res2 ) $updated = true;
            }
            if ( ! $updated ) {
                $wpdb->insert(
                    $table_name,
                    array(
                        'sender'       => 'CLAIM_LOCK',
                        'message'      => 'Claimed on ' . $claimed_site,
                        'amount'       => 0,
                        'ref_number'   => $ref_number,
                        'message_hash' => $message_hash,
                        'claimed_site' => $claimed_site,
                        'status'       => 'claimed_elsewhere',
                        'created_at'   => current_time( 'mysql' )
                    ),
                    array( '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%s' )
                );
            }
        }

        public static function upsert_apk_device( array $data ) {
            global $wpdb;
            $table = self::get_devices_table_name();
            $dev_id = sanitize_text_field( (string) ( $data['device_id'] ?? 'android-default' ) );
            $now = gmdate( 'Y-m-d H:i:s' );
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE device_id = %s LIMIT 1", $dev_id ) );
            $row = array(
                'device_name'       => sanitize_text_field( (string) ( $data['device_name'] ?? 'Android Gateway' ) ),
                'battery_pct'       => max( 0, min( 100, intval( $data['battery_pct'] ?? 100 ) ) ),
                'network_type'      => sanitize_text_field( (string) ( $data['network_type'] ?? 'wifi' ) ),
                'sim_info'          => sanitize_text_field( (string) ( $data['sim_info'] ?? '' ) ),
                'app_version'       => sanitize_text_field( (string) ( $data['app_version'] ?? '2.0.0' ) ),
                'total_forwarded'   => max( 0, intval( $data['total_forwarded'] ?? 0 ) ),
                'last_heartbeat_at' => $now,
                'status'            => 'ONLINE',
            );
            if ( $exists ) {
                $wpdb->update( $table, $row, array( 'id' => intval( $exists ) ) );
            } else {
                $row['device_id'] = $dev_id;
                $wpdb->insert( $table, $row );
            }
        }
    }
}
