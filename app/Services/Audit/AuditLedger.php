<?php

namespace App\Services\Audit;

use App\Exceptions\AuditWriteFailedException;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Throwing, hash-chained audit writer (INTEGRATION.md section 2.1).
 *
 * v2 hash material (record_hash = sha256 of json_encode of this ordered list, raw stored values):
 * ["v2", previous_hash, chain_seq, created_at, event_type, user_id, branch_id, entity_type, entity_id,
 *  old_values, new_values, reason, request_no, approver_id, description, ip_address, payload]
 *
 * Writers are serialised by the IMMEDIATE transaction mode; the UNIQUE chain_seq index is the safety net
 * (collision => re-read head and retry, up to MAX_ATTEMPTS).
 */
class AuditLedger
{
    public const MAX_ATTEMPTS = 5;
    public const MAX_BATCH = 500;
    public const ZERO_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /** Record one entry; returns the audit entry id. Throws AuditWriteFailedException. */
    public function record(AuditRecord $r, bool $allowSystemActor = false): int
    {
        return $this->recordMany([$r], $allowSystemActor)[0];
    }

    /**
     * @param  AuditRecord[]  $records  1..500
     * @return int[] ids in order
     */
    public function recordMany(array $records, bool $allowSystemActor = false): array
    {
        $records = array_values($records);
        if ($records === [] || count($records) > self::MAX_BATCH) {
            throw new InvalidArgumentException('عدد سجلات التدقيق في الدفعة يجب أن يكون بين 1 و ' . self::MAX_BATCH . '.');
        }

        $actors = [];
        foreach ($records as $i => $r) {
            $r->validate();
            $actor = $r->actorId ?? Auth::id();
            if ($actor === null && ! $allowSystemActor) {
                throw new AuditWriteFailedException('لا يمكن تسجيل حدث تدقيق بلا مستخدم موثّق.');
            }
            $actors[$i] = $actor === null ? null : (int) $actor;
        }

        $createdAt = Carbon::now()->format('Y-m-d H:i:s');
        $ip = $this->ip();
        $last = null;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                return DB::transaction(function () use ($records, $actors, $createdAt, $ip) {
                    [$seq, $prev] = $this->readHead();
                    $ids = [];
                    foreach ($records as $i => $r) {
                        $seq++;
                        $row = $this->buildRow($r, $actors[$i], $seq, $prev, $createdAt, $ip);
                        $ids[] = (int) DB::table('system_audit_trails')->insertGetId($row);
                        $prev = $row['record_hash'];
                    }

                    return $ids;
                });
            } catch (UniqueConstraintViolationException $e) {
                $last = $e;
                continue; // someone else took the sequence number: re-read the head and retry
            } catch (Throwable $e) {
                throw new AuditWriteFailedException(previous: $e);
            }
        }

        throw new AuditWriteFailedException('تعذّر تسجيل الحدث في سجل التدقيق بسبب تزاحم الكتابة.', $last);
    }

    /**
     * Stamp the chain columns of an Eloquent SystemAuditTrail row that is about to be inserted
     * (used by the model's creating hook so every path writes the same v2 chain).
     *
     * @param  array<string, mixed>  $attrs  raw attributes
     * @return array<string, mixed>  attributes to set (chain_version, chain_seq, previous_hash, record_hash, canonical_ledger_hash)
     */
    public function stampAttributes(array $attrs): array
    {
        [$seq, $prev] = $this->readHead();
        $seq++;
        $row = [
            'chain_version' => 2,
            'chain_seq' => $seq,
            'previous_hash' => $prev,
            'created_at' => $attrs['created_at'],
            'event_type' => $attrs['event_type'],
            'user_id' => $attrs['user_id'] ?? null,
            'branch_id' => $attrs['branch_id'] ?? null,
            'entity_type' => $attrs['entity_type'] ?? null,
            'entity_id' => $attrs['entity_id'] ?? null,
            'old_values' => $attrs['old_values'] ?? null,
            'new_values' => $attrs['new_values'] ?? null,
            'reason' => $attrs['reason'] ?? null,
            'request_no' => $attrs['request_no'] ?? null,
            'approver_id' => $attrs['approver_id'] ?? null,
            'description' => $attrs['description'] ?? null,
            'ip_address' => $attrs['ip_address'] ?? null,
            'payload' => $attrs['payload'] ?? null,
        ];
        $hash = self::hashV2($row);

        return [
            'chain_version' => 2,
            'chain_seq' => $seq,
            'previous_hash' => $prev,
            'record_hash' => $hash,
            'canonical_ledger_hash' => $hash,
        ];
    }

    /**
     * Promote an offline-staged row into the canonical v2 chain.
     */
    public function promoteStaged(int $id): void
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                DB::transaction(function () use ($id) {
                    $raw = DB::table('system_audit_trails')->where('id', $id)->where('is_offline_staged', true)->first();
                    if (! $raw) {
                        return;
                    }
                    [$seq, $prev] = $this->readHead();
                    $seq++;
                    $createdAt = Carbon::now()->format('Y-m-d H:i:s');
                    $row = (array) $raw;
                    $row['created_at'] = $createdAt;
                    $row['chain_seq'] = $seq;
                    $row['previous_hash'] = $prev;
                    $hash = self::hashV2($row);

                    DB::table('system_audit_trails')->where('id', $id)->update([
                        'chain_version' => 2,
                        'chain_seq' => $seq,
                        'previous_hash' => $prev,
                        'record_hash' => $hash,
                        'canonical_ledger_hash' => $hash,
                        'is_offline_staged' => false,
                        'created_at' => $createdAt,
                    ]);
                });

                return;
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        throw new AuditWriteFailedException('تعذّر ترحيل سجل التدقيق المرحّل إلى السلسلة الأساسية.');
    }

    /**
     * Chain head: [max chain_seq (0 when none), its record_hash]. For the first v2 row the head hash is
     * the last legacy record hash so the old chain continues.
     *
     * @return array{0:int,1:string}
     */
    protected function readHead(): array
    {
        $head = DB::table('system_audit_trails')->whereNotNull('chain_seq')->orderByDesc('chain_seq')
            ->first(['chain_seq', 'record_hash']);
        if ($head) {
            return [(int) $head->chain_seq, (string) $head->record_hash];
        }

        $legacy = DB::table('system_audit_trails')->where('is_offline_staged', false)->whereNotNull('record_hash')
            ->orderByDesc('id')->first(['record_hash', 'canonical_ledger_hash']);

        return [0, (string) ($legacy->canonical_ledger_hash ?? $legacy->record_hash ?? self::ZERO_HASH)];
    }

    /** @return array<string, mixed> */
    protected function buildRow(AuditRecord $r, ?int $actor, int $seq, string $prev, string $createdAt, string $ip): array
    {
        $branchId = $r->branchId;
        if ($branchId === null && Auth::check()) {
            $branchId = Auth::user()->branch_id;
        }

        $row = [
            'user_id' => $actor,
            'branch_id' => $branchId === null ? null : (int) $branchId,
            'event_type' => $r->eventType,
            'description' => $r->description ?? $r->eventType,
            'ip_address' => $ip,
            'payload' => json_encode($r->payload, JSON_UNESCAPED_UNICODE),
            'is_offline_staged' => false,
            'chain_version' => 2,
            'chain_seq' => $seq,
            'entity_type' => $r->entityType,
            'entity_id' => $r->entityId === null ? null : (string) $r->entityId,
            'old_values' => $r->old === null ? null : json_encode($r->old, JSON_UNESCAPED_UNICODE),
            'new_values' => $r->new === null ? null : json_encode($r->new, JSON_UNESCAPED_UNICODE),
            'reason' => $r->reason,
            'request_no' => $r->requestNo,
            'approver_id' => $r->approverId === null ? null : (int) $r->approverId,
            'created_at' => $createdAt,
            'previous_hash' => $prev,
        ];
        $hash = self::hashV2($row);
        $row['record_hash'] = $hash;
        $row['canonical_ledger_hash'] = $hash;

        return $row;
    }

    protected function ip(): string
    {
        try {
            $ip = request()?->ip();
        } catch (Throwable) {
            $ip = null;
        }

        return $ip ?: '127.0.0.1';
    }

    /**
     * @param  array<string, mixed>  $row  raw stored values
     */
    public static function hashV2(array $row): string
    {
        $int = fn ($v) => $v === null ? null : (int) $v;
        $str = fn ($v) => $v === null ? null : (string) $v;
        $created = $row['created_at'] ?? null;
        if ($created instanceof \DateTimeInterface) {
            $created = $created->format('Y-m-d H:i:s');
        }

        $material = [
            'v2',
            $str($row['previous_hash'] ?? null),
            $int($row['chain_seq'] ?? null),
            $str($created),
            $str($row['event_type'] ?? null),
            $int($row['user_id'] ?? null),
            $int($row['branch_id'] ?? null),
            $str($row['entity_type'] ?? null),
            $str($row['entity_id'] ?? null),
            $str($row['old_values'] ?? null),
            $str($row['new_values'] ?? null),
            $str($row['reason'] ?? null),
            $str($row['request_no'] ?? null),
            $int($row['approver_id'] ?? null),
            $str($row['description'] ?? null),
            $str($row['ip_address'] ?? null),
            $str($row['payload'] ?? null),
        ];

        return hash('sha256', json_encode($material, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Verify the whole chain: legacy rows (v1 formula, by id) then v2 rows (by chain_seq).
     *
     * Legacy breaks (e.g. the chain restarting at a zero previous_hash after a restore) are informational:
     * they are collected in VerifyReport::$legacyBreaks, the walk re-anchors on the row's own hash and goes on.
     * Only v2 breaks make the report not intact.
     */
    public function verify(?string $connection = null, ?int $fromSeq = null, int $chunk = 2000): VerifyReport
    {
        $db = DB::connection($connection);
        $report = new VerifyReport();
        $expectedPrev = self::ZERO_HASH;
        $chunk = max(1, $chunk);

        // Phase A - legacy rows, unchanged v1 formula.
        $db->table('system_audit_trails')
            ->where('is_offline_staged', false)->whereNotNull('record_hash')->whereNull('chain_seq')
            ->orderBy('id')
            ->chunkById($chunk, function ($rows) use (&$expectedPrev, &$report) {
                foreach ($rows as $row) {
                    $report->legacyCount++;
                    $payload = $row->payload;
                    $decoded = is_string($payload) ? json_decode($payload, true) : null;
                    $payloadString = is_array($decoded) ? json_encode($decoded, JSON_UNESCAPED_UNICODE) : (string) $payload;
                    $created = $row->created_at ? Carbon::parse($row->created_at)->format('Y-m-d H:i:s') : '';

                    $fail = null;
                    if ($row->previous_hash !== $expectedPrev) {
                        $fail = 'PREV_MISMATCH';
                    }
                    // The row is always checked against its OWN previous_hash so a restart does not mask edits.
                    $computed = hash('sha256', implode('|', [
                        (string) $row->previous_hash, $row->event_type, (string) ($row->user_id ?? 0), (string) ($row->branch_id ?? 0),
                        $row->description, $row->ip_address, $payloadString, $created,
                    ]));
                    if (! hash_equals((string) $row->record_hash, $computed)) {
                        $fail = 'HASH_MISMATCH';
                    }
                    if ($fail) {
                        $report->legacyBreaks[] = [
                            'id' => (int) $row->id,
                            'created_at' => $row->created_at ? (string) $row->created_at : null,
                            'reason' => $fail,
                        ];
                    }
                    $expectedPrev = (string) $row->record_hash;
                }
            }, 'id');

        // Phase B - v2 rows.
        $expectedSeq = 1;
        $skipPrevCheck = false;
        if ($fromSeq !== null && $fromSeq > 1) {
            $prevRow = $db->table('system_audit_trails')->where('chain_seq', $fromSeq - 1)->first();
            $expectedSeq = $fromSeq;
            $expectedPrev = $prevRow ? (string) $prevRow->record_hash : '';
            $skipPrevCheck = $expectedPrev === '';
        }

        $v2Broken = null;
        $query = $db->table('system_audit_trails')->whereNotNull('chain_seq')->where('chain_seq', '>=', $expectedSeq)->orderBy('chain_seq');
        $query->chunkById($chunk, function ($rows) use (&$expectedPrev, &$expectedSeq, &$report, &$v2Broken, &$skipPrevCheck) {
            foreach ($rows as $row) {
                $report->v2Count++;
                $fail = null;
                if (empty($row->record_hash) || empty($row->previous_hash)) {
                    $fail = 'MISSING_FIELD';
                } elseif ((int) $row->chain_seq !== $expectedSeq) {
                    $fail = 'SEQ_GAP';
                } elseif (! $skipPrevCheck && $row->previous_hash !== $expectedPrev) {
                    $fail = 'PREV_MISMATCH';
                } elseif (! hash_equals((string) $row->record_hash, self::hashV2((array) $row))) {
                    $fail = 'HASH_MISMATCH';
                }
                if ($fail) {
                    $v2Broken = [$row, $fail];

                    return false;
                }
                $skipPrevCheck = false;
                $expectedPrev = $row->record_hash;
                $expectedSeq++;
            }
        }, 'chain_seq');

        if ($v2Broken) {
            return $this->broken($report, $v2Broken[0], $v2Broken[1]);
        }

        return $report;
    }

    protected function broken(VerifyReport $report, object $row, string $reason): VerifyReport
    {
        $report->intact = false;
        $report->brokenId = (int) $row->id;
        $report->brokenSeq = isset($row->chain_seq) ? (int) $row->chain_seq : null;
        $report->brokenCreatedAt = $row->created_at ? (string) $row->created_at : null;
        $report->reason = $reason;

        return $report;
    }
}
