            {{-- 2.34.0: what waits for someone, the students, and how far the mark sheets are. Looks from dashboard/partials/studies_style;
                 the figures come from GET /api/v1/hq/dashboard (MetricsCacheService), and a line that counts zero is not shown. --}}
            <style>
                .hq { display: flex; flex-direction: column; gap: 24px; }
                .hq-cols { display: grid; gap: 24px; grid-template-columns: minmax(0, 1fr) 320px; align-items: start; }
                .hq-side { display: flex; flex-direction: column; gap: 24px; }
                .hq-figures { display: flex; flex-wrap: wrap; overflow: hidden; }
                .hq-figures > div { flex: 1 1 140px; padding: 16px 20px; border-inline-start: 1px solid var(--se-line); }
                .hq-figures > div:first-child { flex-grow: 1.6; border-inline-start: 0; }
                .hq-figures dt { font-size: calc(13px * var(--ui-scale, 1)); color: var(--se-ink2); }
                .hq-figures dd { margin: 0; font-size: calc(24px * var(--ui-scale, 1)); font-weight: 500; line-height: 1.5; font-variant-numeric: tabular-nums; }
                .hq-figures > div:first-child dd { font-size: calc(32px * var(--ui-scale, 1)); font-weight: 600; line-height: 1.3; }
                .hq-list { list-style: none; margin: 0; padding: 4px 0; }
                .hq-list li > * { display: flex; align-items: center; justify-content: space-between; gap: 12px; width: 100%; min-height: 44px; padding: 4px 20px; text-align: start; font-size: calc(14px * var(--ui-scale, 1)); }
                .hq-list li + li { border-top: 1px solid var(--se-line); }
                .hq-list button:hover, .hq-row:hover { background: var(--se-hover); }
                .hq-list button:focus-visible, .hq-row:focus-visible { outline: 2px solid var(--se-accent); outline-offset: -2px; }
                .hq-list b { font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }
                .hq-row { display: grid; grid-template-columns: minmax(96px, 168px) minmax(0, 1fr) 176px; align-items: center; gap: 16px; width: 100%; min-height: 40px; padding: 4px 20px; text-align: start; font-size: calc(14px * var(--ui-scale, 1)); transition: background-color .15s ease; }
                .hq-bar { display: flex; height: 8px; border-radius: 4px; overflow: hidden; background: var(--se-line); }
                .hq-bar i { display: block; background: var(--se-accent); }
                .hq-bar i.central { background: color-mix(in srgb, var(--se-accent) 40%, var(--se-surface)); }
                .hq-bar i.returned { background: #d97706; }
                .hq-key { display: flex; flex-wrap: wrap; gap: 4px 16px; font-size: calc(13px * var(--ui-scale, 1)); color: var(--se-ink2); }
                .hq-key span { display: inline-flex; align-items: center; gap: 8px; }
                .hq-key i { width: 12px; height: 8px; border-radius: 2px; }
                .hq-count { color: var(--se-ink2); font-size: calc(13px * var(--ui-scale, 1)); font-variant-numeric: tabular-nums; }
                .dark .hq [data-deadline-item] { background: var(--se-raised); border-color: var(--se-line2); color: var(--se-ink); }
                @media (max-width: 1100px) { .hq-cols { grid-template-columns: minmax(0, 1fr); } .hq-side { order: -1; } }
                @media (max-width: 640px) { .hq-row { grid-template-columns: minmax(0, 1fr) auto; gap: 4px 12px; padding: 8px 16px; } .hq-bar { grid-column: 1 / -1; grid-row: 2; } .hq-figures > div { flex-basis: 40%; } .hq-figures > div:first-child { flex-basis: 100%; } }
            </style>
            <div x-show="currentSection === 'dashboard'" class="se hq" data-hq-dashboard
                 x-data="{
                    open(url, title) { $store.frame.url = url; $store.frame.title = title; currentSection = 'service_frame'; },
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

                <dl class="se-panel hq-figures" x-show="dashboardCachedAt" style="margin: 0">
                    <div><dt>الطلبة المقيدون</dt><dd x-text="Number(kpis.enrolled_students ?? 0).toLocaleString('en-US')">0</dd></div>
                    <template x-for="y in (kpis.students_by_year || [])" :key="y.name">
                        <div><dt x-text="y.name"></dt><dd x-text="y.n.toLocaleString('en-US')"></dd></div>
                    </template>
                    @if (auth()->user()?->hasGlobalAccessScope())
                        <div><dt>الفروع</dt><dd x-text="kpis.branches ?? 0">0</dd></div>
                    @endif
                </dl>

                <div :class="marksProgress && 'hq-cols'" x-show="dashboardCachedAt">
                    <section class="se-panel" x-show="marksProgress" aria-labelledby="hq-marks">
                        <div class="se-panel-head">
                            <div>
                                <h3 id="hq-marks">تقدّم رصد الدرجات</h3>
                                <p class="se-sub" x-text="marksProgress && marksProgress.periods.length ? 'الفترات التي بدأت: ' + marksProgress.periods.join('، ') : 'لم تبدأ أي فترة رصد بعد'"></p>
                            </div>
                            <div class="hq-key" aria-hidden="true">
                                <span><i style="background: var(--se-accent)"></i>معتمد</span>
                                <span x-show="marksProgress && marksProgress.rows.some((r) => r.central)"><i style="background: color-mix(in srgb, var(--se-accent) 40%, var(--se-surface))"></i>ينتظر الاعتماد المركزي</span>
                                <span><i style="background: #d97706"></i>مُعاد</span>
                                <span><i style="background: var(--se-line2)"></i>لم يُعتمد</span>
                            </div>
                        </div>
                        <div style="padding: 8px 0">
                            <template x-for="r in (marksProgress ? marksProgress.rows : [])" :key="r.id">
                                <button type="button" class="hq-row" @click="open('/marks/sheets?' + (marksProgress.by === 'level' ? 'level=' : 'branch_id=') + r.id, 'كشوف الرصد')">
                                    <span x-text="r.name"></span>
                                    <span class="hq-bar" aria-hidden="true">
                                        <i :style="'width:' + (r.total ? r.approved / r.total * 100 : 0) + '%'"></i>
                                        <i class="central" :style="'width:' + (r.total ? r.central / r.total * 100 : 0) + '%'"></i>
                                        <i class="returned" :style="'width:' + (r.total ? r.returned / r.total * 100 : 0) + '%'"></i>
                                    </span>
                                    <span class="hq-count" x-text="r.total ? 'اعتُمد ' + r.approved + ' من ' + r.total + (r.returned ? '، أُعيد ' + r.returned : '') : 'لم يُفتح أي كشف'"></span>
                                </button>
                            </template>
                        </div>
                    </section>

                    <div class="hq-side">
                        <section class="se-panel" aria-labelledby="hq-waiting">
                            <div class="se-panel-head"><h3 id="hq-waiting">ينتظر الإجراء</h3></div>
                            <ul class="hq-list">
                                <template x-for="w in waiting" :key="w[1]">
                                    <li><button type="button" @click="w[2]()"><span x-text="w[1]"></span><b x-text="w[0]"></b></button></li>
                                </template>
                                <li x-show="waiting.length === 0"><span class="se-muted">لا شيء ينتظر الآن</span></li>
                            </ul>
                        </section>
                        <section class="se-panel" aria-labelledby="hq-periods">
                            <div class="se-panel-head"><h3 id="hq-periods">الفترات المفتوحة</h3><span class="se-sub">تنتهي</span></div>
                            <ul class="hq-list">
                                <template x-for="w in periods" :key="w.id">
                                    <li><div><span x-text="w.title"></span><b x-text="'بعد ' + w.ends_in"></b></div></li>
                                </template>
                                <li x-show="periods.length === 0"><span class="se-muted">لا توجد فترة مفتوحة</span></li>
                            </ul>
                        </section>
                    </div>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 2. STUDENTS VIEW (سجل شؤون الطلاب والقبول) -->
            <!-- ========================================== -->
