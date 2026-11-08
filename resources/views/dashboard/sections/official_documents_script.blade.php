{{-- 006 T037: logic of the official-documents issue screen. An independent partial (scripts.blade.php is not grown). --}}
<script>
    window.officialDocumentsScreen = function () {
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
            query: '', students: [], student: null, types: [], documentType: '', round: 'FIRST',
            reasons: [], checked: false, issued: null, busy: false, message: '', loadedTypes: false,

            archive: [], staleCount: 0, filters: { serial: '', student: '', status: '', stale: false }, action: null, archiveBusy: false, archiveMessage: '',

            async init() {
                this.$watch('currentSection', (v) => {
                    if (v !== 'official_documents') return;
                    if (!this.loadedTypes) this.loadTypes();
                    this.loadArchive();
                });
            },
            statusLabel(s) {
                return { VALID: 'سارية', PENDING_CENTRAL: 'بانتظار الاعتماد المركزي', REVOKED: 'ملغاة', REISSUED: 'أُعيد إصدارها', VOID: 'باطلة' }[s] || s;
            },
            async loadArchive() {
                if (!document.querySelector('[data-od-archive]')) return;
                this.archiveMessage = ''; this.archiveBusy = true;
                const q = new URLSearchParams();
                if (this.filters.serial) q.set('serial', this.filters.serial);
                if (this.filters.student) q.set('student', this.filters.student);
                if (this.filters.status) q.set('status', this.filters.status);
                const [list, stale] = await Promise.all([
                    call('GET', this.filters.stale ? '/api/v1/documents/stale' : '/api/v1/documents?' + q.toString()),
                    call('GET', '/api/v1/documents/stale'),
                ]);
                this.archiveBusy = false;
                if (!list.ok) { this.archiveMessage = list.data.message || 'تعذّر تحميل الأرشيف.'; return; }
                this.archive = list.data.data || [];
                this.staleCount = stale.ok ? (stale.data.data || []).length : 0;
            },
            askReason(doc, kind) { this.action = { doc, kind, reason: '' }; this.archiveMessage = ''; },
            async confirmAction() {
                const a = this.action;
                if (!a) return;
                const min = a.kind === 'revoke' ? 10 : 5;
                if ((a.reason || '').trim().length < min) { this.archiveMessage = 'السبب إلزامي ولا يقل عن ' + min + ' أحرف.'; return; }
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
            async loadTypes() {
                const r = await call('GET', '/api/v1/documents/types');
                if (r.ok) { this.types = r.data.data || []; this.loadedTypes = true; } else { this.message = r.data.message || 'تعذّر تحميل أنواع الوثائق.'; }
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
            pick(s) { this.student = s; this.students = []; this.issued = null; this.reasons = []; this.checked = false; this.documentType = ''; },
            body() { return { document_type: this.documentType, student_id: this.student.id, round: this.round }; },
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
                if (r.ok) { this.issued = r.data.data; return; }
                if (r.data.gate) { this.reasons = [{ gate: r.data.gate, message: r.data.message }]; return; }
                this.message = r.data.message || 'تعذّر إصدار الوثيقة.';
            },
        };
    };
</script>
