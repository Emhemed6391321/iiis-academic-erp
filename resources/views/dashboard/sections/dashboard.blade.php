            {{-- 2.35.0: the figures of the institute on one page. Looks from dashboard/partials/studies_style; the figures come from
                 GET /api/v1/hq/dashboard (MetricsCacheService). Without marks.view the parts about marks are not shown. --}}
            <style>
                .hq { --hq-second: #0d9488; display: flex; flex-direction: column; gap: 20px; }
                .dark .hq { --hq-second: #2dd4bf; }
                .hq-grid { display: grid; gap: 20px; grid-template-columns: repeat(12, minmax(0, 1fr)); }
                .hq-grid > * { grid-column: span 12; min-width: 0; }
                @media (min-width: 700px) { .hq-grid > .w3 { grid-column: span 6; } }
                @media (min-width: 1180px) { .hq-grid > .w3 { grid-column: span 3; } .hq-grid > .w4 { grid-column: span 4; } .hq-grid > .w6 { grid-column: span 6; } .hq-grid > .w8 { grid-column: span 8; } }
                .hq-tile { padding: 20px; display: flex; flex-direction: column; gap: 4px; }
                .hq-tile span { color: var(--se-ink2); font-size: calc(14px * var(--ui-scale, 1)); }
                .hq-tile strong { font-size: calc(36px * var(--ui-scale, 1)); font-weight: 600; line-height: 1.25; }
                .hq-tile strong small { font-size: calc(16px * var(--ui-scale, 1)); font-weight: 400; color: var(--se-ink2); }
                .hq-tile.lead { background: var(--primary-dark); border-color: var(--primary-dark); color: #fff; }
                .hq-tile.lead span { color: rgb(255 255 255 / .82); }
                .hq-body { padding: 16px 20px 20px; }
                .hq-bar { display: flex; gap: 2px; height: 8px; border-radius: 4px; overflow: hidden; background: var(--se-line); }
                .hq-bar i { display: block; background: var(--se-accent); }
                .hq-bar i.second { background: var(--hq-second); }
                .hq-key { display: flex; flex-wrap: wrap; gap: 4px 16px; font-size: calc(13px * var(--ui-scale, 1)); color: var(--se-ink2); }
                .hq-key span { display: inline-flex; align-items: center; gap: 8px; }
                .hq-key i { width: 12px; height: 8px; border-radius: 2px; background: var(--se-accent); }
                .hq-key i.second { background: var(--hq-second); }
                .hq-days { display: flex; align-items: flex-end; gap: 8px; height: 208px; border-bottom: 1px solid var(--se-line2); }
                .hq-days > div { flex: 1 1 0; min-width: 0; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; gap: 4px; border-radius: 4px 4px 0 0; }
                .hq-days > div:hover, .hq-days > div:focus-visible { background: var(--se-hover); }
                .hq-days i { display: block; width: 100%; max-width: 24px; border-radius: 4px 4px 0 0; background: var(--se-accent); }
                .hq-days b, .hq-axis span { font-size: calc(12px * var(--ui-scale, 1)); font-weight: 400; color: var(--se-ink2); font-variant-numeric: tabular-nums; }
                .hq-axis { display: flex; gap: 8px; padding-top: 8px; }
                .hq-axis span { flex: 1 1 0; min-width: 0; text-align: center; white-space: nowrap; }
                .hq-lines { display: flex; flex-direction: column; gap: 16px; }
                .hq-lines > div > p { display: flex; justify-content: space-between; gap: 12px; margin: 0 0 4px; }
                .hq-lines b, .hq-list b { font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }
                .hq-lines small { font-size: calc(13px * var(--ui-scale, 1)); font-weight: 400; color: var(--se-ink2); }
                .hq-list { list-style: none; margin: 0; padding: 4px 0; }
                .hq-list li > * { display: flex; align-items: center; justify-content: space-between; gap: 12px; width: 100%; min-height: 44px; padding: 4px 20px; text-align: start; }
                .hq-list li + li { border-top: 1px solid var(--se-line); }
                .hq-list button:hover { background: var(--se-hover); }
                .hq-list button:focus-visible, .hq-table button:focus-visible { outline: 2px solid var(--se-accent); outline-offset: -2px; }
                .hq-table { width: 100%; border-collapse: collapse; font-size: calc(14px * var(--ui-scale, 1)); }
                .hq-table th { padding: 8px 20px; text-align: start; font-weight: 500; font-size: calc(13px * var(--ui-scale, 1)); color: var(--se-ink2); white-space: nowrap; border-bottom: 1px solid var(--se-line); }
                .hq-table td { padding: 8px 20px; border-bottom: 1px solid var(--se-line); font-variant-numeric: tabular-nums; white-space: nowrap; }
                .hq-table tr:last-child td { border-bottom: 0; }
                .hq-table tbody tr:hover { background: var(--se-hover); }
                .hq-table .cell { display: grid; grid-template-columns: 48px minmax(80px, 1fr); align-items: center; gap: 12px; }
                .hq-table th button { font-weight: inherit; min-height: 32px; }
                .hq-table th[aria-sort] button { color: var(--se-ink); text-decoration: underline; text-underline-offset: 4px; }
                .dark .hq [data-deadline-item] { background: var(--se-raised); border-color: var(--se-line2); color: var(--se-ink); }
                @media (max-width: 640px) { .hq-days, .hq-axis { gap: 4px; } .hq-days b { display: none; } .hq-axis span:nth-child(even) { visibility: hidden; } .hq-table th, .hq-table td { padding-inline: 12px; } }
            </style>
            <div x-show="currentSection === 'dashboard'" class="se hq" data-hq-dashboard
                 x-data="{
                    sort: 'filled',
                    num(n) { return Number(n || 0).toLocaleString('en-US'); },
                    pct(part, whole) { return whole ? Math.round(part / whole * 100) : 0; },
                    open(url, title) { $store.frame.url = url; $store.frame.title = title; currentSection = 'service_frame'; },
                    sum(key) { return (marksProgress ? marksProgress.rows : []).reduce((t, r) => t + r[key], 0); },
                    get rows() {
                        const by = {
                            name: (a, b) => a.name.localeCompare(b.name, 'ar'),
                            students: (a, b) => b.students - a.students,
                            filled: (a, b) => (a.required ? a.filled / a.required : -1) - (b.required ? b.filled / b.required : -1) || b.students - a.students,
                            approved: (a, b) => (a.total ? a.approved / a.total : -1) - (b.total ? b.approved / b.total : -1) || b.students - a.students,
                        };
                        return [...(marksProgress ? marksProgress.rows : [])].sort(by[this.sort]);
                    },
                    get most() { return Math.max(1, ...this.rows.map((r) => r.students)); },
                    get busiest() { return Math.max(1, ...(marksProgress ? marksProgress.daily : []).map((d) => d.n)); },
                    get waiting() {
                        const k = kpis, m = marksProgress || {}, branch = m.by === 'level';
                        return [
                            [@js(auth()->user()?->hasPermission('marks.approve_central') && auth()->user()?->hasGlobalAccessScope()) ? m.waiting_central : 0, 'كشوف تنتظر الاعتماد المركزي', () => this.open('/marks/central', 'الاعتماد المركزي')],
                            [m.returned, branch ? 'كشوف أُعيدت إليك للتصحيح' : 'كشوف مُعادة للفروع لم تُصحح', () => this.open('/marks/sheets?status=returned', 'كشوف الرصد')],
                            [hasPermission('students.view') ? k.pending_students : 0, 'طلبات قيد تنتظر الإدارة العامة', () => { studentRegistry.filters.academic_status = 'PENDING_HQ'; currentSection = 'students'; loadRegistry(1); }],
                            [hasPermission('branches.view') ? k.pending_requests : 0, 'طلبات صيانة لم يُبتّ فيها', () => { currentSection = 'branch_requests'; if (branchRequestsList.length === 0) loadBranchOperations(); }],
                            [hasPermission('branches.view') ? k.expiring_contracts : 0, 'عقود مقرات تنتهي خلال 30 يوماً', () => { currentSection = 'branch_contracts'; loadBranchOperations(); }],
                        ].filter((w) => w[0] > 0);
                    },
                    get periods() { return operationalWindows.filter((w) => w.is_open); },
                 }">
                <header class="se-head">
                    <div>
                        <h2>{{ auth()->user() && ! auth()->user()->hasGlobalAccessScope() && auth()->user()->branch ? 'لوحة مؤشرات ' . auth()->user()->branch->name : 'لوحة المؤشرات' }}</h2>
                        <p>العام الدراسي {{ \App\Models\AcademicYear::current()?->name ?? 'غير محدد' }}<span x-show="dashboardCachedAt" x-text="dashboardCachedAt ? '، آخر تحديث ' + new Date(dashboardCachedAt).toLocaleTimeString('ar-LY-u-nu-latn', { hour: '2-digit', minute: '2-digit' }) : ''"></span></p>
                    </div>
                    <div class="se-head-actions">
                        <button type="button" class="se-btn" @click="loadDashboard(true)" :disabled="isRefreshingDashboard" x-text="isRefreshingDashboard ? 'يُحدَّث' : 'تحديث'">تحديث</button>
                    </div>
                </header>

                {{-- US5 / T074: deadline banners (live, branch-scoped) --}}
                @include('dashboard.partials.deadline_banner')

                <p class="se-note" x-show="!dashboardCachedAt && !isRefreshingDashboard" x-cloak>لا تتوفر أرقام لهذا الحساب.</p>

                <div class="hq-grid" x-show="dashboardCachedAt">
                    <div class="se-panel hq-tile lead w3">
                        <span>الطلبة المقيدون</span>
                        <strong x-text="num(kpis.enrolled_students)">0</strong>
                        <span x-text="'بنون ' + num((kpis.students_by_year || []).reduce((t, y) => t + y.male, 0)) + '، بنات ' + num((kpis.students_by_year || []).reduce((t, y) => t + y.female, 0))"></span>
                    </div>
                    <div class="se-panel hq-tile w3" x-show="marksProgress">
                        <span>الدرجات المُدخلة</span>
                        <strong x-text="pct(sum('filled'), sum('required')) + '%'"></strong>
                        <span x-text="num(sum('filled')) + ' من ' + num(sum('required')) + ' درجة'"></span>
                    </div>
                    <div class="se-panel hq-tile w3" x-show="marksProgress">
                        <span>الكشوف المعتمدة</span>
                        <strong><span style="font: inherit; color: inherit" x-text="num(sum('approved'))"></span> <small x-text="'من ' + num(sum('total'))"></small></strong>
                        <span x-text="sum('returned') ? num(sum('returned')) + ' كشفاً مُعاد للتصحيح' : 'لا كشوف مُعادة'"></span>
                    </div>
                    @if (auth()->user()?->hasGlobalAccessScope())
                        <div class="se-panel hq-tile w3">
                            <span x-text="marksProgress ? 'فروع بدأت الرصد' : 'الفروع'">الفروع</span>
                            <strong><span style="font: inherit; color: inherit" x-text="marksProgress ? marksProgress.rows.filter((r) => r.filled).length : kpis.branches"></span> <small x-show="marksProgress" x-text="'من ' + (kpis.branches ?? 0)"></small></strong>
                            <span x-show="marksProgress" x-text="marksProgress ? 'لم يفتح أي كشف: ' + marksProgress.rows.filter((r) => !r.total).length : ''"></span>
                        </div>
                    @else
                        <div class="se-panel hq-tile w3">
                            <span>الفترات المفتوحة</span>
                            <strong x-text="periods.length">0</strong>
                            <span x-text="periods.length ? 'أقربها ينتهي بعد ' + periods[0].ends_in : 'لا توجد فترة مفتوحة'"></span>
                        </div>
                    @endif

                    <section class="se-panel w8" x-show="marksProgress" aria-labelledby="hq-daily">
                        <div class="se-panel-head"><h3 id="hq-daily">الدرجات المُدخلة كل يوم</h3><span class="se-sub">آخر 14 يوماً، حسب آخر تعديل للدرجة</span></div>
                        <div class="hq-body">
                            <div class="hq-days" role="list">
                                <template x-for="d in (marksProgress ? marksProgress.daily : [])" :key="d.d">
                                    <div role="listitem" tabindex="0" :title="d.d.slice(8) + '/' + d.d.slice(5, 7) + ': ' + num(d.n) + ' درجة'" :aria-label="d.d + ': ' + num(d.n) + ' درجة'">
                                        <b x-show="d.n" x-text="num(d.n)"></b>
                                        <i :style="'height:' + (d.n ? Math.max(2, Math.round(d.n / busiest * 168)) : 0) + 'px'"></i>
                                    </div>
                                </template>
                            </div>
                            <div class="hq-axis" aria-hidden="true">
                                <template x-for="d in (marksProgress ? marksProgress.daily : [])" :key="d.d"><span x-text="Number(d.d.slice(8)) + '/' + Number(d.d.slice(5, 7))"></span></template>
                            </div>
                        </div>
                    </section>

                    <section class="se-panel w4" aria-labelledby="hq-waiting">
                        <div class="se-panel-head"><h3 id="hq-waiting">ينتظر الإجراء</h3></div>
                        <ul class="hq-list">
                            <template x-for="w in waiting" :key="w[1]">
                                <li><button type="button" @click="w[2]()"><span x-text="w[1]"></span><b x-text="num(w[0])"></b></button></li>
                            </template>
                            <li x-show="waiting.length === 0"><span class="se-muted">لا شيء ينتظر الآن</span></li>
                        </ul>
                        <div class="se-panel-head" style="border-top: 1px solid var(--se-line)"><h3>الفترات المفتوحة</h3><span class="se-sub">تنتهي</span></div>
                        <ul class="hq-list">
                            <template x-for="w in periods" :key="w.id">
                                <li><div><span x-text="w.title"></span><b x-text="'بعد ' + w.ends_in"></b></div></li>
                            </template>
                            <li x-show="periods.length === 0"><span class="se-muted">لا توجد فترة مفتوحة</span></li>
                        </ul>
                    </section>

                    <section class="se-panel w6" aria-labelledby="hq-years">
                        <div class="se-panel-head">
                            <h3 id="hq-years">الطلبة حسب السنة</h3>
                            <div class="hq-key" aria-hidden="true"><span><i></i>بنون</span><span><i class="second"></i>بنات</span></div>
                        </div>
                        <div class="hq-body hq-lines">
                            <template x-for="y in (kpis.students_by_year || [])" :key="y.name">
                                <div>
                                    <p><span x-text="y.name"></span><b x-text="num(y.n)"></b></p>
                                    <div class="hq-bar" style="height: 12px" aria-hidden="true"><i :style="'width:' + (y.male / y.n * 100) + '%'"></i><i class="second" :style="'width:' + (y.female / y.n * 100) + '%'"></i></div>
                                    <small x-text="'بنون ' + num(y.male) + '، بنات ' + num(y.female)"></small>
                                </div>
                            </template>
                            <p class="se-muted" x-show="!(kpis.students_by_year || []).length">لا يوجد طلبة مقيدون</p>
                        </div>
                    </section>

                    <section class="se-panel w6" aria-labelledby="hq-missing">
                        <div class="se-panel-head">
                            <h3 id="hq-missing">بيانات ناقصة في ملفات الطلبة</h3>
                            <button type="button" class="se-link" x-show="hasPermission('students.view')" @click="currentSection = 'data_quality'; loadDataQualityAudit()">عرض النواقص</button>
                        </div>
                        <div class="hq-body hq-lines">
                            <template x-for="f in (kpis.missing_fields || [])" :key="f.label">
                                <div>
                                    <p><span x-text="f.label"></span><b><span x-text="num(f.n)"></span> <small x-text="'(' + (f.n && !pct(f.n, kpis.enrolled_students) ? 'أقل من 1' : pct(f.n, kpis.enrolled_students)) + '%)'"></small></b></p>
                                    <div class="hq-bar" aria-hidden="true"><i :style="'width:' + (kpis.enrolled_students ? f.n / kpis.enrolled_students * 100 : 0) + '%'"></i></div>
                                </div>
                            </template>
                        </div>
                    </section>

                    <section class="se-panel" x-show="marksProgress" aria-labelledby="hq-marks">
                        <div class="se-panel-head">
                            <div>
                                <h3 id="hq-marks" x-text="marksProgress && marksProgress.by === 'level' ? 'الرصد في كل سنة' : 'الفروع'"></h3>
                                <p class="se-sub" x-text="marksProgress && marksProgress.periods.length ? 'الرصد في الفترات التي بدأت: ' + marksProgress.periods.join('، ') : 'لم تبدأ أي فترة رصد بعد'"></p>
                            </div>
                        </div>
                        <div style="overflow-x: auto">
                            <table class="hq-table">
                                <thead><tr>
                                    <th :aria-sort="sort === 'name' ? 'ascending' : null"><button type="button" @click="sort = 'name'" x-text="marksProgress && marksProgress.by === 'level' ? 'السنة' : 'الفرع'"></button></th>
                                    <th :aria-sort="sort === 'students' ? 'descending' : null"><button type="button" @click="sort = 'students'">الطلبة</button></th>
                                    <th :aria-sort="sort === 'filled' ? 'ascending' : null"><button type="button" @click="sort = 'filled'">الدرجات المُدخلة</button></th>
                                    <th :aria-sort="sort === 'approved' ? 'ascending' : null"><button type="button" @click="sort = 'approved'">الكشوف المعتمدة</button></th>
                                    <th>مُعاد</th>
                                </tr></thead>
                                <tbody>
                                    <template x-for="r in rows" :key="r.id">
                                        <tr>
                                            <td><button type="button" class="se-link" @click="open('/marks/sheets?' + (marksProgress.by === 'level' ? 'level=' : 'branch_id=') + r.id, 'كشوف الرصد')" x-text="r.name"></button></td>
                                            <td style="width: 26%"><div class="cell"><span x-text="num(r.students)"></span><span class="hq-bar" style="background: none" aria-hidden="true"><i style="border-radius: 4px; background: var(--se-ink3)" :style="{ width: (r.students / most * 100) + '%' }"></i></span></div></td>
                                            <td style="width: 34%"><div class="cell" x-show="r.required"><span x-text="pct(r.filled, r.required) + '%'"></span><span class="hq-bar" aria-hidden="true"><i :style="'width:' + (r.required ? r.filled / r.required * 100 : 0) + '%'"></i></span></div><span class="se-muted" x-show="!r.required">لم يُفتح أي كشف</span></td>
                                            <td x-text="r.total ? r.approved + ' من ' + r.total : ''"></td>
                                            <td x-text="r.returned || ''"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 2. STUDENTS VIEW (سجل شؤون الطلاب والقبول) -->
            <!-- ========================================== -->
