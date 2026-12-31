<?php

namespace App\Services\Academic;

use App\Domain\Rules\Validation\PolicyShapeValidator;
use App\Domain\Rules\Validation\RuleSetValidator;
use App\Domain\Rules\Validation\Violation;
use App\Exceptions\Academic\RuleSetException;
use App\Models\AcademicYear;
use App\Models\RuleSet;
use App\Models\RuleSetVersion;
use App\Models\StudyYear;
use App\Models\SubjectRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of rule-set versions (feature 003 US4, research R5). Every write runs in one transaction together
 * with its AcademicAudit entry, so an audit failure rolls the change back. Only a DRAFT is mutable; PUBLISHED changes
 * only through withdraw / freeze / first use; FROZEN accepts nothing. A year has one PUBLISHED version at most: publishing
 * withdraws the one before it and moves the year's mark sheets to the new rules (RuleVersionRollout).
 */
final class RuleSetVersionService
{
    public const ENROLLMENT_TYPES = ['REGULAR', 'INTISAB'];

    /** Rule columns a caller may set (the key columns and bookkeeping are handled separately). */
    private const RULE_FIELDS = [
        'max_mark', 'min_mark', 'max_coursework', 'max_exam', 'max_period', 'exam_min_mode', 'exam_min_percent_bp', 'exam_min_rounding',
        'exam_min_value', 'require_total_min', 'require_exam_min', 'raise_points', 'raise_scope', 'raise_in_second_round',
        'second_round_max_exam', 'second_round_min_mark', 'second_round_exam_min', 'is_exemptible', 'term_scheme', 'combine_method', 'terms', 'notes',
    ];

    /** Fields a brand-new rule must provide (the table has no default for them). */
    private const REQUIRED_NEW_RULE_FIELDS = ['max_mark', 'min_mark', 'max_coursework', 'max_exam', 'terms'];

    private const MIN_REASON = 5;

    /** Largest batch accepted by saveRules (contracts/api.md). */
    public const MAX_BATCH = 100;

    public function __construct(
        private readonly AcademicAudit $audit,
        private readonly RuleSetSnapshotBuilder $builder,
        private readonly RuleSetComparer $comparer,
        private readonly RuleBatchValidator $batchValidator,
        private readonly RuleVersionRollout $rollout,
        private readonly RuleSetResolver $resolver,
    ) {}

    /**
     * Creates the next DRAFT of a year: blank, or a copy of any version (previous year or previous version of the same
     * year). The source is read only. A version after the first one needs a documented reason (constitution II).
     */
    public function createVersion(AcademicYear|int $year, string $mode, ?RuleSetVersion $source = null, ?string $reason = null): RuleSetVersion
    {
        if (! in_array($mode, ['blank', 'copy'], true)) {
            throw new RuleSetException('MODE_INVALID', 'نمط الإنشاء يجب أن يكون blank أو copy.');
        }
        if ($mode === 'copy' && $source === null) {
            throw new RuleSetException('SOURCE_REQUIRED', 'اختر الإصدار المراد النسخ منه.');
        }
        $yearId = $year instanceof AcademicYear ? $year->id : $year;
        $this->assertYearOpen($yearId);

        return DB::transaction(function () use ($yearId, $mode, $source, $reason): RuleSetVersion {
            $set = RuleSet::firstOrCreate(['academic_year_id' => $yearId]);
            $versionNo = ((int) RuleSetVersion::where('rule_set_id', $set->id)->max('version_no')) + 1;
            $reason = $reason === null ? null : trim($reason);
            if ($versionNo > 1 && mb_strlen((string) $reason) < self::MIN_REASON) {
                throw new RuleSetException('REASON_REQUIRED', 'يجب إدخال سبب الإصدار الجديد (5 أحرف على الأقل) لتوثيقه.');
            }

            $version = RuleSetVersion::create([
                'rule_set_id' => $set->id,
                'version_no' => $versionNo,
                'status' => RuleSetVersion::DRAFT,
                'policy' => $mode === 'copy' ? $source->policy : ['schema_version' => 1],
                'policy_schema_version' => $mode === 'copy' ? $source->policy_schema_version : 1,
                'row_version' => 1,
                'copied_from_version_id' => $mode === 'copy' ? $source->id : null,
                'change_reason' => $reason === '' ? null : $reason,
                'created_by' => Auth::id(),
            ]);

            $copied = $mode === 'copy' ? $this->copyRules($source, $version) : 0;

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'RULE_VERSION_CREATED',
                entityType: 'rule_set_version',
                entityId: $version->id,
                new: ['academic_year_id' => $yearId, 'version_no' => $versionNo, 'mode' => $mode, 'copied_from_version_id' => $source?->id, 'rules_copied' => $copied],
                reason: $reason ?: null,
            ));

            return $version->fresh();
        });
    }

    /**
     * A deactivated catalogue subject stays in a copied version, but the user is told (spec 003 edge case).
     *
     * @return array<int, array{path: string, code: string, message: string}>
     */
    public function deactivatedSubjectWarnings(RuleSetVersion $version): array
    {
        $names = DB::table('subjects')->where('is_active', false)
            ->whereIn('id', DB::table('subject_rules')->where('rule_set_version_id', $version->id)->select('subject_id'))
            ->orderBy('id')->pluck('default_name')->all();

        return $names === [] ? [] : [['path' => '', 'code' => 'SUBJECT_DEACTIVATED',
            'message' => 'مقررات معطّلة في الكتالوج بقيت في الإصدار المنسوخ: ' . implode('، ', $names) . '.']];
    }

    /** A new DRAFT copied from a published or frozen version of the same year; the reason is mandatory. */
    public function createAmendment(RuleSetVersion $from, string $reason): RuleSetVersion
    {
        return $this->createVersion((int) $from->ruleSet()->value('academic_year_id'), 'copy', $from, $reason);
    }

    /**
     * Replaces the policy of a DRAFT. $expectedRowVersion is the row_version the editor loaded; a different current
     * value means somebody saved first (STALE_ROW_VERSION).
     *
     * @param  array<string, mixed>  $policy
     */
    public function updatePolicy(RuleSetVersion $version, array $policy, int $expectedRowVersion, ?string $reason = null): RuleSetVersion
    {
        return DB::transaction(function () use ($version, $policy, $expectedRowVersion, $reason): RuleSetVersion {
            $current = $this->editable($version);

            $errors = array_filter((new PolicyShapeValidator())->validate($policy), fn (Violation $v) => $v->severity === Violation::ERROR);
            $errors = [...$errors, ...$this->unknownTotalLevels($policy)];
            if ($errors !== []) {
                throw new RuleSetException('POLICY_INVALID', 'سياسة العام غير صالحة؛ صحّح الحقول المعلَّمة.', $this->errorList($errors));
            }

            [$old, $new] = $this->changedPaths($current->policy, $policy);
            if ($old === [] && $new === []) {
                return $current;
            }

            $updated = DB::table('rule_set_versions')
                ->where('id', $current->id)->where('status', RuleSetVersion::DRAFT)->where('row_version', $expectedRowVersion)
                ->update(['policy' => json_encode($policy, JSON_UNESCAPED_UNICODE), 'row_version' => $expectedRowVersion + 1, 'updated_at' => now()]);
            if ($updated !== 1) {
                throw new RuleSetException('STALE_ROW_VERSION', 'عُدِّل هذا الإصدار من مستخدم آخر؛ أعد تحميله ثم أعد المحاولة.');
            }

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'RULE_POLICY_CHANGED',
                entityType: 'rule_set_version',
                entityId: $current->id,
                old: $old,
                new: $new,
                reason: $reason === null || trim($reason) === '' ? null : trim($reason),
            ));

            return $current->fresh();
        });
    }

    /**
     * Creates or updates the rule identified by (level or study_year_id, subject_id, enrollment_type) in a DRAFT.
     * For an existing rule $expectedRowVersion guards against a concurrent save.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function saveRule(RuleSetVersion $version, array $attributes, ?int $expectedRowVersion = null): SubjectRule
    {
        return DB::transaction(function () use ($version, $attributes, $expectedRowVersion): SubjectRule {
            $current = $this->editable($version);
            $result = $this->upsertRule($current, $attributes, $expectedRowVersion);
            if ($result['operation'] !== 'unchanged') {
                $this->audit->record(new AcademicAuditEvent(
                    eventType: 'RULES_CHANGED',
                    entityType: 'rule_set_version',
                    entityId: $current->id,
                    old: $result['old'] === [] ? null : $result['old'],
                    new: $result['new'],
                    payload: ['rule_id' => $result['rule']->id, 'operation' => $result['operation']],
                ));
            }

            return $result['rule'];
        });
    }

    /**
     * Saves up to MAX_BATCH rules of a DRAFT in one transaction (all or nothing): every cell is validated first, a stale
     * row_version aborts the whole batch, and one RULES_CHANGED entry lists (rule, field, old, new) for every change.
     *
     * @param  array<int, array<string, mixed>>  $rules
     * @return array<int, SubjectRule> in input order
     */
    public function saveRules(RuleSetVersion $version, array $rules): array
    {
        if ($rules === [] || ! array_is_list($rules)) {
            throw new RuleSetException('BATCH_EMPTY', 'أرسل قاعدة واحدة على الأقل.');
        }
        if (count($rules) > self::MAX_BATCH) {
            throw new RuleSetException('BATCH_TOO_LARGE', 'الدفعة تتجاوز الحد الأقصى (' . self::MAX_BATCH . ' قاعدة)؛ قسّمها إلى دفعات أصغر.');
        }

        return DB::transaction(function () use ($version, $rules): array {
            $current = $this->editable($version);

            $errors = $this->batchValidator->validate($rules, $current->id, self::RULE_FIELDS, self::REQUIRED_NEW_RULE_FIELDS);
            if ($errors !== []) {
                throw new RuleSetException('RULES_INVALID', 'تعذّر حفظ الدفعة؛ صحّح الخلايا المعلَّمة. لم يُحفظ شيء.', $errors);
            }

            $saved = [];
            $changes = [];
            foreach ($rules as $attributes) {
                $expected = isset($attributes['row_version']) ? (int) $attributes['row_version'] : null;
                $result = $this->upsertRule($current, $attributes, $expected);
                $saved[] = $result['rule'];
                foreach ($result['new'] as $field => $value) {
                    $changes[] = [
                        'rule_id' => $result['rule']->id, 'level' => $result['level'], 'subject_id' => (int) $result['rule']->subject_id,
                        'enrollment_type' => $result['rule']->enrollment_type, 'operation' => $result['operation'],
                        'field' => $field, 'old' => $result['old'][$field] ?? null, 'new' => $value,
                    ];
                }
            }

            if ($changes !== []) {
                $this->audit->record(new AcademicAuditEvent(
                    eventType: 'RULES_CHANGED',
                    entityType: 'rule_set_version',
                    entityId: $current->id,
                    payload: ['operation' => 'batch', 'rules_in_batch' => count($rules), 'changes' => $changes],
                ));
            }

            return $saved;
        });
    }

    /** Removes one rule row of a DRAFT (the row is a draft setting, not an academic record); published and frozen versions refuse. */
    public function deleteRule(RuleSetVersion $version, int $ruleId): void
    {
        DB::transaction(function () use ($version, $ruleId): void {
            $current = $this->editable($version);
            $rule = SubjectRule::where('rule_set_version_id', $current->id)->findOrFail($ruleId);
            $old = $this->plainValues(array_intersect_key($rule->getAttributes(), array_flip(self::RULE_FIELDS)));
            $level = (int) DB::table('study_years')->where('id', $rule->study_year_id)->value('level_order');
            $payload = ['rule_id' => $rule->id, 'operation' => 'deleted', 'level' => $level, 'subject_id' => (int) $rule->subject_id, 'enrollment_type' => $rule->enrollment_type];

            $rule->delete();

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'RULES_CHANGED',
                entityType: 'rule_set_version',
                entityId: $current->id,
                old: $old,
                payload: $payload,
            ));
        });
    }

    /**
     * Writes one rule inside the caller's transaction and returns what changed (no audit entry).
     *
     * @param  array<string, mixed>  $attributes
     * @return array{rule: SubjectRule, operation: string, old: array<string, mixed>, new: array<string, mixed>, level: int}
     */
    private function upsertRule(RuleSetVersion $current, array $attributes, ?int $expectedRowVersion): array
    {
        $studyYearId = $this->studyYearId($attributes);
        $level = (int) DB::table('study_years')->where('id', $studyYearId)->value('level_order');
        $subjectId = (int) ($attributes['subject_id'] ?? 0);
        $type = (string) ($attributes['enrollment_type'] ?? '');
        if (! in_array($type, self::ENROLLMENT_TYPES, true) || $subjectId === 0) {
            throw new RuleSetException('RULE_KEY_INVALID', 'يلزم تحديد المستوى والمقرر وصفة القيد (REGULAR أو INTISAB).');
        }

        $fields = array_intersect_key($attributes, array_flip(self::RULE_FIELDS));
        if (array_key_exists('terms', $fields)) {
            $fields['terms'] = json_encode($fields['terms'], JSON_UNESCAPED_UNICODE);
        }

        $rule = SubjectRule::where(['rule_set_version_id' => $current->id, 'study_year_id' => $studyYearId, 'subject_id' => $subjectId, 'enrollment_type' => $type])->first();

        if ($rule === null) {
            $missing = array_diff(self::REQUIRED_NEW_RULE_FIELDS, array_keys($fields));
            if ($missing !== []) {
                throw new RuleSetException('RULE_INCOMPLETE', 'قاعدة جديدة تحتاج الحقول: ' . implode('، ', $missing));
            }
            // the model casts terms to JSON itself; the encoded copy in $fields is only for the raw update path below
            $rule = SubjectRule::create(array_replace($fields, array_intersect_key($attributes, ['terms' => true])) + [
                'rule_set_version_id' => $current->id, 'study_year_id' => $studyYearId, 'subject_id' => $subjectId,
                'enrollment_type' => $type, 'row_version' => 1,
            ]);

            return ['rule' => $rule->fresh(), 'operation' => 'created', 'old' => [], 'new' => $this->plainValues($fields), 'level' => $level];
        }

        if ($expectedRowVersion !== null && $rule->row_version !== $expectedRowVersion) {
            throw new RuleSetException('STALE_ROW_VERSION', 'عُدِّلت هذه القاعدة من مستخدم آخر؛ أعد تحميلها ثم أعد المحاولة.');
        }

        $old = [];
        $new = [];
        foreach ($fields as $field => $value) {
            $before = $rule->getRawOriginal($field);
            if ($this->differs($before, $value)) {
                $old[$field] = $this->plain($field, $before);
                $new[$field] = $this->plain($field, $value);
            }
        }
        if ($new === []) {
            return ['rule' => $rule, 'operation' => 'unchanged', 'old' => [], 'new' => [], 'level' => $level];
        }

        $updated = DB::table('subject_rules')->where('id', $rule->id)->where('row_version', $rule->row_version)
            ->update(array_intersect_key($fields, $new) + ['row_version' => $rule->row_version + 1, 'updated_at' => now()]);
        if ($updated !== 1) {
            throw new RuleSetException('STALE_ROW_VERSION', 'عُدِّلت هذه القاعدة من مستخدم آخر؛ أعد تحميلها ثم أعد المحاولة.');
        }

        return ['rule' => $rule->fresh(), 'operation' => 'updated', 'old' => $old, 'new' => $new, 'level' => $level];
    }

    /** @return Violation[] errors and warnings of the version as it would be published now */
    public function validate(RuleSetVersion $version): array
    {
        $content = $this->builder->content($version);

        return (new RuleSetValidator())->validate($this->builder->hydrate($version, $content));
    }

    /**
     * DRAFT -> PUBLISHED: builds the snapshot from the rows, validates it (any ERROR blocks, SC-010), stores snapshot and
     * SHA-256, withdraws the version published before it, and moves the year's sheets to the new rules.
     *
     * @throws RuleSetException PUBLISH_BLOCKED with the findings
     */
    public function publish(RuleSetVersion $version): RuleSetVersion
    {
        return DB::transaction(function () use ($version): RuleSetVersion {
            $current = RuleSetVersion::findOrFail($version->id);
            $this->assertVersionYearOpen($current);
            if ($current->status === RuleSetVersion::FROZEN) {
                throw new RuleSetException('FROZEN_IMMUTABLE', 'الإصدار مجمّد بعد الاعتماد المركزي.');
            }
            if ($current->status !== RuleSetVersion::DRAFT) {
                throw new RuleSetException('NOT_DRAFT', 'الإصدار منشور بالفعل.');
            }

            $content = $this->builder->content($current);
            $hash = $this->builder->hash($content);
            $errors = array_filter((new RuleSetValidator())->validate($this->builder->hydrate($current, $content, $hash)), fn (Violation $v) => $v->severity === Violation::ERROR);
            if ($errors !== []) {
                throw new RuleSetException('PUBLISH_BLOCKED', 'لا يمكن نشر الإصدار قبل معالجة الأخطاء المعروضة.', $this->errorList($errors));
            }

            RuleSetVersion::transition(function () use ($current, $content, $hash): void {
                $current->forceFill([
                    'status' => RuleSetVersion::PUBLISHED, 'snapshot' => $content, 'content_hash' => $hash,
                    'published_at' => now(), 'published_by' => Auth::id(), 'row_version' => $current->row_version + 1,
                ])->save();
            });
            foreach (RuleSetVersion::where('rule_set_id', $current->rule_set_id)->where('status', RuleSetVersion::PUBLISHED)->whereKeyNot($current->id)->get() as $previous) {
                $this->toDraft($previous, "حلّ محله الإصدار {$current->version_no}");
            }

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'RULE_VERSION_PUBLISHED',
                entityType: 'rule_set_version',
                entityId: $current->id,
                old: ['status' => RuleSetVersion::DRAFT],
                new: ['status' => RuleSetVersion::PUBLISHED, 'version_no' => $current->version_no, 'content_hash' => $hash],
            ));
            $this->applyToSheets($current);

            return $current->fresh();
        });
    }

    /** What publishing this draft would do to the year's sheets and results; writes nothing. @return array<string, int> */
    public function publishImpact(RuleSetVersion $version): array
    {
        return $this->rollout->run($this->builder->hydrate($version, $this->builder->content($version)), null);
    }

    /** Moves the year's sheets to the version in force (publishing does it; on its own for sheets opened before 2.45.0). @return array<string, int> */
    public function applyToSheets(RuleSetVersion $version): array
    {
        return DB::transaction(function () use ($version): array {
            $current = RuleSetVersion::findOrFail($version->id);
            $this->assertVersionYearOpen($current);
            if ($this->resolver->effectiveVersion((int) $current->ruleSet()->value('academic_year_id'))?->id !== $current->id) {
                throw new RuleSetException('NOT_PUBLISHED', 'لا يُطبَّق على الكشوف إلا الإصدار الساري.');
            }

            $done = $this->rollout->run($this->resolver->snapshotOf($current), Auth::user());
            if ($done['sheets'] > 0) {
                $this->markUsed($current->id);
                $this->audit->record(new AcademicAuditEvent(
                    eventType: 'RULE_VERSION_APPLIED',
                    entityType: 'rule_set_version',
                    entityId: $current->id,
                    new: $done,
                ));
            }

            return $done;
        });
    }

    /** PUBLISHED -> DRAFT with a reason, also after marks were entered on it: only the final approval (FROZEN) stops it. */
    public function withdraw(RuleSetVersion $version, string $reason): RuleSetVersion
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < self::MIN_REASON) {
            throw new RuleSetException('REASON_REQUIRED', 'يجب إدخال سبب السحب (5 أحرف على الأقل) لتوثيقه.');
        }

        return DB::transaction(function () use ($version, $reason): RuleSetVersion {
            $current = RuleSetVersion::findOrFail($version->id);
            $this->assertVersionYearOpen($current);
            if ($current->status === RuleSetVersion::FROZEN) {
                throw new RuleSetException('FROZEN_IMMUTABLE', 'اعتُمدت بهذا الإصدار نتائج نهائية فلا يُسحب. أنشئ منه إصداراً جديداً وعدّله ثم انشره.');
            }
            if ($current->status !== RuleSetVersion::PUBLISHED) {
                throw new RuleSetException('NOT_PUBLISHED', 'الإصدار ليس منشوراً حتى يُسحب.');
            }

            $this->toDraft($current, $reason);
            $this->rollout->staleResults((int) $current->ruleSet()->value('academic_year_id'));

            return $current->fresh();
        });
    }

    private function toDraft(RuleSetVersion $current, string $reason): void
    {
        $hash = $current->content_hash;
        // open sheets keep reading the rules they were opened on until the next publish moves them, so a used version keeps its snapshot
        $kept = $current->first_used_at !== null ? [] : ['snapshot' => null, 'content_hash' => null];
        RuleSetVersion::transition(fn () => $current->forceFill($kept + [
            'status' => RuleSetVersion::DRAFT, 'published_at' => null, 'published_by' => null, 'row_version' => $current->row_version + 1,
        ])->save());

        $this->audit->record(new AcademicAuditEvent(
            eventType: 'RULE_VERSION_WITHDRAWN',
            entityType: 'rule_set_version',
            entityId: $current->id,
            old: ['status' => RuleSetVersion::PUBLISHED, 'content_hash' => $hash],
            new: ['status' => RuleSetVersion::DRAFT],
            reason: $reason,
        ));
    }

    /**
     * PUBLISHED -> FROZEN on central approval. Idempotent: an already frozen version returns false and is not touched.
     *
     * @return bool true when this call froze the version
     */
    public function freeze(RuleSetVersion $version, string $approvalRef, ?int $approvedBy = null): bool
    {
        return DB::transaction(function () use ($version, $approvalRef, $approvedBy): bool {
            $current = RuleSetVersion::findOrFail($version->id);
            if ($current->status === RuleSetVersion::FROZEN) {
                return false;
            }
            if ($current->status !== RuleSetVersion::PUBLISHED) {
                throw new RuleSetException('NOT_PUBLISHED', 'لا يُجمَّد إلا إصدار منشور.');
            }

            RuleSetVersion::transition(fn () => $current->forceFill([
                'status' => RuleSetVersion::FROZEN, 'frozen_at' => now(), 'frozen_by' => $approvedBy ?? Auth::id(), 'freeze_ref' => $approvalRef,
            ])->save());

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'RULE_VERSION_FROZEN',
                entityType: 'rule_set_version',
                entityId: $current->id,
                old: ['status' => RuleSetVersion::PUBLISHED],
                new: ['status' => RuleSetVersion::FROZEN, 'freeze_ref' => $approvalRef],
                approverId: $approvedBy,
                actorId: $approvedBy ?? Auth::id(),
            ));

            return true;
        });
    }

    /**
     * Records the first use of a published version (called by 004 when the first sheet is opened). Frozen and draft
     * versions are never written.
     *
     * @return bool true when this call set first_used_at
     */
    public function markUsed(int $versionId): bool
    {
        return DB::transaction(function () use ($versionId): bool {
            $current = RuleSetVersion::find($versionId);
            if ($current === null || $current->status !== RuleSetVersion::PUBLISHED || $current->first_used_at !== null) {
                return false;
            }

            RuleSetVersion::transition(fn () => $current->forceFill(['first_used_at' => now()])->save());
            $this->audit->record(new AcademicAuditEvent(
                eventType: 'RULE_VERSION_FIRST_USED',
                entityType: 'rule_set_version',
                entityId: $current->id,
                new: ['version_no' => $current->version_no, 'content_hash' => $current->content_hash],
            ));

            return true;
        });
    }

    private function assertYearOpen(int $yearId): void
    {
        if (ClosedYearGuard::isClosed($yearId)) {
            throw new RuleSetException(ClosedYearGuard::CODE, ClosedYearGuard::MESSAGE);
        }
    }

    private function assertVersionYearOpen(RuleSetVersion $version): void
    {
        $this->assertYearOpen((int) $version->ruleSet()->value('academic_year_id'));
    }

    private function editable(RuleSetVersion $version): RuleSetVersion
    {
        $current = RuleSetVersion::findOrFail($version->id);
        $this->assertVersionYearOpen($current);
        if ($current->status === RuleSetVersion::FROZEN) {
            throw new RuleSetException('FROZEN_IMMUTABLE', 'الإصدار مجمّد بعد الاعتماد المركزي ولا يقبل أي تعديل.');
        }
        if ($current->status !== RuleSetVersion::DRAFT) {
            throw new RuleSetException('VERSION_NOT_EDITABLE', 'الإصدار منشور ولا يُعدَّل مباشرة؛ اسحبه إلى مسودة أو أنشئ إصداراً جديداً.');
        }

        return $current;
    }

    /** Copies every rule row of $source into $target (bulk insert; $target is a brand-new DRAFT). */
    private function copyRules(RuleSetVersion $source, RuleSetVersion $target): int
    {
        $count = 0;
        DB::table('subject_rules')->where('rule_set_version_id', $source->id)->orderBy('id')->chunkById(100, function ($rows) use ($target, &$count): void {
            $insert = [];
            foreach ($rows as $row) {
                $copy = (array) $row;
                unset($copy['id']);
                $insert[] = array_merge($copy, ['rule_set_version_id' => $target->id, 'row_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('subject_rules')->insert($insert);
            $count += count($insert);
        });

        return $count;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function studyYearId(array $attributes): int
    {
        if (! empty($attributes['study_year_id'])) {
            return (int) $attributes['study_year_id'];
        }
        $id = StudyYear::where('level_order', (int) ($attributes['level'] ?? 0))->value('id');
        if ($id === null) {
            throw new RuleSetException('RULE_KEY_INVALID', 'المستوى غير معروف.');
        }

        return (int) $id;
    }

    /**
     * Flat old/new values of the policy paths that differ.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function changedPaths(array $before, array $after): array
    {
        $a = [];
        $b = [];
        $this->comparer->walk($before, '', $a);
        $this->comparer->walk($after, '', $b);
        $old = [];
        $new = [];
        foreach ($this->comparer->diff($a, $b) as $change) {
            $path = ltrim($change['path'], '.');
            if ($change['change'] !== 'added') {
                $old[$path] = $change['a'];
            }
            if ($change['change'] !== 'removed') {
                $new[$path] = $change['b'];
            }
        }

        return [$old, $new];
    }

    private function differs(mixed $before, mixed $after): bool
    {
        if (is_numeric($before) && is_numeric($after)) {
            return (float) $before !== (float) $after;
        }
        if (is_bool($after) || is_bool($before)) {
            return (bool) $before !== (bool) $after;
        }

        return $before !== $after;
    }

    private function plain(string $field, mixed $value): mixed
    {
        return $field === 'terms' && is_string($value) ? json_decode($value, true) : $value;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function plainValues(array $fields): array
    {
        $out = [];
        foreach ($fields as $field => $value) {
            $out[$field] = $this->plain($field, $value);
        }

        return $out;
    }

    /**
     * expected_totals may only name configured study levels (the shape validator cannot see the database).
     *
     * @param  array<string, mixed>  $policy
     * @return Violation[]
     */
    private function unknownTotalLevels(array $policy): array
    {
        $configured = StudyYear::query()->pluck('level_order')->map(fn ($v) => (string) $v)->all();
        $out = [];
        foreach (array_keys((array) ($policy['expected_totals'] ?? [])) as $level) {
            if (! in_array((string) $level, $configured, true)) {
                $out[] = new Violation(Violation::ERROR, "expected_totals.{$level}", 'LEVEL_UNKNOWN', 'المستوى غير معرّف في النظام.');
            }
        }

        return $out;
    }

    /**
     * @param  Violation[]  $violations
     * @return array<int, array{severity: string, path: string, code: string, message: string}>
     */
    private function errorList(array $violations): array
    {
        return array_values(array_map(fn (Violation $v) => ['severity' => $v->severity, 'path' => $v->path, 'code' => $v->code, 'message' => $v->messageAr], $violations));
    }
}
