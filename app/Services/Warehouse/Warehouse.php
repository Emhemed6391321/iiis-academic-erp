<?php

namespace App\Services\Warehouse;

use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\User;
use App\Models\Warehouse\WarehouseCount;
use App\Models\Warehouse\WarehouseCountLine;
use App\Models\Warehouse\WarehousePermit;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Teachers\TeacherFileService;
use App\Support\Database\BusyRetry;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The stores of furniture and supplies (contract item 4). A store is the central one (branch null) or a branch's own; its balance is the sum of its movements and never goes below zero. */
class Warehouse
{
    public function __construct(private readonly AuditLedger $audit) {}

    // ------------------------------------------------------------------ reads

    /** @return array<int, int> item id => quantity in the store */
    public function balances(?int $branchId): array
    {
        return DB::table('inventory_transactions')->where('branch_id', $branchId)->groupBy('item_id')->selectRaw('item_id, sum(quantity) as n')->pluck('n', 'item_id')->map(fn ($n) => (int) $n)->all();
    }

    /** What a store shows and counts: the items in use, and a stopped one while some of it is left. */
    public function items(array $balances = []): Collection
    {
        return InventoryItem::query()->orderBy('category')->orderBy('name')->get()
            ->filter(fn ($i) => $i->status === 'active' || ($balances[$i->id] ?? 0) !== 0)->values();
    }

    // ------------------------------------------------------------------ writes

    /** @param array{name: string, category: string, unit: string, item_code: ?string, status: string} $data */
    public function saveItem(array $data, User $user, ?InventoryItem $item = null): InventoryItem
    {
        return $this->write(function () use ($data, $user, $item) {
            $item ??= new InventoryItem(['min_safety_level' => 0]);
            $code = self::code((string) $data['item_code']);
            if ($code !== '' && InventoryItem::query()->whereIn('item_code', self::sameCodes($code))->when($item->exists, fn ($q) => $q->whereKeyNot($item->id))->exists()) {
                $this->refuse('هذا الباركود لصنف آخر.');
            }
            $keys = ['name', 'category', 'unit', 'item_code', 'status'];
            $old = $item->exists ? $item->only($keys) : null;
            $item->fill(['item_code' => $code !== '' ? $code : 'new-' . Str::uuid()] + $data)->save();
            if ($code === '') {
                $item->update(['item_code' => Ean13::forItem($item->id)]);
            }
            $this->record('WAREHOUSE_ITEM_SAVED', 'inventory_item', $item->id, $user, null, 'حفظ صنف: ' . $item->name, $old, $item->only($keys));

            return $item;
        });
    }

    /** @param array<int, int> $quantities item id => quantity */
    public function permit(string $kind, ?int $branchId, ?int $toBranchId, ?string $party, ?string $notes, array $quantities, User $user): WarehousePermit
    {
        return $this->write(function () use ($kind, $branchId, $toBranchId, $party, $notes, $quantities, $user) {
            if ($kind === 'TRANSFER' && $branchId === $toBranchId) {
                $this->refuse('اختر مخزناً غير المخزن المحوّل منه.');
            }
            $items = InventoryItem::query()->whereIn('id', array_keys($quantities))->when($kind === 'IN', fn ($q) => $q->where('status', 'active'))->get();
            if ($quantities === [] || $items->count() !== count($quantities)) {
                $this->refuse($quantities === [] ? 'لم تكتب أي كمية.' : 'أحد الأصناف غير موجود أو موقوف. حدّث الصفحة.');
            }
            $this->assertNotCounting($branchId);
            $permit = WarehousePermit::create([
                'kind' => $kind, 'status' => $kind === 'TRANSFER' ? 'PENDING' : 'DONE', 'branch_id' => $branchId, 'to_branch_id' => $kind === 'TRANSFER' ? $toBranchId : null,
                'party' => $kind === 'TRANSFER' ? null : $party, 'notes' => $notes, 'created_by' => $user->id,
            ]);
            $type = ['IN' => 'in', 'OUT' => 'out', 'TRANSFER' => 'transfer_out'][$kind];
            $this->move($permit, $branchId, $type, array_map(fn ($n) => $kind === 'IN' ? $n : -$n, $quantities), $user);
            $this->record('WAREHOUSE_PERMIT_RECORDED', 'warehouse_permit', $permit->id, $user, $branchId, WarehousePermit::KINDS[$kind] . " {$permit->number}", null, ['quantities' => $quantities, 'to' => $permit->targetName()]);

            return $permit;
        });
    }

    /** The whole transfer enters the receiving store. If something is missing it is not confirmed: the sender cancels it and writes the right one. */
    public function receive(int $permitId, User $user): void
    {
        $this->write(function () use ($permitId, $user) {
            $permit = WarehousePermit::query()->findOrFail($permitId);
            if ($permit->status !== 'PENDING') {
                $this->refuse('هذا الإذن ' . WarehousePermit::STATUSES[$permit->status] . ' من قبل.');
            }
            $this->assertNotCounting($permit->to_branch_id);
            $this->move($permit, $permit->to_branch_id, 'transfer_in', $permit->lines->pluck('quantity', 'item_id')->map(fn ($n) => -$n)->all(), $user);
            $permit->update(['status' => 'DONE', 'received_by' => $user->id, 'received_at' => now()]);
            $this->record('WAREHOUSE_PERMIT_RECEIVED', 'warehouse_permit', $permit->id, $user, $permit->to_branch_id, "تأكيد استلام {$permit->number}");
        });
    }

    public function cancelPermit(int $permitId, string $reason, User $user): void
    {
        $this->write(function () use ($permitId, $reason, $user) {
            $permit = WarehousePermit::query()->findOrFail($permitId);
            if ($permit->status === 'CANCELLED' || $permit->received_at !== null) {
                $this->refuse($permit->received_at ? 'استُلم هذا التحويل، فلا يُلغى. اكتب إذن تحويل معاكساً.' : 'أُلغي هذا الإذن من قبل.');
            }
            $this->assertNotCounting($permit->branch_id);
            // a count made after the permit already put the balance right; undoing the permit would move it twice
            if ($permit->kind !== 'TRANSFER' && WarehouseCountLine::query()->whereIn('item_id', $permit->lines->pluck('item_id'))
                ->whereIn('warehouse_count_id', WarehouseCount::query()->select('id')->where('status', 'CLOSED')->where('branch_id', $permit->branch_id)->where('closed_at', '>=', $permit->created_at))->exists()) {
                $this->refuse('جُرد أحد أصناف هذا الإذن بعد تسجيله، فلا يُلغى. صحّح الرصيد بإذن جديد.');
            }
            $this->move($permit, $permit->branch_id, 'cancel', $permit->lines->pluck('quantity', 'item_id')->map(fn ($n) => -$n)->all(), $user, $reason);
            $permit->update(['status' => 'CANCELLED', 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => $reason]);
            $this->record('WAREHOUSE_PERMIT_CANCELLED', 'warehouse_permit', $permit->id, $user, $permit->branch_id, "إلغاء {$permit->number}", reason: $reason);
        });
    }

    public function startCount(?int $branchId, User $user): WarehouseCount
    {
        return $this->write(function () use ($branchId, $user) {
            $this->assertNotCounting($branchId);
            $count = WarehouseCount::create(['branch_id' => $branchId, 'status' => 'OPEN', 'created_by' => $user->id]);
            $this->record('WAREHOUSE_COUNT_STARTED', 'warehouse_count', $count->id, $user, $branchId, 'بدء جرد ' . $count->storeName());

            return $count;
        });
    }

    /** One reading of the barcode adds one; a typed number replaces the count, null removes the line. @return array{item: InventoryItem, counted: ?int} */
    public function countItem(int $countId, ?string $code, ?int $itemId, ?int $counted): array
    {
        return $this->write(function () use ($countId, $code, $itemId, $counted) {
            $this->openCount($countId);
            $item = $code === null ? InventoryItem::query()->findOrFail($itemId) : InventoryItem::query()->whereIn('item_code', self::sameCodes(self::code($code)))->first();
            if ($item === null) {
                $this->refuse("الباركود {$code} غير مسجل في الأصناف. ضع القطعة جانباً وأضف الصنف أولاً.");
            }
            $line = WarehouseCountLine::query()->firstOrNew(['warehouse_count_id' => $countId, 'item_id' => $item->id]);
            $counted = $code === null ? $counted : (int) $line->counted + 1;
            $counted === null ? $line->delete() : $line->fill(['counted' => $counted])->save();

            return ['item' => $item, 'counted' => $counted];
        });
    }

    /** @param array<int, ?string> $reasons item id => why the count differs from the balance */
    public function closeCount(int $countId, array $reasons, User $user): int
    {
        return $this->write(function () use ($countId, $reasons, $user) {
            $count = $this->openCount($countId);
            $balances = $this->balances($count->branch_id);
            $lines = $count->lines()->with('item')->get()->keyBy('item_id');
            if ($lines->isEmpty()) {
                $this->refuse('لم تعدّ أي صنف.');
            }
            $left = $this->items($balances)->filter(fn ($i) => ($balances[$i->id] ?? 0) !== 0 && ! isset($lines[$i->id]));
            if ($left->isNotEmpty()) {
                $this->refuse('لم تُعدّ هذه الأصناف: ' . $left->take(10)->pluck('name')->implode('، ') . ($left->count() > 10 ? ' وغيرها' : '') . '. عدّها، أو اكتب صفراً لما لم تجده.');
            }
            $changes = [];
            foreach ($lines as $itemId => $line) {
                $expected = $balances[$itemId] ?? 0;
                $reason = trim((string) ($reasons[$itemId] ?? ''));
                if ($line->counted !== $expected) {
                    mb_strlen($reason) >= 3 ?: $this->refuse("اكتب سبب الفرق في «{$line->item->name}»: الرصيد {$expected} والمعدود {$line->counted}.");
                    $changes[$itemId] = $line->counted - $expected;
                }
                $line->update(['expected' => $expected, 'reason' => $line->counted !== $expected ? $reason : null]);
            }
            $this->move(null, $count->branch_id, 'adjustment', $changes, $user, 'فرق جرد', $count);
            $count->update(['status' => 'CLOSED', 'closed_by' => $user->id, 'closed_at' => now()]);
            $this->record('WAREHOUSE_COUNT_CLOSED', 'warehouse_count', $count->id, $user, $count->branch_id, 'اعتماد جرد ' . $count->storeName(), null, ['items' => $lines->count(), 'differences' => $changes]);

            return count($changes);
        });
    }

    public function cancelCount(int $countId, User $user): void
    {
        $this->write(function () use ($countId, $user) {
            $count = $this->openCount($countId);
            $count->update(['status' => 'CANCELLED', 'closed_by' => $user->id, 'closed_at' => now()]);
            $this->record('WAREHOUSE_COUNT_CANCELLED', 'warehouse_count', $count->id, $user, $count->branch_id, 'إلغاء جرد ' . $count->storeName());
        });
    }

    // ------------------------------------------------------------------ helpers

    /** The connection opens immediate transactions, so a balance read inside one cannot change before the write. */
    private function write(Closure $work): mixed
    {
        return BusyRetry::run(fn () => DB::transaction($work));
    }

    /** @param array<int, int> $changes item id => signed quantity */
    private function move(?WarehousePermit $permit, ?int $branchId, string $type, array $changes, User $user, ?string $notes = null, ?WarehouseCount $count = null): void
    {
        $balances = $this->balances($branchId);
        $names = InventoryItem::query()->whereIn('id', array_keys($changes))->pluck('name', 'id');
        $short = [];
        foreach ($changes as $itemId => $change) {
            $before = $balances[$itemId] ?? 0;
            if ($before + $change < 0) {
                $short[] = "«{$names[$itemId]}»: المطلوب " . -$change . " والرصيد {$before}";

                continue;
            }
            InventoryTransaction::create([
                'item_id' => $itemId, 'transaction_type' => $type, 'quantity' => $change, 'previous_quantity' => $before, 'new_quantity' => $before + $change,
                'branch_id' => $branchId, 'permit_id' => $permit?->id, 'count_id' => $count?->id, 'created_by' => $user->id, 'notes' => $notes, 'created_at' => now(),
            ]);
        }
        if ($short !== []) {
            $this->refuse('الرصيد لا يكفي. ' . implode('، ', $short) . '.');
        }
    }

    private function assertNotCounting(?int $branchId): void
    {
        if (WarehouseCount::query()->where('branch_id', $branchId)->where('status', 'OPEN')->exists()) {
            $this->refuse('في هذا المخزن جرد مفتوح. اعتمده أو ألغه أولاً.');
        }
    }

    private function openCount(int $countId): WarehouseCount
    {
        $count = WarehouseCount::query()->findOrFail($countId);
        if ($count->status !== 'OPEN') {
            $this->refuse('هذا الجرد ' . WarehouseCount::STATUSES[$count->status] . '، ولا يقبل التعديل.');
        }

        return $count;
    }

    private static function code(string $code): string
    {
        return trim(TeacherFileService::latinDigits($code));
    }

    /** A 12-digit code read as 13 digits with a leading zero, or the reverse, is the same code: readers differ. @return list<string> */
    private static function sameCodes(string $code): array
    {
        return array_values(array_unique([$code, ...(preg_match('/^\d{12}$/', $code) ? ['0' . $code] : []), ...(preg_match('/^0\d{12}$/', $code) ? [substr($code, 1)] : [])]));
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['warehouse' => $message]);
    }

    private function record(string $event, string $entity, int $id, User $user, ?int $branchId, string $description, ?array $old = null, ?array $new = null, ?string $reason = null): void
    {
        $this->audit->record(new AuditRecord(eventType: $event, entityType: $entity, entityId: $id, old: $old, new: $new, reason: $reason, actorId: (int) $user->id, branchId: $branchId, description: $description));
    }
}
