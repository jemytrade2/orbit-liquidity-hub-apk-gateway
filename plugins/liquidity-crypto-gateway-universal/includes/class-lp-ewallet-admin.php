<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * LP E-Wallet Admin Settings Page
 * Provides a full admin UI with repeater fields for managing payment methods.
 */
if ( ! class_exists( 'LP_EWallet_Admin' ) ) {
    class LP_EWallet_Admin {

        public function __construct() {
            add_action( 'admin_menu',         array( $this, 'register_submenu' ) );
            add_action( 'admin_init',         array( $this, 'handle_save' ) );
            add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
            add_action( 'wp_ajax_lp_delete_ewallet_image', array( $this, 'ajax_delete_image' ) );
        }

        public function register_submenu() {
            add_submenu_page(
                'lp-crypto-logs',
                __( 'E-Wallet Methods / المحافظ الإلكترونية', 'lp-crypto' ),
                __( 'E-Wallet Methods', 'lp-crypto' ),
                'manage_woocommerce',
                'lp-ewallet-settings',
                array( $this, 'render_settings_page' )
            );
        }

        public function enqueue_admin_assets( $hook ) {
            if ( strpos( $hook, 'lp-ewallet-settings' ) === false ) {
                return;
            }
            wp_enqueue_media();
            wp_enqueue_style( 'lp-ewallet-admin-css', LP_CRYPTO_PLUGIN_URL . 'assets/css/ewallet-admin.css', array(), LP_CRYPTO_VERSION );
            wp_enqueue_script( 'lp-ewallet-admin-js', LP_CRYPTO_PLUGIN_URL . 'assets/js/ewallet-admin.js', array('jquery', 'media-upload', 'thickbox'), LP_CRYPTO_VERSION, true );
            wp_localize_script( 'lp-ewallet-admin-js', 'LP_EWallet_Admin', array(
                'ajax_url'  => admin_url( 'admin-ajax.php' ),
                'nonce'     => wp_create_nonce( 'lp_ewallet_nonce' ),
                'presets'   => LP_EWallet_Manager::get_presets(),
                'upload_title' => __( 'Select or Upload Payment Method Image', 'lp-crypto' ),
                'upload_btn'   => __( 'Use this image', 'lp-crypto' ),
            ));
        }

        public function handle_save() {
            if ( ! isset( $_POST['lp_ewallet_save_nonce'] ) ) return;
            if ( ! check_admin_referer( 'lp_ewallet_save', 'lp_ewallet_save_nonce' ) ) return;
            if ( ! current_user_can( 'manage_woocommerce' ) ) return;

            $raw_methods = isset( $_POST['lp_methods'] ) ? $_POST['lp_methods'] : array();
            $sanitized   = array();

            foreach ( $raw_methods as $idx => $m ) {
                $entry = array(
                    'enabled'           => ! empty( $m['enabled'] ) ? 1 : 0,
                    'type'              => sanitize_text_field( isset($m['type']) ? $m['type'] : 'custom' ),
                    'assigned_instructor'=> absint( isset($m['assigned_instructor']) ? $m['assigned_instructor'] : 0 ),
                    'label'             => sanitize_text_field( isset($m['label']) ? $m['label'] : '' ),
                    'label_ar'          => sanitize_text_field( isset($m['label_ar']) ? $m['label_ar'] : '' ),
                    'account_number'    => sanitize_text_field( isset($m['account_number']) ? $m['account_number'] : '' ),
                    'account_name'      => sanitize_text_field( isset($m['account_name']) ? $m['account_name'] : '' ),
                    'extra_info'        => sanitize_textarea_field( isset($m['extra_info']) ? $m['extra_info'] : '' ),
                    'image_id'          => absint( isset($m['image_id']) ? $m['image_id'] : 0 ),
                    'color'             => sanitize_hex_color( isset($m['color']) ? $m['color'] : '#555555' ),
                    'require_screenshot'=> ! empty( $m['require_screenshot'] ) ? 1 : 0,
                    'require_ref'       => ! empty( $m['require_ref'] ) ? 1 : 0,
                    'usage'             => isset( $m['usage'] ) ? floatval($m['usage']) : 0,
                    'max_limit'         => isset( $m['max_limit'] ) ? floatval($m['max_limit']) : 0,
                );

                // Only include non-empty methods
                if ( ! empty( $entry['label'] ) || ! empty( $entry['account_number'] ) ) {
                    $sanitized[] = $entry;
                }
            }

            LP_EWallet_Manager::save_methods( $sanitized );

            $raw_crypto_methods = isset( $_POST['lp_crypto_methods'] ) ? $_POST['lp_crypto_methods'] : array();
            $crypto_sanitized   = array();
            foreach ( $raw_crypto_methods as $idx => $m ) {
                $entry = array(
                    'enabled'             => ! empty( $m['enabled'] ) ? 1 : 0,
                    'network'             => sanitize_text_field( isset($m['network']) ? $m['network'] : 'TRC20' ),
                    'assigned_instructor' => absint( isset($m['assigned_instructor']) ? $m['assigned_instructor'] : 0 ),
                    'address'             => sanitize_text_field( isset($m['address']) ? $m['address'] : '' ),
                    'gas_fee'             => floatval( isset($m['gas_fee']) ? $m['gas_fee'] : 0 ),
                );
                if ( ! empty( $entry['address'] ) ) {
                    $crypto_sanitized[] = $entry;
                }
            }
            LP_EWallet_Manager::save_crypto_methods( $crypto_sanitized );

            wp_redirect( add_query_arg( array( 'page' => 'lp-ewallet-settings', 'saved' => '1' ), admin_url('admin.php') ) );
            exit;
        }

        public function ajax_delete_image() {
            check_ajax_referer( 'lp_ewallet_nonce', 'nonce' );
            if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error();
            $attachment_id = absint( $_POST['attachment_id'] );
            if ( $attachment_id ) {
                wp_delete_attachment( $attachment_id, true );
            }
            wp_send_json_success();
        }

        public function render_settings_page() {
            $methods = LP_EWallet_Manager::get_methods();
            $crypto_methods = LP_EWallet_Manager::get_crypto_methods();
            $presets = LP_EWallet_Manager::get_presets();
            $instructors = get_posts(array('post_type' => 'ja_instructor', 'numberposts' => -1, 'post_status' => 'publish'));
            ?>
            <div class="wrap lp-ewallet-wrap">
                <h1>
                    <span class="dashicons dashicons-money-alt" style="font-size:28px;height:28px;vertical-align:middle;margin-right:8px;"></span>
                    <?php _e( 'E-Wallet & Bank Payment Methods', 'lp-crypto' ); ?>
                </h1>
                <p class="description">
                    <?php _e('Add your electronic wallet numbers, bank accounts, and other local payment methods. Customers will see these options at checkout.', 'lp-crypto'); ?>
                </p>

                <?php if ( isset($_GET['saved']) && $_GET['saved'] === '1' ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php _e('✅ Payment methods saved successfully!', 'lp-crypto'); ?></p></div>
                <?php endif; ?>

                <form method="post" action="" id="lp-ewallet-form" enctype="multipart/form-data">
                    <?php wp_nonce_field( 'lp_ewallet_save', 'lp_ewallet_save_nonce' ); ?>

                    <div id="lp-methods-container">
                        <?php
                        if ( ! empty( $methods ) ) {
                            foreach ( $methods as $idx => $method ) {
                                $this->render_method_row( $idx, $method, $presets );
                            }
                        }
                        ?>
                    </div>

                    <div class="lp-actions-bar">
                        <button type="button" id="lp-add-method" class="button button-secondary button-hero">
                            <span class="dashicons dashicons-plus-alt"></span>
                            <?php _e('Add New Payment Method', 'lp-crypto'); ?>
                        </button>
                    </div>

                    <!-- Hidden Template Row (cloned by JS) -->
                    <script type="text/html" id="lp-method-template">
                        <?php $this->render_method_row( '__INDEX__', array(), $presets, $instructors, true ); ?>
                    </script>

                    <hr style="margin: 40px 0;">

                    <h2>
                        <span class="dashicons dashicons-money-alt" style="font-size:24px;height:24px;vertical-align:middle;margin-right:8px;color:#f7931a;"></span>
                        <?php _e( 'Crypto Wallets (USDT/BTC)', 'lp-crypto' ); ?>
                    </h2>
                    <p class="description">
                        <?php _e('Add specific crypto wallets (like USDT TRC20, BEP20) for global usage or assigned to a specific instructor.', 'lp-crypto'); ?>
                    </p>

                    <div id="lp-crypto-methods-container">
                        <?php
                        if ( ! empty( $crypto_methods ) ) {
                            foreach ( $crypto_methods as $idx => $method ) {
                                $this->render_crypto_method_row( $idx, $method, $instructors );
                            }
                        }
                        ?>
                    </div>

                    <div class="lp-actions-bar" style="margin-top:20px; display:flex; justify-content:space-between;">
                        <button type="button" id="lp-add-crypto-method" class="button button-secondary button-hero">
                            <span class="dashicons dashicons-plus-alt"></span>
                            <?php _e('Add Crypto Wallet', 'lp-crypto'); ?>
                        </button>
                        
                        <button type="submit" class="button button-primary button-hero">
                            <span class="dashicons dashicons-saved"></span>
                            <?php _e('Save All Settings', 'lp-crypto'); ?>
                        </button>
                    </div>

                    <script type="text/html" id="lp-crypto-method-template">
                        <?php $this->render_crypto_method_row( '__INDEX__', array(), $instructors, true ); ?>
                    </script>

                </form>
            </div>
            
            <script>
            jQuery(document).ready(function($) {
                var methodIndex = <?php echo count($methods); ?>;
                var cryptoIndex = <?php echo count($crypto_methods); ?>;
                
                $('#lp-add-method').on('click', function() {
                    var tmpl = $('#lp-method-template').html();
                    tmpl = tmpl.replace(/__INDEX__/g, methodIndex);
                    $('#lp-methods-container').append(tmpl);
                    methodIndex++;
                });

                $('#lp-add-crypto-method').on('click', function() {
                    var tmpl = $('#lp-crypto-method-template').html();
                    tmpl = tmpl.replace(/__INDEX__/g, cryptoIndex);
                    $('#lp-crypto-methods-container').append(tmpl);
                    cryptoIndex++;
                });

                $(document).on('click', '.lp-remove-crypto-method', function() {
                    if ( confirm('Are you sure you want to remove this crypto wallet?') ) {
                        $(this).closest('.lp-method-row').remove();
                    }
                });
            });
            </script>
            <?php
        }

        private function render_method_row( $idx, $method = array(), $presets = array(), $instructors = array(), $is_template = false ) {
            $enabled         = ! empty( $method['enabled'] ) ? 1 : 0;
            $type            = isset( $method['type'] ) ? $method['type'] : 'vodafone_cash';
            $label           = isset( $method['label'] ) ? $method['label'] : '';
            $label_ar        = isset( $method['label_ar'] ) ? $method['label_ar'] : '';
            $account_number  = isset( $method['account_number'] ) ? $method['account_number'] : '';
            $account_name    = isset( $method['account_name'] ) ? $method['account_name'] : '';
            $extra_info      = isset( $method['extra_info'] ) ? $method['extra_info'] : '';
            $image_id        = isset( $method['image_id'] ) ? intval( $method['image_id'] ) : 0;
            $color           = isset( $method['color'] ) ? $method['color'] : '#555555';
            $require_screenshot = ! empty( $method['require_screenshot'] ) ? 1 : 0;
            $require_ref     = ! empty( $method['require_ref'] ) ? 1 : 0;

            $image_url = $image_id ? wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';

            // Determine display name from preset
            $preset_label = isset( $presets[ $type ] ) ? $presets[ $type ]['label'] : '';
            $display_title = $label ?: ( $preset_label ?: __('New Method', 'lp-crypto') );
            ?>
            <div class="lp-method-row" data-index="<?php echo esc_attr($idx); ?>">
                <div class="lp-method-header">
                    <div class="lp-method-handle dashicons dashicons-menu"></div>
                    <div class="lp-method-color-dot" style="background:<?php echo esc_attr($color); ?>"></div>
                    <h3 class="lp-method-title"><?php echo esc_html($display_title); ?></h3>
                    <div class="lp-method-controls">
                        <label class="lp-toggle-switch" title="<?php _e('Enable/Disable this method', 'lp-crypto'); ?>">
                            <input type="checkbox" name="lp_methods[<?php echo $idx; ?>][enabled]" value="1" <?php checked( $enabled, 1 ); ?>>
                            <span class="lp-toggle-slider"></span>
                        </label>
                        <button type="button" class="lp-collapse-btn button-link" title="<?php _e('Expand/Collapse', 'lp-crypto'); ?>">
                            <span class="dashicons dashicons-arrow-down-alt2"></span>
                        </button>
                        <button type="button" class="lp-remove-method button-link" title="<?php _e('Remove this method', 'lp-crypto'); ?>">
                            <span class="dashicons dashicons-trash" style="color:#c00;"></span>
                        </button>
                    </div>
                </div>

                <div class="lp-method-body">
                    <div class="lp-method-grid">

                        <!-- Left Column: Image + Color -->
                        <div class="lp-method-col-left">
                            <div class="lp-image-uploader">
                                <div class="lp-image-preview" id="lp-preview-<?php echo $idx; ?>">
                                    <?php if ( $image_url ) : ?>
                                        <img src="<?php echo esc_url($image_url); ?>" alt="" />
                                    <?php else : ?>
                                        <span class="dashicons dashicons-format-image"></span>
                                        <p><?php _e('No image', 'lp-crypto'); ?></p>
                                    <?php endif; ?>
                                </div>
                                <input type="hidden" name="lp_methods[<?php echo $idx; ?>][image_id]" value="<?php echo $image_id; ?>" class="lp-image-id-field" />
                                <div class="lp-image-buttons">
                                    <button type="button" class="button lp-upload-image-btn"><?php _e('Upload Image', 'lp-crypto'); ?></button>
                                    <?php if ( $image_id ) : ?>
                                    <button type="button" class="button lp-remove-image-btn" data-attachment-id="<?php echo $image_id; ?>"><?php _e('Remove', 'lp-crypto'); ?></button>
                                    <?php else : ?>
                                    <button type="button" class="button lp-remove-image-btn" style="display:none;" data-attachment-id="0"><?php _e('Remove', 'lp-crypto'); ?></button>
                                    <?php endif; ?>
                                </div>
                                <p class="description"><?php _e('Upload logo/QR code image for this method.', 'lp-crypto'); ?></p>
                            </div>

                            <div class="lp-field-group">
                                <label><?php _e('Accent Color', 'lp-crypto'); ?></label>
                                <input type="color" name="lp_methods[<?php echo $idx; ?>][color]" value="<?php echo esc_attr($color); ?>" class="lp-color-field" />
                            </div>
                        </div>

                        <!-- Right Column: Fields -->
                        <div class="lp-method-col-right">
                            <div class="lp-field-row-2col">
                                <div class="lp-field-group">
                                    <label><?php _e('Method Type', 'lp-crypto'); ?> <span class="required">*</span></label>
                                    <select name="lp_methods[<?php echo $idx; ?>][type]" class="lp-type-select">
                                        <?php foreach ( $presets as $key => $preset ) : ?>
                                        <option value="<?php echo esc_attr($key); ?>" <?php selected($type, $key); ?>><?php echo esc_html($preset['label']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="lp-field-group">
                                    <label><?php _e('Assigned To (Global or Instructor)', 'lp-crypto'); ?></label>
                                    <select name="lp_methods[<?php echo $idx; ?>][assigned_instructor]" class="lp-type-select">
                                        <option value="0"><?php _e('Global (All Cart Items)', 'lp-crypto'); ?></option>
                                        <?php 
                                        $assigned_instructor = isset($method['assigned_instructor']) ? absint($method['assigned_instructor']) : 0;
                                        foreach ( $instructors as $inst ) {
                                            $selected = selected($assigned_instructor, $inst->ID, false);
                                            echo '<option value="' . esc_attr($inst->ID) . '" ' . $selected . '>' . esc_html($inst->post_title) . '</option>';
                                        }
                                        ?>
                                    </select>
                                </div>
                            </div>

                            <div class="lp-field-row-2col">
                                <div class="lp-field-group">
                                    <label><?php _e('Display Name (English)', 'lp-crypto'); ?> <span class="required">*</span></label>
                                    <input type="text" name="lp_methods[<?php echo $idx; ?>][label]" value="<?php echo esc_attr($label); ?>" class="widefat lp-label-field" placeholder="e.g. Vodafone Cash" />
                                </div>
                                <div class="lp-field-group">
                                    <label><?php _e('Display Name (Arabic)', 'lp-crypto'); ?></label>
                                    <input type="text" name="lp_methods[<?php echo $idx; ?>][label_ar]" value="<?php echo esc_attr($label_ar); ?>" class="widefat" placeholder="مثال: فودافون كاش" dir="rtl" />
                                </div>
                            </div>

                            <div class="lp-field-row-2col">
                                <div class="lp-field-group">
                                    <label><?php _e('Account Number / Wallet Number', 'lp-crypto'); ?> <span class="required">*</span></label>
                                    <input type="text" name="lp_methods[<?php echo $idx; ?>][account_number]" value="<?php echo esc_attr($account_number); ?>" class="widefat" placeholder="e.g. 01012345678" />
                                </div>
                                <div class="lp-field-group">
                                    <label><?php _e('Account Holder Name', 'lp-crypto'); ?></label>
                                    <input type="text" name="lp_methods[<?php echo $idx; ?>][account_name]" value="<?php echo esc_attr($account_name); ?>" class="widefat" placeholder="e.g. Ahmed Mohamed" />
                                </div>
                            </div>
                            
                            <div class="lp-field-row-2col">
                                <div class="lp-field-group">
                                    <label><?php _e('Max Limit (EGP) - 0 for unlimited', 'lp-crypto'); ?></label>
                                    <?php $max_limit = isset($method['max_limit']) ? floatval($method['max_limit']) : 0; ?>
                                    <input type="number" step="0.01" name="lp_methods[<?php echo $idx; ?>][max_limit]" value="<?php echo esc_attr($max_limit); ?>" class="widefat" />
                                </div>
                                <div class="lp-field-group">
                                    <label><?php _e('Current Usage (EGP)', 'lp-crypto'); ?></label>
                                    <?php $usage = isset($method['usage']) ? floatval($method['usage']) : 0; ?>
                                    <input type="number" step="0.01" name="lp_methods[<?php echo $idx; ?>][usage]" value="<?php echo esc_attr($usage); ?>" class="widefat" style="background:#e0f7e0;" />
                                </div>
                            </div>

                            <div class="lp-field-row-2col">
                                <div class="lp-field-group">
                                    <label><?php _e('Account Holder Name', 'lp-crypto'); ?></label>
                                    <input type="text" name="lp_methods[<?php echo $idx; ?>][account_name]" value="<?php echo esc_attr($account_name); ?>" class="widefat" placeholder="e.g. Ahmed Mohamed" />
                                </div>
                                <div class="lp-field-group">
                                    <label><?php _e('Extra Instructions', 'lp-crypto'); ?></label>
                                    <textarea name="lp_methods[<?php echo $idx; ?>][extra_info]" class="widefat" rows="2" placeholder="<?php _e('Any extra info (bank name, IBAN, branch, etc.)', 'lp-crypto'); ?>"><?php echo esc_textarea($extra_info); ?></textarea>
                                </div>
                            </div>

                            <div class="lp-field-row-checkboxes">
                                <label class="lp-checkbox-label">
                                    <input type="checkbox" name="lp_methods[<?php echo $idx; ?>][require_ref]" value="1" <?php checked($require_ref, 1); ?> />
                                    <?php _e('Require Transaction Reference Number from customer', 'lp-crypto'); ?>
                                </label>
                                <label class="lp-checkbox-label">
                                    <input type="checkbox" name="lp_methods[<?php echo $idx; ?>][require_screenshot]" value="1" <?php checked($require_screenshot, 1); ?> />
                                    <?php _e('Require Payment Screenshot from customer', 'lp-crypto'); ?>
                                </label>
                            </div>
                        </div>

                    </div><!-- .lp-method-grid -->
                </div><!-- .lp-method-body -->
            </div><!-- .lp-method-row -->
            <?php
        }
        private function render_crypto_method_row( $idx, $method = array(), $instructors = array(), $is_template = false ) {
            $enabled             = ! empty( $method['enabled'] ) ? 1 : 0;
            $network             = isset( $method['network'] ) ? $method['network'] : 'TRC20';
            $assigned_instructor = isset( $method['assigned_instructor'] ) ? intval( $method['assigned_instructor'] ) : 0;
            $address             = isset( $method['address'] ) ? $method['address'] : '';
            $gas_fee             = isset( $method['gas_fee'] ) ? floatval( $method['gas_fee'] ) : 0;
            
            $networks = array(
                'TRC20' => 'USDT (TRC20)',
                'BEP20' => 'USDT (BEP20)',
                'BTC'   => 'Bitcoin (BTC)',
                'ETH'   => 'Ethereum (ERC20)'
            );
            $display_title = $address ? (isset($networks[$network]) ? $networks[$network] : $network) : 'New Crypto Wallet';
            ?>
            <div class="lp-method-row" data-index="<?php echo esc_attr($idx); ?>" style="border-left: 4px solid #f7931a;">
                <div class="lp-method-header">
                    <div class="lp-method-handle dashicons dashicons-menu"></div>
                    <div class="lp-method-color-dot" style="background:#f7931a;"></div>
                    <h3 class="lp-method-title"><?php echo esc_html($display_title); ?></h3>
                    <div class="lp-method-controls">
                        <label class="lp-toggle-switch" title="<?php _e('Enable/Disable this method', 'lp-crypto'); ?>">
                            <input type="checkbox" name="lp_crypto_methods[<?php echo $idx; ?>][enabled]" value="1" <?php checked( $enabled, 1 ); ?>>
                            <span class="lp-toggle-slider"></span>
                        </label>
                        <button type="button" class="lp-collapse-btn button-link" title="<?php _e('Expand/Collapse', 'lp-crypto'); ?>">
                            <span class="dashicons dashicons-arrow-down-alt2"></span>
                        </button>
                        <button type="button" class="lp-remove-crypto-method button-link" title="<?php _e('Remove this method', 'lp-crypto'); ?>">
                            <span class="dashicons dashicons-trash" style="color:#c00;"></span>
                        </button>
                    </div>
                </div>

                <div class="lp-method-body">
                    <div class="lp-method-grid">
                        <div class="lp-method-col-right" style="flex: 1 1 100%;">
                            <div class="lp-field-row-2col">
                                <div class="lp-field-group">
                                    <label><?php _e('Network', 'lp-crypto'); ?> <span class="required">*</span></label>
                                    <select name="lp_crypto_methods[<?php echo $idx; ?>][network]" class="widefat">
                                        <?php foreach ( $networks as $key => $lbl ) : ?>
                                        <option value="<?php echo esc_attr($key); ?>" <?php selected($network, $key); ?>><?php echo esc_html($lbl); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="lp-field-group">
                                    <label><?php _e('Assigned To (Global or Instructor)', 'lp-crypto'); ?></label>
                                    <select name="lp_crypto_methods[<?php echo $idx; ?>][assigned_instructor]" class="widefat">
                                        <option value="0"><?php _e('Global (All Cart Items)', 'lp-crypto'); ?></option>
                                        <?php 
                                        foreach ( $instructors as $inst ) {
                                            $selected = selected($assigned_instructor, $inst->ID, false);
                                            echo '<option value="' . esc_attr($inst->ID) . '" ' . $selected . '>' . esc_html($inst->post_title) . '</option>';
                                        }
                                        ?>
                                    </select>
                                </div>
                            </div>
                            
                            <div class="lp-field-row-2col">
                                <div class="lp-field-group">
                                    <label><?php _e('Extra Gas Fee (%)', 'lp-crypto'); ?></label>
                                    <input type="number" step="0.01" name="lp_crypto_methods[<?php echo $idx; ?>][gas_fee]" value="<?php echo esc_attr($gas_fee); ?>" class="widefat" placeholder="e.g. 2 for 2%" />
                                </div>
                            </div>

                            <div class="lp-field-row">
                                <div class="lp-field-group" style="width:100%;">
                                    <label><?php _e('Wallet Address', 'lp-crypto'); ?> <span class="required">*</span></label>
                                    <textarea name="lp_crypto_methods[<?php echo $idx; ?>][address]" class="widefat" rows="2" placeholder="e.g. TX... or 0x..." style="font-family:monospace; font-size:16px;"><?php echo esc_textarea($address); ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <?php
        }
    }
}
