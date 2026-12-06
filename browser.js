(() => {
    const config = window.wprpCapture;
    if (!config || !window.performance || !window.fetch) return;

    const stripParameters = value => {
        const url = new URL(value, location.href);
        return (url.protocol === 'https:' || url.protocol === 'http:') ?
            '//' + url.host + url.pathname : '';
    };

    const collect = () => {
        const navigation = performance.getEntriesByType('navigation')[0];
        const resources = performance.getEntriesByType('resource')
            .filter(entry => !entry.name.includes('/wp-request-profiler/browser.js'))
            .map(entry => ({
                url: stripParameters(entry.name),
                initiator: entry.initiatorType,
                duration_ms: Math.round(entry.duration * 10) / 10,
                start_ms: Math.round(entry.startTime),
                render_blocking: entry.renderBlockingStatus === 'blocking',
                transfer_bytes: entry.transferSize || null
            }))
            .filter(entry => entry.url && entry.url.length <= 384)
            .sort((a, b) => b.duration_ms - a.duration_ms);
        const stylesheetOrScript = entry =>
            /\.(css|m?js)$/i.test(entry.url) || entry.initiator === 'script' || entry.initiator === 'css';
        const selected = new Set([...resources.slice(0, 50), ...resources.filter(stylesheetOrScript).slice(0, 120)]);
        const data = {
            ttfb_ms: navigation && navigation.responseStart > 0 ? navigation.responseStart - navigation.startTime : null,
            dom_ms: navigation ? navigation.domContentLoadedEventEnd : null,
            load_ms: navigation ? navigation.loadEventEnd : null,
            resources: [...selected]
        };
        const body = new URLSearchParams({
            action: 'wprp_browser',
            id: config.id,
            nonce: config.nonce,
            expires: config.expires,
            admin: config.admin ? '1' : '0',
            data: JSON.stringify(data)
        });
        fetch(config.endpoint, {method: 'POST', credentials: 'same-origin', body, referrerPolicy: 'no-referrer'})
            .catch(() => {});
    };

    if (document.readyState === 'complete') setTimeout(collect, 0);
    else window.addEventListener('load', () => setTimeout(collect, 0), {once: true});
})();
