<?php
/**
 * MailChimp API wrapper — uses credentials from the GF MailChimp Add-On.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GFMCU_MailChimp {

    /**
     * @var string The API key / access token.
     */
    private $api_key = '';

    /**
     * @var string The data-centre prefix (e.g. "us1").
     */
    private $server_prefix = '';

    /**
     * @var bool Whether the connection uses legacy API key auth.
     */
    private $is_legacy = false;

    /**
     * @var string Base URL for the MailChimp API.
     */
    private $api_base = '';

    /**
     * Constructor — pulls credentials from the GF MailChimp Add-On.
     */
    public function __construct() {
        $this->load_credentials();
    }

    /**
     * Load credentials from GF MailChimp Add-On settings.
     */
    private function load_credentials() {
        if ( ! class_exists( 'GFMailChimp' ) ) {
            return;
        }

        $mc       = GFMailChimp::get_instance();
        $settings = $mc->get_plugin_settings();

        if ( empty( $settings ) ) {
            return;
        }

        // Modern OAuth2 token (v4.10+).
        if ( ! empty( $settings['access_token'] ) ) {
            $this->api_key       = $settings['access_token'];
            $this->server_prefix = ! empty( $settings['server_prefix'] ) ? $settings['server_prefix'] : '';
            $this->is_legacy     = false;
        } elseif ( ! empty( $settings['apiKey'] ) ) {
            // Legacy API key (contains the server prefix after the dash).
            $this->api_key   = $settings['apiKey'];
            $this->is_legacy = true;
            $parts           = explode( '-', $this->api_key );
            $this->server_prefix = end( $parts );
        }

        if ( $this->server_prefix ) {
            $this->api_base = 'https://' . $this->server_prefix . '.api.mailchimp.com/3.0/';
        }
    }

    /**
     * Check whether we have valid credentials.
     *
     * @return bool
     */
    public function has_credentials() {
        return ! empty( $this->api_key ) && ! empty( $this->api_base );
    }

    /**
     * Make a request to the MailChimp API.
     *
     * @param string $method   HTTP method (GET, PATCH, PUT, etc.).
     * @param string $endpoint API endpoint (relative to base URL).
     * @param array  $body     Request body (will be JSON-encoded).
     * @param int    $retries  Number of retries on rate-limit (429).
     * @return array|WP_Error
     */
    public function request( $method, $endpoint, $body = array(), $retries = 2 ) {
        if ( ! $this->has_credentials() ) {
            return new WP_Error( 'gfmcu_no_credentials', 'MailChimp API credentials are not configured.' );
        }

        $url = $this->api_base . ltrim( $endpoint, '/' );

        $args = array(
            'method'  => strtoupper( $method ),
            'timeout' => 30,
            'headers' => array(
                'Content-Type' => 'application/json',
            ),
        );

        // Auth header differs between legacy and OAuth2.
        if ( $this->is_legacy ) {
            $args['headers']['Authorization'] = 'Basic ' . base64_encode( 'user:' . $this->api_key );
        } else {
            $args['headers']['Authorization'] = 'Bearer ' . $this->api_key;
        }

        if ( ! empty( $body ) ) {
            $args['body'] = wp_json_encode( $body );
        }

        $response = wp_remote_request( $url, $args );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code( $response );

        // Handle rate limiting with retry.
        if ( 429 === $code && $retries > 0 ) {
            sleep( 1 );
            return $this->request( $method, $endpoint, $body, $retries - 1 );
        }

        $decoded = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code >= 400 ) {
            $detail = isset( $decoded['detail'] ) ? $decoded['detail'] : 'Unknown API error.';
            return new WP_Error(
                'gfmcu_api_error',
                sprintf( 'MailChimp API error (%d): %s', $code, $detail ),
                array( 'status' => $code, 'response' => $decoded )
            );
        }

        return $decoded;
    }

    /**
     * Fetch all audiences (lists) from the MailChimp account.
     *
     * @return array|WP_Error Array of lists or WP_Error on failure.
     */
    public function get_lists() {
        $result = $this->request( 'GET', 'lists?count=1000&fields=lists.id,lists.name' );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return isset( $result['lists'] ) ? $result['lists'] : array();
    }

    /**
     * Remove a member from a specific list using the given action.
     *
     * @param string $list_id The MailChimp list/audience ID.
     * @param string $email   The email address.
     * @param string $action  The action: 'unsubscribe', 'archive', or 'delete'.
     * @return array|WP_Error|null Null if member not found (skip silently).
     */
    public function remove_member( $list_id, $email, $action = 'unsubscribe' ) {
        $hash     = md5( strtolower( trim( $email ) ) );
        $endpoint = sprintf( 'lists/%s/members/%s', $list_id, $hash );

        switch ( $action ) {
            case 'archive':
                // DELETE archives the member (data retained, removed from active list).
                $result = $this->request( 'DELETE', $endpoint );
                break;

            case 'delete':
                // Permanently delete — all data is removed and cannot be recovered.
                $result = $this->request( 'POST', $endpoint . '/actions/delete-permanent' );
                break;

            case 'unsubscribe':
            default:
                // PATCH to set status to unsubscribed (stays on list, won't receive emails).
                $result = $this->request( 'PATCH', $endpoint, array(
                    'status' => 'unsubscribed',
                ) );
                break;
        }

        if ( is_wp_error( $result ) ) {
            $data = $result->get_error_data();
            // 404 = member not on this list — skip silently.
            if ( isset( $data['status'] ) && 404 === $data['status'] ) {
                return null;
            }
            return $result;
        }

        return $result;
    }

    /**
     * Get a member's current status on a list.
     *
     * @param string $list_id The MailChimp list/audience ID.
     * @param string $email   The email address.
     * @return string|null The member status (subscribed, unsubscribed, etc.) or null if not found.
     */
    public function get_member_status( $list_id, $email ) {
        $hash     = md5( strtolower( trim( $email ) ) );
        $endpoint = sprintf( 'lists/%s/members/%s?fields=status', $list_id, $hash );

        $result = $this->request( 'GET', $endpoint );

        if ( is_wp_error( $result ) ) {
            return null;
        }

        return isset( $result['status'] ) ? $result['status'] : null;
    }

    /**
     * Check whether a removal action was successful by verifying the member status.
     *
     * @param string $list_id The list ID.
     * @param string $email   The email address.
     * @param string $action  The action that was performed.
     * @return bool
     */
    private function verify_removal( $list_id, $email, $action ) {
        $status = $this->get_member_status( $list_id, $email );

        switch ( $action ) {
            case 'unsubscribe':
                return 'unsubscribed' === $status;

            case 'archive':
                // Archived members return null (404) or 'archived' depending on MC version.
                return null === $status || 'archived' === $status;

            case 'delete':
                // Permanently deleted members return null (404).
                return null === $status;

            default:
                return 'unsubscribed' === $status;
        }
    }

    /**
     * Remove an email from multiple lists with verification and retry.
     *
     * Flow per list:
     * 1. Send removal request (unsubscribe / archive / delete).
     * 2. Verify the action was successful.
     * 3. If not, retry once.
     * 4. Verify again.
     * 5. If still not confirmed, return the list ID as a failure.
     *
     * @param string $email     The email address.
     * @param array  $list_ids  Specific list IDs (ignored if $all_lists is true).
     * @param bool   $all_lists Whether to process every list.
     * @param string $action    The action: 'unsubscribe', 'archive', or 'delete'.
     * @return array List IDs where the action could not be confirmed.
     */
    public function unsubscribe_from_lists( $email, $list_ids = array(), $all_lists = false, $action = 'unsubscribe' ) {
        $failed_lists = array();
        $action_label = $action;

        if ( $all_lists ) {
            $lists = $this->get_lists();
            if ( is_wp_error( $lists ) ) {
                GFMCU_Helpers::log( 'Failed to fetch lists for "All Lists" ' . $action_label . ': ' . $lists->get_error_message() );
                return $failed_lists;
            }
            $list_ids = wp_list_pluck( $lists, 'id' );
        }

        foreach ( $list_ids as $list_id ) {
            // Attempt 1.
            $result = $this->remove_member( $list_id, $email, $action );

            // Member not on this list — skip silently, not a failure.
            if ( null === $result ) {
                GFMCU_Helpers::log(
                    sprintf( 'Email %s not found on list %s — skipped.', $email, $list_id )
                );
                continue;
            }

            if ( is_wp_error( $result ) ) {
                GFMCU_Helpers::log(
                    sprintf( '%s attempt 1 failed for %s on list %s: %s', ucfirst( $action_label ), $email, $list_id, $result->get_error_message() )
                );
            }

            // Verify.
            if ( $this->verify_removal( $list_id, $email, $action ) ) {
                GFMCU_Helpers::log(
                    sprintf( 'Verified: %s on list %s — action "%s" confirmed.', $email, $list_id, $action_label )
                );
                continue;
            }

            // Retry: attempt 2.
            GFMCU_Helpers::log(
                sprintf( 'Action "%s" not confirmed for %s on list %s — retrying.', $action_label, $email, $list_id )
            );

            sleep( 1 );
            $retry_result = $this->remove_member( $list_id, $email, $action );

            if ( is_wp_error( $retry_result ) ) {
                GFMCU_Helpers::log(
                    sprintf( '%s attempt 2 failed for %s on list %s: %s', ucfirst( $action_label ), $email, $list_id, $retry_result->get_error_message() )
                );
            }

            // Final verification.
            if ( $this->verify_removal( $list_id, $email, $action ) ) {
                GFMCU_Helpers::log(
                    sprintf( 'Verified after retry: %s on list %s — action "%s" confirmed.', $email, $list_id, $action_label )
                );
            } else {
                GFMCU_Helpers::log(
                    sprintf( 'FAILED: Could not confirm "%s" for %s on list %s.', $action_label, $email, $list_id )
                );
                $failed_lists[] = $list_id;
            }
        }

        return $failed_lists;
    }
}
