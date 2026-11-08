<?php

namespace App\Services\Import;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Import\ImportCodeMap;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\AcademicYear;
use App\Services\Academic\SubjectCatalogService;
use Illuminate\Support\Facades\DB;

/**
 * The editable code tables (FR-002/FR-004). A line is added, edited, deactivated and re-activated, NEVER deleted (the
 * model refuses it and no route exists); every change writes IMPORT_CODE_CHANGED with the old and new values and a
 * mandatory written reason. The external code of a line that staged rows already used is frozen (only its target or
 * its active flag may change), so an earlier validation report never silently changes meaning.
 */
class CodeMapService
{
    /** map_type => [target_type, model class] for the types that point at a record. */
    private const TARGETS = [
        'branch' => ['branch', Branch::class],
        'subject' => ['subject', Subject::class],
        'section' => ['department', Department::class],
        'year' => ['academic_year', AcademicYear::class],
    ];

    private const INTERNAL = ['enrollment_type' => ['REGULAR', 'INTISAB'], 'gender' => ['MALE', 'FEMALE']];

    private const FIELDS = ['map_type', 'external_code', 'historical_name', 'academic_year_id', 'target_type', 'target_id', 'internal_code', 'hijri_year', 'gregorian_year', 'is_active', 'note'];

    public function __construct(private readonly ImportAuditor $auditor, private readonly SubjectCatalogService $catalog) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data, string $reason): ImportCodeMap
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($data, $reason) {
            $values = $this->normalise($data, null);
            $map = ImportCodeMap::query()->create($values);
            $this->auditor->codeChanged($map, null, $this->snapshot($map), $reason);

            return $map;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(ImportCodeMap $map, array $data, string $reason): ImportCodeMap
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($map, $data, $reason) {
            $old = $this->snapshot($map);
            $values = $this->normalise($data + $old, $map);
            if ($this->isInUse($map)) {
                foreach (['map_type', 'external_code', 'historical_name'] as $frozen) {
                    if (($values[$frozen] ?? null) !== ($old[$frozen] ?? null)) {
                        throw new ImportException('CODE_IN_USE', 'هذا الرمز استُعمل في صفوف استيراد؛ لا يُغيَّر رمزه أو اسمه، يمكن تعطيله أو تعديل المقابل له فقط.', 422);
                    }
                }
            }
            $map->forceFill($values)->save();
            $this->auditor->codeChanged($map, $old, $this->snapshot($map), $reason);

            return $map->refresh();
        });
    }

    public function deactivate(ImportCodeMap $map, string $reason): ImportCodeMap
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($map, $reason) {
            if (! $map->is_active) {
                throw new ImportException('ALREADY_INACTIVE', 'سطر الرمز معطّل مسبقاً.', 422);
            }
            $old = $this->snapshot($map);
            $map->forceFill(['is_active' => false])->save();
            $this->auditor->codeChanged($map, $old, $this->snapshot($map), $reason);

            return $map->refresh();
        });
    }

    /**
     * Links old subject names to the catalogue. Each item: historical_name (+ optional academic_year_id), then EITHER
     * subject_id (an existing catalogue subject) OR create_legacy {study_year_id[, name]} which adds a LEGACY subject
     * with an internal H-xxxxx code; optional equivalent_subject_id is for statistics only and never touches results.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, ImportCodeMap>
     */
    public function bulkLinkSubjects(array $items, string $reason): array
    {
        $this->requireReason($reason);
        if ($items === []) {
            throw new ImportException('VALIDATION_ERROR', 'لم تُرسل أسماء للربط.', 422);
        }

        return DB::transaction(function () use ($items, $reason) {
            $out = [];
            foreach ($items as $i => $item) {
                $name = trim((string) ($item['historical_name'] ?? ''));
                if ($name === '') {
                    throw new ImportException('VALIDATION_ERROR', 'اسم المقرر القديم مطلوب في السطر ' . ($i + 1) . '.', 422);
                }
                $yearId = isset($item['academic_year_id']) && $item['academic_year_id'] !== '' ? (int) $item['academic_year_id'] : null;
                $internal = null;

                if (! empty($item['subject_id'])) {
                    $subject = Subject::query()->find((int) $item['subject_id']) ?? throw new ImportException('VALIDATION_ERROR', "المقرر المختار للاسم «{$name}» غير موجود في الكتالوج.", 422);
                } elseif (! empty($item['create_legacy']) && is_array($item['create_legacy'])) {
                    $levelId = (int) ($item['create_legacy']['study_year_id'] ?? 0);
                    if (! StudyYear::query()->whereKey($levelId)->exists()) {
                        throw new ImportException('VALIDATION_ERROR', "حدّد المستوى الدراسي للمقرر القديم «{$name}».", 422);
                    }
                    $subject = $this->catalog->create(['kind' => Subject::KIND_LEGACY, 'study_year_id' => $levelId, 'name' => trim((string) ($item['create_legacy']['name'] ?? '')) ?: $name]);
                    $internal = 'H-' . str_pad((string) $subject->id, 5, '0', STR_PAD_LEFT);
                    if (! empty($item['equivalent_subject_id'])) {
                        $this->catalog->linkEquivalent($subject, (int) $item['equivalent_subject_id']);
                    }
                } else {
                    throw new ImportException('VALIDATION_ERROR', "اختر مقرراً من الكتالوج أو أنشئ مقرراً تاريخياً للاسم «{$name}».", 422);
                }

                $existing = ImportCodeMap::query()->where('map_type', 'subject')->where('historical_name', $name)
                    ->when($yearId === null, fn ($q) => $q->whereNull('academic_year_id'), fn ($q) => $q->where('academic_year_id', $yearId))->first();
                $values = ['map_type' => 'subject', 'historical_name' => $name, 'academic_year_id' => $yearId, 'target_type' => 'subject',
                    'target_id' => $subject->id, 'internal_code' => $internal ?? $existing?->internal_code, 'is_active' => true, 'note' => $item['note'] ?? null];
                if ($existing) {
                    $old = $this->snapshot($existing);
                    $existing->forceFill($values)->save();
                    $this->auditor->codeChanged($existing, $old, $this->snapshot($existing), $reason);
                    $out[] = $existing->refresh();
                } else {
                    $map = ImportCodeMap::query()->create($values);
                    $this->auditor->codeChanged($map, null, $this->snapshot($map), $reason);
                    $out[] = $map;
                }
            }

            return $out;
        });
    }

    /** Whether any staged row (any batch) used this line's code or name. */
    public function isInUse(ImportCodeMap $map): bool
    {
        $needles = [];
        $column = ['branch' => 'branch_code', 'subject' => 'subject_code', 'enrollment_type' => 'enrollment_type_code', 'gender' => 'gender_code', 'section' => 'section_code'][$map->map_type] ?? null;
        if ($map->map_type === 'year' && $map->external_code !== null) {
            $needles[] = '%"academic_year":"' . $map->external_code . '%';
        } elseif ($column !== null && $map->external_code !== null) {
            $needles[] = '%"' . $column . '":' . json_encode((string) $map->external_code) . '%';
        }
        if ($map->map_type === 'subject' && $map->historical_name !== null) {
            $needles[] = '%"subject_name_historical":' . json_encode($map->historical_name, JSON_UNESCAPED_UNICODE) . '%';
        }
        foreach ($needles as $needle) {
            if (DB::table('import_rows')->where('raw_json', 'like', $needle)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function snapshot(ImportCodeMap $map): array
    {
        return $map->only(self::FIELDS);
    }

    private function requireReason(string $reason): void
    {
        if (mb_strlen(trim($reason)) < (int) config('audit.min_reason_length', 5)) {
            throw new ImportException('REASON_REQUIRED', 'سبب التغيير مطلوب (لا يقل عن ' . (int) config('audit.min_reason_length', 5) . ' أحرف).', 422);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalise(array $data, ?ImportCodeMap $current): array
    {
        $type = (string) ($data['map_type'] ?? '');
        if (! in_array($type, ImportCodeMap::TYPES, true)) {
            throw new ImportException('VALIDATION_ERROR', 'نوع جدول الرموز غير معروف.', 422, ['map_type' => ['نوع جدول الرموز غير معروف.']]);
        }
        $external = isset($data['external_code']) && trim((string) $data['external_code']) !== '' ? trim((string) $data['external_code']) : null;
        $name = isset($data['historical_name']) && trim((string) $data['historical_name']) !== '' ? trim((string) $data['historical_name']) : null;
        if ($external === null && $name === null) {
            throw new ImportException('VALIDATION_ERROR', 'أدخل الرمز أو الاسم التاريخي.', 422, ['external_code' => ['أدخل الرمز أو الاسم التاريخي.']]);
        }
        $yearId = isset($data['academic_year_id']) && $data['academic_year_id'] !== '' && $data['academic_year_id'] !== null ? (int) $data['academic_year_id'] : null;
        if ($yearId !== null && ! AcademicYear::query()->whereKey($yearId)->exists()) {
            throw new ImportException('VALIDATION_ERROR', 'العام الدراسي المحدد غير موجود.', 422, ['academic_year_id' => ['العام الدراسي المحدد غير موجود.']]);
        }
        $active = array_key_exists('is_active', $data) ? filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN) : true;

        $targetType = null;
        $targetId = isset($data['target_id']) && $data['target_id'] !== '' && $data['target_id'] !== null ? (int) $data['target_id'] : null;
        $internal = isset($data['internal_code']) && trim((string) $data['internal_code']) !== '' ? trim((string) $data['internal_code']) : null;
        if (isset(self::TARGETS[$type])) {
            [$targetType, $model] = self::TARGETS[$type];
            if ($targetId !== null && ! $model::withoutGlobalScopes()->whereKey($targetId)->exists()) {
                throw new ImportException('VALIDATION_ERROR', 'المقابل المحدد غير موجود في النظام.', 422, ['target_id' => ['المقابل المحدد غير موجود في النظام.']]);
            }
            if ($targetId === null && $active) {
                throw new ImportException('TARGET_REQUIRED', 'السطر الفعّال يحتاج مقابلاً في النظام؛ اتركه معطّلاً إن لم يوجد مقابل بعد.', 422, ['target_id' => ['المقابل مطلوب للسطر الفعّال.']]);
            }
        } else {
            $targetType = $type;
            $targetId = null;
            if (! in_array($internal, self::INTERNAL[$type] ?? [], true)) {
                throw new ImportException('VALIDATION_ERROR', 'القيمة الداخلية غير صالحة لهذا النوع.', 422, ['internal_code' => ['القيمة الداخلية غير صالحة لهذا النوع.']]);
            }
        }

        $dup = ImportCodeMap::query()->where('map_type', $type)
            ->when($external !== null, fn ($q) => $q->where('external_code', $external), fn ($q) => $q->whereNull('external_code')->where('historical_name', $name))
            ->when($yearId === null, fn ($q) => $q->whereNull('academic_year_id'), fn ($q) => $q->where('academic_year_id', $yearId))
            ->when($current, fn ($q) => $q->where('id', '!=', $current->id))->exists();
        if ($dup) {
            throw new ImportException('CODE_DUPLICATE', 'هذا الرمز موجود مسبقاً لنفس النوع والعام.', 422, ['external_code' => ['هذا الرمز موجود مسبقاً لنفس النوع والعام.']]);
        }

        return [
            'map_type' => $type, 'external_code' => $external, 'historical_name' => $name, 'academic_year_id' => $yearId,
            'target_type' => $targetType, 'target_id' => $targetId, 'internal_code' => $internal,
            'hijri_year' => isset($data['hijri_year']) && $data['hijri_year'] !== '' ? (int) $data['hijri_year'] : null,
            'gregorian_year' => isset($data['gregorian_year']) && $data['gregorian_year'] !== '' ? (int) $data['gregorian_year'] : null,
            'is_active' => $active, 'note' => $data['note'] ?? null,
        ];
    }
}
