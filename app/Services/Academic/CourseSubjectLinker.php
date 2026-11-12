<?php

namespace App\Services\Academic;

use App\Models\Course;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;

/**
 * Links legacy courses to the stable catalogue (courses.subject_id, feature 003 FR-018/019). Writes exactly one
 * column, never touches timestamps, and never links a course that does not match exactly one subject.
 */
final class CourseSubjectLinker
{
    public function __construct(private readonly ReviewItemRecorder $review) {}

    /** @return array{linked: int, unmatched: int, ambiguous: int, already: int} */
    public function linkAll(): array
    {
        $stats = ['linked' => 0, 'unmatched' => 0, 'ambiguous' => 0, 'already' => 0];
        $catalogue = $this->catalogue();
        $matcher = $this->matcher();

        $courses = DB::table('courses as c')
            ->leftJoin('study_years as sy', 'sy.id', '=', 'c.study_year_id')
            ->orderBy('c.id')
            ->get(['c.id', 'c.code', 'c.name', 'c.subject_id', 'sy.level_order as level']);

        foreach ($courses as $course) {
            if ($course->subject_id !== null) {
                $stats['already']++;

                continue;
            }
            $result = $matcher->match((string) $course->code, (int) $course->level, (string) $course->name, $catalogue);
            if ($result['status'] === 'MATCHED') {
                DB::table('courses')->where('id', $course->id)->update(['subject_id' => $result['subject_id']]);
                $stats['linked']++;

                continue;
            }
            $this->recordOpen($result['status'], $course->id, $course->code, $course->name);
            $stats[strtolower($result['status'])]++;
        }

        return $stats;
    }

    /** Auto-link for one course (CourseController::store). Returns the subject id or null (review item recorded). */
    public function linkCourse(Course $course): ?int
    {
        if ($course->subject_id !== null) {
            return (int) $course->subject_id;
        }
        $level = (int) DB::table('study_years')->where('id', $course->study_year_id)->value('level_order');
        $result = $this->matcher()->match((string) $course->code, $level, (string) $course->name, $this->catalogue());
        if ($result['status'] !== 'MATCHED') {
            $this->recordOpen($result['status'], $course->id, $course->code, $course->name);

            return null;
        }
        DB::table('courses')->where('id', $course->id)->update(['subject_id' => $result['subject_id']]);
        $course->subject_id = $result['subject_id'];

        return $result['subject_id'];
    }

    /**
     * Read-only matcher for callers that resolve many rows (the rules form import): the catalogue is loaded once.
     *
     * @return \Closure(string, int, string): array{status: string, subject_id?: int, method?: string}
     */
    public function resolver(): \Closure
    {
        $matcher = $this->matcher();
        $catalogue = $this->catalogue();

        return fn (string $code, int $level, string $name): array => $matcher->match($code, $level, $name, $catalogue);
    }

    private function recordOpen(string $status, int $courseId, string $code, string $name): void
    {
        $kind = $status === 'AMBIGUOUS' ? 'COURSE_SUBJECT_AMBIGUOUS' : 'COURSE_SUBJECT_UNMATCHED';
        $this->review->record($kind, 'course', $courseId, ['code' => $code, 'name' => $name]);
    }

    private function matcher(): CourseSubjectMatcher
    {
        return new CourseSubjectMatcher((require database_path('data/academic/subjects.php'))['course_code_prefixes']);
    }

    /** @return list<array{id: int, official_code: ?int, level: int, names: list<string>}> */
    private function catalogue(): array
    {
        $levels = DB::table('study_years')->pluck('level_order', 'id');
        $names = DB::table('subject_year_names')->get(['subject_id', 'name'])->groupBy('subject_id');
        $out = [];
        foreach (Subject::query()->get() as $subject) {
            $out[] = [
                'id' => (int) $subject->id,
                'official_code' => $subject->official_code,
                'level' => (int) ($levels[$subject->study_year_id] ?? 0),
                'names' => array_values(array_unique(array_merge(
                    [$subject->default_name],
                    ($names[$subject->id] ?? collect())->pluck('name')->all(),
                ))),
            ];
        }

        return $out;
    }
}
