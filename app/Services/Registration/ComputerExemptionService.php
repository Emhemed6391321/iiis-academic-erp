<?php

namespace App\Services\Registration;

use App\Models\Student;
use App\Models\StudentDocument;

/**
 * US8 / FR-044..047 / SC-009: the computer exemption is a DERIVED flag (students.computer_exempt), never typed.
 *
 *   exempt  <=>  the health status is blind (Student::BLIND_DISABILITY_LABELS)
 *            AND a signed PDF medical report (StudentDocument DISABILITY_MEDICAL_REP) is attached.
 *
 * It exempts the computer subject only. Nothing is deleted: when the condition stops holding the flag is simply cleared.
 * Grade calculations read the flag in 003-005; this service never computes a total.
 */
class ComputerExemptionService
{
    public const REPORT_TYPE = 'DISABILITY_MEDICAL_REP';
    public const REPORT_MIME = 'application/pdf';

    /** The health status that makes the student blind (the form's «بصرية / كف بصر» choice). */
    public function isBlind(Student $student): bool
    {
        return (bool) $student->has_disability
            && in_array((string) $student->disability_type, Student::BLIND_DISABILITY_LABELS, true);
    }

    /** The derived value: blind AND a signed PDF report on file. */
    public function eligible(Student $student): bool
    {
        if (! $this->isBlind($student)) {
            return false;
        }

        return StudentDocument::query()
            ->where('student_id', $student->id)
            ->where('document_type', self::REPORT_TYPE)
            ->where('mime_type', self::REPORT_MIME)
            ->exists();
    }

    /**
     * Recomputes the flag and stores it. Writes only computer_exempt / computer_exempt_at (never other columns).
     * Returns the derived value.
     */
    public function sync(Student $student): bool
    {
        $exempt = $this->eligible($student);
        $current = (bool) Student::withoutGlobalScopes()->whereKey($student->id)->value('computer_exempt');

        if ($current !== $exempt) {
            $at = now();
            Student::withoutGlobalScopes()->whereKey($student->id)->update([
                'computer_exempt' => $exempt,
                'computer_exempt_at' => $at,
            ]);
            $student->forceFill(['computer_exempt' => $exempt, 'computer_exempt_at' => $at])
                ->syncOriginalAttributes(['computer_exempt', 'computer_exempt_at']);
        }

        return $exempt;
    }
}
