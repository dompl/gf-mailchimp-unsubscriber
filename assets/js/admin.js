/**
 * GF MailChimp Unsubscriber — Admin JS
 */
(function ($) {
    'use strict';

    var listsCache = null;
    var listsLoading = false;
    var listsCallbacks = [];

    /**
     * Fetch MailChimp lists via AJAX (cached).
     */
    function fetchLists(callback) {
        if (listsCache !== null) {
            callback(listsCache);
            return;
        }

        listsCallbacks.push(callback);

        if (listsLoading) {
            return;
        }

        listsLoading = true;

        $.post(gfmcu.ajax_url, {
            action: 'gfmcu_get_lists',
            nonce: gfmcu.nonce
        }, function (response) {
            listsLoading = false;

            if (response.success) {
                listsCache = response.data;
            } else {
                listsCache = [];
                console.warn('GFMCU: Could not load MailChimp lists:', response.data);
            }

            listsCallbacks.forEach(function (cb) {
                cb(listsCache);
            });
            listsCallbacks = [];
        }).fail(function () {
            listsLoading = false;
            listsCache = [];
            listsCallbacks.forEach(function (cb) {
                cb(listsCache);
            });
            listsCallbacks = [];
        });
    }

    /**
     * Render the specific-lists checkboxes inside a container.
     */
    function renderSpecificLists($container) {
        var selected = [];
        try {
            selected = JSON.parse($container.attr('data-selected') || '[]');
        } catch (e) {
            selected = [];
        }

        fetchLists(function (lists) {
            if (!lists.length) {
                $container.html('<em>No MailChimp lists found or API connection failed.</em>');
                return;
            }

            var html = '';
            lists.forEach(function (list) {
                var checked = selected.indexOf(list.id) !== -1 ? ' checked' : '';
                html += '<label class="gfmcu-list-option">';
                html += '<input type="checkbox" class="gfmcu-list-checkbox" value="' + list.id + '"' + checked + ' /> ';
                html += escapeHtml(list.name);
                html += '</label>';
            });

            $container.html(html);
        });
    }

    /**
     * Simple HTML escape.
     */
    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    /**
     * Action descriptions for the MailChimp action dropdown.
     */
    var actionDescriptions = {
        unsubscribe: 'Contact stays on the list but is marked as opted-out. They can resubscribe later.',
        archive: 'Contact is removed from the active list. Data is retained but hidden. Frees up billing.',
        'delete': 'Contact is permanently removed. All data is deleted and cannot be recovered.'
    };

    /**
     * Update the description text next to a MailChimp action dropdown.
     */
    function updateActionDesc($select) {
        var val = $select.val();
        var $desc = $select.closest('.gfmcu-config-row').find('.gfmcu-action-desc');
        $desc.text(actionDescriptions[val] || '');
    }

    /**
     * Handle MailChimp action dropdown change.
     */
    $(document).on('change', '.gfmcu-mc-action', function () {
        updateActionDesc($(this));
    });

    /**
     * Toggle enable/disable of a choice row.
     */
    $(document).on('change', '.gfmcu-enable-toggle', function () {
        var $row = $(this).closest('.gfmcu-choice-row');
        var $config = $row.find('.gfmcu-choice-config');

        if (this.checked) {
            $row.addClass('gfmcu-choice-enabled');
            $config.slideDown(200);

            // Default: all-lists checked.
            var $allLists = $row.find('.gfmcu-all-lists');
            if (!$row.data('was-configured')) {
                $allLists.prop('checked', true);
                $row.find('.gfmcu-specific-lists').hide();
            }

            // Load lists if specific-lists container needs them.
            var $specific = $row.find('.gfmcu-specific-lists');
            if (!$allLists.is(':checked')) {
                renderSpecificLists($specific);
            }
        } else {
            $row.removeClass('gfmcu-choice-enabled');
            $config.slideUp(200);
        }
    });

    /**
     * Toggle "All Lists" checkbox.
     */
    $(document).on('change', '.gfmcu-all-lists', function () {
        var $row = $(this).closest('.gfmcu-choice-row');
        var $specific = $row.find('.gfmcu-specific-lists');

        if (this.checked) {
            $specific.slideUp(200);
        } else {
            $specific.slideDown(200);
            renderSpecificLists($specific);
        }
    });

    /**
     * Save ALL settings (rules + notification) in one click.
     */
    $(document).on('click', '#gfmcu-save-all', function () {
        var $btn = $(this);
        var $spinner = $('#gfmcu-saving-spinner');

        // --- Collect rules ---
        var rules = [];

        $('.gfmcu-choice-row').each(function () {
            var $row = $(this);
            var enabled = $row.find('.gfmcu-enable-toggle').is(':checked');

            if (!enabled) {
                return; // Skip disabled rules.
            }

            var listIds = [];
            var allLists = $row.find('.gfmcu-all-lists').is(':checked');

            if (!allLists) {
                $row.find('.gfmcu-list-checkbox:checked').each(function () {
                    listIds.push($(this).val());
                });
            }

            rules.push({
                form_id: $row.attr('data-form-id'),
                field_id: $row.attr('data-field-id'),
                choice_value: $row.attr('data-choice-value'),
                choice_label: $row.attr('data-choice-label'),
                enabled: true,
                condition: $row.find('.gfmcu-condition').val(),
                mc_action: $row.find('.gfmcu-mc-action').val(),
                email_field_id: $row.find('.gfmcu-email-field').val(),
                list_ids: listIds,
                all_lists: allLists
            });
        });

        // --- Collect notification settings ---
        var recipients = $('#gfmcu-notify-recipients').val();
        var subject = $('#gfmcu-notify-subject').val();
        var body = $('#gfmcu-notify-body').val();
        var confirmSuccess = $('#gfmcu-confirm-success').val();
        var confirmFailure = $('#gfmcu-confirm-failure').val();

        if (!recipients.trim() || !subject.trim() || !body.trim()) {
            $('#gfmcu-notices').html('<div class="notice notice-error is-dismissible inline"><p>Notification recipient(s), subject, and body cannot be empty.</p></div>');
            return;
        }

        // --- Send everything ---
        $btn.prop('disabled', true);
        $spinner.addClass('is-active');

        console.log('GFMCU: Saving ' + rules.length + ' rule(s).');
        console.log('GFMCU: Rules payload:', JSON.stringify(rules));

        $.post(gfmcu.ajax_url, {
            action: 'gfmcu_save_all',
            nonce: gfmcu.nonce,
            rules: JSON.stringify(rules),
            recipient_emails: recipients,
            email_subject: subject,
            email_body: body,
            confirmation_success: confirmSuccess,
            confirmation_failure: confirmFailure
        }, function (response) {
            $btn.prop('disabled', false);
            $spinner.removeClass('is-active');

            var $notices = $('#gfmcu-notices');
            $notices.empty();

            if (response.success) {
                $notices.html('<div class="notice notice-success is-dismissible inline"><p>All settings saved successfully.</p></div>');
                console.log('GFMCU: Save successful.');
            } else {
                $notices.html('<div class="notice notice-error is-dismissible inline"><p>Error: ' + escapeHtml(response.data) + '</p></div>');
                console.error('GFMCU: Save error:', response.data);
            }

            $('html, body').animate({ scrollTop: $notices.offset().top - 50 }, 300);
        }).fail(function (jqXHR, textStatus, errorThrown) {
            $btn.prop('disabled', false);
            $spinner.removeClass('is-active');
            $('#gfmcu-notices').html('<div class="notice notice-error is-dismissible inline"><p>Network error — could not save settings.</p></div>');
            console.error('GFMCU: AJAX failed:', textStatus, errorThrown);
        });
    });

    /**
     * Reset notification settings to defaults.
     */
    $(document).on('click', '#gfmcu-reset-notify', function () {
        var defaultSubject = 'MailChimp Unsubscribe Failed — Action Required';
        var defaultBody = "Hello,\n\nThe GF MailChimp Unsubscriber plugin attempted to unsubscribe the following email address but was unable to confirm the unsubscription after multiple attempts.\n\nEmail address: {{email}}\nMailChimp List ID: {{list_id}}\nForm: {{form_name}} (ID: {{form_id}})\n\nPlease check this subscriber's status in your MailChimp account and unsubscribe them manually if necessary.\n\nThis is an automated message from the GF MailChimp Unsubscriber plugin.";

        $('#gfmcu-notify-recipients').val(gfmcu.admin_email);
        $('#gfmcu-notify-subject').val(defaultSubject);
        $('#gfmcu-notify-body').val(defaultBody);
        $('#gfmcu-confirm-success').val('You have been successfully unsubscribed from the mailing list.');
        $('#gfmcu-confirm-failure').val('There was a problem with unsubscribing from the mailing list. Please contact Data Protection Network for more information.');

        $('#gfmcu-notices').html('<div class="notice notice-info is-dismissible inline"><p>Defaults restored — click "Save All Settings" to apply.</p></div>');
    });

    /**
     * On page load, render specific-lists for any already-enabled rows that need them.
     */
    $(function () {
        $('.gfmcu-choice-row.gfmcu-choice-enabled').each(function () {
            var $row = $(this);
            $row.data('was-configured', true);

            var $allLists = $row.find('.gfmcu-all-lists');
            var $specific = $row.find('.gfmcu-specific-lists');

            if (!$allLists.is(':checked')) {
                renderSpecificLists($specific);
            }

            // Show action description for pre-configured rows.
            updateActionDesc($row.find('.gfmcu-mc-action'));
        });
    });

})(jQuery);
