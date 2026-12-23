{{-- 006 T037: issue an official document (pass forms first). Rendered only for a user holding a documents.issue_* permission while the module is open.
     Self-contained Alpine scope: logic lives in official_documents_script.blade.php (officialDocumentsScreen).
     2.25.0: the page is «الوثائق والكشوف». Its first tab lists every printable output of the department (for one student, for a group,
     sheets, result lists) and leads to where each is produced. Looks come from dashboard/partials/studies_style.blade.php. --}}
@php
    $odUser = auth()->user();
    $odCanIssue = $odUser && $odUser->hasPermission('documents.issue_branch|documents.issue_central');
    $odCanArchive = $odUser && $odUser->hasPermission('documents.archive.view');
    $odCanTemplates = $odUser && $odUser->hasPermission('documents.templates.manage');
    $odTabLabels = array_filter([
        'index' => $odCanIssue ? 'الفهرس' : null,
        'issue' => $odCanIssue ? 'إصدار لطالب' : null,
        'batch' => $odCanIssue ? 'إصدار بالجملة' : null,
        'sheets' => $odCanIssue ? 'كشوف للطباعة' : null,
        'archive' => $odCanArchive ? 'أرشيف الوثائق' : null,
        'templates' => $odCanTemplates ? 'القوالب والموقّعون' : null,
    ]);
    $odTabs = array_keys($odTabLabels);
    $odDefaultTab = $odTabs[0] ?? 'issue';
    $odYears = \App\Models\AcademicYear::query()->orderByDesc('id')->get(['id', 'name']);
    $odLevels = \App\Models\StudyYear::query()->orderBy('id')->get(['id', 'name']);
    $odBranches = ($odUser && $odUser->hasGlobalAccessScope())
        ? \App\Models\Branch::query()->orderBy('name')->get(['id', 'name'])
        : collect();
    // sheets printed from this page: title, what it holds, and the term choice it opens with
    $odSheetRows = [
        ['كشف أسماء الطلبة', 'الطلبة المقيدون في العام والمرحلة، مرتبون بالاسم', ''],
        ['كشف درجات الفصل الأول', 'السنتان الأولى والثانية، من الكشوف المعتمدة', 'S1'],
        ['كشف درجات الفترة الأولى', 'السنة الثالثة، من الكشوف المعتمدة', 'P1'],
        ['كشف درجات الفترتين الأولى والثانية', 'السنة الثالثة، من الكشوف المعتمدة', 'P1P2'],
        ['الكشف النهائي للعام الدراسي - الدور الأول', 'كل السنوات، درجات كل مقرر بفتراته، والطلبة حسب النتيجة، مع إحصائية الدور', 'YEAR'],
        ['الكشف النهائي للعام الدراسي - الدور الثاني', 'كل السنوات، المحالون إلى الدور الثاني ونتيجتهم فيه', 'YEAR2'],
        ['قائمة أرقام الجلوس', 'الأرقام المسجلة للعام والمرحلة', ''],
        ['كشف الرصد وكشف المناداة وتفاصيل الأعمال', 'لكل كشف رصد مفتوح في المرحلة', ''],
    ];
    // printed from another screen of the department; a row shows only when the user has that screen
    $odElsewhere = [
        ['/marks/seats', 'قائمة المرشحين وقائمة الأرقام السرية', 'من شاشة أرقام الجلوس'],
        ['/marks/control', 'بطاقات الجلوس وكشوف القاعات واللجان والمحاضر والأظرف', 'من شاشة القاعات واللجان'],
        ['/marks/sheets', 'كشف المراجعة وكشوف المرحلة كاملة', 'من شاشة كشوف الرصد'],
        ['/releases', 'الكشف العام وقوائم الناجحين والراسبين وكشوف النجاح', 'من شاشة إعلان النتائج'],
    ];
@endphp
<div x-show="currentSection === 'official_documents'" x-cloak data-od-screen="issue" class="se space-y-6" x-data="officialDocumentsScreen('{{ $odDefaultTab }}', @js($odTabs))">

    <header class="se-head">
        <div>
            <h2>الوثائق والكشوف</h2>
            <p>كل ما يُستخرج من القسم: وثيقة لطالب، ووثائق لمجموعة، والكشوف والقوائم. الوثيقة تصدر برقم تسلسلي ورمز تحقق، وتُحفظ نسختها في الأرشيف دون تعديل</p>
        </div>
        <div class="se-head-actions">
            <button type="button" @click="currentSection = 'studies_hub'" class="se-btn">العودة إلى القسم</button>
        </div>
    </header>

    @if(count($odTabs) > 1)
    <div class="se-tabs" role="tablist" aria-label="أقسام الوثائق والكشوف">
        @foreach($odTabLabels as $odKey => $odLabel)
        <button type="button" role="tab" class="se-tab" :aria-selected="activeTab === '{{ $odKey }}' ? 'true' : 'false'" @click="setTab('{{ $odKey }}')">
            <span>{{ $odLabel }}</span>
            @if($odKey === 'archive')
            <span x-show="staleCount > 0" x-text="staleCount" class="se-tag se-tag--warn"></span>
            @endif
        </button>
        @endforeach
    </div>
    @endif

    {{-- 2.17.8: what blocks issuing before a student is picked (missing template or signatory). Hidden when every type is ready. --}}
    @if($odCanIssue)
    <div x-show="readiness.loaded && (readiness.blocked().length || {{ ($odUser && $odUser->hasGlobalAccessScope()) ? 'true' : 'false' }})" x-cloak data-od-readiness
         class="se-note space-y-2" :class="readiness.blocked().length ? 'se-note--warn' : ''">
        <div class="flex flex-wrap items-center gap-3">
            <h4 style="color: inherit">نواقص الإصدار</h4>
            <span x-show="readiness.blocked().length" x-text="readiness.blocked().length + ' من ' + readiness.list.length + ' وثائق لا تصدر حتى تُكمل'"></span>
            <span x-show="!readiness.blocked().length">كل الوثائق جاهزة للإصدار</span>
            {{-- a long list is folded so it does not push the page down --}}
            <button type="button" class="se-link" style="color: inherit; text-decoration: underline" x-show="readiness.blocked().length > 3" @click="readiness.open = !readiness.open" x-text="readiness.open ? 'إخفاء التفاصيل' : 'عرض التفاصيل'"></button>
            @if($odUser && $odUser->hasGlobalAccessScope())
            <select x-model="readiness.branch" @change="loadReadiness()" data-od-readiness-branch aria-label="الفرع" class="se-input">
                <option value="">الإدارة العامة</option>
                @foreach($odBranches as $b)
                <option value="{{ $b->id }}">{{ $b->name }}</option>
                @endforeach
            </select>
            @endif
            @if($odUser && $odUser->hasPermission('admin_settings.manage'))
            <button type="button" @click="openSignatoriesSettings()" data-od-readiness-fix class="se-btn se-btn--sm ms-auto">إعدادات الموقّعين</button>
            @endif
        </div>
        <ul class="space-y-1" x-show="readiness.blocked().length && (readiness.open || readiness.blocked().length <= 3)">
            <template x-for="t in readiness.blocked()" :key="t.code">
                <li>
                    <span class="font-semibold" x-text="t.name"></span>:
                    <span x-text="t.problems.map((p) => p.label + ' (' + p.problem + ')').join('، ')"></span>
                </li>
            </template>
        </ul>
        @if(! ($odUser && $odUser->hasPermission('admin_settings.manage')))
        <p x-show="readiness.blocked().length">يكملها مدير النظام من الإعدادات ← الموقّعون.</p>
        @endif
    </div>
    @endif

    @if($odCanIssue)
    @include('partials.page-guide', ['key' => 'dash.official_documents', 'steps' => [
        '«الفهرس» يعرض كل ما يُستخرج. اضغط «لطالب» أو «بالجملة» بجانب الوثيقة، أو «فتح» بجانب الكشف.',
        'لطالب واحد: اكتب جزءاً من اسمه أو رقمه الأكاديمي ثم «بحث»، واضغط «اختيار» بجانبه.',
        'اختر نوع الوثيقة والدور؛ إن ظهرت أسباب المنع أصلحها أولاً.',
        'حين تظهر «الوثيقة جاهزة للإصدار» اضغط «إصدار الوثيقة» ثم «عرض الوثيقة للطباعة».',
        'لعدد كبير من الطلاب افتح «إصدار بالجملة»: اختر النوع والعام والمرحلة ثم «عرض الطلاب» وحدّد ثم «إصدار للمحددين».',
        'كشف الأسماء وكشوف الدرجات وأرقام الجلوس وكشوف الرصد تُطبع من «كشوف للطباعة» بعد اختيار العام والمرحلة.',
        'ابحث في «أرشيف الوثائق» بالرقم أو الاسم أو النوع أو العام أو الحالة.',
    ], 'tips' => [
        'الوثيقة الصادرة لا تُعدَّل ولا تُحذف؛ التصحيح يكون بإعادة الإصدار أو الإلغاء مع سبب.',
        'اختياراتك في الكشوف والإصدار بالجملة والأرشيف تبقى محفوظة.',
    ]])
    @else
    @include('partials.page-guide', ['key' => 'dash.official_documents', 'steps' => [
        'ابحث في «أرشيف الوثائق الصادرة» بالرقم أو الاسم أو النوع أو العام أو الحالة.',
        'اضغط «بحث» لتطبيق الفلاتر، وتنقّل بين الصفحات من أسفل الجدول.',
    ], 'tips' => [
        'اختياراتك في الأرشيف تبقى محفوظة.',
    ]])
    @endif

    {{-- TAB: الفهرس. Everything that can be printed, each row leading to where it is produced. --}}
    @if($odCanIssue)
    <div x-show="activeTab === 'index'" data-od-index class="space-y-6">
        <section class="se-panel overflow-hidden">
            <div class="se-panel-head">
                <div>
                    <h3>وثائق الطالب</h3>
                    <p class="se-sub">تصدر برقم تسلسلي ورمز تحقق، لطالب واحد أو لمجموعة حتى 200 طالب</p>
                </div>
            </div>
            <div class="od-rows">
                <template x-for="t in types" :key="'ix' + t.code">
                    <div data-od-index-type>
                        <div>
                            <div class="od-row-title" x-text="t.name"></div>
                            <div class="se-muted" x-show="typeNote(t)" x-text="typeNote(t)"></div>
                        </div>
                        <div class="flex gap-2">
                            <button type="button" class="se-btn se-btn--sm" @click="issueFor(t.code)">لطالب</button>
                            <button type="button" class="se-btn se-btn--sm" @click="batchFor(t.code)">بالجملة</button>
                        </div>
                    </div>
                </template>
                <p x-show="loadedTypes && !types.length" class="se-muted px-5 py-4">لا توجد وثائق متاحة لصلاحيتك</p>
            </div>
        </section>

        <section class="se-panel overflow-hidden">
            <div class="se-panel-head">
                <div>
                    <h3>كشوف جماعية</h3>
                    <p class="se-sub">تُطبع من البيانات الحالية دون رقم تسلسلي، وتُسجَّل كل طباعة في سجل التدقيق</p>
                </div>
            </div>
            <div class="od-rows">
                @foreach($odSheetRows as [$odTitle, $odAbout, $odTerm])
                <div>
                    <div>
                        <div class="od-row-title">{{ $odTitle }}</div>
                        <div class="se-muted">{{ $odAbout }}</div>
                    </div>
                    <button type="button" class="se-btn se-btn--sm" @click="openSheets('{{ $odTerm }}')">فتح</button>
                </div>
                @endforeach
                @foreach($odElsewhere as [$odHref, $odTitle, $odAbout])
                <div x-show="svcLink('{{ $odHref }}')" data-od-index-elsewhere="{{ $odHref }}">
                    <div>
                        <div class="od-row-title">{{ $odTitle }}</div>
                        <div class="se-muted">{{ $odAbout }}</div>
                    </div>
                    <button type="button" class="se-btn se-btn--sm" @click="openSvc('{{ $odHref }}')">فتح الشاشة</button>
                </div>
                @endforeach
            </div>
        </section>

        <section class="se-panel overflow-hidden" x-show="reportRows.length" data-od-index-reports>
            <div class="se-panel-head">
                <div>
                    <h3>قوائم وكشوف النتائج</h3>
                    <p class="se-sub">تُعرض في شاشة التقارير، ومنها تُصدَّر Excel أو PDF أو نسخة للطباعة</p>
                </div>
                <button type="button" class="se-link" @click="currentSection = 'reports'">كل التقارير</button>
            </div>
            <div class="od-rows">
                <template x-for="r in reportRows" :key="'rp' + r.code">
                    <div>
                        <div>
                            <div class="od-row-title" x-text="r.title"></div>
                            <div class="se-muted" x-show="r.about" x-text="r.about"></div>
                        </div>
                        <button type="button" class="se-btn se-btn--sm" @click="openReport(r.code)">فتح في التقارير</button>
                    </div>
                </template>
            </div>
        </section>
    </div>
    @endif

    {{-- TAB: إصدار وثيقة لطالب --}}
    @if($odCanIssue)
    <section x-show="activeTab === 'issue'" class="se-panel">
        <div class="se-panel-head">
            <div>
                <h3>إصدار وثيقة لطالب</h3>
                <p class="se-sub">تُفحص شروط الإصدار قبل حجز الرقم التسلسلي. لا تصدر استمارة نهاية العام قبل الاعتماد المركزي للنتائج</p>
            </div>
            <ol class="od-steps" aria-label="خطوات الإصدار">
                <li :class="student ? 'is-done' : 'is-on'">الطالب</li>
                <li :class="(student && documentType) ? 'is-done' : (student ? 'is-on' : '')">الوثيقة</li>
                <li :class="issued ? 'is-done' : ((checked && !reasons.length) ? 'is-on' : '')">الإصدار</li>
            </ol>
        </div>

        <div class="se-panel-body space-y-6">
            <div class="space-y-3">
                <h4>الطالب</h4>
                <div class="flex flex-col sm:flex-row gap-2">
                    <label class="flex-1">
                        <span class="sr-only">البحث عن الطالب (الاسم أو الرقم الأكاديمي)</span>
                        <input type="text" data-od-search x-model="query" @keydown.enter.prevent="searchStudents()"
                               placeholder="اسم الطالب أو رقمه الأكاديمي" class="se-input w-full">
                    </label>
                    <button type="button" data-od-action="search" @click="searchStudents()" :disabled="busy" class="se-btn se-btn--primary">بحث</button>
                </div>

                <div x-show="students.length" class="se-table-wrap">
                    <table class="se-table" data-od-students>
                        <thead>
                            <tr>
                                <th>الطالب</th>
                                <th>الرقم الأكاديمي</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="s in students" :key="s.id">
                                <tr>
                                    <td x-text="s.full_name"></td>
                                    <td><span class="se-num" x-text="s.academic_number || '—'"></span></td>
                                    <td class="text-end"><button type="button" class="se-btn se-btn--sm" @click="pick(s)">اختيار</button></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <div x-show="student" class="se-well flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div class="se-muted">الطالب المختار</div>
                        <div class="flex flex-wrap items-center gap-3 font-semibold">
                            <span x-text="student ? student.full_name : ''"></span>
                            <span x-show="student && student.academic_number" class="se-num se-muted" x-text="student ? student.academic_number : ''"></span>
                        </div>
                    </div>
                    <button type="button" @click="clearStudent()" class="se-btn se-btn--sm">تغيير الطالب</button>
                </div>
            </div>

            <div x-show="student" class="space-y-4 pt-5 border-t" style="border-color: var(--se-line)" data-od-form>
                <h4>الوثيقة</h4>
                <div class="flex flex-wrap gap-3 items-end">
                    <label class="se-field">
                        <span>نوع الوثيقة</span>
                        <select x-model="documentType" @change="preflight()" data-od-type class="se-input">
                            <option value="">اختر النوع</option>
                            <template x-for="t in types" :key="t.code"><option :value="t.code" x-text="t.name"></option></template>
                        </select>
                    </label>

                    <label class="se-field" x-show="!isReportCard(documentType)">
                        <span>الدور</span>
                        <select x-model="round" @change="preflight()" data-od-round class="se-input">
                            <option value="FIRST">الدور الأول</option>
                            <option value="SECOND">الدور الثاني</option>
                            <option value="SPECIAL">الامتحان الخاص</option>
                            <option value="SUPPLEMENTARY">امتحان الملحق</option>
                        </select>
                    </label>

                    <label class="se-field" x-show="enrollments.length">
                        <span>القيد</span>
                        <select x-model="enrollmentId" @change="preflight()" data-od-enrollment class="se-input">
                            <template x-for="e in enrollments" :key="e.id"><option :value="String(e.id)" x-text="enrollmentLabel(e)"></option></template>
                        </select>
                    </label>
                </div>

                <div x-show="isReportCard(documentType)" data-od-card-note class="se-note">
                    تصدر البطاقة بعد اعتماد كشوف الفرع، وفيها تقدير كل مقرر دون ناجح أو راسب.
                </div>

                <div x-show="reasons.length" class="se-note se-note--bad space-y-1" data-od-reasons>
                    <div class="font-semibold">لا تصدر الوثيقة حتى يُعالج الآتي</div>
                    <ul class="list-disc ps-5">
                        <template x-for="r in reasons" :key="r.gate"><li x-text="r.message"></li></template>
                    </ul>
                </div>

                <div x-show="checked && !reasons.length" class="se-note se-note--ok" data-od-ready>الوثيقة جاهزة للإصدار</div>

                <div>
                    <button type="button" data-od-action="issue" @click="issue()" :disabled="busy || !documentType || reasons.length > 0"
                            class="se-btn se-btn--primary" x-text="busy ? 'جارٍ الإصدار…' : 'إصدار الوثيقة'"></button>
                </div>

                <div x-show="issued" class="se-note se-note--ok space-y-3" data-od-result>
                    <div class="flex flex-wrap items-center gap-2">
                        <span>تم الإصدار. الرقم التسلسلي:</span>
                        <span class="se-num font-semibold" x-text="issued ? issued.serial_label : ''"></span>
                    </div>
                    <div x-show="issued && issued.status === 'PENDING_CENTRAL'" style="color: var(--se-warn)">بانتظار الاعتماد المركزي قبل أن تصبح الوثيقة سارية.</div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" data-od-action="print-issued" x-show="issued && issued.status === 'VALID' && !issuedPrinted" @click="printIssued()" :disabled="busy"
                                class="se-btn se-btn--primary se-btn--sm">عرض الوثيقة للطباعة</button>
                        @if($odCanArchive)
                        <button type="button" @click="openInArchive(issued ? issued.serial_label : '')" class="se-btn se-btn--sm">فتح في الأرشيف</button>
                        @endif
                    </div>
                    <div x-show="issuedPrinted" class="se-muted">طُبعت الوثيقة. لطباعتها مرة أخرى استخدم الأرشيف وأدخل السبب.</div>
                </div>
            </div>

            <div x-show="message" class="se-note se-note--bad" data-od-message x-text="message"></div>
        </div>
    </section>
    @endif

    {{-- TAB: إصدار بالجملة --}}
    @if($odCanIssue)
    {{-- Bulk issue: the server queues the batch (up to 200 students of one type) and the scheduled job issues it within a minute. --}}
    <section x-show="activeTab === 'batch'" class="se-panel" data-od-batch>
        <div class="se-panel-head">
            <div>
                <h3>إصدار بالجملة</h3>
                <p class="se-sub">اختر النوع والعام والمرحلة ثم حدّد الطلاب. الحد الأقصى 200 طالب في الدفعة الواحدة. تُعالج الدفعة خلال دقيقة، ويُرفض كل طالب لا تنطبق عليه شروط الإصدار مع بيان السبب.</p>
            </div>
        </div>

        <div class="se-panel-body space-y-5">
            <div class="flex flex-wrap gap-3 items-end">
                <label class="se-field">
                    <span>نوع الوثيقة</span>
                    <select x-model="batch.type" data-od-batch-type class="se-input">
                        <option value="">اختر النوع</option>
                        <template x-for="t in types" :key="t.code"><option :value="t.code" x-text="t.name"></option></template>
                    </select>
                </label>

                <label class="se-field" x-show="!isReportCard(batch.type)">
                    <span>الدور</span>
                    <select x-model="batch.round" data-od-batch-round class="se-input">
                        <option value="FIRST">الدور الأول</option>
                        <option value="SECOND">الدور الثاني</option>
                        <option value="SPECIAL">الامتحان الخاص</option>
                        <option value="SUPPLEMENTARY">امتحان الملحق</option>
                    </select>
                </label>

                <label class="se-field">
                    <span>العام الدراسي</span>
                    <select x-model="batch.year" data-od-batch-year class="se-input">
                        <option value="">اختر العام</option>
                        @foreach($odYears as $y)
                        <option value="{{ $y->id }}">{{ $y->name }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="se-field">
                    <span>المرحلة الدراسية</span>
                    <select x-model="batch.level" data-od-batch-level class="se-input">
                        <option value="">اختر المرحلة</option>
                        @foreach($odLevels as $l)
                        <option value="{{ $l->id }}">{{ $l->name }}</option>
                        @endforeach
                    </select>
                </label>

                @if($odUser && $odUser->hasGlobalAccessScope())
                <label class="se-field">
                    <span>الفرع</span>
                    <select x-model="batch.branch" data-od-batch-branch class="se-input">
                        <option value="">كل الفروع</option>
                        @foreach($odBranches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </select>
                </label>
                @endif

                <button type="button" data-od-action="batch-load" @click="batchLoad()" :disabled="batch.busy || !batch.year || !batch.level" class="se-btn">عرض الطلاب</button>
            </div>

            <div x-show="batch.loaded" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" data-od-action="batch-select-all" @click="batchSelectAll()" class="se-btn se-btn--sm">تحديد الكل</button>
                        <button type="button" data-od-action="batch-clear" @click="batch.selected = []" class="se-btn se-btn--sm">إلغاء التحديد</button>
                        <span data-od-batch-count class="se-muted" x-text="'المحدد ' + batch.selected.length + ' من ' + batch.list.length + ' (الحد الأقصى 200)'"></span>
                        <span x-show="batch.total > batch.list.length" class="se-muted" x-text="'المعروض ' + batch.list.length + ' من ' + batch.total + ' طالب'"></span>
                    </div>
                    <button type="button" data-od-action="batch-submit" @click="batchSubmit()" :disabled="batch.busy || !batch.type || !batch.selected.length || batch.selected.length > 200"
                            class="se-btn se-btn--primary">إصدار للمحددين</button>
                </div>

                <div class="se-table-wrap max-h-96">
                    <table class="se-table">
                        <thead class="sticky top-0 z-10">
                            <tr>
                                <th class="w-10"></th>
                                <th>الطالب</th>
                                <th>الرقم الأكاديمي</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="s in batch.list" :key="s.student_id">
                                <tr>
                                    <td><input type="checkbox" :value="s.student_id" x-model.number="batch.selected" :disabled="!batch.selected.includes(s.student_id) && batch.selected.length >= 200" :aria-label="s.full_name" class="rounded"></td>
                                    <td x-text="s.full_name"></td>
                                    <td><span class="se-num" x-text="s.academic_number || '—'"></span></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div x-show="batch.status" class="se-well space-y-3" data-od-batch-status>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="font-semibold" x-text="batchStatusLine()"></div>
                    <button type="button" data-od-action="batch-refresh" @click="batchRefresh()" :disabled="batch.busy" class="se-btn se-btn--sm">تحديث</button>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3" x-show="batch.status && (batch.status.documents.length || batch.status.failed.length)">
                    <div x-show="batch.status && batch.status.documents.length" class="se-note se-note--ok space-y-1">
                        <div class="font-semibold">وثائق صادرة</div>
                        <ul class="space-y-1">
                            <template x-for="d in (batch.status ? batch.status.documents : [])" :key="'ok' + d.student_id">
                                <li class="flex items-center justify-between gap-2">
                                    <span x-text="batchName(d.student_id) + ': صدرت الوثيقة ' + (d.serial_label || '')"></span>
                                    @if($odUser && $odUser->hasPermission('documents.reprint'))
                                    <button type="button" data-od-action="batch-print" @click="batchPrint(d)" class="se-btn se-btn--sm shrink-0"
                                            x-text="batch.printed.includes(d.document_id) ? 'طُبعت' : 'طباعة'"></button>
                                    @endif
                                </li>
                            </template>
                        </ul>
                    </div>
                    <div x-show="batch.status && batch.status.failed.length" class="se-note se-note--bad space-y-1">
                        <div class="font-semibold">طلاب لم تصدر لهم الوثيقة</div>
                        <ul class="space-y-1">
                            <template x-for="f in (batch.status ? batch.status.failed : [])" :key="'no' + f.student_id">
                                <li x-text="batchName(f.student_id) + ': رُفض. ' + (f.message || '')"></li>
                            </template>
                        </ul>
                    </div>
                </div>
            </div>
            <div x-show="batch.message" class="se-note se-note--bad" data-od-batch-message x-text="batch.message"></div>
        </div>
    </section>
    @endif

    {{-- TAB: كشوف للطباعة --}}
    @if($odCanIssue)
    {{-- K-1: operational sheets are PRINT ONLY: no serial, no archive row; every print is written to the audit log. --}}
    <section x-show="activeTab === 'sheets'" class="se-panel overflow-hidden" data-od-sheets>
        <div class="se-panel-head">
            <div>
                <h3>كشوف للطباعة</h3>
                <p class="se-sub">طباعة فقط من البيانات الحالية، دون رقم تسلسلي ودون أرشفة، وتُسجَّل كل طباعة في سجل التدقيق</p>
            </div>
        </div>

        <div class="se-panel-body flex flex-wrap gap-3 items-end">
            <label class="se-field">
                <span>العام الدراسي</span>
                <select x-model="sheets.year" data-od-sheet-year class="se-input">
                    <option value="">اختر العام</option>
                    @foreach($odYears as $y)
                    <option value="{{ $y->id }}">{{ $y->name }}</option>
                    @endforeach
                </select>
            </label>

            <label class="se-field">
                <span>المرحلة الدراسية</span>
                <select x-model="sheets.level" data-od-sheet-level class="se-input">
                    <option value="">اختر المرحلة</option>
                    @foreach($odLevels as $l)
                    <option value="{{ $l->id }}">{{ $l->name }}</option>
                    @endforeach
                </select>
            </label>

            @if($odUser && $odUser->hasGlobalAccessScope())
            <label class="se-field" data-od-sheet-central>
                <span>الفرع</span>
                <select x-model="sheets.branch" data-od-sheet-branch class="se-input">
                    <option value="">اختر الفرع</option>
                    @foreach($odBranches as $b)
                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </select>
            </label>
            @if($odUser->hasPermission('documents.issue_central'))
            <label class="se-field">
                <span>نوع القائمة</span>
                <select x-model="sheets.scope" data-od-sheet-scope class="se-input">
                    <option value="BRANCH">قائمة الفرع</option>
                    <option value="CENTRAL">قائمة الدبلوم المركزية</option>
                </select>
            </label>
            @endif
            @endif
        </div>

        <div class="od-rows">
            <div>
                <div>
                    <div class="od-row-title">كشف أسماء الطلبة</div>
                    <div class="se-muted">الطلبة المقيدون في العام والمرحلة، مرتبون بالاسم، بتوقيع مدير المعهد</div>
                </div>
                <button type="button" data-od-action="print-student-names" @click="printStudentNames()" :disabled="!sheets.year || !sheets.level || (sheets.branchRequired && !sheets.branch)"
                        class="se-btn se-btn--primary se-btn--sm">طباعة كشف الأسماء</button>
            </div>

            <div>
                <div>
                    <div class="od-row-title">كشوف الدرجات</div>
                    <div class="se-muted">درجات طلبة الفرع في المرحلة، مرتبون أبجدياً، من الكشوف المعتمدة</div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <select x-model="sheets.termSheet" data-od-term-sheet aria-label="الفصل أو الفترة" class="se-input">
                        <option value="S1">الفصل الأول (السنة 1 و2)</option>
                        <option value="P1">الفترة الأولى (السنة 3)</option>
                        <option value="P1P2">الفترة الأولى والثانية (السنة 3)</option>
                        <option value="YEAR">الكشف النهائي - الدور الأول (كل السنوات)</option>
                        <option value="YEAR2">الكشف النهائي - الدور الثاني (كل السنوات)</option>
                    </select>
                    <button type="button" data-od-action="print-term-marks" @click="printTermMarks()" :disabled="!sheets.year || !sheets.level || (sheets.branchRequired && !sheets.branch)"
                            class="se-btn se-btn--primary se-btn--sm">طباعة</button>
                </div>
            </div>

            <div>
                <div>
                    <div class="od-row-title">قائمة أرقام الجلوس</div>
                    <div class="se-muted">الأرقام المسجلة للعام والمرحلة كما هي، دون إعادة توليد</div>
                </div>
                <button type="button" data-od-action="print-seat-list" @click="printSeatList()" :disabled="!sheets.year || !sheets.level || (sheets.scope !== 'CENTRAL' && sheets.branchRequired && !sheets.branch)"
                        class="se-btn se-btn--primary se-btn--sm">طباعة قائمة أرقام الجلوس</button>
            </div>

            <div>
                <div>
                    <div class="od-row-title">كشوف رصد الدرجات</div>
                    <div class="se-muted">كشوف الرصد المفتوحة للمرحلة: كشف الرصد، وكشف المناداة للامتحانات، وكشف تفاصيل الأعمال للمدرس</div>
                </div>
                <button type="button" data-od-action="load-mark-sheets" @click="loadMarkSheets()" :disabled="!sheets.year || !sheets.level" class="se-btn se-btn--sm">عرض كشوف الرصد</button>
            </div>
        </div>

        <div x-show="sheets.list.length" class="p-5 border-t" style="border-color: var(--se-line)">
            <div class="se-table-wrap">
                <table class="se-table">
                    <thead>
                        <tr>
                            <th>الكشف</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="m in sheets.list" :key="m.id">
                            <tr>
                                <td x-text="sheetLabel(m)"></td>
                                <td class="text-end whitespace-nowrap">
                                    <div class="inline-flex gap-2">
                                        <button type="button" class="se-btn se-btn--sm" @click="printMarkSheet(m)">كشف الرصد</button>
                                        <button type="button" x-show="isExamSheet(m)" data-od-action="print-roll-call" class="se-btn se-btn--sm" @click="printSheetKind('roll-call', m)">كشف المناداة</button>
                                        <button type="button" x-show="!isExamSheet(m)" data-od-action="print-coursework-detail" class="se-btn se-btn--sm" @click="printSheetKind('coursework-detail', m)">تفاصيل الأعمال</button>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>
        <div x-show="sheets.message" class="se-note se-note--bad m-5" x-text="sheets.message"></div>
    </section>
    @endif

    {{-- TAB: أرشيف الوثائق الصادرة --}}
    @if($odCanArchive)
    <section x-show="activeTab === 'archive'" class="se-panel" data-od-archive>
        <div class="se-panel-head">
            <div>
                <h3>أرشيف الوثائق الصادرة</h3>
                <p class="se-sub">ابحث بالاسم أو رقم القيد أو رقم الوثيقة، ثم اضغط «طباعة». الوثيقة الصادرة لا تُعدَّل ولا تُحذف، وإعادة طباعتها تحتاج إلى سبب.</p>
            </div>
        </div>

        <div class="se-panel-body space-y-4">
            <div x-show="staleCount > 0" class="se-note se-note--warn flex flex-wrap items-center justify-between gap-2" data-od-stale-banner>
                <span><span class="font-semibold" x-text="staleCount"></span> وثيقة سارية تغيّرت نتائجها بعد إصدارها؛ يُنصح بإعادة إصدارها.</span>
                <button type="button" class="se-btn se-btn--sm" @click="filters.stale = !filters.stale; loadArchive(1)" x-text="filters.stale ? 'عرض الكل' : 'عرض هذه الوثائق'"></button>
            </div>

            @if($odUser && $odUser->hasPermission('documents.approve_central'))
            <div class="se-note flex flex-wrap items-center justify-between gap-3" data-od-pending-approval>
                <span>وثائق بانتظار اعتمادك المركزي (كشف سنوات النقل وغيره مما يتطلب اعتماداً مركزياً).</span>
                <button type="button" data-od-action="show-pending" @click="filters.status = 'PENDING_CENTRAL'; filters.stale = false; loadArchive(1)" class="se-btn se-btn--sm">عرض القائمة</button>
            </div>
            @endif

            {{-- Search: one box (serial, name or academic number) and the few lists that matter; the rest under «خيارات أخرى». --}}
            <div class="space-y-3">
                <div class="flex flex-wrap items-end gap-3">
                    <label class="se-field flex-1 min-w-[220px]">
                        <span>بحث</span>
                        <input type="search" x-model="filters.q" @keydown.enter.prevent="loadArchive(1)" data-od-filter-q placeholder="اسم الطالب أو رقم القيد أو رقم الوثيقة" class="se-input">
                    </label>
                    <label class="se-field" x-show="types.length">
                        <span>نوع الوثيقة</span>
                        <select x-model="filters.type" @change="loadArchive(1)" data-od-filter-type class="se-input">
                            <option value="">كل الأنواع</option>
                            <template x-for="t in types" :key="'f' + t.code"><option :value="t.code" x-text="t.name"></option></template>
                        </select>
                    </label>
                    <button type="button" data-od-action="archive-search" @click="loadArchive(1)" :disabled="archiveBusy" class="se-btn se-btn--primary">بحث</button>
                    <button type="button" @click="archiveMore = !archiveMore" class="se-link" style="min-height: 36px" x-text="archiveMore ? 'إخفاء الخيارات' : 'خيارات أخرى'"></button>
                </div>
                <div x-show="archiveMore || filters.status || filters.year || filters.branch" class="flex flex-wrap items-end gap-3">
                    <label class="se-field">
                        <span>الحالة</span>
                        <select x-model="filters.status" @change="loadArchive(1)" class="se-input">
                            <option value="">كل الحالات</option>
                            <option value="VALID">سارية</option>
                            <option value="PENDING_CENTRAL">بانتظار الاعتماد المركزي</option>
                            <option value="REVOKED">ملغاة</option>
                            <option value="REISSUED">أُعيد إصدارها</option>
                        </select>
                    </label>
                    <label class="se-field">
                        <span>العام الدراسي</span>
                        <select x-model="filters.year" @change="loadArchive(1)" data-od-filter-year class="se-input">
                            <option value="">كل الأعوام</option>
                            @foreach($odYears as $y)
                            <option value="{{ $y->id }}">{{ $y->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    @if($odUser && $odUser->hasGlobalAccessScope())
                    <label class="se-field">
                        <span>الفرع</span>
                        <select x-model="filters.branch" @change="loadArchive(1)" data-od-filter-branch class="se-input">
                            <option value="">كل الفروع</option>
                            @foreach($odBranches as $b)
                            <option value="{{ $b->id }}">{{ $b->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    @endif
                    <button type="button" @click="resetArchiveFilters()" :disabled="archiveBusy" class="se-link" style="min-height: 36px">مسح البحث</button>
                </div>
            </div>

            <div x-show="action" class="se-note space-y-3" :class="action && action.kind === 'revoke' ? 'se-note--bad' : ''" data-od-reason-dialog>
                <div class="font-semibold" x-text="action ? ((action.kind === 'revoke' ? 'إلغاء الوثيقة ' : (action.kind === 'reprint' ? 'إعادة طباعة الوثيقة ' : 'إعادة إصدار الوثيقة ')) + action.doc.serial_label + ' (' + (action.doc.student_name || '') + ')') : ''"></div>
                <label class="se-field">
                    <span style="color: inherit" x-text="action && action.kind === 'revoke' ? 'سبب الإلغاء (10 أحرف على الأقل)' : (action && action.kind === 'reprint' ? 'طُبعت هذه الوثيقة من قبل. اكتب سبب إعادة طباعتها (5 أحرف على الأقل)' : 'سبب إعادة الإصدار')"></span>
                    <textarea :value="action ? action.reason : ''" @input="if (action) { action.reason = $event.target.value }" rows="2" class="se-input w-full"></textarea>
                </label>
                <div class="flex gap-2">
                    <button type="button" data-od-action="confirm-reason" @click="confirmAction()" :disabled="archiveBusy" class="se-btn" :class="action && action.kind === 'revoke' ? 'se-btn--danger' : 'se-btn--primary'">تأكيد</button>
                    <button type="button" @click="action = null" class="se-btn">تراجع</button>
                </div>
            </div>
            <div x-show="archiveMessage" class="se-note se-note--bad" data-od-archive-message x-text="archiveMessage"></div>

            {{-- Archive list: student, document, date, and the print button first. --}}
            <div class="flex items-center justify-between se-muted" x-show="archive.length">
                <span x-text="'عدد الوثائق: ' + archiveTotal"></span>
                <span x-show="archiveBusy">جارٍ التحميل…</span>
            </div>
            <div class="se-table-wrap">
                <table class="se-table" data-od-archive-table>
                    <thead>
                        <tr>
                            <th>الطالب</th>
                            <th>الوثيقة</th>
                            <th>تاريخ الإصدار</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="d in archive" :key="d.id">
                            <tr class="align-top">
                                <td>
                                    <div class="font-semibold" x-text="d.student_name"></div>
                                    <div class="se-muted" x-show="d.academic_number" x-text="'رقم القيد: ' + d.academic_number"></div>
                                </td>
                                <td>
                                    <div x-text="d.document_type_name"></div>
                                    <div class="mt-1 flex flex-wrap items-center gap-2">
                                        <span class="se-num se-muted" x-text="d.serial_label"></span>
                                        <span x-show="d.status !== 'VALID'" class="se-tag" :class="statusBadgeClass(d.status)" x-text="statusLabel(d.status)"></span>
                                        <span x-show="d.source_changed_at" class="se-tag se-tag--warn">تغيّرت النتائج بعد الإصدار</span>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap">
                                    <div x-text="dayText(d.issued_at)"></div>
                                    <div class="se-muted" x-text="Number(d.print_count) > 0 ? ('طُبعت ' + d.print_count + (Number(d.print_count) === 1 ? ' مرة' : ' مرات')) : 'لم تُطبع بعد'"></div>
                                </td>
                                <td class="text-end whitespace-nowrap">
                                    <div class="inline-flex flex-wrap justify-end gap-2">
                                        @if($odUser && $odUser->hasPermission('documents.reprint'))
                                        <button type="button" x-show="d.status === 'VALID'" @click="reprint(d)" data-od-action="reprint" class="se-btn se-btn--primary se-btn--sm" x-text="Number(d.print_count) > 0 ? 'إعادة طباعة' : 'طباعة'"></button>
                                        @endif
                                        @if($odUser && $odUser->hasPermission('documents.approve_central'))
                                        <button type="button" x-show="d.status === 'PENDING_CENTRAL'" @click="approve(d)" class="se-btn se-btn--sm">اعتماد مركزي</button>
                                        @endif
                                        @if($odUser && $odUser->hasPermission('documents.reissue'))
                                        <button type="button" x-show="d.status === 'VALID'" @click="askReason(d, 'reissue')" class="se-btn se-btn--sm">إعادة إصدار</button>
                                        @endif
                                        @if($odUser && $odUser->hasPermission('documents.revoke'))
                                        <button type="button" x-show="d.status === 'VALID' || d.status === 'PENDING_CENTRAL'" @click="askReason(d, 'revoke')" class="se-btn se-btn--danger se-btn--sm">إلغاء</button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        </template>
                        <tr x-show="!archive.length && !archiveBusy"><td colspan="4" class="text-center se-muted" style="padding-block: 24px">لا توجد وثائق مطابقة</td></tr>
                    </tbody>
                </table>
            </div>

            <div x-show="archiveLast > 1" class="flex items-center justify-between gap-3" data-od-archive-pager>
                <button type="button" @click="loadArchive(archivePage - 1)" :disabled="archivePage <= 1 || archiveBusy" class="se-btn se-btn--sm">السابق</button>
                <span class="se-muted">صفحة <span x-text="archivePage"></span> من <span x-text="archiveLast"></span></span>
                <button type="button" @click="loadArchive(archivePage + 1)" :disabled="archivePage >= archiveLast || archiveBusy" class="se-btn se-btn--sm">التالي</button>
            </div>
        </div>
    </section>
    @endif

    {{-- TAB: قوالب الوثائق والموقّعون --}}
    @if($odCanTemplates)
    <section x-show="activeTab === 'templates'" class="se-panel" data-od-templates>
        <div class="se-panel-head">
            <div>
                <h3>قوالب الوثائق والموقّعون</h3>
                <p class="se-sub">نصوص الترويسة والعناوين تُعدَّل في مسودة جديدة ثم تُنشر؛ القالب المنشور لا يُعدَّل بل يُسحب عند نشر إصدار أحدث، والوثائق الصادرة سابقاً تحتفظ بقالبها. مسميات الموقّعين وأسماؤهم تُعدَّل من إعدادات الموقّعين.</p>
            </div>
        </div>

        <div class="se-panel-body space-y-5">
            <label class="se-field max-w-md">
                <span>نوع الوثيقة</span>
                <select x-model="tpl.type" @change="loadTemplates()" data-od-tpl-type class="se-input">
                    <option value="">اختر النوع</option>
                    <template x-for="t in tplTypes" :key="t.code"><option :value="t.code" x-text="t.name"></option></template>
                </select>
            </label>

            <div x-show="tpl.list.length" class="se-table-wrap">
                <table class="se-table" data-od-tpl-table>
                    <thead>
                        <tr>
                            <th>الإصدار</th>
                            <th>الحالة</th>
                            <th>العام</th>
                            <th>استُخدم في</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="t in tpl.list" :key="t.id">
                            <tr>
                                <td><span class="se-num" x-text="t.version"></span></td>
                                <td><span class="se-tag" :class="tplStatusBadgeClass(t.status)" x-text="tplStatus(t.status)"></span></td>
                                <td x-text="t.academic_year_id ? 'عام محدد' : 'الافتراضي لكل الأعوام'"></td>
                                <td x-text="t.used_count + ' وثيقة'"></td>
                                <td class="text-end whitespace-nowrap">
                                    <div class="inline-flex gap-2">
                                        <button type="button" class="se-btn se-btn--sm" @click="tplSelect(t)">عرض</button>
                                        <button type="button" x-show="t.status === 'DRAFT'" data-od-action="tpl-publish" @click="tplPublish(t)" class="se-btn se-btn--primary se-btn--sm">نشر</button>
                                        <button type="button" data-od-action="tpl-preview" @click="tplPreview(t)" class="se-btn se-btn--sm">معاينة</button>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div x-show="tpl.type && !tpl.list.length" class="se-muted">لا توجد قوالب لهذا النوع</div>

            <div x-show="tpl.current" class="se-well space-y-5" data-od-tpl-editor>
                <h4 x-text="tpl.current ? ('الإصدار ' + tpl.current.version + ' - ' + tplStatus(tpl.current.status)) : ''"></h4>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="se-field"><span>الدولة</span><input type="text" x-model="tpl.form.gov_line" maxlength="80" class="se-input"></label>
                    <label class="se-field"><span>الوزارة</span><input type="text" x-model="tpl.form.ministry_line" maxlength="120" class="se-input"></label>
                    <label class="se-field"><span>الإدارة</span><input type="text" x-model="tpl.form.department_line" maxlength="120" class="se-input"></label>
                    <label class="se-field"><span>سطر المعهد (يقبل {branch_name} فقط)</span><input type="text" x-model="tpl.form.institute_line_template" maxlength="160" class="se-input"></label>
                    <label class="se-field md:col-span-2"><span>عنوان الوثيقة (المتغيرات: {level} {year_hijri} {year_gregorian} {branch_name} {enrollment_type})</span><input type="text" x-model="tpl.form.title" maxlength="160" class="se-input"></label>
                    <label class="se-field md:col-span-2"><span>نص التذييل</span><input type="text" x-model="tpl.form.footer_text" maxlength="400" class="se-input"></label>
                    <label class="se-field"><span>تسمية الجهة</span>
                        <select x-model="tpl.form.unit_word" class="se-input">
                            <option value="">دون تحديد</option><option value="قسم">قسم</option><option value="وحدة">وحدة</option>
                        </select></label>
                    <label class="se-check self-end"><input type="checkbox" x-model="tpl.form.show_logos" class="rounded w-4 h-4"><span>إظهار الشعارات</span></label>
                </div>

                <div class="space-y-3 pt-4 border-t" style="border-color: var(--se-line)" data-od-tpl-slots>
                    <h4>الموقّعون في هذا القالب (من إعدادات الموقّعين)</h4>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <template x-for="s in (tpl.current ? tpl.current.signatory_slots : [])" :key="s.slot_key">
                            <div class="se-panel p-3 space-y-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-semibold" x-text="s.label || s.title"></span>
                                    <span x-show="s.required && !s.defined" class="se-tag se-tag--bad">يمنع الإصدار حتى تُستكمل البيانات</span>
                                    <span x-show="!s.required || s.defined" class="se-tag se-tag--ok">مكتمل</span>
                                </div>
                                <div class="se-muted" x-text="s.title ? ('المسمى: ' + s.title) : 'المسمى غير معرّف'"></div>
                                <div class="se-muted" x-text="s.name ? ('الاسم: ' + s.name) : 'الاسم غير مُدخل'"></div>
                            </div>
                        </template>
                    </div>
                </div>

                <div>
                    <button type="button" data-od-action="tpl-new-draft" @click="tplNewDraft()" :disabled="tpl.busy" class="se-btn se-btn--primary">حفظ كمسودة جديدة (إصدار جديد)</button>
                </div>
            </div>
            <div x-show="tpl.message" class="se-note se-note--bad" data-od-tpl-message x-text="tpl.message"></div>
        </div>
    </section>
    @endif
</div>
<style>
    /* register rows: a title with its note at the start of the line, the action at the end */
    [data-od-screen] .od-rows > div { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 24px; min-height: 56px; padding: 8px 20px; border-top: 1px solid var(--se-line); }
    [data-od-screen] .od-rows > div:first-child { border-top: 0; }
    [data-od-screen] .se-panel-body + .od-rows > div:first-child { border-top: 1px solid var(--se-line); }
    [data-od-screen] .od-rows > div:hover { background: var(--se-hover); }
    [data-od-screen] .od-row-title { font-size: 14px; font-weight: 500; color: var(--se-ink); }
    [data-od-screen] .od-steps { display: flex; gap: 8px; margin: 0; padding: 0; list-style: none; counter-reset: od-step; font-size: 13px; color: var(--se-ink3); }
    [data-od-screen] .od-steps li { counter-increment: od-step; }
    [data-od-screen] .od-steps li::before { content: counter(od-step) '. '; }
    [data-od-screen] .od-steps li:not(:last-child)::after { content: '←'; margin-inline-start: 8px; color: var(--se-ink3); font-weight: 400; }
    [data-od-screen] .od-steps li.is-on { color: var(--se-ink); font-weight: 600; }
    [data-od-screen] .od-steps li.is-done { color: var(--se-ok); }
</style>
