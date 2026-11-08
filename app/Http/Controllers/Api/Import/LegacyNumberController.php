<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\Import\ImportException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * US8: search the permanent legacy study number (exact value or prefix; text, so leading zeros count) and list the inbox folder.
 * The search reads through the Student model, so BranchScope applies: a branch user finds only his own branch's students.
 * There is deliberately no route that edits or deletes a legacy number.
 */
class LegacyNumberController extends Controller
{
    private const MIN_LENGTH = 3;

    private const LIMIT = 50;

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('legacy_number', ''));
        if (mb_strlen($q) < self::MIN_LENGTH) {
            throw new ImportException('VALIDATION', 'اكتب ' . self::MIN_LENGTH . ' خانات على الأقل من الرقم الدراسي القديم للبحث.', 422, ['legacy_number' => ['مطلوب (' . self::MIN_LENGTH . ' خانات على الأقل)']]);
        }
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';

        $rows = DB::table('legacy_study_numbers')->whereNull('import_voided_at')->whereRaw("number like ? escape '\\'", [$like])->orderBy('number')->limit(500)
            ->get(['student_id', 'number', 'source', 'first_seen_year_id', 'created_at']);
        $visible = Student::query()->whereIn('id', $rows->pluck('student_id')->unique()->all())->with('branch:id,name')->get()->keyBy('id');

        $byNumber = [];
        foreach ($rows as $r) {
            if ($visible->has($r->student_id)) {
                $byNumber[$r->number][$r->student_id] = true;
            }
        }
        $years = DB::table('academic_years')->whereIn('id', $rows->pluck('first_seen_year_id')->filter()->unique()->all())->pluck('name', 'id');

        $items = [];
        foreach ($rows->groupBy('student_id') as $studentId => $numbers) {
            $s = $visible->get($studentId);
            if ($s === null) {
                continue;
            }
            $conflict = false;
            $matched = [];
            foreach ($numbers as $n) {
                $shared = count($byNumber[$n->number] ?? []) > 1;
                $conflict = $conflict || $shared;
                $matched[] = ['number' => $n->number, 'source' => $n->source, 'first_seen_year' => $n->first_seen_year_id ? ($years[$n->first_seen_year_id] ?? null) : null, 'created_at' => $n->created_at, 'shared' => $shared];
            }
            $items[] = [
                'student_id' => (int) $s->id, 'name' => trim(implode(' ', array_filter([$s->first_name, $s->father_name, $s->grandfather_name, $s->family_name]))),
                'national_id' => $s->national_id, 'academic_number' => $s->academic_number, 'branch_id' => (int) $s->branch_id, 'branch_name' => $s->branch?->name,
                'matched_numbers' => $matched, 'conflict' => $conflict,
            ];
            if (count($items) >= self::LIMIT) {
                break;
            }
        }

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'تم البحث بالرقم الدراسي القديم.', 'data' => [
            'items' => $items, 'total' => count($items), 'conflict' => (bool) array_filter($items, fn ($i) => $i['conflict']),
        ]]);
    }

    /** Files dropped in the inbox folder for uploads the web limits refuse (R3); only spreadsheet / csv files are listed. */
    public function inbox(): JsonResponse
    {
        $dir = (string) config('import.inbox_path');
        $items = [];
        if (is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $name) {
                $path = $dir . DIRECTORY_SEPARATOR . $name;
                if (is_file($path) && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), (array) config('import.upload_extensions', ['xlsx', 'csv']), true)) {
                    $items[] = ['name' => $name, 'size_bytes' => filesize($path), 'modified_at' => date('Y-m-d H:i:s', (int) filemtime($path))];
                }
            }
        }

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'تم جلب ملفات صندوق الملفات الكبيرة.', 'data' => ['items' => $items, 'total' => count($items)]]);
    }
}
