# Catalog of Report Definitions (contract) — 008

| code | القصة | المصدر | الحاجز | النطاق | ملاحظة |
|---|---|---|---|---|---|
| comparison.branches | US1 | `result_aggregates` | معتمد فقط (+أولي اختياري) | مركزي | |
| comparison.years | US1 | `result_aggregates` | معتمد | الفرع/مركزي | فرق عن العام السابق |
| comparison.subjects | US1 | `subject_result_aggregates` | معتمد | الفرع/مركزي | |
| gender | US2 | `result_aggregates` | معتمد | الفرع/مركزي | الجنسان = الإجمالي |
| subjects | US3 | `subject_result_aggregates` | معتمد | الفرع/مركزي | قاسم صفري «لا ينطبق» |
| grade-bands | US4 | `result_aggregates` | معتمد | الفرع/مركزي | نطاقات حزمة العام؛ 100% |
| top-students | US4/US5 | حي (results) | اعتماد مركزي | الفرع/مركزي | research R3 |
| lists.passed / failed | US5 | حي | اعتماد مركزي إلزامي للفرع | الفرع/مركزي | تدقيق عند التصدير |
| lists.general-result | US5 | حي | اعتماد نهائي للفرع | الفرع | |
| admin.absence | US6 | حي (marks) | — | الفرع/مركزي | |
| admin.zeros | US6 | حي | — | الفرع/مركزي | يميّز الغياب |
| admin.completion | US6 | حي (mark_sheets) | — | الفرع/مركزي | |
| admin.outliers | US6 | حي (PHP بالدفعات) | — | يتطلب فرعاً وعاماً | حد قابل للضبط |
| admin.student-counts / struggling / marks-sheet | US6 | حي | — | الفرع/مركزي | |
| periodic | US7 | `periodic_branch_reports` | — | الفرع/مركزي | غير مسجل / متأخر |
| reconciliation.post-promotion | FR-009 | حي | اعتماد مركزي | مركزي | |

مستبعد: الإنذار المبكر (FR-016).
