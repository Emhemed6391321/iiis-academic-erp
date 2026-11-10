<?php

namespace App\Services\Academic;

use App\Exceptions\Academic\AcademicYearException;
use App\Models\AcademicReviewItem;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Writes of the subject catalogue, sections and course links (feature 003 US3, FR-014..021). Subjects are never
 * deleted; a subject in use is deactivated, not removed (there is no delete route); every write is audited.
 */
final class SubjectCatalogService
{
    /** review kind => permission that lets a user see it (contracts/api.md) */
    private const REVIEW_PERMISSION = [
        'YEAR_LABEL_INVALID' => 'academic_years.manage',
        'AMBIGUOUS_YEAR_STATE' => 'academic_years.manage',
        'COURSE_SUBJECT_UNMATCHED' => 'catalog.manage',
        'COURSE_SUBJECT_AMBIGUOUS' => 'catalog.manage',
        'SEED_ASSUMPTION' => 'catalog.manage',
        'WINDOW_KEY_CONFLICT' => 'periods.manage',
        'BRANCH_CODE_UNMATCHED' => 'branch_exam_codes.manage',
        'BACKFILL_EXCEPTION' => 'enrollments.view',
    ];

    public function __construct(private readonly AcademicAudit $audit) {}

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): Subject
    {
        return DB::transaction(function () use ($attributes): Subject {
            $kind = (string) $attributes['kind'];
            $official = $kind === Subject::KIND_CURRENT ? (int) ($attributes['official_code'] ?? 0) : null;
            if ($kind === Subject::KIND_CURRENT && $official === 0) {
                throw new AcademicYearException('OFFICIAL_CODE_REQUIRED', 'المقرر الرسمي يحتاج رمزاً من 1101 إلى 3112.');
            }
            if ($official !== null && Subject::where('official_code', $official)->exists()) {
                throw new AcademicYearException('OFFICIAL_CODE_DUPLICATE', 'الرمز الرسمي مستخدم مسبقاً لمقرر آخر.');
            }

            $subject = Subject::create([
                'official_code' => $official,
                'internal_code' => $official !== null ? 'S' . $official : 'LEG-' . strtoupper(bin2hex(random_bytes(4))),
                'study_year_id' => (int) $attributes['study_year_id'],
                'department_id' => null,
                'kind' => $kind,
                'default_name' => (string) $attributes['name'],
                'is_active' => true,
            ]);
            $this->audit->record(new AcademicAuditEvent(eventType: 'SUBJECT_CREATED', entityType: 'subject', entityId: $subject->id,
                new: ['name' => $subject->default_name, 'kind' => $kind, 'official_code' => $official]));

            return $subject;
        });
    }

    /** @param  array<string, mixed>  $attributes */
    public function update(Subject $subject, array $attributes): Subject
    {
        return DB::transaction(function () use ($subject, $attributes): Subject {
            $old = ['default_name' => $subject->default_name, 'is_active' => (bool) $subject->is_active];
            $deactivating = array_key_exists('is_active', $attributes) && ! $attributes['is_active'] && $subject->is_active;
            $reason = trim((string) ($attributes['reason'] ?? ''));
            if ($deactivating && mb_strlen($reason) < 5) {
                throw new AcademicYearException('REASON_REQUIRED', 'يجب إدخال سبب تعطيل المقرر (5 أحرف على الأقل).');
            }
            if (array_key_exists('name', $attributes)) {
                $subject->default_name = (string) $attributes['name'];
            }
            if (array_key_exists('is_active', $attributes)) {
                $subject->is_active = (bool) $attributes['is_active'];
            }
            $subject->save();

            $this->audit->record(new AcademicAuditEvent(
                eventType: $deactivating ? 'SUBJECT_DEACTIVATED' : 'SUBJECT_UPDATED',
                entityType: 'subject',
                entityId: $subject->id,
                old: $old,
                new: ['default_name' => $subject->default_name, 'is_active' => (bool) $subject->is_active],
                reason: $deactivating ? $reason : null,
            ));

            return $subject->fresh();
        });
    }

    public function linkEquivalent(Subject $subject, ?int $equivalentId): Subject
    {
        return DB::transaction(function () use ($subject, $equivalentId): Subject {
            if ($equivalentId !== null) {
                if ($subject->kind !== Subject::KIND_LEGACY) {
                    throw new AcademicYearException('EQUIVALENT_ONLY_LEGACY', 'ربط التكافؤ اليدوي يخص المقررات التاريخية فقط.');
                }
                if ($equivalentId === $subject->id) {
                    throw new AcademicYearException('EQUIVALENT_SELF', 'لا يمكن ربط المقرر بنفسه.');
                }
            }
            $old = $subject->equivalent_subject_id;
            $subject->forceFill(['equivalent_subject_id' => $equivalentId])->save();
            $this->audit->record(new AcademicAuditEvent(eventType: 'SUBJECT_EQUIVALENT_LINKED', entityType: 'subject', entityId: $subject->id,
                old: ['equivalent_subject_id' => $old], new: ['equivalent_subject_id' => $equivalentId]));

            return $subject->fresh();
        });
    }

    public function createSection(string $name, int $sectionCode): int
    {
        return DB::transaction(function () use ($name, $sectionCode): int {
            $id = DB::table('departments')->insertGetId([
                'code' => 'SECTION_' . $sectionCode . '_' . strtoupper(bin2hex(random_bytes(3))),
                'name' => $name,
                'section_code' => $sectionCode,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record(new AcademicAuditEvent(eventType: 'SECTION_CREATED', entityType: 'department', entityId: $id,
                new: ['name' => $name, 'section_code' => $sectionCode]));

            return $id;
        });
    }

    /** @param  array<string, mixed>  $attributes */
    public function updateSection(int $departmentId, array $attributes): void
    {
        DB::transaction(function () use ($departmentId, $attributes): void {
            $row = DB::table('departments')->where('id', $departmentId)->first();
            if ($row === null) {
                throw new AcademicYearException('SECTION_NOT_FOUND', 'الشعبة غير موجودة.');
            }
            $update = [];
            if (array_key_exists('name', $attributes)) {
                $update['name'] = (string) $attributes['name'];
            }
            if (array_key_exists('is_active', $attributes)) {
                $update['is_active'] = (int) (bool) $attributes['is_active'];
            }
            if ($update === []) {
                return;
            }
            DB::table('departments')->where('id', $departmentId)->update($update + ['updated_at' => now()]);
            $this->audit->record(new AcademicAuditEvent(eventType: 'SECTION_UPDATED', entityType: 'department', entityId: $departmentId,
                old: ['name' => $row->name, 'is_active' => (bool) $row->is_active], new: $update));
        });
    }

    /** @return list<array<string, mixed>> */
    public function reviewItemsFor(?User $user, ?string $kind, ?string $resolved): array
    {
        $query = AcademicReviewItem::query()->orderBy('id');
        if ($kind !== null && $kind !== '') {
            $query->where('kind', $kind);
        }
        if ($resolved === '0' || $resolved === 'false') {
            $query->whereNull('resolved_at');
        } elseif ($resolved === '1' || $resolved === 'true') {
            $query->whereNotNull('resolved_at');
        }

        $visible = array_keys(array_filter(self::REVIEW_PERMISSION, fn (string $perm) => $user?->hasPermission($perm)));

        return $query->whereIn('kind', $visible)->get()
            ->map(fn (AcademicReviewItem $i) => $i->toArray())->values()->all();
    }

    public function resolveReviewItem(User $user, int $id, string $note): void
    {
        $item = AcademicReviewItem::findOrFail($id);
        $permission = self::REVIEW_PERMISSION[$item->kind] ?? null;
        if ($permission === null || ! $user->hasPermission($permission)) {
            throw new AcademicYearException('FORBIDDEN', 'لا تملك صلاحية إغلاق هذا النوع من عناصر المراجعة.');
        }
        DB::transaction(function () use ($item, $user, $note): void {
            $item->resolve($user->id, $note);
            $this->audit->record(new AcademicAuditEvent(eventType: 'SUBJECT_UPDATED', entityType: 'academic_review_item', entityId: $item->id,
                new: ['resolved' => $note], actorId: $user->id));
        });
    }

    public function linkCourseManually(int $courseId, int $subjectId, string $reason): int
    {
        $course = DB::table('courses')->where('id', $courseId)->first(['id', 'study_year_id']);
        if ($course === null) {
            throw new AcademicYearException('COURSE_NOT_FOUND', 'المقرر غير موجود.');
        }
        $subject = DB::table('subjects')->where('id', $subjectId)->first(['id', 'study_year_id']);
        if ($subject === null) {
            throw new AcademicYearException('SUBJECT_NOT_FOUND', 'المقرر المختار غير موجود في الكتالوج.');
        }
        if ((int) $subject->study_year_id !== (int) $course->study_year_id) {
            throw new AcademicYearException('LEVEL_MISMATCH', 'مستوى المقرر المختار لا يطابق مستوى هذا المقرر.');
        }

        return DB::transaction(function () use ($courseId, $subjectId, $reason): int {
            $old = DB::table('courses')->where('id', $courseId)->value('subject_id');
            DB::table('courses')->where('id', $courseId)->update(['subject_id' => $subjectId]);
            $this->audit->record(new AcademicAuditEvent(eventType: 'COURSE_SUBJECT_LINKED', entityType: 'course', entityId: $courseId,
                old: ['subject_id' => $old], new: ['subject_id' => $subjectId], reason: $reason));

            return $subjectId;
        });
    }
}
