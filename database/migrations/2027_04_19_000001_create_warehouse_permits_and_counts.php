<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contract item 4: warehouse permits and the periodic stocktaking by barcode. The items and their movements live in the tables of
 * 2026_09_13 (inventory_items.item_code is the barcode; inventory_transactions.branch_id null = the central store).
 * Insert-only and idempotent.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'warehouse.view' => 'عرض المخازن وأذوناتها وجردها',
        'warehouse.central' => 'المخزن المركزي: الأصناف والأذونات والجرد',
        'warehouse.branch' => 'مخزن الفرع: الأذونات والجرد',
    ];

    // the central store is granted by the general manager to whoever keeps it, like the textbook store
    private const GRANTS = ['super_admin' => ['warehouse.view', 'warehouse.central', 'warehouse.branch'], 'branch_manager' => ['warehouse.view', 'warehouse.branch']];

    private const SLOTS = [
        ['prepared_by', 'أمين المخزن', 'أمين المخزن'],
        ['approved_by', 'يعتمد / مدير المعهد', 'مدير المعهد'],
        ['central_approved_by', 'الاعتماد المركزي', 'مدير الشؤون الإدارية والمالية'],
        ['received_by', 'المستلم', 'المستلم'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('warehouse_permits')) {
            Schema::create('warehouse_permits', function (Blueprint $table): void {
                $table->id();
                $table->string('kind', 10); // IN | OUT | TRANSFER
                $table->string('status', 10); // DONE | PENDING (a transfer on its way) | CANCELLED
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete(); // the store; null = central
                $table->foreignId('to_branch_id')->nullable()->constrained('branches')->restrictOnDelete(); // of a transfer; null = central
                $table->string('party', 200)->nullable(); // the supplier, or who took the items
                $table->string('notes', 300)->nullable();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('received_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('received_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 300)->nullable();
                $table->timestamps();
                $table->index(['branch_id', 'status']);
                $table->index(['to_branch_id', 'status']);
            });
        }
        if (! Schema::hasTable('warehouse_counts')) {
            Schema::create('warehouse_counts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->string('status', 10); // OPEN | CLOSED | CANCELLED
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
                $table->index(['branch_id', 'status']);
            });
            Schema::create('warehouse_count_lines', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('warehouse_count_id')->constrained('warehouse_counts')->restrictOnDelete();
                $table->foreignId('item_id')->constrained('inventory_items')->restrictOnDelete();
                $table->unsignedInteger('counted');
                $table->integer('expected')->nullable(); // the balance when the count was closed
                $table->string('reason', 300)->nullable();
                $table->timestamps();
                $table->unique(['warehouse_count_id', 'item_id']);
            });
        }
        if (! Schema::hasColumn('inventory_transactions', 'permit_id')) {
            Schema::table('inventory_transactions', function (Blueprint $table): void {
                $table->foreignId('permit_id')->nullable()->constrained('warehouse_permits')->restrictOnDelete();
                $table->foreignId('count_id')->nullable()->constrained('warehouse_counts')->restrictOnDelete();
                $table->index(['item_id', 'branch_id']);
            });
        }

        $stamp = ['created_at' => now(), 'updated_at' => now()];
        if (Schema::hasTable('permissions') && Schema::hasTable('role_permissions')) {
            foreach (self::PERMISSIONS as $code => $name) {
                DB::table('permissions')->insertOrIgnore(['code' => $code, 'module' => 'warehouse', 'display_name' => $name] + $stamp);
            }
            foreach (self::GRANTS as $role => $codes) {
                $roleId = DB::table('roles')->where('name', $role)->value('id');
                foreach ($roleId === null ? [] : DB::table('permissions')->whereIn('code', $codes)->pluck('id') as $id) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $id]);
                }
            }
        }
        if (Schema::hasTable('official_document_signatories')) {
            $director = DB::table('job_positions')->where('role_id', DB::table('roles')->where('name', 'branch_manager')->value('id') ?? 0)->value('id');
            foreach (self::SLOTS as [$slot, $label, $title]) {
                if (! DB::table('official_document_signatories')->where('document_code', 'warehouse_sheet')->where('slot_key', $slot)->exists()) {
                    DB::table('official_document_signatories')->insert([
                        'document_code' => 'warehouse_sheet', 'slot_key' => $slot, 'slot_label' => $label, 'custom_title_override' => $title,
                        'job_position_id' => $slot === 'approved_by' ? $director : null, 'is_active' => true, 'show_name' => true, 'show_title' => true,
                    ] + $stamp);
                }
            }
        }
    }

    public function down(): void
    {
        // Stores, permissions and signature slots are data people edit; a rollback removes nothing.
    }
};
