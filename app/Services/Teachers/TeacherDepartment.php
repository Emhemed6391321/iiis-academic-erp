<?php

namespace App\Services\Teachers;

use App\Models\Branch;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherMovement;
use App\Models\Teachers\TeacherPosting;
use App\Models\Teachers\TeacherSubstitution;
use App\Models\Teachers\TeachingClass;
use App\Models\Teachers\TimetableEntry;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The department's home page (only what the user's permissions allow) and its two general settings. */
class TeacherDepartment
{
    public function __construct(
        private readonly TeachingCalendar $calendar,
        private readonly TeacherReports $reports,
        private readonly AuditLedger $audit,
    ) {}

    /** @return array{figures:list<array>,todo:list<array>,today:?array} */
    public function overview(User $user, mixed $requestedBranch = null): array
    {
        $branch = TeacherAccess::branchFilter($user, $requestedBranch);
        $query = $user->hasGlobalAccessScope() && $branch !== null ? ['branch_id' => $branch] : [];
        $href = fn (string $path, array $extra = []) => $path . (($all = $extra + $query) ? '?' . http_build_query($all) : '');
        $today = $user->hasPermission('teachers.attendance') ? $this->today($branch) : null;

        $figures = [];
        $add = function (string $label, int $value, string $link) use (&$figures) {
            $figures[] = ['label' => $label, 'value' => $value, 'href' => $link];
        };
        if ($user->hasPermission('teachers.view')) {
            $add('المعلمون على رأس العمل', Teacher::query()->workingIn($branch)->count(), $href('/teachers/list'));
        }
        if ($user->hasPermission('teachers.timetable.view')) {
            $year = TeacherAccess::year()->id;
            $add('الفصول', $this->inBranch(TeachingClass::query()->where('academic_year_id', $year)->where('is_active', true), $branch)->count(), $href('/teachers/classes'));
            $add('الحصص الأسبوعية', $this->inBranch(TimetableEntry::query()->where('academic_year_id', $year)->where('active_slot', 1), $branch)->count(), $href('/teachers/timetable'));
        }
        if ($today && $today['working']) {
            $add('المعلمون الغائبون اليوم', $today['away'], $href('/teachers/attendance'));
        }
        if ($user->hasPermission('teachers.transfers.request|teachers.transfers.decide')) {
            $add('طلبات نقل وتكليف مفتوحة', $this->movements($branch)->whereIn('status', TeacherMovement::OPEN)->count(), $href('/teachers/movements', ['box' => 'open']));
        }

        $todo = [];
        $wait = function (string $label, int $count, string $link) use (&$todo) {
            if ($count > 0) {
                $todo[] = ['label' => $label, 'count' => $count, 'href' => $link];
            }
        };
        if ($user->hasGlobalAccessScope() && $user->hasPermission('teachers.transfers.decide')) {
            $wait('طلبات نقل وتكليف تنتظر قرار الإدارة العامة', $this->movements($branch)->where('status', TeacherMovement::PENDING_CENTRAL)->count(),
                $href('/teachers/movements', ['box' => 'todo']));
        }
        if (! $user->hasGlobalAccessScope() && $user->hasPermission('teachers.transfers.request')) {
            $wait('معلمون منقولون ينتظرون قبول الفرع', TeacherMovement::query()->where('status', TeacherMovement::PENDING_RECEIVER)->where('to_branch_id', $branch)->count(),
                $href('/teachers/movements', ['box' => 'todo']));
        }
        if ($user->hasPermission('teachers.verify') && $user->hasPermission('teachers.view')) {
            $wait('ملفات تنتظر التوثيق', Teacher::query()->workingIn($branch)->where('is_verified', false)->count(), $href('/teachers/list', ['verified' => 0]));
        }
        if ($user->hasPermission('teachers.reports')) {
            $files = $this->reports->build('completeness', $user, ['branch_id' => $branch > 0 ? $branch : null])['rows'];
            $wait('ملفات ناقصة', collect($files)->where('count', '>', 0)->count(), $href('/teachers/reports/completeness'));
        }
        if ($today && $today['working']) {
            $wait('حصص اليوم التي غاب معلمها ولا بديل لها', $today['without_substitute'], $href('/teachers/substitutions'));
            $wait('معلمون لم يُسجل حضورهم اليوم', $today['unrecorded'], $href('/teachers/attendance'));
        }

        return ['figures' => $figures, 'todo' => $todo, 'today' => $today];
    }

    /** One row per branch for the general administration. @return array{columns:array<string,string>,rows:list<array>} */
    public function branchTable(User $user): array
    {
        $year = $user->hasPermission('teachers.timetable.view') ? TeacherAccess::year()->id : null;
        $columns = [];
        $counts = [];
        if ($user->hasPermission('teachers.view')) {
            $columns['teachers'] = 'المعلمون';
            $counts['teachers'] = $this->openPostings(null)->countBy('branch_id');
        }
        if ($year) {
            $columns += ['classes' => 'الفصول', 'lessons' => 'الحصص الأسبوعية'];
            $counts['classes'] = TeachingClass::query()->where('academic_year_id', $year)->where('is_active', true)->pluck('branch_id')->countBy();
            $counts['lessons'] = TimetableEntry::query()->where('academic_year_id', $year)->where('active_slot', 1)->pluck('branch_id')->countBy();
        }
        if ($user->hasPermission('teachers.attendance')) {
            $columns += ['away' => 'غائبون اليوم', 'recorded' => 'سُجل حضورهم اليوم'];
            $records = TeacherAttendance::query()->whereDate('record_date', now()->toDateString())->get(['branch_id', 'status']);
            $counts['away'] = $records->whereIn('status', config('teachers.away_statuses'))->countBy('branch_id');
            $counts['recorded'] = $records->countBy('branch_id');
        }
        $rows = Branch::query()->orderBy('name')->get(['id', 'name'])->map(function (Branch $b) use ($counts) {
            $row = ['id' => $b->id, 'name' => $b->name];
            foreach ($counts as $key => $byBranch) {
                $row[$key] = $byBranch->get($b->id, 0);
            }

            return $row;
        });

        return ['columns' => $columns, 'rows' => $rows->all()];
    }

    public function settings(): array
    {
        return ['default_weekly_quota' => TeachersSettings::defaultQuota(), 'transfer_window_open' => TeachersSettings::transferWindowOpen()];
    }

    public function saveSettings(User $user, int $quota, bool $windowOpen, ?string $reason): array
    {
        DB::transaction(function () use ($user, $quota, $windowOpen, $reason) {
            $old = $this->settings();
            TeachersSettings::save($quota, $windowOpen, (int) $user->id);
            $this->audit->record(new AuditRecord(
                eventType: 'TEACHERS_SETTINGS_CHANGED', entityType: 'teachers_settings', old: $old,
                new: ['default_weekly_quota' => $quota, 'transfer_window_open' => $windowOpen], reason: $reason, actorId: (int) $user->id,
                description: 'تعديل إعدادات قسم شؤون المعلمين',
            ));
        });

        return $this->settings();
    }

    private function today(?int $branch): array
    {
        $year = TeacherAccess::year();
        $date = now()->toDateString();
        $working = $date >= $year->start_date->toDateString() && $date <= $year->end_date->toDateString()
            && $this->calendar->workingDates($year, $date, $date) !== [];
        $today = ['date' => $date, 'day' => config('teachers.weekdays')[now()->dayOfWeek], 'working' => $working,
            'lessons' => 0, 'away' => 0, 'without_substitute' => 0, 'unrecorded' => 0];
        if (! $working) {
            return $today;
        }

        $key = fn ($r) => $r->teacher_id . '-' . $r->branch_id;
        $records = $this->inBranch(TeacherAttendance::query()->whereDate('record_date', $date), $branch)->get(['teacher_id', 'branch_id', 'status']);
        $away = $records->whereIn('status', config('teachers.away_statuses'));
        $lessons = $this->inBranch(TimetableEntry::query()->where('academic_year_id', $year->id)->onDate($date), $branch)->get(['id', 'teacher_id', 'branch_id']);
        $covered = TeacherSubstitution::query()->whereDate('record_date', $date)->where('active_slot', 1)->pluck('timetable_entry_id');

        return [
            'lessons' => $lessons->count(),
            'away' => $away->unique('teacher_id')->count(),
            'without_substitute' => $lessons->whereNotIn('id', $covered)->filter(fn ($l) => $away->keyBy($key)->has($key($l)))->count(),
            'unrecorded' => $this->openPostings($branch)->keyBy($key)->diffKeys($records->keyBy($key))->count(),
        ] + $today;
    }

    /** @return Collection<int, TeacherPosting> the open postings of active teachers */
    private function openPostings(?int $branch): Collection
    {
        return $this->inBranch(TeacherPosting::query()->where('active_slot', 1)->whereHas('teacher', fn ($q) => $q->where('status', Teacher::ACTIVE)), $branch)
            ->get(['teacher_id', 'branch_id']);
    }

    private function movements(?int $branch)
    {
        return TeacherMovement::query()->when($branch !== null, fn ($q) => $q->where(fn ($w) => $w->where('from_branch_id', $branch)->orWhere('to_branch_id', $branch)));
    }

    private function inBranch($query, ?int $branch)
    {
        return $query->when($branch !== null, fn ($q) => $q->where('branch_id', $branch));
    }
}
