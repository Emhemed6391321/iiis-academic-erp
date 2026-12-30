/*
 * Feature 003 UI: academic years, subject catalogue, the ten assessment periods, rule sets, the rule editor grid and
 * the year policy form. Mixed into the dashboard by scripts.blade.php (window.academicStructureMixin()).
 *
 * Rules of this file:
 *  - Every call goes through acReq(); every failure becomes a clear Arabic message (never a raw error, never silent).
 *  - Nothing here decides a rule. Values come from, and are validated by, /api/v1/academic/*; the server is the authority.
 *  - The permission checks below only hide controls (hasPermission); the endpoints enforce the same permissions.
 *  - No academic value has a default written in this file: every number/option is per-year data edited by the office.
 */
(function () {
    'use strict';

    var BASE = '/api/v1/academic';

    var PERIOD_LABELS = {
        REGISTRATION: 'التسجيل',
        S1_COURSEWORK: 'أعمال الفصل الأول',
        P1_COURSEWORK: 'أعمال الفترة الأولى',
        P1_EXAM: 'امتحان الفترة الأولى',
        P2_COURSEWORK: 'أعمال الفترة الثانية',
        P2_EXAM: 'امتحان الفترة الثانية',
        S1_EXAM: 'امتحان الفصل الأول',
        S2_COURSEWORK: 'أعمال الفصل الثاني',
        S2_EXAM: 'امتحان الفصل الثاني',
        DIPLOMA_FINAL: 'امتحان الدبلوم النهائي',
        SECOND_ROUND: 'الدور الثاني',
        SECOND_ROUND_DIPLOMA: 'الدور الثاني للدبلوم'
    };
    var LEVEL_SCOPES = { ALL: 'كل المستويات', L12: 'المستويان 1 و2', L3: 'المستوى 3' };
    var LIFECYCLE = { DRAFT: 'مسودة', ACTIVE: 'نشط', CLOSED: 'مغلق' };
    var VERSION_STATUS = { DRAFT: 'مسودة', PUBLISHED: 'منشور', FROZEN: 'مجمّد' };
    var TYPE_LABELS = { REGULAR: 'نظامي', INTISAB: 'انتساب' };
    var ROUND_LABELS = { FIRST: 'الدور الأول', SECOND: 'الدور الثاني', SPECIAL: 'امتحان خاص', SUPPLEMENTARY: 'ملحق' };
    var ENROLL_STATUS = { ENROLLED: 'مقيّد', PROVISIONAL: 'قيد مؤقت', SUSPENDED: 'موقوف القيد', DISCONTINUED: 'منقطع', TRANSFERRED: 'منقول', PROMOTED: 'منقول للمستوى التالي', HELD_BACK: 'معيد', FAILED: 'راسب', GRADUATED: 'متخرج' };
    var ENROLL_SOURCE = { BACKFILL: 'تعبئة تاريخية', PROMOTION: 'ترقية', MANUAL: 'يدوي', REGISTRATION: 'تسجيل', IMPORT: 'استيراد' };
    var OUTCOME_LABELS = {
        PASS: 'ناجح', FAIL: 'راسب', SECOND_ROUND: 'دور ثانٍ', REPEAT: 'إعادة', SUPPLEMENTARY: 'ملحق', PASSED: 'ناجح', FAILED: 'راسب',
        REPEAT_YEAR: 'إعادة السنة', SECOND_ROUND_ELIGIBLE: 'يحق له دخول الدور الثاني', SPECIAL_EXAM_ELIGIBLE: 'يحق له امتحان خاص',
        NOT_ELIGIBLE_ABSENCE: 'غير مؤهل بسبب الغياب', INCOMPLETE: 'غير مكتمل'
    };
    var SUBJECT_STATUS = { PASS: 'ناجح', FAIL: 'راسب', ABSENT: 'غائب', EXEMPT: 'معفى', CHEATING: 'غش', INCOMPLETE: 'غير مكتمل' };
    // Engine warning / reason codes (app/Domain/Rules/Result/Reason.php). Unknown codes fall back to a generic text (acWarning).
    var WARNING_LABELS = {
        EXAM_SPLIT_UNKNOWN: 'تعذر فصل درجة الامتحان عن أعمال السنة لبعض المقررات، فلم يُفحص حد الامتحان الأدنى.',
        TOTAL_MIN_MET: 'بلغ المجموع الحد الأدنى.', TOTAL_MIN_NOT_MET: 'لم يبلغ المجموع الحد الأدنى.',
        EXAM_MIN_MET: 'بلغ الامتحان حده الأدنى.', EXAM_MIN_NOT_MET: 'لم يبلغ الامتحان حده الأدنى.',
        RAISED_SUBJECT_TOTAL: 'رُفع مجموع المقرر.', RAISED_EXAM_MIN: 'رُفع حد الامتحان.',
        RAISE_NOT_APPLICABLE_ROUND: 'الرفع لا ينطبق على هذا الدور.', RAISE_DEFICIT_TOO_LARGE: 'العجز أكبر من نقاط الرفع المسموحة.',
        EXEMPT_APPLIED: 'طُبق الإعفاء.', EXEMPT_REJECTED_NO_REPORT: 'رُفض الإعفاء لعدم وجود تقرير طبي.', EXEMPT_NOT_ALLOWED: 'الإعفاء غير مسموح لهذا المقرر.',
        ABSENT_EXCUSED: 'غياب بعذر.', ABSENT_UNEXCUSED: 'غياب بلا عذر.', CHEATING_ZERO: 'صفر بسبب الغش.',
        MARK_EXCEEDS_MAX: 'الدرجة المدخلة أكبر من الدرجة الكبرى.', MARK_MISSING: 'درجة ناقصة.', RULE_MISSING: 'لا توجد قاعدة لهذا المقرر في الإصدار.',
        ROUNDED_HALF_UP: 'قُرّب المجموع للأعلى عند النصف.', ALL_PASSED: 'نجح في كل المقررات.',
        FAILED_SUBJECTS_ELIGIBLE: 'رسب في مقررات ضمن حد الدور الثاني.', FAILED_SUBJECTS_EXCEED_LIMIT: 'عدد مقررات الرسوب يتجاوز حد الدور الثاني.',
        ABSENCE_LIMIT_REACHED: 'بلغ حد الغياب.', EXCUSED_TO_SECOND_ROUND: 'غياب بعذر يحوّل إلى الدور الثاني.', EXCUSED_TO_SPECIAL_EXAM: 'غياب بعذر يحوّل إلى امتحان خاص.',
        SECOND_ROUND_FAIL_REPEAT_YEAR: 'الرسوب في الدور الثاني يوجب إعادة السنة.', SECOND_ROUND_FAIL_OUTCOME_UNDEFINED: 'لم تُحدَّد نتيجة الرسوب في الدور الثاني في سياسة العام.',
        INCOMPLETE_SUBJECTS: 'بعض المقررات غير مكتملة الدرجات أو القواعد.'
    };
    // Field names in validation paths and messages (rules grid columns, term fields, policy keys) shown in Arabic.
    var FIELD_LABELS = {
        max_mark: 'الدرجة الكبرى', min_mark: 'الدرجة الصغرى', max_coursework: 'كبرى أعمال السنة', max_exam: 'كبرى الامتحان',
        exam_min_mode: 'نمط حد الامتحان', exam_min_percent_bp: 'نسبة حد الامتحان', exam_min_rounding: 'تقريب الحد', exam_min_value: 'قيمة حد الامتحان',
        require_total_min: 'اشتراط الصغرى', require_exam_min: 'اشتراط حد الامتحان', raise_points: 'نقاط الرفع', raise_scope: 'نطاق الرفع',
        raise_in_second_round: 'الرفع في الدور الثاني', second_round_max_exam: 'سقف امتحان الدور الثاني', second_round_min_mark: 'درجة النجاح في الدور الثاني', second_round_exam_min: 'الحد الأدنى لامتحان الدور الثاني', max_period: 'حد الفترة الدورية', is_exemptible: 'قابل للإعفاء',
        term_scheme: 'نظام الفترات', combine_method: 'طريقة الجمع', terms: 'الفترات', min_total: 'صغرى المجموع', min_exam: 'صغرى الامتحان',
        expected_totals: 'الإجمالي المتوقع', grade_bands: 'فئات التقدير', from_bp: 'الحد الأدنى للفئة', label: 'العنوان', key: 'المفتاح', kind: 'النوع',
        level: 'المستوى', subject_id: 'المقرر', enrollment_type: 'صفة القيد', policy: 'سياسة العام', appeals: 'التظلمات', day_counting: 'طريقة احتساب الأيام',
        second_round: 'الدور الثاني', repeat: 'الإعادة', supplementary: 'الملاحق', exemption: 'الإعفاء', central_approval: 'الاعتماد المركزي',
        total_rounding: 'تقريب المجموع', reports: 'التقارير', overall_raise: 'الرفع العام', registration_age: 'سن التسجيل', enrollment_changes: 'تغيير القيد'
    };

    // Parts of a rule path that are not field names (comparison and validation messages).
    var PATH_LABELS = {
        S1: 'الفصل الأول', S2: 'الفصل الثاني', P1: 'الفترة الأولى', P2: 'الفترة الثانية', FINAL: 'الامتحان النهائي',
        mode: 'الطريقة', overall_pass: 'شرط النجاح', enabled: 'مفعّل', max_failed_subjects: 'أقصى عدد مقررات الرسوب', absence_limit_by_type: 'حد الغياب',
        excused_absence_treatment: 'معالجة الغياب بعذر', fail_outcome: 'نتيجة الرسوب', max_consecutive_by_type: 'أقصى سنوات متتالية', exceptional_year: 'السنة الاستثنائية',
        count: 'العدد', then: 'ما بعدها', max_subjects: 'أقصى عدد مقررات', deadline_days: 'المهلة (أيام)', failed_only: 'مقررات الرسوب فقط',
        require_medical_report: 'اشتراط تقرير طبي', intisab_min_age: 'أدنى سن للانتساب', required_period_keys: 'الفترات المطلوبة',
        suspension_window_days: 'مهلة وقف القيد (أيام)', intisab_renewal_days: 'مهلة تجديد الانتساب (أيام)', top_students_count: 'عدد الأوائل', tie_mode: 'طريقة التعادل',
        points: 'النقاط', target: 'المجال', name: 'الاسم', sort_order: 'الترتيب', official_code: 'رمز المقرر'
    };

    // Review items (academic_review_items): every kind / entity type / detail key the code base records, in Arabic.
    // Unknown values are shown as-is in small grey text (the code stays visible for support in every case).
    var REVIEW_KINDS = {
        YEAR_LABEL_INVALID: 'تسمية عام غير صالحة أو مكررة',
        AMBIGUOUS_YEAR_STATE: 'حالة عام ملتبسة',
        COURSE_SUBJECT_UNMATCHED: 'مقرر قديم لم يُطابق مقرراً في الكتالوج',
        COURSE_SUBJECT_AMBIGUOUS: 'مقرر قديم يطابق أكثر من مقرر في الكتالوج',
        BRANCH_CODE_UNMATCHED: 'رمز امتحاني بلا فرع مطابق',
        BACKFILL_EXCEPTION: 'طالب تعذّر إنشاء قيده التاريخي',
        SEED_ASSUMPTION: 'افتراض في البيانات الأولية يحتاج تأكيد المكتب',
        WINDOW_KEY_CONFLICT: 'تعارض في مفتاح فترة تشغيلية'
    };
    var REVIEW_ENTITIES = {
        academic_year: 'عام دراسي', academic_years_seed: 'الأعوام التاريخية المُدخلة آلياً', subject: 'مقرر', course: 'مقرر قديم',
        student: 'طالب', branch: 'فرع', official_exam_code: 'رمز امتحاني رسمي', operational_window: 'فترة تشغيلية', rule_version: 'إصدار قواعد'
    };
    var REVIEW_TOPICS = {
        intisab_rules: 'قواعد الانتساب', min_mark_32: 'الدرجة الصغرى 32', day_counting: 'احتساب أيام التظلم', absence_limits: 'حدود الغياب',
        intisab_min_age: 'أدنى سن للانتساب', raise_scope: 'نطاق الرفع'
    };
    var REVIEW_KEYS = {
        code: 'الرمز', name: 'الاسم', reason: 'السبب', duplicate_of_id: 'مكرر مع العام رقم', inserted: 'عدد الأعوام المُدخلة', assumption: 'الافتراض',
        year: 'العام', pack: 'حزمة القواعد', topic: 'الموضوع', note: 'ملاحظة', rule: 'القاعدة', old_name: 'الاسم القديم', current_name: 'الاسم الحالي',
        level: 'المستوى', window_type: 'نوع الفترة', period_key: 'مفتاح الفترة', academic_year_id: 'رقم العام', missing: 'البيانات الناقصة',
        context: 'السياق', academic_status: 'الحالة الأكاديمية', current_study_year_id: 'المستوى الحالي',
        status: 'حالة العام', is_current: 'هو العام الحالي'
    };
    var REVIEW_MISSING = { branch_id: 'الفرع', current_study_year_id: 'المستوى الدراسي', academic_year: 'العام الدراسي', study_type: 'صفة القيد' };
    var REVIEW_CONTEXT = { backfill: 'التعبئة التاريخية', progression: 'الترقية', registration: 'التسجيل' };
    // English phrases written by seeds / migrations; translated for display only (stored rows are untouched).
    var REVIEW_PHRASES = {
        'gregorian label already used by another year': 'التسمية الميلادية مستخدمة في عام آخر',
        'rename keeps identity': 'تغيير الاسم يحافظ على هوية المقرر',
        'legacy subject: level and years to be confirmed by the office': 'مقرر تاريخي: يؤكد المكتب مستواه وأعوامه'
    };
    function reviewText(v) {
        if (typeof v !== 'string') return v;
        if (REVIEW_PHRASES[v]) return REVIEW_PHRASES[v];
        var m = /^two current years; kept (\d+) active$/.exec(v);
        if (m) return 'وُجد عامان حاليان؛ أُبقي العام رقم ' + m[1] + ' نشطاً';
        return v;
    }

    // Marks come from the engine as integers in hundredths (51700 = 517). Display only: integer when whole, else up to 2 decimals.
    function markFmt(v) {
        if (v === null || v === undefined || v === '' || isNaN(Number(v))) return '—';
        var n = Number(v) / 100;
        return (Math.round(n * 100) / 100).toFixed(2).replace(/\.?0+$/, '');
    }
    function percentFmt(bp) {
        if (bp === null || bp === undefined || bp === '' || isNaN(Number(bp))) return '—';
        return (Math.round(Number(bp)) / 100).toFixed(2).replace(/\.?0+$/, '') + '%';
    }
    function labelFor(map, key) { return map[key] || key; }

    // The editable columns of the rule grid (subject x field). "type" drives the editor, nothing else.
    var RULE_COLUMNS = [
        { key: 'max_mark', label: 'الدرجة الكبرى', type: 'num' },
        { key: 'min_mark', label: 'الدرجة الصغرى', type: 'num' },
        { key: 'max_coursework', label: 'كبرى أعمال السنة', type: 'num' },
        { key: 'max_exam', label: 'كبرى الامتحان', type: 'num' },
        { key: 'term.P1.max_coursework', type: 'term', term: 'P1', field: 'max_coursework', levels: [3], label: 'أعمال الفترة الأولى' },
        { key: 'term.P1.max_exam', type: 'term', term: 'P1', field: 'max_exam', levels: [3], label: 'امتحان الفترة الأولى' },
        { key: 'term.P2.max_coursework', type: 'term', term: 'P2', field: 'max_coursework', levels: [3], label: 'أعمال الفترة الثانية' },
        { key: 'term.P2.max_exam', type: 'term', term: 'P2', field: 'max_exam', levels: [3], label: 'امتحان الفترة الثانية' },
        { key: 'term.S1.max_coursework', type: 'term', term: 'S1', field: 'max_coursework', levels: [1, 2], label: 'أعمال الفصل الأول' },
        { key: 'term.S1.max_exam', type: 'term', term: 'S1', field: 'max_exam', levels: [1, 2], label: 'امتحان الفصل الأول' },
        { key: 'term.S2.max_coursework', type: 'term', term: 'S2', field: 'max_coursework', levels: [1, 2], label: 'أعمال الفصل الثاني' },
        { key: 'term.S2.max_exam', type: 'term', term: 'S2', field: 'max_exam', levels: [1, 2], label: 'امتحان الفصل الثاني' },
        { key: 'max_period', advanced: true, label: 'حد الفترة الدورية', type: 'num' },
        { key: 'exam_min_mode', advanced: true, label: 'نمط حد الامتحان', type: 'enum', options: [['NONE', 'بلا حد'], ['PERCENT', 'نسبة'], ['ABSOLUTE', 'قيمة مطلقة']] },
        { key: 'exam_min_percent_bp', label: 'نسبة حد الامتحان %', type: 'int', pct: true },
        { key: 'exam_min_rounding', advanced: true, label: 'تقريب الحد', type: 'enum', nullable: true, options: [['NEAREST', 'الأقرب'], ['UP', 'للأعلى'], ['DOWN', 'للأدنى'], ['NONE', 'بلا تقريب']] },
        { key: 'exam_min_value', advanced: true, label: 'قيمة الحد', type: 'num' },
        { key: 'require_total_min', label: 'اشتراط الصغرى', type: 'bool' },
        { key: 'require_exam_min', label: 'اشتراط حد الامتحان', type: 'bool' },
        { key: 'raise_points', label: 'نقاط الرفع', type: 'num' },
        { key: 'raise_scope', label: 'نطاق الرفع', type: 'enum', options: [['NONE', 'بلا رفع'], ['SUBJECT_TOTAL', 'مجموع المقرر'], ['EXAM_MIN', 'حد الامتحان'], ['SUBJECT_TOTAL_AND_EXAM_MIN', 'المجموع وحد الامتحان']] },
        { key: 'raise_in_second_round', advanced: true, label: 'الرفع في الدور الثاني', type: 'bool' },
        { key: 'second_round_max_exam', advanced: true, label: 'سقف امتحان الدور الثاني', type: 'num' },
        { key: 'second_round_min_mark', advanced: true, label: 'درجة النجاح في الدور الثاني', type: 'num' },
        { key: 'second_round_exam_min', advanced: true, label: 'الحد الأدنى لامتحان الدور الثاني', type: 'num' },
        { key: 'is_exemptible', label: 'قابل للإعفاء', type: 'bool' },
        { key: 'term_scheme', label: 'نظام الفترات', type: 'enum', options: [['SINGLE', 'فترة واحدة'], ['SEMESTRAL', 'فصلي'], ['PERIODS', 'فترات']] }
    ];
    var NUMERIC_NULLABLE = ['exam_min_percent_bp', 'exam_min_rounding', 'exam_min_value', 'raise_points', 'second_round_max_exam', 'second_round_min_mark', 'second_round_exam_min', 'max_period'];
    var TERM_FIELDS = [
        { key: 'key', label: 'المفتاح', type: 'text' },
        { key: 'kind', label: 'النوع', type: 'enum', options: [['YEAR', 'سنة'], ['SEMESTER', 'فصل'], ['PERIOD', 'فترة'], ['EXAM', 'امتحان']] },
        { key: 'label', label: 'العنوان', type: 'text' },
        { key: 'max_coursework', label: 'كبرى الأعمال', type: 'num' },
        { key: 'max_exam', label: 'كبرى الامتحان', type: 'num' },
        { key: 'min_total', label: 'صغرى المجموع', type: 'num' },
        { key: 'min_exam', label: 'صغرى الامتحان', type: 'num' }
    ];

    // Policy fields rendered generically; grade bands, expected totals, central approval and appeals.day_counting have their own markup.
    var POLICY_SECTIONS = [
        { title: 'التقريب', fields: [
            { path: 'total_rounding.mode', label: 'تقريب المجموع', type: 'enum', options: [['HALF_UP', 'تقريب للأعلى عند النصف'], ['NONE', 'بلا تقريب']] }
        ] },
        { title: 'الدور الثاني', fields: [
            { path: 'second_round.enabled', label: 'الدور الثاني مفعّل', type: 'bool' },
            { path: 'second_round.max_failed_subjects', label: 'أقصى عدد مقررات الرسوب', type: 'int' },
            { path: 'second_round.absence_limit_by_type.REGULAR', label: 'حد الغياب (نظامي)', type: 'intnull' },
            { path: 'second_round.absence_limit_by_type.INTISAB', label: 'حد الغياب (انتساب)', type: 'intnull' },
            { path: 'second_round.excused_absence_treatment', label: 'معالجة الغياب بعذر', type: 'enum', options: [['SECOND_ROUND', 'دور ثانٍ'], ['SPECIAL_EXAM', 'امتحان خاص']] },
            { path: 'second_round.fail_outcome', label: 'نتيجة الرسوب', type: 'enum', options: [['REPEAT_YEAR_ANY_FAIL', 'إعادة السنة عند أي رسوب']] }
        ] },
        { title: 'الإعادة', fields: [
            { path: 'repeat.max_consecutive_by_type.REGULAR', label: 'أقصى إعادة متتالية (نظامي)', type: 'intnull' },
            { path: 'repeat.max_consecutive_by_type.INTISAB', label: 'أقصى إعادة متتالية (انتساب)', type: 'intnull' },
            { path: 'repeat.exceptional_year.enabled', label: 'العام الاستثنائي مفعّل', type: 'bool' },
            { path: 'repeat.exceptional_year.count', label: 'عدد الأعوام الاستثنائية', type: 'int' },
            { path: 'repeat.exceptional_year.then', label: 'بعد العام الاستثنائي', type: 'enum', options: [['CONVERT_TO_INTISAB', 'التحويل إلى انتساب'], ['NONE', 'لا شيء']] }
        ] },
        { title: 'الملاحق والإعفاء', fields: [
            { path: 'supplementary.enabled', label: 'الملحق مفعّل', type: 'bool' },
            { path: 'supplementary.max_subjects', label: 'أقصى عدد مقررات الملحق', type: 'int' },
            { path: 'exemption.require_medical_report', label: 'يشترط تقريراً طبياً للإعفاء', type: 'bool' }
        ] },
        { title: 'القيد والسن', fields: [
            { path: 'registration_age.intisab_min_age', label: 'أدنى سن للانتساب', type: 'intnull' },
            { path: 'enrollment_changes.suspension_window_days', label: 'مهلة إيقاف القيد (أيام)', type: 'intnull' },
            { path: 'enrollment_changes.intisab_renewal_days', label: 'مهلة تأكيد تجديد قيد المنتسب بعد الترحيل (أيام)', type: 'intnull' }
        ] },
        { title: 'التقارير والرفع العام', fields: [
            { path: 'reports.top_students_count', label: 'عدد الأوائل', type: 'int' },
            { path: 'reports.tie_mode', label: 'طريقة التعادل', type: 'enum', options: [['DENSE', 'متصل (1، 2، 2، 3)'], ['COMPETITION', 'تنافسي (1، 2، 2، 4)'], ['EXACT_N', 'العدد المحدد بالضبط']] },
            { path: 'overall_raise.points', label: 'نقاط الرفع العام', type: 'num' },
            { path: 'overall_raise.target', label: 'هدف الرفع العام', type: 'enum', options: [['NONE', 'بلا رفع'], ['PASS_BAND_THRESHOLD', 'حد فئة النجاح']] }
        ] }
    ];

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }
    function hasArabic(text) { return typeof text === 'string' && /[؀-ۿ]/.test(text); }
    function clone(value) { return value === undefined ? undefined : JSON.parse(JSON.stringify(value)); }
    function isEmpty(value) { return value === '' || value === null || value === undefined; }
    function toNumber(value) { if (isEmpty(value)) return null; var n = Number(value); return isNaN(n) ? value : n; }

    function academicStructureMixin() {
        return {
            ac: {
                err: {}, notice: {}, keepNotice: null,
                // Every key starts false: a missing key left «تشغيل المحاكاة» disabled until another action ran (2.19.1).
                busy: { years: false, subjects: false, sections: false, courselink: false, periods: false, rulesets: false, editor: false, policy: false, review: false, simulator: false, simcases: false, ledger: false, exam: false },
                // years
                years: [], includeHistorical: false, yearId: null, yearsLoaded: false, yearFilter: { q: '', lifecycle: '' },
                newYear: { open: false, code: '', name: '', start_date: '', end_date: '', label_gregorian: '', label_hijri: '', notes: '' },
                relabel: { id: null, label_gregorian: '', label_hijri: '', label_hijri_is_proposed: false, reason: '' },
                editYear: { id: null, code: '', name: '', start_date: '', end_date: '', notes: '', reason: '', original_code: '', is_current: false },
                closing: { id: null, reason: '' },
                activating: { id: null },
                deleting: { id: null, blockers: [] },
                // catalogue
                subjects: [], subjectFilter: { level: '', kind: '', q: '', status: '' }, subjectsLoaded: false, studyYears: [],
                newSubject: { open: false, name: '', study_year_id: '', kind: 'CURRENT', official_code: '' },
                subjectEdit: { id: null, name: '', is_active: true, reason: '' },
                yearName: { id: null, name: '' },
                sections: [], newSection: { open: false, name: '', section_code: '' },
                reviewItems: [], reviewResolved: '0', resolve: { id: null, note: '' },
                catalogTab: 'subjects',
                // branch exam codes (T118 screen)
                ec: { rows: [], official: [], loaded: false, open: false, edits: {}, reasons: {}, rowErr: {}, saving: null },
                // periods
                periods: [], branches: [], periodsYearId: null, periodFilter: { q: '', active: '' },
                periodDraft: {}, periodWarning: '', extForm: { windowId: null, branch_id: '', extended_until: '', reason: '' },
                revokeForm: { id: null, reason: '' },
                copyForm: { source_year_id: '', shift_years: '' },
                availability: { period_key: '', branch_id: '', level: '', at: '', result: null },
                // rule sets
                ruleSets: [], ruleSetYearId: null, ruleSetsLoaded: false, ruleSheets: { outdated: 0, to_correct: [] },
                newVersion: { open: false, source_version_id: '', reason: '' },
                withdrawForm: { id: null, reason: '' },
                publishing: { id: null, apply: false, impact: null },
                validation: { versionId: null, errors: [], warnings: [] },
                compare: { a: '', b: '', result: null },
                // simulator (T100)
                sim: {
                    versionId: '', compareId: '', level: '', type: 'REGULAR', round: 'FIRST', medical: false, marksText: '',
                    result: null, compareResult: null, differences: [], resultVersion: null, compareVersion: null,
                    cases: [], casesLoaded: false, caseQ: '', caseName: '', saveExpected: true, caseRun: null, deletingCase: null,
                    impact: { against: '', result: null, message: '' }
                },
                // enrollments ledger (T114, read-only)
                ledger: {
                    rows: [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0 }, loaded: false,
                    filters: { year_id: '', branch_id: '', level: '', status: '', q: '', include_voided: false },
                    years: [], branches: [], studentId: '', studentRows: null, review: null, reviewForbidden: false
                },
                // link a legacy course to a catalogue subject (D)
                courseLink: { yearId: '', courses: [], loaded: false, courseId: '', subjectId: '', reason: '' },
                // editor
                ed: {
                    versionId: null, summary: null, policy: null, policyOrig: '', policyReason: '', levels: {}, validation: { errors: [], warnings: [] },
                    level: 1, type: 'REGULAR', rows: [], cellErrors: {}, generalErrors: [], expanded: null, newSubjectId: '', policyErrors: [],
                    tab: 'rules', search: '', subjectsForLevel: {}, confirmDelete: null, importFile: null, importErrors: [], showAdvanced: false
                }
            },

            // ---------- generic helpers ----------
            acPeriodLabel: function (key) { return PERIOD_LABELS[key] || key; },
            acReasonLabel: function (code) {
                var map = { OPEN: 'مفتوحة', OPEN_BY_EXTENSION: 'مفتوحة بتمديد للفرع', NOT_CONFIGURED: 'لم تُضبط الفترة', DISABLED: 'الفترة غير مفعّلة', LEVEL_NOT_IN_SCOPE: 'المستوى خارج نطاق الفترة', NOT_STARTED: 'لم تبدأ بعد', CLOSED: 'انتهت مدتها' };
                return map[code] || code;
            },
            acPeriodKeys: function () { return Object.keys(PERIOD_LABELS); },
            acLevelScopes: function () { return Object.keys(LEVEL_SCOPES).map(function (k) { return { value: k, label: LEVEL_SCOPES[k] }; }); },
            acScopeLabel: function (key) { return LEVEL_SCOPES[key] || key || '—'; },
            acLifecycleLabel: function (key) { return LIFECYCLE[key] || key || '—'; },
            acStatusLabel: function (key) { return VERSION_STATUS[key] || key || '—'; },
            acTypeLabel: function (key) { return TYPE_LABELS[key] || key; },
            acRoundLabel: function (key) { return ROUND_LABELS[key] || key || '—'; },
            acRounds: function () { return Object.keys(ROUND_LABELS).map(function (k) { return { value: k, label: ROUND_LABELS[k] }; }); },
            acEnrollStatusLabel: function (key) { return ENROLL_STATUS[key] || key || '—'; },
            acEnrollStatuses: function () { return Object.keys(ENROLL_STATUS).map(function (k) { return { value: k, label: ENROLL_STATUS[k] }; }); },
            acEnrollSourceLabel: function (key) { return ENROLL_SOURCE[key] || key || '—'; },
            acOutcomeLabel: function (key) { return OUTCOME_LABELS[key] || key || '—'; },
            acSubjectStatusLabel: function (key) { return SUBJECT_STATUS[key] || key || '—'; },
            // hundredths -> display units (51700 -> "517"); percentages from basis points; never changes stored or API units
            acMark: function (v) { return markFmt(v); },
            acPercentBp: function (bp) { return percentFmt(bp); },
            acWarning: function (code) { return WARNING_LABELS[code] || ''; },
            acWarningKnown: function (code) { return !!WARNING_LABELS[code]; },
            acFieldLabel: function (key) { return FIELD_LABELS[key] || key; },
            // Replaces raw field tokens that leak into server messages (max_mark, expected_totals ...) with their Arabic names.
            acArabicize: function (text) {
                var out = String(text === null || text === undefined ? '' : text);
                Object.keys(FIELD_LABELS).sort(function (a, b) { return b.length - a.length; }).forEach(function (k) {
                    out = out.replace(new RegExp('(^|[^A-Za-z0-9_])' + k + '(?![A-Za-z0-9_])', 'g'), function (m, pre) { return pre + FIELD_LABELS[k]; });
                });
                return out;
            },
            // code + level beside the name: the catalogue has several subjects with the same bare name
            acSubjectOptionLabel: function (o) { return (o.name || o.default_name) + ' — ' + (o.official_code || o.internal_code || '؟') + ' — المستوى ' + (o.level || '؟') + (o.kind === 'LEGACY' ? ' (تاريخي)' : ''); },
            acEquivalentTargets: function (s) { return (this.ac.subjects || []).filter(function (x) { return x.id !== s.id; }); },
            acReviewKind: function (item) { return REVIEW_KINDS[item.kind] || 'عنصر مراجعة'; },
            acReviewEntity: function (item) {
                var type = String(item.entity_type || '');
                var base = type.split('.')[0];
                var label = REVIEW_ENTITIES[base] || 'عنصر';
                if (base === 'rule_version' && type.indexOf('.') !== -1) label += ' — ' + labelFor(REVIEW_TOPICS, type.split('.')[1]);
                return label + (item.entity_id ? ' رقم ' + item.entity_id : '');
            },
            acReviewCode: function (item) { return item.kind + ' · ' + (item.entity_type || '') + (item.entity_id ? ' #' + item.entity_id : ''); },
            // detail payload -> [{key, label, value}] with Arabic labels where known (raw key kept for support)
            acReviewDetails: function (item) {
                var d = item.detail;
                if (d === null || d === undefined || d === '') return [];
                if (typeof d !== 'object') return [{ key: '', label: 'التفاصيل', value: String(reviewText(d)) }];
                return Object.keys(d).map(function (k) {
                    var v = d[k];
                    var shown;
                    if (k === 'missing' && Array.isArray(v)) shown = v.map(function (x) { return labelFor(REVIEW_MISSING, x); }).join('، ');
                    else if (k === 'context') shown = labelFor(REVIEW_CONTEXT, v);
                    else if (k === 'topic') shown = labelFor(REVIEW_TOPICS, v);
                    else if (k === 'status') shown = labelFor({ ACTIVE: 'نشط', DRAFT: 'مسودة', CLOSED: 'مغلق' }, v);
                    else if (Array.isArray(v)) shown = v.join('، ');
                    else if (v !== null && typeof v === 'object') shown = JSON.stringify(v);
                    else if (v === true) shown = 'نعم';
                    else if (v === false) shown = 'لا';
                    else if (v === null || v === undefined) shown = '—';
                    else shown = String(reviewText(v));
                    return { key: k, label: REVIEW_KEYS[k] || k, value: shown };
                });
            },
            acYearLabel: function (id) {
                var y = (this.ac.years || []).filter(function (x) { return String(x.id) === String(id); })[0];
                return y ? y.name : '';
            },
            acVersionLabel: function (v) {
                var y = this.acYearLabel(v.year_id);
                return (y ? y + ' — ' : '') + 'الإصدار ' + v.version_no + ' (' + this.acStatusLabel(v.status) + ')';
            },
            acYearsCurrent: function () { return (this.ac.years || []).filter(function (y) { return !y.is_historical; }); },
            acYearsPast: function () { return (this.ac.years || []).filter(function (y) { return !!y.is_historical; }); },
            // the year picker groups by the year's real state (owner, 2026-11-28): the working year, the years to come, then the past
            // years newest first. The «historical» flag of the seeded years put the coming 2027-2028 among the past ones.
            acPickerYears: function (group) {
                var byStart = function (a, b) { return String(b.start_date || '').localeCompare(String(a.start_date || '')); };
                var coming = function (y) { return y.lifecycle === 'DRAFT' || y.status === 'DRAFT'; };
                return (this.ac.years || []).filter(function (y) {
                    if (group === 'current') return !!y.is_current;
                    if (group === 'coming') return !y.is_current && coming(y);
                    return !y.is_current && !coming(y);
                }).sort(byStart);
            },
            acYearsShown: function () {
                var f = this.ac.yearFilter, text = (f.q || '').trim();
                var list = this.ac.includeHistorical ? (this.ac.years || []) : this.acYearsCurrent();
                return list.filter(function (y) {
                    if (f.lifecycle && y.lifecycle !== f.lifecycle) return false;
                    if (!text) return true;
                    return [y.name, y.code, y.label_gregorian, y.label_hijri].some(function (v) { return String(v || '').indexOf(text) !== -1; });
                });
            },
            // the grid shows the everyday fields; the advanced ones (owner 2026-11-28) wait behind «عرض الحقول المتقدمة».
            // Term cap columns show by level only. A hidden column that holds an error is always shown.
            acRuleColumns: function () {
                var self = this, ed = this.ac.ed;
                return RULE_COLUMNS.filter(function (c) {
                    if (c.type === 'term') return c.levels.indexOf(Number(ed.level)) !== -1;
                    if (ed.showAdvanced) return true;
                    if (!c.advanced) return true;
                    return (ed.rows || []).some(function (r) { return !!self.acCellError(r, c.key); });
                });
            },
            acHiddenColumnCount: function () {
                var shown = this.acRuleColumns().filter(function (c) { return c.type !== 'term'; }).length;
                return RULE_COLUMNS.filter(function (c) { return c.type !== 'term'; }).length - shown;
            },
            acTermOf: function (row, key) {
                var list = (row && row.values && row.values.terms) || [];
                for (var i = 0; i < list.length; i++) { if (list[i].key === key) return list[i]; }
                return null;
            },
            acHasTerm: function (row, c) { return !!this.acTermOf(row, c.term); },
            acTermCap: function (row, c) {
                var t = this.acTermOf(row, c.term);
                if (!t || t[c.field] === null || t[c.field] === undefined) return '';
                return t[c.field];
            },
            acSetTermCap: function (row, c, value) {
                var t = this.acTermOf(row, c.term);
                if (t) t[c.field] = value;
            },
            acSchemeTerms: function (scheme) {
                function mk(key, kind, label) { return { key: key, kind: kind, label: label, max_coursework: null, max_exam: null, min_total: null, min_exam: null }; }
                if (scheme === 'SEMESTRAL') return [mk('S1', 'SEMESTER', 'الفصل الأول'), mk('S2', 'SEMESTER', 'الفصل الثاني')];
                if (scheme === 'PERIODS') return [mk('P1', 'PERIOD', 'الفترة الأولى'), mk('P2', 'PERIOD', 'الفترة الثانية'), mk('FINAL', 'EXAM', 'الامتحان النهائي')];
                return [mk('Y', 'YEAR', '')];
            },
            acSchemeChanged: function (row, c) {
                if (c.key !== 'term_scheme' || !row.isNew) return;
                row.values.terms = this.acSchemeTerms(row.values.term_scheme);
            },
            acToggleAdvanced: function () { this.ac.ed.showAdvanced = !this.ac.ed.showAdvanced; this.acSaveEditorFilter(); },
            // the exam-minimum share is stored in basis points (4000) and shown as a percent (40)
            acPctOf: function (row, key) {
                var v = row.values[key];
                if (isEmpty(v)) return '';
                var n = Number(v);
                return isNaN(n) ? String(v) : String(Math.round(n) / 100);
            },
            acSetPct: function (row, key, text) {
                var t = String(text || '').trim().replace(/[٠-٩]/g, function (d) { return String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)); }).replace('%', '');
                if (t === '') { row.values[key] = null; return; }
                var n = Number(t);
                row.values[key] = isNaN(n) ? t : String(Math.round(n * 100));
            },
            acTermFields: function () { return TERM_FIELDS; },
            acPolicySections: function () { return POLICY_SECTIONS; },
            acPrintUrl: function (versionId) { return BASE + '/rule-versions/' + versionId + '/print'; },
            acImportTemplateUrl: function (versionId) { return BASE + '/rule-versions/' + versionId + '/import-template'; },
            acCan: function (code) { return this.hasPermission(code); },

            // ---------- remembered filters (PageState); the dashboard address bar is never touched ----------
            acPsGet: function (key, defaults) { return window.PageState ? window.PageState.restore(key, defaults) : Object.assign({}, defaults); },
            acPsSet: function (key, values) { if (window.PageState) window.PageState.save(key, values, { url: false }); },
            acSavedYear: function () {
                var id = this.acPsGet('dash.ac_year', { ac_year: '' }).ac_year;
                var ok = id && (this.ac.years || []).some(function (y) { return String(y.id) === String(id); });
                return ok ? Number(id) : null;
            },
            acSaveYear: function (id) { this.acPsSet('dash.ac_year', { ac_year: id || '' }); },
            acSaveYearFilter: function () {
                var f = this.ac.yearFilter;
                this.acPsSet('dash.academic_years', { q: f.q, lifecycle: f.lifecycle, historical: this.ac.includeHistorical ? '1' : '' });
            },
            acSavePeriodFilter: function () { this.acPsSet('dash.assessment_periods', this.ac.periodFilter); },
            acSaveSubjectFilter: function () { this.acPsSet('dash.subject_catalog', this.ac.subjectFilter); },
            acSaveEditorFilter: function () { var e = this.ac.ed; this.acPsSet('dash.rule_editor', { level: e.level, type: e.type, search: e.search, advanced: e.showAdvanced ? '1' : '' }); },
            acSaveSimFilter: function () { var m = this.ac.sim; this.acPsSet('dash.rule_simulator', { level: m.level, type: m.type, round: m.round, caseQ: m.caseQ }); },
            acSaveLedgerFilter: function () { this.acPsSet('dash.enrollments_ledger', this.ac.ledger.filters); },

            acMsg: function (res, fallback) {
                var d = (res && res.data) || {};
                if (res && res.status === 0) return 'تعذر الاتصال بالخادم؛ تحقق من الشبكة ثم أعد المحاولة.';
                if (res && (res.status === 401 || res.status === 419)) return 'انتهت الجلسة؛ حدّث الصفحة وسجّل الدخول من جديد.';
                if (res && res.status === 403) return 'ليس لديك صلاحية تنفيذ هذا الإجراء.';
                if (res && res.status === 409 && d.code === 'STALE_ROW_VERSION') return d.message && hasArabic(d.message) ? d.message : 'عُدِّلت هذه البيانات من مستخدم آخر؛ أُعيد تحميلها، راجعها ثم أعد المحاولة.';
                if (d.message && hasArabic(d.message)) return this.acArabicize(d.message);
                if (res && res.status === 404) return 'العنصر المطلوب غير موجود.';
                if (res && res.status === 423) return 'هذه الوحدة مقفلة حالياً.';
                if (res && res.status >= 500) return 'تعذر إتمام العملية بسبب خطأ في الخادم؛ لم يُحفظ شيء. أعد المحاولة أو راسل الدعم.';
                return fallback || 'تعذر إتمام العملية.';
            },

            acReq: async function (method, path, body) {
                var opts = { method: method, headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' };
                if (body !== undefined && method !== 'GET') {
                    opts.headers['Content-Type'] = 'application/json';
                    opts.body = JSON.stringify(body);
                }
                var response;
                try {
                    response = await fetch(BASE + path, opts);
                } catch (e) {
                    return { ok: false, status: 0, data: {} };
                }
                var data = {};
                try { data = await response.json(); } catch (e) { data = {}; }
                return { ok: response.ok && data.status !== 'error', status: response.status, data: data };
            },

            // One success banner at a time: starting any action clears every screen's notice, except the one acDone just set for
            // this same screen (the reload that follows a successful save must not wipe its own confirmation).
            acClearNotices: function () { var n = this.ac.notice; Object.keys(n).forEach(function (k) { n[k] = ''; }); },
            acBegin: function (screen) {
                this.ac.err[screen] = '';
                if (this.ac.keepNotice === screen) { this.ac.keepNotice = null; } else { this.acClearNotices(); this.ac.keepNotice = null; }
                this.ac.busy[screen] = true;
            },
            acEnd: function (screen) { this.ac.busy[screen] = false; },
            acFail: function (screen, res, fallback) { var m = this.acMsg(res, fallback); this.ac.err[screen] = m; this.showToast(m); return m; },
            acDone: function (screen, res, fallback) {
                var m = (res.data && res.data.message) || fallback || 'تم الحفظ.';
                this.acClearNotices();
                this.ac.notice[screen] = m;
                this.ac.keepNotice = screen;
                this.showToast(m);
            },
            acNotice: function (screen, message) { this.acClearNotices(); this.ac.notice[screen] = message; },

            acOpen: function (screen) {
                var map = { years: 'ac_years', subjects: 'ac_subjects', periods: 'ac_periods', rulesets: 'ac_rulesets', editor: 'ac_editor', simulator: 'ac_simulator', enrollments: 'ac_enrollments' };
                this.currentSection = map[screen];
                if (screen === 'years') return this.acLoadYears();
                if (screen === 'subjects') return this.acLoadCatalog();
                if (screen === 'periods') return this.acLoadPeriodsScreen();
                if (screen === 'rulesets') return this.acLoadRuleSetsScreen();
                if (screen === 'editor') return this.acLoadEditorScreen();
                if (screen === 'simulator') return this.acLoadSimulatorScreen();
                if (screen === 'enrollments') return this.acLoadLedgerScreen();
            },

            // ---------- years (T045) ----------
            acLoadYears: async function () {
                this.acBegin('years');
                var res = await this.acReq('GET', '/years?include_historical=1');
                this.acEnd('years');
                if (!res.ok) { this.acFail('years', res, 'تعذر تحميل الأعوام الدراسية.'); return; }
                var firstLoad = !this.ac.yearsLoaded;
                this.ac.years = res.data.data || [];
                this.ac.yearsLoaded = true;
                if (firstLoad) {
                    var sy = this.acPsGet('dash.academic_years', { q: '', lifecycle: '', historical: '' });
                    this.ac.yearFilter = { q: sy.q, lifecycle: sy.lifecycle };
                    if (sy.historical === '1') this.ac.includeHistorical = true;
                    var saved = this.acSavedYear();
                    if (saved) this.ac.yearId = saved;
                }
                if (!this.ac.yearId || !this.ac.years.some(function (y) { return y.id === this.ac.yearId; }.bind(this))) {
                    var current = this.ac.years.filter(function (y) { return y.is_current; })[0] || this.acYearsCurrent()[0] || this.ac.years[0];
                    this.ac.yearId = current ? current.id : null;
                }
            },
            acYearName: function (id) {
                var y = (this.ac.years || []).filter(function (x) { return String(x.id) === String(id); })[0];
                return y ? y.name : '';
            },
            acEnsureYears: async function () { if (!this.ac.yearsLoaded) await this.acLoadYears(); },
            acCreateYear: async function () {
                var f = this.ac.newYear;
                if (!f.code || !f.name || !f.start_date || !f.end_date) { this.ac.err.years = 'أكمل الرمز والاسم وتاريخي البداية والنهاية.'; return; }
                this.acBegin('years');
                var payload = { code: f.code, name: f.name, start_date: f.start_date, end_date: f.end_date, notes: f.notes || null };
                payload.label_gregorian = f.label_gregorian || null;
                payload.label_hijri = f.label_hijri || null;
                var res = await this.acReq('POST', '/years', payload);
                this.acEnd('years');
                if (!res.ok) { this.acFail('years', res, 'تعذر إنشاء العام.'); return; }
                this.acDone('years', res, 'تم إنشاء العام كمسودة.');
                this.ac.newYear = { open: false, code: '', name: '', start_date: '', end_date: '', label_gregorian: '', label_hijri: '', notes: '' };
                await this.acLoadYears();
            },
            acActiveYear: function () { return (this.ac.years || []).find(function (y) { return y.lifecycle === 'ACTIVE'; }) || null; },
            acYearCount: function (lifecycle) { return (this.ac.years || []).filter(function (y) { return y.lifecycle === lifecycle; }).length; },
            acYearTitle: function (y) { return y ? (y.label_gregorian || y.code || y.name) : ''; },
            acNumberDigits: function (code) { var m = /(?:20)?(\d{2})/.exec(code || ''); return m ? m[1] : ''; },
            acStartEditYear: function (y) {
                this.ac.relabel.id = null;
                this.ac.editYear = { id: y.id, code: y.code || '', name: y.name || '', start_date: y.start_date || '', end_date: y.end_date || '', notes: y.notes || '', reason: '', original_code: y.code || '', is_current: !!y.is_current };
            },
            acSaveEditYear: async function () {
                var f = this.ac.editYear;
                if (!f.reason || f.reason.trim().length < 5) { this.ac.err.years = 'اكتب سبب التعديل (5 أحرف على الأقل) لتوثيقه في سجل التدقيق.'; return; }
                this.acBegin('years');
                var res = await this.acReq('PATCH', '/years/' + f.id, { code: f.code, name: f.name, start_date: f.start_date, end_date: f.end_date, notes: f.notes || null, reason: f.reason });
                this.acEnd('years');
                if (!res.ok) { this.acFail('years', res, 'تعذر تعديل بيانات العام.'); return; }
                this.acDone('years', res, 'تم تحديث بيانات العام.');
                this.ac.editYear.id = null;
                await this.acLoadYears();
            },
            acStartRelabel: function (y) {
                this.ac.relabel = { id: y.id, label_gregorian: y.label_gregorian || '', label_hijri: y.label_hijri || '', label_hijri_is_proposed: !!y.label_hijri_is_proposed, reason: '' };
            },
            acSaveRelabel: async function () {
                var f = this.ac.relabel;
                if (!f.reason || f.reason.trim().length < 5) { this.ac.err.years = 'اكتب سبب تعديل التسمية (5 أحرف على الأقل) لتوثيقه.'; return; }
                this.acBegin('years');
                var res = await this.acReq('PATCH', '/years/' + f.id + '/labels', {
                    label_gregorian: f.label_gregorian || null, label_hijri: f.label_hijri || null,
                    label_hijri_is_proposed: !!f.label_hijri_is_proposed, reason: f.reason
                });
                this.acEnd('years');
                if (!res.ok) { this.acFail('years', res, 'تعذر تعديل التسميات.'); return; }
                this.acDone('years', res, 'تم تحديث تسميات العام.');
                this.ac.relabel.id = null;
                await this.acLoadYears();
            },
            acConfirmActivate: async function () {
                var id = this.ac.activating.id;
                this.acBegin('years');
                var res = await this.acReq('POST', '/years/' + id + '/activate', { confirm: true });
                this.acEnd('years');
                if (!res.ok) { this.acFail('years', res, 'تعذر تفعيل العام.'); return; }
                this.acDone('years', res, 'تم تفعيل العام.');
                this.ac.activating.id = null;
                await this.acLoadYears();
            },
            acConfirmClose: async function () {
                var f = this.ac.closing;
                if (!f.reason || f.reason.trim().length < 10) { this.ac.err.years = 'اكتب سبب الإغلاق (10 أحرف على الأقل) لتوثيقه.'; return; }
                this.acBegin('years');
                var res = await this.acReq('POST', '/years/' + f.id + '/close', { reason: f.reason });
                this.acEnd('years');
                if (!res.ok) { this.acFail('years', res, 'تعذر إغلاق العام.'); return; }
                this.acDone('years', res, 'تم إغلاق العام.');
                this.ac.closing = { id: null, reason: '' };
                await this.acLoadYears();
            },
            acConfirmDeleteYear: async function () {
                var id = this.ac.deleting.id;
                this.acBegin('years');
                var res = await this.acReq('DELETE', '/years/' + id);
                this.acEnd('years');
                if (!res.ok) {
                    this.ac.deleting.blockers = (res.data && res.data.blockers) || [];
                    this.acFail('years', res, 'تعذر حذف العام.');
                    return;
                }
                this.acDone('years', res, 'تم حذف العام.');
                this.ac.deleting = { id: null, blockers: [] };
                await this.acLoadYears();
            },

            // ---------- subject catalogue (T055) ----------
            acLoadCatalog: async function () {
                await this.acEnsureYears();
                if (!this.ac.subjectsLoaded) this.ac.subjectFilter = this.acPsGet('dash.subject_catalog', { level: '', kind: '', q: '', status: '' });
                this.acBegin('subjects');
                var q = [];
                if (this.ac.subjectFilter.level) q.push('level=' + encodeURIComponent(this.ac.subjectFilter.level));
                if (this.ac.subjectFilter.kind) q.push('kind=' + encodeURIComponent(this.ac.subjectFilter.kind));
                if (this.ac.yearId) q.push('year_id=' + encodeURIComponent(this.ac.yearId));
                var res = await this.acReq('GET', '/subjects' + (q.length ? '?' + q.join('&') : ''));
                this.acEnd('subjects');
                if (!res.ok) { this.acFail('subjects', res, 'تعذر تحميل كتالوج المقررات.'); return; }
                this.ac.subjects = res.data.data || [];
                this.ac.subjectsLoaded = true;
                this.acSaveSubjectFilter();
                this.acSaveYear(this.ac.yearId);
            },
            acFilteredSubjects: function () {
                var text = (this.ac.subjectFilter.q || '').trim();
                var status = this.ac.subjectFilter.status;
                return (this.ac.subjects || []).filter(function (s) {
                    if (status === 'active' && !s.is_active) return false;
                    if (status === 'inactive' && s.is_active) return false;
                    return !text || (s.name || '').indexOf(text) !== -1 || String(s.official_code || '').indexOf(text) !== -1;
                });
            },
            acLoadStudyYears: async function () {
                if (this.ac.studyYears.length) return true;
                var res = await this.acReq('GET', '/study-levels');
                if (!res.ok) { this.acFail('subjects', res, 'تعذر تحميل قائمة المستويات؛ لا يمكن إضافة مقرر بدونها.'); return false; }
                this.ac.studyYears = res.data.data || [];
                return this.ac.studyYears.length > 0;
            },
            acOpenNewSubject: async function () {
                this.ac.err.subjects = '';
                if (await this.acLoadStudyYears()) this.ac.newSubject.open = true;
            },
            acCreateSubject: async function () {
                var f = this.ac.newSubject;
                if (!f.name || !f.study_year_id) { this.ac.err.subjects = 'اكتب اسم المقرر واختر المستوى.'; return; }
                this.acBegin('subjects');
                var payload = { name: f.name, study_year_id: Number(f.study_year_id), kind: f.kind };
                if (!isEmpty(f.official_code)) payload.official_code = Number(f.official_code);
                var res = await this.acReq('POST', '/subjects', payload);
                this.acEnd('subjects');
                if (!res.ok) { this.acFail('subjects', res, 'تعذر إضافة المقرر.'); return; }
                this.acDone('subjects', res, 'تمت إضافة المقرر.');
                this.ac.newSubject = { open: false, name: '', study_year_id: '', kind: 'CURRENT', official_code: '' };
                await this.acLoadCatalog();
            },
            acStartSubjectEdit: function (s) { this.ac.subjectEdit = { id: s.id, name: s.default_name || s.name, is_active: !!s.is_active, reason: '' }; },
            acSaveSubject: async function () {
                var f = this.ac.subjectEdit;
                if (!f.name) { this.ac.err.subjects = 'اسم المقرر مطلوب.'; return; }
                this.acBegin('subjects');
                var res = await this.acReq('PATCH', '/subjects/' + f.id, { name: f.name, is_active: !!f.is_active, reason: f.reason || null });
                this.acEnd('subjects');
                if (!res.ok) { this.acFail('subjects', res, 'تعذر تحديث المقرر.'); return; }
                this.acDone('subjects', res, 'تم تحديث المقرر.');
                this.ac.subjectEdit.id = null;
                await this.acLoadCatalog();
            },
            acStartYearName: function (s) { this.ac.yearName = { id: s.id, name: s.name || '' }; },
            acSaveYearName: async function () {
                var f = this.ac.yearName;
                if (!this.ac.yearId) { this.ac.err.subjects = 'اختر العام أولاً.'; return; }
                if (!f.name) { this.ac.err.subjects = 'اكتب اسم المقرر في هذا العام.'; return; }
                this.acBegin('subjects');
                var res = await this.acReq('PUT', '/subjects/' + f.id + '/names/' + this.ac.yearId, { name: f.name });
                this.acEnd('subjects');
                if (!res.ok) { this.acFail('subjects', res, 'تعذر حفظ اسم المقرر في هذا العام.'); return; }
                this.acDone('subjects', res, 'تم حفظ اسم المقرر لهذا العام.');
                this.ac.yearName.id = null;
                await this.acLoadCatalog();
            },
            acSetEquivalent: async function (s, targetId) {
                this.acBegin('subjects');
                var res = await this.acReq('PUT', '/subjects/' + s.id + '/equivalent', { equivalent_subject_id: isEmpty(targetId) ? null : Number(targetId) });
                this.acEnd('subjects');
                if (!res.ok) { this.acFail('subjects', res, 'تعذر حفظ ربط التكافؤ.'); return; }
                this.acDone('subjects', res, 'تم حفظ ربط التكافؤ.');
                await this.acLoadCatalog();
            },
            acLoadSections: async function () {
                this.acBegin('sections');
                var res = await this.acReq('GET', '/sections');
                this.acEnd('sections');
                if (!res.ok) { this.acFail('sections', res, 'تعذر تحميل الشعب.'); return; }
                this.ac.sections = res.data.data || [];
            },
            acCreateSection: async function () {
                var f = this.ac.newSection;
                if (!f.name || !f.section_code) { this.ac.err.sections = 'اكتب اسم الشعبة ورمزها.'; return; }
                this.acBegin('sections');
                var res = await this.acReq('POST', '/sections', { name: f.name, section_code: Number(f.section_code) });
                this.acEnd('sections');
                if (!res.ok) { this.acFail('sections', res, 'تعذر إضافة الشعبة.'); return; }
                this.acDone('sections', res, 'تمت إضافة الشعبة.');
                this.ac.newSection = { open: false, name: '', section_code: '' };
                await this.acLoadSections();
            },
            acToggleSection: async function (sec) {
                this.acBegin('sections');
                var res = await this.acReq('PATCH', '/sections/' + sec.id, { is_active: !sec.is_active });
                this.acEnd('sections');
                if (!res.ok) { this.acFail('sections', res, 'تعذر تحديث الشعبة.'); return; }
                this.acDone('sections', res, 'تم تحديث الشعبة.');
                await this.acLoadSections();
            },
            acLoadReview: async function () {
                this.acBegin('review');
                var res = await this.acReq('GET', '/review-items?resolved=' + encodeURIComponent(this.ac.reviewResolved));
                this.acEnd('review');
                if (!res.ok) { this.acFail('review', res, 'تعذر تحميل عناصر المراجعة.'); return; }
                this.ac.reviewItems = res.data.data || [];
            },
            acResolveItem: async function () {
                var f = this.ac.resolve;
                if (!f.note || f.note.trim().length < 3) { this.ac.err.review = 'اكتب ملاحظة الإغلاق (3 أحرف على الأقل).'; return; }
                this.acBegin('review');
                var res = await this.acReq('POST', '/review-items/' + f.id + '/resolve', { note: f.note });
                this.acEnd('review');
                if (!res.ok) { this.acFail('review', res, 'تعذر إغلاق العنصر.'); return; }
                this.acDone('review', res, 'أُغلق عنصر المراجعة.');
                this.ac.resolve = { id: null, note: '' };
                await this.acLoadReview();
            },
            acCatalogTab: function (tab) {
                this.ac.catalogTab = tab;
                if (tab === 'sections') return this.acLoadSections();
                if (tab === 'review') return this.acLoadReview();
                return this.acLoadCatalog();
            },

            // ---------- assessment periods (T064) ----------
            acLoadPeriodsScreen: async function () {
                await this.acEnsureYears();
                if (!this.ac.periodsRestored) { this.ac.periodFilter = this.acPsGet('dash.assessment_periods', { q: '', active: '' }); this.ac.periodsRestored = true; }
                this.ac.periodsYearId = this.acSavedYear() || this.ac.yearId;
                await Promise.all([this.acLoadPeriods(), this.acLoadBranches()]);
            },
            acLoadBranches: async function () {
                if (this.ac.branches.length) return;
                var res = await this.acReq('GET', '/branches-lookup');
                if (res.status === 403) return; // read-only viewers of the periods have no extension form, so no branch list is needed
                if (!res.ok) { this.acFail('periods', res, 'تعذر تحميل قائمة الفروع.'); return; }
                this.ac.branches = (res.data.data || []).map(function (b) { return { id: b.id, name: b.name }; });
            },
            acPeriodsShown: function () {
                var f = this.ac.periodFilter, text = (f.q || '').trim(), self = this;
                return (this.ac.periods || []).filter(function (p) {
                    var d = self.ac.periodDraft[p.period_key];
                    var on = d ? !!d.is_active : !!p.is_active;
                    if (f.active === 'on' && !on) return false;
                    if (f.active === 'off' && on) return false;
                    return !text || self.acPeriodLabel(p.period_key).indexOf(text) !== -1;
                });
            },
            acToLocalInput: function (iso) { return iso ? String(iso).slice(0, 16) : ''; },
            acLoadPeriods: async function () {
                this.ac.periodWarning = '';
                if (!this.ac.periodsYearId) { this.ac.periods = []; return; }
                this.acSaveYear(this.ac.periodsYearId);
                this.acBegin('periods');
                var res = await this.acReq('GET', '/years/' + this.ac.periodsYearId + '/periods');
                this.acEnd('periods');
                if (!res.ok) { this.acFail('periods', res, 'تعذر تحميل الفترات.'); return; }
                this.ac.periods = res.data.data || [];
                var draft = {};
                var self = this;
                this.ac.periods.forEach(function (p) {
                    draft[p.period_key] = { start_at: self.acToLocalInput(p.start_at), end_at: self.acToLocalInput(p.end_at), is_active: !!p.is_active, level_scope: p.level_scope, title: p.title || '' };
                });
                this.ac.periodDraft = draft;
            },
            acSavePeriod: async function (p) {
                var d = this.ac.periodDraft[p.period_key];
                if (d.start_at && d.end_at && d.end_at < d.start_at) { this.ac.err.periods = 'تاريخ إغلاق الفترة «' + this.acPeriodLabel(p.period_key) + '» يسبق تاريخ فتحها.'; return; }
                this.acBegin('periods');
                var payload = { is_active: !!d.is_active, level_scope: d.level_scope };
                if (d.start_at) payload.start_at = d.start_at;
                if (d.end_at) payload.end_at = d.end_at;
                if (d.title) payload.title = d.title;
                var res = await this.acReq('PUT', '/years/' + this.ac.periodsYearId + '/periods/' + p.period_key, payload);
                this.acEnd('periods');
                if (!res.ok) { this.acFail('periods', res, 'تعذر حفظ الفترة.'); return; }
                this.acDone('periods', res, 'تم حفظ الفترة.');
                await this.acLoadPeriods();
                this.ac.periodWarning = (((res.data.data || {}).warnings || [])[0] || {}).message || '';
            },
            acCopyPeriods: async function () {
                var f = this.ac.copyForm;
                if (!f.source_year_id || isEmpty(f.shift_years)) { this.ac.err.periods = 'اختر عام المصدر وعدد سنوات الإزاحة.'; return; }
                this.acBegin('periods');
                var res = await this.acReq('POST', '/years/' + this.ac.periodsYearId + '/periods/copy', { source_year_id: Number(f.source_year_id), shift_years: Number(f.shift_years) });
                this.acEnd('periods');
                if (!res.ok) { this.acFail('periods', res, 'تعذر نسخ التواريخ.'); return; }
                this.acDone('periods', res, 'تم نسخ التواريخ.');
                await this.acLoadPeriods();
            },
            // The extension / revoke forms sit below the table; bring them into view when a row button opens them.
            acScrollTo: function (selector) {
                if (typeof this.$nextTick !== 'function') return;
                this.$nextTick(function () {
                    var el = document.querySelector(selector);
                    if (el && el.scrollIntoView) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                });
            },
            acStartExtension: function (p) { this.ac.extForm = { windowId: p.id, branch_id: '', extended_until: '', reason: '' }; this.acScrollTo('[data-ac-form="extension-create"]'); },
            acStartRevoke: function (e) { this.ac.revokeForm = { id: e.id, reason: '' }; this.acScrollTo('[data-ac-form="extension-revoke"]'); },
            acSaveExtension: async function () {
                var f = this.ac.extForm;
                if (!f.branch_id || !f.extended_until || !f.reason || f.reason.trim().length < 5) { this.ac.err.periods = 'اختر الفرع وتاريخ التمديد واكتب السبب (5 أحرف على الأقل).'; return; }
                this.acBegin('periods');
                var res = await this.acReq('POST', '/periods/' + f.windowId + '/extensions', { branch_id: Number(f.branch_id), extended_until: f.extended_until, reason: f.reason });
                this.acEnd('periods');
                if (!res.ok) { this.acFail('periods', res, 'تعذر تمديد الفترة للفرع.'); return; }
                this.acDone('periods', res, 'تم تمديد الفترة للفرع.');
                this.ac.extForm = { windowId: null, branch_id: '', extended_until: '', reason: '' };
                await this.acLoadPeriods();
            },
            acConfirmRevoke: async function () {
                var f = this.ac.revokeForm;
                if (!f.reason || f.reason.trim().length < 5) { this.ac.err.periods = 'اكتب سبب سحب التمديد (5 أحرف على الأقل).'; return; }
                this.acBegin('periods');
                var res = await this.acReq('DELETE', '/periods/extensions/' + f.id, { reason: f.reason });
                this.acEnd('periods');
                if (!res.ok) { this.acFail('periods', res, 'تعذر سحب التمديد.'); return; }
                this.acDone('periods', res, 'تم سحب التمديد.');
                this.ac.revokeForm = { id: null, reason: '' };
                await this.acLoadPeriods();
            },
            acBranchName: function (id) {
                var b = (this.ac.branches || []).filter(function (x) { return String(x.id) === String(id); })[0];
                return b ? b.name : ('فرع رقم ' + id);
            },
            acCheckAvailability: async function () {
                var f = this.ac.availability;
                if (!f.period_key) { this.ac.err.periods = 'اختر الفترة المراد فحصها.'; return; }
                var q = ['period_key=' + encodeURIComponent(f.period_key), 'academic_year_id=' + encodeURIComponent(this.ac.periodsYearId)];
                if (f.branch_id) q.push('branch_id=' + encodeURIComponent(f.branch_id));
                if (f.level) q.push('level=' + encodeURIComponent(f.level));
                if (f.at) q.push('at=' + encodeURIComponent(f.at));
                this.acBegin('periods');
                var res = await this.acReq('GET', '/periods/availability?' + q.join('&'));
                this.acEnd('periods');
                if (!res.ok) { this.acFail('periods', res, 'تعذر فحص الإتاحة.'); return; }
                this.ac.availability.result = res.data.data || null;
            },

            // ---------- rule sets (T081) ----------
            acLoadRuleSetsScreen: async function () {
                await this.acEnsureYears();
                this.ac.ruleSetYearId = this.acSavedYear() || this.ac.yearId;
                await this.acLoadRuleSets();
            },
            // the year's mark sheets against the version in force; a failure leaves the panel out, the versions still show
            acLoadRuleSheets: async function () {
                var yearId = this.ac.ruleSetYearId;
                this.ac.ruleSheets = { outdated: 0, to_correct: [] };
                if (!yearId || this.currentSection !== 'ac_rulesets') return;
                var res = await this.acReq('GET', '/rule-sets/' + yearId + '/sheets');
                if (res.ok && res.data.data && String(yearId) === String(this.ac.ruleSetYearId)) this.ac.ruleSheets = res.data.data;
            },
            acLoadRuleSets: async function () {
                if (!this.ac.ruleSetYearId) { this.ac.ruleSets = []; this.ac.ruleSetsLoaded = true; return; }
                this.acSaveYear(this.ac.ruleSetYearId);
                this.acBegin('rulesets');
                var res = await this.acReq('GET', '/rule-sets' + (this.ac.ruleSetYearId ? '?year_id=' + this.ac.ruleSetYearId : ''));
                this.acEnd('rulesets');
                if (!res.ok) { this.acFail('rulesets', res, 'تعذر تحميل حزم القواعد.'); return; }
                this.ac.ruleSets = (res.data.data || []).map(function (set) {
                    (set.versions || []).forEach(function (v) { v.year_id = set.academic_year_id; });
                    return set;
                });
                this.ac.ruleSetsLoaded = true;
                this.acCancelPublish();
                this.ac.withdrawForm = { id: null, reason: '' };
                this.ac.compare = { a: '', b: '', result: null };
                await this.acLoadRuleSheets();
            },
            acVersions: function () {
                var out = [];
                (this.ac.ruleSets || []).forEach(function (set) { (set.versions || []).forEach(function (v) { out.push(v); }); });
                return out.sort(function (a, b) { return b.version_no - a.version_no; });
            },
            acInForce: function () { return this.acVersions().filter(function (v) { return v.in_force; })[0] || null; },
            acOtherVersions: function () { return this.acVersions().filter(function (v) { return !v.in_force; }); },
            // the frozen version that takes over when the published one is withdrawn
            acFrozenBehind: function () { return this.acOtherVersions().filter(function (v) { return v.status === 'FROZEN'; })[0] || null; },
            acMarksToCorrect: function () { return this.ac.ruleSheets.to_correct.reduce(function (n, s) { return n + s.marks; }, 0); },
            acStamp: function (iso) {
                var d = new Date(iso), two = function (n) { return String(n).padStart(2, '0'); };
                return d.getFullYear() + '/' + two(d.getMonth() + 1) + '/' + two(d.getDate()) + ' ' + two(d.getHours()) + ':' + two(d.getMinutes());
            },
            // a new version starts as a copy of the rules in force; an empty one is a choice in the list
            acToggleNewVersion: function () {
                var from = this.acInForce() || this.acVersions()[0];
                this.ac.newVersion = { open: !this.ac.newVersion.open, source_version_id: from ? String(from.id) : '', reason: '' };
            },
            acCreateVersion: async function () {
                var f = this.ac.newVersion;
                if (!f.reason || f.reason.trim().length < 5) { this.ac.err.rulesets = 'اكتب سبب الإصدار الجديد (5 أحرف على الأقل) لتوثيقه.'; return; }
                this.acBegin('rulesets');
                var payload = { mode: f.source_version_id ? 'copy' : 'blank', reason: f.reason };
                if (f.source_version_id) payload.source_version_id = Number(f.source_version_id);
                var res = await this.acReq('POST', '/rule-sets/' + this.ac.ruleSetYearId + '/versions', payload);
                this.acEnd('rulesets');
                if (!res.ok) { this.acFail('rulesets', res, 'تعذر إنشاء الإصدار.'); return; }
                this.acDone('rulesets', res, 'تم إنشاء إصدار جديد كمسودة.');
                this.ac.newVersion = { open: false, source_version_id: '', reason: '' };
                await this.acLoadRuleSets();
                var made = res.data.data || {};
                if ((made.warnings || []).length) this.ac.validation = { versionId: made.id, errors: [], warnings: made.warnings };
            },
            acInstallDefaultRules: async function () {
                if (!this.ac.ruleSetYearId) return;
                this.acBegin('rulesets');
                var res = await this.acReq('POST', '/rule-sets/' + this.ac.ruleSetYearId + '/default-rules');
                this.acEnd('rulesets');
                if (!res.ok) { this.acFail('rulesets', res, 'تعذر تنزيل القواعد.'); return; }
                this.acDone('rulesets', res, 'تم تنزيل القواعد كمسودة.');
                await this.acLoadRuleSets();
            },
            acValidateVersion: async function (id) {
                this.acBegin('rulesets');
                var res = await this.acReq('POST', '/rule-versions/' + id + '/validate');
                this.acEnd('rulesets');
                if (!res.ok) { this.acFail('rulesets', res, 'تعذر تشغيل التحقق.'); return; }
                var d = res.data.data || {};
                this.ac.validation = { versionId: id, errors: d.errors || [], warnings: d.warnings || [] };
                this.acNotice('rulesets', (d.errors || []).length ? 'يوجد ' + d.errors.length + ' خطأ يمنع النشر.' : 'لا أخطاء تمنع النشر' + ((d.warnings || []).length ? ' (مع ' + d.warnings.length + ' تنبيه).' : '.'));
            },
            acCancelPublish: function () { this.ac.publishing = { id: null, apply: false, impact: null }; },
            // publishing a draft, or applying the version in force to sheets left on an older one: both tell first what changes
            acAskPublish: async function (v) {
                this.ac.publishing = { id: v.id, apply: !!v.in_force, impact: null };
                this.acBegin('rulesets');
                var res = await this.acReq('GET', '/rule-versions/' + v.id + '/publish-impact');
                this.acEnd('rulesets');
                if (this.ac.publishing.id !== v.id) return;
                if (!res.ok) { this.acCancelPublish(); this.acFail('rulesets', res, 'تعذر حساب أثر النشر.'); return; }
                this.ac.publishing.impact = res.data.data;
            },
            acImpactLines: function (apply) {
                var n = this.ac.publishing.impact, now = this.acInForce();
                if (!n) return ['جارٍ حساب الأثر على الكشوف...'];
                var lines = [];
                if (!apply && now) lines.push(now.status === 'PUBLISHED' ? 'يُسحب الإصدار ' + now.version_no + ' إلى مسودة.' : 'يبقى الإصدار المجمّد ' + now.version_no + ' للفروع التي اعتُمدت نتائجها نهائياً.');
                lines.push(n.sheets ? 'كشوف الرصد التي تعمل به: ' + n.sheets + (n.cells ? '، ويتغير الحد في ' + n.cells + ' خانة.' : '، ولا يتغير حد أي خانة.') : 'لا توجد كشوف رصد مفتوحة لهذا العام.');
                if (n.conflicts) lines.push('درجات لا تناسب القواعد الجديدة: ' + n.conflicts + '. تبقى كما هي وتظهر في «درجات تحتاج تصحيحاً».');
                else if (n.sheets) lines.push('كل الدرجات المرصودة تناسب القواعد الجديدة.');
                if (n.returned) lines.push('كشوف معتمدة تعود إلى الفروع لتصحيحها: ' + n.returned + '.');
                if (n.results) lines.push('نتائج محسوبة تحتاج إعادة حساب: ' + n.results + '.');
                if (n.final_branches) lines.push('فروع اعتُمدت نتائجها نهائياً ولا تتأثر: ' + n.final_branches + '.');
                return lines;
            },
            acConfirmPublish: async function () {
                var id = this.ac.publishing.id;
                this.acBegin('rulesets');
                var res = this.ac.publishing.apply ? await this.acReq('POST', '/rule-versions/' + id + '/apply') : await this.acReq('POST', '/rule-versions/' + id + '/publish');
                this.acEnd('rulesets');
                if (!res.ok) {
                    this.acFail('rulesets', res, 'تعذر نشر الإصدار.');
                    var errs = (res.data && res.data.errors) || [];
                    this.ac.validation = { versionId: id, errors: errs, warnings: [] };
                    return;
                }
                this.acDone('rulesets', res, 'تم نشر الإصدار.');
                await this.acLoadRuleSets();
            },
            acConfirmWithdraw: async function () {
                var f = this.ac.withdrawForm;
                if (!f.reason || f.reason.trim().length < 5) { this.ac.err.rulesets = 'اكتب سبب السحب (5 أحرف على الأقل) لتوثيقه.'; return; }
                this.acBegin('rulesets');
                var res = await this.acReq('POST', '/rule-versions/' + f.id + '/withdraw', { reason: f.reason });
                this.acEnd('rulesets');
                if (!res.ok) { this.acFail('rulesets', res, 'تعذر سحب الإصدار.'); return; }
                this.acDone('rulesets', res, 'تم سحب الإصدار إلى مسودة.');
                await this.acLoadRuleSets();
            },
            acRunCompare: async function () {
                var f = this.ac.compare;
                if (!f.a || !f.b || f.a === f.b) { this.ac.err.rulesets = 'اختر إصدارين مختلفين للمقارنة.'; return; }
                this.acBegin('rulesets');
                var res = await this.acReq('GET', '/rule-versions/compare?a=' + encodeURIComponent(f.a) + '&b=' + encodeURIComponent(f.b));
                this.acEnd('rulesets');
                if (!res.ok) { this.acFail('rulesets', res, 'تعذر إجراء المقارنة.'); return; }
                this.ac.compare.result = res.data.data || null;
            },
            acChangeLabel: function (change) { return { changed: 'تغيّر', added: 'مضاف', removed: 'محذوف' }[change] || change; },
            acPathLabel: function (path) {
                if (!path) return '';
                var parts = String(path).split('.');
                var self = this;
                var tail = function (list) { return list.filter(function (p) { return p !== 'terms' || list.length === 1; }).map(function (p) { return /^\d+$/.test(p) ? p : (PATH_LABELS[p] || TYPE_LABELS[p] || self.acFieldLabel(p)); }).join(' › '); };
                var subject = function (id) { var set = (self.ac.ruleSets || [])[0]; return (set && set.subjects && set.subjects[id]) || 'مقرر ' + id; };
                if (parts[0] === 'policy') return 'سياسة العام: ' + tail(parts.slice(1));
                if (parts[0] === 'rules') return ['مستوى ' + parts[1], subject(parts[2]), this.acTypeLabel(parts[3]), tail(parts.slice(4))].filter(Boolean).join(' › ');
                if (parts[0] === 'levels') return 'المستويات' + (parts[1] ? ' ' + parts[1] : '');
                if (parts[0] === 'expected_totals') return 'الإجمالي المتوقع › مستوى ' + (parts[1] || '');
                return tail(parts);
            },
            acShowValue: function (v, field) {
                if (v === null || v === undefined) return '—';
                if (v === true) return 'نعم';
                if (v === false) return 'لا';
                if (field && ['total_mark', 'total_max', 'mark', 'max', 'min'].indexOf(field) !== -1) return markFmt(v);
                if (field === 'percent_bp') return percentFmt(v);
                if (field === 'percent_display') return v + '%';
                if (field === 'outcome') return labelFor(OUTCOME_LABELS, v);
                if (field === 'status') return labelFor(SUBJECT_STATUS, v);
                if (field === 'grade_band' && typeof v === 'object') return v.label || v.key || '—';
                if (field === 'reason_codes' && Array.isArray(v)) return v.map(function (c) { return WARNING_LABELS[c] || c; }).join('، ');
                return typeof v === 'object' ? JSON.stringify(v) : String(v);
            },
            acOpenInEditor: async function (versionId) {
                this.currentSection = 'ac_editor';
                await this.acLoadEditor(versionId);
            },

            // ---------- rule editor grid (T089) + policy form (T093/T093a) ----------
            acLoadEditorScreen: async function () {
                await this.acEnsureYears();
                if (!this.ac.edRestored) {
                    var se = this.acPsGet('dash.rule_editor', { level: '', type: '', search: '', advanced: '' });
                    this.ac.ed.showAdvanced = se.advanced === '1';
                    if (se.level) this.ac.ed.level = Number(se.level);
                    if (se.type === 'REGULAR' || se.type === 'INTISAB') this.ac.ed.type = se.type;
                    this.ac.ed.search = se.search;
                    this.ac.edRestored = true;
                }
                this.ac.ruleSetYearId = this.ac.ruleSetYearId || this.acSavedYear() || this.ac.yearId;
                await this.acLoadRuleSets();
                var versions = this.acVersions();
                if (!this.ac.ed.versionId && versions.length) {
                    var draft = versions.filter(function (v) { return v.status === 'DRAFT'; })[0] || versions[0];
                    await this.acLoadEditor(draft.id);
                }
            },
            acEditorYearChanged: async function () {
                await this.acLoadRuleSets();
                var versions = this.acVersions();
                var ed = this.ac.ed;
                if (ed.versionId && versions.some(function (v) { return String(v.id) === String(ed.versionId); })) return;
                ed.versionId = null; ed.summary = null; ed.policy = null; ed.rows = [];
                if (versions.length) await this.acLoadEditor((versions.filter(function (v) { return v.status === 'DRAFT'; })[0] || versions[0]).id);
            },
            // A closed year is read-only: its rules, periods and subject names cannot be changed.
            acYearClosed: function (id) {
                var y = (this.ac.years || []).filter(function (x) { return String(x.id) === String(id); })[0];
                return !!y && !y.is_historical && (y.lifecycle === 'CLOSED' || !!y.is_locked);
            },
            acEditable: function () {
                return this.ac.ed.summary && this.ac.ed.summary.status === 'DRAFT' && this.hasPermission('rules.edit') && !this.acYearClosed(this.ac.ed.summary.academic_year_id);
            },
            acLoadEditor: async function (versionId) {
                if (!versionId) return;
                this.acBegin('editor');
                var res = await this.acReq('GET', '/rule-versions/' + versionId);
                this.acEnd('editor');
                if (!res.ok) { this.acFail('editor', res, 'تعذر تحميل الإصدار.'); return; }
                var d = res.data.data;
                var ed = this.ac.ed;
                ed.versionId = d.id;
                ed.summary = d;
                ed.policy = clone(d.policy) || {};
                ed.policyOrig = JSON.stringify(ed.policy);
                ed.levels = d.levels || {};
                ed.validation = d.validation || { errors: [], warnings: [] };
                ed.cellErrors = {};
                ed.generalErrors = [];
                ed.policyErrors = [];
                ed.importErrors = [];
                ed.expanded = null;
                var levelKeys = Object.keys(ed.levels).map(Number).sort();
                if (levelKeys.length && levelKeys.indexOf(Number(ed.level)) === -1) ed.level = levelKeys[0];
                ed.rows = this.acBuildRows(ed.levels);
                await this.acLoadSubjectsForGrid();
            },
            // The courses and rules form: upload the filled Excel file; on a refusal the listed rows are shown and nothing is saved.
            acUploadRulesForm: async function () {
                var ed = this.ac.ed;
                if (!ed.importFile || !ed.versionId) return;
                this.acBegin('editor');
                ed.importErrors = [];
                var body = new FormData();
                body.append('file', ed.importFile);
                var response;
                var data = {};
                try {
                    response = await fetch(BASE + '/rule-versions/' + ed.versionId + '/import', { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', body: body });
                    data = await response.json();
                } catch (e) {
                    this.acEnd('editor');
                    this.ac.err.editor = 'تعذر الاتصال بالخادم؛ تحقق من الشبكة ثم أعد المحاولة.';
                    return;
                }
                this.acEnd('editor');
                var res = { ok: response.ok && data.status !== 'error', status: response.status, data: data };
                if (!res.ok) {
                    ed.importErrors = (data.errors || []).filter(function (e) { return e && e.row !== undefined; });
                    this.acFail('editor', res, 'تعذر رفع النموذج.');
                    return;
                }
                this.acDone('editor', res, 'تم الاستيراد. راجع القواعد ثم انشرها.');
                ed.importFile = null;
                var input = document.querySelector('[data-ac-import-file]');
                if (input) input.value = '';
                await this.acLoadEditor(ed.versionId);
            },
            acBuildRows: function (levels) {
                var rows = [];
                var self = this;
                Object.keys(levels).forEach(function (level) {
                    (levels[level] || []).forEach(function (rule) { rows.push(self.acRowFromRule(Number(level), rule)); });
                });
                return rows;
            },
            acRowFromRule: function (level, rule) {
                var values = {};
                RULE_COLUMNS.forEach(function (c) { if (c.type === 'term') return; values[c.key] = rule[c.key] === undefined ? null : rule[c.key]; });
                values.terms = clone(rule.terms || []);
                values.combine_method = rule.combine_method || 'SUM_TERMS';
                var row = {
                    key: level + '.' + rule.subject_id + '.' + rule.enrollment_type,
                    level: level, subject_id: rule.subject_id, name: rule.name, official_code: rule.official_code,
                    enrollment_type: rule.enrollment_type, values: values, id: rule.id || null, row_version: rule.row_version || null, isNew: false
                };
                row.orig = JSON.stringify(values);
                return row;
            },
            acLoadSubjectsForGrid: async function () {
                var res = await this.acReq('GET', '/subjects' + (this.ac.ed.summary ? '?year_id=' + this.ac.ed.summary.academic_year_id : ''));
                if (!res.ok) { this.acFail('editor', res, 'تعذر تحميل المقررات.'); return; }
                var byLevel = {};
                (res.data.data || []).forEach(function (s) { (byLevel[s.level] = byLevel[s.level] || []).push(s); });
                this.ac.ed.subjectsForLevel = byLevel;
            },
            acRowsView: function () {
                var ed = this.ac.ed;
                var text = (ed.search || '').trim();
                return (ed.rows || []).filter(function (r) {
                    if (Number(r.level) !== Number(ed.level) || r.enrollment_type !== ed.type) return false;
                    return !text || String(r.name || '').indexOf(text) !== -1 || String(r.official_code || '').indexOf(text) !== -1;
                });
            },
            acLevelKeys: function () { return Object.keys(this.ac.ed.levels || {}).map(Number).sort(); },
            acLevelEmpty: function (lv) { return !((this.ac.ed.levels || {})[lv] || []).length && !(this.ac.ed.rows || []).some(function (r) { return Number(r.level) === Number(lv); }); },
            acRowDirty: function (row) { return row.isNew || JSON.stringify(row.values) !== row.orig; },
            acDirtyCount: function () { var self = this; return (this.ac.ed.rows || []).filter(function (r) { return self.acRowDirty(r); }).length; },
            acAvailableSubjects: function () {
                var ed = this.ac.ed;
                var taken = {};
                (ed.rows || []).forEach(function (r) { if (Number(r.level) === Number(ed.level) && r.enrollment_type === ed.type) taken[r.subject_id] = true; });
                return ((ed.subjectsForLevel || {})[ed.level] || []).filter(function (s) { return s.is_active && !taken[s.id]; });
            },
            acAddRow: function () {
                var ed = this.ac.ed;
                var id = Number(ed.newSubjectId);
                if (!id) { this.ac.err.editor = 'اختر المقرر المراد إضافة قاعدة له.'; return; }
                var subject = ((ed.subjectsForLevel || {})[ed.level] || []).filter(function (s) { return s.id === id; })[0];
                if (!subject) return;
                var values = {};
                RULE_COLUMNS.forEach(function (c) {
                    if (c.type === 'term') return;
                    values[c.key] = c.type === 'bool' ? false : (c.type === 'enum' && !c.nullable ? c.options[0][0] : null);
                });
                values.combine_method = 'SUM_TERMS';
                values.term_scheme = Number(ed.level) === 3 ? 'PERIODS' : 'SEMESTRAL';
                values.terms = this.acSchemeTerms(values.term_scheme);
                var row = {
                    key: ed.level + '.' + id + '.' + ed.type, level: Number(ed.level), subject_id: id, name: subject.name, official_code: subject.official_code,
                    enrollment_type: ed.type, values: values, id: null, row_version: null, isNew: true, orig: ''
                };
                ed.rows.push(row);
                ed.newSubjectId = '';
            },
            acCellError: function (row, field) { return this.ac.ed.cellErrors[row.key + '|' + field] || ''; },
            acRowHasErrors: function (row) {
                var prefix = row.key + '|';
                return Object.keys(this.ac.ed.cellErrors).some(function (k) { return k.indexOf(prefix) === 0; });
            },
            acTermsError: function (row) {
                var prefix = row.key + '|terms';
                var errs = this.ac.ed.cellErrors;
                return Object.keys(errs).filter(function (k) { return k.indexOf(prefix) === 0; }).map(function (k) { return errs[k]; });
            },
            acLiveErrorsFor: function (row) {
                var prefix = 'rules.' + row.key + '.';
                return ((this.ac.ed.validation || {}).errors || []).filter(function (e) { return e.path.indexOf(prefix) === 0 || e.path === 'rules.' + row.key; });
            },
            acRowSerialize: function (row) {
                var v = row.values;
                var out = { level: Number(row.level), subject_id: Number(row.subject_id), enrollment_type: row.enrollment_type };
                RULE_COLUMNS.forEach(function (c) {
                    if (c.type === 'term') return;
                    var value = v[c.key];
                    if (c.type === 'num' || c.type === 'int') {
                        out[c.key] = isEmpty(value) ? null : toNumber(value);
                    } else if (c.type === 'bool') {
                        out[c.key] = !!value;
                    } else {
                        out[c.key] = isEmpty(value) ? null : value;
                    }
                });
                // These four are required by the table on a new rule; the batch validator reports them per cell when empty.
                out.combine_method = v.combine_method || 'SUM_TERMS';
                out.terms = (v.terms || []).map(function (t) {
                    var term = { key: t.key, kind: t.kind };
                    if (!isEmpty(t.label)) term.label = t.label;
                    ['max_coursework', 'max_exam', 'min_total', 'min_exam'].forEach(function (f) { term[f] = isEmpty(t[f]) ? null : toNumber(t[f]); });
                    return term;
                });
                if (row.id && row.row_version) out.row_version = row.row_version;
                return out;
            },
            acSaveRules: async function () {
                var ed = this.ac.ed;
                var rows = (ed.rows || []).filter(this.acRowDirty.bind(this));
                if (!rows.length) { this.acNotice('editor', 'لا توجد تغييرات للحفظ.'); return; }
                if (rows.length > 100) { this.ac.err.editor = 'عدد القواعد المعدلة يتجاوز 100؛ احفظ على دفعات (بدّل المستوى أو صفة القيد ثم احفظ).'; return; }
                var batch = rows.map(this.acRowSerialize.bind(this));
                this.acBegin('editor');
                ed.cellErrors = {};
                ed.generalErrors = [];
                var res = await this.acReq('PUT', '/rule-versions/' + ed.versionId + '/rules', { rules: batch });
                this.acEnd('editor');
                if (!res.ok) {
                    if (res.status === 409) {
                        this.acFail('editor', res, 'عُدِّلت القواعد من مستخدم آخر.');
                        await this.acLoadEditor(ed.versionId);
                        return;
                    }
                    this.acMapErrors(rows, (res.data && res.data.errors) || []);
                    this.acFail('editor', res, 'تعذر حفظ القواعد.');
                    return;
                }
                var saved = (res.data.data && res.data.data.rules) || [];
                var self = this;
                rows.forEach(function (row) {
                    var hit = saved.filter(function (s) { return s.level === Number(row.level) && s.subject_id === Number(row.subject_id) && s.enrollment_type === row.enrollment_type; })[0];
                    if (hit) { row.id = hit.id; row.row_version = hit.row_version; }
                    row.isNew = false;
                    row.orig = JSON.stringify(row.values);
                });
                if (res.data.data && res.data.data.validation) ed.validation = res.data.data.validation;
                this.acDone('editor', res, 'تم حفظ ' + rows.length + ' قاعدة.');
                void self;
            },
            // batch error path rules.{index}.{field}[.terms...] -> cell key of the row at that index
            acMapErrors: function (rows, errors) {
                var ed = this.ac.ed;
                var self = this;
                var cells = {};
                var general = [];
                errors.forEach(function (e) {
                    var m = /^rules\.(\d+)\.(.+)$/.exec(e.path || '');
                    var row = m ? rows[Number(m[1])] : null;
                    if (!row) { general.push(self.acArabicize(e.message || 'خطأ غير محدد.')); return; }
                    var field = m[2];
                    var key = row.key + '|' + field;
                    var msg = self.acArabicize(e.message);
                    cells[key] = cells[key] ? cells[key] + ' / ' + msg : msg;
                });
                ed.cellErrors = cells;
                ed.generalErrors = general;
                // open the first row that has an error so the user lands on it
                var firstKey = Object.keys(cells)[0];
                if (firstKey) {
                    var rowKey = firstKey.split('|')[0];
                    var parts = rowKey.split('.');
                    ed.level = Number(parts[0]);
                    ed.type = parts[2];
                    if (firstKey.indexOf('|terms') !== -1) ed.expanded = rowKey;
                }
            },
            acToggleTerms: function (row) { this.ac.ed.expanded = this.ac.ed.expanded === row.key ? null : row.key; },
            acAddTerm: function (row) { row.values.terms.push({ key: '', kind: 'PERIOD', label: '', max_coursework: null, max_exam: null, min_total: null, min_exam: null }); },
            acRemoveTerm: function (row, index) { row.values.terms.splice(index, 1); },
            acDeleteNewRow: function (row) { this.ac.ed.rows = this.ac.ed.rows.filter(function (r) { return r !== row; }); },
            acRevertRow: function (row) {
                if (row.isNew) return this.acDeleteNewRow(row);
                row.values = JSON.parse(row.orig);
            },
            acRefreshValidation: async function () {
                var ed = this.ac.ed;
                if (!ed.versionId) return;
                this.acBegin('editor');
                var res = await this.acReq('POST', '/rule-versions/' + ed.versionId + '/validate');
                this.acEnd('editor');
                if (!res.ok) { this.acFail('editor', res, 'تعذر تشغيل التحقق.'); return; }
                ed.validation = res.data.data || { errors: [], warnings: [] };
                this.acNotice('editor', (ed.validation.errors || []).length ? 'يوجد ' + ed.validation.errors.length + ' خطأ يمنع النشر.' : 'لا أخطاء تمنع النشر.');
            },

            // ---------- delete a draft rule (contract gap a) ----------
            acAskDeleteRule: function (row) { this.ac.ed.confirmDelete = row.key; },
            acCancelDeleteRule: function () { this.ac.ed.confirmDelete = null; },
            acDeleteRule: async function (row) {
                var ed = this.ac.ed;
                if (!row.id) { this.acDeleteNewRow(row); ed.confirmDelete = null; return; }
                this.acBegin('editor');
                var res = await this.acReq('DELETE', '/rule-versions/' + ed.versionId + '/rules/' + row.id);
                this.acEnd('editor');
                ed.confirmDelete = null;
                if (!res.ok) {
                    this.acFail('editor', res, 'تعذر حذف القاعدة.');
                    if (res.status === 404 || res.status === 409) await this.acLoadEditor(ed.versionId);
                    return;
                }
                this.acDone('editor', res, 'تم حذف القاعدة من المسودة.');
                await this.acLoadEditor(ed.versionId);
            },

            // ---------- link a legacy course to a catalogue subject (contract gap d) ----------
            acLoadCourseLink: async function () {
                var f = this.ac.courseLink;
                this.acBegin('courselink');
                var res = await this.acReq('GET', '/courses-lookup' + (f.yearId ? '?year_id=' + encodeURIComponent(f.yearId) : ''));
                this.acEnd('courselink');
                if (!res.ok) { this.acFail('courselink', res, 'تعذر تحميل المقررات القديمة.'); return; }
                f.courses = res.data.data || [];
                f.loaded = true;
                f.courseId = '';
            },
            acCourseSubject: function (course) {
                var s = (this.ac.subjects || []).filter(function (x) { return x.id === course.subject_id; })[0];
                return s ? s.name : '';
            },
            acLinkCourse: async function () {
                var f = this.ac.courseLink;
                if (!f.courseId || !f.subjectId) { this.ac.err.courselink = 'اختر المقرر القديم والمقرر المراد الربط به.'; return; }
                if (!f.reason || f.reason.trim().length < 5) { this.ac.err.courselink = 'اكتب سبب الربط اليدوي (5 أحرف على الأقل) لتوثيقه.'; return; }
                this.acBegin('courselink');
                var res = await this.acReq('POST', '/courses/' + f.courseId + '/link-subject', { subject_id: Number(f.subjectId), reason: f.reason });
                this.acEnd('courselink');
                if (!res.ok) { this.acFail('courselink', res, 'تعذر ربط المقرر.'); return; }
                this.acDone('courselink', res, 'تم ربط المقرر القديم بالكتالوج.');
                f.reason = ''; f.subjectId = '';
                await this.acLoadCourseLink();
            },

            // ---------- simulator (T100) ----------
            acLoadSimulatorScreen: async function () {
                await this.acEnsureYears();
                if (!this.ac.simRestored) {
                    var ss = this.acPsGet('dash.rule_simulator', { level: '', type: '', round: '', caseQ: '' });
                    if (ss.level) this.ac.sim.level = ss.level;
                    if (ss.type === 'REGULAR' || ss.type === 'INTISAB') this.ac.sim.type = ss.type;
                    if (ss.round && ROUND_LABELS[ss.round]) this.ac.sim.round = ss.round;
                    this.ac.sim.caseQ = ss.caseQ;
                    this.ac.simRestored = true;
                }
                this.ac.ruleSetYearId = this.ac.ruleSetYearId || this.acSavedYear() || this.ac.yearId;
                await this.acLoadRuleSets();
                var versions = this.acVersions();
                if (!this.ac.sim.versionId && versions.length) this.ac.sim.versionId = versions[0].id;
                var levels = await this.acReq('GET', '/study-levels');
                if (levels.ok) this.ac.studyYears = levels.data.data || [];
                await this.acLoadCases();
            },
            // Turns the pasted text into the marks map. Accepts {"3101": {...}}, a fixture with a "subjects" key, and a bare number per subject (total only).
            acCasesShown: function () {
                var text = (this.ac.sim.caseQ || '').trim();
                return (this.ac.sim.cases || []).filter(function (c) { return !text || String(c.name || '').indexOf(text) !== -1; });
            },
            acParseMarks: function (text) {
                var raw = (text === undefined ? this.ac.sim.marksText : text) || '';
                if (!raw.trim()) return { error: 'الصق درجات الطالب بصيغة JSON: رمز المقرر ثم درجاته.' };
                var obj;
                try { obj = JSON.parse(raw); } catch (e) { return { error: 'صيغة الدرجات غير مقروءة: تأكد أنها JSON سليم (أقواس وفواصل وعلامات تنصيص مزدوجة).' }; }
                if (!obj || typeof obj !== 'object' || Array.isArray(obj)) return { error: 'الدرجات يجب أن تكون كائناً مفاتيحه رموز المقررات.' };
                var meta = {};
                if (obj.subjects && typeof obj.subjects === 'object' && !Array.isArray(obj.subjects)) {
                    ['level', 'enrollment_type', 'round'].forEach(function (k) { if (obj[k] !== undefined) meta[k] = obj[k]; });
                    obj = obj.subjects;
                }
                var marks = {};
                var keys = Object.keys(obj);
                if (!keys.length) return { error: 'لا توجد مقررات في الدرجات الملصوقة.' };
                for (var i = 0; i < keys.length; i++) {
                    var k = keys[i];
                    if (!/^\d+$/.test(k)) return { error: 'مفتاح المقرر «' + k + '» يجب أن يكون الرمز الرسمي أو رقم المقرر (أرقام فقط).' };
                    var v = obj[k];
                    if (typeof v === 'number' || (typeof v === 'string' && v.trim() !== '' && !isNaN(Number(v)))) v = { total_only: Number(v) };
                    if (!v || typeof v !== 'object' || Array.isArray(v)) return { error: 'درجات المقرر ' + k + ' يجب أن تكون كائناً أو رقماً.' };
                    marks[k] = v;
                }
                return { marks: marks, meta: meta };
            },
            acApplyMarksMeta: function () {
                var parsed = this.acParseMarks();
                if (parsed.error) { this.ac.err.simulator = parsed.error; return; }
                var s = this.ac.sim, m = parsed.meta;
                if (m.level !== undefined) s.level = String(m.level);
                if (m.enrollment_type) s.type = m.enrollment_type;
                if (m.round) s.round = m.round;
                this.ac.err.simulator = '';
                this.acNotice('simulator', Object.keys(m).length ? 'قُرئ المستوى وصفة القيد والدور من النص الملصوق.' : 'الدرجات سليمة الصيغة (' + Object.keys(parsed.marks).length + ' مقرر).');
            },
            acSimInput: function () {
                var s = this.ac.sim;
                var parsed = this.acParseMarks();
                if (parsed.error) { this.ac.err.simulator = parsed.error; return null; }
                if (!s.level) { this.ac.err.simulator = 'اختر المستوى.'; return null; }
                return { level: Number(s.level), enrollment_type: s.type, round: s.round, marks: parsed.marks, flags: { medical_report: !!s.medical } };
            },
            acSimStore: function (data) {
                var s = this.ac.sim;
                s.result = data.result || null;
                s.resultVersion = data.version || null;
                s.compareResult = data.compare_with ? data.compare_with.result : null;
                s.compareVersion = data.compare_with ? data.compare_with.version : null;
                s.differences = data.differences || [];
            },
            acSimulate: async function () {
                var s = this.ac.sim;
                if (!s.versionId) { this.ac.err.simulator = 'اختر الإصدار المراد المحاكاة عليه.'; return; }
                if (s.compareId && String(s.compareId) === String(s.versionId)) { this.ac.err.simulator = 'اختر إصدارين مختلفين للمقارنة.'; return; }
                var body = this.acSimInput();
                if (!body) return;
                var vid = s.versionId, cmp = s.compareId;
                this.acBegin('simulator');
                var res;
                try { res = await this.acReq('POST', '/rule-versions/' + vid + '/simulate' + (cmp ? '?compare_with=' + cmp : ''), body); }
                finally { this.acEnd('simulator'); }
                if (!res.ok) { s.result = null; s.compareResult = null; this.acFail('simulator', res, 'تعذر تشغيل المحاكاة.'); return; }
                this.acSimStore(res.data.data || {});
                s.caseRun = null;
                this.acNotice('simulator', 'تمت المحاكاة دون حفظ أي شيء.');
            },
            acSimSubjects: function () {
                var s = this.ac.sim;
                var a = (s.result && s.result.subjects) || [];
                var b = (s.compareResult && s.compareResult.subjects) || [];
                var byKey = {};
                a.forEach(function (x) { byKey[x.subject_key] = { key: x.subject_key, code: x.official_code, name: x.name, a: x, b: null }; });
                b.forEach(function (x) { byKey[x.subject_key] = byKey[x.subject_key] || { key: x.subject_key, code: x.official_code, name: x.name, a: null, b: null }; byKey[x.subject_key].b = x; });
                return Object.keys(byKey).map(function (k) { return byKey[k]; });
            },
            acSimChanged: function (row, field) { return !!(row.a && row.b) && JSON.stringify(row.a[field]) !== JSON.stringify(row.b[field]); },
            acSimDiffLabel: function (field) {
                return { total_mark: 'المجموع', total_max: 'النهاية الكبرى', percent_bp: 'النسبة', percent_display: 'النسبة المعروضة', outcome: 'النتيجة', passed_all_subjects: 'النجاح في كل المقررات', grade_band: 'التقدير',
                    second_round_eligible: 'أهلية الدور الثاني', absence_limit: 'حد الغياب', absence_blocks_second_round: 'الغياب يمنع الدور الثاني', status: 'حالة المقرر', mark: 'الدرجة',
                    max: 'الكبرى', min: 'الصغرى', raised: 'الرفع', reason_codes: 'أسباب الحالة' }[field] || field;
            },
            acLoadCases: async function () {
                this.acBegin('simcases');
                var res = await this.acReq('GET', '/simulation-cases');
                this.acEnd('simcases');
                if (!res.ok) { this.acFail('simcases', res, 'تعذر تحميل الحالات المحفوظة.'); return; }
                this.ac.sim.cases = res.data.data || [];
                this.ac.sim.casesLoaded = true;
            },
            acExpectedFrom: function (result) {
                return {
                    total_mark: result.total_mark, total_max: result.total_max, percent_bp: result.percent_bp, percent_display: result.percent_display,
                    grade_band: result.grade_band ? result.grade_band.key : null, outcome: result.outcome
                };
            },
            acSaveCase: async function () {
                var s = this.ac.sim;
                if (!s.caseName || !s.caseName.trim()) { this.ac.err.simcases = 'اكتب اسماً للحالة.'; return; }
                var body = this.acSimInput();
                if (!body) { this.ac.err.simcases = this.ac.err.simulator; return; }
                if (s.saveExpected && !s.result) { this.ac.err.simcases = 'شغّل المحاكاة أولاً ليُحفظ ناتجها كنتيجة متوقعة، أو ألغِ حفظ النتيجة المتوقعة.'; return; }
                body.name = s.caseName.trim();
                if (s.saveExpected) body.expected = this.acExpectedFrom(s.result);
                this.acBegin('simcases');
                var res = await this.acReq('POST', '/simulation-cases', body);
                this.acEnd('simcases');
                if (!res.ok) { this.acFail('simcases', res, 'تعذر حفظ الحالة.'); return; }
                this.acDone('simcases', res, 'تم حفظ الحالة.');
                s.caseName = '';
                await this.acLoadCases();
            },
            acLoadCaseIntoForm: function (c) {
                var s = this.ac.sim;
                s.level = String(c.level); s.type = c.enrollment_type; s.round = c.round;
                s.medical = !!(c.flags && c.flags.medical_report);
                s.marksText = JSON.stringify(c.marks || {}, null, 2);
                s.result = null; s.compareResult = null; s.caseRun = null;
                this.ac.err.simulator = '';
                this.acNotice('simulator', 'حُمّلت الحالة «' + c.name + '» في النموذج.');
            },
            acRunCase: async function (c) {
                var s = this.ac.sim;
                if (!s.versionId) { this.ac.err.simcases = 'اختر الإصدار المراد تشغيل الحالة عليه (من نموذج المحاكاة).'; return; }
                var cid = c.id, cmp = s.compareId;
                this.acBegin('simcases');
                var res = await this.acReq('POST', '/simulation-cases/' + cid + '/run' + (cmp ? '?compare_with=' + cmp : ''), { version_id: Number(s.versionId) });
                this.acEnd('simcases');
                if (!res.ok) { this.acFail('simcases', res, 'تعذر تشغيل الحالة.'); return; }
                var d = res.data.data || {};
                this.acSimStore(d);
                s.caseRun = { id: c.id, name: c.name, matches: !!d.matches_expected, mismatches: d.mismatches || [], hasExpected: !!c.expected };
                this.acNotice('simcases', d.matches_expected ? 'نتيجة الحالة تطابق المتوقع.' : 'نتيجة الحالة تخالف المتوقع في: ' + (d.mismatches || []).map(this.acSimDiffLabel).join('، ') + '.');
            },
            acAskDeleteCase: function (c) { if (c.is_golden) { this.ac.err.simcases = 'حالة الاختبار المرجعية لا تُحذف.'; return; } this.ac.sim.deletingCase = c.id; },
            acDeleteCase: async function (c) {
                if (c.is_golden) { this.ac.err.simcases = 'حالة الاختبار المرجعية لا تُحذف.'; return; }
                this.acBegin('simcases');
                var res = await this.acReq('DELETE', '/simulation-cases/' + c.id);
                this.acEnd('simcases');
                this.ac.sim.deletingCase = null;
                if (!res.ok) { this.acFail('simcases', res, 'تعذر حذف الحالة.'); if (res.status === 404) await this.acLoadCases(); return; }
                this.acDone('simcases', res, 'تم حذف الحالة.');
                await this.acLoadCases();
            },
            acImpactPreview: async function () {
                var s = this.ac.sim;
                var imp = s.impact;
                imp.result = null; imp.message = '';
                if (!s.versionId || !imp.against) { this.ac.err.simulator = 'اختر الإصدار المقترح (أعلاه) والإصدار المرجعي لمعاينة الأثر.'; return; }
                var vid = s.versionId;
                var payload = { against_version_id: Number(imp.against) };
                if (s.level) payload.level = Number(s.level);
                this.acBegin('simulator');
                var res = await this.acReq('POST', '/rule-versions/' + vid + '/impact-preview', payload);
                this.acEnd('simulator');
                if (res.status === 501) { imp.message = 'معاينة الأثر على النتائج المخزنة متاحة بعد ربط الدرجات.'; return; }
                if (!res.ok) { this.acFail('simulator', res, 'تعذر تشغيل معاينة الأثر.'); return; }
                imp.result = res.data.data || null;
            },

            // ---------- enrollments ledger (T114, read-only) ----------
            // Filters are loaded quietly: a user holding only enrollments.view cannot read years or branches and simply gets no such filter.
            acLoadLedgerScreen: async function () {
                var f = this.ac.ledger;
                if (!f.restored) {
                    var sl = this.acPsGet('dash.enrollments_ledger', { year_id: '', branch_id: '', level: '', status: '', q: '', include_voided: '' });
                    f.filters = { year_id: sl.year_id, branch_id: sl.branch_id, level: sl.level, status: sl.status, q: sl.q, include_voided: sl.include_voided === 'true' || sl.include_voided === '1' };
                    f.restored = true;
                }
                if (!f.years.length) {
                    var y = await this.acReq('GET', '/years?include_historical=1');
                    if (y.ok) f.years = y.data.data || [];
                }
                if (!f.branches.length) {
                    var b = await this.acReq('GET', '/branches-lookup');
                    if (b.ok) f.branches = b.data.data || [];
                }
                if (!this.ac.studyYears.length) {
                    var l = await this.acReq('GET', '/study-levels');
                    if (l.ok) this.ac.studyYears = l.data.data || [];
                }
                await this.acLoadLedger(1);
            },
            acLedgerQuery: function (page) {
                var f = this.ac.ledger.filters;
                var q = ['page=' + page, 'per_page=' + this.ac.ledger.meta.per_page];
                ['year_id', 'branch_id', 'level', 'status', 'q'].forEach(function (k) { if (f[k]) q.push(k + '=' + encodeURIComponent(f[k])); });
                if (f.include_voided) q.push('include_voided=1');
                return q.join('&');
            },
            acLoadLedger: async function (page) {
                var f = this.ac.ledger;
                var p = page || 1;
                f.studentRows = null;
                this.acBegin('ledger');
                var res = await this.acReq('GET', '/enrollments?' + this.acLedgerQuery(p));
                this.acEnd('ledger');
                if (!res.ok) { this.acFail('ledger', res, 'تعذر تحميل سجل القيد.'); return; }
                this.acSaveLedgerFilter();
                f.rows = res.data.data || [];
                f.meta = res.data.meta || f.meta;
                f.loaded = true;
            },
            acLedgerPage: function (delta) {
                var m = this.ac.ledger.meta;
                var next = m.current_page + delta;
                if (next < 1 || next > m.last_page) return;
                return this.acLoadLedger(next);
            },
            acLoadStudentLedger: async function () {
                var f = this.ac.ledger;
                var id = parseInt(f.studentId, 10);
                if (!id) { this.ac.err.ledger = 'اكتب رقم الطالب الداخلي (المعرّف) لعرض قيوده.'; return; }
                this.acBegin('ledger');
                var res = await this.acReq('GET', '/students/' + id + '/enrollments');
                this.acEnd('ledger');
                if (!res.ok) { f.studentRows = null; this.acFail('ledger', res, 'تعذر تحميل قيود الطالب.'); return; }
                f.studentRows = res.data.data || [];
                if (!f.studentRows.length) this.acNotice('ledger', 'لا توجد قيود لهذا الطالب.');
            },
            acLoadLedgerReview: async function () {
                var f = this.ac.ledger;
                this.acBegin('ledger');
                var res = await this.acReq('GET', '/enrollments/review');
                this.acEnd('ledger');
                if (res.status === 403) { f.reviewForbidden = true; f.review = null; this.acFail('ledger', res, 'قائمة استثناءات التعبئة متاحة للإدارة المركزية فقط.'); return; }
                if (!res.ok) { this.acFail('ledger', res, 'تعذر تحميل استثناءات التعبئة.'); return; }
                f.review = res.data.data || [];
            },
            acLedgerStudent: function (row) { return row.student_name || ('طالب رقم ' + row.student_id); },

            // policy form
            acP: function (path) {
                var node = this.ac.ed.policy;
                var parts = path.split('.');
                for (var i = 0; i < parts.length; i++) {
                    if (node === null || node === undefined || typeof node !== 'object') return '';
                    node = node[parts[i]];
                }
                return node === null || node === undefined ? '' : node;
            },
            acSetP: function (path, raw, type) {
                var root = this.ac.ed.policy;
                var parts = path.split('.');
                var value;
                if (type === 'bool') value = !!raw;
                else if (type === 'int' || type === 'intnull' || type === 'num') value = isEmpty(raw) ? null : toNumber(raw);
                else value = isEmpty(raw) ? null : raw;
                var node = root;
                for (var i = 0; i < parts.length - 1; i++) {
                    if (node[parts[i]] === null || typeof node[parts[i]] !== 'object') node[parts[i]] = {};
                    node = node[parts[i]];
                }
                var last = parts[parts.length - 1];
                // empty optional value: remove the key (unknown/null keys are rejected for some fields); intnull keeps null ("no limit")
                if (value === null && type !== 'intnull') delete node[last];
                else node[last] = value;
            },
            acPolicyDirty: function () { return this.ac.ed.policy !== null && JSON.stringify(this.ac.ed.policy) !== this.ac.ed.policyOrig; },
            acPolicyError: function (prefix) {
                return ((this.ac.ed.validation || {}).errors || []).filter(function (e) { return (e.path || '').indexOf('policy.' + prefix) === 0; }).map(function (e) { return e.message; });
            },
            acPolicyTabErrors: function () {
                return ((this.ac.ed.validation || {}).errors || []).filter(function (e) { return (e.path || '').indexOf('policy') === 0; });
            },
            acBands: function () {
                var bands = (this.ac.ed.policy && this.ac.ed.policy.grade_bands) || [];
                return bands.map(function (b, i) {
                    var next = bands[i + 1];
                    var toBp = next && !isEmpty(next.from_bp) ? Number(next.from_bp) - 1 : (i === bands.length - 1 ? 10000 : null);
                    return { band: b, index: i, to_bp: toBp };
                });
            },
            acBp: function (bp) { return isEmpty(bp) || isNaN(Number(bp)) ? '—' : (Number(bp) / 100).toFixed(2).replace(/\.00$/, '') + '%'; },
            acAddBand: function () {
                var policy = this.ac.ed.policy;
                policy.grade_bands = policy.grade_bands || [];
                policy.grade_bands.push({ key: '', label: '', from_bp: policy.grade_bands.length ? null : 0 });
            },
            acRemoveBand: function (index) { this.ac.ed.policy.grade_bands.splice(index, 1); },
            // Stored in hundredths (88000); shown and typed in marks (880). Conversion happens only here.
            acExpectedTotal: function (level) { var t = this.ac.ed.policy && this.ac.ed.policy.expected_totals; return t && !isEmpty(t[level]) ? markFmt(t[level]) : ''; },
            acSetExpectedTotal: function (level, raw) {
                var policy = this.ac.ed.policy;
                policy.expected_totals = policy.expected_totals || {};
                if (isEmpty(raw)) delete policy.expected_totals[level];
                else { var n = Number(raw); policy.expected_totals[level] = isNaN(n) ? raw : Math.round(n * 100); }
                if (!Object.keys(policy.expected_totals).length) delete policy.expected_totals;
            },
            acCentralHas: function (key) { var c = this.ac.ed.policy && this.ac.ed.policy.central_approval; return !!(c && (c.required_period_keys || []).indexOf(key) !== -1); },
            acCentralToggle: function (key, on) {
                var policy = this.ac.ed.policy;
                policy.central_approval = policy.central_approval || { required_period_keys: [] };
                var list = policy.central_approval.required_period_keys || [];
                list = list.filter(function (k) { return k !== key; });
                if (on) list.push(key);
                policy.central_approval.required_period_keys = list;
            },
            acSavePolicy: async function () {
                var ed = this.ac.ed;
                if (!ed.summary) return;
                this.acBegin('policy');
                var res = await this.acReq('PUT', '/rule-versions/' + ed.versionId + '/policy', { policy: ed.policy, row_version: ed.summary.row_version, reason: ed.policyReason || null });
                this.acEnd('policy');
                if (!res.ok) {
                    if (res.status === 409) {
                        this.acFail('policy', res, 'عُدِّلت سياسة العام من مستخدم آخر؛ أُعيد التحميل.');
                        await this.acLoadEditor(ed.versionId);
                        return;
                    }
                    var selfP = this;
                    ed.policyErrors = ((res.data && res.data.errors) || []).map(function (e) { return selfP.acArabicize(e.message); });
                    this.acFail('policy', res, 'تعذر حفظ السياسة.');
                    return;
                }
                var d = res.data.data || {};
                ed.summary.row_version = d.row_version || ed.summary.row_version;
                ed.policyOrig = JSON.stringify(ed.policy);
                ed.policyErrors = [];
                if (d.validation) ed.validation = d.validation;
                ed.policyReason = '';
                this.acDone('policy', res, 'تم حفظ سياسة العام.');
            },

            // ---------- branch exam codes 201..320 (branch_exam_codes.manage; the server is the authority) ----------
            acLoadExamCodes: async function () {
                if (!this.hasPermission('branches.view') && !this.hasPermission('branch_exam_codes.manage')) return;
                this.acBegin('examCodes');
                var res = await this.acReq('GET', '/branch-exam-codes');
                this.acEnd('examCodes');
                if (!res.ok) { this.acFail('examCodes', res, 'تعذر تحميل الرموز الامتحانية للفروع.'); return; }
                var d = res.data.data || {};
                this.ac.ec.rows = d.branches || [];
                this.ac.ec.official = d.official || [];
                this.ac.ec.loaded = true;
                this.ac.ec.edits = {};
                this.ac.ec.reasons = {};
                this.ac.ec.rowErr = {};
            },
            acExamCodeValue: function (row) {
                var v = this.ac.ec.edits[row.id];
                return v === undefined ? (row.exam_center_code === null || row.exam_center_code === undefined ? '' : String(row.exam_center_code)) : v;
            },
            acExamCodeDirty: function (row) {
                var v = String(this.acExamCodeValue(row)).trim();
                var cur = row.exam_center_code === null || row.exam_center_code === undefined ? '' : String(row.exam_center_code);
                return v !== cur;
            },
            acUseExamSuggestion: function (row) {
                if (row.suggestion) this.ac.ec.edits[row.id] = String(row.suggestion.code);
            },
            acSaveExamCode: async function (row) {
                var raw = String(this.acExamCodeValue(row)).trim();
                var code = null;
                if (raw !== '') {
                    if (!/^\d+$/.test(raw) || Number(raw) < 201 || Number(raw) > 320) {
                        this.ac.ec.rowErr[row.id] = 'رمز الامتحان يجب أن يكون رقماً صحيحاً بين 201 و320.';
                        return;
                    }
                    code = Number(raw);
                }
                var reason = (this.ac.ec.reasons[row.id] || '').trim();
                this.ac.ec.rowErr[row.id] = '';
                this.ac.ec.saving = row.id;
                var res = await this.acReq('PUT', '/branch-exam-codes/' + row.id, { exam_center_code: code, reason: reason || null });
                this.ac.ec.saving = null;
                if (!res.ok) {
                    var m = this.acMsg(res, 'تعذر حفظ الرمز الامتحاني.');
                    if (res.status === 422 && res.data && res.data.code === 'EXAM_CODE_DUPLICATE') m += ' اختر رمزاً غير مستخدم.';
                    this.ac.ec.rowErr[row.id] = m;
                    this.showToast(m);
                    return;
                }
                this.acDone('examCodes', res, 'تم تحديث الرمز الامتحاني للفرع.');
                await this.acLoadExamCodes();
                if (typeof this.loadBranchOperations === 'function') { try { this.loadBranchOperations(); } catch (e) { /* best effort */ } }
            }
        };
    }

    window.academicStructureMixin = academicStructureMixin;
})();
