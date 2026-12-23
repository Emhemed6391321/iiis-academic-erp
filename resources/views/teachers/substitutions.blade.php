@extends('teachers._layout', ['active' => 'substitutions'])
@section('title', 'حصص الاحتياط')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.substitutions', 'steps' => [
        'سجّل حضور اليوم أولاً، فتظهر هنا حصص الغائبين.',
        'اضغط «تكليف» واختر معلماً متاحاً.',
        'اطبع كشف حصص الاحتياط.',
        'بعد الحصة سجّل هل نُفذت.',
    ]])

    <div class="card filters">
        @if ($branches->count() > 1)
            <label>الفرع
                <select :value="branchId" :disabled="busy" @change="branchId = $event.target.value ? Number($event.target.value) : null; load()">
                    <option value="">اختر الفرع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}" @selected($branch->id === $branchId)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label>اليوم
            <input type="date" :value="date" max="{{ now()->toDateString() }}" :disabled="busy" @change.debounce.600ms="changeDay($event.target)">
        </label>
        <a class="btn sec" target="_blank" x-show="branchId && lessons.length" x-cloak :href="'/teachers/substitutions/print' + TeachersApi.query({ branch_id: branchId, date: date })">طباعة كشف حصص الاحتياط</a>
    </div>

    <p class="empty" x-show="!branchId" x-cloak>اختر الفرع لعرض الحصص.</p>
    <p class="empty" x-show="busy && !loaded" x-cloak>جارٍ التحميل...</p>
    <p class="empty" x-show="loaded && lessons.length === 0" x-cloak>
        لا توجد حصص تحتاج إلى بديل في هذا اليوم. تظهر الحصص بعد تسجيل غياب المعلمين في
        <a :href="'/teachers/attendance' + TeachersApi.query({ branch_id: branchId, date: date })">صفحة الحضور</a>.
    </p>

    <div x-show="loaded && lessons.length > 0" x-cloak>
        <div class="figures">
            <div><b x-text="summary.total"></b><span>حصص الغائبين</span></div>
            <div><b x-text="summary.covered"></b><span>كُلف لها بديل</span></div>
            <div><b x-text="summary.uncovered"></b><span>دون بديل</span></div>
        </div>
        <div class="wrap">
            <table>
                <thead><tr><th>الحصة</th><th>الفصل</th><th>المقرر</th><th>المعلم الغائب</th><th>البديل</th><th>الإجراء</th></tr></thead>
                <tbody>
                    <template x-for="lesson in lessons" :key="lesson.entry_id">
                        <tr>
                            <td><span x-text="'الحصة ' + lesson.period.no"></span><div class="small ltr" x-text="lesson.period.start + ' - ' + lesson.period.end"></div></td>
                            <td x-text="lesson.class.name"></td>
                            <td x-text="lesson.course.name"></td>
                            <td><span x-text="lesson.absent_teacher.full_name"></span><div><span class="tag" x-text="lesson.absence_status_label"></span></div></td>
                            <td>
                                <span class="tag warn" x-show="!lesson.substitution">دون بديل</span>
                                <template x-if="lesson.substitution">
                                    <div>
                                        <span x-text="lesson.substitution.teacher.full_name"></span>
                                        <div><span class="tag" :class="{ info: lesson.substitution.status === 'ASSIGNED', ok: lesson.substitution.status === 'DONE', bad: lesson.substitution.status === 'NOT_DONE' }" x-text="lesson.substitution.status_label"></span></div>
                                        <div class="small" x-text="lesson.substitution.notes"></div>
                                    </div>
                                </template>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <button type="button" class="btn sm" x-show="!lesson.substitution" :disabled="busy" @click="pick(lesson)">تكليف</button>
                                    <button type="button" class="btn sec sm" x-show="lesson.substitution && lesson.substitution.status !== 'DONE'" :disabled="busy" @click="setStatus(lesson.substitution, 'DONE')">نُفذت</button>
                                    <button type="button" class="btn sec sm" x-show="lesson.substitution && lesson.substitution.status !== 'NOT_DONE'" :disabled="busy" @click="setStatus(lesson.substitution, 'NOT_DONE')">لم تُنفذ</button>
                                    <button type="button" class="btn bad sm" x-show="lesson.substitution" :disabled="busy" @click="chosen = lesson; $refs.cancel.showModal()">إلغاء التكليف</button>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

    <dialog x-ref="pick" aria-labelledby="pick-title">
        <h2 id="pick-title">تكليف معلم بديل</h2>
        <p class="small" x-text="chosen ? 'الحصة ' + chosen.period.no + '، ' + chosen.class.name + '، ' + chosen.course.name + '، بدلاً من ' + chosen.absent_teacher.full_name : ''"></p>
        <div class="msg err" role="alert" x-show="error" x-text="error"></div>
        <label>ملاحظات (اختياري)<input type="text" maxlength="500" x-model="notes"></label>
        <p class="empty" x-show="candidates === null && !error">جارٍ التحميل...</p>
        <p class="empty" x-show="candidates !== null && candidates.length === 0">لا يوجد معلم متاح في هذا الوقت.</p>
        <div class="wrap" x-show="candidates !== null && candidates.length > 0">
            <table>
                <thead><tr><th>المعلم</th><th class="num">حصص اليوم</th><th class="num">حصص الأسبوع</th><th class="num">احتياط الشهر</th><th></th></tr></thead>
                <tbody>
                    <template x-for="c in (candidates || [])" :key="c.id">
                        <tr>
                            <td>
                                <span x-text="c.full_name"></span>
                                <span class="tag info" x-show="c.on_reserve">في جدول الاحتياط</span>
                                <span class="tag ok" x-show="c.specialization_match">من تخصصه</span>
                            </td>
                            <td class="num" x-text="c.today_lessons"></td>
                            <td class="num" x-text="c.week_lessons"></td>
                            <td class="num" x-text="c.month_substitutions"></td>
                            <td><button type="button" class="btn sm" :disabled="busy" @click="assign(c)" :aria-label="'تكليف ' + c.full_name">تكليف</button></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="foot"><button type="button" class="btn sec" @click="$refs.pick.close()">إغلاق</button></div>
    </dialog>

    <dialog x-ref="cancel" aria-labelledby="cancel-title">
        <h2 id="cancel-title">إلغاء التكليف</h2>
        <p x-text="chosen && chosen.substitution ? 'يُلغى تكليف ' + chosen.substitution.teacher.full_name + ' وتبقى الحصة دون بديل. لا يمكن التراجع عن الإلغاء.' : ''"></p>
        <div class="foot">
            <button type="button" class="btn bad" :disabled="busy" @click="$refs.cancel.close(); setStatus(chosen.substitution, 'CANCELLED')">إلغاء التكليف</button>
            <button type="button" class="btn sec" @click="$refs.cancel.close()">رجوع</button>
        </div>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
window.pageFn = function () {
    return {
        ...teachersPage(),
        branchId: @js($branchId),
        date: @js($date),
        lessons: [], summary: { total: 0, covered: 0, uncovered: 0 }, loaded: false,
        chosen: null, candidates: null, notes: '',

        init() { this.load(); },

        async fetchDay() {
            const data = await TeachersApi.get('/substitutions', { branch_id: this.branchId, date: this.date });
            this.lessons = data.lessons;
            this.summary = data.summary;
            this.loaded = true;
        },

        changeDay(input) {
            if (input.value && !this.busy) { this.date = input.value; this.load(); }
            input.value = this.date;
        },

        load() {
            this.loaded = false; this.lessons = [];
            if (this.branchId) { this.run(() => this.fetchDay(), false); }
        },

        pick(lesson) {
            this.chosen = lesson; this.candidates = null; this.notes = '';
            this.$refs.pick.showModal();
            this.run(async () => {
                this.candidates = (await TeachersApi.get('/substitutions/candidates', { entry_id: lesson.entry_id, date: this.date })).items;
            }, false);
        },

        async assign(candidate) {
            const done = await this.run(async () => {
                await TeachersApi.post('/substitutions', { entry_id: this.chosen.entry_id, date: this.date, teacher_id: candidate.id, notes: this.notes });
                await this.fetchDay();
            }, 'كُلف المعلم البديل.');
            if (done) { this.$refs.pick.close(); }
        },

        setStatus(substitution, status) {
            this.run(async () => {
                await TeachersApi.put('/substitutions/' + substitution.id, { status: status });
                await this.fetchDay();
            }, status === 'CANCELLED' ? 'أُلغي التكليف.' : 'حُفظ التكليف.');
        },
    };
};
</script>
@endpush
