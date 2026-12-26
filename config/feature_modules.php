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
        'textbook_store' => ['label' => 'مخزن الكتب المدرسية', 'owner' => '012'],
        'video_portal' => ['label' => 'الفيديوهات', 'owner' => '013'],
        'digital_books' => ['label' => 'المكتبة الرقمية', 'owner' => '018'],
        'warehouse' => ['label' => 'المخازن والجرد', 'owner' => '021'],
        'task_boards' => ['label' => 'لوحة المهام', 'owner' => '022'],
    ],

    // While a module is closed, its code is asked of the general manager too (App\Support\Modules\ModuleCode). Empty: no code.
    // php artisan error-portal:hash makes the hash; put it in .env in single quotes.
    'code_hashes' => [
        'teachers_affairs' => (string) env('TEACHERS_ACCESS_CODE_HASH', ''),
    ],
];
