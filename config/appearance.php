<?php

/*
 | The look of the whole system: two colours, one font and the text size. The chosen values live in administrative_settings
 | (key `appearance`), saved from «المظهر والخطوط»; App\Services\AppearanceService turns them into the CSS every page loads.
 | Official printed documents keep their approved colours and font and do not read this.
 */
return [
    'default' => ['primary' => '#2b78a5', 'dark' => '#14268d', 'font' => 'ibm_plex', 'size' => 'standard'],

    // Ready pairs: `primary` colours links, icons and highlights; `dark` colours the main buttons and titles.
    'colors' => [
        ['name' => 'ألوان المعهد', 'primary' => '#2b78a5', 'dark' => '#14268d'],
        ['name' => 'كحلي', 'primary' => '#14268d', 'dark' => '#0b164f'],
        ['name' => 'أخضر', 'primary' => '#047857', 'dark' => '#064e3b'],
        ['name' => 'عنابي', 'primary' => '#9d174d', 'dark' => '#500724'],
        ['name' => 'ذهبي', 'primary' => '#b45309', 'dark' => '#78350f'],
        ['name' => 'رمادي', 'primary' => '#475569', 'dark' => '#0f172a'],
    ],

    // Every family here is served from public/fonts (public/css/fonts.css).
    'fonts' => [
        'ibm_plex' => ['name' => 'آي بي إم بلكس', 'family' => "'IBM Plex Sans Arabic'"],
        'cairo'    => ['name' => 'القاهرة', 'family' => "'Cairo'"],
        'readex'   => ['name' => 'ريدكس برو', 'family' => "'Readex Pro'"],
        'almarai'  => ['name' => 'المراعي', 'family' => "'Almarai'"],
        'tajawal'  => ['name' => 'تجوال', 'family' => "'Tajawal'"],
        'amiri'    => ['name' => 'الأميري', 'family' => "'Amiri'"],
    ],

    'sizes' => [
        'compact'     => ['name' => 'صغير', 'scale' => 0.92],
        'standard'    => ['name' => 'عادي', 'scale' => 1],
        'comfortable' => ['name' => 'كبير', 'scale' => 1.08],
    ],

    // White text sits on both colours, so each needs this contrast against white (WCAG AA for body text).
    'min_contrast' => 4.5,
];
