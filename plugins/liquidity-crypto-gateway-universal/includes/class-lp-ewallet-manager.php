<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * LP E-Wallet Manager
 * Handles saving, retrieving, and displaying Egyptian electronic wallet & bank methods.
 */
if ( ! class_exists( 'LP_EWallet_Manager' ) ) {
    class LP_EWallet_Manager {

        /**
         * Option key used to store all local payment methods.
         */
        const OPTION_KEY = 'lp_ewallet_methods';

        /**
         * Option key used to store all crypto wallet methods.
         */
        const CRYPTO_OPTION_KEY = 'lp_crypto_methods';

        /**
         * Get all saved payment methods.
         * @return array
         */
        public static function get_methods() {
            $methods = get_option( self::OPTION_KEY, array() );
            if ( ! is_array( $methods ) ) {
                return array();
            }
            return $methods;
        }

        /**
         * Get only enabled payment methods.
         * @return array
         */
        public static function get_enabled_methods() {
            $all = self::get_methods();
            return array_filter( $all, function( $m ) {
                return ! empty( $m['enabled'] );
            });
        }

        /**
         * Save all payment methods (called from admin settings save).
         * @param array $methods
         */
        public static function save_methods( $methods ) {
            update_option( self::OPTION_KEY, $methods );
        }

        /**
         * Get all saved crypto methods.
         * @return array
         */
        public static function get_crypto_methods() {
            $methods = get_option( self::CRYPTO_OPTION_KEY, array() );
            if ( ! is_array( $methods ) ) {
                return array();
            }
            return $methods;
        }

        /**
         * Get only enabled crypto methods.
         * @return array
         */
        public static function get_enabled_crypto_methods() {
            $all = self::get_crypto_methods();
            return array_filter( $all, function( $m ) {
                return ! empty( $m['enabled'] );
            });
        }

        /**
         * Save all crypto methods (called from admin settings save).
         * @param array $methods
         */
        public static function save_crypto_methods( $methods ) {
            update_option( self::CRYPTO_OPTION_KEY, $methods );
        }

        /**
         * Get a single method by its index.
         * @param int $index
         * @return array|null
         */
        public static function get_method_by_index( $index ) {
            $methods = self::get_methods();
            return isset( $methods[ $index ] ) ? $methods[ $index ] : null;
        }

        /**
         * Upload an image for a payment method and return its attachment ID.
         * @param array $file  $_FILES['...'] entry
         * @return int|WP_Error  Attachment ID or error
         */
        public static function upload_method_image( $file ) {
            require_once( ABSPATH . 'wp-admin/includes/image.php' );
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
            require_once( ABSPATH . 'wp-admin/includes/media.php' );

            $attachment_id = media_handle_sideload( $file, 0 );
            return $attachment_id;
        }

        /**
         * Get the predefined method type presets (label, icon suggestion, etc.)
         * @return array
         */
        public static function get_presets() {
            return array(
                'vodafone_cash'   => array( 'label' => 'Vodafone Cash / فودافون كاش',   'color' => '#e2001a' ),
                'etisalat_cash'   => array( 'label' => 'Etisalat Cash / اتصالات كاش',  'color' => '#00a650' ),
                'orange_cash'     => array( 'label' => 'Orange Cash / اورانج كاش',      'color' => '#ff6600' ),
                'instapay'        => array( 'label' => 'InstaPay / انستابلي',            'color' => '#1a1f71' ),
                'fawry'           => array( 'label' => 'Fawry / فوري',                   'color' => '#f7b731' ),
                'we_pay'          => array( 'label' => 'WE Pay / وي باي',               'color' => '#8b1a8b' ),
                'bank_transfer'   => array( 'label' => 'Bank Transfer / تحويل بنكي',    'color' => '#1a3c6e' ),
                'custom'          => array( 'label' => 'Custom / مخصص',                  'color' => '#555555' ),
            );
        }
    }
}
