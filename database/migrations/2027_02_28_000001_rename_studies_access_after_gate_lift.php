<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.18.4: the studies password is lifted (STUDIES_TEST_GATE=false). With the gate off, studies.access has no effect: each user
 * sees the department through their own detailed permissions. The matrix row is renamed so nobody expects it to hide the
 * department. Renames only while the name is still the original one; a rollback changes nothing.
 */
return new class extends Migration
{
    private const OLD = 'دخول قسم الدراسة والامتحانات (بكلمة السر)';

    private const NEW = 'دخول قسم الدراسة بكلمة السر (لا يعمل بعد إلغاء كلمة السر)';

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        DB::table('permissions')
            ->where('code', 'studies.access')
            ->where('display_name', self::OLD)
            ->update(['display_name' => self::NEW, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // A label change is not rolled back.
    }
};
