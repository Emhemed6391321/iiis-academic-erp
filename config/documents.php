<?php

/*
 | Official documents (feature 006). The module itself is CLOSED until a super_admin opens the `official_documents` key
 | (004 FeatureSwitch). K-3: the legacy conduct certificate / student ID letter buttons switch to the new issuance as soon as the module is open.
 */
return [
    /*
     | Renderer: `html` (rendered HTML + SHA-256, printed by the browser) or `mpdf` (server-side PDF).
     | DEVIATION from tasks.md T005 (default `mpdf`): the default is `html` until the production spike (T001/T002, research.md R14)
     | passes on the production FrankenPHP binary. An administrative setting `documents.renderer` overrides this value.
     */
    'renderer' => env('DOCUMENTS_RENDERER', 'html'),

    // The private archive disk (config/filesystems.php). The folder lives under storage/app/private, covered by the 001 backup.
    'archive_disk' => 'issued_documents',

    // Fonts for the mpdf renderer. `font_family` must be a family mPDF can load: a custom family needs its TTF files in `fonts_path`.
    // T004 (Cairo/OFL) is pending: current Cairo and Amiri builds are rejected by mPDF 8.3.1 OTL (research R14), so the default is
    // the DejaVu Sans family that ships inside mpdf/mpdf.
    'fonts_path' => resource_path('fonts'),
    'font_family' => env('DOCUMENTS_FONT_FAMILY', 'dejavusans'),
    'custom_fonts' => [
        // 'cairo' => ['R' => 'Cairo-Regular.ttf', 'B' => 'Cairo-Bold.ttf'],
    ],

    // Created lazily by PdfRenderer.
    'mpdf_temp_dir' => storage_path('app/mpdf-tmp'),
    'mpdf_memory_limit' => '256M',
    'mpdf_time_limit' => 30,

    // Public verification throttles (route throttle:15,1 per client + a global ceiling).
    'verify_throttle' => '15,1',
    'verify_global_per_minute' => 6000, // 2.23.2: a server guard only; 600 was low enough to turn real visitors away at peaks

    // Largest batch accepted by POST /api/v1/documents/batch.
    'batch_max' => 200,

    // Students issued per call of POST /api/v1/documents/batch/{id}/run (each one renders a PDF, so a call stays well inside the time limit).
    'batch_chunk' => 5,

    // Offset in days applied to the pure-PHP Hijri fallback (used only when ext-intl is missing). Default 1 so the tabular calendar matches
    // the client sample (21 Jumada I 1448 = 2026/11/01, research R10); ext-intl (Umm al-Qura) needs no offset.
    'hijri_day_offset' => (int) env('DOCUMENTS_HIJRI_DAY_OFFSET', 1),
];
