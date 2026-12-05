/**
 * Draw the Redirects and Captured URLs rings from the published snapshot.
 * The exact counts and shares remain visible in the adjacent HTML breakdowns.
 */
(function () {
    'use strict';

    function chartDataUnusableMessage() {
        if (window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function') {
            return window.wp.i18n.__('Could not load chart data. Reload this page and try again.', '404-solution');
        }
        return 'Could not load chart data. Reload this page and try again.';
    }

    function readConfig(canvas) {
        var raw = canvas.getAttribute('data-abj-composition');
        try {
            return JSON.parse(raw);
        } catch (error) {
            window.console.error('404 Solution: invalid data-abj-composition JSON', error);
            canvas.title = chartDataUnusableMessage();
            return null;
        }
    }

    function drawRing(canvas) {
        if (window.Chart.getChart(canvas)) {
            return;
        }
        var config = readConfig(canvas);
        if (!config) {
            return;
        }
        var total = config.counts.reduce(function (sum, count) { return sum + count; }, 0);
        var empty = total === 0;
        var style = window.getComputedStyle(canvas);
        var colors = config.colors.map(function (color) {
            return style.getPropertyValue('--abj404-stats-' + color).trim();
        });
        new window.Chart(canvas, {
            type: 'doughnut',
            data: {
                labels: empty ? [] : config.labels,
                datasets: [{
                    data: empty ? [1] : config.counts,
                    backgroundColor: empty ? [style.getPropertyValue('--abj404-border').trim()] : colors,
                    borderColor: style.getPropertyValue('--abj404-card-bg').trim(),
                    borderWidth: empty ? 0 : 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '70%',
                animation: false,
                plugins: {
                    legend: { display: false },
                    tooltip: { enabled: !empty }
                }
            }
        });
    }

    function drawRings() {
        if (window.Chart) {
            document.querySelectorAll('canvas[data-abj-composition]').forEach(drawRing);
        }
    }

    document.addEventListener('abj404ChartJsLoaded', drawRings);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', drawRings);
    } else {
        drawRings();
    }
})();
