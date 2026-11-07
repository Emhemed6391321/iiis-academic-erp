<?php

/*
 | Feature 003 T086/T087 / quickstart: named simulation cases seeded with the rule packs.
 | The reference transcript of 2023-2024 (second round, level 3): marks are keyed by OFFICIAL subject code and carry totals only
 | (the coursework/exam split of the paper transcript is unknown, hence EXAM_SPLIT_UNKNOWN in the engine trace).
 | 'expected' is the golden outcome (517 of 880 = 58.75 percent, acceptable); the case is flagged golden and cannot be deleted.
 */
return [
    [
        'name' => 'كشف 2023-2024 المرجعي',
        'level' => 3,
        'enrollment_type' => 'REGULAR',
        'round' => 'SECOND',
        'marks' => [
            3101 => ['total_only' => 48],
            3102 => ['total_only' => 48],
            3103 => ['total_only' => 50],
            3104 => ['total_only' => 48],
            3105 => ['total_only' => 40],
            3106 => ['total_only' => 23],
            3107 => ['total_only' => 29],
            3108 => ['total_only' => 42],
            3109 => ['total_only' => 41],
            3110 => ['total_only' => 43],
            3111 => ['total_only' => 49],
            3112 => ['total_only' => 56],
        ],
        'flags' => ['medical_report' => false],
        'expected' => [
            'total_mark' => 51700,
            'total_max' => 88000,
            'percent_bp' => 5875,
            'percent_display' => '58.75',
            'grade_band' => 'ACCEPTABLE',
            'outcome' => 'PASSED',
        ],
        'is_golden' => true,
    ],
];
