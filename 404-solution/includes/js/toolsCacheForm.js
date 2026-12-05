/**
 * Cache Management card on the Tools screen: while the N-gram rebuild form submits, the button shows a
 * countdown so the click is not repeated. The form submits normally. The label comes from abj404ToolsCache.
 */
(function($) {
    'use strict';

    $(document).ready(function() {
        $('#abj404-ngram-rebuild-form').on('submit', function() {
            var btn = $('#abj404-rebuild-ngram-btn');
            var originalText = btn.val();
            var label = (window.abj404ToolsCache && window.abj404ToolsCache.rebuilding) || '';
            var countdown = 5;

            btn.prop('disabled', true);
            btn.val(label + ' (' + countdown + 's)');

            var interval = setInterval(function() {
                countdown--;
                if (countdown > 0) {
                    btn.val(label + ' (' + countdown + 's)');
                } else {
                    clearInterval(interval);
                    btn.prop('disabled', false);
                    btn.val(originalText);
                }
            }, 1000);
        });
    });
})(jQuery);
