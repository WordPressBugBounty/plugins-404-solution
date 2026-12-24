/* Bind one prefixed survey asset to its own Plugins row and dialog. */
(function ($) {
    'use strict';

    var script = document.currentScript;
    var rootId = script && script.getAttribute('data-survey-root');

    $(function () {
        var root = rootId && document.getElementById(rootId);
        var form = document.getElementById('bulk-action-form');
        var translations = root && window[root.getAttribute('data-strings')];
        var folder = root && root.getAttribute('data-plugin-folder');
        if (form && translations && folder && $.fn.dialog) {
            bindDialog(root, form, translations.strings, folder + '/');
        }
    });

    function bindDialog(root, form, strings, prefix) {
        var survey = {
            root: root,
            form: form,
            strings: strings,
            dialog: $(root),
            error: root.querySelector('[data-survey-error]'),
            extras: $(root).find('[data-survey-extra]').get(),
            phase: ''
        };
        createDialog(survey);

        // Core searches and another shared dialog can refresh the rows in this form.
        $(form).on('click', '#the-list .deactivate a', function (event) {
            var file = $(this).closest('tr').attr('data-plugin');
            if (!file || file.indexOf(prefix) !== 0 || event.isDefaultPrevented() ||
                event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            event.preventDefault();
            survey.link = this;
            survey.file = file;
            survey.feedback = null;
            root.reset();
            survey.error.hidden = true;
            survey.error.querySelector('[data-survey-continue]').href = this.href;
            updateFields(survey);
            this.focus();
            survey.dialog.dialog('open');
        });
        survey.dialog.on('input change', function () { updateFields(survey); });
        survey.dialog.on('submit', function (event) { event.preventDefault(); });
    }

    function createDialog(survey) {
        var strings = survey.strings;
        survey.dialog.dialog({
            dialogClass: 'wp-shared-survey-dialog',
            title: strings.title,
            closeText: strings.close,
            autoOpen: false,
            modal: true,
            draggable: false,
            resizable: false,
            width: 720,
            minHeight: 0,
            buttons: [
                { text: strings.cancel, class: 'wp-shared-survey-cancel', click: function () { survey.dialog.dialog('close'); } },
                { text: strings.skip, class: 'wp-shared-survey-skip', click: function () { post(survey, 'skip'); } },
                { text: strings.submit, class: 'wp-shared-survey-submit', click: function () { post(survey, 'submit'); } }
            ],
            beforeClose: function () { return !survey.phase; },
            open: function () {
                document.body.classList.add('wp-shared-survey-open');
                survey.widget.find('.wp-shared-survey-skip').trigger('focus');
                survey.root.scrollTop = 0;
            },
            close: function () { document.body.classList.remove('wp-shared-survey-open'); }
        });
        survey.widget = survey.dialog.dialog('widget').attr('aria-modal', 'true');
        survey.submit = survey.widget.find('.wp-shared-survey-submit');
        orderFooter(survey.widget.find('.ui-dialog-buttonset'));
    }

    function orderFooter(footer) {
        var narrow = window.matchMedia('(max-width: 600px)');
        var desktop = footer.children().get();
        var phone = desktop.slice().reverse();
        function reorder() {
            // jQuery UI's focus trap uses source order, including after a viewport change.
            var focused = document.activeElement;
            footer.append(narrow.matches ? phone : desktop);
            if (desktop.indexOf(focused) !== -1) {
                focused.focus();
            }
        }
        narrow.addListener(reorder);
        reorder();
    }

    function updateFields(survey) {
        var root = survey.root;
        var selected = selectedReason(root);
        survey.dialog.find('.wp-shared-survey-reasons label').removeClass('is-selected');
        survey.dialog.find('input[name="reason"]:checked').parent().addClass('is-selected');
        survey.dialog.find('[data-survey-for]').each(function () {
            this.hidden = this.getAttribute('data-survey-for') !== selected;
        });
        var canReadCore = window.XMLHttpRequest && 'responseURL' in window.XMLHttpRequest.prototype;
        var ready = !survey.phase && survey.feedback === null && !!window.ajaxurl && canReadCore && !!feedbackReason(root);
        survey.submit.attr('aria-disabled', ready ? 'false' : 'true');
    }

    function setPhase(survey, phase) {
        survey.phase = phase;
        var label = phase ? survey.strings[phase] : '';
        survey.widget.find('button').not(survey.submit).prop('disabled', !!phase);
        survey.dialog.find('input, textarea').prop('disabled', !!phase);
        survey.submit.text(label || survey.strings.submit);
        survey.root.querySelector('[data-survey-status]').textContent = label;
        survey.widget.attr('data-survey-busy', phase || null);
        updateFields(survey);
        if (phase) {
            survey.widget.trigger('focus');
        }
    }

    function post(survey, intent) {
        if (survey.phase) {
            return;
        }
        if (intent === 'skip' && !survey.extras.some(needsWrite)) {
            navigate(survey);
            return;
        }
        if (intent === 'submit' && (survey.submit.attr('aria-disabled') === 'true' || !survey.root.reportValidity())) {
            return;
        }
        if (!window.ajaxurl) {
            showFailure(survey, 'failure', 'survey_request_unavailable');
            return;
        }
        var data = collectRequest(survey.root, intent, survey.extras);
        survey.error.hidden = true;
        setPhase(survey, 'saving');
        $.ajax({
            url: window.ajaxurl,
            method: 'POST',
            dataType: 'json',
            data: data
        }).done(function (response) {
            finishSubmission(survey, intent, response, 'invalid_response');
        }).fail(function (xhr, status) {
            finishSubmission(survey, intent, xhr.responseJSON, xhr.status ? 'HTTP_' + xhr.status : status);
        });
    }

    function finishSubmission(survey, intent, response, fallback) {
        var result = response && response.data;
        var code = result && typeof result.code === 'string' ? result.code : fallback;
        if (response && response.success === true && result) {
            if (intent === 'skip' && result.status === 'skipped') {
                navigate(survey);
                return;
            }
            if (intent === 'submit' && (result.status === 'queued' || result.status === 'sent') &&
                typeof result.request_id === 'string' && result.request_id) {
                deactivateWithFeedback(survey, '');
                return;
            }
        }
        if (intent === 'submit' && response && response.success === false && result && result.choices_confirmed === true) {
            deactivateWithFeedback(survey, result.delivery_code || code);
            return;
        }
        showFailure(survey, 'failure', code);
    }

    function navigate(survey) {
        setPhase(survey, 'deactivating');
        window.location.assign(survey.link.href);
    }

    function deactivateWithFeedback(survey, code) {
        survey.feedback = code;
        setPhase(survey, 'deactivating');
        var target = new URL(survey.link.href);
        if (target.origin !== window.location.origin) {
            showFailure(survey, 'deactivationFailure', 'deactivation_redirect_missing');
            return;
        }
        var request;
        $.ajax({
            url: target.href,
            dataType: 'html',
            xhr: function () {
                request = $.ajaxSettings.xhr();
                return request;
            }
        }).done(function (html) {
            try {
                // Core removes the signed action from the URL and adds the deactivation notice marker on redirect.
                var finalUrl = request.responseURL && new URL(request.responseURL);
                if (!finalUrl || finalUrl.href === target.href || finalUrl.origin !== target.origin ||
                    finalUrl.pathname !== target.pathname || finalUrl.searchParams.get('deactivate') !== 'true') {
                    showFailure(survey, 'deactivationFailure', 'deactivation_redirect_missing');
                    return;
                }
                applyPluginsResponse(survey, finalUrl, new DOMParser().parseFromString(html, 'text/html'));
            } catch (error) {
                showFailure(survey, 'deactivationFailure', error.name || 'deactivation_request_failed');
            }
        }).fail(function (xhr, status) {
            showFailure(survey, 'deactivationFailure', xhr.status ? 'HTTP_' + xhr.status : status);
        });
    }

    function applyPluginsResponse(survey, address, page) {
        var nextForm = page.querySelector('#bulk-action-form');
        var row = $(nextForm).find('#the-list tr[data-plugin]:not(.plugin-update-tr)').filter(function () {
            return this.getAttribute('data-plugin') === survey.file;
        }).first();
        if (row.length && (!row.hasClass('inactive') || row.hasClass('active'))) {
            showFailure(survey, 'deactivationFailure', 'plugin_still_active');
            return;
        }
        var notice = page.querySelector('#wpbody-content #message.updated');
        var message = notice && notice.querySelector('p');
        var header = document.querySelector('.wrap > .wp-header-end');
        if (!row.length || !message || !header || !refreshPluginCounts(page)) {
            // A filtered or incomplete result can still be displayed by Core on a normal load.
            window.location.assign(address.href);
            return;
        }

        var code = survey.feedback;
        var text = code ? withCode(survey.strings.feedbackFailed, code) : survey.strings.feedbackAccepted;
        message.appendChild(document.createTextNode(' ' + text));
        if (code) {
            notice.classList.remove('updated', 'notice-success');
            notice.classList.add('notice', 'notice-warning');
        }
        var views = document.querySelector('.wrap > .subsubsub');
        var nextViews = page.querySelector('.wrap > .subsubsub');
        if (views && nextViews) {
            views.parentNode.replaceChild(nextViews, views);
        }
        // Keep the form node that Core uses to delegate Delete and bulk actions.
        $(survey.form).empty();
        while (nextForm.firstChild) {
            survey.form.appendChild(nextForm.firstChild);
        }
        $(header).siblings('#message').remove();
        header.parentNode.insertBefore(notice, header.nextSibling);
        $(document).trigger('wp-updates-notice-added');
        window.history.replaceState(window.history.state, '', address.href);
        setPhase(survey, '');
        survey.dialog.dialog('close');
        notice.setAttribute('tabindex', '-1');
        notice.focus();
    }

    function refreshPluginCounts(page) {
        var counts = window._wpUpdatesItemCounts;
        if (!counts || !counts.plugins) {
            return true;
        }
        // Core's updates.js keeps this object by reference and uses it after Delete.
        for (var i = 0; i < page.scripts.length; i++) {
            var match = /^var _wpUpdatesItemCounts = (\{[^\r\n]+\});$/m.exec(page.scripts[i].textContent);
            if (match) {
                $.extend(counts.plugins, JSON.parse(match[1]).plugins);
                return true;
            }
        }
        return false;
    }

    function showFailure(survey, key, code) {
        setPhase(survey, '');
        survey.error.hidden = false;
        survey.error.querySelector('[data-survey-error-title]').textContent = key === 'failure' ? survey.strings.failureTitle : '';
        survey.error.querySelector('[data-survey-error-message]').textContent = withCode(survey.strings[key], code);
        survey.error.focus();
    }

    function withCode(template, code) {
        return template.indexOf('{code}') === -1 ? template + ' (' + code + ')'
            : template.replace(/\{code\}/g, function () { return code; });
    }

    function needsWrite(field) {
        return !field.hasAttribute('data-survey-check-only') || field.checked;
    }

    function selectedReason(root) {
        var reason = root.querySelector('input[name="reason"]:checked');
        return reason ? reason.value : '';
    }

    function feedbackReason(root) {
        var fields = root.elements;
        var other = root.querySelector('input[name="reason"][value="other"]');
        return selectedReason(root) || (other && (fields.details.value.trim() || fields.reply_email.value.trim()) ? other.value : '');
    }

    function collectRequest(root, intent, extras) {
        var data = [
            { name: 'action', value: root.getAttribute('data-action') },
            { name: '_wpnonce', value: root.getAttribute('data-nonce') },
            { name: 'screen', value: root.getAttribute('data-screen') },
            { name: 'intent', value: intent }
        ];
        extras.forEach(function (field) {
            data.push({ name: field.name, value: field.type === 'checkbox' ? (field.checked ? '1' : '0') : field.value });
        });
        if (intent === 'submit') {
            var fields = root.elements;
            data.push(
                { name: 'reason', value: feedbackReason(root) },
                { name: 'details', value: fields.details.value },
                { name: 'reply_email', value: fields.reply_email.value },
                { name: 'include_technical_details', value: fields.include_technical_details.checked ? 'true' : 'false' }
            );
            $(root).find('[data-survey-for]:not([hidden]) :input').serializeArray().forEach(function (field) {
                data.push(field);
            });
        }
        return data;
    }
}(jQuery));
