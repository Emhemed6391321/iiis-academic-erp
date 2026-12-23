{{-- «المظهر والخطوط». Colours, font and text size belong to the whole system: saved on the server (AppearanceService) and loaded by
     every screen for every user. Light or dark is the user's own choice in this browser. --}}
@php($canSetAppearance = auth()->user() && auth()->user()->hasPermission('admin_settings.manage'))
<div x-show="currentSection === 'themes'" x-cloak class="se space-y-5" data-appearance-section>
    <div class="se-head">
        <div>
            <h2>المظهر والخطوط</h2>
            <p>{{ $canSetAppearance ? 'ألوان النظام وخطه وحجم النص لكل المستخدمين وكل الصفحات. المطبوعات الرسمية لا تتغير.' : 'اختر الوضع الفاتح أو الداكن لهذا الجهاز.' }}</p>
        </div>
    </div>

    @if($canSetAppearance)
    <div class="se-panel">
        <div class="se-panel-head"><div><h3>الألوان</h3><p class="se-sub">اختر لونين جاهزين، أو حدد لونيك بنفسك.</p></div></div>
        <div class="se-panel-body space-y-4">
            <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3" role="group" aria-label="ألوان جاهزة">
                <template x-for="c in appearance.options.colors" :key="c.name">
                    <button type="button" class="ap-choice" :aria-pressed="(appearance.form.primary === c.primary && appearance.form.dark === c.dark).toString()"
                            @click="setAppearance({ primary: c.primary, dark: c.dark })">
                        <span class="ap-swatch" aria-hidden="true"><i :style="'background:' + c.primary"></i><i :style="'background:' + c.dark"></i></span>
                        <span x-text="c.name"></span>
                    </button>
                </template>
            </div>
            <div class="flex flex-wrap gap-4">
                <label class="se-field">لون الروابط والأيقونات
                    <span class="flex items-center gap-2"><input type="color" class="ap-color" :value="appearance.form.primary" :disabled="appearance.busy" @change="setAppearance({ primary: $event.target.value })"><span class="se-num" x-text="appearance.form.primary"></span></span>
                </label>
                <label class="se-field">لون الأزرار والعناوين
                    <span class="flex items-center gap-2"><input type="color" class="ap-color" :value="appearance.form.dark" :disabled="appearance.busy" @change="setAppearance({ dark: $event.target.value })"><span class="se-num" x-text="appearance.form.dark"></span></span>
                </label>
            </div>
        </div>
    </div>

    <div class="se-panel">
        <div class="se-panel-head"><div><h3>الخط</h3></div></div>
        <div class="se-panel-body grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3" role="group" aria-label="خط النظام">
            <template x-for="(f, key) in appearance.options.fonts" :key="key">
                <button type="button" class="ap-choice ap-font" :aria-pressed="(appearance.form.font === key).toString()" @click="setAppearance({ font: key })">
                    <b x-text="f.name"></b>
                    <span :style="'font-family:' + f.family" x-text="'المعهد التخصصي للعلوم الشرعية 1234567890'"></span>
                </button>
            </template>
        </div>
    </div>

    <div class="se-panel">
        <div class="se-panel-head"><div><h3>حجم النص</h3></div></div>
        <div class="se-panel-body grid grid-cols-3 gap-3" role="group" aria-label="حجم النص">
            <template x-for="(s, key) in appearance.options.sizes" :key="key">
                <button type="button" class="ap-choice" :aria-pressed="(appearance.form.size === key).toString()" @click="setAppearance({ size: key })">
                    <span x-text="s.name + ' (' + Math.round(s.scale * 100) + '%)'"></span>
                </button>
            </template>
        </div>
    </div>

    <div class="se-panel">
        <div class="se-panel-head"><div><h3>معاينة</h3><p class="se-sub">الشاشة كلها تعرض اختيارك الآن. لا يراه غيرك قبل الحفظ.</p></div></div>
        <div class="se-panel-body space-y-3">
            <div class="flex flex-wrap items-center gap-3">
                <button type="button" class="se-btn se-btn--primary" tabindex="-1">زر رئيسي</button>
                <button type="button" class="se-btn" tabindex="-1">زر عادي</button>
                <span class="text-primary font-bold">رابط أو أيقونة</span>
                <span class="px-3 py-1 rounded-lg bg-primary text-white text-sm">لون مميز</span>
                <span class="px-3 py-1 rounded-lg bg-primary-soft text-primary-dark text-sm">خلفية خفيفة</span>
            </div>
            <div class="se-note se-note--bad" role="alert" x-show="appearance.error" x-text="appearance.error"></div>
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" class="se-btn se-btn--primary" data-appearance-save @click="saveAppearance()" :disabled="appearance.busy || !appearanceChanged()">حفظ للجميع</button>
                <button type="button" class="se-btn" @click="undoAppearance()" :disabled="appearance.busy || !appearanceChanged()">تراجع</button>
                <button type="button" class="se-btn" @click="setAppearance(appearance.options.default)" :disabled="appearance.busy">الألوان والخط الأصليان</button>
                <span class="se-muted" role="status" x-text="appearanceChanged() ? 'لم يُحفظ اختيارك بعد' : ''"></span>
            </div>
        </div>
    </div>
    @endif

    <div class="se-panel">
        <div class="se-panel-head"><div><h3>الوضع الفاتح والداكن</h3><p class="se-sub">يخصك وحدك على هذا الجهاز. صفحات الأقسام تبقى فاتحة.</p></div></div>
        <div class="se-panel-body grid grid-cols-3 gap-3" role="group" aria-label="الوضع الفاتح والداكن">
            <button type="button" class="ap-choice" :aria-pressed="(themeMode === 'light').toString()" @click="applyThemeMode('light')">فاتح</button>
            <button type="button" class="ap-choice" :aria-pressed="(themeMode === 'dark').toString()" @click="applyThemeMode('dark')">داكن</button>
            <button type="button" class="ap-choice" :aria-pressed="(themeMode === 'auto').toString()" @click="applyThemeMode('auto')">حسب الجهاز</button>
        </div>
    </div>
</div>
<style>
    .ap-choice { display: flex; align-items: center; gap: 10px; min-height: 44px; padding: 8px 12px; border: 1px solid var(--se-line2); border-radius: 8px; background: var(--se-surface); color: var(--se-ink); font-size: calc(14px * var(--ui-scale, 1)); text-align: start; cursor: pointer; }
    .ap-choice:hover { background: var(--se-raised); }
    .ap-choice[aria-pressed="true"] { border-color: var(--se-accent); box-shadow: inset 0 0 0 1px var(--se-accent); font-weight: 600; }
    .ap-choice:focus-visible, .ap-color:focus-visible { outline: 2px solid var(--se-accent); outline-offset: 2px; }
    .ap-font { flex-direction: column; align-items: flex-start; gap: 4px; }
    .ap-font b { font-size: calc(13px * var(--ui-scale, 1)); font-weight: 600; }
    .ap-font span { font-size: calc(16px * var(--ui-scale, 1)); font-weight: 400; }
    .ap-swatch { display: inline-flex; flex-shrink: 0; border-radius: 6px; overflow: hidden; border: 1px solid var(--se-line2); }
    .ap-swatch i { width: 16px; height: 24px; }
    .ap-color { width: 56px; height: 36px; padding: 2px; border: 1px solid var(--se-line2); border-radius: 8px; background: var(--se-surface); cursor: pointer; }
</style>
