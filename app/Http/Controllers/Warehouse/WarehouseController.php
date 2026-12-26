<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\User;
use App\Models\Warehouse\WarehouseCount;
use App\Models\Warehouse\WarehousePermit;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TeacherSheet;
use App\Services\Warehouse\Ean13;
use App\Services\Warehouse\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Balances, items and their labels, and the permits of the stores (contract item 4). */
class WarehouseController extends Controller
{
    private const CATEGORIES = ['أثاث وتجهيزات', 'أجهزة إلكترونية', 'قرطاسية ومكتبية', 'أدوات نظافة', 'مواد صيانة'];

    public function __construct(protected readonly Warehouse $warehouse) {}

    /** The central store belongs to the general administration: a branch account never keeps it, whatever permission it was given. */
    protected static function keeps(User $user, ?int $branchId): bool
    {
        return $branchId === null
            ? $user->hasGlobalAccessScope() && $user->hasPermission('warehouse.central')
            : $user->hasPermission('warehouse.branch') && ($user->hasGlobalAccessScope() || (int) $user->branch_id === $branchId);
    }

    protected function assertKeeps(Request $request, ?int $branchId): void
    {
        abort_unless(self::keeps($request->user(), $branchId), 403, 'ليس لديك صلاحية هذا المخزن.');
    }

    /** The store a request works on: a branch account its own; a central account the one it chose, null = the central store. */
    protected function storeOf(Request $request): ?Branch
    {
        $request->validate(['branch_id' => ['nullable', 'integer']], [], ['branch_id' => 'المخزن']);
        $id = TeacherAccess::branchFilter($request->user(), $request->input('branch_id'));

        return $id === null ? null : (TeacherAccess::branches($request->user())->firstWhere('id', $id) ?? abort(404));
    }

    public function index(Request $request): View
    {
        $store = $this->storeOf($request);
        $balances = $this->warehouse->balances($store?->id);

        return view('warehouse.index', [
            'store' => $store, 'branches' => TeacherAccess::branches($request->user()), 'items' => $this->warehouse->items($balances), 'balances' => $balances,
            'lastCount' => WarehouseCount::query()->where('branch_id', $store?->id)->where('status', 'CLOSED')->max('closed_at'),
            'incoming' => WarehousePermit::query()->where('kind', 'TRANSFER')->where('status', 'PENDING')->where('to_branch_id', $store?->id)->count(),
        ]);
    }

    public function card(Request $request, int $id): View
    {
        $store = $this->storeOf($request);

        return view('warehouse.card', [
            'item' => InventoryItem::query()->findOrFail($id), 'store' => $store, 'branches' => TeacherAccess::branches($request->user()),
            'rows' => InventoryTransaction::query()->with(['user', 'permit.branch', 'permit.toBranch'])->where('item_id', $id)->where('branch_id', $store?->id)->orderByDesc('id')->paginate(100)->withQueryString(),
        ]);
    }

    public function items(Request $request): View
    {
        $this->assertKeeps($request, null);

        return view('warehouse.items', ['items' => InventoryItem::query()->orderBy('category')->orderBy('name')->get(),
            'categories' => InventoryItem::query()->distinct()->pluck('category')->merge(self::CATEGORIES)->unique()]);
    }

    public function saveItem(Request $request, ?int $id = null): RedirectResponse|JsonResponse
    {
        $this->assertKeeps($request, null);
        $item = $id === null ? null : InventoryItem::query()->findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'], 'category' => ['required', 'string', 'max:100'], 'unit' => ['required', 'string', 'max:50'],
            'item_code' => ['nullable', 'string', 'max:40', 'regex:/^[\p{Nd}A-Za-z.\/+-]+$/u'],
        ], ['item_code.regex' => 'الباركود أرقام أو حروف لاتينية بلا مسافات.'], ['name' => 'اسم الصنف', 'category' => 'التصنيف', 'unit' => 'الوحدة', 'item_code' => 'الباركود']);
        $this->warehouse->saveItem(['item_code' => $data['item_code'] ?? null, 'status' => $id === null || $request->boolean('is_active') ? 'active' : 'stopped'] + $data, $request->user(), $item);

        return $this->done('warehouse.items', [], $id === null ? 'أضيف الصنف.' : 'حُفظ التعديل.');
    }

    /** Labels of the items whose barcode is an EAN-13: one of each, or several of one. */
    public function labels(Request $request): View
    {
        $data = $request->validate(['item_id' => ['nullable', 'integer'], 'copies' => ['nullable', 'integer', 'min:1', 'max:300']], [], ['copies' => 'عدد الملصقات']);
        $items = InventoryItem::query()->when($data['item_id'] ?? null, fn ($q, $id) => $q->whereKey($id), fn ($q) => $q->where('status', 'active'))
            ->orderBy('category')->orderBy('name')->get()->filter(fn ($i) => Ean13::valid($i->item_code));

        return view('warehouse.print.labels', ['items' => $items, 'copies' => (int) ($data['copies'] ?? 1)]);
    }

    public function permits(Request $request): View
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer'], 'status' => ['nullable', Rule::in(array_keys(WarehousePermit::STATUSES))]], [], ['status' => 'الحالة']);
        $branchId = $request->user()->hasGlobalAccessScope() ? ($data['branch_id'] ?? null) : null;

        return view('warehouse.permits', [
            'permits' => WarehousePermit::query()->seenBy($request->user())->with(['branch', 'toBranch'])
                ->when($branchId, fn ($q) => $q->where(fn ($q) => $q->where('branch_id', $branchId)->orWhere('to_branch_id', $branchId)))
                ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))->orderByDesc('id')->paginate(50)->withQueryString(),
            'branches' => TeacherAccess::branches($request->user()), 'branchId' => (int) $branchId, 'status' => $data['status'] ?? '',
        ]);
    }

    public function create(Request $request): View
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(array_keys(WarehousePermit::KINDS))]])['kind'];
        $store = $this->storeOf($request);
        $this->assertKeeps($request, $store?->id);
        $balances = $this->warehouse->balances($store?->id);

        return view('warehouse.permit_form', [
            'kind' => $kind, 'store' => $store, 'balances' => $balances, 'branches' => TeacherAccess::branches($request->user()), 'central' => self::keeps($request->user(), null),
            'items' => $this->warehouse->items($balances)->filter(fn ($i) => $kind === 'IN' ? $i->status === 'active' : ($balances[$i->id] ?? 0) > 0),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $store = $this->storeOf($request);
        $this->assertKeeps($request, $store?->id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(WarehousePermit::KINDS))], 'notes' => ['nullable', 'string', 'max:300'],
            'party' => ['nullable', 'required_unless:kind,TRANSFER', 'string', 'max:200'],
            // the central store sends to a branch; a branch sends back to the central store only
            'to_branch_id' => ['nullable', 'integer', 'exists:branches,id', Rule::requiredIf($store === null && $request->input('kind') === 'TRANSFER')],
            'qty' => ['required', 'array'], 'qty.*' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ], ['qty.*.integer' => 'الكمية تُكتب رقماً صحيحاً.', 'qty.*.min' => 'الكمية لا تكون سالبة.', 'qty.*.max' => 'الكمية كبيرة جداً (الحد :max).', 'party.required_unless' => 'اكتب الجهة.', 'to_branch_id.required' => 'اختر الفرع.'],
            ['notes' => 'الملاحظات', 'party' => 'الجهة', 'to_branch_id' => 'الفرع']);
        $permit = $this->warehouse->permit($data['kind'], $store?->id, $store === null ? (int) ($data['to_branch_id'] ?? 0) ?: null : null, $data['party'] ?? null, $data['notes'] ?? null,
            array_filter(array_map('intval', $data['qty'])), $request->user());

        return $this->done('warehouse.permits.show', $permit->id, "سُجل {$permit->number}. اطبعه للتوقيع.");
    }

    public function permit(Request $request, int $id): View
    {
        $permit = $this->findPermit($request, $id);

        return view('warehouse.permit', [
            'permit' => $permit,
            'canReceive' => $permit->status === 'PENDING' && self::keeps($request->user(), $permit->to_branch_id),
            'canCancel' => $permit->status !== 'CANCELLED' && $permit->received_at === null && self::keeps($request->user(), $permit->branch_id),
        ]);
    }

    public function receive(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $permit = $this->findPermit($request, $id);
        abort_unless($permit->kind === 'TRANSFER', 404);
        $this->assertKeeps($request, $permit->to_branch_id);
        $this->warehouse->receive($permit->id, $request->user());

        return $this->done('warehouse.permits.show', $permit->id, 'سُجل الاستلام ودخلت الأصناف المخزن.');
    }

    public function cancel(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $permit = $this->findPermit($request, $id);
        $this->assertKeeps($request, $permit->branch_id);
        $reason = $request->validate(['cancel_reason' => ['required', 'string', 'min:5', 'max:250']], [], ['cancel_reason' => 'سبب الإلغاء'])['cancel_reason'];
        $this->warehouse->cancelPermit($permit->id, $reason, $request->user());

        return $this->done('warehouse.permits.show', $permit->id, 'أُلغي الإذن وعاد الرصيد كما كان.');
    }

    public function printPermit(Request $request, int $id): View
    {
        $permit = $this->findPermit($request, $id);

        return view('warehouse.print.permit', ['permit' => $permit, 'p' => TeacherSheet::payload($request->user(), WarehousePermit::KINDS[$permit->kind], $permit->branch_id,
            directory: 'warehouse_sheet', slotKeys: ['prepared_by', $permit->branch_id ? 'approved_by' : 'central_approved_by', 'received_by'])]);
    }

    private function findPermit(Request $request, int $id): WarehousePermit
    {
        return WarehousePermit::query()->seenBy($request->user())->with(['branch', 'toBranch', 'creator', 'receiver', 'lines.item'])->findOrFail($id);
    }

    /** The forms are sent with fetch (books/_messages). */
    protected function done(string $route, mixed $parameters, string $message): JsonResponse|RedirectResponse
    {
        $url = route($route, $parameters, false);

        return request()->expectsJson() ? response()->json(['success' => true, 'message' => $message, 'url' => $url]) : redirect($url)->with('notice', $message);
    }
}
