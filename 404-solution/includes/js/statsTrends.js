/**
 * Stats page: Trend Analytics line charts.
 *
 * Uses Chart.js (bundled with the plugin at includes/js/lib/ and enqueued
 * as a hard dependency by AdminAssetEnqueuer), then fetches abj404getTrendData
 * for the selected period (7 / 30 / 90 days) and renders one chart with
 * three series: 404 hits, redirects, new captures.
 *
 * Reads ajaxUrl, nonce, and translatable labels from a JSON blob on
 * the configuration carrier element's `data-abj-trends` attribute
 * (#abj404-trends-config). On 403 (expired nonce), refreshes via
 * window.abj404NonceRefresh and retries once.
 */
(function () {
    'use strict';

    function readConfig() {
        var el = document.getElementById('abj404-trends-config');
        if (!el) {
            return null;
        }
        var raw = el.getAttribute('data-abj-trends');
        if (!raw) {
            return null;
        }
        try {
            return JSON.parse(raw);
        } catch (e) {
            // Malformed config JSON (encoding issue, WAF/proxy mangling the
            // attribute) previously left the panel stuck on "Loading chart
            // data..." forever with nothing in the console to diagnose. Log
            // for diagnosis and surface the same recoverable error panel
            // fetchAndRender()/loadChartJs() use for other failure modes.
            if (window.console && window.console.error) {
                window.console.error('404 Solution: abj404-trends-config data-abj-trends attribute is not valid JSON', raw, e);
            }
            var loadEl = document.querySelector('.abj404-trends-loading');
            if (loadEl) { loadEl.style.display = 'none'; }
            var errEl = document.getElementById('abj404-trends-error');
            if (errEl) { errEl.style.display = ''; }
            return null;
        }
    }

    var cfg = null;
    var nonce = '';
    var chartInstance = null;
    var requestedRender = 0;
    var loadState = 'idle';

    // Trend data is a lighter read (three small aggregate series) than the
    // one-shot admin actions elsewhere in this bundle, so a shorter bound is
    // reasonable while still tolerating a slow-but-working shared host. A
    // stalled response must not hold the loading state / browser resources
    // open forever (M501).
    var TREND_DATA_TIMEOUT_MS = 20000;

    /**
     * @param {function(): void} cb Runs when Chart.js is available.
     * @param {function(): void} [onUnavailable] Runs instead when it is not.
     */
    function loadChartJs(cb, onUnavailable) {
        // Chart.js is bundled with the plugin and enqueued as a hard dependency
        // (see AdminAssetEnqueuer::addScripts), so window.Chart is already
        // defined by the time this runs. We dispatch abj404ChartJsLoaded so
        // statsCompositionCharts.js renders too, regardless of script order.
        if (window.Chart) {
            document.dispatchEvent(new Event('abj404ChartJsLoaded'));
            cb();
            return;
        }
        // Defensive: if the bundled library somehow failed to load, surface the
        // trends error panel instead of silently rendering nothing.
        var loadEl = document.querySelector('.abj404-trends-loading');
        if (loadEl) { loadEl.style.display = 'none'; }
        var errEl = document.getElementById('abj404-trends-error');
        if (errEl) { errEl.style.display = ''; }
        if (onUnavailable) { onUnavailable(); }
    }

    function chartSeries() {
        return [
            { key: 'hits_redirect', label: cfg.labelRedirect, color: 'redirect', dash: [] },
            // Chart.js draws datasets back to front. Put the dashed series
            // over the 404 line, since the endpoint returns the same counts.
            { key: 'new_captures', label: cfg.labelCapture, color: 'capture', dash: [4, 4] },
            { key: 'hits_404', label: cfg.label404, color: 'not-found', dash: [] }
        ];
    }

    // A guide makes it easy to see the selected day even when it has few hits.
    function dayGuide(color) {
        return {
            id: 'abj404TrendDayGuide',
            afterDatasetsDraw: function (chart) {
                var point = chart.tooltip.getActiveElements()[0];
                if (!point) { return; }
                var x = point.element.x;
                var area = chart.chartArea;
                var ctx = chart.ctx;
                ctx.save();
                ctx.strokeStyle = color;
                ctx.setLineDash([3, 3]);
                ctx.beginPath();
                ctx.moveTo(x, area.top);
                ctx.lineTo(x, area.bottom);
                ctx.stroke();
                ctx.restore();
            }
        };
    }

    function buildChart(rows, series) {
        var canvas = document.getElementById('abj404-chart-trend');
        if (!canvas) { return null; }
        var style = window.getComputedStyle(canvas);
        var muted = style.getPropertyValue('--abj404-text-muted').trim();
        var datasets = series.map(function (item) {
            var color = style.getPropertyValue('--abj404-stats-' + item.color).trim();
            return {
                label: item.label,
                data: rows.map(function (row) { return row[item.key]; }),
                borderColor: color, backgroundColor: color, borderDash: item.dash,
                borderWidth: 2, pointRadius: 0, pointHoverRadius: 4, tension: 0.25
            };
        });
        return new window.Chart(canvas, {
            type: 'line',
            data: {
                labels: rows.map(function (row) { return row.date; }),
                datasets: datasets
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'index', axis: 'x', intersect: false },
                plugins: {
                    legend: {
                        align: 'start',
                        labels: { color: style.getPropertyValue('--abj404-text').trim(), boxWidth: 18 }
                    },
                    tooltip: { position: 'nearest' }
                },
                scales: {
                    x: { grid: { display: false }, ticks: { color: muted, maxRotation: 0, maxTicksLimit: 9 } },
                    y: {
                        beginAtZero: true,
                        grid: { color: style.getPropertyValue('--abj404-border').trim() },
                        ticks: { color: muted, precision: 0 }
                    }
                }
            },
            plugins: [dayGuide(muted)]
        });
    }

    function renderExactValues(rows, series) {
        var body = document.getElementById('abj404-trend-values-body');
        if (!body) { return; }
        body.textContent = '';
        rows.forEach(function (day) {
            var row = body.insertRow();
            var date = document.createElement('th');
            date.scope = 'row';
            date.textContent = day.date;
            row.appendChild(date);
            series.forEach(function (item) {
                row.insertCell().textContent = day[item.key];
            });
        });
    }

    function getSelectedDays() {
        var radios = document.querySelectorAll('input[name=abj404_trend_period]');
        for (var i = 0; i < radios.length; i++) {
            if (radios[i].checked) {
                return parseInt(radios[i].value, 10);
            }
        }
        return 30;
    }

    function fetchTrendData(days, allowRetry) {
        // Each call (including the nonce-refresh retry below) gets its own
        // bounded controller so a stalled admin-ajax response cannot hold
        // the loading state open forever (M501). Abort surfaces as a
        // rejection that flows through the same generic .catch() in
        // fetchAndRender() already used for every other fetch failure.
        var controller = new AbortController();
        var timeoutId = setTimeout(function () { controller.abort(); }, TREND_DATA_TIMEOUT_MS);
        // ajax-direct-approved: trend chart endpoint streams a GET response and owns nonce-refresh retry handling locally.
        return fetch(cfg.ajaxUrl + '?action=abj404getTrendData&nonce=' + encodeURIComponent(nonce) + '&days=' + days, { signal: controller.signal }) // allow-direct-network: trend chart endpoint; no project-wide adapter exists for this AJAX surface
            .then(function (r) {
                clearTimeout(timeoutId);
                // B20: a 12-24h-idle nonce expires; admin-ajax replies 403.
                // Mint a fresh nonce via the shared refresh helper (if loaded)
                // and retry once. allowRetry guards against an infinite loop.
                if (r.status === 403 && allowRetry !== false && window.abj404NonceRefresh) {
                    return window.abj404NonceRefresh.fetchFresh().then(function (freshNonces) {
                        if (freshNonces && freshNonces['abj404_trendData']) {
                            nonce = freshNonces['abj404_trendData'];
                        }
                        return fetchTrendData(days, false);
                    });
                }
                // Shared seam (abj404-admin-ajax.js): a non-JSON reply (WAF or
                // gateway page) keeps its status and body in the console instead
                // of surfacing as a bare SyntaxError. Guarded so a missing asset
                // degrades to the plain parse.
                return (typeof abj404AdminFetchJson === 'function')
                    ? abj404AdminFetchJson(r, 'trend-data')
                    : r.json();
            })
            .catch(function (e) {
                clearTimeout(timeoutId);
                throw e;
            });
    }

    function recordTrendFailure(details) {
        if (typeof abj404AdminRecordFetchFailure === 'function') {
            abj404AdminRecordFetchFailure('trend-data', details);
        } else if (window.console && window.console.warn) {
            window.console.warn('404 Solution: trend data request failed', details);
        }
    }

    /**
     * @param {function(): void} [onSettled] Runs once the charts or the
     *     error panel are showing; the first render passes the admin ready
     *     release.
     */
    function fetchAndRender(onSettled) {
        loadState = 'loading';
        var settle = function () { if (onSettled) { onSettled(); } };
        var render = ++requestedRender;
        var days = getSelectedDays();
        var loadEl   = document.querySelector('.abj404-trends-loading');
        var errEl    = document.getElementById('abj404-trends-error');
        var chartsEl = document.getElementById('abj404-trends-charts');
        if (loadEl)   { loadEl.style.display = ''; }
        if (errEl)    { errEl.style.display = 'none'; }
        if (chartsEl) { chartsEl.style.display = 'none'; }
        if (chartInstance) {
            chartInstance.destroy();
            chartInstance = null;
        }
        fetchTrendData(days, true)
            .then(function (resp) {
                if (render !== requestedRender) { return; }
                if (loadEl) { loadEl.style.display = 'none'; }
                if (!resp || !resp.success || !Array.isArray(resp.data)) {
                    loadState = 'error';
                    recordTrendFailure({
                        serverMessage: (resp && resp.data && typeof resp.data.message === 'string')
                            ? resp.data.message : 'unexpected response shape: ' + typeof resp
                    });
                    if (errEl) { errEl.style.display = ''; }
                    return;
                }
                var series = chartSeries();
                renderExactValues(resp.data, series);
                if (chartsEl) { chartsEl.style.display = ''; }
                chartInstance = buildChart(resp.data, series);
                loadState = 'ready';
            })
            .catch(function (reason) {
                recordTrendFailure({ error: reason });
                if (render !== requestedRender) { return; }
                loadState = 'error';
                if (chartsEl) { chartsEl.style.display = 'none'; }
                if (loadEl) { loadEl.style.display = 'none'; }
                if (errEl)  { errEl.style.display  = ''; }
            })
            .then(settle, function (renderError) {
                loadState = 'error';
                settle();
                throw renderError;
            });
    }

    function onPeriodChange() { fetchAndRender(); }

    document.addEventListener('DOMContentLoaded', function () {
        if (cfg) { return; }
        cfg = readConfig();
        if (!cfg) {
            return;
        }
        nonce = cfg.nonce || '';
        var card = document.getElementById('abj404-trends-config').closest('.abj404-card');
        // The accordion owns pointer, keyboard, Expand All and restored state.
        // Observe its disclosure instead of loading an invisible chart and
        // blocking the already-rendered Statistics cards on another request.
        var loadDisclosedTrends = function () {
            if (card && !card.classList.contains('expanded')) { return; }
            if (loadState !== 'idle' && loadState !== 'error') { return; }
            loadState = 'loading';
            // Initially visible charts still participate in first-render
            // readiness. A later disclosure cannot revoke a fired signal.
            var releaseReady = (window.ABJ404 && window.ABJ404.adminReady)
                ? window.ABJ404.adminReady.hold('stats-trends') : function () {};
            loadChartJs(function () { fetchAndRender(releaseReady); }, function () {
                loadState = 'error';
                releaseReady();
            });
        };
        if (card) {
            new MutationObserver(loadDisclosedTrends).observe(card, { attributes: true, attributeFilter: ['class'] });
        }
        loadDisclosedTrends();
        document.querySelectorAll('input[name=abj404_trend_period]').forEach(function (r) {
            r.addEventListener('change', onPeriodChange);
        });
    });
})();
