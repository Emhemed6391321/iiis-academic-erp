@extends('teachers._layout', ['active' => 'classes'])

@section('title', 'الفصول وإسناد المقررات')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.classes', 'steps' => [
        'اختر الفرع والعام الدراسي.',
        'أضف فصول كل سنة دراسية.',
        'اضغط «الإسناد» بجانب الفصل، ثم أسند كل مقرر إلى معلمه وحدد حصصه في الأسبوع.',
        'انتقل إلى جداول الحصص لتوزيع الحصص على الأيام.',
    ]])

    <div class="card filters">
        <label x-show="boot.branches.length > 1">الفرع
            <select x-model.number="branchId" @change="load()" :disabled="busy">
                <template x-for="b in boot.branches" :key="b.id"><option :value="b.id" :selected="b.id === branchId" x-text="b.name"></option></template>
            </select>
        </label>
        <label>العام الدراسي
            <select x-model.number="yearId" @change="load()" :disabled="busy">
                <template x-for="y in boot.years" :key="y.id"><option :value="y.id" :selected="y.id === yearId" x-text="y.name"></option></template>
            </select>
        </label>
    </div>

    <div class="msg warn" x-show="loaded && !hasPeriods" x-cloak>
        لم تُضبط أوقات الحصص لهذا الفرع، ولا يمكن بناء الجدول قبل ضبطها.
        <a x-show="boot.canManage" href="/teachers/settings">اضبط أوقات الحصص</a>
    </div>

    <div class="card">
        <div class="bar">
            <h2>الفصول</h2>
            <button type="button" class="btn" x-show="canManage" x-cloak @click="openClass(null)">إضافة فصل</button>
        </div>
        <div class="empty" x-show="busy && !loaded">جار التحميل...</div>
        <div class="empty" x-show="loaded && classes.length === 0" x-cloak>لا توجد فصول في هذا العام.</div>
        <div class="wrap" x-show="classes.length" x-cloak>
            <table>
                <thead><tr><th>الفصل</th><th>السنة الدراسية</th><th>الشعبة</th><th>النوع</th><th>القاعة</th><th class="num">الحصص المسندة</th><th class="num">الموزعة في الجدول</th><th>الحالة</th><th></th></tr></thead>
                <tbody>
                    <template x-for="c in classes" :key="c.id">
                        <tr>
                            <td x-text="c.name"></td>
                            <td x-text="c.study_year"></td>
                            <td x-text="c.department || 'كل الشعب'"></td>
                            <td x-text="c.gender_type_label"></td>
                            <td x-text="c.room || '-'"></td>
                            <td class="num" x-text="c.assigned_periods"></td>
                            <td class="num" x-text="c.scheduled"></td>
                            <td><span class="tag" :class="c.is_active ? 'ok' : 'warn'" x-text="c.is_active ? 'مفعل' : 'موقوف'"></span></td>
                            <td>
                                <div class="row-actions">
                                    <button type="button" class="btn sec sm" :disabled="busy" @click="select(c)">الإسناد</button>
                                    <a class="btn sec sm" :href="'/teachers/timetable?id=' + c.id + '&branch_id=' + branchId + '&year_id=' + yearId">الجدول</a>
                                    <button type="button" class="btn sec sm" x-show="canManage" @click="openClass(c)">تعديل</button>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card" x-show="selected" x-cloak>
        <div class="bar">
            <h2 x-text="'إسناد المقررات: ' + (selected ? selected.name : '')"></h2>
            <button type="button" class="btn" x-show="canManage && selected && selected.is_active" @click="openAssign()">إسناد مقرر</button>
        </div>
        <div class="empty" x-show="assignments.length === 0">لم يُسند إلى هذا الفصل أي مقرر.</div>
        <div class="wrap" x-show="assignments.length">
            <table>
                <thead><tr><th>المقرر</th><th>المعلم</th><th class="num">في الأسبوع</th><th class="num">في الجدول</th><th>من</th><th>إلى</th><th></th></tr></thead>
                <tbody>
                    <template x-for="a in assignments" :key="a.id">
                        <tr>
                            <td x-text="a.course.name"></td>
                            <td x-text="a.teacher.full_name"></td>
                            <td class="num" x-text="a.weekly_periods"></td>
                            <td class="num" x-text="a.scheduled"></td>
                            <td class="ltr" x-text="a.started_on"></td>
                            <td><span class="ltr" x-show="!a.active" x-text="a.ended_on"></span><span class="tag ok" x-show="a.active">قائم</span></td>
                            <td>
                                <div class="row-actions" x-show="canManage && a.active">
                                    <button type="button" class="btn sec sm" @click="openWeekly(a)">عدد الحصص</button>
                                    <button type="button" class="btn sec sm" @click="openChange(a, 'replace')">استبدال المعلم</button>
                                    <button type="button" class="btn bad sm" @click="openChange(a, 'end')">إنهاء</button>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

    <dialog x-ref="classDialog">
        <h2 x-text="classForm.id ? 'تعديل الفصل' : 'إضافة فصل'"></h2>
        <div class="msg err" role="alert" x-show="error" x-text="error"></div>
        <form @submit.prevent="saveClass()">
            <div class="grid2">
                <label>اسم الفصل <input type="text" x-model="classForm.name" maxlength="60" required></label>
                <label>السنة الدراسية
                    <select x-model="classForm.study_year_id" required>
                        <option value="">اختر</option>
                        <template x-for="s in boot.studyYears" :key="s.id"><option :value="s.id" :selected="s.id == classForm.study_year_id" x-text="s.name"></option></template>
                    </select>
                </label>
                <label>الشعبة
                    <select x-model="classForm.department_id">
                        <option value="">كل الشعب</option>
                        <template x-for="d in boot.departments" :key="d.id"><option :value="d.id" :selected="d.id == classForm.department_id" x-text="d.name"></option></template>
                    </select>
                </label>
                <label>النوع
                    <select x-model="classForm.gender_type" required>
                        <template x-for="[code, label] in Object.entries(boot.genders)" :key="code"><option :value="code" :selected="code === classForm.gender_type" x-text="label"></option></template>
                    </select>
                </label>
                <label>القاعة <input type="text" x-model="classForm.room" maxlength="80"></label>
                <label class="check" x-show="classForm.id"><input type="checkbox" x-model="classForm.is_active"> الفصل مفعل</label>
            </div>
            <p class="small" x-show="classForm.id && !classForm.is_active">الفصل الموقوف لا يقبل إسناداً ولا حصصاً. يجب إنهاء حصصه القائمة أولاً.</p>
            <div class="foot">
                <button type="submit" class="btn" :disabled="busy">حفظ</button>
                <button type="button" class="btn sec" @click="$refs.classDialog.close()">إغلاق</button>
            </div>
        </form>
    </dialog>

    <dialog x-ref="assignDialog">
        <h2>إسناد مقرر</h2>
        <div class="msg err" role="alert" x-show="error" x-text="error"></div>
        <div class="msg warn" x-show="courses.length === 0">لا توجد مقررات لهذه السنة الدراسية في هذا العام.</div>
        <form @submit.prevent="saveAssign()">
            <div class="grid2">
                <label>المقرر
                    <select x-model="assignForm.course_id" @change="suggestWeekly()" required>
                        <option value="">اختر</option>
                        <template x-for="c in courses" :key="c.id"><option :value="c.id" x-text="c.name"></option></template>
                    </select>
                </label>
                <label>المعلم
                    <select x-model="assignForm.teacher_id" required>
                        <option value="">اختر</option>
                        <template x-for="t in teachers" :key="t.id"><option :value="t.id" x-text="t.full_name + ' (' + t.file_number + ')'"></option></template>
                    </select>
                </label>
                <label>عدد الحصص في الأسبوع <input type="number" x-model="assignForm.weekly_periods" min="1" max="40" required></label>
            </div>
            <div class="foot">
                <button type="submit" class="btn" :disabled="busy">إسناد</button>
                <button type="button" class="btn sec" @click="$refs.assignDialog.close()">إغلاق</button>
            </div>
        </form>
    </dialog>

    <dialog x-ref="weeklyDialog">
        <h2>عدد الحصص في الأسبوع</h2>
        <div class="msg err" role="alert" x-show="error" x-text="error"></div>
        <form @submit.prevent="saveWeekly()">
            <label>العدد <input type="number" x-model="weeklyForm.weekly_periods" min="1" max="40" required></label>
            <p class="small">لا يقل العدد عن الحصص الموزعة في الجدول.</p>
            <div class="foot">
                <button type="submit" class="btn" :disabled="busy">حفظ</button>
                <button type="button" class="btn sec" @click="$refs.weeklyDialog.close()">إغلاق</button>
            </div>
        </form>
    </dialog>

    <dialog x-ref="changeDialog">
        <h2 x-text="change.mode === 'end' ? 'إنهاء الإسناد' : 'استبدال المعلم'"></h2>
        <div class="msg err" role="alert" x-show="error" x-text="error"></div>
        <form @submit.prevent="saveChange()">
            <p x-show="change.item" x-text="change.item ? change.item.course.name + '، ' + change.item.teacher.full_name : ''"></p>
            <div class="msg warn" x-show="change.mode === 'end'" x-text="'سيُنهى الإسناد وتتوقف حصصه في الجدول (عددها ' + (change.item ? change.item.scheduled : 0) + '). تبقى الحصص السابقة محفوظة.'"></div>
            <div class="msg warn" x-show="change.mode === 'replace'" x-text="'ستنتقل حصص الجدول (عددها ' + (change.item ? change.item.scheduled : 0) + ') إلى المعلم الجديد، وتبقى الحصص السابقة باسم المعلم الحالي.'"></div>
            <div class="grid2">
                <label class="wide" x-show="change.mode === 'replace'">المعلم الجديد
                    <select x-model="change.teacher_id" :required="change.mode === 'replace'">
                        <option value="">اختر</option>
                        <template x-for="t in teachers" :key="t.id"><option :value="t.id" x-text="t.full_name + ' (' + t.file_number + ')'"></option></template>
                    </select>
                </label>
                <label class="wide">السبب <textarea x-model="change.reason" minlength="5" maxlength="500" required></textarea></label>
            </div>
            <div class="foot">
                <button type="submit" class="btn" :class="change.mode === 'end' && 'bad'" :disabled="busy" x-text="change.mode === 'end' ? 'تأكيد الإنهاء' : 'تأكيد الاستبدال'"></button>
                <button type="button" class="btn sec" @click="$refs.changeDialog.close()">إغلاق</button>
            </div>
        </form>
    </dialog>
</div>
@endsection

@push('scripts')
<script>
    window.pageFn = function () {
        const boot = @js($boot);

        return {
            ...teachersPage(),
            boot: boot,
            branchId: boot.branchId,
            yearId: boot.yearId,
            loaded: false, hasPeriods: true, canManage: false,
            classes: [], selected: null, assignments: [], courses: [], teachers: [],
            classForm: {}, assignForm: {}, weeklyForm: {}, change: { mode: 'end', item: null, teacher_id: '', reason: '' },

            init() { this.load(); },
            load() {
                this.loaded = false; this.selected = null; this.classes = []; this.assignments = [];
                return this.run(async () => {
                    const periods = await TeachersApi.get('/periods', { branch_id: this.branchId });
                    this.hasPeriods = periods.items.some((p) => p.is_active);
                    await this.fetchClasses();
                    this.loaded = true;
                }, false);
            },
            async fetchClasses() {
                const data = await TeachersApi.get('/classes', { branch_id: this.branchId, year_id: this.yearId });
                this.classes = data.items;
                this.canManage = data.can_manage;
                if (this.selected) { this.selected = this.classes.find((c) => c.id === this.selected.id) || null; }
            },
            async fetchAssignments() {
                if (!this.selected) { return; }
                const data = await TeachersApi.get('/assignments', { class_id: this.selected.id });
                this.assignments = data.items;
                this.courses = data.courses;
            },
            async fetchTeachers() {
                this.teachers = (await TeachersApi.get('', { mode: 'pick', branch_id: this.branchId })).items;
            },
            select(c) {
                this.selected = c; this.assignments = [];
                return this.run(() => this.fetchAssignments(), false);
            },
            async refresh() { await this.fetchClasses(); await this.fetchAssignments(); },

            openClass(c) {
                this.error = '';
                this.classForm = c
                    ? { id: c.id, name: c.name, study_year_id: c.study_year_id, department_id: c.department_id || '', gender_type: c.gender_type, room: c.room || '', is_active: c.is_active }
                    : { id: null, name: '', study_year_id: '', department_id: '', gender_type: 'MIXED', room: '', is_active: true };
                this.$refs.classDialog.showModal();
            },
            saveClass() {
                const f = this.classForm;
                const body = { ...f, department_id: f.department_id || null, branch_id: this.branchId, year_id: this.yearId };
                return this.run(async () => {
                    await (f.id ? TeachersApi.put('/classes/' + f.id, body) : TeachersApi.post('/classes', body));
                    this.$refs.classDialog.close();
                    await this.refresh();
                }, 'حُفظ الفصل.');
            },
            openAssign() {
                this.assignForm = { course_id: '', teacher_id: '', weekly_periods: 2 };
                return this.run(async () => {
                    await this.fetchTeachers();
                    this.$refs.assignDialog.showModal();
                }, false);
            },
            suggestWeekly() {
                const course = this.courses.find((c) => c.id == this.assignForm.course_id);
                if (course) { this.assignForm.weekly_periods = course.weekly_hours; }
            },
            saveAssign() {
                return this.run(async () => {
                    await TeachersApi.post('/assignments', { ...this.assignForm, teaching_class_id: this.selected.id });
                    this.$refs.assignDialog.close();
                    await this.refresh();
                }, 'أُسند المقرر إلى المعلم.');
            },
            openWeekly(a) {
                this.error = '';
                this.weeklyForm = { id: a.id, weekly_periods: a.weekly_periods };
                this.$refs.weeklyDialog.showModal();
            },
            saveWeekly() {
                return this.run(async () => {
                    await TeachersApi.put('/assignments/' + this.weeklyForm.id, { weekly_periods: this.weeklyForm.weekly_periods });
                    this.$refs.weeklyDialog.close();
                    await this.refresh();
                }, 'حُفظ عدد الحصص.');
            },
            openChange(a, mode) {
                this.change = { mode: mode, item: a, teacher_id: '', reason: '' };
                return this.run(async () => {
                    if (mode === 'replace') { await this.fetchTeachers(); }
                    this.$refs.changeDialog.showModal();
                }, false);
            },
            saveChange() {
                const c = this.change;
                return this.run(async () => {
                    await TeachersApi.post('/assignments/' + c.item.id + '/' + c.mode, { teacher_id: c.teacher_id, reason: c.reason });
                    this.$refs.changeDialog.close();
                    await this.refresh();
                }, c.mode === 'end' ? 'أُنهي الإسناد.' : 'استُبدل المعلم.');
            },
        };
    };
</script>
@endpush
