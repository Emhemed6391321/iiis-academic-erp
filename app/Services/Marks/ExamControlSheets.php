<?php

namespace App\Services\Marks;

use App\Models\AcademicYear;
use App\Models\Marks\ExamCommittee;
use App\Models\User;
use App\Services\Documents\Exceptions\DocumentActionRefused;
use App\Services\Documents\OperationalSheetService;
use App\Services\Qr\LocalQrService;
use App\Services\SecureFileVaultService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

/** The exam-control prints: seat cards, hall lists, committees, minutes and envelopes. Numbers come from the saved distribution only. */
class ExamControlSheets
{
    public const DOCS = [
        'cards' => 'بطاقات الجلوس',
        'hall_list' => 'كشف طلبة القاعة',
        'committees' => 'تشكيل لجان الامتحان',
        'envelope_questions' => 'ظرف الأسئلة',
        'envelope_answers' => 'ظرف كراسات الإجابة',
        'minutes_opening' => 'محضر فتح ظرف الأسئلة',
        'minutes_session' => 'محضر سير الامتحان',
        'minutes_handover' => 'محضر تسليم كراسات الإجابة إلى لجنة التصحيح',
    ];

    private const CARDS_PER_PAGE = 8;

    public function __construct(
        private readonly ExamControlService $control,
        private readonly OperationalSheetService $sheets,
        private readonly LocalQrService $qr,
        private readonly SecureFileVaultService $vault,
    ) {}

    /**
     * @param  array{hall_id?:?int, level_id?:?int, subject_id?:?int, date?:?string, time?:?string}  $filter
     * @return array<string, mixed> the payload of documents.exam_control
     *
     * @throws DocumentActionRefused
     */
    public function build(User $user, int $branchId, int $yearId, string $season, string $doc, array $filter = []): array
    {
        $halls = $this->control->halls($branchId)->keyBy('id');
        $committees = $this->control->committees($branchId, $yearId, $season)->where('is_active', true)->values();
        if ($doc === 'committees') {
            $pages = $committees->isEmpty() ? [] : [['committees' => $committees->map(fn ($c) => $this->committeeRows($c, $halls, $yearId, $season))->all()]];
        } else {
            $seated = $this->control->students($user, $branchId, $yearId, $season)->whereNotNull('hall_id')
                ->when($filter['hall_id'] ?? null, fn ($c, $id) => $c->where('hall_id', $id))
                ->when($filter['level_id'] ?? null, fn ($c, $id) => $c->where('level_id', $id))
                ->map(fn ($s) => $s + ['hall' => $halls[$s['hall_id']]->name])
                ->sortBy('place')->sortBy('hall', SORT_NATURAL)->values();
            $pages = match ($doc) {
                'cards' => $this->cards($seated),
                'hall_list' => $seated->groupBy('hall_id')->map(fn ($rows, $hallId) => ['rows' => $rows->all()] + $this->staff($committees, $halls, (int) $hallId))->values()->all(),
                default => $this->perSubject($doc, $seated, $halls, $committees, $branchId, $yearId, $season, $filter),
            };
        }
        if ($pages === []) {
            throw new DocumentActionRefused('NOTHING_TO_PRINT', $doc === 'committees' ? 'لم تُشكّل لجان لهذا الامتحان.' : 'لا يوجد طلبة موزعون على القاعات بهذه الاختيارات.', 422);
        }

        return $this->sheets->examControl($user, $branchId, $doc, self::DOCS[$doc],
            ['year' => AcademicYear::find($yearId)?->name, 'season' => ExamControlService::SEASONS[$season]['label']], $pages,
            "exam_control:{$doc}:{$yearId}:{$season}:{$branchId}");
    }

    /** What the QR of a card opens. The signature is relative, so it does not depend on the host or the proxy. */
    public static function cardUrl(int $seatingId): string
    {
        return url(URL::signedRoute('exam-card.show', ['seating' => $seatingId], null, false));
    }

    /** @return list<array<string, mixed>> */
    private function cards(Collection $seated): array
    {
        if ((int) ini_get('max_execution_time') > 0) { // a command line has no limit, and one set here would outlive the sheet
            set_time_limit(300);
        } // shortcut: every photo is read and reduced on each print, keep the small copies if a branch passes 1000 cards

        return $seated->map(fn ($s) => $s + ['qr' => $this->qr->svg(self::cardUrl($s['seating_id']), 240, 'L'), 'photo' => $this->vault->thumbnail($s['photo_path'])])
            ->chunk(self::CARDS_PER_PAGE)->map(fn ($cards) => ['cards' => $cards->values()->all()])->values()->all();
    }

    /** One page per subject and hall; the handover minutes have one page per subject with a row for each hall. */
    private function perSubject(string $doc, Collection $seated, Collection $halls, Collection $committees, int $branchId, int $yearId, string $season, array $filter): array
    {
        $subjects = $this->control->subjects($yearId, $season)
            ->when($filter['level_id'] ?? null, fn ($c, $id) => $c->where('level_id', $id))
            ->when($filter['subject_id'] ?? null, fn ($c, $id) => $c->where('id', $id));

        $pages = [];
        foreach ($subjects as $subject) {
            $ids = $this->control->roster($branchId, $yearId, $season, $subject)->pluck('id')->flip();
            $perHall = $seated->filter(fn ($s) => $ids->has($s['enrollment_id']))->countBy('hall_id');
            if ($perHall->isEmpty()) {
                continue;
            }
            $common = ['subject' => $subject['name'], 'level' => $subject['level_name'], 'date' => $filter['date'] ?? null, 'time' => $filter['time'] ?? null];
            if ($doc === 'minutes_handover') {
                $grading = $committees->where('kind', ExamControlService::GRADING);
                $committee = $grading->firstWhere('subject_id', $subject['id']) ?? $grading->firstWhere('subject_id', null);
                $pages[] = $common + [
                    'halls' => $perHall->map(fn ($count, $hallId) => ['name' => $halls[$hallId]->name, 'count' => $count])->values()->all(),
                    'total' => $perHall->sum(), 'grading_name' => $committee?->name, 'grading_head' => $committee ? $this->headOf($committee) : null,
                ];

                continue;
            }
            foreach ($perHall as $hallId => $count) {
                $pages[] = $common + ['count' => $count] + $this->staff($committees, $halls, (int) $hallId);
            }
        }

        return $pages;
    }

    /** @return array{hall:string, committee:?string, head:?string, observers:list<string>} who watches the hall; blanks stay to be filled by hand */
    private function staff(Collection $committees, Collection $halls, int $hallId): array
    {
        $invigilation = $committees->where('kind', ExamControlService::INVIGILATION);
        $here = $invigilation->first(fn ($c) => collect($c->members)->contains('hall_id', $hallId))
            ?? ($invigilation->count() === 1 ? $invigilation->first() : null);

        return [
            'hall' => $halls[$hallId]->name, 'committee' => $here?->name, 'head' => $here ? $this->headOf($here) : null,
            'observers' => $invigilation->flatMap(fn ($c) => $c->members)->where('hall_id', $hallId)->where('role', '!=', ExamControlService::HEAD)->pluck('name')->values()->all(),
        ];
    }

    private function headOf(ExamCommittee $committee): ?string
    {
        return collect($committee->members)->firstWhere('role', ExamControlService::HEAD)['name'] ?? null;
    }

    private function committeeRows(ExamCommittee $committee, Collection $halls, int $yearId, string $season): array
    {
        $subject = $committee->subject_id ? $this->control->subjects($yearId, $season)->firstWhere('id', $committee->subject_id) : null;

        return [
            'name' => $committee->name, 'kind' => ExamControlService::KINDS[$committee->kind], 'invigilation' => $committee->kind === ExamControlService::INVIGILATION,
            'subject' => $subject ? $subject['name'] . ' - ' . $subject['level_name'] : null,
            'members' => array_map(fn ($m) => [
                'name' => $m['name'], 'role' => ExamControlService::ROLES[$committee->kind][$m['role']], 'hall' => $halls->get($m['hall_id'] ?? 0)?->name,
            ], $committee->members),
        ];
    }
}
