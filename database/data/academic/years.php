<?php

/*
 | Feature 003 / data-model 4.2: historical academic years seeded by migration 03.
 | Gregorian labels 2015-2016 .. 2027-2028 (the 2018-2019 row is the one missing from the minutes table).
 | Hijri labels are PROPOSALS (start year - 578, research R6) and stay editable in the UI (C-15).
 | 2026-2027 is the operational year and is created by the application, never by this seed.
 */
return [
    ['label' => '2015-2016', 'hijri' => '1437-1438', 'lifecycle' => 'CLOSED'],
    ['label' => '2016-2017', 'hijri' => '1438-1439', 'lifecycle' => 'CLOSED'],
    ['label' => '2017-2018', 'hijri' => '1439-1440', 'lifecycle' => 'CLOSED'],
    ['label' => '2018-2019', 'hijri' => '1440-1441', 'lifecycle' => 'CLOSED'],
    ['label' => '2019-2020', 'hijri' => '1441-1442', 'lifecycle' => 'CLOSED'],
    ['label' => '2020-2021', 'hijri' => '1442-1443', 'lifecycle' => 'CLOSED'],
    ['label' => '2021-2022', 'hijri' => '1443-1444', 'lifecycle' => 'CLOSED'],
    ['label' => '2022-2023', 'hijri' => '1444-1445', 'lifecycle' => 'CLOSED'],
    ['label' => '2023-2024', 'hijri' => '1445-1446', 'lifecycle' => 'CLOSED'],
    ['label' => '2024-2025', 'hijri' => '1446-1447', 'lifecycle' => 'CLOSED'],
    ['label' => '2025-2026', 'hijri' => '1447-1448', 'lifecycle' => 'CLOSED'],
    ['label' => '2027-2028', 'hijri' => '1449-1450', 'lifecycle' => 'DRAFT'],
];
