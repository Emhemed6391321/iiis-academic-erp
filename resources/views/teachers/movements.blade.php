@extends('teachers._layout')

@section('title', 'النقل والتكليف الإضافي')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.movements', 'steps' => [
        'اضغط «طلب جديد» واختر نوع الطلب ثم المعلم، واكتب السبب.',
        'تبت الإدارة العامة في الطلب. طلب النقل المعتمد ينتظر بعدها قبول الفرع المستقبل.',
        'لا يتغير فرع المعلم إلا عند اكتمال الطلب.',
        'تجد ما ينتظر قرارك في «بانتظار قرارك».',
    ]])

    <div class="subtabs" role="tablist">
        <button type="button" role="tab" :aria-selected="box === 'todo'" @click="show('todo')">بانتظار قرارك</button>
        <button type="button" role="tab" :aria-selected="box === 'open'" @click="show('open')">الطلبات المفتوحة</button>
        <button type="button" role="tab" :aria-selected="box === 'all'" @click="show('all')">كل الطلبات</button>
    </div>

    <div class="card">
        <form class="filters" @submit.prevent="page = 1; load()">
            @if ($boot['branchId'] === null)
                <label>الفرع
                    <select x-model="branch" @change="page = 1; load()">
                        <option value="">كل الفروع</option>
                        @foreach ($boot['branches'] as $b)
                            <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label>نوع الطلب
                <select x-model="type" @change="page = 1; load()">
                    <option value="">الكل</option>
                    @foreach (config('teachers.movement_types') as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label x-show="box === 'all'">الحالة
                <select x-model="status" @change="page = 1; load()">
                    <option value="">الكل</option>
                    @foreach (config('teachers.movement_statuses') as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>المعلم أو رقم الطلب
                <input type="search" x-model="q" maxlength="100">
            </label>
            <button type="submit" class="btn sec">بحث</button>
            <template x-if="boot.canRequest">
                <button type="button" class="btn" @click="openRequest()">طلب جديد</button>
            </template>
        </form>
    </div>

    <p class="empty" x-show="loading">جار التحميل...</p>
    <div class="empty" x-show="failed && !loading" x-cloak>
        تعذر تحميل الطلبات. <button type="button" class="btn sec sm" @click="load()">إعادة المحاولة</button>
    </div>
    <p class="empty" x-show="!loading && !failed && items.length === 0" x-cloak x-text="box === 'todo' ? 'لا يوجد ما ينتظر قرارك.' : 'لا توجد طلبات.'"></p>

    <div class="wrap" x-show="!loading && !failed && items.length" x-cloak>
        <table>
            <thead>
                <tr><th>الرقم</th><th>المعلم</th><th>النوع</th><th>من فرع</th><th>إلى فرع</th><th>الحالة</th><th>تاريخ الطلب</th><th>الإجراءات</th></tr>
            </thead>
            <tbody>
                <template x-for="row in items" :key="row.id">
                    <tr>
                        <td class="ltr" x-text="row.number"></td>
                        <td><span x-text="row.teacher.full_name"></span> <span class="small ltr" x-text="row.teacher.file_number"></span></td>
                        <td x-text="row.type_label"></td>
                        <td x-text="row.from_branch"></td>
                        <td x-text="row.to_branch"></td>
                        <td><span class="tag" :class="tone(row.status)" x-text="row.status_label"></span></td>
                        <td class="ltr" x-text="row.requested_at"></td>
                        <td>
                            <div class="row-actions">
                                <button type="button" class="btn sec sm" @click="openDetails(row)">تفاصيل</button>
                                <a class="btn sec sm" target="_blank" :href="'/teachers/movements/' + row.id + '/print'">طباعة</a>
                                <button type="button" class="btn sm" x-show="row.can.decide" @click="openAction('approve', row)">اعتماد</button>
                                <button type="button" class="btn bad sm" x-show="row.can.decide" @click="openAction('reject', row)">رفض</button>
                                <button type="button" class="btn sm" x-show="row.can.receive" @click="openAction('accept', row)">قبول المعلم</button>
                                <button type="button" class="btn bad sm" x-show="row.can.receive" @click="openAction('refuse', row)">رفض الاستقبال</button>
                                <button type="button" class="btn bad sm" x-show="row.can.cancel" @click="openAction('cancel', row)">إلغاء الطلب</button>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
    <div class="pager" x-show="!loading && pages > 1" x-cloak>
        <button type="button" class="btn sec sm" :disabled="page <= 1" @click="page--; load()">السابق</button>
        <span class="small" x-text="'صفحة ' + page + ' من ' + pages + ' - عدد الطلبات ' + total"></span>
        <button type="button" class="btn sec sm" :disabled="page >= pages" @click="page++; load()">التالي</button>
    </div>

    {{-- new request: the type first, then only its fields, then a confirmation that states what will happen --}}
    <dialog x-ref="request" aria-labelledby="mv-new">
        <h2 id="mv-new">طلب جديد</h2>
        <div class="msg err" role="alert" x-show="error" x-text="error"></div>

        <form @submit.prevent="step = 'confirm'" x-show="step === 'form'">
            <div class="grid2">
                <label class="wide">نوع الطلب
                    <select x-model="form.type" @change="resetChoice()" required>
                        <option value="">اختر</option>
                        @foreach (config('teachers.movement_types') as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                <div class="msg warn wide" x-show="windowClosed()">باب طلبات النقل مغلق حالياً. قدّم الطلب بعد فتحه.</div>

                <template x-if="form.type && !byIdentity() && boot.central">
                    <label>تصفية حسب الفرع
                        <select x-model="form.source" @change="form.key = ''">
                            <option value="">كل الفروع</option>
                            <template x-for="b in boot.branches" :key="b.id"><option :value="b.id" x-text="b.name" :selected="String(b.id) === form.source"></option></template>
                        </select>
                    </label>
                </template>

                <template x-if="form.type && !byIdentity()">
                    <label>
                        <span x-text="form.type === 'END_ADDITIONAL' ? 'المعلم والفرع المكلف فيه' : 'المعلم'"></span>
                        <select x-model="form.key" @change="form.to = ''" required>
                            <option value="">اختر</option>
                            <template x-for="p in choices()" :key="p.key"><option :value="p.key" x-text="optionText(p)" :selected="p.key === form.key"></option></template>
                        </select>
                        <span class="small" x-show="choices().length === 0" x-text="form.type === 'END_ADDITIONAL' ? 'لا يوجد تكليف إضافي مفتوح.' : 'لا يوجد معلمون.'"></span>
                    </label>
                </template>

                <template x-if="byIdentity()">
                    <div class="wide">
                        <label>رقم هوية المعلم (الرقم الوطني أو جواز السفر)
                            <input type="text" class="ltr" x-model="form.identity" @input="found = null" @keydown.enter.prevent="lookup()" maxlength="30" required>
                        </label>
                        <p><button type="button" class="btn sec sm" :disabled="busy || !form.identity.trim()" @click="lookup()">تحقق من الرقم</button></p>
                        <div class="msg" role="status" x-show="found" :class="lookupOk() ? 'info' : 'warn'" x-text="lookupText()"></div>
                    </div>
                </template>

                <template x-if="form.type === 'TRANSFER' || (form.type === 'ADDITIONAL' && boot.central)">
                    <label>
                        <span x-text="form.type === 'TRANSFER' ? 'الفرع المنقول إليه' : 'الفرع المكلف فيه'"></span>
                        <select x-model="form.to" required>
                            <option value="">اختر</option>
                            <template x-for="b in targets()" :key="b.id"><option :value="b.id" x-text="b.name" :selected="String(b.id) === form.to"></option></template>
                        </select>
                    </label>
                </template>

                <label class="wide" x-show="form.type">سبب الطلب
                    <textarea x-model="form.reason" minlength="{{ config('audit.min_reason_length') }}" maxlength="1000" required></textarea>
                </label>
            </div>
            <div class="foot">
                <button type="submit" class="btn" :disabled="!ready()">متابعة</button>
                <button type="button" class="btn sec" @click="$refs.request.close()">إغلاق</button>
            </div>
        </form>

        <div x-show="step === 'confirm'">
            <p x-text="consequence()"></p>
            <p x-show="stopping() !== null">عدد الحصص الأسبوعية التي ستتوقف: <strong x-text="stopping()"></strong></p>
            <div class="foot">
                <button type="button" class="btn" :disabled="busy" @click="send()" x-text="boot.central ? 'تأكيد التنفيذ' : 'تقديم الطلب'"></button>
                <button type="button" class="btn sec" :disabled="busy" @click="step = 'form'">رجوع</button>
            </div>
        </div>
    </dialog>

    {{-- decision, acceptance or cancellation: this dialog is the confirmation --}}
    <dialog x-ref="action" aria-labelledby="mv-act">
        <template x-if="act">
            <form @submit.prevent="confirmAction()">
                <h2 id="mv-act" x-text="actionTitle()"></h2>
                <div class="msg err" role="alert" x-show="error" x-text="error"></div>
                <p><span x-text="act.row.number"></span> - <span x-text="act.row.type_label"></span> - <span x-text="act.row.teacher.full_name"></span></p>
                <p x-text="actionText()"></p>
                <label>
                    <span x-text="act.kind === 'cancel' ? 'سبب الإلغاء' : (noteRequired() ? 'سبب الرفض' : 'ملاحظات (اختياري)')"></span>
                    <textarea x-model="act.note" :required="noteRequired()" :minlength="act.kind === 'cancel' ? {{ config('audit.min_reason_length') }} : null" maxlength="1000"></textarea>
                </label>
                <div class="foot">
                    <button type="submit" class="btn" :class="noteRequired() && 'bad'" :disabled="busy">تأكيد</button>
                    <button type="button" class="btn sec" @click="$refs.action.close()">إغلاق</button>
                </div>
            </form>
        </template>
    </dialog>

    <dialog x-ref="details" aria-labelledby="mv-info">
        <h2 id="mv-info">تفاصيل الطلب</h2>
        <template x-if="info">
            <dl class="facts">
                <template x-for="fact in facts()" :key="fact[0]">
                    <div><dt x-text="fact[0]"></dt><dd x-text="fact[1]"></dd></div>
                </template>
            </dl>
        </template>
        <div class="foot"><button type="button" class="btn sec" @click="$refs.details.close()">إغلاق</button></div>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
window.pageFn = function () {
    var boot = @js($boot);

    return {
        ...teachersPage(),
        boot: boot,
        box: boot.box, type: '', status: '', q: '', page: 1,
        branch: new URLSearchParams(location.search).get('branch_id') || '',
        seq: 0, teacherId: null,
        items: [], pages: 1, total: 0, loading: true, failed: false,
        step: 'form',
        form: { type: '', source: '', key: '', to: '', identity: '', reason: '' },
        found: null,
        act: null,
        info: null,

        init() {
            this.load();
            if (this.boot.canRequest && (this.boot.open.type || this.boot.open.teacher_id)) {
                this.$nextTick(() => this.openRequest(this.boot.open.type, this.boot.open.teacher_id));
            }
        },

        async load() {
            var seq = ++this.seq; // only the latest request may write
            this.loading = true; this.failed = false; this.error = '';
            try {
                var data = await TeachersApi.get('/movements', {
                    box: this.box, type: this.type, status: this.box === 'all' ? this.status : '', q: this.q, page: this.page, branch_id: this.branch,
                });
                if (seq !== this.seq) { return; }
                this.items = data.items; this.pages = data.pages; this.total = data.total;
            } catch (e) {
                if (seq === this.seq) { this.failed = true; this.error = e.message; }
            } finally {
                if (seq === this.seq) { this.loading = false; }
            }
        },
        show(box) { this.box = box; this.page = 1; this.load(); },
        tone(status) {
            if (status === 'COMPLETED') { return 'ok'; }
            if (status.indexOf('PENDING') === 0) { return 'warn'; }
            return status === 'CANCELLED' ? '' : 'bad';
        },

        openRequest(type, teacherId) {
            this.error = ''; this.notice = ''; this.step = 'form'; this.found = null;
            this.form = { type: type || '', source: '', key: '', to: '', identity: '', reason: '' };
            this.teacherId = teacherId || null;
            this.preselect();
            this.$refs.request.showModal();
        },
        resetChoice() { this.form.key = ''; this.form.to = ''; this.form.identity = ''; this.found = null; this.error = ''; this.preselect(); },
        // from the teacher's file: chosen only when there is one possible row
        preselect() {
            var mine = this.teacherId ? this.choices().filter(p => p.teacher_id === this.teacherId) : [];
            if (mine.length === 1) { this.form.key = mine[0].key; }
        },
        byIdentity() { return this.form.type === 'ADDITIONAL' && !this.boot.central; },
        windowClosed() { return this.form.type === 'TRANSFER' && !this.boot.central && !this.boot.windowOpen; },
        choices() {
            var ending = this.form.type === 'END_ADDITIONAL';
            return this.boot.postings.filter(p => (ending ? !p.primary : p.primary) && (!this.form.source || String(p.branch_id) === this.form.source)
                && (this.form.type !== 'TRANSFER' || this.boot.central || p.branch_id === this.boot.branchId));
        },
        picked() { return this.byIdentity() ? null : (this.choices().find(p => p.key === this.form.key) || null); },
        optionText(p) {
            var text = p.name + ' (' + p.file_number + ')';
            return this.boot.central || this.form.type === 'END_ADDITIONAL' ? text + ' - ' + p.branch : text;
        },
        targets() {
            var picked = this.picked();
            return this.boot.branches.filter(b => !picked || b.id !== picked.branch_id);
        },
        branchName(id) {
            var branch = this.boot.branches.find(b => String(b.id) === String(id));
            return branch ? branch.name : 'فرعك';
        },

        async lookup() {
            this.found = null;
            await this.run(async () => {
                this.found = await TeachersApi.get('/movements/lookup', { identity_number: this.form.identity });
            }, false);
        },
        lookupOk() { return !!this.found && this.found.found && !this.found.already_here && !this.found.open_request; },
        lookupText() {
            if (!this.found) { return ''; }
            if (!this.found.found) { return 'لا يوجد معلم مسجل بهذا الرقم.'; }
            if (this.found.already_here) { return 'هذا المعلم يعمل في فرعك بالفعل.'; }
            if (this.found.open_request) { return 'لهذا المعلم طلب مفتوح.'; }
            return 'المعلم مسجل في فرع آخر. يمكنك طلب تكليفه في فرعك، وإن كانت خدمته منتهية فراجع الإدارة العامة لإعادته إلى العمل.';
        },
        ready() {
            if (!this.form.type || this.windowClosed()) { return false; }
            return this.byIdentity() ? this.lookupOk() : this.picked() !== null;
        },
        /* lessons that stop when the request is completed; null when the request stops none */
        stopping() {
            var picked = this.picked();
            return picked && this.form.type !== 'ADDITIONAL' ? picked.lessons : null;
        },
        consequence() {
            var picked = this.picked();
            var name = picked ? picked.name : 'المعلم';
            var from = picked ? picked.branch : '';
            if (this.form.type === 'ADDITIONAL') {
                return this.boot.central
                    ? 'سيُكلف ' + name + ' في ' + this.branchName(this.form.to) + ' ابتداءً من اليوم.'
                    : 'سيُرسل طلب التكليف إلى الإدارة العامة. يبدأ التكليف عند اعتماده، ولا تتوقف أي حصة.';
            }
            if (this.form.type === 'END_ADDITIONAL') {
                return this.boot.central
                    ? 'سينتهي اليوم تكليف ' + name + ' في ' + from + '، وتتوقف حصصه وإسناده واحتياطه فيه.'
                    : 'سيُرسل طلب إنهاء تكليف ' + name + ' في ' + from + ' إلى الإدارة العامة. عند اعتماده تتوقف حصصه وإسناده واحتياطه في ذلك الفرع.';
            }
            var to = this.branchName(this.form.to);
            return this.boot.central
                ? 'سيُنقل ' + name + ' من ' + from + ' إلى ' + to + ' فوراً، وتتوقف حصصه وإسناده واحتياطه في ' + from + '.'
                : 'سيُرسل طلب نقل ' + name + ' إلى ' + to + '. لا يتغير فرعه قبل اعتماد الإدارة العامة وقبول الفرع المستقبل، وعندها تتوقف حصصه وإسناده واحتياطه في فرعك.';
        },
        async send() {
            var picked = this.picked();
            var body = { type: this.form.type, reason: this.form.reason };
            if (this.byIdentity()) {
                body.identity_number = this.form.identity;
            } else if (picked) {
                body.teacher_id = picked.teacher_id;
                if (body.type === 'END_ADDITIONAL') { body.from_branch_id = picked.branch_id; }
            }
            if (this.form.to) { body.to_branch_id = Number(this.form.to); }
            var done = await this.run(async () => {
                var data = await TeachersApi.post('/movements', body);
                this.boot.postings = data.postings;
            });
            if (done) { this.$refs.request.close(); this.box = this.boot.central ? 'all' : 'open'; this.page = 1; this.load(); }
        },

        openAction(kind, row) {
            this.error = ''; this.notice = '';
            this.act = { kind: kind, row: row, note: '' };
            this.$nextTick(() => this.$refs.action.showModal());
        },
        noteRequired() { return !!this.act && ['reject', 'refuse', 'cancel'].includes(this.act.kind); },
        actionTitle() {
            return this.act ? { approve: 'اعتماد الطلب', reject: 'رفض الطلب', accept: 'قبول المعلم', refuse: 'رفض الاستقبال', cancel: 'إلغاء الطلب' }[this.act.kind] : '';
        },
        actionText() {
            if (!this.act) { return ''; }
            var row = this.act.row;
            var stops = ' عدد الحصص الأسبوعية التي ستتوقف: ' + row.open_lessons + '.';
            if (this.act.kind === 'reject' || this.act.kind === 'refuse') { return 'سيُغلق الطلب ولا يتغير شيء في ملف المعلم.'; }
            if (this.act.kind === 'cancel') { return 'سيُلغى الطلب ولا يتغير شيء في ملف المعلم.'; }
            if (this.act.kind === 'accept') { return 'سيصبح ' + row.to_branch + ' الفرع الأساسي للمعلم ابتداءً من اليوم.' + stops; }
            if (row.type === 'TRANSFER') { return 'سينتقل الطلب إلى ' + row.to_branch + ' لقبوله. لا يتغير فرع المعلم قبل ذلك.'; }
            if (row.type === 'ADDITIONAL') { return 'سيُكلف المعلم في ' + row.to_branch + ' ابتداءً من اليوم.'; }
            return 'سينتهي اليوم تكليف المعلم في ' + row.from_branch + '.' + stops;
        },
        async confirmAction() {
            if (!this.act) { return; }
            var kind = this.act.kind;
            var id = this.act.row.id;
            var note = this.act.note;
            var done = await this.run(async () => {
                var path = '/movements/' + id;
                var data = kind === 'cancel'
                    ? await TeachersApi.post(path + '/cancel', { reason: note })
                    : await TeachersApi.post(path + (kind === 'accept' || kind === 'refuse' ? '/receive' : '/decide'),
                        { decision: kind === 'approve' || kind === 'accept' ? 'approve' : 'reject', notes: note });
                this.boot.postings = data.postings;
            });
            if (done) { this.$refs.action.close(); this.load(); }
        },

        openDetails(row) {
            this.info = row;
            this.$refs.details.showModal();
        },
        facts() {
            var m = this.info;
            if (!m) { return []; }
            return [
                ['الرقم', m.number], ['النوع', m.type_label], ['الحالة', m.status_label],
                ['المعلم', m.teacher.full_name], ['من فرع', m.from_branch], ['إلى فرع', m.to_branch],
                ['سبب الطلب', m.reason], ['قدمه', m.requested_by], ['تاريخ الطلب', m.requested_at],
                ['قرار الإدارة العامة', [m.central_by, m.central_at, m.central_notes].filter(Boolean).join(' - ')],
                ['قرار الفرع المستقبل', [m.receiver_by, m.receiver_at, m.receiver_notes].filter(Boolean).join(' - ')],
                ['الإلغاء', [m.cancelled_by, m.cancelled_at, m.cancel_reason].filter(Boolean).join(' - ')],
                ['تاريخ التنفيذ', m.effective_on],
                ['حصص ستتوقف عند التنفيذ', m.open_lessons ? String(m.open_lessons) : ''],
            ].filter(fact => fact[1]).map(fact => [fact[0], TeachersApi.isolate(fact[1])]);
        },
    };
};
</script>
@endpush
