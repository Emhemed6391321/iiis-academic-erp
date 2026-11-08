# Contract: قوالب الإكسل (template_version = 1)

كل قالب: ورقة `البيانات` (الصف 1 رؤوس ثابتة بالإنجليزية + سطر وصف عربي مخفي)، ورقة `تعليمات`، ورقة `الرموز` (من `import_code_maps` الحالية)، وخلية إصدار القالب. أعمدة الأرقام الطويلة والرقم القديم مهيأة بتنسيق نص. تُقبل ملفات CSV UTF-8 بالرؤوس نفسها.

## students
`identity_national_id`, `identity_passport`, `identity_admin_no`, `legacy_study_number`, `full_name_ar`, `first_name`, `father_name`, `grandfather_name`, `family_name`, `mother_name`, `gender_code` (1/2), `birth_date` (إلزامي - قرار العميل H-4), `birth_place`, `nationality`, `phone`, `address`, `status_note`.

## enrollments
`student_key` (وطني|جواز|إداري|قديم بهذه الأولوية)، `academic_year` (مثل 2018-2019)، `study_level` (1..3)، `branch_code` (201..320 أو تاريخي)، `enrollment_type_code` (1 نظامي، 2 انتساب)، `section_code` (1)، `seat_number`, `annual_status`, `official_result` (ناجح/راسب/…)، `official_percentage` (اختياري، للمقارنة فقط)، `official_total`.

## marks
`student_key`, `academic_year`, `study_level`, `subject_code` (1101..3112) أو `subject_name_historical` + `subject_max_mark` للقديم، `term` (S1|S2|ANNUAL), `round` (1 أول|2 ثانٍ|…)، `coursework_mark`, `exam_mark`, `absence_flag` (0|A|B|C: بعذر/بلا عذر/غش)، لا أعمدة مجاميع أو نسب مُدخلة (المبدأ V).

قبول قالب بإصدار أقدم: تُقارن الأعمدة المطلوبة؛ ناقص = رفض قبل أي معالجة برسالة تذكر العمود.
