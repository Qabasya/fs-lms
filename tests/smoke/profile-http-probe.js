/* Dev-only browser probe; excluded from release. No request/response data or identities. */
(() => {
    'use strict';
    if (!['localhost', '127.0.0.1', '[::1]'].includes(location.hostname)) return;
    if (!new URLSearchParams(location.search).has('fs_http_probe')) return;
    const actions = new Set(['get_profile_dashboard', 'get_learner_profile', 'visit_learner_profile', 'log_learner_activity', 'get_notifications_count', 'get_notifications']);
    const now = () => performance.now();
    const round = n => Number.isFinite(n) ? Math.round(n * 10) / 10 : null;
    const fetches = [];
    const original = window.fetch;
    let homeDom = null;
    let homeFrame = null;
    let screen = null;
    let finished = false;
    const started = now();
    const isAjax = url => {
        try { const u = new URL(url, location.href); return u.origin === location.origin && u.pathname.endsWith('/admin-ajax.php'); }
        catch { return false; }
    };
    const wrapper = function (input, init) {
        if (finished || !isAjax(typeof input === 'string' || input instanceof URL ? input : input?.url)) return original.apply(this, arguments);
        const body = init?.body;
        let action = null;
        if (body instanceof URLSearchParams || body instanceof FormData) action = body.get('action');
        const item = { action: actions.has(action) ? action : 'other', start: now(), headers: null, status: null, failed: false };
        fetches.push(item);
        try {
            return original.apply(this, arguments).then(res => {
                item.headers = now(); item.status = res.status; return res;
            }, err => { item.failed = true; item.headers = now(); throw err; });
        } catch (err) { item.failed = true; item.headers = now(); throw err; }
    };
    window.fetch = wrapper;
    const observer = new MutationObserver(() => {
        if (homeDom !== null) return;
        const active = document.querySelector('#profStage .prof-screen.active');
        const key = active?.dataset.screen;
        if (!['dashboard', 'student-home', 'parent-home'].includes(key) || !active.querySelector('.prof-dash-hello') || active.querySelector('.rev-loading')) return;
        screen = key;
        homeDom = now();
        // Two frames allow a paint opportunity; not an actual paint timestamp.
        requestAnimationFrame(() => requestAnimationFrame(() => { homeFrame = now(); }));
    });
    observer.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
    function report() {
        finished = true;
        observer.disconnect();
        if (window.fetch === wrapper) window.fetch = original;
        const nav = performance.getEntriesByType('navigation')[0];
        const resources = performance.getEntriesByType('resource');
        const ajax = resources.filter(r => isAjax(r.name)).sort((a,b) => a.startTime-b.startTime);
        const remaining = [...ajax];
        const requests = fetches.map(item => {
            const index = remaining.findIndex(r => r.startTime >= item.start - 2 && r.startTime <= item.start + 10);
            const entry = index < 0 ? null : remaining.splice(index,1)[0];
            return { action: item.action, status: item.status, failed: item.failed,
                start_ms: round(entry?.startTime ?? item.start), headers_ms: round(entry?.responseStart ?? item.headers),
                end_ms: round(entry?.responseEnd ?? NaN), duration_ms: round(entry?.duration ?? NaN),
                wait_ms: round(entry ? entry.responseStart-entry.requestStart : NaN), transfer_bytes: entry?.transferSize ?? null, encoded_bytes: entry?.encodedBodySize ?? null, decoded_bytes: entry?.decodedBodySize ?? null };
        });
        const timeline = ajax.map(r => [r.startTime,r.responseEnd]).flatMap(([start,end]) => [[start,1],[end,-1]]).sort((a,b) => a[0]-b[0] || a[1]-b[1]);
        let concurrent = 0, peak = 0;
        for (const [,delta] of timeline) { concurrent += delta; peak = Math.max(peak,concurrent); }
        const scripts = resources.filter(r => r.initiatorType === 'script' || /\.js(?:\?|$)/.test(r.name));
        const scriptGroups = {};
        for (const resource of scripts) {
            const url = new URL(resource.name, location.href);
            let group = 'other_local';
            if (/mathjax/i.test(url.pathname)) group = 'mathjax';
            else if (url.origin !== location.origin) group = 'external';
            else if (url.pathname.includes('/wp-content/plugins/fs-lms/')) group = 'fs_lms';
            else if (url.pathname.includes('/wp-content/plugins/woocommerce/')) group = 'woocommerce';
            else if (url.pathname.includes('/wp-content/plugins/')) group = 'other_plugins';
            else if (url.pathname.includes('/wp-content/themes/')) group = 'theme';
            else if (url.pathname.includes('/wp-includes/') || url.pathname.includes('/wp-admin/')) group = 'wordpress_core';
            const g = scriptGroups[group] ||= { count: 0, transferred: 0, encoded: 0, last_end_ms: 0 };
            g.count++; g.transferred += resource.transferSize; g.encoded += resource.encodedBodySize;
            g.last_end_ms = round(Math.max(g.last_end_ms, resource.responseEnd));
        }
        const result = {
            screen, visibility: document.visibilityState, probe_start_ms: round(started),
            navigation_ms: nav ? { ttfb: round(nav.responseStart-nav.startTime), server_wait: round(nav.responseStart-nav.requestStart), html_end: round(nav.responseEnd), dom_content_loaded: round(nav.domContentLoadedEventEnd), load: round(nav.loadEventEnd), transfer_bytes: nav.transferSize } : null,
            home_dom_ms: round(homeDom ?? NaN), home_frame_ms: round(homeFrame ?? NaN),
            ajax_count: ajax.length, tracked_fetches: fetches.length, unmatched_ajax: remaining.length, peak_ajax_concurrency: peak,
            last_ajax_end_ms: ajax.length ? round(Math.max(...ajax.map(r => r.responseEnd))) : null,
            script_groups: scriptGroups, script_count: scripts.length, script_transfer_bytes: scripts.reduce((sum,r) => sum+r.transferSize,0), requests,
        };
        const out = document.createElement('pre'); out.id = 'fs-http-probe-result'; out.hidden = true;
        out.textContent = JSON.stringify(result); document.body.append(out);
        console.log('FS HTTP probe', JSON.stringify(result));
    }
    const timer = setInterval(() => {
        const latest = Math.max(homeFrame ?? 0, ...fetches.map(r => r.headers ?? now()));
        if ((homeFrame !== null && document.readyState === 'complete' && now()-latest >= 1000) || now()-started > 15000) {
            clearInterval(timer); report();
        }
    }, 100);
})();
