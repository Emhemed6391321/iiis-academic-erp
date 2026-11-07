<?php

namespace App\Services\Academic;

use App\Models\AcademicYear;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\SubjectYearName;

/**
 * Idempotent seed of the subject catalogue (data-model 4.2, research R8). Called by migration 05 and by the
 * development seeder. firstOrCreate everywhere: a second run creates nothing and never renames an existing subject.
 */
final class SubjectCatalogSeeder
{
    private const LEVELS = [
        1 => ['السنة الأولى (التأسيسية)', 'المرحلة الدراسية الأولى - نظام فصلي'],
        2 => ['السنة الثانية (المتوسطة)', 'المرحلة الدراسية الثانية - نظام فصلي'],
        3 => ['السنة الثالثة (شهادة إتمام المرحلة)', 'مرحلة التخرج والشهادة التخصصية - نظام فترتين وامتحان نهائي'],
    ];

    public function __construct(private readonly ReviewItemRecorder $review) {}

    /** @return array{subjects_created: int, names_created: int, skipped: bool} */
    public function run(): array
    {
        $data = require database_path('data/academic/subjects.php');
        $stats = ['subjects_created' => 0, 'names_created' => 0, 'skipped' => false];

        // The study levels are reference data owned by the academic structure; this seed never creates them.
        $levelIds = $this->studyYearIds();
        if ($levelIds === null) {
            return $stats;
        }
        $yearIds = [];

        // 1. the 36 official subjects (identity = official code)
        $byCode = [];
        foreach (array_keys(self::LEVELS) as $level) {
            foreach ($data['official_names'] as $suffix => $names) {
                $code = $level * 1000 + $suffix;
                $name = is_array($names) ? $names[$level] : $names;
                $subject = Subject::firstOrCreate(['official_code' => $code], [
                    'internal_code' => 'S' . $code,
                    'study_year_id' => $levelIds[$level],
                    'department_id' => null,
                    'kind' => Subject::KIND_CURRENT,
                    'default_name' => $name,
                    'is_active' => true,
                ]);
                $stats['subjects_created'] += $subject->wasRecentlyCreated ? 1 : 0;
                $byCode[$code] = $subject;
            }
        }

        // 2. names of the current subjects in every offered year from 2018 on
        foreach ($byCode as $subject) {
            foreach ($data['current_years'] as $label) {
                $stats['names_created'] += $this->name($subject, $label, $subject->default_name, $yearIds);
            }
        }

        // 3. genuine renames before 2018: same subject, earlier name; the identity rule needs office confirmation
        foreach ($data['renames'] as $rename) {
            foreach (array_keys(self::LEVELS) as $level) {
                $subject = $byCode[$level * 1000 + $rename['suffix']] ?? null;
                if ($subject === null) {
                    continue;
                }
                foreach ($rename['years'] as $label) {
                    $stats['names_created'] += $this->name($subject, $label, $rename['old_name'], $yearIds);
                }
                $this->review->record('SEED_ASSUMPTION', 'subject', $subject->id, [
                    'rule' => 'rename keeps identity',
                    'old_name' => $rename['old_name'],
                    'current_name' => $subject->default_name,
                ]);
            }
        }

        // 4. legacy subjects: no official code, own identity, optional equivalence (Q-007c)
        foreach ($data['legacy'] as $legacy) {
            $subject = Subject::firstOrCreate(['internal_code' => $legacy['internal_code']], [
                'official_code' => null,
                'study_year_id' => $levelIds[$legacy['level']],
                'department_id' => null,
                'kind' => Subject::KIND_LEGACY,
                'default_name' => $legacy['name'],
                'is_active' => true,
            ]);
            $stats['subjects_created'] += $subject->wasRecentlyCreated ? 1 : 0;
            foreach ($legacy['years'] as $label) {
                $stats['names_created'] += $this->name($subject, $label, $legacy['name'], $yearIds);
            }
            $this->review->record('SEED_ASSUMPTION', 'subject', $subject->id, [
                'rule' => 'legacy subject: level and years to be confirmed by the office',
                'level' => $legacy['level'],
            ]);
        }

        return $stats;
    }

    /** @return array<int, int>|null level_order => study_year id, or null while the levels do not exist yet */
    private function studyYearIds(): ?array
    {
        $ids = StudyYear::query()->whereIn('level_order', array_keys(self::LEVELS))->pluck('id', 'level_order')->all();

        return count($ids) === count(self::LEVELS) ? array_map('intval', $ids) : null;
    }

    /** @param array<string, int|null> $yearIds  label => academic year id (null when the year does not exist) */
    private function name(Subject $subject, string $label, string $name, array &$yearIds): int
    {
        if (! array_key_exists($label, $yearIds)) {
            $yearIds[$label] = AcademicYear::query()
                ->where('code', $label)->orWhere('label_gregorian', $label)
                ->orderBy('id')->value('id');
        }
        if ($yearIds[$label] === null) {
            return 0;
        }

        $row = SubjectYearName::firstOrCreate(
            ['subject_id' => $subject->id, 'academic_year_id' => $yearIds[$label]],
            ['name' => $name],
        );

        return $row->wasRecentlyCreated ? 1 : 0;
    }
}
