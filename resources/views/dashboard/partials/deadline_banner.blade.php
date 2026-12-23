{{-- 002 US5 / T074: deadline banners (7, 3, 1 days and the closing notice). Computed live by GET /api/v1/deadline-banners.
     Plain DOM (no Alpine state): a failed request shows nothing and never breaks the dashboard. Dismiss is client-side only.
     One box for the windows that end soon and one for those just closed, one line per window. --}}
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
        closed: 'border-slate-300 bg-slate-50 text-slate-800'
    };
    var rank = { info: 1, warning: 2, danger: 3 };

    // One box: a heading, one line per window, an optional footer, and one «إخفاء» for the whole box.
    // The key changes when the list changes (a new window, fewer days left), so a hidden box comes back then.
    function card(key, tone, heading, lines, footer) {
        var wrap = document.createElement('div');
        wrap.className = 'p-3 rounded-xl border text-[0.75rem] ' + tone;
        wrap.setAttribute('data-deadline-item', key);

        var head = document.createElement('div');
        head.className = 'flex items-center justify-between gap-3';
        var title = document.createElement('div');
        title.className = 'font-bold';
        title.textContent = heading;
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'shrink-0 px-2 py-0.5 rounded-lg text-[0.6875rem] font-bold hover:bg-white/60';
        btn.textContent = 'إخفاء';
        btn.addEventListener('click', function () {
            dismissed.push(key);
            try { sessionStorage.setItem('deadlineBannersDismissed', JSON.stringify(dismissed)); } catch (e) { /* private mode */ }
            wrap.remove();
            if (!box.children.length) { box.hidden = true; }
        });
        head.appendChild(title);
        head.appendChild(btn);
        wrap.appendChild(head);

        var list = document.createElement('ul');
        list.className = 'mt-1 space-y-0.5';
        lines.forEach(function (l) {
            var li = document.createElement('li');
            var name = document.createElement('span');
            name.className = 'font-bold';
            name.textContent = l.title;
            var when = document.createElement('span');
            when.textContent = ': ' + l.message;
            li.appendChild(name);
            li.appendChild(when);
            list.appendChild(li);
        });
        wrap.appendChild(list);

        if (footer) {
            var foot = document.createElement('div');
            foot.className = 'mt-1 text-[0.6875rem]';
            foot.textContent = footer;
            wrap.appendChild(foot);
        }
        return wrap;
    }

    fetch('/api/v1/deadline-banners', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (res) { return res.ok ? res.json() : null; })
        .then(function (data) {
            if (!data) { return; }

            var open = data.banners || [];
            if (open.length) {
                var key = 'open:' + open.map(function (b) { return b.window_id + ':' + b.days_left; }).join(',');
                if (dismissed.indexOf(key) === -1) {
                    var worst = open.reduce(function (w, b) { return (rank[b.severity] || 1) > (rank[w] || 1) ? b.severity : w; }, 'info');
                    box.appendChild(card(key, tones[worst] || tones.info, 'مواعيد تنتهي قريباً', open, ''));
                }
            }

            var closed = data.closed || [];
            if (closed.length) {
                var ckey = 'closed:' + closed.map(function (c) { return c.window_id; }).join(',');
                if (dismissed.indexOf(ckey) === -1) {
                    var lines = closed.map(function (c) { return { title: c.title, message: c.when || c.message }; });
                    box.appendChild(card(ckey, tones.closed, 'مواعيد أُغلقت', lines, 'مدير المعهد يتحمل المسؤولية عن أي إجراء بعد الإغلاق.'));
                }
            }

            box.hidden = box.children.length === 0;
        })
        .catch(function () { /* banners are informative; the server rules are unaffected */ });
})();
</script>
