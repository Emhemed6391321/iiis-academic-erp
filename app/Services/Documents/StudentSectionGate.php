<?php

namespace App\Services\Documents;

use App\Models\AcademicYear;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Section restriction (شعب) for everything that identifies a student: official documents, old grades, student prints.
 * A restricted user (User::isSectionRestricted) sees only students whose enrollment sits in one of their sections.
 * The enrollment tested is the one of the given academic year; with no year, the current year, and when the student has no
 * enrollment there, the latest one. A student with no enrollment or a null section is not visible to a restricted user.
 * An unrestricted or global user is never affected.
 */
class StudentSectionGate
{
    public const REFUSED = 'هذا الطالب خارج الشعب المسندة إليك.';

    private static function enrollments()
    {
        return DB::table('student_enrollments')->whereNull('voided_at')->whereNull('import_voided_at');
    }

    public static function canSeeEnrollment(User $user, ?int $enrollmentId, ?int $studentId = null): bool
    {
        if (! $user->isSectionRestricted()) {
            return true;
        }
        $row = $enrollmentId ? self::enrollments()->where('id', $enrollmentId)->first(['department_id', 'student_id']) : null;
        if ($row === null || ($studentId !== null && (int) $row->student_id !== $studentId)) {
            return false;
        }

        return $user->canSeeEnrollmentSection($row->department_id !== null ? (int) $row->department_id : null);
    }

    public static function canSeeStudent(User $user, int $studentId, ?int $yearId = null, ?int $enrollmentId = null): bool
    {
        if (! $user->isSectionRestricted()) {
            return true;
        }
        if ($enrollmentId !== null) {
            return self::canSeeEnrollment($user, $enrollmentId, $studentId);
        }

        return in_array($studentId, self::visibleStudentIds($user, [$studentId], $yearId), true);
    }

    /**
     * @param  int[]  $studentIds
     * @return int[] the ids the user may see (all of them for an unrestricted user)
     */
    public static function visibleStudentIds(User $user, array $studentIds, ?int $yearId = null): array
    {
        $studentIds = array_values(array_unique(array_map('intval', $studentIds)));
        if (! $user->isSectionRestricted() || $studentIds === []) {
            return $studentIds;
        }
        $mine = $user->sectionIds();
        $year = $yearId ?? AcademicYear::current()?->id;
        $visible = [];
        foreach (array_chunk($studentIds, 500) as $chunk) {
            $rows = self::enrollments()->whereIn('student_id', $chunk)->orderBy('id')->get(['id', 'student_id', 'academic_year_id', 'department_id']);
            foreach ($rows->groupBy('student_id') as $sid => $list) {
                $pick = $year ? $list->where('academic_year_id', $year) : collect();
                if ($pick->isEmpty() && $yearId === null) {
                    $pick = collect([$list->last()]); // no enrollment in the current year: the latest one
                }
                if ($pick->contains(fn ($e) => $e->department_id !== null && in_array((int) $e->department_id, $mine, true))) {
                    $visible[] = (int) $sid;
                }
            }
        }

        return $visible;
    }

    /** Document rows: by the document's enrollment, else its academic year, else the current year (a no-op for an unrestricted user). */
    public static function restrictDocuments($query, User $user)
    {
        if (! $user->isSectionRestricted()) {
            return $query;
        }
        $mine = $user->sectionIds();
        $currentYear = AcademicYear::current()?->id;

        return $query->where(function ($q) use ($mine, $currentYear) {
            $q->whereIn('enrollment_id', self::enrollments()->whereIn('department_id', $mine)->select('id'))
                ->orWhere(fn ($w) => $w->whereNull('enrollment_id')->whereNotNull('academic_year_id')->whereExists(
                    fn ($e) => $e->select(DB::raw(1))->from('student_enrollments as se')->whereColumn('se.student_id', 'issued_documents.student_id')
                        ->whereColumn('se.academic_year_id', 'issued_documents.academic_year_id')->whereNull('se.voided_at')->whereNull('se.import_voided_at')
                        ->whereIn('se.department_id', $mine)))
                ->orWhere(fn ($w) => $w->whereNull('enrollment_id')->whereNull('academic_year_id')->whereIn(
                    'student_id', self::enrollments()->whereIn('department_id', $mine)->when($currentYear, fn ($x) => $x->where('academic_year_id', $currentYear), fn ($x) => $x->whereRaw('1 = 0'))->select('student_id')));
        });
    }

    public static function canSeeDocument(User $user, \App\Models\IssuedDocument $d): bool
    {
        return self::canSeeStudent($user, (int) $d->student_id, $d->academic_year_id ? (int) $d->academic_year_id : null, $d->enrollment_id ? (int) $d->enrollment_id : null);
    }
}
