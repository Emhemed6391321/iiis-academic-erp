<?php

namespace App\Http\Controllers\Api\Academic;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Minimal read-only lookups for the academic screens, so a form does not depend on a wider permission
 * (curriculum.view / branches.view). Each route carries its own specific permission middleware.
 */
class AcademicLookupController extends Controller
{
    /** GET study-levels (catalog.manage|rules.view): id, name, order. */
    public function studyLevels(): JsonResponse
    {
        $rows = DB::table('study_years')->orderBy('level_order')->get(['id', 'name', 'level_order'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'order' => (int) $r->level_order])->values();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    /** GET branches-lookup (periods.manage|windows.grant_exception): id, name. A branch-scoped user sees only their own branch. */
    public function branches(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = DB::table('branches')->orderBy('id');
        if (! $user->hasGlobalAccessScope()) {
            $query->where('id', (int) $user->branch_id);
        }
        $rows = $query->get(['id', 'name'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => $b->name])->values();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    /** GET courses-lookup?year_id= (catalog.manage): the old courses a subject can be linked to. */
    public function courses(Request $request): JsonResponse
    {
        $query = DB::table('courses as c')
            ->leftJoin('study_years as y', 'y.id', '=', 'c.study_year_id')
            ->orderBy('c.id')
            ->select('c.id', 'c.code', 'c.name', 'y.level_order as level', 'c.subject_id', 'c.academic_year_id');
        if ($request->filled('year_id')) {
            // A course saved without a year counts as a course of the current year.
            $yearId = (int) $request->input('year_id');
            $isCurrent = DB::table('academic_years')->where('id', $yearId)->where('is_current', true)->exists();
            $query->where(function ($w) use ($yearId, $isCurrent) {
                $w->where('c.academic_year_id', $yearId);
                if ($isCurrent) {
                    $w->orWhereNull('c.academic_year_id');
                }
            });
        }
        $rows = $query->get()->map(fn ($c) => [
            'id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name,
            'level' => $c->level !== null ? (int) $c->level : null,
            'subject_id' => $c->subject_id !== null ? (int) $c->subject_id : null,
            'academic_year_id' => $c->academic_year_id !== null ? (int) $c->academic_year_id : null,
        ])->values();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }
}
