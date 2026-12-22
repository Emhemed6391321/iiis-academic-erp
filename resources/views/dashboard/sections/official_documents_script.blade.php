{{-- 006 T037: logic of the official-documents issue screen. An independent partial (scripts.blade.php is not grown). --}}
<script>
    window.officialDocumentsScreen = function (initialTab, availableTabs) {
        const tabs = Array.isArray(availableTabs) && availableTabs.length ? availableTabs : ['index', 'issue', 'batch', 'sheets', 'archive', 'templates'];
        const defaultTab = (initialTab && tabs.includes(initialTab)) ? initialTab : tabs[0];
        const token = () => (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
        const call = async (method, url, body) => {
            const opts = { method, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token(), 'X-Requested-With': 'XMLHttpRequest' } };
            if (body) opts.body = JSON.stringify(body);
            const res = await fetch(url, opts);
            let data = {};
            try { data = await res.json(); } catch (e) { data = {}; }
            return { ok: res.ok, status: res.status, data };
        };

        return {
            activeTab: defaultTab,
            query: '', students: [], student: null, types: [], documentType: '', round: 'FIRST', enrollments: [], enrollmentId: '',
            reasons: [], checked: false, issued: null, issuedPrinted: false, busy: false, message: '', loadedTypes: false,
            readiness: { branch: '', list: [], loaded: false, open: false, blocked() { return this.list.filter((t) => !t.ready); } },

            setTab(tab) {
                if (!tabs.includes(tab)) return;
                this.activeTab = tab;
                this.odRemember();
            },
            clearStudent() {
                this.student = null; this.students = []; this.enrollments = []; this.enrollmentId = '';
                this.documentType = ''; this.reasons = []; this.checked = false; this.issued = null; this.issuedPrinted = false; this.message = '';
            },
            resetArchiveFilters() {
                this.filters = { q: '', status: '', type: '', year: '', branch: '', stale: false };
                this.loadArchive(1);
            },
            statusBadgeClass(s) { return { VALID: 'se-tag--ok', PENDING_CENTRAL: 'se-tag--warn', REVOKED: 'se-tag--bad' }[s] || ''; },
            tplStatusBadgeClass(s) { return { PUBLISHED: 'se-tag--ok', DRAFT: 'se-tag--warn' }[s] || ''; },

            // «الفهرس»: every row leads to the tab or screen that produces it
            wantType: '', reportRows: [],
            typeNote(t) {
                if (this.isReportCard(t.code)) return 'بعد اعتماد كشوف الفرع، وفيها تقدير كل مقرر دون ناجح أو راسب';
                if (t.requires_results_approval) return 'بعد الاعتماد المركزي للنتائج';
                return t.requires_central_approval ? 'تسري بعد اعتمادها مركزياً' : '';
            },
            issueFor(code) {
                this.wantType = code; this.setTab('issue');
                if (this.student) { this.documentType = code; this.preflight(); }
            },
            batchFor(code) { this.batch.type = code; this.setTab('batch'); },
            openSheets(term) { if (term) this.sheets.termSheet = term; this.setTab('sheets'); },
            // a screen the user holds has its link in the sidebar or on the department page; no link, no row
            svcLink(href) { return document.querySelector('aside a[href="' + href + '"], [data-studies-hub-body] a[href="' + href + '"]'); },
            openSvc(href) { const a = this.svcLink(href); if (a) a.click(); },
            async loadReportRows() {
                const R = window.reportsScreen;
                if (!R || !R.LISTS || this.reportRows.length || !document.querySelector('[data-reports-nav]')) return;
                const r = await call('GET', '/api/v1/reports/catalog');
                if (!r.ok) return; // the group stays hidden; the reports screen itself reports the reason
                const all = (r.data.data && r.data.data.reports) || [];
                this.reportRows = R.LISTS.map((c) => all.find((x) => x.code === c)).filter(Boolean)
                    .map((x) => ({ code: x.code, title: x.title, about: R.ABOUT[x.code] || '' }));
            },
            openReport(code) { this.currentSection = 'reports'; window.dispatchEvent(new CustomEvent('reports-open', { detail: code })); },

            sheets: { year: '', level: '', branch: '', scope: 'BRANCH', termSheet: 'S1', branchRequired: {{ auth()->user()->hasGlobalAccessScope() ? 'true' : 'false' }}, list: [], message: '' },
            batch: { type: '', round: 'FIRST', roundName: '', year: '', level: '', branch: '', list: [], total: 0, selected: [], loaded: false, busy: false, message: '', id: null, status: null, printed: [] },
            archive: [], archivePage: 1, archiveLast: 1, archiveTotal: 0, archiveMore: false, staleCount: 0, filters: { q: '', status: '', type: '', year: '', branch: '', stale: false }, action: null, archiveBusy: false, archiveMessage: '',

            // templates (US6)
            tplTypes: [], tpl: { type: '', list: [], current: null, form: {}, busy: false, message: '' },

            odRemember() {
                if (!window.PageState) return;
                const s = this.sheets, b = this.batch, f = this.filters;
                window.PageState.save('dash.official_documents', {
                    active_tab: this.activeTab,
                    sheet_year: s.year, sheet_level: s.level, sheet_branch: s.branch, sheet_scope: s.scope,
                    batch_type: b.type, batch_round: b.round, batch_year: b.year, batch_level: b.level, batch_branch: b.branch,
                    batch_id: b.id ? String(b.id) : '',
                    f_q: f.q, f_status: f.status, f_type: f.type, f_year: f.year, f_branch: f.branch,
                }, { url: false });
            },
            odRestore() {
                if (!window.PageState) return;
                const s = window.PageState.restore('dash.official_documents', {
                    active_tab: '',
                    sheet_year: '', sheet_level: '', sheet_branch: '', sheet_scope: '',
                    batch_type: '', batch_round: '', batch_year: '', batch_level: '', batch_branch: '', batch_id: '',
                    f_q: '', f_status: '', f_type: '', f_year: '', f_branch: '',
                });
                // the last batch sent from this browser: an unfinished one is shown again so «تحديث» can carry it on
                if (/^[0-9]+$/.test(String(s.batch_id || ''))) this.batchReopen(parseInt(s.batch_id, 10));
                if (s.active_tab && tabs.includes(s.active_tab)) this.activeTab = s.active_tab;
                // a saved value that is no longer an option of its list (a deleted year, another branch) is dropped
                const ok = (sel, v) => v === '' || !!this.$root.querySelector(sel + ' option[value="' + String(v).replace(/"/g, '') + '"]');
                const pick = (sel, v) => (ok(sel, v) ? v : '');
                this.sheets.year = pick('[data-od-sheet-year]', s.sheet_year);
                this.sheets.level = pick('[data-od-sheet-level]', s.sheet_level);
                this.sheets.branch = pick('[data-od-sheet-branch]', s.sheet_branch);
                if (s.sheet_scope === 'BRANCH' || (s.sheet_scope === 'CENTRAL' && this.$root.querySelector('[data-od-sheet-scope]'))) this.sheets.scope = s.sheet_scope;
                this.batch.year = pick('[x-model="batch.year"]', s.batch_year);
                this.batch.level = pick('[x-model="batch.level"]', s.batch_level);
                this.batch.branch = pick('[x-model="batch.branch"]', s.batch_branch);
                if (['FIRST', 'SECOND', 'SPECIAL', 'SUPPLEMENTARY'].indexOf(s.batch_round) !== -1) this.batch.round = s.batch_round;
                this.filters.q = s.f_q;
                this.filters.status = ['VALID', 'PENDING_CENTRAL', 'REVOKED', 'REISSUED'].indexOf(s.f_status) !== -1 ? s.f_status : '';
                this.filters.year = pick('[data-od-filter-year]', s.f_year);
                this.filters.branch = pick('[data-od-filter-branch]', s.f_branch);
                this.filters.type = s.f_type; this.batch.typeSaved = s.batch_type;
            },
            async init() {
                this.odRestore();
                this.$watch(() => [this.sheets.year, this.sheets.level, this.sheets.branch, this.sheets.scope, this.batch.type, this.batch.round,
                    this.batch.year, this.batch.level, this.batch.branch, this.batch.id, this.filters.q, this.filters.status, this.filters.type,
                    this.filters.year, this.filters.branch].join('|'), () => this.odRemember());
                this.$watch('currentSection', (v) => {
                    if (v !== 'official_documents') return;
                    if (!this.loadedTypes) this.loadTypes();
                    this.loadReadiness();
                    this.loadArchive();
                    this.loadTemplateTypes();
                    this.loadReportRows();
                });
                if (this.currentSection === 'official_documents') {
                    if (!this.loadedTypes) this.loadTypes();
                    this.loadReadiness();
                    this.loadArchive();
                    this.loadTemplateTypes();
                    this.loadReportRows();
                }
            },
            tplStatus(s) { return { DRAFT: 'مسودة', PUBLISHED: 'منشور', RETIRED: 'مسحوب' }[s] || s; },
            async loadTemplateTypes() {
                if (!document.querySelector('[data-od-templates]') || this.tplTypes.length) return;
                // the types list of the issue screen is scope-filtered; the template screen lists every type through its own endpoint
                const r = await call('GET', '/api/v1/documents/templates');
                if (!r.ok) { this.tpl.message = r.data.message || 'تعذّر تحميل القوالب.'; return; }
                const seen = {};
                (r.data.data || []).forEach((t) => { seen[t.document_type] = t.document_type_name; });
                this.tplTypes = Object.keys(seen).map((code) => ({ code, name: seen[code] }));
            },
            async loadTemplates() {
                this.tpl.message = ''; this.tpl.current = null; this.tpl.list = [];
                if (!this.tpl.type) return;
                const r = await call('GET', '/api/v1/documents/templates?type=' + encodeURIComponent(this.tpl.type));
                if (!r.ok) { this.tpl.message = r.data.message || 'تعذّر تحميل القوالب.'; return; }
                this.tpl.list = r.data.data || [];
                const first = this.tpl.list.find((t) => t.status === 'PUBLISHED') || this.tpl.list[0];
                if (first) this.tplSelect(first);
            },
            tplSelect(t) {
                this.tpl.current = t;
                const c = t.config || {}; const h = c.header || {};
                this.tpl.form = {
                    gov_line: h.gov_line || '', ministry_line: h.ministry_line || '', department_line: h.department_line || '',
                    institute_line_template: h.institute_line_template || '', show_logos: !!h.show_logos,
                    title: c.title || '', footer_text: c.footer_text || '', unit_word: c.unit_word || '',
                };
            },
            tplConfig() {
                const base = JSON.parse(JSON.stringify(this.tpl.current.config || {}));
                const f = this.tpl.form;
                base.header = Object.assign({}, base.header, { gov_line: f.gov_line, ministry_line: f.ministry_line, department_line: f.department_line, institute_line_template: f.institute_line_template, show_logos: !!f.show_logos });
                base.title = f.title; base.footer_text = f.footer_text || '';
                if (f.unit_word) base.unit_word = f.unit_word; else delete base.unit_word;
                return base;
            },
            async tplNewDraft() {
                if (!this.tpl.current) return;
                this.tpl.busy = true; this.tpl.message = '';
                const r = await call('POST', '/api/v1/documents/templates', { document_type: this.tpl.type, academic_year_id: this.tpl.current.academic_year_id || null, config: this.tplConfig() });
                this.tpl.busy = false;
                if (!r.ok) { this.tpl.message = (r.data.errors && r.data.errors.config ? r.data.errors.config.join(' | ') : r.data.message) || 'تعذّر حفظ المسودة.'; return; }
                await this.loadTemplates();
            },
            async tplPublish(t) {
                this.tpl.busy = true; this.tpl.message = '';
                const r = await call('POST', '/api/v1/documents/templates/' + t.id + '/publish');
                this.tpl.busy = false;
                if (!r.ok) { this.tpl.message = (r.data.errors && r.data.errors.config ? r.data.errors.config.join(' | ') : r.data.message) || 'تعذّر النشر.'; return; }
                await this.loadTemplates();
            },
            async tplPreview(t) {
                // a sample render with a watermark; nothing is issued or archived
                const res = await fetch('/api/v1/documents/templates/' + t.id + '/preview', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': token(), 'X-Requested-With': 'XMLHttpRequest' } });
                if (!res.ok) { this.tpl.message = 'تعذّرت المعاينة.'; return; }
                const blob = await res.blob();
                window.open(URL.createObjectURL(blob), '_blank');
            },
            // K-1: print-only operational sheets (each print is audited by the server)
            printSeatList() {
                this.sheets.message = '';
                let url = '/api/v1/documents/sheets/seat-numbers?year=' + encodeURIComponent(this.sheets.year) + '&level=' + encodeURIComponent(this.sheets.level);
                if (this.sheets.scope === 'CENTRAL') url += '&scope=CENTRAL';
                else if (this.sheets.branch) url += '&branch_id=' + encodeURIComponent(this.sheets.branch);
                window.open(url, '_blank');
            },
            async loadMarkSheets() {
                this.sheets.message = ''; this.sheets.list = [];
                const r = await call('GET', '/api/v1/marks/sheets?year=' + encodeURIComponent(this.sheets.year) + '&level=' + encodeURIComponent(this.sheets.level)
                    + (this.sheets.branch ? '&branch_id=' + encodeURIComponent(this.sheets.branch) : ''));
                if (!r.ok) { this.sheets.message = r.data.message || 'تعذّر تحميل كشوف الرصد.'; return; }
                this.sheets.list = r.data.data || [];
                if (!this.sheets.list.length) this.sheets.message = 'لا توجد كشوف رصد لهذه المرحلة.';
            },
            printMarkSheet(m) { window.open('/api/v1/documents/sheets/mark-sheet/' + m.id, '_blank'); },
            printSheetKind(kind, m) { window.open('/api/v1/documents/sheets/' + kind + '/' + m.id, '_blank'); },
            isExamSheet(m) { return ['EXAM', 'PERIOD_EXAM', 'DIPLOMA_EXAM'].includes(m.component); },
            sheetLabel(m) {
                const rounds = { FIRST: 'الدور الأول', SECOND: 'الدور الثاني', SPECIAL: 'امتحان خاص', SUPPLEMENTARY: 'امتحان تكميلي' };
                return [m.subject_name || ('كشف رقم ' + m.id), m.period_key, rounds[m.round] || m.round, m.teacher_name].filter(Boolean).join(' - ');
            },
            printStudentNames() {
                this.sheets.message = '';
                let url = '/api/v1/documents/sheets/student-names?year=' + encodeURIComponent(this.sheets.year) + '&level=' + encodeURIComponent(this.sheets.level);
                if (this.sheets.branch) url += '&branch_id=' + encodeURIComponent(this.sheets.branch);
                window.open(url, '_blank');
            },
            printTermMarks() {
                let url = '/api/v1/documents/sheets/term-marks?sheet=' + encodeURIComponent(this.sheets.termSheet) + '&year=' + encodeURIComponent(this.sheets.year) + '&level=' + encodeURIComponent(this.sheets.level);
                if (this.sheets.branch) url += '&branch_id=' + encodeURIComponent(this.sheets.branch);
                window.open(url, '_blank');
            },
            // bulk issue: the server records the batch, then each POST .../run issues the next few students; the screen repeats it until DONE
            async batchLoad() {
                const b = this.batch;
                b.message = ''; b.busy = true; b.loaded = false; b.selected = []; b.status = null; b.id = null;
                let url = '/api/v1/documents/batch-candidates?year=' + encodeURIComponent(b.year) + '&level=' + encodeURIComponent(b.level);
                if (b.branch) url += '&branch_id=' + encodeURIComponent(b.branch);
                const r = await call('GET', url);
                b.busy = false;
                if (!r.ok) { b.message = r.data.message || 'تعذّر تحميل الطلاب.'; return; }
                b.list = r.data.data || []; b.total = (r.data.meta && r.data.meta.total) || b.list.length; b.loaded = true;
                if (!b.list.length) b.message = 'لا يوجد طلاب مقيدون لهذا العام والمرحلة.';
            },
            batchSelectAll() { this.batch.selected = this.batch.list.slice(0, 200).map((s) => s.student_id); },
            batchName(id) { const s = this.batch.list.find((x) => x.student_id === id); return s ? s.full_name : 'طالب'; },
            batchStatusLine() {
                const s = this.batch.status;
                if (!s) return '';
                const rn = this.batch.roundName ? ' (' + this.batch.roundName + ')' : '';
                if (s.status === 'DONE') return 'اكتملت الدفعة' + rn + ': صدرت ' + s.done + ' من ' + s.total + (s.failed.length ? ' ورُفض ' + s.failed.length : '') + '.';
                const left = 'الدفعة قيد الإصدار' + rn + ': صدرت ' + s.done + ' من ' + s.total + (s.failed.length ? ' ورُفض ' + s.failed.length : '');
                return left + (this.batch.busy ? '…' : '. توقّف الإصدار قبل أن يكتمل؛ اضغط «تحديث» لمتابعته.');
            },
            async batchSubmit() {
                const b = this.batch;
                if (!b.selected.length || b.selected.length > 200) { b.message = 'اختر من 1 إلى 200 طالب.'; return; }
                b.message = ''; b.busy = true; b.status = null;
                const r = await call('POST', '/api/v1/documents/batch', { document_type: b.type, round: b.round, student_ids: b.selected.slice() });
                b.busy = false;
                if (!r.ok) { b.message = r.data.message || 'تعذّر إرسال الدفعة.'; return; }
                b.roundName = this.isReportCard(b.type) ? '' : ({ FIRST: 'الدور الأول', SECOND: 'الدور الثاني', SPECIAL: 'الامتحان الخاص', SUPPLEMENTARY: 'امتحان الملحق' })[b.round] || '';
                b.id = r.data.data.batch_id;
                await this.batchRefresh();
            },
            async batchReopen(id) {
                const r = await call('GET', '/api/v1/documents/batch/' + id);
                if (!r.ok || !r.data.data || r.data.data.status === 'DONE') { if (!this.batch.id || this.batch.id === id) { this.batch.id = null; this.odRemember(); } return; }
                this.batch.id = id; this.batch.status = r.data.data;
            },
            // each call issues a few students; repeat while the batch moves forward (stops on an error or when another tab holds the batch)
            async batchRefresh() {
                const b = this.batch;
                if (!b.id || b.busy) return;
                const id = b.id;
                b.message = ''; b.busy = true;
                let last = -1;
                for (let i = 0; i < 100 && b.id === id; i++) {
                    const r = await call('POST', '/api/v1/documents/batch/' + id + '/run');
                    if (!r.ok) { b.message = r.data.message || 'تعذّر متابعة إصدار الدفعة.'; break; }
                    b.status = r.data.data;
                    const progress = b.status.done + b.status.failed.length;
                    if (b.status.status === 'DONE' || progress === last) break;
                    last = progress;
                }
                b.busy = false;
                if (b.status && b.status.status === 'DONE') await this.loadArchive();
            },
            // '2027-02-28 10:15:00' -> '28-02-2027' (day first, kept left-to-right inside Arabic text)
            dayText(at) {
                const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(at || '');
                return m ? '\u2066' + m[3] + '-' + m[2] + '-' + m[1] + '\u2069' : '';
            },
            // the batch result prints each document where it was issued; a document printed before is reprinted from the archive (needs a reason)
            async batchPrint(d) {
                const b = this.batch;
                if (b.printed.includes(d.document_id)) { this.openInArchive(d.serial_label); return; }
                b.message = '';
                const w = window.open('', '_blank');
                const res = await fetch(d.download_url, { credentials: 'same-origin', headers: { 'Accept': 'application/pdf,text/html,application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                if (!res.ok) {
                    if (w) w.close();
                    let e = {}; try { e = await res.json(); } catch (x) { e = {}; }
                    if (e.code === 'REPRINT_REASON_REQUIRED') { b.printed.push(d.document_id); this.openInArchive(d.serial_label); return; }
                    b.message = e.message || 'تعذّرت الطباعة.';
                    return;
                }
                const blob = await res.blob();
                if (w) w.location = URL.createObjectURL(blob); else window.open(URL.createObjectURL(blob), '_blank');
                b.printed.push(d.document_id);
            },
            openInArchive(serial) {
                if (!document.querySelector('[data-od-archive]')) return;
                this.filters = { q: serial || '', status: '', type: '', year: '', branch: '', stale: false };
                this.setTab('archive');
                this.loadArchive(1);
            },
            statusLabel(s) {
                return { VALID: 'سارية', PENDING_CENTRAL: 'بانتظار الاعتماد المركزي', REVOKED: 'ملغاة', REISSUED: 'أُعيد إصدارها', VOID: 'باطلة' }[s] || s;
            },
            async loadArchive(page) {
                if (!document.querySelector('[data-od-archive]')) return;
                if (page) this.archivePage = page;
                this.archiveMessage = ''; this.archiveBusy = true;
                const q = new URLSearchParams();
                q.set('page', this.archivePage);
                if (this.filters.q.trim()) q.set('q', this.filters.q.trim());
                if (this.filters.status) q.set('status', this.filters.status);
                if (this.filters.type) q.set('type', this.filters.type);
                if (this.filters.year) q.set('year', this.filters.year);
                if (this.filters.branch) q.set('branch_id', this.filters.branch);
                const [list, stale] = await Promise.all([
                    call('GET', this.filters.stale ? '/api/v1/documents/stale?per_page=50&page=' + this.archivePage : '/api/v1/documents?' + q.toString()),
                    call('GET', '/api/v1/documents/stale?per_page=1'),
                ]);
                this.archiveBusy = false;
                if (!list.ok) { this.archiveMessage = list.data.message || 'تعذّر تحميل الأرشيف.'; return; }
                this.archive = list.data.data || [];
                this.archiveLast = (list.data.meta && list.data.meta.last_page) || 1;
                this.archiveTotal = (list.data.meta && list.data.meta.total) || this.archive.length;
                this.staleCount = stale.ok ? ((stale.data.meta && stale.data.meta.total) || (stale.data.data || []).length) : 0;
            },
            // K-10: the first print is the original issue (no reason); every later print is a reprint with a written reason (audited).
            reprint(doc) {
                if (!(Number(doc.print_count) > 0)) { this.doReprint(doc, ''); return; }
                this.askReason(doc, 'reprint');
            },
            async doReprint(doc, reason) {
                this.archiveMessage = ''; this.archiveBusy = true;
                const w = window.open('', '_blank');
                const res = await fetch(doc.download_url + (reason ? '?reason=' + encodeURIComponent(reason) : ''), { credentials: 'same-origin', headers: { 'Accept': 'application/pdf,text/html,application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                this.archiveBusy = false;
                if (!res.ok) {
                    if (w) w.close();
                    let d = {}; try { d = await res.json(); } catch (e) { d = {}; }
                    this.archiveMessage = d.message || 'تعذّرت إعادة الطباعة.';
                    return;
                }
                const blob = await res.blob();
                if (w) w.location = URL.createObjectURL(blob); else window.open(URL.createObjectURL(blob), '_blank');
                this.action = null;
                await this.loadArchive();
            },
            askReason(doc, kind) { this.action = { doc, kind, reason: '' }; this.archiveMessage = ''; },
            async confirmAction() {
                const a = this.action;
                if (!a) return;
                const min = a.kind === 'revoke' ? 10 : 5;
                if ((a.reason || '').trim().length < min) { this.archiveMessage = 'السبب إلزامي ولا يقل عن ' + min + ' أحرف.'; return; }
                if (a.kind === 'reprint') { await this.doReprint(a.doc, a.reason.trim()); return; }
                this.archiveBusy = true;
                const r = await call('POST', '/api/v1/documents/' + a.doc.id + '/' + a.kind, { reason: a.reason.trim() });
                this.archiveBusy = false;
                if (!r.ok) { this.archiveMessage = r.data.message || (r.data.errors && r.data.errors.reason ? r.data.errors.reason[0] : 'تعذّر تنفيذ العملية.'); return; }
                this.action = null;
                await this.loadArchive();
            },
            async approve(doc) {
                this.archiveBusy = true;
                const r = await call('POST', '/api/v1/documents/' + doc.id + '/approve-central');
                this.archiveBusy = false;
                if (!r.ok) { this.archiveMessage = r.data.message || 'تعذّر الاعتماد.'; return; }
                await this.loadArchive();
            },
            async loadReadiness() {
                if (!document.querySelector('[data-od-readiness]')) return;
                const q = this.readiness.branch ? '?branch_id=' + encodeURIComponent(this.readiness.branch) : '';
                const r = await call('GET', '/api/v1/documents/readiness' + q);
                if (!r.ok) return; // the card stays hidden; issuing still reports the same reason per student
                this.readiness.list = (r.data.data && r.data.data.types) || [];
                this.readiness.loaded = true;
            },
            async loadTypes() {
                const r = await call('GET', '/api/v1/documents/types');
                if (r.ok) { this.types = r.data.data || []; this.loadedTypes = true;
                    // restore the type choices only if the type is still offered
                    const known = (c) => !!c && this.types.some((t) => t.code === c);
                    if (!known(this.filters.type)) this.filters.type = '';
                    if (!this.batch.type && known(this.batch.typeSaved)) this.batch.type = this.batch.typeSaved; } else { this.message = r.data.message || 'تعذّر تحميل أنواع الوثائق.'; }
            },
            async searchStudents() {
                this.message = ''; this.busy = true;
                const r = await call('GET', '/api/v1/students?search=' + encodeURIComponent(this.query));
                this.busy = false;
                if (!r.ok) { this.message = r.data.message || 'تعذّر البحث.'; return; }
                const rows = (r.data.data && r.data.data.data) ? r.data.data.data : [];
                this.students = rows.map((s) => ({ id: s.id, full_name: s.full_name || [s.first_name, s.father_name, s.family_name].filter(Boolean).join(' '), academic_number: s.academic_number }));
                if (!this.students.length) this.message = 'لا توجد نتائج مطابقة.';
            },
            enrollmentLabel(e) {
                const st = { ENROLLED: 'مقيد', PROVISIONAL: 'قيد مؤقت', SUSPENDED: 'موقوف', DISCONTINUED: 'منقطع', TRANSFERRED: 'منقول', PROMOTED: 'منقول للمستوى التالي', HELD_BACK: 'معاد', FAILED: 'راسب', GRADUATED: 'متخرج' };
                return (e.academic_year || '') + ' - المستوى ' + (e.level || '') + ' - ' + (st[e.annual_status] || '');
            },
            async loadEnrollments() {
                this.enrollments = []; this.enrollmentId = '';
                @if(auth()->user()->hasPermission('enrollments.view'))
                const r = await call('GET', '/api/v1/academic/students/' + this.student.id + '/enrollments');
                if (!r.ok) { this.message = r.data.message || 'تعذّر تحميل قيود الطالب.'; return; }
                const rows = (r.data.data || []).filter((e) => !e.voided);
                this.enrollments = rows;
                // default: the active enrollment (what the server picks without enrollment_id), else the latest one
                const active = rows.filter((e) => e.annual_status === 'ENROLLED').pop() || rows[rows.length - 1];
                if (active) this.enrollmentId = String(active.id);
                @endif
            },
            pick(s) {
                this.student = s; this.students = []; this.issued = null; this.issuedPrinted = false; this.reasons = []; this.checked = false;
                // a type chosen in «الفهرس» is kept for the student picked next
                this.documentType = this.types.some((t) => t.code === this.wantType) ? this.wantType : '';
                this.loadEnrollments().then(() => { if (this.documentType) this.preflight(); });
            },
            async printIssued() {
                if (!this.issued) return;
                this.message = ''; this.busy = true;
                const w = window.open('', '_blank');
                const res = await fetch(this.issued.download_url, { credentials: 'same-origin', headers: { 'Accept': 'application/pdf,text/html,application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                this.busy = false;
                if (!res.ok) {
                    if (w) w.close();
                    let d = {}; try { d = await res.json(); } catch (e) { d = {}; }
                    this.message = d.message || 'تعذّر عرض الوثيقة للطباعة.';
                    return;
                }
                const blob = await res.blob();
                if (w) w.location = URL.createObjectURL(blob); else window.open(URL.createObjectURL(blob), '_blank');
                this.issuedPrinted = true;
                await this.loadArchive();
            },
            // the report cards of a term: no round, only the approved sheets of that term
            isReportCard(code) { return ['S1_REPORT_CARD', 'P1_REPORT_CARD', 'P2_REPORT_CARD'].indexOf(code) !== -1; },
            body() { const b = { document_type: this.documentType, student_id: this.student.id, round: this.round }; if (this.enrollmentId) b.enrollment_id = Number(this.enrollmentId); return b; },
            async preflight() {
                this.issued = null; this.checked = false; this.reasons = [];
                if (!this.student || !this.documentType) return;
                const r = await call('POST', '/api/v1/documents/preflight', this.body());
                if (!r.ok) { this.message = r.data.message || 'تعذّر الفحص.'; return; }
                this.reasons = r.data.data.reasons || []; this.checked = true;
            },
            async issue() {
                this.message = ''; this.busy = true;
                const r = await call('POST', '/api/v1/documents/issue', this.body());
                this.busy = false;
                if (r.ok) { this.issued = r.data.data; this.issuedPrinted = false; return; }
                if (r.data.gate) { this.reasons = [{ gate: r.data.gate, message: r.data.message }]; return; }
                this.message = r.data.message || 'تعذّر إصدار الوثيقة.';
            },
        };
    };
</script>
