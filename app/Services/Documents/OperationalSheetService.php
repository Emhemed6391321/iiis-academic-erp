<?php

namespace App\Services\Documents;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\DocumentType;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\SeatNumber;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\AdminSettingsService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Documents\Exceptions\DocumentActionRefused;
use App\Services\Marks\SheetReviewPrintBuilder;

/**
 * Decision K-1: the seat-numbers list and the printed mark sheet are OPERATIONAL sheets. They are printed straight from live data
 * (the stored seat numbers, the real marks of the sheet) and are never archived: no issued_documents row, no serial, no QR. The
 * only trace of a print is ONE audit entry (who / when / what) written before the page is returned, so a print without its audit
 * entry cannot happen. Branch users only reach their own branch (a foreign sheet is a plain 404 through the branch scope).
 * Rows voided by an import rollback never reach a sheet (the model scopes stay on; no withoutGlobalScopes here).
 */
class OperationalSheetService
{
    public const EVENT = 'DOCUMENT_SHEET_PRINTED';

    public function __construct(private readonly AuditLedger $audit) {}

    /**
     * @return array<string, mixed> the view payload of the seat-numbers list
     *
     * @throws DocumentActionRefused
     */
    public function seatNumbers(User $user, int $yearId, int $levelId, ?int $branchId, string $scope = SeatNumber::SCOPE_BRANCH): array
    {
        $type = DocumentType::query()->where('code', 'SEAT_NUMBERS_LIST')->firstOrFail();
        if (! $user->hasPermission($type->issuePermission()) && ! $user->hasPermission('documents.issue_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'لا تملك صلاحية طباعة قائمة أرقام الجلوس.', 403);
        }
        if ($scope === SeatNumber::SCOPE_CENTRAL && ! $user->hasPermission('documents.issue_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'قائمة أرقام الدبلوم المركزية تقتصر على أصحاب الصلاحية المركزية.', 403);
        }

        $branchId = $scope === SeatNumber::SCOPE_BRANCH ? $this->resolveBranch($user, $branchId) : null;

        $seats = SeatNumber::query()->where('academic_year_id', $yearId)->where('study_level_id', $levelId)->where('scope', $scope)
            ->when($scope === SeatNumber::SCOPE_BRANCH, fn ($q) => $q->where('branch_id', $branchId))
            ->whereHas('enrollment') // StudentEnrollment keeps its branch + NotVoided scopes: a voided enrollment drops out
            ->with('enrollment')->orderBy('sequence')->get();
        $students = Student::query()->whereIn('id', $seats->pluck('enrollment.student_id'))->get()->keyBy('id');

        $rows = [];
        foreach ($seats as $i => $seat) {
            $student = $students[$seat->enrollment->student_id] ?? null;
            $rows[] = ['index' => $i + 1, 'seat_number' => $seat->seat_number, 'name' => $student?->full_name, 'academic_number' => $student?->academic_number];
        }

        $branch = $branchId ? Branch::withoutGlobalScopes()->find($branchId) : null;
        $payload = [
            'title' => 'قائمة أرقام الجلوس',
            'header' => $this->header($type, $branch?->name),
            'context' => [
                'level' => StudyYear::find($levelId)?->name, 'year' => AcademicYear::find($yearId)?->name,
                'branch' => $branch?->name, 'scope' => $scope === SeatNumber::SCOPE_CENTRAL ? 'مركزي (الدبلوم)' : 'الفرع',
            ],
            'rows' => $rows,
            'signatories' => $this->signatories('seat_numbers_list', $branchId),
            'printed_at' => now()->format('Y/m/d H:i'), 'printed_by' => $user->name,
        ];

        $this->audit($user, $branchId, "seat_list:{$yearId}:{$levelId}:" . ($branchId ?? 0), 'طباعة قائمة أرقام الجلوس', [
            'sheet' => 'SEAT_NUMBERS_LIST', 'academic_year_id' => $yearId, 'study_level_id' => $levelId, 'scope' => $scope, 'rows' => count($rows),
        ]);

        return $payload;
    }

    /**
     * @return array<string, mixed> the view payload of the mark sheet (raw entered values only: nothing computed, no final result)
     *
     * @throws DocumentActionRefused
     */
    public function markSheet(User $user, int $sheetId): array
    {
        $type = DocumentType::query()->where('code', 'MARK_SHEET')->firstOrFail();
        if (! $user->hasPermission($type->issuePermission()) && ! $user->hasPermission('documents.issue_central')) {
            throw new DocumentActionRefused('SCOPE_FORBIDDEN', 'لا تملك صلاحية طباعة كشف رصد الدرجات.', 403);
        }
        $sheet = MarkSheet::query()->findOrFail($sheetId); // BranchScope + NotVoided: a foreign or voided sheet is a 404

        $marks = Mark::query()->where('mark_sheet_id', $sheet->id)->where('roster_state', Mark::ROSTER_ACTIVE)->orderBy('id')->get();
        $enrollments = StudentEnrollment::query()->whereIn('id', $marks->pluck('enrollment_id'))->get()->keyBy('id');
        $students = Student::query()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');

        $rows = [];
        foreach ($marks as $m) {
            $enrollment = $enrollments[$m->enrollment_id] ?? null;
            if ($enrollment === null) {
                continue; // an enrollment hidden by a scope (voided) never reaches a printed sheet
            }
            $student = $students[$enrollment->student_id] ?? null;
            $rows[] = [
                'index' => count($rows) + 1, 'name' => $student?->full_name, 'academic_number' => $student?->academic_number,
                'seat_number' => $enrollment->seat_number,
                'mark' => SheetReviewPrintBuilder::markText($m),
                'note' => SheetReviewPrintBuilder::NOTES[$m->entry_status] ?? '',
            ];
        }

        $branch = Branch::withoutGlobalScopes()->find($sheet->branch_id);
        $payload = [
            'title' => 'كشف رصد الدرجات',
            'header' => $this->header($type, $branch?->name),
            'context' => [
                'subject' => Subject::find($sheet->subject_id)?->nameIn($sheet->academic_year_id),
                'level' => StudyYear::find($sheet->study_level_id)?->name,
                'year' => AcademicYear::find($sheet->academic_year_id)?->name,
                'branch' => $branch?->name,
                'period' => SheetReviewPrintBuilder::PERIODS[$sheet->period_key] ?? '',
                'component' => SheetReviewPrintBuilder::COMPONENTS[$sheet->component] ?? '',
                'round' => SheetReviewPrintBuilder::ROUNDS[$sheet->round] ?? '',
                'status' => SheetReviewPrintBuilder::STATUSES[$sheet->status] ?? '',
                'teacher' => $sheet->teacher_name,
            ],
            'rows' => $rows,
            'signatories' => $this->signatories('mark_sheet', (int) $sheet->branch_id),
            'printed_at' => now()->format('Y/m/d H:i'), 'printed_by' => $user->name,
        ];

        $this->audit($user, (int) $sheet->branch_id, 'mark_sheet:' . $sheet->id, 'طباعة كشف رصد الدرجات', [
            'sheet' => 'MARK_SHEET', 'mark_sheet_id' => $sheet->id, 'status' => $sheet->status, 'rows' => count($rows),
        ]);

        return $payload;
    }

    /** A branch user prints only their own branch; a central user must name the branch. */
    private function resolveBranch(User $user, ?int $branchId): int
    {
        if (! $user->hasGlobalAccessScope()) {
            if ($branchId !== null && $branchId !== (int) $user->branch_id) {
                throw new DocumentActionRefused('WRONG_BRANCH', 'لا يمكنك طباعة قائمة فرع آخر.', 403);
            }

            return (int) $user->branch_id;
        }
        if ($branchId === null) {
            throw new DocumentActionRefused('BRANCH_REQUIRED', 'حدّد الفرع المطلوب طباعة قائمته.', 422);
        }

        return $branchId;
    }

    /** @return array{gov:string,ministry:string,department:string,institute:string} */
    private function header(DocumentType $type, ?string $branchName): array
    {
        $header = (array) ($type->publishedTemplate(null)?->config['header'] ?? []);

        return [
            'gov' => (string) ($header['gov_line'] ?? ''), 'ministry' => (string) ($header['ministry_line'] ?? ''),
            'department' => (string) ($header['department_line'] ?? ''),
            'institute' => trim(strtr((string) ($header['institute_line_template'] ?? ''), ['{branch_name}' => (string) $branchName]), ' -'),
        ];
    }

    /** @return array<int, array{title:string,name:string}> titles and names come from the server directory; an unset slot prints as a blank line */
    private function signatories(string $documentCode, ?int $branchId): array
    {
        $directory = AdminSettingsService::getSignatoriesFor($documentCode, $branchId);
        $out = [];
        foreach (['prepared_by', 'approved_by'] as $key) {
            if (isset($directory[$key])) {
                $out[] = ['title' => (string) $directory[$key]['title'], 'name' => (string) $directory[$key]['name']];
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $new */
    private function audit(User $user, ?int $branchId, string $entityId, string $description, array $new): void
    {
        $this->audit->record(new AuditRecord(
            eventType: self::EVENT, entityType: 'operational_sheet', entityId: $entityId, new: $new,
            actorId: $user->id, branchId: $branchId, description: $description,
        ));
    }
}
