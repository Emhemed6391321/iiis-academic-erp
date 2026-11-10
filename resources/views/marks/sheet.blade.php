<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>رصد الدرجات - كشف رقم {{ $sheetId }}</title>
    <style>
        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        body { font-family: Cairo, Tahoma, Arial, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; line-height: 1.6; }
        .page { max-width: 1100px; margin: 0 auto; padding: 16px; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0; color: #14268d; }
        .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 6px 16px; font-size: 14px; }
        .meta b { color: #475569; font-weight: 600; }
        .badge { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; border: 1px solid #94a3b8; background: #f8fafc; }
        .badge.ok { border-color: #16a34a; background: #f0fdf4; color: #166534; }
        .badge.warn { border-color: #d97706; background: #fffbeb; color: #92400e; }
        .badge.bad { border-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .msg { padding: 8px 12px; border-radius: 8px; margin-bottom: 10px; font-size: 14px; }
        .msg.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .msg.info { background: #eff6ff; border: 1px solid #93c5fd; color: #1e3a8a; }
        .msg.okm { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
        .wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: right; font-size: 14px; vertical-align: middle; }
        th { background: #e2e8f0; position: sticky; top: 0; }
        td.num { text-align: center; white-space: nowrap; }
        input.val { width: 90px; padding: 5px 6px; font-size: 15px; border: 1px solid #94a3b8; border-radius: 6px; text-align: center; direction: ltr; }
        input.val:disabled, select:disabled { background: #f1f5f9; color: #64748b; }
        select { padding: 5px; border: 1px solid #94a3b8; border-radius: 6px; font-size: 14px; background: #fff; }
        tr.dirty td { background: #fffbeb; }
        tr.conflict td { background: #fee2e2; }
        tr.excluded td { color: #94a3b8; }
        .cellmsg { font-size: 12px; color: #b91c1c; display: block; }
        button.btn { padding: 7px 16px; border-radius: 8px; border: 1px solid #14268d; background: #14268d; color: #fff; font-size: 14px; cursor: pointer; }
        button.btn.sec { background: #fff; color: #14268d; }
        button.btn:disabled { opacity: .5; cursor: not-allowed; }
        .small { font-size: 12px; color: #64748b; }
        /* US3: locked cells, approval bar and the approve / missing-students dialog */
        tr.locked td { background: #f8fafc; }
        a.btn { display: inline-block; text-decoration: none; padding: 7px 16px; border-radius: 8px; border: 1px solid #14268d; background: #fff; color: #14268d; font-size: 14px; }
        button.btn.approve { background: #166534; border-color: #166534; }
        .overlay { position: fixed; inset: 0; background: rgba(15, 23, 42, .55); display: flex; align-items: center; justify-content: center; z-index: 50; padding: 12px; }
        .dialog { background: #fff; border-radius: 12px; max-width: 520px; width: 100%; max-height: 85vh; overflow: auto; padding: 16px 18px; }
        .dialog h2 { margin: 0 0 8px; font-size: 18px; color: #14268d; }
        .dialog ol { margin: 8px 0; padding-inline-start: 22px; }
        .dialog .actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px; }
    </style>
    @include('partials.service-page')
</head>
<body>
{{-- US8 BEGIN --}}
@php
    $canAuditView = (bool) (auth()->user()?->hasPermission('marks.audit_view'));
@endphp
{{-- US8 END --}}
<div class="page" x-data="marksSheetPage({{ (int) $sheetId }})" x-init="load().then(() => autoSyncRoster())">
    <div class="bar">
        <h1>رصد الدرجات</h1>
        <div>
            <a href="/" class="small">العودة إلى لوحة التحكم</a>
        </div>
    </div>

    <noscript><div class="msg err">يلزم تفعيل جافاسكربت لاستخدام شاشة الرصد.</div></noscript>

    <div class="msg info" x-show="loading">جارٍ تحميل الكشف...</div>
    <div class="msg err" x-show="errorMessage" x-text="errorMessage"></div>
    <div class="msg okm" x-show="notice" x-text="notice"></div>

    <div class="card" id="sheet-header">
        <div class="meta">
            <div><b>المقرر:</b> <span x-text="sheet.subject_name || '...'"></span></div>
            <div><b>المرحلة:</b> <span x-text="sheet.level_name || '...'"></span></div>
            <div><b>فترة الرصد:</b> <span x-text="periodLabel()"></span></div>
            <div><b>نوع الدرجة:</b> <span x-text="componentLabel()"></span></div>
            <div><b>الدور:</b> <span x-text="roundLabel()"></span></div>
            <div><b>حالة الكشف:</b> <span class="badge" :class="statusClass()" x-text="statusLabel()"></span></div>
            <div><b>الاعتماد المركزي:</b> <span x-text="sheet.requires_central ? 'مطلوب' : 'غير مطلوب'"></span></div>
            <div><b>فترة الرصد مفتوحة:</b> <span class="badge" :class="period.open ? 'ok' : 'bad'" x-text="period.open ? 'نعم' : 'لا'"></span></div>
            <div><b>المُنجَز:</b> <span x-text="progress.filled_required + ' من ' + progress.required"></span></div>
        </div>
        <div class="msg warn" style="margin-top:8px" x-show="sheet.locked">الكشف معتمد ومقفل؛ لتعديل درجة بعينها قدّم طلب فك اعتماد.</div>
    </div>

    {{-- US7 BEGIN: assessment-period banner and countdown --}}
    <div id="period-banner" class="msg" :class="period.open ? 'okm' : 'err'" x-show="sheet.id" x-cloak>
        <template x-if="period.open">
            <span>فترة الرصد مفتوحة<span x-show="windowClosesAt"> وتنتهي في <b x-text="windowClosesText()"></b> (متبقٍ: <b x-text="countdownText()"></b>)</span>.</span>
        </template>
        <template x-if="!period.open">
            <span><b x-text="periodClosedText()"></b> لا يمكن إدخال الدرجات أو اعتماد الكشف حتى تُفتح الفترة من جديد.</span>
        </template>
    </div>
    {{-- US7 END --}}

    {{-- US2 BEGIN: entry-mode switcher (by subject = this page, by student, by group) and roster sync --}}
    <div class="card" id="mode-switcher">
        <div class="bar" style="margin-bottom:0">
            <div class="small">
                <b>نمط الرصد:</b>
                <span class="badge ok">بالمقرر (هذا الكشف)</span>
                <label>بالمجموعة:
                    <select id="group-select" x-model="group" @change="load()">
                        <option value="">كل الطلبة</option>
                        <template x-for="g in groups" :key="g.id">
                            <option :value="g.id" x-text="g.name"></option>
                        </template>
                    </select>
                </label>
                <label>بالطالب:
                    <select x-model="studentJump" @change="openStudent()">
                        <option value="">اختر طالباً للرصد بكل مقرراته</option>
                        <template x-for="c in cells" :key="c.mark_id">
                            <option :value="c.enrollment_id" x-text="c.student_name"></option>
                        </template>
                    </select>
                </label>
            </div>
            <div>
                <button type="button" class="btn sec" @click="syncRoster()" :disabled="saving || syncing || sheet.locked">مزامنة قائمة الطلبة</button>
            </div>
        </div>
    </div>
    {{-- US2 END --}}
    {{-- US3: review print and branch final approval --}}
    <div class="card" id="approval-bar">
        <div class="bar" style="margin-bottom:0">
            <div class="small">قبل الاعتماد اطبع كشف المراجعة وراجعه مع أوراق الإجابة. بعد الاعتماد يُقفل الكشف كاملاً.</div>
            <div>
                <a class="btn" :href="'/marks/sheets/' + id + '/review-print'" target="_blank" rel="noopener">طباعة كشف المراجعة</a>
                <button type="button" class="btn approve" x-show="sheet.can_approve" @click="askApprove()" :disabled="saving || approving">اعتماد نهائي</button>
                {{-- US5 BEGIN --}}
                <a class="btn" href="/marks/unlock-requests" target="_blank" rel="noopener">طلبات فك الاعتماد</a>
                <button type="button" class="btn approve" x-show="canReapprove" @click="askReapprove()" :disabled="saving || approving">إعادة الاعتماد</button>
                {{-- US5 END --}}
                {{-- US8 BEGIN --}}
                @if($canAuditView ?? false)
                <button type="button" class="btn sec" @click="openHistory(null)">سجل الكشف</button>
                @endif
                {{-- US8 END --}}
            </div>
        </div>
    </div>

    <div class="card">
        <div class="bar">
            <div class="small">
                <span x-show="dirtyCount() > 0" x-text="'تعديلات لم تُحفظ: ' + dirtyCount()"></span>
                <span x-show="dirtyCount() === 0 && savedAt" x-text="'آخر حفظ: ' + savedAt"></span>
            </div>
            <div>
                <button type="button" class="btn sec" @click="load()" :disabled="saving">تحديث</button>
                <button type="button" class="btn" @click="save()" :disabled="saving || dirtyCount() === 0" x-text="saving ? 'جارٍ الحفظ...' : 'حفظ الآن'"></button>
            </div>
        </div>

        <div class="wrap">
            <table id="marks-grid">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>الطالب</th>
                        <th>الرقم الأكاديمي</th>
                        <th>الحالة</th>
                        <th>الدرجة</th>
                        <th>الحد الأعلى</th>
                        <th>المجموع المحسوب</th>
                        <th>النتيجة</th>
                        {{-- US5 BEGIN --}}
                        <th>فك الاعتماد</th>
                        {{-- US5 END --}}
                        {{-- US8 BEGIN --}}
                        @if($canAuditView ?? false)<th>السجل</th>@endif
                        {{-- US8 END --}}
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(cell, idx) in cells" :key="cell.mark_id">
                        <tr :class="{ dirty: cell.dirty, conflict: cell.conflict, excluded: cell.roster_state !== 'ACTIVE', locked: sheet.locked && !cell.editable }">
                            <td class="num" x-text="idx + 1"></td>
                            <td>
                                <span x-text="cell.student_name || '-'"></span>
                                <span class="badge" x-show="!cell.is_required">غير مطلوب</span>
                                <span class="badge warn" x-show="cell.roster_state !== 'ACTIVE'">خارج الكشف</span>
                                <span class="badge" x-show="sheet.locked && !cell.editable && cell.roster_state === 'ACTIVE'">مقفلة</span>
                                <span class="badge ok" x-show="sheet.locked && cell.editable">مفتوحة بطلب فك اعتماد</span>
                                <span class="cellmsg" x-show="cell.message" x-text="cell.message"></span>
                            </td>
                            <td class="num" x-text="cell.academic_number || '-'"></td>
                            <td>
                                <select x-model="cell.status" :disabled="!cell.editable" @change="onStatus(cell)">
                                    <option value="VALUE">درجة</option>
                                    <option value="EMPTY">فارغة</option>
                                    <option value="ABSENT_EXCUSED">غائب بعذر</option>
                                    <option value="ABSENT_UNEXCUSED">غائب بدون عذر</option>
                                    <option value="CHEATING">غش</option>
                                </select>
                            </td>
                            <td class="num">
                                <input class="val" type="text" inputmode="decimal" autocomplete="off"
                                       x-model="cell.input" :disabled="!cell.editable || cell.status !== 'VALUE'"
                                       @input="onInput(cell)" @keydown.enter.prevent="save()">
                            </td>
                            <td class="num" x-text="cell.max_value === null ? '-' : cell.max_value"></td>
                            <td class="num" x-text="derivedTotal(cell)"></td>
                            <td class="num" x-text="derivedResult(cell)"></td>
                            {{-- US5 BEGIN: single-cell unlock request action and state --}}
                            <td class="num">
                                <button type="button" class="btn sec" x-show="cell.can_request_unlock" @click="askUnlock(cell)">طلب فك اعتماد</button>
                                <span class="badge warn" x-show="cell.unlock && cell.unlock.status === 'PENDING'" x-text="'طلب قيد الانتظار ' + (cell.unlock ? cell.unlock.number : '')"></span>
                                <span class="badge ok" x-show="cell.unlock && cell.unlock.status === 'APPROVED'" x-text="cell.unlock && cell.unlock.changed ? 'عُدِّلت' : 'بانتظار التعديل'"></span>
                            </td>
                            {{-- US5 END --}}
                            {{-- US8 BEGIN --}}
                            @if($canAuditView ?? false)
                            <td class="num"><button type="button" class="btn sec" @click="openHistory(cell)">سجل الخانة</button></td>
                            @endif
                            {{-- US8 END --}}
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="small" style="margin-top:6px" x-show="!loading && cells.length === 0">لا يوجد طلاب مقيّدون في هذا الكشف.</div>
        <div class="small" style="margin-top:8px">المجموع والنتيجة تُحسبان تلقائياً من القواعد المعتمدة ولا تُدخلان يدوياً. يُحفظ التعديل تلقائياً بعد توقفك عن الكتابة لحظة.</div>
    </div>

    {{-- US3: confirm approval --}}
    <div class="overlay" id="approve-dialog" x-cloak x-show="dialog === 'confirm'">
        <div class="dialog">
            <h2>اعتماد الكشف نهائياً</h2>
            <p>سيُقفل الكشف بعد الاعتماد ولا يُعدَّل أي رقم فيه إلا بطلب فك اعتماد فردي يوافق عليه مدير مكتب الدراسة والامتحانات. هل راجعت الدرجات مع أوراق الإجابة؟</p>
            <div class="msg err" x-show="approveError" x-text="approveError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="approving">إلغاء</button>
                <button type="button" class="btn approve" @click="approve()" :disabled="approving" x-text="approving ? 'جارٍ الاعتماد...' : 'نعم، اعتماد نهائي'"></button>
            </div>
        </div>
    </div>

    {{-- US3: students still without a mark --}}
    <div class="overlay" id="missing-dialog" x-cloak x-show="dialog === 'missing'">
        <div class="dialog">
            <h2>الطلاب الذين لم تُرصد درجاتهم</h2>
            <p>لا يمكن اعتماد الكشف قبل أن يكون لكل طالب درجة أو حالة (غائب أو غش). أدخل ما يلزم لهؤلاء الطلاب ثم أعد الاعتماد.</p>
            <ol>
                <template x-for="m in missing" :key="m.enrollment_id">
                    <li x-text="m.name || ('طالب رقم ' + m.enrollment_id)"></li>
                </template>
            </ol>
            <div class="actions">
                <button type="button" class="btn" @click="closeDialog()">حسناً، سأكمل الإدخال</button>
            </div>
        </div>
    </div>

    {{-- US5 BEGIN: single-cell unlock request dialog and the re-approval dialog --}}
    <div class="overlay" id="unlock-dialog" x-cloak x-show="dialog === 'unlock'">
        <div class="dialog">
            <h2>طلب فك اعتماد درجة</h2>
            <p>الطالب: <b x-text="unlockCell.student_name"></b> — الدرجة الحالية: <b x-text="unlockCurrent()"></b>. يفتح قبول الطلب هذه الخانة وحدها، ولا يوافق عليه إلا مدير مكتب الدراسة والامتحانات.</p>
            <label class="small" for="unlock-kind">الدرجة المطلوبة</label>
            <select id="unlock-kind" x-model="unlockForm.status">
                <option value="VALUE">درجة</option>
                <option value="ABSENT_EXCUSED">غائب بعذر</option>
                <option value="ABSENT_UNEXCUSED">غائب بدون عذر</option>
                <option value="CHEATING">غش</option>
            </select>
            <input class="val" type="text" inputmode="decimal" autocomplete="off" x-model="unlockForm.value" x-show="unlockForm.status === 'VALUE'" placeholder="الدرجة">
            <div style="margin-top:8px">
                <label class="small" for="unlock-reason">سبب طلب فك الاعتماد</label>
                <textarea id="unlock-reason" x-model="unlockForm.reason" maxlength="1000" style="width:100%;min-height:80px" placeholder="مثال: خطأ في نقل الدرجة من ورقة الإجابة"></textarea>
            </div>
            <div class="msg err" x-show="unlockError" x-text="unlockError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="unlockBusy">إلغاء</button>
                <button type="button" class="btn" @click="sendUnlock()" :disabled="unlockBusy || unlockForm.reason.trim().length < 5" x-text="unlockBusy ? 'جارٍ الإرسال...' : 'إرسال الطلب'"></button>
            </div>
        </div>
    </div>

    <div class="overlay" id="reapprove-dialog" x-cloak x-show="dialog === 'reapprove'">
        <div class="dialog">
            <h2>إعادة الاعتماد</h2>
            <p>ستُقفل الخانات المفتوحة التالية من جديد<span x-show="sheet.requires_central"> ويعود الكشف إلى قائمة الاعتماد المركزي</span>. الخانة التي لم تُعدَّل يلزم تأكيد أن درجتها صحيحة كما هي.</p>
            <ol>
                <template x-for="c in openCells()" :key="c.mark_id">
                    <li>
                        <span x-text="c.student_name"></span>
                        <span class="small" x-text="'(' + (c.unlock ? c.unlock.number : '') + ')'"></span>
                        <button type="button" class="btn sec" x-show="!(c.unlock && c.unlock.changed)" @click="toggleConfirm(c.mark_id)" x-text="isConfirmed(c.mark_id) ? 'تم التأكيد: الدرجة صحيحة كما هي' : 'أؤكد أن الدرجة صحيحة كما هي'"></button>
                        <span class="badge ok" x-show="c.unlock && c.unlock.changed">عُدِّلت</span>
                    </li>
                </template>
            </ol>
            <div class="msg err" x-show="reapproveError" x-text="reapproveError"></div>
            <div class="actions">
                <button type="button" class="btn sec" @click="closeDialog()" :disabled="approving">إلغاء</button>
                <button type="button" class="btn approve" @click="reapprove()" :disabled="approving" x-text="approving ? 'جارٍ إعادة الاعتماد...' : 'تأكيد إعادة الاعتماد'"></button>
            </div>
        </div>
    </div>
    {{-- US5 END --}}

    {{-- US8 BEGIN: history drawer (only rendered for holders of marks.audit_view; the server enforces it again) --}}
    @if($canAuditView ?? false)
    <div class="overlay" id="history-drawer" x-cloak x-show="dialog === 'history'">
        <div class="dialog" style="max-width:720px">
            <h2 x-text="histTitle"></h2>
            <div class="msg info" x-show="histBusy">جارٍ تحميل السجل...</div>
            <div class="msg err" x-show="histError" x-text="histError"></div>
            <div class="small" x-show="!histBusy && !histError && histEntries.length === 0">لا توجد أحداث مسجلة بعد.</div>
            <ol style="list-style:none;padding:0;margin:0">
                <template x-for="e in histEntries" :key="e.id">
                    <li style="border-bottom:1px solid #e2e8f0;padding:8px 0">
                        <div><b x-text="e.event_label"></b> <span class="small" x-text="e.at"></span></div>
                        <div class="small" x-text="'بواسطة: ' + (e.actor && e.actor.name ? e.actor.name : '-') + (e.student_name ? ' — الطالب: ' + e.student_name : '')"></div>
                        <div class="small" x-show="histChange(e)" x-text="histChange(e)"></div>
                        <div class="small" x-show="e.approver && e.approver.name" x-text="'المعتمِد: ' + (e.approver ? e.approver.name : '')"></div>
                        <div class="small" x-show="e.request_no" x-text="'رقم الطلب: ' + e.request_no"></div>
                        <div class="small" x-show="e.reason" x-text="'السبب: ' + e.reason"></div>
                    </li>
                </template>
            </ol>
            <div class="actions">
                <button type="button" class="btn sec" @click="dialog = ''">إغلاق</button>
            </div>
        </div>
    </div>
    @endif
    {{-- US8 END --}}
</div>

<script>
function marksSheetPage(sheetId) {
    const PERIODS = {
        S1_COURSEWORK: 'أعمال الفصل الأول', S1_EXAM: 'امتحان الفصل الأول', S2_COURSEWORK: 'أعمال الفصل الثاني', S2_EXAM: 'امتحان الفصل الثاني',
        P1_COURSEWORK: 'الفترة الأولى', P2_COURSEWORK: 'الفترة الثانية', DIPLOMA_FINAL: 'امتحان الدبلوم', SECOND_ROUND: 'الدور الثاني',
        SECOND_ROUND_DIPLOMA: 'الدور الثاني للدبلوم'
    };
    const COMPONENTS = { COURSEWORK: 'أعمال السنة', EXAM: 'امتحان', PERIOD: 'درجة الفترة', DIPLOMA_EXAM: 'امتحان الدبلوم' };
    const ROUNDS = { FIRST: 'الدور الأول', SECOND: 'الدور الثاني', SPECIAL: 'امتحان خاص', SUPPLEMENTARY: 'امتحان تكميلي' };
    const STATUSES = { draft: 'مسودة', branch_approved: 'معتمد من الفرع', central_approved: 'معتمد مركزياً', returned: 'معاد للفرع' };
    const RESULTS = { PASS: 'ناجح', FAIL: 'راسب', ABSENT: 'غائب', EXEMPT: 'معفى', CHEATING: 'غش', INCOMPLETE: 'غير مكتمل' };
    const HEADERS = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

    return {
        id: sheetId,
        loading: false,
        saving: false,
        errorMessage: '',
        notice: '',
        savedAt: '',
        sheet: {},
        period: { open: true },
        windowClosesAt: null, // US7
        nowTick: Date.now(),  // US7: refreshed by a timer so the countdown moves
        tickTimer: null,      // US7
        progress: { required: 0, filled_required: 0 },
        group: '',          // US2: department filter (group mode)
        groups: [],         // US2
        studentJump: '',    // US2: by-student mode
        syncing: false,     // US2
        canEnter: false,
        autoSynced: false,  // M-3: the automatic roster sync runs once per page open
        cells: [],
        timer: null,
        // US3 approval state
        dialog: '',
        approving: false,
        approveError: '',
        missing: [],
        // US5 BEGIN
        canReapprove: false,
        unlockCell: {},
        unlockForm: { status: 'VALUE', value: '', reason: '' },
        unlockError: '',
        unlockBusy: false,
        confirmedMarks: [],
        reapproveError: '',
        // US5 END
        // US8 BEGIN
        histTitle: '',
        histEntries: [],
        histBusy: false,
        histError: '',
        // US8 END

        // US7 BEGIN: period banner helpers
        windowClosesText() { return this.windowClosesAt ? new Date(this.windowClosesAt).toLocaleString('ar-LY') : ''; },
        countdownText() {
            if (!this.windowClosesAt) { return ''; }
            const ms = new Date(this.windowClosesAt).getTime() - this.nowTick;
            if (ms <= 0) { return 'انتهت'; }
            const mins = Math.floor(ms / 60000);
            const d = Math.floor(mins / 1440), h = Math.floor((mins % 1440) / 60), m = mins % 60;
            return (d ? d + ' يوم ' : '') + (h || d ? h + ' ساعة ' : '') + m + ' دقيقة';
        },
        periodClosedText() {
            const when = this.windowClosesText();
            switch (this.period.reason_code) {
                case 'NOT_STARTED': return 'فترة الرصد لم تبدأ بعد' + (when ? ' (تبدأ في ' + when + ').' : '.');
                case 'NOT_CONFIGURED': case 'DISABLED': return 'فترة الرصد غير مفتوحة لهذا العام.';
                case 'LEVEL_NOT_IN_SCOPE': return 'فترة الرصد لا تشمل هذه المرحلة الدراسية.';
                default: return 'فترة الرصد مغلقة' + (when ? ' (انتهت في ' + when + ').' : '.');
            }
        },
        // US7 END
        periodLabel() { return PERIODS[this.sheet.period_key] || '...'; },
        componentLabel() { return COMPONENTS[this.sheet.component] || '...'; },
        roundLabel() { return ROUNDS[this.sheet.round] || '...'; },
        statusLabel() { return STATUSES[this.sheet.status] || '...'; },
        statusClass() { return this.sheet.status === 'draft' ? 'warn' : (this.sheet.status === 'returned' ? 'bad' : 'ok'); },
        dirtyCount() { return this.cells.filter(c => c.dirty).length; },
        derivedTotal(cell) {
            return cell.derived && cell.derived.subject_total !== null && cell.derived.subject_total !== undefined ? cell.derived.subject_total : '-';
        },
        derivedResult(cell) { return cell.derived ? (RESULTS[cell.derived.result] || '-') : '-'; },

        decorate(c) {
            return Object.assign({}, c, {
                input: c.value === null || c.value === undefined ? '' : String(c.value),
                dirty: false, conflict: false, message: ''
            });
        },

        async load() {
            this.loading = true;
            this.errorMessage = '';
            try {
                const q = this.group ? '?group=' + encodeURIComponent(this.group) : ''; // US2
                const res = await fetch(`/api/v1/marks/sheets/${this.id}${q}`, { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.errorMessage = this.explain(res.status, body); return; }
                this.groups = body.data.groups || []; // US2
                this.sheet = body.data.sheet;
                this.period = body.data.period;
                this.windowClosesAt = body.data.window_closes_at || null; // US7
                if (!this.tickTimer) { this.tickTimer = setInterval(() => { this.nowTick = Date.now(); }, 30000); } // US7
                this.progress = body.data.progress;
                this.canEnter = !!body.data.can_enter;
                this.canReapprove = !!body.data.can_reapprove; // US5
                this.cells = body.data.cells.map(c => this.decorate(c));
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. تحقق من الشبكة ثم أعد المحاولة.';
            } finally {
                this.loading = false;
            }
        },

        // M-3 BEGIN: opening an editable sheet pulls late enrollments in silently; GET stays read-only, so the client asks for the sync
        async autoSyncRoster() {
            if (this.autoSynced) { return; }
            this.autoSynced = true;
            const editable = this.canEnter && ['draft', 'returned'].includes(this.sheet.status) && !this.sheet.locked && this.period && this.period.open;
            if (!editable || this.syncing || this.saving) { return; }
            this.syncing = true;
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/sync-roster`, { method: 'POST', headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.notice = 'تعذّرت المزامنة التلقائية لقائمة الطلبة؛ يمكنك استخدام زر المزامنة يدوياً.'; return; }
                const d = body.data || {};
                const changed = (d.added || 0) + (d.excluded || 0) + (d.reactivated || 0);
                if (changed > 0) {
                    const parts = [];
                    if (d.added) { parts.push('تمت إضافة ' + d.added + ' طالباً متأخراً إلى الكشف'); }
                    if (d.excluded) { parts.push('استُبعد ' + d.excluded + ' طالباً'); }
                    if (d.reactivated) { parts.push('أُعيد ' + d.reactivated + ' طالباً'); }
                    await this.load();
                    this.notice = parts.join('، ') + '.';
                }
            } catch (e) {
                this.notice = 'تعذّرت المزامنة التلقائية لقائمة الطلبة؛ يمكنك استخدام زر المزامنة يدوياً.';
            } finally {
                this.syncing = false;
            }
        },
        // M-3 END

        // US2 BEGIN
        openStudent() {
            if (this.studentJump) { window.location.href = '/marks/by-student/' + encodeURIComponent(this.studentJump); }
        },
        async syncRoster() {
            if (this.syncing || this.saving) { return; }
            this.syncing = true;
            this.errorMessage = '';
            this.notice = '';
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/sync-roster`, { method: 'POST', headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.errorMessage = this.explain(res.status, body); return; }
                const d = body.data || {};
                this.notice = 'المزامنة: أُضيف ' + (d.added || 0) + '، واستُبعد ' + (d.excluded || 0) + '، وأُعيد ' + (d.reactivated || 0) + '.';
                await this.load();
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. تحقق من الشبكة ثم أعد المحاولة.';
            } finally {
                this.syncing = false;
            }
        },
        // US2 END

        onInput(cell) {
            cell.dirty = true; cell.conflict = false; cell.message = '';
            this.schedule();
        },
        onStatus(cell) {
            if (cell.status !== 'VALUE') { cell.input = ''; }
            this.onInput(cell);
        },
        schedule() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.save(), 1500);
        },

        payloadFor(cell) {
            const out = { mark_id: cell.mark_id, status: cell.status, expected_version: cell.version };
            if (cell.status === 'VALUE') { out.value = String(cell.input).trim().replace(',', '.'); }
            return out;
        },

        async save() {
            clearTimeout(this.timer);
            const dirty = this.cells.filter(c => c.dirty && c.editable);
            if (this.saving || dirty.length === 0) { return; }
            this.saving = true;
            this.errorMessage = '';
            this.notice = '';
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/marks`, {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({ batch_uuid: this.uuid(), cells: dirty.map(c => this.payloadFor(c)) })
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    const versions = {};
                    body.data.cells.forEach(c => { versions[c.mark_id] = c.version; });
                    dirty.forEach(c => { c.version = versions[c.mark_id] || c.version; c.dirty = false; c.message = ''; });
                    this.savedAt = new Date().toLocaleTimeString('ar-LY');
                    this.notice = 'تم حفظ الدرجات.';
                    await this.refreshDerived();
                } else if (res.status === 409) {
                    this.applyConflicts(body);
                } else if (res.status === 422 && body.errors && body.errors.cells) {
                    body.errors.cells.forEach(e => {
                        const cell = this.cells.find(c => c.mark_id === e.mark_id);
                        if (cell) { cell.message = e.message; }
                    });
                    this.errorMessage = body.message || 'تعذّر الحفظ، راجع الخانات المعلَّمة.';
                } else if (res.status === 503) {
                    this.errorMessage = body.message || 'النظام مشغول حالياً. ستُعاد محاولة الحفظ بعد لحظات.';
                    this.timer = setTimeout(() => this.save(), 3000);
                } else {
                    this.errorMessage = this.explain(res.status, body);
                }
            } catch (e) {
                this.errorMessage = 'تعذّر الاتصال بالخادم. تعديلاتك ما زالت على الشاشة وسيُعاد الحفظ عند عودة الاتصال.';
                this.timer = setTimeout(() => this.save(), 5000);
            } finally {
                this.saving = false;
            }
        },

        applyConflicts(body) {
            const list = (body.errors && body.errors.conflicts) || [];
            list.forEach(s => {
                const cell = this.cells.find(c => c.mark_id === s.mark_id);
                if (!cell) { return; }
                cell.version = s.server_version;
                cell.status = s.server_status;
                cell.value = s.server_value;
                cell.input = s.server_value === null || s.server_value === undefined ? '' : String(s.server_value);
                cell.dirty = false;
                cell.conflict = true;
                const who = s.updated_by && s.updated_by.name ? ' (بواسطة ' + s.updated_by.name + ')' : '';
                cell.message = 'عدّلها مستخدم آخر' + who + '. القيمة الحالية ظاهرة الآن، أعد إدخال تعديلك إن لزم.';
            });
            this.errorMessage = 'لم يُحفظ شيء: عُدّلت بعض الخانات من مستخدم آخر. الخانات المعلَّمة بالأحمر حُدّثت بقيمها الحالية.';
        },

        async refreshDerived() {
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}`, { headers: HEADERS, credentials: 'same-origin' });
                if (!res.ok) { return; }
                const body = await res.json();
                this.progress = body.data.progress;
                body.data.cells.forEach(fresh => {
                    const cell = this.cells.find(c => c.mark_id === fresh.mark_id);
                    if (cell) { cell.derived = fresh.derived; }
                });
            } catch (e) { /* the derived preview is a convenience; the save already succeeded */ }
        },

        explain(status, body) {
            if (status === 423) { return body.message || 'هذه الوحدة أو هذا الكشف مغلق حالياً.'; }
            if (status === 403) { return 'ليست لديك صلاحية لهذا الإجراء.'; }
            if (status === 404) { return 'الكشف غير موجود أو لا يتبع فرعك.'; }
            if (status === 401) { return 'انتهت الجلسة، سجّل الدخول من جديد.'; }
            return body.message || 'حدث خطأ غير متوقع، أعد المحاولة.';
        },

        // ---- US3: branch final approval ----
        closeDialog() { this.dialog = ''; this.approveError = ''; },

        async askApprove() {
            this.notice = '';
            this.errorMessage = '';
            await this.save(); // unsaved edits are saved first so the approval sees them
            if (this.dirtyCount() > 0) { return; }
            await this.load();
            this.dialog = 'confirm';
        },

        async approve() {
            this.approving = true;
            this.approveError = '';
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/approve-branch`, {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({ version: this.sheet.version })
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.dialog = '';
                    this.notice = body.message || 'تم اعتماد الكشف.';
                    await this.load();
                } else if (res.status === 422 && body.code === 'incomplete_sheet') {
                    this.missing = (body.errors && body.errors.missing) || [];
                    this.dialog = 'missing';
                } else if (res.status === 409) {
                    this.approveError = body.message || 'تغيّر الكشف بعد تحميلك له. حدّث الصفحة ثم أعد المحاولة.';
                    await this.load();
                } else {
                    this.approveError = this.explain(res.status, body);
                }
            } catch (e) {
                this.approveError = 'تعذّر الاتصال بالخادم. لم يُعتمد الكشف، أعد المحاولة.';
            } finally {
                this.approving = false;
            }
        },

        // US5 BEGIN: single-cell unlock request and re-approval
        unlockCurrent() {
            const c = this.unlockCell;
            if (c.status && c.status !== 'VALUE') { return ({ EMPTY: 'فارغة', ABSENT_EXCUSED: 'غائب بعذر', ABSENT_UNEXCUSED: 'غائب بدون عذر', CHEATING: 'غش' })[c.status] || '-'; }
            return c.value === null || c.value === undefined ? '-' : c.value;
        },
        askUnlock(cell) {
            this.notice = '';
            this.errorMessage = '';
            this.unlockCell = cell;
            this.unlockForm = { status: 'VALUE', value: '', reason: '' };
            this.unlockError = '';
            this.dialog = 'unlock';
        },
        async sendUnlock() {
            this.unlockBusy = true;
            this.unlockError = '';
            const payload = { mark_id: this.unlockCell.mark_id, reason: this.unlockForm.reason.trim() };
            if (this.unlockForm.status === 'VALUE') {
                payload.requested_value = String(this.unlockForm.value).trim().replace(',', '.');
            } else {
                payload.requested_status = this.unlockForm.status;
            }
            try {
                const res = await fetch('/api/v1/marks/unlock-requests', { method: 'POST', headers: HEADERS, credentials: 'same-origin', body: JSON.stringify(payload) });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.dialog = '';
                    this.notice = body.message || 'أُرسل طلب فك الاعتماد.';
                    await this.load();
                } else {
                    this.unlockError = this.explain(res.status, body);
                }
            } catch (e) {
                this.unlockError = 'تعذّر الاتصال بالخادم. لم يُرسل الطلب، أعد المحاولة.';
            } finally {
                this.unlockBusy = false;
            }
        },
        isConfirmed(id) { return this.confirmedMarks.includes(id); },
        toggleConfirm(id) {
            this.confirmedMarks = this.isConfirmed(id) ? this.confirmedMarks.filter(x => x !== id) : this.confirmedMarks.concat([id]);
        },
        openCells() { return this.cells.filter(c => c.editable && c.unlock && c.unlock.status === 'APPROVED'); },
        askReapprove() {
            this.notice = '';
            this.errorMessage = '';
            this.confirmedMarks = [];
            this.reapproveError = '';
            this.dialog = 'reapprove';
        },
        async reapprove() {
            this.approving = true;
            this.reapproveError = '';
            try {
                const res = await fetch(`/api/v1/marks/sheets/${this.id}/reapprove`, {
                    method: 'POST', headers: HEADERS, credentials: 'same-origin',
                    body: JSON.stringify({ version: this.sheet.version, confirm_unchanged_marks: this.confirmedMarks.map(Number) })
                });
                const body = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.dialog = '';
                    this.notice = body.message || 'أُعيد قفل الخانة.';
                    await this.load();
                } else if (res.status === 409) {
                    this.reapproveError = body.message || 'تغيّر الكشف بعد تحميلك له. حدّث الصفحة ثم أعد المحاولة.';
                    await this.load();
                } else {
                    this.reapproveError = this.explain(res.status, body);
                }
            } catch (e) {
                this.reapproveError = 'تعذّر الاتصال بالخادم. لم تُنفَّذ إعادة الاعتماد، أعد المحاولة.';
            } finally {
                this.approving = false;
            }
        },
        // US5 END

        // US8 BEGIN: who changed what and when, from the protected audit ledger (GET /api/v1/marks/audit)
        async openHistory(cell) {
            this.dialog = 'history';
            this.histBusy = true;
            this.histError = '';
            this.histEntries = [];
            this.histTitle = cell ? 'سجل خانة: ' + (cell.student_name || '') : 'سجل الكشف';
            const q = new URLSearchParams({ sheet: this.id });
            if (cell) { q.set('enrollment', cell.enrollment_id); q.set('subject', this.sheet.subject_id); }
            const names = {};
            this.cells.forEach(c => { names[c.enrollment_id] = c.student_name; });
            try {
                const res = await fetch('/api/v1/marks/audit?' + q.toString(), { headers: HEADERS, credentials: 'same-origin' });
                const body = await res.json().catch(() => ({}));
                if (!res.ok) { this.histError = this.explain(res.status, body); return; }
                this.histEntries = (body.data.entries || []).map(e => Object.assign({}, e, { student_name: cell ? '' : (names[e.enrollment_id] || '') }));
            } catch (e) {
                this.histError = 'تعذّر الاتصال بالخادم. أعد المحاولة.';
            } finally {
                this.histBusy = false;
            }
        },
        histValue(v) {
            if (v === null || v === undefined) { return ''; }
            const ENTRY = { EMPTY: 'فارغة', VALUE: 'درجة', ABSENT_EXCUSED: 'غائب بعذر', ABSENT_UNEXCUSED: 'غائب بدون عذر', CHEATING: 'غش' };
            if (v.status !== undefined && v.value !== undefined) {
                return v.value !== null ? String(v.value) : (ENTRY[v.status] || '-');
            }
            if (v.status !== undefined) { return STATUSES[v.status] || ''; }
            return '';
        },
        histChange(e) {
            const from = this.histValue(e.old), to = this.histValue(e.new);
            return from !== '' || to !== '' ? 'من: ' + (from || '-') + ' إلى: ' + (to || '-') : '';
        },
        // US8 END

        uuid() {
            if (window.crypto && crypto.randomUUID) { return crypto.randomUUID(); }
            return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, ch => {
                const r = Math.random() * 16 | 0;
                return (ch === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
            });
        }
    };
}
window.addEventListener('beforeunload', function (e) {
    const root = document.querySelector('[x-data^="marksSheetPage"]');
    if (root && root._x_dataStack && root._x_dataStack[0].dirtyCount && root._x_dataStack[0].dirtyCount() > 0) {
        e.preventDefault(); e.returnValue = '';
    }
});
</script>
<script defer src="{{ asset('js/alpine.min.js') }}" onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js'"></script>
</body>
</html>
