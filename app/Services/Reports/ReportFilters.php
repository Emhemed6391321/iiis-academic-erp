<?php

namespace App\Services\Reports;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Validation of the shared report filters (contracts/http-api.md) and the branch scope in ONE place:
 * a branch user is always limited to the own branch and naming another branch is 403; a central user may name any branch.
 * The scope check runs BEFORE validation so a foreign branch id is refused whatever else is wrong with the request.
 */
final class ReportFilters
{
    public const ROUNDS = ['FIRST', 'SECOND', 'SPECIAL', 'SUPPLEMENTARY', 'ALL'];

    /** @return array<string, mixed> */
    public static function fromRequest(Request $request, User $user): array
    {
        $requested = $request->query('branch_id');
        self::branchFor($user, ($requested === null || $requested === '') ? null : (int) $requested);

        $data = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'year_from' => ['nullable', 'integer', 'exists:academic_years,id'],
            'year_to' => ['nullable', 'integer', 'exists:academic_years,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'study_level_id' => ['nullable', 'integer', 'exists:study_years,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'gender' => ['nullable', Rule::in(['MALE', 'FEMALE', 'ALL'])],
            'enrollment_type' => ['nullable', Rule::in(['REGULAR', 'INTISAB'])],
            'round' => ['nullable', Rule::in(self::ROUNDS)],
            'group_by' => ['nullable', Rule::in(['branch'])],
            'period_key' => ['nullable', 'string', 'max:30'],
            'with_names' => ['nullable', 'boolean'],
            'kind' => ['nullable', Rule::in(['all', 'zero', 'absent_excused', 'absent_unexcused'])],
            'min_failed' => ['nullable', 'integer', 'min:1', 'max:50'],
            'student' => ['nullable', 'string', 'max:100'],
            'include_preliminary' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . (int) config('reports.list_page_max', 200)],
        ], [
            'academic_year_id.exists' => 'العام الدراسي غير موجود.', 'year_from.exists' => 'العام الدراسي غير موجود.', 'year_to.exists' => 'العام الدراسي غير موجود.',
            'branch_id.exists' => 'الفرع غير موجود.', 'study_level_id.exists' => 'المستوى غير موجود.', 'subject_id.exists' => 'المقرر غير موجود.',
            'gender.in' => 'قيمة الجنس غير صالحة.', 'enrollment_type.in' => 'صفة القيد غير صالحة.', 'round.in' => 'الدور غير صالح.',
            'per_page.max' => 'أقصى عدد للصفوف في الصفحة ' . (int) config('reports.list_page_max', 200) . '.',
        ]);

        $preliminary = (bool) ($data['include_preliminary'] ?? false);
        abort_if($preliminary && ! $user->hasPermission('reports.view_preliminary'), 403, 'إظهار الأرقام الأولية يتطلب صلاحية خاصة.');

        $round = $data['round'] ?? 'FIRST';

        return [
            'academic_year_id' => isset($data['academic_year_id']) ? (int) $data['academic_year_id'] : null,
            'year_from' => isset($data['year_from']) ? (int) $data['year_from'] : null,
            'year_to' => isset($data['year_to']) ? (int) $data['year_to'] : null,
            'branch_id' => self::branchFor($user, isset($data['branch_id']) ? (int) $data['branch_id'] : null),
            'study_level_id' => isset($data['study_level_id']) ? (int) $data['study_level_id'] : null,
            'subject_id' => isset($data['subject_id']) ? (int) $data['subject_id'] : null,
            'gender' => ($data['gender'] ?? 'ALL'),
            'enrollment_type' => $data['enrollment_type'] ?? null,
            'round' => $round === 'ALL' ? null : $round,
            'group_by' => $data['group_by'] ?? null,
            'period_key' => $data['period_key'] ?? null,
            'with_names' => (bool) ($data['with_names'] ?? false),
            'kind' => $data['kind'] ?? 'all',
            'min_failed' => isset($data['min_failed']) ? (int) $data['min_failed'] : null,
            'student' => trim((string) ($data['student'] ?? '')) ?: null,
            'include_preliminary' => $preliminary,
            'page' => (int) ($data['page'] ?? 1),
            'per_page' => (int) ($data['per_page'] ?? config('reports.list_page_max', 200)),
        ];
    }

    /** The branch a request may look at: own branch for a branch user (a foreign id is 403), the requested one (or none) for central users. */
    public static function branchFor(User $user, ?int $requested): ?int
    {
        if ($user->hasGlobalAccessScope()) {
            return $requested;
        }
        abort_if($user->branch_id === null, 403, 'حسابك غير مرتبط بفرع.');
        abort_if($requested !== null && $requested !== (int) $user->branch_id, 403, 'لا تملك صلاحية الاطلاع على بيانات فرع آخر.');

        return (int) $user->branch_id;
    }
}
