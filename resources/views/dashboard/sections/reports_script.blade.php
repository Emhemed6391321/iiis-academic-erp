{{-- 008 T022: the reports screen's logic, a self-contained Alpine component (not part of scripts.blade.php). Nothing is loaded from outside. --}}
<script>
window.reportsScreen = function (boot) {
    var USES = {
        'comparison.branches': ['year', 'level', 'round', 'type', 'prelim'],
        'comparison.years': ['range', 'level', 'round', 'type', 'prelim'],
        'comparison.subjects': ['year', 'level', 'round', 'subject', 'type', 'prelim'],
        'gender': ['year', 'branch', 'level', 'round', 'gender', 'type', 'prelim'],
        'subjects': ['year', 'branch', 'level', 'round', 'gender', 'subject', 'type', 'prelim', 'byBranch'],
        'lists.passed': ['year', 'branch', 'level', 'round', 'type'],
        'lists.failed': ['year', 'branch', 'level', 'round', 'type'],
        'lists.general-result': ['year', 'branch', 'level', 'round', 'type'],
        'lists.branch-marks': ['year', 'branch', 'level', 'round', 'prelim'],
        'lists.suspended': ['year', 'branch', 'level', 'type'],
        'lists.exceptional-year': ['year', 'branch', 'level', 'type'],
        'lists.failed-subjects': ['year', 'branch', 'level', 'round', 'type', 'student'],
        'lists.exhausted-years': ['year', 'branch', 'level', 'type'],
        'grade-bands': ['year', 'branch', 'level', 'round', 'type', 'prelim'],
        'top-students': ['year', 'branch', 'type'],
        'admin.absence': ['year', 'branch', 'level', 'round', 'subject', 'names'],
        'admin.zeros': ['year', 'branch', 'level', 'round', 'subject'],
        'admin.completion': ['year', 'branch', 'level', 'subject'],
        'admin.outliers': ['year', 'branch', 'level', 'round', 'subject'],
        'admin.student-counts': ['year', 'branch', 'level', 'type'],
        'admin.struggling': ['year', 'branch', 'level', 'round', 'type'],
        'reconciliation.post-promotion': ['year', 'branch'],
        'periodic': ['year', 'branch']
    };
    var PATHS = {
        'comparison.branches': 'comparison/branches', 'comparison.years': 'comparison/years', 'comparison.subjects': 'comparison/subjects',
        'gender': 'gender', 'subjects': 'subjects', 'lists.passed': 'lists/passed', 'lists.failed': 'lists/failed', 'lists.general-result': 'lists/general-result', 'lists.branch-marks': 'lists/branch-marks', 'lists.suspended': 'lists/suspended', 'lists.exceptional-year': 'lists/exceptional-year', 'lists.failed-subjects': 'lists/failed-subjects', 'lists.exhausted-years': 'lists/exhausted-years',
        'grade-bands': 'grade-bands', 'top-students': 'top-students', 'admin.absence': 'admin/absence', 'admin.zeros': 'admin/zeros',
        'admin.completion': 'admin/completion', 'admin.outliers': 'admin/outliers', 'admin.student-counts': 'admin/student-counts',
        'admin.struggling': 'admin/struggling', 'reconciliation.post-promotion': 'reconciliation/post-promotion', 'periodic': 'periodic'
    };
    function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; }

    return {
        years: boot.years, levels: boot.levels, branches: boot.branches, central: boot.central, canPreliminary: boot.canPreliminary, canSubmit: boot.canSubmit, canSettings: boot.canSettings, subjects: boot.subjects, settings: { outlier_threshold: '', export_row_cap: '', periodic_due_days: '' }, settingsMsg: '', periodicMsg: '',
        pf: { actual_start_date: '', partial_held: false, semester_held: false, final_exam_entrants: '', classes: {} },
        catalog: [], code: '', busy: false, error: '', result: null,
        ov: { year: '', data: null, busy: false, error: '', open: {} },
        f: { academic_year_id: '', year_from: '', year_to: '', branch_id: '', study_level_id: '', subject_id: '', enrollment_type: '', gender: 'ALL', round: 'FIRST', include_preliminary: false, byBranch: false, names: false, student: '' },

        rpRestore: function () {
            if (!window.PageState) return;
            var s = window.PageState.restore('dash.reports', { code: '', academic_year_id: '', year_from: '', year_to: '', branch_id: '', study_level_id: '', subject_id: '', enrollment_type: '', gender: '', round: '', include_preliminary: '', byBranch: '', names: '', ov_year: '' });
            var has = function (list, id) { return id === '' || list.some(function (x) { return String(x.id) === String(id); }); };
            var f = this.f;
            ['academic_year_id', 'year_from', 'year_to'].forEach(function (k) { if (has(this.years, s[k])) f[k] = s[k]; }, this);
            if (has(this.levels, s.study_level_id)) f.study_level_id = s.study_level_id;
            if (has(this.subjects, s.subject_id)) f.subject_id = s.subject_id;
            if (this.branches.length && has(this.branches, s.branch_id)) f.branch_id = s.branch_id;
            if (s.enrollment_type === 'REGULAR' || s.enrollment_type === 'INTISAB') f.enrollment_type = s.enrollment_type;
            if (['ALL', 'MALE', 'FEMALE'].indexOf(s.gender) !== -1) f.gender = s.gender;
            if (['FIRST', 'SECOND', 'SPECIAL', 'SUPPLEMENTARY'].indexOf(s.round) !== -1) f.round = s.round;
            if (this.canPreliminary) f.include_preliminary = s.include_preliminary === 'true';
            f.byBranch = s.byBranch === 'true' && this.branches.length > 0;
            f.names = s.names === 'true';
            if (has(this.years, s.ov_year)) this.ov.year = s.ov_year;
            this.rpSavedCode = s.code;
        },
        rpRemember: function () {
            if (!window.PageState) return;
            var f = this.f;
            window.PageState.save('dash.reports', { code: this.code, academic_year_id: f.academic_year_id, year_from: f.year_from, year_to: f.year_to, branch_id: f.branch_id, study_level_id: f.study_level_id, subject_id: f.subject_id, enrollment_type: f.enrollment_type, gender: f.gender, round: f.round, include_preliminary: f.include_preliminary, byBranch: f.byBranch, names: f.names, ov_year: this.ov.year }, { url: false });
        },
        reportsInit: function () {
            var self = this;
            this.rpRestore();
            this.$watch('f', function () { self.rpRemember(); });
            this.$watch('code', function () { self.rpRemember(); });
            this.$watch('ov.year', function () { self.rpRemember(); });
            this.$watch('currentSection', function (v) { if (v === 'reports') { self.loadCatalog(); self.ovLoad(); } });
            if (this.currentSection === 'reports') { this.loadCatalog(); this.ovLoad(); }
        },
        ovLoad: async function () {
            this.ov.busy = true; this.ov.error = '';
            var res = await this.api('overview', { year: this.ov.year });
            this.ov.busy = false;
            if (res.ok) { this.ov.data = res.data.data; } else { this.ov.data = null; this.ov.error = this.message(res); }
        },
        ovOpen: function (link) {
            if (link.kind === 'url') { window.location.href = link.url; return; }
            this.code = link.code; this.reportsPick();
            if (this.ov.data) this.f.academic_year_id = this.ov.data.year.id;
            this.reportsRun(1);
        },
        loadCatalog: async function () {
            if (this.catalog.length) return;
            var res = await this.api('catalog', {});
            if (res.ok) this.catalog = (res.data.data && res.data.data.reports) || [];
            if (this.rpSavedCode && !this.code && this.catalog.some(function (r) { return r.code === this.rpSavedCode; }, this)) this.code = this.rpSavedCode;
            if (this.canSettings) this.loadSettings();
        },
        reportsPick: function () { this.result = null; this.error = ''; },
        uses: function (what) { return (USES[this.code] || []).indexOf(what) !== -1; },

        api: async function (path, params) {
            var q = new URLSearchParams();
            Object.keys(params).forEach(function (k) { if (params[k] !== '' && params[k] !== null && params[k] !== false && params[k] !== undefined) q.set(k, params[k] === true ? '1' : params[k]); });
            var response;
            try {
                response = await fetch('/api/v1/reports/' + path + (q.toString() ? '?' + q.toString() : ''), { headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            } catch (e) { return { ok: false, status: 0, data: {} }; }
            var data = {};
            try { data = await response.json(); } catch (e) { data = {}; }
            return { ok: response.ok && data.status !== 'error', status: response.status, data: data };
        },
        message: function (res) {
            var d = res.data || {};
            if (res.status === 0) return 'تعذر الاتصال بالخادم؛ تحقق من الشبكة ثم أعد المحاولة.';
            if (res.status === 401 || res.status === 419) return 'انتهت الجلسة؛ حدّث الصفحة وسجّل الدخول من جديد.';
            if (res.status === 403) return 'ليس لديك صلاحية هذا التقرير أو هذه البيانات.';
            if (res.status === 423) return 'وحدة التقارير مقفلة حالياً.';
            if (res.status === 422 && d.errors) { var first = Object.values(d.errors)[0]; if (first && first[0]) return first[0]; }
            if (d.message && /[؀-ۿ]/.test(d.message)) return d.message;
            return res.status >= 500 ? 'تعذر إتمام العملية بسبب خطأ في الخادم.' : 'تعذر تحميل التقرير.';
        },
        reportsRun: async function (page) {
            if (!this.code) return;
            this.busy = true; this.error = '';
            var params = {
                academic_year_id: this.uses('year') ? this.f.academic_year_id : '', year_from: this.uses('range') ? this.f.year_from : '', year_to: this.uses('range') ? this.f.year_to : '',
                branch_id: this.uses('branch') ? this.f.branch_id : '', study_level_id: this.uses('level') ? this.f.study_level_id : '', subject_id: this.uses('subject') ? this.f.subject_id : '', enrollment_type: this.uses('type') ? this.f.enrollment_type : '',
                gender: this.uses('gender') ? this.f.gender : '', round: this.uses('round') ? this.f.round : '',
                include_preliminary: this.uses('prelim') && this.canPreliminary ? this.f.include_preliminary : false,
                group_by: this.uses('byBranch') && this.f.byBranch ? 'branch' : '', with_names: this.uses('names') && this.f.names ? true : '', student: this.uses('student') ? this.f.student : '', page: page || 1
            };
            var res = await this.api(PATHS[this.code], params);
            this.busy = false;
            if (!res.ok) { this.result = null; this.error = this.message(res); return; }
            this.result = res.data.data;
        },

        entry: function () { var c = null; for (var i = 0; i < this.catalog.length; i++) if (this.catalog[i].code === this.code) c = this.catalog[i]; return c; },
        formats: function () { var e = this.entry(); return e ? e.formats : []; },
        reportsExport: function (format) {
            var q = new URLSearchParams(); var f = this.f;
            var map = { academic_year_id: this.uses('year') ? f.academic_year_id : '', year_from: this.uses('range') ? f.year_from : '', year_to: this.uses('range') ? f.year_to : '', branch_id: this.uses('branch') ? f.branch_id : '', study_level_id: this.uses('level') ? f.study_level_id : '', subject_id: this.uses('subject') ? f.subject_id : '', enrollment_type: this.uses('type') ? f.enrollment_type : '',
                round: this.uses('round') ? f.round : '', gender: this.uses('gender') ? f.gender : '', student: this.uses('student') ? f.student : '', with_names: this.uses('names') && f.names ? '1' : '',
                include_preliminary: this.uses('prelim') && this.canPreliminary && f.include_preliminary ? '1' : '', group_by: this.uses('byBranch') && f.byBranch ? 'branch' : '' };
            Object.keys(map).forEach(function (k) { if (map[k] !== '' && map[k] !== null && map[k] !== undefined) q.set(k, map[k]); });
            q.set('format', format);
            window.open('/api/v1/reports/' + this.code + '/export?' + q.toString(), format === 'print' ? '_blank' : '_self');
        },
        send: async function (method, path, body) {
            var response;
            try { response = await fetch('/api/v1/reports/' + path, { method: method, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', body: JSON.stringify(body) }); } catch (e) { return { ok: false, status: 0, data: {} }; }
            var data = {}; try { data = await response.json(); } catch (e) { data = {}; }
            return { ok: response.ok && data.status !== 'error', status: response.status, data: data };
        },
        loadSettings: async function () {
            var res = await this.api('settings', {});
            if (res.ok) this.settings = res.data.data.settings;
        },
        saveSettings: async function () {
            var s = this.settings; var names = { outlier_threshold: 'حد الدرجات الشاذة', export_row_cap: 'سقف صفوف التصدير', periodic_due_days: 'مهلة التقرير الدوري' };
            for (var k in names) { if (s[k] === '' || s[k] === null || s[k] === undefined || !(Number(s[k]) >= 1)) { this.settingsMsg = 'أدخل رقماً صحيحاً في حقل ' + names[k] + '.'; return; } }
            var res = await this.send('PUT', 'settings', { outlier_threshold: Number(this.settings.outlier_threshold), export_row_cap: Number(this.settings.export_row_cap), periodic_due_days: Number(this.settings.periodic_due_days) });
            this.settingsMsg = res.ok ? 'حُفظت الإعدادات.' : this.message(res);
        },
        savePeriodic: async function () {
            if (!this.f.academic_year_id) { this.periodicMsg = 'حدّد العام الدراسي.'; return; }
            if (this.pf.final_exam_entrants !== '' && this.pf.final_exam_entrants !== null && !(Number(this.pf.final_exam_entrants) >= 0)) { this.periodicMsg = 'عدد المتقدمين رقم صحيح.'; return; }
            var body = { academic_year_id: Number(this.f.academic_year_id), partial_exams: { partial_held: !!this.pf.partial_held, semester_held: !!this.pf.semester_held } };
            if (this.pf.actual_start_date) body.actual_start_date = this.pf.actual_start_date;
            if (this.pf.final_exam_entrants !== '') body.final_exam_entrants = Number(this.pf.final_exam_entrants);
            var classes = {}; var any = false;
            for (var i = 0; i < this.levels.length; i++) {
                var v = this.pf.classes[this.levels[i].id];
                if (v === '' || v === null || v === undefined) continue;
                if (!(Number(v) >= 0) || Math.floor(Number(v)) !== Number(v)) { this.periodicMsg = 'عدد الفصول رقم صحيح في ' + this.levels[i].name + '.'; return; }
                classes[this.levels[i].id] = Number(v); any = true;
            }
            if (any) body.classes_per_stage = classes;
            var res = await this.send('POST', 'periodic', body);
            this.periodicMsg = res.ok ? 'سُجّل التقرير الدوري.' : this.message(res);
            if (res.ok) this.reportsRun(1);
        },

        hasState: function () { return !!(this.result && this.result.rows.some(function (r) { return r.state; })); },
        hasTotals: function () { return !!(this.result && this.result.totals && Object.keys(this.result.totals).length && this.result.rows.length && !this.result.pagination); },
        cell: function (row, c) {
            var v = row[c.key];
            if (c.type === 'pct') return (v === null || v === undefined) ? 'لا ينطبق' : Number(v).toFixed(2) + '%';
            if (v === null || v === undefined || v === '') return '-';
            return String(v);
        },
        totalCell: function (c) {
            var v = this.result.totals[c.key];
            if (v === undefined) return '';
            return this.cell({ x: v }, { key: 'x', type: c.type });
        },
        chartRows: function () {
            if (!this.result || this.result.pagination) return [];
            var first = this.result.columns[0].key;
            return this.result.rows.filter(function (r) { return typeof r.pass_pct === 'number'; }).map(function (r) {
                var label = r[first] + (r.gender_label ? ' - ' + r.gender_label : '') + (r.branch && first !== 'branch' ? ' - ' + r.branch : '');
                return { label: label, value: Math.max(0, Math.min(100, r.pass_pct)), preliminary: r.state === 'PRELIMINARY' };
            });
        },
        fmtDate: function (iso) { try { return new Date(iso).toLocaleString('ar-LY'); } catch (e) { return iso; } },
        contextLine: function () {
            var c = this.result.meta.context || {};
            return [c.academic_year, c.branch, c.round_label, c.level].filter(Boolean).join(' - ');
        }
    };
};
</script>
