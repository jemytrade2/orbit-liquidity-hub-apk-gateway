<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Multi-Site APK Pairing QR & Heartbeat Admin Console
 * Developed by Orbit Software (https://orbitsoftware.xyz)
 */
if ( ! class_exists( 'LP_Universal_Pairing_Admin' ) ) {
    class LP_Universal_Pairing_Admin {

        public function __construct() {
            add_action( 'admin_menu', array( $this, 'register_menu' ), 30 );
            add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        }

        public function register_menu() {
            if ( ! class_exists( 'WooCommerce' ) ) {
                add_menu_page(
                    'Orbit Liquidity Hub',
                    'Orbit Liquidity Hub',
                    'manage_options',
                    'lp-crypto-logs',
                    array( $this, 'render_page' ),
                    'dashicons-smartphone',
                    56
                );
            }
            add_submenu_page(
                'lp-crypto-logs',
                'Multi-Site APK Pairing & Devices',
                'APK Pairing & Devices',
                'manage_options',
                'lp-apk-pairing',
                array( $this, 'render_page' )
            );
        }

        public function enqueue_assets( $hook ) {
            if ( strpos( (string) $hook, 'lp-apk-pairing' ) === false && strpos( (string) $hook, 'lp-crypto-logs' ) === false ) {
                return;
            }
            wp_enqueue_script( 'lp-qr-js', LP_CRYPTO_PLUGIN_URL . 'assets/js/lp-qr.js', array(), LP_CRYPTO_VERSION, true );
        }

        public function render_page() {
            if ( ! current_user_can( 'manage_options' ) ) return;

            if ( isset( $_POST['lp_rotate_secret'] ) && check_admin_referer( 'lp_apk_pair_nonce' ) ) {
                $new_key = 'lp_uni_' . wp_generate_password( 28, false, false );
                update_option( 'lp_universal_sms_secret', $new_key );
                $wc = get_option( 'woocommerce_lp_ewallet_settings', array() );
                if ( is_array( $wc ) ) {
                    $wc['sms_sync_token'] = $new_key;
                    update_option( 'woocommerce_lp_ewallet_settings', $wc );
                }
                echo '<div class="notice notice-success"><p>✅ Rotated APK Secret Key cleanly.</p></div>';
            }

            global $wpdb;
            LP_Crypto_DB::create_tables();
            $secret = LP_EWallet_SMS_Handler::get_universal_secret();
            $pairing = array(
                'hub_type'   => 'orbit_liquidity_gateway',
                'site_name'  => get_bloginfo( 'name' ) ?: parse_url( home_url(), PHP_URL_HOST ),
                'engine'     => class_exists( 'WooCommerce' ) ? 'WOOCOMMERCE' : 'CUSTOM',
                'base_url'   => untrailingslashit( rest_url( 'lp-crypto/v1' ) ),
                'secret_key' => $secret,
            );
            $pairing_json = wp_json_encode( $pairing, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            $devices = $wpdb->get_results( 'SELECT * FROM ' . LP_Crypto_DB::get_devices_table_name() . ' ORDER BY last_heartbeat_at DESC LIMIT 25', ARRAY_A ) ?: array();
            ?>
            <div class="wrap">
                <h1>📱 Orbit Liquidity Hub — Multi-Site Android APK Pairing</h1>
                <p>Scan the QR code below inside <strong>Orbit Liquidity Hub v2.0.0 APK</strong> to link this website alongside MedCore and unlimited WooCommerce stores with automatic Cross-Site Claim Lock.</p>

                <div style="display:flex;gap:24px;flex-wrap:wrap;background:#fff;border:1px solid #dcdcde;padding:24px;border-radius:12px;margin-top:16px;">
                    <div>
                        <div id="lp-pairing-qr-box" style="padding:10px;border:1px solid #e2e8f0;border-radius:10px;background:#fff;display:inline-block;"></div>
                    </div>
                    <div style="flex:1;min-width:280px;">
                        <h3>Connection Endpoint &amp; Secret Key</h3>
                        <p><strong>Webhook Root:</strong> <code><?php echo esc_html( $pairing['base_url'] ); ?></code></p>
                        <p><strong>Secret Key (X-LP-SMS-Key):</strong> <code><?php echo esc_html( $secret ); ?></code></p>
                        <p><strong>Pairing JSON (Copy &amp; Paste into App):</strong></p>
                        <textarea readonly rows="4" style="width:100%;font-family:monospace;font-size:12px;"><?php echo esc_textarea( $pairing_json ); ?></textarea>
                        <form method="post" style="margin-top:12px;">
                            <?php wp_nonce_field( 'lp_apk_pair_nonce' ); ?>
                            <button type="submit" name="lp_rotate_secret" value="1" class="button button-secondary" onclick="return confirm('Rotate key? Paired phones must re-scan.');">🔄 Rotate Secret Key</button>
                        </form>
                    </div>
                </div>

                <h2 style="margin-top:28px;">Connected Android Gateway Devices (Live Heartbeat)</h2>
                <table class="widefat striped">
                    <thead>
                        <tr><th>Device</th><th>Battery</th><th>Network</th><th>SIM / Carriers</th><th>Forwarded</th><th>Last Heartbeat (UTC)</th></tr>
                    </thead>
                    <tbody>
                        <?php if ( empty( $devices ) ) : ?>
                            <tr><td colspan="6">No Android device heartbeats recorded yet. Pair a phone using the QR code above.</td></tr>
                        <?php else : foreach ( $devices as $d ) : ?>
                            <tr>
                                <td><strong><?php echo esc_html( $d['device_name'] ); ?></strong><br><code><?php echo esc_html( $d['device_id'] ); ?></code></td>
                                <td><?php echo intval( $d['battery_pct'] ); ?>%</td>
                                <td><?php echo esc_html( $d['network_type'] ); ?></td>
                                <td><?php echo esc_html( $d['sim_info'] ); ?></td>
                                <td><?php echo intval( $d['total_forwarded'] ); ?></td>
                                <td><?php echo esc_html( $d['last_heartbeat_at'] ); ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>

                <p style="margin-top:24px;font-size:13px;color:#475569;">
                    Developed by <a href="https://orbitsoftware.xyz" target="_blank" rel="noopener noreferrer"><strong>Orbit Software (https://orbitsoftware.xyz)</strong></a>
                </p>

                <script>
                (function(){
                    var box = document.getElementById('lp-pairing-qr-box');
                    if (box && window.MedCoreQR && typeof window.MedCoreQR.toSvg === 'function') {
                        box.innerHTML = window.MedCoreQR.toSvg(<?php echo wp_json_encode( $pairing_json ); ?>, 200);
                    }
                })();
                </script>
            </div>
            <?php
        }
    }
}
