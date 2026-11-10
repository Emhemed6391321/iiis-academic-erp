{{-- Deadline-alert settings: GET/PUT /api/v1/settings/deadline-alerts (windows.view to read, windows.manage to save). --}}
@if(auth()->user() && auth()->user()->hasPermission('windows.view|windows.manage'))
@php($canSaveAlerts = auth()->user()->hasPermission('windows.manage'))
<div data-ac-form="deadline-alerts" class="p-4 rounded-2xl border space-y-3" :class="darkMode ? 'border-slate-700 bg-slate-800/50' : 'border-slate-200 bg-slate-50'"
     x-data="{ enabled: true, days: '', busy: false, error: '',
         async load() {
             try {
                 const res = await fetch('/api/v1/settings/deadline-alerts', { headers: { 'Accept': 'application/json' } });
                 const j = await res.json().catch(() => ({}));
                 if (!res.ok) { this.error = j.message || 'تعذر تحميل إعدادات التنبيه'; return; }
                 this.enabled = !!j.enabled; this.days = (j.days || []).join('، ');
             } catch (e) { this.error = 'تعذر تحميل إعدادات التنبيه'; }
         },
         async save() {
             this.error = '';
             const list = String(this.days).split(/[,،\s]+/).filter(x => x !== '').map(x => Number(x));
             if (list.some(n => !Number.isInteger(n) || n < 1 || n > 10)) { this.error = 'الأيام أرقام صحيحة من 1 إلى 10.'; return; }
             this.busy = true;
             try {
                 const token = document.querySelector('meta[name=csrf-token]')?.content || '';
                 const res = await fetch('/api/v1/settings/deadline-alerts', { method: 'PUT', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ enabled: this.enabled, days: list }) });
                 const j = await res.json().catch(() => ({}));
                 if (!res.ok || j.success === false) {
                     const first = j.errors ? Object.values(j.errors)[0] : null;
                     this.error = (first && first[0]) || j.message || 'تعذر حفظ الإعدادات';
                     return;
                 }
                 this.enabled = !!j.enabled; this.days = (j.days || []).join('، ');
                 showToast(j.message || 'تم حفظ إعدادات التنبيهات.');
             } catch (e) { this.error = 'تعذر حفظ الإعدادات'; } finally { this.busy = false; }
         } }"
     x-init="load()">
    <h4 class="text-xs font-black">تنبيه اقتراب نهاية النافذة</h4>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-3 items-end">
        <label class="text-xs font-bold flex items-center gap-2"><input type="checkbox" x-model="enabled" {{ $canSaveAlerts ? '' : 'disabled' }}><span>تفعيل التنبيه</span></label>
        <label class="text-xs font-bold space-y-1"><span>الأيام قبل الإغلاق (من 1 إلى 10، حتى 6 قيم)</span>
            <input type="text" x-model="days" {{ $canSaveAlerts ? '' : 'disabled' }} placeholder="5، 3، 1" class="w-full px-3 py-2 rounded-lg border text-xs" :class="darkMode ? 'bg-slate-900 border-slate-700' : 'bg-white border-slate-300'"></label>
        @if($canSaveAlerts)
        <button type="button" @click="save()" :disabled="busy" class="px-4 py-2 rounded-xl border text-xs font-bold disabled:opacity-50">حفظ</button>
        @endif
    </div>
    <p x-show="error" x-text="error" class="text-xs font-bold text-rose-700"></p>
</div>
@endif
