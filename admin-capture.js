(() => {
    const config = window.wprpAdminCapture;
    if (!config) return;
    const ajax = new URL(config.ajax, location.href);
    const post = new URL(config.post, location.href);
    const rest = new URL(config.rest, location.href);
    const send = window.fetch && window.fetch.bind(window);
    const live = () => Date.now() < config.expires * 1000;
    const traceable = value => {
        if (!live()) return false;
        let url;
        try { url = new URL(value, location.href); } catch { return false; }
        if (url.origin !== location.origin) return false;
        if (url.pathname === ajax.pathname) return true;
        const route = rest.searchParams.has('rest_route') ?
            url.searchParams.get('rest_route') :
            (url.pathname.startsWith(rest.pathname) ? '/' + url.pathname.slice(rest.pathname.length) : null);
        return route && config.bases.some(base => route === base || route.startsWith(base + '/'));
    };
    const timing = (id, started) => {
        if (!send || !id || !live()) return;
        const body = new URLSearchParams({
            action: 'wprp_admin_duration', id, editor: config.token,
            duration: (performance.now() - started).toFixed(1)
        });
        const submit = attempt => send(ajax, {method: 'POST', credentials: 'same-origin', body, keepalive: true})
            .then(response => {
                if (response.status === 409 && attempt < 2 && live()) {
                    setTimeout(() => submit(attempt + 1), 400 * (attempt + 1));
                }
            }).catch(() => {});
        submit(0);
    };

    if (send) window.fetch = function (input, options) {
        const url = input instanceof Request ? input.url : input;
        if (!traceable(url)) return send(input, options);
        const headers = new Headers(options && options.headers !== undefined ?
            options.headers : (input instanceof Request ? input.headers : undefined));
        headers.set('X-WPRP-Editor', config.token);
        const started = performance.now();
        return send(input, {...options, headers}).then(response => {
            // Fetch resolves when response headers are available.
            timing(response.headers.get('X-WPRP-Request-ID'), started);
            return response;
        });
    };

    const xhr = XMLHttpRequest.prototype;
    const open = xhr.open;
    const transmit = xhr.send;
    const targets = new WeakMap();
    xhr.open = function (method, url, ...args) {
        if (traceable(url)) targets.set(this, true);
        else targets.delete(this);
        return open.call(this, method, url, ...args);
    };
    xhr.send = function (...args) {
        if (targets.has(this) && live()) {
            this.setRequestHeader('X-WPRP-Editor', config.token);
            const started = performance.now();
            this.addEventListener('readystatechange', function onHeaders() {
                if (this.readyState < 2) return;
                this.removeEventListener('readystatechange', onHeaders);
                timing(this.getResponseHeader('X-WPRP-Request-ID'), started);
            });
        }
        return transmit.apply(this, args);
    };

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!config.write || !live() || form.id !== 'post' || form.method.toLowerCase() !== 'post') return;
        const url = new URL(form.action, location.href);
        if (url.origin !== location.origin || url.pathname !== post.pathname) return;
        url.searchParams.set('wprp_editor', config.token);
        form.action = url.href;
    }, true);
})();
