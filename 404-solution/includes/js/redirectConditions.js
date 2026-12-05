/**
 * Add and remove the condition rows of the redirect form.
 *
 * The markup is printed by View_RedirectConditions: a container
 * (#abj404-conditions-container, whose data-abj-initial-index is the index the next new row gets), a
 * <template id="abj404-condition-row-template"> holding one row with __IDX__ where the index goes,
 * and buttons that call abj404AddConditionRow() and abj404RemoveConditionRow(this).
 */
(function() {
    'use strict';

    var nextIndex = null;

    function container() {
        return document.getElementById('abj404-conditions-container');
    }

    function updateSortOrders() {
        var rows = document.querySelectorAll('#abj404-conditions-container .abj404-condition-row');
        for (var i = 0; i < rows.length; i++) {
            var so = rows[i].querySelector('.abj404-condition-sort-order');
            if (so) { so.value = String(i); }
        }
    }

    window.abj404AddConditionRow = function() {
        var template = document.getElementById('abj404-condition-row-template');
        var target = container();
        if (!template || !target) { return; }
        if (nextIndex === null) {
            nextIndex = parseInt(target.getAttribute('data-abj-initial-index'), 10);
            if (isNaN(nextIndex)) { nextIndex = target.querySelectorAll('.abj404-condition-row').length; }
        }
        var div = document.createElement('div');
        div.innerHTML = template.innerHTML.replace(/__IDX__/g, String(nextIndex));
        while (div.firstChild) {
            target.appendChild(div.firstChild);
        }
        updateSortOrders();
        nextIndex++;
    };

    window.abj404RemoveConditionRow = function(btn) {
        var row = btn.closest('.abj404-condition-row');
        if (row) {
            row.parentNode.removeChild(row);
            updateSortOrders();
        }
    };
}());
