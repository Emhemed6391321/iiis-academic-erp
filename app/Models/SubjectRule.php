<?php

namespace App\Models;

use App\Exceptions\Academic\RuleSetException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One subject rule of one level and enrollment type inside a version (data-model 2.6). Writable only while the parent
 * version is a DRAFT; the guard reads the parent row, so direct model use cannot bypass it.
 *
 * @property int $id
 * @property int $rule_set_version_id
 * @property int $study_year_id
 * @property int $subject_id
 * @property string $enrollment_type
 * @property int $row_version
 */
class SubjectRule extends Model
{
    protected $fillable = [
        'rule_set_version_id', 'study_year_id', 'subject_id', 'enrollment_type', 'max_mark', 'min_mark', 'max_coursework', 'max_exam', 'max_period',
        'exam_min_mode', 'exam_min_percent_bp', 'exam_min_rounding', 'exam_min_value', 'require_total_min', 'require_exam_min',
        'raise_points', 'raise_scope', 'raise_in_second_round', 'second_round_max_exam', 'second_round_min_mark', 'second_round_exam_min', 'is_exemptible', 'term_scheme',
        'combine_method', 'terms', 'row_version', 'notes',
    ];

    protected $casts = [
        'terms' => 'array',
        'require_total_min' => 'boolean',
        'require_exam_min' => 'boolean',
        'raise_in_second_round' => 'boolean',
        'is_exemptible' => 'boolean',
        'row_version' => 'integer',
    ];

    protected static function booted(): void
    {
        $guard = function (self $rule): void {
            $status = RuleSetVersion::query()->whereKey($rule->rule_set_version_id)->value('status');
            if ($status === RuleSetVersion::FROZEN) {
                throw new RuleSetException('FROZEN_IMMUTABLE', 'الإصدار مجمّد بعد الاعتماد المركزي ولا تقبل قواعده أي تعديل.');
            }
            if ($status !== null && $status !== RuleSetVersion::DRAFT) {
                throw new RuleSetException('VERSION_NOT_EDITABLE', 'قواعد الإصدار المنشور لا تُعدَّل مباشرة؛ اسحبه إلى مسودة أو أنشئ إصداراً جديداً.');
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(RuleSetVersion::class, 'rule_set_version_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function studyYear(): BelongsTo
    {
        return $this->belongsTo(StudyYear::class);
    }
}
