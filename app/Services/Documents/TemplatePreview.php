<?php

namespace App\Services\Documents;

use App\Models\DocumentTemplate;
use App\Models\DocumentType;
use App\Models\Student;
use App\Services\Documents\Renderers\DocumentRendererResolver;
use Carbon\CarbonInterface;

/**
 * Renders a template with SAMPLE data and a «معاينة» watermark. It never allocates a serial, writes the archive, reads a real student
 * or touches the approved results: the sample rows are placeholders, not a calculation (SC-007).
 */
class TemplatePreview
{
    public const WATERMARK = 'معاينة';

    public function __construct(private readonly DocumentPayloadBuilder $payloads, private readonly DocumentRendererResolver $renderers) {}

    /** @return array{bytes:string,mime:string,ext:string} */
    public function render(DocumentTemplate $template, CarbonInterface $now): array
    {
        $type = DocumentType::query()->findOrFail($template->document_type_id);
        $config = (array) $template->config;

        $student = new Student([
            'first_name' => 'اسم', 'father_name' => 'الطالب', 'grandfather_name' => 'التجريبي', 'family_name' => 'للمعاينة',
            'mother_name' => 'والدة تجريبية', 'gender' => 'MALE', 'nationality' => 'ليبي',
            'national_id' => '0000000000', 'academic_number' => 'XXX-0000',
        ]);
        $student->birth_date = '2000-01-01';

        $payload = $this->payloads->build($type, $template, $student, null, $now, 'FIRST');
        $payload['doc']['serial'] = 'XXX-0000-00000';
        $payload['doc']['qr_svg'] = '';
        $payload['doc']['preview'] = true;
        $payload['doc']['round'] = 'FIRST';
        $payload['doc']['round_label'] = 'الدور الأول';
        $payload['student']['seat_no'] = '0000';
        $payload['enrollment'] = array_merge($payload['enrollment'], ['level' => 'السنة الدراسية', 'section' => 'القسم', 'year_hijri' => '0000', 'year_gregorian' => '0000']);
        $payload['unit_word'] = (string) ($config['unit_word'] ?? '');
        $payload['columns'] = (array) ($config['visible_columns'] ?? []);
        $payload['rows'] = $payload['columns'] === [] ? [] : $this->sampleRows();
        $payload['totals'] = ['mark' => '0.00', 'max' => '0.00', 'min' => '0.00', 'percentage' => '0.00', 'band' => 'تقدير', 'result' => 'نتيجة'];
        if (isset($payload['card'])) {
            $payload['rows'] = array_map(fn (int $i) => ['no' => $i, 'subject' => 'مقرر تجريبي', 'coursework' => '00.00', 'exam' => '00.00', 'total' => '00.00', 'max' => '00.00', 'grade' => 'تقدير'], range(1, 8));
        }

        $rendered = $this->renderers->resolve()->render($type->template_view, $payload, $config);

        return ['bytes' => $rendered->bytes, 'mime' => $rendered->mime, 'ext' => $rendered->ext];
    }

    /** @return array<int, array<string, mixed>> */
    private function sampleRows(): array
    {
        $rows = [];
        for ($i = 1; $i <= 12; $i++) {
            $rows[] = ['no' => $i, 'subject' => 'مادة تجريبية', 'max' => '00.00', 'min' => '00.00', 'coursework' => '00.00', 'round1' => '00.00', 'round2' => '', 'total' => '00.00', 'round1_excluded' => false, 'status' => 'حالة'];
        }

        return $rows;
    }
}
