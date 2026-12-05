/**
 * Setup wizard modal behavior: Skip and Escape dismiss it over admin-ajax, Save submits its form, Tab stays
 * inside the dialog, and the email-alert question follows the logging answer.
 *
 * Enqueued in the footer on the plugin's admin pages while the wizard is due; the modal markup is printed on
 * admin_footer, which WordPress runs before it prints footer scripts.
 */
(function() {
    // Translated strings, printed by wp_localize_script (SetupWizardPresenter::enqueueAssets).
    var text = window.abj404SetupWizard || {};

    var overlay = document.getElementById('abj404-setup-wizard');
    var dialog = overlay ? overlay.querySelector('.abj404-setup-modal') : null;
    var skipBtn = document.getElementById('abj404-setup-skip');
    var saveBtn = document.querySelector('.abj404-setup-primary');
    var form = document.querySelector('#abj404-setup-wizard form');

    // Bug #9 fix: Null check for nonce element
    var nonceEl = document.getElementById('abj404_setup_wizard_nonce');
    var nonce = nonceEl ? nonceEl.value : '';

    // Bug #26 fix: Track dismiss state to prevent multiple calls
    var isDismissing = false;
    var isSubmitting = false;

    // Return focus to whatever had it before the dialog opened.
    var previouslyFocused = document.activeElement;

    function dismissWizard() {
        // Bug #26 fix: Prevent multiple rapid dismissals
        if (isDismissing) {
            return;
        }
        isDismissing = true;

        // Disable buttons to prevent further clicks
        if (skipBtn) skipBtn.disabled = true;

        // Remove modal immediately
        document.removeEventListener('keydown', onKeydown);
        document.removeEventListener('focusin', onFocusIn);
        if (overlay) {
            overlay.remove();
        }
        if (previouslyFocused && document.body.contains(previouslyFocused) && previouslyFocused.focus) {
            previouslyFocused.focus();
        }

        // Bug #9 fix: Don't send AJAX if no nonce
        if (!nonce) {
            showToast(text.missingNonceMessage);
            return;
        }

        // Fire AJAX to mark as complete with error handling
        var xhr = new XMLHttpRequest();
        xhr.open('POST', ajaxurl, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        // The toast stays a fixed sentence (no new admin surface); the
        // status and body excerpt that explain a failure go to the console.
        function recordDismissalFailure(parseError) {
            if (window.console && window.console.warn) {
                window.console.warn('404 Solution: setup wizard dismissal failed', {
                    status: xhr.status,
                    statusText: xhr.statusText,
                    responseExcerpt: String(xhr.responseText || '').substring(0, 200),
                    parseError: parseError ? String(parseError.message || parseError) : ''
                });
            }
        }
        xhr.onload = function() {
            if (xhr.status !== 200) {
                recordDismissalFailure(null);
                showToast(text.dismissalFailedMessage);
                return;
            }
            try {
                var response = JSON.parse(xhr.responseText);
                if (!response.success) {
                    var msg = response.data && response.data.message ? response.data.message : '';
                    showToast(text.dismissalPrefix + msg + text.dismissalSuffix);
                }
            } catch (e) {
                recordDismissalFailure(e);
                showToast(text.dismissalFailedMessage);
            }
        };
        xhr.onerror = function() {
            showToast(text.networkErrorMessage);
        };
        xhr.send('action=abj404_dismiss_setup_wizard&nonce=' + encodeURIComponent(nonce));
    }

    function showToast(message) {
        // Remove any existing toast
        var existingToast = document.querySelector('.abj404-toast');
        if (existingToast) {
            existingToast.remove();
        }

        // Create toast element using DOM methods
        var toast = document.createElement('div');
        toast.className = 'abj404-toast';
        toast.setAttribute('role', 'alert');

        var toastCloseBtn = document.createElement('button');
        toastCloseBtn.className = 'abj404-toast-close';
        toastCloseBtn.setAttribute('aria-label', text.closeLabel);
        toastCloseBtn.textContent = '\u00D7';
        toastCloseBtn.onclick = function() { toast.remove(); };

        var textNode = document.createTextNode(message);

        toast.appendChild(toastCloseBtn);
        toast.appendChild(textNode);
        document.body.appendChild(toast);

        // Auto-remove after 10 seconds
        setTimeout(function() {
            if (toast && toast.parentNode) {
                toast.remove();
            }
        }, 10000);
    }

    function showSavingOverlay() {
        // Bug #26 fix: Prevent multiple submissions
        if (isSubmitting) {
            return false;
        }
        isSubmitting = true;

        // Disable buttons
        if (saveBtn) saveBtn.disabled = true;
        if (skipBtn) skipBtn.disabled = true;

        // Bug #19 fix: Use DOM methods instead of innerHTML
        var loadingOverlay = document.createElement('div');
        loadingOverlay.className = 'abj404-setup-loading';

        var spinner = document.createElement('div');
        spinner.className = 'abj404-setup-spinner';
        loadingOverlay.appendChild(spinner);

        var loadingText = document.createElement('span');
        loadingText.textContent = text.savingLabel;
        loadingOverlay.appendChild(loadingText);

        if (dialog) {
            dialog.appendChild(loadingOverlay);
        }
    }

    // Keyboard behavior of a modal dialog: Escape dismisses, Tab stays inside.
    function focusableElements() {
        if (!dialog) {
            return [];
        }
        var nodes = dialog.querySelectorAll('a[href], button, input, select, textarea, [tabindex]');
        return Array.prototype.filter.call(nodes, function(el) {
            return !el.disabled && el.tabIndex >= 0 && el.offsetParent !== null;
        });
    }

    function onKeydown(event) {
        if (event.key === 'Escape' || event.key === 'Esc') {
            if (!isSubmitting) {
                event.preventDefault();
                dismissWizard();
            }
            return;
        }
        if (event.key !== 'Tab') {
            return;
        }
        var items = focusableElements();
        if (items.length === 0) {
            event.preventDefault();
            return;
        }
        var first = items[0];
        var last = items[items.length - 1];
        var active = document.activeElement;
        if (!dialog.contains(active) || active === dialog) {
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        } else if (event.shiftKey && active === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && active === last) {
            event.preventDefault();
            first.focus();
        }
    }

    // Page scripts (the redirects table focuses its filter box once it loads) can move
    // focus behind the modal after it opens; a modal dialog keeps focus inside itself.
    function onFocusIn(event) {
        if (dialog && !dialog.contains(event.target)) {
            dialog.focus();
        }
    }

    // Email alerts (q3) are about captured 404s, so they follow the logging answer (q2).
    var q3Group = document.getElementById('abj404-setup-q3-group');
    var q3Note = document.getElementById('abj404-setup-q3-unavailable');
    var q3Radios = form ? form.querySelectorAll('input[name="abj404_setup_q3"]') : [];
    var q2Radios = form ? form.querySelectorAll('input[name="abj404_setup_q2"]') : [];
    var q3Remembered = '';

    function selectedValue(radios) {
        for (var i = 0; i < radios.length; i++) {
            if (radios[i].checked) {
                return radios[i].value;
            }
        }
        return '';
    }

    function setQ3Value(value) {
        for (var i = 0; i < q3Radios.length; i++) {
            q3Radios[i].checked = (q3Radios[i].value === value);
        }
    }

    function syncAlertQuestion() {
        if (!q3Group) {
            return;
        }
        var logging = selectedValue(q2Radios) !== 'no';
        if (!logging && !q3Group.disabled) {
            q3Remembered = selectedValue(q3Radios);
            setQ3Value('no');
        } else if (logging && q3Group.disabled && q3Remembered !== '') {
            setQ3Value(q3Remembered);
        }
        q3Group.disabled = !logging;
        if (q3Note) {
            q3Note.hidden = logging;
        }
    }

    for (var i = 0; i < q2Radios.length; i++) {
        q2Radios[i].addEventListener('change', syncAlertQuestion);
    }
    syncAlertQuestion();

    document.addEventListener('keydown', onKeydown);
    document.addEventListener('focusin', onFocusIn);
    if (dialog) {
        dialog.focus();
    }

    if (skipBtn) {
        skipBtn.addEventListener('click', dismissWizard);
    }
    if (form) {
        form.addEventListener('submit', showSavingOverlay);
    }
})();
