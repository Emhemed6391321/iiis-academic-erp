<script>
/* Sends fields (a FormData or an object); resolves to the answer, rejects with a message ready to show. offline = the server was not reached. */
async function VideosApi(url, fields, keepalive) {
    var form = fields instanceof FormData ? fields : new FormData();
    if (form !== fields) { Object.keys(fields).forEach(function (k) { form.append(k, fields[k]); }); }
    var res, error;
    try {
        res = await fetch(url, { method: 'POST', body: form, credentials: 'same-origin', keepalive: !!keepalive, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': @js(csrf_token()) } });
    } catch (e) {
        error = new Error('تعذر الاتصال بالخادم. أعد المحاولة.'); error.offline = true;
        throw error;
    }
    var body = await res.json().catch(function () { return {}; });
    if (res.ok) { return body; }
    error = new Error([].concat.apply([], Object.values(body.errors || {})).join(' ')
        || (res.status === 401 || res.status === 419 ? 'انتهت الجلسة. سجّل الدخول من جديد.' : res.status === 404 ? 'السجل غير موجود. حدّث الصفحة.' : res.status === 429 ? 'طلبات كثيرة متتالية. انتظر دقيقة ثم أعد المحاولة.' : (res.status < 500 && body.message) || 'تعذر تنفيذ العملية. أعد المحاولة.'));
    error.offline = res.status >= 500;
    throw error;
}
</script>
