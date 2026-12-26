<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Contract item 3: the reports of the technical supervision (a teacher) and the field supervision (an institute), and who records them. Insert-only and idempotent. */
return new class extends Migration
{
    private const RECORDERS = ['super_admin', 'hq_teachers_affairs', 'hq_educational_affairs', 'hq_educational_guidance'];

    public function up(): void
    {
        if (! Schema::hasTable('teacher_visits')) {
            Schema::create('teacher_visits', function (Blueprint $table): void {
                $table->id();
                $table->string('kind', 10); // TECHNICAL | FIELD
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete(); // where the visit took place; it stays there when the teacher moves
                $table->foreignId('teacher_id')->nullable()->constrained('teachers')->restrictOnDelete(); // null for a field visit
                $table->date('visit_date');
                $table->string('supervisor_name', 150); // supervisors have no accounts
                $table->string('topic', 200)->nullable();
                $table->string('rating', 20)->nullable();
                $table->text('findings');
                $table->text('recommendations')->nullable();
                $table->string('file_path', 200)->nullable(); // the signed paper, in the encrypted vault
                $table->string('file_mime', 60)->nullable();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->timestamps();

                $table->index(['branch_id', 'visit_date']);
                $table->index('teacher_id');
            });
        }
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_permissions')) {
            return;
        }
        DB::table('permissions')->insertOrIgnore(['code' => 'teachers.visits', 'module' => 'teachers', 'display_name' => 'تسجيل تقارير التوجيه الفني والميداني', 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('permissions')->where('code', 'teachers.visits')->value('id');
        DB::table('role_permissions')->insertOrIgnore(DB::table('roles')->whereIn('name', self::RECORDERS)->pluck('id')->map(fn ($role) => ['role_id' => $role, 'permission_id' => $id])->all());
    }

    public function down(): void
    {
        if (Schema::hasTable('teacher_visits') && DB::table('teacher_visits')->exists()) {
            throw new RuntimeException('الجدول teacher_visits فيه بيانات، ولا يُحذف بالتراجع.');
        }
        Schema::dropIfExists('teacher_visits');
    }
};
