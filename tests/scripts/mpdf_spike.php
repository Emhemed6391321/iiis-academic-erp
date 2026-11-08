<?php

/*
 | DEV ONLY - NOT SHIPPED. Feature 006 T001: mPDF decision spike, to be run by a person ON THE PRODUCTION SERVER with the PRODUCTION binary.
 |
 |   /usr/local/bin/frankenphp php-cli tests/scripts/mpdf_spike.php <path-to-vendor/autoload.php> [font-family] [fonts-dir] [out.pdf]
 |
 | Defaults: font-family `dejavusans` (bundled with mpdf/mpdf). To test a custom family pass e.g. `cairo /path/to/fonts`, where the folder
 | holds Cairo-Regular.ttf and Cairo-Bold.ttf (the family key must equal the lower-case file prefix).
 | It prints one PASS/FAIL line per criterion of research.md R14 and exits 0 only when every automatic criterion passes.
 | Arabic shaping and the single A4 page are judged by EYE on the written PDF (open it and compare with the client's printed sample).
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
$autoload = $argv[1] ?? null;
if (! $autoload || ! is_file($autoload)) {
    exit("usage: php mpdf_spike.php <path-to-vendor/autoload.php> [font-family] [fonts-dir] [out.pdf]\n");
}
$family = $argv[2] ?? 'dejavusans';
$fontsDir = $argv[3] ?? null;
$out = $argv[4] ?? sys_get_temp_dir() . '/mpdf_spike.pdf';

require $autoload;

$checks = [];
foreach (['mbstring', 'gd', 'zlib', 'intl'] as $ext) {
    $checks["ext-{$ext}"] = extension_loaded($ext);
}
printf("PHP %s (%s)\n", PHP_VERSION, PHP_SAPI);

$defaults = (new Mpdf\Config\ConfigVariables())->getDefaults();
$fonts = (new Mpdf\Config\FontVariables())->getDefaults();
$fontDir = $defaults['fontDir'];
$fontData = $fonts['fontdata'];
if ($fontsDir) {
    $fontDir[] = $fontsDir;
    if ($family !== 'dejavusans') {
        $fontData[$family] = ['R' => ucfirst($family) . '-Regular.ttf', 'B' => ucfirst($family) . '-Bold.ttf', 'useOTL' => 0xFF, 'useKashida' => 75];
    }
}
$tmp = sys_get_temp_dir() . '/mpdf-spike-' . getmypid();
@mkdir($tmp, 0775, true);

$subjects = ['القرآن وأحكام التجويد', 'التفسير', 'العقيدة', 'الفقه', 'أصول الفقه', 'علوم الحديث', 'منهج الدعوة', 'التاريخ (السيرة النبوية)', 'الدراسات اللغوية', 'الدراسات الأدبية', 'الحاسوب', 'اللغة الإنجليزية'];
$rows = '';
foreach ($subjects as $i => $s) {
    $rows .= sprintf('<tr><td>%d</td><td>%s</td><td>80</td><td>40</td><td>%d</td></tr>', $i + 1, $s, 55 + $i);
}
$qr = '';
if (class_exists(BaconQrCode\Writer::class)) {
    $writer = new BaconQrCode\Writer(new BaconQrCode\Renderer\ImageRenderer(new BaconQrCode\Renderer\RendererStyle\RendererStyle(120, 2), new BaconQrCode\Renderer\Image\SvgImageBackEnd()));
    $qr = $writer->writeString('https://example.test/verify/00000000-0000-4000-8000-000000000000');
}
$html = '<div dir="rtl"><h2 style="text-align:center">المعهد التخصصي للدراسات الإسلامية - استمارة نجاح 2026 / 1448</h2>'
    . '<table border="1" cellpadding="4" style="width:100%;border-collapse:collapse"><tr><th>م</th><th>المادة</th><th>العظمى</th><th>الصغرى</th><th>الدرجة</th></tr>' . $rows . '</table>'
    . '<p>الرقم التسلسلي: DPF-2026-00042 &nbsp; النسبة: 62.50 % &nbsp; التقدير: جيد</p>'
    . '<div>' . $qr . '</div></div>';

$start = microtime(true);
$pageCount = 0;
try {
    $mpdf = new Mpdf\Mpdf([
        'mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $tmp, 'fontDir' => $fontDir, 'fontdata' => $fontData,
        'default_font' => $family, 'autoArabic' => true, 'autoLangToFont' => false, 'directionality' => 'rtl',
    ]);
    $mpdf->WriteHTML($html);
    $pageCount = $mpdf->page;
    $bytes = $mpdf->Output('', 'S');
    file_put_contents($out, $bytes);
    $checks['renders-without-exception'] = true;
    $checks['pdf-header'] = str_starts_with($bytes, '%PDF');
} catch (Throwable $e) {
    $checks['renders-without-exception'] = false;
    echo 'EXCEPTION: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}
$seconds = microtime(true) - $start;
$peakMb = memory_get_peak_usage(true) / 1048576;
$checks['one-A4-page-for-12-rows'] = $pageCount === 1;
$checks['time-under-1.5s'] = $seconds < 1.5;
$checks['peak-memory-under-128MB'] = $peakMb < 128;

foreach ($checks as $name => $ok) {
    printf("%-30s %s\n", $name, $ok ? 'PASS' : 'FAIL');
}
printf("pages=%d time=%.2fs peak=%.1fMB out=%s\n", $pageCount, $seconds, $peakMb, $out);
echo "ext-intl is only needed for the Hijri date (otherwise the pure-PHP fallback with documents.hijri_day_offset is used).\n";
echo "Judge BY EYE: Arabic letters joined correctly, Latin digits, right-to-left table, QR drawn.\n";

$automatic = array_diff_key($checks, ['ext-intl' => 1]);
exit(in_array(false, $automatic, true) ? 1 : 0);
