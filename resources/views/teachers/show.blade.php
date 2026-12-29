{{-- 010: one teacher's file. --}}
@extends('teachers._layout', ['active' => 'list'])
@section('title', 'ملف معلم')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.show', 'steps' => [
        'تنقل بين أقسام الملف من التبويبات.',
        'أضف المؤهلات والمستندات من تبويبيهما.',
        'لا يُحذف شيء من الملف: السجل يُلغى بسبب مكتوب ويبقى ظاهراً.',
    ]])

    <div class="empty" x-show="!data && !error">جار التحميل...</div>
    <template x-if="data">
        <div>
            <div class="card">
                <h2 x-text="data.teacher.full_name"></h2>
                <dl class="facts">
                    <div><dt>رقم الملف</dt><dd class="ltr" x-text="data.teacher.file_number"></dd></div>
                    <div><dt>الفرع الأساسي</dt><dd x-text="data.teacher.branch_name || '-'"></dd></div>
                    <div><dt>المسمى الوظيفي</dt><dd x-text="data.teacher.job_title_label || '-'"></dd></div>
                    <div><dt>نوع التعاقد</dt><dd x-text="data.teacher.contract_type_label || '-'"></dd></div>
                    <div><dt>الحالة</dt><dd><span class="tag" :class="data.teacher.status === 'ACTIVE' ? 'ok' : 'bad'" x-text="data.teacher.status_label"></span></dd></div>
                    <div><dt>التوثيق</dt><dd><span class="tag" :class="data.teacher.is_verified ? 'ok' : 'warn'" x-text="data.teacher.is_verified ? 'موثق' : 'غير موثق'"></span></dd></div>
                </dl>
                <div class="msg warn" x-show="data.missing.length" x-text="'ينقص الملف: ' + data.missing.join('، ')" style="margin: 12px 0 0"></div>
                <div class="row-actions" style="margin-top: 12px">
                    <a class="btn sec" x-show="data.can.edit" href="/teachers/{{ $teacherId }}/edit">تعديل البيانات</a>
                    <a class="btn sec" href="/teachers/{{ $teacherId }}/print" target="_blank">طباعة الملف</a>
                    <a class="btn sec" x-show="data.teacher.status === 'ACTIVE'" href="/teachers/{{ $teacherId }}/card" target="_blank">بطاقة الهوية</a>
                    @if (auth()->user()->hasPermission('teachers.visits|teachers.reports'))<a class="btn sec" href="/teachers/visits?teacher_id={{ $teacherId }}">زيارات التوجيه</a>@endif
                    <button type="button" class="btn" x-show="data.can.verify" :disabled="busy" @click="verify()">توثيق الملف</button>
                    <a class="btn sec" x-show="data.can.move" href="/teachers/movements?teacher_id={{ $teacherId }}">طلب نقل أو تكليف</a>
                    <button type="button" class="btn bad" x-show="data.can.end" @click="openEnd()">إنهاء الخدمة</button>
                    <button type="button" class="btn" x-show="data.can.reinstate" @click="openBack()">إعادة إلى العمل</button>
                </div>
            </div>

            <div class="subtabs" role="tablist">
                <template x-for="item in tabs()" :key="item[0]">
                    <button type="button" role="tab" :aria-selected="tab === item[0]" @click="open(item[0])" x-text="item[1]"></button>
                </template>
            </div>

            <div class="card" x-show="tab === 'info'">
                <dl class="facts">
                    <template x-for="fact in facts()" :key="fact[0]">
                        <div><dt x-text="fact[0]"></dt><dd x-text="fact[1] ?? '-'"></dd></div>
                    </template>
                </dl>
                <h3 style="margin-top: 16px">العمل في الفروع</h3>
                <div class="wrap">
                    <table>
                        <thead><tr><th>الفرع</th><th>الصفة</th><th>المسمى</th><th>التعاقد</th><th>من</th><th>إلى</th></tr></thead>
                        <tbody>
                            <template x-for="p in data.postings" :key="p.id">
                                <tr>
                                    <td x-text="p.branch_name"></td>
                                    <td x-text="p.is_primary ? 'أساسي' : 'إضافي'"></td>
                                    <td x-text="p.job_title_label"></td>
                                    <td x-text="p.contract_type_label"></td>
                                    <td class="ltr" x-text="p.start_date"></td>
                                    <td class="ltr" x-text="p.end_date || '-'"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card" x-show="tab === 'quals'">
                <button type="button" class="btn sm" x-show="data.can.edit" @click="openQualification()">إضافة مؤهل أو دورة</button>
                <div class="empty" x-show="!data.qualifications.length">لا توجد مؤهلات مسجلة.</div>
                <div class="wrap" x-show="data.qualifications.length">
                    <table>
                        <thead><tr><th>النوع</th><th>المؤهل أو الدورة</th><th>الجهة</th><th>التخصص</th><th class="num">السنة</th><th class="num">الساعات</th><th></th></tr></thead>
                        <tbody>
                            <template x-for="q in data.qualifications" :key="q.id">
                                <tr>
                                    <td x-text="q.kind === 'DEGREE' ? q.degree_level_label : 'دورة'"></td>
                                    <td x-text="q.title"></td>
                                    <td x-text="q.institution || '-'"></td>
                                    <td x-text="q.major || '-'"></td>
                                    <td class="num" x-text="q.year || '-'"></td>
                                    <td class="num" x-text="q.hours || '-'"></td>
                                    <td>
                                        <span class="tag bad" x-show="q.cancelled_at" x-text="TeachersApi.isolate('ملغى ' + q.cancelled_at + ' - ' + (q.cancelled_by || ''))"></span>
                                        <div class="row-actions" x-show="!q.cancelled_at && data.can.edit">
                                            <button type="button" class="btn sec sm" @click="openQualification(q)">تعديل</button>
                                            <button type="button" class="btn bad sm" @click="openCancel('إلغاء المؤهل أو الدورة', 'يبقى السجل ظاهراً بصفة ملغى ولا يُحسب في الملف.', '/qualifications/' + q.id + '/cancel')">إلغاء</button>
                                        </div>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card" x-show="tab === 'docs'">
                <button type="button" class="btn sm" x-show="data.can.edit" @click="openDocument()">إضافة مستند</button>
                <div class="empty" x-show="!data.documents.length">لا توجد مستندات.</div>
                <div class="wrap" x-show="data.documents.length">
                    <table>
                        <thead><tr><th>النوع</th><th>العنوان</th><th>تاريخ الإضافة</th><th>أضافه</th><th></th></tr></thead>
                        <tbody>
                            <template x-for="d in data.documents" :key="d.id">
                                <tr>
                                    <td x-text="d.doc_type_label"></td>
                                    <td x-text="d.title || d.original_name || '-'"></td>
                                    <td class="ltr" x-text="d.uploaded_at"></td>
                                    <td x-text="d.uploaded_by || '-'"></td>
                                    <td><a :href="'/api/v1/teachers/{{ $teacherId }}/documents/' + d.id" target="_blank">فتح</a></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card" x-show="tab === 'notes'">
                <button type="button" class="btn sm" x-show="data.can.notes" @click="openNote()">إضافة ملاحظة</button>
                <div class="empty" x-show="!(data.notes || []).length">لا توجد ملاحظات.</div>
                <div class="wrap" x-show="(data.notes || []).length">
                    <table>
                        <thead><tr><th>النوع</th><th>الملاحظة</th><th>الكاتب</th><th>التاريخ</th><th></th></tr></thead>
                        <tbody>
                            <template x-for="n in data.notes || []" :key="n.id">
                                <tr>
                                    <td><span class="tag" :class="{ ok: n.kind === 'POSITIVE', warn: n.kind === 'NEGATIVE' }" x-text="n.kind_label"></span></td>
                                    <td x-text="n.body" style="white-space: pre-wrap"></td>
                                    <td x-text="n.author || '-'"></td>
                                    <td class="ltr" x-text="n.created_at"></td>
                                    <td>
                                        <span class="small" x-show="n.cancelled_at" x-text="TeachersApi.isolate('ملغاة ' + n.cancelled_at + ' - ' + (n.cancelled_by || '') + ': ' + (n.cancel_reason || ''))"></span>
                                        <button type="button" class="btn bad sm" x-show="!n.cancelled_at && data.can.notes" @click="openCancel('إلغاء الملاحظة', 'تبقى الملاحظة ظاهرة بصفة ملغاة مع سبب الإلغاء.', '/notes/' + n.id + '/cancel')">إلغاء</button>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card" x-show="tab === 'load'">
                <div class="figures">
                    <div><b x-text="data.timetable_count"></b><span>حصة أسبوعية في الجدول</span></div>
                    <div><b x-text="data.teacher.effective_quota"></b><span>النصاب الأسبوعي</span></div>
                </div>
                @if (auth()->user()->hasPermission('teachers.timetable.view'))
                    <p><a :href="'/teachers/timetable?view=teacher&id={{ $teacherId }}&branch_id=' + data.teacher.branch_id">عرض جدول المعلم</a></p>
                @endif
                <div class="empty" x-show="!data.assignments.length">لا يوجد إسناد في العام الحالي.</div>
                <div class="wrap" x-show="data.assignments.length">
                    <table>
                        <thead><tr><th>المقرر</th><th>الفصل</th><th>الفرع</th><th class="num">حصص الإسناد</th><th class="num">في الجدول</th></tr></thead>
                        <tbody>
                            <template x-for="a in data.assignments" :key="a.id">
                                <tr>
                                    <td x-text="a.course"></td>
                                    <td x-text="a.class"></td>
                                    <td x-text="a.branch_name"></td>
                                    <td class="num" x-text="a.weekly_periods"></td>
                                    <td class="num" x-text="a.scheduled"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card" x-show="tab === 'moves'">
                <div class="empty" x-show="!data.movements.length">لا توجد طلبات نقل أو تكليف.</div>
                <div class="wrap" x-show="data.movements.length">
                    <table>
                        <thead><tr><th>الرقم</th><th>النوع</th><th>من</th><th>إلى</th><th>الحالة</th><th>تاريخ الطلب</th><th>تاريخ التنفيذ</th><th>السبب</th></tr></thead>
                        <tbody>
                            <template x-for="m in data.movements" :key="m.id">
                                <tr>
                                    <td class="ltr" x-text="m.number"></td>
                                    <td x-text="m.type_label"></td>
                                    <td x-text="m.from_branch"></td>
                                    <td x-text="m.to_branch"></td>
                                    <td x-text="m.status_label"></td>
                                    <td class="ltr" x-text="m.requested_at"></td>
                                    <td class="ltr" x-text="m.effective_on || '-'"></td>
                                    <td x-text="m.reason"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card" x-show="tab === 'log'">
                <div class="empty" x-show="!log">جار التحميل...</div>
                <div class="empty" x-show="log && !log.length">لا يوجد سجل.</div>
                <div class="wrap" x-show="log && log.length">
                    <table>
                        <thead><tr><th>الوقت</th><th>المستخدم</th><th>العملية</th><th>التغييرات</th><th>السبب</th></tr></thead>
                        <tbody>
                            <template x-for="(entry, i) in log || []" :key="i">
                                <tr>
                                    <td class="ltr" x-text="entry.at"></td>
                                    <td x-text="entry.by || '-'"></td>
                                    <td x-text="entry.event_label"></td>
                                    <td>
                                        <template x-for="c in entry.changes">
                                            <div class="small" x-text="TeachersApi.isolate(c.label + ': ' + (c.old === null ? '' : 'من ' + c.old + ' ') + (c.new === null ? '' : 'إلى ' + c.new))"></div>
                                        </template>
                                    </td>
                                    <td x-text="entry.reason || '-'"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </template>

    <dialog x-ref="qualification">
        <form @submit.prevent="saveQualification()">
            <h2 x-text="qual.id ? 'تعديل مؤهل أو دورة' : 'إضافة مؤهل أو دورة'"></h2>
            <div class="msg err" role="alert" x-show="error" x-text="error"></div>
            <div class="grid2">
                <label>النوع
                    <select x-model="qual.kind">
                        <option value="DEGREE">مؤهل علمي</option>
                        <option value="COURSE">دورة تدريبية</option>
                    </select>
                </label>
                <label x-show="qual.kind === 'DEGREE'">المؤهل
                    <select x-model="qual.degree_level" :required="qual.kind === 'DEGREE'">
                        <option value="">اختر</option>
                        @foreach (config('teachers.degree_levels') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
                <label class="wide">المسمى <input type="text" x-model="qual.title" required maxlength="200"></label>
                <label>الجهة <input type="text" x-model="qual.institution" maxlength="200"></label>
                <label>التخصص <input type="text" x-model="qual.major" maxlength="150"></label>
                <label>السنة <input type="number" min="1950" max="{{ now()->year }}" x-model="qual.year"></label>
                <label x-show="qual.kind === 'COURSE'">عدد الساعات <input type="number" min="1" max="5000" x-model="qual.hours"></label>
            </div>
            <div class="foot"><button class="btn" :disabled="busy">حفظ</button><button type="button" class="btn sec" @click="$refs.qualification.close()">رجوع</button></div>
        </form>
    </dialog>

    <dialog x-ref="document">
        <form @submit.prevent="saveDocument()">
            <h2>إضافة مستند</h2>
            <div class="msg err" role="alert" x-show="error" x-text="error"></div>
            <div class="grid2">
                <label>نوع المستند
                    <select x-model="doc.doc_type" required>
                        <option value="">اختر</option>
                        @foreach (config('teachers.document_types') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
                <label>العنوان <input type="text" x-model="doc.title" maxlength="200"></label>
                <label class="wide">الملف (PDF أو صورة، بحد أقصى 10 ميغابايت) <input type="file" x-ref="upload" accept=".pdf,.jpg,.jpeg,.png,.webp" required></label>
            </div>
            <div class="foot"><button class="btn" :disabled="busy">حفظ</button><button type="button" class="btn sec" @click="$refs.document.close()">رجوع</button></div>
        </form>
    </dialog>

    <dialog x-ref="note">
        <form @submit.prevent="saveNote()">
            <h2>إضافة ملاحظة</h2>
            <div class="msg err" role="alert" x-show="error" x-text="error"></div>
            <div class="grid2">
                <label>النوع
                    <select x-model="note.kind">
                        @foreach (config('teachers.note_kinds') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
                <label class="wide">الملاحظة <textarea x-model="note.body" required maxlength="2000"></textarea></label>
            </div>
            <div class="foot"><button class="btn" :disabled="busy">حفظ</button><button type="button" class="btn sec" @click="$refs.note.close()">رجوع</button></div>
        </form>
    </dialog>

    <dialog x-ref="cancel">
        <form @submit.prevent="confirmCancel()">
            <h2 x-text="cancel.title"></h2>
            <div class="msg err" role="alert" x-show="error" x-text="error"></div>
            <p x-text="cancel.text"></p>
            <label>سبب الإلغاء <textarea x-model="cancel.reason" required minlength="5" maxlength="500"></textarea></label>
            <div class="foot"><button class="btn bad" :disabled="busy">تأكيد الإلغاء</button><button type="button" class="btn sec" @click="$refs.cancel.close()">رجوع</button></div>
        </form>
    </dialog>

    <dialog x-ref="end">
        <form @submit.prevent="ending.confirm ? endService() : ending.confirm = true">
            <h2>إنهاء الخدمة</h2>
            <div class="msg err" role="alert" x-show="error" x-text="error"></div>
            <div class="grid2" x-show="!ending.confirm">
                <label>سبب انتهاء الخدمة
                    <select x-model="ending.end_reason" required>
                        <option value="">اختر</option>
                        @foreach (config('teachers.end_reasons') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
                <label>تاريخ انتهاء الخدمة <input type="date" x-model="ending.ended_on" max="{{ now()->toDateString() }}" required></label>
                <label class="wide">ملاحظات <textarea x-model="ending.notes" maxlength="1000"></textarea></label>
                <label class="wide">سبب الإجراء <textarea x-model="ending.reason" required minlength="5" maxlength="500"></textarea></label>
            </div>
            <div class="msg warn" x-show="ending.confirm">
                <span x-text="TeachersApi.isolate('ستنتهي خدمة المعلم بتاريخ ' + ending.ended_on + ' وتنتهي تكليفاته في كل الفروع. عدد الحصص الأسبوعية التي ستتوقف: ' + (data ? data.open_lessons : 0) + '.')"></span>
                يبقى الملف محفوظاً.
            </div>
            <div class="foot">
                <button class="btn bad" :disabled="busy" x-text="ending.confirm ? 'تأكيد إنهاء الخدمة' : 'متابعة'"></button>
                <button type="button" class="btn sec" @click="ending.confirm ? ending.confirm = false : $refs.end.close()">رجوع</button>
            </div>
        </form>
    </dialog>

    <dialog x-ref="back">
        <form @submit.prevent="reinstate()">
            <h2>إعادة إلى العمل</h2>
            <div class="msg err" role="alert" x-show="error" x-text="error"></div>
            <div class="grid2">
                <label>الفرع
                    <select x-model="back.branch_id" required>
                        <option value="">اختر</option>
                        @foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                    </select>
                </label>
                <label>تاريخ المباشرة <input type="date" x-model="back.start_date" required></label>
                <label>المسمى الوظيفي
                    <select x-model="back.job_title">
                        @foreach (config('teachers.job_titles') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
                <label>نوع التعاقد
                    <select x-model="back.contract_type">
                        @foreach (config('teachers.contract_types') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
                <label class="wide">سبب الإجراء <textarea x-model="back.reason" required minlength="5" maxlength="500"></textarea></label>
            </div>
            <div class="foot"><button class="btn" :disabled="busy">إعادة إلى العمل</button><button type="button" class="btn sec" @click="$refs.back.close()">رجوع</button></div>
        </form>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
window.pageFn = function () {
    const id = @js($teacherId);
    const today = @js(now()->toDateString());
    return {
        ...teachersPage(),
        data: null,
        log: null,
        tab: new URLSearchParams(location.search).get('tab') || 'info',
        qual: {}, doc: {}, note: {}, cancel: {}, ending: {}, back: {},
        init() {
            this.run(async () => { await this.reload(); }, false);
        },
        async reload() {
            this.data = await TeachersApi.get('/' + id);
            this.log = null;
            if (this.tab === 'log') { await this.loadLog(); }
        },
        async loadLog() {
            this.log = (await TeachersApi.get('/' + id + '/log')).items;
        },
        open(tab) {
            this.tab = tab;
            if (tab === 'log' && !this.log) { this.loadLog().catch(e => { this.error = e.message; }); }
        },
        tabs() {
            const all = [['info', 'البيانات'], ['quals', 'المؤهلات والدورات'], ['docs', 'المستندات'], ['notes', 'الملاحظات'], ['load', 'الإسناد والجدول'], ['moves', 'النقل'], ['log', 'السجل']];
            return all.filter(t => t[0] !== 'notes' || this.data.notes !== null);
        },
        facts() {
            const t = this.data.teacher;
            const facts = [
                ['رقم الهوية', t.identity_number], ['الجنسية', t.nationality], ['الجنس', t.gender_label], ['تاريخ الميلاد', t.birth_date], ['العمر', t.age],
                ['الحالة الاجتماعية', t.marital_status_label], ['الهاتف', t.phone], ['الهاتف الثاني', t.phone_alt], ['البريد الإلكتروني', t.email],
                ['العنوان', t.address], ['اسم جهة الطوارئ', t.emergency_name], ['صلة القرابة', t.emergency_relation], ['هاتف الطوارئ', t.emergency_phone],
                ['التخصص', t.specialization], ['تاريخ التعيين', t.appointment_date], ['تاريخ مباشرة العمل', t.service_start_date],
                ['سنوات الخدمة خارج المعهد', t.external_service_years], ['مجموع سنوات الخدمة', t.service_years], ['الخبرات السابقة', t.previous_experience],
            ];
            if (t.status === 'ENDED') { facts.push(['تاريخ انتهاء الخدمة', t.ended_on], ['سبب انتهاء الخدمة', t.end_reason_label], ['ملاحظات انتهاء الخدمة', t.end_notes]); }
            if (t.is_verified) { facts.push(['وثّقه', t.verified_by_name], ['تاريخ التوثيق', t.verified_at]); }
            return facts;
        },
        show(name) { this.error = ''; this.notice = ''; this.$refs[name].showModal(); },
        async act(dialog, work) {
            if (!await this.run(work)) { return; }
            if (dialog) { this.$refs[dialog].close(); }
            try { await this.reload(); } catch (e) { this.error = e.message; }
        },
        verify() { this.act(null, () => TeachersApi.post('/' + id + '/verify')); },
        openQualification(q) {
            this.qual = q
                ? { id: q.id, kind: q.kind, degree_level: q.degree_level || '', title: q.title, institution: q.institution || '', major: q.major || '', year: q.year || '', hours: q.hours || '' }
                : { id: null, kind: 'DEGREE', degree_level: '', title: '', institution: '', major: '', year: '', hours: '' };
            this.show('qualification');
        },
        saveQualification() {
            const path = '/' + id + '/qualifications';
            this.act('qualification', () => this.qual.id ? TeachersApi.put(path + '/' + this.qual.id, this.qual) : TeachersApi.post(path, this.qual));
        },
        openDocument() { this.doc = { doc_type: '', title: '' }; this.$refs.upload.value = ''; this.show('document'); },
        saveDocument() {
            const form = new FormData();
            form.append('file', this.$refs.upload.files[0]);
            form.append('doc_type', this.doc.doc_type);
            form.append('title', this.doc.title);
            this.act('document', () => TeachersApi.upload('/' + id + '/documents', form));
        },
        openNote() { this.note = { kind: 'GENERAL', body: '' }; this.show('note'); },
        saveNote() { this.act('note', () => TeachersApi.post('/' + id + '/notes', this.note)); },
        openCancel(title, text, path) { this.cancel = { title: title, text: text, path: path, reason: '' }; this.show('cancel'); },
        confirmCancel() { this.act('cancel', () => TeachersApi.post('/' + id + this.cancel.path, { reason: this.cancel.reason })); },
        openEnd() { this.ending = { confirm: false, end_reason: '', ended_on: today, notes: '', reason: '' }; this.show('end'); },
        endService() { this.act('end', () => TeachersApi.post('/' + id + '/end-service', this.ending)); },
        openBack() {
            const t = this.data.teacher;
            this.back = { branch_id: String(t.branch_id), start_date: today, job_title: t.job_title || 'TEACHER', contract_type: t.contract_type || 'APPOINTED', reason: '' };
            this.show('back');
        },
        reinstate() { this.act('back', () => TeachersApi.post('/' + id + '/reinstate', this.back)); },
    };
};
</script>
@endpush
