<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Digital books and approved notes: one row per file, and its three permissions. Insert-only and idempotent; a rollback removes nothing that holds data. */
return new class extends Migration
{
    /** permission => [display name, roles; null = every role (all roles of the system are staff)] */
    private const PERMISSIONS = [
        'digital_books.view' => ['قراءة الكتب الرقمية والمذكرات المعتمدة', null],
        'digital_books.manage' => ['رفع الكتب الرقمية والمذكرات وتعديلها', ['super_admin', 'hq_curriculum_office', 'hq_studies_exams_office_director']],
        'digital_books.approve' => ['اعتماد الكتب الرقمية والمذكرات وإيقافها', ['super_admin', 'hq_educational_affairs']],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('digital_books')) {
            Schema::create('digital_books', function (Blueprint $table): void {
                $table->id();
                $table->string('kind', 10); // book | note
                $table->string('title', 150);
                $table->string('author', 150)->nullable();
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete(); // the study year is the subject's
                $table->string('status', 10)->default('waiting'); // waiting | approved | stopped
                $table->string('file_path', 200); // in the encrypted vault
                $table->unsignedInteger('file_size');
                $table->unsignedInteger('version')->default(1); // goes up with every save: an approval names the version that was read
                $table->unsignedInteger('opens')->default(0);
                $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_permissions')) {
            return;
        }
        foreach (self::PERMISSIONS as $code => [$display, $roles]) {
            DB::table('permissions')->insertOrIgnore(['code' => $code, 'module' => 'digital_books', 'display_name' => $display, 'created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('permissions')->where('code', $code)->value('id');
            DB::table('role_permissions')->insertOrIgnore(DB::table('roles')->when($roles, fn ($q) => $q->whereIn('name', $roles))->pluck('id')
                ->map(fn ($role) => ['role_id' => $role, 'permission_id' => $id])->all());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('digital_books') && DB::table('digital_books')->exists()) {
            throw new RuntimeException('الجدول digital_books فيه بيانات، ولا يُحذف بالتراجع.');
        }
        Schema::dropIfExists('digital_books');
    }
};
