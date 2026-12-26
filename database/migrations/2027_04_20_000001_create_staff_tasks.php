<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Contract item 4: the task boards of the staff, one of the general administration (branch null) and one of each branch. Insert-only and idempotent. */
return new class extends Migration
{
    private const PERMISSIONS = ['tasks.view' => 'عرض لوحة المهام ونقل مهامه', 'tasks.manage' => 'إضافة المهام وإسنادها وإقفالها'];

    // the general manager grants tasks.manage to more offices from the permission matrix
    private const MANAGERS = ['super_admin', 'branch_manager'];

    public function up(): void
    {
        if (! Schema::hasTable('staff_tasks')) {
            Schema::create('staff_tasks', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete(); // the board; null = the general administration
                $table->string('title', 150);
                $table->text('details')->nullable();
                $table->string('status', 10)->default('TODO'); // TODO | DOING | REVIEW | DONE | CANCELLED
                $table->boolean('urgent')->default(false);
                $table->boolean('from_hq')->default(false); // the branch neither rewrites nor cancels what the administration asked for
                $table->foreignId('assignee_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->date('due_date')->nullable();
                $table->timestamp('moved_at')->nullable();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->string('cancel_reason', 300)->nullable();
                $table->timestamps();
                $table->index(['branch_id', 'status']);
                $table->index(['assignee_id', 'status']);
            });
        }
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_permissions')) {
            return;
        }
        foreach (self::PERMISSIONS as $code => $name) {
            DB::table('permissions')->insertOrIgnore(['code' => $code, 'module' => 'tasks', 'display_name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('permissions')->where('code', $code)->value('id');
            $roles = DB::table('roles')->when($code === 'tasks.manage', fn ($q) => $q->whereIn('name', self::MANAGERS))->pluck('id');
            DB::table('role_permissions')->insertOrIgnore($roles->map(fn ($role) => ['role_id' => $role, 'permission_id' => $id])->all());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('staff_tasks') && DB::table('staff_tasks')->exists()) {
            throw new RuntimeException('الجدول staff_tasks فيه بيانات، ولا يُحذف بالتراجع.');
        }
        Schema::dropIfExists('staff_tasks');
    }
};
