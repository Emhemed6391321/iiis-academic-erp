{{-- Remembered filters for the studies-and-exams pages (window.PageState). A page that returns to its list finds the same filters.
     Order of precedence: the address bar (?year=..), then what this user last chose on this page, then the page's defaults.
       const f = PageState.restore('marks.sheets', { year: '', level: '' });   // on init
       PageState.save('marks.sheets', { year: this.year, level: this.level });  // on every filter change
     save() also writes the filters into the address bar (no reload), so a copied link or the browser's Back opens the same view.
     Values are strings; empty values are left out of the address bar. Keys are per user (the page passes nothing: the meta tag does). --}}
@once
<meta name="page-state-user" content="{{ auth()->id() ?? 0 }}">
<script>
    window.PageState = window.PageState || (function () {
        function user() { var m = document.querySelector('meta[name="page-state-user"]'); return m ? m.content : '0'; }
        function storeKey(key) { return 'pagestate.' + user() + '.' + key; }
        function read(key) { try { return JSON.parse(localStorage.getItem(storeKey(key)) || '{}') || {}; } catch (e) { return {}; } }
        return {
            restore: function (key, defaults) {
                var out = Object.assign({}, defaults || {}), saved = read(key), q = new URLSearchParams(location.search);
                Object.keys(out).forEach(function (k) {
                    if (q.has(k)) { out[k] = q.get(k); } else if (saved[k] !== undefined && saved[k] !== null) { out[k] = String(saved[k]); }
                });
                return out;
            },
            save: function (key, values, opts) {
                var clean = {};
                Object.keys(values || {}).forEach(function (k) { var v = values[k]; clean[k] = v === null || v === undefined ? '' : String(v); });
                try { localStorage.setItem(storeKey(key), JSON.stringify(clean)); } catch (e) {}
                if (opts && opts.url === false) { return; }
                var q = new URLSearchParams(location.search);
                Object.keys(clean).forEach(function (k) { if (clean[k] === '') { q.delete(k); } else { q.set(k, clean[k]); } });
                var s = q.toString();
                try { history.replaceState(history.state, '', location.pathname + (s ? '?' + s : '') + location.hash); } catch (e) {}
            },
            clear: function (key) { try { localStorage.removeItem(storeKey(key)); } catch (e) {} },
        };
    })();
</script>
@endonce
