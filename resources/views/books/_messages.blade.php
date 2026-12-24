<div class="msg okm" role="status" data-notice @if (! session('notice')) hidden @endif>{{ session('notice') }}</div>
<div class="msg err" role="alert" data-error @if (! $errors->any()) hidden @endif>{{ implode(' ', array_unique($errors->all())) }}</div>
@once
@push('scripts')
<script>
/* Forms are sent from the page: a refusal keeps what was typed, a message is never lost, and a second click sends nothing. */
(function () {
    var notice = document.querySelector('[data-notice]'), error = document.querySelector('[data-error]'), KEY = 'books.notice';
    function show(box, text) { box.textContent = text; box.hidden = !text; if (text) { window.scrollTo(0, 0); } }
    try { var saved = sessionStorage.getItem(KEY); if (saved) { sessionStorage.removeItem(KEY); show(notice, saved); } } catch (e) { /* no storage: no message */ }

    document.addEventListener('submit', async function (e) {
        var form = e.target;
        if (form.method !== 'post') { return; }
        e.preventDefault();
        if (form.dataset.sending) { return; }
        form.dataset.sending = '1';
        show(error, ''); show(notice, '');
        var text = 'تعذر الاتصال بالخادم. تحقق من الاتصال، ثم حدّث الصفحة لترى هل حُفظت العملية قبل أن تعيدها.';
        try {
            var res = await fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            var body = await res.json().catch(function () { return {}; });
            if (res.ok && body.url) {
                try { sessionStorage.setItem(KEY, body.message); } catch (err) { /* saved all the same */ }
                location.href = body.url;
                return;
            }
            var lines = [].concat.apply([], Object.values(body.errors || {}));
            text = lines.filter(function (line, i) { return lines.indexOf(line) === i; }).join(' ')
                || (res.status === 404 ? 'السجل غير موجود. حدّث الصفحة.' : (res.status < 500 && body.message) || 'تعذر الحفظ. حدّث الصفحة وأعد المحاولة.');
        } catch (err) { /* the text above */ }
        delete form.dataset.sending;
        var dialog = form.closest('dialog');
        if (dialog) { dialog.close(); }
        show(error, text);
    });
})();
</script>
@endpush
@endonce
