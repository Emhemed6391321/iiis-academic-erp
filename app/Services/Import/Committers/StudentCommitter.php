<?php

namespace App\Services\Import\Committers;

use App\Models\Import\ImportBatch;
use App\Services\Import\FieldDiffService;
use App\Services\Import\ImportLookups;
use App\Services\Import\RowValidator;
use Illuminate\Support\Facades\DB;

/**
 * Students phase: a `create` row inserts a new student (with provenance); a `link` row inserts NOTHING and changes a live
 * student only for the fields a reviewer explicitly marked "overwrite" (and only if the live value is still the one the
 * reviewer saw). Every other live column of a linked student stays exactly as it was.
 */
class StudentCommitter extends Committer
{
    /** @var array<string, ?int> */
    private array $branchCache = [];

    /** @var array<string, ?int> */
    private array $placeholders = [];

    public function __construct(ImportLookups $lookups, private readonly FieldDiffService $diff)
    {
        parent::__construct($lookups);
    }

    public function commit(ImportBatch $batch, array $rows): array
    {
        $out = $this->result();
        $ids = array_map(fn ($r) => (int) $r->id, $rows);
        $existing = $this->existing('students', $ids);

        $records = [];
        foreach ($rows as $row) {
            if (isset($existing[$row->id])) {
                $out['live'][$row->id] = $existing[$row->id]; // already done by an earlier (interrupted) run
            } elseif ($row->planned_action === 'create') {
                $records[(int) $row->id] = $this->record($batch, $row);
            }
        }
        $out['failed'] += $this->insertRecords('students', $records);
        if ($records !== []) {
            $created = $this->existing('students', array_keys($records));
            asort($created);
            foreach ($records as $rowId => $_) {
                if (isset($created[$rowId])) {
                    $out['live'][$rowId] = $created[$rowId];
                    $out['created'][] = $created[$rowId];
                }
            }
        }

        foreach ($rows as $row) {
            if ($row->planned_action === 'link') {
                $student = $row->matched_student_id === null ? null : DB::table('students')->where('id', $row->matched_student_id)->whereNull('import_voided_at')->first(['id']);
                if ($student === null) {
                    $out['failed'][(int) $row->id] = 'الطالب الذي حُسم الربط معه لم يعد موجوداً.';

                    continue;
                }
                $out['live'][(int) $row->id] = (int) $student->id;
                $this->applyDecisions($row);
            }
            $this->afterRow($batch, 'students');
        }

        return $out;
    }

    /** Overwrites only the decided fields, and only while the live value is still what the reviewer saw. */
    private function applyDecisions(object $row): void
    {
        foreach (DB::table('import_field_changes')->where('import_row_id', $row->id)->whereNull('reverted_at')->get() as $change) {
            $live = DB::table('students')->where('id', $change->student_id)->first();
            if ($live === null || ! isset(FieldDiffService::OVERWRITABLE[$change->field])) {
                continue;
            }
            $current = $this->diff->liveValue($live, $change->field);
            if ($current === $change->old_value) {
                DB::table('students')->where('id', $change->student_id)->update([$change->field => $change->new_value, 'updated_at' => now()]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function record(ImportBatch $batch, object $row): array
    {
        $v = json_decode((string) $row->raw_json, true) ?: [];
        $f = $this->diff->imported($v);
        $nationality = $f['nationality'] ?? 'ليبي';
        $libyan = in_array(mb_strtolower($nationality), array_map('mb_strtolower', (array) config('import.libyan_nationalities')), true);
        $national = $f['national_id'] ?? null;
        $legacy = (string) ($v['legacy_study_number'] ?? '');
        $now = now()->toDateTimeString();

        return [
            'national_id' => $national, 'passport_number' => $f['passport_number'] ?? null, 'administrative_number' => $f['administrative_number'] ?? null,
            'branch_id' => $this->branch($legacy), 'department_id' => $this->placeholder('department'), 'current_study_year_id' => $this->placeholder('level'),
            'enrolled_academic_year_id' => $this->placeholder('year'),
            'first_name' => $f['first_name'] ?? '', 'father_name' => $f['father_name'] ?? '', 'grandfather_name' => $f['grandfather_name'] ?? '', 'family_name' => $f['family_name'] ?? '',
            'mother_name' => $f['mother_name'] ?? '', 'gender' => $f['gender'] ?? 'MALE', 'birth_date' => $f['birth_date'] ?? null, 'birth_place' => $f['birth_place'] ?? '',
            'nationality' => $nationality, 'nationality_category' => $libyan ? ($national !== null ? 'LIBYAN' : 'LIBYAN_NO_NATIONAL_ID') : 'OTHER',
            'phone' => $f['phone'] ?? '', 'guardian_phone' => '', 'address' => $f['address'] ?? null, 'notes' => ($v['status_note'] ?? '') !== '' ? (string) $v['status_note'] : null,
            'study_type' => 'REGULAR', 'academic_status' => (string) config('import.new_student_status', 'GRADUATED'),
            'is_special_needs' => 0, 'has_disability' => 0, 'is_archived' => 0, 'studied_abroad' => 0, 'computer_exempt' => 0,
            'import_batch_id' => $batch->id, 'import_row_id' => (int) $row->id, 'created_at' => $now, 'updated_at' => $now,
        ];
    }

    /** The institute encoded in a nine-digit legacy number (institute code + year + sequence) when the code table knows it; else the first branch. The enrollments overwrite it (N-4). */
    private function branch(string $legacy): int
    {
        $key = strlen($legacy) === 9 ? substr($legacy, 0, 3) : '';
        if (! array_key_exists($key, $this->branchCache)) {
            $this->branchCache[$key] = $key === '' ? null : $this->lookups->branchId($key, null);
        }

        return $this->branchCache[$key] ?? $this->placeholder('branch');
    }

    private function placeholder(string $what): int
    {
        if (! array_key_exists($what, $this->placeholders)) {
            $this->placeholders[$what] = match ($what) {
                'branch' => DB::table('branches')->where('is_active', true)->min('id') ?? DB::table('branches')->min('id'),
                'department' => DB::table('departments')->min('id'),
                'level' => $this->lookups->levelId(1) ?? DB::table('study_years')->min('id'),
                'year' => DB::table('academic_years')->orderBy('start_date')->value('id'),
            };
            $this->placeholders[$what] = $this->placeholders[$what] === null ? null : (int) $this->placeholders[$what];
        }

        return (int) $this->placeholders[$what];
    }
}
