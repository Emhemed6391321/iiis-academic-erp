<?php

namespace Tests\Feature\Registration\Concerns;

use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Models\StudyYear;
use App\Models\User;

/**
 * Helpers shared by the US3 tests: window states, a non-Libyan exceptional submission and the HQ decision call.
 */
trait SubmitsExceptionalRegistrations
{
    use BuildsRegistrationPayload;

    /** Replaces the REGISTRATION window of the current year with one in the requested state: open | closed | disabled | missing. */
    protected function setRegistrationWindow(string $state): void
    {
        $year = AcademicYear::where('is_current', true)->firstOrFail();
        OperationalWindow::where('academic_year_id', $year->id)->where('window_type', 'REGISTRATION')->delete();

        if ($state === 'missing') {
            return;
        }

        OperationalWindow::create([
            'academic_year_id' => $year->id,
            'window_type' => 'REGISTRATION',
            'title' => 'نافذة التسجيل',
            'start_at' => $state === 'closed' ? now()->subDays(20) : now()->subDay(),
            'end_at' => $state === 'closed' ? now()->subDays(2) : now()->addDays(10),
            'is_active' => $state !== 'disabled',
            'created_by' => $this->gm->id,
        ]);
    }

    protected function levelYearId(int $level): int
    {
        return (int) StudyYear::where('level_order', $level)->firstOrFail()->id;
    }

    /** A complete non-Libyan registration (reason NON_LIBYAN_REGISTRATION) plus the guardian request and the justification. */
    protected function exceptionalPayload(array $overrides = [], array $extra = []): array
    {
        $payload = $this->registrationPayload(array_merge([
            'nationality_category' => 'OTHER', 'national_id' => null, 'passport_number' => 'AB123456', 'nationality' => 'مصري',
        ], $overrides), $this->branchA->id);

        return array_merge($payload, [
            'justification' => 'سبب كافٍ لطلب التسجيل الاستثنائي',
            'guardian_request' => $this->pdfFile('guardian.pdf'),
        ], $extra);
    }

    protected function postExceptional(array $payload, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->managerA)
            ->post('/api/v1/students/exceptional-registration', $payload, ['Accept' => 'application/json']);
    }

    protected function decideRequest(int $requestId, string $outcome = 'APPROVED', ?string $notes = null, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->gm)
            ->postJson("/api/v1/admin-requests/{$requestId}/decide", array_filter(['outcome' => $outcome, 'notes' => $notes]));
    }
}
