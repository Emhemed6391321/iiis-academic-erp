@extends('teachers._layout', ['active' => 'counts', 'nav' => 'warehouse._nav'])
@section('title', "جرد رقم {$count->id} - " . $count->storeName())

@section('content')
<div x-data="countPage(@js($rows), '/warehouse/counts/{{ $count->id }}/items', @js(csrf_token()))">
    @include('books._messages')
    <div class="card">
        <form class="form-row" @submit.prevent.stop="scan(code); code = ''">
            <label style="flex: 1 1 260px; max-width: 420px">الباركود
                <input type="text" x-model="code" x-ref="code" dir="ltr" autocomplete="off" autofocus maxlength="60" placeholder="مرّر القارئ على القطعة">
            </label>
            <button class="btn sec">إضافة</button>
            <button type="button" class="btn sec" x-show="hasCamera" x-cloak @click="camera ? stopCamera() : startCamera()" x-text="camera ? 'إيقاف الكاميرا' : 'مسح بالكاميرا'"></button>
        </form>
        <video x-ref="video" x-show="camera" x-cloak muted playsinline style="width: 100%; max-width: 420px; margin-top: 12px; border-radius: 8px"></video>
        <p role="status" aria-live="polite" class="msg okm" style="margin: 12px 0 0" x-show="last && !failed" x-cloak x-text="last"></p>
        <p role="alert" class="msg err" style="margin: 12px 0 0" x-show="failed" x-cloak x-text="failed"></p>
    </div>
    <p class="small">كل قراءة تزيد واحداً. للكميات الكبيرة اكتب العدد في خانته، واكتب صفراً لما لم تجده. يُحفظ العدد فوراً، ويمكنك إكمال الجرد لاحقاً.</p>
    <form method="post" action="/warehouse/counts/{{ $count->id }}/close">
        @csrf
        <div class="wrap">
            <table>
                <thead><tr><th>الصنف</th><th>الباركود</th><th class="num">الرصيد</th><th>المعدود</th><th>الوحدة</th><th class="num">الفرق</th><th>سبب الفرق</th></tr></thead>
                <tbody>
                    <template x-for="row in rows" :key="row.id">
                        <tr :data-item="row.id">
                            <td x-text="row.name"></td><td><span class="ltr" x-text="row.code"></span></td><td class="num" x-text="row.balance"></td>
                            <td><input type="number" min="0" max="100000" inputmode="numeric" style="width: 110px" :value="row.counted" @change="type(row, $event.target)" @keydown.enter.prevent="$event.target.blur(); $refs.code.focus()" :aria-label="'المعدود من ' + row.name"></td>
                            <td x-text="row.unit"></td>
                            <td class="num" x-text="row.counted === null ? '' : (row.counted > row.balance ? '+' : '') + (row.counted - row.balance)"></td>
                            <td><input type="text" maxlength="300" style="min-width: 180px" :name="'reason[' + row.id + ']'" x-show="row.counted !== null && row.counted !== row.balance" :disabled="row.counted === null || row.counted === row.balance" required minlength="3" @keydown.enter.prevent :aria-label="'سبب الفرق في ' + row.name"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="row-actions" style="margin-top: 14px">
            <button class="btn" :disabled="waiting > 0">اعتماد الجرد</button>
            <button type="button" class="btn bad" @click="$refs.cancel.showModal()">إلغاء الجرد</button>
        </div>
    </form>
    <dialog x-ref="cancel" aria-labelledby="cancel-title">
        <h2 id="cancel-title">إلغاء الجرد</h2>
        <p>لا يتغير الرصيد، ولا يُستكمل هذا الجرد بعد إلغائه.</p>
        <form method="post" action="/warehouse/counts/{{ $count->id }}/cancel">@csrf
            <div class="foot"><button class="btn bad">إلغاء الجرد</button><button type="button" class="btn sec" @click="$refs.cancel.close()">رجوع</button></div>
        </form>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
function countPage(rows, url, token) {
    return {
        rows: rows, code: '', last: '', failed: '', waiting: 0, camera: null, hasCamera: 'BarcodeDetector' in window && !!navigator.mediaDevices, queue: Promise.resolve(),

        init: function () {
            var self = this; // readings still on their way to the server are lost if the page is left
            window.addEventListener('beforeunload', function (e) { if (self.waiting) { e.preventDefault(); } });
        },

        // one request at a time, in the order of the readings: a reader is faster than the network
        send: function (data, label) {
            var self = this;
            self.waiting++;
            self.queue = self.queue.then(async function () {
                var text = 'لم تُحفظ القراءة (' + label + '). تحقق من الاتصال ثم أعدها.';
                try {
                    var res = await fetch(url, { method: 'POST', body: JSON.stringify(data), credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token } });
                    var body = await res.json();
                    if (res.ok) {
                        var row = self.rows.find(function (r) { return r.id === body.id; });
                        if (row) { row.counted = body.counted; } else { self.rows.push(body); }
                        self.last = body.name + ': ' + (body.counted === null ? 'أُزيل العدد' : body.counted);
                        return true;
                    }
                    text = Object.values(body.errors || {}).flat().join(' ') || text;
                } catch (e) { /* the text above */ }
                self.failed = self.failed ? self.failed + ' ' + text : text; // an earlier failure stays until the next good action
                return false;
            }).finally(function () { self.waiting--; });
            return self.queue;
        },
        scan: function (code) {
            code = code.trim();
            if (!code) { return; }
            if (!this.waiting) { this.failed = ''; }
            this.send({ code: code }, code);
        },
        type: async function (row, input) {
            if (!this.waiting) { this.failed = ''; }
            var ok = await this.send({ item_id: row.id, counted: input.value === '' ? null : Number(input.value) }, row.name);
            if (!ok) { input.value = row.counted === null ? '' : row.counted; }
        },
        startCamera: async function () {
            var self = this, seen = {}, detector;
            try {
                detector = new BarcodeDetector({ formats: ['ean_13', 'ean_8', 'upc_a', 'code_128', 'code_39'] });
                self.camera = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
            } catch (e) { self.failed = 'تعذر فتح الكاميرا. اسمح للمتصفح باستعمالها، أو استعمل القارئ.'; return; }
            self.$refs.video.srcObject = self.camera;
            await self.$refs.video.play();
            (async function look() {
                if (!self.camera) { return; }
                try {
                    var now = Date.now();
                    (await detector.detect(self.$refs.video)).forEach(function (b) {
                        // a code that stays in the picture is one reading: it counts again after it was away for 1.5 s
                        if (!seen[b.rawValue] || now - seen[b.rawValue] > 1500) { self.scan(b.rawValue); if (navigator.vibrate) { navigator.vibrate(60); } }
                        seen[b.rawValue] = now;
                    });
                } catch (e) { /* the video is not ready yet */ }
                setTimeout(look, 150);
            })();
        },
        stopCamera: function () { this.camera.getTracks().forEach(function (t) { t.stop(); }); this.camera = null; },
    };
}
</script>
@endpush
