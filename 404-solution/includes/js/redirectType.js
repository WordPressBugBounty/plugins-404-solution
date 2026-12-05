/**
 * The redirect type picker: marks the clicked button active and copies its code into the hidden #code input.
 * The buttons are printed by View_RedirectTypeUI with onclick="abj404SelectRedirectType(this)".
 */
(function() {
    'use strict';

    window.abj404SelectRedirectType = function(btn) {
        var grid = btn.closest('.abj404-redirect-type-grid');
        if (!grid) { return; }
        grid.querySelectorAll('.abj404-redirect-type-btn').forEach(function(b) {
            b.classList.remove('abj404-redirect-type-btn--active');
        });
        btn.classList.add('abj404-redirect-type-btn--active');
        var hidden = document.getElementById('code');
        if (hidden) {
            hidden.value = btn.dataset.code;
            if (typeof jQuery !== 'undefined') { jQuery('#code').trigger('change'); }
        }
    };
}());
