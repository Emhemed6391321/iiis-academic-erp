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

            async init() {
                this.$watch('currentSection', (v) => { if (v === 'official_documents' && !this.loadedTypes) this.loadTypes(); });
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
