/*
 * Registration wizard (feature 002, US2): sequential five-step gating driven by the server's requirement settings.
 *
 * - `RegistrationWizardCore` : pure functions (no DOM, no Alpine) - testable under Node (tests/Feature/Registration/RegistrationWizardCoreTest).
 * - `registrationWizardMixin()` : methods + state mixed into the dashboard's Alpine component with ONE line in
 *   scripts.blade.php. The create-student modal keeps owning `createStudentModal.form`; this module only reads it.
 *
 * The SERVER stays the authoritative gate (StudentController::store + RegistrationSubmissionService). Everything
 * here is an addition: it prevents wasted work and shows errors next to the fields; it never replaces a server check.
 * Plain ES2019, no build step.
 */
(function (root) {
    'use strict';

    var TABS = ['personal', 'academic', 'photo_sig', 'health', 'documents'];
    var STEP_LABELS = [
        '1. البيانات الشخصية والهوية',
        '2. التنسيب والاتصال',
        '3. الصورة والتوقيع الحي',
        '4. الحالة الصحية والإعاقة',
        '5. الوثائق والمستندات'
    ];
    var MEDIA_KEYS = { profile_photo_base64: true, signature_base64: true };

    /* ------------------------------------------------------------------ pure core */

    function str(v) {
        return v === null || v === undefined ? '' : String(v).trim();
    }

    function wordCount(v) {
        var s = str(v);
        return s === '' ? 0 : s.split(/\s+/).length;
    }

    var core = {
        TABS: TABS,
        STEP_LABELS: STEP_LABELS,

        /** The part of the form that decides which requirements apply (same vocabulary as the server's context). */
        context: function (form) {
            form = form || {};
            return {
                nationality_category: form.nationality_category || 'LIBYAN',
                study_type: form.study_type || '',
                current_study_year_id: form.current_study_year_id || null,
                has_disability: !!form.has_disability,
                disability_type: form.has_disability ? (form.disability_type || '') : '',
                studied_abroad: !!form.studied_abroad
            };
        },

        contextKey: function (form) {
            return JSON.stringify(core.context(form));
        },

        /** Message for one resolved field, or '' when it is acceptable. */
        fieldIssue: function (form, field) {
            if (!field || !field.required) {
                return '';
            }
            var value = form ? form[field.key] : '';
            var label = field.label || field.key;
            if (MEDIA_KEYS[field.key]) {
                return str(value) === '' ? 'حقل ' + label + ' إلزامي.' : '';
            }
            if (str(value) === '') {
                return 'حقل ' + label + ' إلزامي.';
            }
            var rules = field.rules || {};
            if (rules.min_words && wordCount(value) < rules.min_words) {
                return label + ' يجب أن يتكون من ' + rules.min_words + ' كلمات على الأقل.';
            }
            if (rules.digits && !new RegExp('^\\d{' + rules.digits + '}$').test(str(value).replace(/\s+/g, ''))) {
                return label + ' يجب أن يتكون من ' + rules.digits + ' رقماً بالضبط.';
            }
            return '';
        },

        /** { key: message } for the mandatory fields of a step that are not satisfied. */
        stepIssues: function (form, requirements, step) {
            var issues = {};
            if (!requirements || !requirements.fields) {
                return issues;
            }
            requirements.fields.forEach(function (f) {
                if (Number(f.step) !== step) {
                    return;
                }
                var msg = core.fieldIssue(form, f);
                if (msg) {
                    issues[f.key] = msg;
                }
            });
            return issues;
        },

        /** Mandatory documents of the resolved requirements that are not attached yet. */
        missingDocuments: function (requirements, attachedTypes) {
            if (!requirements || !requirements.documents) {
                return [];
            }
            var have = attachedTypes || [];
            return requirements.documents.filter(function (d) {
                return d.required && have.indexOf(d.type) === -1;
            });
        },

        /** Fail-closed: nothing is complete until the requirements have been loaded. */
        stepComplete: function (form, requirements, step, attachedTypes) {
            if (!requirements || !requirements.fields) {
                return false;
            }
            if (Object.keys(core.stepIssues(form, requirements, step)).length > 0) {
                return false;
            }
            if (step === 5) {
                return core.missingDocuments(requirements, attachedTypes).length === 0;
            }
            return true;
        },

        /** First incomplete step among 1..4 (that one is the highest enabled), else 5. */
        maxUnlocked: function (form, requirements, attachedTypes) {
            for (var n = 1; n <= 4; n++) {
                if (!core.stepComplete(form, requirements, n, attachedTypes)) {
                    return n;
                }
            }
            return 5;
        },

        allComplete: function (form, requirements, attachedTypes) {
            for (var n = 1; n <= 5; n++) {
                if (!core.stepComplete(form, requirements, n, attachedTypes)) {
                    return false;
                }
            }
            return true;
        },

        /** Human-readable list of what is still missing, per step. */
        missingSummary: function (form, requirements, attachedTypes) {
            var out = [];
            for (var n = 1; n <= 4; n++) {
                var issues = core.stepIssues(form, requirements, n);
                Object.keys(issues).forEach(function (k) {
                    out.push({ step: n, text: issues[k] });
                });
            }
            core.missingDocuments(requirements, attachedTypes).forEach(function (d) {
                out.push({ step: 5, text: 'مستند إلزامي: ' + (d.label || d.type) });
            });
            return out;
        }
    };

    root.RegistrationWizardCore = core;
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = core;
    }

    /* ------------------------------------------------------------------ Alpine mixin */

    function csrf() {
        var m = typeof document !== 'undefined' ? document.querySelector('meta[name="csrf-token"]') : null;
        return m ? m.getAttribute('content') : '';
    }

    function api(url, options) {
        options = options || {};
        var headers = Object.assign({ 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() }, options.headers || {});
        if (options.json !== undefined) {
            headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(options.json);
        }
        return fetch(url, { method: options.method || 'GET', headers: headers, body: options.body, credentials: 'same-origin' })
            .then(function (res) {
                return res.json().then(function (data) { return { ok: res.ok, status: res.status, data: data || {} }; });
            });
    }

    function dataUrlToBlob(dataUrl) {
        var parts = String(dataUrl).split(',');
        var mime = (parts[0].match(/:(.*?);/) || [])[1] || 'image/png';
        var bin = atob(parts[1] || '');
        var bytes = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) { bytes[i] = bin.charCodeAt(i); }
        return new Blob([bytes], { type: mime });
    }

    function blobToDataUrl(blob) {
        return new Promise(function (resolve, reject) {
            var reader = new FileReader();
            reader.onload = function () { resolve(reader.result); };
            reader.onerror = reject;
            reader.readAsDataURL(blob);
        });
    }

    function freshState() {
        return {
            missing: false,
            canApprove: null,
            loading: false,
            loadError: '',
            requirements: null,
            ctxKey: '',
            errors: {},
            errorsByStep: {},
            serverMessage: '',
            draftId: null,
            draftUpdatedAt: null,
            dirty: false,
            saving: false,
            stale: false,
            savedAt: '',
            warnings: [],
            drafts: [],
            draftsOpen: false,
            mediaSaved: { PHOTO: '', SIGNATURE: '' },
            watching: false,
            timer: null,
            resolveTimer: null,
            exceptional: null
        };
    }

    function registrationWizardMixin() {
        return {
            regWizard: freshState(),

            /* ---- derived state (methods, not getters: spread keeps methods reactive) ---- */
            regSteps: function () {
                var self = this;
                return TABS.map(function (tab, i) {
                    return { n: i + 1, tab: tab, label: STEP_LABELS[i], done: self.regStepComplete(i + 1) };
                });
            },
            regForm: function () { return this.createStudentModal.form; },
            regAttachedTypes: function () {
                return (this.createStudentModal.attachedDocs || []).map(function (d) { return d.type; });
            },
            regTabIndex: function () { return TABS.indexOf(this.createStudentModal.activeTab) + 1; },
            regStepComplete: function (n) {
                return core.stepComplete(this.regForm(), this.regWizard.requirements, n, this.regAttachedTypes());
            },
            regMaxUnlocked: function () {
                return core.maxUnlocked(this.regForm(), this.regWizard.requirements, this.regAttachedTypes());
            },
            regIsBlind: function () {
                var f = this.createStudentModal.form;
                return !!f.has_disability && ['بصرية / كف بصر', 'بصرية', 'العمى / كف البصر'].indexOf(f.disability_type) !== -1;
            },
            regCanApprove: function () {
                // US9: null (unknown) and false both keep the button disabled (fail closed); the server re-checks anyway.
                return this.regWizard.canApprove === true && !this.createStudentModal.submitting
                    && core.allComplete(this.regForm(), this.regWizard.requirements, this.regAttachedTypes());
            },
            regMissingList: function () {
                return core.missingSummary(this.regForm(), this.regWizard.requirements, this.regAttachedTypes());
            },
            regHasContent: function () {
                var f = this.regForm();
                return !!(str(f.first_name) || str(f.family_name) || str(f.national_id) || str(f.administrative_number) || str(f.passport_number));
            },

            /* ---- navigation: click AND keyboard are both gated ---- */
            regGoStep: function (n) {
                var target = Math.max(1, Math.min(Number(n) || 1, this.regMaxUnlocked()));
                this.createStudentModal.activeTab = TABS[target - 1];
                if (target === 3 && typeof this.initSignaturePad === 'function') {
                    this.$nextTick(function () { this.initSignaturePad(); }.bind(this));
                }
                this.$nextTick(function () { this.regRenderFieldErrors(); }.bind(this));
            },
            regKeyGuard: function (ev, n) {
                if (n > this.regMaxUnlocked()) {
                    ev.preventDefault();
                    ev.stopPropagation();
                }
            },
            regNext: function () { this.regGoStep(this.regTabIndex() + 1); },
            regPrev: function () { this.regGoStep(this.regTabIndex() - 1); },
            /** Snap back when the current step is no longer reachable (field cleared, DevTools edit of activeTab). */
            regEnforce: function () {
                var max = this.regMaxUnlocked();
                if (this.regTabIndex() > max) {
                    this.createStudentModal.activeTab = TABS[max - 1];
                }
            },

            /* ---- lifecycle ---- */
            regInit: async function () {
                var w = this.regWizard;
                if (w.timer) { clearInterval(w.timer); }
                if (w.resolveTimer) { clearTimeout(w.resolveTimer); }
                var watching = w.watching;
                this.regWizard = Object.assign(freshState(), { watching: watching });
                this.clearRegFieldErrors();
                this.createStudentModal.activeTab = TABS[0];

                if (!this.regWizard.watching) {
                    this.regWizard.watching = true;
                    var self = this;
                    this.$watch('createStudentModal.form', function () { self.regOnChange(); });
                    this.$watch('createStudentModal.attachedDocs', function () { self.regOnChange(); });
                    this.$watch('createStudentModal.activeTab', function () { self.regEnforce(); });
                    this.$watch('createStudentModal.open', function (open) {
                        if (!open && self.regWizard.dirty && self.regHasContent() && !self.regWizard.stale) {
                            self.regSaveDraft(false);
                        }
                    });
                }

                // US9: the server states whether this user may finalise (flag off = everyone who may create today).
                var gate = await api('/api/v1/students/registration-requirements');
                this.regWizard.canApprove = !!(gate.ok && gate.data && gate.data.approval && gate.data.approval.can_approve === true);

                await this.regResolve();
                this.regWizard.dirty = false;
                this.regStartAutosave();
                this.regLoadDrafts();
            },

            regStartAutosave: function () {
                var self = this;
                this.regWizard.timer = setInterval(function () {
                    if (!self.createStudentModal.open) {
                        clearInterval(self.regWizard.timer);
                        return;
                    }
                    if (self.regWizard.dirty && !self.regWizard.saving && !self.regWizard.stale && self.regHasContent()) {
                        self.regSaveDraft(false);
                    }
                }, 20000);
            },

            regOnChange: function () {
                this.regWizard.dirty = true;
                var key = core.contextKey(this.regForm());
                if (key !== this.regWizard.ctxKey) {
                    var self = this;
                    clearTimeout(this.regWizard.resolveTimer);
                    this.regWizard.resolveTimer = setTimeout(function () { self.regResolve(); }, 250);
                }
                this.regEnforce();
            },

            /** Asks the server which fields/documents are mandatory for THIS student (single source of truth). */
            regResolve: async function () {
                var w = this.regWizard;
                var ctx = core.context(this.regForm());
                w.loading = true;
                try {
                    var r = await api('/api/v1/students/registration-requirements/resolve', { method: 'POST', json: ctx });
                    if (r.ok && r.data && r.data.fields) {
                        w.requirements = { fields: r.data.fields, documents: r.data.documents || [], version: r.data.version };
                        w.ctxKey = core.contextKey(this.regForm());
                        w.loadError = '';
                    } else {
                        w.loadError = 'تعذر تحميل متطلبات التسجيل من الخادم. أعد المحاولة.';
                    }
                } catch (e) {
                    w.loadError = 'تعذر الاتصال بالخادم لتحميل متطلبات التسجيل.';
                }
                w.loading = false;
                this.regEnforce();
            },

            /* ---- documents grid of the create modal is driven by the resolved requirements ---- */
            docSlotsForModal: function (modal) {
                var req = this.regWizard.requirements;
                if (modal !== this.createStudentModal || !req || !req.documents) {
                    return this.docSlotsFor(modal.form);
                }
                return req.documents.map(function (d) {
                    return { key: d.type, label: d.label, required: !!d.required };
                });
            },
            missingRequiredDocsFor: function (modal) {
                var self = this;
                return this.docSlotsForModal(modal).filter(function (s) {
                    return s.required && !self.docAttachedCount(modal, s.key);
                });
            },

            /* ---- field errors next to the inputs (no per-field markup edits needed) ---- */
            clearRegFieldErrors: function () {
                if (typeof document === 'undefined') { return; }
                document.querySelectorAll('.reg-field-error').forEach(function (el) { el.remove(); });
                document.querySelectorAll('[data-reg-invalid]').forEach(function (el) {
                    el.classList.remove('border-rose-500', 'ring-1', 'ring-rose-400');
                    el.removeAttribute('data-reg-invalid');
                });
            },
            regRenderFieldErrors: function () {
                if (typeof document === 'undefined') { return; }
                this.clearRegFieldErrors();
                var errors = this.regWizard.errors || {};
                Object.keys(errors).forEach(function (key) {
                    var el = document.querySelector('[x-model="createStudentModal.form.' + key + '"]');
                    if (!el) { return; }
                    var msg = Array.isArray(errors[key]) ? errors[key][0] : String(errors[key]);
                    var p = document.createElement('p');
                    p.className = 'reg-field-error text-[11px] font-bold text-rose-600 mt-1';
                    p.setAttribute('role', 'alert');
                    p.textContent = msg;
                    el.classList.add('border-rose-500', 'ring-1', 'ring-rose-400');
                    el.setAttribute('data-reg-invalid', '1');
                    el.insertAdjacentElement('afterend', p);
                    var clear = function () {
                        p.remove();
                        el.classList.remove('border-rose-500', 'ring-1', 'ring-rose-400');
                        el.removeAttribute('data-reg-invalid');
                    };
                    el.addEventListener('input', clear, { once: true });
                    el.addEventListener('change', clear, { once: true });
                });
            },
            regApplyServerErrors: function (data) {
                var w = this.regWizard;
                w.errors = data.errors && typeof data.errors === 'object' ? data.errors : {};
                w.errorsByStep = data.errors_by_step || {};
                var steps = Object.keys(w.errorsByStep).map(Number).filter(function (n) { return n >= 1 && n <= 5; });
                if (data.code === 'MISSING_DOCUMENTS' || data.code === 'BLIND_REPORT_REQUIRED') { steps.push(5); }
                if (steps.length) {
                    this.createStudentModal.activeTab = TABS[Math.min.apply(null, steps) - 1];
                }
                var self = this;
                this.$nextTick(function () { self.regRenderFieldErrors(); });
            },

            /* ---- drafts ---- */
            regDraftPayload: function () {
                var payload = {};
                var f = this.regForm();
                Object.keys(f).forEach(function (k) {
                    if (/_base64$/.test(k) || k === 'documents') { return; }
                    payload[k] = f[k];
                });
                return payload;
            },
            regSaveDraft: async function (manual) {
                var w = this.regWizard;
                if (w.saving || w.stale) { return; }
                if (!this.regHasContent()) {
                    if (manual) { this.showToast('أدخل بعض البيانات أولاً ليُحفظ ما كتبته كمسودة.'); }
                    return;
                }
                w.saving = true;
                try {
                    var body = { payload: this.regDraftPayload(), current_step: Math.max(1, this.regTabIndex()) };
                    var r;
                    if (!w.draftId) {
                        r = await api('/api/v1/registration-drafts', { method: 'POST', json: body });
                    } else {
                        body.updated_at = w.draftUpdatedAt;
                        r = await api('/api/v1/registration-drafts/' + w.draftId, { method: 'PUT', json: body });
                    }
                    if (r.status === 409 && r.data.code === 'DRAFT_STALE') {
                        w.stale = true;
                        this.showToast('المسودة عُدّلت من نافذة أخرى. حدّث الصفحة قبل المتابعة حتى لا تُفقد البيانات.');
                    } else if (r.ok && r.data.draft) {
                        w.draftId = r.data.draft.id;
                        w.draftUpdatedAt = r.data.draft.updated_at;
                        w.warnings = r.data.warnings || [];
                        await this.regUploadPendingFiles();
                        w.dirty = false;
                        w.savedAt = new Date().toLocaleTimeString('ar-LY');
                        if (manual) { this.showToast('تم حفظ المسودة.'); }
                        this.regLoadDrafts();
                    } else if (manual) {
                        this.showToast(r.data.message || 'تعذر حفظ المسودة.');
                    }
                } catch (e) {
                    if (manual) { this.showToast('تعذر الاتصال بالخادم لحفظ المسودة.'); }
                }
                w.saving = false;
            },
            /** Documents, photo and signature go to the draft one by one; a failed file never touches the others. */
            regUploadPendingFiles: async function () {
                var w = this.regWizard;
                var docs = this.createStudentModal.attachedDocs || [];
                for (var i = 0; i < docs.length; i++) {
                    var d = docs[i];
                    if (!d || !d.file || d.draftFileId || d.draftError) { continue; }
                    var fd = new FormData();
                    fd.append('slot', d.type);
                    if (d.type === 'OTHER') { fd.append('label', d.label || ''); }
                    fd.append('file', d.file, d.name || 'document');
                    var r = await api('/api/v1/registration-drafts/' + w.draftId + '/files', { method: 'POST', body: fd });
                    if (r.ok && r.data.file) {
                        d.draftFileId = r.data.file.id;
                        if (r.data.draft) { w.draftUpdatedAt = r.data.draft.updated_at; }
                    } else {
                        d.draftError = true;
                        this.showToast('تعذر حفظ ' + (d.label || d.type) + ' في المسودة: ' + (r.data.message || 'ملف مرفوض') + ' (بقية البيانات محفوظة).');
                    }
                }
                var f = this.regForm();
                var media = [['PHOTO', f.profile_photo_base64], ['SIGNATURE', f.signature_base64]];
                for (var j = 0; j < media.length; j++) {
                    var slot = media[j][0], dataUrl = media[j][1];
                    if (!dataUrl || w.mediaSaved[slot] === dataUrl.length + ':' + dataUrl.slice(-24)) { continue; }
                    var fd2 = new FormData();
                    fd2.append('slot', slot);
                    fd2.append('file', dataUrlToBlob(dataUrl), slot.toLowerCase() + '.png');
                    var r2 = await api('/api/v1/registration-drafts/' + w.draftId + '/files', { method: 'POST', body: fd2 });
                    if (r2.ok) {
                        w.mediaSaved[slot] = dataUrl.length + ':' + dataUrl.slice(-24);
                        if (r2.data.draft) { w.draftUpdatedAt = r2.data.draft.updated_at; }
                    }
                }
            },
            regLoadDrafts: async function () {
                try {
                    var r = await api('/api/v1/registration-drafts?mine=1');
                    this.regWizard.drafts = r.ok ? (r.data.drafts || []) : [];
                } catch (e) {
                    this.regWizard.drafts = [];
                }
            },
            regResume: async function (id) {
                var r = await api('/api/v1/registration-drafts/' + id);
                if (!r.ok) { this.showToast(r.data.message || 'تعذر فتح المسودة.'); return; }
                var w = this.regWizard;
                var draft = r.data.draft;
                Object.assign(this.createStudentModal.form, draft.payload || {});
                this.createStudentModal.attachedDocs = [];
                var self = this;
                for (var i = 0; i < (r.data.files || []).length; i++) {
                    var f = r.data.files[i];
                    if (f.slot === 'PHOTO' || f.slot === 'SIGNATURE') {
                        try {
                            var blob = await (await fetch(f.url, { credentials: 'same-origin' })).blob();
                            var url = await blobToDataUrl(blob);
                            if (f.slot === 'PHOTO') { this.createStudentModal.form.profile_photo_base64 = url; w.mediaSaved.PHOTO = url.length + ':' + url.slice(-24); }
                            else { this.createStudentModal.form.signature_base64 = url; w.mediaSaved.SIGNATURE = url.length + ':' + url.slice(-24); }
                        } catch (e) { /* the photo/signature can be taken again */ }
                    } else {
                        this.createStudentModal.attachedDocs.push({ type: f.slot, label: f.label || (f.slot), name: f.original_name, size: 0, fromDraft: true, draftFileId: f.id });
                    }
                }
                w.draftId = draft.id;
                w.draftUpdatedAt = draft.updated_at;
                w.stale = false;
                w.draftsOpen = false;
                await this.regResolve();
                w.dirty = false;
                this.regGoStep(draft.current_step || 1);
                self.showToast('تم استئناف المسودة.');
            },
            regDiscardDraft: async function (id) {
                var r = await api('/api/v1/registration-drafts/' + id + '/discard', { method: 'POST', json: {} });
                if (r.ok) {
                    if (this.regWizard.draftId === id) { this.regWizard.draftId = null; this.regWizard.draftUpdatedAt = null; }
                    this.regLoadDrafts();
                }
            },

            /* ---- the registration form as multipart data (shared by the direct and the exceptional submit) ---- */
            regBuildFormData: function () {
                var modal = this.createStudentModal;
                var payload = Object.assign({}, modal.form);
                delete payload.disability_report_base64;
                var fd = new FormData();
                Object.keys(payload).forEach(function (key) {
                    var value = payload[key];
                    if (value === null || value === undefined) { return; }
                    if (Array.isArray(value)) { value.forEach(function (v) { fd.append(key + '[]', v); }); }
                    else if (typeof value === 'boolean') { fd.append(key, value ? '1' : '0'); }
                    else { fd.append(key, value); }
                });
                if (this.regWizard.draftId) { fd.append('draft_id', this.regWizard.draftId); }

                var extraDocs = [];
                var sentTypes = {};
                (modal.attachedDocs || []).forEach(function (doc) {
                    if (!doc || !doc.file) { return; }
                    if (doc.type !== 'OTHER' && !sentTypes[doc.type]) {
                        fd.append('documents[' + doc.type + ']', doc.file);
                        sentTypes[doc.type] = true;
                    } else {
                        extraDocs.push(doc);
                    }
                });

                return { fd: fd, extraDocs: extraDocs };
            },

            /* ---- US3: exceptional registration (the server answered 409 EXCEPTIONAL_REQUIRED) ---- */
            regExceptionalPickGuardian: function (event) {
                var ex = this.regWizard.exceptional;
                var file = event && event.target && event.target.files ? event.target.files[0] : null;
                if (!ex) { return; }
                ex.guardian = file || null;
                ex.guardianName = file ? file.name : '';
            },

            regExceptionalReady: function () {
                var ex = this.regWizard.exceptional;
                return !!(ex && ex.guardian && String(ex.justification || '').trim().length >= 10 && !ex.submitting);
            },

            regExceptionalCancel: function () {
                this.regWizard.exceptional = null;
            },

            regSubmitExceptional: async function () {
                var ex = this.regWizard.exceptional;
                var modal = this.createStudentModal;
                if (!ex || ex.submitting) { return; }
                if (!this.regExceptionalReady()) {
                    ex.error = 'ارفع طلب ولي الأمر واكتب السبب (10 أحرف على الأقل).';
                    return;
                }
                ex.submitting = true;
                ex.error = '';
                try {
                    var built = this.regBuildFormData();
                    built.fd.append('guardian_request', ex.guardian);
                    built.fd.append('justification', ex.justification);
                    var res = await fetch('/api/v1/students/exceptional-registration', { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: built.fd });
                    var data = await res.json();
                    if (res.ok && data.success) {
                        var docFailures = data.student ? await this.uploadAdmissionDocuments(data.student.id, built.extraDocs) : [];
                        modal.open = false;
                        this.stopCamera();
                        this.regWizard.dirty = false;
                        this.regWizard.draftId = null;
                        this.regWizard.exceptional = null;
                        this.showToast(docFailures.length ? 'رُفع الطلب، لكن تعذر رفع بعض المستندات: ' + docFailures.join(' | ') : (data.message || 'رُفع طلب التسجيل الاستثنائي.'));
                        await this.loadRegistry(1);
                    } else {
                        ex.error = data.message || 'تعذر رفع الطلب الاستثنائي.';
                        this.regApplyServerErrors(data);
                    }
                } catch (err) {
                    console.error('Error submitting the exceptional registration:', err);
                    ex.error = 'تعذر الاتصال بالخادم: ' + (err.message || '');
                } finally {
                    ex.submitting = false;
                }
            },

            /* ---- final submit (step 5 only) ---- */
            regSubmit: async function () {
                var modal = this.createStudentModal;
                if (modal.submitting) { return; }
                this.regWizard.serverMessage = '';
                this.regWizard.exceptional = null;

                // Approval is possible only from step 5 with everything complete. Enter on another step cannot get past this.
                if (this.regTabIndex() !== 5 || !this.regCanApprove()) {
                    this.regEnforce();
                    this.showToast('أكمل الخطوات بالترتيب: لا يمكن اعتماد التسجيل قبل استيفاء كل البيانات والمستندات الإلزامية.');
                    return;
                }

                modal.submitting = true;
                modal.errorMessage = '';
                var f = modal.form;
                var category = f.nationality_category || 'LIBYAN';
                if (this.isLibyanNationalityCategory(category)) { f.nationality = 'ليبي'; }

                try {
                    var built = this.regBuildFormData();
                    var fd = built.fd;
                    var extraDocs = built.extraDocs;

                    var res = await fetch('/api/v1/students', { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: fd });
                    var data = await res.json();

                    if (res.status === 409 && data.code === 'EXCEPTIONAL_REQUIRED') {
                        // US3: the case needs central approval. Nothing was saved; offer the exceptional request.
                        this.regWizard.exceptional = { reasons: data.reasons || [], message: data.message || '', justification: '', guardian: null, guardianName: '', submitting: false, error: '' };
                        modal.errorMessage = '';
                        this.regWizard.serverMessage = data.message || '';
                        return;
                    }

                    if (res.ok && (data.status === 'success' || data.success)) {
                        var newStudent = data.data || data.student;
                        var docFailures = newStudent ? await this.uploadAdmissionDocuments(newStudent.id, extraDocs) : [];
                        modal.open = false;
                        this.stopCamera();
                        this.regWizard.dirty = false;
                        this.regWizard.draftId = null;
                        var message = 'تم تسجيل الطالب وتوليد رقم القيد الرسمي (' + ((newStudent && newStudent.academic_number) || '') + ') بنجاح!';
                        this.showToast(docFailures.length ? 'تم قيد الطالب، لكن تعذر رفع بعض المستندات: ' + docFailures.join(' | ') : message);
                        await this.loadRegistry(1);
                        if (newStudent) { this.openStudentCardModal(newStudent); }
                    } else {
                        var errMsg = data.message || 'حدث خطأ أثناء حفظ بيانات الطالب.';
                        if (data.errors && typeof data.errors === 'object' && !data.errors_by_step) {
                            var details = [].concat.apply([], Object.keys(data.errors).map(function (k) { return data.errors[k]; })).join(' | ');
                            if (details) { errMsg += ': ' + details; }
                        }
                        modal.errorMessage = errMsg;
                        this.regWizard.serverMessage = errMsg;
                        this.regApplyServerErrors(data);
                        this.showToast(errMsg);
                    }
                } catch (err) {
                    console.error('Error submitting student:', err);
                    modal.errorMessage = 'تعذر الاتصال بالخادم لحفظ بيانات الطالب: ' + (err.message || '');
                    this.showToast('تعذر الاتصال بالخادم لحفظ بيانات الطالب');
                } finally {
                    modal.submitting = false;
                }
            }
        };
    }

    root.registrationWizardMixin = registrationWizardMixin;

    /* ------------------------------------------------------------------ Admin Settings editor (FR-011) */

    /** x-data for partials/admin_requirements_editor.blade.php: edits the mandatory fields/documents and the core-field list. */
    function registrationRequirementsEditor() {
        return {
            ed: { loaded: false, saving: false, req: null, reason: '', errors: [], message: '', docTypes: {}, fieldCatalog: {}, coreCatalog: [], core: [], coreReason: '', addField: '', addDoc: '' },

            init: function () { this.load(); },

            load: async function () {
                var ed = this.ed;
                var r = await api('/api/v1/students/registration-requirements');
                var s = await api('/api/v1/settings/registration-requirements');
                var c = await api('/api/v1/settings/registration-core-fields');
                if (r.ok && s.ok) {
                    ed.req = s.data.requirements;
                    ed.docTypes = r.data.document_types || {};
                    ed.fieldCatalog = r.data.field_catalog || {};
                    ed.coreCatalog = r.data.core_catalog || [];
                    ed.core = c.ok ? (c.data.fields || []) : [];
                    ed.loaded = true;
                } else {
                    ed.message = 'تعذر تحميل متطلبات التسجيل.';
                }
            },
            fieldLabel: function (key) { var c = this.ed.fieldCatalog[key]; return c ? c.label : key; },
            whenText: function (when) {
                if (!when) { return 'للجميع'; }
                return Object.keys(when).map(function (k) { return k + ' = ' + when[k].join(' / '); }).join(' ، ');
            },
            removeField: function (i) { this.ed.req.fields.splice(i, 1); },
            removeDoc: function (i) { this.ed.req.documents.splice(i, 1); },
            addFieldRow: function () {
                var key = this.ed.addField;
                if (!key) { return; }
                var meta = this.ed.fieldCatalog[key] || { step: 1 };
                this.ed.req.fields.push({ key: key, step: meta.step, required: false });
                this.ed.addField = '';
            },
            addDocRow: function () {
                if (!this.ed.addDoc) { return; }
                this.ed.req.documents.push({ type: this.ed.addDoc, required: false });
                this.ed.addDoc = '';
            },
            toggleCore: function (key) {
                var i = this.ed.core.indexOf(key);
                if (i === -1) { this.ed.core.push(key); } else { this.ed.core.splice(i, 1); }
            },
            save: async function () {
                var ed = this.ed;
                ed.errors = []; ed.message = ''; ed.saving = true;
                var r = await api('/api/v1/settings/registration-requirements', { method: 'PUT', json: { requirements: ed.req, reason: ed.reason } });
                if (r.ok) {
                    ed.req = r.data.requirements; ed.reason = '';
                    ed.message = 'تم حفظ المتطلبات (النسخة ' + r.data.version + '). تسري على التسجيل فوراً.';
                } else {
                    var errs = r.data.errors || {};
                    ed.errors = [].concat.apply([], Object.keys(errs).map(function (k) { return errs[k]; }));
                    if (!ed.errors.length) { ed.errors = [r.data.message || 'تعذر الحفظ.']; }
                }
                ed.saving = false;
            },
            saveCore: async function () {
                var ed = this.ed;
                ed.errors = []; ed.message = ''; ed.saving = true;
                var r = await api('/api/v1/settings/registration-core-fields', { method: 'PUT', json: { fields: ed.core, reason: ed.coreReason } });
                if (r.ok) { ed.coreReason = ''; ed.message = 'تم حفظ قائمة الحقول الأساسية.'; }
                else {
                    var errs = r.data.errors || {};
                    ed.errors = [].concat.apply([], Object.keys(errs).map(function (k) { return errs[k]; }));
                    if (!ed.errors.length) { ed.errors = [r.data.message || 'تعذر الحفظ.']; }
                }
                ed.saving = false;
            }
        };
    }

    root.registrationRequirementsEditor = registrationRequirementsEditor;
})(typeof window !== 'undefined' ? window : globalThis);
