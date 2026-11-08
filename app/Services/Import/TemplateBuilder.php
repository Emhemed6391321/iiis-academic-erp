<?php

namespace App\Services\Import;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Import\ImportCodeMap;
use App\Models\Subject;
use InvalidArgumentException;
use RuntimeException;
use Shuchkin\SimpleXLSXGen;
use ZipArchive;

/**
 * Builds the official import workbook for one template type: sheet "البيانات" (row 1 = the fixed English headers, row 2 =
 * the HIDDEN Arabic description row, long-number columns pre-formatted as text), sheet "تعليمات" (how to fill it, the
 * template version) and sheet "الرموز" (the LIVE code tables, so a code added in the screen shows up at the next download).
 * The workbook's keywords carry the template marker that the upload reads back (TemplateSpec::probe).
 */
class TemplateBuilder
{
    /** Rows below the description row that already carry the text format. */
    private const FORMATTED_ROWS = 1000;

    private const MAP_LABELS = [
        'branch' => 'المعاهد (رمز المعهد)', 'subject' => 'المقررات', 'enrollment_type' => 'صفة القيد', 'gender' => 'الجنس',
        'section' => 'الشعبة', 'year' => 'الأعوام الدراسية',
    ];

    public function build(string $type): string
    {
        if (! in_array($type, (array) config('import.template_types'), true)) {
            throw new InvalidArgumentException("نوع قالب غير معروف: {$type}");
        }
        $version = (int) config('import.template_version', 1);
        $columns = TemplateSpec::columns($type);
        $text = TemplateSpec::textColumns($type);

        $head = '<b><style bgcolor="#DCE6F5">';
        $headerRow = array_map(static fn (string $h) => $head . $h . '</style></b>', array_keys($columns));
        $descRow = array_map(static fn (array $c) => '<i>' . $c['ar'] . '</i>', array_values($columns));
        $rows = [$headerRow, $descRow];
        $blank = [];
        foreach (array_keys($columns) as $name) {
            $blank[] = in_array($name, $text, true) ? '<style nf="@"> </style>' : '';
        }
        for ($i = 0; $i < self::FORMATTED_ROWS; $i++) {
            $rows[] = $blank;
        }

        $xlsx = SimpleXLSXGen::fromArray($rows, 'البيانات')
            ->addSheet($this->instructions($type, $version, $columns), 'تعليمات')
            ->addSheet($this->codeRows(), 'الرموز')
            ->rightToLeft()
            ->setTitle('قالب استيراد ' . (TemplateSpec::LABELS[$type] ?? $type))
            ->setKeywords(TemplateSpec::marker($type, $version))
            ->setSubject('template_version=' . $version);

        $tmp = tempnam(sys_get_temp_dir(), 'imptpl');
        try {
            if (! $xlsx->saveAs($tmp)) {
                throw new RuntimeException('تعذّر إنشاء ملف القالب.');
            }
            $this->hideDescriptionRow($tmp);

            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    public function fileName(string $type): string
    {
        return 'import-template-' . $type . '-v' . (int) config('import.template_version', 1) . '.xlsx';
    }

    /** SimpleXLSXGen has no hidden-row switch, so the description row is hidden in the sheet XML. */
    private function hideDescriptionRow(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return;
        }
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        if (is_string($xml)) {
            $zip->addFromString('xl/worksheets/sheet1.xml', preg_replace('/<row r="2"/', '<row r="2" hidden="1"', $xml, 1) ?? $xml);
        }
        $zip->close();
    }

    /** @param  array<string, array{ar: string, required: bool, text: bool}>  $columns */
    private function instructions(string $type, int $version, array $columns): array
    {
        $rows = [
            ['<b>تعليمات تعبئة قالب ' . (TemplateSpec::LABELS[$type] ?? $type) . '</b>'],
            ['إصدار القالب', (string) $version],
            ['نوع القالب', $type],
            [''],
            ['١. لا تغيّر أسماء الأعمدة في الصف الأول ولا ترتيبها. الصف الثاني (المخفي) شرح عربي للأعمدة ويُتجاهل عند الرفع.'],
            ['٢. الأرقام الطويلة (الرقم الوطني، الرقم الدراسي القديم، الهاتف) تُكتب نصاً؛ الأعمدة مهيأة بتنسيق نص. لا تكتبها بصيغة علمية.'],
            ['٣. الرموز (المعهد، المقرر، صفة القيد، الشعبة، الجنس) تؤخذ من ورقة «الرموز». رمز غير موجود يُرفض في التحقق ويُذكر رقم صفه.'],
            ['٤. لا تُدخل مجاميع أو نسباً محسوبة للدرجات؛ يحسبها النظام بقواعد العام نفسه. تُدخل درجة أعمال السنة ودرجة الامتحان فقط.'],
            ['٥. الرفع لا يكتب في سجلات الطلبة. ينتج عنه تقرير تحقق، ولا ينفذ شيء قبل مراجعة واعتماد منفصلين.'],
            [''],
            ['<b>العمود</b>', '<b>مطلوب</b>', '<b>الوصف</b>'],
        ];
        foreach ($columns as $name => $c) {
            $rows[] = [$name, $c['required'] ? 'نعم' : 'لا', $c['ar']];
        }

        return $rows;
    }

    /** @return array<int, array<int, string>> */
    private function codeRows(): array
    {
        $rows = [['<b>النوع</b>', '<b>الرمز</b>', '<b>المقابل في النظام</b>', '<b>الحالة</b>', '<b>ملاحظة</b>']];
        $branches = Branch::withoutGlobalScopes()->pluck('name', 'id')->all();
        $subjects = Subject::query()->pluck('default_name', 'id')->all();
        $departments = Department::query()->pluck('name', 'id')->all();
        $labels = ['REGULAR' => 'نظامي', 'INTISAB' => 'انتساب', 'MALE' => 'ذكر', 'FEMALE' => 'أنثى'];

        foreach (ImportCodeMap::TYPES as $mapType) {
            $maps = ImportCodeMap::query()->where('map_type', $mapType)->orderBy('external_code')->orderBy('id')->get();
            foreach ($maps as $m) {
                $target = match ($mapType) {
                    'branch' => $branches[$m->target_id] ?? '',
                    'subject' => $subjects[$m->target_id] ?? ($m->historical_name ?? ''),
                    'section' => $departments[$m->target_id] ?? '',
                    'year' => trim(($m->gregorian_year ? $m->gregorian_year . 'م' : '') . ($m->hijri_year ? ' / ' . $m->hijri_year . 'هـ' : '')),
                    default => $labels[$m->internal_code] ?? (string) $m->internal_code,
                };
                $code = (string) ($m->external_code ?? $m->internal_code ?? '');
                $rows[] = [self::MAP_LABELS[$mapType] ?? $mapType, $code, (string) $target, $m->is_active ? 'فعّال' : 'معطّل', (string) ($m->historical_name && $mapType !== 'subject' ? $m->historical_name : '')];
            }
        }

        return $rows;
    }
}
