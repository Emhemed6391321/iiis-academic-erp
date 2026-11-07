{{-- 002 US5 / T074: deadline banners (7, 3, 1 days and the closing notice). Computed live by GET /api/v1/deadline-banners.
     Plain DOM (no Alpine state): a failed request shows nothing and never breaks the dashboard. Dismiss is client-side only. --}}
<div id="deadline-banners" data-deadline-banners class="space-y-2" hidden></div>
<script>
(function () {
    var box = document.getElementById('deadline-banners');
    if (!box || window.__deadlineBannersLoaded) { return; }
    window.__deadlineBannersLoaded = true;

    var dismissed = [];
    try { dismissed = JSON.parse(sessionStorage.getItem('deadlineBannersDismissed') || '[]'); } catch (e) { dismissed = []; }

    var tones = {
        info: 'border-sky-300 bg-sky-50 text-sky-900',
        warning: 'border-amber-300 bg-amber-50 text-amber-900',
        danger: 'border-rose-300 bg-rose-50 text-rose-900',
        closed: 'border-slate-400 bg-slate-100 text-slate-900'
    };

    function item(key, tone, title, message) {
        var row = document.createElement('div');
        row.className = 'flex items-start justify-between gap-3 p-3 rounded-xl border text-[12px] font-bold ' + tone;
        row.setAttribute('data-deadline-item', key);
        var text = document.createElement('div');
        var strong = document.createElement('div');
        strong.textContent = title;
        var body = document.createElement('div');
        body.className = 'font-normal';
        body.textContent = message;
        text.appendChild(strong);
        text.appendChild(body);
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'shrink-0 px-2 py-1 rounded-lg text-[11px] font-bold hover:bg-white/60';
        btn.textContent = 'إخفاء';
        btn.addEventListener('click', function () {
            dismissed.push(key);
            try { sessionStorage.setItem('deadlineBannersDismissed', JSON.stringify(dismissed)); } catch (e) { /* private mode */ }
            row.remove();
            if (!box.children.length) { box.hidden = true; }
        });
        row.appendChild(text);
        row.appendChild(btn);
        return row;
    }

    fetch('/api/v1/deadline-banners', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (res) { return res.ok ? res.json() : null; })
        .then(function (data) {
            if (!data) { return; }
            (data.banners || []).forEach(function (b) {
                var key = 'open:' + b.window_id + ':' + b.days_left;
                if (dismissed.indexOf(key) !== -1) { return; }
                box.appendChild(item(key, tones[b.severity] || tones.info, b.title, b.message));
            });
            (data.closed || []).forEach(function (c) {
                var key = 'closed:' + c.window_id;
                if (dismissed.indexOf(key) !== -1) { return; }
                box.appendChild(item(key, tones.closed, 'أُغلقت الفترة: ' + c.title, c.message));
            });
            box.hidden = box.children.length === 0;
        })
        .catch(function () { /* banners are informative; the server rules are unaffected */ });
})();
</script>
