<?php

namespace App\Services\Import;

use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Models\Import\ImportBatch;
use App\Models\StudentEnrollment;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetIntegrityException;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\SubjectNameNormalizer;
use Illuminate\Support\Facades\DB;

/**
 * Stages 1-6 of research R4 for one chunk of staged rows. READ-ONLY on every live table: it looks people, enrollments
 * and marks up with batched `whereIn` queries and returns what to write into the import_* tables.
 *
 *  1 structure (types, dates, number formats, scientific notation, required values)
 *  2 codes against the editable code tables (loaded once, in memory)
 *  3 duplicates inside the file (natural keys held in import_row_keys, never in a PHP array)
 *  4 duplicates against live data (batched)
 *  5 year rules: a mark above the published maximum of its year; no published pack = a warning, never a blocker
 *  6 completeness (separate pass over one person's rows: expected subjects, year order, academic-number notice)
 *
 * It also records who a student row matches (exact / name+birth-date look-alike / identity conflict) in the row's
 * match_status; the manual resolution belongs to the matching story.
 */
class RowValidator
{
    private const LOOKUP_COLUMNS = ['national_id', 'passport_number', 'administrative_number', 'ministry_student_id'];

    /** @var array<string, array{code: array<string, array<int, object>>, name: array<string, array<int, object>>}> */
    private array $maps = [];

    /** @var array<int, int> start year => academic year id */
    private array $yearIds = [];

    /** @var array<int, int> level order => study year id */
    private array $levels = [];

    /** @var array<int, RuleSetSnapshot|false> */
    private array $snapshots = [];

    private int $contextBatch = 0;

    private float $contextAt = 0.0;

    /** @var array<string, array<string, int[]>> live person index of the current chunk: column => value => student ids */
    private array $live = [];

    /** @var array<string, true> identifiers of the current chunk that belong to a student VOIDED by a batch rollback (K-4) */
    private array $voidedPeople = [];

    /** @var array<string, bool> keys of staged people in other batches */
    private array $stagedPeople = [];

    /** @var array<string, bool> "key|startYear" of staged enrollments in other batches */
    private array $stagedEnrollments = [];

    /** @var array<string, array{id: int, branch_id: int, type: string, level: int}> "studentId|yearId" => live enrollment */
    private array $liveEnrollments = [];

    /** @var array<int, array<int, object>> birth date => candidate students */
    private array $byBirth = [];

    public function __construct(private readonly RuleSetResolver $resolver) {}

    // ---- context ---------------------------------------------------------------------------------------------

    private function loadContext(ImportBatch $batch): void
    {
        if ($this->contextBatch === $batch->id && microtime(true) - $this->contextAt < 30) {
            return;
        }
        $this->maps = [];
        foreach (DB::table('import_code_maps')->get() as $m) {
            $year = (int) ($m->academic_year_id ?? 0);
            if ($m->external_code !== null) {
                $this->maps[$m->map_type]['code'][(string) $m->external_code][$year] = $m;
            }
            if ($m->historical_name !== null) {
                $this->maps[$m->map_type]['name'][SubjectNameNormalizer::normalize((string) $m->historical_name)][$year] = $m;
            }
        }
        $this->yearIds = [];
        foreach ($this->maps['year']['code'] ?? [] as $code => $byYear) {
            $line = $byYear[0] ?? reset($byYear);
            $this->yearIds[(int) $code] = $line;
        }
        $this->levels = DB::table('study_years')->pluck('id', 'level_order')->map(fn ($v) => (int) $v)->all();
        $this->snapshots = [];
        $this->contextBatch = $batch->id;
        $this->contextAt = microtime(true);
    }

    /** @var array<int, bool> */
    private array $branchOpen = [];

    /** US10: an institute that exists but is closed today is still a valid historical institute (warned, never blocked). */
    private function branchIsOpen(int $branchId): bool
    {
        return $this->branchOpen[$branchId] ??= (bool) DB::table('branches')->where('id', $branchId)->value('is_active');
    }

    private function mapLine(string $type, ?string $code, ?int $yearId = null): ?object
    {
        $byYear = $this->maps[$type]['code'][(string) $code] ?? null;

        return $byYear === null ? null : ($byYear[(int) $yearId] ?? $byYear[0] ?? reset($byYear));
    }

    private function snapshot(int $yearId): ?RuleSetSnapshot
    {
        if (! array_key_exists($yearId, $this->snapshots)) {
            try {
                $this->snapshots[$yearId] = $this->resolver->effectiveFor($yearId);
            } catch (NoEffectiveRuleSet|RuleSetIntegrityException) {
                $this->snapshots[$yearId] = false;
            }
        }

        return $this->snapshots[$yearId] ?: null;
    }

    // ---- one chunk -------------------------------------------------------------------------------------------

    /**
     * @param  array<int, object>  $rows  import_rows lines (id, file_row_no, raw_json, identity_key)
     * @return array{issues: array<int, array<string, mixed>>, valid: int[], invalid: int[], matches: array<int, array{0: string, 1: ?int, 2: string}>, keys: array<int, array<string, mixed>>, years: string[], blockers: int, warnings: int}
     */
    public function validateChunk(ImportBatch $batch, array $rows): array
    {
        $this->loadContext($batch);
        $type = $batch->template_type;
        $items = [];
        foreach ($rows as $row) {
            $items[] = ['row' => $row, 'v' => json_decode((string) $row->raw_json, true) ?: [], 'issues' => [], 'nk' => null, 'match' => null];
        }
        $this->prefetch($batch, $type, $items);

        foreach ($items as &$item) {
            match ($type) {
                'students' => $this->student($batch, $item),
                'enrollments' => $this->enrollment($item),
                default => $this->mark($batch, $item),
            };
        }
        unset($item);
        if ($type === 'marks') {
            $this->markLiveDuplicates($items);
        }

        return $this->finish($batch, $items);
    }

    /** @param  array<int, array<string, mixed>>  $items */
    private function finish(ImportBatch $batch, array $items): array
    {
        $out = ['issues' => [], 'valid' => [], 'invalid' => [], 'matches' => [], 'keys' => [], 'years' => [], 'blockers' => 0, 'warnings' => 0];

        // stage 3: duplicates inside the file, through the persisted key table. Only rows with no blocker so far claim a key,
        // so a broken row never makes its (possibly correct) twin look like the duplicate.
        $hashes = [];
        foreach ($items as $i => $item) {
            $broken = false;
            foreach ($item['issues'] as $is) {
                $broken = $broken || $is['severity'] === ValidationCatalog::BLOCKER;
            }
            if ($item['nk'] !== null && ! $broken) {
                $hashes[$i] = hash('sha256', $item['nk']);
            }
        }
        $existing = [];
        foreach (array_chunk(array_values($hashes), (int) config('import.lookup_batch', 1000)) as $part) {
            foreach (DB::table('import_row_keys')->where('import_batch_id', $batch->id)->whereIn('natural_key', $part)->pluck('natural_key') as $k) {
                $existing[$k] = true;
            }
        }
        foreach ($hashes as $i => $hash) {
            if (isset($existing[$hash])) {
                $this->add($items[$i], 'E_DUP_IN_FILE', null, null, 'تكرار للسجل نفسه داخل الملف (نفس المفتاح الطبيعي)؛ احتفظ بصف واحد.');
            } else {
                $existing[$hash] = true;
                $out['keys'][] = ['import_batch_id' => $batch->id, 'natural_key' => $hash, 'import_row_id' => $items[$i]['row']->id];
            }
        }

        $now = now()->toDateTimeString();
        foreach ($items as $item) {
            $blocked = false;
            foreach ($item['issues'] as $is) {
                $out['issues'][] = $is + ['import_batch_id' => $batch->id, 'import_row_id' => $item['row']->id, 'resolved_at' => null, 'created_at' => $now, 'updated_at' => $now];
                if ($is['severity'] === ValidationCatalog::BLOCKER) {
                    $blocked = true;
                    $out['blockers']++;
                } else {
                    $out['warnings']++;
                }
            }
            if ($blocked) {
                $out['invalid'][] = $item['row']->id;
            } else {
                $out['valid'][] = $item['row']->id;
            }
            if ($item['match'] !== null) {
                $out['matches'][$item['row']->id] = $item['match'];
            }
            if (isset($item['v']['academic_year']) && $item['v']['academic_year'] !== '') {
                $out['years'][$item['v']['academic_year']] = true;
            }
        }
        $out['years'] = array_keys($out['years']);

        return $out;
    }

    /** @param  array<string, mixed>  $item */
    private function add(array &$item, string $code, ?string $column, ?string $value, string $reason): void
    {
        $item['issues'][] = [
            'column_name' => $column, 'code' => $code, 'severity' => ValidationCatalog::severity($code),
            'message_ar' => ValidationCatalog::message((int) $item['row']->file_row_no, $column, $value, $reason), 'value' => $value === null ? null : mb_substr($value, 0, 500),
        ];
    }

    // ---- prefetch (batched live lookups) ---------------------------------------------------------------------

    /** @param  array<int, array<string, mixed>>  $items */
    private function prefetch(ImportBatch $batch, string $type, array $items): void
    {
        $this->live = [];
        $this->voidedPeople = [];
        $this->stagedPeople = [];
        $this->stagedEnrollments = [];
        $this->liveEnrollments = [];
        $this->byBirth = [];
        $batchSize = (int) config('import.lookup_batch', 1000);

        $values = [];
        $dates = [];
        foreach ($items as $item) {
            $v = $item['v'];
            $cands = $type === 'students'
                ? [$v['identity_national_id'] ?? '', $v['identity_passport'] ?? '', $v['identity_admin_no'] ?? '', $v['legacy_study_number'] ?? '']
                : [$v['student_key'] ?? ''];
            foreach ($cands as $c) {
                if ($c !== '' && ! XlsxStreamReader::isScientific($c)) {
                    $values[$c] = true;
                    $values[mb_strtoupper($c)] = true;
                }
            }
            if ($type === 'students' && ($d = $this->parseDate((string) ($v['birth_date'] ?? ''))) !== null) {
                $dates[$d] = true;
                $dates[$d . ' 00:00:00'] = true; // a date column may be stored with a midnight time
            }
        }
        $values = array_keys($values);
        foreach (array_chunk($values, $batchSize) as $part) {
            foreach (self::LOOKUP_COLUMNS as $col) {
                foreach (DB::table('students')->whereNull('import_voided_at')->whereIn($col, $part)->get(['id', $col]) as $s) {
                    $this->live[$col][(string) $s->{$col}][] = (int) $s->id;
                }
            }
            foreach (DB::table('legacy_study_numbers')->whereNull('import_voided_at')->whereIn('number', $part)->get(['student_id', 'number']) as $l) {
                $this->live['legacy'][(string) $l->number][] = (int) $l->student_id;
            }
            if ($type === 'students') {
                // K-4: people whose earlier import was rolled back stay reserved; they are NOT revived automatically
                foreach (self::LOOKUP_COLUMNS as $col) {
                    foreach (DB::table('students')->whereNotNull('import_voided_at')->whereIn($col, $part)->pluck($col) as $value) {
                        $this->voidedPeople[(string) $value] = true;
                    }
                }
                foreach (DB::table('legacy_study_numbers')->whereNotNull('import_voided_at')->whereIn('number', $part)->pluck('number') as $value) {
                    $this->voidedPeople[(string) $value] = true;
                }
            }
        }

        if ($type === 'students') {
            foreach (array_chunk(array_keys($dates), $batchSize) as $part) {
                foreach (DB::table('students')->whereNull('import_voided_at')->whereIn('birth_date', $part)->get(['id', 'first_name', 'father_name', 'grandfather_name', 'family_name', 'birth_date']) as $s) {
                    $this->byBirth[substr((string) $s->birth_date, 0, 10)][] = $s;
                }
            }

            return;
        }

        // staged people / enrollments of OTHER batches that may still reach the live tables
        $keys = [];
        foreach ($items as $item) {
            if (($item['row']->identity_key ?? null) !== null) {
                $keys[$item['row']->identity_key] = true;
            }
        }
        $other = ['validated', 'needs_review', 'approved', 'executing', 'executed'];
        // batches are filtered here, not by a join: with a join SQLite walks every row of the other batches instead of the identity index
        $otherIds = DB::table('import_batches')->where('id', '!=', $batch->id)->whereIn('status', $other)->pluck('id', 'id')->all();
        foreach (array_chunk(array_keys($keys), $batchSize) as $part) {
            foreach (DB::table('import_rows')->where('row_type', 'student')->whereIn('identity_key', $part)->get(['identity_key', 'import_batch_id']) as $r) {
                if (isset($otherIds[$r->import_batch_id])) {
                    $this->stagedPeople[$r->identity_key] = true;
                }
            }
            if ($type === 'marks') {
                foreach (DB::table('import_rows')->where('row_type', 'enrollment')->whereIn('identity_key', $part)->get(['identity_key', 'import_batch_id', 'raw_json']) as $r) {
                    if (! isset($otherIds[$r->import_batch_id])) {
                        continue;
                    }
                    $year = $this->parseYear((string) (json_decode($r->raw_json, true)['academic_year'] ?? ''));
                    if ($year !== null) {
                        $this->stagedEnrollments[$r->identity_key . '|' . $year] = true;
                    }
                }
            }
        }

        if ($type === 'marks' || $type === 'enrollments') {
            $ids = [];
            foreach ($this->live as $byValue) {
                foreach ($byValue as $list) {
                    foreach ($list as $id) {
                        $ids[$id] = true;
                    }
                }
            }
            foreach (array_chunk(array_keys($ids), $batchSize) as $part) {
                foreach (DB::table('student_enrollments')->whereIn('student_id', $part)->whereNull('voided_at')->whereNull('import_voided_at')
                    ->get(['id', 'student_id', 'academic_year_id', 'branch_id', 'enrollment_type', 'study_year_id']) as $e) {
                    $this->liveEnrollments[$e->student_id . '|' . $e->academic_year_id] = ['id' => (int) $e->id, 'branch_id' => (int) $e->branch_id, 'type' => (string) $e->enrollment_type, 'study_year_id' => (int) $e->study_year_id];
                }
            }
        }
    }

    /** @return int[] live student ids a key/identity points at (any identity column) */
    private function liveIds(string $value): array
    {
        $ids = [];
        foreach ([$value, mb_strtoupper($value)] as $v) {
            foreach (array_merge(self::LOOKUP_COLUMNS, ['legacy']) as $col) {
                foreach ($this->live[$col][$v] ?? [] as $id) {
                    $ids[$id] = true;
                }
            }
        }

        return array_keys($ids);
    }

    // ---- shared field checks ---------------------------------------------------------------------------------

    /** Flags scientific notation anywhere in the row; returns the columns that must not be used further. @return array<string, bool> */
    private function scientific(array &$item): array
    {
        $bad = [];
        foreach ($item['v'] as $col => $val) {
            if (XlsxStreamReader::isScientific((string) $val)) {
                $bad[$col] = true;
                $this->add($item, 'E_SCI_NOTATION', $col, (string) $val, 'الرقم مكتوب بصيغة علمية وفقد دقته؛ أعد كتابته نصاً كاملاً (الخلية بتنسيق نص) ثم أعد الرفع.');
            }
        }

        return $bad;
    }

    public static function parseDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $value = substr($value, 0, 10);
        if (preg_match('#^(\d{4})[-/](\d{1,2})[-/](\d{1,2})$#', $value, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[-/](\d{1,2})[-/](\d{4})$#', $value, $m) === 1) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** "2018-2019" => 2018, null when the shape is wrong or the years are not consecutive. */
    public static function parseYear(string $value): ?int
    {
        if (preg_match('#^(\d{4})\s*[-/\x{2013}]\s*(\d{4})$#u', trim($value), $m) !== 1 || (int) $m[2] !== (int) $m[1] + 1) {
            return null;
        }

        return (int) $m[1];
    }

    /** "85" / "85.5" / "85,25" => hundredths; null when not a plain non-negative number with at most 2 decimals. */
    public static function hundredths(string $value): ?int
    {
        $value = str_replace(',', '.', trim($value));
        if (preg_match('/^(\d{1,4})(?:\.(\d{1,2}))?$/', $value, $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    private function fmt(int $hundredths): string
    {
        return rtrim(rtrim(number_format($hundredths / 100, 2, '.', ''), '0'), '.');
    }

    /** Checks a year cell; returns [startYear, academicYearId] or null (issue added). @return array{0: int, 1: int}|null */
    private function yearCell(array &$item, string $column): ?array
    {
        $raw = (string) ($item['v'][$column] ?? '');
        if ($raw === '') {
            $this->add($item, 'E_TYPE', $column, null, 'العام الدراسي مطلوب (مثل 2018-2019).');

            return null;
        }
        $start = $this->parseYear($raw);
        if ($start === null) {
            $this->add($item, 'E_TYPE', $column, $raw, 'صيغة العام غير صالحة؛ المطلوب عامان متتاليان مثل 2018-2019.');

            return null;
        }
        if ($start < (int) config('import.year_min') || $start + 1 > (int) config('import.year_max')) {
            $this->add($item, 'E_FUTURE_YEAR', $column, $raw, 'العام خارج النطاق المسموح للاستيراد التاريخي (' . config('import.year_min') . '-' . config('import.year_max') . ').');

            return null;
        }
        $line = $this->yearIds[$start] ?? null;
        if ($line === null || ! $line->is_active || $line->target_id === null) {
            $this->add($item, 'E_CODE_UNKNOWN', $column, $raw, $line === null ? 'العام الدراسي (نوع الرمز: عام) غير موجود في جدول رموز الأعوام؛ أضفه من شاشة الرموز.' : 'العام الدراسي (نوع الرمز: عام) معطّل أو بلا مقابل في جدول الرموز.');

            return null;
        }

        return [$start, (int) $line->target_id];
    }

    private function levelCell(array &$item, string $column = 'study_level'): ?int
    {
        $raw = (string) ($item['v'][$column] ?? '');
        if (preg_match('/^\d+$/', $raw) !== 1) {
            $this->add($item, 'E_TYPE', $column, $raw === '' ? null : $raw, 'المستوى مطلوب رقماً صحيحاً.');

            return null;
        }
        if (! isset($this->levels[(int) $raw])) {
            $this->add($item, 'E_YEAR_ORDER', $column, $raw, 'المستوى غير موجود في الهيكل الأكاديمي (المستويات: ' . implode('، ', array_keys($this->levels)) . ').');

            return null;
        }

        return (int) $raw;
    }

    // ---- students --------------------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $item */
    private function student(ImportBatch $batch, array &$item): void
    {
        $v = $item['v'];
        $sci = $this->scientific($item);

        $national = isset($sci['identity_national_id']) ? '' : (string) ($v['identity_national_id'] ?? '');
        $passport = isset($sci['identity_passport']) ? '' : (string) ($v['identity_passport'] ?? '');
        $admin = isset($sci['identity_admin_no']) ? '' : (string) ($v['identity_admin_no'] ?? '');
        $legacy = isset($sci['legacy_study_number']) ? '' : (string) ($v['legacy_study_number'] ?? '');

        if ($national === '' && $passport === '' && $admin === '' && $legacy === '' && $sci === []) {
            $this->add($item, 'E_TYPE', 'identity_national_id', null, 'لا يوجد أي معرّف للهوية (رقم وطني أو جواز أو رقم إداري أو رقم دراسي قديم).');
        }

        $nationality = trim((string) ($v['nationality'] ?? ''));
        $libyan = $nationality === '' || in_array(mb_strtolower($nationality), array_map('mb_strtolower', (array) config('import.libyan_nationalities')), true);
        $digits = (int) config('import.national_id_digits', 12);
        if ($national !== '' && $libyan && preg_match('/^\d{' . $digits . '}$/', $national) !== 1) {
            $this->add($item, 'E_NATIONAL_ID_FORMAT', 'identity_national_id', $national, "الرقم الوطني للمواطن الليبي يتكون من {$digits} رقماً.");
        }
        if ($legacy !== '') {
            $lengths = (array) config('import.legacy_number_lengths', [9, 8]);
            if (preg_match('/^\d+$/', $legacy) !== 1 || ! in_array(strlen($legacy), $lengths, true)) {
                $this->add($item, 'W_LEGACY_FORMAT', 'legacy_study_number', $legacy, 'الرقم الدراسي القديم ليس من ' . implode(' أو ', $lengths) . ' خانات؛ يُحفظ كما هو بعد مراجعته.');
            }
        }

        if ($legacy !== '' && $national === '' && $passport === '' && $admin === '' && $sci === []) {
            $this->add($item, 'W_LEGACY_ONLY', 'legacy_study_number', $legacy, 'لا رقم وطني ولا جواز ولا رقم إداري؛ المطابقة بالرقم الدراسي القديم وحده، فراجع أن الصف للطالب نفسه.');
        }

        $hasName = ($v['full_name_ar'] ?? '') !== '' || (($v['first_name'] ?? '') !== '' && ($v['family_name'] ?? '') !== '');
        if (! $hasName) {
            $this->add($item, 'E_TYPE', 'first_name', null, 'الاسم مطلوب: الاسم الأول واللقب، أو الاسم الكامل.');
        }
        if (! in_array((string) ($v['gender_code'] ?? ''), ['', null], true)) {
            $line = $this->mapLine('gender', (string) $v['gender_code']);
            if ($line === null || ! $line->is_active) {
                $this->add($item, 'E_CODE_UNKNOWN', 'gender_code', (string) $v['gender_code'], 'رمز الجنس غير موجود أو معطّل في جدول الرموز (نوع الرمز: جنس).');
            }
        } else {
            $this->add($item, 'E_TYPE', 'gender_code', null, 'رمز الجنس مطلوب.');
        }
        $birth = null;
        if (($v['birth_date'] ?? '') !== '') {
            $birth = $this->parseDate((string) $v['birth_date']);
            if ($birth === null || $birth > now()->toDateString()) {
                $this->add($item, 'E_TYPE', 'birth_date', (string) $v['birth_date'], 'تاريخ ميلاد غير صالح أو في المستقبل (الصيغة سنة-شهر-يوم).');
                $birth = null;
            }
        } else {
            $this->add($item, 'E_TYPE', 'birth_date', null, 'تاريخ الميلاد مطلوب (إلزامي في ملف الطلبة).');
        }

        $primary = $item['row']->identity_key;
        if ($primary !== null) {
            $item['nk'] = 'S|' . $primary;
        }

        // matching against the live students (StudentMatcher: national id -> passport/admin -> legacy number, then name + birth date)
        $ids = [];
        foreach ([$national, $passport, $admin, $legacy] as $value) {
            if ($value !== '') {
                foreach ($this->liveIds($value) as $id) {
                    $ids[$id] = true;
                }
            }
        }
        if ($ids === []) {
            foreach ([$national, $passport, $admin, $legacy] as $value) {
                if ($value !== '' && (isset($this->voidedPeople[$value]) || isset($this->voidedPeople[mb_strtoupper($value)]))) {
                    $this->add($item, 'E_VOIDED_PERSON', 'identity_national_id', $value, 'هذا الشخص رُفع سابقاً في دفعة جرى التراجع عنها (أُبطلت سجلاته ولم تُحذف)، ولا يُعاد إحياء السجل المُبطَل تلقائياً: يلزم معالجة يدوية من الإدارة العامة قبل إعادة رفعه.');
                    break;
                }
            }
        }
        $decision = StudentMatcher::decide(array_keys($ids), $v, $birth !== null ? ($this->byBirth[$birth] ?? []) : []);
        $item['match'] = [$decision['status'], $decision['student_id'], $decision['planned']];
        if ($decision['status'] === 'conflict') {
            $this->add($item, 'E_IDENTITY_CONFLICT', 'identity_national_id', $national !== '' ? $national : $legacy, 'معرّفات هذا الصف (وطني/جواز/إداري/قديم) تشير إلى أكثر من طالب في النظام؛ يلزم حسمه يدوياً قبل الاعتماد.');
        } elseif ($decision['status'] === 'needs_review') {
            $this->add($item, 'W_NAME_DATE_MATCH', 'full_name_ar', StudentMatcher::fullName($v), 'تطابق مقارب بالاسم وتاريخ الميلاد مع طالب موجود؛ تلزم مراجعة يدوية قبل التنفيذ ولا يُدمج آلياً.');
        }
    }

    // ---- enrollments -----------------------------------------------------------------------------------------

    /** The single live student a key points at, or null (with the missing/conflict issue recorded when it is not simply "not imported yet"). */
    private function personOf(array &$item, string $key): ?int
    {
        if ($key === '') {
            $this->add($item, 'E_TYPE', 'student_key', null, 'هوية الطالب مطلوبة.');

            return null;
        }
        if (XlsxStreamReader::isScientific($key)) {
            return null; // already reported by scientific()
        }
        $ids = $this->liveIds($key);
        if (count($ids) > 1) {
            $this->add($item, 'E_IDENTITY_CONFLICT', 'student_key', $key, 'هذه الهوية تشير إلى أكثر من طالب في النظام.');

            return null;
        }
        if (count($ids) === 1) {
            return $ids[0];
        }
        if (isset($this->stagedPeople[StagingParser::normaliseKey($key)])) {
            return null; // will exist once the students batch is executed
        }
        $this->add($item, 'E_ENROLLMENT_MISSING', 'student_key', $key, 'الطالب غير موجود في النظام ولا في دفعة طلبة معتمدة؛ ارفع ملف الطلبة أولاً.');

        return null;
    }

    private function enrollment(array &$item): void
    {
        $v = $item['v'];
        $this->scientific($item);
        $key = (string) ($v['student_key'] ?? '');
        $studentId = $this->personOf($item, $key);
        $year = $this->yearCell($item, 'academic_year');
        $level = $this->levelCell($item);

        $branch = (string) ($v['branch_code'] ?? '');
        $line = $branch === '' ? null : $this->mapLine('branch', $branch);
        if ($branch === '') {
            $this->add($item, 'E_TYPE', 'branch_code', null, 'رمز المعهد مطلوب.');
        } elseif ($line === null || ! $line->is_active || $line->target_id === null) {
            $this->add($item, 'E_CODE_UNKNOWN', 'branch_code', $branch, $line === null ? 'رمز المعهد (نوع الرمز: معهد) غير موجود في جدول الرموز.' : 'رمز المعهد (نوع الرمز: معهد) معطّل أو بلا معهد مقابل.');
        }

        if ($branch !== '' && $line !== null && $line->is_active && $line->target_id !== null && ! $this->branchIsOpen((int) $line->target_id)) {
            $this->add($item, 'W_BRANCH_CLOSED', 'branch_code', $branch, 'هذا المعهد مغلق حالياً؛ يُحفظ القيد بمعهده التاريخي كما ورد ولا يُعاد ترميزه.');
        }

        $type = (string) ($v['enrollment_type_code'] ?? '');
        $tline = $type === '' ? null : $this->mapLine('enrollment_type', $type);
        if ($type === '') {
            $this->add($item, 'E_TYPE', 'enrollment_type_code', null, 'رمز صفة القيد مطلوب.');
        } elseif ($tline === null || ! $tline->is_active) {
            $this->add($item, 'E_CODE_UNKNOWN', 'enrollment_type_code', $type, 'رمز صفة القيد (نوع الرمز: صفة قيد) غير موجود أو معطّل.');
        }

        $section = (string) ($v['section_code'] ?? '');
        if ($section !== '') {
            $sline = $this->mapLine('section', $section);
            if ($sline === null || ! $sline->is_active) {
                $this->add($item, 'E_CODE_UNKNOWN', 'section_code', $section, 'رمز الشعبة (نوع الرمز: شعبة) غير موجود أو معطّل.');
            }
        }
        $status = (string) ($v['annual_status'] ?? '');
        if ($status === '') {
            // K-8: a blank annual status in an old file is stored as ENROLLED; the reviewer is told to check it
            $this->add($item, 'W_STATUS_BLANK', 'annual_status', null, 'حالة القيد السنوية فارغة؛ ستُخزَّن «مقيد» (ENROLLED). راجع الصف وتأكد أنها الحالة الصحيحة.');
        }
        $officialResult = trim((string) ($v['official_result'] ?? ''));
        if ($officialResult !== '' && \App\Services\Import\Committers\ResultCommitter::outcome($officialResult, null) === null) {
            // K-7: a result text the system cannot map must not be silently dropped
            $this->add($item, 'E_RESULT_UNKNOWN', 'official_result', $officialResult, 'النتيجة الرسمية «' . $officialResult . '» لا تقابل أي نتيجة معروفة في النظام (ناجح، راسب، دور ثان، معيد، خريج…)؛ صحّح النص أو احذف الخلية ثم أعد الرفع.');
        }
        if ($status !== '' && ! in_array(strtoupper($status), StudentEnrollment::STATUSES, true)) {
            $this->add($item, 'E_TYPE', 'annual_status', $status, 'حالة القيد السنوية غير معروفة؛ القيم المقبولة: ' . implode('، ', StudentEnrollment::STATUSES) . '.');
        }
        foreach (['official_percentage' => 100, 'official_total' => 10000] as $col => $max) {
            if (($v[$col] ?? '') !== '' && ($this->hundredths((string) $v[$col]) === null || $this->hundredths((string) $v[$col]) > $max * 100)) {
                $this->add($item, 'E_TYPE', $col, (string) $v[$col], 'رقم غير صالح (يُقبل رقم موجب بخانتين عشريتين كحد أقصى).');
            }
        }

        if ($year !== null) {
            $who = $studentId !== null ? 'S' . $studentId : 'K' . ($item['row']->identity_key ?? $key);
            $item['nk'] = 'E|' . $who . '|' . $year[0];
            if ($studentId !== null && isset($this->liveEnrollments[$studentId . '|' . $year[1]])) {
                $this->add($item, 'E_DUP_LIVE', 'academic_year', (string) $v['academic_year'], 'للطالب قيد قائم في النظام في هذا العام؛ لا يُستورد قيد مكرر.');
            }
        }
        if ($level !== null && $year !== null) {
            $item['year_level'] = [$year[0], $level];
        }
    }

    // ---- marks -----------------------------------------------------------------------------------------------

    private function mark(ImportBatch $batch, array &$item): void
    {
        $v = $item['v'];
        $this->scientific($item);
        $key = (string) ($v['student_key'] ?? '');
        $studentId = $this->personOf($item, $key);
        $year = $this->yearCell($item, 'academic_year');
        $level = $this->levelCell($item);

        // subject: official code, or the historical name of that year
        $subjectId = null;
        $code = (string) ($v['subject_code'] ?? '');
        $name = (string) ($v['subject_name_historical'] ?? '');
        if ($code !== '') {
            $line = $this->mapLine('subject', $code, $year[1] ?? null);
            if ($line === null || ! $line->is_active || $line->target_id === null) {
                $this->add($item, 'E_CODE_UNKNOWN', 'subject_code', $code, $line === null ? 'رمز المقرر (نوع الرمز: مقرر) غير موجود في جدول الرموز.' : 'رمز المقرر (نوع الرمز: مقرر) معطّل أو بلا مقرر مقابل.');
            } else {
                $subjectId = (int) $line->target_id;
            }
        } elseif ($name !== '') {
            $byYear = $this->maps['subject']['name'][SubjectNameNormalizer::normalize($name)] ?? null;
            $line = $byYear === null ? null : ($byYear[(int) ($year[1] ?? 0)] ?? $byYear[0] ?? null);
            if ($line === null || ! $line->is_active || $line->target_id === null) {
                $this->add($item, 'E_SUBJECT_UNMAPPED', 'subject_name_historical', $name, 'مقرر قديم غير مربوط بكتالوج المقررات؛ اربطه من شاشة الرموز (ربط جماعي) ثم أعد التحقق.');
            } else {
                $subjectId = (int) $line->target_id;
            }
        } else {
            $this->add($item, 'E_TYPE', 'subject_code', null, 'رمز المقرر أو اسمه القديم مطلوب.');
        }

        $term = strtoupper((string) ($v['term'] ?? ''));
        if (! in_array($term, (array) config('import.terms'), true)) {
            $this->add($item, 'E_TYPE', 'term', (string) ($v['term'] ?? '') ?: null, 'الفصل غير صالح؛ القيم: ' . implode('، ', (array) config('import.terms')) . '.');
            $term = '';
        }
        $roundRaw = (string) ($v['round'] ?? '');
        $round = (array) config('import.rounds');
        $roundKey = $round[$roundRaw] ?? (in_array(strtoupper($roundRaw), $round, true) ? strtoupper($roundRaw) : null);
        if ($roundKey === null) {
            $this->add($item, 'E_TYPE', 'round', $roundRaw ?: null, 'رمز الدور غير صالح؛ القيم: ' . implode('، ', array_keys($round)) . '.');
        }

        $marks = [];
        foreach (['coursework_mark' => 'درجة أعمال السنة', 'exam_mark' => 'درجة الامتحان'] as $col => $label) {
            $raw = (string) ($v[$col] ?? '');
            if ($raw === '') {
                continue;
            }
            $h = $this->hundredths($raw);
            if ($h === null) {
                $this->add($item, 'E_TYPE', $col, $raw, "{$label} غير صالحة (رقم موجب بخانتين عشريتين كحد أقصى).");
            } else {
                $marks[$col] = $h;
            }
        }
        $flag = strtoupper((string) ($v['absence_flag'] ?? ''));
        if ($flag !== '' && ! in_array($flag, (array) config('import.absence_flags'), true)) {
            $this->add($item, 'E_TYPE', 'absence_flag', $flag, 'رمز الغياب غير صالح؛ القيم: ' . implode('، ', (array) config('import.absence_flags')) . '.');
        } elseif ($flag !== '' && $flag !== '0') {
            $this->add($item, 'W_ABSENCE_FLAG', 'absence_flag', $flag, 'رمز غياب لم يُحدَّد معناه بعد؛ يُحفظ الرمز كما ورد للمرجعية فقط ولا يؤثر في أي درجة أو حالة، وتلزم مراجعة الصف.');
        }

        // the enrollment the mark belongs to
        $enrollment = null;
        if ($studentId !== null && $year !== null) {
            $enrollment = $this->liveEnrollments[$studentId . '|' . $year[1]] ?? null;
            if ($enrollment === null) {
                $this->add($item, 'E_ENROLLMENT_MISSING', 'academic_year', (string) $v['academic_year'], 'لا قيد للطالب في هذا العام في النظام؛ ارفع ملف القيود وانفّذه أولاً.');
            }
        } elseif ($studentId === null && $year !== null && isset($this->stagedPeople[StagingParser::normaliseKey($key)])) {
            if (! isset($this->stagedEnrollments[StagingParser::normaliseKey($key) . '|' . $year[0]])) {
                $this->add($item, 'E_ENROLLMENT_MISSING', 'academic_year', (string) $v['academic_year'], 'لا قيد لهذا الطالب في هذا العام في دفعة قيود معتمدة؛ ارفع ملف القيود أولاً.');
            }
        }

        // stage 5: the year's published maximum
        if ($year !== null && $subjectId !== null && $marks !== []) {
            $snap = $this->snapshot($year[1]);
            if ($snap === null) {
                if ($this->claim($batch, 'NORS|' . $year[1], $item['row']->id)) {
                    $this->add($item, 'W_NO_RULESET', 'academic_year', (string) $v['academic_year'], 'لا توجد حزمة قواعد منشورة لهذا العام؛ لا يُفحص سقف الدرجات ولا يُجرى الحساب الموازي، وتُحفظ الدرجات كما وردت.');
                }
            } else {
                $types = $enrollment !== null ? [$enrollment['type']] : StudentEnrollment::TYPES;
                foreach (['coursework_mark' => 'COURSEWORK', 'exam_mark' => 'EXAM'] as $col => $component) {
                    if (! isset($marks[$col])) {
                        continue;
                    }
                    $maxes = [];
                    foreach ($types as $t) {
                        $limit = $this->resolver->limitsFor($snap, $subjectId, $t, $component);
                        if ($limit !== null) {
                            $maxes[] = $limit->max;
                        }
                    }
                    if ($maxes !== [] && $marks[$col] > max($maxes)) {
                        $this->add($item, 'E_MARK_GT_MAX', $col, (string) $v[$col], 'الدرجة ' . $this->fmt($marks[$col]) . ' أكبر من الدرجة الكبرى ' . $this->fmt(max($maxes)) . " في حزمة قواعد العام (الإصدار رقم {$snap->versionNo}).");
                    }
                }
            }
        }

        if ($year !== null && $level !== null && $subjectId !== null && $term !== '' && $roundKey !== null) {
            $who = $studentId !== null ? 'S' . $studentId : 'K' . ($item['row']->identity_key ?? $key);
            $item['nk'] = implode('|', ['M', $who, $year[0], $level, $subjectId, $term, $roundKey]);
            $item['live_mark'] = $enrollment !== null ? [$enrollment['id'], $subjectId, $roundKey, $term] : null;
        }
        if ($year !== null && $level !== null) {
            $item['year_level'] = [$year[0], $level];
            $item['subject_id'] = $subjectId;
            $item['enrollment_type'] = $enrollment['type'] ?? null;
        }
    }

    /** Remembers a per-batch fact in import_row_keys; true only for the first claimer. */
    private function claim(ImportBatch $batch, string $fact, int $rowId): bool
    {
        $hash = hash('sha256', $fact);
        if (DB::table('import_row_keys')->where('import_batch_id', $batch->id)->where('natural_key', $hash)->exists()) {
            return false;
        }
        DB::table('import_row_keys')->insert(['import_batch_id' => $batch->id, 'natural_key' => $hash, 'import_row_id' => $rowId]);

        return true;
    }

    /**
     * Stage 4 for marks, run on a whole chunk after finish(): a live mark of the same enrollment, subject and round whose
     * sheet period belongs to the same term is a duplicate.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function markLiveDuplicates(array &$items): void
    {
        $enrollmentIds = [];
        foreach ($items as $item) {
            if (! empty($item['live_mark'])) {
                $enrollmentIds[$item['live_mark'][0]] = true;
            }
        }
        if ($enrollmentIds === []) {
            return;
        }
        $live = [];
        foreach (array_chunk(array_keys($enrollmentIds), (int) config('import.lookup_batch', 1000)) as $part) {
            foreach (DB::table('marks as m')->join('mark_sheets as s', 's.id', '=', 'm.mark_sheet_id')
                ->whereIn('m.enrollment_id', $part)->whereNull('m.import_voided_at')->whereNull('s.import_voided_at')->where('m.entry_status', '!=', 'EMPTY')
                ->get(['m.enrollment_id', 's.subject_id', 's.round', 's.period_key']) as $r) {
                $live[$r->enrollment_id . '|' . $r->subject_id . '|' . $r->round][] = (string) $r->period_key;
            }
        }
        foreach ($items as &$item) {
            if (empty($item['live_mark'])) {
                continue;
            }
            [$eid, $sid, $round, $term] = $item['live_mark'];
            foreach ($live[$eid . '|' . $sid . '|' . $round] ?? [] as $period) {
                foreach ((array) (config('import.term_period_prefixes')[$term] ?? ['']) as $prefix) {
                    if ($prefix === '' || str_starts_with($period, $prefix)) {
                        $this->add($item, 'E_DUP_LIVE', 'subject_code', (string) ($item['v']['subject_code'] ?? $item['v']['subject_name_historical'] ?? ''), 'للمقرر درجات مرصودة في النظام لنفس الطالب والفصل والدور؛ لا تُستورد درجات مكررة.');
                        break 2;
                    }
                }
            }
        }
        unset($item);
    }

    // ---- completeness pass (one person's rows at a time) -----------------------------------------------------

    /**
     * @param  array<int, object>  $group  all staged rows of ONE identity key (same batch)
     * @return array{issues: array<int, array<string, mixed>>, invalid: int[], blockers: int, warnings: int}
     */
    public function completeness(ImportBatch $batch, array $group): array
    {
        $this->loadContext($batch);
        $type = $batch->template_type;
        $items = [];
        foreach ($group as $row) {
            $v = json_decode((string) $row->raw_json, true) ?: [];
            $items[] = ['row' => $row, 'v' => $v, 'issues' => []];
        }
        if ($type === 'students' || $items === []) {
            return ['issues' => [], 'invalid' => [], 'blockers' => 0, 'warnings' => 0];
        }

        // year order: within one person, a later year never has a LOWER level than an earlier one (a repeated level is fine)
        $byYear = [];
        foreach ($items as $i => $item) {
            $y = $this->parseYear((string) ($item['v']['academic_year'] ?? ''));
            $l = (string) ($item['v']['study_level'] ?? '');
            if ($y !== null && preg_match('/^\d+$/', $l) === 1) {
                $byYear[$y][(int) $l][] = $i;
            }
        }
        ksort($byYear);
        $maxSeen = 0;
        foreach ($byYear as $y => $levels) {
            $minHere = min(array_keys($levels));
            if (count($levels) > 1) {
                foreach ($levels as $l => $idx) {
                    foreach ($idx as $i) {
                        $this->add($items[$i], 'E_YEAR_ORDER', 'study_level', (string) $l, "للطالب أكثر من مستوى في العام {$y}-" . ($y + 1) . ' داخل الملف؛ مستوى واحد فقط في العام.');
                    }
                }
            } elseif ($minHere < $maxSeen) {
                foreach ($levels[$minHere] as $i) {
                    $this->add($items[$i], 'E_YEAR_ORDER', 'study_level', (string) $minHere, "المستوى {$minHere} في العام {$y}-" . ($y + 1) . " أدنى من مستوى سابق ({$maxSeen}) للطالب نفسه؛ راجع تسلسل الأعوام والمستويات.");
                }
            }
            $maxSeen = max($maxSeen, max(array_keys($levels)));
        }

        if ($type === 'marks') {
            $this->missingSubjects($items);
        } else {
            $this->academicNumber($items);
        }

        $out = ['issues' => [], 'invalid' => [], 'blockers' => 0, 'warnings' => 0];
        $now = now()->toDateTimeString();
        foreach ($items as $item) {
            $blocked = false;
            foreach ($item['issues'] as $is) {
                $out['issues'][] = $is + ['import_batch_id' => $batch->id, 'import_row_id' => $item['row']->id, 'resolved_at' => null, 'created_at' => $now, 'updated_at' => $now];
                if ($is['severity'] === ValidationCatalog::BLOCKER) {
                    $blocked = true;
                    $out['blockers']++;
                } else {
                    $out['warnings']++;
                }
            }
            if ($blocked) {
                $out['invalid'][] = $item['row']->id;
            }
        }

        return $out;
    }

    /** W_MISSING_SUBJECTS / W_EXTRA_SUBJECTS (FR-007): the subjects the year's pack expects for the level versus those the person has marks for. */
    private function missingSubjects(array &$items): void
    {
        $groups = [];
        foreach ($items as $i => $item) {
            $y = $this->parseYear((string) ($item['v']['academic_year'] ?? ''));
            $l = (string) ($item['v']['study_level'] ?? '');
            $line = $y === null ? null : ($this->yearIds[$y] ?? null);
            if ($y === null || $line === null || $line->target_id === null || preg_match('/^\d+$/', $l) !== 1) {
                continue;
            }
            $subject = null;
            $code = (string) ($item['v']['subject_code'] ?? '');
            $name = (string) ($item['v']['subject_name_historical'] ?? '');
            if ($code !== '') {
                $subject = $this->mapLine('subject', $code, (int) $line->target_id)?->target_id;
            } elseif ($name !== '') {
                $byYear = $this->maps['subject']['name'][SubjectNameNormalizer::normalize($name)] ?? null;
                $subject = ($byYear[(int) $line->target_id] ?? $byYear[0] ?? null)?->target_id;
            }
            $groups[$y . '|' . $l]['yearId'] = (int) $line->target_id;
            $groups[$y . '|' . $l]['level'] = (int) $l;
            $groups[$y . '|' . $l]['first'] = $groups[$y . '|' . $l]['first'] ?? $i;
            if ($subject !== null) {
                $groups[$y . '|' . $l]['have'][(int) $subject] = $code !== '' ? $code : $name;
            }
            $groups[$y . '|' . $l]['rows'][] = $i;
        }
        foreach ($groups as $label => $g) {
            $snap = $this->snapshot($g['yearId']);
            if ($snap === null) {
                continue;
            }
            $types = [];
            foreach ($g['rows'] as $i) {
                if (! empty($items[$i]['enrollment_type'])) {
                    $types[$items[$i]['enrollment_type']] = true;
                }
            }
            $expected = [];
            foreach ($types !== [] ? array_keys($types) : StudentEnrollment::TYPES as $t) {
                foreach ($snap->subjectRules($g['level'], $t) as $rule) {
                    $expected[$rule->subjectId] = $rule->name;
                }
            }
            [$y, $l] = explode('|', $label);
            $extra = array_diff_key($g['have'] ?? [], $expected);
            if ($expected !== [] && $extra !== []) {
                $this->add($items[$g['first']], 'W_EXTRA_SUBJECTS', 'subject_code', null, count($extra) . " مقرراً ليس في حزمة قواعد المستوى {$l} في العام {$y}-" . ($y + 1) . ' (لا يُفحص سقف درجته): ' . implode('، ', array_slice(array_values($extra), 0, 5)) . (count($extra) > 5 ? ' ...' : ''));
            }
            $missing = array_diff_key($expected, $g['have'] ?? []);
            if ($expected !== [] && $missing !== []) {
                $this->add($items[$g['first']], 'W_MISSING_SUBJECTS', 'subject_code', null, 'ينقص ' . count($missing) . ' من ' . count($expected) . " مقرراً متوقعاً للمستوى {$l} في العام {$y}-" . ($y + 1) . ': ' . implode('، ', array_slice(array_values($missing), 0, 5)) . (count($missing) > 5 ? ' ...' : ''));
            }
        }
    }

    /** W_NO_ACADEMIC_NUMBER: a person with no enrollment in the numbering year keeps only the legacy number (Q-007b). */
    private function academicNumber(array &$items): void
    {
        $label = (string) config('import.numbering_year_label');
        $start = $this->parseYear($label);
        $has = false;
        foreach ($items as $item) {
            if ($this->parseYear((string) ($item['v']['academic_year'] ?? '')) === $start) {
                $has = true;
            }
        }
        if ($has || $items === []) {
            return;
        }
        $key = (string) ($items[0]['v']['student_key'] ?? '');
        $ids = $key !== '' ? $this->liveIdsFresh($key) : [];
        if (count($ids) === 1 && DB::table('students')->where('id', $ids[0])->whereNotNull('academic_number')->where('academic_number', '!=', '')->exists()) {
            return; // he already has a number
        }
        $this->add($items[0], 'W_NO_ACADEMIC_NUMBER', 'academic_year', (string) ($items[0]['v']['academic_year'] ?? ''), "لا قيد للطالب في العام {$label}؛ سيبقى بالرقم الدراسي القديم فقط ولن يُولَّد له رقم أكاديمي جديد.");
    }

    /** @return int[] */
    private function liveIdsFresh(string $value): array
    {
        $this->live = [];
        foreach (self::LOOKUP_COLUMNS as $col) {
            foreach (DB::table('students')->whereNull('import_voided_at')->where($col, $value)->pluck('id') as $id) {
                $this->live[$col][$value][] = (int) $id;
            }
        }
        foreach (DB::table('legacy_study_numbers')->whereNull('import_voided_at')->where('number', $value)->pluck('student_id') as $id) {
            $this->live['legacy'][$value][] = (int) $id;
        }

        return $this->liveIds($value);
    }
}
