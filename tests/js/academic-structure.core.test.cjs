'use strict';
// Plain-Node checks for public/js/academic-structure.js (no framework, no DOM): request helper, Arabic error mapping,
// batch-error-to-cell mapping, policy editing, grade-band "to" computation. Run by AcademicScreensMarkupTest or directly.
const assert = require('assert');
const path = require('path');
const vm = require('vm');
const fs = require('fs');

const calls = [];
let nextResponse = null;
const sandbox = vm.createContext({
    document: { querySelector: () => ({ getAttribute: () => 'tok' }) },
    fetch: async (url, opts) => {
        calls.push({ url, opts });
        if (nextResponse === 'network') throw new Error('offline');
        return nextResponse;
    },
    JSON, Object, Array, Number, String, Promise, console,
});
sandbox.window = sandbox;
vm.runInContext(fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'js', 'academic-structure.js'), 'utf8'), sandbox);
assert.strictEqual(typeof sandbox.academicStructureMixin, 'function', 'academicStructureMixin must be published');

const make = () => {
    const app = sandbox.academicStructureMixin();
    app.toasts = [];
    app.showToast = (m) => app.toasts.push(m);
    app.hasPermission = () => true;
    return app;
};
const respond = (status, body) => ({ ok: status >= 200 && status < 300, status, json: async () => body });

(async () => {
    const app = make();

    // 1. Arabic messages for every failure class; a raw/English server message is never shown.
    assert.match(app.acMsg({ status: 0, data: {} }), /تعذر الاتصال/);
    assert.match(app.acMsg({ status: 419, data: {} }), /انتهت الجلسة/);
    assert.match(app.acMsg({ status: 403, data: {} }), /ليس لديك صلاحية/);
    assert.match(app.acMsg({ status: 500, data: { message: 'SQLSTATE[HY000]' } }), /خطأ في الخادم/);
    assert.match(app.acMsg({ status: 422, data: { message: 'The given data was invalid.' } }, 'تعذر الحفظ.'), /تعذر الحفظ/);
    assert.strictEqual(app.acMsg({ status: 422, data: { message: 'سبب التعديل مطلوب.' } }), 'سبب التعديل مطلوب.');
    assert.match(app.acMsg({ status: 409, data: { code: 'STALE_ROW_VERSION', message: 'The row changed' } }), /مستخدم آخر/);

    // 2. Request helper: CSRF + JSON, network failure becomes status 0, non-JSON body is tolerated.
    nextResponse = respond(200, { status: 'success', data: [1] });
    let res = await app.acReq('PUT', '/rule-versions/5/policy', { a: 1 });
    assert.ok(res.ok);
    assert.strictEqual(calls[0].url, '/api/v1/academic/rule-versions/5/policy');
    assert.strictEqual(calls[0].opts.headers['X-CSRF-TOKEN'], 'tok');
    assert.strictEqual(calls[0].opts.body, '{"a":1}');
    nextResponse = 'network';
    res = await app.acReq('GET', '/years');
    assert.strictEqual(res.status, 0);
    assert.strictEqual(res.ok, false);
    nextResponse = { ok: false, status: 502, json: async () => { throw new Error('html'); } };
    res = await app.acReq('GET', '/years');
    assert.strictEqual(res.status, 502);
    assert.match(app.acMsg(res), /خطأ في الخادم/);

    // 3. A failed write shows an inline message AND a toast (never silent).
    app.acFail('years', { status: 403, data: {} });
    assert.match(app.ac.err.years, /صلاحية/);
    assert.strictEqual(app.toasts.length, 1);

    // 4. Batch errors are mapped to the cell of the row at that batch index; term errors open the terms editor.
    const rowA = { key: '1.3101.REGULAR' };
    const rowB = { key: '2.3202.INTISAB' };
    app.ac.ed.level = 1; app.ac.ed.type = 'REGULAR';
    app.acMapErrors([rowA, rowB], [
        { path: 'rules.0.min_mark', code: 'NUMBER_INVALID', message: 'القيمة يجب أن تكون رقماً.' },
        { path: 'rules.1.terms.0.key', code: 'TERM_KEY_INVALID', message: 'مفتاح الفترة غير صحيح.' },
        { path: 'rules.9.max_mark', code: 'X', message: 'خطأ بلا صف.' },
    ]);
    assert.strictEqual(app.ac.ed.cellErrors['1.3101.REGULAR|min_mark'], 'القيمة يجب أن تكون رقماً.');
    assert.strictEqual(app.ac.ed.cellErrors['2.3202.INTISAB|terms.0.key'], 'مفتاح الفترة غير صحيح.');
    assert.deepStrictEqual(Array.from(app.ac.ed.generalErrors), ['خطأ بلا صف.']);
    assert.strictEqual(app.acCellError(rowA, 'min_mark'), 'القيمة يجب أن تكون رقماً.');
    assert.strictEqual(app.acTermsError(rowB).length, 1);
    assert.strictEqual(app.acRowHasErrors(rowA), true);
    assert.strictEqual(app.ac.ed.level, 1, 'lands on the first row with an error');

    // 5. Rows: dirty tracking, serialization (numbers, nulls, booleans), row_version only when known.
    const row = app.acRowFromRule(1, {
        subject_id: 3101, name: 'م', official_code: 3101, enrollment_type: 'REGULAR', max_mark: '100.00', min_mark: '50.00',
        max_coursework: '40.00', max_exam: '60.00', exam_min_mode: 'NONE', exam_min_percent_bp: null, exam_min_rounding: null,
        exam_min_value: null, require_total_min: true, require_exam_min: false, raise_points: null, raise_scope: 'NONE',
        raise_in_second_round: false, second_round_max_exam: null, is_exemptible: false, term_scheme: 'SINGLE', combine_method: 'SUM_TERMS',
        terms: [{ key: 'Y', kind: 'YEAR', max_coursework: '40.00', max_exam: '60.00' }],
    });
    assert.strictEqual(app.acRowDirty(row), false);
    row.values.min_mark = '55';
    assert.strictEqual(app.acRowDirty(row), true);
    row.id = 9; row.row_version = 4;
    const sent = app.acRowSerialize(row);
    assert.strictEqual(sent.min_mark, 55);
    assert.strictEqual(sent.exam_min_percent_bp, null);
    assert.strictEqual(sent.require_total_min, true);
    assert.strictEqual(sent.row_version, 4);
    assert.strictEqual(sent.terms[0].max_exam, 60);
    assert.strictEqual(sent.level, 1);

    // 6. Policy editing: nested set/get, empty optional removes the key, intnull keeps null, expected totals prune.
    app.ac.ed.policy = { schema_version: 1, grade_bands: [{ key: 'FAIL', label: 'راسب', from_bp: 0 }, { key: 'PASS', label: 'مقبول', from_bp: 5000 }] };
    app.acSetP('appeals.day_counting', 'WORKING_DAYS', 'enum');
    assert.strictEqual(app.acP('appeals.day_counting'), 'WORKING_DAYS');
    app.acSetP('appeals.day_counting', '', 'enum');
    assert.strictEqual(app.acP('appeals.day_counting'), '');
    assert.ok(!('day_counting' in app.ac.ed.policy.appeals), 'no default is forced: cleared means absent');
    app.acSetP('second_round.absence_limit_by_type.REGULAR', '', 'intnull');
    assert.strictEqual(app.ac.ed.policy.second_round.absence_limit_by_type.REGULAR, null);
    app.acSetP('appeals.deadline_days', '7', 'int');
    assert.strictEqual(app.ac.ed.policy.appeals.deadline_days, 7);
    app.acSetExpectedTotal(1, '1000'); // typed in marks, stored in hundredths (engine unit), displayed back in marks
    assert.strictEqual(app.ac.ed.policy.expected_totals[1], 100000);
    assert.strictEqual(app.acExpectedTotal(1), '1000');
    app.acSetExpectedTotal(2, '880.5');
    assert.strictEqual(app.ac.ed.policy.expected_totals[2], 88050);
    assert.strictEqual(app.acExpectedTotal(2), '880.5');
    app.acSetExpectedTotal(2, '');
    app.acSetExpectedTotal(1, '');
    assert.ok(!('expected_totals' in app.ac.ed.policy));
    app.acCentralToggle('REGISTRATION', true);
    app.acCentralToggle('S1_EXAM', true);
    app.acCentralToggle('REGISTRATION', false);
    assert.deepStrictEqual(Array.from(app.ac.ed.policy.central_approval.required_period_keys), ['S1_EXAM']);

    // 7. Grade bands: "to" is computed from the next band; the last band ends at 10000.
    const bands = app.acBands();
    assert.strictEqual(bands[0].to_bp, 4999);
    assert.strictEqual(bands[1].to_bp, 10000);
    assert.strictEqual(app.acBp(4999), '49.99%');
    assert.strictEqual(app.acBp(5000), '50%');

    // 8. Stale policy save (409) reloads the version and tells the user in Arabic.
    app.ac.ed.versionId = 7;
    app.ac.ed.summary = { row_version: 2, status: 'DRAFT' };
    let reloaded = false;
    app.acLoadEditor = async () => { reloaded = true; };
    nextResponse = respond(409, { status: 'error', code: 'STALE_ROW_VERSION', message: 'عُدِّلت السياسة من مستخدم آخر.' });
    await app.acSavePolicy();
    assert.ok(reloaded, 'stale row_version reloads the draft');
    assert.match(app.ac.err.policy, /مستخدم آخر/);
    assert.ok(app.toasts.length >= 2);
    const body = JSON.parse(calls[calls.length - 1].opts.body);
    assert.strictEqual(body.row_version, 2, 'the version row_version is sent with the policy');

    // 9. Validation failure of the rules batch maps cells and shows the server message, nothing is marked clean.
    const dirtyRow = app.acRowFromRule(1, {
        subject_id: 3102, name: 'ن', official_code: 3102, enrollment_type: 'REGULAR', max_mark: '100.00', min_mark: '50.00', max_coursework: '40.00', max_exam: '60.00',
        exam_min_mode: 'NONE', require_total_min: false, require_exam_min: false, raise_scope: 'NONE', raise_in_second_round: false, is_exemptible: false,
        term_scheme: 'SINGLE', combine_method: 'SUM_TERMS', terms: [{ key: 'Y', kind: 'YEAR' }],
    });
    dirtyRow.values.max_exam = 'abc';
    app.ac.ed.rows = [dirtyRow];
    app.ac.ed.versionId = 7;
    nextResponse = respond(422, { status: 'error', message: 'تعذّر حفظ الدفعة؛ صحّح الخلايا المعلَّمة. لم يُحفظ شيء.', errors: [{ path: 'rules.0.max_exam', message: 'القيمة يجب أن تكون رقماً غير سالب.' }] });
    await app.acSaveRules();
    assert.strictEqual(app.acCellError(dirtyRow, 'max_exam'), 'القيمة يجب أن تكون رقماً غير سالب.');
    assert.strictEqual(app.acRowDirty(dirtyRow), true, 'a refused batch leaves the row unsaved');
    assert.match(app.ac.err.editor, /صحّح الخلايا/);

    // 10. Simulator: pasted marks are parsed with Arabic errors; a bare number means total_only; a fixture's "subjects" key is accepted.
    const sim = make();
    assert.match(sim.acParseMarks('').error, /الصق درجات/);
    assert.match(sim.acParseMarks('{bad').error, /صيغة الدرجات غير مقروءة/);
    assert.match(sim.acParseMarks('{"abc": {}}').error, /مفتاح المقرر/);
    assert.match(sim.acParseMarks('[1]').error, /كائناً/);
    const parsed = sim.acParseMarks('{"level":3,"round":"SECOND","subjects":{"3101":48,"3102":{"total_only":50}}}');
    assert.deepStrictEqual(JSON.parse(JSON.stringify(parsed.marks)), { 3101: { total_only: 48 }, 3102: { total_only: 50 } });
    assert.strictEqual(parsed.meta.level, 3);

    // 11. Impact preview: 501 is an Arabic "available after grades are connected" message, not an error toast.
    sim.ac.sim.versionId = 9; sim.ac.sim.impact.against = 8;
    nextResponse = respond(501, { status: 'error', code: 'NOT_AVAILABLE_YET', message: 'not yet' });
    await sim.acImpactPreview();
    assert.match(sim.ac.sim.impact.message, /بعد ربط الدرجات/);
    assert.strictEqual(sim.toasts.length, 0);

    // 12. The golden case is never deleted by the client and never even requested.
    const before = calls.length;
    await sim.acDeleteCase({ id: 1, is_golden: true });
    assert.strictEqual(calls.length, before, 'no request for a golden case');
    assert.match(sim.ac.err.simcases, /لا تُحذف/);

    // 13. Simulation request carries compare_with and the Arabic server error is shown.
    sim.ac.sim.level = '3'; sim.ac.sim.marksText = '{"3101": 48}'; sim.ac.sim.compareId = 4; sim.ac.sim.versionId = 9;
    nextResponse = respond(422, { status: 'error', message: 'لا توجد قواعد للمستوى 3 وصفة القيد REGULAR في هذا الإصدار.' });
    await sim.acSimulate();
    assert.ok(calls[calls.length - 1].url.endsWith('/rule-versions/9/simulate?compare_with=4'));
    assert.match(sim.ac.err.simulator, /لا توجد قواعد/);

    // 14. Rule rows keep the server id and row_version; a stale delete reloads with the stale message.
    const withId = app.acRowFromRule(1, { id: 41, row_version: 3, subject_id: 3102, name: 'ن', enrollment_type: 'REGULAR', terms: [] });
    assert.strictEqual(withId.id, 41);
    assert.strictEqual(app.acRowSerialize(withId).row_version, 3, 'per-rule row_version is sent on save');
    app.ac.ed.versionId = 7;
    nextResponse = respond(409, { status: 'error', code: 'STALE_ROW_VERSION', message: 'stale' });
    await app.acDeleteRule(withId);
    assert.match(app.ac.err.editor, /مستخدم آخر/);

    // 15. Display formatting (hundredths -> marks): integers without decimals, otherwise up to 2 decimals; stored units untouched.
    assert.strictEqual(app.acMark(51700), '517');
    assert.strictEqual(app.acMark(88000), '880');
    assert.strictEqual(app.acMark(4800), '48');
    assert.strictEqual(app.acMark(4850), '48.5');
    assert.strictEqual(app.acMark(4805), '48.05');
    assert.strictEqual(app.acMark(0), '0');
    assert.strictEqual(app.acMark(null), '—');
    assert.strictEqual(app.acPercentBp(5875), '58.75%');
    assert.strictEqual(app.acPercentBp(5000), '50%');
    assert.strictEqual(app.acShowValue(51700, 'total_mark'), '517');
    assert.strictEqual(app.acShowValue(88000, 'total_max'), '880');
    assert.strictEqual(app.acShowValue('PASS', 'status'), 'ناجح');
    assert.strictEqual(app.acShowValue('REPEAT_YEAR', 'outcome'), 'إعادة السنة');
    assert.strictEqual(app.acShowValue(null, 'mark'), '—');
    assert.strictEqual(app.acShowValue(true), 'نعم');

    // 16. Warning labels: known codes in Arabic; unknown codes have no label (the page shows a generic text + the code in small print).
    assert.match(app.acWarning('EXAM_SPLIT_UNKNOWN'), /حد الامتحان/);
    assert.ok(app.acWarningKnown('EXAM_SPLIT_UNKNOWN'));
    assert.ok(!app.acWarningKnown('SOMETHING_NEW'));
    assert.strictEqual(app.acWarning('SOMETHING_NEW'), '');

    // 17. Field names inside server messages become Arabic; version labels carry the year; year groups do not touch shared state.
    assert.strictEqual(app.acArabicize('قيمة max_mark أكبر من expected_totals'), 'قيمة الدرجة الكبرى أكبر من الإجمالي المتوقع');
    assert.strictEqual(app.acArabicize('max_marked'), 'max_marked');
    assert.strictEqual(app.acPathLabel('rules.1.3101.REGULAR.max_mark'), 'مستوى 1 › مقرر 3101 › نظامي › الدرجة الكبرى');
    app.ac.ruleSets = [{ subjects: { 3101: 'الفقه' }, versions: [] }];
    assert.strictEqual(app.acPathLabel('rules.1.3101.INTISAB.terms.S1.max_exam'), 'مستوى 1 › الفقه › انتساب › الفصل الأول › كبرى الامتحان');
    app.ac.ruleSets = [];
    app.ac.years = [{ id: 1, name: '2025-2026', is_historical: false, is_current: true }, { id: 2, name: '2023-2024', is_historical: true, is_current: false }];
    assert.strictEqual(app.acVersionLabel({ year_id: 2, version_no: 1, status: 'DRAFT' }), '2023-2024 — الإصدار 1 (مسودة)');
    assert.deepStrictEqual(app.acYearsCurrent().map((y) => y.id), [1]);
    assert.deepStrictEqual(app.acYearsPast().map((y) => y.id), [2]);
    app.ac.includeHistorical = false;
    assert.strictEqual(app.acYearsShown().length, 1);
    assert.strictEqual(app.ac.years.length, 2, 'the years screen toggle only filters its own view');

    // 18. No versions are listed without a selected year.
    calls.length = 0;
    app.ac.ruleSetYearId = null;
    app.ac.ruleSets = [{ id: 1, academic_year_id: 1, versions: [{ id: 5, version_no: 1, status: 'DRAFT' }] }];
    await app.acLoadRuleSets();
    assert.deepStrictEqual(Array.from(app.ac.ruleSets), []);
    assert.strictEqual(calls.length, 0, 'no request without a year');

    // 19. Review items in Arabic, code kept, payload as key: value rows, English phrases translated.
    const item = { kind: 'AMBIGUOUS_YEAR_STATE', entity_type: 'academic_year', entity_id: 7, detail: { reason: 'two current years; kept 3 active' } };
    assert.match(app.acReviewKind(item), /حالة عام/);
    assert.strictEqual(app.acReviewEntity(item), 'عام دراسي رقم 7');
    assert.strictEqual(app.acReviewCode(item), 'AMBIGUOUS_YEAR_STATE · academic_year #7');
    assert.deepStrictEqual(JSON.parse(JSON.stringify(app.acReviewDetails(item))), [{ key: 'reason', label: 'السبب', value: 'وُجد عامان حاليان؛ أُبقي العام رقم 3 نشطاً' }]);
    const seed = { kind: 'SEED_ASSUMPTION', entity_type: 'rule_version.day_counting', entity_id: 4, detail: { topic: 'day_counting', note: 'ملاحظة' } };
    assert.strictEqual(app.acReviewEntity(seed), 'إصدار قواعد — احتساب أيام التظلم رقم 4');
    assert.strictEqual(app.acReviewDetails(seed)[0].value, 'احتساب أيام التظلم');
    assert.match(app.acReviewEntity({ kind: 'SEED_ASSUMPTION', entity_type: 'academic_years_seed', entity_id: null }), /الأعوام التاريخية/);
    const backfill = { kind: 'BACKFILL_EXCEPTION', entity_type: 'student', entity_id: 9, detail: { missing: ['branch_id', 'study_type'], context: 'backfill' } };
    assert.strictEqual(app.acReviewDetails(backfill)[0].value, 'الفرع، صفة القيد');
    assert.strictEqual(app.acReviewDetails(backfill)[1].value, 'التعبئة التاريخية');

    // 20. One success banner at a time, and a save's own confirmation survives the reload that follows it.
    app.ac.notice = {};
    app.acDone('rulesets', { data: {} }, 'تم.');
    app.acBegin('rulesets'); // the reload after the save
    assert.strictEqual(app.ac.notice.rulesets, 'تم.');
    app.acDone('simcases', { data: {} }, 'حُفظت الحالة.');
    assert.strictEqual(app.ac.notice.rulesets, '', 'a new success clears the other screens');
    app.acBegin('simulator'); // a different action
    assert.strictEqual(app.ac.notice.simcases, '');

    // 21. Equivalent link: options carry code + level, targets exclude the subject itself.
    app.ac.subjects = [{ id: 1, name: 'القرآن', official_code: 1101, level: 1, kind: 'CURRENT' }, { id: 2, name: 'القرآن', official_code: 2101, level: 2, kind: 'CURRENT' }];
    assert.strictEqual(app.acSubjectOptionLabel(app.ac.subjects[1]), 'القرآن — 2101 — المستوى 2');
    assert.deepStrictEqual(app.acEquivalentTargets(app.ac.subjects[0]).map((x) => x.id), [2]);


    console.log('academic-structure core: OK');
})().catch((e) => { console.error(e); process.exit(1); });
