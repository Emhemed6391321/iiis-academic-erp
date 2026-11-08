<?php

namespace App\Services\Import\Committers;

use App\Models\Import\ImportBatch;
use App\Models\StudentEnrollment;
use App\Services\Import\RowValidator;
use Illuminate\Support\Facades\DB;

/**
 * Enrollments phase: one historical `student_enrollments` row per staged enrollment (source IMPORT), by bulk insert (the 003
 * ledger is deliberately not used for speed). The institute of each year is kept exactly as the file says, even when that
 * institute is closed today or the student moved later (FR-026); the student's CURRENT institute and level are then
 * recomputed from the latest enrollment, but only for students this import created (N-4). A student who already has a live
 * enrollment in the same year is never given a second one: the row fails and is reported.
 */
class EnrollmentCommitter extends Committer
{
    public function commit(ImportBatch $batch, array $rows): array
    {
        $out = $this->result();
        $ids = array_map(fn ($r) => (int) $r->id, $rows);
        $existing = $this->existing('student_enrollments', $ids);

        $keys = [];
        foreach ($rows as $row) {
            $keys[] = (string) ((json_decode((string) $row->raw_json, true) ?: [])['student_key'] ?? '');
        }
        $people = $this->lookups->studentsByKey(array_values(array_unique(array_filter($keys))));

        $records = [];
        $claimed = []; // student|year inside this chunk
        $touched = [];
        $now = now()->toDateTimeString();
        foreach ($rows as $row) {
            if (isset($existing[$row->id])) {
                $out['live'][(int) $row->id] = $existing[$row->id];

                continue;
            }
            $v = json_decode((string) $row->raw_json, true) ?: [];
            $key = (string) ($v['student_key'] ?? '');
            $studentIds = $people[$key] ?? [];
            if (count($studentIds) !== 1) {
                $out['failed'][(int) $row->id] = count($studentIds) === 0 ? 'الطالب غير موجود في النظام (نفّذ دفعة الطلبة أولاً).' : 'هوية الطالب تشير إلى أكثر من طالب.';

                continue;
            }
            $start = RowValidator::parseYear((string) ($v['academic_year'] ?? ''));
            $yearId = $start === null ? null : $this->lookups->yearId($start);
            $levelId = $this->lookups->levelId((int) ($v['study_level'] ?? 0));
            $branchId = $this->lookups->branchId((string) ($v['branch_code'] ?? ''), $yearId);
            $type = $this->lookups->enrollmentType((string) ($v['enrollment_type_code'] ?? ''));
            if ($yearId === null || $levelId === null || $branchId === null || $type === null) {
                $out['failed'][(int) $row->id] = 'العام أو المستوى أو المعهد أو صفة القيد لا يقابل شيئاً في النظام وقت التنفيذ.';

                continue;
            }
            $studentId = $studentIds[0];
            $slot = $studentId . '|' . $yearId;
            $liveEnrollment = DB::table('student_enrollments')->where('student_id', $studentId)->where('academic_year_id', $yearId)->whereNull('voided_at')->exists();
            if ($liveEnrollment || isset($claimed[$slot])) {
                $out['failed'][(int) $row->id] = 'للطالب قيد قائم في هذا العام؛ لا يُنشأ قيد مكرر ولا يُعدَّل القيد الموجود.';
                $out['notes'][(int) $row->id] = ['E_DUP_LIVE', 'للطالب قيد قائم في هذا العام عند التنفيذ.'];

                continue;
            }
            $claimed[$slot] = true;
            $status = strtoupper(trim((string) ($v['annual_status'] ?? '')));
            $section = (string) ($v['section_code'] ?? '');
            $records[(int) $row->id] = [
                'student_id' => $studentId, 'academic_year_id' => $yearId, 'study_year_id' => $levelId, 'branch_id' => $branchId, 'enrollment_type' => $type,
                'department_id' => $section === '' ? null : $this->lookups->departmentId($section), 'seat_number' => ($v['seat_number'] ?? '') !== '' ? (string) $v['seat_number'] : null,
                'annual_status' => in_array($status, StudentEnrollment::STATUSES, true) ? $status : 'ENROLLED', 'source' => 'IMPORT', 'active_slot' => 1,
                'is_exceptional_year' => 0, 'import_batch_id' => $batch->id, 'import_row_id' => (int) $row->id, 'created_at' => $now, 'updated_at' => $now,
            ];
            $touched[$studentId] = true;
        }

        $out['failed'] += $this->insertRecords('student_enrollments', $records);
        $created = $this->existing('student_enrollments', array_keys($records));
        foreach ($records as $rowId => $_) {
            if (isset($created[$rowId])) {
                $out['live'][$rowId] = $created[$rowId];
                $out['created'][] = $created[$rowId];
            }
        }
        $this->syncImportedStudents(array_keys($touched));
        foreach ($rows as $_) {
            $this->afterRow($batch, 'enrollments');
        }

        return $out;
    }

    /** N-4: students created by an import follow their latest enrollment (institute, level, department) and first year. */
    private function syncImportedStudents(array $studentIds): void
    {
        foreach (array_chunk($studentIds, 200) as $part) {
            $owned = DB::table('students')->whereIn('id', $part)->whereNotNull('import_row_id')->pluck('id');
            foreach ($owned as $studentId) {
                $base = DB::table('student_enrollments as e')->join('academic_years as y', 'y.id', '=', 'e.academic_year_id')
                    ->where('e.student_id', $studentId)->whereNull('e.voided_at')->whereNull('e.import_voided_at');
                $latest = (clone $base)->orderByDesc('y.start_date')->orderByDesc('e.id')->first(['e.branch_id', 'e.study_year_id', 'e.department_id']);
                $first = (clone $base)->orderBy('y.start_date')->orderBy('e.id')->value('e.academic_year_id');
                if ($latest === null) {
                    continue;
                }
                $update = ['branch_id' => $latest->branch_id, 'current_study_year_id' => $latest->study_year_id, 'enrolled_academic_year_id' => $first, 'updated_at' => now()];
                if ($latest->department_id !== null) {
                    $update['department_id'] = $latest->department_id;
                }
                DB::table('students')->where('id', $studentId)->update($update);
            }
        }
    }
}
