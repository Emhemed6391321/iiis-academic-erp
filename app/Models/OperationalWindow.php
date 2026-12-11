<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\Carbon;

class OperationalWindow extends Model
{
    use HasFactory;

    /**
     * Every window type the system enforces. S2_COURSEWORK is used by grade entry
     * for the second semester's coursework.
     */
    public const WINDOW_TYPES = [
        'REGISTRATION',
        'S1_COURSEWORK',
        'S2_COURSEWORK',
        'S1_FINAL',
        'S2_FINAL',
        'SECOND_ROUND',
    ];

    /**
     * The assessment periods (feature 003, research R7; the two period exams of grade 3 were added in 2.18.0), in display order. A period is a row of this table
     * identified by (academic_year_id, period_key); there is no separate AssessmentPeriod class or table.
     */
    public const PERIOD_KEYS = [
        'REGISTRATION',
        'S1_COURSEWORK',
        'P1_COURSEWORK',
        'P1_EXAM',
        'P2_COURSEWORK',
        'P2_EXAM',
        'S1_EXAM',
        'S2_COURSEWORK',
        'S2_EXAM',
        'DIPLOMA_FINAL',
        'SECOND_ROUND',
        'SECOND_ROUND_DIPLOMA',
    ];

    /** Legacy window_type => canonical period key (the types that have none, e.g. APPEALS, are absent). */
    public const LEGACY_PERIOD_ALIASES = [
        'S1_FINAL' => 'S1_EXAM',
        'S2_FINAL' => 'S2_EXAM',
        'S2_FINAL_EXAM' => 'S2_EXAM',
    ];

    public const LEVEL_SCOPES = ['ALL', 'L12', 'L3'];

    /** Level orders each scope covers; ALL has no restriction. */
    public const LEVEL_SCOPE_LEVELS = ['L12' => [1, 2], 'L3' => [3]];

    /**
     * Initial level scope of a newly provisioned period (editable by the office per year). Levels 1-2 are assessed by
     * semester, level 3 by two periods and a diploma exam, hence the split.
     *
     * OPEN CLIENT QUESTION (not confirmed by the studies office): which levels each period applies to. This is a
     * neutral starting placement only; windows migrated from the legacy types keep level scope ALL (no behaviour change).
     */
    public const DEFAULT_LEVEL_SCOPE = [
        'REGISTRATION' => 'ALL',
        'S1_COURSEWORK' => 'L12',
        'P1_COURSEWORK' => 'L3',
        'P1_EXAM' => 'L3',
        'P2_COURSEWORK' => 'L3',
        'P2_EXAM' => 'L3',
        'S1_EXAM' => 'L12',
        'S2_COURSEWORK' => 'L12',
        'S2_EXAM' => 'L12',
        'DIPLOMA_FINAL' => 'L3',
        'SECOND_ROUND' => 'L12',
        'SECOND_ROUND_DIPLOMA' => 'L3',
    ];

    protected $fillable = [
        'academic_year_id',
        'window_type',
        'period_key',
        'level_scope',
        'sort_order',
        'title',
        'start_at',
        'end_at',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function exceptions(): HasMany
    {
        return $this->hasMany(OperationalWindowException::class, 'window_id');
    }

    /**
     * Explicitly provision the missing window types for an academic year.
     *
     * Created windows are DISABLED with an empty time range, so provisioning never opens
     * a window on its own; HQ must set the real dates and enable it. Existing windows are
     * never modified.
     *
     * @return string[] the window types that were created
     */
    public static function provisionMissingForYear(int $academicYearId, ?int $createdBy = null): array
    {
        $existing = static::where('academic_year_id', $academicYearId)->pluck('window_type')->all();
        $created = [];

        foreach (self::WINDOW_TYPES as $windowType) {
            if (in_array($windowType, $existing, true)) {
                continue;
            }

            $now = Carbon::now();
            static::create([
                'academic_year_id' => $academicYearId,
                'window_type' => $windowType,
                'title' => 'فترة ' . $windowType . ' - بانتظار ضبط الإدارة العامة',
                'start_at' => $now,
                'end_at' => $now,
                'is_active' => false,
                'created_by' => $createdBy,
            ]);

            $created[] = $windowType;
        }

        return $created;
    }

    /** Canonical period key of a window type, or null when the type is not one of the ten periods. */
    public static function periodKeyForLegacyType(string $windowType): ?string
    {
        if (in_array($windowType, self::PERIOD_KEYS, true)) {
            return $windowType;
        }

        return self::LEGACY_PERIOD_ALIASES[$windowType] ?? null;
    }

    /** The window types that stand for a period key: the key itself and every legacy alias of it. */
    public static function windowTypesForPeriodKey(string $periodKey): array
    {
        return array_values(array_unique([$periodKey, ...array_keys(array_filter(self::LEGACY_PERIOD_ALIASES, fn ($key) => $key === $periodKey))]));
    }

    /**
     * The window of a period in a year: the row carrying the key, else a legacy row (no key yet) whose window_type
     * maps to it. Nothing is created or changed here.
     */
    public static function forPeriod(int $academicYearId, string $periodKey): ?self
    {
        $keyed = static::where('academic_year_id', $academicYearId)->where('period_key', $periodKey)->first();
        if ($keyed) {
            return $keyed;
        }

        return static::where('academic_year_id', $academicYearId)->whereNull('period_key')
            ->whereIn('window_type', self::windowTypesForPeriodKey($periodKey))->orderBy('id')->first();
    }

    /**
     * Creates the missing ten periods of a year, DISABLED and with an empty time range (same philosophy as
     * provisionMissingForYear: provisioning never opens anything). A legacy row of the year without a key that maps to
     * a free period key is adopted (it receives the key) instead of being duplicated; existing rows keep their dates,
     * activation and window_type.
     *
     * @return string[] the period keys that were created
     */
    public static function provisionPeriodsForYear(int $academicYearId, ?int $createdBy = null): array
    {
        $order = array_flip(self::PERIOD_KEYS);
        $keyed = static::where('academic_year_id', $academicYearId)->whereNotNull('period_key')->pluck('period_key')->all();

        foreach (static::where('academic_year_id', $academicYearId)->whereNull('period_key')->orderBy('id')->get() as $legacy) {
            $key = self::periodKeyForLegacyType((string) $legacy->window_type);
            if ($key !== null && ! in_array($key, $keyed, true)) {
                $legacy->forceFill(['period_key' => $key, 'sort_order' => $order[$key] + 1])->save();
                $keyed[] = $key;
            }
        }

        $created = [];
        foreach (self::PERIOD_KEYS as $key) {
            if (in_array($key, $keyed, true)) {
                continue;
            }
            $now = Carbon::now();
            static::create([
                'academic_year_id' => $academicYearId,
                'window_type' => $key,
                'period_key' => $key,
                'level_scope' => self::DEFAULT_LEVEL_SCOPE[$key],
                'sort_order' => $order[$key] + 1,
                'title' => 'فترة ' . $key . ' - بانتظار ضبط مكتب الدراسة والامتحانات',
                'start_at' => $now,
                'end_at' => $now,
                'is_active' => false,
                'created_by' => $createdBy,
            ]);
            $created[] = $key;
        }

        return $created;
    }

    /** True when the window applies to a level order (null level = not level specific, scope ignored). */
    public function coversLevel(?int $levelOrder): bool
    {
        if ($levelOrder === null || ! isset(self::LEVEL_SCOPE_LEVELS[$this->level_scope ?? 'ALL'])) {
            return true;
        }

        return in_array($levelOrder, self::LEVEL_SCOPE_LEVELS[$this->level_scope], true);
    }

    /**
     * Check if the window is currently open for a given branch.
     */
    public function isOpenForBranch(?int $branchId = null): bool
    {
        if (!$this->is_active) {
            return false;
        }

        $now = \App\Support\InstituteClock::now();

        // 1. Check standard window
        if ($now->between($this->start_at, $this->end_at)) {
            return true;
        }

        // 2. If after standard end, check if branch has an active approved extension
        if ($branchId && $now->isAfter($this->end_at)) {
            $hasException = $this->exceptions()
                ->where('branch_id', $branchId)
                ->where('extended_until', '>=', $now)
                ->exists();

            if ($hasException) {
                return true;
            }
        }

        return false;
    }
}
