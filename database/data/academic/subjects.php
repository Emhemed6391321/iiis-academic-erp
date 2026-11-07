<?php

/*
 | Feature 003 / data-model 4.2 / research R8 / minutes "جدول رموز المقررات المعتمدة (من 2018م)".
 | Subject identity = official_code (1101..3112); a rename keeps the identity (names live in subject_year_names).
 | Pre-2018 subjects that do not map by a genuine rename are LEGACY with an internal code (Q-007c).
 */
return [
    // Official names per suffix (101..112) and level. 108 differs per level (السيرة / الخلفاء / الأمويين والعباسيين).
    'official_names' => [
        101 => 'القرآن الكريم وأحكام التجويد',
        102 => 'التفسير',
        103 => 'العقيدة',
        104 => 'الفقه',
        105 => 'أصول الفقه',
        106 => 'علوم الحديث',
        107 => 'منهج الدعوة',
        108 => [1 => 'السيرة النبوية', 2 => 'تاريخ الخلفاء الراشدين', 3 => 'تاريخ الدولة الأموية والعباسية'],
        109 => 'الدراسات اللغوية',
        110 => 'الدراسات الأدبية',
        111 => 'الحاسوب',
        112 => 'اللغة الإنجليزية',
    ],

    // Course code prefix -> suffix within the level block (research R8 mapping; courses keep their codes).
    'course_code_prefixes' => [
        'QRN' => 1, 'TAF' => 2, 'AQD' => 3, 'FQH' => 4, 'USL' => 5, 'HAD' => 6,
        'DAW' => 7, 'HIS' => 8, 'LNG' => 9, 'LIT' => 10, 'CMP' => 11, 'ENG' => 12,
    ],

    // Renames of the SAME subject before 2018 (identity kept; SEED_ASSUMPTION review item).
    'renames' => [
        ['suffix' => 101, 'old_name' => 'القرآن الكريم وأحكامه', 'years' => ['2015-2016', '2016-2017', '2017-2018']],
        ['suffix' => 105, 'old_name' => 'أصول الفقه وقواعده', 'years' => ['2015-2016', '2016-2017', '2017-2018']],
    ],

    // Pre-2018 subjects with no official code (not a rename of a current subject). Level and years to be confirmed.
    'legacy' => [
        ['internal_code' => 'LEG-FIQH-MUQARAN', 'name' => 'الفقه المقارن', 'level' => 3, 'years' => ['2015-2016', '2016-2017']],
        ['internal_code' => 'LEG-NAHW-SARF', 'name' => 'النحو والصرف', 'level' => 3, 'years' => ['2015-2016', '2016-2017']],
        ['internal_code' => 'LEG-ADAB-ARABI', 'name' => 'الأدب العربي', 'level' => 3, 'years' => ['2015-2016', '2016-2017']],
        ['internal_code' => 'LEG-TARIKH', 'name' => 'التاريخ', 'level' => 3, 'years' => ['2015-2016', '2016-2017']],
        ['internal_code' => 'LEG-SIRAH-L3', 'name' => 'السيرة النبوية', 'level' => 3, 'years' => ['2015-2016', '2016-2017']],
    ],

    // Years in which the current official subjects are offered (presence = a subject_year_names row).
    'current_years' => ['2018-2019', '2019-2020', '2020-2021', '2021-2022', '2022-2023', '2023-2024', '2024-2025', '2025-2026', '2026-2027', '2027-2028'],
];
