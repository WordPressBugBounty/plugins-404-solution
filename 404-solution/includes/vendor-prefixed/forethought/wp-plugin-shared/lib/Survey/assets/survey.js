/* Bind one prefixed survey asset to its own Plugins row and dialog. */
(function ($) {
    'use strict';

    var script = document.currentScript;
    var rootId = script && script.getAttribute('data-survey-root');

    $(function () {
        var root = rootId && document.getElementById(rootId);
        if (!root) {
            return;
        }
        var translations = window[root.getAttribute('data-strings')];
        if (!translations) {
            return;
        }
        // WordPress sets data-plugin ("<folder>/<main file>") on every row; data-slug depends on WordPress.org data.
        var folder = root.getAttribute('data-plugin-folder');
        if (!folder) {
            return;
        }
        var prefix = folder + '/';
        var rows = document.querySelectorAll('#the-list tr[data-plugin]');
        for (var i = 0; i < rows.length; i++) {
            if (rows[i].getAttribute('data-plugin').indexOf(prefix) === 0) {
                var link = rows[i].querySelector('.deactivate a');
                if (link) {
                    bindDialog(root, link, translations.strings);
                    return;
                }
            }
        }
    });

    function bindDialog(root, link, strings) {
        var dialog = $(root);
        var status = root.querySelector('[data-survey-status]');
        var error = root.querySelector('[data-survey-error]');
        var pending = false;

        dialog.dialog({
            dialogClass: 'wp-shared-survey-dialog',
            title: strings.title,
            closeText: strings.close,
            autoOpen: false,
            modal: true,
            width: Math.min(520, Math.max(240, window.innerWidth - 32)),
            maxHeight: Math.max(200, window.innerHeight - 32),
            buttons: [
                { text: strings.submit, click: function () { post('submit'); } },
                { text: strings.skip, click: function () { post('skip'); } },
                { text: strings.cancel, click: function () { dialog.dialog('close'); } }
            ],
            beforeClose: function () { return !pending; }
        });

        link.addEventListener('click', function (event) {
            event.preventDefault();
            root.reset();
            error.textContent = '';
            updateFollowups(root);
            dialog.dialog('open');
        });
        root.addEventListener('change', function () { updateFollowups(root); });
        root.addEventListener('submit', function (event) { event.preventDefault(); });

        function setPending(value) {
            pending = value;
            dialog.dialog('widget').find('.ui-dialog-buttonpane button').prop('disabled', value);
        }

        function post(intent) {
            if (pending) {
                return;
            }
            var extras = root.querySelectorAll('[data-survey-extra]');
            if (intent === 'skip' && extras.length === 0) {
                window.location.href = link.href;
                return;
            }
            var data = collectRequest(root, intent, extras);
            setPending(true);
            error.textContent = '';
            status.textContent = intent === 'submit' ? strings.sending : strings.saving;

            $.ajax({
                url: window.ajaxurl,
                method: 'POST',
                dataType: 'json',
                data: data,
                success: function (response) {
                    var result = response && response.data;
                    if (response && response.success === true && accepted(result, intent)) {
                        window.location.href = link.href;
                        return;
                    }
                    showFailure(result, 'invalid_response');
                },
                error: function (xhr, textStatus) {
                    var response = xhr.responseJSON;
                    var code = xhr.status ? 'HTTP_' + xhr.status : (textStatus || 'network_error');
                    showFailure(response && response.data, code);
                }
            });
        }

        function showFailure(result, fallback) {
            var code = result && typeof result.code === 'string' ? result.code : fallback;
            var template = strings.failure;
            setPending(false);
            status.textContent = '';
            error.textContent = template.indexOf('{code}') === -1 ? template + ' (' + code + ')'
                : template.replace(/\{code\}/g, function () { return code; });
        }
    }

    function accepted(result, intent) {
        if (!result) {
            return false;
        }
        if (intent === 'skip') {
            return result.status === 'skipped';
        }
        return (result.status === 'queued' || result.status === 'sent') &&
            typeof result.request_id === 'string' && result.request_id.length > 0;
    }

    function selectedReason(root) {
        var reason = root.querySelector('input[name="reason"]:checked');
        return reason ? reason.value : '';
    }

    function updateFollowups(root) {
        var reason = selectedReason(root);
        var panels = root.querySelectorAll('[data-survey-for]');
        for (var i = 0; i < panels.length; i++) {
            panels[i].hidden = panels[i].getAttribute('data-survey-for') !== reason;
        }
    }

    function collectRequest(root, intent, extras) {
        var data = [
            { name: 'action', value: root.getAttribute('data-action') },
            { name: '_wpnonce', value: root.getAttribute('data-nonce') },
            { name: 'screen', value: root.getAttribute('data-screen') },
            { name: 'intent', value: intent }
        ];
        for (var i = 0; i < extras.length; i++) {
            var field = extras[i];
            data.push({ name: field.name, value: field.type === 'checkbox' ? (field.checked ? '1' : '0') : field.value });
        }
        if (intent === 'submit') {
            collectFeedback(root, data);
        }
        return data;
    }

    function collectFeedback(root, data) {
        var fields = root.elements;
        data.push(
            { name: 'reason', value: selectedReason(root) },
            { name: 'details', value: fields.details.value },
            { name: 'reply_email', value: fields.reply_email.value },
            { name: 'include_technical_details', value: fields.include_technical_details.checked ? 'true' : 'false' }
        );
        var panels = root.querySelectorAll('[data-survey-for]');
        for (var i = 0; i < panels.length; i++) {
            if (!panels[i].hidden) {
                var checks = panels[i].querySelectorAll('input[name="sub_reasons[]"]:checked');
                for (var j = 0; j < checks.length; j++) {
                    data.push({ name: 'sub_reasons[]', value: checks[j].value });
                }
                var alternative = panels[i].querySelector('input[name="better_plugin"]');
                if (alternative) {
                    data.push({ name: 'better_plugin', value: alternative.value });
                }
            }
        }
    }
}(jQuery));
