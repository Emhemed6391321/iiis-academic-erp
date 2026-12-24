<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 013: the videos.* permissions. Every role watches (all roles of the system are staff); the general manager and the media
 * office upload. Insert-only and idempotent; a rollback removes nothing.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'videos.view' => 'مشاهدة الفيديوهات والتعليق عليها',
        'videos.manage' => 'رفع الفيديوهات وتعديلها وإخفاء التعليقات ومؤشرات المشاهدة',
    ];

    private const MANAGERS = ['super_admin', 'hq_media_office'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_permissions')) {
            return;
        }
        $now = now();
        foreach (self::PERMISSIONS as $code => $display) {
            $id = DB::table('permissions')->where('code', $code)->value('id') ?? DB::table('permissions')->insertGetId(['code' => $code, 'module' => 'videos', 'display_name' => $display, 'created_at' => $now, 'updated_at' => $now]);
            $roles = DB::table('roles')->when($code === 'videos.manage', fn ($q) => $q->whereIn('name', self::MANAGERS))->pluck('id');
            DB::table('role_permissions')->insertOrIgnore($roles->map(fn ($role) => ['role_id' => $role, 'permission_id' => $id])->all());
        }
    }

    public function down(): void
    {
        // Permissions and grants are data people edit; a rollback removes nothing.
    }
};
