{{-- 007 US1-US4: logic of the historical-import screen (resources/views/dashboard/sections/import.blade.php). Independent of the other dashboard scripts:
     it only needs fetch, the CSRF meta tag and the parent's darkMode / hasPermission. The server is the authority; permission checks here only hide controls. --}}
<script>
    window.importHub = function () {
        var BASE = '/api/v1/import';
        var csrf = function () { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; };
        var MAP_LABELS = { branch: 'المعاهد', subject: 'المقررات', enrollment_type: 'صفة القيد', gender: 'الجنس', section: 'الشعبة', year: 'الأعوام الدراسية' };
        var INTERNAL_LABELS = { REGULAR: 'نظامي', INTISAB: 'انتساب', MALE: 'ذكر', FEMALE: 'أنثى' };
        var TEMPLATE_HELP = {
            students: 'ملف الطلبة: صف لكل طالب بهويته ورقمه الدراسي القديم.',
            enrollments: 'ملف القيود: قيد الطالب في كل عام ومعهد ومستوى.',
            marks: 'ملف الدرجات: درجة أعمال السنة ودرجة الامتحان لكل مقرر. لا مجاميع ولا نسب.'
        };
        var blankForm = function (type) {
            return { id: null, map_type: type, external_code: '', historical_name: '', academic_year_id: '', target_id: '', internal_code: '', hijri_year: '', gregorian_year: '', is_active: true, note: '', reason: '' };
        };

        return {
            tab: 'templates',
            loaded: false,
            busy: false,
            importError: '',
            importNotice: '',
            mapLabels: MAP_LABELS,
            mapOrder: ['branch', 'subject', 'enrollment_type', 'gender', 'section', 'year'],
            internalLabels: INTERNAL_LABELS,
            templateHelp: TEMPLATE_HELP,

            templates: [],
            batches: [],
            batchTotal: 0,
            batchPage: 1,
            rowPage: 1,
            discPage: 1,
            discPerPage: 100,
            discrepancyFilter: 'open',
            batchDetail: null,
            batchRows: [],
            batchRowsTotal: 0,
            rowFilter: { status: '', severity: '' },
            uploadForm: { template_type: 'students', inbox_file: '' },
            runningSlices: false,
            matches: [],
            matchTotal: 0,
            matchChoice: {},
            summary: null,
            approveForm: { note: '', ack: false },
            resultModes: {},
            modeErrors: {},
            rejectReason: '',
            executing: false,
            rollbackReason: '',
            rollbackUsages: [],
            rollingBack: false,
            discrepancies: [],
            discrepancyTotal: 0,
            discrepancyLoaded: false,
            discrepancyNote: {},

            codeType: 'branch',
            codeItems: [],
            codeTotal: 0,
            codeSearch: '',
            codeOptions: null,
            codeForm: null,
            codeDetail: null,
            deactivateTarget: null,
            deactivateReason: '',
            unmappedNames: [],
            bulkLinks: [],
            bulkReason: '',

            // ---- plumbing --------------------------------------------------------------------------------------
            async importReq(method, path, body, isForm) {
                var opts = { method: method, headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' };
                if (body !== undefined && method !== 'GET') {
                    if (isForm) { opts.body = body; } else { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
                }
                var res;
                try { res = await fetch(BASE + path, opts); } catch (e) { return { ok: false, status: 0, data: {} }; }
                var data = {};
                try { data = await res.json(); } catch (e) { data = {}; }
                return { ok: res.ok && data.status !== 'error', status: res.status, data: data };
            },
            importFail(res, fallback) {
                var d = res.data || {};
                var msg = d.message || fallback || 'تعذّر تنفيذ العملية.';
                if (res.status === 0) { msg = 'تعذّر الاتصال بالخادم. تحقق من الشبكة ثم أعد المحاولة.'; }
                if (res.status === 423) { msg = 'وحدة الاستيراد التاريخي مغلقة حالياً.'; }
                if (res.status === 403) { msg = 'ليست لديك صلاحية تنفيذ هذا الإجراء.'; }
                if (d.errors) {
                    var parts = [];
                    Object.keys(d.errors).forEach(function (k) { parts.push([].concat(d.errors[k]).join('، ')); });
                    if (parts.length) { msg += ' ' + parts.join(' '); }
                }
                this.importError = msg;
                this.importNotice = '';
            },
            importOk(msg) { this.importError = ''; this.importNotice = msg; },

            async importOpen() {
                if (this.loaded) { return; }
                this.loaded = true;
                await this.loadTemplates();
                if (this.hasPermission('import.view')) { await this.loadBatches(); }
            },

            // ---- templates -------------------------------------------------------------------------------------
            async loadTemplates() {
                var res = await this.importReq('GET', '/templates');
                if (res.ok) { this.templates = res.data.data.items; } else { this.importFail(res, 'تعذّر جلب القوالب.'); }
            },
            templateUrl(type) { return BASE + '/templates/' + type + '/download'; },

            // ---- batches ---------------------------------------------------------------------------------------
            pageCount(total, per) { return Math.max(1, Math.ceil(Number(total || 0) / per)); },
            async loadBatches(page) {
                if (page) { this.batchPage = page; }
                var res = await this.importReq('GET', '/batches?per_page=50&page=' + this.batchPage);
                if (res.ok) { this.batches = res.data.data.items; this.batchTotal = res.data.data.total; } else { this.importFail(res, 'تعذّر جلب الدفعات.'); }
            },
            async uploadFile(event, parentId) {
                var input = parentId ? this.$refs.resubmitFile : this.$refs.importFile;
                var file = input && input.files ? input.files[0] : null;
                var inbox = (this.uploadForm.inbox_file || '').trim();
                if (!file && !inbox) { this.importError = 'اختر ملفاً أو اكتب اسم ملف من صندوق الملفات الكبيرة.'; return; }
                var fd = new FormData();
                if (!parentId) { fd.append('template_type', this.uploadForm.template_type); }
                if (file) { fd.append('file', file); } else { fd.append('inbox_file', inbox); }
                this.busy = true;
                var res = await this.importReq('POST', parentId ? '/batches/' + parentId + '/resubmit' : '/batches', fd, true);
                this.busy = false;
                if (!res.ok) {
                    this.importFail(res, 'تعذّر رفع الملف.');
                    if (res.data && res.data.data && res.data.data.batch) { await this.loadBatches(); }
                    return;
                }
                if (input) { input.value = ''; }
                this.uploadForm.inbox_file = '';
                this.importOk(res.data.message);
                await this.loadBatches(1);
                await this.openBatch(res.data.data.id);
            },
            async openBatch(id) {
                if (!this.batchDetail || this.batchDetail.id !== id) { this.rowPage = 1; this.discPage = 1; this.discrepancies = []; this.discrepancyLoaded = false; }
                var res = await this.importReq('GET', '/batches/' + id);
                if (!res.ok) { this.importFail(res, 'تعذّر جلب الدفعة.'); return; }
                this.batchDetail = res.data.data;
                this.tab = 'batches';
                await this.loadRows();
                await this.loadReview();
            },
            // ---- review: matches, summary, approval, execution ---------------------------------------------
            async loadReview() {
                this.matches = []; this.summary = null;
                if (!this.batchDetail || !this.hasPermission('import.view')) { return; }
                var st = this.batchDetail.status;
                if (['validated', 'needs_review', 'approved', 'executing', 'executed', 'failed'].indexOf(st) === -1) { return; }
                var sum = await this.importReq('GET', '/batches/' + this.batchDetail.id + '/summary');
                if (sum.ok) {
                    this.summary = sum.data.data;
                    var ym = {}; (this.summary.years || []).forEach(function (y) { ym[y] = 'official_with_parallel'; });
                    this.resultModes = ym; this.modeErrors = {};
                }
                if (this.hasPermission('import.matches.resolve') && ['validated', 'needs_review'].indexOf(st) !== -1) {
                    var m = await this.importReq('GET', '/batches/' + this.batchDetail.id + '/matches');
                    if (m.ok) {
                        this.matches = m.data.data.items; this.matchTotal = m.data.data.total;
                        var self = this;
                        this.matches.forEach(function (it) { if (!self.matchChoice[it.row_id]) { self.matchChoice[it.row_id] = { decision: '', student_id: it.candidates.length ? it.candidates[0].student_id : '', fields: {} }; } });
                    }
                }
            },
            async resolveMatch(item) {
                var c = this.matchChoice[item.row_id];
                if (!c || !c.decision) { this.importError = 'اختر قراراً للصف: ربط أو إنشاء جديد أو تجاوز.'; return; }
                var body = { decision: c.decision, fields: c.fields };
                if (c.decision === 'link') { body.student_id = Number(c.student_id); }
                var res = await this.importReq('POST', '/batches/' + this.batchDetail.id + '/matches/' + item.row_id + '/resolve', body);
                if (!res.ok) { this.importFail(res, 'تعذّر حفظ القرار.'); return; }
                this.importOk(res.data.message);
                await this.openBatch(this.batchDetail.id);
            },
            async approveBatch() {
                if (!this.approveForm.note || this.approveForm.note.trim().length < 5) { this.importError = 'اكتب ملاحظة الاعتماد (5 أحرف على الأقل).'; return; }
                var res = await this.importReq('POST', '/batches/' + this.batchDetail.id + '/approve', { note: this.approveForm.note, ack_warnings: this.approveForm.ack, result_modes: this.resultModes });
                this.modeErrors = {};
                if (!res.ok) {
                    var bad = res.data && res.data.code === 'RESULT_MODE_INVALID' && res.data.errors ? [].concat(res.data.errors.result_modes || []) : [];
                    if (bad.length) { var me = {}; var self = this; bad.forEach(function (y) { me[y] = res.data.message; }); this.modeErrors = me; this.importError = res.data.message; this.importNotice = ''; return; }
                    this.importFail(res, 'تعذّر اعتماد الدفعة.'); return;
                }
                this.importOk(res.data.message);
                this.approveForm = { note: '', ack: false };
                await this.openBatch(this.batchDetail.id); await this.loadBatches();
            },
            async rejectBatch() {
                if (!this.rejectReason || this.rejectReason.trim().length < 5) { this.importError = 'اكتب سبب الرفض (5 أحرف على الأقل).'; return; }
                var res = await this.importReq('POST', '/batches/' + this.batchDetail.id + '/reject', { reason: this.rejectReason });
                if (!res.ok) { this.importFail(res, 'تعذّر رفض الدفعة.'); return; }
                this.importOk(res.data.message); this.rejectReason = '';
                await this.openBatch(this.batchDetail.id); await this.loadBatches();
            },
            async executeBatch() {
                if (this.executing) { return; }
                this.executing = true; this.importError = '';
                var path = this.batchDetail.status === 'approved' ? '/execute' : '/run-slice';
                var guard = 0;
                while (guard < 600) {
                    guard++;
                    var res = await this.importReq('POST', '/batches/' + this.batchDetail.id + path);
                    if (!res.ok) { this.importFail(res, 'توقف التنفيذ.'); break; }
                    this.batchDetail = Object.assign({}, this.batchDetail, res.data.data);
                    path = '/run-slice';
                    if (res.data.data.slice_done) { this.importOk(res.data.message); break; }
                }
                this.executing = false;
                await this.openBatch(this.batchDetail.id); await this.loadBatches();
            },
            async rollbackBatch() {
                if (this.rollingBack) { return; }
                if (!this.rollbackReason || this.rollbackReason.trim().length < 5) { this.importError = 'اكتب سبب التراجع (5 أحرف على الأقل).'; return; }
                this.rollingBack = true; this.importError = ''; this.rollbackUsages = [];
                var guard = 0;
                while (guard < 600) {
                    guard++;
                    var res = await this.importReq('POST', '/batches/' + this.batchDetail.id + '/rollback', { reason: this.rollbackReason });
                    if (!res.ok) {
                        this.rollbackUsages = (res.data && res.data.data && res.data.data.usages) || [];
                        this.importFail(res, 'تعذّر التراجع عن الدفعة.'); break;
                    }
                    this.batchDetail = Object.assign({}, this.batchDetail, res.data.data);
                    if (res.data.data.status === 'rolled_back') { this.importOk(res.data.message); this.rollbackReason = ''; break; }
                }
                this.rollingBack = false;
                await this.openBatch(this.batchDetail.id); await this.loadBatches();
            },
            async loadDiscrepancies(page) {
                if (page) { this.discPage = page; }
                var res = await this.importReq('GET', '/batches/' + this.batchDetail.id + '/discrepancies?per_page=' + this.discPerPage + '&page=' + this.discPage + (this.discrepancyFilter === 'open' ? '&review_status=open' : ''));
                if (!res.ok) { this.importFail(res, 'تعذّر جلب الفروق.'); return; }
                this.discrepancies = res.data.data.items; this.discrepancyTotal = res.data.data.total; this.discrepancyLoaded = true;
            },
            async reviewDiscrepancy(id, status) {
                var note = (this.discrepancyNote[id] || '').trim();
                if (note.length < 5) { this.importError = 'اكتب ملاحظة المراجعة (5 أحرف على الأقل).'; return; }
                var res = await this.importReq('POST', '/discrepancies/' + id + '/review', { review_status: status, note: note });
                if (!res.ok) { this.importFail(res, 'تعذّر حفظ قرار المراجعة.'); return; }
                this.importOk(res.data.message); await this.loadDiscrepancies();
            },
            downloadDiscrepancies() { window.location.href = BASE + '/batches/' + this.batchDetail.id + '/discrepancies/report'; },
            async loadRows(page) {
                if (!this.batchDetail) { return; }
                if (page) { this.rowPage = page; }
                var q = '?per_page=100&page=' + this.rowPage;
                if (this.rowFilter.status) { q += '&status=' + encodeURIComponent(this.rowFilter.status); }
                if (this.rowFilter.severity) { q += '&severity=' + encodeURIComponent(this.rowFilter.severity); }
                var res = await this.importReq('GET', '/batches/' + this.batchDetail.id + '/rows' + q);
                if (res.ok) { this.batchRows = res.data.data.items; this.batchRowsTotal = res.data.data.total; } else { this.importFail(res, 'تعذّر جلب الصفوف.'); }
            },
            async runSlices() {
                if (!this.batchDetail || this.runningSlices) { return; }
                this.runningSlices = true;
                this.importError = '';
                var guard = 0;
                while (this.batchDetail.awaiting_run && guard < 400) {
                    guard++;
                    var res = await this.importReq('POST', '/batches/' + this.batchDetail.id + '/run-slice');
                    if (!res.ok) { this.importFail(res, 'توقف التحقق.'); break; }
                    this.batchDetail = Object.assign({}, this.batchDetail, res.data.data);
                    if (res.data.data.slice_done) { break; }
                }
                this.runningSlices = false;
                if (!this.batchDetail.awaiting_run) { this.importOk('انتهى التحقق من الدفعة. راجع الأخطاء والتحذيرات.'); }
                await this.openBatch(this.batchDetail.id);
                await this.loadBatches();
            },
            reportUrl() { return this.batchDetail ? BASE + '/batches/' + this.batchDetail.id + '/issues/report' : '#'; },
            originalUrl() { return this.batchDetail ? BASE + '/batches/' + this.batchDetail.id + '/original' : '#'; },
            async copyCommand() {
                try { await navigator.clipboard.writeText(this.batchDetail.artisan_command); this.importOk('نُسخ الأمر.'); } catch (e) { this.importError = 'تعذّر النسخ، انسخ الأمر يدوياً.'; }
            },
            etaText(seconds) {
                if (seconds === null || seconds === undefined) { return '—'; }
                if (seconds < 90) { return seconds + ' ثانية'; }
                return Math.round(seconds / 60) + ' دقيقة';
            },
            issueClass(sev) { return sev === 'warning' ? 'bg-amber-100 text-amber-800' : 'bg-rose-100 text-rose-800'; },
            rowValues(values) {
                var out = [];
                Object.keys(values || {}).slice(0, 4).forEach(function (k) { out.push(values[k]); });
                return out.join(' | ');
            },

            // ---- code tables -----------------------------------------------------------------------------------
            async openCodes() {
                this.tab = 'codes';
                if (!this.codeOptions) {
                    var o = await this.importReq('GET', '/code-maps/options');
                    if (o.ok) { this.codeOptions = o.data.data; } else { this.importFail(o, 'تعذّر جلب خيارات الربط.'); }
                }
                await this.loadCodes();
            },
            async loadCodes() {
                var q = '?per_page=500&map_type=' + this.codeType + (this.codeSearch ? '&q=' + encodeURIComponent(this.codeSearch) : '');
                var res = await this.importReq('GET', '/code-maps' + q);
                if (res.ok) { this.codeItems = res.data.data.items; this.codeTotal = res.data.data.total; } else { this.importFail(res, 'تعذّر جلب الرموز.'); }
            },
            async pickCodeType(type) { this.codeType = type; this.codeForm = null; this.codeDetail = null; await this.loadCodes(); if (type === 'subject') { await this.loadUnmapped(); } },
            newCode() { this.codeForm = blankForm(this.codeType); this.codeDetail = null; },
            async editCode(item) {
                var res = await this.importReq('GET', '/code-maps/' + item.id);
                if (!res.ok) { this.importFail(res, 'تعذّر جلب السطر.'); return; }
                this.codeDetail = res.data.data;
                var f = blankForm(item.map_type);
                Object.keys(f).forEach(function (k) { if (item[k] !== null && item[k] !== undefined) { f[k] = item[k]; } });
                f.reason = '';
                this.codeForm = f;
            },
            async saveCode() {
                var f = this.codeForm;
                if (!f.reason || f.reason.trim().length < 5) { this.importError = 'اكتب سبب التغيير (5 أحرف على الأقل).'; return; }
                this.busy = true;
                var body = Object.assign({}, f);
                var res = await this.importReq(f.id ? 'PUT' : 'POST', f.id ? '/code-maps/' + f.id : '/code-maps', body);
                this.busy = false;
                if (!res.ok) { this.importFail(res, 'تعذّر حفظ السطر.'); return; }
                this.importOk(res.data.message);
                this.codeForm = null;
                this.codeDetail = null;
                await this.loadCodes();
            },
            askDeactivate(item) { this.deactivateTarget = item; this.deactivateReason = ''; },
            async confirmDeactivate() {
                if (!this.deactivateReason || this.deactivateReason.trim().length < 5) { this.importError = 'اكتب سبب التعطيل (5 أحرف على الأقل).'; return; }
                var res = await this.importReq('POST', '/code-maps/' + this.deactivateTarget.id + '/deactivate', { reason: this.deactivateReason });
                if (!res.ok) { this.importFail(res, 'تعذّر التعطيل.'); return; }
                this.importOk(res.data.message);
                this.deactivateTarget = null;
                await this.loadCodes();
            },
            targetChoices() {
                if (!this.codeOptions) { return []; }
                var map = { branch: 'branches', subject: 'subjects', section: 'departments', year: 'academic_years' };
                return this.codeOptions[map[this.codeForm ? this.codeForm.map_type : this.codeType]] || [];
            },
            needsTarget(type) { return ['branch', 'subject', 'section', 'year'].indexOf(type) !== -1; },
            internalChoices(type) { return type === 'gender' ? ['MALE', 'FEMALE'] : ['REGULAR', 'INTISAB']; },
            codeLabel(item) { return item.external_code || item.historical_name || '—'; },
            targetLabel(item) {
                if (item.target_name) { return item.target_name; }
                if (item.internal_code && INTERNAL_LABELS[item.internal_code]) { return INTERNAL_LABELS[item.internal_code]; }
                return '— غير مربوط —';
            },
            async loadUnmapped() {
                var res = await this.importReq('GET', '/code-maps/unmapped-subjects' + (this.batchDetail ? '?batch_id=' + this.batchDetail.id : ''));
                if (res.ok) {
                    this.unmappedNames = res.data.data.items;
                    this.bulkLinks = this.unmappedNames.map(function (n) { return { historical_name: n, subject_id: '', create_legacy: false, study_year_id: '' }; });
                }
            },
            async submitBulk() {
                if (!this.bulkReason || this.bulkReason.trim().length < 5) { this.importError = 'اكتب سبب الربط (5 أحرف على الأقل).'; return; }
                var items = [];
                this.bulkLinks.forEach(function (l) {
                    if (l.subject_id) { items.push({ historical_name: l.historical_name, subject_id: l.subject_id }); }
                    else if (l.create_legacy && l.study_year_id) { items.push({ historical_name: l.historical_name, create_legacy: { study_year_id: l.study_year_id } }); }
                });
                if (!items.length) { this.importError = 'اختر مقرراً أو أنشئ مقرراً تاريخياً لاسم واحد على الأقل.'; return; }
                var res = await this.importReq('POST', '/code-maps/bulk-link-subjects', { items: items, reason: this.bulkReason });
                if (!res.ok) { this.importFail(res, 'تعذّر الربط.'); return; }
                this.importOk(res.data.message);
                this.bulkReason = '';
                await this.loadCodes();
                await this.loadUnmapped();
            }
        };
    };
</script>
