<?php
/**
 * Shared utility helpers.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GFMCU_Helpers {

    /**
     * Get the saved unsubscribe rules from the database.
     *
     * @return array
     */
    public static function get_rules() {
        $rules = get_option( GFMCU_OPTION_KEY, array() );
        return is_array( $rules ) ? $rules : array();
    }

    /**
     * Save unsubscribe rules to the database.
     *
     * @param array $rules The rules array to save.
     * @return bool
     */
    public static function save_rules( $rules ) {
        return update_option( GFMCU_OPTION_KEY, $rules, false );
    }

    /**
     * Build a unique key for a specific checkbox choice.
     *
     * @param int    $form_id  The form ID.
     * @param int    $field_id The field ID.
     * @param string $value    The choice value.
     * @return string
     */
    public static function choice_key( $form_id, $field_id, $value ) {
        return sprintf( '%d_%d_%s', $form_id, $field_id, sanitize_key( $value ) );
    }

    /**
     * Scan all Gravity Forms and return checkbox choices grouped by form/field.
     *
     * @return array
     */
    public static function scan_forms() {
        $forms  = GFAPI::get_forms();
        $result = array();

        foreach ( $forms as $form ) {
            $form_data = array(
                'id'     => $form['id'],
                'title'  => $form['title'],
                'fields' => array(),
                'emails' => array(),
            );

            if ( empty( $form['fields'] ) ) {
                continue;
            }

            foreach ( $form['fields'] as $field ) {
                // Collect email and text fields (emails may be captured in plain text inputs).
                if ( in_array( $field->type, array( 'email', 'text' ), true ) ) {
                    $type_label = 'email' === $field->type ? 'Email' : 'Text';
                    $form_data['emails'][] = array(
                        'id'    => $field->id,
                        'label' => $field->label,
                        'type'  => $type_label,
                    );
                }

                // Collect checkbox fields and their choices.
                if ( 'checkbox' !== $field->type || empty( $field->choices ) ) {
                    continue;
                }

                $choices = array();
                foreach ( $field->choices as $index => $choice ) {
                    $choices[] = array(
                        'label' => $choice['text'],
                        'value' => $choice['value'],
                    );
                }

                $form_data['fields'][] = array(
                    'id'      => $field->id,
                    'label'   => $field->label,
                    'choices' => $choices,
                );
            }

            // Only include forms that have at least one checkbox field.
            if ( ! empty( $form_data['fields'] ) ) {
                $result[] = $form_data;
            }
        }

        return $result;
    }

    /**
     * Default notification settings.
     *
     * @return array
     */
    public static function get_default_notification_settings() {
        return array(
            'recipient_emails'      => get_option( 'admin_email' ),
            'email_subject'         => 'MailChimp Unsubscribe Failed — Action Required',
            'email_body'            => "Hello,\n\nThe GF MailChimp Unsubscriber plugin attempted to unsubscribe the following email address but was unable to confirm the unsubscription after multiple attempts.\n\nEmail address: {{email}}\nMailChimp List ID: {{list_id}}\nForm: {{form_name}} (ID: {{form_id}})\n\nPlease check this subscriber's status in your MailChimp account and unsubscribe them manually if necessary.\n\nThis is an automated message from the GF MailChimp Unsubscriber plugin.",
            'confirmation_success'  => 'You have been successfully unsubscribed from the mailing list.',
            'confirmation_failure'  => 'There was a problem with unsubscribing from the mailing list. Please contact Data Protection Network for more information.',
        );
    }

    /**
     * Get notification settings (merged with defaults).
     *
     * @return array
     */
    public static function get_notification_settings() {
        $defaults = self::get_default_notification_settings();
        $saved    = get_option( GFMCU_NOTIFY_OPTION_KEY, array() );
        return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
    }

    /**
     * Save notification settings.
     *
     * @param array $settings The settings to save.
     * @return bool
     */
    public static function save_notification_settings( $settings ) {
        return update_option( GFMCU_NOTIFY_OPTION_KEY, $settings, false );
    }

    /**
     * Send a failure notification email to the site admin.
     *
     * @param string $email    The subscriber email that failed to unsubscribe.
     * @param string $list_id  The MailChimp list ID.
     * @param int    $form_id  The Gravity Form ID.
     * @param string $form_name The form title.
     */
    public static function send_failure_notification( $email, $list_id, $form_id, $form_name ) {
        $settings   = self::get_notification_settings();
        $recipients = ! empty( $settings['recipient_emails'] )
            ? $settings['recipient_emails']
            : get_option( 'admin_email' );

        // Build a clean comma-separated list of valid email addresses.
        $to_addresses = array_filter(
            array_map( 'trim', explode( ',', $recipients ) ),
            'is_email'
        );

        if ( empty( $to_addresses ) ) {
            self::log( 'No valid recipient email addresses configured for failure notifications.' );
            return;
        }

        $to = implode( ', ', $to_addresses );

        $replacements = array(
            '{{email}}'     => $email,
            '{{list_id}}'   => $list_id,
            '{{form_id}}'   => $form_id,
            '{{form_name}}' => $form_name,
        );

        $subject = str_replace( array_keys( $replacements ), array_values( $replacements ), $settings['email_subject'] );
        $body    = str_replace( array_keys( $replacements ), array_values( $replacements ), $settings['email_body'] );

        $sent = wp_mail( $to_addresses, $subject, $body );

        if ( $sent ) {
            self::log( sprintf( 'Failure notification sent to %s for email %s on list %s.', $to, $email, $list_id ) );
        } else {
            self::log( sprintf( 'Failed to send notification email to %s.', $to ) );
        }
    }

    /**
     * Log a debug message.
     *
     * @param string $message The message to log.
     */
    public static function log( $message ) {
        if ( class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'log_debug' ) ) {
            GFCommon::log_debug( 'GF MailChimp Unsubscriber: ' . $message );
        }

        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            error_log( 'GFMCU: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }
}
