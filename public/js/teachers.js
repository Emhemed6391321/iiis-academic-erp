/* Shared helpers of the teachers department pages (feature 010): one way to call the API and one way to read its errors. */
window.TeachersApi = (function () {
    var HEADERS = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

    /* a date after Arabic text is drawn reversed; isolate characters work inside x-text, where a span cannot */
    function isolate(text) { return String(text).replace(/\d{4}-\d{2}-\d{2}( \d{2}:\d{2})?/g, '\u2066$&\u2069'); }

    function explain(status, body) {
        // the server's 404 text names a PHP class
        if (status === 404) { return 'السجل غير موجود أو لا يتبع فرعك. حدّث الصفحة.'; }
        var parts = [(body.message || '').replace(/\s*\(and \d+ more errors?\)/, '')];
        Object.values(body.errors || {}).forEach(function (v) {
            [].concat(v).forEach(function (line) { if (typeof line === 'string' && parts.join(' ').indexOf(line) === -1) { parts.push(line); } });
        });
        var text = parts.filter(Boolean).join(' ');
        if (text) { return isolate(text); }
        if (status === 401 || status === 419) { return 'انتهت الجلسة. سجّل الدخول من جديد.'; }
        if (status === 429) { return 'طلبات كثيرة متتالية. انتظر دقيقة ثم أعد المحاولة.'; }
        return 'تعذر تنفيذ العملية. أعد المحاولة.';
    }

    /* Resolves to the response's `data`; rejects with an Error whose message is ready to show. */
    async function call(method, path, payload) {
        var options = { method: method, credentials: 'same-origin', headers: Object.assign({}, HEADERS) };
        if (payload instanceof FormData) {
            options.body = payload;
        } else if (payload !== undefined) {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(payload);
        }
        var res;
        try { res = await fetch('/api/v1/teachers' + path, options); } catch (e) { throw new Error('تعذر الاتصال بالخادم. أعد المحاولة.'); }
        var body = await res.json().catch(function () { return {}; });
        if (!res.ok || body.success === false) {
            var error = new Error(explain(res.status, body));
            error.status = res.status; error.code = body.code; error.errors = body.errors || {};
            throw error;
        }
        api.message = isolate(body.message || '');
        return body.data;
    }

    function query(values) {
        var q = new URLSearchParams();
        Object.keys(values || {}).forEach(function (k) { var v = values[k]; if (v !== '' && v !== null && v !== undefined && v !== false) { q.set(k, v === true ? '1' : v); } });
        var s = q.toString();
        return s ? '?' + s : '';
    }

    var api = {
        message: '', // the message of the last successful call
        query: query,
        isolate: isolate,
        get: function (path, values) { return call('GET', path + query(values)); },
        post: function (path, payload) { return call('POST', path, payload || {}); },
        put: function (path, payload) { return call('PUT', path, payload || {}); },
        upload: function (path, form) { return call('POST', path, form); },
    };
    return api;
})();

/* Spread into a page's Alpine state: `...teachersPage()`. run() shows the error or the success message above the page. */
window.teachersPage = function () {
    return {
        busy: false, error: '', notice: '',
        async run(work, success) {
            if (this.busy) { return false; }
            this.busy = true; this.error = ''; this.notice = '';
            try {
                await work();
                if (success !== false) { this.notice = success || window.TeachersApi.message; }
                return true;
            } catch (e) {
                this.error = e.message;
                window.scrollTo(0, 0);
                return false;
            } finally {
                this.busy = false;
            }
        },
    };
};

/* The tab bar scrolls sideways on a narrow screen: bring the open tab into it, without scrolling the page. */
(function () {
    var nav = document.querySelector('.t-nav');
    var tab = nav && nav.querySelector('[aria-current]');
    if (!tab) { return; }
    var bar = nav.getBoundingClientRect(), box = tab.getBoundingClientRect();
    nav.scrollLeft += (box.left + box.width / 2) - (bar.left + bar.width / 2);
})();
