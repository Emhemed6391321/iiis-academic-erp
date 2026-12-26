<?php

namespace Tests\Feature\Warehouse;

use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\SystemAuditTrail;
use App\Models\User;
use App\Models\Warehouse\WarehouseCount;
use App\Models\Warehouse\WarehousePermit;
use App\Services\Warehouse\Ean13;
use App\Services\Warehouse\Warehouse;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Support\AcademicTestCase;

class WarehouseTest extends AcademicTestCase
{
    private User $hq;

    private User $keeper;

    private InventoryItem $chair;

    protected function setUp(): void
    {
        parent::setUp();
        FeatureSwitch::set('warehouse', true);
        $this->hq = $this->superAdmin();
        $this->keeper = $this->userWithRole('branch_manager', $this->branchA);
        $this->chair = $this->item('كرسي');
    }

    private function item(string $name, ?string $code = null): InventoryItem
    {
        $this->actingAs($this->hq)->postJson('/warehouse/items', ['name' => $name, 'category' => 'أثاث وتجهيزات', 'unit' => 'قطعة', 'item_code' => $code])->assertOk();

        return InventoryItem::query()->where('name', $name)->firstOrFail();
    }

    private function permit(string $kind, int $quantity, ?Branch $store = null, array $with = []): TestResponse
    {
        return $this->postJson('/warehouse/permits', $with + ['kind' => $kind, 'branch_id' => $store?->id, 'party' => 'شركة الأثاث', 'qty' => [$this->chair->id => $quantity]]);
    }

    private function balance(?Branch $store = null, ?InventoryItem $item = null): int
    {
        return app(Warehouse::class)->balances($store?->id)[($item ?? $this->chair)->id] ?? 0;
    }

    private function startCount(?Branch $store = null): WarehouseCount
    {
        $this->postJson('/warehouse/counts', ['branch_id' => $store?->id])->assertOk();

        return WarehouseCount::query()->latest('id')->firstOrFail();
    }

    public function test_an_item_gets_a_barcode_and_no_two_items_share_one(): void
    {
        $this->assertTrue(Ean13::valid($this->chair->item_code));
        // a known code and its bars (the example of the EAN-13 standard)
        $this->assertTrue(Ean13::valid('5901234123457'));
        $this->assertFalse(Ean13::valid('5901234123458'));
        $this->assertSame('10100010110100111011001100100110111101001110101010110011011011001000010101110010011101000100101', Ean13::modules('5901234123457'));

        $table = $this->item('طاولة', '٠٣٦٠٠٠٢٩١٤٥٢'); // typed in Arabic digits
        $this->assertSame('036000291452', $table->item_code);
        $this->postJson('/warehouse/items', ['name' => 'لوح', 'category' => 'أثاث', 'unit' => 'قطعة', 'item_code' => '0036000291452'])->assertStatus(422);
        $this->postJson("/warehouse/items/{$table->id}", ['name' => 'طاولة', 'category' => 'أثاث', 'unit' => 'قطعة', 'item_code' => $this->chair->item_code, 'is_active' => 1])->assertStatus(422);
        $this->get('/warehouse/labels')->assertOk()->assertSee('<svg', false)->assertSee($this->chair->item_code)->assertDontSee('طاولة');
        $this->get('/warehouse/items')->assertOk()->assertSee('طاولة');
    }

    public function test_permits_move_the_balance_and_a_transfer_waits_for_its_receiver(): void
    {
        $this->permit('OUT', 1)->assertStatus(422); // nothing to give
        $this->permit('IN', 50)->assertOk();
        $this->permit('TRANSFER', 20, null, ['to_branch_id' => $this->branchA->id])->assertOk();
        $transfer = WarehousePermit::query()->latest('id')->firstOrFail();
        $this->assertSame([30, 0], [$this->balance(), $this->balance($this->branchA)]); // on its way: in neither store

        $this->actingAs($this->userWithRole('branch_manager', $this->branchB))->get("/warehouse/permits/{$transfer->id}")->assertNotFound();
        $this->postJson("/warehouse/permits/{$transfer->id}/receive")->assertNotFound();

        $this->actingAs($this->keeper)->get("/warehouse/permits/{$transfer->id}")->assertOk()->assertSee('كرسي')->assertSee('تأكيد الاستلام')->assertDontSee('cancel-title');
        $this->postJson("/warehouse/permits/{$transfer->id}/cancel", ['cancel_reason' => 'ليس مني'])->assertForbidden();
        $this->postJson("/warehouse/permits/{$transfer->id}/receive")->assertOk();
        $this->postJson("/warehouse/permits/{$transfer->id}/receive")->assertStatus(422);
        $this->assertSame([30, 20], [$this->balance(), $this->balance($this->branchA)]);

        // the branch gives out of its own store, whatever store it names, and sends back to the central one only
        $this->permit('OUT', 5, $this->branchB)->assertOk();
        $this->permit('TRANSFER', 3, null, ['to_branch_id' => $this->branchB->id])->assertOk();
        $this->permit('OUT', 13)->assertStatus(422);
        $this->assertSame(12, $this->balance($this->branchA));
        $back = WarehousePermit::query()->latest('id')->firstOrFail();
        $this->assertNull($back->to_branch_id);
        $this->postJson("/warehouse/permits/{$back->id}/receive")->assertForbidden();
        $this->actingAs($this->hq)->postJson("/warehouse/permits/{$back->id}/cancel", ['cancel_reason' => 'لم تُرسل'])->assertOk();
        $this->assertSame([30, 15], [$this->balance(), $this->balance($this->branchA)]);
        $this->postJson("/warehouse/permits/{$transfer->id}/cancel", ['cancel_reason' => 'بعد الاستلام'])->assertStatus(422);

        $this->get("/warehouse/permits/{$transfer->id}/print")->assertOk()->assertSeeInOrder([$transfer->number, 'كرسي', '20', 'أمين المخزن', 'المستلم']);
        $this->get('/warehouse/permits?status=DONE')->assertOk()->assertSee($transfer->number);
        $this->get("/warehouse/items/{$this->chair->id}?branch_id={$this->branchA->id}")->assertOk()->assertSee('تحويل وارد');
        $this->assertSame(1, SystemAuditTrail::where('event_type', 'WAREHOUSE_PERMIT_RECEIVED')->count());
    }

    public function test_a_count_by_barcode_corrects_the_balance_with_a_reason(): void
    {
        $table = $this->item('طاولة', '036000291452');
        $this->permit('IN', 3)->assertOk();
        $supply = WarehousePermit::query()->firstOrFail();
        $this->permit('IN', 0, null, ['qty' => [$table->id => 10]])->assertOk();
        $count = $this->startCount();
        $url = "/warehouse/counts/{$count->id}";
        $this->postJson('/warehouse/counts')->assertStatus(422); // one at a time
        $this->permit('OUT', 1)->assertStatus(422); // the store stands still

        $this->postJson("$url/items", ['code' => $this->chair->item_code])->assertOk()->assertJson(['counted' => 1, 'balance' => 3]);
        $this->postJson("$url/items", ['code' => $this->chair->item_code])->assertOk()->assertJson(['counted' => 2]);
        $this->postJson("$url/items", ['code' => '999'])->assertStatus(422);
        $this->postJson("$url/close")->assertStatus(422)->assertJsonFragment(['warehouse' => ['لم تُعدّ هذه الأصناف: طاولة. عدّها، أو اكتب صفراً لما لم تجده.']]);
        $this->postJson("$url/items", ['code' => '0036000291452'])->assertOk()->assertJson(['id' => $table->id, 'counted' => 1]); // the same code with a leading zero
        $this->postJson("$url/items", ['item_id' => $table->id, 'counted' => 10])->assertOk();
        $this->get($url)->assertOk()->assertSee('اعتماد الجرد');

        $this->postJson("$url/close")->assertStatus(422);
        $this->assertSame(3, $this->balance());
        $this->postJson("$url/close", ['reason' => [$this->chair->id => 'مكسور']])->assertOk();
        $this->assertSame([2, 10], [$this->balance(), $this->balance(null, $table)]);
        $this->postJson("$url/items", ['code' => $this->chair->item_code])->assertStatus(422);
        $this->get($url)->assertOk()->assertSee('مكسور')->assertDontSee('اعتماد الجرد');
        $this->get("$url/print")->assertOk()->assertSeeInOrder(['كرسي', '-1', 'مكسور']);
        $this->get('/warehouse/counts')->assertOk()->assertSee('معتمد');
        // the count already put the chairs right: undoing the supply would move them twice
        $this->postJson("/warehouse/permits/{$supply->id}/cancel", ['cancel_reason' => 'خطأ في العدد'])->assertStatus(422);
        $this->permit('OUT', 1)->assertOk();

        $this->expectException(LogicException::class);
        InventoryTransaction::query()->firstOrFail()->update(['quantity' => 9]);
    }

    public function test_each_store_belongs_to_its_keeper_and_the_module_is_closed_until_opened(): void
    {
        $count = $this->startCount();
        $this->actingAs($this->keeper)->get("/warehouse/counts/{$count->id}")->assertNotFound();
        $this->postJson("/warehouse/counts/{$count->id}/items", ['code' => $this->chair->item_code])->assertNotFound();
        $this->postJson('/warehouse/items', [])->assertForbidden();
        $this->get('/warehouse/items')->assertForbidden();
        $own = $this->startCount(); // without a store named: the branch's own
        $this->assertSame($this->branchA->id, $own->branch_id);
        $this->get("/warehouse/counts/{$own->id}")->assertOk();
        $this->postJson("/warehouse/counts/{$own->id}/cancel")->assertOk();
        foreach (['/warehouse', '/warehouse/permits', '/warehouse/counts', '/warehouse/permits/new?kind=IN', '/warehouse/permits/new?kind=OUT', '/warehouse/permits/new?kind=TRANSFER'] as $page) {
            $this->actingAs($this->keeper)->get($page)->assertOk();
            $this->actingAs($this->hq)->get($page)->assertOk();
        }
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA))->get('/warehouse')->assertForbidden();

        FeatureSwitch::set('warehouse', false);
        $this->assertNotSame(200, $this->actingAs($this->keeper)->get('/warehouse')->status());
    }
}
