<?php

namespace App\Http\Controllers\Warehouse;

use App\Models\Warehouse\WarehouseCount;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TeacherSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The periodic stocktaking of a store, by barcode. */
class CountController extends WarehouseController
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $stores = TeacherAccess::branches($user)->map(fn ($b) => ['id' => $b->id, 'name' => $b->name]);
        if ($user->hasGlobalAccessScope()) {
            $stores->prepend(['id' => null, 'name' => 'المخزن المركزي']);
        }

        return view('warehouse.counts', [
            'counts' => WarehouseCount::query()->seenBy($user)->with(['branch', 'creator'])
                ->withCount(['lines', 'lines as differences_count' => fn ($q) => $q->whereColumn('counted', '!=', 'expected')])->orderByDesc('id')->paginate(50),
            'stores' => $stores->filter(fn ($s) => self::keeps($user, $s['id']))->values(),
        ]);
    }

    public function start(Request $request): RedirectResponse|JsonResponse
    {
        $store = $this->storeOf($request);
        $this->assertKeeps($request, $store?->id);

        return $this->done('warehouse.counts.show', $this->warehouse->startCount($store?->id, $request->user())->id, 'بدأ الجرد. مرّر القارئ على كل قطعة.');
    }

    public function show(Request $request, int $id): View
    {
        $count = $this->find($request, $id);
        $open = $count->status === 'OPEN';
        $balances = $open ? $this->warehouse->balances($count->branch_id) : [];
        $counted = $count->lines->pluck('counted', 'item_id');

        return view($open && self::keeps($request->user(), $count->branch_id) ? 'warehouse.count_open' : 'warehouse.count', [
            'count' => $count,
            // an item stopped with nothing left is still listed once it was counted
            'rows' => $open ? $this->warehouse->items($balances)->concat($count->lines->pluck('item'))->unique('id')->values()
                ->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'code' => $i->item_code, 'unit' => $i->unit, 'balance' => $balances[$i->id] ?? 0, 'counted' => $counted[$i->id] ?? null]) : [],
        ]);
    }

    public function item(Request $request, int $id): JsonResponse
    {
        $count = $this->find($request, $id);
        $this->assertKeeps($request, $count->branch_id);
        $data = $request->validate(['code' => ['nullable', 'required_without:item_id', 'string', 'max:60'], 'item_id' => ['nullable', 'integer'], 'counted' => ['nullable', 'integer', 'min:0', 'max:100000']],
            ['counted.integer' => 'العدد يُكتب رقماً صحيحاً.', 'counted.min' => 'العدد لا يكون سالباً.'], ['code' => 'الباركود', 'counted' => 'العدد']);
        ['item' => $item, 'counted' => $counted] = $this->warehouse->countItem($count->id, $data['code'] ?? null, $data['item_id'] ?? null, isset($data['counted']) ? (int) $data['counted'] : null);

        return response()->json(['id' => $item->id, 'name' => $item->name, 'code' => $item->item_code, 'unit' => $item->unit, 'balance' => $this->warehouse->balances($count->branch_id)[$item->id] ?? 0, 'counted' => $counted]);
    }

    public function close(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $count = $this->find($request, $id);
        $this->assertKeeps($request, $count->branch_id);
        $reasons = $request->validate(['reason' => ['nullable', 'array'], 'reason.*' => ['nullable', 'string', 'max:300']], ['reason.*.max' => 'السبب طويل (الحد :max حرفاً).'])['reason'] ?? [];
        $differences = $this->warehouse->closeCount($count->id, $reasons, $request->user());

        return $this->done('warehouse.counts.show', $count->id, $differences ? "اعتُمد الجرد، والأصناف التي فيها فرق: {$differences}." : 'اعتُمد الجرد، وكل المعدود مطابق.');
    }

    public function cancel(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $count = $this->find($request, $id);
        $this->assertKeeps($request, $count->branch_id);
        $this->warehouse->cancelCount($count->id, $request->user());

        return $this->done('warehouse.counts', [], 'أُلغي الجرد ولم يتغير الرصيد.');
    }

    public function print(Request $request, int $id): View
    {
        $count = $this->find($request, $id);
        abort_unless($count->status === 'CLOSED', 404);

        return view('warehouse.print.count', ['count' => $count, 'p' => TeacherSheet::payload($request->user(), 'كشف جرد مخزن', $count->branch_id, directory: 'warehouse_sheet')]);
    }

    private function find(Request $request, int $id): WarehouseCount
    {
        return WarehouseCount::query()->seenBy($request->user())->with(['branch', 'creator', 'closer', 'lines.item'])->findOrFail($id);
    }
}
