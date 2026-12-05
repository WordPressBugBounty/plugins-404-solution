/**
 * The Copy button next to the Search Console callback address (printed by GscAdminSectionRenderer with
 * onclick="abj404CopyGscUri(this)"). The label shown after copying is the button's data-abj-copied attribute.
 */
(function() {
    'use strict';

    window.abj404CopyGscUri = function(btn) {
        var code = document.getElementById('abj404-gsc-callback-uri');
        if (!code || !navigator.clipboard) { return; }
        navigator.clipboard.writeText(code.textContent.trim()).then(function() {
            var orig = btn.textContent;
            btn.textContent = btn.getAttribute('data-abj-copied') || orig;
            btn.classList.add('abj404-copy-btn--done');
            setTimeout(function() {
                btn.textContent = orig;
                btn.classList.remove('abj404-copy-btn--done');
            }, 2000);
        });
    };
}());
