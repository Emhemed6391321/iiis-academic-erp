<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The two parse phases of the staging pipeline (nothing here touches a live table):
 *
 *  convert  streams the stored original (xlsx or csv) into the normalised CSV spool (memory stays flat), then checks the
 *           header against the template contract. A file with an incompatible template version or a missing required
 *           column is REJECTED before any row is staged, naming the column (E_TEMPLATE_VERSION / E_MISSING_COLUMN).
 *  parse    reads the spool in chunks (cursor = byte offset, so a killed run resumes) and bulk-inserts one import_rows
 *           line per file row with its original row number, a content hash and the identity key used for matching.
 */
class StagingParser
{
    public function __construct(private readonly ImportAuditor $auditor, private readonly XlsxStreamReader $reader) {}

    /** Plain phase (own transactions). @return array<string, mixed> */
    public function convert(ImportBatch $batch, int $chunk): array
    {
        if ($batch->status === 'uploaded') {
            $batch->started_at ??= now();
            $batch->transitionTo('parsing');
        }
        $source = Storage::disk('local')->path((string) $batch->original_file_path);
        $spoolPath = rtrim((string) config('import.spool_dir'), '/\\') . DIRECTORY_SEPARATOR . $batch->id . '.csv';
        if (is_file($spoolPath)) {
            unlink($spoolPath); // restart cleanly: conversion is a pure function of the stored original
        }
        $result = $this->reader->toSpool($source, new SpoolFile($spoolPath));

        $maxRows = (int) config('import.max_file_rows', 100000);
        if ($result->rows - 1 > $maxRows) {
            $this->reject($batch, [], "عدد صفوف الملف (" . ($result->rows - 1) . ") يتجاوز الحد المسموح {$maxRows}؛ قسّم الملف.");

            return ['processed' => 0, 'done' => true, 'audit' => false];
        }

        $headerRow = null;
        foreach ((new SpoolFile($spoolPath))->rows(0) as $line) {
            $headerRow = $line;
            break;
        }
        $headers = $headerRow ? $this->headerNames($headerRow['cells']) : [];

        $problems = $this->headerProblems($batch, $source, $headers);
        if ($problems !== []) {
            $this->reject($batch, $problems, $problems[0]['message']);

            return ['processed' => 0, 'done' => true, 'audit' => false];
        }

        $batch->spool_path = $spoolPath;
        $batch->rows_total = max(0, $result->rows - 1);
        $batch->phase = 'parse';

        return ['processed' => 0, 'done' => true, 'cursor' => 0, 'audit' => false];
    }

    /** Transactional phase: stages up to $chunk rows. @return array<string, mixed> */
    public function parse(ImportBatch $batch, int $chunk): array
    {
        $spool = new SpoolFile((string) $batch->spool_path);
        $offset = (int) $batch->cursor_row_id;
        $headers = $this->headers($spool);
        $type = TemplateSpec::ROW_TYPE[$batch->template_type];
        $descriptionFirstCell = $this->descriptionFirstCell($batch->template_type, $headers);

        $insert = [];
        $next = $offset;
        $exhausted = true;
        $skipHeader = $offset === 0;
        $now = now()->toDateTimeString();
        foreach ($spool->rows($offset) as $nextOffset => $line) {
            if (count($insert) >= $chunk) {
                $exhausted = false;
                break;
            }
            $next = $nextOffset;
            if ($skipHeader) {
                $skipHeader = false;

                continue;
            }
            if ($descriptionFirstCell !== null && ($line['cells'][0] ?? null) === $descriptionFirstCell) {
                continue; // the hidden Arabic description row of the template
            }
            $values = [];
            foreach ($headers as $i => $name) {
                $v = $line['cells'][$i] ?? '';
                if ($v !== '') {
                    $values[$name] = $v;
                }
            }
            if ($values === []) {
                continue;
            }
            ksort($values);
            $json = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $insert[] = [
                'import_batch_id' => $batch->id, 'row_type' => $type, 'file_row_no' => $line['row'], 'raw_json' => $json,
                'row_hash' => hash('sha256', $json), 'status' => 'pending', 'match_status' => 'none',
                'identity_key' => $this->identityKey($batch->template_type, $values), 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        if ($insert !== []) {
            foreach (array_chunk($insert, 200) as $part) {
                DB::table('import_rows')->insert($part);
            }
        }

        if ($exhausted) {
            $batch->rows_total = (int) DB::table('import_rows')->where('import_batch_id', $batch->id)->count();
            $batch->transitionTo('parsed');
            $batch->phase = 'validate';

            return ['processed' => count($insert), 'done' => true, 'cursor' => 0, 'audit' => false];
        }

        return ['processed' => count($insert), 'done' => false, 'cursor' => $next, 'audit' => false];
    }

    /** The key a person is matched by: the first identity the row carries (national, passport, admin, legacy) or the student_key. */
    public static function identityKey(string $templateType, array $values): ?string
    {
        $candidates = $templateType === 'students'
            ? [$values['identity_national_id'] ?? '', $values['identity_passport'] ?? '', $values['identity_admin_no'] ?? '', $values['legacy_study_number'] ?? '']
            : [$values['student_key'] ?? ''];
        foreach ($candidates as $c) {
            $k = self::normaliseKey((string) $c);
            if ($k !== '') {
                return mb_substr($k, 0, 64);
            }
        }

        return null;
    }

    public static function normaliseKey(string $value): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', $value) ?? $value);
    }

    // ---- header contract -------------------------------------------------------------------------------------

    /** @param  array<int, string>  $cells @return array<int, string> column index => header name */
    private function headerNames(array $cells): array
    {
        $out = [];
        foreach ($cells as $i => $cell) {
            $name = strtolower(trim($cell));
            if ($name !== '') {
                $out[$i] = $name;
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    private function headers(SpoolFile $spool): array
    {
        foreach ($spool->rows(0) as $line) {
            return $this->headerNames($line['cells']);
        }

        return [];
    }

    private function descriptionFirstCell(string $type, array $headers): ?string
    {
        $first = $headers[0] ?? null;
        $columns = TemplateSpec::columns($type);
        if ($first === null || ! isset($columns[$first])) {
            return null;
        }

        return XlsxStreamReader::clean($columns[$first]['ar']);
    }

    /**
     * @param  array<int, string>  $headers
     * @return array<int, array{code: string, column: ?string, message: string}>
     */
    private function headerProblems(ImportBatch $batch, string $source, array $headers): array
    {
        $problems = [];
        $current = (int) config('import.template_version', 1);
        $probe = TemplateSpec::probe($source);
        if ($probe !== null) {
            if ($probe['type'] !== $batch->template_type) {
                $problems[] = ['code' => 'E_TEMPLATE_VERSION', 'column' => null, 'message' => ValidationCatalog::message(0, null, null, 'هذا الملف مُعدّ من قالب «' . (TemplateSpec::LABELS[$probe['type']] ?? $probe['type']) . '» وليس قالب «' . (TemplateSpec::LABELS[$batch->template_type] ?? $batch->template_type) . '».')];
            } elseif ($probe['version'] > $current) {
                $problems[] = ['code' => 'E_TEMPLATE_VERSION', 'column' => null, 'message' => ValidationCatalog::message(0, null, (string) $probe['version'], "إصدار القالب أحدث من المدعوم ({$current}); نزّل القالب الحالي.")];
            }
            $batch->template_version = $probe['version'];
        }
        foreach (TemplateSpec::required($batch->template_type) as $column) {
            if (! in_array($column, $headers, true)) {
                $problems[] = ['code' => 'E_MISSING_COLUMN', 'column' => $column, 'message' => ValidationCatalog::message(1, $column, null, "العمود «{$column}» مطلوب وغير موجود في رأس الملف؛ نزّل القالب الحالي وانقل بياناتك إليه.")];
            }
        }

        return $problems;
    }

    /** @param  array<int, array{code: string, column: ?string, message: string}>  $problems */
    private function reject(ImportBatch $batch, array $problems, string $reason): void
    {
        DB::transaction(function () use ($batch, $problems, $reason) {
            $now = now();
            foreach ($problems as $p) {
                DB::table('import_issues')->insert([
                    'import_batch_id' => $batch->id, 'import_row_id' => null, 'column_name' => $p['column'], 'code' => $p['code'],
                    'severity' => ValidationCatalog::severity($p['code']), 'message_ar' => $p['message'], 'value' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $batch->error_count = (int) $batch->error_count + count($problems);
            $batch->rejected_reason = $reason;
            $batch->finished_at = $now;
            $batch->transitionTo('rejected');
            $this->auditor->batchEvent('IMPORT_REJECTED', $batch, ['automatic' => true, 'problems' => count($problems)], 'رُفض الملف تلقائياً قبل المعالجة: ' . $reason);
        });
    }
}
