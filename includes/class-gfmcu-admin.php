<?php
/**
 * Admin settings page — Forms > MailChimp Unsubscriber.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GFMCU_Admin {

    /**
     * @var GFMCU_Admin|null Singleton instance.
     */
    private static $instance = null;

    /**
     * @var string The parent menu slug (Gravity Forms).
     */
    private $parent_slug = 'gf_edit_forms';

    /**
     * @var string This page's menu slug.
     */
    private $menu_slug = 'gfmcu-settings';

    /**
     * Get the singleton instance.
     *
     * @return GFMCU_Admin
     */
    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor — register hooks.
     */
    private function __construct() {
        add_action( 'admin_menu', array( $this, 'add_menu_page' ), 20 );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'wp_ajax_gfmcu_save_all', array( $this, 'ajax_save_all' ) );
        add_action( 'wp_ajax_gfmcu_get_lists', array( $this, 'ajax_get_lists' ) );
        add_action( 'admin_notices', array( $this, 'api_key_notice' ) );
    }

    /**
     * Show an admin notice if the MailChimp API key is missing.
     */
    public function api_key_notice() {
        $screen = get_current_screen();
        if ( ! $screen || false === strpos( $screen->id, $this->menu_slug ) ) {
            return;
        }

        $mc = new GFMCU_MailChimp();
        if ( ! $mc->has_credentials() ) {
            ?>
            <div class="notice notice-warning">
                <p><strong>GF MailChimp Unsubscriber:</strong> No MailChimp API credentials found. Please configure the MailChimp connection in the <a href="<?php echo esc_url( admin_url( 'admin.php?page=gf_settings&subview=gravityformsmailchimp' ) ); ?>">Gravity Forms MailChimp Add-On settings</a>.</p>
            </div>
            <?php
        }
    }

    /**
     * Register the submenu page under Gravity Forms.
     */
    public function add_menu_page() {
        $capability = $this->get_capability();
        add_submenu_page(
            $this->parent_slug,
            'MailChimp Unsubscriber',
            'MailChimp Unsubscriber',
            $capability,
            $this->menu_slug,
            array( $this, 'render_page' )
        );
    }

    /**
     * Get the required capability.
     *
     * @return string
     */
    private function get_capability() {
        return current_user_can( 'gform_full_access' ) ? 'gform_full_access' : 'manage_options';
    }

    /**
     * Enqueue admin CSS & JS only on this settings page.
     *
     * @param string $hook The current admin page hook suffix.
     */
    public function enqueue_assets( $hook ) {
        if ( false === strpos( $hook, $this->menu_slug ) ) {
            return;
        }

        wp_enqueue_style(
            'gfmcu-admin-css',
            GFMCU_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            GFMCU_VERSION
        );

        wp_enqueue_script(
            'gfmcu-admin-js',
            GFMCU_PLUGIN_URL . 'assets/js/admin.js',
            array( 'jquery' ),
            GFMCU_VERSION,
            true
        );

        wp_localize_script( 'gfmcu-admin-js', 'gfmcu', array(
            'ajax_url'    => admin_url( 'admin-ajax.php' ),
            'nonce'       => wp_create_nonce( 'gfmcu_admin_nonce' ),
            'admin_email' => get_option( 'admin_email' ),
        ) );
    }

    /**
     * AJAX handler: fetch MailChimp lists.
     */
    public function ajax_get_lists() {
        check_ajax_referer( 'gfmcu_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'gform_full_access' ) ) {
            wp_send_json_error( 'Insufficient permissions.' );
        }

        $mc    = new GFMCU_MailChimp();
        $lists = $mc->get_lists();

        if ( is_wp_error( $lists ) ) {
            wp_send_json_error( $lists->get_error_message() );
        }

        wp_send_json_success( $lists );
    }

    /**
     * AJAX handler: save everything (rules + notification settings) in one action.
     */
    public function ajax_save_all() {
        check_ajax_referer( 'gfmcu_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'gform_full_access' ) ) {
            wp_send_json_error( 'Insufficient permissions.' );
        }

        // --- Save unsubscribe rules ---
        $raw = isset( $_POST['rules'] ) ? $_POST['rules'] : '[]';
        $rules = json_decode( wp_unslash( $raw ), true );

        if ( ! is_array( $rules ) ) {
            GFMCU_Helpers::log( 'Save failed: invalid rules JSON. Raw: ' . $raw );
            wp_send_json_error( 'Invalid rules data format.' );
        }

        $clean = array();
        foreach ( $rules as $rule ) {
            $clean[] = array(
                'form_id'        => absint( $rule['form_id'] ?? 0 ),
                'field_id'       => absint( $rule['field_id'] ?? 0 ),
                'choice_value'   => sanitize_text_field( $rule['choice_value'] ?? '' ),
                'choice_label'   => sanitize_text_field( $rule['choice_label'] ?? '' ),
                'enabled'        => ! empty( $rule['enabled'] ),
                'condition'      => in_array( $rule['condition'] ?? '', array( 'checked', 'unchecked' ), true )
                                        ? $rule['condition'] : 'checked',
                'email_field_id' => sanitize_text_field( $rule['email_field_id'] ?? '' ),
                'list_ids'       => isset( $rule['list_ids'] ) && is_array( $rule['list_ids'] )
                                        ? array_map( 'sanitize_text_field', $rule['list_ids'] ) : array(),
                'all_lists'      => ! empty( $rule['all_lists'] ),
                'mc_action'      => in_array( $rule['mc_action'] ?? '', array( 'unsubscribe', 'archive', 'delete' ), true )
                                        ? $rule['mc_action'] : 'unsubscribe',
            );
        }

        GFMCU_Helpers::save_rules( $clean );
        GFMCU_Helpers::log( 'Rules saved: ' . count( $clean ) . ' rule(s).' );

        // --- Save notification settings ---
        $recipients      = isset( $_POST['recipient_emails'] ) ? sanitize_text_field( wp_unslash( $_POST['recipient_emails'] ) ) : '';
        $subject         = isset( $_POST['email_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['email_subject'] ) ) : '';
        $body            = isset( $_POST['email_body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['email_body'] ) ) : '';
        $confirm_success = isset( $_POST['confirmation_success'] ) ? sanitize_text_field( wp_unslash( $_POST['confirmation_success'] ) ) : '';
        $confirm_failure = isset( $_POST['confirmation_failure'] ) ? sanitize_text_field( wp_unslash( $_POST['confirmation_failure'] ) ) : '';

        if ( empty( $recipients ) || empty( $subject ) || empty( $body ) ) {
            wp_send_json_error( 'Recipient email(s), subject, and body cannot be empty.' );
        }

        $emails = array_map( 'trim', explode( ',', $recipients ) );
        foreach ( $emails as $em ) {
            if ( ! is_email( $em ) ) {
                wp_send_json_error( sprintf( 'Invalid email address: %s', $em ) );
            }
        }

        GFMCU_Helpers::save_notification_settings( array(
            'recipient_emails'     => $recipients,
            'email_subject'        => $subject,
            'email_body'           => $body,
            'confirmation_success' => $confirm_success,
            'confirmation_failure' => $confirm_failure,
        ) );

        GFMCU_Helpers::log( 'Notification settings saved.' );
        wp_send_json_success( 'All settings saved.' );
    }

    /**
     * Render the admin settings page.
     */
    public function render_page() {
        $forms = GFMCU_Helpers::scan_forms();
        $rules = GFMCU_Helpers::get_rules();

        // Debug: log what we loaded from the database.
        GFMCU_Helpers::log( 'Page render: loaded ' . count( $rules ) . ' rule(s) from DB.' );
        if ( ! empty( $rules ) ) {
            GFMCU_Helpers::log( 'Saved rules: ' . wp_json_encode( $rules ) );
        }

        // Index rules by a composite key for quick lookup.
        $rules_indexed = array();
        foreach ( $rules as $rule ) {
            $key = GFMCU_Helpers::choice_key( $rule['form_id'], $rule['field_id'], $rule['choice_value'] );
            $rules_indexed[ $key ] = $rule;
            GFMCU_Helpers::log( 'Rule key (from saved): ' . $key );
        }

        ?>
        <div class="wrap gfmcu-wrap">
            <h1>MailChimp Unsubscriber</h1>
            <p class="gfmcu-description">Configure checkbox choices across your Gravity Forms to trigger MailChimp unsubscribe actions when forms are submitted.</p>

            <div id="gfmcu-notices"></div>

            <?php if ( empty( $forms ) ) : ?>
                <div class="notice notice-info inline">
                    <p>No Gravity Forms with checkbox fields were found. Create a form with at least one checkbox field to configure unsubscribe rules.</p>
                </div>
            <?php else : ?>
                <div id="gfmcu-rules-container">
                    <?php foreach ( $forms as $form ) : ?>
                        <div class="gfmcu-form-block" data-form-id="<?php echo esc_attr( $form['id'] ); ?>">
                            <h2 class="gfmcu-form-title"><?php echo esc_html( $form['title'] ); ?> <span class="gfmcu-form-id">(ID: <?php echo esc_html( $form['id'] ); ?>)</span></h2>

                            <?php foreach ( $form['fields'] as $field ) : ?>
                                <div class="gfmcu-field-block">
                                    <h3 class="gfmcu-field-title">Field: <?php echo esc_html( $field['label'] ); ?> <span class="gfmcu-field-id">(ID: <?php echo esc_html( $field['id'] ); ?>)</span></h3>

                                    <?php foreach ( $field['choices'] as $choice ) :
                                        $key  = GFMCU_Helpers::choice_key( $form['id'], $field['id'], $choice['value'] );
                                        $rule = isset( $rules_indexed[ $key ] ) ? $rules_indexed[ $key ] : null;
                                        $enabled   = $rule && ! empty( $rule['enabled'] );
                                        GFMCU_Helpers::log( 'Form scan key: ' . $key . ' | match: ' . ( $rule ? 'YES' : 'NO' ) . ' | choice_value raw: "' . $choice['value'] . '"' );
                                        $condition = $rule ? ( $rule['condition'] ?? 'checked' ) : 'checked';
                                        $email_fid = $rule ? ( $rule['email_field_id'] ?? '' ) : '';
                                        $all_lists = $rule ? ! empty( $rule['all_lists'] ) : true;
                                        $list_ids  = $rule && isset( $rule['list_ids'] ) ? $rule['list_ids'] : array();
                                        $mc_action = $rule && isset( $rule['mc_action'] ) ? $rule['mc_action'] : 'unsubscribe';
                                    ?>
                                        <div class="gfmcu-choice-row <?php echo $enabled ? 'gfmcu-choice-enabled' : ''; ?>"
                                             data-form-id="<?php echo esc_attr( $form['id'] ); ?>"
                                             data-field-id="<?php echo esc_attr( $field['id'] ); ?>"
                                             data-choice-value="<?php echo esc_attr( $choice['value'] ); ?>"
                                             data-choice-label="<?php echo esc_attr( $choice['label'] ); ?>">

                                            <div class="gfmcu-choice-header">
                                                <label class="gfmcu-enable-label">
                                                    <input type="checkbox" class="gfmcu-enable-toggle" <?php checked( $enabled ); ?> />
                                                    <span class="gfmcu-choice-label">Choice: "<?php echo esc_html( $choice['label'] ); ?>"</span>
                                                    <code class="gfmcu-choice-value">(value: <?php echo esc_html( $choice['value'] ); ?>)</code>
                                                </label>
                                            </div>

                                            <div class="gfmcu-choice-config" style="<?php echo $enabled ? '' : 'display:none;'; ?>">
                                                <div class="gfmcu-config-row">
                                                    <label>Unsubscribe when:</label>
                                                    <select class="gfmcu-condition">
                                                        <option value="checked" <?php selected( $condition, 'checked' ); ?>>Checked</option>
                                                        <option value="unchecked" <?php selected( $condition, 'unchecked' ); ?>>Unchecked</option>
                                                    </select>
                                                </div>

                                                <div class="gfmcu-config-row">
                                                    <label>MailChimp action:</label>
                                                    <select class="gfmcu-mc-action">
                                                        <option value="unsubscribe" <?php selected( $mc_action, 'unsubscribe' ); ?>>Unsubscribe</option>
                                                        <option value="archive" <?php selected( $mc_action, 'archive' ); ?>>Archive</option>
                                                        <option value="delete" <?php selected( $mc_action, 'delete' ); ?>>Permanently Delete</option>
                                                    </select>
                                                    <p class="description gfmcu-inline-desc gfmcu-action-desc"></p>
                                                </div>

                                                <div class="gfmcu-config-row">
                                                    <label>Email field:</label>
                                                    <select class="gfmcu-email-field">
                                                        <option value="">— Select email field —</option>
                                                        <?php foreach ( $form['emails'] as $em ) : ?>
                                                            <option value="<?php echo esc_attr( $em['id'] ); ?>" <?php selected( (string) $email_fid, (string) $em['id'] ); ?>>
                                                                <?php echo esc_html( $em['label'] ); ?> (ID: <?php echo esc_html( $em['id'] ); ?>) [<?php echo esc_html( $em['type'] ); ?>]
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <?php if ( empty( $form['emails'] ) ) : ?>
                                                        <span class="gfmcu-warning">No email fields found in this form.</span>
                                                    <?php endif; ?>
                                                </div>

                                                <div class="gfmcu-config-row">
                                                    <label>MailChimp lists:</label>
                                                    <div class="gfmcu-lists-wrap">
                                                        <label class="gfmcu-list-option">
                                                            <input type="checkbox" class="gfmcu-all-lists" <?php checked( $all_lists ); ?> />
                                                            <strong>All Lists</strong>
                                                        </label>
                                                        <div class="gfmcu-specific-lists" style="<?php echo $all_lists ? 'display:none;' : ''; ?>"
                                                             data-selected="<?php echo esc_attr( wp_json_encode( $list_ids ) ); ?>">
                                                            <span class="spinner"></span> Loading lists&hellip;
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>

                </div>
            <?php endif; ?>

            <?php
            // Notification settings — always visible regardless of forms.
            $notify = GFMCU_Helpers::get_notification_settings();
            ?>
            <div class="gfmcu-form-block gfmcu-notify-block">
                <h2 class="gfmcu-form-title">Failure Notification Email</h2>
                <div class="gfmcu-notify-inner">
                    <p class="gfmcu-description">If an unsubscribe cannot be confirmed after retrying, a notification email is sent. Customise the recipients, subject, and body below.</p>

                    <div class="gfmcu-config-row">
                        <label for="gfmcu-notify-recipients">Send to:</label>
                        <input type="text" id="gfmcu-notify-recipients" class="regular-text" value="<?php echo esc_attr( $notify['recipient_emails'] ); ?>" />
                        <p class="description gfmcu-inline-desc">Comma-separated email addresses.</p>
                    </div>

                    <div class="gfmcu-config-row">
                        <label for="gfmcu-notify-subject">Email subject:</label>
                        <input type="text" id="gfmcu-notify-subject" class="regular-text" value="<?php echo esc_attr( $notify['email_subject'] ); ?>" />
                    </div>

                    <div class="gfmcu-config-row gfmcu-config-row-stacked">
                        <label for="gfmcu-notify-body">Email body:</label>
                        <textarea id="gfmcu-notify-body" rows="10" class="large-text"><?php echo esc_textarea( $notify['email_body'] ); ?></textarea>
                        <p class="description">Available variables: <code>{{email}}</code>, <code>{{list_id}}</code>, <code>{{form_id}}</code>, <code>{{form_name}}</code></p>
                    </div>

                    <h3 class="gfmcu-section-subtitle">Form Confirmation Messages</h3>
                    <p class="gfmcu-description">These messages replace the <code>{gfmcu_message}</code> merge tag in your Gravity Forms confirmation. Add <code>{gfmcu_message}</code> to any form's confirmation text to display the appropriate message.</p>

                    <div class="gfmcu-config-row">
                        <label for="gfmcu-confirm-success">Success message:</label>
                        <input type="text" id="gfmcu-confirm-success" class="regular-text gfmcu-wide-input" value="<?php echo esc_attr( $notify['confirmation_success'] ); ?>" />
                    </div>

                    <div class="gfmcu-config-row">
                        <label for="gfmcu-confirm-failure">Failure message:</label>
                        <input type="text" id="gfmcu-confirm-failure" class="regular-text gfmcu-wide-input" value="<?php echo esc_attr( $notify['confirmation_failure'] ); ?>" />
                    </div>

                    <p class="submit" style="margin-bottom: 0;">
                        <button type="button" id="gfmcu-reset-notify" class="button">Reset Notification Defaults</button>
                    </p>
                </div>
            </div>

            <p class="submit" style="margin-top: 20px;">
                <button type="button" id="gfmcu-save-all" class="button button-primary button-large">Save All Settings</button>
                <span id="gfmcu-saving-spinner" class="spinner" style="float:none;"></span>
            </p>
        </div>
        <?php
    }
}
