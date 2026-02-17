<?php
/**
 * Form submission handler — processes unsubscribe rules after form submission.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GFMCU_Handler {

    /**
     * Entry meta key used to persist the unsubscribe result.
     */
    const META_KEY = 'gfmcu_result';

    /**
     * @var GFMCU_Handler|null Singleton instance.
     */
    private static $instance = null;

    /**
     * Get the singleton instance.
     *
     * @return GFMCU_Handler
     */
    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor — hook into Gravity Forms.
     */
    private function __construct() {
        // Process unsubscribes AFTER GF MailChimp feed processing (priority 20).
        // GFFeedAddOn::maybe_process_feed() runs at priority 10 on the same hook,
        // so we must run later to avoid interfering with subscription feeds.
        add_filter( 'gform_entry_post_save', array( $this, 'process_submission' ), 20, 2 );

        // Register {gfmcu_message} in the GF merge tag dropdown (admin editor).
        add_filter( 'gform_custom_merge_tags', array( $this, 'register_merge_tag' ), 10, 4 );

        // Replace {gfmcu_message} in GF notifications and other merge-tag-processed text.
        add_filter( 'gform_replace_merge_tags', array( $this, 'replace_merge_tag' ), 10, 7 );

        // Replace {gfmcu_message} directly in the confirmation output (belt-and-suspenders).
        add_filter( 'gform_confirmation', array( $this, 'filter_confirmation' ), 10, 4 );

        // Also handle pre-rendered confirmation text before GF wraps it in HTML.
        add_filter( 'gform_pre_replace_merge_tags', array( $this, 'pre_replace_merge_tag' ), 10, 7 );
    }

    /**
     * Process unsubscribe rules after the entry is saved.
     *
     * Runs at priority 20 on gform_entry_post_save to ensure GF MailChimp
     * Add-On's feed processing (priority 10) has already completed.
     *
     * @param array $entry The entry that was created.
     * @param array $form  The form object.
     * @return array The entry (passed through unchanged).
     */
    public function process_submission( $entry, $form ) {
        try {
            $entry = $this->do_process_submission( $entry, $form );
        } catch ( \Exception $e ) {
            GFMCU_Helpers::log( 'Exception in process_submission: ' . $e->getMessage() );
        } catch ( \Error $e ) {
            GFMCU_Helpers::log( 'Fatal error in process_submission: ' . $e->getMessage() );
        }

        return $entry;
    }

    /**
     * Internal processing logic.
     *
     * @param array $entry The entry.
     * @param array $form  The form.
     * @return array The entry (unchanged).
     */
    private function do_process_submission( $entry, $form ) {
        $form_id = (int) $form['id'];
        $rules   = GFMCU_Helpers::get_rules();

        if ( empty( $rules ) ) {
            return $entry;
        }

        // First pass: check whether ANY rule triggers for this form
        // BEFORE initialising the MailChimp API wrapper.
        $triggered_rules = array();

        foreach ( $rules as $rule ) {
            if ( (int) ( $rule['form_id'] ?? 0 ) !== $form_id ) {
                continue;
            }

            if ( empty( $rule['enabled'] ) ) {
                continue;
            }

            $field_id  = $rule['field_id'] ?? 0;
            $value     = $rule['choice_value'] ?? '';
            $condition = $rule['condition'] ?? 'checked';

            $is_checked = $this->is_choice_checked( $entry, $form, $field_id, $value );

            $should_unsubscribe = false;
            if ( 'checked' === $condition && $is_checked ) {
                $should_unsubscribe = true;
            } elseif ( 'unchecked' === $condition && ! $is_checked ) {
                $should_unsubscribe = true;
            }

            if ( ! $should_unsubscribe ) {
                continue;
            }

            $email_fid = $rule['email_field_id'] ?? '';
            $email     = rgar( $entry, $email_fid );

            if ( empty( $email ) || ! is_email( $email ) ) {
                GFMCU_Helpers::log(
                    sprintf(
                        'Empty or invalid email (field %s) in entry %d for form %d — skipping rule.',
                        $email_fid,
                        $entry['id'] ?? 0,
                        $form_id
                    )
                );
                continue;
            }

            $triggered_rules[] = array(
                'rule'  => $rule,
                'email' => $email,
            );
        }

        // Nothing triggered — return immediately without touching the API.
        if ( empty( $triggered_rules ) ) {
            return $entry;
        }

        // Only now initialise the MailChimp wrapper (lazy).
        $mc = new GFMCU_MailChimp();

        if ( ! $mc->has_credentials() ) {
            GFMCU_Helpers::log( 'Skipping unsubscribe processing — MailChimp credentials not available.' );
            return $entry;
        }

        $has_failure = false;

        foreach ( $triggered_rules as $item ) {
            $rule      = $item['rule'];
            $email     = $item['email'];
            $list_ids  = $rule['list_ids'] ?? array();
            $all_lists = ! empty( $rule['all_lists'] );
            $mc_action = $rule['mc_action'] ?? 'unsubscribe';

            GFMCU_Helpers::log(
                sprintf(
                    'Unsubscribe triggered: form %d, field %s, choice "%s", condition "%s", email %s.',
                    $form_id,
                    $rule['field_id'] ?? '',
                    $rule['choice_value'] ?? '',
                    $rule['condition'] ?? 'checked',
                    $email
                )
            );

            $failed_lists = $mc->unsubscribe_from_lists( $email, $list_ids, $all_lists, $mc_action );

            if ( ! empty( $failed_lists ) ) {
                $has_failure = true;
                $form_name   = $form['title'] ?? 'Unknown';
                foreach ( $failed_lists as $failed_list_id ) {
                    GFMCU_Helpers::send_failure_notification( $email, $failed_list_id, $form_id, $form_name );
                }
            }
        }

        // Store the result in GF entry meta so it persists across requests.
        // This is critical because GF may process notifications asynchronously
        // in a separate PHP process where in-memory data is not available.
        $result = $has_failure ? 'failure' : 'success';
        $entry_id = $entry['id'] ?? 0;

        if ( $entry_id ) {
            gform_update_meta( $entry_id, self::META_KEY, $result );
        }

        return $entry;
    }

    /**
     * Register {gfmcu_message} in the GF merge tag dropdown in the form editor.
     *
     * @param array $merge_tags Existing custom merge tags.
     * @param int   $form_id    The form ID.
     * @param array $fields     The form fields.
     * @param int   $element_id The element ID.
     * @return array
     */
    public function register_merge_tag( $merge_tags, $form_id, $fields, $element_id ) {
        $merge_tags[] = array(
            'label' => 'Unsubscribe Result Message',
            'tag'   => '{gfmcu_message}',
        );
        return $merge_tags;
    }

    /**
     * Replace {gfmcu_message} in any GF text (confirmations, notifications, etc.).
     *
     * @param string $text       The text containing merge tags.
     * @param array  $form       The form object.
     * @param array  $entry      The entry.
     * @param bool   $url_encode Whether to URL-encode.
     * @param bool   $esc_html   Whether to escape HTML.
     * @param bool   $nl2br      Whether to convert newlines.
     * @param string $format     The format (html or text).
     * @return string
     */
    public function replace_merge_tag( $text, $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
        if ( false === strpos( $text, '{gfmcu_message}' ) ) {
            return $text;
        }

        $message = $this->get_result_message( $entry );

        if ( $url_encode ) {
            $message = urlencode( $message );
        }

        return str_replace( '{gfmcu_message}', $message, $text );
    }

    /**
     * Filter the confirmation output directly.
     *
     * @param mixed $confirmation The confirmation text/redirect.
     * @param array $form         The form object.
     * @param array $entry        The entry.
     * @param bool  $ajax         Whether this is an AJAX submission.
     * @return mixed
     */
    public function filter_confirmation( $confirmation, $form, $entry, $ajax ) {
        if ( ! is_string( $confirmation ) ) {
            return $confirmation;
        }

        if ( false === strpos( $confirmation, '{gfmcu_message}' ) ) {
            return $confirmation;
        }

        $message = $this->get_result_message( $entry );
        return str_replace( '{gfmcu_message}', $message, $confirmation );
    }

    /**
     * Pre-replace merge tags filter.
     *
     * @param string $text       The text containing merge tags.
     * @param array  $form       The form object.
     * @param array  $entry      The entry.
     * @param bool   $url_encode Whether to URL-encode.
     * @param bool   $esc_html   Whether to escape HTML.
     * @param bool   $nl2br      Whether to convert newlines.
     * @param string $format     The format (html or text).
     * @return string
     */
    public function pre_replace_merge_tag( $text, $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
        if ( false === strpos( $text, '{gfmcu_message}' ) ) {
            return $text;
        }

        $message = $this->get_result_message( $entry );

        if ( $url_encode ) {
            $message = urlencode( $message );
        }

        return str_replace( '{gfmcu_message}', $message, $text );
    }

    /**
     * Get the appropriate message based on the unsubscribe result.
     *
     * Reads from GF entry meta (persisted to the database) so the result
     * is available even when notifications are processed asynchronously
     * in a separate PHP request.
     *
     * @param array $entry The GF entry.
     * @return string
     */
    private function get_result_message( $entry ) {
        $entry_id = isset( $entry['id'] ) ? (int) $entry['id'] : 0;

        if ( ! $entry_id ) {
            return '';
        }

        $result = gform_get_meta( $entry_id, self::META_KEY );

        if ( empty( $result ) ) {
            return '';
        }

        $settings = GFMCU_Helpers::get_notification_settings();

        if ( 'failure' === $result ) {
            return $settings['confirmation_failure'];
        }

        return $settings['confirmation_success'];
    }

    /**
     * Determine whether a specific checkbox choice was checked in an entry.
     *
     * Gravity Forms stores checkbox choices as individual inputs.
     * Field 5 with 3 choices becomes entry keys 5.1, 5.2, 5.3.
     * A checked choice stores its value; an unchecked choice is empty.
     *
     * @param array  $entry    The entry data.
     * @param array  $form     The form object.
     * @param int    $field_id The checkbox field ID.
     * @param string $value    The choice value to look for.
     * @return bool
     */
    private function is_choice_checked( $entry, $form, $field_id, $value ) {
        $field = GFAPI::get_field( $form, $field_id );

        if ( ! $field || 'checkbox' !== $field->type ) {
            return false;
        }

        if ( empty( $field->inputs ) ) {
            return false;
        }

        foreach ( $field->inputs as $input ) {
            $input_id    = (string) $input['id'];
            $entry_value = rgar( $entry, $input_id );

            if ( ! empty( $entry_value ) && (string) $entry_value === (string) $value ) {
                return true;
            }
        }

        return false;
    }
}
