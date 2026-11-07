/*
 * 002 US6 / T069: the central approval queue (FR-035..FR-040). One list for the central office, filtered by type,
 * branch, status, date and text; a detail with the old/new diff and the attachments; decide with notes; print the decision.
 * Mixed into the dashboard by scripts.blade.php (window.centralRequestsMixin()). The types come from the server
 * registry (GET /admin-requests/types), never from a list written here (FR-037). Every write is enforced by the server.
 */
(function () {
    'use strict';

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function escapeHtml(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function centralRequestsMixin() {
        return {
            centralQ: {
                loading: false,
                message: '',
                rows: [],
                count: 0,
                types: [],
                filters: { type: '', status: '', branch_id: '', from: '', to: '', q: '' },
                detail: null,
                notes: '',
                deciding: false,
            },

            centralQuery: function () {
                var filters = this.centralQ.filters;
                var parts = [];
                Object.keys(filters).forEach(function (key) {
                    if (filters[key] !== '' && filters[key] !== null && filters[key] !== undefined) {
                        parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(filters[key]));
                    }
                });
                return parts.length ? '?' + parts.join('&') : '';
            },

            async centralLoadTypes() {
                try {
                    var res = await fetch('/api/v1/admin-requests/types', { headers: { 'Accept': 'application/json' } });
                    var data = await res.json();
                    if (res.ok && data.success) {
                        this.centralQ.types = (data.types || []).filter(function (t) { return t.enabled_in_ui; });
                    }
                } catch (e) {
                    this.centralQ.message = 'تعذر تحميل أنواع الطلبات.';
                }
            },

            async centralLoad() {
                this.centralQ.loading = true;
                this.centralQ.message = '';
                try {
                    var res = await fetch('/api/v1/admin-requests/central' + this.centralQuery(), { headers: { 'Accept': 'application/json' } });
                    var data = await res.json();
                    if (res.ok && data.success) {
                        this.centralQ.rows = data.requests || [];
                        this.centralQ.count = (data.meta && data.meta.count) || this.centralQ.rows.length;
                    } else {
                        this.centralQ.message = data.message || 'تعذر تحميل قائمة الاعتماد المركزي.';
                    }
                } catch (e) {
                    this.centralQ.message = 'تعذر الاتصال بالخادم لتحميل القائمة.';
                } finally {
                    this.centralQ.loading = false;
                }
            },

            centralReset() {
                var filters = this.centralQ.filters;
                Object.keys(filters).forEach(function (key) { filters[key] = ''; });
                return this.centralLoad();
            },

            async centralOpen(id) {
                this.centralQ.message = '';
                this.centralQ.notes = '';
                try {
                    var res = await fetch('/api/v1/admin-requests/' + encodeURIComponent(id), { headers: { 'Accept': 'application/json' } });
                    var data = await res.json();
                    if (res.ok && data.success) {
                        this.centralQ.detail = data;
                    } else {
                        this.centralQ.message = data.message || 'تعذر فتح الطلب.';
                    }
                } catch (e) {
                    this.centralQ.message = 'تعذر الاتصال بالخادم.';
                }
            },

            centralClose() {
                this.centralQ.detail = null;
                this.centralQ.notes = '';
            },

            async centralDecide(outcome) {
                var detail = this.centralQ.detail;
                if (!detail || !detail.request) {
                    return;
                }
                var notes = (this.centralQ.notes || '').trim();
                if (outcome === 'REJECTED' && notes === '') {
                    this.centralQ.message = 'اذكر سبب الرفض قبل إصدار القرار.';
                    return;
                }
                if (!window.confirm('إصدار القرار نهائي ولا يُعدَّل. هل تتابع؟')) {
                    return;
                }
                this.centralQ.deciding = true;
                this.centralQ.message = '';
                try {
                    var res = await fetch('/api/v1/admin-requests/' + detail.request.id + '/decide', {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
                        body: JSON.stringify({ outcome: outcome, notes: notes || null }),
                    });
                    var data = await res.json();
                    if (res.ok && data.success) {
                        this.showToast(data.message || 'تم إصدار القرار.');
                        this.centralClose();
                        await this.centralLoad();
                    } else {
                        var errs = data.errors ? Object.values(data.errors).flat().join(' | ') : null;
                        this.centralQ.message = errs || data.message || 'تعذر إصدار القرار.';
                    }
                } catch (e) {
                    this.centralQ.message = 'تعذر إصدار القرار، حاول مرة أخرى.';
                } finally {
                    this.centralQ.deciding = false;
                }
            },

            centralTypeLabel(code) {
                var found = (this.centralQ.types || []).filter(function (t) { return t.type === code; })[0];
                return found ? found.label : code;
            },

            async centralPrint(number) {
                try {
                    var res = await fetch('/api/v1/admin-decisions/' + encodeURIComponent(number), { headers: { 'Accept': 'application/json' } });
                    var data = await res.json();
                    if (!res.ok || !data.success) {
                        this.centralQ.message = data.message || 'تعذر تحميل القرار للطباعة.';
                        return;
                    }
                    var win = window.open('', '_blank');
                    if (!win) {
                        this.centralQ.message = 'المتصفح منع النافذة المنبثقة للطباعة.';
                        return;
                    }
                    win.document.write(this.centralPrintHtml(data));
                    win.document.close();
                    win.focus();
                    win.print();
                } catch (e) {
                    this.centralQ.message = 'تعذر الاتصال بالخادم للطباعة.';
                }
            },

            /** The printable body. Signatures are the server's (signatories), escaped; nothing comes from the screen. */
            centralPrintHtml(data) {
                var d = data.decision || {};
                var signs = data.signatories || {};
                var rows = Object.keys(signs).map(function (key) {
                    var s = signs[key] || {};
                    return '<td style="padding:24px 8px;text-align:center">' + escapeHtml(s.slot_label || '') + '<br>'
                        + escapeHtml(s.title || '') + '<br><strong>' + escapeHtml(s.name || '') + '</strong></td>';
                }).join('');

                return '<!doctype html><html dir="rtl" lang="ar"><head><meta charset="utf-8"><title>'
                    + escapeHtml(d.decision_number || 'قرار') + '</title></head><body style="font-family:sans-serif;padding:32px">'
                    + '<h2 style="text-align:center">قرار إداري رقم ' + escapeHtml(d.decision_number || '') + '</h2>'
                    + '<p style="line-height:2">' + escapeHtml(data.text || '') + '</p>'
                    + '<table style="width:100%;margin-top:40px"><tr>' + rows + '</tr></table>'
                    + '</body></html>';
            },
        };
    }

    window.centralRequestsMixin = centralRequestsMixin;
})();
