<?php

/*
 | Feature (module) switches (feature 004 owns them, INTEGRATION 2).
 | Every key listed here is CLOSED unless administrative_settings key `modules.feature_switches` (a JSON map
 | {"key": true}) explicitly opens it. A missing row, a corrupt value or a database error all mean "closed".
 | Opening a key is a deliberate super_admin action after acceptance (PUT /api/v1/system/feature-switches/{key}).
 | The legacy code constant ModuleStateController::CLOSED_MODULES is a separate mechanism and is never edited here.
 */
return [
    'keys' => [
        'marks_entry' => ['label' => 'رصد الدرجات والاعتماد المرحلي', 'owner' => '004'],
        'results_rollover' => ['label' => 'النتائج والترحيل السنوي', 'owner' => '005'],
        'official_documents' => ['label' => 'الوثائق الرسمية', 'owner' => '006'],
        'historical_import' => ['label' => 'استيراد السجلات التاريخية', 'owner' => '007'],
        'reports_statistics' => ['label' => 'التقارير والإحصاءات', 'owner' => '008'],
        'results_lookup' => ['label' => 'الاستعلام العام عن النتائج', 'owner' => '005'],
        'term_cards_lookup' => ['label' => 'الاستعلام العام عن بطاقة الفصل الأول والفترة الأولى', 'owner' => '006'],
        'teachers_affairs' => ['label' => 'شؤون المعلمين', 'owner' => '010'],
    ],
];
